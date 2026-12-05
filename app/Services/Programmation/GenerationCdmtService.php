<?php
// app/Services/Programmation/GenerationCdmtService.php

namespace App\Services\Programmation;

use App\Models\CdmtExercice;
use App\Models\CdmtLigne;
use App\Models\SousProgrammeEp;
use App\Models\Tache;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Génère le CDMT par TÂCHE × CODE BUDGÉTAIRE à partir des sous-tâches de l'exercice de référence (N) :
 *  - une ligne par sous-tâche portant un compte, rattachée à son activité, son action et son
 *    sous-programme (règle générique programmesPourExercice) ;
 *  - AE/CP de N : ceux de la sous-tâche (concordants avec la dotation actualisée des lignes),
 *    rafraîchis à chaque génération ;
 *  - N+1..N+3 : reconduction de N à la création seulement (les projections saisies ne sont pas écrasées,
 *    sauf réinitialisation demandée) ; les mesures nouvelles (MN) ne sont jamais modifiées ;
 *  - investissement (titre 5) : maturité « en cours » par défaut (ligne déjà au budget N), à confirmer.
 */
class GenerationCdmtService
{
    public function __construct(protected TitreNomenclatureService $titres) {}

    /** programme_id => sous-programme, pour un exercice. */
    public function carteSousProgrammes(int $exerciceId): array
    {
        $carte = [];
        foreach (SousProgrammeEp::all() as $sp) {
            foreach ($sp->programmesPourExercice($exerciceId) as $programmeId) {
                $carte[$programmeId] = $sp->id;
            }
        }

        return $carte;
    }

    /**
     * Sous-programme d'une tâche : celui que `programmesPourExercice` attache au programme de son
     * action, sinon le lien direct de l'action (les lignes antérieures au rattachement par
     * programme). Une seule réponse pour la grille #135 et pour la génération : la grille range la
     * ligne sous le sous-programme qu'elle écrit, sinon le regroupement affiché serait faux.
     */
    public function sousProgrammeDe(?object $action, array $carte): ?int
    {
        if (!$action) {
            return null;
        }

        return $carte[$action->programme_id] ?? $action->sous_programme_ep_id ?? null;
    }

    /**
     * Renseigne — sans l'enregistrer — la ligne de CDMT d'une tâche porteuse : rattachement, compte,
     * titre, rappel N. Une ligne nouvelle reçoit la reconduction et la maturité par défaut ; une
     * ligne existante garde ses projections saisies, sauf réinitialisation demandée.
     *
     * @return bool false si aucun sous-programme n'a pu être résolu (la ligne serait refusée en base)
     */
    public function hydrater(CdmtLigne $ligne, Tache $t, array $carte, bool $reinitialiserProjections = false): bool
    {
        $nouvelle = !$ligne->exists;
        $ae = (float) $t->ae;
        $cp = (float) $t->cp;
        $action = $t->activite?->action;
        $spId = $this->sousProgrammeDe($action, $carte);
        $titre = $this->titres->titreDe($t->nomenclature);
        // Un drapeau posé à la main (Toggle de la fiche de ligne) ne s'efface pas au prochain
        // enregistrement : le titre dit si le compte EST un investissement, jamais si le métier
        // l'a déclaré comme tel. Le sens est additif — un titre 5 drapeau toujours.
        $investissement = $nouvelle ? $titre === 5 : ($titre === 5 || (bool) $ligne->est_investissement);

        $ligne->fill([
            'sous_programme_ep_id' => $spId,
            'action_id'            => $action?->id,
            'activite_id'          => $t->activite_id,
            'nomenclature_id'      => $t->nomenclature_id,
            'code'                 => $t->nomenclature?->code,
            'titre'                => $titre,
            'libelle'              => trim(($t->parent?->libelle ? $t->parent->libelle . ' — ' : '') . $t->libelle),
            'n_ae'                 => $ae,
            'n_cp'                 => $cp,
            'est_investissement'   => $investissement,
            'ordre'                => (int) preg_replace('/\D/', '', (string) $t->nomenclature?->code),
        ]);

        if ($nouvelle) {
            $ligne->nature = 'LR';
            // Ligne déjà au budget N : en cours de réalisation par défaut (Guide 2025, Encadré 6 : à confirmer)
            $ligne->maturite = $investissement ? 'en_cours' : 'non_requise';
        } elseif ($titre === 5 && in_array($ligne->maturite, [null, '', 'non_requise'], true)) {
            // La clé est le TITRE et non le drapeau : un investissement déclaré à la main sur un
            // compte qui n'en est pas un garde sa maturité vide, pour que l'écran la refuse par son
            // nom plutôt que d'inventer « en cours » à la place de l'agent.
            $ligne->maturite = 'en_cours';
        }

        if ($nouvelle || ($reinitialiserProjections && $ligne->nature !== 'MN')) {
            foreach ([1, 2, 3] as $d) {
                $ligne->{"n_plus_{$d}_ae"} = $ae;
                $ligne->{"n_plus_{$d}_cp"} = $cp;
                // la branche ne court que pour les lignes de référence : rien de nouveau
                $ligne->{"n_plus_{$d}_mn"} = 0;
            }
        }

        return $spId !== null;
    }

    /** Sous-tâches de N portant un compte mais sans AE ni CP (non reprises au CDMT). */
    public function sousTachesSansMontant(CdmtExercice $cdmt)
    {
        $exerciceId = $cdmt->cbmtExercice?->exerciceReference?->id;

        return $exerciceId
            ? Tache::withoutGlobalScope('exercice')->where('exercice_id', $exerciceId)->porteusesBudget()   // ✅ sous-tâches + tâches liées directement
            ->whereNotNull('nomenclature_id')
            ->where(fn($q) => $q->whereNull('ae')->orWhere('ae', '<=', 0))
            ->where(fn($q) => $q->whereNull('cp')->orWhere('cp', '<=', 0))
            ->orderBy('code')->get()
            : collect();
    }

    /** @return array{creees: int, mises_a_jour: int, sans_sous_programme: int, ignorees_nulles: int} */
    public function generer(CdmtExercice $cdmt, bool $reinitialiserProjections = false, bool $ignorerNulles = true): array
    {
        if (method_exists($cdmt, 'estModifiable') && !$cdmt->estModifiable()) {
            throw new DomainException("Ce CDMT n'est plus modifiable (transmis ou validé).");
        }

        $exercice = $cdmt->cbmtExercice?->exerciceReference;
        if (!$exercice) {
            throw new DomainException("Le CBMT de rattachement n'a pas d'exercice de référence (N).");
        }

        $carte = $this->carteSousProgrammes($exercice->id);
        $bilan = ['creees' => 0, 'mises_a_jour' => 0, 'sans_sous_programme' => 0, 'ignorees_nulles' => 0];

        $sousTaches = Tache::withoutGlobalScope('exercice')
            ->where('exercice_id', $exercice->id)
            ->porteusesBudget()   // ✅ sous-tâches + tâches liées directement
            ->whereNotNull('nomenclature_id')
            ->with(['nomenclature', 'parent', 'activite' => fn($q) => $q->withoutGlobalScope('exercice')->with(['action' => fn($a) => $a->withoutGlobalScope('exercice')])])
            ->orderBy('code')
            ->get();

        DB::transaction(function () use ($cdmt, $sousTaches, $carte, $reinitialiserProjections, $ignorerNulles, &$bilan) {
            foreach ($sousTaches as $t) {
                $ligne = CdmtLigne::firstOrNew(['cdmt_exercice_id' => $cdmt->id, 'tache_id' => $t->id]);

                if (!$ligne->exists && $ignorerNulles && abs((float) $t->ae) < 1 && abs((float) $t->cp) < 1) {
                    $bilan['ignorees_nulles']++;
                    continue;
                }

                $nouvelle = !$ligne->exists;
                $completee = $this->hydrater($ligne, $t, $carte, $reinitialiserProjections);

                $ligne->save();

                $nouvelle ? $bilan['creees']++ : $bilan['mises_a_jour']++;
                if (!$completee) {
                    $bilan['sans_sous_programme']++;
                }
            }
        });

        return $bilan;
    }
}

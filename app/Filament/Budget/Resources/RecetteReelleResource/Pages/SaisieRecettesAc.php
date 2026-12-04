<?php

namespace App\Filament\Budget\Resources\RecetteReelleResource\Pages;

use App\Filament\Budget\Resources\RecetteReelleResource;
use App\Models\ActivityLog;
use App\Models\Exercice;
use App\Models\PrevisionRecette;
use App\Models\PrevisionRecetteMensuelle;
use App\Services\Budget\EtatRecettesSaisiesService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registre des recettes perçues par l'Agent Comptable : une imputation par ligne, un mois à la fois.
 *
 * La case saisie est `previsions_recettes_mensuelles.montant_percu_ac` — le même grain que le
 * registre papier de l'AC (code × mois) et que le seeder qui a retranscrit les scans.
 *
 * Une case laissée vide n'est pas une perception de 0 F : elle reste NULL en base, la perception
 * nul se saisit explicitement.
 */
class SaisieRecettesAc extends Page
{
    protected static string $resource = RecetteReelleResource::class;
    protected static string $view     = 'filament.pages.saisie-recettes-ac';

    public ?int $exerciceId = null;
    public ?int $previsionId = null;
    public int $mois = 1;
    public string $search = '';

    /** ligneId => valeur tapée. Absent de la table = la ligne n'a pas été touchée. */
    public array $saisie = [];

    public function getTitle(): string
    {
        return 'Recettes perçues par l\'AC';
    }

    public function mount(): void
    {
        $exercice = Exercice::getActif();
        $this->exerciceId = $exercice?->id;
        $this->mois = $exercice && (int) $exercice->annee === (int) now()->year
            ? min(12, max(1, (int) now()->month))
            : 1;

        $this->previsionId = $this->exerciceId
            ? PrevisionRecette::where('exercice_id', $this->exerciceId)
                ->whereNotIn('statut', ['elaboration'])->value('id')
            : null;

        $this->chargerSaisie();
    }

    // =========================================================
    // DROITS
    // =========================================================

    /** La case appartient à la prévision mensuelle : c'est sa permission d'écriture qui garde la porte. */
    public function peutSaisir(): bool
    {
        $u = auth()->user();

        return $u && ($u->hasAnyRole(['super_admin', 'admin']) || $u->can('update_prevision_recette'));
    }

    private function refus(string $titre, string $message): void
    {
        Notification::make()->warning()->title($titre)->body($message)->persistent()->send();
    }

    // =========================================================
    // DONNÉES
    // =========================================================

    /** Lignes actives de la prévision, dans l'ordre du tableau de suivi. */
    protected function lignes(?int $previsionId = null)
    {
        return DB::table('lignes_previsions_recettes')
            ->where('prevision_recette_id', $previsionId ?? $this->previsionId)
            ->where('actif', true)
            ->whereNull('deleted_at')
            ->orderBy('ordre')
            ->get(['id', 'code_nomenclature', 'libelle_nomenclature']);
    }

    /** Cells du mois retenu, indexées par ligne. */
    protected function cellules(array $ligneIds)
    {
        $ac = Schema::hasColumn('previsions_recettes_mensuelles', 'montant_percu_ac')
            ? 'CAST(montant_percu_ac AS FLOAT) as ac'
            : 'NULL as ac';

        return DB::table('previsions_recettes_mensuelles')
            ->whereIn('ligne_prevision_recette_id', $ligneIds)
            ->where('exercice_id', $this->exerciceId)
            ->where('mois', $this->mois)
            ->whereNull('deleted_at')
            ->select('id', 'ligne_prevision_recette_id',
                DB::raw('CAST(montant_prevu AS FLOAT) as prevu'), DB::raw($ac))
            ->get()
            ->keyBy('ligne_prevision_recette_id');
    }

    /** Émissions et encaissements du mois, par ligne — même assiette que l'état des recettes saisies. */
    protected function reels(array $ligneIds)
    {
        return DB::table('recettes_reelles as r')
            ->join('previsions_recettes_mensuelles as m', 'm.id', '=', 'r.prevision_recette_mensuelle_id')
            ->whereIn('m.ligne_prevision_recette_id', $ligneIds)
            ->where('r.exercice_id', $this->exerciceId)
            ->where('r.mois', $this->mois)
            ->where('r.statut', '!=', 'prevue')
            ->whereNull('r.deleted_at')
            ->groupBy('m.ligne_prevision_recette_id')
            ->select('m.ligne_prevision_recette_id as ligne_id',
                DB::raw('SUM(CAST(COALESCE(r.montant_constate, r.montant) AS FLOAT)) as attendu'),
                DB::raw('SUM(CAST(r.montant AS FLOAT)) as encaisse'))
            ->get()
            ->keyBy('ligne_id');
    }

    /**
     * Le tableau affiché : la valeur tapée domine la valeur en base, pour que les écarts se
     * recalculent pendant la frappe.
     *
     * @return list<array<string, mixed>>
     */
    public function getData(): array
    {
        if (! $this->previsionId || ! $this->exerciceId) return [];

        // Le filtre n'est qu'affichage : l'enregistrement porte sur toutes les lignes de la prévision.
        $lignes = $this->lignes();
        if ($this->search !== '') {
            $needle = mb_strtolower(trim($this->search));
            $lignes = $lignes->filter(fn ($l) => str_contains(mb_strtolower(trim((string) $l->code_nomenclature)), $needle)
                || str_contains(mb_strtolower((string) $l->libelle_nomenclature), $needle));
        }

        if ($lignes->isEmpty()) return [];

        $ids = $lignes->pluck('id')->all();
        $cellules = $this->cellules($ids);
        $reelles = $this->reels($ids);

        return $lignes->map(function ($l) use ($cellules, $reelles) {
            $c = $cellules->get($l->id);
            $attendu = (float) ($reelles->get($l->id)->attendu ?? 0);
            $encaisse = (float) ($reelles->get($l->id)->encaisse ?? 0);

            $frappe = array_key_exists($l->id, $this->saisie) ? trim((string) $this->saisie[$l->id]) : null;
            $net = $frappe === null ? null : self::normaliser($frappe);
            $ac = $frappe !== null ? (float) ($net ?? 0) : (float) ($c->ac ?? 0);

            return [
                'id'        => $l->id,
                'code'      => trim((string) $l->code_nomenclature),
                'libelle'   => trim(preg_replace('/\s+/u', ' ', (string) $l->libelle_nomenclature) ?? ''),
                'prevu'     => (float) ($c->prevu ?? 0),
                'attendu'   => $attendu,
                'encaisse'  => $encaisse,
                'ac'        => $ac,
                'frappe'    => $frappe ?? '',
                'invalide'  => $net === null && $frappe !== '',
                'touchee'   => $frappe !== null,
                'sansCellule' => $c === null,
                'ecartEmisReel' => $attendu - $encaisse,
                'ecartReelAc'   => $encaisse - $ac,
            ];
        })->values()->all();
    }

    /** @return array{attendu: float, encaisse: float, ac: float, lignes: int, saisies: int} */
    public function getTotaux(): array
    {
        $data = collect($this->getData());

        return [
            'attendu'  => (float) $data->sum('attendu'),
            'encaisse' => (float) $data->sum('encaisse'),
            'ac'       => (float) $data->sum('ac'),
            'lignes'   => $data->count(),
            'saisies'  => $data->filter(fn ($r) => $r['touchee'])->count(),
        ];
    }

    /** « 1 234 567 » → 1234567. Null si la frappe n'est pas un franc entier positif. */
    public static function normaliser(string $brut): ?int
    {
        $net = str_replace(["\u{00A0}", ' ', "\t"], '', trim($brut));

        return preg_match('/^\d+$/', $net) ? (int) $net : null;
    }

    /** Table de frappe : toutes les lignes de la prévision, y compris hors recherche. */
    protected function chargerSaisie(): void
    {
        $this->saisie = [];
        if (! $this->previsionId || ! $this->exerciceId) return;

        $ids = $this->lignes()->pluck('id')->all();

        foreach ($this->cellules($ids) as $ligneId => $c) {
            $this->saisie[$ligneId] = $c->ac === null ? '' : (string) (int) round((float) $c->ac);
        }
    }

    // =========================================================
    // FILTRES
    // =========================================================

    public function getExercices(): array
    {
        return Exercice::orderByDesc('annee')->pluck('annee', 'id')->toArray();
    }

    public function getPrevisions(): array
    {
        if (! $this->exerciceId) return [];

        return PrevisionRecette::where('exercice_id', $this->exerciceId)
            ->whereNotIn('statut', ['elaboration'])
            ->pluck('libelle', 'id')->toArray();
    }

    public function getMoisLabels(): array
    {
        return EtatRecettesSaisiesService::MOIS;
    }

    /**
     * Les frappes qui ne concordent pas avec la base. Changer de mois, de prévision ou d'exercice
     * les jetterait sans rien écrire : on les refuse tant qu'elles ne sont ni enregistrées ni annulées.
     *
     * @return list<string> codes des imputations concernées
     */
    protected function frappesNonEnregistrees(): array
    {
        if (! $this->previsionId || ! $this->exerciceId) return [];

        $lignes = $this->lignes();
        $cellules = $this->cellules($lignes->pluck('id')->all());

        $en_attente = [];

        foreach ($lignes as $l) {
            if (! array_key_exists($l->id, $this->saisie)) continue;

            $brut = trim((string) $this->saisie[$l->id]);
            $c = $cellules->get($l->id);
            $base = ($c === null || $c->ac === null) ? null : (int) round((float) $c->ac);

            if ($brut === '') {
                if ($base !== null) $en_attente[] = trim((string) $l->code_nomenclature);

                continue;
            }

            $nouveau = self::normaliser($brut);
            if ($nouveau === null || $nouveau !== $base) {
                $en_attente[] = trim((string) $l->code_nomenclature);
            }
        }

        return $en_attente;
    }

    /** Le message de refus commun aux trois filtres. */
    private function refuserFrapesEnAttente(array $codes): void
    {
        $this->refus('Frapes non enregistrées',
            count($codes) . ' imputation(s) portent une valeur différente de la base : '
            . implode(' · ', array_slice($codes, 0, 6)) . (count($codes) > 6 ? ' …' : '')
            . '. Enregistrez le mois ou annulez les frappes avant de changer de filtre — '
            . 'passer à un autre mois sans cela jetterait la saisie.');
    }

    public function changerExercice(int $exerciceId): void
    {
        if ($exerciceId === $this->exerciceId) return;

        $en_attente = $this->frappesNonEnregistrees();
        if ($en_attente !== []) {
            $this->refuserFrapesEnAttente($en_attente);

            return;
        }

        $this->exerciceId = $exerciceId;
        $this->previsionId = PrevisionRecette::where('exercice_id', $exerciceId)
            ->whereNotIn('statut', ['elaboration'])->value('id');
        $this->chargerSaisie();
    }

    public function changerPrevision(int $previsionId): void
    {
        if ($previsionId === $this->previsionId) return;

        $en_attente = $this->frappesNonEnregistrees();
        if ($en_attente !== []) {
            $this->refuserFrapesEnAttente($en_attente);

            return;
        }

        $this->previsionId = $previsionId;
        $this->chargerSaisie();
    }

    public function changerMois(int $mois): void
    {
        if ($mois === $this->mois) return;

        $en_attente = $this->frappesNonEnregistrees();
        if ($en_attente !== []) {
            $this->refuserFrapesEnAttente($en_attente);

            return;
        }

        $this->mois = $mois;
        $this->chargerSaisie();
    }

    public function recharger(): void
    {
        $this->chargerSaisie();

        Notification::make()->color('gray')->title('Saisie du mois rechargée')
            ->body('Les cases sont revenues aux montants enregistrés.')->send();
    }

    // =========================================================
    // ENREGISTREMENT
    // =========================================================

    public function enregistrer(): void
    {
        if (! $this->peutSaisir()) {
            $this->refus('Action non autorisée',
                'Il faut la permission « update_prevision_recette » pour inscrire les recettes perçues par l\'AC.');

            return;
        }

        if (! Schema::hasColumn('previsions_recettes_mensuelles', 'montant_percu_ac')) {
            $this->refus('Migration non jouée',
                'La colonne montant_percu_ac est absente de cette base : jouer la migration '
                . '2026_12_04_000001_montant_percu_ac_mensuelle avant de saisir.');

            return;
        }

        $prevision = PrevisionRecette::find($this->previsionId);
        if (! $prevision) {
            $this->refus('Aucune prévision', 'Sélectionnez une prévision de recettes avant de saisir le registre AC.');

            return;
        }

        //  L'exercice d'abord : depuis que la prévision lit son propre verrou, estLectureSeule() est
        //  vrai POUR LA BONNE RAISON — le motif doit nommer l'exercice, pas la prévision.
        $exercice = Exercice::find($this->exerciceId);
        if ($exercice && ! $exercice->estModifiable()) {
            $etat = Exercice::STATUTS[$exercice->statut] ?? $exercice->statut;
            $this->refus('Exercice verrouillé',
                "L'exercice {$exercice->annee} est « {$etat} » : le registre AC n'y est plus saisissable.");

            return;
        }

        if ($prevision->estCloture()) {
            $this->refus('Prévision clôturée',
                "La prévision {$prevision->code} est clôturée : le registre AC n'y est plus modifiable.");

            return;
        }

        $lignes = $this->lignes();
        $cellules = $this->cellules($lignes->pluck('id')->all());

        $erreurs = []; $manquantes = []; $ecritures = [];

        foreach ($lignes as $l) {
            if (! array_key_exists($l->id, $this->saisie)) continue;

            $brut = trim((string) $this->saisie[$l->id]);
            $code = trim((string) $l->code_nomenclature);

            if ($brut === '') {
                $nouveau = null;
            } else {
                $net = self::normaliser($brut);
                if ($net === null) {
                    $erreurs[] = "$code — « $brut »";

                    continue;
                }
                $nouveau = (float) $net;
            }

            $cellule = $cellules->get($l->id);

            if (! $cellule) {
                if ($nouveau !== null) $manquantes[] = $code;

                continue;
            }

            $deja = $cellule->ac === null ? null : round((float) $cellule->ac, 2);
            if ($deja === $nouveau || ($deja !== null && $nouveau !== null && abs($deja - $nouveau) < 0.005)) {
                continue;
            }

            $ecritures[$cellule->id] = $nouveau;
        }

        if ($erreurs !== [] || $manquantes !== []) {
            $corps = [];
            if ($erreurs !== []) {
                $corps[] = 'frappe non conforme (le registre se saisit en francs entiers, sans signe négatif) : '
                    . implode(' · ', array_slice($erreurs, 0, 6));
            }
            if ($manquantes !== []) {
                $corps[] = 'aucun mois ' . EtatRecettesSaisiesService::MOIS[$this->mois] . ' pour : '
                    . implode(' · ', array_slice($manquantes, 0, 6))
                    . ' — régénérer les 12 mois depuis le tableau de suivi';
            }

            $this->refus('Rien n\'a été enregistré', implode(' | ', $corps));

            return;
        }

        $mois = EtatRecettesSaisiesService::MOIS[$this->mois];

        if ($ecritures === []) {
            Notification::make()->color('gray')->title("Registre {$mois} inchangé")
                ->body('Aucune case ne diffère de ce que porte déjà la base.')->send();

            return;
        }

        $nb = count($ecritures);
        $remplies = array_values(array_filter($ecritures, fn ($v) => $v !== null));
        $somme = array_sum($remplies);
        $effacees = $nb - count($remplies);

        DB::transaction(function () use ($ecritures, $prevision, $mois, $nb, $somme) {
            foreach ($ecritures as $celluleId => $valeur) {
                $cellule = PrevisionRecetteMensuelle::find($celluleId);
                $cellule->montant_percu_ac = $valeur;
                $cellule->save();
            }

            ActivityLog::logAction($prevision, 'saisie_recettes_ac', [
                'prevision' => $prevision->code,
                'exercice'  => $this->exerciceId,
                'mois'      => $mois,
                'cases'     => $nb,
                'total'     => $somme,
                'par'       => auth()->user()?->name,
            ]);
        });

        Notification::make()->success()->title("Registre AC — {$mois}")
            ->body(number_format($somme, 0, ',', ' ') . ' FCFA inscrits sur ' . $nb . ' imputation(s)'
                . ($effacees > 0 ? " ; {$effacees} case(s) remise(s) à vide." : '.'))
            ->persistent()->send();

        $this->chargerSaisie();
    }

    // =========================================================
    // VUE
    // =========================================================

    protected function getViewData(): array
    {
        return [
            'data'      => $this->getData(),
            'totaux'    => $this->getTotaux(),
            'exercices' => $this->getExercices(),
            'previsions' => $this->getPrevisions(),
            'moisLabels' => $this->getMoisLabels(),
            'peutSaisir' => $this->peutSaisir(),
            'colonneAbsente' => ! Schema::hasColumn('previsions_recettes_mensuelles', 'montant_percu_ac'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recharger')
                ->label('Annuler les frappes')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->outlined()
                ->action(fn () => $this->recharger()),

            Action::make('enregistrer')
                ->label('Enregistrer le mois')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->action(fn () => $this->enregistrer()),
        ];
    }
}

<?php
// app/Services/Budget/ConcordanceLigneService.php

namespace App\Services\Budget;

use App\Models\ActivityLog;
use App\Models\Budget;
use App\Models\LigneBudgetaire;
use App\Models\NomenclatureBudgetaire;
use App\Models\Tache;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #159 — « le montant d'une ligne d'imputation est la somme des AE des tâches qui pointent sur elle ».
 *
 * Le SENS est l'inverse de l'ancienne concordance : c'est la LIGNE qui suit les TÂCHES, par CODE de
 * compte. Auparavant `SynchronisationTachesService` prenait la dotation pour vérité et répartissait
 * l'écart au prorata des CP sur les sous-tâches — la programmation était donc écrasée par le budget,
 * y compris chaque nuit (`budget:synchroniser-taches --appliquer`). Ici la programmation est la source :
 *  - `budget_initial` de la ligne reçoit Σ AE des porteuses du compte (arrondi au franc, comme partout) ;
 *  - `budget_rectifie` suit, recalculé par `LigneBudgetaire::saving` → `calculerMontants()` ;
 *  - les tâches ne sont JAMAIS touchées par ce service.
 *
 * Cinq portes, et chacune nomme la ligne qu'elle empêche de bouger :
 *  - `budget_verrouille` : hors `elaboration`, la dotation a été votée (ou engagée). Un collectif seul la
 *    déplace — c'est ce qui protège le budget en fin d'exercice ;
 *  - `ligne_collective` : une ligne issue d'un collectif porte en `budget_initial` le montant du mouvement
 *    qui l'a créée ; l'écrire depuis les tâches contredirait le collectif ;
 *  - `ligne_documentee` (#159 ①.5c) : le montant vient du classeur arbitré à la main, pas de la
 *    programmation. Refusé tant que la ligne est marquée, écrasé seulement si l'appel pose `$forcer`
 *    — alors la marque est levée, la ligne étant désormais tenue pour suivie par les tâches ;
 *  - `ligne_engagee` : on ne fait jamais descendre une dotation sous son engagé, sous peine de disponible
 *    négatif ;
 *  - `aucune_porteuse` : un compte sans tâche garderait sa dotation — la règle ne supprime jamais un crédit.
 *
 * La clé de rapprochement est le CODE, jamais l'identifiant de nomenclature : `nomenclature_budgetaire`
 * porte une copie par exercice (#137), et deux lignes du même code dans le même budget sont refusées par
 * `LigneBudgetaire::interdireDoublonDeCode`.
 *
 * #159 ⑤.2 — ce que les portes empêchent d'écrire ne doit pas disparaître : `classerEcart()` rend les
 * trois chiffres de l'écart (résorbable avant vote / relevant d'un collectif après vote / justifié, plus
 * les AE sans ligne), et `alerterApresTache()` les dit au journal et à l'écran quand c'est le hook d'une
 * tâche qui les découvre.
 */
class ConcordanceLigneService
{
    /** Vrai pendant que la concordance écrit : autorise à poser des montants sur un budget adopté. */
    public static bool $enCours = false;

    /** #159 ⑤.2 — une seule alerte à l'écran par requête ; un import enregistre tâche par tâche. */
    public static bool $alerteVue = false;

    /** @var array<int, Budget|null> classeurs touchés, pour ne pas recharger la même fiche */
    protected array $budgetsVifs = [];

    /** Statuts du budget où la programmation peut encore écrire la dotation. */
    public const PORTES = ['elaboration'];

    /** Un franc : en dessous, la ligne est tenue pour conforme (mêmes marges que ConcordanceAeCpService). */
    public const TOLERANCE = 1.0;

    /** @var array<string, Collection<int, int>> code → identifiants, pour ne pas recharger la nomenclature */
    protected array $idsParCode = [];

    /** Identifiants de nomenclature vivants portant ce code, tous exercices confondus. */
    public function idsDeCode(string $code): Collection
    {
        return $this->idsParCode[$code] ??= NomenclatureBudgetaire::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('code', $code)
            ->pluck('id');
    }

    /** Le CODE de compte d'une nomenclature (robuste à la copie d'exercice). */
    public function codeDe(?int $nomenclatureId): ?string
    {
        if (!$nomenclatureId) {
            return null;
        }

        $code = NomenclatureBudgetaire::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereKey($nomenclatureId)
            ->value('code');

        return $code ? trim((string) $code) : null;
    }

    /** Tâches portant le compte pour l'exercice : sous-tâches + tâches liées directement. */
    public function porteuses(?int $exerciceId, string $code): Collection
    {
        $ids = $this->idsDeCode($code);
        if ($ids->isEmpty()) {
            return collect();
        }

        return Tache::withoutGlobalScope('exercice')
            ->porteusesBudget()
            ->whereNull('taches.deleted_at')
            ->when($exerciceId, fn($q) => $q->where('exercice_id', $exerciceId))
            ->whereIn('nomenclature_id', $ids)
            ->orderBy('id')
            ->get();
    }

    /** Lignes du budget portant ce code. */
    public function lignesDuCompte(Budget $budget, string $code): Collection
    {
        $ids = $this->idsDeCode($code);
        if ($ids->isEmpty()) {
            return collect();
        }

        return LigneBudgetaire::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->where('budget_id', $budget->id)
            ->whereIn('nomenclature_id', $ids)
            ->with('nomenclature')
            ->get();
    }

    /**
     * Réaligne les lignes d'un compte sur Σ AE de ses tâches.
     *
     * `$forcer` ne lève QUE la porte `ligne_documentee` : le statut du budget, l'originaire collectif et
     * l'engagé restent absolus — un bouton « écraser » n'autorise pas à toucher un budget voté.
     *
     * @return array{code:string,budget:int,statut:string,porteuses:int,lignes:int,dotations:float,
     *                  ae:float,cp:float,attendu:float,ecrites:list<array>,refusees:list<array>,conformes:int}
     */
    public function alignerCompte(Budget $budget, string $code, bool $appliquer = true, string $origine = 'tache', bool $forcer = false): array
    {
        $taches = $this->porteuses($budget->exercice_id, $code);
        $lignes = $this->lignesDuCompte($budget, $code);

        $rapport = [
            'code' => $code,
            'budget' => (int) $budget->id,
            'statut' => (string) $budget->statut,
            'porteuses' => $taches->count(),
            'lignes' => $lignes->count(),
            'dotations' => round((float) $lignes->sum('budget_initial'), 2),
            'ae' => round((float) $taches->sum('ae'), 2),
            'cp' => round((float) $taches->sum('cp'), 2),
            'attendu' => 0.0,
            'ecrites' => [],
            'refusees' => [],
            'conformes' => 0,
        ];

        if ($lignes->isEmpty()) {
            return $rapport;
        }

        $nouvelle = round($rapport['ae']);
        $rapport['attendu'] = $nouvelle;

        if ($taches->isEmpty()) {
            foreach ($lignes as $l) {
                $rapport['refusees'][] = $this->refus($l, $nouvelle, 'aucune_porteuse',
                    "aucune tâche porte le compte $code : la dotation est laissée telle quelle");
            }

            return $rapport;
        }

        if (!in_array($budget->statut, self::PORTES, true)) {
            foreach ($lignes as $l) {
                if (abs($nouvelle - (float) $l->budget_initial) < self::TOLERANCE) {
                    $rapport['conformes']++;
                    continue;
                }
                $rapport['refusees'][] = $this->refus($l, $nouvelle, 'budget_verrouille',
                    "le budget est « {$budget->statut} » : sa dotation a été votée, seul un collectif la déplace");
            }

            return $rapport;
        }

        foreach ($lignes as $l) {
            $avant = (float) $l->budget_initial;
            if (abs($nouvelle - $avant) < self::TOLERANCE) {
                $rapport['conformes']++;
                continue;
            }

            $documentee = (bool) $l->est_issue_document;

            if ($obstacle = $this->obstacle($l, $nouvelle, $forcer)) {
                $rapport['refusees'][] = $this->refus($l, $nouvelle, $obstacle[0], $obstacle[1]);
                continue;
            }

            if (!$appliquer) {
                $rapport['ecrites'][] = ['ligne' => (int) $l->id, 'code' => $code, 'simulation' => true,
                    'avant' => $avant, 'apres' => $nouvelle,
                    'document_ecrase' => $forcer && $documentee];
                continue;
            }

            // Écrire sous savepoint : une ligne refusée par `LigneBudgetaire::saving` (doublon de code,
            // validation de dotation) aborterait TOUTE la transaction PostgreSQL en cours (25P02) — or ce
            // service est appelé depuis le hook d'une tâche, elle-même dans la transaction d'un import.
            static::$enCours = true;
            try {
                DB::transaction(function () use ($l, $nouvelle, $forcer, $documentee) {
                    $l->budget_initial = $nouvelle;
                    if ($forcer && $documentee) {
                        $l->est_issue_document = false;
                    }
                    $l->save();   // LigneBudgetaire::saving recalcule budget_rectifie et les disponibles
                });
            } finally {
                static::$enCours = false;
            }

            $rapport['ecrites'][] = ['ligne' => (int) $l->id, 'code' => $code, 'simulation' => false,
                'avant' => $avant, 'apres' => (float) $l->fresh()->budget_initial,
                'rectifie_apres' => (float) $l->fresh()->budget_rectifie,
                'document_ecrase' => $forcer && $documentee];
        }

        if ($appliquer && $rapport['ecrites'] !== []) {
            // `budgets.budget_total` est une COLONNE, pas un calcul : la liste des budgets et la fiche
            // d'exercice lisaient la dotation d'avant la concordance tant que rien ne la recopiait.
            //
            // `$appliquer` au garde-fou : un aperçu (`alignerBudget(..., false)`) remplit AUSSI
            // `ecrites`, mais avec `'simulation' => true`. Recalculer et journaliser là aurait écrit une
            // ligne de journal à chaque ouverture du modal — lire ne doit jamais tracer.
            $budget->unsetRelation('lignesBudgetaires');
            $budget->recalculerTotaux();

            ActivityLog::logAction($budget, 'concordance_ligne', [
                'code' => $code,
                'budget' => $budget->code,
                'statut_budget' => $budget->statut,
                'somme_ae' => $rapport['ae'],
                'budget_total' => (float) $budget->fresh()->budget_total,
                'lignes' => array_map(fn($e) => "{$e['code']}#{$e['ligne']} " . number_format($e['avant'], 0, ',', ' ')
                    . '→' . number_format($e['apres'], 0, ',', ' ')
                    . (($e['document_ecrase'] ?? false) ? ' (document écrasé)' : ''), $rapport['ecrites']),
                'origine' => $origine,
            ]);
        }

        return $rapport;
    }

    /** Ce qui empêche d'écrire cette ligne, et la phrase qui le dit. */
    protected function obstacle(LigneBudgetaire $l, float $nouvelle, bool $forcer = false): ?array
    {
        if ($l->est_issue_collectif || $l->collectif_creation_id) {
            return ['ligne_collective', 'la ligne vient d\'un collectif (montant initial = montant du mouvement) : '
                . 'ses crédits ne viennent pas de la programmation'];
        }

        if ($l->est_issue_document && !$forcer) {
            return ['ligne_documentee', 'la dotation ' . number_format((float) $l->budget_initial, 0, ',', ' ')
                . ' FCFA vient du document d\'arbitrage, chiffrée à la main : l\'écraser jetterait une décision '
                . 'qu\'aucune tâche ne porte. Cocher « écraser », ou reporter le montant sur les tâches du compte'];
        }

        if ($nouvelle < (float) $l->engage) {
            return ['ligne_engagee', 'la ligne a déjà engagé ' . number_format((float) $l->engage, 0, ',', ' ')
                . ' FCFA : descendre sa dotation ouvrirait un disponible négatif'];
        }

        return null;
    }

    /** @return array{ligne:int,code:string,refus:string,avant:float,attendu:float,motif:string} */
    protected function refus(LigneBudgetaire $l, float $attendu, string $refus, string $motif): array
    {
        return ['ligne' => (int) $l->id, 'code' => (string) $l->nomenclature?->code, 'refus' => $refus,
            'avant' => (float) $l->budget_initial, 'attendu' => $attendu, 'motif' => $motif];
    }

    /**
     * Après l'écriture d'une tâche : réaligner le (ou les) compte(s) qu'elle porte. Le compte d'ORIGINE est
     * réaligné lui aussi — changer de compte retire des AE à l'ancien, sans quoi il resterait surdoté.
     *
     * @return list<array> un rapport par compte et budget touché
     */
    public function alignerApresTache(Tache $tache, string $origine = 'tache', bool $appliquer = true): array
    {
        if (static::$enCours || !$tache->estPorteuseBudget()) {
            return [];
        }

        $codes = collect([$this->codeDe($tache->nomenclature_id), $this->codeDe($tache->getOriginal('nomenclature_id'))])
            ->filter()
            ->unique();

        if ($codes->isEmpty()) {
            return [];
        }

        $budgets = Budget::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->where('exercice_id', $tache->exercice_id)
            ->orderBy('id')
            ->get();

        $rapports = [];
        foreach ($budgets as $budget) {
            foreach ($codes as $code) {
                $rapports[] = $this->alignerCompte($budget, $code, $appliquer, $origine);
            }
        }

        return $rapports;
    }

    /**
     * Tous les comptes d'un budget : ceux de ses lignes, plus ceux de ses tâches (un compte peut ne pas
     * encore avoir de ligne — le rapport le dit, il ne l'écrit pas).
     *
     * @return array{budget:int,statut:string,comptes:list<array>,codes_sans_ligne:list<string>,
     *                  ecrites:int,refusees:int,conformes:int,documentees:int,ecrasees:int}
     */
    public function alignerBudget(Budget $budget, bool $appliquer = true, string $origine = 'commande', bool $forcer = false): array
    {
        $codes = LigneBudgetaire::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->where('budget_id', $budget->id)
            ->with('nomenclature')
            ->get()
            ->map(fn($l) => trim((string) $l->nomenclature?->code))
            ->merge($this->codesPortes($budget))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $comptes = [];
        $sansLigne = [];
        foreach ($codes as $code) {
            $r = $this->alignerCompte($budget, $code, $appliquer, $origine, $forcer);
            $comptes[] = $r;
            if ($r['lignes'] === 0 && abs($r['ae']) >= self::TOLERANCE) {
                $sansLigne[] = $code;
            }
        }

        return [
            'budget' => (int) $budget->id,
            'statut' => (string) $budget->statut,
            'comptes' => $comptes,
            'codes_sans_ligne' => $sansLigne,
            'ecrites' => array_sum(array_map(fn($c) => count($c['ecrites']), $comptes)),
            'refusees' => array_sum(array_map(fn($c) => count($c['refusees']), $comptes)),
            'conformes' => array_sum(array_map(fn($c) => $c['conformes'], $comptes)),
            'documentees' => array_sum(array_map(
                fn($c) => count(array_filter($c['refusees'], fn($x) => $x['refus'] === 'ligne_documentee')),
                $comptes
            )),
            'ecrasees' => array_sum(array_map(
                fn($c) => count(array_filter($c['ecrites'], fn($x) => ($x['document_ecrase'] ?? false) === true)),
                $comptes
            )),
        ];
    }

    /**
     * #159 ⑤ — les lignes que l'aperçu du bouton doit montrer, une par ligne touchée ou refusée.
     *
     * La simulation (`$appliquer = false`) remplit déjà `ecrites` et `refusees` ; ce qui manque, c'est
     * le TRI et le MOT : un agent qui ouvre le modal doit lire en haut ce qui va bouger, et en bas ce
     * que la règle refuse. Le document arbitré à la main passe avant le refus de porte, parce qu'il est
     * écrasable par la case — le reste ne l'est pas.
     *
     * @param  array{comptes:list<array>}  $rapport
     * @return list<array{compte:string,ligne:int,dotation:float,attendu:float,ecart:float,sort:string,priorite:int}>
     */
    public function lignesApercu(array $rapport, bool $ecraser = false): array
    {
        $lignes = [];

        foreach ($rapport['comptes'] as $c) {
            foreach ($c['ecrites'] as $e) {
                $lignes[] = [
                    'compte' => (string) $e['code'], 'ligne' => (int) $e['ligne'],
                    'dotation' => (float) $e['avant'], 'attendu' => (float) $e['apres'],
                    'ecart' => (float) $e['apres'] - (float) $e['avant'],
                    'sort' => ($e['document_ecrase'] ?? false) ? 'document écrasé' : 'à écrire',
                    'priorite' => ($e['document_ecrase'] ?? false) ? 1 : 0,
                ];
            }

            foreach ($c['refusees'] as $x) {
                $documentee = $x['refus'] === 'ligne_documentee';
                $lignes[] = [
                    'compte' => (string) $x['code'], 'ligne' => (int) $x['ligne'],
                    'dotation' => (float) $x['avant'], 'attendu' => (float) $x['attendu'],
                    'ecart' => 0.0,
                    'sort' => match (true) {
                        $documentee && $ecraser => 'document écrasé',
                        $documentee => 'protégée (montant du document)',
                        default => 'refusée : ' . $x['refus'],
                    },
                    'priorite' => $documentee ? 1 : 2,
                ];
            }
        }

        usort($lignes, fn($a, $b) => $a['priorite'] <=> $b['priorite'] ?: strcmp($a['compte'], $b['compte']));

        return $lignes;
    }

    /** Les quatre colonnes à zéro — l'élément neutre de `fusionnerChiffres()`. */
    public function chiffresNuls(): array
    {
        return ['resorbable' => 0.0, 'collectif' => 0.0, 'justifie' => 0.0, 'sans_ligne' => 0.0, 'causes' => []];
    }

    /**
     * #159 ⑤.2 — les trois chiffres d'un compte : ce que la concordance écrit, ce qu'elle ne peut PAS
     * écrire parce que seul un collectif le déplace, et ce qu'elle laisse en place à dessein.
     *
     * La répartition suit la CAUSE du refus, jamais son montant : `budget_verrouille` dit « la dotation a
     * été votée » → collectif ; `ligne_collective`, `ligne_documentee`, `ligne_engagee`, `aucune_porteuse`
     * disent « l'écart est voulu » → justifié. Un compte portant des AE sans aucune ligne n'est dans
     * aucune des deux : c'est la mesure nouvelle, et le service ne crée jamais une ligne.
     *
     * @param  array{code:string,lignes:int,ae:float,ecrites:list<array>,refusees:list<array>}  $compte
     * @return array{resorbable:float,collectif:float,justifie:float,sans_ligne:float,causes:array<string,int>}
     */
    public function chiffresDuCompte(array $compte): array
    {
        $chiffres = $this->chiffresNuls();

        foreach ($compte['ecrites'] as $e) {
            $chiffres['resorbable'] += (float) $e['apres'] - (float) $e['avant'];
        }

        foreach ($compte['refusees'] as $x) {
            $delta = (float) $x['attendu'] - (float) $x['avant'];
            $cle = $x['refus'] === 'budget_verrouille' ? 'collectif' : 'justifie';
            $chiffres[$cle] += $delta;
            $chiffres['causes'][$x['refus']] = ($chiffres['causes'][$x['refus']] ?? 0) + 1;
        }

        if (($compte['lignes'] ?? 0) === 0 && abs((float) $compte['ae']) >= self::TOLERANCE) {
            $chiffres['sans_ligne'] += (float) $compte['ae'];
            $chiffres['causes']['aucune_ligne'] = 1;
        }

        return $chiffres;
    }

    /** Addition signée de deux jeux de chiffres : les montants se cumulent, les causes aussi. */
    public function fusionnerChiffres(array $a, array $b): array
    {
        $out = ['causes' => $a['causes']];
        foreach (['resorbable', 'collectif', 'justifie', 'sans_ligne'] as $cle) {
            $out[$cle] = (float) $a[$cle] + (float) $b[$cle];
        }
        foreach ($b['causes'] as $cause => $n) {
            $out['causes'][$cause] = ($out['causes'][$cause] ?? 0) + $n;
        }

        return $out;
    }

    /**
     * Le même classement pour un budget entier (retour d'`alignerBudget`), avec le total qui doit tomber
     * sur l'écart global : Σ AE des tâches porteuses − Σ des dotations.
     *
     * @param  array{comptes:list<array>}  $rapport
     */
    public function classerEcart(array $rapport): array
    {
        $chiffres = $this->chiffresNuls();
        foreach ($rapport['comptes'] as $c) {
            $chiffres = $this->fusionnerChiffres($chiffres, $this->chiffresDuCompte($c));
        }
        $chiffres['total'] = round($chiffres['resorbable'] + $chiffres['collectif']
            + $chiffres['justifie'] + $chiffres['sans_ligne']);

        return $chiffres;
    }

    /**
     * #159 ⑤.2 — le hook `Tache::saved` ne doit jamais être MUET. Écrire une tâche sur un classeur voté
     * est légitime (c'est exactement la mesure nouvelle) ; ce qui ne l'est pas, c'est que la ligne refuse
     * en silence et que l'agent budgétise sur un écart qu'il n'a jamais vu.
     *
     * Donc : une ligne de journal par classeur dont l'écart a bougé, et — une seule fois par requête, pour
     * qu'un import de 266 tâches n'empile pas 266 toasts — une notification qui nomme les trois chiffres.
     * Ici il n'est JAMAIS écrit de montant : la correction se joue ailleurs (collectif, ou bouton des
     * tâches tant que le classeur est en élaboration).
     *
     * @param  list<array>  $rapports  le retour plat d'`alignerApresTache` — un élément par compte touché
     * @return list<array{budget:int,statut:string,chiffres:array<string,mixed>}> une entrée par alerte levée
     */
    public function alerterApresTache(Tache $tache, array $rapports): array
    {
        $alertes = [];

        foreach ($rapports as $r) {
            $budget = $this->budgetVif((int) $r['budget']);
            if (! $budget) {
                continue;
            }

            $chiffres = $this->fusionnerChiffres(
                $alertes[$budget->id]['chiffres'] ?? $this->chiffresNuls(),
                $this->chiffresDuCompte($r)
            );
            $reste = abs($chiffres['collectif']) + abs($chiffres['justifie']) + abs($chiffres['sans_ligne']);

            if ($reste < self::TOLERANCE || $this->dejaJournalise($budget, $chiffres)) {
                $alertes[$budget->id] = ['budget' => (int) $budget->id, 'statut' => (string) $budget->statut,
                    'chiffres' => $chiffres, 'levee' => false];
                continue;
            }

            ActivityLog::logAction($budget, 'concordance_ecart', [
                'tache' => (string) $tache->code,
                'compte' => (string) $r['code'],
                'statut_budget' => (string) $budget->statut,
                'collectif' => round($chiffres['collectif']),
                'justifie' => round($chiffres['justifie']),
                'sans_ligne' => round($chiffres['sans_ligne']),
                'causes' => $chiffres['causes'],
            ]);

            $alertes[$budget->id] = ['budget' => (int) $budget->id, 'statut' => (string) $budget->statut,
                'chiffres' => $chiffres, 'levee' => true];
        }

        // `array_filter` seul ne suffit pas : une entrée « levée = false » est un tableau non vide, donc vrai.
        $alertee = array_values(array_filter($alertes, fn($a) => ($a['levee'] ?? false) === true));
        if ($alertee !== [] && ! app()->runningInConsole() && ! static::$alerteVue) {
            static::$alerteVue = true;
            $this->notifierEcart($tache, $alertee);
        }

        return $alertee;
    }

    /** Un toast par requête : `ListTaches` et les imports sauvent tâche par tâche. */
    protected function notifierEcart(Tache $tache, array $alertes): void
    {
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');

        $paragraphes = [];
        foreach ($alertes as $a) {
            $c = $a['chiffres'];
            $budget = $this->budgetVif((int) $a['budget']);

            $morceaux = [];
            if (abs($c['collectif']) >= self::TOLERANCE) {
                $morceaux[] = $f($c['collectif']) . ' F relèvent d\'un collectif (classeur « '
                    . $a['statut'] . ' » : sa dotation a été votée)';
            }
            if (abs($c['justifie']) >= self::TOLERANCE) {
                $morceaux[] = $f($c['justifie']) . ' F sont justifiés ('
                    . implode(', ', array_map(fn($cause, $n) => "$cause ×$n", array_keys($c['causes']), $c['causes']))
                    . ')';
            }
            if (abs($c['sans_ligne']) >= self::TOLERANCE) {
                $morceaux[] = $f($c['sans_ligne']) . ' F sont portés par des AE sans ligne d\'imputation — '
                    . 'une ligne à créer, la concordance n\'en crée jamais';
            }

            $paragraphes[] = 'Budget ' . $budget?->code . ' : ' . implode(' · ', $morceaux) . '.';
        }

        Notification::make()
            ->title('La programmation ne joint pas les lignes budgétaires')
            ->warning()->persistent()
            ->body('La tâche ' . $tache->code . ' est enregistrée, mais ' . implode(' ', $paragraphes)
                . ' Le budget initial d\'un classeur voté n\'est jamais écrasé : régularisez par un collectif, '
                . 'ou appliquez la programmation depuis la liste des tâches tant que le classeur est en élaboration.')
            ->send();
    }

    /** La dernière alerte de ce classeur dit-elle exactement les mêmes chiffres ? Alors rien de nouveau. */
    protected function dejaJournalise(Budget $budget, array $chiffres): bool
    {
        $d = $this->detailsDe(
            ActivityLog::query()
                ->where('event', 'concordance_ecart')
                ->where('subject_type', $budget->getMorphClass())
                ->where('subject_id', $budget->id)
                ->latest('id')
                ->value('properties')
        );

        return (float) ($d['collectif'] ?? 0.0) === round($chiffres['collectif'], 2)
            && (float) ($d['justifie'] ?? 0.0) === round($chiffres['justifie'], 2)
            && (float) ($d['sans_ligne'] ?? 0.0) === round($chiffres['sans_ligne'], 2);
    }

    /**
     * `properties` revient en chaîne depuis SQL nu, mais en COLLECTION hydratee depuis le modele de Spatie :
     * le meme lecteur doit accepter les deux, ou la comparaison croit ne rien avoir deja journalise.
     *
     * @return array<string, mixed>
     */
    protected function detailsDe(mixed $properties): array
    {
        if (is_string($properties) || is_object($properties)) {
            $properties = json_decode(json_encode($properties), true);
        }

        return (array) (is_array($properties) ? ($properties['details'] ?? []) : []);
    }

    /** Le classeur, hors du scope de l'exercice de travail — la concordance traverse l'exercice. */
    protected function budgetVif(int $id): ?Budget
    {
        // `??=` rechargerait sans fin un classeur supprimé : le nul doit être mémoire aussi.
        if (! array_key_exists($id, $this->budgetsVifs)) {
            $this->budgetsVifs[$id] = Budget::withoutGlobalScope('exercice')
                ->whereNull('deleted_at')->find($id);
        }

        return $this->budgetsVifs[$id];
    }

    /**
     * Les CODES de comptes portés par des tâches de l'exercice du budget — y compris ceux qui n'ont
     * encore aucune ligne : la commande doit les nommer plutôt que les taire.
     *
     * Pas de jointure : `porteusesBudget()` qualifie mal (`niveau`, `nomenclature_id`), et la table de
     * nomenclature porte les mêmes colonnes. La correspondance id → code se fait sur un seul pluck.
     *
     * @return Collection<int, string>
     */
    protected function codesPortes(Budget $budget): Collection
    {
        if (!$budget->exercice_id) {
            return collect();
        }

        $ids = Tache::withoutGlobalScope('exercice')
            ->porteusesBudget()
            ->whereNull('deleted_at')
            ->where('exercice_id', $budget->exercice_id)
            ->whereNotNull('nomenclature_id')
            ->pluck('nomenclature_id')
            ->unique();

        if ($ids->isEmpty()) {
            return collect();
        }

        return NomenclatureBudgetaire::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->pluck('code')
            ->map(fn($c) => trim((string) $c))
            ->filter()
            ->unique()
            ->values();
    }
}

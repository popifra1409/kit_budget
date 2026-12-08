<?php

namespace App\Services\Budget;

use App\Models\Budget;
use App\Models\CbmtLigne;
use App\Models\ClotureExercice;
use App\Models\ClotureLigne;
use App\Models\Exercice;
use App\Models\LignePrevisionRecette;
use App\Models\LigneBudgetaire;
use App\Models\PrevisionRecette;
use App\Models\TypeCbmt;
use App\Services\Programmation\TitreNomenclatureService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compte administratif d'un exercice (modèle standard) :
 *  1. présentation générale ;
 *  2. exécution des recettes (par titre, par ligne) ;
 *  3. exécution des dépenses (par titre, par sous-programme, par ligne) ;
 *  4. résultat de l'exercice ;
 *  5. annexes : états et taux de clôture, mouvements de crédits, collectifs, reports et annulations ;
 *  6. la grille « Annexe 11 : format du compte administratif » (annexe11), seule trame des exports.
 * Réutilise les calculs existants (situation de clôture, états de clôture, mouvements) : mêmes chiffres partout.
 */
class CompteAdministratifService
{
    /**
     * Rangs de l'Annexe 11 et titres SIGB qui les alimentent. Le tableau n'a que trois familles de
     * recettes (le SIGB en a quatre : dotations et autres recettes tombent dans « Autres produits »)
     * et cinq familles de dépenses (le SIGB en a six : la dette, titre 1, est fondue dans « Autres
     * dép. de fonctionnement »). Seules les lignes sans titre restent hors grille.
     */
    public const RANGS_RECETTES = [
        'Fiscales' => [1],
        'Taxes/redevances' => [2],
        'Autres produits' => [3, 4],
    ];

    public const RANGS_DEPENSES = [
        'Personnel' => [2],
        'Biens et services' => [3],
        'Transfert/subvention' => [4],
        // Le tableau n'a pas de rang pour les charges financières de la dette (titre 1) : elles sont
        // fondues dans « Autres dép. de fonctionnement » pour que le total raccroche au budget.
        'Autres dép. de fonctionnement' => [6, 1],
        'Investissement' => [5],
    ];

    /** En-têtes de la trame, dans l'ordre des colonnes : les deux exports les lisent ici. */
    public const COLONNES_RECETTES = ['previsions', 'emission_titres', 'prises_en_charge', 'encaissement'];
    public const COLONNES_DEPENSES = ['credits', 'consommation_ae', 'liquidation', 'ordonnancement', 'prises_en_charge', 'payement'];

    public const EN_TETES_RECETTES = [
        'previsions' => 'Prévisions budgétaires',
        'emission_titres' => 'Émission des titres',
        'prises_en_charge' => 'Prises en charge',
        'encaissement' => 'Encaissement',
    ];

    public const EN_TETES_DEPENSES = [
        'credits' => 'Crédits disponibles',
        'consommation_ae' => 'Consommation des AE',
        'liquidation' => 'Liquidation',
        'ordonnancement' => 'Ordonnancement',
        'prises_en_charge' => 'Prises en charge',
        'payement' => 'Payement',
    ];

    public function __construct(
        protected ClotureExerciceService $cloture,
        protected EtatsClotureService $etats,
        protected EtatMouvementsCreditsService $mouvements,
        protected MouvementCreditService $mouvementCredit,
        protected TitreNomenclatureService $titres,
    ) {}

    public function construire(Exercice $exercice, Budget $budget): array
    {
        $depenses = $this->depenses($exercice, $budget);
        $acRegistre = $this->encaissementsAc($exercice);
        $recettes = $this->recettes($exercice, $acRegistre);

        $totD = $this->totaux($depenses, ['initial', 'collectifs', 'virements', 'definitif', 'engage', 'liquide', 'ordonnance', 'paye', 'reste_a_payer', 'report', 'annule']);
        $totR = $this->totaux($recettes, ['initial', 'collectifs', 'definitif', 'attendu', 'recouvre', 'rar', 'encaisse_ac']);

        $restesAPayer = $totD['reste_a_payer'];
        $resultatCaisse = $totR['recouvre'] - $totD['paye'];

        $taux = [
            'execution_recettes' => $totR['definitif'] > 0 ? round($totR['recouvre'] / $totR['definitif'] * 100, 2) : null,
            'engagement'         => $totD['definitif'] > 0 ? round($totD['engage'] / $totD['definitif'] * 100, 2) : null,
            'paiement'           => $totD['definitif'] > 0 ? round($totD['paye'] / $totD['definitif'] * 100, 2) : null,
        ];

        return [
            'exercice' => $exercice,
            'budget'   => $budget,
            'cloture'  => ClotureExercice::where('exercice_id', $exercice->id)->where('budget_id', $budget->id)->first(),
            'recettes' => [
                'lignes'   => $recettes,
                'parTitre' => $this->parCle(
                    $recettes,
                    'titre',
                    fn($t) => $t ? "Titre {$t} — " . (TypeCbmt::libelles('ressource')[$t] ?? '') : 'Sans titre',
                    ['initial', 'collectifs', 'definitif', 'attendu', 'recouvre', 'rar']
                ),
                'totaux'   => $totR,
            ],
            'depenses' => [
                'lignes'   => $depenses,
                'parTitre' => $this->parCle(
                    $depenses,
                    'titre',
                    fn($t) => $t ? "Titre {$t} — " . (TypeCbmt::libelles('depense')[$t] ?? '') : 'Sans titre',
                    ['initial', 'collectifs', 'virements', 'definitif', 'engage', 'liquide', 'ordonnance', 'paye', 'reste_a_payer', 'report', 'annule']
                ),
                'parSousProgramme' => $this->parCle(
                    $depenses,
                    'sous_programme',
                    fn($sp) => $sp ?: 'Sous-programme non déterminé',
                    ['definitif', 'engage', 'paye', 'reste_a_payer', 'report', 'annule']
                ),
                'totaux'   => $totD,
            ],
            'taux' => $taux,
            'annexe11' => $this->annexe11($exercice, $recettes, $depenses, $acRegistre, $totR, $totD, $taux),
            'resultat' => [
                'recettes_recouvrees' => $totR['recouvre'],
                'depenses_payees'     => $totD['paye'],
                'resultat_caisse'     => $resultatCaisse,
                'restes_a_recouvrer'  => $totR['rar'],
                'restes_a_payer'      => $restesAPayer,
                'resultat_corrige'    => $resultatCaisse + $totR['rar'] - $restesAPayer,
            ],
            'annexes' => [
                'etats'      => $this->etats->calculer($exercice, $budget),
                'mouvements' => $this->mouvements->construire($budget, null, null, true, null, true),
            ],
        ];
    }

    /** Exécution des dépenses, ligne par ligne. */
    protected function depenses(Exercice $exercice, Budget $budget): Collection
    {
        $cloture = ClotureExercice::where('exercice_id', $exercice->id)->where('budget_id', $budget->id)->first();
        $lignesCloture = $cloture ? ClotureLigne::where('cloture_exercice_id', $cloture->id)->get()->keyBy('ligne_budgetaire_id') : collect();

        return LigneBudgetaire::withoutGlobalScope('exercice')
            ->where('budget_id', $budget->id)
            ->with(['nomenclature', 'budget'])
            ->get()
            ->map(function (LigneBudgetaire $l) use ($lignesCloture) {
                $s = $this->cloture->situation($l);
                $initial = (float) $l->budget_initial;
                $virements = (float) ($l->virements_entrants ?? 0) - (float) ($l->virements_sortants ?? 0);
                $definitif = $s['dotation'];
                $c = $lignesCloture->get($l->id);
                $report = (float) ($c?->report_retenu ?? 0);

                return [
                    'code'           => $l->nomenclature?->code,
                    'libelle'        => $l->nomenclature?->libelle,
                    'titre'          => $this->titres->titreDe($l->nomenclature),
                    'sous_programme' => ($sp = $this->mouvementCredit->sousProgrammeDe($l)) ? "{$sp->code} — {$sp->libelle}" : null,
                    'initial'        => $initial,
                    'virements'      => $virements,
                    'collectifs'     => round($definitif - $initial - $virements, 2),
                    'definitif'      => $definitif,
                    'engage'         => $s['engage'],
                    'liquide'        => $s['liquide'],
                    'ordonnance'     => $s['ordonnance'],
                    'paye'           => $s['paye'],
                    'reste_a_payer'  => max(0, $s['ordonnance'] - $s['paye']),
                    'report'         => $report,
                    'annule'         => $c ? (float) $c->annule : max(0, $definitif - $s['paye'] - $report),
                ];
            })
            ->filter(fn($l) => $l['definitif'] != 0 || $l['engage'] != 0 || $l['paye'] != 0)
            ->sortBy('code')->values();
    }

    /** Exécution des recettes, ligne par ligne. */
    protected function recettes(Exercice $exercice, array $acRegistre): Collection
    {
        $prevision = $acRegistre['prevision'];

        if (!$prevision) {
            return collect();
        }

        // Attendu (constaté) par ligne : Σ montant_constate des recettes réelles
        $attendus = DB::table('recettes_reelles as r')
            ->join('previsions_recettes_mensuelles as m', 'm.id', '=', 'r.prevision_recette_mensuelle_id')
            ->whereNull('r.deleted_at')->where('r.statut', '!=', 'prevue')
            ->groupBy('m.ligne_prevision_recette_id')
            ->selectRaw('m.ligne_prevision_recette_id as ligne, SUM(CAST(COALESCE(r.montant_constate, r.montant) AS FLOAT)) as attendu, SUM(CAST(r.montant AS FLOAT)) as recouvre')
            ->get()->keyBy('ligne');

        return LignePrevisionRecette::where('prevision_recette_id', $prevision->id)->get()
            ->map(function ($l) use ($attendus, $acRegistre) {
                $initial = (float) $l->montant_prevu_initial;
                $definitif = $l->getMontantRectifieReel();
                $a = $attendus->get($l->id);
                $recouvre = (float) ($a->recouvre ?? $l->montant_recouvre);
                $attendu = (float) ($a->attendu ?? $recouvre);

                return [
                    'code' => $l->code_nomenclature,
                    'libelle' => $l->libelle_nomenclature,
                    'titre' => $this->titres->titrePropose($l->code_nomenclature, 'recette'),
                    'initial' => $initial,
                    'collectifs' => round($definitif - $initial, 2),
                    'definitif' => $definitif,
                    'attendu' => $attendu,
                    'recouvre' => $recouvre,
                    'rar' => max(0, $attendu - $recouvre),
                    'encaisse_ac' => $acRegistre['disponible'] ? round((float) ($acRegistre['par_ligne'][$l->id]->montant ?? 0), 2) : null,
                ];
            })
            ->filter(fn($l) => $l['definitif'] != 0 || $l['recouvre'] != 0 || $l['encaisse_ac'] != 0)
            ->sortBy('code')->values();
    }

    protected function totaux(Collection $lignes, array $colonnes): array
    {
        // Une colonne muette sur toutes les lignes reste vide : la somme de « null » ne doit pas se
        // lire comme un 0 mesuré, sinon l'Annexe 11 et ses feuilles de travail se contredisent.
        return collect($colonnes)->mapWithKeys(function ($c) use ($lignes) {
            $renseignees = $lignes->pluck($c)->reject(fn($x) => $x === null);

            return [$c => $renseignees->isEmpty() ? null : round((float) $renseignees->sum(), 2)];
        })->all();
    }

    /** Prévision de recettes que le compte administratif lit pour l'exercice (adoptée de préférence). */
    protected function previsionRetenue(Exercice $exercice): ?PrevisionRecette
    {
        return PrevisionRecette::withoutGlobalScope('exercice')->where('exercice_id', $exercice->id)
            ->where('statut', '!=', 'elaboration')->orderByRaw("CASE WHEN statut = 'adopte' THEN 0 ELSE 1 END")
            ->latest('id')->first();
    }

    /**
     * Encaissements portés au registre de l'Agent Comptable, par ligne de prévision.
     * `disponible` est faux quand la colonne n'existe pas encore (parc non migré) ou que rien n'y est
     * saisi : la colonne « Encaissement » de l'Annexe 11 reste alors vide, au lieu de rendre un 0
     * qui dirait « rien n'a été encaissé » alors que le registre est simplement muet.
     */
    protected function encaissementsAc(Exercice $exercice): array
    {
        $prevision = $this->previsionRetenue($exercice);
        $parLigne = collect();

        if ($prevision && Schema::hasColumn('previsions_recettes_mensuelles', 'montant_percu_ac')) {
            $parLigne = DB::table('previsions_recettes_mensuelles')
                ->where('exercice_id', $exercice->id)->whereNull('deleted_at')->whereNotNull('montant_percu_ac')
                ->whereIn('ligne_prevision_recette_id', function ($q) use ($prevision) {
                    $q->select('id')->from('lignes_previsions_recettes')
                        ->where('prevision_recette_id', $prevision->id)->whereNull('deleted_at');
                })
                ->groupBy('ligne_prevision_recette_id')
                ->selectRaw('ligne_prevision_recette_id as ligne, SUM(montant_percu_ac) as montant')
                ->get()->keyBy('ligne');
        }

        return ['prevision' => $prevision, 'disponible' => $parLigne->isNotEmpty(), 'par_ligne' => $parLigne];
    }

    /**
     * Grille « Annexe 11 : format du compte administratif » — la trame unique des exports PDF et Excel.
     * Une cellule rendue null s'affiche VIDE : c'est le cas quand aucun document ne tombe dans ce rang,
     * quand la colonne n'a pas de source au SIGB (les deux « Prises en charge », la Liquidation faute de
     * pièces) ou quand le registre de l'AC n'est pas alimenté. Un 0 affiché ici est un 0 mesuré.
     */
    protected function annexe11(Exercice $exercice, Collection $recettes, Collection $depenses, array $acRegistre, array $totR, array $totD, array $taux): array
    {
        $liquidation = DB::table('liquidations')->where('exercice_id', $exercice->id)->whereNull('deleted_at')->exists();

        $rangsR = [];
        foreach (self::RANGS_RECETTES as $libelle => $cibles) {
            $rangsR[] = $this->rangRecette($libelle, $this->auRang($recettes, $cibles), $acRegistre['disponible']);
        }
        $totauxR = $this->totalDesRangs($rangsR, self::COLONNES_RECETTES);
        $rangsR[] = ['libelle' => 'Total'] + $totauxR;

        $rangsD = [];
        foreach (self::RANGS_DEPENSES as $libelle => $cibles) {
            $rangsD[] = $this->rangDepense($libelle, $this->auRang($depenses, $cibles), $liquidation);

            // Le tableau interrompt le fonctionnement par un total avant la ligne investissement.
            if ($libelle === 'Autres dép. de fonctionnement') {
                $rangsD[] = ['libelle' => 'Total'] + $this->totalDesRangs($rangsD, self::COLONNES_DEPENSES);
            }
        }
        $totauxD = $this->totalDesRangs($rangsD, self::COLONNES_DEPENSES);
        $rangsD[] = ['libelle' => 'Total'] + $totauxD;

        $encaisse = $totauxR['encaissement'];
        $paye = $totauxD['payement'];

        return [
            'recettes' => ['rangs' => $rangsR, 'total' => $totauxR],
            'depenses' => ['rangs' => $rangsD, 'total' => $totauxD],
            'resultat' => [
                'recettes_encaissees' => $encaisse,
                'depenses_payees' => $paye,
                'R' => $encaisse === null || $paye === null ? null : round($encaisse - $paye, 2),
            ],
            'hors_grille' => [
                'recettes' => $this->parCle(
                    $recettes->reject(fn($l) => in_array($l['titre'], array_merge(...array_values(self::RANGS_RECETTES)), true)),
                    'titre',
                    fn($t) => $t ? "Titre {$t} — " . (TypeCbmt::libelles('ressource')[$t] ?? '') : 'Sans titre',
                    ['definitif', 'attendu', 'recouvre', 'encaisse_ac']
                ),
                'depenses' => $this->parCle(
                    $depenses->reject(fn($l) => in_array($l['titre'], array_merge(...array_values(self::RANGS_DEPENSES)), true)),
                    'titre',
                    fn($t) => $t ? "Titre {$t} — " . (TypeCbmt::libelles('depense')[$t] ?? '') : 'Sans titre',
                    ['definitif', 'engage', 'paye', 'reste_a_payer']
                ),
            ],
            'informations' => [
                'recettes' => [
                    ['libelle' => 'Restes à recouvrer', 'montant' => $totR['rar']],
                    ['libelle' => "Taux de recouvrement d'après le registre de l'AC", 'taux' => $encaisse !== null && $totauxR['previsions'] > 0 ? round($encaisse / $totauxR['previsions'] * 100, 2) : null],
                    ['libelle' => 'Admissions en non valeur', 'montant' => null],
                ],
                'depenses' => [
                    ['libelle' => 'Autorisations d\'engagement consommées', 'montant' => $totD['engage']],
                    ['libelle' => 'Reste à payer', 'montant' => $totD['reste_a_payer']],
                    ['libelle' => 'Crédits reportés', 'montant' => $totD['report']],
                    // Rien n'est laissé vide par défaut : l'annulé = définitif − payé − report n'est pas
                    // une pièce du SIGB, c'est une soustraction. Sans clôture arrêtée, la ligne reste vide.
                    ['libelle' => 'Crédits annulés', 'montant' => null],
                ],
            ],
        ];
    }

    /** Lignes d'une exécution qui tombent dans un rang de l'Annexe 11. */
    protected function auRang(Collection $lignes, array $titresCibles): Collection
    {
        return $lignes->filter(fn($l) => in_array($l['titre'], $titresCibles, true));
    }

    /** Cellule de la grille : null = vide (rang sans ligne ou source absente), sinon montant mesuré. */
    protected function cellule(Collection $rang, string $colonne, bool $sourceDisponible): ?float
    {
        return $rang->isEmpty() || !$sourceDisponible ? null : round((float) $rang->sum($colonne), 2);
    }

    protected function rangRecette(string $libelle, Collection $rang, bool $acDisponible): array
    {
        return [
            'libelle' => $libelle,
            'previsions' => $this->cellule($rang, 'definitif', true),
            'emission_titres' => $this->cellule($rang, 'attendu', true),
            'prises_en_charge' => null,
            'encaissement' => $this->cellule($rang, 'encaisse_ac', $acDisponible),
        ];
    }

    protected function rangDepense(string $libelle, Collection $rang, bool $liquidation): array
    {
        return [
            'libelle' => $libelle,
            'credits' => $this->cellule($rang, 'definitif', true),
            'consommation_ae' => $this->cellule($rang, 'engage', true),
            'liquidation' => $this->cellule($rang, 'liquide', $liquidation),
            'ordonnancement' => $this->cellule($rang, 'ordonnance', true),
            'prises_en_charge' => null,
            'payement' => $this->cellule($rang, 'paye', true),
        ];
    }

    /** Total d'une série de rangs : une colonne restée vide partout le reste ; les lignes « Total » ne se comptent pas deux fois. */
    protected function totalDesRangs(array $rangs, array $colonnes): array
    {
        $data = array_values(array_filter($rangs, fn($r) => ($r['libelle'] ?? null) !== 'Total'));

        return collect($colonnes)->mapWithKeys(function ($c) use ($data) {
            $v = array_values(array_filter(array_map(fn($r) => $r[$c] ?? null, $data), fn($x) => $x !== null));

            return [$c => $v ? round(array_sum($v), 2) : null];
        })->all();
    }

    protected function parCle(Collection $lignes, string $cle, callable $libelle, array $colonnes): Collection
    {
        return $lignes->groupBy(fn($l) => $l[$cle] ?? 0)->sortKeys()
            ->map(fn($g, $k) => ['libelle' => $libelle($k ?: null)] + $this->totaux($g, $colonnes))
            ->values();
    }
}

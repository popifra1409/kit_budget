<?php
// app/Services/Programmation/CdmtProgrammationService.php

namespace App\Services\Programmation;

use App\Models\ActivityLog;
use App\Models\CbmtExercice;
use App\Models\CdmtExercice;
use App\Models\CdmtLigne;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use App\Models\NomenclatureBudgetaire;
use App\Models\SousProgrammeEp;
use App\Models\Tache;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Données de la grille de programmation du CDMT (#135, classeur « Tableau de programmation CDMT
 * 2027-2029 ») : arbre Sous-programme → Action → Activité → Tâche, rappel de l'année N, saisie de
 * N+1..N+3 et contrôles.
 *
 * Règles retenues avec le métier :
 *  - **N vient des tâches** : le rappel AE/CP se lit sur les tâches porteuses de l'exercice N
 *    (Module 01), pas sur les lignes budgétaires — les deux grains diffèrent (266 tâches / 222
 *    comptes contre 157 lignes de collectif) et ne se recouvrent pas ;
 *  - **le collectif est un contrôle, pas une source** : l'écart par compte et l'écart global sont
 *    affichés, jamais opposés à la saisie ;
 *  - **LR/MN est un montant** : la part de mesure nouvelle de chaque année, pas un drapeau ;
 *  - **le pivot est le `CdmtExercice`** de l'année N. `construire()` ne crée rien : le document
 *    manqueur est créé par `enregistrer()`, sous le même garde-fou que les montants.
 */
class CdmtProgrammationService
{
    /** Sens des trois années projetées : AE, CP, et part de mesure nouvelle (LR/MN). */
    public const SENS = ['ae' => 'AE', 'cp' => 'CP', 'mn' => 'LR/MN'];

    /** Horizon de la programmation : N+1, N+2, N+3. */
    public const HORIZON = [1, 2, 3];

    public function __construct(
        protected GenerationCdmtService $generation,
        protected TitreNomenclatureService $titres,
    ) {}

    /** Les neuf colonnes saisissables, dans l'ordre du classeur : AE · CP · LR/MN par année. */
    public static function colonnes(): array
    {
        $colonnes = [];
        foreach (self::HORIZON as $d) {
            foreach (array_keys(self::SENS) as $sens) {
                $colonnes[] = "n_plus_{$d}_{$sens}";
            }
        }

        return $colonnes;
    }

    // ═════════════════════════════════════════════════════════
    // LECTURE
    // ═════════════════════════════════════════════════════════

    /**
     * Année N proposées au sélecteur : les exercices qui portent des tâches à programmer,
     * l'exercice actif compris (la grille ne doit jamais s'ouvrir sur un sélecteur vide).
     *
     * @return list<array{exercice_id:int, annee:int, statut:string, avec_cdmt:bool}>
     */
    public function anneesDisponibles(): array
    {
        $avecCdmt = $this->cdmtParAnnee();

        $ids = Tache::withoutGlobalScope('exercice')
            ->porteusesBudget()->whereNotNull('nomenclature_id')
            ->distinct()->orderBy('exercice_id')->pluck('exercice_id')->map(fn($v) => (int) $v)->all();

        $ids[] = (int) (Exercice::where('actif', true)->value('id') ?? 0);

        return Exercice::whereIn('id', array_unique(array_filter($ids)))
            ->orderByDesc('annee')->get(['id', 'annee', 'statut'])
            ->map(fn(Exercice $e) => [
                'exercice_id' => (int) $e->id,
                'annee'       => (int) $e->annee,
                'statut'      => (string) $e->statut,
                'avec_cdmt'   => isset($avecCdmt[(int) $e->annee]),
            ])->values()->all();
    }

    /** Exercice de l'année demandée, ou exercice actif à défaut. */
    public function exercicePour(?int $annee = null): ?Exercice
    {
        if ($annee) {
            return Exercice::where('annee', $annee)->latest('id')->first();
        }

        return Exercice::where('actif', true)->first() ?? Exercice::orderByDesc('annee')->first();
    }

    /**
     * CDMT de l'année N — **lecture seule** : jamais créé ici, sinon afficher la grille écrirait en
     * base. La version finale est préférée à la version initiale.
     */
    public function cdmtPour(?int $annee = null): ?CdmtExercice
    {
        $annee ??= $this->exercicePour()?->annee;

        return $annee ? ($this->cdmtParAnnee()[(int) $annee] ?? null) : null;
    }

    /** @return array<int, CdmtExercice> année de référence => document retenu */
    protected function cdmtParAnnee(): array
    {
        $parAnnee = [];

        foreach (CdmtExercice::with('cbmtExercice.exerciceReference')->orderBy('id')->get() as $cdmt) {
            $annee = $cdmt->cbmtExercice?->exerciceReference?->annee;
            if (!$annee) {
                continue;
            }
            $annee = (int) $annee;

            if (!isset($parAnnee[$annee]) || $cdmt->version === 'final') {
                $parAnnee[$annee] = $cdmt;
            }
        }

        return $parAnnee;
    }

    /**
     * Tout ce que la grille affiche : l'arbre, ses sous-totaux, le contrôle collectif, le plafond
     * du CBMT et les défauts de rattachement.
     *
     * @return array{
     *   annee:?int, exercice:?array, cdmt:?array, cbmt:?array, sous_programmes:list, lignes_libres:list,
     *   totaux:array, collectif:array, plafond:array, defauts:list
     * }
     */
    public function construire(?int $annee = null): array
    {
        $exercice = $this->exercicePour($annee);

        if (!$exercice) {
            return [
                'annee' => $annee, 'exercice' => null, 'cdmt' => null, 'cbmt' => null,
                'sous_programmes' => [], 'lignes_libres' => [], 'totaux' => static::vides(),
                'collectif' => [
                    'total_collectif' => 0.0, 'total_prevu' => 0.0, 'ecart' => 0.0,
                    'codes' => [], 'sans_collectif' => [], 'sans_tache' => [], 'annee' => $annee,
                ],
                'plafond' => [],
                'defauts' => [[
                    'cle' => 'exercice_absent', 'nb' => 0,
                    'message' => $annee
                        ? "Aucun exercice $annee : la grille ne peut rappeler aucune année de référence."
                        : 'Aucun exercice : ouvrez la grille en choisissant l\'année de référence (N).',
                ]],
            ];
        }

        $annee = (int) $exercice->annee;
        $carte = $this->generation->carteSousProgrammes((int) $exercice->id);
        $cdmt = $this->cdmtPour($annee);
        $cbmt = $cdmt?->cbmtExercice ?? $this->cbmtPour($annee);

        $taches = $this->tachesPorteuses((int) $exercice->id);
        $collectif = $this->collectifParCode((int) $exercice->id);
        $sps = SousProgrammeEp::query()->get(['id', 'code', 'libelle'])->keyBy('id');

        [$trouvees, $libres, $enCorbeille] = $this->lignesDuDocument($cdmt);

        $lignes = $this->lignes($taches, $trouvees, $enCorbeille, $carte, $sps, $annee);
        $totaux = static::cumuls($lignes);

        return [
            'annee' => $annee,
            'exercice' => ['id' => (int) $exercice->id, 'annee' => $annee, 'statut' => (string) $exercice->statut],
            'cdmt' => $cdmt ? [
                'id' => (int) $cdmt->id, 'numero' => (string) $cdmt->numero,
                'version' => (string) $cdmt->version, 'statut' => (string) $cdmt->statut,
                'modifiable' => $cdmt->estModifiable(),
            ] : null,
            'cbmt' => $cbmt ? ['id' => (int) $cbmt->id, 'numero' => (string) $cbmt->numero] : null,
            'sous_programmes' => $this->plie($lignes),
            'lignes_libres' => $libres->map(fn(CdmtLigne $l) => $this->rangeeDeLigne($l, $annee))->values()->all(),
            'totaux' => $totaux,
            'collectif' => $this->controleCollectif($taches, $collectif, $annee),
            'plafond' => $this->plafond($cbmt, $totaux),
            'defauts' => $this->defauts($annee, $cdmt, $cbmt, $lignes, $enCorbeille, $libres),
        ];
    }

    /** Tâches porteuses de l'exercice (sous-tâches + tâches liées directement), compte et parents chargés. */
    public function tachesPorteuses(int $exerciceId): Collection
    {
        // `withoutGlobalScope('exercice')` sur chaque relation : `actions`, `activites`, `taches` et
        // la nomenclature portent la portée d'exercice de la session. Sans elle, une grille ouverte
        // sur 2026 depuis une session restée en 2027 ne rend plus ni compte, ni titre, ni libellé.
        return Tache::withoutGlobalScope('exercice')
            ->where('exercice_id', $exerciceId)
            ->porteusesBudget()
            ->whereNotNull('nomenclature_id')
            ->with([
                'nomenclature' => fn($q) => $q->withoutGlobalScope('exercice'),
                'parent' => fn($q) => $q->withoutGlobalScope('exercice'),
                'service',
                'activite' => fn($q) => $q->withoutGlobalScope('exercice')
                    ->with(['action' => fn($a) => $a->withoutGlobalScope('exercice')]),
            ])
            ->orderBy('code')
            ->get();
    }

    /** @return array{0:Collection,1:Collection,2:Collection} lignes par tâche, lignes hors tâche, id des lignes à la corbeille */
    protected function lignesDuDocument(?CdmtExercice $cdmt): array
    {
        if (!$cdmt) {
            return [collect(), collect(), collect()];
        }

        return [
            $cdmt->lignes()->whereNotNull('tache_id')->get()->keyBy('tache_id'),
            $cdmt->lignes()->whereNull('tache_id')->orderBy('ordre')->orderBy('code')->get(),
            CdmtLigne::onlyTrashed()->where('cdmt_exercice_id', $cdmt->id)
                ->whereNotNull('tache_id')->pluck('id', 'tache_id'),
        ];
    }

    /** CBMT dont l'exercice de référence est l'année donnée. */
    public function cbmtPour(int $annee): ?CbmtExercice
    {
        return CbmtExercice::whereHas('exerciceReference', fn($q) => $q->where('annee', $annee))
            ->latest('id')->first();
    }

    /**
     * Collectif de l'exercice agrégé PAR CODE (`budget_rectifie`, à défaut `budget_initial`) :
     * deux lignes de nomenclature portant le même compte ne partagent pas le montant de l'état.
     *
     * @return array<string, array{libelle:string, montant:float}>
     */
    public function collectifParCode(int $exerciceId): array
    {
        $lignes = LigneBudgetaire::query()
            ->whereHas('budget', fn($q) => $q->withoutGlobalScope('exercice')->where('exercice_id', $exerciceId))
            ->selectRaw('nomenclature_id, coalesce(sum(coalesce(budget_rectifie, budget_initial, 0)), 0) montant')
            ->groupBy('nomenclature_id')
            ->get();

        $comptes = NomenclatureBudgetaire::query()
            ->withoutGlobalScope('exercice')
            ->whereIn('id', $lignes->pluck('nomenclature_id')->filter()->all())
            ->get(['id', 'code', 'libelle'])->keyBy('id');

        $parCode = [];
        foreach ($lignes as $ligne) {
            $compte = $comptes->get($ligne->nomenclature_id);
            $code = trim((string) ($compte?->code ?? ''));
            if ($code === '') {
                continue;
            }

            $parCode[$code]['libelle'] ??= (string) $compte->libelle;
            $parCode[$code]['montant'] = ($parCode[$code]['montant'] ?? 0.0) + (float) $ligne->montant;
        }

        ksort($parCode);

        return $parCode;
    }

    // ═════════════════════════════════════════════════════════
    // MISE EN FORME DE L'ARBRE
    // ═════════════════════════════════════════════════════════

    /**
     * Lignes plates de la grille : une par tâche porteuse, chacune portant ses clés de niveau.
     * Une tâche sans ligne enregistrée au document arrive quand même : c'est elle qui rappelle N,
     * et son enregistrement créera la ligne.
     *
     * @return list<array>
     */
    protected function lignes(Collection $taches, Collection $trouvees, Collection $enCorbeille, array $carte, Collection $sps, int $annee): array
    {
        $lignes = [];

        foreach ($taches as $tache) {
            $action = $tache->activite?->action;
            $activite = $tache->activite;
            $spId = $this->generation->sousProgrammeDe($action, $carte);
            $sp = $spId ? $sps->get($spId) : null;

            $lignes[] = $this->rangeeDeTache(
                $tache,
                $trouvees->get($tache->id),
                $enCorbeille->has($tache->id),
                $annee
            ) + ['niveau' => [
                'sp' => $sp ? ['id' => (int) $sp->id, 'code' => (string) $sp->code, 'libelle' => (string) $sp->libelle] : null,
                'action' => $action ? ['id' => (int) $action->id, 'code' => (string) $action->code, 'libelle' => (string) $action->libelle] : null,
                'activite' => $activite ? ['id' => (int) $activite->id, 'code' => (string) $activite->code, 'libelle' => (string) $activite->libelle] : null,
            ]];
        }

        return $lignes;
    }

    /** Une ligne de la grille pour une tâche : rappel N venu des tâches, cellules lues au document. */
    protected function rangeeDeTache(Tache $tache, ?CdmtLigne $ligne, bool $reliquat, int $annee): array
    {
        $titre = $ligne?->titre ?? $this->titres->titreDe($tache->nomenclature);
        $libelle = $ligne?->libelle
            ?: trim(($tache->parent?->libelle ? $tache->parent->libelle . ' — ' : '') . $tache->libelle);

        return $this->rangee([
            'frappe' => 't:' . (int) $tache->id,
            'tache_id' => (int) $tache->id,
            'ligne_id' => $ligne?->id,
            'code' => (string) ($ligne?->code ?: ($tache->nomenclature?->code ?? '')),
            'libelle' => $libelle,
            'service' => $tache->service?->nom,
            'titre' => $titre,
            'nature' => $ligne?->nature,
            'maturite' => $ligne?->maturite,
            'est_investissement' => (bool) ($ligne?->est_investissement ?? $titre === 5),
            'alerte_maturite' => $ligne?->getAlerteMaturite(),
            'rappel' => ['ae' => (float) $tache->ae, 'cp' => (float) $tache->cp],
            'rappel_perime' => $ligne !== null
                && (abs((float) $ligne->n_cp - (float) $tache->cp) > 0.5 || abs((float) $ligne->n_ae - (float) $tache->ae) > 0.5),
            'reliquat_corbeille' => $reliquat,
        ], $ligne, $annee);
    }

    /** Ligne libre du document (mesure nouvelle hors tâche) : le rappel N est celui qu'elle porte. */
    protected function rangeeDeLigne(CdmtLigne $ligne, int $annee): array
    {
        return $this->rangee([
            'frappe' => 'l:' . (int) $ligne->id,
            'tache_id' => null,
            'ligne_id' => (int) $ligne->id,
            'code' => (string) ($ligne->code ?: ($ligne->nomenclature?->code ?? '')),
            'libelle' => (string) $ligne->libelle,
            'service' => null,
            'titre' => $ligne->titre,
            'nature' => $ligne->nature,
            'maturite' => $ligne->maturite,
            'est_investissement' => (bool) $ligne->est_investissement,
            'alerte_maturite' => $ligne->getAlerteMaturite(),
            'rappel' => ['ae' => (float) $ligne->n_ae, 'cp' => (float) $ligne->n_cp],
            'rappel_perime' => false,
            'reliquat_corbeille' => false,
        ], $ligne, $annee);
    }

    /** Complète une ligne par ses neuf cellules, son coût total et son état de complétude. */
    protected function rangee(array $base, ?CdmtLigne $ligne, int $annee): array
    {
        $cellules = [];
        foreach (self::colonnes() as $colonne) {
            $cellules[$colonne] = $ligne ? (float) $ligne->$colonne : 0.0;
        }

        return array_merge($base, self::derives($cellules, (float) $base['rappel']['cp'], $annee), [
            'cellules' => $cellules,
            'libelle_titre' => TitreNomenclatureService::libelle('depense', $base['titre']),
        ]);
    }

    /**
     * Les dérivés d'une ligne à partir de ses neuf cellules : mentions manquantes, complétude, coût
     * total. La page de saisie les rappelle à chaque frappe — les cellules affichées ne sont alors
     * plus celles de la base, et ses totaux doivent suivre.
     *
     * @param array<string, float> $cellules
     * @param float $rappelCp le CP de l'année N, assiette du coût total
     * @return array{manquants:list<string>, complete:bool, cout_total:float}
     */
    public static function derives(array $cellules, float $rappelCp, int $annee): array
    {
        $manquants = [];
        foreach (self::HORIZON as $d) {
            foreach (['ae', 'cp'] as $sens) {
                if ((float) ($cellules["n_plus_{$d}_{$sens}"] ?? 0) <= 0) {
                    $manquants[] = ($annee + $d) . ' ' . self::SENS[$sens];
                }
            }
        }

        $cout = $rappelCp;
        foreach (self::HORIZON as $d) {
            $cout += (float) ($cellules["n_plus_{$d}_cp"] ?? 0);
        }

        return [
            'manquants' => $manquants,
            'complete' => $manquants === [],
            'cout_total' => $cout,
        ];
    }

    /** @return list<array> sous-programmes rendus, triés, avec leurs totaux */
    protected function plie(array $lignes): array
    {
        $parSp = [];
        foreach ($lignes as $ligne) {
            $noeud = $ligne['niveau'];
            unset($ligne['niveau']);
            $spId = $noeud['sp']['id'] ?? 0;
            $acId = $noeud['action']['id'] ?? 0;
            $avId = $noeud['activite']['id'] ?? 0;

            $parSp[$spId] ??= ['sous_programme' => $noeud['sp'], 'actions' => []];
            $parSp[$spId]['actions'][$acId] ??= ['action' => $noeud['action'], 'activites' => []];
            $parSp[$spId]['actions'][$acId]['activites'][$avId] ??= ['activite' => $noeud['activite'], 'lignes' => []];
            $parSp[$spId]['actions'][$acId]['activites'][$avId]['lignes'][] = $ligne;
        }

        $rendu = [];
        foreach ($parSp as $sp) {
            $lignesSp = [];
            $actions = [];
            foreach ($sp['actions'] as $actNoeud) {
                $lignesAction = [];
                $activites = [];
                foreach ($actNoeud['activites'] as $avNoeud) {
                    $activites[] = [
                        'activite' => $avNoeud['activite'],
                        'lignes' => $avNoeud['lignes'],
                        'totaux' => static::cumuls($avNoeud['lignes']),
                    ];
                    $lignesAction = array_merge($lignesAction, $avNoeud['lignes']);
                }
                usort($activites, fn($a, $b) => strcmp($a['activite']['code'] ?? '', $b['activite']['code'] ?? ''));

                $actions[] = [
                    'action' => $actNoeud['action'],
                    'activites' => $activites,
                    'totaux' => static::cumuls($lignesAction),
                ];
                $lignesSp = array_merge($lignesSp, $lignesAction);
            }
            usort($actions, fn($a, $b) => strcmp($a['action']['code'] ?? '', $b['action']['code'] ?? ''));

            $rendu[] = [
                'sous_programme' => $sp['sous_programme'],
                'actions' => $actions,
                'totaux' => static::cumuls($lignesSp),
            ];
        }
        usort($rendu, fn($a, $b) => strcmp($a['sous_programme']['code'] ?? '', $b['sous_programme']['code'] ?? ''));

        return $rendu;
    }

    /** Somme des lignes d'un niveau : rappel N, neuf cellules, coût total. */
    public static function cumuls(array $lignes): array
    {
        $totaux = static::vides();

        foreach ($lignes as $ligne) {
            $totaux['n_ae'] += $ligne['rappel']['ae'];
            $totaux['n_cp'] += $ligne['rappel']['cp'];
            foreach (self::colonnes() as $colonne) {
                $totaux[$colonne] += $ligne['cellules'][$colonne];
            }
            $totaux['cout_total'] += $ligne['cout_total'];
            $totaux['lignes']++;
            if (!$ligne['complete']) {
                $totaux['incompletes']++;
            }
        }

        return $totaux;
    }

    /** @return array<string, float|int> zéro sur chaque colonne cumulable */
    public static function vides(): array
    {
        $totaux = ['n_ae' => 0.0, 'n_cp' => 0.0, 'cout_total' => 0.0, 'lignes' => 0, 'incompletes' => 0];
        foreach (self::colonnes() as $colonne) {
            $totaux[$colonne] = 0.0;
        }

        return $totaux;
    }

    /**
     * Écart tâches ↔ collectif, par compte. Le collectif n'est pas la source de la programmation :
     * l'écart est nommé pour que l'arbitre sache où va la différence, il ne bloque rien.
     */
    protected function controleCollectif(Collection $taches, array $collectif, int $annee): array
    {
        $parCode = [];

        foreach ($taches as $tache) {
            $code = trim((string) ($tache->nomenclature?->code ?? ''));
            if ($code === '') {
                continue;
            }
            $parCode[$code]['prevu_ae'] = ($parCode[$code]['prevu_ae'] ?? 0.0) + (float) $tache->ae;
            $parCode[$code]['prevu_cp'] = ($parCode[$code]['prevu_cp'] ?? 0.0) + (float) $tache->cp;
            $parCode[$code]['taches'] = ($parCode[$code]['taches'] ?? 0) + 1;
        }

        $codes = [];
        $sansCollectif = [];
        $totalPrevu = 0.0;

        foreach ($parCode as $code => $lignes) {
            $montant = $collectif[$code]['montant'] ?? null;
            $totalPrevu += $lignes['prevu_cp'];

            if ($montant === null) {
                $sansCollectif[] = $code;
                continue;
            }

            $ecart = $montant - $lignes['prevu_cp'];
            if (abs($ecart) <= 0.5) {
                continue;
            }

            $codes[] = [
                'code' => $code,
                'libelle' => $collectif[$code]['libelle'],
                'collectif' => $montant,
                'prevu_ae' => $lignes['prevu_ae'],
                'prevu_cp' => $lignes['prevu_cp'],
                'taches' => $lignes['taches'],
                'ecart' => $ecart,
            ];
        }

        $sansTache = array_values(array_diff(array_keys($collectif), array_keys($parCode)));

        usort($codes, fn($a, $b) => strcmp($a['code'], $b['code']));

        $totalCollectif = array_sum(array_column($collectif, 'montant'));

        return [
            'total_collectif' => $totalCollectif,
            'total_prevu' => $totalPrevu,
            'ecart' => $totalCollectif - $totalPrevu,
            'codes' => $codes,
            'sans_collectif' => $sansCollectif,
            'sans_tache' => $sansTache,
            'annee' => $annee,
        ];
    }

    /**
     * Plafond du CBMT par titre et par année, face à ce que la grille porte déjà.
     * La page recompte les colonnes avec les valeurs en cours de frappe : le plafond, lui, ne change pas.
     */
    protected function plafond(?CbmtExercice $cbmt, array $totaux): array
    {
        if (!$cbmt) {
            return [];
        }

        $parTitre = [];
        foreach ($cbmt->lignesDepenses()->get() as $ligne) {
            $titre = (int) $ligne->titre;
            $parTitre[$titre]['libelle'] ??= TitreNomenclatureService::libelle('depense', $titre) ?: "Titre $titre";
            foreach (self::HORIZON as $d) {
                $parTitre[$titre]["n_plus_$d"] = ($parTitre[$titre]["n_plus_$d"] ?? 0.0) + (float) $ligne->{"montant_n_plus_$d"};
            }
        }
        ksort($parTitre);

        $total = [];
        foreach (self::HORIZON as $d) {
            $total["n_plus_$d"] = array_sum(array_column($parTitre, "n_plus_$d"));
        }

        return [
            'numero' => (string) $cbmt->numero,
            'par_titre' => $parTitre,
            'total' => $total,
            'programme' => array_combine(
                array_map(fn($d) => "n_plus_$d", self::HORIZON),
                array_map(fn($d) => $totaux["n_plus_{$d}_cp"], self::HORIZON)
            ),
        ];
    }

    /** Défauts de rattachement et d'alignement : affichés, jamais opposés à la saisie. */
    protected function defauts(int $annee, ?CdmtExercice $cdmt, ?CbmtExercice $cbmt, array $lignes, Collection $enCorbeille, Collection $libres): array
    {
        $defauts = [];
        $lignes = collect($lignes);

        if (!$cdmt) {
            $defauts[] = ['cle' => 'document_absent', 'nb' => 0, 'message' =>
                "Aucun CDMT pour $annee : le premier enregistrement créera le document "
                . ($cbmt ? "rattaché à {$cbmt->numero} (version initiale)." : "faute de CBMT de l'année.")];
        } elseif (!$cdmt->estModifiable()) {
            $defauts[] = ['cle' => 'document_verrouille', 'nb' => 0, 'message' =>
                "Le CDMT {$cdmt->numero} est en cours de transmission : ses montants ne sont plus modifiables."];
        }

        if (!$cbmt) {
            $defauts[] = ['cle' => 'cbmt_absent', 'nb' => 0, 'message' =>
                "Aucun CBMT n'a $annee pour exercice de référence : le plafond pluriannuel n'est pas contrôlable"
                . ($cdmt ? '.' : ", et aucun document ne pourra être créé. Saisissez d'abord le CBMT $annee.")];
        }

        $sansCompte = $lignes->filter(fn($l) => $l['code'] === '')->count();
        if ($sansCompte) {
            $defauts[] = ['cle' => 'compte_absent', 'nb' => $sansCompte, 'message' =>
                "$sansCompte tâche(s) portent un compte de nomenclature introuvable : ni codées, ni contrôlables face au collectif."];
        }

        $sansSp = $lignes->whereNull('niveau.sp')->count();
        if ($sansSp) {
            $defauts[] = ['cle' => 'sous_programme_absent', 'nb' => $sansSp, 'message' =>
                "$sansSp tâche(s) ne remontent à aucun sous-programme de l'EP : leur ligne ne peut être créée (colonne obligatoire). Rattachez leurs actions."];
        }

        $sansService = $lignes->whereNull('service')->count();
        if ($sansService) {
            $defauts[] = ['cle' => 'service_absent', 'nb' => $sansService, 'message' =>
                "$sansService tâche(s) de $annee n'ont aucun service lisible : la programmation reste muette sur l'exécutant."];
        }

        $nulles = $lignes->filter(fn($l) => abs($l['rappel']['ae']) < 1 && abs($l['rappel']['cp']) < 1)->count();
        if ($nulles) {
            $defauts[] = ['cle' => 'taches_sans_montant', 'nb' => $nulles, 'message' =>
                "$nulles tâche(s) de $annee n'ont ni AE ni CP : la génération du Module 01 les ignore, elles n'apparaîtront au CDMT que si vous les saisissez ici."];
        }

        $perimes = $lignes->where('rappel_perime', true)->count();
        if ($perimes) {
            $defauts[] = ['cle' => 'rappel_perime', 'nb' => $perimes, 'message' =>
                "$perimes ligne(s) du CDMT portent un rappel N différent des tâches de $annee : enregistrez la grille pour l'aligner."];
        }

        $sansVisa = $lignes->filter(fn($l) => $l['est_investissement'] && (!$l['maturite'] || $l['maturite'] === 'non_requise'))->count();
        if ($sansVisa) {
            $defauts[] = ['cle' => 'maturite_absente', 'nb' => $sansVisa, 'message' =>
                "$sansVisa ligne(s) d'investissement sans visa de maturité (Guide d'arrimage 2025, Encadré 6) : la saisie d'un montant y sera refusée tant que la maturité n'est pas renseignée."];
        }

        if ($enCorbeille->isNotEmpty()) {
            $defauts[] = ['cle' => 'lignes_en_corbeille', 'nb' => $enCorbeille->count(), 'message' =>
                $enCorbeille->count() . " ligne(s) du CDMT sont à la corbeille : la grille ne peut pas en recréer une pour la même tâche. Restaurez-les ou jetez-les (page Corbeille)."];
        }

        if ($libres->isNotEmpty()) {
            $defauts[] = ['cle' => 'lignes_libres', 'nb' => $libres->count(), 'message' =>
                $libres->count() . " mesure(s) nouvelle(s) hors tâche, affichées sous l'arbre : leur rattachement se corrige depuis la fiche de la ligne."];
        }

        return $defauts;
    }

    // ═════════════════════════════════════════════════════════
    // ÉCRITURE
    // ═════════════════════════════════════════════════════════

    /**
     * Enregistre les cellules frappées dans la grille.
     *
     * Une cellule vide laisse la valeur en place ; `0` est une saisie. Tous les motifs de refus sont
     * collectés avant la moindre écriture : la transaction est annulée, le document n'est pas créé.
     *
     * @param array<string, array<string, string|int|null>> $frappes « t:12 » | « l:7 » => colonne => valeur
     * @return array{numero:string, annee:int, creees:int, modifiees:int, cellules:int}
     * @throws DomainException liste des motifs, un par ligne
     */
    public function enregistrer(?int $annee, array $frappes): array
    {
        if ($frappes === []) {
            throw new DomainException('Aucune saisie à enregistrer.');
        }

        $exercice = $this->exercicePour($annee);
        if (!$exercice) {
            throw new DomainException($annee
                ? "Aucun exercice $annee : la programmation ne peut être rattachée à aucune année de référence."
                : 'Aucun exercice actif : choisissez l\'année de référence (N) avant d\'enregistrer.');
        }
        $annee = (int) $exercice->annee;

        return DB::transaction(function () use ($exercice, $annee, $frappes) {
            $cdmt = $this->cdmtPour($annee) ?? $this->creerDocument($exercice);

            if (!$cdmt->estModifiable()) {
                throw new DomainException("Le CDMT {$cdmt->numero} est en cours de transmission : ses montants ne sont plus modifiables.");
            }

            $carte = $this->generation->carteSousProgrammes((int) $exercice->id);
            $taches = $this->tachesPorteuses((int) $exercice->id)->keyBy('id');
            $corbeille = CdmtLigne::onlyTrashed()->where('cdmt_exercice_id', $cdmt->id)
                ->whereNotNull('tache_id')->pluck('tache_id')->map(fn($v) => (int) $v)->all();

            $preparees = [];
            $motifs = [];
            $nbCellules = 0;
            $touchees = [];

            foreach ($frappes as $cle => $saisies) {
                $cle = (string) $cle;

                if (!preg_match('/^([tl]):([1-9]\d*)$/', $cle, $m)) {
                    $motifs[] = "Ligne « {$cle} » : frappe inconnue (la grille frappe « t:» pour une tâche, « l:» pour une ligne).";
                    continue;
                }

                if ($m[1] === 't') {
                    $tache = $taches->get((int) $m[2]);
                    if (!$tache) {
                        $motifs[] = "La tâche #$m[2] n'existe pas parmi les tâches porteuses de $annee.";
                        continue;
                    }
                    if (in_array((int) $m[2], $corbeille, true)) {
                        $motifs[] = "« {$tache->libelle} » a déjà une ligne à la corbeille : restaurez-la (page Corbeille) au lieu d'en recréer une.";
                        continue;
                    }

                    $ligne = CdmtLigne::firstOrNew(['cdmt_exercice_id' => $cdmt->id, 'tache_id' => $tache->id]);
                    $completee = $this->generation->hydrater($ligne, $tache, $carte);
                    if (!$completee) {
                        $motifs[] = "« {$tache->libelle} » ne remonte à aucun sous-programme de l'EP : sa ligne ne peut être créée.";
                        continue;
                    }
                } else {
                    $ligne = $cdmt->lignes()->whereKey((int) $m[2])->first();
                    if (!$ligne) {
                        $motifs[] = "La ligne #$m[2] n'appartient pas au CDMT {$cdmt->numero}.";
                        continue;
                    }
                }

                $projete = [];
                $refusee = false;

                foreach ((array) $saisies as $colonne => $valeur) {
                    if (!in_array($colonne, self::colonnes(), true)) {
                        $motifs[] = "Colonne « {$colonne} » inconnue pour la ligne « {$cle} » : la grille ne saisit que AE, CP et LR/MN de N+1 à N+3.";
                        $refusee = true;
                        break;
                    }
                    if (is_string($valeur) && trim($valeur) === '') {
                        continue;   // vide = ne pas toucher ; « 0 » est une saisie
                    }
                    if (!is_numeric($valeur)) {
                        $motifs[] = "« " . $ligne->libelle . " » — {$colonne} : « $valeur » n'est pas un montant.";
                        $refusee = true;
                        break;
                    }
                    if ((float) $valeur < 0) {
                        $motifs[] = "« " . $ligne->libelle . " » — {$colonne} : un montant programmé ne peut pas être négatif.";
                        $refusee = true;
                        break;
                    }

                    $projete[$colonne] = (float) $valeur;
                }

                if ($refusee || $projete === []) {
                    continue;
                }

                foreach (self::HORIZON as $d) {
                    $cp = $projete["n_plus_{$d}_cp"] ?? (float) $ligne->{"n_plus_{$d}_cp"};
                    $mn = $projete["n_plus_{$d}_mn"] ?? (float) $ligne->{"n_plus_{$d}_mn"};

                    if ($mn > $cp) {
                        $motifs[] = '« ' . $ligne->libelle . " » — " . ($annee + $d)
                            . " : la part de mesure nouvelle (" . number_format($mn, 0, ',', ' ')
                            . ") dépasse les CP programmés de l'année (" . number_format($cp, 0, ',', ' ')
                            . '). Une mesure nouvelle est une part de la programmation, pas une couche ajoutée.';
                        $refusee = true;
                        break;
                    }
                }

                if ($refusee) {
                    continue;
                }

                $ligne->fill($projete);

                if ($ligne->est_investissement && (empty($ligne->maturite) || $ligne->maturite === 'non_requise')) {
                    $motifs[] = '« ' . $ligne->libelle . " » est une dépense d'investissement sans visa de maturité "
                        . "(Guide d'arrimage 2025, Encadré 6) : renseignez la maturité depuis la fiche de la ligne.";
                    continue;
                }

                $nbCellules += count($projete);
                foreach (array_keys($projete) as $colonne) {
                    $touchees[$colonne] = true;
                }
                $preparees[] = [$ligne, !$ligne->exists];
            }

            if ($motifs !== []) {
                throw new DomainException(implode("\n", $motifs));
            }

            $creees = $modifiees = 0;
            foreach ($preparees as [$ligne, $nouvelle]) {
                $ligne->save();
                $nouvelle ? $creees++ : $modifiees++;
            }

            ActivityLog::logAction($cdmt, 'saisie_cdmt', [
                'annee' => $annee,
                'lignes_crees' => $creees,
                'lignes_modifiees' => $modifiees,
                'cellules' => $nbCellules,
                'colonnes' => array_keys($touchees),
            ]);

            return [
                'numero' => (string) $cdmt->numero,
                'cdmt_exercice_id' => (int) $cdmt->id,
                'annee' => $annee,
                'creees' => $creees,
                'modifiees' => $modifiees,
                'cellules' => $nbCellules,
            ];
        });
    }

    /** Document de l'année, créé sous la transaction de l'enregistrement. */
    protected function creerDocument(Exercice $exercice): CdmtExercice
    {
        $annee = (int) $exercice->annee;
        $cbmt = $this->cbmtPour($annee);

        if (!$cbmt) {
            throw new DomainException("Aucun CBMT n'a $annee pour exercice de référence : le CDMT se rattache au cadrage pluriannuel de l'année. Saisissez d'abord le CBMT $annee.");
        }

        // L'index unique (cbmt, version) reste pris par une ligne à la corbeille : sans ce mot, la
        // grille échouerait sur une erreur de contrainte qu'aucun écran ne sait lire.
        if (CdmtExercice::onlyTrashed()->where('cbmt_exercice_id', $cbmt->id)->where('version', 'initial')->exists()) {
            throw new DomainException("Un CDMT initial de {$cbmt->numero} est à la corbeille et occupe sa place : restaurez-le ou jetez-le avant de ressaisir la programmation.");
        }

        return CdmtExercice::create([
            'cbmt_exercice_id' => $cbmt->id,
            'version' => 'initial',
            'statut' => 'brouillon',
        ]);
    }
}

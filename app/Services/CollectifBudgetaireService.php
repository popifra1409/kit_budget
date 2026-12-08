<?php

namespace App\Services;

use App\Models\CollectifBudgetaire;
use App\Models\Engagement;
use App\Models\LigneBudgetaire;
use App\Models\LignePrevisionRecette;
use App\Models\MouvementCollectif;
use App\Models\NomenclatureBudgetaire;
use App\Models\PrevisionRecette;
use App\Models\VirementBudgetaire;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Données de l'état « collectif budgétaire », au gabarit du classeur soumis :
 * fenêtre N-1 … N+1 par défaut (le classeur ne garde qu'une année passée côté dépenses,
 * deux côté recettes), nourrie par les budgets (`lignes_budgetaires`) et les prévisions
 * de recettes (`lignes_previsions_recettes`) — jamais par `previsions_budget_programme`,
 * l'écran de saisie des prévisions du budget programme.
 *
 * La feuille des dépenses découpe son année courante comme le classeur : prévision initiale,
 * virements subis et reçus, prévision définitive. La feuille des recettes rend directement sa
 * prévision définitive, sans bloc de virements.
 *
 * La trame elle-même est partagée avec l'état du budget programme (`EtatBudgetaireGabarit`) :
 * ici ne vivent que le collectif, sa fenêtre et l'origine de ses montants.
 */
class CollectifBudgetaireService extends EtatBudgetaireGabarit
{
    /**
     * L'année où la feuille des DÉPENSES commence : la fenêtre, elle, descend jusqu'à N-2
     * pour que les recettes gardent leurs deux années passées du classeur.
     */
    private int $departCourant = 0;

    public function construire(CollectifBudgetaire|int $collectif, ?int $anneeDepart = null, ?int $anneeFin = null): array
    {
        $collectif = $collectif instanceof CollectifBudgetaire
            ? $collectif
            : CollectifBudgetaire::findOrFail($collectif);

        $exercice = $collectif->exercice;
        if (! $exercice) {
            throw new RuntimeException(
                "Le collectif {$collectif->numero} n'est rattaché à aucun exercice : l'état ne peut pas situer son année."
            );
        }

        $n = (int) $exercice->annee;
        // Sans choix, l'état rend exactement la fenêtre du classeur soumis : une année passée côté
        // dépenses (2025 pour un collectif 2026), deux côté recettes — le bloc de virements ayant
        // mangé deux colonnes, la fenêtre ne peut pas rester large de cinq ans.
        $depart = $anneeDepart ?? $n - 1;
        if ($anneeDepart !== null) {
            $this->verifierDepart($collectif, $depart);
        }
        $this->departCourant = $depart;

        // Le bord droit, lui, est l'horizon de l'état : la fenêtre du classeur s'arrête à N+1, le
        // triennium du budget programme pousse jusqu'à N+2.
        $fin = $anneeFin ?? $n + 1;
        if ($anneeFin !== null) {
            $this->verifierFin($collectif, $fin);
        }

        // Le départ COUPE les crans du passé, il ne fait pas glisser l'avenir : l'année courante
        // reste celle du collectif. La fenêtre descend cependant jusqu'à N-2, que la feuille des
        // recettes rend toujours — le départ ne regarde que les dépenses.
        $crans = ['n_3' => $n - 3, 'n_2' => $n - 2, 'n_1' => $n - 1, 'n' => $n, 'n1' => $n + 1, 'n2' => $n + 2];
        $borne = $depart > $n - 1 ? $depart : min($depart, $n - 2);
        $annees = array_filter(
            $crans,
            fn (int $annee): bool => $annee >= $borne && $annee <= $fin
        );
        $exercices = $this->exercices($annees);
        $couvertes = $this->couvertes($annees, $exercices);
        $bpEnCours = ($n - 1) . '-' . ($n + 1);

        return [
            'collectif' => [
                'id'            => $collectif->id,
                'numero'        => $collectif->numero,
                'reference'     => $collectif->reference,
                'libelle'       => $collectif->libelle,
                'statut'        => $collectif->statut,
                'date_collectif' => $collectif->date_collectif?->format('d/m/Y'),
                'date_adoption' => $collectif->date_adoption?->format('d/m/Y'),
            ],
            'exercice' => [
                'id'    => $exercice->id,
                'annee' => $n,
                'libelle' => $exercice->libelle,
            ],
            'annees'        => $annees,
            'depart'        => $depart,
            'borne'         => $borne,
            'fin'           => $fin,
            'bornes'        => [array_values($annees)[0], $fin],
            // Un état rendu hors du défaut du classeur doit se reconnaître à son nom : deux fenêtres
            // differentes ne peuvent pas sortir sous le même fichier, et la profondeur du passé des
            // dépenses ne se lit pas dans la borne gauche quand elle descend à N-2 pour les recettes.
            'coupe'         => $depart !== $n - 1 || $borne !== $n - 2 || $fin !== $n + 1,
            'annees_couvertes' => $couvertes,
            'bp_anterieure' => ($n - 3) . '-' . ($n - 1),
            'bp_en_cours'   => $bpEnCours,
            // Le titre et le cartouche sont des données d'état, pas du texte de gabarit :
            // la même trame doit pouvoir sortir d'un collectif ou d'un budget programme.
            'titre_document' => 'COLLECTIF BUDGÉTAIRE ' . $collectif->numero,
            'cartouche'      => 'Budget Programme ' . $bpEnCours,
            'note_absentes'  => $this->noteAbsentes($annees, $couvertes),
            'depenses'      => $this->section('depense', $annees, $exercices, $couvertes),
            'recettes'      => $this->section('recette', $annees, $exercices, $couvertes),
            'mouvements'    => $this->mouvementsDetailles($collectif),
        ];
    }

    /**
     * Les années de départ que l'état accepte pour ce collectif. Le départ choisit jusqu'où la feuille
     * des dépenses remonte dans son passé ; c'est `finsProposables()` qui règle son horizon.
     * Par défaut elle s'arrête à N-1, comme le classeur soumis ; choisir N-3 ou N-2 lui rend une ou
     * deux colonnes de plus, choisir N ou N+1 les lui retire.
     *
     * Le cran gauche est celui de la fenêtre la plus large que l'état sait rendre (N-3), pas une année
     * de calendrier. Mesuré sur kit_budget le 03/12 : l'exercice 2023 porte 107 lignes de dépenses,
     * 9 042 947 784 F de prévisions et 79 réalisations saisies pour 6 058 323 691 F. Ce sont ses
     * RECETTES qui sont vides (aucune prévision rattachée à l'exercice) — la note de l'état le dit,
     * et ce n'est pas une raison de priver la feuille de dépenses de son année la plus ancienne.
     *
     * Le plafond suit le collectif, pas l'exercice : un collectif ADOPTÉ peut faire commencer son état
     * à l'année qu'il a couverte plus une (2027 pour CB-2026-004), puisque ses mouvements sont
     * opposables. Un collectif `projet`, `annule` ou `fusionne` s'arrête à son propre exercice —
     * tant qu'il n'a pas statué, ouvrir l'état sur l'année suivante imprimerait des prévisions
     * qu'aucune décision n'a encore couvertes.
     *
     * @return list<int>
     */
    public function anneesProposables(CollectifBudgetaire $collectif): array
    {
        $n = (int) $collectif->exercice?->annee;
        if (! $n) {
            return [];
        }

        $plafond = $collectif->statut === 'adopte' ? $n + 1 : $n;

        return range($n - 3, $plafond);
    }

    /**
     * Le départ est une fenêtre, pas une saison : hors des années proposables, l'état refuserait de
     * deviner laquelle des colonnes absentes il devait inventer.
     */
    protected function verifierDepart(CollectifBudgetaire $collectif, int $depart): void
    {
        $proposables = $this->anneesProposables($collectif);
        if ($proposables === [] || in_array($depart, $proposables, true)) {
            return;
        }

        throw new RuntimeException(sprintf(
            "L'état du collectif %s ne peut pas démarrer en %d : années proposables %s%s.",
            $collectif->numero,
            $depart,
            implode(', ', $proposables),
            $collectif->statut === 'adopte' ? '' : " (le collectif n'est pas adopté, il ne franchit pas son exercice)"
        ));
    }

    /**
     * Les années où la fenêtre peut s'arrêter. N+1 est le bord droit du classeur soumis ; N+2 est
     * l'horizon du budget programme, celui que la grille CDMT prépare pour le triennium.
     *
     * N+2 se propose même quand l'exercice n'existe pas encore : ce n'est pas à l'état de décider si
     * l'année vaut la peine d'être demandée, et sa note imprimera « aucun exercice » plutôt que de
     * laisser croire à une colonne à 0 F.
     *
     * @return list<int>
     */
    public function finsProposables(CollectifBudgetaire $collectif): array
    {
        $n = (int) $collectif->exercice?->annee;

        return $n ? [$n + 1, $n + 2] : [];
    }

    /**
     * La fin est une fenêtre, pas une saison : hors des années proposables, l'état refuserait de
     * deviner laquelle des colonnes absentes il devait inventer.
     */
    protected function verifierFin(CollectifBudgetaire $collectif, int $fin): void
    {
        $proposables = $this->finsProposables($collectif);
        if ($proposables === [] || in_array($fin, $proposables, true)) {
            return;
        }

        throw new RuntimeException(sprintf(
            "L'état du collectif %s ne peut pas s'arrêter en %d : années proposables %s.",
            $collectif->numero,
            $fin,
            implode(', ', $proposables)
        ));
    }

    /**
     * Le plan de colonnes de la feuille : [genre, années portées, libellé d'en-tête], le quatrième
     * slot donnant l'assiette du taux.
     *
     * Reproduit le classeur soumis, feuille par feuille :
     * — dépenses : une année passée (le modal peut la faire remonter à trois), puis l'année du
     *   collectif découpée en prévision initiale, virements subis, virements reçus, prévision
     *   définitive, réalisation, taux, puis la prévision N+1. Aucun total : le classeur n'en porte pas.
     * — recettes : deux années passées, chacune avec son taux, puis la prévision définitive de
     *   l'année du collectif, sa réalisation, son taux, la prévision N+1 et le total des deux.
     *
     * Le taux se lit sur le montant en vigueur, jamais sur l'initiale : mesuré sur son fichier,
     * l'article 601300 affiche 85,53 % = 207 481 649 / 242 591 000, et non / 50 000 000.
     */
    protected function colonnes(string $type, array $annees): array
    {
        $colonnes = [
            ['code', null, 'Imputation'],
            ['libelle', null, 'Rubrique'],
        ];

        // La feuille des recettes rend les deux années passées de sa trame ; celle des dépenses
        // s'arrête au départ choisi, que la fenêtre laisse plus large qu'elle.
        $crans = $type === 'depense' ? ['n_3', 'n_2', 'n_1'] : ['n_2', 'n_1'];
        $passnees = array_values(array_map(
            fn (string $cran): int => $annees[$cran],
            array_values(array_filter(
                array_intersect($crans, array_keys($annees)),
                fn (string $cran): bool => $type === 'recette' || $annees[$cran] >= $this->departCourant
            ))
        ));

        // Les années closes n'ont plus de budget initial à montrer : leur colonne « Prévisions » rend
        // le montant en vigueur, comme la colonne « définitives » de l'année du collectif.
        $cloture = $type === 'depense' ? 'definitif' : 'prev';

        foreach ($passnees as $i => $annee) {
            $colonnes[] = [$cloture, [$annee], 'Prévisions ' . $annee];
            $colonnes[] = ['real', [$annee], 'Réalisations ' . $annee];
            if ($type === 'recette' || $i === count($passnees) - 1) {
                $colonnes[] = ['taux', $annee, '%', $cloture];
            }
        }

        if (isset($annees['n'])) {
            $colonnes[] = ['prev', [$annees['n']], 'Prévisions ' . $annees['n']];

            if ($type === 'depense') {
                // Le bloc que le collectif vient écrire : ce que la loi de finances prévoyait, ce que
                // les virements lui ont retiré puis ajouté, et le crédit qui en résulte.
                $colonnes[] = ['vir_moins', [$annees['n']], 'Virement (-)'];
                $colonnes[] = ['vir_plus', [$annees['n']], 'Virement (+)'];
                $colonnes[] = ['definitif', [$annees['n']], 'Prévisions définitives ' . $annees['n']];
            }

            $colonnes[] = ['real', [$annees['n']], 'Réalisations ' . $annees['n']];
            $colonnes[] = ['taux', $annees['n'], '%', $cloture];
        }

        $colonnes[] = [$cloture, [$annees['n1']], 'Prévisions ' . $annees['n1']];

        // L'horizon que le modal peut ouvrir une deuxième année plus loin : le classeur soumis ne la
        // porte pas, elle n'a ni réalisation ni taux — aucune décision ne l'a encore couverte.
        if (isset($annees['n2'])) {
            $colonnes[] = [$cloture, [$annees['n2']], 'Prévisions ' . $annees['n2']];
        }

        if ($type === 'recette' && isset($annees['n'])) {
            $horizon = array_values(array_filter([$annees['n'], $annees['n1'], $annees['n2'] ?? null]));
            $colonnes[] = ['total', $horizon, 'TOTAL ' . implode('-', $horizon)];
        }

        return $colonnes;
    }

    /**
     * Une année de collectif n'est chiffrable que si son exercice existe : le collectif
     * redistribue des crédits budgétaires, il n'a pas de prévision saisie hors exercice.
     */
    protected function montantsParCode(string $type, int $annee, ?int $exerciceId): array
    {
        return $exerciceId === null ? [] : $this->parCode($type, $exerciceId);
    }

    /**
     * Le masque est permanent côté dépenses, jamais côté recettes : la feuille des recettes est
     * courte par nature et ses lignes à 0 F se lisent comme des émissions attendues (#97).
     */
    protected function masqueNulles(string $type): bool
    {
        return $type === 'depense';
    }

    /** Le joint de schéma : les parcs non migrés (#159 ①.5) ne portent pas encore la marque. */
    protected function colonneDocument(): bool
    {
        return Schema::hasColumn('lignes_budgetaires', 'est_issue_document');
    }

    /**
     * Les codes de la feuille marqués « issue du document » sur l'un des exercices qu'elle rend.
     * Par CODE et non par ligne (#137) : la nomenclature est dupliquée d'un exercice à l'autre,
     * alors que l'arbitrage du classeur porte sur l'imputation elle-même.
     *
     * `null` quand la colonne n'existe pas — le document est illisible, et effacer des lignes sur
     * une preuve absente serait un mensonge de plus que l'état doit dire dans sa note.
     *
     * @param list<int> $annees
     * @return array<string, true>|null
     */
    protected function codesDuDocument(string $type, array $annees): ?array
    {
        if (! $this->colonneDocument()) {
            return null;
        }
        if ($annees === []) {
            return [];
        }

        $ids = LigneBudgetaire::query()
            ->where('est_issue_document', true)
            ->whereHas('budget', fn($q) => $q->sansExercice()
                ->whereHas('exercice', fn($e) => $e->whereIn('annee', $annees)))
            ->whereHas('nomenclature', fn($q) => $q->sansExercice()->where('type', $type))
            ->pluck('nomenclature_id')
            ->unique();

        if ($ids->isEmpty()) {
            return [];
        }

        $garde = [];
        NomenclatureBudgetaire::query()
            ->sansExercice()
            ->whereIn('id', $ids)
            ->pluck('code')
            ->each(function ($code) use (&$garde) {
                $garde[trim((string) $code)] = true;
            });

        return $garde;
    }

    /**
     * Prévision, virements, définitif et réalisation d'un exercice, agrégés PAR CODE : deux lignes
     * de nomenclature portant le même code ne peuvent pas diviser le montant de l'état.
     *
     * @return array<string, array<string, float>>
     */
    private function parCode(string $type, int $exerciceId): array
    {
        $parId = $type === 'depense'
            ? $this->montantsDepense($exerciceId)
            : $this->montantsRecette($exerciceId);

        if ($parId === []) {
            return [];
        }

        // `sansExercice()` : en web, la portée globale `HasExercice` réduit cette requête à
        // l'exercice de la session. Or l'état rend jusqu'à cinq années et résout les codes des
        // lignes de 2023, 2024, 2025 et 2027 depuis un écran resté sur 2026 : sans elle, ces
        // identifiants ne trouvent pas leur code et la colonne tombe vide silencieusement.
        $libelles = NomenclatureBudgetaire::query()
            ->sansExercice()
            ->where('actif', true)
            ->where('type', $type)
            ->whereIn('id', array_keys($parId))
            ->pluck('code', 'id');

        $parCode = [];
        foreach ($parId as $nomenclatureId => $montants) {
            $code = trim((string) ($libelles[$nomenclatureId] ?? ''));
            if ($code === '') {
                continue;
            }
            $parCode[$code] ??= $this->colonnesZero();
            foreach ($parCode[$code] as $cle => $somme) {
                $parCode[$code][$cle] = $somme + (float) ($montants[$cle] ?? 0);
            }
        }

        return $parCode;
    }

    /**
     * Dépenses d'un exercice : la prévision initiale et la prévision définitive viennent de la ligne
     * budgétaire, les virements de ce qui a fait passer l'une à l'autre, la réalisation de la ligne
     * AUSSI quand elle la porte (colonnes 2023-2025 transcrites du classeur, où le SIGB n'a jamais
     * connu d'engagement), et des engagements définitifs sinon.
     *
     * Le secours est décidé PAR NOMENCLATURE et non par exercice : une ligne 2026 portant une
     * réalisation saisie n'irait pas s'additionner à ses propres engagements, ce qui compterait
     * deux fois la même exécution.
     *
     * @return array<int, array<string, float>>
     */
    private function montantsDepense(int $exerciceId): array
    {
        // `sansExercice()` partout ci-dessous : l'état traverse jusqu'à cinq exercices et l'écran
        // qui l'appelle est resté sur le sien. La portée globale `HasExercice` de `Budget`,
        // `Engagement` et `NomenclatureBudgetaire` réduirait les années voisines à zéro, colonne
        // vide à l'impression — sans jamais lever d'erreur.
        $lignes = LigneBudgetaire::query()
            ->whereHas('budget', fn($q) => $q->sansExercice()->where('exercice_id', $exerciceId))
            ->selectRaw('nomenclature_id, '
                . 'coalesce(sum(coalesce(budget_initial, 0)), 0) as initial, '
                . 'coalesce(sum(coalesce(budget_rectifie, budget_initial, 0)), 0) as rectifie, '
                . 'coalesce(sum(realisation), 0) as saisie, '
                . 'count(realisation) as nb_saisies')
            ->groupBy('nomenclature_id')
            ->get();

        $parId = [];
        $portees = [];
        foreach ($lignes as $ligne) {
            $id = (int) $ligne->nomenclature_id;
            $parId[$id] = [
                'prev' => (float) $ligne->initial,
                'definitif' => (float) $ligne->rectifie,
                'real' => 0.0,
            ];

            if ((int) $ligne->nb_saisies > 0) {
                $parId[$id]['real'] = (float) $ligne->saisie;
                $portees[$id] = true;
            }
        }

        $engagements = Engagement::query()
            ->sansExercice()
            ->where('exercice_id', $exerciceId)
            ->where('statut', 'definitif')
            ->selectRaw('nomenclature_principale_id as nid, coalesce(sum(montant_engage), 0) as s')
            ->whereNotNull('nomenclature_principale_id')
            ->groupBy('nomenclature_principale_id')
            ->pluck('s', 'nid');

        foreach ($engagements as $nid => $montant) {
            $id = (int) $nid;
            if (isset($portees[$id])) {
                continue;
            }
            $parId[$id] ??= $this->colonnesZero();
            $parId[$id]['real'] += (float) $montant;
        }

        foreach ($this->virementsParNomenclature($exerciceId) as $id => $virement) {
            $parId[$id] ??= $this->colonnesZero();
            $parId[$id]['vir_moins'] = $virement['moins'];
            $parId[$id]['vir_plus'] = $virement['plus'];
        }

        return $parId;
    }

    /**
     * Ce qui a fait passer le budget initial au budget définitif, agrégé par nomenclature :
     * les virements exécutés — la ligne source perd, la destination gagne — et les mouvements des
     * collectifs adoptés, au signe près, y compris sur les lignes que le collectif a créées (dont
     * le budget initial est resté à zéro, et que seule la colonne « Virement (+) » sait montrer).
     *
     * La règle est celle de `LigneBudgetaire::getBudgetRectifieReel()`, agrégée par ligne plutôt que
     * ligne par ligne : l'état affiche un montant par code de nomenclature. Un mouvement de type
     * « virement » n'est jamais repris ici, il est déjà devenu un `VirementBudgetaire` exécuté.
     *
     * @return array<int, array{moins: float, plus: float}>
     */
    private function virementsParNomenclature(int $exerciceId): array
    {
        $nomenclatures = LigneBudgetaire::query()
            ->whereHas('budget', fn($q) => $q->sansExercice()->where('exercice_id', $exerciceId))
            ->pluck('nomenclature_id', 'id');

        if ($nomenclatures->isEmpty()) {
            return [];
        }

        $parId = [];
        $cumuler = function (int $id, float $moins, float $plus) use (&$parId): void {
            $parId[$id]['moins'] = ($parId[$id]['moins'] ?? 0.0) + $moins;
            $parId[$id]['plus'] = ($parId[$id]['plus'] ?? 0.0) + $plus;
        };

        // Une colonne de virement ne se conçoit qu'en francs positifs : le sens est dit par la colonne.
        VirementBudgetaire::query()
            ->sansExercice()
            ->where('statut', 'execute')
            ->where(function ($q) use ($nomenclatures): void {
                $q->whereIn('ligne_source_id', $nomenclatures->keys())
                    ->orWhereIn('ligne_destination_id', $nomenclatures->keys());
            })
            ->get(['ligne_source_id', 'ligne_destination_id', 'montant'])
            ->each(function (VirementBudgetaire $virement) use ($nomenclatures, $cumuler): void {
                $montant = abs((float) $virement->montant);
                $source = (int) ($nomenclatures[$virement->ligne_source_id] ?? 0);
                $destination = (int) ($nomenclatures[$virement->ligne_destination_id] ?? 0);

                if ($source > 0) {
                    $cumuler($source, $montant, 0.0);
                }
                if ($destination > 0) {
                    $cumuler($destination, 0.0, $montant);
                }
            });

        MouvementCollectif::query()
            ->where('type', 'depense')
            ->where(fn($q) => $q->whereNull('statut')->orWhereNotIn('statut', ['annule', 'annulee']))
            ->whereNull('date_annulation')
            ->whereHas('collectif', fn($q) => $q->where('statut', 'adopte'))
            ->get(['ligne_depense_id', 'nouvelle_ligne_depense_id', 'montant_modification'])
            ->each(function (MouvementCollectif $mouvement) use ($nomenclatures, $cumuler): void {
                $id = (int) ($nomenclatures[$mouvement->ligne_depense_id]
                    ?? $nomenclatures[$mouvement->nouvelle_ligne_depense_id]
                    ?? 0);

                if ($id === 0) {
                    return;
                }

                $montant = (float) $mouvement->montant_modification;
                $montant < 0 ? $cumuler($id, -$montant, 0.0) : $cumuler($id, 0.0, $montant);
            });

        return $parId;
    }

    private function montantsRecette(int $exerciceId): array
    {
        $previsions = PrevisionRecette::query()->sansExercice()->where('exercice_id', $exerciceId)->pluck('id');
        if ($previsions->isEmpty()) {
            return [];
        }

        $lignes = LignePrevisionRecette::query()
            ->whereIn('prevision_recette_id', $previsions)
            ->selectRaw('nomenclature_id, '
                . 'coalesce(sum(coalesce(montant_rectifie, montant_prevu_initial, 0)), 0) as prev, '
                . 'coalesce(sum(coalesce(montant_recouvre, 0)), 0) as recouvre, '
                . 'coalesce(sum(realisation), 0) as saisie, '
                . 'count(realisation) as nb_saisies')
            ->groupBy('nomenclature_id')
            ->get();

        $parId = [];
        foreach ($lignes as $ligne) {
            // Comme côté dépense, la décision est prise PAR NOMENCLATURE : une ligne qui porte sa
            // réalisation fixe celle de tout le code, les mois agrégés ne servent qu'en secours.
            // `count(realisation)` et non `sum()` : une réalisation saisie à 0 est une saisie.
            $parId[(int) $ligne->nomenclature_id] = [
                'prev' => (float) $ligne->prev,
                'real' => (int) $ligne->nb_saisies > 0 ? (float) $ligne->saisie : (float) $ligne->recouvre,
            ];
        }

        return $parId;
    }

    protected function note(string $type): string
    {
        return $type === 'depense'
            ? 'Prévisions : budget initial de l\'année du collectif, budget rectifié pour les années closes. '
              . 'Virements : virements exécutés et mouvements de collectifs adoptés, retirés à la ligne source, '
              . 'apportés à la ligne de destination. Réalisations : montant porté sur la ligne budgétaire à défaut '
              . 'd\'engagements définitifs.'
            : 'Prévisions : montant rectifié à défaut du montant prévu initialement. Réalisations : montant porté sur '
              . 'la ligne de prévision à défaut des montants recouvrés.';
    }

    protected function noteAbsentesPour(array $absentes): string
    {
        return 'Les colonnes des années ' . implode(', ', $absentes) . ' restent vides : aucun exercice n\'existe pour '
            . (count($absentes) > 1 ? 'ces années' : 'cette année')
            . '. Une année sans exercice n\'est pas chiffrée, et un total qui l\'inclut n\'est pas calculé non plus.';
    }

    /**
     * Le détail des mouvements du collectif, par imputation, pour l'annexe du PDF.
     */
    private function mouvementsDetailles(CollectifBudgetaire $collectif): array
    {
        $detail = [];
        foreach ($collectif->mouvements()
            ->with([
                'ligneDepense.nomenclature', 'ligneRecette.nomenclature',
                'virementBudgetaire.ligneSource.nomenclature', 'virementBudgetaire.ligneDestination.nomenclature',
            ])->get() as $mouvement) {
            $nomenclature = $mouvement->ligneDepense?->nomenclature ?? $mouvement->ligneRecette?->nomenclature;
            $code    = $nomenclature?->code;
            $libelle = $nomenclature ? $this->propre((string) $nomenclature->libelle) : null;

            // Un virement ne porte ni ligne de dépense ni ligne de recette : ses imputations
            // sont celles du virement budgétaire qu'il a généré.
            if ($mouvement->type === 'virement') {
                $source      = $mouvement->virementBudgetaire?->ligneSource?->nomenclature;
                $destination = $mouvement->virementBudgetaire?->ligneDestination?->nomenclature;
                if ($source || $destination) {
                    $code    = ($source?->code ?? '?') . ' → ' . ($destination?->code ?? '?');
                    $libelle = $this->propre(($source?->libelle ?? '') . ' → ' . ($destination?->libelle ?? ''));
                }
            }

            $detail[] = [
                'type'    => $mouvement->type,
                'code'    => $code,
                'libelle' => $libelle,
                'montant' => (float) $mouvement->montant_modification,
                'motif'   => $mouvement->motif,
                'statut'  => $mouvement->statut,
            ];
        }

        return $detail;
    }
}

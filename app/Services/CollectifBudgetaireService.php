<?php

namespace App\Services;

use App\Models\CollectifBudgetaire;
use App\Models\Engagement;
use App\Models\LigneBudgetaire;
use App\Models\LignePrevisionRecette;
use App\Models\NomenclatureBudgetaire;
use App\Models\PrevisionRecette;
use RuntimeException;

/**
 * Données de l'état « collectif budgétaire », au gabarit du classeur soumis :
 * fenêtre N-3 … N+1 centrée sur l'année de l'exercice du collectif, nourrie par
 * les budgets (`lignes_budgetaires`) et les prévisions de recettes
 * (`lignes_previsions_recettes`) — jamais par `previsions_budget_programme`,
 * l'écran de saisie des prévisions du budget programme.
 *
 * La trame elle-même est partagée avec l'état du budget programme (`EtatBudgetaireGabarit`) :
 * ici ne vivent que le collectif, sa fenêtre et l'origine de ses montants.
 */
class CollectifBudgetaireService extends EtatBudgetaireGabarit
{
    public function construire(CollectifBudgetaire|int $collectif, ?int $anneeDepart = null): array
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
        // Sans choix, l'état rend exactement la fenêtre qu'il a toujours rendue (N-3 … N+1), y compris
        // son cran 2023 : la porte du départ n'est pas une façon de changer l'état par défaut.
        $depart = $anneeDepart ?? $n - 3;
        if ($anneeDepart !== null) {
            $this->verifierDepart($collectif, $depart);
        }

        // Le départ COUPE les crans du passé, il ne fait pas glisser l'avenir : le bord droit reste
        // N+1, l'année courante reste celle du collectif. Un collectif 2026 qui démarre en 2024 rend
        // donc 2024 · 2025 · 2026 · 2027 — quatre colonnes au lieu de cinq, pas cinq colonnes décalées.
        $crans = ['n_3' => $n - 3, 'n_2' => $n - 2, 'n_1' => $n - 1, 'n' => $n, 'n1' => $n + 1];
        $annees = array_filter($crans, fn (int $annee): bool => $annee >= $depart);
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
            'bornes'        => [array_values($annees)[0], $crans['n1']],
            'coupe'         => $depart !== $crans['n_3'],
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
     * Les années de départ que l'état accepte pour ce collectif. Le bord droit de la fenêtre ne bouge
     * pas (N+1) : choisir un départ coupe une, deux ou trois colonnes du passé.
     *
     * Le cran gauche est celui de la fenêtre complète du classeur (N-3), pas une année de calendrier.
     * Mesuré sur kit_budget le 03/12 : l'exercice 2023 porte 107 lignes de dépenses,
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
     * Le plan de colonnes de la feuille : [genre, années portées, libellé d'en-tête].
     *
     * Reproduit le classeur soumis, où les deux feuilles n'ont pas la même fenêtre :
     * 3 années passées pour les dépenses avec un seul taux (celui de la dernière),
     * 2 années passées pour les recettes avec un taux par année. L'année en cours porte
     * le même couple que les années passées — prévision, réalisation à ce jour, taux —
     * puisque c'est justement celle que le collectif vient rééquilibrer. Une réalisation
     * n'est jamais demandée pour les années à venir.
     */
    protected function colonnes(string $type, array $annees): array
    {
        $colonnes = [
            ['code', null, 'Imputation'],
            ['libelle', null, 'Rubrique'],
        ];

        // Le départ a pu couper un ou plusieurs crans du passé : le plan ne rend que ceux qui restent,
        // et le taux des dépenses continue de s'accrocher à la dernière année passée présente.
        $crans = $type === 'depense' ? ['n_3', 'n_2', 'n_1'] : ['n_2', 'n_1'];
        $passnees = array_values(array_map(
            fn (string $cran): int => $annees[$cran],
            array_values(array_intersect($crans, array_keys($annees)))
        ));

        foreach ($passnees as $i => $annee) {
            $colonnes[] = ['prev', [$annee], 'Prévisions ' . $annee];
            $colonnes[] = ['real', [$annee], 'Réalisations ' . $annee];
            if ($type === 'recette' || $i === count($passnees) - 1) {
                $colonnes[] = ['taux', $annee, '%'];
            }
        }

        if (isset($annees['n'])) {
            $colonnes[] = ['prev', [$annees['n']], 'Prévisions ' . $annees['n']];
            $colonnes[] = ['real', [$annees['n']], 'Réalisations ' . $annees['n']];
            $colonnes[] = ['taux', $annees['n'], '%'];
        }
        $colonnes[] = ['prev', [$annees['n1']], 'Prévisions ' . $annees['n1']];

        if (isset($annees['n'])) {
            $colonnes[] = ['total', [$annees['n'], $annees['n1']],
                'TOTAL ' . $annees['n'] . '-' . $annees['n1']];
        }

        // Le troisième total des dépenses couvre N-1 … N+1 : inutile dès que le départ a mangé N-1,
        // il répéterait exactement l'assiette du total précédent.
        if ($type === 'depense' && isset($annees['n_1'], $annees['n'])) {
            $colonnes[] = ['total', [$annees['n_1'], $annees['n'], $annees['n1']],
                'TOTAL ' . $annees['n_1'] . '-' . $annees['n'] . '-' . $annees['n1']];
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
     * Prévision et réalisation d'un exercice, agrégées PAR CODE : deux lignes de
     * nomenclature portant le même code ne peuvent pas diviser le montant de l'état.
     *
     * @return array<string, array{prev: float, real: float}>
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
            if (! isset($parCode[$code])) {
                $parCode[$code] = ['prev' => 0.0, 'real' => 0.0];
            }
            $parCode[$code]['prev'] += $montants['prev'];
            $parCode[$code]['real'] += $montants['real'];
        }

        return $parCode;
    }

    /**
     * Dépenses d'un exercice : la prévision vient de la ligne budgétaire, la réalisation de la
     * ligne AUSSI quand elle la porte (colonnes 2023-2025 transcrites du classeur, où le SIGB
     * n'a jamais connu d'engagement), et des engagements définitifs sinon.
     *
     * Le secours est décidé PAR NOMENCLATURE et non par exercice : une ligne 2026 portant une
     * réalisation saisie n'irait pas s'additionner à ses propres engagements, ce qui compterait
     * deux fois la même exécution.
     *
     * @return array<int, array{prev: float, real: float}>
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
                . 'coalesce(sum(coalesce(budget_rectifie, budget_initial, 0)), 0) as prev, '
                . 'coalesce(sum(realisation), 0) as saisie, '
                . 'count(realisation) as nb_saisies')
            ->groupBy('nomenclature_id')
            ->get();

        $parId = [];
        $portees = [];
        foreach ($lignes as $ligne) {
            $id = (int) $ligne->nomenclature_id;
            $parId[$id] = ['prev' => (float) $ligne->prev, 'real' => 0.0];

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
            $parId[$id] ??= ['prev' => 0.0, 'real' => 0.0];
            $parId[$id]['real'] += (float) $montant;
        }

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
            ? 'Prévisions : budget rectifié à défaut de budget initial. Réalisations : montant porté sur la ligne '
              . 'budgétaire à défaut d\'engagements définitifs.'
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

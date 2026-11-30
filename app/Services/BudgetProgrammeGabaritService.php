<?php

namespace App\Services;

use App\Models\Exercice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Données de l'état « budget programme » au gabarit du classeur soumis : même trame que
 * l'état de collectif budgétaire, fenêtre élargie à N+2 (N-3 … N+2), nourrie par les règles
 * de saisie et de reconduction telles que l'écran /budget/budget-programme-page les lit déjà
 * (`BudgetProgrammeService::seriesParCode()`).
 *
 * Une colonne n'est rendue que si l'année est chiffrable : un exercice, ou une prévision
 * saisie pour elle. C'est ce qui distingue la fenêtre de cet état de celle du collectif,
 * où N+1 et N+2 peuvent exister sans exercice ouvert.
 */
class BudgetProgrammeGabaritService extends EtatBudgetaireGabarit
{
    private BudgetProgrammeService $ecran;

    /** L'année que la section en cours de construction est censée chiffrer. */
    private int $anneeRef;

    public function __construct(?BudgetProgrammeService $ecran = null)
    {
        $this->ecran = $ecran ?? new BudgetProgrammeService();
    }

    /**
     * L'année de référence de l'écran : celle de l'exercice actif, à défaut l'année courante.
     */
    public static function anneeReference(): int
    {
        return (int) (Exercice::getActif()?->annee ?? now()->year);
    }

    public function construire(?int $anneeRef = null): array
    {
        $n = $this->anneeRef = $anneeRef ?? static::anneeReference();
        $annees = [
            'n_3' => $n - 3, 'n_2' => $n - 2, 'n_1' => $n - 1,
            'n'   => $n,     'n1'  => $n + 1, 'n2'  => $n + 2,
        ];
        $exercices = $this->exercices($annees);
        $couvertes = $this->couvertes($annees, $exercices);
        $exercice  = $exercices->get($n);

        return [
            'annee_reference' => $n,
            'exercice' => [
                'id'      => $exercice?->id,
                'annee'   => $n,
                'libelle' => $exercice?->libelle,
            ],
            'annees'           => $annees,
            'annees_couvertes' => $couvertes,
            'bp_en_cours'      => $n . '-' . ($n + 2),
            // Vocabulaire de l'état : le bandeau de l'écran nomme la fenêtre, le cartouche
            // du classeur nomme la tranche de prévisions que l'état additionne.
            'titre_document'   => 'BUDGET PROGRAMME TRIENNAL ' . ($n - 2) . '-' . ($n + 2),
            'cartouche'        => 'Budget Programme ' . $n . '-' . ($n + 2),
            'note_absentes'    => $this->noteAbsentes($annees, $couvertes),
            'depenses'         => $this->section('depense', $annees, $exercices, $couvertes),
            'recettes'         => $this->section('recette', $annees, $exercices, $couvertes),
        ];
    }

    /**
     * Le plan de colonnes de la feuille : celui du classeur soumis, auxquels s'ajoutent la
     * prévision saisie de N+2 et le total triennal N-N+1-N+2 que l'écran calcule déjà.
     */
    protected function colonnes(string $type, array $annees): array
    {
        $colonnes = [
            ['code', null, 'Imputation'],
            ['libelle', null, 'Rubrique'],
        ];

        $passnees = $type === 'depense'
            ? [$annees['n_3'], $annees['n_2'], $annees['n_1']]
            : [$annees['n_2'], $annees['n_1']];

        foreach ($passnees as $i => $annee) {
            $colonnes[] = ['prev', [$annee], 'Prévisions ' . $annee];
            $colonnes[] = ['real', [$annee], 'Réalisations ' . $annee];
            if ($type === 'recette' || $i === count($passnees) - 1) {
                $colonnes[] = ['taux', $annee, '%'];
            }
        }

        foreach (['n', 'n1', 'n2'] as $cle) {
            $colonnes[] = ['prev', [$annees[$cle]], 'Prévisions ' . $annees[$cle]];
        }

        $colonnes[] = ['total', [$annees['n'], $annees['n1']], 'TOTAL ' . $annees['n'] . '-' . $annees['n1']];

        if ($type === 'depense') {
            $colonnes[] = ['total', [$annees['n_1'], $annees['n'], $annees['n1']],
                'TOTAL ' . $annees['n_1'] . '-' . $annees['n'] . '-' . $annees['n1']];
        }

        $colonnes[] = ['total', [$annees['n'], $annees['n1'], $annees['n2']],
            'TOTAL ' . $annees['n'] . '-' . $annees['n1'] . '-' . $annees['n2']];

        return $colonnes;
    }

    /**
     * Une année est chiffrable quand elle a un exercice, ou quand une prévision du budget
     * programme a été saisie pour elle : l'écran rend déjà ces saisies hors exercice.
     */
    protected function couvertes(array $annees, Collection $exercices): array
    {
        $saisies = array_map('intval', DB::table('previsions_budget_programme')
            ->whereIn('annee', array_values($annees))
            ->distinct()
            ->pluck('annee')
            ->all());

        return array_values(array_filter(
            array_values($annees),
            fn(int $annee): bool => $exercices->has($annee) || in_array($annee, $saisies, true)
        ));
    }

    protected function montantsParCode(string $type, int $annee, ?int $exerciceId): array
    {
        return $this->ecran->seriesParCode($type, $annee, $exerciceId, $annee <= $this->anneeRef);
    }

    protected function note(string $type): string
    {
        return $type === 'depense'
            ? 'Prévisions : prévision saisie du budget programme à défaut du budget initial. '
                . 'Réalisations : réalisation saisie à défaut des engagements définitifs.'
            : 'Prévisions : prévision saisie du budget programme à défaut du montant prévu initialement. '
                . 'Réalisations : réalisation saisie à défaut des montants recouvrés.';
    }

    protected function noteAbsentesPour(array $absentes): string
    {
        return 'Les colonnes des années ' . implode(', ', $absentes) . ' restent vides : il n\'existe '
            . 'ni exercice ni prévision saisie pour ' . (count($absentes) > 1 ? 'ces années' : 'cette année')
            . '. Une année non couverte n\'est pas chiffrée, et un total qui l\'inclut n\'est pas calculé non plus.';
    }
}

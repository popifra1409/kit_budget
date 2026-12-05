<?php

namespace App\Http\Controllers;

use App\Exports\TableauProgrammationExport;
use App\Models\ParametresStructure;
use App\Services\Programmation\EtatProgrammationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Les deux exports du tableau de programmation (#135 étape 7) : ils rendent le même état que l'écran
 * `/programmation/budget-programme` — un bloc par sous-programme, au gabarit du classeur soumis — parce
 * qu'ils partent du même payload, `EtatProgrammationService::rendus()`.
 *
 * L'ancien état triennal N-2 → N+2 par groupe de nomenclature (feuille DÉPENSES + feuille RECETTES) est
 * remplacé : les recettes n'ont pas de sous-programme et gardent leurs propres états.
 */
class BudgetProgrammeExportController extends Controller
{
    public function __construct(private EtatProgrammationService $service) {}

    /**
     * Export Excel — une feuille par sous-programme, dans les vingt colonnes du fichier.
     */
    public function exportExcel(Request $request)
    {
        abort_unless(auth()->user()?->can('exporter_budget_programme'), 403);

        $etat = $this->etat($request);

        return Excel::download(
            new TableauProgrammationExport($etat),
            "Budget_Programme_{$etat['annee']}_" . now()->format('Ymd_His') . '.xlsx'
        );
    }

    /**
     * Export PDF — mêmes blocs, mêmes cases, une page par sous-programme en A3 paysage.
     */
    public function exportPdf(Request $request)
    {
        abort_unless(auth()->user()?->can('exporter_budget_programme'), 403);

        $etat = $this->etat($request);

        $pdf = Pdf::loadView('pdf.tableau-programmation', [
            'etat'      => $etat,
            'structure' => $this->structure(),
        ])->setPaper('a3', 'landscape');

        return $pdf->download("Budget_Programme_{$etat['annee']}_" . now()->format('Ymd_His') . '.pdf');
    }

    /**
     * Preview JSON — les données de l'état, telles que les deux exports les lisent.
     */
    public function preview(Request $request)
    {
        return response()->json($this->etat($request));
    }

    /**
     * L'année demandée par l'écran (« changer l'année ») ; à défaut celle de l'exercice actif.
     */
    private function etat(Request $request): array
    {
        return $this->service->rendus($request->integer('annee') ?: null);
    }

    private function structure(): ?ParametresStructure
    {
        return ParametresStructure::where('actif', true)->first() ?? ParametresStructure::first();
    }
}

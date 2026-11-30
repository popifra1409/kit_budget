<?php

namespace App\Http\Controllers;

use App\Exports\CollectifBudgetaireExport;
use App\Models\ParametresStructure;
use App\Services\BudgetProgrammeGabaritService;
use App\Services\BudgetProgrammeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class BudgetProgrammeExportController extends Controller
{
    public function __construct(private BudgetProgrammeService $service) {}

    /**
     * Export Excel — Budget Programme Triennal, au gabarit du classeur soumis
     * (feuille RECETTES puis feuille DÉPENSES, comme l'état de collectif budgétaire).
     */
    public function exportExcel(Request $request)
    {
        abort_unless(auth()->user()?->can('exporter_budget_programme'), 403);

        $donnees = $this->donnees($request);
        $annee   = $donnees['annee_reference'];

        return Excel::download(
            new CollectifBudgetaireExport($donnees, $this->structure()?->sigle ?? 'CHUY'),
            "Budget_Programme_{$annee}_" . now()->format('Ymd_His') . '.xlsx'
        );
    }

    /**
     * Export PDF — mêmes tableaux, mêmes cases que l'Excel.
     */
    public function exportPdf(Request $request)
    {
        abort_unless(auth()->user()?->can('exporter_budget_programme'), 403);

        $donnees   = $this->donnees($request);
        $annee     = $donnees['annee_reference'];

        $pdf = Pdf::loadView('pdf.budget-programme-gabarit', [
            'donnees'   => $donnees,
            'structure' => $this->structure(),
        ])->setPaper('a4', 'landscape');

        return $pdf->download("Budget_Programme_{$annee}_" . now()->format('Ymd_His') . '.pdf');
    }

    /**
     * Preview JSON — données pour l'interface
     */
    public function preview(Request $request)
    {
        $annee    = (int) $request->get('annee', now()->year);
        $donnees  = $this->service->collecterDonnees($annee);

        return response()->json($donnees);
    }

    /**
     * L'année demandée par l'écran (« changer l'année ») ; à défaut celle de l'exercice actif.
     */
    private function donnees(Request $request): array
    {
        $annee = $request->integer('annee') ?: BudgetProgrammeGabaritService::anneeReference();

        return (new BudgetProgrammeGabaritService())->construire($annee);
    }

    private function structure(): ?ParametresStructure
    {
        return ParametresStructure::where('actif', true)->first() ?? ParametresStructure::first();
    }
}

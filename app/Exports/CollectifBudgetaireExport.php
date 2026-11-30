<?php

namespace App\Exports;

use App\Models\CollectifBudgetaire;
use App\Services\CollectifBudgetaireService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * État de collectif budgétaire — une feuille DÉPENSES, une feuille RECETTES,
 * dans l'ordre du classeur soumis (RECETTES puis DÉPENSES).
 */
class CollectifBudgetaireExport implements WithMultipleSheets
{
    private array $donnees;

    public function __construct(
        CollectifBudgetaire|int|array $collectif,
        private string $structure = 'CHUY',
    ) {
        $this->donnees = is_array($collectif)
            ? $collectif
            : app(CollectifBudgetaireService::class)->construire($collectif);
    }

    public function sheets(): array
    {
        return [
            new CollectifBudgetaireSheet($this->donnees, 'recette', $this->structure),
            new CollectifBudgetaireSheet($this->donnees, 'depense', $this->structure),
        ];
    }
}

<?php

namespace App\Exports\CadreLogique;

use App\Services\Planification\CadreLogiqueExercice;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Le premier onglet du classeur : une ligne par sous-programme, ses totaux déjà additionnés
 * par `CadreLogiqueExercice`. Les montants sortent en nombres pour qu'Excel les somme, et la
 * ligne « TOTAL de l'exercice » se pose dans les mêmes colonnes AE/CP que les lignes.
 *
 * Un sous-programme sans action garde sa ligne, marquée en observation : l'écarter rendrait
 * « rien à programmer » et « rien ici » identiques, comme au PDF.
 *
 * `WithStrictNullComparison` est porteur : le compareur par défaut du classeur traite `0`
 * comme une cellule vide, ce qui décalerait d'une colonne l'observation — et le total — de
 * tout sous-programme dont l'AE est à zéro.
 */
class CadreLogiqueSyntheseSheet implements FromCollection, WithHeadings, WithTitle, ShouldAutoSize, WithStrictNullComparison
{
    public const TITRE = 'Synthèse';

    public function __construct(protected CadreLogiqueExercice $rapport) {}

    public function title(): string
    {
        return self::TITRE;
    }

    public function headings(): array
    {
        return [
            'Sous-programme',
            'Libellé',
            'Action(s)',
            'Ligne(s) de tâche',
            'Ligne(s) sans compte lié',
            'AE (FCFA)',
            'CP (FCFA)',
            'Observation',
        ];
    }

    public function collection()
    {
        $lignes = $this->rapport->synthese()->map(fn(array $l) => [
            $l['code'],
            $l['libelle'],
            $l['actions'],
            $l['lignes'],
            $l['sans_compte'],
            $l['ae'],
            $l['cp'],
            $l['vide'] ? 'aucune action rattachée pour cet exercice' : null,
        ])->all();

        // La colonne 0 de l'observation laisse une ligne entièrement à blanc : 'TOTAL…' s'y écrit.
        $lignes[] = [
            'TOTAL de l\'exercice',
            null,
            array_sum(array_column($lignes, 2)),
            array_sum(array_column($lignes, 3)),
            array_sum(array_column($lignes, 4)),
            $this->rapport->totalAe(),
            $this->rapport->totalCp(),
            "exercice {$this->rapport->exercice->annee}",
        ];

        return collect($lignes);
    }
}

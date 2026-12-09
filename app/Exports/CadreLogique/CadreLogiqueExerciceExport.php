<?php

namespace App\Exports\CadreLogique;

use App\Services\Planification\CadreLogiqueExercice;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Le classeur de l'exercice : un onglet « Synthèse » puis UN onglet par sous-programme.
 *
 * Chaque onglet est le `CadreLogiqueEtenduExport` déjà vérifié pour ce sous-programme — mêmes
 * en-têtes de contexte répétés, mêmes nombres, même note de rattachement, même ligne TOTAL —
 * appliqué à la descente que rend `CadreLogiqueExercice`. Rien n'est recalculé ici : un chiffre
 * lu dans le classeur se relit à l'identique dans l'état d'un sous-programme seul.
 *
 * Les sous-programmes sans action ont quand même leur onglet, réduit à son TOTAL à blanc, pour
 * que l'onglet manque à personne ; l'onglet « Synthèse » les nomme en observation.
 */
class CadreLogiqueExerciceExport implements WithMultipleSheets
{
    public function __construct(protected CadreLogiqueExercice $rapport) {}

    /** @return array<int, object> */
    public function sheets(): array
    {
        $sheets = [new CadreLogiqueSyntheseSheet($this->rapport)];

        foreach ($this->rapport->rapports() as $un) {
            $sheets[] = new CadreLogiqueEtenduExport($un);
        }

        return $sheets;
    }
}

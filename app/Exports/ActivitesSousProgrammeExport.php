<?php

namespace App\Exports;

use App\Models\SousProgrammeEp;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class ActivitesSousProgrammeExport implements FromCollection, WithHeadings
{
    public function __construct(
        protected SousProgrammeEp $sousProgramme,
        protected Collection $activites,
    ) {}

    public function headings(): array
    {
        return ['Désignation', 'Objectif', 'Extrant(s)', 'Indicateurs', 'Baseline', 'Cible', 'Zone d\'exécution', 'Responsable'];
    }

    public function collection()
    {
        return $this->activites->map(fn($act) => [
            $act->libelle,
            $act->objectif,
            $act->extrants->pluck('libelle')->implode(' | '),
            $act->indicateurs->pluck('libelle')->implode(' | '),
            $this->valeurs($act->indicateurs, 'valeur_reference'),
            $this->valeurs($act->indicateurs, 'valeur_cible'),
            $act->zone_execution,
            $act->responsable?->nom_complet,
        ]);
    }

    /**
     * Une valeur par indicateur, dans l'ordre des libellés : la valeur absente reste marquée « — »
     * à sa place (le 0 est une donnée, le cast `decimal:2` le rend en chaîne « 0.00 », qui est vraie).
     * Une colonne entièrement non renseignée laisse la cellule vide, comme avant.
     */
    private function valeurs(Collection $indicateurs, string $champ): string
    {
        $valeurs = $indicateurs->map(fn($i) => $i->$champ ?? '—');

        return $valeurs->contains(fn($v) => $v !== '—') ? $valeurs->implode(' | ') : '';
    }
}

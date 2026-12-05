<?php

namespace App\Exports;

use App\Services\Programmation\EtatProgrammationService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Le tableau de programmation en classeur : **une feuille par sous-programme**, chacune dans la trame du
 * fichier soumis (`SP1`…`SP4` de « Tableau de programmation CDMT_2027-2029 ») — les vingt intitulés en
 * deux lignes d'en-tête, une rangée par niveau de l'arbre.
 *
 * #135 étape 7 : ce classeur remplace l'ancien état triennal N-2 → N+2 (feuille DÉPENSES + feuille RECETTES).
 * Les recettes ne sont pas oubliées : elles n'ont pas de sous-programme, elles gardent leurs propres états
 * (état des recettes saisies, recettes réelles, registre de l'AC).
 */
class TableauProgrammationExport implements WithMultipleSheets
{
    public function __construct(private array $donnees) {}

    /** @return list<TableauProgrammationFeuille> */
    public function sheets(): array
    {
        $feuilles = [];
        $prises   = [];

        foreach ($this->donnees['blocs'] as $bloc) {
            $titre        = EtatProgrammationService::titreFeuille($bloc, $prises);
            $prises[]     = $titre;
            $feuilles[]   = new TableauProgrammationFeuille($bloc, $titre, $this->donnees);
        }

        if ($feuilles === []) {
            $feuilles[] = new TableauProgrammationFeuille(
                ['code' => '', 'titre' => 'Aucun sous-programme programmé', 'objectif' => '',
                 'hors_bloque' => true, 'rangs' => []],
                'Aucun bloc', $this->donnees
            );
        }

        return $feuilles;
    }
}

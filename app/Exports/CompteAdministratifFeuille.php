<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

/**
 * Feuilles de travail du classeur de compte administratif : même gabarit que ClotureFeuille, mais avec la
 * comparaison stricte du null. Sans elle, un solde mesuré à 0 F disparaît de la cellule et se confond avec
 * une colonne que le SIGB ne sait pas renseigner — la nuance que porte la trame annexe 11.
 */
class CompteAdministratifFeuille extends ClotureFeuille implements WithStrictNullComparison
{
}

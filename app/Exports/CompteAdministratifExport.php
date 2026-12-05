<?php

namespace App\Exports;

use App\Services\Budget\CompteAdministratifService as CA;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Classeur de compte administratif : la feuille « annexe 11 » d'abord (la trame soumise, celle qui porte
 * le résultat R), puis les feuilles de travail du SIGB — synthèse, recettes, dépenses — qui détaillent
 * chaque rang de la trame ligne par ligne.
 */
class CompteAdministratifExport implements WithMultipleSheets
{
    public function __construct(protected array $ca) {}

    public function sheets(): array
    {
        $R = $this->ca['recettes'];
        $D = $this->ca['depenses'];
        $res = $this->ca['resultat'];
        $A = $this->ca['annexe11'];
        $colsD = ['initial', 'collectifs', 'virements', 'definitif', 'engage', 'liquide', 'ordonnance', 'paye', 'reste_a_payer', 'report', 'annule'];
        $entD = ['Initiaux', 'Collectifs', 'Virements', 'Définitifs', 'Engagés', 'Liquidés', 'Ordonnancés', 'Payés', 'Restes à payer', 'Reportés', 'Annulés'];
        $colsR = ['initial', 'collectifs', 'definitif', 'attendu', 'recouvre', 'rar', 'encaisse_ac'];
        $entR = ['Initiales', 'Collectifs', 'Définitives', 'Attendues', 'Recouvrées', 'Restes à recouvrer', 'Encaissé par l\'AC'];
        // Une cellule vide dit « sans source », un 0 dit « mesuré à zéro » : la nuance portée par la trame
        // ne se perd pas ici.
        $val = fn(array $l, array $cols) => array_map(fn($c) => isset($l[$c]) ? (float) $l[$c] : null, $cols);

        $synthese = [
            ['Exercice', $this->ca['exercice']->annee],
            ['Budget', $this->ca['budget']->code . ' — ' . $this->ca['budget']->libelle],
            ['', ''],
            ['Recettes : prévisions définitives', $R['totaux']['definitif']],
            ['Recettes recouvrées (SIGB)', $res['recettes_recouvrees']],
            ['Recettes encaissées d\'après le registre de l\'AC', $A['resultat']['recettes_encaissees']],
            ['Dépenses : crédits définitifs', $D['totaux']['definitif']],
            ['Dépenses payées', $res['depenses_payees']],
            ['Résultat (R) du tableau = (1) − (2)', $A['resultat']['R']],
            ['Résultat de caisse (SIGB)', $res['resultat_caisse']],
            ['Restes à recouvrer', $res['restes_a_recouvrer']],
            ['Restes à payer', $res['restes_a_payer']],
            ['Résultat corrigé', $res['resultat_corrige']],
            ['', ''],
            ["Taux d'exécution des recettes (%)", $this->ca['taux']['execution_recettes']],
            ["Taux d'engagement (%)", $this->ca['taux']['engagement']],
            ['Taux de paiement (%)', $this->ca['taux']['paiement']],
            ["Taux de recouvrement d'après le registre de l'AC (%)", collect($A['informations']['recettes'])
                ->first(fn($i) => str_contains($i['libelle'], 'Taux de recouvrement'))['taux'] ?? null],
        ];

        $recettes = $R['lignes']->map(fn($l) => array_merge([(string) $l['code'], $l['libelle'], $l['titre'] ? 'T' . $l['titre'] : ''], $val($l, $colsR)))->all();
        $recettes[] = array_merge(['', 'TOTAL', ''], $val($R['totaux'], $colsR));

        $depenses = $D['lignes']->map(fn($l) => array_merge([(string) $l['code'], $l['libelle'], $l['titre'] ? 'T' . $l['titre'] : '', $l['sous_programme'] ?? ''], $val($l, $colsD)))->all();
        $depenses[] = array_merge(['', 'TOTAL', '', ''], $val($D['totaux'], $colsD));

        $parTitre = $D['parTitre']->map(fn($t) => array_merge([$t['libelle']], $val($t, $colsD)))->all();
        $parTitre[] = array_merge(['TOTAL'], $val($D['totaux'], $colsD));

        $colsSp = ['definitif', 'engage', 'paye', 'reste_a_payer', 'report', 'annule'];
        $parSp = $D['parSousProgramme']->map(fn($s) => array_merge([$s['libelle']], $val($s, $colsSp)))->all();

        return [
            new CompteAdministratifAnnexe11Feuille($this->ca),
            new CompteAdministratifFeuille('Synthèse', ['Élément', 'Valeur'], $synthese, [], 'B'),
            new CompteAdministratifFeuille('Recettes', array_merge(['Compte', 'Libellé', 'Titre'], $entR), $recettes, [count($recettes) + 1], 'D'),
            new CompteAdministratifFeuille('Dépenses par titre', array_merge(['Titre'], $entD), $parTitre, [count($parTitre) + 1], 'B'),
            new CompteAdministratifFeuille('Par sous-programme', ['Sous-programme', 'Définitifs', 'Engagés', 'Payés', 'Restes à payer', 'Reportés', 'Annulés'], $parSp, [], 'B'),
            new CompteAdministratifFeuille('Dépenses par ligne', array_merge(['Compte', 'Libellé', 'Titre', 'Sous-programme'], $entD), $depenses, [count($depenses) + 1], 'E'),
        ];
    }
}

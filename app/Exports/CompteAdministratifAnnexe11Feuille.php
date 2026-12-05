<?php

namespace App\Exports;

use App\Services\Budget\CompteAdministratifService as CA;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Feuille « annexe 11 » du classeur de compte administratif : la trame soumise, sept colonnes,
 * bandes ORDONNATEUR (B:E) et COMPTABLE PUBLIC (F:G), deux lignes Total dans les dépenses.
 *
 * Les cases sans source au SIGB restent VIDES (null), jamais 0 : une cellule Excel vide et une cellule à
 * zéro ne se lisent pas pareil. C'est le service qui décide de ce qui est vide, la feuille ne fait que le rendre.
 * `WithStrictNullComparison` est indispensable : sans lui PhpSpreadsheet compare en souple et efface
 * silencieusement le 0 d'une colonne payée, qui devient identique à une colonne sans source.
 */
class CompteAdministratifAnnexe11Feuille implements FromArray, WithTitle, WithColumnWidths, WithEvents, WithStrictNullComparison
{
    private const BLEU_NUIT = '1F3A68';
    private const BANDE     = 'D9E2F3';
    private const EN_TETE   = 'E5E7EB';
    private const COLONNES  = 7;

    /** indices de ligne, tels que posés par array() et relus par registerEvents(). */
    private array $plan = [
        'titre'       => [],
        'groupes'     => [],
        'enteteR'     => [],
        'enteteD'     => [],
        'dataR'       => [],
        'dataD'       => [],
        'totaux'      => [],
        'bandes'      => [],
        'valeurR'     => [],
        'infos'       => [],
        'pourcent'    => [],
        'notes'       => [],
    ];

    public function __construct(private array $ca) {}

    public function title(): string
    {
        return 'Annexe 11 — Compte admin';
    }

    public function array(): array
    {
        $A = $this->ca['annexe11'];
        $annee = $this->ca['exercice']->annee;
        $cR = CA::EN_TETES_RECETTES;
        $cD = CA::EN_TETES_DEPENSES;

        $lignes = [];
        $pos = function (array $rangee, string ...$genres) use (&$lignes) {
            $lignes[] = $rangee;
            foreach ($genres as $genre) {
                $this->plan[$genre][] = count($lignes);
            }

            return count($lignes);
        };

        $pos(['COMPTE-ADMINISTRATIF BUDGÉTAIRE ' . $annee], 'titre', 'bandes');
        $pos([null, 'ORDONNATEUR', null, null, null, 'COMPTABLE PUBLIC', null], 'groupes');

        $pos(['RECETTES (1)', $cR['previsions'], $cR['emission_titres'], null, null, $cR['prises_en_charge'], $cR['encaissement']], 'enteteR');
        foreach ($A['recettes']['rangs'] as $r) {
            $pos([$r['libelle'], $r['previsions'], $r['emission_titres'], null, null, $r['prises_en_charge'], $r['encaissement']],
                'dataR', ...($r['libelle'] === 'Total' ? ['totaux'] : []));
        }

        $pos(array_merge(['DÉPENSES (2)'], array_values($cD)), 'enteteD');
        foreach ($A['depenses']['rangs'] as $r) {
            $pos(array_merge([$r['libelle']], array_map(fn($c) => $r[$c], array_keys($cD))),
                'dataD', ...($r['libelle'] === 'Total' ? ['totaux'] : []));
        }

        $pos(["RESULTAT BUDGETAIRE DE L'EXERCICE {$annee} (R) = (1) − (2)"], 'bandes');
        $pos(["(1) encaissé par l'Agent Comptable − (2) payé", null, null, null, null, $A['resultat']['R'], null], 'valeurR');

        $pos(['ANNEXE AU COMPTE ADMINISTRATIF'], 'bandes');

        $pos(['INFORMATIONS COMPLÉMENTAIRES SUR LES RECETTES : Restes à recouvrer, taux de recouvrement, Admission en Non Valeur, etc.'], 'bandes');
        foreach ($A['informations']['recettes'] as $info) {
            $taux = array_key_exists('taux', $info);
            $pos(array_merge([$info['libelle']], [null, null, null, null], [$taux ? $info['taux'] : $info['montant'], null]),
                'infos', ...($taux ? ['pourcent'] : []));
        }

        $pos(["INFORMATIONS COMPLÉMENTAIRES SUR LES DEPENSES : information sur les Autorisations d'engagement pluriannuelles, les AE, …, Reste A Payer, etc."], 'bandes');
        foreach ($A['informations']['depenses'] as $info) {
            $pos(array_merge([$info['libelle']], [null, null, null, null], [$info['montant'], null]), 'infos');
        }

        if ($A['resultat']['R'] === null) {
            $pos(['Le résultat (R) reste vide : le registre des recettes perçues par l\'Agent Comptable n\'est pas alimenté pour cet exercice.'], 'notes');
        }
        $hors = $A['hors_grille']['recettes']->count() + $A['hors_grille']['depenses']->count();
        if ($hors) {
            $pos(["Lignes sans titre de nomenclature, non projetées sur un rang du tableau : {$hors}."], 'notes');
        }
        $pos(['Les colonnes sans information disponible au SIGB sont laissées vides : les deux « Prises en charge » n\'ont pas de source, « Liquidation » est vide tant qu\'aucune pièce n\'existe, « Encaissement » est tenu par le registre de l\'Agent Comptable.'], 'notes');

        return $lignes;
    }

    public function columnWidths(): array
    {
        return ['A' => 34, 'B' => 20, 'C' => 20, 'D' => 16, 'E' => 18, 'F' => 18, 'G' => 18];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $fin = Coordinate::stringFromColumnIndex(self::COLONNES);
                $derniere = $event->sheet->getHighestRow();

                foreach ($this->plan['bandes'] as $ligne) {
                    $sheet->mergeCells("A{$ligne}:{$fin}{$ligne}");
                    $sheet->getStyle("A{$ligne}")->applyFromArray([
                        'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::BLEU_NUIT]],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                }
                foreach ($this->plan['titre'] as $ligne) {
                    $sheet->getStyle("A{$ligne}")->applyFromArray([
                        'font'      => ['size' => 12],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                }

                // la valeur de R se lit dans F:G : elle garde la bande mais accepte un nombre
                foreach ($this->plan['valeurR'] as $ligne) {
                    $sheet->mergeCells("A{$ligne}:E{$ligne}");
                    $sheet->mergeCells("F{$ligne}:G{$ligne}");
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::BLEU_NUIT]],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $sheet->getStyle("F{$ligne}")->applyFromArray([
                        'numberFormat' => ['formatCode' => '#,##0'],
                        'alignment'    => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                    ]);
                }

                foreach ($this->plan['groupes'] as $ligne) {
                    $sheet->mergeCells("B{$ligne}:E{$ligne}");
                    $sheet->mergeCells("F{$ligne}:G{$ligne}");
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font'      => ['bold' => true],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::EN_TETE]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                }

                // « Émission des titres » occupe trois colonnes côté recettes, jamais côté dépenses
                foreach ($this->plan['enteteR'] as $ligne) {
                    $sheet->mergeCells("C{$ligne}:E{$ligne}");
                }
                foreach ($this->plan['dataR'] as $ligne) {
                    $sheet->mergeCells("C{$ligne}:E{$ligne}");
                }
                foreach (array_merge($this->plan['enteteR'], $this->plan['enteteD']) as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font'      => ['bold' => true],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::EN_TETE]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    ]);
                    $sheet->getRowDimension($ligne)->setRowHeight(28);
                }

                foreach ($this->plan['infos'] as $ligne) {
                    $sheet->mergeCells("A{$ligne}:E{$ligne}");
                    $sheet->mergeCells("F{$ligne}:G{$ligne}");
                    $sheet->getStyle("F{$ligne}")->applyFromArray([
                        'numberFormat' => ['formatCode' => '#,##0'],
                        'alignment'    => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                    ]);
                }
                // une ligne d'information en taux ne se met pas en francs
                foreach ($this->plan['pourcent'] as $ligne) {
                    $sheet->getStyle("F{$ligne}")->applyFromArray(['numberFormat' => ['formatCode' => '0.0" %"']]);
                }

                foreach (array_merge($this->plan['dataR'], $this->plan['dataD']) as $ligne) {
                    $sheet->getStyle("B{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'alignment'    => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                        'numberFormat' => ['formatCode' => '#,##0'],
                    ]);
                }
                foreach ($this->plan['totaux'] as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::BANDE]],
                    ]);
                }

                foreach ($this->plan['notes'] as $ligne) {
                    $sheet->mergeCells("A{$ligne}:{$fin}{$ligne}");
                    $sheet->getStyle("A{$ligne}")->applyFromArray([
                        'font'      => ['italic' => true, 'size' => 8, 'color' => ['rgb' => '555555']],
                        'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
                    ]);
                    $sheet->getRowDimension($ligne)->setRowHeight(26);
                }

                $sheet->getStyle("A1:{$fin}{$derniere}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
                $sheet->getStyle("A1:{$fin}{$derniere}")->getFont()->setName('Arial');
                $sheet->getStyle('A:A')->getAlignment()->setWrapText(true);

                $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
                $sheet->freezePane('B4');
            },
        ];
    }
}

<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Maatwebsite\Excel\Events\AfterSheet;

/**
 * Feuille « DÉPENSES » ou « RECETTES » de l'état au gabarit du classeur soumis :
 * fenêtre d'années passées (prévision + réalisation), puis les années à venir en
 * prévision seule, puis les totaux.
 *
 * Les deux feuilles du classeur n'ont pas la même fenêtre — dépenses 3 années passées
 * avec un seul taux, recettes 2 années passées avec un taux par année — et ce plan est
 * reproduit tel quel.
 *
 * Le titre de la feuille se lit dans `$donnees` : la même trame habille un collectif
 * budgétaire ou un budget programme, et ne peut plus annoncer un document différent.
 */
class CollectifBudgetaireSheet implements FromArray, WithTitle, WithStyles, WithColumnWidths, WithEvents
{
    private const BLEU_NUIT = '1e3a5f';
    private const VERT = '166534';

    private array $repere = [
        'titre'           => 1,
        'sous_titre'      => 2,
        'en_tetes'        => [],
        'groupes'         => [],
        'rubriques'       => [],
        'total_rubrique'  => [],
        'total_groupe'    => [],
        'zeros'           => [],
        'total_general'   => 0,
        'premiere_ligne'  => 0,
    ];

    public function __construct(
        private array  $donnees,
        private string $type,
        private string $structure = 'CHUY',
    ) {}

    public function title(): string
    {
        return $this->type === 'depense' ? 'DEPENSES' : 'RECETTES';
    }

    /**
     * Le plan de colonnes vient du service : l'Excel et le PDF doivent aligner
     * exactement leurs fenêtres d'années.
     */
    private function plan(): array
    {
        return $this->donnees[$this->type === 'depense' ? 'depenses' : 'recettes']['colonnes'];
    }

    public function array(): array
    {
        $section = $this->donnees[$this->type === 'depense' ? 'depenses' : 'recettes'];
        $plan    = $this->plan();
        $bp      = $this->donnees['cartouche'];

        $rows = [];
        $tete = fn(): array => array_map(fn($c) => $c[2], $plan);

        $rows[] = [$this->structure . ' — ' . $this->donnees['titre_document'] . ' — ' . $this->title()];
        $rows[] = [$bp];
        $rows[] = [''];

        $premiere = true;
        foreach ($section['lignes'] as $ligne) {
            if ($ligne['niveau'] === 'groupe') {
                if (! $premiere) {
                    $rows[] = [''];
                }
                $premiere = false;
                $this->repere['groupes'][] = count($rows) + 1;
                $rows[] = [$ligne['libelle']];
                $this->repere['en_tetes'][] = count($rows) + 2;
                $rows[] = [$bp];
                $rows[] = $tete();
                continue;
            }

            if ($this->repere['en_tetes'] === []) {
                // Aucune bande de groupe n'a survécu (état entièrement masqué) : l'en-tête de
                // colonnes doit quand même précéder les lignes rendues, sinon `premiere_ligne`
                // n'a plus d'ancrage et la feuille ne se rend plus.
                $rows[] = [$bp];
                $this->repere['en_tetes'][] = count($rows) + 1;
                $rows[] = $tete();
            }

            if ($ligne['niveau'] === 'titre' || $ligne['niveau'] === 'rubrique') {
                $this->repere['rubriques'][] = count($rows) + 1;
            }
            if ($ligne['niveau'] === 'total_rubrique') {
                $this->repere['total_rubrique'][] = count($rows) + 1;
            }
            if ($ligne['niveau'] === 'total_groupe') {
                $this->repere['total_groupe'][] = count($rows) + 1;
            }
            if ($ligne['niveau'] === 'total_general') {
                $this->repere['total_general'] = count($rows) + 2;
                $rows[] = [''];
            }

            $r = count($rows) + 1;
            foreach ($ligne['cellules'] as $i => $v) {
                // Le gabarit soumis affiche 0 pour une année couverte sans montant :
                // fromArray() compare « 0 != null » et sauterait la case, on la réécrit après coup.
                if (is_numeric($v) && ! is_string($v) && (float) $v === 0.0) {
                    $this->repere['zeros'][] = Coordinate::stringFromColumnIndex($i + 1) . $r;
                }
            }

            $rows[] = $ligne['cellules'];
        }

        $this->repere['premiere_ligne'] = $this->repere['en_tetes'][0] + 1;

        return $rows;
    }

    private function derniereColonne(): string
    {
        return Coordinate::stringFromColumnIndex(count($this->plan()));
    }

    public function columnWidths(): array
    {
        $largeurs = ['A' => 13, 'B' => 54];
        foreach ($this->plan() as $i => $col) {
            if ($i < 2) continue;
            $largeurs[Coordinate::stringFromColumnIndex($i + 1)] = $col[0] === 'taux' ? 9 : 17;
        }
        return $largeurs;
    }

    public function styles(Worksheet $sheet): array
    {
        $couleur = $this->type === 'depense' ? self::BLEU_NUIT : self::VERT;

        return [
            1 => [
                'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => $couleur]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ],
            2 => [
                'font'      => ['bold' => true, 'size' => 11],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $fin   = $this->derniereColonne();
                $couleur = $this->type === 'depense' ? self::BLEU_NUIT : self::VERT;
                $derniere = $sheet->getHighestRow();

                foreach ($this->repere['zeros'] as $coord) {
                    $sheet->getCell($coord)->setValueExplicit(0, DataType::TYPE_NUMERIC);
                }

                $sheet->mergeCells("A1:{$fin}1");
                $sheet->mergeCells("A2:{$fin}2");

                foreach ($this->repere['groupes'] as $ligne) {
                    $sheet->mergeCells("A{$ligne}:{$fin}{$ligne}");
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font'  => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                        'fill'  => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => $couleur]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                }

                foreach ($this->repere['en_tetes'] as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font'  => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                        'fill'  => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => $couleur]],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical'   => Alignment::VERTICAL_CENTER,
                            'wrapText'   => true,
                        ],
                    ]);
                    $sheet->getRowDimension($ligne)->setRowHeight(30);
                }

                foreach ($this->repere['rubriques'] as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => 'E5E7EB']],
                    ]);
                }

                foreach (array_merge($this->repere['total_rubrique'], $this->repere['total_groupe']) as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => $couleur]],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => 'F3F4F6']],
                    ]);
                }

                if ($this->repere['total_general'] > 0) {
                    $l = $this->repere['total_general'];
                    $sheet->getStyle("A{$l}:{$fin}{$l}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => $couleur]],
                    ]);
                }

                $plan = $this->plan();
                foreach ($plan as $i => $col) {
                    $lettre = Coordinate::stringFromColumnIndex($i + 1);
                    if ($i < 2) continue;
                    $format = $col[0] === 'taux' ? NumberFormat::FORMAT_PERCENTAGE_00 : '#,##0';
                    $sheet->getStyle("{$lettre}{$this->repere['premiere_ligne']}:{$lettre}{$derniere}")
                        ->getNumberFormat()->setFormatCode($format);
                }

                $sheet->getStyle("A{$this->repere['premiere_ligne']}:{$fin}{$derniere}")
                    ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)
                    ->getColor()->setRGB('CCCCCC');

                $sheet->getStyle("B{$this->repere['premiere_ligne']}:B{$derniere}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

                $sheet->getStyle("A1:{$fin}{$derniere}")->getFont()->setName('Arial')->setSize(9);
                foreach ($this->repere['groupes'] as $ligne) {
                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->getFont()->setSize(11);
                }

                $premiere = $this->repere['en_tetes'][0] ?? 3;
                $sheet->freezePane('C' . ($premiere + 1));

                $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
            },
        ];
    }
}

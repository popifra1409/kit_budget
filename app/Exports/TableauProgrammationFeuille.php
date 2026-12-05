<?php

namespace App\Exports;

use App\Services\Programmation\EtatProgrammationService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Maatwebsite\Excel\Events\AfterSheet;

/**
 * Une feuille du tableau de programmation, calquée sur la feuille `SPn` du classeur soumis : titre du
 * sous-programme en ligne 1, son objectif en ligne 2, deux lignes d'en-tête (les neuf intitulés descriptifs
 * fusionnés sur les lignes 3-4, puis l'année fusionnée sur ses sens `AE · CP · LR/MN`), et une rangée par
 * niveau de l'arbre — l'escalier du fichier, où seule la colonne du niveau porte son libellé.
 *
 * Le zéro ne s'écrit pas : `fromArray()` compare en souple, une case vide est ce que la feuille soumise
 * montre sur ses années non couvertes. L'écran, lui, imprime « — », parce qu'un blanc sur papier se lit
 * comme une absence.
 */
class TableauProgrammationFeuille implements FromArray, WithTitle, WithColumnWidths, WithEvents
{
    private const BLEU_NUIT = '1e3a5f';
    private const EN_TETE   = 'AFABAB';
    private const ACTION    = 'DAE3F3';
    private const ACTIVITE  = 'EDEDED';

    /** Les deux lignes hautes sont 1-titre, 2-objectif, 3-4 en-têtes : la première rangée est en 5. */
    private const PREMIERE_LIGNE = 5;

    private array $colonnes;
    private array $repere;

    public function __construct(
        private array $bloc,
        private string $titreFeuille,
        private array $donnees,
    ) {
        $this->colonnes = array_merge(
            array_map(fn (array $champ) => ['genre' => $champ[2], 'libelle' => $champ[0], 'sens' => ''],
                EtatProgrammationService::CHAMPS),
            array_map(fn (array $col) => ['genre' => 'nombre', 'libelle' => $col['annee'], 'sens' => $col['sens']],
                EtatProgrammationService::colonnesDeMontant((int) $this->donnees['annee'], $this->donnees['years'])),
        );

        $this->repere = [
            'derniere' => self::PREMIERE_LIGNE + count($this->bloc['rangs']) - 1,
            'colonnes' => count($this->colonnes),
            // « Coût total » est une colonne de francs perdue au milieu des libellés
            'cout'     => Coordinate::stringFromColumnIndex(
                array_search('cout_total', array_column(EtatProgrammationService::CHAMPS, 1), true) + 1),
        ];
    }

    public function title(): string
    {
        return $this->titreFeuille;
    }

    public function array(): array
    {
        $annee  = (int) $this->donnees['annee'];
        $years  = $this->donnees['years'];
        [$haute, $basse] = EtatProgrammationService::entetes($annee, $years);

        $rows = [
            [$this->bloc['titre']],
            ['Objectif du Sous-programme: ' . rtrim($this->bloc['objectif'])],
            $haute,
            $basse,
        ];

        foreach ($this->bloc['rangs'] as $rang) {
            $rows[] = EtatProgrammationService::rangeeDeValeurs($rang, $annee, $years);
        }

        $rows[] = [$this->source()];
        $rows[] = [$this->controle()];

        return $rows;
    }

    /** D'où viennent les montants — le document, ou son absence. */
    private function source(): string
    {
        $cdmt = $this->donnees['cdmt'] ?? null;

        return $cdmt
            ? "CDMT {$cdmt['numero']} · version {$cdmt['version']} · {$cdmt['statut']} — exercice {$this->donnees['annee']}"
                . ' · rappel N venu des tâches porteuses, montants projetés lus au document'
            : "Aucun CDMT pour {$this->donnees['annee']} : seuls les rappels de l'exercice (tâches porteuses) remplissent l'état."
                . ' Les montants se saisissent dans « Programmation du CDMT ».';
    }

    /** Le contrôle du collectif, affiché sans jamais bloquer : c'est la règle de #135. */
    private function controle(): string
    {
        $collectif = $this->donnees['collectif'] ?? [];

        $message = 'Contrôle collectif — collectif (CP par compte) ' . $this->fr($collectif['total_collectif'] ?? 0)
            . ' F · tâches porteuses (CP) ' . $this->fr($collectif['total_prevu'] ?? 0)
            . ' F · écart ' . $this->fr($collectif['ecart'] ?? 0)
            . ' F — indicateur de contrôle, non bloquant.';

        $numero = $this->donnees['plafond']['numero'] ?? null;

        return $message . ($numero
            ? ' Plafond CBMT ' . $numero . '.'
            : ' Aucun plafond CBMT lu pour cet exercice.');
    }

    private function fr(mixed $valeur): string
    {
        return number_format((float) $valeur, 0, ',', ' ');
    }

    public function columnWidths(): array
    {
        $largeurs = ['A' => 29, 'B' => 33, 'C' => 48, 'D' => 14, 'E' => 16, 'F' => 30, 'G' => 17, 'H' => 8, 'I' => 22];

        foreach ($this->colonnes as $i => $col) {
            if ($i < count(EtatProgrammationService::CHAMPS)) continue;
            $largeurs[Coordinate::stringFromColumnIndex($i + 1)] = 15;
        }

        return $largeurs;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet    = $event->sheet->getDelegate();
                $fin      = Coordinate::stringFromColumnIndex($this->repere['colonnes']);
                $debut    = self::PREMIERE_LIGNE;
                $derniere = $this->repere['derniere'];

                $sheet->mergeCells("A1:{$fin}1");
                $sheet->mergeCells("A2:{$fin}2");
                $sheet->getStyle('A1')->applyFromArray([
                    'font'      => ['bold' => true, 'size' => 12, 'color' => ['rgb' => self::BLEU_NUIT]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
                ]);
                $sheet->getStyle('A2')->applyFromArray([
                    'font'      => ['italic' => true, 'size' => 9, 'color' => ['rgb' => '475569']],
                    'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
                ]);
                $sheet->getRowDimension(2)->setRowHeight(26);

                // Les deux lignes d'en-tête : intitulés fusionnés sur 3-4, année fusionnée sur ses sens
                $sheet->getStyle("A3:{$fin}4")->applyFromArray([
                    'font'      => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '000000']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::EN_TETE]],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                        'wrapText'   => true,
                    ],
                ]);
                foreach (array_slice($this->colonnes, 0, count(EtatProgrammationService::CHAMPS)) as $i => $col) {
                    $lettre = Coordinate::stringFromColumnIndex($i + 1);
                    $sheet->mergeCells("{$lettre}3:{$lettre}4");
                }
                foreach (EtatProgrammationService::groupesAnnees(
                    (int) $this->donnees['annee'], $this->donnees['years']) as $groupe) {
                    $de = Coordinate::stringFromColumnIndex($groupe['debut']);
                    $a  = Coordinate::stringFromColumnIndex($groupe['fin']);
                    if ($de !== $a) {
                        $sheet->mergeCells("{$de}3:{$a}3");
                    }
                }
                $sheet->getRowDimension(3)->setRowHeight(22);
                $sheet->getRowDimension(4)->setRowHeight(14);

                // Une teinte par niveau de l'arbre, comme sur la feuille soumise
                foreach ($this->bloc['rangs'] as $i => $rang) {
                    $ligne = $debut + $i;
                    $style = match ($rang['niveau']) {
                        'action'   => ['fill' => self::ACTION,   'font' => '1e3a5f'],
                        'activite' => ['fill' => self::ACTIVITE, 'font' => '1e3a5f'],
                        'total'    => ['fill' => self::BLEU_NUIT, 'font' => 'FFFFFF'],
                        default    => null,
                    };

                    if ($style === null) continue;

                    $sheet->getStyle("A{$ligne}:{$fin}{$ligne}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => $style['font']]],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => $style['fill']]],
                    ]);
                }

                $descriptif = Coordinate::stringFromColumnIndex(count(EtatProgrammationService::CHAMPS));
                $argent     = Coordinate::stringFromColumnIndex(count(EtatProgrammationService::CHAMPS) + 1);

                $sheet->getStyle("A{$debut}:{$descriptif}{$derniere}")->applyFromArray([
                    'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
                ]);
                foreach ([[$this->repere['cout'], $this->repere['cout']], [$argent, $fin]] as [$de, $a]) {
                    $sheet->getStyle("{$de}{$debut}:{$a}{$derniere}")->applyFromArray([
                        'alignment'    => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                        'numberFormat' => ['formatCode' => '#,##0'],
                    ]);
                }
                $sheet->getStyle("A3:{$fin}{$derniere}")
                    ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)
                    ->getColor()->setRGB('BFBFBF');

                foreach ([$derniere + 1, $derniere + 2] as $i => $ligne) {
                    $sheet->mergeCells("A{$ligne}:{$fin}{$ligne}");
                    $sheet->getStyle("A{$ligne}")->applyFromArray([
                        'font'  => ['italic' => true, 'size' => 8, 'color' => ['rgb' => $i ? 'B45309' : '555555']],
                        'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
                    ]);
                    $sheet->getRowDimension($ligne)->setRowHeight(24);
                }

                $sheet->getStyle("A1:{$fin}{$derniere}")->getFont()->setName('Arial')->setSize(9);
                $sheet->getStyle('A1')->getFont()->setSize(12);
                $sheet->getStyle("A3:{$fin}4")->getFont()->setSize(9);

                $sheet->freezePane('B' . $debut);
                $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
            },
        ];
    }
}

<?php

namespace App\Filament\Programmation\Pages;

use App\Models\Exercice;
use App\Models\PrevisionBudgetProgramme;
use App\Services\Budget\ControlePlafondCbmt;
use App\Services\Programmation\CdmtProgrammationService;
use App\Services\Programmation\EtatProgrammationService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Forms\Concerns\InteractsWithForms;

/**
 * L'état du tableau de programmation, rendu **comme le classeur soumis** (#135 décision ②) : un bloc
 * par sous-programme — titre, objectif, arbre action → activité → tâche, sous-totaux de chaque niveau,
 * total du sous-programme — et les colonnes du classeur dans son ordre.
 *
 * La source est le CDMT de l'année N (`CdmtProgrammationService::construire()`, lecture seule) : c'est
 * la seule surface du SIGB qui rattache un montant à un sous-programme. Les blocs viennent d'
 * `EtatProgrammationService`, le seul endroit qui les construit : c'est aussi ce que téléchargent les deux
 * routes `/budget-programme/export/*`, donc l'écran et les exports ne peuvent plus diverger.
 */
class BudgetProgrammePage extends Page
{
    use InteractsWithForms;

    protected static ?string $navigationIcon  = 'heroicon-o-document-chart-bar';
    protected static ?string $navigationLabel = 'Budget Programme';
    protected static ?string $navigationGroup = 'Cadrage Pluriannuel (CBMT/CDMT)';
    protected static ?int    $navigationSort  = 2;
    protected static string  $view = 'filament.programmation.pages.budget-programme';

    public int    $anneeRef;
    public array  $etat = [];

    public function mount(): void
    {
        $exercice      = Exercice::getActif();
        $this->anneeRef = $exercice?->annee ?? now()->year;
        $this->chargerDonnees();
    }

    public function chargerDonnees(): void
    {
        $this->etat = app(CdmtProgrammationService::class)->construire($this->anneeRef);
    }

    /**
     * Les blocs de l'état, un par sous-programme, dans l'ordre du classeur — construits par le même service
     * que les deux exports.
     *
     * @return list<array{code:string, titre:string, objectif:string, hors_bloque:bool, rangs:list<array>}>
     */
    public function blocs(): array
    {
        return EtatProgrammationService::blocs($this->etat);
    }

    protected function getViewData(): array
    {
        return [
            'annee'          => (int) ($this->etat['annee'] ?? $this->anneeRef),
            'years'          => EtatProgrammationService::years($this->etat),
            'sens'           => CdmtProgrammationService::SENS,
            'blocs'          => $this->blocs(),
            'document'       => $this->etat['cdmt'] ?? null,
            'cbmt'           => $this->etat['cbmt'] ?? null,
            'totaux'         => $this->etat['totaux'] ?? CdmtProgrammationService::vides(),
            'collectif'      => $this->etat['collectif'] ?? [],
            'defauts'        => $this->etat['defauts'] ?? [],
        ];
    }

    protected function getHeaderActions(): array
    {
        $porteExport = fn() => (bool) auth()->user()?->can('exporter_budget_programme');

        return [
            // ✅ Changer l'année de référence
            Action::make('changer_annee')
                ->label('Année : ' . $this->anneeRef)
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->form([
                    Forms\Components\Select::make('annee')
                        ->label('Année de référence')
                        ->options(fn() => Exercice::orderByDesc('annee')
                            ->pluck('annee', 'annee')->toArray())
                        ->default($this->anneeRef)
                        ->required(),
                ])
                ->action(function (array $data) {
                    $this->anneeRef  = (int) $data['annee'];
                    $this->chargerDonnees();
                }),

            // ✅ Export Excel — état au gabarit du classeur soumis
            Action::make('export_excel')
                ->label('Export Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->url(fn() => route('budget-programme.export.excel', ['annee' => $this->anneeRef]))
                ->openUrlInNewTab()
                ->visible($porteExport),

            // ✅ Export PDF — mêmes tableaux, mêmes cases que l'Excel
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('danger')
                ->url(fn() => route('budget-programme.export.pdf', ['annee' => $this->anneeRef]))
                ->openUrlInNewTab()
                ->visible($porteExport),

            // ✅ Reconduire prévisions
            Action::make('reconduire')
                ->label('Reconduire vers ' . ($this->anneeRef + 1))
                ->icon('heroicon-o-arrow-right-circle')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Reconduire les prévisions')
                ->modalDescription(
                    fn() =>
                    "Les projections saisies sous l'exercice {$this->anneeRef} sont recopiées un an plus loin"
                        . " (×1,05) sous l'exercice " . ($this->anneeRef + 1) . ", dans la limite des plafonds du CBMT. "
                        . "Vous pourrez les ajuster ensuite."
                )
                ->action(function () {
                    $exerciceSource = Exercice::where('annee', $this->anneeRef)->first();
                    $exerciceCible  = Exercice::where('annee', $this->anneeRef + 1)->first();

                    if (!$exerciceSource || !$exerciceCible) {
                        Notification::make()->danger()
                            ->title('Exercice introuvable')
                            ->body("Créez d'abord les exercices {$this->anneeRef} et " . ($this->anneeRef + 1))
                            ->send();
                        return;
                    }

                    $resultat = PrevisionBudgetProgramme::reconduireExercice(
                        $exerciceSource->id,
                        $exerciceCible->id
                    );

                    $controlle = app(ControlePlafondCbmt::class);
                    $refusees = 0;
                    foreach ($resultat['refus'] as $refus) {
                        $refusees += (int) $refus['nb_lignes'];
                        Notification::make()->danger()
                            ->title('Plafond CBMT — ' . ($refus['libelle'] ?? 'titre indéterminé')
                                . " · {$refus['annee']}")
                            ->body($controlle->messageRefus($refus))
                            ->send();
                    }

                    if ($resultat['ecrits'] === 0) {
                        Notification::make()->danger()
                            ->title('Aucune ligne reconduite')
                            ->body($refusees === 0
                                ? "Aucune prévision à reconduire depuis {$this->anneeRef}."
                                : "{$refusees} ligne(s) refusée(s) par le plafond du CBMT.")
                            ->send();
                        return;
                    }

                    Notification::make()->success()
                        ->title('✅ Reconduction effectuée')
                        ->body("{$resultat['ecrits']} ligne(s) reconduite(s) vers "
                            . ($this->anneeRef + 1)
                            . ($refusees === 0 ? '' : ", {$refusees} refusée(s) — voir les notices ci-dessus."))
                        ->send();
                }),
        ];
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('view_budget_programme') ?? false;
    }
}

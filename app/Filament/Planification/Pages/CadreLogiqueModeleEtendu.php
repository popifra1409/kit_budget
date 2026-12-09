<?php

namespace App\Filament\Planification\Pages;

use App\Models\Exercice;
use App\Models\SousProgrammeEp;
use App\Services\Planification\CadreLogiqueEtendu;
use App\Services\Planification\CadreLogiqueExercice;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;

class CadreLogiqueModeleEtendu extends Page implements HasForms
{
    use InteractsWithForms;

    /** La valeur du filtre qui demande TOUS les sous-programmes dans un seul état. */
    public const TOUS = 0;

    protected static ?string $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $navigationGroup = 'Rapports';

    protected static ?string $navigationLabel = 'Cadre logique';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.planification.pages.cadre-logique-modele-etendu';

    public ?int $sous_programme_ep_id = null;

    public ?int $exercice_id = null;

    public function mount(): void
    {
        $this->form->fill([
            'exercice_id' => Exercice::getActif()?->id,
        ]);
    }

    /** L'intitulé de l'état : l'exercice affiché, rien d'autre. */
    public function getTitle(): string
    {
        $annee = $this->exercice_id
            ? (Exercice::find($this->exercice_id)?->annee ?? Exercice::getActif()?->annee)
            : Exercice::getActif()?->annee;

        return $annee ? "Cadre Logique exercice {$annee}" : 'Cadre Logique';
    }

    protected function getFormSchema(): array
    {
        return [
            Forms\Components\Select::make('sous_programme_ep_id')
                ->label('Sous-programme')
                ->options([
                    self::TOUS => '— Tous les sous-programmes —',
                ] + SousProgrammeEp::orderBy('code')->pluck('libelle', 'id')->all())
                ->helperText('« Tous » : un seul état PDF ou Excel pour tout l\'exercice, avec une section ou un onglet par sous-programme.')
                ->searchable()->live()->required(),

            Forms\Components\Select::make('exercice_id')
                ->label('Exercice de référence')
                ->helperText('Année N : les AE/CP des tâches portent l\'exercice N, les agrégats remontent de la tâche à l\'action.')
                ->options(Exercice::orderByDesc('annee')->pluck('annee', 'id'))
                ->searchable()->live()->required(),
        ];
    }

    public function estTous(): bool
    {
        // `sous_programme_ep_id` arrive parfois en chaîne depuis Livewire : la comparaison
        // reste numérique, et null (rien choisi) ne doit jamais passer pour « Tous ».
        return $this->sous_programme_ep_id !== null && (int) $this->sous_programme_ep_id === self::TOUS;
    }

    public function getRapport(): ?CadreLogiqueEtendu
    {
        if (! $this->sous_programme_ep_id || ! $this->exercice_id) {
            return null;
        }

        $sousProgramme = SousProgrammeEp::find($this->sous_programme_ep_id);
        $exercice = Exercice::find($this->exercice_id);

        if (! $sousProgramme || ! $exercice) {
            return null;
        }

        return new CadreLogiqueEtendu($sousProgramme, $exercice);
    }

    /** La matière de l'état entier, quand le filtre est sur « Tous ». */
    public function getRapportExercice(): ?CadreLogiqueExercice
    {
        if (! $this->estTous() || ! $this->exercice_id) {
            return null;
        }

        $exercice = Exercice::find($this->exercice_id);

        return $exercice ? new CadreLogiqueExercice($exercice) : null;
    }

    protected function getHeaderActions(): array
    {
        $url = fn(string $suffix) => fn() => $this->exercice_id
            ? ($this->estTous()
                ? route("planification.rapports.cadre-logique-exercice.{$suffix}", [
                    'exercice' => $this->exercice_id,
                ])
                : ($this->sous_programme_ep_id
                    ? route("planification.rapports.cadre-logique-etendu.{$suffix}", [
                        'sousProgramme' => $this->sous_programme_ep_id,
                        'exercice' => $this->exercice_id,
                    ])
                    : null))
            : null;

        return [
            PageAction::make('exportPdf')
                ->label('Télécharger PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('danger')
                ->url($url('pdf'))
                ->openUrlInNewTab(),

            PageAction::make('exportExcel')
                ->label('Télécharger Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->url($url('excel'))
                ->openUrlInNewTab(),
        ];
    }
}

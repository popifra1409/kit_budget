<?php

namespace App\Filament\Budget\Resources\BudgetResource\Pages;

use App\Filament\Budget\Resources\BudgetResource;
use App\Services\Budget\ConcordanceLigneService;
use Filament\Actions;
use Filament\Forms\Components\Placeholder;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\HtmlString;

class EditBudget extends EditRecord
{
    protected static string $resource = BudgetResource::class;

    /** L'aperçu calculé du rendu courant — une seule simulation par requête, modale comprise. */
    protected ?array $apercu = null;

    protected function getHeaderActions(): array
    {
        return [
            // #159 ⑤ — LA PORTE D'ÉCRITURE A QUITTÉ CETTE FICHE. La programmation part des tâches : un
            // second bouton qui écrirait `budget_initial` depuis le module Budget laisserait deux écrans
            // décider de la même colonne, avec deux droits différents. La fiche des prévisions garde la
            // LECTURE de l'écart — c'est là qu'il doit être vu avant de budgétiser — et n'écrit plus rien.
            Actions\Action::make('ecart_programmation')
                ->label('Écart de programmation')
                ->icon('heroicon-o-scale')
                ->color('gray')
                ->outlined()
                ->tooltip('Comparer les dotations aux Σ AE des tâches, ligne par ligne — sans rien écrire')
                ->visible(fn (): bool => (bool) (auth()->user()?->can('view_budget')))
                ->modalHeading('Écart entre la programmation (Σ AE des tâches) et les dotations')
                ->modalDescription(fn () => $this->descriptionApercu())
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Fermer')
                ->modalWidth('5xl')
                ->form([
                    Placeholder::make('apercu')
                        ->label('Aperçu — rien ne peut être écrit depuis cette fiche')
                        ->columnSpanFull()
                        ->content(fn () => new HtmlString(view('filament.modals.appliquer-programmation', [
                            'rapport' => $this->apercuProgrammation(),
                            'lignes' => $this->lignesApercu(false),
                            'ecraser' => false,
                            'peut_ecrire' => false,
                            'budget' => $this->record,
                        ])->render())),
                ]),

            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    /**
     * La simulation qui nourrit l'aperçu. `forcer = false` : cette fiche ne levant pas la porte
     * `ligne_documentee`, elle rend l'écart tel qu'il se présenterait sans écrasement.
     */
    public function apercuProgrammation(): array
    {
        return $this->apercu ??= app(ConcordanceLigneService::class)
            ->alignerBudget($this->record, false, 'apercu');
    }

    /** @return list<array{compte:string,ligne:int,dotation:float,attendu:float,ecart:float,sort:string,priorite:int}> */
    public function lignesApercu(bool $ecraser): array
    {
        // #159 ⑤ — la construction des lignes vit dans le service : l'écran des tâches rend le MÊME
        // tableau pour tout l'exercice, et deux copies de ce tri finiraient par dire deux choses.
        return app(ConcordanceLigneService::class)->lignesApercu($this->apercuProgrammation(), $ecraser);
    }

    public function descriptionApercu(): string
    {
        $r = $this->apercuProgrammation();

        return "Budget {$this->record->code}, statut « {$this->record->statut} » — la dotation de chaque "
            . 'ligne suit la somme des AE des tâches de son compte. '
            . "{$r['conformes']} compte(s) déjà conforme(s), {$r['ecrites']} en écart, {$r['refusees']} refus"
            . ($r['documentees'] > 0 ? " dont {$r['documentees']} ligne(s) issue(s) du document" : '')
            . ($r['codes_sans_ligne'] !== [] ? ', ' . count($r['codes_sans_ligne']) . ' compte(s) sans ligne' : '')
            . '. Écrire se fait depuis la liste des tâches (module Planification) ; les tâches ne sont '
            . 'jamais touchées et aucune ligne n\'est créée ni supprimée.';
    }
}

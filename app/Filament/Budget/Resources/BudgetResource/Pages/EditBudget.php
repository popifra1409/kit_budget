<?php

namespace App\Filament\Budget\Resources\BudgetResource\Pages;

use App\Filament\Budget\Resources\BudgetResource;
use App\Models\Budget;
use App\Services\Budget\ConcordanceLigneService;
use Filament\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\HtmlString;

class EditBudget extends EditRecord
{
    protected static string $resource = BudgetResource::class;

    /** L'aperçu calculé du rendu courant — une seule simulation par requête, deux champs la lisent. */
    protected ?array $apercu = null;

    protected function getHeaderActions(): array
    {
        return [
            // #159 ①.5c — « un bouton qui permettrait d'appliquer les changements » : la dotation de
            // chaque ligne reçoit Σ AE de ses tâches. Volontairement visible même sur un budget hors
            // élaboration : l'écran existe pour dire CE QUI EMPÊCHE, pas pour cacher la porte.
            Actions\Action::make('appliquer_programmation')
                ->label('Appliquer la programmation')
                ->icon('heroicon-o-calculator')
                ->color('warning')
                ->outlined()
                ->tooltip('Écrire sur chaque ligne la somme des AE des tâches de son compte')
                ->visible(fn (): bool => (bool) (auth()->user()?->can('update_budget')))
                ->modalHeading('Appliquer la programmation aux lignes d\'imputation')
                ->modalDescription(fn () => $this->descriptionApercu())
                ->modalSubmitActionLabel('Écrire les dotations')
                ->modalCancelActionLabel('Annuler')
                ->modalWidth('5xl')
                ->form([
                    Checkbox::make('ecraser_document')
                        ->label('Écraser aussi les lignes dont le montant vient du document d\'arbitrage')
                        ->helperText('Ces dotations ont été chiffrées à la main au classeur : sans cette case, '
                            . 'la concordance les refuse et les nomme.')
                        ->live(),

                    Placeholder::make('apercu')
                        ->label('Aperçu — rien n\'est écrit tant que vous ne validez pas')
                        ->columnSpanFull()
                        ->content(function (Get $get) {
                            $ecraser = (bool) $get('ecraser_document');

                            return new HtmlString(view('filament.modals.appliquer-programmation', [
                                'rapport' => $this->apercuProgrammation(),
                                'lignes' => $this->lignesApercu($ecraser),
                                'ecraser' => $ecraser,
                                'budget' => $this->record,
                            ])->render());
                        }),
                ])
                ->action(function (array $data): void {
                    $forcer = (bool) ($data['ecraser_document'] ?? false);
                    $rapport = app(ConcordanceLigneService::class)
                        ->alignerBudget($this->record, true, 'écran', $forcer);

                    $this->apercu = null;

                    $this->notifierApplique($this->record, $rapport, $forcer);
                }),

            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    /**
     * La simulation qui nourrit l'aperçu. `forcer = false` : l'aperçu doit montrer la règle telle
     * qu'elle s'applique sans cocher, et la case ne fait que lever la porte `ligne_documentee`.
     */
    public function apercuProgrammation(): array
    {
        return $this->apercu ??= app(ConcordanceLigneService::class)
            ->alignerBudget($this->record, false, 'apercu');
    }

    /** @return list<array{compte:string,ligne:int,dotation:float,attendu:float,ecart:float,sort:string,priorite:int}> */
    public function lignesApercu(bool $ecraser): array
    {
        $r = $this->apercuProgrammation();
        $lignes = [];

        foreach ($r['comptes'] as $c) {
            foreach ($c['ecrites'] as $e) {
                $lignes[] = [
                    'compte' => (string) $e['code'], 'ligne' => (int) $e['ligne'],
                    'dotation' => (float) $e['avant'], 'attendu' => (float) $e['apres'],
                    'ecart' => (float) $e['apres'] - (float) $e['avant'],
                    'sort' => ($e['document_ecrase'] ?? false) ? 'document écrasé' : 'à écrire',
                    'priorite' => ($e['document_ecrase'] ?? false) ? 1 : 0,
                ];
            }

            foreach ($c['refusees'] as $x) {
                $documentee = $x['refus'] === 'ligne_documentee';
                $lignes[] = [
                    'compte' => (string) $x['code'], 'ligne' => (int) $x['ligne'],
                    'dotation' => (float) $x['avant'], 'attendu' => (float) $x['attendu'],
                    'ecart' => 0.0,
                    'sort' => match (true) {
                        $documentee && $ecraser => 'document écrasé',
                        $documentee => 'protégée (montant du document)',
                        default => 'refusée : ' . $x['refus'],
                    },
                    'priorite' => $documentee ? 1 : 2,
                ];
            }
        }

        usort($lignes, fn($a, $b) => $a['priorite'] <=> $b['priorite'] ?: strcmp($a['compte'], $b['compte']));

        return $lignes;
    }

    /** Les comptes que la programmation porte mais qu'aucune ligne d'imputation ne reçoit. */
    public function comptesSansLigne(): array
    {
        return $this->apercuProgrammation()['codes_sans_ligne'];
    }

    public function descriptionApercu(): string
    {
        $r = $this->apercuProgrammation();

        return "Budget {$this->record->code}, statut « {$this->record->statut} » — la dotation de chaque "
            . 'ligne devient la somme des AE des tâches de son compte. '
            . "{$r['conformes']} compte(s) déjà conforme(s), {$r['ecrites']} à écrire, {$r['refusees']} refus"
            . ($r['documentees'] > 0 ? " dont {$r['documentees']} ligne(s) issue(s) du document" : '')
            . ($r['codes_sans_ligne'] !== [] ? ', ' . count($r['codes_sans_ligne']) . ' compte(s) sans ligne' : '')
            . '. Les tâches ne sont jamais touchées, et aucune ligne n\'est créée ni supprimée.';
    }

    /** Le refus doit être nommé et rester à l'écran : c'est une décision, pas un message qui passe. */
    protected function notifierApplique(Budget $budget, array $rapport, bool $forcer): void
    {
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');
        $mouvement = array_sum(array_map(
            fn($c) => array_sum(array_map(fn($e) => (float) $e['apres'] - (float) $e['avant'], $c['ecrites'])),
            $rapport['comptes']
        ));

        $refuses = $rapport['refusees'];
        $sansLigne = count($rapport['codes_sans_ligne']);

        $detail = $budget->code . ' — ' . $rapport['conformes'] . ' compte(s) déjà conforme(s)'
            . ', ' . $f($mouvement) . ' F de mouvement.';

        if ($refuses > 0) {
            $detail .= ' ' . $refuses . ' ligne(s) non écrite(s) : '
                . $this->refusNoms($rapport) . '.';
        }

        if (! $forcer && $rapport['documentees'] > 0) {
            $detail .= ' Cocher « écraser » sur l\'écran, ou reprendre les tâches du compte, pour '
                . 'les ' . $rapport['documentees'] . ' ligne(s) issue(s) du document.';
        }

        if ($sansLigne > 0) {
            $detail .= ' ' . $sansLigne . ' compte(s) programmé(s) sans ligne d\'imputation : '
                . implode(', ', array_slice($rapport['codes_sans_ligne'], 0, 8))
                . ($sansLigne > 8 ? ' …' : '')
                . ' — la règle ne crée jamais un crédit.';
        }

        if ($rapport['ecrites'] === 0) {
            Notification::make()
                ->title($rapport['documentees'] > 0 || $rapport['refusees'] > 0
                    ? 'Aucune dotation écrite'
                    : 'Programmation déjà conforme')
                ->warning()
                ->persistent()
                ->body($detail)
                ->send();

            return;
        }

        $n = Notification::make()
            ->title($rapport['ecrites'] . ' ligne(s) mise(s) à jour sur Σ AE des tâches')
            ->success();

        if ($rapport['refusees'] > 0 || $sansLigne > 0) {
            $n->persistent()->body($detail);
        } else {
            $n->body($detail);
        }

        $n->send();
    }

    /** Les motifs de refus, comptés — « 13 ligne_documentee, 26 aucune_porteuse ». */
    protected function refusNoms(array $rapport): string
    {
        return collect($rapport['comptes'])
            ->flatMap(fn($c) => array_map(fn($x) => $x['refus'], $c['refusees']))
            ->countBy()
            ->sortDesc()
            ->map(fn($n, $refus) => "$n × $refus")
            ->implode(', ');
    }
}

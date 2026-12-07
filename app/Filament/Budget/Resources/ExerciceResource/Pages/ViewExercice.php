<?php

namespace App\Filament\Budget\Resources\ExerciceResource\Pages;

use App\Filament\Budget\Resources\ExerciceResource;
use App\Models\Exercice;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Filament\Infolists\Infolist;
use Filament\Infolists\Components;

class ViewExercice extends ViewRecord
{
    protected static string $resource = ExerciceResource::class;

    protected function getHeaderActions(): array
    {
        // #167 — la fiche suit le catalogue, comme la liste : mêmes libellés, mêmes permissions, mêmes
        // phrases. Elle proposait « Clôturer » à un compte sans `cloturer_exercice`, ignorait
        // « Refermer l'année » et « Définir comme année de référence », et recalculait les statistiques
        // sans porte ni confirmation.
        $de = $this->record->statut;
        $actions = [Actions\EditAction::make()];

        foreach (Exercice::TRANSITIONS[$de] ?? [] as $transition) {
            $methode = $transition['methode'];
            [$icone, $couleur] = ExerciceResource::habillage($methode);

            $action = Actions\Action::make($methode)
                ->label($transition['libelle'])
                ->icon($icone)
                ->color($couleur)
                ->authorize($transition['permission'])
                ->requiresConfirmation();

            if ($methode === 'cloturer') {
                // Écrite à part, comme dans la liste : sa modale porte la pré-validation du service.
                $actions[] = $action
                    ->modalHeading('Clôturer l\'exercice ' . $this->record->annee)
                    ->modalDescription(function () {
                        $service = app(\App\Services\ValidationExerciceService::class);
                        $validation = $service->validerCloture($this->record);

                        $description = "";

                        // Erreurs
                        if (!empty($validation['erreurs'])) {
                            $description .= "### ❌ Erreurs bloquantes\n\n";
                            foreach ($validation['erreurs'] as $erreur) {
                                $description .= "- {$erreur}\n";
                            }
                            $description .= "\n";
                        }

                        // Avertissements
                        if (!empty($validation['avertissements'])) {
                            $description .= "### ⚠️ Avertissements\n\n";
                            foreach ($validation['avertissements'] as $avert) {
                                $description .= "- {$avert}\n";
                            }
                            $description .= "\n";
                        }

                        // Informations
                        $description .= "### 📊 Informations\n\n";
                        foreach ($validation['infos'] as $info) {
                            $description .= "- {$info}\n";
                        }
                        $description .= "\n";

                        // Statistiques budgétaires
                        if (isset($validation['stats'])) {
                            $stats = $validation['stats'];
                            $description .= "### 💰 Budget\n\n";
                            $description .= "- **Total** : " . number_format($stats['budget_total'], 0, ',', ' ') . " FCFA\n";
                            $description .= "- **Engagé** : " . number_format($stats['engage_total'], 0, ',', ' ') . " FCFA\n";
                            $description .= "- **Disponible** : " . number_format($stats['disponible'], 0, ',', ' ') . " FCFA\n";
                            $description .= "- **Taux d'exécution** : " . number_format($stats['taux_execution'], 2) . "%\n\n";
                        }

                        if ($validation['valid']) {
                            $description .= "---\n\n";
                            $description .= "✅ **L'exercice peut être clôturé.**\n\n";
                            $description .= "⚠️ **ATTENTION** : Une fois clôturé, l'exercice ne pourra plus être modifié (sauf par un super admin).";
                        } else {
                            $description .= "---\n\n";
                            $description .= "❌ **L'exercice ne peut PAS être clôturé. Corrigez les erreurs ci-dessus.**";
                        }

                        return new \Illuminate\Support\HtmlString(
                            \Illuminate\Support\Str::markdown($description)
                        );
                    })
                    ->modalSubmitActionLabel('Clôturer définitivement')
                    ->modalCancelActionLabel('Annuler')
                    ->modalWidth('3xl')
                    ->disabled(function () {
                        $service = app(\App\Services\ValidationExerciceService::class);
                        $validation = $service->validerCloture($this->record);
                        return !$validation['valid'];
                    })
                    ->action(function () {
                        try {
                            $this->record->mettreAJourStatistiques();
                            $this->record->cloturer(auth()->user());

                            \Filament\Notifications\Notification::make()
                                ->title('Exercice clôturé avec succès')
                                ->success()
                                ->body("L'exercice {$this->record->annee} a été clôturé. Il ne peut plus être modifié.")
                                ->duration(5000)
                                ->send();

                            $this->redirect(static::getResource()::getUrl('index'));
                        } catch (\Exception $e) {
                            \Filament\Notifications\Notification::make()
                                ->title('Erreur lors de la clôture')
                                ->danger()
                                ->body($e->getMessage())
                                ->send();
                        }
                    });

                continue;
            }

            $actions[] = $action
                ->modalHeading($transition['libelle'])
                ->modalDescription(fn () => ExerciceResource::phraseTransition($methode, $de, $transition, $this->record))
                ->action(function () use ($methode) {
                    try {
                        $this->record->{$methode}(auth()->user());
                        $this->record->refresh();

                        \Filament\Notifications\Notification::make()
                            ->title("Exercice {$this->record->annee}")
                            ->success()
                            ->body($this->record->getBadgeStatut())
                            ->send();
                    } catch (\Exception $e) {
                        \Filament\Notifications\Notification::make()
                            ->title('Transition refusée')
                            ->danger()
                            ->body($e->getMessage())
                            ->send();
                    }

                    // La fiche n'est pas routée (ExerciceResource::getPages) : `getUrl('view')` lèverait
                    // une RouteNotFoundException sur chaque bouton, donc on rouvre la fiche d'édition.
                    $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
                });
        }

        // #167 — la COURONNE seule : la colonne `actif` se déplace sans faire avancer l'exercice, elle
        // n'est donc pas dans TRANSITIONS. Sur une année ouverte, la fiche doit pouvoir la poser comme
        // la liste.
        $actions[] = Actions\Action::make(Exercice::ACTION_COURONNE['methode'])
            ->label(Exercice::ACTION_COURONNE['libelle'])
            ->icon('heroicon-o-star')
            ->color('warning')
            ->visible(fn() => $this->record->estOuvert())
            ->authorize(Exercice::ACTION_COURONNE['permission'])
            ->requiresConfirmation()
            ->modalHeading(Exercice::ACTION_COURONNE['libelle'])
            ->modalDescription(fn () => new \Illuminate\Support\HtmlString(
                \Illuminate\Support\Str::markdown(ExerciceResource::phraseCouronne($this->record))
            ))
            ->action(function () {
                try {
                    $this->record->definirReferentiel(auth()->user());
                    $this->record->refresh();

                    \Filament\Notifications\Notification::make()
                        ->title("Exercice {$this->record->annee}")
                        ->success()
                        ->body('Année de référence (couronne posée).')
                        ->send();
                } catch (\Exception $e) {
                    \Filament\Notifications\Notification::make()
                        ->title('Couronne refusée')
                        ->danger()
                        ->body($e->getMessage())
                        ->send();
                }

                $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
            });

        // Action : Statistiques — une écriture : elle prend `update_exercice` et se confirme.
        $actions[] = Actions\Action::make('statistiques')
            ->label('Mettre à jour statistiques')
            ->icon('heroicon-o-arrow-path')
            ->color('info')
            ->authorize('update_exercice')
            ->requiresConfirmation()
            ->modalHeading('Recalculer les statistiques de l\'exercice ' . $this->record->annee)
            ->action(function () {
                $this->record->mettreAJourStatistiques();
                $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
            });

        return $actions;
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Components\Section::make('Informations générales')
                    ->schema([
                        Components\Grid::make(3)
                            ->schema([
                                Components\TextEntry::make('annee')
                                    ->label('Année')
                                    ->size('lg')
                                    ->weight('bold')
                                    ->color('primary'),

                                Components\TextEntry::make('statut')
                                    ->label('Statut')
                                    ->badge()
                                    ->color(fn($record) => $record->getCouleurStatut())
                                    ->formatStateUsing(fn($record) => $record->getBadgeStatut()),

                                Components\IconEntry::make('actif')
                                    // #167 — la colonne `actif` n'est pas le statut : c'est la couronne.
                                    ->label('Année de référence (couronne)')
                                    ->boolean()
                                    ->size('lg'),
                            ]),

                        Components\TextEntry::make('libelle')
                            ->label('Libellé')
                            ->columnSpanFull(),

                        Components\TextEntry::make('description')
                            ->label('Description')
                            ->columnSpanFull()
                            ->placeholder('Aucune description'),
                    ]),

                Components\Section::make('Période')
                    ->schema([
                        Components\Grid::make(2)
                            ->schema([
                                Components\TextEntry::make('date_debut')
                                    ->label('Date de début')
                                    ->date('d/m/Y'),

                                Components\TextEntry::make('date_fin')
                                    ->label('Date de fin')
                                    ->date('d/m/Y'),
                            ]),
                    ]),

                Components\Section::make('Historique')
                    ->schema([
                        Components\Grid::make(2)
                            ->schema([
                                Components\TextEntry::make('date_cloture')
                                    ->label('Date de clôture')
                                    ->date('d/m/Y H:i')
                                    ->placeholder('—'),

                                Components\TextEntry::make('cloturePar.name')
                                    ->label('Clôturé par')
                                    ->placeholder('—'),

                                Components\TextEntry::make('date_archive')
                                    ->label('Date d\'archivage')
                                    ->date('d/m/Y H:i')
                                    ->placeholder('—'),

                                Components\TextEntry::make('archivePar.name')
                                    ->label('Archivé par')
                                    ->placeholder('—'),
                            ]),
                    ])
                    ->visible(fn($record) => $record->estCloture() || $record->estArchive())
                    ->collapsible(),

                Components\Section::make('Reconduction')
                    ->schema([
                        Components\Grid::make(2)
                            ->schema([
                                Components\TextEntry::make('exerciceSource.annee')
                                    ->label('Exercice source')
                                    ->badge()
                                    ->color('info')
                                    ->placeholder('Aucun'),

                                Components\IconEntry::make('reconduction_effectuee')
                                    ->label('Reconduction effectuée')
                                    ->boolean(),
                            ]),
                    ])
                    ->collapsible(),

                Components\Section::make('Statistiques')
                    ->schema([
                        Components\Grid::make(3)
                            ->schema([
                                Components\TextEntry::make('statistiques.nb_programmes')
                                    ->label('Programmes')
                                    ->badge()
                                    ->color('primary')
                                    ->default(0),

                                Components\TextEntry::make('statistiques.nb_budgets')
                                    ->label('Budgets')
                                    ->badge()
                                    ->color('success')
                                    ->default(0),

                                Components\TextEntry::make('statistiques.nb_bordereaux')
                                    ->label('Bordereaux')
                                    ->badge()
                                    ->color('warning')
                                    ->default(0),
                            ]),

                        Components\Grid::make(2)
                            ->schema([
                                Components\TextEntry::make('statistiques.montant_total_ae')
                                    ->label('Total AE')
                                    ->money('XAF')
                                    ->default(0),

                                Components\TextEntry::make('statistiques.montant_total_cp')
                                    ->label('Total CP')
                                    ->money('XAF')
                                    ->default(0),
                            ]),

                        Components\TextEntry::make('statistiques.date_calcul')
                            ->label('Dernière mise à jour')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('Jamais calculé'),
                    ])
                    ->collapsible()
                    ->collapsed(),

                Components\Section::make('Observations')
                    ->schema([
                        Components\TextEntry::make('observations')
                            ->label('')
                            ->columnSpanFull()
                            ->placeholder('Aucune observation'),
                    ])
                    ->collapsible()
                    ->collapsed(),

                Components\Section::make('Métadonnées')
                    ->schema([
                        Components\Grid::make(2)
                            ->schema([
                                Components\TextEntry::make('created_at')
                                    ->label('Créé le')
                                    ->dateTime('d/m/Y H:i'),

                                Components\TextEntry::make('updated_at')
                                    ->label('Modifié le')
                                    ->dateTime('d/m/Y H:i'),
                            ]),
                    ])
                    ->collapsible()
                    ->collapsed(),
            ]);
    }
}

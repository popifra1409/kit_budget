<?php

namespace App\Filament\Planification\Resources\Concerns;

use Filament\Notifications\Notification;
use Filament\Tables;
use Illuminate\Database\Eloquent\Model;

/**
 * #177 ② — « Masquer » / « Afficher » sur la ligne d'une programmation.
 *
 * Le trait ne porte AUCUNE règle : `masquer()` et `afficher()` d'HasMasque décident, et l'écran
 * nomme seulement le droit de la ligne (`droitMasque()`) et rend compte du geste — le nombre de
 * lignes frappées, ou le motif du refus. Câbler la règle ici l'écrirait sept fois, et la porte de
 * #72 (la ligne est-elle utilisée ?) vit déjà dans le modèle.
 *
 * Le refus s'imprime en notification et n'est jamais levé : une exception sortie d'une action
 * Ferme le modal sans message quand sa clé n'est pas un champ du formulaire. L'utilisateur croirait
 * un clic sans effet — et le masque silencieux est pire que le masque refusé.
 *
 * Les deux gestes se partagent la ligne (`visible()` lit `masquee`) et ne sont jamais simultanés.
 * C'est pour ça qu'une ligne masquée reste listée ici : sans `filtreMasque()`, le bouton qui la fit
 * revenir serait invisible sur la ligne qu'il doit faire revenir, et le masque deviendrait définitif.
 */
trait GesteMasque
{
    /**
     * Les deux gestes, à pousser dans le `ActionGroup` de la ligne.
     *
     * @return array<int, Tables\Actions\Action>
     */
    protected static function actionsMasque(): array
    {
        return [static::actionMasquer(), static::actionAfficher()];
    }

    /** Le filtre qui rend les lignes masquées — donc le geste inverse — atteignables. */
    protected static function filtreMasque(): Tables\Filters\TernaryFilter
    {
        return Tables\Filters\TernaryFilter::make('masquee')
            ->label('Masquée')
            ->placeholder('Toutes les lignes')
            ->trueLabel('Seulement les masquées')
            ->falseLabel('Seulement les visibles');
    }

    /** La colonne d'état : dire, avant le clic, ce que la ligne est. */
    protected static function colonneMasquee(): Tables\Columns\IconColumn
    {
        return Tables\Columns\IconColumn::make('masquee')
            ->label('Masquée')
            ->boolean()
            ->tooltip('Masquée depuis la liste : invisible dans les états de programmation, jamais supprimée');
    }

    protected static function actionMasquer(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('masquerLigne')
            ->label('Masquer')
            ->icon('heroicon-o-eye-slash')
            ->color('gray')
            ->visible(fn(Model $record): bool => $record->estMasquee() === false
                && (auth()->user()?->can($record::droitMasque()) ?? false))
            ->requiresConfirmation()
            ->modalHeading(fn(Model $record): string => "Masquer — {$record->code}")
            ->modalSubmitActionLabel('Masquer la branche')
            ->modalDescription(function (Model $record): string {
                $annee = $record->exercice?->annee;

                return 'La branche sous ' . $record::masqueNom() . ' sortirait des états de programmation'
                    . ($annee ? " de l'exercice $annee" : '')
                    . '. Aucune ligne supprimée, aucun montant touché, aucune date de modification déplacée. '
                    . 'Une branche déjà masquée pour un autre geste garde son geste.';
            })
            ->action(function (Model $record): void {
                // Le `visible()` coupe le bouton, pas l'appel : garde de repli, comme partout ici.
                if (! (auth()->user()?->can($record::droitMasque()) ?? false)) {
                    static::refusDuMasque(
                        'Geste non autorisé',
                        'Votre rôle ne donne pas le droit de masquer cette ligne.'
                    );

                    return;
                }

                try {
                    $frappees = $record->masquer();

                    Notification::make()
                        ->title("« {$record->code} » est masquée")
                        ->body($frappees <= 1
                            ? '1 ligne masquée : cette ligne, qui n\'a rien sous elle.'
                            : "$frappees lignes masquées : cette ligne et sa branche.")
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    static::refusDuMasque('Masque refusé', $e->getMessage());
                }
            });
    }

    protected static function actionAfficher(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('afficherLigne')
            ->label('Afficher')
            ->icon('heroicon-o-eye')
            ->color('success')
            ->visible(fn(Model $record): bool => $record->estMasquee() === true
                && (auth()->user()?->can($record::droitMasque()) ?? false))
            ->requiresConfirmation()
            ->modalHeading(fn(Model $record): string => "Afficher — {$record->code}")
            ->modalSubmitActionLabel('Faire revenir la branche')
            ->modalDescription(function (Model $record): string {
                $annee = $record->exercice?->annee;

                return 'Reviendraient : cette ligne et les lignes que SON geste avait masquées'
                    . ($annee ? " dans l'exercice $annee" : '')
                    . '. Une ligne masquée pour son propre compte reste masquée. Si un ascendant tient '
                    . 'toujours la branche, l\'affichage est refusé et le message nomme cet ascendant.';
            })
            ->action(function (Model $record): void {
                if (! (auth()->user()?->can($record::droitMasque()) ?? false)) {
                    static::refusDuMasque(
                        'Geste non autorisé',
                        'Votre rôle ne donne pas le droit d\'afficher cette ligne.'
                    );

                    return;
                }

                try {
                    $rendues = $record->afficher();

                    Notification::make()
                        ->title("« {$record->code} » est réaffichée")
                        ->body($rendues <= 1
                            ? '1 ligne est revenue.'
                            : "$rendues lignes sont revenues : cette ligne et ce que son geste avait masqué.")
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    static::refusDuMasque('Affichage refusé', $e->getMessage());
                }
            });
    }

    protected static function refusDuMasque(string $titre, string $motif): void
    {
        Notification::make()
            ->title($titre)
            ->body($motif)
            ->danger()
            ->persistent()
            ->send();
    }
}

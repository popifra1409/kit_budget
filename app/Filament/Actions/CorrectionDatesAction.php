<?php

namespace App\Filament\Actions;

use App\Services\Budget\CorrectionDatesService;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * L'action « Corriger les dates » du ticket #199, posée sur les trois têtes du circuit
 * (bon de commande, décision administrative, certificat d'engagement).
 *
 * Elle n'écrit rien elle-même : elle saisit la nouvelle ancre, rend la prévision vivante de
 * `CorrectionDatesService::prevoir()` et, à la soumission, laisse le service écrire l'avenant,
 * translater la chaîne et re-projeter le gel. Les règles de gestion (fenêtre d'exercice,
 * antériorité, motif) vivent dans le service — cet écran ne fait que les dire.
 */
class CorrectionDatesAction
{
    /**
     * @param  Closure  $tete  fournit la pièce tête depuis la page (fn () => $this->record)
     * @param  string  $routeName  route de la fiche, pour relire les dates après l'écriture
     */
    public static function make(Closure $tete, string $routeName): Actions\Action
    {
        $service = fn (): CorrectionDatesService => app(CorrectionDatesService::class);

        return Actions\Action::make('corriger_dates')
            ->label('Corriger les dates')
            ->icon('heroicon-o-calendar-days')
            ->color('warning')
            ->modalHeading('Avenant de date — toute la chaîne suit le même décalage')
            ->modalDescription(
                'Toutes les dates du circuit Engagement › Liquidation › Ordonnancement sont décalées '
                . 'd\'autant de jours, l\'état de ligne gelé est re-projeté à la nouvelle coupure, et un '
                . 'avenant de type « date » est posé. Le geste ne rattache aucune pièce à un autre exercice.'
            )
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Appliquer l\'avenant de date')
            // La porte de l'avenant (la vivante, #329) : les refus de règles, eux, se lisent ici.
            ->visible(
                fn () => auth()->user()?->can('create_avenant_engagement')
                    && $service()->estPossible($tete())
            )
            ->fillForm(function () use ($tete, $service) {
                $ancre = $service()->ancreDe($tete());

                return ['nouvelle_date' => $ancre ? $tete()->$ancre : null];
            })
            ->form([
                Forms\Components\Placeholder::make('piece_tete')
                    ->label('Pièce tête')
                    ->content(function () use ($tete) {
                        $record = $tete();
                        $reglage = CorrectionDatesService::CIRCUIT[$record::class];
                        $avant   = $record->{$reglage['ancre']};

                        return sprintf(
                            '%s %s — %s du document : %s',
                            $reglage['libelle'],
                            $record->numero ?: ' #' . $record->getKey(),
                            $reglage['ancre'],
                            $avant ? Carbon::parse($avant)->format('d/m/Y') : '—'
                        );
                    })
                    ->columnSpanFull(),

                Forms\Components\DatePicker::make('nouvelle_date')
                    ->label('Nouvelle date de référence')
                    ->required()
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->live(),

                // L'aperçu se recalcule à chaque frappe : c'est lui qui dit avant de soumettre si
                // le geste passerait, et ce qu'il coûterait au gel.
                Forms\Components\Placeholder::make('apercu')
                    ->label('Ce que l\'avenant ferait')
                    ->content(function (Get $get) use ($tete, $service) {
                        $nouvelle = $get('nouvelle_date');

                        if (blank($nouvelle)) {
                            return new HtmlString(
                                '<div style="color:#6b7280;font-size:.85rem;">Choisissez la nouvelle date pour voir la chaîne décalée.</div>'
                            );
                        }

                        try {
                            $prevision = $service()->prevoir($tete(), $nouvelle);
                        } catch (\Throwable $e) {
                            return new HtmlString(
                                '<div style="color:#b45309;font-size:.85rem;">' . e($e->getMessage()) . '</div>'
                            );
                        }

                        return view('filament.modals.avenant-date-apercu', ['p' => $prevision]);
                    })
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('motif')
                    ->label('Motif de la correction')
                    ->required()
                    ->rows(3)
                    ->maxLength(1000)
                    ->placeholder('Ex : date d\'émission rectifiée après retour du courrier, décision prise avec effet reporté...')
                    ->columnSpanFull(),
            ])
            ->action(function (array $data) use ($tete, $service, $routeName) {
                $record = $tete();

                try {
                    $avenant = $service()->appliquer($record, $data['nouvelle_date'], (string) $data['motif']);

                    // La fiche affiche les dates que le geste vient d'écrire : sans relecture, elle
                    // resterait sur l'ancienne chaîne et le prochain enregistrement la remettrait.
                    $record->refresh();

                    $charge = $avenant->donnees_correction ?? [];
                    $colonnes = array_sum(array_map(fn (array $p) => count($p['dates']), $charge['chaine'] ?? []));
                    $gels = count(array_filter($charge['gel'] ?? [], fn (array $g) => $g['reposee'] === true));

                    Notification::make()
                        ->title("Avenant de date n° {$avenant->numero_avenant} appliqué")
                        ->success()
                        ->body(sprintf(
                            "%s %s décalé de %+d jour(s) : %d date(s) réécrite(s) sur %d pièce(s), %d état(s) gelé(s) re-projeté(s).",
                            CorrectionDatesService::CIRCUIT[$record::class]['libelle'],
                            $record->numero ?: '#' . $record->getKey(),
                            (int) ($charge['delta'] ?? 0),
                            $colonnes,
                            count($charge['chaine'] ?? []),
                            $gels
                        ))
                        ->duration(12000)
                        ->send();

                    return redirect()->route($routeName, ['record' => $record]);
                } catch (ValidationException $e) {
                    // Filament ne rend que les clés qu'il connaît : sans ce toast, la fenêtre se
                    // fermerait sans rien dire.
                    Notification::make()->title('Correction refusée')->warning()
                        ->body(collect($e->errors())->flatten()->implode("\n") . "\n\nAucune modification enregistrée.")
                        ->persistent()->send();
                } catch (\DomainException $e) {
                    Notification::make()->title('Avenant de date impossible')->warning()
                        ->body($e->getMessage() . "\n\nAucune modification enregistrée.")
                        ->persistent()->send();
                } catch (\Throwable $e) {
                    Log::error('Erreur avenant de date', [
                        'piece'  => class_basename($record) . '#' . $record->getKey(),
                        'erreur' => $e->getMessage(),
                    ]);
                    Notification::make()->title('❌ Erreur')->danger()
                        ->body('Une erreur est survenue. Aucune modification enregistrée.')
                        ->persistent()->send();
                }
            });
    }
}

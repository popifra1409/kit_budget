<?php

namespace App\Filament\Budget\Resources;

use App\Filament\Budget\Resources\BudgetResource\Pages;
use App\Filament\Budget\Resources\BudgetResource\RelationManagers;
use App\Models\Budget;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tables\Enums\ActionsPosition;
use App\Filament\Forms\Components\ExerciceSelect;
use App\Models\Exercice;
use Filament\Tables\Actions\Action;
use App\Exports\DisponibilitesBudgetExport;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PDF;
use Filament\Notifications\Notification;

use App\Filament\Budget\Resources\RelationManagers\CollectifsAppliquesRelationManager;

class BudgetResource extends Resource
{
    protected static ?string $model = Budget::class;
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationLabel = 'Dépenses';
    protected static ?string $modelLabel = 'Dépense';
    protected static ?string $pluralModelLabel = 'Dépenses';
    protected static ?string $navigationGroup = 'Budget & crédits';
    protected static ?int $navigationSort = 1;

    // ========================================
    // PERMISSIONS
    // ========================================

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('view_any_budget') ?? false;
    }

    public static function canView($record): bool
    {
        return auth()->user()?->can('view_budget') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('create_budget') ?? false;
    }

    public static function canEdit($record): bool
    {
        $user = auth()->user();
        if (!$user?->can('update_budget')) return false;

        return $record->estModifiable();
    }

    public static function canDelete($record): bool
    {
        return auth()->user()?->can('delete_budget') && $record->estModifiable();
    }

    public static function canEditRecord($record): bool
    {
        $canEdit = static::canEdit($record);
        if (!$canEdit && $record->estLectureSeule()) {
            Notification::make()
                ->title('Édition impossible')->warning()
                ->body("Le budget {$record->exercice->annee} est en lecture seule.")
                ->send();
        }
        return $canEdit;
    }

    public static function canAdopter($record): bool
    {
        return auth()->user()?->can('adopter_budget') && $record->statut === 'propose';
    }

    public static function canActiver($record): bool
    {
        return auth()->user()?->can('activer_budget') && $record->statut === 'adopte';
    }

    // ========================================
    // FORM
    // ========================================

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Exercice')
                    ->description('Exercice budgétaire de rattachement')
                    ->schema([ExerciceSelect::make()])
                    ->collapsible()
                    ->collapsed(fn($record) => $record !== null),

                Forms\Components\Section::make('Informations du Budget')
                    ->schema([
                        Forms\Components\TextInput::make('code')
                            ->label('Code')->required()->unique(ignoreRecord: true)
                            ->maxLength(50)->placeholder('Ex: BUD-2026')
                            ->helperText('Code unique du budget'),

                        Forms\Components\TextInput::make('libelle')
                            ->label('Libellé')->required()->maxLength(255)->columnSpanFull()
                            ->placeholder('Ex: Budget Primitif 2026'),

                        Forms\Components\TextInput::make('exercice')
                            ->label('Exercice budgétaire')->required()->numeric()
                            ->default(now()->year)->minValue(2020)->maxValue(2050),

                        Forms\Components\DatePicker::make('date_adoption')
                            ->label('Date d\'adoption')
                            ->helperText('Date de vote/adoption du budget'),

                        Forms\Components\Select::make('statut')
                            ->label('Statut')
                            ->options([
                                'elaboration' => 'En élaboration',
                                'adopte'      => 'Adopté',
                                'execution'   => 'En exécution',
                                'cloture'     => 'Clôturé',
                            ])
                            ->required()->default('elaboration'),

                        Forms\Components\Toggle::make('actif')->label('Actif')->default(true),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Observations')
                    ->schema([
                        Forms\Components\Textarea::make('observations')
                            ->label('Observations')->rows(3)->columnSpanFull(),
                    ])
                    ->collapsible()->collapsed(),
            ]);
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with(['exercice', 'lignesBudgetaires']);
    }

    // ========================================
    // TABLE
    // ========================================

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\BadgeColumn::make('exercice.annee')
                    ->label('Exercice')->sortable()
                    ->colors([
                        'success' => fn($record) => $record->exercice instanceof \App\Models\Exercice && $record->exercice->estOuvert(),
                        'warning' => fn($record) => $record->exercice instanceof \App\Models\Exercice && $record->exercice->estCloture(),
                        'danger'  => fn($record) => $record->exercice instanceof \App\Models\Exercice && $record->exercice->estArchive(),
                        'gray'    => fn($record) => $record->exercice instanceof \App\Models\Exercice && $record->exercice->estBrouillon(),
                    ])
                    ->tooltip(fn($record) => $record->exercice instanceof \App\Models\Exercice ? $record->exercice->libelle : null)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('code')
                    ->label('Code')->searchable()->sortable()->weight('bold'),

                Tables\Columns\TextColumn::make('libelle')
                    ->label('Libellé')->searchable()->sortable()->limit(50)->wrap(),

                Tables\Columns\TextColumn::make('exercice')
                    ->label('Exercice')
                    ->sortable()
                    ->badge()
                    ->color('info'),

                Tables\Columns\BadgeColumn::make('statut')
                    ->label('Statut')
                    ->colors([
                        'secondary' => 'elaboration',
                        'success'   => 'adopte',
                        'warning'   => 'execution',
                        'danger'    => 'cloture',
                    ])
                    ->formatStateUsing(fn(string $state): string => match ($state) {
                        'elaboration' => 'Élaboration',
                        'adopte'      => 'Adopté',
                        'execution'   => 'Exécution',
                        'cloture'     => 'Clôturé',
                        default       => $state,
                    }),

                Tables\Columns\TextColumn::make('lignes_count')
                    ->label('Lignes')->counts('lignesBudgetaires')->badge()->color('primary'),

                Tables\Columns\TextColumn::make('budget_total')
                    ->label('Budget Total')
                    ->formatStateUsing(
                        fn($record) =>
                        number_format($record->lignesBudgetaires->sum('budget_rectifie'), 0, ',', ' ') . ' FCFA'
                    )
                    ->color('success'),

                Tables\Columns\TextColumn::make('taux_execution')
                    ->label('Taux exec.')
                    ->formatStateUsing(function ($record) {
                        $total = $record->lignesBudgetaires->sum('budget_rectifie');
                        $paye  = $record->lignesBudgetaires->sum('paye');
                        $taux  = $total > 0 ? ($paye / $total) * 100 : 0;
                        return number_format($taux, 1) . '%';
                    })
                    ->color(function ($record) {
                        $total = $record->lignesBudgetaires->sum('budget_rectifie');
                        $paye  = $record->lignesBudgetaires->sum('paye');
                        $taux  = $total > 0 ? ($paye / $total) * 100 : 0;
                        return $taux >= 80 ? 'success' : ($taux >= 50 ? 'warning' : 'danger');
                    }),

                Tables\Columns\TextColumn::make('date_adoption')
                    ->label('Date adoption')->date('d/m/Y')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\IconColumn::make('actif')->label('Actif')->boolean(),

                Tables\Columns\TextColumn::make('collectifs_count')
                    ->label('Collectifs')
                    ->counts('collectifs')
                    ->badge()
                    ->color('primary')
                    ->url(fn($record) => CollectifBudgetaireResource::getUrl('index', ['filters' => ['exercice_id' => $record->exercice_id]]))
                    ->openUrlInNewTab(),

            ])
            ->filters([
                Tables\Filters\SelectFilter::make('exercice_id')
                    ->label('Exercice')
                    ->relationship('exercice', 'annee')
                    ->searchable()->preload()
                    ->placeholder('Tous les exercices')
                    ->default(fn() => Exercice::getActif()?->id),

                Tables\Filters\SelectFilter::make('exercice')
                    ->label('Exercice')
                    ->options(function () {
                        $currentYear = now()->year;
                        return collect(range($currentYear - 2, $currentYear + 3))
                            ->mapWithKeys(fn($year) => [$year => $year]);
                    }),

                Tables\Filters\SelectFilter::make('statut')
                    ->label('Statut')
                    ->options([
                        'elaboration' => 'Élaboration',
                        'adopte'      => 'Adopté',
                        'execution'   => 'Exécution',
                        'cloture'     => 'Clôturé',
                    ]),

                Tables\Filters\TernaryFilter::make('actif')
                    ->label('Actif')->placeholder('Tous')
                    ->trueLabel('Actifs')->falseLabel('Inactifs'),
            ])

            // ════════════════════════════════════════════════════════
            // ✅ ACTIONS — un seul ActionGroup, aligné à gauche
            //    Pattern identique à BonCommandeResource
            // ════════════════════════════════════════════════════════
            ->actions([
                Tables\Actions\ActionGroup::make([

                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\EditAction::make(),

                    // ── Export Excel ──────────────────────────────
                    Tables\Actions\Action::make('exporterDisponibilitesExcel')
                        ->label('Disponibilités (Excel)')
                        ->icon('heroicon-o-table-cells')
                        ->color('success')
                        ->modalHeading('Exporter les disponibilités en Excel')
                        ->modalDescription(fn(Budget $record) => "État des disponibilités budgétaires pour : {$record->libelle}")
                        ->modalSubmitActionLabel('Générer')
                        ->form(static::formulaireEtatDisponibilites())
                        ->action(function (Budget $record, array $data) {
                            $detaille = $data['niveau'] === 'detaille';
                            $situation = static::normaliserSituation($record, $data['jusqu_au'] ?? null);

                            $filename = 'disponibilites_' . ($detaille ? 'detaille_' : '')
                                . $record->code . '_au_' . $situation->format('Ymd')
                                . '_' . now()->format('Ymd_His') . '.xlsx';

                            return Excel::download(new DisponibilitesBudgetExport(
                                $record,
                                $detaille,
                                (bool) $data['engagees_seulement'],
                                $data['programme_id'] ? (int) $data['programme_id'] : null,
                                $situation,
                            ), $filename);
                        }),

                    // ── Export PDF ────────────────────────────────
                    Tables\Actions\Action::make('exporterDisponibilitesPdf')
                        ->label('Disponibilités (PDF)')
                        ->icon('heroicon-o-document-arrow-down')
                        ->color('danger')
                        ->modalHeading('Exporter les disponibilités en PDF')
                        ->modalDescription(fn(Budget $record) => "Document PDF de l'état des disponibilités pour : {$record->libelle}")
                        ->modalSubmitActionLabel('Générer')
                        ->form(static::formulaireEtatDisponibilites())
                        ->action(function (Budget $record, array $data) {
                            $detaille = $data['niveau'] === 'detaille';
                            $situation = static::normaliserSituation($record, $data['jusqu_au'] ?? null);

                            $etat = app(\App\Services\Budget\EtatDisponibilitesService::class)->construire(
                                $record,
                                $detaille,
                                (bool) $data['engagees_seulement'],
                                $data['programme_id'] ? (int) $data['programme_id'] : null,
                                $situation,
                            );

                            // Le detail (engagements) est long : A3 paysage pour rester lisible
                            $pdf = PDF::loadView('exports.disponibilites-budget-pdf', ['etat' => $etat])
                                ->setPaper($detaille ? 'a3' : 'a4', 'landscape');

                            $filename = 'disponibilites_' . ($detaille ? 'detaille_' : '')
                                . $record->code . '_au_' . $situation->format('Ymd')
                                . '_' . now()->format('Ymd_His') . '.pdf';

                            return response()->streamDownload(fn() => print($pdf->output()), $filename);
                        }),

                    // ── ✅ Suppression EXCEPTIONNELLE d'une ligne budgétaire (même budget adopté) ──
                    Tables\Actions\Action::make('supprimerLigneExceptionnelle')
                        ->label('Supprimer une ligne (exceptionnel)')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->color('danger')
                        ->visible(fn() => \App\Services\Budget\SuppressionLigneBudgetaireService::autorise())
                        ->modalHeading('Suppression exceptionnelle d\'une ligne budgétaire')
                        ->modalDescription(fn(Budget $record) => "Budget {$record->code} ({$record->statut}). La ligne sera supprimée de façon récupérable ; "
                            . 'les AE/CP des sous-tâches du compte seront ramenés à 0 (et rétablis en cas de restauration). '
                            . 'Le motif, la référence et votre nom seront conservés et inscrits au journal d\'audit.')
                        ->form(fn(Budget $record) => [
                            Forms\Components\Select::make('ligne_id')
                                ->label('Ligne à supprimer')
                                ->options(fn() => \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->where('budget_id', $record->id)
                                    ->with('nomenclature')->get()->sortBy(fn($l) => $l->nomenclature?->code)
                                    ->mapWithKeys(fn($l) => [$l->id => ($l->nomenclature?->code ?? '?') . ' — ' . ($l->nomenclature?->libelle ?? '')
                                        . ' (initial ' . number_format((float) $l->budget_initial, 0, ',', ' ') . ' FCFA)']))
                                ->searchable()->required()->live(),
                            Forms\Components\Placeholder::make('controle')
                                ->label('Contrôle')
                                ->visible(fn(Forms\Get $get) => filled($get('ligne_id')))
                                ->content(function (Forms\Get $get) {
                                    $service = app(\App\Services\Budget\SuppressionLigneBudgetaireService::class);
                                    $ligne = \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->with(['nomenclature', 'budget'])->find($get('ligne_id'));
                                    if (!$ligne) return '—';
                                    $obstacles = $service->obstacles($ligne);
                                    $taches = $service->sousTaches($ligne);
                                    $html = $obstacles
                                        ? '<span style="color:#b91c1c;">⛔ ' . implode('<br>⛔ ', array_map('e', $obstacles)) . '</span>'
                                        : '<span style="color:#166534;">✅ Aucun engagement, mouvement, collectif ni régie : suppression possible.</span>';
                                    if ($taches->isNotEmpty()) {
                                        $html .= '<br><span style="color:#b45309;">ℹ️ Sous-tâches ramenées à 0 : '
                                            . e($taches->map(fn($t) => $t->code . ' (CP ' . number_format((float) $t->cp, 0, ',', ' ') . ')')->implode(', ')) . '</span>';
                                    }
                                    return new \Illuminate\Support\HtmlString($html);
                                }),
                            Forms\Components\Textarea::make('motif')
                                ->label('Motif de la suppression')->required()->minLength(15)->rows(3)
                                ->placeholder('Ex. : ligne créée par erreur, compte remplacé par un autre lors de la révision'),
                            Forms\Components\TextInput::make('reference')
                                ->label('Référence de la décision (si disponible)')
                                ->placeholder('Ex. : Délibération du CA n° … du …')->maxLength(255),
                        ])
                        ->action(function (array $data) {
                            try {
                                $ligne = \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->with(['nomenclature', 'budget'])->findOrFail($data['ligne_id']);
                                app(\App\Services\Budget\SuppressionLigneBudgetaireService::class)->supprimer($ligne, $data['motif'], $data['reference'] ?? null);
                                \Filament\Notifications\Notification::make()->success()->title('Ligne budgétaire supprimée')
                                    ->body(($ligne->nomenclature?->code ?? '') . ' : suppression tracée, restaurable.')->send();
                            } catch (\DomainException $e) {
                                \Filament\Notifications\Notification::make()->warning()->title('Suppression refusée')->body($e->getMessage())->persistent()->send();
                            }
                        }),

                    // ── ✅ Restauration d'une ligne budgétaire supprimée ──
                    Tables\Actions\Action::make('restaurerLigne')
                        ->label('Restaurer une ligne supprimée')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('gray')
                        ->visible(fn(Budget $record) => \App\Services\Budget\SuppressionLigneBudgetaireService::autorise()
                            && \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->onlyTrashed()->where('budget_id', $record->id)->exists())
                        ->form(fn(Budget $record) => [
                            Forms\Components\Select::make('ligne_id')
                                ->label('Ligne supprimée')
                                ->options(fn() => \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->onlyTrashed()->where('budget_id', $record->id)
                                    ->with('nomenclature')->get()
                                    ->mapWithKeys(fn($l) => [$l->id => ($l->nomenclature?->code ?? '?') . ' — supprimée le ' . $l->deleted_at?->format('d/m/Y')
                                        . ($l->motif_suppression ? ' : « ' . \Str::limit($l->motif_suppression, 60) . ' »' : '')]))
                                ->required(),
                            Forms\Components\Textarea::make('motif')->label('Motif de la restauration')->required()->rows(2),
                        ])
                        ->action(function (array $data) {
                            try {
                                $ligne = \App\Models\LigneBudgetaire::withoutGlobalScope('exercice')->onlyTrashed()->with(['nomenclature', 'budget'])->findOrFail($data['ligne_id']);
                                app(\App\Services\Budget\SuppressionLigneBudgetaireService::class)->restaurer($ligne, $data['motif']);
                                \Filament\Notifications\Notification::make()->success()->title('Ligne budgétaire restaurée')
                                    ->body(($ligne->nomenclature?->code ?? '') . ' : sous-tâches rétablies.')->send();
                            } catch (\DomainException $e) {
                                \Filament\Notifications\Notification::make()->warning()->title('Restauration refusée')->body($e->getMessage())->persistent()->send();
                            }
                        }),

                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->button()
                    ->size('sm'),

            ], position: ActionsPosition::BeforeColumns)

            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('exercice', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\LignesBudgetairesRelationManager::class,
            CollectifsAppliquesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListBudgets::route('/'),
            'create' => Pages\CreateBudget::route('/create'),
            'edit'   => Pages\EditBudget::route('/{record}/edit'),
            'view'   => Pages\ViewBudget::route('/{record}'),
        ];
    }

    /** Options communes aux exports PDF et Excel de l'etat des disponibilites. */
    protected static function formulaireEtatDisponibilites(): array
    {
        return [
            Forms\Components\DatePicker::make('jusqu_au')
                ->label('Situation au (date limite)')
                ->native(false)
                ->displayFormat('d/m/Y')
                ->format('Y-m-d')
                ->default(fn(Budget $record) => static::situationParDefaut($record))
                ->minDate(fn(Budget $record) => static::bornesSituation($record)[0])
                ->maxDate(fn(Budget $record) => static::bornesSituation($record)[1])
                ->helperText(fn(Budget $record) => 'Engagements, ordonnances, virements exécutés et '
                    . 'mouvements de crédits adoptés sont arrêtés à ce jour, et le budget rectifié est '
                    . 'recalculé pour ce jour — ' . (static::descriptionBornes($record)))
                ->required(),

            Forms\Components\Radio::make('niveau')
                ->label('Niveau de détail')
                ->options([
                    'synthetique' => 'Synthétique : une ligne par nomenclature',
                    'detaille'    => 'Détaillé : engagements (bénéficiaire, objet, montants) sous chaque ligne',
                ])
                ->default('synthetique')
                ->required(),

            Forms\Components\Toggle::make('engagees_seulement')
                ->label('Uniquement les lignes ayant des engagements')
                ->default(false),

            Forms\Components\Select::make('programme_id')
                ->label('Programme')
                ->placeholder('Tous les programmes')
                ->options(fn(Budget $record) => \App\Models\Programme::withoutGlobalScope('exercice')
                    ->where('exercice_id', $record->exercice_id ?? \App\Models\Exercice::getActif()?->id)
                    ->where('niveau', 'programme')
                    ->orderBy('code')->get()
                    ->mapWithKeys(fn($p) => [$p->id => "{$p->code} — {$p->libelle}"])),
        ];
    }

    /**
     * Bornes acceptées pour la date limite d'un état des disponibilités : celles de l'exercice du
     * budget. [début, fin] en Carbon, l'un ou l'autre à null si l'exercice ne les donne pas.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected static function bornesSituation(Budget $record): array
    {
        $exercice = $record->exercice_id ? Exercice::find($record->exercice_id) : null;

        $debut = $exercice?->date_debut ? Carbon::parse($exercice->date_debut)->startOfDay() : null;
        $fin = $exercice?->date_fin ? Carbon::parse($exercice->date_fin)->startOfDay() : null;

        if ($exercice?->annee) {
            $debut ??= Carbon::create($exercice->annee, 1, 1);
            $fin ??= Carbon::create($exercice->annee, 12, 31);
        }

        return [$debut, $fin];
    }

    /** Le jour proposé par défaut : aujourd'hui, ramené dans l'exercice quand il en sort. */
    protected static function situationParDefaut(Budget $record): string
    {
        [$debut, $fin] = static::bornesSituation($record);
        $aujourdhui = Carbon::today();

        if ($debut && $aujourdhui->lt($debut)) return $debut->toDateString();
        if ($fin && $aujourdhui->gt($fin)) return $fin->toDateString();

        return $aujourdhui->toDateString();
    }

    protected static function descriptionBornes(Budget $record): string
    {
        [$debut, $fin] = static::bornesSituation($record);

        return $debut || $fin
            ? 'du ' . ($debut?->format('d/m/Y') ?? '—') . ' au ' . ($fin?->format('d/m/Y') ?? '—') . '.'
            : 'aucune borne connue pour cet exercice, la date reste libre.';
    }

    /**
     * Date limite de l'état, refusée si elle sort de l'exercice. Le champ « jusqu_au » étant du
     * formulaire de l'action, l'erreur s'affiche sous lui plutôt que de fermer le modal.
     */
    protected static function normaliserSituation(Budget $record, mixed $valeur): Carbon
    {
        if (blank($valeur)) {
            throw ValidationException::withMessages([
                'jusqu_au' => 'Choisissez la date à laquelle l\'état doit être arrêté.',
            ]);
        }

        try {
            $situation = Carbon::parse($valeur)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'jusqu_au' => 'Date illisible : ' . (is_scalar($valeur) ? $valeur : gettype($valeur)) . '.',
            ]);
        }

        [$debut, $fin] = static::bornesSituation($record);

        if (($debut && $situation->lt($debut)) || ($fin && $situation->gt($fin))) {
            throw ValidationException::withMessages([
                'jusqu_au' => 'La situation au ' . $situation->format('d/m/Y') . ' est hors de l\'exercice '
                    . 'du budget ' . $record->code . ' (' . static::descriptionBornes($record) . ')',
            ]);
        }

        return $situation;
    }
}

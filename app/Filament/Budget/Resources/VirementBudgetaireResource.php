<?php

namespace App\Filament\Budget\Resources;

use App\Filament\Budget\Resources\VirementBudgetaireResource\Pages;
use App\Models\VirementBudgetaire;
use App\Models\Budget;
use App\Models\LigneBudgetaire;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tables\Enums\ActionsPosition;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use App\Filament\Forms\Components\ExerciceSelect;
use App\Models\Exercice;
use App\Services\Budget\MouvementCreditService;

class VirementBudgetaireResource extends Resource
{
    protected static ?string $model = VirementBudgetaire::class;
    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static ?string $navigationLabel = 'Mouvements de crédits';
    protected static ?string $modelLabel = 'mouvement de crédits';
    protected static ?string $pluralModelLabel = 'Mouvements de crédits';
    protected static ?string $navigationGroup = 'Budget & crédits';
    protected static ?int $navigationSort = 3;

    // ========================================
    // PERMISSIONS
    // ========================================

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('view_any_virement_budgetaire') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('create_virement_budgetaire') ?? false;
    }

    public static function canEdit($record): bool
    {
        if (!auth()->check()) return false;
        $user = auth()->user();
        // ✅ Workflow : seul un mouvement de gestion « en attente » est modifiable.
        //    (un mouvement approuvé se remet d'abord en attente ; un rejeté se récupère)
        if (!$record->estModifiableWorkflow()) return false;
        if ($user->can('super_admin_virement_budgetaire')) return true;

        // ✅ Permission standard du module (update_) ou permission historique du chef de service
        if (!$user->can('update_virement_budgetaire') && !$user->can('chef_service_budget_virement_budgetaire')) return false;

        return $record->estModifiable();   // exercice non clôturé
    }

    public static function canDelete($record): bool
    {
        if (!auth()->check()) return false;
        $user = auth()->user();
        if (!$user->can('super_admin_virement_budgetaire')) return false;
        return $record->estModifiable();
    }

    public static function canEditRecord($record): bool
    {
        $canEdit = static::canEdit($record);
        if (!$canEdit && $record->estLectureSeule()) {
            \Filament\Notifications\Notification::make()
                ->title('Édition impossible')->warning()
                ->body("L'exercice {$record->exercice->annee} est {$record->exercice->statut}. Seul un super admin peut modifier.")
                ->send();
        }
        return $canEdit;
    }

    public static function canView($record): bool
    {
        return auth()->user()?->can('view_virement_budgetaire') ?? false;
    }

    /** Étape du workflow : permission requise sur un mouvement non piloté par un collectif. */
    public static function peutUtiliser(string $permission, $record): bool
    {
        $user = auth()->user();

        if (!$user || $record->estPiloteParCollectif()) {
            return false;
        }

        return $user->can($permission) || $user->can('super_admin_virement_budgetaire');
    }

    /**
     * ✅ Refus côté serveur, appelé dans chaque action() avant toute écriture : `visible()` ne protège pas,
     *    une action masquée au rendu reste appelable.
     */
    public static function autoriser(string $permission, $record): void
    {
        if (static::peutUtiliser($permission, $record)) {
            return;
        }

        Notification::make()
            ->title('Action refusée — droit insuffisant')->danger()
            ->body("Cette étape du workflow exige la permission « {$permission} ». Elle s'accorde par rôle "
                . '(écran Rôles → module Budget → rubrique « Mouvements de crédits et collectifs »). '
                . 'Le mouvement reste consultable, rien n\'a été modifié.')
            ->persistent()->send();

        throw new Halt;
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

                Forms\Components\Section::make('Budget et Lignes')
                    ->schema([
                        Forms\Components\Select::make('budget_id')
                            ->label('Budget')
                            ->options(Budget::where('actif', true)->pluck('libelle', 'id'))
                            ->required()->searchable()->reactive()
                            ->afterStateUpdated(fn(callable $set) => $set('ligne_source_id', null) + $set('ligne_destination_id', null))
                            ->helperText('Sélectionnez d\'abord le budget'),

                        Forms\Components\Select::make('ligne_source_id')
                            ->label('Ligne source (qui perd du budget)')
                            ->required()->searchable()->reactive()
                            ->options(function (callable $get) {
                                $budgetId = $get('budget_id');
                                if (!$budgetId) return [];
                                return LigneBudgetaire::where('budget_id', $budgetId)
                                    ->with('nomenclature')->get()
                                    ->filter(fn($ligne) => $ligne->nomenclature !== null)
                                    ->mapWithKeys(fn($ligne) => [
                                        $ligne->id => $ligne->nomenclature->code . ' - ' . $ligne->nomenclature->libelle .
                                            ' (Disponible: ' . number_format($ligne->disponible_engagement, 0, ',', ' ') . ' FCFA)'
                                    ]);
                            })
                            ->helperText(function (callable $get) {
                                $ligneId = $get('ligne_source_id');
                                if (!$ligneId) return 'Ligne qui va céder du budget';
                                $ligne = LigneBudgetaire::find($ligneId);
                                return 'Disponible: ' . number_format($ligne->disponible_engagement, 0, ',', ' ') . ' FCFA';
                            }),

                        Forms\Components\Select::make('ligne_destination_id')
                            ->label('Ligne destination (qui reçoit du budget)')
                            ->required()->searchable()->reactive()
                            ->options(function (callable $get) {
                                $budgetId      = $get('budget_id');
                                $ligneSourceId = $get('ligne_source_id');
                                if (!$budgetId) return [];
                                return LigneBudgetaire::where('budget_id', $budgetId)
                                    ->where('id', '!=', $ligneSourceId)
                                    ->with('nomenclature')->get()
                                    ->filter(fn($ligne) => $ligne->nomenclature !== null)
                                    ->mapWithKeys(fn($ligne) => [
                                        $ligne->id => $ligne->nomenclature->code . ' - ' . $ligne->nomenclature->libelle .
                                            ' (Disponible: ' . number_format($ligne->disponible_engagement, 0, ',', ' ') . ' FCFA)'
                                    ]);
                            })
                            ->helperText(function (callable $get) {
                                $ligneId = $get('ligne_destination_id');
                                if (!$ligneId) return 'Ligne qui va recevoir du budget';
                                $ligne = LigneBudgetaire::find($ligneId);
                                return 'Disponible actuel : ' . number_format($ligne?->disponible_engagement ?? 0, 0, ',', ' ') . ' FCFA';
                            }),
                    ])
                    ->columns(1),

                // ═══ AVANT : pourquoi, analyse, autorisation et plafond ═══
                Forms\Components\Section::make('Avant : analyse et autorisation')
                    ->schema([
                        Forms\Components\TextInput::make('montant')
                            ->label('Montant')->required()->numeric()
                            ->prefix('FCFA')->minValue(1)->live(onBlur: true)
                            ->rules([
                                function (callable $get) {
                                    return function (string $attribute, $value, callable $fail) use ($get) {
                                        $ligneSourceId = $get('ligne_source_id');
                                        if ($ligneSourceId) {
                                            $ligne = LigneBudgetaire::find($ligneSourceId);
                                            if ($value > $ligne->disponible_engagement) {
                                                $fail("Le montant dépasse le disponible (" . number_format($ligne->disponible_engagement, 0, ',', ' ') . " FCFA)");
                                            }
                                        }
                                    };
                                },
                            ]),

                        Forms\Components\DatePicker::make('date_virement')
                            ->label('Date du mouvement')->required()->default(now()),

                        Forms\Components\Placeholder::make('qualification')
                            ->label('Type de mouvement (déduit des lignes)')
                            ->content(function (callable $get) {
                                $src = LigneBudgetaire::find($get('ligne_source_id'));
                                $dst = LigneBudgetaire::find($get('ligne_destination_id'));
                                if (!$src || !$dst) return 'Choisissez les deux lignes.';
                                $q = app(MouvementCreditService::class)->qualifier($src, $dst);
                                $decideur = app(MouvementCreditService::class)->decideurRequis($q['type']);
                                return new \Illuminate\Support\HtmlString(
                                    '<strong>' . e(MouvementCreditService::libelleType($q['type'])) . '</strong>'
                                        . ' — ' . e($q['sp_source']?->code ?? '?') . ' → ' . e($q['sp_destination']?->code ?? '?')
                                        . ($q['determine'] ? '' : '<br><span style="color:#b45309">⚠️ Sous-programme d\'une ligne non déterminé : traité comme virement (plafonné).</span>')
                                        . '<br>Décideur requis : <strong>' . e(MouvementCreditService::optionsDecideurs()[$decideur] ?? '—') . '</strong>'
                                );
                            })
                            ->columnSpanFull(),

                        Forms\Components\Placeholder::make('controle_plafond_apercu')
                            ->label('Plafond des virements')
                            ->content(function (callable $get, $record) {
                                $src = LigneBudgetaire::find($get('ligne_source_id'));
                                $dst = LigneBudgetaire::find($get('ligne_destination_id'));
                                if (!$src || !$dst || !$get('budget_id') || !$get('montant')) return '—';
                                $service = app(MouvementCreditService::class);
                                $type = $service->qualifier($src, $dst)['type'];
                                return $service->resumePlafond($service->controlerPlafond((int) $get('budget_id'), $type, (float) $get('montant'), $record?->id, $record?->origine ?? 'gestion'));
                            })
                            ->columnSpanFull(),

                        Forms\Components\Select::make('categorie_motif')
                            ->label('Pourquoi ?')
                            ->options(config('execution.motifs_mouvement', []))
                            ->required()->native(false),

                        Forms\Components\Toggle::make('integrer_collectif')
                            ->label('À intégrer au prochain collectif budgétaire')
                            ->inline(false),

                        Forms\Components\Textarea::make('motif')
                            ->label('Justification')->required()->rows(2)
                            ->placeholder('Ex : renforcement du carburant suite à la hausse des prix')
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('analyse_ecart')
                            ->label('Analyse des écarts (sous-exécution, besoin, économie...)')
                            ->rows(2)
                            ->helperText(function (callable $get) {
                                $service = app(MouvementCreditService::class);
                                $f = fn($s) => $s ? "{$s['code']} : dotation " . number_format($s['dotation'], 0, ',', ' ') . ", engagé {$s['taux']} %, disponible " . number_format($s['disponible'], 0, ',', ' ') : null;
                                return collect([
                                    $f($service->situationLigne(LigneBudgetaire::find($get('ligne_source_id')))),
                                    $f($service->situationLigne(LigneBudgetaire::find($get('ligne_destination_id')))),
                                ])->filter()->implode(' · ') ?: null;
                            })
                            ->columnSpanFull(),

                        Forms\Components\Placeholder::make('impact_apercu')
                            ->label('Impact sur la performance')
                            ->content(function (callable $get) {
                                $service = app(MouvementCreditService::class);
                                $src = $service->sousProgrammeDe(LigneBudgetaire::find($get('ligne_source_id')));
                                $i = $service->impactPerformance($src);
                                return $i
                                    ? "Sous-programme cédant {$i['sous_programme']} : {$i['activites']} activité(s), {$i['indicateurs']} indicateur(s) à vérifier (objectifs et PPA)."
                                    : 'Sous-programme de la ligne source non déterminé.';
                            })
                            ->columnSpanFull(),

                        Forms\Components\Toggle::make('impact_performance_verifie')
                            ->label('Impact sur les objectifs, indicateurs et activités du PPA vérifié')
                            ->inline(false),

                        Forms\Components\Textarea::make('impact_commentaire')
                            ->label('Commentaire sur l\'impact')->rows(2),
                    ])
                    ->columns(2),

                // ═══ PENDANT : décision et acte formel ═══
                Forms\Components\Section::make('Pendant : décision et acte formel')
                    ->description('L\'acte (référence et date) est exigé pour approuver le mouvement.')
                    ->schema([
                        Forms\Components\Select::make('decideur')
                            ->label('Décideur')
                            ->options(MouvementCreditService::optionsDecideurs())
                            ->native(false),

                        Forms\Components\TextInput::make('reference_decision')
                            ->label('Référence de l\'acte')->maxLength(255)
                            ->placeholder('Ex : Décision N°123/2026/DG'),

                        Forms\Components\DatePicker::make('date_acte')->label('Date de l\'acte'),

                        Forms\Components\FileUpload::make('piece_acte')
                            ->label('Acte signé (PDF)')
                            ->disk('public')->directory('mouvements-credits')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(10240),
                    ])
                    ->columns(2),
            ]);
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with('exercice');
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

                Tables\Columns\TextColumn::make('type_mouvement')
                    ->label('Type')->badge()
                    ->formatStateUsing(fn($state) => MouvementCreditService::libelleType($state))
                    ->color(fn($state) => match ($state) {
                        'fongibilite' => 'info',
                        'virement' => 'warning',
                        'transfert' => 'danger',
                        default => 'gray'
                    }),

                Tables\Columns\TextColumn::make('origine')
                    ->badge()->formatStateUsing(fn($state) => $state === 'collectif' ? 'Collectif' : 'Gestion')
                    ->color(fn($state) => $state === 'collectif' ? 'gray' : 'primary')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('numero')
                    ->label('Numéro')->searchable()->sortable()->weight('bold')->copyable(),

                Tables\Columns\TextColumn::make('budget.code')
                    ->label('Budget')->searchable()->sortable()->badge()->color('info'),

                Tables\Columns\TextColumn::make('ligneSource.nomenclature.code')
                    ->label('Source')->searchable()
                    ->formatStateUsing(
                        fn($record) => ($record->ligneSource?->nomenclature?->code ?? 'N/A') . ' - ' .
                            \Str::limit($record->ligneSource?->nomenclature?->libelle ?? '', 25)
                    )
                    ->wrap(),

                Tables\Columns\IconColumn::make('direction')
                    ->label('')->icon('heroicon-o-arrow-right')->color('primary')->size('lg'),

                Tables\Columns\TextColumn::make('ligneDestination.nomenclature.code')
                    ->label('Destination')->searchable()
                    ->formatStateUsing(
                        fn($record) => ($record->ligneDestination?->nomenclature?->code ?? 'N/A') . ' - ' .
                            \Str::limit($record->ligneDestination?->nomenclature?->libelle ?? '', 25)
                    )
                    ->wrap(),

                Tables\Columns\TextColumn::make('montant')
                    ->label('Montant')->money('XAF')->sortable()->weight('bold')->color('warning'),

                Tables\Columns\BadgeColumn::make('statut')
                    ->label('Statut')
                    ->colors([
                        'secondary' => 'en_attente',
                        'success'   => 'approuve',
                        'primary'   => 'execute',
                        'danger'    => 'rejete',
                        'gray'      => 'annule',
                    ])
                    ->formatStateUsing(fn(string $state): string => match ($state) {
                        'en_attente' => 'En attente',
                        'approuve'   => 'Approuvé',
                        'execute'    => 'Exécuté',
                        'rejete'     => 'Rejeté',
                        'annule'     => 'Annulé',
                        default      => $state,
                    }),

                Tables\Columns\TextColumn::make('date_virement')
                    ->label('Date')->date('d/m/Y')->sortable(),

                Tables\Columns\TextColumn::make('validateur.name')
                    ->label('Validé par')->placeholder('N/A')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('exercice_id')
                    ->label('Exercice')
                    ->relationship('exercice', 'annee')
                    ->searchable()->preload()
                    ->placeholder('Tous les exercices')
                    ->default(fn() => Exercice::getActif()?->id),

                Tables\Filters\SelectFilter::make('budget_id')
                    ->label('Budget')
                    ->relationship('budget', 'libelle')
                    ->searchable()->preload(),

                Tables\Filters\SelectFilter::make('type_mouvement')
                    ->label('Type')
                    ->options(collect(config('execution.types_mouvement', []))->map(fn($t) => $t['libelle'])->all()),

                Tables\Filters\SelectFilter::make('origine')
                    ->options(['gestion' => 'Gestion', 'collectif' => 'Collectif']),

                Tables\Filters\SelectFilter::make('statut')
                    ->label('Statut')
                    ->options([
                        'en_attente' => 'En attente',
                        'approuve'   => 'Approuvé',
                        'execute'    => 'Exécuté',
                        'rejete'     => 'Rejeté',
                        'annule'     => 'Annulé',
                    ]),
            ])

            // ════════════════════════════════════════════════════════
            // ✅ ACTIONS — un seul ActionGroup, aligné à gauche
            //    Pattern identique à BonCommandeResource
            // ════════════════════════════════════════════════════════
            ->actions([
                Tables\Actions\ActionGroup::make([

                    Tables\Actions\ViewAction::make(),

                    Tables\Actions\EditAction::make()
                        ->visible(fn($record) => static::canEdit($record)),

                    // ── Workflow : chaque étape est contrôlée par sa permission.
                    //    visible() masque le bouton, autoriser() refuse l'appel (une action masquée reste appelable). ──
                    Tables\Actions\Action::make('approuver')
                        ->label('Approuver')
                        ->icon('heroicon-o-check-circle')->color('success')
                        ->visible(fn($record) => $record->statut === 'en_attente' && static::peutUtiliser('approuver_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('approuver_virement_budgetaire', $record))
                        ->requiresConfirmation()
                        ->modalHeading('Approuver le mouvement')
                        ->modalDescription(function ($record) {
                            $service = app(MouvementCreditService::class);
                            $type = $service->typeDe($record);
                            return MouvementCreditService::libelleType($type) . ' de ' . number_format($record->montant, 0, ',', ' ') . " FCFA.\n"
                                . $service->resumePlafond($service->controlerPlafond((int) $record->budget_id, $type, (float) $record->montant, $record->id, $record->origine ?? 'gestion'));
                        })
                        // ✅ Acte formel saisi dans la fenêtre d'approbation (pré-rempli s'il existe déjà)
                        ->form(fn($record) => static::champsActeFormel($record))
                        ->action(function ($record, array $data) {
                            static::autoriser('approuver_virement_budgetaire', $record);
                            static::approuverAvecActe($record, $data);
                        }),

                    Tables\Actions\Action::make('executer')
                        ->label('Exécuter')
                        ->icon('heroicon-o-bolt')->color('primary')
                        ->visible(fn($record) => $record->statut === 'approuve' && static::peutUtiliser('executer_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('executer_virement_budgetaire', $record))
                        ->requiresConfirmation()
                        ->modalHeading('Exécuter le mouvement')
                        ->modalDescription(fn($record) => 'Les crédits (' . number_format($record->montant, 0, ',', ' ') . ' FCFA) seront déplacés. Une annulation ultérieure passera par une contre-passation.')
                        ->action(function ($record) {
                            static::autoriser('executer_virement_budgetaire', $record);
                            static::transition(fn() => $record->executer(), 'Mouvement exécuté : lignes budgétaires mises à jour');
                        }),

                    Tables\Actions\Action::make('retirer_approbation')
                        ->label("Retirer l'approbation")
                        ->icon('heroicon-o-arrow-uturn-left')->color('warning')
                        ->visible(fn($record) => $record->statut === 'approuve' && static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->form([Forms\Components\Textarea::make('motif')->label('Motif (ex. : correction du montant)')->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('remettre_en_attente_virement_budgetaire', $record);
                            static::transition(fn() => $record->remettreEnAttente(auth()->user(), $data['motif']), 'Mouvement remis en attente : il est de nouveau modifiable');
                        }),

                    Tables\Actions\Action::make('rejeter')
                        ->label('Rejeter')
                        ->icon('heroicon-o-x-circle')->color('danger')
                        ->visible(fn($record) => in_array($record->statut, ['en_attente', 'approuve'], true) && static::peutUtiliser('rejeter_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('rejeter_virement_budgetaire', $record))
                        ->form([Forms\Components\Textarea::make('motif')->label('Motif du rejet')->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('rejeter_virement_budgetaire', $record);
                            static::transition(fn() => $record->rejeter(auth()->user(), $data['motif']), 'Mouvement rejeté');
                        }),

                    Tables\Actions\Action::make('recuperer')
                        ->label('Récupérer (remettre en attente)')
                        ->icon('heroicon-o-arrow-path')->color('info')
                        ->visible(fn($record) => $record->statut === 'rejete' && static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->modalDescription(fn($record) => $record->motif_rejet ? 'Motif du rejet : ' . $record->motif_rejet : null)
                        ->form([Forms\Components\Textarea::make('motif')->label('Motif de la récupération (corrections prévues)')->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('remettre_en_attente_virement_budgetaire', $record);
                            static::transition(fn() => $record->remettreEnAttente(auth()->user(), $data['motif']), 'Mouvement récupéré : il est de nouveau modifiable');
                        }),

                    Tables\Actions\Action::make('annuler_mouvement')
                        ->label('Annuler le mouvement')
                        ->icon('heroicon-o-no-symbol')->color('gray')
                        ->visible(fn($record) => in_array($record->statut, ['en_attente', 'approuve', 'rejete'], true) && static::peutUtiliser('annuler_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('annuler_virement_budgetaire', $record))
                        ->modalDescription('Le mouvement reste consultable, et pourra être réactivé si nécessaire.')
                        ->form([Forms\Components\Textarea::make('motif')->label("Motif de l'annulation")->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('annuler_virement_budgetaire', $record);
                            static::transition(fn() => $record->annulerMouvement(auth()->user(), $data['motif']), 'Mouvement annulé');
                        }),

                    Tables\Actions\Action::make('reactiver')
                        ->label('Réactiver (remettre en attente)')
                        ->icon('heroicon-o-arrow-path')->color('info')
                        ->visible(fn($record) => $record->statut === 'annule' && static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->authorize(fn($record) => static::peutUtiliser('remettre_en_attente_virement_budgetaire', $record))
                        ->modalDescription(fn($record) => 'Le mouvement repasse en attente et redevient modifiable ; il devra être approuvé à nouveau.'
                            . ($record->motif_annulation ? "\nMotif de l'annulation : " . $record->motif_annulation : ''))
                        ->form([Forms\Components\Textarea::make('motif')->label('Motif de la réactivation')->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('remettre_en_attente_virement_budgetaire', $record);
                            static::transition(fn() => $record->remettreEnAttente(auth()->user(), $data['motif']), 'Mouvement réactivé : il est de nouveau modifiable');
                        }),

                    Tables\Actions\Action::make('annuler_execution')
                        ->label("Annuler l'exécution (contre-passation)")
                        ->icon('heroicon-o-arrow-uturn-down')->color('danger')
                        ->visible(fn($record) => $record->statut === 'execute' && static::peutUtiliser('annuler_execution_mouvement_credit', $record))
                        ->authorize(fn($record) => static::peutUtiliser('annuler_execution_mouvement_credit', $record))
                        ->modalDescription('Les crédits reviennent sur la ligne source, et le mouvement repasse en attente. Refusé si la ligne destination a déjà engagé les crédits reçus.')
                        ->form([Forms\Components\Textarea::make('motif')->label('Motif de la contre-passation')->required()->rows(2)])
                        ->action(function ($record, array $data) {
                            static::autoriser('annuler_execution_mouvement_credit', $record);
                            static::transition(fn() => $record->annulerExecution(auth()->user(), $data['motif']), 'Exécution annulée : crédits restitués à la ligne source');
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
                    // ✅ Seuls les mouvements en attente ou rejetés : un mouvement exécuté
                    //    entre dans le budget rectifié des lignes, le supprimer fausserait les dotations.
                    Tables\Actions\DeleteBulkAction::make()
                        ->authorize(fn() => auth()->user()?->can('super_admin_virement_budgetaire') ?? false)
                        ->action(function ($records) {
                            // ✅ canDelete() : super admin du module + exercice non clôturé
                            $autorises = $records->filter(fn($r) => static::canDelete($r));
                            $refusesDroit = $records->count() - $autorises->count();

                            if ($autorises->isEmpty()) {
                                Notification::make()
                                    ->title('Suppression refusée')->danger()
                                    ->body('Supprimer un mouvement exige « super_admin_virement_budgetaire » et un exercice ouvert. '
                                        . $refusesDroit . ' mouvement(s) non supprimable(s) pour vous.')
                                    ->persistent()->send();
                                return;
                            }

                            $supprimables = $autorises->filter(fn($r) => in_array($r->statut, ['en_attente', 'rejete'], true));
                            $supprimables->each->delete();
                            $refuses = $autorises->count() - $supprimables->count();
                            Notification::make()
                                ->title($supprimables->count() . ' mouvement(s) supprimé(s)')
                                ->body($refuses ? "{$refuses} mouvement(s) approuvé(s) ou exécuté(s) conservé(s)." : null)
                                ->success()->send();
                        }),
                ]),
            ])
            // ✅ État des mouvements de crédits (PDF) : par type, sous-programme, titres, collectifs
            ->headerActions([
                Tables\Actions\Action::make('etatMouvementsPdf')
                    ->label('État des mouvements (PDF)')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('danger')
                    ->modalHeading('État des mouvements de crédits')
                    ->modalSubmitActionLabel('Générer le PDF')
                    ->form([
                        Forms\Components\Select::make('budget_id')
                            ->label('Budget')
                            ->options(fn() => Budget::withoutGlobalScope('exercice')->orderByDesc('exercice')
                                ->get()->mapWithKeys(fn($b) => [$b->id => "{$b->code} — {$b->libelle}" . ($b->actif ? ' (actif)' : '')]))
                            ->default(fn() => \App\Services\StatistiquesBudgetaires::getVueEnsemble()['budget']?->id ?? null)
                            ->required()->live()
                            ->afterStateUpdated(fn(Forms\Set $set, $state) => $set('collectif_ids', static::idsCollectifsAdoptes($state))),

                        Forms\Components\Grid::make(2)->schema([
                            Forms\Components\DatePicker::make('du')->label('Du (facultatif)'),
                            Forms\Components\DatePicker::make('au')->label('Au (facultatif)'),
                        ]),

                        Forms\Components\Grid::make(2)->schema([
                            Forms\Components\Toggle::make('inclure_gestion')
                                ->label('Inclure les mouvements de gestion (fongibilités, virements, transferts)')
                                ->default(true),
                            Forms\Components\Toggle::make('executes_seulement')
                                ->label('Mouvements exécutés seulement')
                                ->helperText('Décoché : approuvés et exécutés')
                                ->default(true),
                        ]),

                        Forms\Components\CheckboxList::make('collectif_ids')
                            ->label('Collectifs budgétaires à inclure (adoptés et projets)')
                            ->options(fn(Forms\Get $get) => static::optionsCollectifsAdoptes($get('budget_id')))
                            ->default(fn() => static::idsCollectifsAdoptes(\App\Services\StatistiquesBudgetaires::getVueEnsemble()['budget']?->id ?? null))
                            ->bulkToggleable()
                            ->columns(1)
                            ->helperText('Cochez un, plusieurs ou aucun collectif : chacun aura son tableau A-RECETTES / B-DÉPENSES sur le même état.'),
                    ])
                    ->action(function (array $data) {
                        $budget = Budget::withoutGlobalScope('exercice')->findOrFail($data['budget_id']);

                        $etat = app(\App\Services\Budget\EtatMouvementsCreditsService::class)->construire(
                            $budget,
                            $data['du'] ?? null,
                            $data['au'] ?? null,
                            (bool) ($data['executes_seulement'] ?? true),
                            array_map('intval', $data['collectif_ids'] ?? []),
                            (bool) ($data['inclure_gestion'] ?? true),
                        );

                        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.etat-mouvements-credits', $etat + [
                            'structure' => \App\Models\ParametresStructure::where('actif', true)->first() ?? \App\Models\ParametresStructure::first(),
                        ])->setPaper('a4', 'landscape');

                        return response()->streamDownload(
                            fn() => print($pdf->output()),
                            'mouvements_credits_' . $budget->code . '_' . now()->format('Ymd_His') . '.pdf'
                        );
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    /** Collectifs ADOPTÉS de l'exercice d'un budget (état des mouvements). */
    public static function optionsCollectifsAdoptes($budgetId): array
    {
        $budget = $budgetId ? Budget::withoutGlobalScope('exercice')->find($budgetId) : null;

        return $budget
            ? \App\Models\CollectifBudgetaire::where('exercice_id', $budget->exercice_id)->whereIn('statut', ['adopte', 'projet'])
            ->orderBy('date_collectif')->get()
            ->mapWithKeys(fn($c) => [$c->id => "{$c->numero} — {$c->libelle} (" . $c->date_collectif?->format('d/m/Y') . ')'
                . ($c->statut === 'projet' ? ' — PROJET' : '')])->all()
            : [];
    }

    public static function idsCollectifsAdoptes($budgetId): array
    {
        return array_map('strval', array_keys(static::optionsCollectifsAdoptes($budgetId)));
    }

    /** Exécute une transition du workflow avec un message clair en cas de règle non respectée. */
    /**
     * ✅ Champs de l'acte formel (référence et date de la décision), exigés pour approuver un mouvement
     *    de gestion. Réutilisable depuis la page du mouvement : VirementBudgetaireResource::champsActeFormel($record).
     */
    public static function champsActeFormel($record): array
    {
        if (($record->origine ?? 'gestion') === 'collectif') {
            return [];
        }

        return [
            Forms\Components\Placeholder::make('info_acte')
                ->label('')
                ->content('Un mouvement de crédits de gestion est approuvé sur la base d\'un acte formel (décision, note de service…).'),
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\TextInput::make('reference_decision')
                    ->label('Référence de la décision')
                    ->default($record->reference_decision)
                    ->required()->maxLength(255)
                    ->placeholder('Ex. : Décision n° 045/DG/HGY'),
                Forms\Components\DatePicker::make('date_acte')
                    ->label('Date de la décision')
                    ->default($record->date_acte)
                    ->required()
                    ->maxDate(now()),
            ]),
        ];
    }

    /** ✅ Enregistre l'acte formel puis approuve, avec un message clair en cas de refus (jamais d'erreur 500). */
    public static function approuverAvecActe($record, array $data): void
    {
        static::transition(function () use ($record, $data) {
            if (!empty($data['reference_decision']) || !empty($data['date_acte'])) {
                $record->forceFill(array_filter([
                    'reference_decision' => $data['reference_decision'] ?? null,
                    'date_acte'          => $data['date_acte'] ?? null,
                ]))->saveQuietly();
            }
            $record->approuver(auth()->user());
        }, 'Mouvement approuvé');
    }

    public static function transition(callable $etape, string $succes): void
    {
        try {
            $etape();
            Notification::make()->title($succes)->success()->send();
        } catch (\DomainException $e) {
            Notification::make()->title('Action impossible')->warning()->body($e->getMessage())->persistent()->send();
        } catch (\Exception $e) {
            Notification::make()->title('Erreur')->danger()->body($e->getMessage())->persistent()->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListVirementBudgetaires::route('/'),
            'create' => Pages\CreateVirementBudgetaire::route('/create'),
            'edit'   => Pages\EditVirementBudgetaire::route('/{record}/edit'),
            'view'   => Pages\ViewVirementBudgetaire::route('/{record}'),
        ];
    }
}

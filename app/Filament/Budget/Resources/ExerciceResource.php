<?php

namespace App\Filament\Budget\Resources;

use App\Filament\Budget\Resources\ExerciceResource\Pages;
use App\Models\Exercice;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Notifications\Notification;
use App\Services\ReconductionExerciceService;
use App\Filament\Clusters\GestionBudgetaire;


class ExerciceResource extends Resource
{
    protected static ?string $model = Exercice::class;

    // protected static ?string $cluster = GestionBudgetaire::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar';

    protected static ?string $navigationLabel = 'Exercices Budgétaires';

    protected static ?string $modelLabel = 'Exercice';

    protected static ?string $pluralModelLabel = 'Exercices Budgétaires';

    protected static ?string $navigationGroup = 'Paramétrage du budget';

    protected static ?int $navigationSort = 1;

    /**
     * Permissions – Exercice budgétaire
     */
    public static function canViewAny(): bool
    {
        return auth()->check()
            && auth()->user()->can('view_any_exercice');
    }

    public static function canView($record): bool
    {
        return auth()->check()
            && auth()->user()->can('view_exercice');
    }

    public static function canCreate(): bool
    {
        return auth()->check()
            && auth()->user()->can('create_exercice');
    }

    public static function canEdit($record): bool
    {
        // Uniquement la permission : `canEdit()` tourne pour chaque ligne au rendu de la liste,
        // donc y exprimer la règle métier envoie un toast à quelqu'un qui n'a rien cliqué.
        // Le bouton reste visible et c'est EditExercice::mount() qui refuse, à l'écran.
        return auth()->check()
            && auth()->user()->can('update_exercice');
    }

    public static function canDelete($record): bool
    {
        if (!auth()->check()) {
            return false;
        }

        if (!auth()->user()->can('delete_exercice')) {
            return false;
        }

        return $record->estModifiable();
    }

    /**
     * Icônes et couleurs des actions du cycle de vie, indexées sur la méthode du modèle.
     */
    private const ACTION_HABILLAGES = [
        'passerEnPreparation'  => ['heroicon-o-pencil-square',   'info'],
        'soumettreArbitrage'   => ['heroicon-o-scale',           'warning'],
        'revenirEnPreparation' => ['heroicon-o-arrow-uturn-left', 'gray'],
        'adopter'              => ['heroicon-o-check-badge',     'success'],
        'activer'              => ['heroicon-o-check-circle',    'success'],
        // #167 — ouvrir une année de travail, puis la refermer sans rien clôturer.
        'ouvrirAnnee'          => ['heroicon-o-sun',             'success'],
        'desactiverAnnee'      => ['heroicon-o-arrow-uturn-left', 'gray'],
        'archiver'             => ['heroicon-o-archive-box',     'danger'],
    ];

    /**
     * #167 — l'habillage d'une transition, lu par la liste et par la fiche : le même bouton porte le
     * même cône et la même couleur des deux côtés.
     *
     * @return array{0: string, 1: string}
     */
    public static function habillage(string $methode): array
    {
        return self::ACTION_HABILLAGES[$methode] ?? ['heroicon-o-arrow-right', 'primary'];
    }

    /**
     * La phrase de modale d'une transition : « quel statut vers quel statut », plus l'avertissement
     * propre à chaque pas. Une seule source pour la liste et pour la fiche — la couronne se décrit ici,
     * pas deux fois.
     */
    public static function phraseTransition(string $methode, string $de, array $transition, Exercice $record): string
    {
        $phrase = "L'exercice {$record->annee} passe de "
            . Exercice::STATUTS[$de] . ' à ' . Exercice::STATUTS[$transition['vers']] . '.';

        return match ($methode) {
            'activer' => $phrase . " La couronne se déplace ici : {$record->annee} devient l'année "
                . "de référence de tous les écrans, l'année ouverte en place garde son statut.",
            'ouvrirAnnee' => $phrase . " La couronne n'est pas prise : l'année de référence "
                . 'reste celle en place, et les deux années ouvertes restent saisissables ensemble. '
                . "Pour déplacer la couronne sur {$record->annee}, utilisez « "
                . Exercice::ACTION_COURONNE['libelle'] . ' ».',
            'soumettreArbitrage' => $phrase . " Les chiffres sont verrouillés : plus aucune saisie "
                . "tant que l'exercice n'est pas redescendu en préparation.",
            'adopter' => $phrase . " La date et l'auteur de l'adoption sont enregistrés.",
            'desactiverAnnee' => $phrase . " Refermer n'est pas clôturer : aucun bilan n'est écrit, "
                . "les documents de {$record->annee} sont conservés et la saisie redevient une "
                . 'préparation.',
            'archiver' => $phrase . " L'exercice ne sera plus accessible qu'en consultation.",
            default => $phrase,
        };
    }

    /**
     * La phrase de la COURONNE (hors TRANSITIONS : elle ne fait pas avancer l'exercice), source unique
     * de la liste et de la fiche.
     */
    public static function phraseCouronne(Exercice $record): string
    {
        $reference = Exercice::getActif();

        $entete = $reference && (int) $reference->id !== (int) $record->id
            ? "L'année de référence **{$reference->annee}** perd la couronne au profit de **{$record->annee}**."
            : "Aucune année ne tient la couronne : **{$record->annee}** devient l'année de référence.";

        return $entete . "\n\n"
            . "- Aucun statut n'est modifié : {$record->annee} reste « {$record->getBadgeStatut()} ».\n"
            . "- La référence borne les tableaux de bord et le choix par défaut de l'exercice de travail.\n"
            . "- Une année qui tient la couronne ne peut plus être refermée : déplacez-la d'abord.";
    }

    /**
     * Les actions du cycle de vie, dérivées d'Exercice::TRANSITIONS : une seule source pour
     * « quel statut donne quelle action », et la permission de chaque transition est vérifiée à
     * l'exécution (`authorize`) et pas seulement à l'affichage.
     *
     * « Clôturer » reste écrit à la main plus bas : sa modale affiche la pré-validation de
     * `ValidationExerciceService`.
     *
     * @return array<int, \Filament\Tables\Actions\Action>
     */
    private static function cycleActions(): array
    {
        $actions = [];

        foreach (Exercice::TRANSITIONS as $de => $sorties) {
            foreach ($sorties as $transition) {
                $methode = $transition['methode'];

                if ($methode === 'cloturer') {
                    continue;
                }

                [$icone, $couleur] = self::ACTION_HABILLAGES[$methode]
                    ?? ['heroicon-o-arrow-right', 'primary'];

                $actions[] = Tables\Actions\Action::make($methode)
                    ->label($transition['libelle'])
                    ->icon($icone)
                    ->color($couleur)
                    ->visible(fn ($record) => $record->statut === $de)
                    ->authorize($transition['permission'])
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => $transition['libelle'])
                    ->modalDescription(fn ($record) => self::phraseTransition(
                        $methode, $de, $transition, $record
                    ))
                    ->action(function ($record) use ($transition, $methode) {
                        try {
                            $record->{$methode}(auth()->user());

                            Notification::make()
                                ->title("Exercice {$record->annee}")
                                ->success()
                                ->body($record->getBadgeStatut())
                                ->send();
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Transition refusée')
                                ->danger()
                                ->body($e->getMessage())
                                ->send();
                        }
                    });
            }
        }

        return $actions;
    }


    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Informations de l\'exercice')
                    ->schema([
                        Forms\Components\TextInput::make('annee')
                            ->label('Année budgétaire')
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->numeric()
                            ->minValue(2020)
                            ->maxValue(2050)
                            ->placeholder('Ex: 2025')
                            ->helperText('Année de l\'exercice budgétaire'),

                        Forms\Components\TextInput::make('libelle')
                            ->label('Libellé')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Ex: Exercice budgétaire 2025')
                            ->default(
                                fn(callable $get) =>
                                $get('annee') ? 'Exercice budgétaire ' . $get('annee') : null
                            ),

                        Forms\Components\Textarea::make('description')
                            ->label('Description')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Description détaillée de l\'exercice'),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Période')
                    ->schema([
                        Forms\Components\DatePicker::make('date_debut')
                            ->label('Date de début')
                            ->required()
                            ->default(
                                fn(callable $get) =>
                                $get('annee') ? now()->year($get('annee'))->startOfYear() : null
                            ),

                        Forms\Components\DatePicker::make('date_fin')
                            ->label('Date de fin')
                            ->required()
                            ->default(
                                fn(callable $get) =>
                                $get('annee') ? now()->year($get('annee'))->endOfYear() : null
                            ),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Statut et activation')
                    ->schema([
                        // Le statut n'est plus un champ libre : il ne se prend que par les actions
                        // du cycle de vie, chacune sous sa permission.
                        Forms\Components\Placeholder::make('statut_affiche')
                            ->label('Statut')
                            ->content(fn (?Exercice $record) => $record?->getBadgeStatut()
                                ?? Exercice::STATUTS['brouillon']),

                        // #167 — les deux notions sont affichées séparément : le statut dit « on saisit »,
                        // la couronne dit « c'est l'année de référence des écrans ».
                        Forms\Components\Placeholder::make('exercice_cours')
                            ->label('Année de référence (couronne)')
                            ->content(fn (?Exercice $record) => $record?->estReferentiel()
                                ? '✅ Oui — c\'est elle qui filtre les écrans'
                                : ($record?->estOuvert()
                                    ? "— Non, mais {$record->annee} est ouverte : la saisie y est possible"
                                    : '— Non')),

                        Forms\Components\Placeholder::make('prochaines_actions')
                            ->label('Transitions possibles')
                            ->visible(fn (?Exercice $record) => (bool) $record)
                            ->content(fn (?Exercice $record) => $record
                                ? (implode(' · ', array_column($record->transitionsDisponibles(), 'libelle'))
                                    ?: 'Aucune — exercice clos')
                                : 'Depuis la liste : Ouvrir la préparation → Soumettre à l\'arbitrage → '
                                    . "Adopter au conseil → Lancer l'exercice"),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Reconduction')
                    ->description('Lien posé par l\'action « Reconduire », pas par la fiche')
                    ->schema([
                        // #99 ② — `exercice_source_id` n'est pas une saisie : c'est la trace de la
                        // recopie, et le service le pose avec `reconduction_effectuee` après avoir
                        // vérifié la cible. Le laisser éditable permettait de déclarer qu'un classeur
                        // vient d'un exercice archivé sans rien recopier ni passer la garde du service.
                        Forms\Components\Placeholder::make('exercice_source_affiche')
                            ->label('Exercice source')
                            ->content(fn (?Exercice $record) => $record?->exerciceSource
                                ? "↩︎ {$record->exerciceSource->libelle} ({$record->exerciceSource->annee})"
                                : '— Aucun (nouvel exercice)')
                            ->helperText('Se remplit par l\'action « Reconduire » depuis la liste des exercices'),

                        Forms\Components\Toggle::make('reconduction_effectuee')
                            ->label('Reconduction effectuée')
                            ->disabled()
                            ->helperText('Sera activé automatiquement après reconduction'),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->collapsed(),

                Forms\Components\Section::make('Observations')
                    ->schema([
                        Forms\Components\Textarea::make('observations')
                            ->label('Observations')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->collapsible()
                    ->collapsed(),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('annee')
                    ->label('Année')
                    ->sortable()
                    ->searchable()
                    ->weight('bold')
                    ->size('lg'),

                Tables\Columns\TextColumn::make('libelle')
                    ->label('Libellé')
                    ->searchable()
                    ->wrap()
                    ->limit(50),

                Tables\Columns\BadgeColumn::make('statut')
                    ->label('Statut')
                    ->colors(Exercice::COULEURS)
                    ->formatStateUsing(fn(?string $state): string => Exercice::STATUTS[$state] ?? (string) $state)
                    ->sortable(),

                Tables\Columns\IconColumn::make('actif')
                    ->label('Actif')
                    ->boolean()
                    ->sortable(),

                Tables\Columns\TextColumn::make('date_debut')
                    ->label('Début')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('date_fin')
                    ->label('Fin')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('date_cloture')
                    ->label('Clôture')
                    ->date('d/m/Y H:i')
                    ->sortable()
                    ->toggleable()
                    ->placeholder('—'),

                Tables\Columns\IconColumn::make('reconduction_effectuee')
                    ->label('Reconduit')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('exerciceSource.annee')
                    ->label('Source')
                    ->sortable()
                    ->toggleable()
                    ->badge()
                    ->color('info')
                    ->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('statut')
                    ->label('Statut')
                    ->options(Exercice::STATUTS),

                Tables\Filters\TernaryFilter::make('actif')
                    ->label('Actif'),

                Tables\Filters\TernaryFilter::make('reconduction_effectuee')
                    ->label('Reconduit'),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\EditAction::make(),

                    // Actions du cycle de vie : ouvrir la préparation, la soumettre à l'arbitrage,
                    // l'adopter, la relancer, lancer l'exercice, l'archiver.
                    // Une seule source des statuts : Exercice::TRANSITIONS.
                    ...static::cycleActions(),

                    // Action : Clôturer (écrite à part : sa modale porte la pré-validation)
                    Tables\Actions\Action::make('cloturer')
                        ->label('Clôturer')
                        ->icon('heroicon-o-lock-closed')
                        ->color('warning')
                        ->visible(fn($record) => $record->estOuvert())
                        ->authorize('cloturer_exercice')
                        ->requiresConfirmation()
                        ->modalHeading('Clôturer cet exercice')
                        ->modalDescription(function ($record) {
                            $service = app(\App\Services\ValidationExerciceService::class);
                            $validation = $service->validerCloture($record);

                            $description = "**Exercice {$record->annee}**\n\n";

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

                            // Statistiques
                            if (isset($validation['stats'])) {
                                $stats = $validation['stats'];
                                $description .= "### 📊 Statistiques budgétaires\n\n";
                                $description .= "- **Budget total** : " . number_format($stats['budget_total'], 0, ',', ' ') . " FCFA\n";
                                $description .= "- **Engagé** : " . number_format($stats['engage_total'], 0, ',', ' ') . " FCFA\n";
                                $description .= "- **Disponible** : " . number_format($stats['disponible'], 0, ',', ' ') . " FCFA\n";
                                $description .= "- **Taux d'exécution** : " . number_format($stats['taux_execution'], 2) . "%\n\n";
                            }

                            if ($validation['valid']) {
                                $description .= "✅ **L'exercice peut être clôturé.**\n\n";
                                $description .= "⚠️ Une fois clôturé, l'exercice ne pourra plus être modifié (sauf par un super admin).";
                            } else {
                                $description .= "❌ **Corrigez les erreurs avant de clôturer.**";
                            }

                            return new \Illuminate\Support\HtmlString(
                                \Illuminate\Support\Str::markdown($description)
                            );
                        })
                        ->modalSubmitActionLabel('Clôturer définitivement')
                        ->modalCancelActionLabel('Annuler')
                        ->disabled(function ($record) {
                            $service = app(\App\Services\ValidationExerciceService::class);
                            $validation = $service->validerCloture($record);
                            return !$validation['valid'];
                        })
                        ->action(function ($record) {
                            try {
                                // Mettre à jour les statistiques
                                $record->mettreAJourStatistiques();

                                // Clôturer
                                $record->cloturer(auth()->user());

                                Notification::make()
                                    ->title('Exercice clôturé')
                                    ->success()
                                    ->body("L'exercice {$record->annee} a été clôturé avec succès.")
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Erreur')
                                    ->danger()
                                    ->body($e->getMessage())
                                    ->send();
                            }
                        }),
                    // #167 — Action : la COURONNE seule, écrite à part parce qu'elle n'est pas un pas de
                    // statut. « Lancer l'exercice » couronne EN faisant avancer l'exercice et exige le
                    // conseil ; ici on déplace seulement l'année de référence, sur une année déjà ouverte.
                    Tables\Actions\Action::make(Exercice::ACTION_COURONNE['methode'])
                        ->label(Exercice::ACTION_COURONNE['libelle'])
                        ->icon('heroicon-o-star')
                        ->color('warning')
                        ->visible(fn($record) => $record->estOuvert())
                        ->authorize(Exercice::ACTION_COURONNE['permission'])
                        ->requiresConfirmation()
                        ->modalHeading(Exercice::ACTION_COURONNE['libelle'])
                        ->modalDescription(fn ($record) => new \Illuminate\Support\HtmlString(
                            \Illuminate\Support\Str::markdown(self::phraseCouronne($record))
                        ))
                        ->action(function ($record) {
                            try {
                                $record->definirReferentiel(auth()->user());

                                Notification::make()
                                    ->title("Exercice {$record->annee}")
                                    ->success()
                                    ->body('Année de référence (couronne posée).')
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Couronne refusée')
                                    ->danger()
                                    ->body($e->getMessage())
                                    ->send();
                            }
                        }),
                    // Action : Reconduire vers un nouvel exercice
                    Tables\Actions\Action::make('reconduire')
                        ->label('Reconduire')
                        ->icon('heroicon-o-arrow-path')
                        ->authorize('reconduire_exercice')
                        ->color('info')
                        // #167 — une année OUVERTE est une source de recopie, couronnée ou non.
                        ->visible(fn($record) => $record->estCloture() || $record->estOuvert())
                        ->form([
                            Forms\Components\Section::make('Exercice cible')
                                ->description('Vers quel exercice reconduire ?')
                                ->schema([
                                    Forms\Components\Select::make('exercice_cible_id')
                                        ->label('Exercice de destination')
                                        ->options(function ($record) {
                                            // La cible déjà conduite reste PROPOSÉE : depuis ②.4c-1 une
                                            // seconde passe est une relance incrémenteuse, pas une erreur.
                                            // La masquer rendrait la relance inaccessible — l'écran ne doit
                                            // jamais fermer une porte sur l'état qu'il existe pour vérifier.
                                            return \App\Models\Exercice::ciblesReconduction()
                                                ->where('id', '!=', $record->id)
                                                ->where('annee', '>', $record->annee)
                                                ->orderBy('annee')
                                                ->get()
                                                ->mapWithKeys(fn ($cible) => [
                                                    $cible->id => "{$cible->libelle} — {$cible->motifReconduction($record)}",
                                                ]);
                                        })
                                        // Les options d'un Select ne sont pas validées : un identifiant
                                        // hors liste partirait quand même en reconduction.
                                        ->in(fn(Forms\Components\Select $component) => array_keys($component->getOptions()))
                                        ->required()
                                        ->searchable()
                                        // L'aperçu compte du côté de la cible : il doit donc être recalculé
                                        // quand la destination change.
                                        ->live()
                                        ->helperText('Uniquement un exercice en brouillon ou en préparation, '
                                            . "postérieur à l'exercice reconduit"),
                                ]),

                            Forms\Components\Section::make('Options de reconduction')
                                ->schema([
                                    Forms\Components\Toggle::make('reconduire_budget')
                                        ->label('Reconduire le budget')
                                        ->default(true)
                                        ->inline(false)
                                        ->live()
                                        // Cocher le budget coche la nomenclature : les lignes du classeur
                                        // s'accrochent à celles de l'année cible, sans elles rien ne se pose.
                                        ->afterStateUpdated(fn ($state, callable $set) => $state
                                            ? $set('reconduire_nomenclature', true)
                                            : null)
                                        ->helperText("Le classeur de l'exercice cible reçoit la DOTATION FINALE de "
                                            . "l'exercice qui clôture (initial + virements exécutés + collectifs "
                                            . "adoptés), pas le budget initial voté. Le nouveau classeur naît en "
                                            . 'élaboration et NON ACTIF : les écrans de saisie listent tous le budget '
                                            . 'actif sans distinction d\'exercice.'),

                                    Forms\Components\Toggle::make('reconduire_recettes')
                                        ->label('Reconduire les recettes')
                                        ->default(true)
                                        ->inline(false)
                                        ->live()
                                        // Comme le budget : les lignes de prévision s'accrochent à
                                        // l'imputation de l'année cible, par son code.
                                        ->afterStateUpdated(fn ($state, callable $set) => $state
                                            ? $set('reconduire_nomenclature', true)
                                            : null)
                                        ->helperText("La prévision de l'exercice cible reçoit la DOTATION FINALE "
                                            . "de l'exercice qui clôture (prévision initiale + mouvements des "
                                            . 'collectifs adoptés), et chaque ligne neuve est répartie sur ses '
                                            . 'douze mois. Le nouveau document naît en élaboration et NON ACTIF, '
                                            . 'comme le classeur de dépenses.'),

                                    Forms\Components\Toggle::make('reconduire_nomenclature')
                                        ->label('Reconduire la nomenclature budgétaire')
                                        ->default(true)
                                        ->inline(false)
                                        // La recopie du budget comme celle des recettes imposent celle de la
                                        // nomenclature : la case reste affichée, verrouillée sur « oui », au
                                        // lieu de annoncer un refus que le service applique quand même.
                                        ->disabled(fn (callable $get) => (bool) $get('reconduire_budget')
                                            || (bool) $get('reconduire_recettes'))
                                        ->helperText('Dupliquer également la nomenclature vers le nouvel exercice'
                                            . ' — obligatoire avec le budget ou les recettes, verrouillée sur'
                                            . ' « oui » dans ce cas'),

                                    Forms\Components\Toggle::make('ajuster_montants')
                                        ->label('Ajuster les montants budgétaires')
                                        ->default(false)
                                        ->inline(false)
                                        ->live()
                                        ->helperText('Appliquer un pourcentage d\'ajustement (inflation, etc.)'),

                                    Forms\Components\TextInput::make('pourcentage_ajustement')
                                        ->label('Pourcentage d\'ajustement (%)')
                                        ->numeric()
                                        ->default(0)
                                        ->suffix('%')
                                        ->visible(fn(callable $get) => $get('ajuster_montants'))
                                        ->helperText('Exemple : 5 pour +5%, -3 pour -3%')
                                        ->minValue(-100)
                                        ->maxValue(100),
                                ])
                                ->columns(2),

                            Forms\Components\Section::make('Aperçu')
                                ->description('Nombre de lignes dans la source · nombre déjà dans la cible')
                                ->schema([
                                    Forms\Components\Placeholder::make('apercu_programmes')
                                        ->label('Programmes')
                                        ->content(fn($record, callable $get) => static::apercuReconduction(
                                            \App\Models\Programme::class, $record, $get)),

                                    Forms\Components\Placeholder::make('apercu_actions')
                                        ->label('Actions')
                                        ->content(fn($record, callable $get) => static::apercuReconduction(
                                            \App\Models\Action::class, $record, $get)),

                                    Forms\Components\Placeholder::make('apercu_activites')
                                        ->label('Activités')
                                        ->content(fn($record, callable $get) => static::apercuReconduction(
                                            \App\Models\Activite::class, $record, $get)),

                                    Forms\Components\Placeholder::make('apercu_taches')
                                        ->label('Tâches')
                                        ->content(fn($record, callable $get) => static::apercuReconduction(
                                            \App\Models\Tache::class, $record, $get)),

                                    Forms\Components\Placeholder::make('apercu_budget')
                                        ->label('Budget')
                                        ->content(fn($record, callable $get) => static::apercuBudget($record, $get)),

                                    Forms\Components\Placeholder::make('apercu_recettes')
                                        ->label('Recettes')
                                        ->content(fn($record, callable $get) => static::apercuRecettes($record, $get)),
                                ])
                                ->columns(2),
                        ])
                        ->modalHeading('Reconduire cet exercice')
                        ->modalSubmitActionLabel('Reconduire maintenant')
                        ->modalWidth('3xl')
                        ->action(function ($record, array $data) {
                            try {
                                $exerciceCible = \App\Models\Exercice::find($data['exercice_cible_id']);

                                if (!$exerciceCible) {
                                    throw new \Exception('Exercice cible introuvable');
                                }

                                // Le marqueur est lu AVANT la passe : le service le repose sur cette même
                                // instance, la notification ne pourrait plus distinguer les deux cas (A3).
                                $dejaConduite = $exerciceCible->dejaConduit();
                                $motif = $exerciceCible->motifReconduction($record);

                                // Appeler le service de reconduction
                                $service = app(\App\Services\ReconductionExerciceService::class);

                                $resultat = $service->reconduire($record, $exerciceCible, [
                                    'reconduire_programmes' => true,
                                    'reconduire_nomenclature' => $data['reconduire_nomenclature'] ?? true,
                                    'reconduire_budget' => $data['reconduire_budget'] ?? true,
                                    'reconduire_recettes' => $data['reconduire_recettes'] ?? true,
                                    'ajuster_montants' => $data['ajuster_montants'] ?? false,
                                    'pourcentage_ajustement' => $data['pourcentage_ajustement'] ?? 0,
                                ]);

                                if ($resultat['success']) {
                                    $stats = $resultat['stats'];
                                    $deja = array_sum($resultat['deja_recopies'] ?? []);
                                    $sansCible = $resultat['lignes_budget_sans_cible'] ?? [];
                                    $sansCibleRecettes = $resultat['lignes_recette_sans_cible'] ?? [];

                                    Notification::make()
                                        ->title($dejaConduite ? 'Relance terminée' : 'Reconduction réussie !')
                                        ->success()
                                        ->body(sprintf(
                                            "Exercice %s → %s · %s\n\n" .
                                                "📊 Éléments recopiés :\n" .
                                                "• %d programme(s)\n" .
                                                "• %d action(s)\n" .
                                                "• %d activité(s)\n" .
                                                "• %d tâche(s)\n" .
                                                "%s" .
                                                "%s" .
                                                "%s" .
                                                "%s" .
                                                "%s" .
                                                "%s",
                                            $record->annee,
                                            $exerciceCible->annee,
                                            $motif,
                                            $stats['programmes'],
                                            $stats['actions'],
                                            $stats['activites'],
                                            $stats['taches'],
                                            $stats['nomenclatures'] > 0 ? "• {$stats['nomenclatures']} nomenclature(s)\n" : "",
                                            ($stats['budgets'] > 0 || $stats['lignes_budgetaires'] > 0)
                                                ? "• {$stats['budgets']} classeur(s) et {$stats['lignes_budgetaires']} ligne(s) de crédits\n"
                                                : '',
                                            ($stats['previsions_recettes'] > 0 || $stats['lignes_recettes'] > 0)
                                                ? "• {$stats['previsions_recettes']} prévision(s) de recettes,"
                                                    . " {$stats['lignes_recettes']} ligne(s), {$stats['mensuelles_recettes']} mois\n"
                                                : '',
                                            $deja > 0 ? "🔁 {$deja} ligne(s) étaient déjà en place, non recopiées.\n" : "",
                                            $sansCible !== []
                                                ? '⚠️ ' . count($sansCible) . ' ligne(s) source sans écriture dans la cible : '
                                                    . implode(', ', array_slice($sansCible, 0, 12))
                                                    . (count($sansCible) > 12 ? ' …' : '') . "\n"
                                                : '',
                                            $sansCibleRecettes !== []
                                                ? '⚠️ ' . count($sansCibleRecettes) . ' ligne(s) de recette sans écriture complète : '
                                                    . implode(', ', array_slice($sansCibleRecettes, 0, 12))
                                                    . (count($sansCibleRecettes) > 12 ? ' …' : '') . "\n"
                                                : ''
                                        ))
                                        ->duration(15000)
                                        ->send();
                                } else {
                                    throw new \Exception($resultat['error']);
                                }
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Erreur lors de la reconduction')
                                    ->danger()
                                    ->body($e->getMessage())
                                    ->persistent()
                                    ->send();
                            }
                        }),

                    // Action : Rouvrir (Admin uniquement)
                    Tables\Actions\Action::make('rouvrir')
                        ->label('Rouvrir')
                        ->icon('heroicon-o-lock-open')
                        ->color('info')
                        ->visible(
                            fn($record) =>
                            auth()->user()->hasRole('super_admin') &&
                                ($record->estCloture() || $record->estArchive())
                        )
                        ->requiresConfirmation()
                        ->modalHeading('Rouvrir cet exercice ?')
                        ->modalDescription("⚠️ Action réservée aux administrateurs. L'exercice redescend en préparation : il retrouve ses chiffres, pas la couronne de l'année en cours.")
                        ->action(function ($record) {
                            try {
                                $record->rouvrir(auth()->user());

                                Notification::make()
                                    ->title('Exercice rouvert')
                                    ->info()
                                    ->body("L'exercice {$record->annee} est revenu en préparation — il ne reprend la couronne qu'après arbitrage, adoption et lancement.")
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Erreur')
                                    ->danger()
                                    ->body($e->getMessage())
                                    ->send();
                            }
                        }),

                    // Action : Statistiques
                    Tables\Actions\Action::make('statistiques')
                        ->label('Statistiques')
                        ->icon('heroicon-o-chart-bar')
                        ->color('primary')
                        ->action(function ($record) {
                            $record->mettreAJourStatistiques();

                            $stats = $record->statistiques;

                            Notification::make()
                                ->title('Statistiques de l\'exercice ' . $record->annee)
                                ->info()
                                ->body(sprintf(
                                    "Programmes: %d | Budgets: %d | Bordereaux: %d",
                                    $stats['nb_programmes'] ?? 0,
                                    $stats['nb_budgets'] ?? 0,
                                    $stats['nb_bordereaux'] ?? 0
                                ))
                                ->send();
                        }),
                ])
                    ->label('Actions')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->button(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn() => auth()->user()->hasRole('super_admin')),
                ]),
            ])
            ->defaultSort('annee', 'desc')
            ->contentGrid(null) // Désactive la grille, pleine largeur
            ->striped()
            ->paginated([10, 25, 50, 100]);
    }

    /**
     * Une ligne de la section « Aperçu » du modal de reconduction, des deux côtés du classeur.
     *
     * Quatre appels semblables : l'aperçu ne comptait que la source, donc une relance vidée de son
     * travail se lisait comme un premier lancement (défaut E2c de ②.4).
     */
    private static function apercuReconduction(string $modele, Exercice $record, callable $get): string
    {
        $cibleId = $get('exercice_cible_id');

        return \App\Services\ReconductionExerciceService::apercuLignes(
            $modele,
            $record,
            $cibleId ? Exercice::find($cibleId) : null
        );
    }

    /**
     * La ligne « Budget » de l'aperçu : le classeur des deux côtés, pas une provenance.
     */
    private static function apercuBudget(Exercice $record, callable $get): string
    {
        $cibleId = $get('exercice_cible_id');

        return \App\Services\ReconductionExerciceService::apercuBudget(
            $record,
            $cibleId ? Exercice::find($cibleId) : null
        );
    }

    /**
     * La ligne « Recettes » de l'aperçu : le document des deux côtés, pas une provenance.
     */
    private static function apercuRecettes(Exercice $record, callable $get): string
    {
        $cibleId = $get('exercice_cible_id');

        return \App\Services\ReconductionExerciceService::apercuRecettes(
            $record,
            $cibleId ? Exercice::find($cibleId) : null
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExercices::route('/'),
            'create' => Pages\CreateExercice::route('/create'),
            'edit' => Pages\EditExercice::route('/{record}/edit'),
            //'view' => Pages\ViewExercice::route('/{record}'),
        ];
    }
}

<?php

namespace App\Filament\Budget\Resources;

use App\Filament\Budget\Resources\RecetteReelleResource\Pages;
use App\Models\RecetteReelle;
use App\Models\PrevisionRecette;
use App\Models\PrevisionRecetteMensuelle;
use App\Models\Exercice;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tables\Enums\ActionsPosition;
use Illuminate\Database\Eloquent\Builder;

class RecetteReelleResource extends Resource
{
    protected static ?string $model = RecetteReelle::class;
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationLabel = 'Recettes Réelles';
    protected static ?string $modelLabel      = 'Recette Réelle';
    protected static ?string $pluralModelLabel = 'Recettes Réelles';
    protected static ?string $navigationGroup = 'Recettes';
    protected static ?int    $navigationSort  = 2;

    private static array $moisLabels = [
        1 => 'Jan',
        2 => 'Fév',
        3 => 'Mar',
        4 => 'Avr',
        5 => 'Mai',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Aoû',
        9 => 'Sep',
        10 => 'Oct',
        11 => 'Nov',
        12 => 'Déc',
    ];

    private static array $moisOptions = [
        1 => 'Janvier',
        2 => 'Février',
        3 => 'Mars',
        4 => 'Avril',
        5 => 'Mai',
        6 => 'Juin',
        7 => 'Juillet',
        8 => 'Août',
        9 => 'Septembre',
        10 => 'Octobre',
        11 => 'Novembre',
        12 => 'Décembre',
    ];

    // ========================================
    // NAVIGATION BADGE
    // ========================================

    public static function getNavigationBadge(): ?string
    {
        try {
            $exercice = Exercice::getActif();
            if (!$exercice) return null;
            $count = RecetteReelle::where('exercice_id', $exercice->id)
                ->where('statut', 'comptabilisee')->count();
            return $count > 0 ? (string) $count : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    // ========================================
    // PERMISSIONS
    // ========================================

    public static function canViewAny(): bool
    {
        return auth()->check() && auth()->user()->can('view_any_recette_reelle');
    }

    public static function canView($record): bool
    {
        return auth()->check() && auth()->user()->can('view_recette_reelle');
    }

    public static function canCreate(): bool
    {
        return auth()->check() && auth()->user()->can('create_recette_reelle');
    }

    public static function canEdit($record): bool
    {
        if (!auth()->check()) return false;
        return auth()->user()->can('update_recette_reelle');
    }

    public static function canDelete($record): bool
    {
        if (!auth()->check()) return false;
        if (!auth()->user()->can('delete_recette_reelle')) return false;
        return $record->statut !== 'validee';
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        // ⚠️ Pas de tri ici : il passerait avant le regroupement par mois et fragmenterait les groupes.
        //    Le tri par date est assuré par defaultSort(), à l'intérieur de chaque mois.
        $query = parent::getEloquentQuery()
            ->with(['previsionRecetteMensuelle.lignePrevisionRecette']);

        $exerciceActif = Exercice::getActif();
        if ($exerciceActif) {
            $query->where('exercice_id', $exerciceActif->id);
        }

        return $query;
    }

    // ========================================
    // FORM
    // ========================================

    public static function form(Form $form): Form
    {
        // ✅ Création : saisie GROUPÉE (exercice et mois fixés une fois, une ligne par recette).
        //    Modification : formulaire individuel ci-dessous.
        if ($form->getOperation() === 'create') {
            return $form->schema(static::schemaSaisieGroupee());
        }

        return $form->schema([

            Forms\Components\Section::make('Identification')
                ->schema([
                    Forms\Components\Select::make('exercice_id')
                        ->label('Exercice')
                        ->options(fn() => Exercice::orderByDesc('annee')->pluck('annee', 'id'))
                        ->default(fn() => Exercice::getActif()?->id)
                        ->required()->live()
                        ->afterStateUpdated(fn($set) => $set('prevision_recette_mensuelle_id', null)),

                    Forms\Components\Select::make('mois')
                        ->label('Mois')
                        ->options(self::$moisOptions)
                        ->default(now()->month)
                        ->required()->live()
                        ->afterStateUpdated(fn($set) => $set('prevision_recette_mensuelle_id', null)),

                    Forms\Components\DatePicker::make('date_recette')
                        ->label('Date de la recette (constatation)')
                        ->default(now())->required(),
                ])
                ->columns(3),

            Forms\Components\Section::make('Ligne de nomenclature')
                ->schema([
                    Forms\Components\Select::make('prevision_recette_mensuelle_id')
                        ->label('Ligne de prévision (nomenclature + mois)')
                        ->options(function (Get $get) {
                            $exerciceId = $get('exercice_id');
                            $mois       = $get('mois');
                            if (!$exerciceId || !$mois) return [];

                            return PrevisionRecetteMensuelle::with('lignePrevisionRecette')
                                ->where('exercice_id', $exerciceId)
                                ->where('mois', $mois)->get()
                                ->mapWithKeys(fn($pm) => [
                                    $pm->id => "[{$pm->lignePrevisionRecette?->code_nomenclature}] {$pm->lignePrevisionRecette?->libelle_nomenclature}",
                                ]);
                        })
                        ->getSearchResultsUsing(function (string $search, Get $get) {
                            $exerciceId = $get('exercice_id');
                            $mois       = $get('mois');
                            if (!$exerciceId || !$mois) return [];

                            return PrevisionRecetteMensuelle::with('lignePrevisionRecette')
                                ->where('exercice_id', $exerciceId)
                                ->where('mois', $mois)
                                ->whereHas(
                                    'lignePrevisionRecette',
                                    fn($q) =>
                                    $q->where('libelle_nomenclature', 'ilike', "%{$search}%")
                                        ->orWhere('code_nomenclature', 'ilike', "%{$search}%")
                                )
                                ->get()
                                ->mapWithKeys(fn($pm) => [
                                    $pm->id => "[{$pm->lignePrevisionRecette?->code_nomenclature}] {$pm->lignePrevisionRecette?->libelle_nomenclature}",
                                ]);
                        })
                        ->searchable()->required()->live()
                        ->afterStateUpdated(function ($state, $set) {
                            if (!$state) return;
                            $pm = PrevisionRecetteMensuelle::with('lignePrevisionRecette')->find($state);
                            if ($pm) {
                                $set('code_nomenclature', $pm->lignePrevisionRecette?->code_nomenclature);
                                $set('libelle', $pm->lignePrevisionRecette?->libelle_nomenclature);
                                $set('_montant_restant', max(0, (float)$pm->montant_prevu - (float)$pm->montant_recouvre));
                                $set('_montant_prevu', (float) $pm->montant_prevu);
                            }
                        })
                        ->helperText("Sélectionnez l'exercice et le mois d'abord"),

                    Forms\Components\Grid::make(3)->schema([
                        Forms\Components\Placeholder::make('_montant_prevu')
                            ->label('Montant prévu du mois')
                            ->content(fn($get) => $get('_montant_prevu')
                                ? number_format((float) $get('_montant_prevu'), 0, ',', ' ') . ' FCFA'
                                : '—'),

                        Forms\Components\Placeholder::make('_montant_restant')
                            ->label('Restant à recouvrer')
                            ->content(fn($get) => $get('_montant_restant') !== null
                                ? number_format((float) $get('_montant_restant'), 0, ',', ' ') . ' FCFA'
                                : '—'),

                        Forms\Components\Hidden::make('code_nomenclature'),
                    ]),
                ]),

            Forms\Components\Section::make('Émission et recette encaissée')
                ->description('Le reste à recouvrer (RAR) = émission − encaissée est calculé automatiquement. Seul l\'encaissé compte dans le recouvré.')
                ->schema([
                    Forms\Components\TextInput::make('montant_constate')
                        ->label('Émission (recette constatée)')
                        ->helperText('Créance : facture, prise en charge, convention, subvention notifiée… Saisir 0 si aucune facture n\'a été réalisée sur la période.')
                        ->numeric()->required()->minValue(0)->prefix('FCFA')
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, Get $get, Forms\Set $set) {
                            // À la saisie : encaissé = attendu par défaut (cas le plus fréquent), modifiable
                            if ($get('montant') === null || $get('montant') === '') {
                                $set('montant', $state);
                            }
                        }),

                    Forms\Components\TextInput::make('montant')
                        ->label('Recette encaissée')
                        ->helperText('0 si rien n\'est encore perçu ; montant partiel si la créance n\'est payée qu\'en partie.')
                        ->numeric()->required()->minValue(0)->prefix('FCFA')
                        ->lte('montant_constate')
                        ->validationMessages(['lte' => "L'encaissé ne peut pas dépasser l'émission."])
                        ->live(onBlur: true),

                    Forms\Components\Placeholder::make('_rar')
                        ->label('Reste à recouvrer (RAR)')
                        ->content(function (Get $get) {
                            $rar = max(0, (float) $get('montant_constate') - (float) $get('montant'));
                            return new \Illuminate\Support\HtmlString('<strong style="color:' . ($rar > 0 ? '#b45309' : '#166534') . ';">'
                                . number_format($rar, 0, ',', ' ') . ' FCFA</strong>' . ($rar > 0 ? ' — à recouvrer' : ' — soldée'));
                        }),

                    // ✅ Débiteur / payeur : référentiel des tiers, facultatif, création possible sur place
                    Forms\Components\Select::make('tiers_recette_id')
                        ->label('Débiteur / Payeur')
                        ->options(fn() => \App\Models\TiersRecette::optionsGroupees())
                        ->searchable()
                        ->required()
                        // Le « + » écrit une ligne TiersRecette sans jamais passer par
                        // TiersRecetteResource::canCreate(). Ce référentiel n'a pas de capacité propre :
                        // c'est `create_recette_reelle`, celle de la ressource, qu'il faut exiger ici.
                        // `authorize()` masque le bouton ET refuse la requête Livewire forgée (isDisabled()
                        // testé au montage puis à la soumission). Type hint : action de COMPOSANT de
                        // formulaire, pas Filament\Actions\Action.
                        ->createOptionAction(fn (\Filament\Forms\Components\Actions\Action $action) => $action
                            ->authorize('create_recette_reelle'))
                        ->createOptionForm([
                            Forms\Components\TextInput::make('nom')->label('Nom')->required()->maxLength(255)
                                ->unique('tiers_recettes', 'nom', modifyRuleUsing: fn($rule) => $rule->whereNull('deleted_at')),
                            Forms\Components\Select::make('categorie')->label('Catégorie')
                                ->options(\App\Models\TiersRecette::CATEGORIES)->default('autre')->required(),
                            Forms\Components\TextInput::make('telephone')->label('Téléphone')->tel()->maxLength(50),
                        ])
                        ->createOptionUsing(fn(array $data) => \App\Models\TiersRecette::create($data + ['actif' => true])->id)
                        ->createOptionModalHeading('Nouveau débiteur / payeur'),

                    Forms\Components\Select::make('mode_paiement')
                        ->visible(fn(Get $get) => (float) $get('montant') > 0)
                        ->label('Mode de paiement')
                        ->options([
                            'virement' => 'Virement bancaire',
                            'cheque'   => 'Chèque',
                            'especes'  => 'Espèces',
                            'mobile'   => 'Mobile Money',
                            'autre'    => 'Autre',
                        ])
                        ->default('virement'),

                    Forms\Components\TextInput::make('reference_paiement')
                        ->label('Référence paiement')->maxLength(100)
                        ->visible(fn(Get $get) => (float) $get('montant') > 0),

                    Forms\Components\Textarea::make('libelle')
                        ->label('Libellé / Objet')->rows(2),

                    Forms\Components\Textarea::make('observations')
                        ->label('Observations')->rows(2),
                ])
                ->columns(2),
        ]);
    }

    // ========================================
    // TABLE
    // ========================================

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('numero')
                    ->label('N°')->searchable()->sortable()->badge()->color('gray'),

                Tables\Columns\TextColumn::make('date_recette')
                    ->label('Date')->date('d/m/Y')->sortable(),

                Tables\Columns\TextColumn::make('mois')
                    ->label('Mois')
                    ->formatStateUsing(fn($state) => self::$moisLabels[(int) $state] ?? '—')
                    ->badge()->color('info'),

                Tables\Columns\TextColumn::make('code_nomenclature')
                    ->label('Code')->searchable()->badge()->color('warning'),

                Tables\Columns\TextColumn::make('libelle_nomenclature')
                    ->label('Nomenclature')
                    ->getStateUsing(
                        fn($record) =>
                        $record->previsionRecetteMensuelle
                            ?->lignePrevisionRecette
                            ?->libelle_nomenclature ?? '—'
                    )
                    ->limit(35)
                    ->tooltip(
                        fn($record) =>
                        $record->previsionRecetteMensuelle
                            ?->lignePrevisionRecette
                            ?->libelle_nomenclature
                    ),

                Tables\Columns\TextColumn::make('montant_constate')
                    ->label('Émission')->money('XAF')->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money('XAF')->label('Émission')),

                Tables\Columns\TextColumn::make('montant')
                    ->label('Encaissée')->money('XAF')->sortable()->weight('bold')->color('success')
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money('XAF')->label('Encaissée')),

                Tables\Columns\TextColumn::make('reste_a_recouvrer')
                    ->label('RAR')
                    ->getStateUsing(fn($record) => $record->reste_a_recouvrer)
                    ->money('XAF')
                    ->color(fn($state) => (float) $state > 0 ? 'warning' : 'gray')
                    ->summarize(Tables\Columns\Summarizers\Summarizer::make()->label('RAR')
                        ->using(fn($query) => (float) $query->sum(\Illuminate\Support\Facades\DB::raw(RecetteReelle::sqlResteARecouvrer())))
                        ->money('XAF')),

                Tables\Columns\TextColumn::make('payeur')
                    ->label('Débiteur / Payeur')->searchable()->limit(25)->toggleable()
                    ->description(fn($record) => $record->tiers?->categorie_label),

                Tables\Columns\TextColumn::make('mode_paiement')
                    ->label('Mode')->badge()->color('gray')->toggleable(),

                Tables\Columns\TextColumn::make('statut')
                    ->label('Statut')->badge()
                    ->color(fn(string $state) => match ($state) {
                        'constatee'     => 'warning',
                        'encaissee'     => 'success',
                        'comptabilisee' => 'info',
                        'validee'       => 'primary',
                        default         => 'gray',
                    })
                    ->formatStateUsing(fn(string $state) => RecetteReelle::STATUTS[$state] ?? $state),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('mois')
                    ->label('Mois')->options(self::$moisOptions),

                Tables\Filters\SelectFilter::make('statut')
                    ->label('Statut')
                    ->options(RecetteReelle::STATUTS),

                // ✅ Créances constatées non perçues (futur RAR)
                Tables\Filters\SelectFilter::make('tiers_recette_id')
                    ->label('Débiteur / Payeur')
                    ->relationship('tiers', 'nom')
                    ->searchable()->preload(),

                Tables\Filters\SelectFilter::make('categorie_tiers')
                    ->label('Catégorie de débiteur')
                    ->options(\App\Models\TiersRecette::CATEGORIES)
                    ->query(fn($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('tiers', fn($q) => $q->where('categorie', $data['value']))
                        : $query),

                Tables\Filters\Filter::make('non_percues')
                    ->label('Avec reste à recouvrer (RAR)')
                    ->query(fn($query) => $query->whereRaw(RecetteReelle::sqlResteARecouvrer() . ' > 0')),
            ])

            // ════════════════════════════════════════════════════════
            // ✅ ACTIONS — un seul ActionGroup, aligné à gauche
            //    Pattern identique à BonCommandeResource
            // ════════════════════════════════════════════════════════
            ->actions([
                Tables\Actions\ActionGroup::make([

                    // ✅ Encaissement (total ou partiel) du reste à recouvrer
                    Tables\Actions\Action::make('encaisser')
                        ->label('Encaisser')
                        ->icon('heroicon-o-banknotes')
                        ->color('success')
                        ->visible(fn($record) => $record->reste_a_recouvrer > 0 && !in_array($record->statut, ['comptabilisee', 'validee'], true))
                        ->modalDescription(fn($record) => 'Émission : ' . number_format((float) $record->montant_constate, 0, ',', ' ')
                            . ' · déjà encaissée : ' . number_format((float) $record->montant, 0, ',', ' ')
                            . ' · reste à recouvrer : ' . number_format($record->reste_a_recouvrer, 0, ',', ' ') . ' FCFA'
                            . ($record->payeur ? " ({$record->payeur})" : ''))
                        ->form(fn($record) => [
                            Forms\Components\TextInput::make('montant')->label('Montant encaissé')
                                ->numeric()->required()->minValue(1)->maxValue($record->reste_a_recouvrer)
                                ->default($record->reste_a_recouvrer)->prefix('FCFA'),
                            Forms\Components\DatePicker::make('date_encaissement')->label("Date d'encaissement")->default(now())->maxDate(now())->required(),
                            Forms\Components\Select::make('mode_paiement')->label('Mode de paiement')
                                ->options(['virement' => 'Virement bancaire', 'cheque' => 'Chèque', 'especes' => 'Espèces', 'mobile' => 'Mobile Money', 'autre' => 'Autre'])
                                ->default('virement')->required(),
                            Forms\Components\TextInput::make('reference_paiement')->label('Référence paiement')->maxLength(100),
                        ])
                        ->action(function ($record, array $data) {
                            $record->encaisser($data);
                            \Filament\Notifications\Notification::make()->success()->title('Encaissement enregistré')
                                ->body("{$record->numero} : reste à recouvrer " . number_format($record->fresh()->reste_a_recouvrer, 0, ',', ' ') . ' FCFA.')->send();
                        }),

                    Tables\Actions\EditAction::make(),

                    Tables\Actions\DeleteAction::make()
                        ->visible(fn($record) => $record->statut !== 'validee'),

                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->button()
                    ->size('sm'),

            ], position: ActionsPosition::BeforeColumns)

            // ✅ Impression des recettes saisies, pour le contrôle de la saisie
            ->headerActions([
                Tables\Actions\Action::make('imprimerRecettes')
                    ->label('Imprimer les recettes (PDF)')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->modalHeading('État des recettes réelles saisies')
                    ->modalSubmitActionLabel('Générer le PDF')
                    ->form([
                        Forms\Components\Select::make('exercice_id')
                            ->label('Exercice')
                            ->options(fn() => Exercice::orderByDesc('annee')->pluck('annee', 'id'))
                            ->default(fn() => Exercice::getActif()?->id)
                            ->required()->live(),

                        Forms\Components\Radio::make('type_periode')
                            ->label('Période')
                            ->options(\App\Services\Budget\EtatRecettesSaisiesService::PERIODES)
                            ->default('mois')->inline()->required()->live()
                            // Un mois 11 n'est pas un trimestre : la tranche se retire dès que le
                            // type change, sinon l'état partirait sur une période inexistante.
                            ->afterStateUpdated(fn(Forms\Set $set) => $set('periode', null))
                            // Sous « Par mois », les mois se cochent directement : laisser le couple
                            // type/tranche agir en parallèle filtrerait l'état deux fois, dans un ordre
                            // que plus personne ne lit.
                            ->visible(fn(Get $get) => $get('regroupement') !== 'mois'),

                        Forms\Components\Select::make('periode')
                            ->label('Tranche')
                            ->options(fn(Get $get) => \App\Services\Budget\EtatRecettesSaisiesService::optionsPeriode((string) $get('type_periode')))
                            // v3 n'affiche la liste qu'en décoration : la valeur soumise part telle quelle,
                            // et `periode()` meurt sur un mois 13 (`$mois` vidé puis `$mois[0]`). La porte
                            // lit les options du champ — une seule source, le type change, la liste suit.
                            ->in(fn(Forms\Components\Select $component) => array_keys($component->getOptions()))
                            ->default(fn() => now()->month)
                            ->visible(fn(Get $get) => $get('type_periode') !== 'annee' && $get('regroupement') !== 'mois')
                            ->required(),

                        Forms\Components\Radio::make('regroupement')
                            ->label('Regroupement')
                            ->options(\App\Services\Budget\EtatRecettesSaisiesService::REGROUPEMENTS)
                            ->default('ligne')->inline()->required()
                            // La grille mensuelle remplace la période par un choix de mois : le radio
                            // doit être vivant pour que les deux champs réagissent au clic.
                            ->live(),

                        // « Choisir les mois à afficher, ou toute l'année de l'exercice » : rien de
                        // coché = les douze mois. Une case décochée n'est pas un mois à 0 F, c'est un
                        // mois que l'état ne rend pas — le total se lit sur la sélection.
                        Forms\Components\CheckboxList::make('mois')
                            ->label('Mois à afficher (tous si aucun coché)')
                            ->options(\App\Services\Budget\EtatRecettesSaisiesService::MOIS)
                            ->columns(4)
                            ->visible(fn(Get $get) => $get('regroupement') === 'mois')
                            ->helperText('Sans coche, l\'état rend les douze mois de l\'exercice.'),

                        // « Recettes propres », « Subventions »… : les groupes sont la nomenclature de
                        // la structure, pas une liste de la maison. Un choix hors liste traverserait
                        // v3 sans refus (les options ne sont pas validées) — la porte lit la liste.
                        Forms\Components\Radio::make('modele')
                            ->label('Modèle de recettes')
                            ->options(fn() => \App\Services\Budget\EtatRecettesSaisiesService::optionsGroupe())
                            ->default(\App\Services\Budget\EtatRecettesSaisiesService::TOUTES)
                            ->columns(2)->required()
                            // Les clés numériques de l'array PHP ressortent en `int` de getOptions() :
                            // sans ce cast, « 7 » soumis par le radio se refuserait lui-même.
                            ->in(fn(Forms\Components\Radio $component) => array_map('strval', array_keys($component->getOptions())))
                            ->helperText('Un seul groupe de nomenclature de recettes, ou l\'ensemble. Les libellés sont ceux paramétrés pour la structure.'),

                        Forms\Components\Select::make('tiers_recette_id')
                            ->label('Débiteur / payeur (facultatif)')
                            ->options(fn() => \App\Models\TiersRecette::orderBy('nom')->pluck('nom', 'id'))
                            ->searchable()
                            // La grille compare chaque imputation à SA prévision, et une prévision ne se
                            // découpe pas par débiteur : ce filtre faisait silencieusement quitter la
                            // grille pour la feuille de pointage. La combinaison se refuse, elle ne se
                            // cache pas — les deux autres regroupements gardent le filtre.
                            ->helperText('Réservé aux regroupements « Chronologique » et « Par débiteur » : sur une grille, la prévision d\'une imputation ne se découpe pas entre débiteurs.')
                            ->rule(function (callable $get): \Closure {
                                return function (string $attribute, $value, \Closure $fail) use ($get) {
                                    // Le cadre n'appelle une règle `Closure` que sur une valeur présente :
                                    // un débiteur choisi puis vidé traverse ce contrôle sans refus (A15c).
                                    if (in_array((string) $get('regroupement'), ['ligne', 'mois'], true)) {
                                        $fail('Le regroupement « ' . \App\Services\Budget\EtatRecettesSaisiesService::REGROUPEMENTS[(string) $get('regroupement')] . ' » n\'admet pas de filtre débiteur : choisissez « Chronologique » ou « Par débiteur », ou videz ce champ.');
                                    }
                                };
                            }),
                    ])
                    ->action(fn(array $data) => static::telechargerEtat(
                        (int) $data['exercice_id'],
                        (string) ($data['type_periode'] ?? 'mois'),
                        isset($data['periode']) ? (int) $data['periode'] : null,
                        $data['regroupement'] ?? 'ligne',
                        isset($data['tiers_recette_id']) ? (int) $data['tiers_recette_id'] : null,
                        null,
                        \App\Services\Budget\EtatRecettesSaisiesService::groupeChoisi(
                            isset($data['modele']) ? (string) $data['modele'] : null
                        ),
                        // Le CheckboxList rend des clés de tableau PHP : hors liste, la consolidation
                        // les filtre — telechargerEtat ne reçoit que des mois 1..12.
                        array_values((array) ($data['mois'] ?? [])),
                    )),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // ✅ Impression des recettes sélectionnées
                    Tables\Actions\BulkAction::make('imprimerSelection')
                        ->label('Imprimer la sélection (PDF)')
                        ->icon('heroicon-o-printer')
                        ->action(fn($records) => static::telechargerEtat(null, 'mois', null, 'ligne', null, $records->pluck('id')->all())),

                    Tables\Actions\DeleteBulkAction::make(),

                    Tables\Actions\BulkAction::make('comptabiliser')
                        ->label('Comptabiliser la sélection')
                        ->icon('heroicon-o-check-circle')
                        ->color('info')
                        ->requiresConfirmation()
                        ->action(function ($records) {
                            foreach ($records as $record) {
                                if ($record->statut === 'encaissee') {
                                    $record->update(['statut' => 'comptabilisee']);
                                }
                            }
                        }),
                ]),
            ])
            // ✅ Regroupement par mois de la prévision (avec sous-totaux encaissé / constaté par mois)
            ->groups([
                Tables\Grouping\Group::make('mois')
                    ->label('Mois')
                    ->getTitleFromRecordUsing(fn($record) => (self::$moisOptions[(int) $record->mois] ?? $record->mois) . ' ' . $record->annee)
                    ->orderQueryUsing(fn(Builder $query, string $direction) => $query->orderBy('annee', 'desc')->orderBy('mois', 'desc'))
                    ->collapsible(),

                Tables\Grouping\Group::make('tiers.nom')
                    ->label('Débiteur / Payeur')
                    ->collapsible(),

                Tables\Grouping\Group::make('code_nomenclature')
                    ->label('Ligne de nomenclature')
                    ->getTitleFromRecordUsing(fn($record) => $record->code_nomenclature . ' — '
                        . ($record->previsionRecetteMensuelle?->lignePrevisionRecette?->libelle_nomenclature ?? ''))
                    ->collapsible(),
            ])
            ->defaultGroup('mois')
            ->defaultSort('date_recette', 'desc');
    }

    /**
     * Au changement d'exercice ou de mois : efface la ligne de prévision de chaque recette saisie,
     * SANS remplacer le répétiteur (ses lignes gardent leur identifiant interne et leurs montants).
     * ⚠️ Remplacer le répétiteur ($set('recettes', [[]])) créait une ligne sans identifiant :
     *    la valeur choisie n'était plus lue à l'enregistrement (« champ obligatoire »).
     */
    protected static function effacerLignesPrevision(Get $get, Forms\Set $set): void
    {
        foreach (array_keys($get('recettes') ?? []) as $cle) {
            $set("recettes.{$cle}.prevision_recette_mensuelle_id", null);
        }
    }

    /** Prévision mensuelle (mise en cache pour la requête : plusieurs libellés la lisent). */
    protected static array $cacheMensuelles = [];

    public static function mensuelle($id): ?PrevisionRecetteMensuelle
    {
        if (!$id) {
            return null;
        }

        return static::$cacheMensuelles[$id] ??= PrevisionRecetteMensuelle::find($id);
    }

    /** Options des lignes de prévision pour un exercice et un mois. */
    public static function optionsLignes(?int $exerciceId, ?int $mois, ?string $recherche = null): array
    {
        if (!$exerciceId || !$mois) {
            return [];
        }

        return PrevisionRecetteMensuelle::with('lignePrevisionRecette')
            ->where('exercice_id', $exerciceId)
            ->where('mois', $mois)
            ->when($recherche, fn($q) => $q->whereHas('lignePrevisionRecette', fn($l) => $l
                ->where('libelle_nomenclature', 'ilike', "%{$recherche}%")
                ->orWhere('code_nomenclature', 'ilike', "%{$recherche}%")))
            ->get()
            ->sortBy(fn($pm) => $pm->lignePrevisionRecette?->code_nomenclature)
            ->mapWithKeys(fn($pm) => [$pm->id => "[{$pm->lignePrevisionRecette?->code_nomenclature}] {$pm->lignePrevisionRecette?->libelle_nomenclature}"])
            ->all();
    }

    /**
     * ✅ Saisie groupée : exercice, mois et date une seule fois ; une ligne par recette.
     * Les lignes sont créées une à une par CreateRecetteReelle::handleRecordCreation().
     */
    public static function schemaSaisieGroupee(): array
    {
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');

        return [
            Forms\Components\Section::make('Période')
                ->description('Fixée une fois pour toutes les recettes saisies ci-dessous.')
                ->schema([
                    Forms\Components\Select::make('exercice_id')
                        ->label('Exercice')
                        ->options(fn() => Exercice::orderByDesc('annee')->pluck('annee', 'id'))
                        ->default(fn() => Exercice::getActif()?->id)
                        ->required()->live()
                        ->afterStateUpdated(fn(Get $get, Forms\Set $set) => static::effacerLignesPrevision($get, $set)),

                    Forms\Components\Select::make('mois')
                        ->label('Mois')
                        ->options(self::$moisOptions)
                        ->default(now()->month)
                        ->required()->live()
                        ->afterStateUpdated(fn(Get $get, Forms\Set $set) => static::effacerLignesPrevision($get, $set)),

                    Forms\Components\DatePicker::make('date_recette')
                        ->label('Date des recettes')
                        ->default(now())->required(),
                ])
                ->columns(3),

            Forms\Components\Section::make('Recettes')
                ->description('« Émission » = montant facturé du mois ; saisir 0 lorsqu\'aucune facture n\'a été réalisée.')
                ->schema([
                    Forms\Components\Repeater::make('recettes')
                        ->label('')
                        ->schema([
                            // Ligne de prévision, avec sous elle le prévu du mois et le restant théorique
                            Forms\Components\Group::make([
                                Forms\Components\Select::make('prevision_recette_mensuelle_id')
                                    ->label('Ligne de prévision')
                                    ->options(fn(Get $get) => static::optionsLignes($get('../../exercice_id'), $get('../../mois')))
                                    ->getSearchResultsUsing(fn(string $search, Get $get) => static::optionsLignes($get('../../exercice_id'), $get('../../mois'), $search))
                                    ->searchable()->required()->live(),

                                Forms\Components\Grid::make(2)->schema([
                                    Forms\Components\Placeholder::make('_montant_prevu')
                                        ->label('Montant prévu du mois')
                                        ->content(fn(Get $get) => ($pm = static::mensuelle($get('prevision_recette_mensuelle_id')))
                                            ? $f($pm->montant_prevu) . ' FCFA' : '—'),

                                    Forms\Components\Placeholder::make('_restant_theorique')
                                        ->label('Restant à recouvrer théorique')
                                        ->content(fn(Get $get) => ($pm = static::mensuelle($get('prevision_recette_mensuelle_id')))
                                            ? $f(max(0, (float) $pm->montant_prevu - (float) $pm->montant_recouvre)) . ' FCFA' : '—'),
                                ])->visible(fn(Get $get) => filled($get('prevision_recette_mensuelle_id'))),
                            ])->columnSpan(3),

                            Forms\Components\TextInput::make('montant_constate')
                                ->label('Émission')
                                ->numeric()->required()->minValue(0)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function ($state, Get $get, Forms\Set $set) {
                                    if ($get('montant') === null || $get('montant') === '') {
                                        $set('montant', $state);   // encaissé = attendu par défaut
                                    }
                                }),

                            Forms\Components\TextInput::make('montant')
                                ->label('Encaissée')
                                ->numeric()->required()->minValue(0)
                                ->lte('montant_constate')
                                ->validationMessages(['lte' => "L'encaissé ne peut pas dépasser l'émission."])
                                ->live(onBlur: true),

                            Forms\Components\Placeholder::make('_rar')
                                ->label('RAR')
                                ->content(function (Get $get) use ($f) {
                                    $rar = max(0, (float) $get('montant_constate') - (float) $get('montant'));
                                    return new \Illuminate\Support\HtmlString('<span style="color:' . ($rar > 0 ? '#b45309' : '#166534') . ';font-weight:600;">' . $f($rar) . '</span>');
                                }),

                            Forms\Components\Select::make('tiers_recette_id')
                                ->label('Débiteur / Payeur')
                                ->options(fn() => \App\Models\TiersRecette::optionsGroupees())
                                ->searchable()->required()
                                // Même porte que le « + » débiteur/payeur du formulaire principal : ici
                                // le Select est dans un item de repeater, mais `createOptionUsing` écrit
                                // la même table sans jamais consulter TiersRecetteResource::canCreate().
                                ->createOptionAction(fn (\Filament\Forms\Components\Actions\Action $action) => $action
                                    ->authorize('create_recette_reelle'))
                                ->createOptionForm([
                                    Forms\Components\TextInput::make('nom')->label('Nom')->required()->maxLength(255)
                                        ->unique('tiers_recettes', 'nom', modifyRuleUsing: fn($rule) => $rule->whereNull('deleted_at')),
                                    Forms\Components\Select::make('categorie')->label('Catégorie')
                                        ->options(\App\Models\TiersRecette::CATEGORIES)->default('autre')->required(),
                                ])
                                ->createOptionUsing(fn(array $data) => \App\Models\TiersRecette::create($data + ['actif' => true])->id)
                                ->createOptionModalHeading('Nouveau débiteur / payeur')
                                ->columnSpan(2),

                            Forms\Components\Select::make('mode_paiement')
                                ->label('Mode')
                                ->options(['virement' => 'Virement', 'cheque' => 'Chèque', 'especes' => 'Espèces', 'mobile' => 'Mobile Money', 'autre' => 'Autre'])
                                ->default('especes'),

                            Forms\Components\TextInput::make('reference_paiement')
                                ->label('Référence')
                                ->maxLength(100)
                                ->columnSpan(2),

                            Forms\Components\TextInput::make('observations')
                                ->label('Observation')
                                ->maxLength(255)
                                ->columnSpan(2),
                        ])
                        ->columns(6)
                        ->defaultItems(1)
                        ->minItems(1)
                        ->addActionLabel('Ajouter une recette')
                        ->cloneable()
                        ->reorderable(false)
                        ->itemLabel(fn(array $state) => filled($state['montant_constate'] ?? null)
                            ? $f($state['montant_constate']) . ' émission · ' . $f($state['montant'] ?? 0) . ' encaissé'
                            : 'Nouvelle recette')
                        ->live(),

                    Forms\Components\Placeholder::make('_totaux')
                        ->label('Totaux de la saisie')
                        ->content(function (Get $get) use ($f) {
                            $lignes = collect($get('recettes') ?? []);
                            $attendu = $lignes->sum(fn($l) => (float) ($l['montant_constate'] ?? 0));
                            $encaisse = $lignes->sum(fn($l) => (float) ($l['montant'] ?? 0));
                            return new \Illuminate\Support\HtmlString(
                                '<strong>' . $lignes->count() . '</strong> recette(s) · émission <strong>' . $f($attendu) . '</strong>'
                                    . ' · encaissé <strong style="color:#166534;">' . $f($encaisse) . '</strong>'
                                    . ' · RAR <strong style="color:#b45309;">' . $f(max(0, $attendu - $encaisse)) . '</strong> FCFA'
                            );
                        }),
                ]),
        ];
    }

    /** ✅ PDF de l'état des recettes saisies (contrôle de la saisie). */
    public static function telechargerEtat(?int $exerciceId, string $typePeriode, ?int $valeurPeriode,
                                           string $regroupement, ?int $tiersId, ?array $ids = null,
                                           ?int $groupeId = null, ?array $moisChoisis = null)
    {
        $service = \App\Services\Budget\EtatRecettesSaisiesService::class;
        $annee = (int) (Exercice::find($exerciceId)?->annee ?? now()->year);

        // Une sélection de pièces se pointe recette par recette : elle n'a pas de période à nommer.
        $periode = $ids
            ? ['mois' => null, 'libelle' => null]
            : $service::periode($typePeriode, $valeurPeriode, $annee);

        // Sous « Par mois », ce sont les mois cochés qui font la période : la liste remplace le
        // couple type/tranche (les deux champs sont retirés du modal), et rien de coché laisse
        // l'année entière — un mois non coché n'est pas un mois à 0 F.
        if (! $ids && $regroupement === 'mois') {
            $mois = array_values(array_unique(array_filter(
                array_map('intval', (array) $moisChoisis),
                fn (int $m): bool => isset($service::MOIS[$m])
            )));
            sort($mois);

            $periode = ['mois' => $mois ?: null, 'libelle' => match (true) {
                $mois === [] => 'Année ' . $annee,
                count($mois) === 1 => $service::MOIS[$mois[0]] . ' ' . $annee,
                default => implode(', ', array_map(fn (int $m): string => $service::MOIS[$m], $mois)) . ' ' . $annee,
            }];
        }

        $etat = app($service)->construire($exerciceId, $periode['mois'], $regroupement, $tiersId, $ids,
            $periode['libelle'], $groupeId);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.etat-recettes-saisies', $etat + [
            'structure' => \App\Models\ParametresStructure::where('actif', true)->first() ?? \App\Models\ParametresStructure::first(),
        ])->setPaper('a4', 'landscape');

        // Le modèle choisi se lit dans le nom du fichier : deux états imprimés le même jour ne
        // doivent pas se recouvrir sans qu'on sache lequel ne porte que sur les subventions.
        $suffixe = $ids
            ? 'selection'
            : ($regroupement === 'mois'
                ? 'mois_' . ($periode['mois'] ? implode('-', $periode['mois']) : 'annee')
                : $typePeriode . ($valeurPeriode ? str_pad((string) $valeurPeriode, 2, '0', STR_PAD_LEFT) : ''));
        $suffixe .= $etat['modele'] ? '_' . \Illuminate\Support\Str::slug($etat['modele']) : '';

        return response()->streamDownload(fn() => print($pdf->output()), "recettes_saisies_{$suffixe}_" . now()->format('Ymd_His') . '.pdf');
    }

    public static function getPages(): array
    {
        $pages = [
            'index'  => Pages\ListRecetteReelles::route('/'),
            'create' => Pages\CreateRecetteReelle::route('/create'),
            'edit'   => Pages\EditRecetteReelle::route('/{record}/edit'),
        ];

        if (class_exists(Pages\SuiviRecettes::class)) {
            $pages['suivi'] = Pages\SuiviRecettes::route('/suivi');
        }

        if (class_exists(Pages\SaisieRecettesAc::class)) {
            $pages['saisie-ac'] = Pages\SaisieRecettesAc::route('/saisie-ac');
        }

        return $pages;
    }
}

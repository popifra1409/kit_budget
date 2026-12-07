<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Exercice extends Model
{
    use HasFactory, SoftDeletes, LogsActivity;

    protected $table = 'exercices';

    /**
     * Les sept statuts du cycle, dans l'ordre d'avancement.
     *
     * Le brouillon reste la fiche créée mais non ouverte. `preparation` est la phase où l'on saisit
     * les projections de l'exercice suivant pendant que le précédent court encore ; `arbitrage` scelle
     * les chiffres présentés au directeur général (les réajustements le ramènent en `preparation`) ;
     * `adopte` est l'exercice entériné au conseil, qui n'attend plus que son lancement.
     */
    public const STATUTS = [
        'brouillon'   => '📝 Brouillon',
        'preparation' => '🛠️ En préparation',
        'arbitrage'   => '⚖️ En arbitrage',
        'adopte'      => '🎯 Adopté',
        'actif'       => '✅ Actif',
        'cloture'     => '🔒 Clôturé',
        'archive'     => '📦 Archivé',
    ];

    public const COULEURS = [
        'brouillon'   => 'gray',
        'preparation' => 'info',
        'arbitrage'   => 'warning',
        'adopte'      => 'success',
        'actif'       => 'success',
        'cloture'     => 'warning',
        'archive'     => 'danger',
    ];

    /** Statuts dans lesquels on peut encore écrire des documents. */
    public const SAISISSIBLES = ['brouillon', 'preparation', 'actif'];

    /** Statuts aux chiffres verrouillés, l'exercice n'étant pas encore lancé (ni clos). */
    public const SCELLES = ['arbitrage', 'adopte'];

    /** Statuts de l'exercice clos. */
    public const CLOTURES = ['cloture', 'archive'];

    /** Statuts acceptant la recopie d'un exercice précédent (jamais un exercice lancé). */
    public const CIBLES_RECONDUCTION = ['brouillon', 'preparation'];

    /**
     * Les sorties autorisées de chaque statut : une ligne par action, lue par le formulaire,
     * la liste et l'atelier pour ne jamais retester un statut à la main ailleurs.
     */
    public const TRANSITIONS = [
        'brouillon' => [
            ['vers' => 'preparation', 'methode' => 'passerEnPreparation', 'libelle' => 'Ouvrir la préparation', 'permission' => 'elaborer_exercice'],
        ],
        'preparation' => [
            ['vers' => 'arbitrage', 'methode' => 'soumettreArbitrage', 'libelle' => 'Soumettre à l\'arbitrage', 'permission' => 'soumettre_arbitrage'],
            // #167 — ouvrir l'année sans attendre le conseil ni prendre la couronne.
            ['vers' => 'actif', 'methode' => 'ouvrirAnnee', 'libelle' => 'Ouvrir l\'année (sans la couronne)', 'permission' => 'ouvrir_exercice'],
        ],
        'arbitrage' => [
            ['vers' => 'adopte', 'methode' => 'adopter', 'libelle' => 'Enregistrer l\'adoption au conseil', 'permission' => 'adopter_exercice'],
            ['vers' => 'preparation', 'methode' => 'revenirEnPreparation', 'libelle' => 'Revenir préparer (réajustements)', 'permission' => 'elaborer_exercice'],
        ],
        'adopte' => [
            ['vers' => 'actif', 'methode' => 'activer', 'libelle' => 'Lancer l\'exercice', 'permission' => 'ouvrir_exercice'],
        ],
        'actif' => [
            ['vers' => 'cloture', 'methode' => 'cloturer', 'libelle' => 'Clôturer', 'permission' => 'cloturer_exercice'],
            // #167 — refermer n'est pas clôturer : aucun bilan écrit, la saisie redevient préparation.
            ['vers' => 'preparation', 'methode' => 'desactiverAnnee', 'libelle' => 'Refermer l\'année (sans la clôturer)', 'permission' => 'ouvrir_exercice'],
        ],
        'cloture' => [
            ['vers' => 'archive', 'methode' => 'archiver', 'libelle' => 'Archiver', 'permission' => 'archiver_exercice'],
        ],
        'archive' => [],
    ];

    /**
     * #167 — la couronne (colonne `actif`, l'année de référence) n'est pas un pas de statut : elle se
     * déplace sans faire avancer ni reculer l'exercice, donc hors TRANSITIONS. Deux notions distinctes
     * dès lors : statut `actif` = année ouverte, plusieurs possible ; colonne `actif` = référence, unique.
     */
    public const ACTION_COURONNE = [
        'methode'    => 'definirReferentiel',
        'libelle'    => 'Définir comme année de référence',
        'permission' => 'ouvrir_exercice',
    ];

    protected $fillable = [
        'annee',
        'libelle',
        'description',
        'statut',
        'date_debut',
        'date_fin',
        'date_cloture',
        'date_adoption',
        'adopte_par',
        'date_archive',
        'cloture_par',
        'archive_par',
        'actif',
        'reconduction_effectuee',
        'exercice_source_id',
        'statistiques',
        'observations',
    ];

    protected $casts = [
        'annee' => 'integer',
        'date_debut' => 'date',
        'date_fin' => 'date',
        'date_cloture' => 'date',
        'date_adoption' => 'date',
        'date_archive' => 'date',
        'actif' => 'boolean',
        'reconduction_effectuee' => 'boolean',
        'statistiques' => 'array',
    ];

    /**
     * Boot - Gestion automatique de l'exercice actif unique
     */
    protected static function boot()
    {
        parent::boot();

        // Avant sauvegarde : s'assurer qu'un seul exercice est actif
        static::saving(function ($exercice) {
            if ($exercice->actif) {
                // Désactiver tous les autres exercices
                static::where('id', '!=', $exercice->id)->update(['actif' => false]);
            }
        });

        // Le mémoire de getActif() ne doit jamais survivre à un changement d'état
        static::saved(fn() => static::flushExerciceActif());
        static::deleted(fn() => static::flushExerciceActif());
        static::restored(fn() => static::flushExerciceActif());
    }

    /**
     * Mémoire de la requête : getActif() est appelé des dizaines de fois par
     * rendu (badge de navigation, filtres par défaut, garde des formulaires).
     */
    private static ?self $exerciceActifMemo = null;
    private static bool $exerciceActifMemoCharge = false;
    private static ?int $travailMemoCle = null;
    private static ?self $travailMemo = null;

    public static function flushExerciceActif(): void
    {
        self::$exerciceActifMemo = null;
        self::$exerciceActifMemoCharge = false;
        self::$travailMemoCle = null;
        self::$travailMemo = null;
    }

    // ========================================
    // RELATIONS
    // ========================================

    /**
     * Relation : Utilisateur qui a clôturé
     */
    public function cloturePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cloture_par');
    }

    /**
     * Relation : Utilisateur qui a archivé
     */
    public function archivePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archive_par');
    }

    /**
     * Relation : Utilisateur qui a enregistré l'adoption au conseil
     */
    public function adoptePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adopte_par');
    }

    /**
     * Relation : Exercice source (pour reconduction)
     */
    public function exerciceSource(): BelongsTo
    {
        return $this->belongsTo(Exercice::class, 'exercice_source_id');
    }

    /**
     * Relation : Exercices dérivés (reconduits depuis cet exercice)
     */
    public function exercicesDerives(): HasMany
    {
        return $this->hasMany(Exercice::class, 'exercice_source_id');
    }

    /**
     * Relation : Programmes liés à cet exercice
     */
    public function programmes(): HasMany
    {
        return $this->hasMany(Programme::class, 'exercice_id');
    }

    /**
     * Relation : Budgets liés à cet exercice
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class, 'exercice_id');
    }

    /**
     * Relation : Prévisions de recettes liées à cet exercice
     */
    public function previsionRecettes(): HasMany
    {
        return $this->hasMany(PrevisionRecette::class, 'exercice_id');
    }

    /**
     * Relation : Bordereaux d'engagement
     */
    public function bordereaux(): HasMany
    {
        return $this->hasMany(BordereauEngagement::class, 'exercice');
    }

    // ========================================
    // SCOPES
    // ========================================

    /**
     * Scope : Exercice actif
     */
    public function scopeActif($query)
    {
        return $query->where('actif', true);
    }

    /**
     * Scope : Par statut
     */
    public function scopeStatut($query, string $statut)
    {
        return $query->where('statut', $statut);
    }

    /**
     * Scope : Exercices ouverts (où l'on peut encore saisir)
     */
    public function scopeOuverts($query)
    {
        return $query->whereIn('statut', self::SAISISSIBLES);
    }

    /**
     * Scope : Exercices clos (clôturé ou archivé)
     */
    public function scopeFermes($query)
    {
        return $query->whereIn('statut', self::CLOTURES);
    }

    /**
     * Scope : Exercices en préparation, chiffres verrouillés mais non lancés
     */
    public function scopeScelles($query)
    {
        return $query->whereIn('statut', self::SCELLES);
    }

    /**
     * Scope : Exercices pouvant recevoir la recopie d'un exercice précédent
     */
    public function scopeCiblesReconduction($query)
    {
        return $query->whereIn('statut', self::CIBLES_RECONDUCTION)->where('actif', false);
    }

    // ========================================
    // MÉTHODES DE STATUT
    // ========================================

    /**
     * Vérifier si l'exercice est en brouillon
     */
    public function estBrouillon(): bool
    {
        return $this->statut === 'brouillon';
    }

    /**
     * Vérifier si les projections de l'exercice sont en cours de préparation
     */
    public function estEnPreparation(): bool
    {
        return $this->statut === 'preparation';
    }

    /**
     * Vérifier si l'exercice est en arbitrage (chiffres présentés au DG)
     */
    public function estEnArbitrage(): bool
    {
        return $this->statut === 'arbitrage';
    }

    /**
     * Vérifier si l'exercice a été adopté au conseil
     */
    public function estAdopte(): bool
    {
        return $this->statut === 'adopte';
    }

    /**
     * Vérifier si l'exercice est actif
     */
    public function estActif(): bool
    {
        return $this->statut === 'actif' && $this->actif;
    }

    /**
     * #167 — l'année est OUVERTE : le statut `actif` seul, que la couronne soit posée ou non.
     * C'est la notion de travail (« on saisit ici ») ; plusieurs années peuvent l'être en même temps,
     * ce que `estActif()` refuse de dire en exigeant la couronne.
     */
    public function estOuvert(): bool
    {
        return $this->statut === 'actif';
    }

    /**
     * #167 — l'année tient la COURONNE : la référence unique lue par `getActif()`, celle que prennent
     * les tableaux de bord et le filtre par défaut des listes. Elle ne se déplace que par
     * `definirReferentiel()` ou `activer()`.
     */
    public function estReferentiel(): bool
    {
        return (bool) $this->actif;
    }

    /**
     * Vérifier si l'exercice est clôturé
     */
    public function estCloture(): bool
    {
        return $this->statut === 'cloture';
    }

    /**
     * Vérifier si l'exercice est archivé
     */
    public function estArchive(): bool
    {
        return $this->statut === 'archive';
    }

    /**
     * Vérifier si les chiffres de l'exercice sont verrouillés sans qu'il soit clos :
     * c'est la phase de préparation, entre l'arbitrage et le lancement.
     */
    public function estScelle(): bool
    {
        return in_array($this->statut, self::SCELLES, true);
    }

    /**
     * Vérifier si l'on peut encore créer/modifier des documents dans cet exercice.
     */
    public function estModifiable(): bool
    {
        return in_array($this->statut, self::SAISISSIBLES, true);
    }

    /**
     * Vérifier si l'exercice est en lecture seule : clos OU chiffres scellés.
     * Les deux produisent un refus visible à l'écran, `motifVerrou()` dit lequel.
     */
    public function estLectureSeule(): bool
    {
        return ! $this->estModifiable();
    }

    /**
     * Expliquer le verrou, pour les notifications et les aides de formulaire.
     */
    public function motifVerrou(): string
    {
        return match ($this->statut) {
            'arbitrage' => "⚖️ Exercice en arbitrage : les chiffres sont verrouillés tant qu'ils n'ont pas été réajustés.",
            'adopte' => "🎯 Exercice adopté au conseil : plus aucune saisie avant son lancement.",
            'cloture' => '🔒 Exercice clôturé : modification réservée à un administrateur.',
            'archive' => '📦 Exercice archivé : consultation seule.',
            default => '',
        };
    }

    /**
     * #159 — le motif qui refuse une CRÉATION, ou null quand l'exercice s'y prête.
     *
     * La règle porte sur l'exercice où la ligne atterrit : celui que le formulaire nomme, sinon le
     * choix de travail. `motifVerrou()` explique une MODIFICATION (« réservée à un administrateur ») :
     * à la création il n'y a justement aucun administrateur qui puisse forcer la porte, donc le motif
     * est écrit pour dire quoi faire.
     */
    public static function motifSaisieRefusee(?self $exercice = null): ?string
    {
        $exercice ??= static::exerciceDeTravail();

        if (! $exercice) {
            return "Création refusée : aucun exercice de travail. Lancez un exercice, ou choisissez-en un "
                . "dans le bandeau « Exercice de travail ».";
        }

        if ($exercice->estModifiable()) {
            return null;
        }

        $quoi = match ($exercice->statut) {
            'arbitrage' => "ses chiffres sont verrouillés pendant l'arbitrage",
            'adopte' => "il est adopté au conseil, donc plus aucune saisie avant son lancement",
            'cloture' => 'il est clôturé',
            'archive' => 'il est archivé',
            default => "son statut « {$exercice->getBadgeStatut()} » n'autorise pas la saisie",
        };

        return "Création refusée : l'exercice de travail {$exercice->annee} ({$exercice->getBadgeStatut()}) — {$quoi}. "
            . "Choisissez un exercice saisissable dans le bandeau, ou « Revenir à l'exercice lancé ».";
    }

    /**
     * Les actions de cycle de vie ouvertes à ce statut.
     *
     * @return array<int, array{vers: string, methode: string, libelle: string, permission: string}>
     */
    public function transitionsDisponibles(): array
    {
        return self::TRANSITIONS[$this->statut] ?? [];
    }

    /**
     * Un exercice peut-il recevoir la recopie d'un exercice précédent ?
     * Ni lancé ni verrouillé, et jamais alimenté.
     */
    public function estCibleReconduction(): bool
    {
        return in_array($this->statut, self::CIBLES_RECONDUCTION, true) && ! $this->actif;
    }

    /**
     * La recopie a-t-elle déjà été lancée vers cet exercice ?
     *
     * Le marqueur ne FERMERAIT pas la porte : depuis ②.4c-1 une seconde passe est une relance
     * incrémenteuse, pas une erreur. Il doit au moins être LU — c'est A3, mesuré en ②.4 : écrit par le
     * service, jamais relu par une seule ligne de code, l'opérateur ne pouvait donc distinguer une
     * première recopie d'une relance ni à l'écran ni en console.
     */
    public function dejaConduit(): bool
    {
        return (bool) $this->reconduction_effectuee;
    }

    /**
     * Comment nommer la passe qui s'annonce sur cette cible.
     *
     * La source est nommée en dur : `exercice_source_id` est une colonne unique alors qu'un même
     * exercice cible peut avoir été alimenté par plusieurs classeurs (défaut M3 de ②.4c-1). Quand une
     * seconde source est choisie, le modal doit le dire plutôt que laisser croire que la relance porte
     * sur la même.
     */
    public function motifReconduction(?self $source = null): string
    {
        if (! $this->dejaConduit()) {
            return 'première recopie';
        }

        $alimentePar = $this->exerciceSource?->annee;

        if (! $alimentePar) {
            return 'relance (déjà alimenté, source non nommée)';
        }

        if ($source && (int) $source->id !== (int) $this->exercice_source_id) {
            return "relance (déjà alimenté par {$alimentePar}, pas par {$source->annee} : "
                . 'un seul lien de source est porté)';
        }

        return "relance (déjà alimenté par {$alimentePar})";
    }

    // ========================================
    // MÉTHODES D'ACTION
    // ========================================

    /**
     * Ouvrir la phase de préparation : c'est là que l'on saisit les projections de l'exercice
     * suivant pendant que l'exercice en cours court encore.
     */
    public function passerEnPreparation(User $user): void
    {
        if ($this->statut !== 'brouillon') {
            throw new \Exception("Seul un exercice en brouillon peut ouvrir sa préparation");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'preparation';
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties(['ancien_statut' => 'brouillon', 'nouveau_statut' => 'preparation'])
                ->log("Exercice {$this->annee} ouvert en préparation");
        });
    }

    /**
     * Presenter les chiffres au directeur général : la saisie est verrouillée pendant l'arbitrage.
     */
    public function soumettreArbitrage(User $user): void
    {
        if ($this->statut !== 'preparation') {
            throw new \Exception("Seul un exercice en préparation peut être soumis à l'arbitrage");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'arbitrage';
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties(['ancien_statut' => 'preparation', 'nouveau_statut' => 'arbitrage'])
                ->log("Exercice {$this->annee} soumis à l'arbitrage");
        });
    }

    /**
     * Redescendre en préparation après l'arbitrage, pour les réajustements.
     */
    public function revenirEnPreparation(User $user): void
    {
        if ($this->statut !== 'arbitrage') {
            throw new \Exception("Seul un exercice en arbitrage peut redescendre en préparation");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'preparation';
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties(['ancien_statut' => 'arbitrage', 'nouveau_statut' => 'preparation'])
                ->log("Exercice {$this->annee} revenu en préparation");
        });
    }

    /**
     * Enregistrer l'adoption au conseil. Le scellement des chiffres adoptés (nullité de tout
     * changement après coup) se traite à l'étape ③ du chantier #99.
     */
    public function adopter(User $user): void
    {
        if ($this->statut !== 'arbitrage') {
            throw new \Exception("Seul un exercice en arbitrage peut être adopté au conseil");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'adopte';
            $this->date_adoption = now();
            $this->adopte_par = $user->id;
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'ancien_statut' => 'arbitrage',
                    'nouveau_statut' => 'adopte',
                    'date_adoption' => $this->date_adoption->toDateTimeString(),
                ])
                ->log("Exercice {$this->annee} adopté au conseil");
        });
    }

    public function activer(User $user): void
    {
        if ($this->statut !== 'adopte') {
            throw new \Exception("Seul un exercice adopté au conseil peut être lancé");
        }

        \DB::transaction(function () use ($user) {
            // Désactiver tous les autres exercices
            static::where('id', '!=', $this->id)->update(['actif' => false]);

            $this->statut = 'actif';
            $this->actif = true;
            $this->save();

            // Log l'action
            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties(['ancien_statut' => 'adopte', 'nouveau_statut' => 'actif'])
                ->log("Exercice {$this->annee} activé");
        });
    }

    /**
     * #167 — ouvrir l'année de travail sans attendre le conseil ni prendre la couronne.
     *
     * « Lancer l'exercice » exige l'adoption ET détrône l'année en place : impossible d'ouvrir 2027
     * pour préparer pendant que 2026 court encore. Ici seul le statut avance — la référence reste
     * tenue, et deux années ouvertes coexistent.
     */
    public function ouvrirAnnee(User $user): void
    {
        if ($this->statut !== 'preparation') {
            throw new \Exception("Seule une année en préparation peut être ouverte : {$this->annee} est "
                . self::STATUTS[$this->statut] . '. Pour lancer un exercice adopté, utilisez « Lancer l\'exercice ».');
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'actif';
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'ancien_statut' => 'preparation',
                    'nouveau_statut' => 'actif',
                    'couronne' => $this->estReferentiel() ? 'conservée' : 'non prise',
                ])
                ->log("Exercice {$this->annee} ouvert en année de travail, couronne non prise");
        });
    }

    /**
     * #167 — refermer une année ouverte SANS la clôturer : la saisie redevient préparation, aucun
     * bilan n'est écrit (`date_cloture` et `cloture_par` restent vides), les documents sont conservés.
     * L'année de référence ne se referme pas : l'application se retrouverait sans référence.
     */
    public function desactiverAnnee(User $user): void
    {
        if ($this->statut !== 'actif') {
            throw new \Exception("Seule une année ouverte peut être refermée : {$this->annee} est "
                . self::STATUTS[$this->statut] . '.');
        }

        if ($this->estReferentiel()) {
            throw new \Exception("{$this->annee} tient la couronne : déplacez d'abord l'année de référence "
                . 'sur une autre année ouverte, sinon les écrans n\'auraient plus de référence.');
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'preparation';
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'ancien_statut' => 'actif',
                    'nouveau_statut' => 'preparation',
                    'cloture' => false,
                ])
                ->log("Exercice {$this->annee} refermé sans être clôturé");
        });
    }

    /**
     * #167 — déplacer la couronne seule, sans pas de statut. Le hook `saving` d'unicité fait le
     * détrônement de l'année précédente, le hook `saved` flush le mémoire de `getActif()`.
     */
    public function definirReferentiel(User $user): void
    {
        if (! $this->estOuvert()) {
            throw new \Exception("L'année de référence ne se pose que sur une année ouverte : {$this->annee} est "
                . self::STATUTS[$this->statut] . '.');
        }

        if ($this->estReferentiel()) {
            throw new \Exception("{$this->annee} tient déjà la couronne : l'année de référence est déjà elle.");
        }

        \DB::transaction(function () use ($user) {
            $referencePrecedente = static::getActif()?->annee;

            $this->actif = true;
            $this->save();

            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'annee_de_reference' => $this->annee,
                    'reference_precedente' => $referencePrecedente,
                ])
                ->log("Exercice {$this->annee} défini comme année de référence");
        });
    }

    public function cloturer(User $user): void
    {
        if ($this->statut !== 'actif') {
            throw new \Exception("Seul un exercice actif peut être clôturé");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'cloture';
            $this->actif = false;
            $this->date_cloture = now();
            $this->cloture_par = $user->id;
            $this->save();

            // Log l'action
            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'ancien_statut' => 'actif',
                    'nouveau_statut' => 'cloture',
                    'statistiques' => $this->statistiques
                ])
                ->log("Exercice {$this->annee} clôturé");
        });
    }

    public function archiver(User $user): void
    {
        if ($this->statut !== 'cloture') {
            throw new \Exception("Seul un exercice clôturé peut être archivé");
        }

        \DB::transaction(function () use ($user) {
            $this->statut = 'archive';
            $this->date_archive = now();
            $this->archive_par = $user->id;
            $this->save();

            // Log l'action
            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties(['ancien_statut' => 'cloture', 'nouveau_statut' => 'archive'])
                ->log("Exercice {$this->annee} archivé");
        });
    }

    public function rouvrir(User $user): void
    {
        if (!in_array($this->statut, ['cloture', 'archive'])) {
            throw new \Exception("Seul un exercice clôturé ou archivé peut être rouvert");
        }

        \DB::transaction(function () use ($user) {
            $ancienStatut = $this->statut;

            // #99 ② — la réouverture ne rend PAS la couronne. `actif = true` ici coiffait
            // l'exercice en place sans passer ni par `ouvrir_exercice` ni par l'adoption : le hook
            // `saving` détrônait en silence l'année lancée, et un archive revenait directement en
            // tête sans conseil. La réouverture est un retour à la table de travail — la saisie
            // redevient possible — et la relance garde son chemin : préparation → arbitrage →
            // adoption → lancement, chacun sous sa permission.
            $this->statut = 'preparation';
            $this->actif = false;
            $this->date_cloture = null;
            $this->date_archive = null;
            $this->cloture_par = null;
            $this->archive_par = null;
            $this->save();

            // Log l'action
            activity()
                ->performedOn($this)
                ->causedBy($user)
                ->withProperties([
                    'ancien_statut' => $ancienStatut,
                    'nouveau_statut' => 'preparation',
                    'action_admin' => true
                ])
                ->log("Exercice {$this->annee} rouvert par admin");
        });
    }

    // ========================================
    // MÉTHODES UTILITAIRES
    // ========================================

    /**
     * Obtenir l'exercice actif (mémoirisé pour la durée de la requête)
     */
    public static function getActif(): ?self
    {
        if (!self::$exerciceActifMemoCharge) {
            self::$exerciceActifMemoCharge = true;
            self::$exerciceActifMemo = static::where('actif', true)->first();
        }

        return self::$exerciceActifMemo;
    }

    /**
     * L'exercice que l'agent a choisi dans le bandeau, mémoire par requête.
     *
     * À ne pas confondre avec `getActif()` : la couronne `actif = true` se pose par « Lancer
     * l'exercice », donc seulement APRÈS l'adoption au conseil. Or la préparation de l'année
     * suivante se fait pendant que l'année en cours court — c'est le statut `preparation`. Sans ce
     * choix, tous les écrans filtrent sur l'exercice lancé et toute création (`HasExercice::creating`)
     * y atterrit : préparer 2027 obligeait à détrôner 2026.
     *
     * Le choix vit en session : aucun statut changé, aucune colonne ajoutée, et il ne survit pas à
     * la déconnexion — « Revenir à l'exercice lancé » est toujours proposé.
     */
    public static function exerciceDeTravail(): ?self
    {
        $choisi = (int) session('exercice_id');

        if (!$choisi) {
            return static::getActif();
        }

        if (self::$travailMemoCle !== $choisi) {
            self::$travailMemoCle = $choisi;
            self::$travailMemo = static::find($choisi);   // `SoftDeletes` : un exercice jeté n'est plus un choix
        }

        // Un choix périmé ne doit pas vider tous les écrans : on retombe sur l'exercice lancé.
        return self::$travailMemo ?: static::getActif();
    }

    public static function idExerciceDeTravail(): ?int
    {
        return static::exerciceDeTravail()?->id;
    }

    /** Poser le choix de travail (null = retour à l'exercice lancé). `null` efface la mémoire. */
    public static function choisirExerciceDeTravail(?int $exerciceId): void
    {
        if ($exerciceId) {
            session(['exercice_id' => $exerciceId]);
        } else {
            session()->forget('exercice_id');
        }

        self::$travailMemoCle = null;
        self::$travailMemo = null;
    }

    /**
     * Obtenir l'exercice par année
     */
    public static function parAnnee(int $annee): ?self
    {
        return static::where('annee', $annee)->first();
    }

    /**
     * Obtenir le badge de statut (pour Filament)
     */
    public function getBadgeStatut(): string
    {
        return self::STATUTS[$this->statut] ?? $this->statut;
    }

    /**
     * Obtenir la couleur du badge (pour Filament)
     */
    public function getCouleurStatut(): string
    {
        return self::COULEURS[$this->statut] ?? 'primary';
    }

    /**
     * Calculer les statistiques de l'exercice
     */
    public function calculerStatistiques(): array
    {
        // Calculer AE et CP depuis les tâches
        $montantAE = \App\Models\Tache::where('exercice_id', $this->id)
            ->sum('ae');

        $montantCP = \App\Models\Tache::where('exercice_id', $this->id)
            ->sum('cp');

        return [
            'nb_programmes' => $this->programmes()->count(),
            'nb_budgets' => $this->budgets()->count(),
            'nb_bordereaux' => $this->bordereaux()->count(),
            'montant_total_ae' => $montantAE,
            'montant_total_cp' => $montantCP,
            'date_calcul' => now()->toDateTimeString(),
        ];
    }

    /**
     * Mettre à jour les statistiques
     */
    public function mettreAJourStatistiques(): void
    {
        $this->statistiques = $this->calculerStatistiques();
        $this->saveQuietly();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['annee', 'libelle', 'statut', 'actif', 'date_debut', 'date_fin', 'date_adoption'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn(string $eventName) => "Exercice {$eventName}");
    }
}

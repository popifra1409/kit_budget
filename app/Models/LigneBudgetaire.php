<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LigneBudgetaire extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'lignes_budgetaires';

    protected $fillable = [
        'budget_id',
        'nomenclature_id',
        'budget_initial',
        'virements_entrants',
        'virements_sortants',
        'budget_rectifie',
        'engage',
        'ordonne',
        'liquide',
        'paye',
        'realisation',
        'disponible_engagement',
        'disponible_ordonnancement',
        'observations',
        'montant_initial',
        'est_issue_collectif',
        'est_issue_document',
        'collectif_creation_id',
    ];

    protected $casts = [
        'budget_initial'            => 'decimal:2',
        'virements_entrants'        => 'decimal:2',
        'virements_sortants'        => 'decimal:2',
        'budget_rectifie'           => 'decimal:2',
        'engage'                    => 'decimal:2',
        'ordonne'                   => 'decimal:2',
        'liquide'                   => 'decimal:2',
        'paye'                      => 'decimal:2',
        'realisation'               => 'decimal:2',
        'disponible_engagement'     => 'decimal:2',
        'disponible_ordonnancement' => 'decimal:2',
        'est_issue_document'        => 'boolean',
    ];

    protected $appends = [
        'total_engage',
        'nombre_engagements',
        'taux_consommation',
    ];

    // =========================================================
    // BOOT
    // =========================================================
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($ligne) {
            if (!$ligne->exists
                || $ligne->isDirty('nomenclature_id')
                || $ligne->isDirty('budget_id')) {
                self::interdireDoublonDeCode($ligne);
            }

            $ligne->calculerMontants();
        });
    }

    /**
     * Autre ligne vivante portant le même CODE de nomenclature dans le même budget.
     *
     * La clé métier est le code : deux enregistrements de nomenclature créés pour
     * un même code (cas des mouvements « créer une nouvelle nomenclature ») donnent
     * deux lignes identiques à l'écran, que l'index unique par id ne voit pas.
     *
     * `sansExercice()` dans le sous-requête : `NomenclatureBudgetaire` porte le trait
     * `HasExercice`, dont la portée globale s'applique AUSSI ici. Sans elle, une ligne
     * raccrochée à la nomenclature d'un autre exercice (cas du classeur reconduit, lu
     * depuis un écran resté sur l'exercice actif) devenait invisible : la règle cessait
     * de tenir juste là où deux exercices coexistent. En console la portée se désactive
     * seule — d'où un test vert sans rien prouver.
     */
    public static function doublonDeCode(
        ?int $budgetId,
        ?string $code,
        ?int $excepteurId = null
    ): ?self {
        if (!$budgetId || !$code) return null;

        return static::where('budget_id', $budgetId)
            ->whereHas('nomenclature', fn($q) => $q->sansExercice()->where('code', $code))
            ->when($excepteurId, fn($q) => $q->where('id', '!=', $excepteurId))
            ->first();
    }

    protected static function interdireDoublonDeCode(self $ligne): void
    {
        if (!$ligne->nomenclature_id) return;

        // Même portée à lever sur la LECTURE du code : sinon `$code` reste null,
        // `doublonDeCode()` rend la garde vide, et le doublon s'écrit sans être discuté.
        $code = NomenclatureBudgetaire::sansExercice()->whereKey($ligne->nomenclature_id)->value('code');

        $doublon = self::doublonDeCode(
            $ligne->budget_id ? (int) $ligne->budget_id : null,
            $code,
            $ligne->exists ? (int) $ligne->id : null
        );

        if (!$doublon) return;

        throw new \RuntimeException(
            "Doublon refusé : le code {$code} a déjà une ligne dans ce budget (ligne n°{$doublon->id}, "
                . number_format((float) $doublon->budget_rectifie, 0, ',', ' ') . ' FCFA).'
                . " Modifiez cette ligne existante au lieu d'en créer une seconde."
        );
    }

    public function getLibelleAttribute()
    {
        return $this->nomenclature?->libelle ?? 'N/A';
    }
    
    // =========================================================
    // RELATIONS
    // =========================================================

    /**
     * Engagements via la table lignes_engagement (source de vérité)
     * Filtre les annulés et soft-deleted
     */

    public function collectifCreation(): BelongsTo
    {
        return $this->belongsTo(CollectifBudgetaire::class, 'collectif_creation_id');
    }

    // Accesseur pour l'écart
    public function getEcartAttribute(): float
    {
        return $this->budget_rectifie - $this->montant_initial;
    }

    public function engagements()
    {
        $engagementIds = \DB::table('lignes_engagement')
            ->where('nomenclature_id', $this->nomenclature_id)
            ->pluck('engagement_id')
            ->unique();

        return \App\Models\Engagement::query()
            ->whereIn('id', $engagementIds)
            ->where('budget_id', $this->budget_id)   // ✅ AJOUT : uniquement le budget de cette ligne (pas les autres exercices)
            ->whereNull('date_annulation')           // ✅ AJOUT : annulation reelle
            ->whereNotIn('statut', ['annule'])
            ->whereNull('deleted_at');
    }

    /**
     * ✅ CORRIGÉ — tous les engagements y compris soft-deleted
     *    pour les calculs historiques
     */
    public function engagementsAvecSupprimes()
    {
        $engagementIds = \DB::table('lignes_engagement')
            ->where('nomenclature_id', $this->nomenclature_id)
            ->pluck('engagement_id')
            ->unique();

        return \App\Models\Engagement::withTrashed()
            ->whereIn('id', $engagementIds);
    }

    public function lignesEngagement(): HasMany
    {
        return $this->hasMany(\App\Models\LigneEngagement::class, 'nomenclature_id', 'nomenclature_id');
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function nomenclature(): BelongsTo
    {
        return $this->belongsTo(NomenclatureBudgetaire::class);
    }

    /**
     * Resout le Programme (et Sous-Programme de gestion interne, si applicable)
     * de rattachement de cette ligne, en remontant la chaine :
     * Nomenclature -> Tache (sous_tache) -> Activite -> Action -> Programme.
     *
     * 'programme' = niveau national (codes 412/413/414...)
     * 'sous_programme' = subdivision de gestion interne (niveau='sous_programme'),
     *                     null si le Programme rattache est deja de niveau 'programme'.
     * 'action' = l'Action porteuse (null hors arbre), porteuse a son tour du
     *            sous-programme EP (`$action->sousProgrammeEp`).
     *
     * Delegue a `classificationsStrategiques()` : une seule definition de la chaine,
     * un seul ordre de preference quand une nomenclature a plusieurs sous-taches.
     */
    public function getClassificationStrategique(): array
    {
        return static::classificationsStrategiques(collect([$this]))->get((int) $this->id)
            ?? ['programme' => null, 'sous_programme' => null, 'action' => null];
    }

    /**
     * Meme resolution pour PLUSIEURS lignes, en six requetes quel que soit leur nombre
     * (l'appel ligne par ligne coutait ~600 requetes sur les 157 lignes du BUDGET PRIMITIF 2026).
     *
     * Cle : id de ligne budgetaire. Valeur : ['programme', 'sous_programme', 'action'].
     *
     * Regles de rattachement :
     *  - seule une tache de niveau « sous_tache » de l'EXERCICE de la ligne rattache ;
     *  - taches, activites et actions supprimes ne rattachent pas ;
     *  - plusieurs sous-taches pour une meme nomenclature : la plus ancienne (id) gagne, puis
     *    en cas d'egalite la plus petite cle — `first()` sans ordre laissait le groupe changer
     *    d'un cours a l'autre (constate 2026-11-15 : 2 nomenclatures du 2026 ont 2 sous-taches,
     *    elles menent heureusement a la meme action).
     *
     * @param  iterable<LigneBudgetaire>  $lignes
     * @return \Illuminate\Support\Collection<int, array{programme: ?Programme, sous_programme: ?Programme, action: ?Action}>
     */
    public static function classificationsStrategiques(iterable $lignes): \Illuminate\Support\Collection
    {
        $lignes = collect($lignes)->filter(fn($l) => $l && $l->nomenclature_id && $l->id);
        if ($lignes->isEmpty()) {
            return collect();
        }

        // L'exercice vient du budget : une seule requete pour tous les budgets presents.
        $exercices = Budget::withoutGlobalScopes()
            ->whereIn('id', $lignes->pluck('budget_id')->unique()->filter()->all())
            ->pluck('exercice_id', 'id');

        $taches = Tache::withoutGlobalScopes()
            ->where('niveau', 'sous_tache')
            ->whereNull('deleted_at')
            ->whereIn('nomenclature_id', $lignes->pluck('nomenclature_id')->unique()->all())
            ->whereNotNull('activite_id')
            ->orderBy('nomenclature_id')->orderBy('exercice_id')->orderBy('id')
            ->get(['id', 'nomenclature_id', 'exercice_id', 'activite_id']);

        // nomenclature + exercice -> premiere tache au sens des regles ci-dessus
        $tacheParCle = collect();
        foreach ($taches as $tache) {
            $cle = ((int) $tache->nomenclature_id) . ':' . ((int) $tache->exercice_id);
            if (!$tacheParCle->has($cle)) {
                $tacheParCle->put($cle, $tache);
            }
        }

        $activites = Activite::withoutGlobalScopes()
            ->whereIn('id', $tacheParCle->pluck('activite_id')->unique()->filter()->all())
            ->whereNull('deleted_at')
            ->get(['id', 'action_id']);
        $actionIdParActivite = $activites->mapWithKeys(fn($a) => [(int) $a->id => (int) $a->action_id]);

        $actions = Action::withoutGlobalScopes()
            ->whereIn('id', $actionIdParActivite->values()->unique()->filter(fn($v) => $v > 0)->all())
            ->whereNull('deleted_at')
            ->get();
        $sousProgrammeEpParId = SousProgrammeEp::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $actions->pluck('sous_programme_ep_id')->unique()->filter()->all())
            ->get()
            ->keyBy('id');
        foreach ($actions as $action) {
            // charge ici pour que l'Etat des disponibilites lise l'action sans redemander la base
            $action->setRelation('sousProgrammeEp', $sousProgrammeEpParId[$action->sous_programme_ep_id] ?? null);
        }
        $actionsParId = $actions->keyBy('id');

        $programmesParId = Programme::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $actions->pluck('programme_id')->unique()->filter()->all())
            ->get()
            ->keyBy('id');
        // le parent des programmes de niveau « sous_programme » (0 ligne de ce niveau en 2026)
        $parentIds = $programmesParId->filter(fn($p) => $p->niveau === 'sous_programme' && $p->parent_id)
            ->pluck('parent_id')->unique()->all();
        if ($parentIds) {
            foreach (Programme::withoutGlobalScopes()->whereIn('id', $parentIds)->get() as $parent) {
                $programmesParId->put($parent->id, $parent);
            }
        }

        return $lignes->mapWithKeys(function ($ligne) use ($exercices, $tacheParCle, $actionIdParActivite, $actionsParId, $programmesParId) {
            $tache = $tacheParCle[((int) $ligne->nomenclature_id) . ':' . ((int) ($exercices[$ligne->budget_id] ?? 0))] ?? null;
            $action = $tache ? ($actionsParId[(int) ($actionIdParActivite[(int) $tache->activite_id] ?? 0)] ?? null) : null;
            $rattache = $action?->programme_id ? $programmesParId[$action->programme_id] : null;

            if (!$rattache) {
                return [(int) $ligne->id => ['programme' => null, 'sous_programme' => null, 'action' => $action]];
            }

            if ($rattache->niveau === 'sous_programme') {
                return [(int) $ligne->id => [
                    'programme'      => $programmesParId[$rattache->parent_id] ?? null,
                    'sous_programme' => $rattache,
                    'action'         => $action,
                ]];
            }

            return [(int) $ligne->id => ['programme' => $rattache, 'sous_programme' => null, 'action' => $action]];
        });
    }

    public function virementsSource(): HasMany
    {
        return $this->hasMany(VirementBudgetaire::class, 'ligne_source_id');
    }

    public function virementsDestination(): HasMany
    {
        return $this->hasMany(VirementBudgetaire::class, 'ligne_destination_id');
    }

    public function getLibelleWithDisponibleAttribute()
    {
        $nom = $this->nomenclature;
        $libelle = $nom ? "{$nom->code} - {$nom->libelle}" : 'N/A';
        $dispo = number_format($this->disponible_engagement, 0, ',', ' ');
        return "{$libelle} (Dispo: {$dispo} FCFA)";
    }

    // =========================================================
    // RECALCUL DEPUIS LES DONNÉES RÉELLES
    // =========================================================

    /**
     * ✅ SOURCE UNIQUE — montants de lignes_engagement des engagements ACTIFS imputes
     * sur la nomenclature de cette ligne, pour le MEME budget (donc le meme exercice).
     *
     * Utilisee par recalculerDepuisEngagements(), engageEntre(), total_engage :
     * ces calculs ne peuvent plus diverger.
     *
     * Avant : le filtre portait uniquement sur la nomenclature. Une meme nomenclature
     * presente dans deux budgets (ex. apres reconduction d'exercice) cumulait les
     * engagements des deux budgets.
     */
    public function requeteEngagementsActifs(): \Illuminate\Database\Query\Builder
    {
        return \DB::table('lignes_engagement as le')
            ->join('engagements as e', 'le.engagement_id', '=', 'e.id')
            ->where('le.nomenclature_id', $this->nomenclature_id)
            ->where('e.budget_id', $this->budget_id)
            ->whereNull('e.date_annulation')
            ->whereNotIn('e.statut', ['annule'])
            ->whereNull('e.deleted_at');
    }

    /**
     * Engage sur une periode (dates d'engagement incluses).
     * Utilise par le Suivi-Evaluation (Annexe 9 — rapport d'activite periodique).
     */
    public function engageEntre(\Carbon\CarbonInterface $debut, \Carbon\CarbonInterface $fin): float
    {
        return (float) $this->requeteEngagementsActifs()
            ->whereDate('e.date_engagement', '>=', $debut->toDateString())
            ->whereDate('e.date_engagement', '<=', $fin->toDateString())
            ->sum('le.montant');
    }

    /**
     * ✅ Recalcule et PERSISTE les colonnes stockées depuis les engagements réels
     *    À appeler après toute suppression ou création d'engagement
     *
     * Source : lignes_engagement → engagements actifs du MEME budget
     *          (non annulés, non supprimés)
     *
     * ✅ CORRIGÉ — le budget rectifié est calculé par getBudgetRectifieReel()
     *    (initial + virements exécutés + collectifs adoptés), la même formule que
     *    celle appliquée à chaque sauvegarde. L'ancienne version utilisait
     *    « initial + virements » et effaçait l'effet des collectifs budgétaires.
     */
    public function recalculerDepuisEngagements(): void
    {
        $totalEngage = (float) $this->requeteEngagementsActifs()->sum('le.montant');

        $budgetRectifie = $this->getBudgetRectifieReel();

        $this->updateQuietly([
            'engage'                    => $totalEngage,
            'budget_rectifie'           => $budgetRectifie,
            'disponible_engagement'     => $budgetRectifie - $totalEngage,
            'disponible_ordonnancement' => $totalEngage - (float) $this->ordonne,
        ]);

        \Illuminate\Support\Facades\Log::info("LigneBudgetaire recalculée", [
            'ligne_id'       => $this->id,
            'nomenclature'   => $this->nomenclature_id,
            'total_engage'   => $totalEngage,
            'disponible'     => $budgetRectifie - $totalEngage,
        ]);
    }

    /**
     * ✅ Données complètes pour la Fiche de Contrôle PDF
     *    Retourne le tableau $engagements attendu par le template Blade
     */
    public function getDonneesEngagementsPdf(): array
    {
        $this->loadMissing(['budget.exercice', 'nomenclature']);

        $engagementsActifs = $this->engagements()
            ->with(['ordonnancesPaiement', 'engageable'])
            ->orderBy('date_engagement')
            ->get();

        $budgetRectifie = (float) $this->budget_rectifie
            ?: ((float) $this->budget_initial
                + (float) $this->virements_entrants
                - (float) $this->virements_sortants);

        $disponibleCumulatif = $budgetRectifie;
        $totalEngage         = 0;
        $totalOP             = 0;
        $totalOPT            = 0;

        $lignesEngagement = [];

        foreach ($engagementsActifs as $eng) {
            $montantEngage = (float) $eng->montant_engage;

            // Calcul cumulatif du disponible après cet engagement
            $disponibleCumulatif -= $montantEngage;
            $totalEngage         += $montantEngage;

            // ✅ OP Standard liée à cet engagement (non annulée)
            $montantOP = (float) $eng->ordonnancesPaiement
                ->where('type_ordonnance', 'standard')
                ->whereNotIn('statut', ['annulee'])
                ->sum('montant_net');

            // ✅ OPT Impôt liée à cet engagement (non annulée)
            $montantOPT = (float) $eng->ordonnancesPaiement
                ->where('type_ordonnance', 'impot')
                ->whereNotIn('statut', ['annulee'])
                ->sum('montant_net');

            $totalOP  += $montantOP;
            $totalOPT += $montantOPT;

            // N° OP Standard
            $numOP = $eng->ordonnancesPaiement
                ->where('type_ordonnance', 'standard')
                ->whereNotIn('statut', ['annulee'])
                ->first()?->numero ?? '-';

            $lignesEngagement[] = [
                'numero_engagement' => $eng->numero,
                'beneficiaire'      => $eng->getNomBeneficiaire() ?? '-',
                'objet'             => $eng->objet,
                'reference'         => $eng->reference_document ?? $eng->engageable?->numero ?? '-',
                'date_engagement'   => $eng->date_engagement?->format('d/m/Y') ?? '-',
                'montant_engage'    => $montantEngage,
                'disponible_apres'  => $disponibleCumulatif,   // ← cumulatif correct
                'numero_op'         => $numOP,
                'montant_op'        => $montantOP,              // ← depuis OrdonnancePaiement
                'montant_opt'       => $montantOPT,             // ← depuis OrdonnancePaiement
                'observations'      => $eng->observations ?? '',
                'statut'            => $eng->statut,
            ];
        }

        $tauxConsommation = $budgetRectifie > 0
            ? ($totalEngage / $budgetRectifie) * 100
            : 0;

        return [
            'engagements'        => $lignesEngagement,
            'budget_rectifie'    => $budgetRectifie,
            'total_engage'       => $totalEngage,
            'disponible'         => $budgetRectifie - $totalEngage,
            'taux_consommation'  => $tauxConsommation,
            'total_op'           => $totalOP,
            'total_opt'          => $totalOPT,
        ];
    }

    // =========================================================
    // CALCULS
    // =========================================================

    /**
     * ✅ SOURCE DE VÉRITÉ UNIQUE pour le budget rectifié — utilisée à la fois
     * ici (à chaque sauvegarde du modèle) et par FicheControleEngagementsResource
     * (Aperçu, PDF, Recalculer). Avant cette harmonisation, ces deux endroits
     * utilisaient des formules différentes (l'une ignorait les collectifs,
     * l'autre ignorait les virements), ce qui pouvait écraser silencieusement
     * l'effet d'un virement dès qu'on générait la fiche de contrôle.
     *
     * budget_rectifie = budget_initial
     *                 + Σ virements EXÉCUTÉS (entrants - sortants)
     *                 + Σ mouvements de collectifs ADOPTÉS de type "dépense"
     *                   portant sur une ligne EXISTANTE (modification directe)
     *                   — jamais les virements, déjà comptés ci-dessus pour
     *                   éviter le double comptage, qu'ils soient manuels ou
     *                   issus d'un collectif : un virement de collectif devient
     *                   un VirementBudgetaire à statut 'execute' comme un autre.
     *
     * Une ligne créée par un collectif (nouvelle_ligne_depense_id) a pour
     * budget_initial le montant du mouvement qui l'a créée : ce mouvement n'est
     * donc PAS ajouté une seconde fois. Symétrique de la côté recette — cf.
     * LignePrevisionRecette::getMontantRectifieReel().
     */
    public function getBudgetRectifieReel(): float
    {
        $base = (float) $this->budget_initial;

        if (!$this->id) {
            // Ligne pas encore enregistrée — aucun virement/collectif possible
            return $base;
        }

        // `sansExercice()` : `VirementBudgetaire` porte le trait `HasExercice`, donc sa portée globale
        // s'applique ici. Le virement est pourtant déjà désigné par l'identifiant de la ligne : filtrer
        // en plus sur l'exercice affiché à l'écran fait disparaître les virements d'un budget qu'on ouvre
        // depuis un autre exercice — exactement le cas du classeur 2027 préparé pendant que 2026 tient la
        // couronne (#159 ①.5a), où le bouton « Appliquer la programmation » aurait recalculé
        // `budget_rectifie` SANS ses virements.
        $virementsEntrants = \App\Models\VirementBudgetaire::sansExercice()
            ->where('ligne_destination_id', $this->id)
            ->where('statut', 'execute')
            ->sum('montant');

        $virementsSortants = \App\Models\VirementBudgetaire::sansExercice()
            ->where('ligne_source_id', $this->id)
            ->where('statut', 'execute')
            ->sum('montant');

        $mouvements = \App\Models\MouvementCollectif::where('ligne_depense_id', $this->id)
            ->where('type', 'depense')
            // Un mouvement annulé ne doit plus peser sur la ligne. Sans ce filtre,
            // « Annuler ce mouvement » était sans effet sur budget_rectifie côté
            // dépense (le côté recette, lui, filtrait déjà — cf.
            // LignePrevisionRecette::getMontantRectifieReel).
            ->where(fn($q) => $q->whereNull('statut')->orWhereNotIn('statut', ['annule', 'annulee']))
            ->whereNull('date_annulation')
            ->whereHas('collectif', fn($q) => $q->where('statut', 'adopte'))
            ->sum('montant_modification');

        return $base + (float) $virementsEntrants - (float) $virementsSortants + (float) $mouvements;
    }

    public function calculerMontants(): void
    {
        $this->budget_rectifie = $this->getBudgetRectifieReel();

        $this->disponible_engagement     = (float) $this->budget_rectifie - (float) $this->engage;
        $this->disponible_ordonnancement = (float) $this->engage - (float) $this->ordonne;
    }

    public function peutEngager(float $montant): bool
    {
        return (float) $this->disponible_engagement >= $montant;
    }

    public function peutOrdonner(float $montant): bool
    {
        return (float) $this->disponible_ordonnancement >= $montant;
    }

    public function enregistrerEngagement(float $montant): void
    {
        if (!$this->peutEngager($montant)) {
            throw new \Exception("Crédit insuffisant. Disponible: {$this->disponible_engagement} FCFA");
        }
        $this->engage += $montant;
        $this->save();
    }

    public function enregistrerOrdonnancement(float $montant): void
    {
        if (!$this->peutOrdonner($montant)) {
            throw new \Exception("Crédit insuffisant pour ordonnancement. Disponible: {$this->disponible_ordonnancement} FCFA");
        }
        $this->ordonne += $montant;
        $this->save();
    }

    public function enregistrerLiquidation(float $montant): void
    {
        $this->liquide += $montant;
        $this->save();
    }

    public function enregistrerPaiement(float $montant): void
    {
        $this->paye += $montant;
        $this->save();
    }

    public function annulerEngagement(float $montant): void
    {
        if ($this->engage <= 0) {
            \Illuminate\Support\Facades\Log::warning("annulerEngagement — engage déjà à 0", [
                'ligne_id' => $this->id,
                'montant'  => $montant,
            ]);
            return;
        }
        $this->engage = max(0, (float) $this->engage - $montant);
        $this->save();
    }

    public function getTauxEngagement(): float
    {
        if ($this->budget_rectifie == 0) return 0;
        return ((float) $this->engage / (float) $this->budget_rectifie) * 100;
    }

    public function getTauxExecution(): float
    {
        if ($this->budget_rectifie == 0) return 0;
        return ((float) $this->liquide / (float) $this->budget_rectifie) * 100;
    }

    // =========================================================
    // ACCESSEURS ($appends)
    // =========================================================

    /**
     * ✅ CORRIGÉ — calcul dynamique via la requête unique (même budget uniquement)
     */
    public function getTotalEngageAttribute(): float
    {
        return (float) $this->requeteEngagementsActifs()->sum('le.montant');
    }

    /**
     * ✅ CORRIGÉ — calcul dynamique via la requête unique (même budget uniquement)
     */
    public function getNombreEngagementsAttribute(): int
    {
        return (int) $this->requeteEngagementsActifs()
            ->distinct()
            ->count('le.engagement_id');
    }

    /**
     * ✅ CORRIGÉ — calcul dynamique
     */
    public function getTauxConsommationAttribute(): float
    {
        $budgetRectifie = (float) $this->budget_rectifie
            ?: ((float) $this->budget_initial
                + (float) $this->virements_entrants
                - (float) $this->virements_sortants);

        if ($budgetRectifie <= 0) return 0;

        return ($this->getTotalEngageAttribute() / $budgetRectifie) * 100;
    }

    public function getEngagementsCollectionAttribute()
    {
        return $this->engagements()->get();
    }

    public function getTotalEngageViaLignesAttribute(): float
    {
        return (float) \DB::table('lignes_engagement')
            ->where('nomenclature_id', $this->nomenclature_id)
            ->sum('montant');
    }

    public function bonCommandes()
    {
        $possibleColumns = ['ligne_budgetaire_id', 'lignebudgetaire_id', 'ligne_budget_id', 'budget_ligne_id'];
        $tableColumns    = \Schema::getColumnListing('bon_commandes');
        foreach ($possibleColumns as $col) {
            if (in_array($col, $tableColumns)) return $this->hasMany(\App\Models\BonCommande::class, $col);
        }
        return $this->hasMany(\App\Models\BonCommande::class, 'ligne_budgetaire_id');
    }

    public function decisionsAdministratives()
    {
        $possibleColumns = ['ligne_budgetaire_id', 'lignebudgetaire_id', 'ligne_budget_id', 'budget_ligne_id'];
        $tableColumns    = \Schema::getColumnListing('decisions_administratives');
        foreach ($possibleColumns as $col) {
            if (in_array($col, $tableColumns)) return $this->hasMany(\App\Models\DecisionAdministrative::class, $col);
        }
        return $this->hasMany(\App\Models\DecisionAdministrative::class, 'ligne_budgetaire_id');
    }
}

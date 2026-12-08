<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\HasCorbeille;

class LignePrevisionRecette extends Model
{

    /** Relations dont les lignes partent avec ce document dans la corbeille. */
    public static function corbeilleEnfants(): array
    {
        return ['previsionsMensuelles'];
    }

    use HasFactory, SoftDeletes, HasCorbeille;

    protected $table = 'lignes_previsions_recettes';

    protected $fillable = [
        'prevision_recette_id',
        'nomenclature_id',
        'code_nomenclature',
        'libelle_nomenclature',
        'montant_prevu_initial',
        'montant_rectifie',
        'montant_recouvre',
        // Réalisation portée sur la ligne elle-même (exercices clos 2023-2025) : contrairement à
        // `montant_recouvre`, aucun recalcul ne la remet à la somme des mois.
        'realisation',
        'ecart',
        'taux_recouvrement',
        'ordre',
        'actif',
        'observations',
        // Renseigner la provenance depuis un collectif passe par create() dans
        // MouvementsRelationManager ; sans ces clés, l'attribution était
        // silencieusement ignorée par la protection de mass assignment.
        'est_issue_collectif',
        'collectif_creation_id',
    ];

    protected $casts = [
        'montant_prevu_initial' => 'decimal:2',
        'montant_rectifie' => 'decimal:2',
        'montant_recouvre' => 'decimal:2',
        'realisation' => 'decimal:2',
        'ecart' => 'decimal:2',
        'taux_recouvrement' => 'decimal:2',
        'ordre' => 'integer',
        'actif' => 'boolean',
        'est_issue_collectif' => 'boolean',
    ];

    public function getLibelleAttribute()
    {
        return $this->nomenclature?->libelle ?? 'N/A';
    }

    // ====================================
    // RELATIONS
    // ====================================

    /**
     * Prévision de recettes parente
     */
    public function previsionRecette(): BelongsTo
    {
        return $this->belongsTo(PrevisionRecette::class, 'prevision_recette_id');
    }

    /**
     * Nomenclature budgétaire (classe 7 - recettes)
     */
    public function nomenclature(): BelongsTo
    {
        return $this->belongsTo(NomenclatureBudgetaire::class);
    }

    /**
     * Prévisions mensuelles (fractionnement sur 12 mois)
     */
    public function previsionsMensuelles(): HasMany
    {
        return $this->hasMany(PrevisionRecetteMensuelle::class);
    }

    /**
     * Recettes réelles associées (via prévisions mensuelles)
     */
    public function recettesReelles()
    {
        return RecetteReelle::whereIn(
            'prevision_recette_mensuelle_id',
            $this->previsionsMensuelles()->pluck('id')
        );
    }

    public function getLibelleWithRecouvreAttribute()
    {
        $nom = $this->nomenclature;
        $libelle = $nom ? "{$nom->code} - {$nom->libelle}" : 'Sans nomenclature';
        $recouvre = number_format($this->montant_recouvre ?? 0, 0, ',', ' ');
        return "{$libelle} (Recouvré: {$recouvre} FCFA)";
    }

    // ====================================
    // CALCULS
    // ====================================

    /**
     * Calculer et mettre à jour le montant recouvré
     */
    public function calculerMontantRecouvre(): float
    {
        // Sommer les montants recouvrés de toutes les prévisions mensuelles
        $total = $this->previsionsMensuelles()->sum('montant_recouvre');

        $this->update(['montant_recouvre' => $total]);

        return $total;
    }

    /**
     * Créer automatiquement les 12 prévisions mensuelles
     */
    public function creerPrevisionsmensuelles(): void
    {
        PrevisionRecetteMensuelle::creerPrevisionsAnnuelles($this);
    }

    /**
     * Redistribuer le montant rectifié sur les 12 mois
     */
    public function redistribuerSur12Mois(): void
    {
        PrevisionRecetteMensuelle::redistribuerMontant($this, $this->montant_rectifie);

        // Recalculer les cumulés pour tous les mois
        $this->previsionsMensuelles()->each(function ($prevision) {
            $prevision->calculerCumules();
        });
    }

    /**
     * ✅ Aligne totalement les 12 mois de la ligne sur son montant rectifié :
     *   mois retirés à tort ranimés, mois manquants recréés, montant de chaque mois
     *   recalé, puis écart / taux / cumulés recalculés dans l'ordre des mois.
     *
     * Les recouvrements ne sont pas touchés : ils sont resynchronisés depuis les
     * recettes réelles enregistrées sur chaque mois.
     *
     * Les mois en suppression reviennent d'abord car la contrainte unique
     * (ligne, mois, année) n'est pas partielle : un mois retiré bloquerait
     * silencieusement sa recréation par l'upsert.
     */
    public function alignerMensuelles(): void
    {
        PrevisionRecetteMensuelle::onlyTrashed()
            ->where('ligne_prevision_recette_id', $this->id)
            ->get()
            ->each
            ->restore();

        PrevisionRecetteMensuelle::creerPrevisionsAnnuelles($this);

        PrevisionRecetteMensuelle::where('ligne_prevision_recette_id', $this->id)
            ->orderBy('mois')
            ->get()
            ->each
            ->recalculer();

        $this->refresh()->recalculer();
    }

    /**
     * Calculer l'écart
     */
    public function calculerEcart(): float
    {
        $ecart = $this->montant_recouvre - $this->montant_rectifie;
        $this->update(['ecart' => $ecart]);
        return $ecart;
    }

    /**
     * Calculer le taux de recouvrement
     */
    public function calculerTauxRecouvrement(): float
    {
        if ($this->montant_rectifie == 0) {
            $taux = 0;
        } else {
            $taux = ($this->montant_recouvre / $this->montant_rectifie) * 100;
        }

        $this->update(['taux_recouvrement' => $taux]);
        return $taux;
    }

    /**
     * ✅ AJOUT — Montant rectifié RÉEL, recalculé (même règle que les lignes de dépenses) :
     *   prévision initiale + Σ mouvements de recettes des collectifs ADOPTÉS, non annulés,
     *   portant sur cette ligne existante.
     *
     * Une ligne créée par un collectif (est_issue_collectif) a pour prévision initiale le
     * montant du mouvement qui l'a créée : ce mouvement n'est donc pas ajouté une seconde fois.
     *
     * Remplace l'ancien cumul (montant_rectifie += mouvement), qui doublait le montant à
     * chaque réapplication d'un collectif.
     */
    public function getMontantRectifieReel(): float
    {
        $mouvements = (float) MouvementCollectif::query()
            ->where('type', 'recette')
            ->where('ligne_recette_id', $this->id)
            ->where(fn($q) => $q->whereNull('statut')->orWhereNotIn('statut', ['annule', 'annulee']))
            ->whereNull('date_annulation')
            ->whereHas('collectif', fn($q) => $q->where('statut', 'adopte'))
            ->sum('montant_modification');

        return round((float) $this->montant_prevu_initial + $mouvements, 2);
    }

    /**
     * ✅ AJOUT — Aligne montant_rectifie sur le montant réel. L'écart et le taux de recouvrement
     * sont recalculés par saving(), et l'observateur redistribue les 12 prévisions mensuelles.
     * Renvoie true si le montant a changé.
     */
    public function recalculerRectifie(): bool
    {
        $reel = $this->getMontantRectifieReel();

        if (abs((float) $this->montant_rectifie - $reel) < 0.01) {
            return false;
        }

        $this->montant_rectifie = $reel;
        $this->save();

        return true;
    }

    /**
     * Recalculer tous les indicateurs
     */
    public function recalculer(): void
    {
        $this->calculerMontantRecouvre();
        $this->calculerEcart();
        $this->calculerTauxRecouvrement();
    }

    // ====================================
    // ACCESSEURS
    // ====================================

    /**
     * Montant restant à recouvrer
     */
    public function getMontantRestantAttribute(): float
    {
        return max(0, $this->montant_rectifie - $this->montant_recouvre);
    }

    /**
     * Pourcentage de réalisation
     */
    public function getPourcentageRealisationAttribute(): float
    {
        return $this->taux_recouvrement;
    }

    /**
     * Est en surperformance (recouvrement > prévu)
     */
    public function getEstSurperformanceAttribute(): bool
    {
        return $this->montant_recouvre > $this->montant_rectifie;
    }

    /**
     * Est en sous-performance (recouvrement < prévu)
     */
    public function getEstSousperformanceAttribute(): bool
    {
        return $this->montant_recouvre < $this->montant_rectifie;
    }

    // ====================================
    // SCOPES
    // ====================================

    /**
     * Scope: Lignes actives
     */
    public function scopeActives($query)
    {
        return $query->where('actif', true);
    }

    /**
     * Scope: Ordonner
     */
    public function scopeOrdre($query)
    {
        return $query->orderBy('ordre');
    }

    /**
     * Scope: Par nomenclature
     */
    public function scopeNomenclature($query, $nomenclatureId)
    {
        return $query->where('nomenclature_id', $nomenclatureId);
    }
    //     public function previsionRecette()
    // {
    //     return $this->belongsTo(PrevisionRecette::class);
    // }

    // ====================================
    // BOOT & OBSERVERS
    // ===================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($ligne) {

            if ($ligne->nomenclature_id && !$ligne->code_nomenclature) {
                // L'id est déjà un pointeur exact : le laisser traverser le scope 'exercice' faisait
                // répondre « introuvable » — et donc une erreur 500 — dès qu'on ajoutait une ligne à
                // une prévision d'un autre exercice que celui choisi dans le bandeau.
                $nomenclature = \App\Models\NomenclatureBudgetaire::withoutGlobalScope('exercice')
                    ->find($ligne->nomenclature_id);

                if ($nomenclature) {
                    $ligne->code_nomenclature = $nomenclature->code;
                    $ligne->libelle_nomenclature = $nomenclature->libelle;
                }
                if (!$nomenclature) {
                    throw new \RuntimeException('Nomenclature budgétaire introuvable');
                }
            }

            self::interdireDoublonDeCode($ligne);

            if ($ligne->montant_rectifie == 0) {
                $ligne->montant_rectifie = $ligne->montant_prevu_initial;
            }
        });

        static::saving(function ($ligne) {
            if ($ligne->exists
                && ($ligne->isDirty('code_nomenclature') || $ligne->isDirty('prevision_recette_id'))) {
                self::interdireDoublonDeCode($ligne);
            }

            $ligne->ecart = $ligne->montant_recouvre - $ligne->montant_rectifie;

            $ligne->taux_recouvrement = $ligne->montant_rectifie == 0
                ? 0
                : ($ligne->montant_recouvre / $ligne->montant_rectifie) * 100;
        });
    }

    /**
     * Autre ligne vivante portant le même CODE de nomenclature dans la même prévision.
     *
     * La clé métier est le code, pas nomenclature_id : deux enregistrements de
     * nomenclature créés pour « 731207 » produisent quand même un doublon visible
     * que l'index unique (prevision_recette_id, nomenclature_id) ne voit pas.
     */
    public static function doublonDeCode(
        ?int $previsionRecetteId,
        ?string $code,
        ?int $excepteurId = null
    ): ?self {
        if (!$previsionRecetteId || !$code) return null;

        return static::where('prevision_recette_id', $previsionRecetteId)
            ->where('code_nomenclature', $code)
            ->when($excepteurId, fn($q) => $q->where('id', '!=', $excepteurId))
            ->first();
    }

    protected static function interdireDoublonDeCode(self $ligne): void
    {
        $doublon = self::doublonDeCode(
            $ligne->prevision_recette_id ? (int) $ligne->prevision_recette_id : null,
            $ligne->code_nomenclature,
            $ligne->exists ? (int) $ligne->id : null
        );

        if (!$doublon) return;

        throw new \RuntimeException(
            'Doublon refusé : le code ' . $ligne->code_nomenclature . ' a déjà une ligne dans cette '
                . "prévision de recettes (ligne n°{$doublon->id}, "
                . number_format((float) $doublon->montant_rectifie, 0, ',', ' ') . ' FCFA).'
                . " Modifiez cette ligne existante au lieu d'en créer une seconde."
        );
    }
}

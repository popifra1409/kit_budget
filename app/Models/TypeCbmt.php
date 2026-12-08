<?php
// app/Models/TypeCbmt.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Un titre du CMBT : le cadre de référence obligatoire de la nomenclature
 * budgétaire des établissements publics (décret n° 2024/03493/PM du 26 août 2024,
 * article 4). Numéro + intitulé + définition, en table, pour qu'on puisse
 * regrouper les nomenclatures par type et corriger un intitulé sans reprise des
 * lignes déjà saisies.
 *
 * Les lectrices de labels passent toutes par ici. Les anciennes constantes de
 * `CbmtLigne` restent le REPLI tant que la table est absente ou vide : entre le
 * déploiement du code et le `migrate` chez une structure, un état ne doit pas
 * rendre « Titre 3 — » tout court, ni fermer sur une QueryException.
 */
class TypeCbmt extends Model
{
    protected $table = 'types_cmbt';

    protected $fillable = [
        'nature',
        'numero',
        'intitule',
        'definition',
        'ordre',
        'actif',
        'reference',
    ];

    protected $casts = [
        'numero' => 'integer',
        'ordre'  => 'integer',
        'actif'  => 'boolean',
    ];

    public const NATURE_RESSOURCE = 'ressource';
    public const NATURE_DEPENSE   = 'depense';

    /** [nature => [numero => intitulé]] — la table ne bouge pas dans une requête. */
    private static array $libelles = [];

    /**
     * Le vocabulaire employé n'est pas le même partout : `nomenclature_budgetaire.type`
     * et `config/cbmt.php` disent « recette », `cbmt_lignes.nature` dit « ressource ».
     */
    public static function nature(?string $vocabulaire): string
    {
        return in_array($vocabulaire, ['ressource', 'recette'], true)
            ? self::NATURE_RESSOURCE
            : self::NATURE_DEPENSE;
    }

    /** numero => intitulé, dans l'ordre du décret. */
    public static function libelles(?string $nature): array
    {
        $cle = self::nature($nature);

        if (!isset(self::$libelles[$cle])) {
            // Le code part avant la migration chez une structure qui n'a pas encore
            // joué `php artisan migrate` : interroger une table absente fermerait
            // l'état en cours sur une QueryException.
            $lus = Schema::hasTable('types_cmbt')
                ? static::query()
                    ->where('nature', $cle)
                    ->where('actif', true)
                    ->orderBy('ordre')
                    ->orderBy('numero')
                    ->pluck('intitule', 'numero')
                    ->all()
                : [];

            self::$libelles[$cle] = $lus !== [] ? $lus : ($cle === self::NATURE_RESSOURCE
                ? CbmtLigne::TITRES_RESSOURCES
                : CbmtLigne::TITRES_DEPENSES);
        }

        return self::$libelles[$cle];
    }

    /** L'intitulé seul, ou null si le numéro ne correspond à rien. */
    public static function intitule(?string $nature, ?int $numero): ?string
    {
        return $numero === null ? null : (self::libelles($nature)[$numero] ?? null);
    }

    /** « Titre 3 — Dépenses de biens et services », ou « Sans titre » si le numéro manque. */
    public static function libelleComplet(?string $nature, ?int $numero): string
    {
        if ($numero === null) {
            return 'Sans titre (nomenclature à classer)';
        }

        $intitule = self::intitule($nature, $numero);

        return $intitule === null ? "Titre {$numero}" : "Titre {$numero} — $intitule";
    }

    /** Options d'un sélecteur de titre : numero => « Titre n — intitulé ». */
    public static function options(?string $nature): array
    {
        return collect(self::libelles($nature))
            ->mapWithKeys(fn($libelle, $numero) => [$numero => "Titre {$numero} — {$libelle}"])
            ->all();
    }

    /** Oublier la mémoire : à appeler après un renommage en table. */
    public static function rafraichir(): void
    {
        self::$libelles = [];
    }
}

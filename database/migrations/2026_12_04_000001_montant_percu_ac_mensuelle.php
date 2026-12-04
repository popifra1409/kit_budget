<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #130 — la maille « ce que l'Agent Comptable a réellement perçu » n'existait nulle part.
 *
 * Le grain est déjà là : `previsions_recettes_mensuelles` porte exactement une cellule par
 * (ligne d'imputation × mois) — 960 lignes pour les 80 imputations de la prévision 2026, aucune
 * manquante, contrainte `unique_ligne_mois`. Poser la colonne ici plutôt que dans une table neuve
 * évite deux choses : un second plan de lignes à resynchroniser, et un faux `tiers_recettes`
 * « Agence Comptable » — l'AC n'est pas un payeur, c'est une caisse de destination.
 *
 * La colonne survit aux recalculs qui détruisent `montant_recouvre`. `creerPrevisionsAnnuelles()`
 * réinsère les douze mois `ON CONFLICT DO UPDATE`, mais ne met que `montant_prevu`, `exercice_id`
 * et `updated_at` ; `redistribuerMontant()` et `calculerMontantRecouvre()` n'écrivent que leurs
 * propres colonnes. Un encaissement saisi ou supprimé, ou un `alignerMensuelles()` déclenché par
 * l'observateur de la ligne, ne remontera donc jamais jusqu'ici.
 *
 * `nullable`, pas de défaut à 0 : le scan de l'AC s'arrête au 30 novembre, et décembre non perçu
 * n'est pas décembre perçu à zéro. La GAB se lit alors comme « rien à opposer », pas comme un
 * recouvrement intégral.
 */
return new class extends Migration
{
    private const COLONNE = 'montant_percu_ac';

    private const CONTROLE = 'check_percu_ac_mensuel_positive';

    public function up(): void
    {
        if (! Schema::hasColumn('previsions_recettes_mensuelles', self::COLONNE)) {
            Schema::table('previsions_recettes_mensuelles', function ($blueprint) {
                $blueprint->decimal(self::COLONNE, 15, 2)->nullable()->after('montant_recouvre');
            });
        }

        DB::statement('ALTER TABLE previsions_recettes_mensuelles DROP CONSTRAINT IF EXISTS ' . self::CONTROLE);
        DB::statement('ALTER TABLE previsions_recettes_mensuelles ADD CONSTRAINT ' . self::CONTROLE
            . ' CHECK (' . self::COLONNE . ' >= 0)');
    }

    public function down(): void
    {
        if (! Schema::hasColumn('previsions_recettes_mensuelles', self::COLONNE)) {
            return;
        }

        // Postgres emporte la contrainte de vérification avec la colonne.
        Schema::table('previsions_recettes_mensuelles', function ($blueprint) {
            $blueprint->dropColumn(self::COLONNE);
        });
    }
};

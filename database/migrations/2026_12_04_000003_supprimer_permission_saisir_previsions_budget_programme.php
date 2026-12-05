<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #135 — `saisir_previsions_budget_programme` est supprimée, pas seulement décochée.
 *
 * Zéro ligne de code ne la lit : l'écran de saisie est gateé par `view_budget_programme`
 * (`SaisiePrevisionsBudgetProgrammePage::canAccess()`). Sa raison d'être — une saisie manuelle
 * cellule par cellule du triennal — est abandonnée : l'état du budget programme devient le tableau de
 * programmation CDMT saisi depuis le classeur soumis.
 *
 * Retirer la permission du catalogue ne suffit pas : `RolePermissionSeeder` est strictement additif, sa
 * ligne reste donc en base, visible dans l'onglet « permissions hors catalogue » de l'écran des rôles et
 * re-cochable. D'où la suppression.
 *
 * `role_has_permissions` et `model_has_permissions` sont en `ON DELETE CASCADE` : les retraits suivent.
 */
return new class extends Migration
{
    private const NOM = 'saisir_previsions_budget_programme';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        DB::table('permissions')->where('name', self::NOM)->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || DB::table('permissions')->where('name', self::NOM)->exists()) {
            return;
        }

        DB::table('permissions')->insert([
            'name' => self::NOM,
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};

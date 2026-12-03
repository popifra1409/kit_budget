<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Les exercices clos 2023-2024-2025 n'ont jamais été saisis dans le SIGB : leurs réalisations
 * existent sur le classeur « Budget Programme 2025-2027 HGY », pas dans la base. L'état de
 * collectif ne peut donc les rendre qu'en lisant les montants engagés — et il ne trouve rien :
 * mesuré sur kit_budget, les exercices 2023/2024/2025 portent 0 engagement.
 *
 * Cette colonne porte la réalisation TEULEMENT historique. Une ligne 2026 ou 2027 reste à NULL :
 * le service lit alors les engagements, comme aujourd'hui. Le grain choisi est la ligne
 * budgétaire et non le budget, parce que l'état rend un code de nomenclature par ligne et que
 * deux lignes portant des nomenclatures différentes d'un même code doivent s'additionner.
 *
 * `nullable` sans défaut : une réalisation absente n'est pas une réalisation nulle, c'est une
 * réalisation non saisie, et le secours sur les engagements doit pouvoir s'en distinguer.
 */
return new class extends Migration
{
    private const COLONNE = 'realisation';

    private const CONTROLE = 'check_realisation_positive';

    public function up(): void
    {
        if (! Schema::hasColumn('lignes_budgetaires', self::COLONNE)) {
            Schema::table('lignes_budgetaires', function ($blueprint) {
                $blueprint->decimal(self::COLONNE, 15, 2)->nullable()->after('paye');
            });
        }

        DB::statement('ALTER TABLE lignes_budgetaires DROP CONSTRAINT IF EXISTS ' . self::CONTROLE);
        DB::statement('ALTER TABLE lignes_budgetaires ADD CONSTRAINT ' . self::CONTROLE
            . ' CHECK (' . self::COLONNE . ' >= 0)');
    }

    public function down(): void
    {
        if (! Schema::hasColumn('lignes_budgetaires', self::COLONNE)) {
            return;
        }

        // Postgres emporte la contrainte de vérification avec la colonne : la DROP CONSTRAINT
        // explicite serait morte.
        Schema::table('lignes_budgetaires', function ($blueprint) {
            $blueprint->dropColumn(self::COLONNE);
        });
    }
};

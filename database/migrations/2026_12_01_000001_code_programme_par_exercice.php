<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le code d'un programme est la clé métier de l'exercice : « 410 » désigne le même programme
 * du MINSANTE d'une année sur l'autre. L'index global `programmes_code_unique` (2025_12_24_082805)
 * faisait de ce code une clé unique POUR TOUTES LES ANNÉES : la reconduction 2026 → 2027, qui
 * recopie les programmes tels quels, se heurtait à « duplicate key value … programmes_code_unique »
 * et rentrait bredouille (défaut C9 du témoin de cycle).
 *
 * La règle est donc celle de la nomenclature (2026_10_10_000003) : unicité par exercice, sur les
 * lignes vivantes seulement. Les lignes en corbeille gardent leur code — `Programme` est en
 * SoftDeletes et les documents déjà émis pointent vers elles.
 *
 * Rétrécir une contrainte ne peut créer aucun doublon (ce qui était unique partout l'est a
 * fortiori dans un exercice) ; le contrôle ci-dessous protège les parcs au schéma en retard,
 * où l'ancien index n'aurait jamais tenu.
 */
return new class extends Migration
{
    private const INDEX = 'programmes_code_exercice_active';

    private const ANCIEN = 'programmes_code_unique';

    public function up(): void
    {
        $doublons = DB::select("
            SELECT COUNT(*) as nb FROM (
                SELECT 1 FROM programmes
                WHERE deleted_at IS NULL AND exercice_id IS NOT NULL
                GROUP BY exercice_id, code
                HAVING COUNT(*) > 1
            ) q
        ")[0]->nb ?? 0;

        if ((int) $doublons > 0) {
            throw new \RuntimeException(
                "Migration interrompue : {$doublons} code(s) de programme sont doublonnés dans un même exercice. "
                . 'Fusionnez les lignes (ou corrigez leurs codes) avant de reprendre « migrate » : '
                . 'deux programmes d\'un même exercice ne peuvent pas porter le même code.'
            );
        }

        DB::statement('ALTER TABLE programmes DROP CONSTRAINT IF EXISTS ' . self::ANCIEN);
        DB::statement('DROP INDEX IF EXISTS ' . self::ANCIEN);

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS ' . self::INDEX . '
            ON programmes (exercice_id, code)
            WHERE deleted_at IS NULL');

        // La recherche par code — sans connaître l'exercice — reste indexée : c'est ce que
        // faisaient les deux colonnes de l'ancien index unique.
        DB::statement('CREATE INDEX IF NOT EXISTS programmes_code_index ON programmes (code)');
    }

    public function down(): void
    {
        $doublons = DB::select("
            SELECT COUNT(*) as nb FROM (
                SELECT 1 FROM programmes
                WHERE deleted_at IS NULL
                GROUP BY code
                HAVING COUNT(*) > 1
            ) q
        ")[0]->nb ?? 0;

        if ((int) $doublons > 0) {
            throw new \RuntimeException(
                "Retour arrière impossible : {$doublons} code(s) de programme sont portés par plusieurs exercices, "
                . "ce que l'ancien index global « " . self::ANCIEN . ' » refusait. Unicité retrouvée exercice par exercice, '
                . 'la remise en global exige de renommer les lignes excédentaires.'
            );
        }

        DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);

        // La forme d'origine : `->unique()` sur la colonne pose une CONTRAINTE, pas un simple
        // index (2026_10_10_000002, même correctif côté lignes budgétaires).
        DB::statement('ALTER TABLE programmes
            ADD CONSTRAINT ' . self::ANCIEN . ' UNIQUE (code)');
    }
};

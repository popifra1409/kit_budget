<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La reconduction est-elle relançable ? Telle qu'elle était écrite, non : la seconde passe se
 * heurtait aux clefs uniques (refus en SQLSTATE 23505 brut pour les programmes, refus nommé pour la
 * nomenclature) et l'opérateur n'avait aucun moyen de récupérer le programme que la classe
 * fonctionnelle a ajouté APRÈS la recopie. Témoins : ②.4 I2p, I3b, I4, E3.
 *
 * La reconnaissance ne peut pas se faire au code. Mesuré sur kit_budget_HGY (lignes vivantes) :
 *   actions   (programme_id, code) → 0 doublon / 22
 *   activites (action_id, code)    → 0 doublon / 103
 *   taches    (activite_id, parent_id, code) → 9 groupes doublonnés / 208
 * Les codes de tâche sont générés par activité (`T1`, `T1-02`) et se répètent : 36 lignes s'appellent
 * littéralement « T1 ». Une relance indexée là-dessus prendrait l'un des jumeaux pour l'autre et
 * perdrait silencieusement une ligne source — le contraire du défaut qu'elle vient corriger.
 *
 * La colonne dit la vérité que le code ne peut pas dire : « cette ligne 2027 vient de CETTE ligne
 * 2026 ». Elle rend la relance incrémentale fiable, et la filiation inter-exercices lisible (un
 * extrant 2027 pourra rendre son origine 2026 sans deviner par les codes).
 *
 * `nullOnDelete()` : effacer la ligne source ne doit pas effacer le clone, seulement sa mémoire.
 * Les clones déjà en place (recopiés avant ce correctif) portent `reconduit_de_id` NULL : le service
 * les reconnaît à leur clé métier et leur pose la provenance à la première relance (adoption).
 */
return new class extends Migration
{
    private const COLONNE = 'reconduit_de_id';

    /** Tables dont la recopie doit être reconnaissable, dans l'ordre du service. */
    private const TABLES = [
        'nomenclature_budgetaire',
        'programmes',
        'actions',
        'activites',
        'taches',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $cle = $table . '_' . self::COLONNE . '_foreign';

            // Ré-exécutable : un parc au schéma en retard comme un demi-`down()` ne doivent pas
            // faire échouer la pose de la colonne.
            if (! Schema::hasColumn($table, self::COLONNE)) {
                Schema::table($table, function ($blueprint) {
                    $blueprint->unsignedBigInteger(self::COLONNE)->nullable();
                });
            }

            DB::statement('ALTER TABLE ' . $table . ' DROP CONSTRAINT IF EXISTS ' . $cle);
            Schema::table($table, function ($blueprint) use ($table, $cle) {
                $blueprint->foreign(self::COLONNE, $cle)
                    ->references('id')->on($table)->nullOnDelete();
            });

            // Postgres n'indexe pas la colonne d'une FK : la relance cherche « mes clones déjà là »
            // sur chaque ligne source, la colonne doit donc être indexée.
            Schema::table($table, function ($blueprint) use ($table) {
                $blueprint->index(self::COLONNE, $table . '_' . self::COLONNE . '_index');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, self::COLONNE)) {
                continue;
            }

            DB::statement('DROP INDEX IF EXISTS ' . $table . '_' . self::COLONNE . '_index');
            DB::statement('ALTER TABLE ' . $table . ' DROP CONSTRAINT IF EXISTS '
                . $table . '_' . self::COLONNE . '_foreign');

            // L'index Laravel suit la colonne ; le retirer avant elle évite un résidu orphelin.
            Schema::table($table, function ($blueprint) {
                $blueprint->dropColumn(self::COLONNE);
            });
        }
    }
};

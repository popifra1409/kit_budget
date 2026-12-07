<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * #159 ①.5c — « la ligne suit les tâches » ne doit pas écraser l'arbitrage fait à la main au document.
 *
 * Mesuré sur kit_budget (`harnais/mesure_ecrase_2027.php`, 2026-12-07) : appliquer la concordance au
 * budget 2027 #303 déplacerait 31 lignes, dont **13 tenant exactement la colonne K** de son classeur —
 * 467 000 000 F d'un chiffre qu'aucune tâche ne connaît. Son arbitrage : protéger ces lignes-là, et
 * n'en autoriser l'écrasement que par une case cochée, nommément.
 *
 * Pourquoi une colonne et pas un calcul à la volée : le portage du classeur n'imprime AUCUN marqueur
 * durable (`Previsions2027ClasseurSeeder` écrit `$ligne->{$colonne} = $montant` sans rien annoter —
 * seules les lignes OUVERTES portent une observation). Rien dans la base ne dit aujourd'hui « ce
 * montant vient du document » ; il faut que ce soit la base qui le dise, sinon la protection meurt au
 * prochain redémarrage du seed. La colonne est la sœur de `est_issue_collectif`, pour la même raison :
 * l'ORIGINE d'un montant n'est pas déductible du montant.
 *
 * `default false` : une ligne née d'une tâche ou d'un collectif n'est pas documentée. Le backfill des
 * lignes déjà portées est la commande `budget:marquer-lignes-document`, pas cette migration — elle ne
 * peut pas savoir quels chiffres viennent de quel fichier.
 */
return new class extends Migration
{
    private const TABLE = 'lignes_budgetaires';

    private const COLONNE = 'est_issue_document';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, self::COLONNE)) {
            return;
        }

        Schema::table(self::TABLE, function ($blueprint) {
            $blueprint->boolean(self::COLONNE)->default(false)->after('est_issue_collectif');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLONNE)) {
            return;
        }

        Schema::table(self::TABLE, function ($blueprint) {
            $blueprint->dropColumn(self::COLONNE);
        });
    }
};

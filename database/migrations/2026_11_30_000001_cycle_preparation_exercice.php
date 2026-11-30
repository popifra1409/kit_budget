<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #99 Étape ①.1 — cycle de vie de l'exercice : 4 statuts → 7.
 *
 * Le brouillon d'un exercice suivant doit pouvoir vivre à l'écran sans être activé. L'enum de
 * création ne disait que `brouillon / actif / cloture / archive` : rien ne distinguait
 * « projections en cours », « chiffres présentés au DG » et « adopté au conseil », et `activer()`
 * faisait basculer un brouillon en exercice en cours d'un seul clic, sans garde d'adoption.
 *
 * Trois statuts s'ajoutent entre `brouillon` et `actif` :
 *   preparation → arbitrage → adopte
 * avec un retour possible de `arbitrage` vers `preparation` (les réajustements qui suivent
 * l'arbitrage du DG, avant le conseil).
 *
 * PostgreSQL : `$table->enum()` y a été traduit en varchar + CHECK (`exercices_statut_check`),
 * mesuré sur les quatre parcs. Élargir = déposer la contrainte et la repriser ; la colonne elle-même
 * n'a pas à changer de type.
 */
return new class extends Migration
{
    /** Les 7 statuts du cycle, dans l'ordre d'avancement. */
    private const STATUTS = ['brouillon', 'preparation', 'arbitrage', 'adopte', 'actif', 'cloture', 'archive'];

    /** Les 3 statuts que l'élargissement introduit, sans équivalent avant lui. */
    private const NOUVEAUX = ['preparation', 'arbitrage', 'adopte'];

    private const CONTRAINTE = 'exercices_statut_check';

    public function up(): void
    {
        Schema::table('exercices', function (Blueprint $table) {
            $table->date('date_adoption')->nullable()
                ->after('date_cloture')
                ->comment('Date d\'adoption au conseil (statut adopte)');
            $table->foreignId('adopte_par')->nullable()->after('date_adoption')->constrained('users')
                ->comment('Utilisateur ayant enregistré l\'adoption au conseil');
        });

        $liste = "'" . implode("','", self::STATUTS) . "'";

        DB::statement("ALTER TABLE exercices DROP CONSTRAINT IF EXISTS " . self::CONTRAINTE);
        DB::statement("ALTER TABLE exercices ADD CONSTRAINT " . self::CONTRAINTE
            . " CHECK (statut IN ({$liste}))");

        DB::statement("COMMENT ON COLUMN exercices.statut IS
            'Cycle: brouillon → preparation → arbitrage → adopte → actif → cloture → archive
             (retour arbitrage → preparation pour les réajustements)'");
    }

    public function down(): void
    {
        // Revenir aux 4 statuts d'origine écrase l'avancement de la préparation : les exercices en
        // préparation, en arbitrage ou adoptés retombent en brouillon. Les dates d'adoption sont perdues.
        DB::statement('ALTER TABLE exercices DROP CONSTRAINT IF EXISTS ' . self::CONTRAINTE);

        DB::table('exercices')->whereIn('statut', self::NOUVEAUX)->update(['statut' => 'brouillon']);

        try {
            Schema::table('exercices', function (Blueprint $table) {
                $table->dropConstrainedForeignId('adopte_par');
            });
        } catch (\Throwable) {
            DB::statement('ALTER TABLE exercices DROP COLUMN IF EXISTS adopte_par');
        }

        DB::statement('ALTER TABLE exercices DROP COLUMN IF EXISTS date_adoption');

        $originaux = "'brouillon','actif','cloture','archive'";
        DB::statement("ALTER TABLE exercices ADD CONSTRAINT " . self::CONTRAINTE
            . " CHECK (statut IN ({$originaux}))");
    }
};

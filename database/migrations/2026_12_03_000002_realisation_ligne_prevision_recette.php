<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Symétrique de `2026_12_03_000001_realisation_ligne_budgetaire`, côté recette cette fois.
 *
 * `lignes_previsions_recettes.montant_recouvre` n'est pas une saisie : `LignePrevisionRecetteObserver`
 * rappelle `alignerMensuelles()` à chaque création (et à chaque changement de montant rectifié ou
 * prévu), qui termine par `calculerMontantRecouvre()` — la somme des douze
 * `previsions_recettes_mensuelles`, elles-mêmes recalculées depuis `recettes_reelles`. Écrire une
 * réalisation 2023-2025 dans cette colonne revient donc à l'exposer à la prochaine redistribution :
 * un encaissement enregistré, supprimé ou modifié (`RecetteReelle`), ou un simple
 * `recalculer()` sur la ligne la remet à la somme des mois — donc à 0 pour un exercice clos.
 *
 * La réalisation historique des exercices clos est portée par une colonne de saisie distincte,
 * que rien ne recalcule. Le service lit `realisation` quand la ligne la porte, `montant_recouvre`
 * sinon : le comportement 2026-2027, où les encaissements existent, reste exactement celui d'aujourd'hui.
 * `numeric(15,2)` comme la colonne des lignes de dépense et `montant_initial` de cette table :
 * le plus gros montant du classeur est 15 524 083 775 F, très loin du plafond. `nullable` sans
 * défaut : non saisie ne vaut pas 0.
 */
return new class extends Migration
{
    private const COLONNE = 'realisation';

    private const CONTROLE = 'check_realisation_recette_positive';

    public function up(): void
    {
        if (! Schema::hasColumn('lignes_previsions_recettes', self::COLONNE)) {
            Schema::table('lignes_previsions_recettes', function ($blueprint) {
                $blueprint->decimal(self::COLONNE, 15, 2)->nullable()->after('montant_recouvre');
            });
        }

        DB::statement('ALTER TABLE lignes_previsions_recettes DROP CONSTRAINT IF EXISTS ' . self::CONTROLE);
        DB::statement('ALTER TABLE lignes_previsions_recettes ADD CONSTRAINT ' . self::CONTROLE
            . ' CHECK (' . self::COLONNE . ' >= 0)');
    }

    public function down(): void
    {
        if (! Schema::hasColumn('lignes_previsions_recettes', self::COLONNE)) {
            return;
        }

        // Postgres emporte la contrainte de vérification avec la colonne.
        Schema::table('lignes_previsions_recettes', function ($blueprint) {
            $blueprint->dropColumn(self::COLONNE);
        });
    }
};

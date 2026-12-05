<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * #135 — le LR/MN du tableau de programmation CDMT est une colonne PAR ANNÉE, pas par ligne.
 *
 * Le classeur soumis (`Tableau de programmation CDMT_2027-2029 HGY.xlsx`, feuilles SP1→SP4) donne
 * pour chacun des trois exercices de programmation un triplette AE · CP · LR/MN, l'année N n'en
 * portant que deux. Aucune cellule du fichier ne contient le texte « LR » ou « MN » et ces
 * colonnes sont additionnées (`=SUM(L9:L11)`) : c'est donc un montant, la part de la mesure
 * nouvelle dans l'année — `cdmt_lignes.nature`, lui par ligne, ne peut pas le dire.
 *
 * `default 0` et non `nullable` : une ligne de référence a zéro mesure nouvelle, ce n'est pas
 * « pas encore arbitré ». Les lignes déjà générées ressortent donc avec un CDMT conforme au
 * fichier sans rien ressaisir.
 */
return new class extends Migration
{
    private const TABLE = 'cdmt_lignes';

    private const COLONNES = ['n_plus_1_mn', 'n_plus_2_mn', 'n_plus_3_mn'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::COLONNES as $colonne) {
            if (Schema::hasColumn(self::TABLE, $colonne)) {
                continue;
            }

            // ajouté dans l'ordre des années : Postgres ignore `after` mais range les colonnes
            // dans l'ordre d'ajout, la triplette du classeur se lit donc AE · CP · LR/MN
            $apres = str_replace('_mn', '_cp', $colonne);
            Schema::table(self::TABLE, function ($blueprint) use ($colonne, $apres) {
                $blueprint->decimal($colonne, 18, 2)->default(0)
                    ->after($apres);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $presentes = array_values(array_filter(self::COLONNES, fn ($c) => Schema::hasColumn(self::TABLE, $c)));
        if ($presentes === []) {
            return;
        }

        Schema::table(self::TABLE, function ($blueprint) use ($presentes) {
            $blueprint->dropColumn($presentes);
        });
    }
};

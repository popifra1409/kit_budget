<?php
// database/migrations/2026_12_08_000001_types_cmbt.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Les titres du CMBT vivaient en deux constantes de `CbmtLigne`. Le décret
     * n° 2024/03493/PM du 26 août 2024 en fait le cadre de référence OBLIGATOIRE
     * de la nomenclature budgétaire des établissements publics (article 4) : ils
     * deviennent une table — un numéro, un intitulé, la définition du décret —
     * qu'on peut corriger sans toucher aux lignes déjà saisies.
     *
     * Les intitulés sont ceux de l'annexe II du décret, mot à mot ceux que les
     * constantes portaient déjà : aucun état ne change de libellé. Le décret
     * ajoute la règle de regroupement (16-5 et 16-6) : le fonctionnement tient
     * aux titres 1, 2, 3, 4 et 6, l'investissement exclusivement au titre 5.
     */
    public function up(): void
    {
        Schema::create('types_cmbt', function (Blueprint $table) {
            $table->id();
            // même vocabulaire que cbmt_lignes.nature ; le modèle normalise « recette »
            $table->enum('nature', ['ressource', 'depense']);
            $table->unsignedTinyInteger('numero');   // 1 à 4 en ressource, 1 à 6 en dépense
            $table->string('intitule');
            $table->text('definition')->nullable();  // l'alinéa du décret qui définit le titre
            $table->integer('ordre')->default(0);
            $table->boolean('actif')->default(true);
            $table->string('reference')->default('décret n° 2024/03493/PM du 26 août 2024');
            $table->timestamps();

            $table->unique(['nature', 'numero']);
        });

        $maintenant = now();
        $article5 = 'décret n° 2024/03493/PM du 26 août 2024, article 5';
        $article16 = 'décret n° 2024/03493/PM du 26 août 2024, article 16 et annexe II.2';

        $titres = [
            ['ressource', 1, 'Recettes fiscales affectées',
                "Impôts, taxes ou redevances de nature fiscale affectés, en tout ou partie, à certains établissements publics, en vertu des textes qui définissent leurs ressources budgétaires. Recouvrés par l'État ou par les collectivités territoriales décentralisées qui les reversent aux établissements publics.",
                $article5],
            ['ressource', 2, "Produits de l'exploitation du domaine et des services",
                "Recettes issues de cessions d'actifs, et recettes afférentes aux ventes de biens et de services.",
                $article5],
            ['ressource', 3, 'Dotations et subventions',
                "Subventions pour charge de service public octroyées par l'État aux établissements publics, autres dotations ou subventions allouées par les collectivités territoriales décentralisées créatrices de l'établissement public, et subventions d'investissement reçues.",
                $article5],
            ['ressource', 4, 'Autres recettes',
                "Emprunts, dons et legs et toutes les autres recettes budgétaires qui n'entrent dans aucun des trois titres précédents.",
                $article5],

            ['depense', 1, 'Charges financières de la dette',
                "Intérêts et frais financiers sur la dette, pertes sur cessions de titres de placement, pertes de change (comptes 671, 672, 676, 679).",
                $article16],
            ['depense', 2, 'Dépenses de personnel',
                "Traitements et salaires, primes et indemnités, cotisations à la charge de l'établissement, avantages en nature et prestations sociales (comptes 66).",
                $article16],
            ['depense', 3, 'Dépenses de biens et services',
                "Achats de biens et achats de services : matières et fournitures, énergie, entretien, loyers, honoraires, assurances, transport (comptes 60 et 61).",
                $article16],
            ['depense', 4, 'Dépenses de subvention et de transfert',
                "Subventions aux entités d'intérêt public, appuis financiers et transferts aux ménages ou à d'autres budgets (comptes 63).",
                $article16],
            ['depense', 5, "Dépenses d'investissement",
                "L'investissement concerne exclusivement le titre 5 : emprunts et remboursements à long et moyen terme (15, 17), immobilisations incorporelles (21), non produites (22), immeubles (23), mobiliers (24), dépôts et cautionnements (26), prêts et avances (27).",
                $article16],
            ['depense', 6, 'Autres dépenses de fonctionnement',
                "Impôts et taxes, autres charges de gestion et charges exceptionnelles (comptes 62, 64, 65).",
                $article16],
        ];

        foreach ($titres as $no => [$nature, $numero, $intitule, $definition, $reference]) {
            DB::table('types_cmbt')->insert([
                'nature'     => $nature,
                'numero'     => $numero,
                'intitule'   => $intitule,
                'definition' => $definition,
                'ordre'      => $no + 1,
                'actif'      => true,
                'reference'  => $reference,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('types_cmbt');
    }
};

<?php
// database/migrations/2026_12_08_000002_masque_arbre_programmation.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #177 — « masquer » un élément de la programmation non utilisé pendant l'exercice.
 *
 * Une action dont aucune activité ne court, une activité sans tâche, une tâche vide : elles
 * encombrent les états imprimés (cadre logique, états d'actions, PPA, CDMT, disponibilités) et
 * l'écran n'a aucun moyen de les retirer. Le geste demandé est par ligne et donc par exercice —
 * la planification est répliquée chaque année, une branche vide en 2026 ne l'est pas en 2027.
 *
 * Deux colonnes par table, pas une :
 *   `masquee`      ce que les états testent ;
 *   `masque_group` le jeton du geste, qui descend sur la branche entière et remonté par lui la
 *                  fait revenir sans rouvrir ce que l'utilisateur avait masqué lui-même.
 *
 * `actif` n'est PAS réutilisé. Mesuré sur kit_budget : 24 activités et 2 tâches le portent déjà
 * à false, et `scopeActives()` n'a aucun appelant dans le produit — la colonne répond à « peut
 * encore équiper un document neuf », pas à « se voit dans les états ». Les confondre aurait
 * retiré ces 26 lignes de tous les états au déploiement, sans demande de personne.
 *
 * Aucune ligne masquée au départ (`default(false)`) : la migration ne change aucun état rendu.
 * Ce sont les étapes suivantes qui câblent le geste à l'écran et le filtre dans les lectures.
 */
return new class extends Migration
{
    private const TABLES = ['actions', 'activites', 'taches'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('masquee')->default(false);
                $t->string('masque_group', 36)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn(['masquee', 'masque_group']);
            });
        }
    }
};

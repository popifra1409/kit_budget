<?php

namespace Database\Seeders;

use App\Models\Exercice;
use App\Services\ReconductionExerciceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Nourrit l'exercice 2027 de ce que 2026 a arbitré, pour les DEUX volets : le classeur de dépenses
 * et la prévision de recettes. C'est la porte d'entrée « seed » de #99 étape 2/2b, identique au
 * bouton « Reconduire » de l'écran et à `php artisan exercice:reconduire --auto` — les trois appelent
 * le même service avec les mêmes options.
 *
 * Ce qui est posé :
 *   · nomenclature, programmes, actions, activités, tâches de 2027 (reconnus à leur clé métier) ;
 *   · UN classeur de dépenses en élaboration, NON ACTIF, portant la DOTATION FINALE de 2026
 *     (initiale + virements exécutés + collectifs adoptés), ligne par ligne ;
 *   · UNE prévision de recettes en élaboration, NON ACTIVE, portant elle aussi la dotation finale
 *     2026, chaque ligne répartie sur ses douze mois.
 *
 * Trois règles commandent l'exécution :
 *   1. RIEN N'EST ACTIVÉ. Ni le classeur ni la prévision ne deviennent ceux de l'année, et 2027
 *      reste en préparation : les écrans de saisie listent le budget actif sans distinction
 *      d'exercice, activer ici ferait saisir 2027 dans 2026. L'activation reste un geste de
 *      l'opérateur, à l'écran.
 *   2. ADDITIF, JAMAIS DUPLICATA. La passe est relançable : ce qui est déjà en place est compté
 *      « déjà recopié » et non réécrit. Un second lancement ne doit donc rien casser — c'est ce que
 *      dit le compteur `déjà en place` imprimé à la fin.
 *   3. UNE LIGNE SAUTÉE EST NOMMÉE. Une ligne source dont l'imputation est en corbeille, absente de
 *      la nomenclature cible ou sans mois posé ne passe pas en silence : la liste est imprimée, elle
 *      dit ce qu'il faut réparer avant de compter 2027 complet.
 *
 * Deux migrations sont DES PRÉREQUIS, pas du confort : sans elles la passe meurt en SQLSTATE brut.
 * Le contrôle ci-dessous les nomme au lieu d'un 42703 incompréhensible sur un parc au schéma en
 * retard — `migrate` passe donc AVANT ce seed.
 *
 * À savoir en relisant 2027 : la répartition mensuelle pose `round(dotation / 12, 2)` sur chacun des
 * douze mois sans affecter le reliquat au dernier. La somme des mois rend donc la dotation à 6
 * centimes près, par ligne — mesuré sur kit_budget, 62 des 80 lignes de 2026 sont dans ce cas. C'est
 * la règle d'arrondi de la maison, pas une perte de la recopie : le total du document, lui, reste
 * exact.
 *
 * Vérifié sur kit_budget le 2026-12-02 (harnais/reconduction_seeder.php, tout en rollBack) : 22/0,
 * et 13 des 14 mutants tués à la vérification annoncée. Le survivant est nommé : retirer ICI la garde
 * `estCibleReconduction()` ne change rien à l'écran, le service répète mot pour mot le même refus —
 * la ligne est une porte redondante, pas une porte décorative.
 *
 * Lancement (production) :
 *   php artisan migrate --force
 *   DB_DATABASE=kit_budget php artisan db:seed --class=ReconductionExercice2027Seeder
 */
class ReconductionExercice2027Seeder extends Seeder
{
    public int $anneeSource = 2026;

    public int $anneeCible = 2027;

    /** Tables dont la recopie a besoin de la colonne de provenance (2026_12_01_000002). */
    private const PROVENANCE = [
        'nomenclature_budgetaire', 'programmes', 'actions', 'activites', 'taches',
    ];

    public function run(): void
    {
        $source = $this->exercice($this->anneeSource, 'source');
        $cible = $this->exercice($this->anneeCible, 'cible');

        $ce_qui_manque = $this->schemaManquant();
        if ($ce_qui_manque !== []) {
            throw new RuntimeException(
                "Schéma en retard sur cette base : " . implode(' · ', $ce_qui_manque)
                . '. `php artisan migrate` passe AVANT ce seed.'
            );
        }

        // La même garde que l'écran et la commande : une recopie ne tombe que dans un exercice non
        // lancé, ni verrouillé par l'arbitrage ou l'adoption.
        if (! $cible->estCibleReconduction()) {
            throw new RuntimeException(
                "L'exercice {$cible->annee} ne peut pas recevoir de recopie (statut : "
                . $cible->getBadgeStatut() . ($cible->actif ? ', exercice lancé' : '')
                . '). Le remettre en préparation est un geste d\'administrateur à l\'écran.'
            );
        }

        $this->say("Exercice {$source->annee} ({$source->getBadgeStatut()}) → {$cible->annee}"
            . " ({$cible->getBadgeStatut()}) — {$cible->motifReconduction($source)}");
        $this->say('  · Budget   : ' . ReconductionExerciceService::apercuBudget($source, $cible));
        $this->say('  · Recettes : ' . ReconductionExerciceService::apercuRecettes($source, $cible));
        $this->say('');

        $service = app(ReconductionExerciceService::class);

        $resultat = $service->reconduire($source, $cible, [
            'reconduire_programmes' => true,
            'reconduire_budget' => true,
            'reconduire_recettes' => true,
        ]);

        if (! ($resultat['success'] ?? false)) {
            // Rien n'est écrit dans ce cas : le refus est le motif que le service a nommé.
            throw new RuntimeException('Reconduction refusée : ' . ($resultat['error'] ?? 'sans motif'));
        }

        $stats = $resultat['stats'];
        $deja = array_filter($resultat['deja_recopies'] ?? []);

        $this->say("Éléments posés dans {$cible->annee} :");
        $this->say("  · programmes {$stats['programmes']} · actions {$stats['actions']}"
            . " · activités {$stats['activites']} · tâches {$stats['taches']}");
        $this->say("  · nomenclature : {$stats['nomenclatures']}");
        $this->say("  · dépenses : {$stats['budgets']} classeur(s), {$stats['lignes_budgetaires']} ligne(s) de crédits");
        $this->say("  · recettes : {$stats['previsions_recettes']} prévision(s),"
            . " {$stats['lignes_recettes']} ligne(s), {$stats['mensuelles_recettes']} mois");

        if ($deja !== []) {
            $this->say('  · déjà en place, non recopiés : '
                . implode(', ', array_map(fn ($n, $v) => "$n $v", array_keys($deja), $deja)));
        }

        foreach (['lignes_budget_sans_cible' => 'dépense', 'lignes_recette_sans_cible' => 'recette'] as $cle => $volet) {
            $sauts = $resultat[$cle] ?? [];
            if ($sauts === []) {
                continue;
            }
            $this->say('  ⚠ ' . count($sauts) . " ligne(s) source $volet sans écriture complète dans {$cible->annee} :");
            foreach (array_slice($sauts, 0, 20) as $detail) {
                $this->say("     • $detail");
            }
            if (count($sauts) > 20) {
                $this->say('     • … et ' . (count($sauts) - 20) . ' autre(s)');
            }
        }

        $cible->refresh();
        $this->say('');
        $this->say("✓ {$cible->annee} reste « {$cible->getBadgeStatut()} » : l'exercice ni n'est lancé,"
            . ' ni le classeur ni la prévision ne sont activés — '
            . "{$source->annee} tient toujours les écrans de saisie.");
        $this->say("✓ L'opérateur active {$cible->annee} à l'écran quand il est prêt, puis php artisan view:clear"
            . ' (et optimize:clear si les caches sont posés).');
    }

    private function exercice(int $annee, string $role): Exercice
    {
        $exercice = Exercice::where('annee', $annee)->first();

        if (! $exercice) {
            throw new RuntimeException(
                "Aucun exercice $annee sur cette base ($role) : rien à reconduire."
                . ' Créez-le en préparation, puis relancez ce seed.'
            );
        }

        return $exercice;
    }

    /** @return list<string> ce qui bloque, vide si la base est prête */
    private function schemaManquant(): array
    {
        $manques = [];

        $sansProvenance = array_values(array_filter(
            self::PROVENANCE,
            fn (string $table) => ! Schema::hasColumn($table, 'reconduit_de_id')
        ));
        if ($sansProvenance !== []) {
            $manques[] = 'colonne `reconduit_de_id` absente de ' . implode(', ', $sansProvenance)
                . ' (migration 2026_12_01_000002_provenance_reconduction)';
        }

        $index = DB::select("SELECT 1 FROM pg_indexes WHERE indexname = 'programmes_code_exercice_active'");
        if ($index === []) {
            $manques[] = 'index `programmes_code_exercice_active` absent'
                . ' (migration 2026_12_01_000001_code_programme_par_exercice) : sans lui, la recopie des'
                . ' programmes meurt sur `programmes_code_unique`';
        }

        return $manques;
    }

    /** `Illuminate\Database\Seeder` ne définit ni line() ni info() : sur STDOUT hors commande. */
    private function say(string $ligne): void
    {
        if ($this->command) {
            $this->command->line($ligne);

            return;
        }

        fwrite(STDOUT, $ligne . PHP_EOL);
    }
}

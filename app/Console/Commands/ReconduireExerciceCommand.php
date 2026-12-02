<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Exercice;
use App\Services\ReconductionExerciceService;

class ReconduireExerciceCommand extends Command
{
    protected $signature = 'exercice:reconduire 
                            {annee-source? : Année de l\'exercice source}
                            {annee-cible? : Année de l\'exercice cible}
                            {--nomenclature : Reconduire aussi la nomenclature}
                            {--sans-budget : Ne pas reconduire le budget (le classeur et ses lignes)}
                            {--sans-recettes : Ne pas reconduire les recettes (la prévision, ses lignes et ses mois)}
                            {--ajuster= : Pourcentage d\'ajustement des montants (ex: 5 pour +5%)}
                            {--auto : Mode automatique (source=actif/clôturé, cible=brouillon suivant)}';

    protected $description = 'Reconduire un exercice budgétaire vers un nouvel exercice';

    protected ReconductionExerciceService $reconductionService;

    public function __construct(ReconductionExerciceService $reconductionService)
    {
        parent::__construct();
        $this->reconductionService = $reconductionService;
    }

    public function handle(): int
    {
        $this->info('╔══════════════════════════════════════════════════╗');
        $this->info('║   RECONDUCTION D\'EXERCICE BUDGÉTAIRE            ║');
        $this->info('╚══════════════════════════════════════════════════╝');
        $this->newLine();

        // 1. Récupérer les exercices source et cible
        $exercices = $this->getExercices();

        if (!$exercices) {
            return Command::FAILURE;
        }

        [$exerciceSource, $exerciceCible] = $exercices;

        // 2. Afficher les informations
        $this->afficherInformations($exerciceSource, $exerciceCible);

        // 3. Préparer les options
        $options = $this->prepareOptions();

        // 4. Afficher l'aperçu
        $this->afficherApercu($exerciceSource, $exerciceCible, $options);

        // 5. Demander confirmation (sauf en mode auto)
        if (!$this->option('auto')) {
            if (!$this->confirm('Confirmer la reconduction ?', true)) {
                $this->info('Reconduction annulée.');
                return Command::SUCCESS;
            }
        }

        // 6. Effectuer la reconduction
        $this->newLine();
        $this->info('🔄 Reconduction en cours...');
        $this->newLine();

        $bar = $this->output->createProgressBar(5);
        $bar->start();

        try {
            $bar->advance();

            $resultat = $this->reconductionService->reconduire(
                $exerciceSource,
                $exerciceCible,
                $options
            );

            $bar->finish();
            $this->newLine(2);

            if ($resultat['success']) {
                $this->afficherResultat($resultat, $exerciceSource, $exerciceCible);
                return Command::SUCCESS;
            } else {
                $this->error('❌ Erreur lors de la reconduction :');
                $this->error($resultat['error']);
                return Command::FAILURE;
            }
        } catch (\Exception $e) {
            $bar->finish();
            $this->newLine(2);
            $this->error('❌ Erreur inattendue : ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * Récupérer les exercices source et cible
     */
    protected function getExercices(): ?array
    {
        $anneeSource = $this->argument('annee-source');
        $anneeCible = $this->argument('annee-cible');

        // Mode automatique
        if ($this->option('auto')) {
            return $this->getExercicesAuto();
        }

        // Mode manuel
        if (!$anneeSource || !$anneeCible) {
            $this->error('❌ Veuillez spécifier les années source et cible.');
            $this->info('Usage : php artisan exercice:reconduire 2025 2026');
            $this->info('   ou : php artisan exercice:reconduire --auto');
            return null;
        }

        $exerciceSource = Exercice::where('annee', $anneeSource)->first();
        $exerciceCible = Exercice::where('annee', $anneeCible)->first();

        if (!$exerciceSource) {
            $this->error("❌ Exercice source {$anneeSource} introuvable.");
            return null;
        }

        if (!$exerciceCible) {
            $this->error("❌ Exercice cible {$anneeCible} introuvable.");
            return null;
        }

        // Vérifications : la cible doit accepter la recopie (brouillon ouvert en préparation)
        if (! $exerciceCible->estCibleReconduction()) {
            $this->error("❌ L'exercice cible doit être en brouillon ou en préparation "
                . "(statut actuel : {$exerciceCible->getBadgeStatut()}"
                . ($exerciceCible->actif ? ', exercice lancé' : '') . ')');
            return null;
        }

        if ($anneeCible <= $anneeSource) {
            $this->warn("⚠️  L'exercice cible ({$anneeCible}) devrait être ultérieur à la source ({$anneeSource})");
        }

        return [$exerciceSource, $exerciceCible];
    }

    /**
     * Mode automatique : source=actif/clôturé, cible=brouillon suivant
     */
    protected function getExercicesAuto(): ?array
    {
        $this->info('🤖 Mode automatique activé');
        $this->newLine();

        // Source : exercice actif ou clôturé le plus récent
        $exerciceSource = Exercice::whereIn('statut', ['actif', 'cloture'])
            ->orderBy('annee', 'desc')
            ->first();

        if (!$exerciceSource) {
            $this->error('❌ Aucun exercice actif ou clôturé trouvé.');
            return null;
        }

        // Cible : premier exercice accueillant la recopie, année > source
        $exerciceCible = Exercice::ciblesReconduction()
            ->where('annee', '>', $exerciceSource->annee)
            ->orderBy('annee')
            ->first();

        if (!$exerciceCible) {
            $this->error("❌ Aucun exercice en brouillon ou en préparation trouvé après {$exerciceSource->annee}");
            return null;
        }

        $this->info("✓ Source : {$exerciceSource->annee} ({$exerciceSource->getBadgeStatut()})");
        // La cible est CHOISIE pour l'opérateur en mode auto : sans le marqueur, une cible déjà
        // conduite s'annonçait comme un classeur neuf (défaut E4 de ②.4).
        $this->info("✓ Cible : {$exerciceCible->annee} ({$exerciceCible->getBadgeStatut()})"
            . " — {$exerciceCible->motifReconduction($exerciceSource)}");
        $this->newLine();

        return [$exerciceSource, $exerciceCible];
    }

    /**
     * Préparer les options de reconduction
     */
    protected function prepareOptions(): array
    {
        $options = [
            'reconduire_programmes' => true,
            'reconduire_nomenclature' => $this->option('nomenclature'),
            // Le budget est reconduit PAR DÉFAUT : la recopie sans classeur laissait 2027 ouvert sans
            // un franc de crédit, donc la saisie repartait de zéro — le contraire du but.
            'reconduire_budget' => ! $this->option('sans-budget'),
            // Les recettes aussi PAR DÉFAUT : sans elles, 2027 ouvre ses crédits sans un franc de
            // recette attendue, et le tableau de suivi mensuel reste vide à saisir ligne à ligne.
            'reconduire_recettes' => ! $this->option('sans-recettes'),
            'ajuster_montants' => false,
            'pourcentage_ajustement' => 0,
        ];

        if ($this->option('ajuster')) {
            $options['ajuster_montants'] = true;
            $options['pourcentage_ajustement'] = (float) $this->option('ajuster');
        }

        // Les options EFFECTIVES, implication comprise : l'aperçu doit dire ce que la passe applique,
        // pas ce que la ligne de commande a tapé.
        return ReconductionExerciceService::optionsEffectives($options);
    }

    /**
     * Afficher les informations sur les exercices
     */
    protected function afficherInformations(Exercice $source, Exercice $cible): void
    {
        $this->info('📋 EXERCICES :');
        $this->table(
            ['Type', 'Année', 'Libellé', 'Statut', 'Passe annoncée'],
            [
                ['Source', $source->annee, $source->libelle, $source->getBadgeStatut(), '—'],
                ['Cible', $cible->annee, $cible->libelle, $cible->getBadgeStatut(), $cible->motifReconduction($source)],
            ]
        );
        $this->newLine();
    }

    /**
     * Afficher l'aperçu de ce qui sera reconduit, des deux côtés du classeur.
     */
    protected function afficherApercu(Exercice $source, Exercice $cible, array $options): void
    {
        $this->info('📊 APERÇU DE LA RECONDUCTION :');
        $this->newLine();

        // Compter les éléments
        $types = [
            'Programmes' => \App\Models\Programme::class,
            'Actions' => \App\Models\Action::class,
            'Activités' => \App\Models\Activite::class,
            'Tâches' => \App\Models\Tache::class,
        ];

        if ($options['reconduire_nomenclature']) {
            $types['Nomenclatures'] = \App\Models\NomenclatureBudgetaire::class;
        }

        foreach ($types as $type => $modele) {
            $this->line("  • {$type} : " . ReconductionExerciceService::apercuLignes($modele, $source, $cible));
        }

        if ($options['reconduire_budget']) {
            $this->line('  • Budget : ' . ReconductionExerciceService::apercuBudget($source, $cible));
        }

        if ($options['reconduire_recettes']) {
            $this->line('  • Recettes : ' . ReconductionExerciceService::apercuRecettes($source, $cible));
        }

        $this->newLine();

        // Options
        $this->info('⚙️  OPTIONS :');
        $this->line('  • Reconduire nomenclature : ' . ($options['reconduire_nomenclature'] ? '✓ Oui' : '✗ Non'));
        $this->line('  • Reconduire le budget : ' . ($options['reconduire_budget']
            ? '✓ Oui (dotation finale de la source)'
            : '✗ Non (--sans-budget)'));
        $this->line('  • Reconduire les recettes : ' . ($options['reconduire_recettes']
            ? '✓ Oui (dotation finale de la source, sur 12 mois)'
            : '✗ Non (--sans-recettes)'));
        $this->line('  • Ajuster montants : ' . ($options['ajuster_montants'] ? "✓ Oui ({$options['pourcentage_ajustement']}%)" : '✗ Non'));
        $this->newLine();
    }

    /**
     * Afficher le résultat de la reconduction
     */
    protected function afficherResultat(array $resultat, Exercice $source, Exercice $cible): void
    {
        $stats = $resultat['stats'];
        $deja = array_filter($resultat['deja_recopies'] ?? []);
        $dejaTotal = array_sum($deja);

        // Une seconde passe qui ne ramène que des lignes déjà en place n'est pas une recopie : le
        // titre doit le dire, sinon « RÉUSSIE » laissait croire que le classeur venait d'être rempli.
        $titre = $dejaTotal > 0 ? '✅ RELANCE INCRÉMENTALE TERMINÉE' : '✅ RECONDUCTION RÉUSSIE !';

        $this->info('╔' . str_repeat('═', 50) . '╗');
        $this->info('║    ' . mb_str_pad($titre, 46) . '║');
        $this->info('╚' . str_repeat('═', 50) . '╝');
        $this->newLine();

        $this->info("Exercice {$source->annee} → {$cible->annee}");
        $this->newLine();

        $this->info('📊 ÉLÉMENTS RECOPIÉS :');
        $this->line("  • Programmes : {$stats['programmes']}");
        $this->line("  • Actions : {$stats['actions']}");
        $this->line("  • Activités : {$stats['activites']}");
        $this->line("  • Tâches : {$stats['taches']}");

        if ($stats['nomenclatures'] > 0) {
            $this->line("  • Nomenclatures : {$stats['nomenclatures']}");
        }

        if ($stats['budgets'] > 0 || $stats['lignes_budgetaires'] > 0) {
            $this->line("  • Classeurs budgétaires : {$stats['budgets']}");
            $this->line("  • Lignes de crédits : {$stats['lignes_budgetaires']}");
        }

        if ($stats['previsions_recettes'] > 0 || $stats['lignes_recettes'] > 0) {
            $this->line("  • Prévisions de recettes : {$stats['previsions_recettes']} document(s),"
                . " {$stats['lignes_recettes']} ligne(s)");
            $this->line("  • Répartitions mensuelles : {$stats['mensuelles_recettes']} mois");
        }

        // Le saut doit être nommé à l'écran, pas seulement dans le tableau retourné : ce sont les
        // crédits qui manqueraient au budget reconduit.
        $sansCible = $resultat['lignes_budget_sans_cible'] ?? [];
        if ($sansCible !== []) {
            $this->newLine();
            $this->warn('⚠️  ' . count($sansCible) . ' LIGNE(S) SOURCE SANS ÉCRITURE DANS LA CIBLE :');
            foreach (array_slice($sansCible, 0, 20) as $detail) {
                $this->line("  • {$detail}");
            }
            if (count($sansCible) > 20) {
                $this->line('  • … et ' . (count($sansCible) - 20) . ' autre(s)');
            }
        }

        $sansCibleRecettes = $resultat['lignes_recette_sans_cible'] ?? [];
        if ($sansCibleRecettes !== []) {
            $this->newLine();
            $this->warn('⚠️  ' . count($sansCibleRecettes) . ' LIGNE(S) DE RECETTE SOURCE SANS ÉCRITURE COMPLÈTE :');
            foreach (array_slice($sansCibleRecettes, 0, 20) as $detail) {
                $this->line("  • {$detail}");
            }
            if (count($sansCibleRecettes) > 20) {
                $this->line('  • … et ' . (count($sansCibleRecettes) - 20) . ' autre(s)');
            }
        }

        if ($dejaTotal > 0) {
            $this->newLine();
            $this->info('🔁 DÉJÀ EN PLACE, NON RECOPIÉS :');
            foreach ($deja as $type => $nb) {
                $this->line("  • {$type} : {$nb}");
            }
        }

        $this->newLine();
        $this->info("✓ L'exercice {$cible->annee} est maintenant prêt à être utilisé.");
        $this->info("✓ Pensez à l'activer quand vous serez prêt.");
    }
}

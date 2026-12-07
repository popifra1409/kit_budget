<?php

namespace App\Console\Commands;

use App\Models\Budget;
use App\Services\Budget\ConcordanceAeCpService;
use App\Services\StatistiquesBudgetaires;
use Illuminate\Console\Command;

/**
 * Diagnostic de concordance AE des tâches porteuses ↔ dotations des lignes budgétaires. Lecture seule.
 *
 * Règle #159 : la ligne d'imputation vaut Σ AE des tâches qui pointent sur le même compte. Ce rapport
 * constate, il n'écrit rien — c'est `budget:aligner-lignes` qui réaligne, et qui nomme ce qui l'en empêche.
 *
 *   php artisan budget:concordance              → budget actif, synthèse + comptes en écart
 *   php artisan budget:concordance --tous       → tous les comptes, y compris concordants
 *   php artisan budget:concordance --budget=3   → un autre budget
 */
class ConcordanceAeCpCommand extends Command
{
    protected $signature = 'budget:concordance {--budget= : Identifiant du budget (par défaut : budget actif)} {--tous : Afficher aussi les comptes concordants}';

    protected $description = 'Concordance entre les AE des tâches porteuses et les dotations des lignes budgétaires';

    public function handle(ConcordanceAeCpService $service): int
    {
        $budget = $this->option('budget')
            ? Budget::withoutGlobalScope('exercice')->find($this->option('budget'))
            : (StatistiquesBudgetaires::getVueEnsemble()['budget'] ?? null);

        if (!$budget) {
            $this->error('Budget introuvable.');
            return self::FAILURE;
        }

        $analyse = $service->analyser($budget);
        $s = $service->synthese($analyse);
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');

        $this->info("Budget {$budget->code} — {$budget->libelle} (exercice {$budget->exercice}) — statut « {$budget->statut} »");
        $this->table(['Indicateur', 'Valeur'], [
            ['Comptes examinés', $s['comptes']],
            ['✅ Concordants (Σ AE des tâches = dotation initiale)', $s['concordants']],
            ['❌ En écart', $s['ecarts']],
            ['⚠️ Lignes sans tâche (crédits non programmés)', $s['sans_tache']],
            ['⚠️ Tâches sans ligne budgétaire', $s['sans_ligne']],
            ['Comptes portés par plusieurs tâches', $s['multi_taches']],
            ['Comptes où collectif/virement a bougé la dotation', $s['surcredits']],
            ['Comptes pluriannuels (Σ AE ≠ Σ CP)', $s['pluriannuels']],
            ['Total dotations initiales', $f($s['total_dotation'])],
            ['Total dotations actualisées', $f($s['total_actualisee'])],
            ['Total AE des tâches', $f($s['total_ae'])],
            ['Total CP des tâches', $f($s['total_cp'])],
            ['Écart global Σ AE − dotation initiale', $f($s['total_ae'] - $s['total_dotation'])],
            ['Écart global Σ AE − dotation actualisée', $f($s['total_ae'] - $s['total_actualisee'])],
        ]);

        $lignes = $this->option('tous') ? $analyse : $analyse->where('statut', '!=', 'concordant');

        $this->table(
            ['Compte', 'Statut', 'Dotation init.', 'Dotation act.', 'Σ AE tâches', 'Σ CP tâches', 'Écart (init.)', 'Nb tâches'],
            $lignes->map(fn($l) => [
                $l['code'],
                $l['statut'] . ($l['surcredit'] ? ' +collectif' : ''),
                $f($l['dotation_initiale']),
                $f($l['dotation_actualisee']),
                $f($l['ae_taches']) . ($l['ae_differe_cp'] ? ' *' : ''),
                $f($l['cp_taches']),
                $f($l['ecart_initiale']),
                $l['nb_sous_taches'],
            ])->values()->all()
        );

        $this->line('* Σ AE ≠ Σ CP sur ce compte : normal pour une opération pluriannuelle (#159 ②) — la ligne suit les AE.');
        $this->line('+collectif : la dotation actualisée diffère de l\'initiale ; le reliquat Σ AE − actualisée se lit, il ne se rattrape plus que par collectif.');

        return self::SUCCESS;
    }
}

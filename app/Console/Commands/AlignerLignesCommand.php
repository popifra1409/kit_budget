<?php

namespace App\Console\Commands;

use App\Models\Budget;
use App\Services\Budget\ConcordanceLigneService;
use App\Services\StatistiquesBudgetaires;
use Illuminate\Console\Command;

/**
 * #159 — l'inverse de l'ancien rattrapage : c'est la LIGNE qui suit les TÂCHES, par CODE de compte.
 * `budget_initial` reçoit Σ AE des tâches porteuses ; les tâches ne sont pas touchées.
 *
 *   php artisan budget:aligner-lignes                    → budget actif, SIMULATION
 *   php artisan budget:aligner-lignes --compte=221000    → un seul compte
 *   php artisan budget:aligner-lignes --tous             → afficher aussi les comptes conformes
 *   php artisan budget:aligner-lignes --budget=3 --appliquer
 *
 * Le sens ancien (`budget:synchroniser-taches`) écrasait la programmation chaque nuit : il est
 * supprimé. Ici, hors `elaboration`, aucune ligne ne bouge — le rapport nomme alors l'écart
 * (`budget_verrouille`) au lieu de le résorber, et c'est ce qui protège le budget voté.
 */
class AlignerLignesCommand extends Command
{
    protected $signature = 'budget:aligner-lignes
                            {--budget= : Identifiant du budget (par défaut : budget actif)}
                            {--compte= : Un seul code de compte}
                            {--tous : Afficher aussi les comptes conformes}
                            {--appliquer : Enregistrer (sinon simulation)}
                            {--force : Sans confirmation (tâche planifiée)}';

    protected $description = 'Réaligne les dotations des lignes budgétaires sur la somme des AE des tâches de la programmation';

    public function handle(ConcordanceLigneService $service): int
    {
        $budget = $this->option('budget')
            ? Budget::withoutGlobalScope('exercice')->find($this->option('budget'))
            : (StatistiquesBudgetaires::getVueEnsemble()['budget'] ?? null);

        if (!$budget) {
            $this->error('Budget introuvable.');

            return self::FAILURE;
        }

        $appliquer = (bool) $this->option('appliquer');
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');

        $this->info("Budget {$budget->code} — {$budget->libelle} (exercice {$budget->exercice}) — statut « {$budget->statut} »");
        $this->line(($appliquer ? 'CORRECTION' : 'SIMULATION')
            . ' — sens : la ligne reçoit Σ AE des tâches porteuses du même compte.');

        if (!in_array($budget->statut, ConcordanceLigneService::PORTES, true)) {
            $this->warn("Le budget n'est pas en élaboration : la dotation a été votée, "
                . 'aucune ligne ne sera écrite — ce rapport nomme les écarts.' . ($appliquer ? ' (--appliquer sans effet)' : ''));
        }

        if ($appliquer && in_array($budget->statut, ConcordanceLigneService::PORTES, true)
            && !$this->option('force')
            && !$this->confirm('Une sauvegarde complète de la base a-t-elle été faite ?', false)) {
            return self::FAILURE;
        }

        $rapports = $this->option('compte')
            ? [$service->alignerCompte($budget, trim((string) $this->option('compte')), $appliquer, 'commande')]
            : $service->alignerBudget($budget, $appliquer, 'commande')['comptes'];

        $lignes = collect($rapports)->reject(fn($r) => $r['lignes'] === 0);
        $totaux = [
            'comptes' => $lignes->count(),
            'ecrites' => $lignes->sum(fn($r) => count($r['ecrites'])),
            'refusees' => $lignes->sum(fn($r) => count($r['refusees'])),
            'conformes' => $lignes->sum('conformes'),
            'delta' => $lignes->sum(fn($r) => array_sum(array_map(
                fn($e) => (float) $e['apres'] - (float) $e['avant'], $r['ecrites']
            ))),
        ];

        $this->table(['Indicateur', 'Valeur'], [
            ['Comptes portant une ligne', $totaux['comptes']],
            ['Comptes conformes (dotation = Σ AE)', $totaux['conformes']],
            [(($appliquer ? 'Lignes écrites' : 'Lignes à écrire')) , $totaux['ecrites']],
            ['Lignes refusées (motif nommé)', $totaux['refusees']],
            ['Mouvement total de la dotation', $f($totaux['delta'])],
        ]);

        $visible = $this->option('tous')
            ? $lignes
            : $lignes->reject(fn($r) => $r['ecrites'] === [] && $r['refusees'] === []);

        $this->table(
            ['Compte', 'Nb tâches', 'Σ AE tâches', 'Σ CP tâches', 'Dotation init.', 'Écart', 'Issue'],
            $visible->map(function ($r) use ($f) {
                $issue = $r['refusees'][0]['refus'] ?? ($r['ecrites'] !== []
                    ? ($r['ecrites'][0]['simulation'] ? 'à écrire' : 'écrite')
                    : 'conforme');

                return [
                    $r['code'], $r['porteuses'], $f($r['ae']), $f($r['cp']),
                    $f($this->dotationInitiale($r)), $f($r['attendu'] - $this->dotationInitiale($r)), $issue,
                ];
            })->values()->all()
        );

        if ($totaux['refusees'] > 0) {
            $this->table(
                ['Compte', 'Refus', 'Dotation', 'Attendu', 'Motif'],
                collect($rapports)->flatMap(fn($r) => array_map(
                    fn($x) => [$x['code'], $x['refus'], $f($x['avant']), $f($x['attendu']), $x['motif']],
                    $r['refusees']
                ))->all()
            );
        }

        $sansLigne = collect($rapports)->filter(fn($r) => $r['lignes'] === 0 && abs($r['ae']) >= ConcordanceLigneService::TOLERANCE);
        if ($sansLigne->isNotEmpty()) {
            $this->warn('Comptes programmés sans ligne d\'imputation (' . $sansLigne->count() . ') : '
                . $sansLigne->map(fn($r) => "{$r['code']} (Σ AE " . $f($r['ae']) . ')')->implode(', '));
            $this->line('→ créer la ligne, ou retirer le compte de la tâche : la règle ne crée jamais un crédit.');
        }

        $this->line($appliquer
            ? '✅ Dotations mises à jour (tracé au journal d\'audit, action « concordance_ligne »).'
            : 'Simulation : relancez avec --appliquer pour écrire les dotations.');

        return self::SUCCESS;
    }

    /** Somme des dotations initiales du compte — une seule ligne en pratique (interdireDoublonDeCode). */
    protected function dotationInitiale(array $r): float
    {
        return (float) ($r['dotations'] ?? 0);
    }
}

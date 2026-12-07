<?php

namespace App\Console\Commands;

use App\Models\Budget;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use App\Services\Budget\ConcordanceLigneService;
use Database\Seeders\Previsions2027ClasseurSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * #159 ①.5c — marquer les lignes dont la dotation vient du document d'arbitrage.
 *
 * `budget:aligner-lignes` refuse désormais d'écrire une ligne marquée (`ligne_documentee`) tant que la
 * case « écraser » n'est pas cochée. Mais le portage du classeur n'imprimait AUCUNE marque durable — il
 * écrivait `$ligne->{$colonne} = $montant` et rien d'autre : les lignes déjà en base seraient donc
 * restées sans protection, et le bouton aurait écrasé les 13 imputations mesurées à 467 000 000 F.
 *
 *   php artisan budget:marquer-lignes-document              → SIMULATION
 *   php artisan budget:marquer-lignes-document --appliquer  → écrire la marque
 *   php artisan budget:marquer-lignes-document --budget=303 --exercice=2027
 *
 * Cette commande n'écrit QUE le drapeau : aucun montant ne bouge, aucun montant n'est recopié depuis le
 * fichier. Marquer est réversible (`--demarquer`), pas écraser un arbitrage.
 *
 * La marque est posée quand le montant DU DOCUMENT est celui que la ligne tient aujourd'hui. Un code
 * chiffré au document mais porté ailleurs à la base n'est PAS marqué : ce n'est plus le chiffre du
 * document qu'on protégerait, et le dire serait faire croire à l'opérateur que la ligne est figée.
 *
 * Seuls les budgets en élaboration sont traités — hors de là, la concordance n'écrit plus rien, donc il
 * n'y a rien à protéger (`ConcordanceLigneService::PORTES`).
 */
class MarquerLignesDocumentCommand extends Command
{
    protected $signature = 'budget:marquer-lignes-document
                            {--budget= : Identifiant du budget (par défaut : tous ceux en élaboration)}
                            {--exercice= : Année de l\'exercice, pour restreindre}
                            {--appliquer : Écrire les marques (sinon simulation)}
                            {--demarquer : Retirer les marques au lieu d\'en poser}';

    protected $description = 'Marque (ou retire) l\'origine « document d\'arbitrage » des lignes dont la dotation est le montant chiffré au classeur';

    public function handle(): int
    {
        // Parcs au schéma en retard : un `where('est_issue_document', …)` sur une colonne absente aborte
        // toute la transaction Postgres (25P02). Le dire vaut mieux qu'un SQLSTATE brut.
        if (! Schema::hasColumn('lignes_budgetaires', 'est_issue_document')) {
            $this->error('Colonne `lignes_budgetaires.est_issue_document` absente : lancez `php artisan migrate --force`'
                . ' (migration 2026_12_07_000001_marque_document_ligne) avant de marquer.');

            return self::FAILURE;
        }

        $payload = Previsions2027ClasseurSeeder::previsions('depense');
        $appliquer = (bool) $this->option('appliquer');
        $demarquer = (bool) $this->option('demarquer');
        $f = fn($v) => number_format((float) $v, 0, ',', ' ');

        $this->line(($appliquer ? 'ÉCRITURE' : 'SIMULATION') . ($demarquer ? ' — RETRAIT des marques' : ' — POSE des marques')
            . ' —origine `est_issue_document` sur ' . count($payload) . ' imputations du classeur (dépenses).');

        $budgets = $this->budgets();
        if ($budgets->isEmpty()) {
            $this->warn('Aucun budget en élaboration' . ($this->option('budget') ? " (budget #{$this->option('budget')})" : '')
                . ' : rien à marquer. Un budget adopté ou clos n\'a pas besoin de cette protection — la concordance n\'y écrit déjà plus.');

            return self::SUCCESS;
        }

        $totaux = ['marquees' => 0, 'deja' => 0, 'ailleurs' => [], 'sans_ligne' => [], 'ambigues' => [], 'retirees' => 0];

        foreach ($budgets as $budget) {
            $annee = Exercice::withoutGlobalScopes()->whereKey($budget->exercice_id)->value('annee');
            $this->info("Budget #{$budget->id} {$budget->code} / $annee — statut « {$budget->statut} »");

            $parCode = LigneBudgetaire::withoutGlobalScope('exercice')
                ->whereNull('deleted_at')
                ->where('budget_id', $budget->id)
                ->with('nomenclature')
                ->orderBy('id')
                ->get()
                ->groupBy(fn(LigneBudgetaire $l) => trim((string) $l->nomenclature?->code));

            if ($demarquer) {
                $marquees = $parCode->filter(fn($les, $c) => $c !== '')->collapse()
                    ->filter(fn(LigneBudgetaire $l) => (bool) $l->est_issue_document);

                foreach ($marquees as $l) {
                    if ($appliquer) {
                        $l->est_issue_document = false;
                        $l->saveQuietly();
                    }
                    $totaux['retirees']++;
                }

                $this->line('  · ' . $marquees->count() . ' ligne(s) marquée(s) dans ce budget'
                    . ($marquees->isNotEmpty() ? ' : ' . $marquees->map(fn($l) => $l->nomenclature?->code)->take(12)->implode(', ') : '')
                    . ($marquees->count() > 12 ? ' …' : ''));

                continue;
            }

            foreach ($payload as $code => $valeur) {
                if ($valeur === null) {
                    continue;   // case vide au document : la ligne est retombée sur sa dotation, rien d'arbitré à protéger
                }

                $les = $parCode->get($code, collect());
                if ($les->isEmpty()) {
                    $totaux['sans_ligne'][] = "$code (" . $f($valeur) . ' F chiffrés, aucune ligne)';
                    continue;
                }
                if ($les->count() > 1) {
                    $totaux['ambigues'][] = "$code (" . $les->count() . ' lignes, laquelle marquer ?)';
                    continue;
                }

                $ligne = $les->first();
                $montant = round((float) $valeur, 2);

                if (abs((float) $ligne->budget_initial - $montant) >= ConcordanceLigneService::TOLERANCE) {
                    $totaux['ailleurs'][] = "$code : document " . $f($montant) . ' F, ligne '
                        . $f($ligne->budget_initial) . " F (#{$ligne->id})";
                    continue;
                }

                if ((bool) $ligne->est_issue_document) {
                    $totaux['deja']++;
                    continue;
                }

                if ($appliquer) {
                    // `saveQuietly` : le hook `LigneBudgetaire::saving` recalcule `budget_rectifie`. Poser
                    // une marque ne doit déplacer aucun montant — la commande n'a pas d'effet de bord.
                    $ligne->est_issue_document = true;
                    $ligne->saveQuietly();
                }
                $totaux['marquees']++;
            }
        }

        $this->table(['Indicateur', 'Valeur'], [
            ['Budgets examinés', $budgets->count()],
            [($appliquer ? ($demarquer ? 'Marques retirées' : 'Lignes marquées')
                : ($demarquer ? 'Marques à retirer' : 'Lignes à marquer')),
                $totaux[$demarquer ? 'retirees' : 'marquees']],
            ['Déjà marquées', $demarquer ? '—' : $totaux['deja']],
            ['Chiffrées au document, montant différent ailleurs', count($totaux['ailleurs'])],
            ['Chiffrées au document, sans ligne', count($totaux['sans_ligne'])],
            ['Portées par plusieurs lignes', count($totaux['ambigues'])],
        ]);

        foreach (['ailleurs' => 'le montant du document n\'est PAS sur la ligne : non marquée (le chiffre a été repris depuis)',
            'sans_ligne' => 'chiffrées au document sans ligne d\'imputation : rien à marquer',
            'ambigues' => 'portées par plusieurs lignes : aucune marquée, trancher le doublon d\'abord'] as $cle => $titre) {
            if ($totaux[$cle] === []) {
                continue;
            }
            $this->warn('  ⚠ ' . count($totaux[$cle]) . " — $titre");
            foreach (array_slice($totaux[$cle], 0, 12) as $d) {
                $this->line("     • $d");
            }
            if (count($totaux[$cle]) > 12) {
                $this->line('     • … et ' . (count($totaux[$cle]) - 12) . ' autre(s)');
            }
        }

        $this->line($appliquer
            ? '✅ Marques écrites. `php artisan view:clear` si les écrans de ligne gardent un cache.'
            : 'Simulation : relancez avec --appliquer pour écrire la marque (aucun montant n\'est touché).');

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, Budget> */
    protected function budgets()
    {
        return Budget::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->when($this->option('budget'), fn($q) => $q->whereKey((int) $this->option('budget')))
            ->when($this->option('exercice'), function ($q) {
                $ids = Exercice::withoutGlobalScopes()
                    ->where('annee', (int) $this->option('exercice'))
                    ->pluck('id');
                $q->whereIn('exercice_id', $ids);
            })
            ->whereIn('statut', ConcordanceLigneService::PORTES)
            ->orderBy('exercice_id')
            ->orderBy('id')
            ->get();
    }
}

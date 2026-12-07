<?php
// app/Services/Budget/ConcordanceAeCpService.php

namespace App\Services\Budget;

use App\Models\Budget;
use App\Models\LigneBudgetaire;
use App\Models\Tache;
use Illuminate\Support\Collection;

/**
 * Concordance entre la programmation (AE/CP des tâches porteuses) et le budget (dotation des lignes).
 * Règle #159 : pour chaque compte, Σ AE des tâches porteuses = DOTATION INITIALE de la ligne — c'est la
 * ligne qui suit les tâches, par `ConcordanceLigneService`. Le rapprochement se fait par CODE de compte
 * (robuste à la reconduction de la nomenclature, #137).
 *
 * Statuts :
 *  - concordant : |Σ AE − dotation initiale| < 1 FCFA ;
 *  - ecart      : les deux ne se rejoignent pas — `php artisan budget:aligner-lignes` dit qui les sépare
 *                 (budget voté, ligne issue d'un collectif, ligne engagée plus haut que la programmation) ;
 *  - sans_tache : ligne budgétaire sans aucune tâche (crédit ouvert hors programmation) ;
 *  - sans_ligne : tâches dont le compte n'a pas de ligne dans ce budget.
 *
 * Deux axes restent affichés sans changer le statut, parce qu'ils sont normaux :
 *  - `ae_differe_cp` : une opération pluriannuelle a des AE ≠ CP (#159 ②) ;
 *  - `surcredit` : la dotation ACTUALISÉE s'est écartée de l'initiale (collectif ou virement) — l'écart
 *    entre Σ AE et la dotation actualisée est le reliquat que la règle ne peut plus résorber, il se lit.
 */
class ConcordanceAeCpService
{
    public function analyser(Budget $budget): Collection
    {
        $lignes = LigneBudgetaire::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->where('budget_id', $budget->id)
            ->with('nomenclature')
            ->get()
            ->keyBy(fn($l) => trim((string) $l->nomenclature?->code));

        $sousTaches = Tache::withoutGlobalScope('exercice')
            ->where('exercice_id', $budget->exercice_id)
            ->porteusesBudget()   // ✅ sous-tâches + tâches liées directement
            ->whereNotNull('nomenclature_id')
            ->with('nomenclature')
            ->get()
            ->groupBy(fn($t) => trim((string) $t->nomenclature?->code));

        $codes = $lignes->keys()->merge($sousTaches->keys())->filter()->unique()->sort()->values();

        return $codes->map(function ($code) use ($lignes, $sousTaches) {
            $ligne = $lignes->get($code);
            $taches = $sousTaches->get($code, collect());

            $initiale = (float) ($ligne?->budget_initial ?? 0);
            $actualisee = $ligne ? (float) $ligne->getBudgetRectifieReel() : 0.0;
            $ae = (float) $taches->sum('ae');
            $cp = (float) $taches->sum('cp');

            $statut = match (true) {
                !$ligne                         => 'sans_ligne',
                $taches->isEmpty()              => 'sans_tache',
                abs($ae - $initiale) < 1        => 'concordant',
                default                         => 'ecart',
            };

            return [
                'code'              => $code,
                'libelle'           => $ligne?->nomenclature?->libelle ?? $taches->first()?->nomenclature?->libelle,
                'ligne_id'          => $ligne?->id,
                'dotation_initiale' => $initiale,
                'dotation_actualisee' => $actualisee,
                'ae_taches'         => $ae,
                'cp_taches'         => $cp,
                'nb_sous_taches'    => $taches->count(),
                'sous_taches'       => $taches->map(fn($t) => "{$t->code} (AE " . number_format((float) $t->ae, 0, ',', ' ') . ')')->implode(', '),
                // L'axe de la règle #159 : la ligne doit les AE des tâches.
                'ecart_initiale'    => round($ae - $initiale, 2),
                // L'axe du reliquat : ce que collectif et virements ont mis entre la ligne et la programmation.
                'ecart_actualisee'  => round($ae - $actualisee, 2),
                'surcredit'         => $ligne !== null && abs($actualisee - $initiale) >= 1,
                'ae_differe_cp'     => abs($ae - $cp) >= 1,
                'statut'            => $statut,
            ];
        });
    }

    public function synthese(Collection $analyse): array
    {
        return [
            'comptes'           => $analyse->count(),
            'concordants'       => $analyse->where('statut', 'concordant')->count(),
            'ecarts'            => $analyse->where('statut', 'ecart')->count(),
            'sans_tache'        => $analyse->where('statut', 'sans_tache')->count(),
            'sans_ligne'        => $analyse->where('statut', 'sans_ligne')->count(),
            'multi_taches'      => $analyse->where('nb_sous_taches', '>', 1)->count(),
            'surcredits'        => $analyse->where('surcredit', true)->count(),
            'pluriannuels'      => $analyse->where('ae_differe_cp', true)->count(),
            'total_dotation'    => (float) $analyse->sum('dotation_initiale'),
            'total_actualisee'  => (float) $analyse->sum('dotation_actualisee'),
            'total_ae'          => (float) $analyse->sum('ae_taches'),
            'total_cp'          => (float) $analyse->sum('cp_taches'),
        ];
    }
}

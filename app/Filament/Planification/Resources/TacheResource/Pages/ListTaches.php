<?php

namespace App\Filament\Planification\Resources\TacheResource\Pages;

use App\Filament\Planification\Resources\TacheResource;
use App\Models\Budget;
use App\Models\Exercice;
use App\Services\Budget\ConcordanceLigneService;
use Filament\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class ListTaches extends ListRecords
{
    protected static string $resource = TacheResource::class;

    /** @var array<string,string> aperçus mémoïsés, clé « exercice:écraser » — le modal rend deux champs */
    protected array $apercus = [];

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Nouvelle Tache')
                ->icon('heroicon-o-plus'),

            /**
             * #159 ⑤ — « le bouton sur l'ensemble des tâches ». La fiche des prévisions ne traitait qu'UN
             * budget à la fois : ici le geste part de la programmation, donc de l'EXERCICE, et aligne tous
             * les classeurs de l'année. Un agent qui vient de renseigner ses AE ne doit pas avoir à
             * connaître l'identifiant du budget pour les faire exister en dotation.
             *
             * Le modal est l'aperçu vivant du bouton de `EditBudget` (même service, même gabarit), répété
             * par budget : un exercice peut porter plusieurs classeurs, et la règle par compte est la même.
             */
            Actions\Action::make('appliquer_programmation')
                ->label('Appliquer la programmation')
                ->icon('heroicon-o-calculator')
                ->color('warning')
                ->outlined()
                ->tooltip('Écrire sur chaque ligne d\'imputation de l\'exercice la somme des AE des tâches de son compte')
                ->visible(fn (): bool => (bool) (auth()->user()?->can('update_budget')))
                ->modalHeading('Appliquer la programmation aux lignes d\'imputation — tout l\'exercice')
                ->modalDescription('La dotation de chaque ligne devient la somme des AE des tâches qui portent son '
                    . 'compte, dans chaque budget de l\'exercice choisi. Les tâches ne sont jamais touchées, '
                    . 'aucune ligne n\'est créée ni supprimée, et rien n\'est écrit avant votre validation.')
                ->modalSubmitActionLabel('Écrire les dotations')
                ->modalCancelActionLabel('Annuler')
                ->modalWidth('5xl')
                ->form([
                    Select::make('exercice_id')
                        ->label('Exercice des tâches à appliquer')
                        ->options(fn (): array => $this->exercicesPorteurs())
                        ->default(fn (): ?int => $this->exerciceParDefaut())
                        ->required()
                        ->live(),

                    Checkbox::make('ecraser_document')
                        ->label('Écraser aussi les lignes dont le montant vient du document d\'arbitrage')
                        ->helperText('Ces dotations ont été chiffrées à la main au classeur : sans cette case, '
                            . 'la concordance les refuse et les nomme.')
                        ->live(),

                    Placeholder::make('apercu')
                        ->label('Aperçu — rien n\'est écrit tant que vous ne validez pas')
                        ->columnSpanFull()
                        ->content(fn (Get $get): HtmlString => new HtmlString($this->apercuExercice(
                            (int) ($get('exercice_id') ?: $this->exerciceParDefaut()),
                            (bool) $get('ecraser_document'),
                        ))),
                ])
                ->action(function (array $data): void {
                    $this->appliquerExercice(
                        (int) ($data['exercice_id'] ?? 0) ?: (int) $this->exerciceParDefaut(),
                        (bool) ($data['ecraser_document'] ?? false),
                    );
                }),
        ];
    }

    /** Les exercices qui portent des tâches — c'est la programmation qui demande le geste, pas le classeur. */
    public function exercicesPorteurs(): array
    {
        $ids = DB::table('taches')->whereNull('deleted_at')->whereNotNull('exercice_id')
            ->distinct()->pluck('exercice_id')->all();

        return Exercice::query()->whereIn('id', $ids)
            ->orderByDesc('annee')
            ->get()
            ->mapWithKeys(fn(Exercice $e) => [
                (int) $e->id => $e->annee . ($e->libelle ? ' — ' . $e->libelle : ''),
            ])->all();
    }

    /** La couronne si elle a des tâches, sinon l'année la plus récente qui en porte. */
    public function exerciceParDefaut(): ?int
    {
        $porteurs = array_keys($this->exercicesPorteurs());
        if ($porteurs === []) {
            return null;
        }

        $couronne = Exercice::query()->where('actif', true)->value('id');

        return in_array((int) $couronne, array_map('intval', $porteurs), true) ? (int) $couronne : (int) $porteurs[0];
    }

    /** @return \Illuminate\Support\Collection<int, Budget> tous les classeurs vivants de l'exercice */
    public function budgetsDe(?int $exerciceId): \Illuminate\Support\Collection
    {
        if (! $exerciceId) {
            return collect();
        }

        return Budget::withoutGlobalScope('exercice')
            ->whereNull('deleted_at')
            ->where('exercice_id', $exerciceId)
            ->orderBy('id')
            ->get();
    }

    /**
     * L'aperçu complet de l'exercice : un bloc par budget, sur le gabarit de la fiche des prévisions,
     * précédé du nom de l'année et suivi de ce que l'exercice réclame sans que rien ne l'écrive.
     */
    public function apercuExercice(?int $exerciceId, bool $ecraser): string
    {
        $cle = "$exerciceId:" . (int) $ecraser;
        if (isset($this->apercus[$cle])) {
            return $this->apercus[$cle];
        }

        $f = fn($v) => number_format((float) $v, 0, ',', ' ');
        $exercice = $exerciceId ? Exercice::find($exerciceId) : null;
        $budgets = $this->budgetsDe($exerciceId);
        $svc = app(ConcordanceLigneService::class);

        $tete = '<div class="text-sm leading-relaxed"><p class="font-semibold">Exercice '
            . ($exercice ? $exercice->annee : '—') . ' · ' . $budgets->count() . ' classeur(s) de dépenses</p>';

        if ($budgets->isEmpty()) {
            return $this->apercus[$cle] = $tete
                . '<div class="mt-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 '
                . 'dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-400">'
                . 'Aucun budget sur cet exercice : la programmation n\'a nulle part où écrire. Créez le budget '
                . 'de l\'année (module Budget & crédits) avant d\'appliquer la programmation.</div></div>';
        }

        $html = $tete;
        foreach ($budgets as $budget) {
            $rapport = $svc->alignerBudget($budget, false, 'apercu', $ecraser);
            $lignes = $svc->lignesApercu($rapport, $ecraser);

            $html .= '<h3 class="mt-4 border-b border-gray-300 pb-1 text-sm font-semibold dark:border-gray-700">'
                . 'Budget #' . $budget->id . ' ' . htmlspecialchars((string) trim((string) $budget->code), ENT_QUOTES)
                . ' — statut « ' . htmlspecialchars((string) $budget->statut, ENT_QUOTES) . ' » · '
                . $rapport['conformes'] . ' compte(s) conforme(s), ' . $rapport['ecrites'] . ' à écrire, '
                . $rapport['refusees'] . ' refus</h3>';
            $html .= view('filament.modals.appliquer-programmation', compact('rapport', 'lignes', 'ecraser', 'budget'))->render();
        }

        return $this->apercus[$cle] = $html . '</div>';
    }

    /** L'écriture, budget par budget, avec un compte rendu qui nomme ce qui n'a pas pu être écrit. */
    public function appliquerExercice(?int $exerciceId, bool $forcer): void
    {
        $svc = app(ConcordanceLigneService::class);
        $exercice = $exerciceId ? Exercice::find($exerciceId) : null;
        $budgets = $this->budgetsDe($exerciceId);
        $annee = $exercice ? $exercice->annee : '—';

        $this->apercus = [];

        if ($budgets->isEmpty()) {
            Notification::make()
                ->title('Rien à écrire : aucun budget pour ' . $annee)
                ->danger()->persistent()
                ->body('Les tâches de cet exercice portent des AE, mais l\'exercice n\'a aucun classeur de '
                    . 'dépenses : la concordance ne crée jamais un budget. Créez-le (module Budget & crédits), '
                    . 'puis rejouez le geste.')
                ->send();

            return;
        }

        $f = fn($v) => number_format((float) $v, 0, ',', ' ');
        $ecrites = 0; $refusees = 0; $mouvement = 0.0; $detail = [];

        foreach ($budgets as $budget) {
            $r = $svc->alignerBudget($budget, true, 'écran tâches', $forcer);

            $mouvement += array_sum(array_map(
                fn($c) => array_sum(array_map(fn($e) => (float) $e['apres'] - (float) $e['avant'], $c['ecrites'])),
                $r['comptes']
            ));
            $ecrites += $r['ecrites'];
            $refusees += $r['refusees'];

            $refus = collect($r['comptes'])
                ->flatMap(fn($c) => array_map(fn($x) => $x['refus'], $c['refusees']))
                ->countBy()->sortDesc()
                ->map(fn($n, $refus) => "$n × $refus")->implode(', ');

            $detail[] = trim((string) $budget->code) . " (#$budget->id, {$r['statut']}) : "
                . "{$r['conformes']} conforme(s), {$r['ecrites']} écrite(s)"
                . ($refus !== '' ? ", refusés $refus" : '')
                . (count($r['codes_sans_ligne']) > 0
                    ? ', ' . count($r['codes_sans_ligne']) . ' compte(s) programmé(s) sans ligne ('
                        . implode(', ', array_slice($r['codes_sans_ligne'], 0, 6))
                        . (count($r['codes_sans_ligne']) > 6 ? ' …' : '') . ')'
                    : '')
                . '.';
        }

        $corps = "Exercice $annee — " . $budgets->count() . ' classeur(s) : ' . $ecrites . ' ligne(s) écrite(s) sur Σ AE '
            . 'des tâches, mouvement ' . ($mouvement >= 0 ? '+' : '−') . $f(abs($mouvement)) . ' F.'
            . ($refusees > 0 ? ' ' . $refusees . ' ligne(s) non écrite(s) — la règle ne descend jamais une dotation '
                . 'sous son engagé, n\'écrase pas un crédit voté ni une ligne d\'un collectif.' : '')
            . ' ' . implode(' ', $detail);

        $n = Notification::make()->title($ecrites > 0
            ? $ecrites . ' ligne(s) mise(s) à jour sur Σ AE des tâches'
            : 'Aucune dotation écrite');

        if ($ecrites === 0 || $refusees > 0) {
            $n->warning();
        } else {
            $n->success();
        }

        $n->persistent()->body($corps)->send();
    }
}

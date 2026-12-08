{{-- resources/views/filament/modals/appliquer-programmation.blade.php --}}
{{-- Aperçu LIVE de ce que le bouton écrirait : $lignes vient de la simulation (forcer = la case). --}}
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
    // #159 ⑤ — le MÊME gabarit sert à l'écran qui écrit (liste des tâches) et à la fiche des prévisions
    // qui ne fait plus que lire. Sans ce drapeau, la fiche en lecture dirait « cochez la case » d'une
    // case qui n'existe plus devant elle.
    $peut_ecrire = $peut_ecrire ?? true;
    $ecritES = array_values(array_filter($lignes, fn ($l) => in_array($l['sort'], ['à écrire', 'document écrasé'], true)));
    // Une ligne du document change de `sort` dès que la case est cochée : la compter sur le seul mot
    // « protégée » rendait la branche « La case est cochée » inaccessible — l'avertissement le plus grave
    // du modal ne se serait jamais joué (repéré par E11, #159 ①.5c).
    $protegees = array_values(array_filter($lignes,
        fn ($l) => in_array($l['sort'], ['protégée (montant du document)', 'document écrasé'], true)));
    $refusees = array_values(array_filter($lignes, fn ($l) => str_starts_with($l['sort'], 'refusée')));
    $mouvement = array_sum(array_map(fn ($l) => $l['ecart'], $ecritES));
    $montre = array_slice($lignes, 0, 40);
    $hors_porte = ! in_array($budget->statut, \App\Services\Budget\ConcordanceLigneService::PORTES, true);
@endphp

<div class="text-sm leading-relaxed">
    @if ($hors_porte)
        <div class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-400">
            Le budget est « <strong>{{ $budget->statut }}</strong> » : sa dotation a été votée.
            <strong>Aucune ligne ne sera écrite</strong> — seul un collectif déplace un crédit voté.
            Fermez, puis passez par un collectif budgétaire.
        </div>
    @endif

    <div class="my-3 flex flex-wrap gap-x-6 gap-y-1">
        <span>{{ $rapport['conformes'] }} compte(s) déjà conforme(s)</span>
        <span class="font-semibold">{{ count($ecritES) }} ligne(s) à écrire</span>
        <span>mouvement <span class="font-semibold tabular-nums">{{ $mouvement >= 0 ? '+' : '−' }}{{ $f(abs($mouvement)) }} F</span></span>
        @if (count($protegees) > 0)
            <span class="{{ $ecraser ? 'text-danger-600 dark:text-danger-400 font-semibold' : 'text-warning-600 dark:text-warning-400' }}">{{ count($protegees) }} ligne(s) du document {{ $ecraser ? 'écrasée(s)' : 'protégée(s)' }}</span>
        @endif
        @if (count($refusees) > 0)
            <span>{{ count($refusees) }} autre(s) refus</span>
        @endif
    </div>

    @if (! $ecraser && count($protegees) > 0)
        <p class="mb-2 text-warning-700 dark:text-warning-400">
            Les lignes marquées « document » portent un montant chiffré à la main au classeur : la
            concordance le refuse. {{ $peut_ecrire ? 'Cochez la case pour' : 'La case « écraser » de l\'écran des tâches permet de' }}
            l'écraser, ou reprenez les tâches du compte —
            c'est la programmation qui doit rejoindre l'arbitrage, pas l'inverse.
        </p>
    @elseif ($ecraser && count($protegees) > 0)
        <p class="mb-2 text-danger-700 dark:text-danger-400">
            La case est cochée : {{ count($protegees) }} montant(s) arbitré(s) au document seront
            remplacés par la somme des AE des tâches et perdus.
        </p>
    @endif

    @if ($lignes === [])
        <p class="text-gray-600 dark:text-gray-400">
            Rien à écrire sur ce budget : soit la programmation est déjà conforme aux dotations, soit le
            budget ne porte aucune ligne rapprochée d'un compte de tâche.
        </p>
    @else
        <table class="w-full text-xs">
            <thead>
                <tr class="border-b border-gray-300 text-left uppercase tracking-wide text-gray-500 dark:border-gray-700">
                    <th class="py-1 pr-2">Compte</th>
                    <th class="py-1 pr-2">Ligne</th>
                    <th class="py-1 pr-2 text-right">Dotation actuelle</th>
                    <th class="py-1 pr-2 text-right">Σ AE des tâches</th>
                    <th class="py-1 pr-2 text-right">Écart</th>
                    <th class="py-1">Sort</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($montre as $l)
                    <tr class="border-b border-gray-200 dark:border-gray-700/60">
                        <td class="py-1 pr-2 font-mono">{{ $l['compte'] }}</td>
                        <td class="py-1 pr-2 text-gray-500">#{{ $l['ligne'] }}</td>
                        <td class="py-1 pr-2 text-right tabular-nums">{{ $f($l['dotation']) }}</td>
                        <td class="py-1 pr-2 text-right tabular-nums">{{ $f($l['attendu']) }}</td>
                        <td class="py-1 pr-2 text-right tabular-nums">
                            {{ $l['ecart'] != 0.0 ? ($l['ecart'] > 0 ? '+' : '−') . $f(abs($l['ecart'])) : '—' }}
                        </td>
                        <td class="py-1 {{ str_contains($l['sort'], 'document') ? 'text-danger-600 dark:text-danger-400 font-semibold' : ($l['sort'] === 'à écrire' ? 'text-success-600 dark:text-success-400' : 'text-gray-500') }}">
                            {{ $l['sort'] }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if (count($lignes) > count($montre))
            <p class="mt-1 text-xs text-gray-500">… et {{ count($lignes) - count($montre) }} autre(s) ligne(s) non affichée(s).</p>
        @endif
    @endif

    @if ($rapport['codes_sans_ligne'] !== [])
        <p class="mt-3 text-xs text-warning-700 dark:text-warning-400">
            {{ count($rapport['codes_sans_ligne']) }} compte(s) porté(s) par des tâches sans ligne
            d'imputation dans ce classeur : {{ implode(', ', array_slice($rapport['codes_sans_ligne'], 0, 12)) }}
            {{ count($rapport['codes_sans_ligne']) > 12 ? '…' : '' }} — la règle ne crée jamais un crédit,
            créez la ligne (ou retirez le compte de la tâche).
        </p>
    @endif

    @if (! $peut_ecrire)
        <p class="mt-3 rounded-lg border border-gray-300 p-2 text-xs text-gray-600 dark:border-gray-700 dark:text-gray-400">
            Cette fiche lit l'écart, elle ne l'écrit pas : la programmation part des tâches. Le geste
            « Appliquer la programmation » est sur la liste des tâches (module Planification), pour tout
            l'exercice.
        </p>
    @endif

    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
        Tâches jamais modifiées · lignes engagées jamais descendues sous leur engagé · lignes d'un
        collectif jamais réécrites. Écriture tracée au journal (action « concordance_ligne »).
    </p>
</div>

<x-filament-panels::page>
    <form wire:submit.prevent>
        {{ $this->form }}
    </form>

    @php
        $etat = $this->getRapportExercice();
        $rapport = $this->getRapport();
    @endphp

    @if ($etat || $rapport)
        {{-- Même structure que le PDF, habillée pour l'écran : une table par action, l'en-tête
             de l'action hors du tableau, l'activité en première colonne fusionnée à ses tâches.
             La version PDF se passe de rowspan (dompdf le coupe mal entre deux pages). --}}
        <style>
            .cadre-logique-etendu table { width: 100%; border-collapse: collapse; }
            .cadre-logique-etendu th, .cadre-logique-etendu td { border: 1px solid #999; padding: 4px; text-align: left; vertical-align: top; font-size: 11px; }
            .cadre-logique-etendu th { background-color: #e8e8e8; text-align: center; }
            .cadre-logique-etendu td.num { text-align: right; white-space: nowrap; }
            .cadre-logique-etendu .entete-action { background-color: #d8e4f0; border: 1px solid #999; padding: 8px; margin-top: 16px; }
            .cadre-logique-etendu .entete-action .titre { font-weight: 700; font-size: 12px; }
            .cadre-logique-etendu .entete-action .objectif, .cadre-logique-etendu .entete-action .description { font-style: italic; color: #555; }
            .cadre-logique-etendu .entete-action .totaux { font-weight: 600; }
            .cadre-logique-etendu td.activite { background-color: #efefef; }
            .cadre-logique-etendu td.activite .titre, .cadre-logique-etendu td.activite .totaux { font-weight: 600; }
            .cadre-logique-etendu .meta { color: #666; font-weight: 400; font-style: normal; }
            .cadre-logique-etendu tr.vide td { font-style: italic; color: #888; }
            .cadre-logique-etendu tr.detail td { background-color: #f7f7f7; font-size: 10px; }
            .cadre-logique-etendu tr.detail .legende { font-weight: 700; text-decoration: underline; }
            .cadre-logique-etendu tr.total td { font-weight: 700; background-color: #e8e8e8; }
            .cadre-logique-etendu .palier + .palier { padding-left: 10px; }
            .dark .cadre-logique-etendu th, .dark .cadre-logique-etendu td { border-color: #555; }
            .dark .cadre-logique-etendu { color: rgb(255 255 255 / .85); }
            .dark .cadre-logique-etendu th { background-color: #333; }
            .dark .cadre-logique-etendu .entete-action { background-color: #24344a; }
            .dark .cadre-logique-etendu td.activite { background-color: #2e2e2e; }
            .dark .cadre-logique-etendu .meta { color: #aaa; }
        </style>

        <div class="cadre-logique-etendu mt-6 space-y-4">
            @if ($etat)
                {{-- L'état entier rend des compteurs, pas des listes : c'est le nombre de lignes
                     concernées, additionné sur les sous-programmes. --}}
                @php $sansCompte = $etat->anomalies()['sans_budget']; $synthese = $etat->synthese(); @endphp
                <div class="fi-section rounded-xl bg-white p-4 text-sm dark:bg-gray-800">
                    <span class="font-semibold">{{ $etat->titre() }}</span>
                    — {{ $etat->rapports()->count() }} sous-programme(s)
                    · {{ $etat->nbLignes() }} ligne(s) de tâche
                    @if ($sansCompte > 0)
                        · {{ $sansCompte }} sans compte lié
                    @endif
                    · AE total {{ $etat->formatMontant($etat->totalAe()) }}
                    · CP total {{ $etat->formatMontant($etat->totalCp()) }}
                </div>

                <div class="fi-section rounded-xl bg-white p-4 text-sm dark:bg-gray-800">
                    <span class="font-semibold">Synthèse</span>
                    <table class="mt-2">
                        <thead>
                            <tr>
                                <th>Sous-programme</th>
                                <th>Libellé</th>
                                <th>Action(s)</th>
                                <th>Ligne(s) de tâche</th>
                                <th>Sans compte lié</th>
                                <th>AE (FCFA)</th>
                                <th>CP (FCFA)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($synthese as $ligne)
                                <tr>
                                    <td>{{ $ligne['code'] }}</td>
                                    <td>{{ $ligne['libelle'] }}@if ($ligne['vide']) <span class="meta">— aucune action rattachée pour cet exercice</span>@endif</td>
                                    <td class="num">{{ $ligne['actions'] }}</td>
                                    <td class="num">{{ $ligne['lignes'] }}</td>
                                    <td class="num">{{ $ligne['sans_compte'] }}</td>
                                    <td class="num">{{ number_format($ligne['ae'], 0, ',', ' ') }}</td>
                                    <td class="num">{{ number_format($ligne['cp'], 0, ',', ' ') }}</td>
                                </tr>
                            @endforeach
                            <tr class="total">
                                <td colspan="2">TOTAL de l'exercice {{ $etat->exercice->annee }}</td>
                                <td class="num">{{ $synthese->sum('actions') }}</td>
                                <td class="num">{{ $etat->nbLignes() }}</td>
                                <td class="num">{{ $sansCompte }}</td>
                                <td class="num">{{ number_format($etat->totalAe(), 0, ',', ' ') }}</td>
                                <td class="num">{{ number_format($etat->totalCp(), 0, ',', ' ') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                {{-- Chaque sous-programme est la section que rendrait son état seul. --}}
                @foreach ($etat->rapports() as $un)
                    @include('filament.planification.pages._cadre-logique-sous-programme', ['un' => $un])
                @endforeach
            @else
                @include('filament.planification.pages._cadre-logique-sous-programme', ['un' => $rapport])
            @endif
        </div>
    @endif
</x-filament-panels::page>

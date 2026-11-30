<x-filament-panels::page>
    <form wire:submit.prevent>
        {{ $this->form }}
    </form>

    @php
        $sp = $this->getSousProgramme();
        $activites = $this->getActivites();

        // `filter()` supprimait les indicateurs sans valeur renseignée : la liste se décalait par
        // rapport aux libellés de la colonne Indicateurs (le 0, lui, survit au cast `decimal:2`).
        // Chaque indicateur garde donc sa position, seule la valeur absente devient « — ».
        $rendColonnes = fn ($colonnes) => $colonnes->contains(fn ($v) => $v !== '—')
            ? $colonnes->implode(', ') : '—';
    @endphp

    @if ($sp)
        <div class="mt-6 fi-section rounded-xl bg-white p-6 dark:bg-gray-800 space-y-2">
            <div><span class="font-semibold">Sous-programme :</span> {{ $sp->libelle }}</div>
            <div><span class="font-semibold">Objectif du sous-programme :</span> {{ $sp->objectif ?? '—' }}</div>
            <div>
                <span class="font-semibold">Indicateur(s) du sous-programme :</span>
                {{ $sp->indicateurs->pluck('libelle')->implode(', ') ?: '—' }}
            </div>
        </div>

        <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm border">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="border p-2 text-left">Désignation</th>
                        <th class="border p-2 text-left">Objectif</th>
                        <th class="border p-2 text-left bg-teal-50 dark:bg-teal-900/20">Extrant(s)</th>
                        <th class="border p-2 text-left">Indicateurs</th>
                        <th class="border p-2">Baseline</th>
                        <th class="border p-2">Cible</th>
                        <th class="border p-2 text-left">Zone d'exécution</th>
                        <th class="border p-2 text-left">Responsable</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($activites as $act)
                        <tr>
                            @php
                                $baseline = $act->indicateurs->map(fn ($i) => $i->valeur_reference ?? '—');
                                $cible = $act->indicateurs->map(fn ($i) => $i->valeur_cible ?? '—');
                            @endphp
                            <td class="border p-2">{{ $act->libelle }}</td>
                            <td class="border p-2">{{ $act->objectif ?? '—' }}</td>
                            <td class="border p-2 bg-teal-50/50 dark:bg-teal-900/10">
                                @forelse ($act->extrants as $extrant)
                                    <div class="mb-1">
                                        {{ $extrant->libelle }}
                                        @if ($extrant->quantite_prevue)
                                            <span class="text-xs text-gray-500">
                                                ({{ $extrant->quantite_realisee ?? 0 }}/{{ $extrant->quantite_prevue }} {{ $extrant->unite_mesure }})
                                            </span>
                                        @endif
                                    </div>
                                @empty
                                    <span class="text-gray-400">—</span>
                                @endforelse
                            </td>
                            <td class="border p-2">{{ $act->indicateurs->pluck('libelle')->implode(', ') ?: '—' }}</td>
                            <td class="border p-2 text-center">{{ $rendColonnes($baseline) }}</td>
                            <td class="border p-2 text-center">{{ $rendColonnes($cible) }}</td>
                            <td class="border p-2">{{ $act->zone_execution ?? '—' }}</td>
                            <td class="border p-2">{{ $act->responsable?->nom_complet ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="border p-2 text-center text-gray-400">Aucune activité</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
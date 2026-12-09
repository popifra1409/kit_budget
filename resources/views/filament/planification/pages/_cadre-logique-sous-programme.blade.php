{{-- Section d'écran pour UN sous-programme : la même matière que son PDF, habillée pour l'écran.
     Entrée : $un (CadreLogiqueEtendu). Included par la fiche d'un sous-programme seul comme par
     l'état de tout l'exercice, pour que les deux écrans ne divergent jamais.
     Une table par action, l'en-tête de l'action hors du tableau, l'activité en première colonne
     fusionnée à ses tâches. La version PDF se passe de rowspan (dompdf le coupe mal entre deux
     pages). --}}
@php $anomalies = $un->anomalies(); @endphp

<div class="fi-section rounded-xl bg-white p-4 text-sm dark:bg-gray-800">
    <span class="font-semibold">{{ $un->titre() }}</span>
    — exercice {{ $un->exercice->annee }}
    · {{ count($un->lignes()) }} ligne(s) de tâche
    @if ($anomalies['sans_budget'] !== [])
        · {{ count($anomalies['sans_budget']) }} sans compte lié
    @endif
    · AE total {{ $un->formatMontant($un->totalAe()) }}
    · CP total {{ $un->formatMontant($un->totalCp()) }}
</div>

@if ($un->estVide())
    <p class="text-sm italic">Aucune action rattachée à ce sous-programme pour cet exercice.</p>
@else
    <div class="fi-section rounded-xl bg-white p-4 text-sm dark:bg-gray-800">
        <span class="font-semibold">Pilotage</span>
        <ul class="mt-1 list-inside">
            @foreach ($un->pilotage() as $ligne)
                <li>{{ $ligne['programme'] }} — {{ $ligne['pilote'] ?: 'agent non désigné' }}</li>
            @endforeach
        </ul>

        {{-- L'état descend sous ce titre : action, puis ses activités. --}}
        @include('filament.planification.pdf._cadre-logique-etendu-table', [
            'blocs' => $un->blocs(),
        ])
    </div>

    @if ($anomalies['reclassees'] !== [] || $anomalies['absentes'] !== [] || $anomalies['sans_budget'] !== [])
        <div class="fi-section rounded-xl bg-white p-4 text-xs dark:bg-gray-800">
            <span class="font-semibold">Points de vigilance</span>
            @if ($anomalies['reclassees'] !== [])
                <p>{{ count($anomalies['reclassees']) }} sous-tâche(s) sont imprimées sous l'activité de
                    leur tâche mère alors que leur propre rattachement les donne à une autre activité
                    ({{ collect($anomalies['reclassees'])->pluck('code')->unique()->implode(', ') }}).
                    Les totaux suivent la hiérarchie de saisie, comme les agrégats du modèle.</p>
            @endif
            @if ($anomalies['absentes'] !== [])
                <p>{{ count($anomalies['absentes']) }} tâche(s) porteuse(s) de ces activités ne descendent
                    d'aucune tâche de l'état.</p>
            @endif
            @if ($anomalies['sans_budget'] !== [])
                @php $codesHorsCredit = collect($anomalies['sans_budget'])->pluck('code')->unique()->values(); @endphp
                <p>{{ count($anomalies['sans_budget']) }} ligne(s) de ce sous-programme n'ont reçu jusqu'ici
                    aucune nomenclature : elles sont bien imprimées ci-dessus, leur montant reste compté dans
                    les totaux comme à l'écran de saisie, mais aucun compte du budget n'y correspond
                    ({{ $codesHorsCredit->take(10)->implode(', ') }}{{ $codesHorsCredit->count() > 10 ? ', …' : '' }}).
                    Reliez-leur un compte pour qu'elles aient une case de crédit.</p>
            @endif
        </div>
    @endif
@endif

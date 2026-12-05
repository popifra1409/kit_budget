<x-filament-panels::page>
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
@endphp

<div class="space-y-6">

    {{-- ── Bandeau : l'état du classeur, son document, son horizon ────────────────────── --}}
    <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:.5rem; padding:.75rem 1rem; font-size:.82rem; color:#1e40af;">
        📊 <strong>Tableau de programmation {{ $annee }}-{{ $years[3] ?? '' }}</strong>
        — un bloc par sous-programme, au gabarit du classeur soumis
        (AE, CP et part LR/MN des trois années projetées)
        &nbsp;|&nbsp;
        {{ $totaux['lignes'] }} ligne(s) · coût {{ $f($totaux['cout_total']) }} F
        @if ($document)
            &nbsp;|&nbsp; Document : {{ $document['numero'] }} · version {{ $document['version'] }} · {{ $document['statut'] }}
        @else
            &nbsp;|&nbsp; <span style="color:#b45309;">Aucun CDMT pour {{ $annee }} — les montants se saisissent dans
            « Programmation du CDMT »</span>
        @endif
        @if ($cbmt)
            &nbsp;|&nbsp; Cadrage : {{ $cbmt['numero'] }}
        @endif
    </div>

    {{-- ── Un bloc par sous-programme ────────────────────────────────────────────────── --}}
    @forelse ($blocs as $bloc)
        @include('filament.programmation.partials.budget-programme-sp', ['bloc' => $bloc])
    @empty
        <div style="background:#fefce8; border:1px solid #fde68a; border-radius:.5rem; padding:1rem; font-size:.82rem; color:#854d0e;">
            Aucun sous-programme à rendre : cet état n'affiche que les lignes du CDMT de
            {{ $annee }}, et aucune ne lui est rattachée.
        </div>
    @endforelse

    {{-- ── Les défauts de rattachement et de cadrage, sans rien corriger ─────────────── --}}
    @if ($defauts !== [])
        <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:.5rem; padding:.75rem 1rem; font-size:.78rem; color:#991b1b;">
            <b>Points de vigilance de l'état.</b>
            <ul style="margin:.35rem 0 0 1rem; padding:0; list-style:disc;">
                @foreach ($defauts as $defaut)
                    <li>{{ $defaut['message'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- ── Ce que l'écran ne rend pas ───────────────────────────────────────────────── --}}
    <p style="font-size:.7rem; color:#94a3b8;">
        Les montants viennent du CDMT de {{ $annee }} et du rappel des tâches porteuses de cette année :
        cet écran est en lecture seule, la saisie se fait dans « Programmation du CDMT ».
        Les deux exports téléchargeables rendent ce même état — une feuille Excel et une page PDF par
        sous-programme (les recettes n'ont pas de sous-programme, elles gardent leurs propres états).
    </p>

</div>
</x-filament-panels::page>

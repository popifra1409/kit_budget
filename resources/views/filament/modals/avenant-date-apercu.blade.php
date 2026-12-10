{{-- Aperçu vivant de l'avenant de date (#199) : ce que `CorrectionDatesService::prevoir()` rendu.
     Aucune écriture ici — la chaîne, les refus, le gel et les alertes se lisent avant de soumettre. --}}
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ') . ' F';
    $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—';
    $libelles = [
        'dotation_finale'      => 'Dotation finale',
        'total_engage_avant'   => 'Engagé avant',
        'disponible_avant'     => 'Disponible avant',
        'disponible_apres'     => 'Disponible après',
    ];
@endphp

@if (filled($p['refus']))
    <div style="border:1px solid #fca5a5;background:#fef2f2;border-radius:.5rem;padding:.6rem .8rem;margin-bottom:.7rem;">
        <div style="color:#b91c1c;font-weight:600;font-size:.85rem;margin-bottom:.3rem;">
            L'avenant serait refusé — {{ count($p['refus']) }} motif(s)
        </div>
        @foreach ($p['refus'] as $refus)
            <div style="color:#b91c1c;font-size:.8rem;line-height:1.5;">- {{ $refus }}</div>
        @endforeach
    </div>
@endif

<div style="font-size:.85rem;margin-bottom:.6rem;">
    Décalage : <strong style="color:#1d4ed8;">{{ $p['delta'] > 0 ? '+' : '' }}{{ $p['delta'] }} jour(s)</strong>
    · {{ $p['source']['libelle'] }} {{ $p['source']['numero'] ?: '#' . $p['source']['id'] }}
    : {{ $d($p['source']['avant']) }} → <strong>{{ $d($p['source']['apres']) }}</strong>
    @if ($p['delta'] === 0)
        <span style="color:#b45309;">· rien ne bougerait</span>
    @endif
</div>

<table style="width:100%;border-collapse:collapse;font-size:.8rem;">
    <thead>
        <tr style="text-align:left;color:#6b7280;border-bottom:1px solid #e5e7eb;">
            <th style="padding:.25rem .4rem;">Pièce</th>
            <th style="padding:.25rem .4rem;">Date</th>
            <th style="padding:.25rem .4rem;">Avant</th>
            <th style="padding:.25rem .4rem;">Après</th>
            <th style="padding:.25rem .4rem;">Effet</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($p['pieces']['pieces'] as $piece)
            @foreach ($piece['dates'] as $i => $date)
                <tr style="border-bottom:1px solid #f3f4f6;">
                    @if ($i === 0)
                        <td style="padding:.25rem .4rem;vertical-align:top;" rowspan="{{ count($piece['dates']) }}">
                            <div style="font-weight:600;">{{ trim($piece['libelle'] . ' ' . $piece['numero']) ?: $piece['libelle'] }}</div>
                            <div style="color:#9ca3af;font-size:.75rem;">
                                {{ $piece['role'] }}{{ $piece['statut'] ? ' · ' . $piece['statut'] : '' }}{{ $piece['payee'] ? ' · payée' : '' }}
                            </div>
                        </td>
                    @endif
                    <td style="padding:.25rem .4rem;">{{ $date['libelle'] }}</td>
                    <td style="padding:.25rem .4rem;color:#6b7280;">{{ $d($date['avant']) }}</td>
                    <td style="padding:.25rem .4rem;font-weight:600;{{ $date['mobile'] ? 'color:#1d4ed8;' : 'color:#6b7280;font-weight:400;' }}">
                        {{ $d($date['apres']) }}
                    </td>
                    <td style="padding:.25rem .4rem;color:#6b7280;">
                        @if ($date['mobile'])
                            décalée
                        @else
                            inchangée
                        @endif
                        @if ($date['gelee'])
                            · <span style="color:#b45309;">gèle un état imprimé</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        @endforeach
    </tbody>
</table>

@if (filled($p['gel']))
    <div style="margin-top:.7rem;font-size:.8rem;">
        <div style="color:#374151;font-weight:600;margin-bottom:.2rem;">État de ligne re-projeté</div>
        @foreach ($p['gel'] as $gel)
            @if (! ($gel['gele'] ?? false))
                <div style="color:#9ca3af;">{{ $gel['numero'] }} : {{ $gel['motif'] }}</div>
            @else
                <div style="border-left:3px solid {{ filled($gel['ecarts']) ? '#b45309' : '#d1d5db' }};padding-left:.5rem;margin-bottom:.35rem;">
                    <div style="font-weight:600;">{{ $gel['numero'] }}</div>
                    <table style="border-collapse:collapse;">
                        @foreach (\App\Services\Budget\CorrectionDatesService::COLONNES_IMPRIMEES as $col)
                            <tr>
                                <td style="padding:0 .5rem 0 0;color:#6b7280;">{{ $libelles[$col] ?? $col }}</td>
                                <td style="padding:0 .5rem 0 0;text-align:right;color:#6b7280;">{{ $f($gel['avant'][$col]) }}</td>
                                <td style="padding:0 .5rem 0 0;text-align:right;font-weight:600;">{{ $f($gel['apres'][$col]) }}</td>
                                <td style="padding:0;color:{{ isset($gel['ecarts'][$col]) ? '#b45309' : '#9ca3af' }};">
                                    @if (isset($gel['ecarts'][$col]))
                                        {{ $gel['ecarts'][$col] > 0 ? '+' : '' }}{{ $f($gel['ecarts'][$col]) }}
                                    @else
                                        =
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endif
        @endforeach
    </div>
@endif

@if (filled($p['controles']['fenetre']['sorties']))
    <div style="margin-top:.6rem;font-size:.8rem;color:#b45309;">
        <div style="font-weight:600;">Dates hors fenêtre de l'exercice</div>
        @foreach ($p['controles']['fenetre']['sorties'] as $sortie)
            <div>- {{ $sortie['piece'] }} · {{ $sortie['champ'] }} : {{ $d($sortie['date']) }}
                (exercice {{ $sortie['exercice'] }} : {{ $d($sortie['debut']) }} → {{ $d($sortie['fin']) }})
                {{ $sortie['mobile'] ? '— refusée' : '— non déplacée par le geste, reportée sans refus' }}</div>
        @endforeach
    </div>
@endif

@if (filled($p['alertes']))
    <div style="margin-top:.6rem;font-size:.8rem;color:#b45309;">
        <div style="font-weight:600;">À savoir, sans empêcher le geste</div>
        @foreach ($p['alertes'] as $alerte)
            <div>- {{ $alerte['message'] }}</div>
        @endforeach
    </div>
@endif

@if (filled($p['pieces']['corbeille']) || filled($p['pieces']['hors_chaine']) || filled($p['pieces']['peripherie']))
    <div style="margin-top:.6rem;font-size:.78rem;color:#6b7280;">
        @if (filled($p['pieces']['corbeille']))
            <div>{{ count($p['pieces']['corbeille']) }} pièce(s) à la corbeille non re-datées :
                {{ implode(', ', array_map(fn ($x) => trim($x['libelle'] . ' ' . $x['numero']), $p['pieces']['corbeille'])) }}</div>
        @endif
        @if (filled($p['pieces']['hors_chaine']))
            <div>{{ count($p['pieces']['hors_chaine']) }} certificat(s) rattaché(s) hors chaîne, non touchés.</div>
        @endif
        @foreach ($p['pieces']['peripherie'] as $lisiere)
            <div>{{ $lisiere['nombre'] }} {{ $lisiere['libelle'] }} hors périmètre : {{ $lisiere['motif'] }}</div>
        @endforeach
    </div>
@endif

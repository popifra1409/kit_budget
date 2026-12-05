{{-- resources/views/filament/programmation/partials/budget-programme-sp.blade.php --}}
{{-- Un bloc de l'état « façon classeur » : titre du sous-programme, objectif, puis l'arbre et son total. --}}
{{-- Attend : $bloc (code, titre, objectif, hors_bloque, rangs), et l'en-tête shared ($annee, $years, $sens) --}}
@php
    $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $styles = [
        'action'   => 'background:#e0e7ff; font-weight:700; color:#1e3a5f;',
        'activite' => 'background:#f1f5f9; font-weight:600; color:#334155;',
        'tache'    => 'color:#374151;',
        'total'    => 'background:#1e3a5f; color:white; font-weight:800;',
    ];
@endphp

<div class="space-y-2">
    <h2 style="font-size:.95rem; font-weight:700; color:{{ $bloc['hors_bloque'] ? '#854d0e' : '#1e3a5f' }};">
        {{ $bloc['titre'] }}
    </h2>
    @if ($bloc['objectif'] !== '' || $bloc['hors_bloque'])
        <p style="font-size:.76rem; color:#475569; margin:0;">
            Objectif du Sous-programme: {{ $bloc['objectif'] }}
        </p>
    @endif

    <div class="overflow-x-auto rounded-lg border border-gray-200 shadow-sm">
        <table style="width:100%; font-size:.73rem; border-collapse:collapse; font-family:Arial,sans-serif;">
            @include('filament.programmation.partials.budget-programme-entete')

            <tbody>
            @foreach ($bloc['rangs'] as $r)
                @php $m = $r['montants']; @endphp
                <tr style="{{ $styles[$r['niveau']] }} border-bottom:1px solid #e5e7eb;">
                    <td style="padding:.35rem .6rem;">{{ $r['action'] }}</td>
                    <td style="padding:.35rem .6rem;">{{ $r['activite'] }}</td>
                    <td style="padding:.35rem .6rem;">{{ $r['tache'] }}</td>
                    <td style="padding:.35rem .6rem;">{{ $r['service'] }}</td>
                    <td style="padding:.35rem .6rem; font-family:monospace;">{{ $r['code'] }}</td>
                    <td style="padding:.35rem .6rem;">{{ $r['nature_economique'] }}</td>
                    <td style="padding:.35rem .6rem; text-align:right; font-weight:600;">
                        {{ (float) $r['cout_total'] > 0 ? $f($r['cout_total']) : '—' }}
                    </td>
                    <td style="padding:.35rem .6rem; text-align:center;">{{ $r['nature_if'] }}</td>
                    <td style="padding:.35rem .6rem;">{{ $r['maturite'] }}</td>

                    <td style="padding:.35rem .5rem; text-align:right; border-left:1px solid #bfdbfe;">
                        {{ (float) $m['n_ae'] > 0 ? $f($m['n_ae']) : '—' }}
                    </td>
                    <td style="padding:.35rem .5rem; text-align:right;">
                        {{ (float) $m['n_cp'] > 0 ? $f($m['n_cp']) : '—' }}
                    </td>
                    @foreach ($years as $d => $y)
                        @foreach ($sens as $cle => $libelle)
                            @php $v = (float) ($m["n_plus_{$d}_{$cle}"] ?? 0); @endphp
                            <td style="padding:.35rem .5rem; text-align:right;
                                        {{ $cle === 'ae' ? 'border-left:1px solid #bfdbfe;' : '' }}
                                        {{ $r['niveau'] === 'tache' && $v <= 0 ? 'color:#cbd5e1;' : '' }}">
                                {{ $v > 0 ? $f($v) : '—' }}
                            </td>
                        @endforeach
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>

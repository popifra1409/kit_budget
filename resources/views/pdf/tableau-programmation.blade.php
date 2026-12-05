{{-- resources/views/pdf/tableau-programmation.blade.php --}}
{{-- Le tableau de programmation soumis, rendu une page par sous-programme : mêmes vingt colonnes que
     l'écran et que le classeur, même escalier action → activité → tâche → lignes de nomenclature. --}}
{{-- Attend : $etat (EtatProgrammationService::rendus()), $structure --}}
@php
    use App\Services\Programmation\EtatProgrammationService;

    $f  = fn ($v) => (float) $v > 0 ? number_format((float) $v, 0, ',', ' ') : '—';
    $b  = 'border:1px solid #bfbfbf;padding:1.5px 2px;';
    $annee   = (int) $etat['annee'];
    $years   = $etat['years'];
    $sens    = $etat['sens'];
    $champ   = EtatProgrammationService::CHAMPS;
    $montant = EtatProgrammationService::colonnesDeMontant($annee, $years);

    // 52 % descriptif, 48 % pour les onze colonnes de francs : c'est ce que laisse l'A3 paysage
    $largeurs = [6, 7, 12, 5, 4, 7, 4.5, 2, 4.5];
    $pourMoney = 48 / count($montant);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.etat-conforme-style')
    <style>
        @page { margin: 9mm 5mm 10mm 5mm; }
        body { font-size: 5.9pt; }
        h1 { font-size: 11pt; }
        h2 { font-size: 8pt; margin: 0 0 3px 0; }
        table { table-layout: fixed; }
        th { font-size: 5.2pt; background: #afabab; color: #000; padding: 2px 1px; }
        td { font-size: 5.7pt; line-height: 1.12; }
        .num { text-align: right; font-size: 5.5pt; }
        .action td { background: #dae3f3; font-weight: bold; }
        .activite td { background: #ededed; font-weight: bold; }
        .total td { background: #1e3a5f; color: #fff; font-weight: bold; }
        .vide { color: #bbb; }
        .note { font-size: 5.4pt; color: #555; margin: 3px 0 0; }
        .bloc { page-break-inside: auto; }
    </style>
</head>
<body>
<div class="pied">
    {{ $structure?->sigle ?? $structure?->nom_structure }} — Tableau de programmation
    {{ $annee }}-{{ $years[3] ?? $annee + 3 }}
    @if ($etat['cdmt']) · {{ $etat['cdmt']['numero'] }} v{{ $etat['cdmt']['version'] }} @endif
    — édité le {{ now()->format('d/m/Y à H:i') }}
</div>

<h1>{{ mb_strtoupper(($structure?->sigle ? $structure->sigle . ' — ' : '') . 'Tableau de programmation ' . $annee . '-' . ($years[3] ?? $annee + 3)) }}</h1>
<div class="centre gris">
    {{ $structure?->nom_complet ?? $structure?->nom_structure }}
    · exercice {{ $annee }}{{ $etat['exercice']['statut'] ? ' (' . $etat['exercice']['statut'] . ')' : '' }}
    @if ($etat['cdmt'])
        · document {{ $etat['cdmt']['numero'] }} · version {{ $etat['cdmt']['version'] }} · {{ $etat['cdmt']['statut'] }}
    @else
        · <span style="color:#b45309;">aucun CDMT pour {{ $annee }} — rappel de l'exercice seul</span>
    @endif
    @if ($etat['cbmt']) · cadrage {{ $etat['cbmt']['numero'] }} @endif
    · {{ $etat['totaux']['lignes'] ?? 0 }} ligne(s) · coût {{ $f($etat['totaux']['cout_total'] ?? 0) }} F
</div>

@forelse ($etat['blocs'] as $bloc)
    <div class="bloc {{ $loop->first ? '' : 'saut' }}">
        <h2 style="color:{{ $bloc['hors_bloque'] ? '#854d0e' : '#1f3a68' }};">{{ $bloc['titre'] }}</h2>
        @if ($bloc['objectif'] !== '' || $bloc['hors_bloque'])
            <p class="note">Objectif du Sous-programme: {{ $bloc['objectif'] }}</p>
        @endif

        <table>
            <thead>
                <tr>
                    @foreach ($champ as $i => $c)
                        <th rowspan="2" style="width:{{ $largeurs[$i] }}%;">{{ $c[0] }}</th>
                    @endforeach
                    @php $d = []; @endphp
                    @foreach ($montant as $col)
                        @php $d[$col['annee']] = ($d[$col['annee']] ?? 0) + 1; @endphp
                    @endforeach
                    @php $vu = []; @endphp
                    @foreach ($montant as $col)
                        @if (! in_array($col['annee'], $vu, true))
                            @php $vu[] = $col['annee']; @endphp
                            <th colspan="{{ $d[$col['annee']] }}" style="width:{{ $d[$col['annee']] * $pourMoney }}%;">{{ $col['annee'] }}</th>
                        @endif
                    @endforeach
                </tr>
                <tr>
                    @foreach ($montant as $col)
                        <th>{{ $col['sens'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($bloc['rangs'] as $r)
                    @php $m = $r['montants']; @endphp
                    <tr class="{{ $r['niveau'] }}">
                        @foreach ($champ as $c)
                            @php $v = (string) ($r[$c[1]] ?? ''); @endphp
                            <td class="{{ $c[1] === 'cout_total' ? 'num' : '' }}">
                                {{ $c[1] === 'cout_total' ? $f($v) : $v }}
                            </td>
                        @endforeach
                        @foreach ($montant as $col)
                            @php $v = (float) ($m[$col['cle']] ?? 0); @endphp
                            <td class="num {{ $v <= 0 ? 'vide' : '' }}">{{ $f($v) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@empty
    <p class="note">
        Aucun sous-programme à rendre : ce tableau n'affiche que les lignes du CDMT de {{ $annee }},
        et aucune ne lui est rattachée.
    </p>
@endforelse

@if ($etat['collectif'] ?? [])
    <p class="note">
        Contrôle collectif {{ $annee }} — collectif (CP par compte) {{ $f($etat['collectif']['total_collectif'] ?? 0) }} F ·
        tâches porteuses (CP) {{ $f($etat['collectif']['total_prevu'] ?? 0) }} F ·
        écart {{ $f($etat['collectif']['ecart'] ?? 0) }} F — indicateur de contrôle, non bloquant.
        @if (! empty($etat['plafond']['numero'])) Plafond CBMT {{ $etat['plafond']['numero'] }}.
        @else Aucun plafond CBMT lu pour cet exercice. @endif
    </p>
@endif

@if ($etat['defauts'] ?? [])
    <p class="note" style="color:#991b1b;"><b>Points de vigilance.</b></p>
    <ul class="note" style="margin:2px 0 0 14px; padding:0; list-style:disc;">
        @foreach ($etat['defauts'] as $defaut)
            <li>{{ $defaut['message'] }}</li>
        @endforeach
    </ul>
@endif
</body>
</html>

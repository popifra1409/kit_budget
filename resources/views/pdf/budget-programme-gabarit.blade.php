{{-- resources/views/pdf/budget-programme-gabarit.blade.php --}}
@php
    /* Le budget programme rend exactement la trame du collectif : mêmes formatteurs, même partiel. */
    $f = fn ($v) => $v === '' ? '' : number_format((float) $v, 0, ',', ' ');
    $p = fn ($v) => $v === '' ? '' : number_format((float) $v * 100, 2, ',', ' ') . ' %';
    $b = 'border:1px solid #555;padding:1.5px 3px;';

    $exercice = $donnees['exercice'];
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.etat-conforme-style')
</head>
<body>
<div class="pied">
    {{ $structure?->sigle ?? $structure?->nom_structure }} — Budget programme
    — exercice de référence {{ $exercice['annee'] }} — édité le {{ now()->format('d/m/Y à H:i') }}
</div>

@php $sigle = $structure?->sigle ?: null; @endphp
<h1>{{ mb_strtoupper(($sigle ? $sigle . ' — ' : '') . $donnees['titre_document']) }}</h1>
<div class="centre gris">
    {{ $structure?->nom_complet ?? $structure?->nom_structure }}
    · {{ $donnees['cartouche'] }}
    · exercice de référence {{ $exercice['annee'] }}
    @if ($exercice['libelle']) · {{ $exercice['libelle'] }} @endif
</div>
@if ($donnees['note_absentes'])
    <p class="gris">{{ $donnees['note_absentes'] }}</p>
@endif

@include('pdf.partials.etat-conforme-grille')

<table style="margin-top:20px;table-layout:auto;">
    <tr>
        <td style="width:50%;text-align:center;"><strong>Le Directeur Général</strong><br>{{ $structure?->nom_ordonnateur }}<br><br><br><br>________________________</td>
        <td style="text-align:center;"><strong>Le Président du Conseil d'Administration</strong><br><br><br><br><br>________________________</td>
    </tr>
</table>
</body>
</html>

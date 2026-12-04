{{-- resources/views/pdf/collectif-budgetaire.blade.php --}}
@php
    /* Les cellules viennent du service : le PDF rend exactement les cases de l'Excel. */
    /* Deux décimales : le classeur soumis formate ses colonnes % en 0.00%, l'Excel comme le PDF doivent afficher pareil. */
    $f = fn ($v) => $v === '' ? '' : number_format((float) $v, 0, ',', ' ');
    $p = fn ($v) => $v === '' ? '' : number_format((float) $v * 100, 2, ',', ' ') . ' %';
    $b = 'border:1px solid #555;padding:1.5px 3px;';

    $collectif = $donnees['collectif'];
    $exercice  = $donnees['exercice'];
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @include('pdf.partials.etat-conforme-style')
</head>
<body>
<div class="pied">
    {{ $structure?->sigle ?? $structure?->nom_structure }} — Collectif budgétaire {{ $collectif['numero'] }}
    — exercice {{ $exercice['annee'] }}@if ($donnees['coupe']) · état {{ $donnees['bornes'][0] }}-{{ $donnees['bornes'][1] }} @endif— édité le {{ now()->format('d/m/Y à H:i') }}
</div>

@php $sigle = $structure?->sigle ?: null; @endphp
<h1>{{ mb_strtoupper(($sigle ? $sigle . ' — ' : '') . $donnees['titre_document']) }}</h1>
<div class="centre gris">
    {{ $structure?->nom_complet ?? $structure?->nom_structure }}
    · {{ $donnees['cartouche'] }}
    · Collectif {{ \App\Models\CollectifBudgetaire::STATUTS[$collectif['statut']] ?? $collectif['statut'] }}
    @if ($collectif['date_collectif']) · tenu le {{ $collectif['date_collectif'] }} @endif
    @if ($collectif['date_adoption']) · adopté le {{ $collectif['date_adoption'] }} @endif
    @if ($collectif['reference']) · {{ $collectif['reference'] }} @endif
</div>
@if ($collectif['libelle'])
    <div class="centre">{{ $collectif['libelle'] }}</div>
@endif
@if ($donnees['note_absentes'])
    <p class="gris">{{ $donnees['note_absentes'] }}</p>
@endif

@include('pdf.partials.etat-conforme-grille')

<h2>Annexe — mouvements du collectif</h2>
@php
    $mouvements = $donnees['mouvements'];
    $libTypes   = ['depense' => 'Dépense', 'recette' => 'Recette', 'virement' => 'Virement'];
    $libStatuts = ['actif' => 'Actif', 'annule' => 'Annulé'];
    $parType = [];
    foreach ($mouvements as $m) {
        $parType[$m['type']][] = $m;
    }
@endphp
@if ($mouvements === [])
    <p class="gris">Ce collectif ne porte aucun mouvement détaillé.</p>
@else
    {{-- Pas de total unique : additionner une ouverture de recette et une annulation de dépense ne veut rien dire. --}}
    @foreach ($parType as $type => $rang)
        <p style="margin:6px 0 3px 0;font-weight:bold;">{{ $libTypes[$type] ?? $type }}
            — {{ count($rang) }} mouvement(s), {{ $f(array_sum(array_column($rang, 'montant'))) }} FCFA</p>
        <table style="table-layout:auto;">
            <thead>
                <tr>
                    <th style="{{ $b }}">Imputation</th>
                    <th style="{{ $b }}text-align:left;">Libellé</th>
                    <th style="{{ $b }}">Montant</th>
                    <th style="{{ $b }}">Statut</th>
                    <th style="{{ $b }}text-align:left;">Motif</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rang as $m)
                    <tr>
                        <td style="{{ $b }}" class="centre">{{ $m['code'] }}</td>
                        <td style="{{ $b }}" class="lib">{{ $m['libelle'] }}</td>
                        <td style="{{ $b }}" class="num">{{ $f($m['montant']) }}</td>
                        <td style="{{ $b }}" class="centre">{{ $libStatuts[$m['statut']] ?? $m['statut'] }}</td>
                        <td style="{{ $b }}" class="lib">{{ $m['motif'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach
@endif

<table style="margin-top:20px;table-layout:auto;">
    <tr>
        <td style="width:50%;text-align:center;"><strong>Le Directeur Général</strong><br>{{ $structure?->nom_ordonnateur }}<br><br><br><br>________________________</td>
        <td style="text-align:center;"><strong>Le Président du Conseil d'Administration</strong><br><br><br><br><br>________________________</td>
    </tr>
</table>
</body>
</html>

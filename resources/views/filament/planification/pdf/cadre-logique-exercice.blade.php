<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $rapport->titre() }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 7.5px; }
        h1 { font-size: 13px; text-align: center; margin-bottom: 2px; }
        h2 { font-size: 10.5px; margin: 10px 0 2px; }
        p.chapeau { text-align: center; font-size: 8.5px; color: #444; margin-bottom: 6px; }
        table { width: 100%; border-collapse: collapse; }
        .cl-etendu th, .cl-etendu td { border: 1px solid #666; padding: 2.5px; text-align: left; vertical-align: top; }
        .cl-etendu th { background-color: #e8e8e8; text-align: center; font-weight: bold; }
        .cl-etendu td.center { text-align: center; }
        .cl-etendu td.num { text-align: right; white-space: nowrap; }
        /* L'action est hors du tableau ; l'activité ouvre le tableau et groupe ses tâches. */
        .entete-action { border: 1px solid #666; background-color: #dcdcdc; padding: 4px; margin: 8px 0 2px; }
        .entete-action .titre { font-weight: bold; font-size: 8.5px; }
        .entete-action .objectif, .entete-action .description { font-style: italic; }
        .entete-action .totaux { font-weight: bold; }
        .cl-etendu td.activite { background-color: #f2f2f2; }
        .cl-etendu td.activite .titre { font-weight: bold; }
        .cl-etendu tr.groupe-debut td { border-top: 1.5px solid #6b7280; }
        .cl-etendu td.suite { color: #777; font-style: italic; }
        .cl-etendu .meta { color: #444; }
        .cl-etendu tr.vide td { font-style: italic; color: #777; }
        .cl-etendu tr.detail td { background-color: #fafafa; font-size: 7px; }
        .cl-etendu tr.detail .legende { font-weight: bold; text-decoration: underline; }
        .cl-etendu tr.total td { font-weight: bold; background-color: #e8e8e8; }
        .cl-etendu .palier + .palier { padding-left: 8px; }
        p.note { font-size: 7px; color: #555; margin-top: 6px; }
        table.pilotage { width: auto; margin-bottom: 8px; }
        table.pilotage th, table.pilotage td { border: 1px solid #666; padding: 2.5px; }
        table.pilotage th { background-color: #e8e8e8; }
        /* La synthèse tient en cinq colonnes : elle se lit avant que la matière ne défile. */
        table.synthese { width: auto; margin: 0 auto 10px; }
        table.synthese th, table.synthese td { border: 1px solid #666; padding: 2.5px 6px; }
        table.synthese th { background-color: #e8e8e8; }
        table.synthese td.num { text-align: right; white-space: nowrap; }
        table.synthese tr.total td { font-weight: bold; background-color: #e8e8e8; }
        section.sous-programme { page-break-before: always; }
        section.sous-programme.premier { page-break-before: avoid; }
    </style>
</head>
<body>
    {{-- synthèse et chapeau citent les compteurs : ils se calculent avant eux --}}
    @php
        $synthese = $rapport->synthese();
        $sansAction = $rapport->sansAction();
        $anomalies = $rapport->anomalies();
        $f = fn (?float $m) => $m === null ? '' : number_format($m, 0, ',', ' ').' FCFA';
    @endphp

    <h1>{{ $rapport->titre() }}</h1>
    <p class="chapeau">
        {{ $synthese->count() }} sous-programme(s) · {{ $rapport->nbLignes() }} ligne(s) de tâche
        @if ($anomalies['sans_budget'] !== 0) · {{ $anomalies['sans_budget'] }} sans compte lié @endif<br>
        AE total {{ $f($rapport->totalAe()) }} · CP total {{ $f($rapport->totalCp()) }}
    </p>

    @if ($sansAction->isNotEmpty())
        <p class="note" style="text-align:center">
            {{ $sansAction->count() }} sous-programme(s) n'ont aucune action pour l'exercice
            {{ $rapport->exercice->annee }} : {{ $sansAction->map(fn ($r) => $r->sousProgramme->code ?: 'sans code')->implode(', ') }}.
            Ils sont quand même imprimés, pour que l'absence se lise comme un choix et non comme un oubli de l'état.
        </p>
    @endif

    <table class="synthese">
        <tr>
            <th>Sous-programme</th><th>Action(s)</th><th>Ligne(s) de tâche</th>
            <th>AE (FCFA)</th><th>CP (FCFA)</th>
        </tr>
        @foreach ($synthese as $ligne)
            <tr>
                <td>{{ $ligne['titre'] ?: 'sans code ni libellé' }}</td>
                <td class="num">{{ $ligne['actions'] }}</td>
                <td class="num">{{ $ligne['lignes'] }}</td>
                <td class="num">{{ number_format($ligne['ae'], 0, ',', ' ') }}</td>
                <td class="num">{{ number_format($ligne['cp'], 0, ',', ' ') }}</td>
            </tr>
        @endforeach
        <tr class="total">
            <td>TOTAL de l'exercice {{ $rapport->exercice->annee }}</td>
            <td class="num">{{ $synthese->sum('actions') }}</td>
            <td class="num">{{ $rapport->nbLignes() }}</td>
            <td class="num">{{ number_format($rapport->totalAe(), 0, ',', ' ') }}</td>
            <td class="num">{{ number_format($rapport->totalCp(), 0, ',', ' ') }}</td>
        </tr>
    </table>

    @foreach ($rapport->rapports() as $i => $un)
        @php $esp = $un->anomalies(); @endphp
        <section class="sous-programme {{ $i === 0 ? 'premier' : '' }}">
            <h2>{{ $un->titre() }} — exercice {{ $rapport->exercice->annee }}</h2>

            @if ($un->estVide())
                <p class="note" style="font-style:italic">
                    Aucune action rattachée à ce sous-programme pour l'exercice {{ $rapport->exercice->annee }}.
                </p>
            @else
                <p class="chapeau" style="text-align:left">
                    {{ count($un->lignes()) }} ligne(s) de tâche
                    @if ($esp['sans_budget'] !== []) · {{ count($esp['sans_budget']) }} sans compte lié @endif
                    · AE {{ $f($un->totalAe()) }} · CP {{ $f($un->totalCp()) }}
                </p>

                <table class="pilotage">
                    <tr>
                        <th>Programme(s) porteur(s)</th>
                        <th>Agent responsable du programme</th>
                    </tr>
                    @foreach ($un->pilotage() as $pilote)
                        <tr>
                            <td>{{ $pilote['programme'] }}</td>
                            <td>{{ $pilote['pilote'] ?: 'agent non désigné' }}</td>
                        </tr>
                    @endforeach
                </table>

                @include('filament.planification.pdf._cadre-logique-etendu-table-pdf', [
                    'blocs' => $un->blocs(),
                ])

                @if ($esp['reclassees'] !== [])
                    <p class="note">
                        {{ count($esp['reclassees']) }} sous-tâche(s) de ce sous-programme sont imprimées sous
                        l'activité de leur tâche mère alors que leur propre rattachement les donne à une autre
                        activité ({{ collect($esp['reclassees'])->pluck('code')->unique()->implode(', ') }}).
                        Le total de l'activité suit la hiérarchie de saisie, comme les agrégats du modèle.
                    </p>
                @endif
                @if ($esp['absentes'] !== [])
                    <p class="note">
                        {{ count($esp['absentes']) }} tâche(s) porteuse(s) rattachée(s) à ses activités ne descendent
                        d'aucune tâche de l'état et sont comptées ailleurs.
                    </p>
                @endif
                @if ($esp['sans_budget'] !== [])
                    @php $horsCredit = collect($esp['sans_budget'])->pluck('code')->unique()->values(); @endphp
                    <p class="note">
                        {{ count($esp['sans_budget']) }} ligne(s) de ce sous-programme n'ont reçu jusqu'ici aucune
                        nomenclature : elles sont imprimées, leur montant reste compté dans les totaux comme à l'écran
                        de saisie, mais aucun compte du budget n'y correspond
                        ({{ $horsCredit->take(10)->implode(', ') }}{{ $horsCredit->count() > 10 ? ', …' : '' }}).
                        Reliez-leur un compte pour qu'elles aient une case de crédit.
                    </p>
                @endif
            @endif
        </section>
    @endforeach
</body>
</html>

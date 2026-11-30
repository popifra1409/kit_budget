<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: sans-serif; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #999; padding: 4px; text-align: left; }
    </style>
</head>
<body>
    <h1>Tableau 15 — Présentation des activités</h1>
    <p><strong>Sous-programme :</strong> {{ $sousProgramme->libelle }}</p>
    <p><strong>Objectif :</strong> {{ $sousProgramme->objectif ?? '—' }}</p>

    @php
        // Une entrée par indicateur : la valeur absente reste marquée « — » à sa place. Le 0, lui,
        // est une donnée (le cast `decimal:2` le rend en chaîne « 0.00 », qui est vraie en PHP 8).
        $rendColonnes = fn ($colonnes) => $colonnes->contains(fn ($v) => $v !== '—')
            ? $colonnes->implode(', ') : '—';
    @endphp

        <table>
        <thead>
            <tr>
                <th>Désignation</th><th>Objectif</th><th>Extrant(s)</th><th>Indicateurs</th>
                <th>Baseline</th><th>Cible</th><th>Zone</th><th>Responsable</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($activites as $act)
                <tr>
                    <td>{{ $act->libelle }}</td>
                    <td>{{ $act->objectif ?? '—' }}</td>
                    <td>{{ $act->extrants->pluck('libelle')->implode(' | ') ?: '—' }}</td>
                    <td>{{ $act->indicateurs->pluck('libelle')->implode(', ') ?: '—' }}</td>
                    <td>{{ $rendColonnes($act->indicateurs->map(fn ($i) => $i->valeur_reference ?? '—')) }}</td>
                    <td>{{ $rendColonnes($act->indicateurs->map(fn ($i) => $i->valeur_cible ?? '—')) }}</td>
                    <td>{{ $act->zone_execution ?? '—' }}</td>
                    <td>{{ $act->responsable?->nom_complet ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
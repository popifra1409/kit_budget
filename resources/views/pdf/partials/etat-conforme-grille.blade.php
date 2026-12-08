{{-- resources/views/pdf/partials/etat-conforme-grille.blade.php --}}
@php
    /* La trame attend les formatteurs du page : $f (francs), $p (pourcentage), $b (bordure). */
    $couleur = fn (string $type): string => $type === 'depense' ? '#1e3a5f' : '#166534';
@endphp
@foreach (['recettes' => 'recette', 'depenses' => 'depense'] as $cle => $type)
    @php
        $section = $donnees[$cle];
        $plan    = $section['colonnes'];
        $teinte  = $couleur($type);

        $nb      = count($plan);
        $largeurs = [];
        foreach ($plan as $i => $col) {
            $largeurs[$i] = match ($col[0]) {
                'code'    => 5,
                'libelle' => 22,
                'taux'    => 4,
                default   => 0,
            };
        }
        $chiffrees = array_keys(array_filter($plan, fn ($c) => ! in_array($c[0], ['code', 'libelle', 'taux'], true)));
        $reste = 100 - array_sum($largeurs);
        $pas = intdiv($reste, max(1, count($chiffrees)));
        foreach ($chiffrees as $n => $i) {
            $largeurs[$i] = $pas + ($n === 0 ? $reste - $pas * count($chiffrees) : 0);
        }
        ksort($largeurs);
    @endphp

    <h2 class="{{ $cle === 'depenses' ? 'saut' : '' }}">{{ $type === 'depense' ? 'DÉPENSES' : 'RECETTES' }}
        — {{ $donnees['cartouche'] }}</h2>

    <table>
        <thead>
            {{-- DomPDF (table-layout:fixed) lit les largeurs sur la première ligne : le colgroup seul est ignoré. --}}
            <tr>
                @foreach ($plan as $i => $col)
                    <th style="{{ $b }}width:{{ $largeurs[$i] }}%;">{{ $col[2] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($section['lignes'] as $ligne)
                @php $niveau = $ligne['niveau']; @endphp
                @if ($niveau === 'groupe')
                    <tr class="bandeau">
                        <td colspan="{{ $nb }}" style="{{ $b }}background:{{ $teinte }};">{{ $ligne['libelle'] }}</td>
                    </tr>
                @else
                    <tr class="{{ ['titre' => 'titre', 'rubrique' => 'rubrique', 'total_rubrique' => 'sous',
                        'total_groupe' => 'sous', 'total_general' => 'general'][$niveau] ?? '' }}">
                        @foreach ($ligne['cellules'] as $i => $v)
                            @php
                                $genre = $plan[$i][0];
                                if ($genre === 'taux') { $contenu = $p($v); $classe = 'num'; }
                                elseif ($genre === 'libelle') { $contenu = $v; $classe = 'lib'; }
                                elseif ($genre === 'code') { $contenu = $v; $classe = 'centre'; }
                                else { $contenu = $f($v); $classe = 'num'; }
                            @endphp
                            <td style="{{ $b }}width:{{ $largeurs[$i] }}%;{{ $niveau === 'total_general' ? 'background:' . $teinte . ';' : '' }}"
                                class="{{ $classe }}">{{ $contenu }}</td>
                        @endforeach
                    </tr>
                @endif
            @endforeach
        </tbody>
    </table>
    <p class="gris">
        {{ $section['note'] }}
        @if ($section['sans_montant'] > 0)
            · {{ $section['sans_montant'] }} article(s) de la nomenclature ne portent aucun montant sur les années couvertes.
        @endif
        @if (! empty($section['masquees']))
            · {{ count($section['masquees']) }} ligne(s) de dépense à 0 sur les colonnes rendues sont masquée(s).
        @endif
        @if (! empty($section['gardees']))
            · {{ count($section['gardees']) }} gardée(s) car issues du document, à 0 F comme le classeur les arbitre.
        @endif
        @if (! empty($section['document_absent']))
            · La marque « issue du document » est absente de cette base : aucune ligne arbitrée n'a pu être protégée du masque.
        @endif
    </p>
@endforeach

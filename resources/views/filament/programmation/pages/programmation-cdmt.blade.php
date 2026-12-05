<x-filament-panels::page>

    @php
        $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $ecart = fn ($v) => $v > 0.5 ? 'pc-positif' : ($v < -0.5 ? 'pc-negatif' : 'pc-nul');
        $bandes = [
            'sp' => 'Sous-programme',
            'action' => 'Action',
            'activite' => 'Activité',
            'libres' => '',
        ];
    @endphp

    <style>
        .pc-wrap { font-family: inherit; }
        .pc-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; margin-bottom: 1rem; }
        .pc-bar select, .pc-bar input {
            background: var(--color-background-secondary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-md);
            padding: .35rem .6rem; font-size: .82rem;
            color: var(--color-text-primary);
        }
        .pc-bar input { min-width: 240px; }

        .pc-kpi { display: grid; grid-template-columns: repeat(6, 1fr); gap: .6rem; margin-bottom: 1rem; }
        @media (max-width: 1100px) { .pc-kpi { grid-template-columns: repeat(3, 1fr); } }
        @media (max-width: 640px) { .pc-kpi { grid-template-columns: repeat(2, 1fr); } }
        .pc-kpi > div {
            background: var(--color-background-secondary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-lg);
            padding: .7rem .8rem;
        }
        .pc-kpi b { display: block; font-size: .98rem; font-variant-numeric: tabular-nums; }
        .pc-kpi span { font-size: .66rem; text-transform: uppercase; letter-spacing: .04em;
            color: var(--color-text-tertiary); }
        .pc-kpi em { display: block; font-style: normal; font-size: .68rem; color: var(--color-text-tertiary); }

        .pc-bandeau {
            border: 1px solid var(--color-border-tertiary);
            border-left: 4px solid #b45309;
            background: var(--color-background-secondary);
            border-radius: var(--border-radius-md);
            padding: .6rem .9rem; font-size: .8rem; margin-bottom: .8rem;
        }
        .pc-refus {
            border: 1px solid #fca5a5; border-left: 4px solid #991b1b;
            background: #fef2f2; color: #7f1d1d;
            border-radius: var(--border-radius-md);
            padding: .6rem .9rem; font-size: .8rem; margin-bottom: .8rem;
        }
        .pc-refus ol { margin: .3rem 0 0 1.1rem; padding: 0; }
        .pc-refus li { margin-bottom: .15rem; }

        .pc-scroll { overflow-x: auto; }
        table.pc-table { width: 100%; border-collapse: collapse; font-size: .74rem; }
        .pc-table th, .pc-table td {
            border: 1px solid var(--color-border-tertiary);
            padding: .22rem .4rem; vertical-align: middle;
        }
        .pc-table thead th {
            background: var(--color-background-secondary);
            font-size: .66rem; text-transform: uppercase; letter-spacing: .02em;
            color: var(--color-text-secondary); text-align: center;
        }
        .pc-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .pc-table .code { text-align: center; white-space: nowrap; color: var(--color-text-secondary); }
        .pc-table .lib { min-width: 260px; }
        .pc-table .petit { font-size: .66rem; color: var(--color-text-tertiary); }
        .pc-ae { color: #1e40af; }
        .pc-cp { color: #166534; }
        .pc-mn { color: #7c2d12; }
        .pc-positif { color: #b45309; }
        .pc-negatif { color: #991b1b; font-weight: 600; }
        .pc-nul { color: var(--color-text-tertiary); }
        .pc-table tfoot td { font-weight: 700; background: var(--color-background-secondary); }

        tr.pc-sp > td { background: #7c3aed12; font-weight: 700; font-size: .78rem; }
        tr.pc-action > td { background: #7c3aed08; font-weight: 600; }
        tr.pc-activite > td { background: var(--color-background-secondary); font-weight: 600; }
        tr.pc-libres > td { background: #f59e0b14; font-weight: 600; }
        tr.pc-corbeille .lib { color: #991b1b; }
        tr.pc-perime td.num:nth-of-type(5), tr.pc-perime td.num:nth-of-type(6) { color: #b45309; }

        .pc-table input.pc-in {
            width: 92px; text-align: right; font-variant-numeric: tabular-nums;
            background: var(--color-background-primary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-md);
            padding: .16rem .3rem; font-size: .74rem; color: var(--color-text-primary);
        }
        .pc-in:focus { outline: 2px solid #7c3aed; outline-offset: -1px; }
        .pc-in.pc-invalide { border-color: #991b1b; background: #fef2f2; color: #991b1b; }
        .pc-in.pc-touchee { border-color: #7c3aed; background: #f5f3ff; }
        .pc-in.pc-videe { border-style: dashed; border-color: #b45309; background: #fffbeb; }
        .pc-mn-excede { background: #fef2f2; }
        .pc-manquant { color: #b45309; }
        .pc-zero { color: var(--color-text-quaternary, #9ca3af); }

        td.pc-b0 { padding-left: 1.2rem; }
        td.pc-b1 { padding-left: 2.2rem; }
        td.pc-b2 { padding-left: 3.2rem; }

        .pc-aide {
            font-size: .78rem; line-height: 1.55; margin: 0 0 .7rem;
            padding: .55rem .75rem;
            border-left: 3px solid #7c3aed;
            background: var(--color-background-secondary);
            border-radius: var(--border-radius-md);
        }
        .pc-actions {
            display: flex; flex-wrap: wrap; align-items: center; gap: .8rem;
            margin-top: 1rem; padding-top: .9rem;
            border-top: 1px solid var(--color-border-tertiary);
        }
        .pc-actions span { font-size: .76rem; color: var(--color-text-tertiary); }

        .pc-blocs { display: grid; grid-template-columns: 1fr 1fr; gap: .9rem; margin-top: 1.1rem; }
        @media (max-width: 1000px) { .pc-blocs { grid-template-columns: 1fr; } }
        .pc-bloc {
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-lg);
            background: var(--color-background-secondary);
            padding: .7rem .9rem; font-size: .76rem;
        }
        .pc-bloc h3 { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em;
            color: var(--color-text-tertiary); margin: 0 0 .5rem; }
        .pc-bloc table { width: 100%; border-collapse: collapse; font-size: .74rem; }
        .pc-bloc th, .pc-bloc td { border-bottom: 1px solid var(--color-border-tertiary);
            padding: .2rem .35rem; text-align: right; }
        .pc-bloc th:first-child, .pc-bloc td:first-child { text-align: left; }
        .pc-bloc ul { margin: 0; padding-left: 1.1rem; }
        .pc-bloc li { margin-bottom: .25rem; line-height: 1.45; }
        .pc-note { font-size: .72rem; color: var(--color-text-tertiary); margin-top: .9rem; line-height: 1.5; }
    </style>

    <div class="pc-wrap">

        <div class="pc-bar">
            <select wire:change="changerAnnee($event.target.value)" title="Année de référence (N)">
                @foreach ($annees as $a => $libelle)
                    <option value="{{ $a }}" @selected($a == $annee)>{{ $libelle }}</option>
                @endforeach
            </select>

            <input type="text" wire:model.live.debounce.300ms="search"
                   placeholder="🔍 Filtrer un compte, un libellé, un service…">

            @if ($search)
                <button wire:click="$set('search', '')"
                        style="background:none;border:none;cursor:pointer;color:var(--color-text-tertiary);">✕</button>
            @endif

            @if ($document)
                <span style="font-size:.76rem;color:var(--color-text-tertiary);">
                    Document : {{ $document['numero'] }} · version {{ $document['version'] }} · {{ $document['statut'] }}
                </span>
            @else
                <span style="font-size:.76rem;color:#b45309;">
                    Aucun CDMT pour {{ $annee }} : le premier enregistrement le créera{{ $cbmt ? ' sous '.$cbmt['numero'] : '' }}.
                </span>
            @endif
        </div>

        @if ($motifs !== [])
            <div class="pc-refus">
                <b>Enregistrement refusé.</b> Rien n'a été écrit dans le CDMT.
                <ol>
                    @foreach ($motifs as $motif)
                        <li>{{ $motif }}</li>
                    @endforeach
                </ol>
            </div>
        @endif

        @if (! $peutSaisir)
            <div class="pc-bandeau">
                Lecture seule : la permission <b>update_cdmt_exercice</b> est nécessaire pour enregistrer la
                programmation. La grille, les totaux et les contrôles restent consultables.
            </div>
        @elseif ($document && ! $document['modifiable'])
            <div class="pc-bandeau">
                Le CDMT <b>{{ $document['numero'] }}</b> est en cours de transmission : ses montants ne sont plus
                modifiables. La frappe est refusée à l'enregistrement — annulez-la ou attendez le retour du document.
            </div>
        @endif

        <div class="pc-kpi">
            <div><span>Année N — rappel CP</span><b>{{ $f($totaux['n_cp']) }} F</b>
                <em>AE {{ $f($totaux['n_ae']) }} · {{ $totaux['lignes'] }} imputation(s)</em></div>

            @foreach ($years as $d => $y)
                @php $tot = $plafond['total']['n_plus_' . $d] ?? null; @endphp
                <div><span>CP {{ $y }}</span><b class="pc-cp">{{ $f($totaux['n_plus_'. $d .'_cp']) }} F</b>
                    <em>AE {{ $f($totaux['n_plus_'. $d .'_ae']) }} · MN {{ $f($totaux['n_plus_'. $d .'_mn']) }}</em>
                    @if ($tot)
                        <em class="{{ $ecart($tot['ecart']) }}">plafond {{ $f($tot['plafond']) }} ·
                            {{ $tot['ecart'] >= 0 ? 'reste' : 'dépassement' }} {{ $f(abs($tot['ecart'])) }}</em>
                    @else
                        <em>plafond non contrôlable</em>
                    @endif
                </div>
            @endforeach

            <div><span>Coût du triennat</span><b>{{ $f($totaux['cout_total']) }} F</b>
                <em>N + {{ implode(' + ', $years) }} (CP)</em></div>

            <div><span>Lignes à compléter</span><b class="{{ $totaux['incompletes'] > 0 ? 'pc-positif' : 'pc-nul' }}">
                    {{ $totaux['incompletes'] }}</b>
                <em>sur {{ $totaux['lignes'] }} ligne(s) de l'arbre</em></div>
        </div>

        <p class="pc-aide">
            <b>Pour programmer le CDMT.</b> Choisissez l'année de référence <b>N</b> en haut : le rappel AE/CP vient
            des tâches porteuses de N, et les trois années suivantes — {{ implode(', ', $years) }} — sont saisies
            dans les colonnes <b>AE</b>, <b>CP</b> et <b>LR/MN</b> (part de mesure nouvelle de l'année). Tapez un
            montant, l'écran recompte en direct les sous-totaux de l'arbre, le coût, les mentions manquantes et le
            plafond du CBMT. Puis <b>Enregistrer la programmation</b>, en tête de page ou sous le tableau : les
            cases qui diffèrent de la base sont seules écrites. Un <b>0</b> tapé est une saisie ; <b>effacer</b> une
            case ne touche à rien (la case devient pointillée). Le rattachement, la nature LR/MN et le visa de
            maturité d'une ligne se corrigent depuis la fiche du CDMT, pas ici.
        </p>

        <div class="pc-scroll">
            <table class="pc-table">
                <thead>
                    <tr>
                        <th rowspan="2" style="width:7%">Compte</th>
                        <th rowspan="2">Sous-programme · action · activité · tâche</th>
                        <th rowspan="2" style="width:11%">Service</th>
                        <th rowspan="2" style="width:5%">Nature</th>
                        <th colspan="2">Année N ({{ $annee }}) — rappel</th>
                        @foreach ($years as $y)
                            <th colspan="3">{{ $y }}</th>
                        @endforeach
                        <th rowspan="2" style="width:9%">Coût total</th>
                        <th rowspan="2" style="width:9%">Maturité</th>
                        <th rowspan="2" style="width:9%">Restes</th>
                    </tr>
                    <tr>
                        <th class="num pc-ae">AE</th>
                        <th class="num pc-cp">CP</th>
                        @foreach ($years as $y)
                            @foreach ($axes as $a)
                                <th class="num pc-{{ $a }}">{{ $sens[$a] }}</th>
                            @endforeach
                        @endforeach
                    </tr>
                    @if ($plafond)
                        <tr class="pc-plafond">
                            <td colspan="6" style="font-size:.66rem;color:var(--color-text-tertiary);">
                                Plafond CBMT {{ $plafond['numero'] }} — CP
                            </td>
                            @foreach ($years as $d => $y)
                                <td></td>
                                <td class="num pc-cp">{{ $f($plafond['total']['n_plus_'.$d]['plafond'] ?? 0) }}</td>
                                <td></td>
                            @endforeach
                            <td colspan="3"></td>
                        </tr>
                    @endif
                </thead>
                <tbody>
                    @forelse ($lignes as $l)
                        @php $tache = in_array($l['type'], ['tache', 'libre'], true); @endphp
                        <tr class="pc-{{ $l['type'] }}
                            @if ($tache && $l['reliquat_corbeille']) pc-corbeille @endif
                            @if ($tache && $l['rappel_perime']) pc-perime @endif"
                            wire:key="cdmt-{{ $l['type'] }}-{{ $l['code'] ?? '' }}-{{ $l['cle'] ?? $loop->index }}-{{ $annee }}">

                            @if ($tache)
                                <td class="code">{{ $l['code'] !== '' ? $l['code'] : '—' }}</td>
                                <td class="lib @if ($l['type'] === 'libre') pc-b2 @endif">
                                    @if ($l['code'] === '')
                                        <em style="font-size:.68rem;color:#991b1b;">compte introuvable —</em>
                                    @endif
                                    {{ $l['libelle'] }}
                                    <span class="petit">{{ $l['libelle_titre'] ? '· '.$l['libelle_titre'] : '' }}</span>
                                    @if ($l['reliquat_corbeille'])
                                        <em style="font-size:.68rem;color:#991b1b;">— ligne déjà à la corbeille</em>
                                    @endif
                                </td>
                                <td class="petit">{{ $l['service'] ?: '—' }}</td>
                                <td class="code">{{ $l['nature'] ?: '—' }}</td>
                            @else
                                <td colspan="4" class="pc-b{{ ['sp' => 0, 'action' => 1, 'activite' => 2, 'libres' => 0][$l['type']] }}">
                                    {{ $bandes[$l['type']] }}{{ $l['code'] !== '' ? ' '.$l['code'] : '' }}
                                    — {{ $l['libelle'] !== '' ? $l['libelle'] : ($l['type'] === 'sp' ? 'aucun sous-programme rattaché' : 'non rattaché') }}
                                </td>
                            @endif

                            <td class="num pc-ae">{{ $f($tache ? $l['rappel']['ae'] : $l['totaux']['n_ae']) }}</td>
                            <td class="num pc-cp"
                                @if ($tache && $l['rappel_perime']) title="Le rappel du CDMT diffère des tâches de {{ $annee }} : enregistrez pour l'aligner." @endif
                            >{{ $f($tache ? $l['rappel']['cp'] : $l['totaux']['n_cp']) }}</td>

                            @foreach ($years as $d => $y)
                                @foreach ($axes as $a)
                                    @php $col = 'n_plus_'.$d.'_'.$a; @endphp
                                    <td class="num pc-{{ $a }}
                                        @if ($tache && in_array($y, $l['mn_depasse'], true) && $a === 'mn') pc-mn-excede @endif">
                                        @if ($tache)
                                            @php
                                                $etat_case = 'base';
                                                if (in_array($col, $l['invalide'], true)) $etat_case = 'pc-invalide';
                                                elseif (in_array($col, $l['touchees'], true)) $etat_case = 'pc-touchee';
                                                elseif (in_array($col, $l['videes'], true)) $etat_case = 'pc-videe';
                                            @endphp
                                            <input type="text" inputmode="numeric" autocomplete="off"
                                                   value="{{ $l['affichage'][$col] }}"
                                                   class="pc-in {{ $etat_case }}"
                                                   wire:model.live.debounce.750ms="saisie.{{ $l['cle'] }}.{{ $col }}"
                                                   wire:key="cdmt-{{ $l['cle'] }}-{{ $col }}-{{ $annee }}"
                                                   title="{{ $l['code'] }} · {{ $y }} {{ $sens[$a] }}"
                                                   @if (! $peutSaisir || ($document && ! $document['modifiable'])) disabled @endif>
                                        @else
                                            {{ $f($l['totaux'][$col]) }}
                                        @endif
                                    </td>
                                @endforeach
                            @endforeach

                            @if ($tache)
                                <td class="num">{{ $f($l['cout_total']) }}</td>
                                <td class="petit">
                                    @if ($l['est_investissement'])
                                        <span title="{{ $l['alerte_maturite'] ?? '' }}">
                            {{ $l['maturite'] ?: '🛑 absente' }}
                                        </span>
                                    @else
                                        <span style="color:var(--color-text-quaternary, #9ca3af);">—</span>
                                    @endif
                                </td>
                                <td class="petit {{ $l['complete'] ? 'pc-nul' : 'pc-positif' }}"
                                    @if (! $l['complete']) title="{{ implode(', ', $l['manquants']) }}" @endif
                                >{{ $l['complete'] ? 'complet' : count($l['manquants']).' manque(s)' }}</td>
                            @else
                                <td class="num">{{ $f($l['totaux']['cout_total']) }}</td>
                                <td class="petit">{{ $l['totaux']['lignes'] }} ligne(s)</td>
                                <td class="petit {{ $l['totaux']['incompletes'] > 0 ? 'pc-positif' : 'pc-nul' }}">
                                    {{ $l['totaux']['incompletes'] }} à compléter</td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="18" style="text-align:center;color:var(--color-text-tertiary);padding:1rem;">
                                @if (! $exercice)
                                    Aucun exercice {{ $annee }} : la grille ne peut rappeler aucune année de référence.
                                @elseif ($search)
                                    Aucune tâche de {{ $annee }} ne correspond à « {{ $search }} ».
                                @else
                                    Aucune tâche porteuse pour {{ $annee }} : le rappel N est vide, donc rien à programmer.
                                    Saisissez d'abord le budget de l'année (module Budget) ou choisissez une autre année.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($lignes !== [])
                    <tfoot>
                        <tr>
                            <td colspan="4">
                                Total de l'arbre — {{ $totaux['lignes'] }} imputation(s)
                                @if ($search), filtre « {{ $search }} » appliqué à l'affichage seulement @endif
                            </td>
                            <td class="num pc-ae">{{ $f($totaux['n_ae']) }}</td>
                            <td class="num pc-cp">{{ $f($totaux['n_cp']) }}</td>
                            @foreach ($years as $d => $y)
                                @foreach ($axes as $a)
                                    <td class="num pc-{{ $a }}">{{ $f($totaux['n_plus_'.$d.'_'.$a]) }}</td>
                                @endforeach
                            @endforeach
                            <td class="num">{{ $f($totaux['cout_total']) }}</td>
                            <td class="petit">{{ $modifs['frappees'] }} case(s) frappée(s)</td>
                            <td class="petit {{ $totaux['incompletes'] > 0 ? 'pc-positif' : 'pc-nul' }}">
                                {{ $totaux['incompletes'] }} à compléter</td>
                        </tr>
                        @if ($totauxLibres['lignes'] > 0)
                            <tr>
                                <td colspan="4">Mesures nouvelles hors tâche (non comprises dans le total ci-dessus)</td>
                                <td class="num pc-ae">{{ $f($totauxLibres['n_ae']) }}</td>
                                <td class="num pc-cp">{{ $f($totauxLibres['n_cp']) }}</td>
                                @foreach ($years as $d => $y)
                                    @foreach ($axes as $a)
                                        <td class="num pc-{{ $a }}">{{ $f($totauxLibres['n_plus_'.$d.'_'.$a]) }}</td>
                                    @endforeach
                                @endforeach
                                <td class="num">{{ $f($totauxLibres['cout_total']) }}</td>
                                <td class="petit" colspan="2">{{ $totauxLibres['lignes'] }} ligne(s)</td>
                            </tr>
                        @endif
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($lignes !== [])
            <div class="pc-actions">
                <x-filament::button color="success" icon="heroicon-o-check-circle" wire:click="enregistrer">
                    Enregistrer la programmation
                </x-filament::button>

                <x-filament::button color="gray" icon="heroicon-o-arrow-uturn-left"
                                    outlined wire:click="recharger">
                    Annuler les frappes
                </x-filament::button>

                <span>{{ $modifs['modifiees'] }} case(s) à écrire sur {{ $totaux['lignes'] }} imputation(s)
                    — {{ $modifs['lignes'] }} ligne(s) concernée(s)
                    @if ($modifs['videes']) · {{ $modifs['videes'] }} case(s) vidée(s), non touchée(s) @endif
                    @if ($modifs['invalide']) · {{ $modifs['invalide'] }} frappe(s) non conforme(s) @endif
                    — programmation {{ implode(', ', $years) }}.</span>
            </div>
        @endif

        <div class="pc-blocs">
            @if ($plafond)
                <div class="pc-bloc">
                    <h3>Plafond CBMT {{ $plafond['numero'] }} — CP programmés par titre</h3>
                    <table>
                        <thead>
                            <tr>
                                <th>Titre</th>
                                @foreach ($years as $y)
                                    <th>{{ $y }}<br>plafond / programmé</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plafond['lignes'] as $p)
                                <tr>
                                    <td>{{ $p['libelle'] }}@if ($p['sans_plafond']) <em style="color:#b45309;">— sans plafond</em>@endif</td>
                                    @foreach ($years as $d => $y)
                                        <td>
                                            {{ $f($p['annees'][$d]['plafond']) }} /
                                            <span class="{{ $ecart($p['annees'][$d]['ecart']) }}">
                                                {{ $f($p['annees'][$d]['programme']) }}</span>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>Total</td>
                                @foreach ($years as $d => $y)
                                    <td class="{{ $ecart($plafond['total']['n_plus_'.$d]['ecart']) }}">
                                        {{ $f($plafond['total']['n_plus_'.$d]['ecart']) }}
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    </table>
                    <p class="petit" style="margin:.5rem 0 0;">
                        L'écart est <b>plafond − programmé</b> : négatif, la programmation du titre dépasse le
                        cadrage. Le CDMT reste enregistrable — l'arbitrage appartient au cadrage, et l'écart est
                        écrit ici pour être repris dans le rapport CBMT/CDMT.
                    </p>
                </div>
            @endif

            <div class="pc-bloc">
                <h3>Contrôle collectif — tâches de {{ $annee }} face à l'état des crédits</h3>
                <table>
                    <tbody>
                        <tr><td>Collectif (CP par compte)</td><td>{{ $f($collectif['total_collectif']) }}</td></tr>
                        <tr><td>Tâches porteuses (CP)</td><td>{{ $f($collectif['total_prevu']) }}</td></tr>
                        <tr><td>Écart</td>
                            <td class="{{ $ecart($collectif['ecart']) }}">{{ $f($collectif['ecart']) }}</td></tr>
                    </tbody>
                </table>
                <p style="margin:.5rem 0 .3rem;">
                    {{ count($collectif['codes']) }} compte(s) en écart,
                    {{ count($collectif['sans_collectif']) }} sans ligne de collectif,
                    {{ count($collectif['sans_tache']) }} compte(s) du collectif sans tâche.
                </p>
                @if ($collectif['codes'] !== [])
                    <table>
                        <thead>
                            <tr><th>Compte</th><th>Collectif</th><th>Tâches</th><th>Écart</th></tr>
                        </thead>
                        <tbody>
                            @foreach (array_slice($collectif['codes'], 0, 12) as $c)
                                <tr>
                                    <td>{{ $c['code'] }}</td>
                                    <td>{{ $f($c['collectif']) }}</td>
                                    <td>{{ $f($c['prevu_cp']) }} ({{ $c['taches'] }})</td>
                                    <td class="{{ $ecart($c['ecart']) }}">{{ $f($c['ecart']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if (count($collectif['codes']) > 12)
                        <p class="petit" style="margin:.4rem 0 0;">
                    … {{ count($collectif['codes']) - 12 }} compte(s) de plus, sur l'état de collectif.</p>
                    @endif
                @endif
                <p class="petit" style="margin:.5rem 0 0;">
                    Le collectif n'est pas la source de la programmation : cet écart est dit, jamais opposé à la saisie.
                </p>
            </div>

            @if ($defauts !== [])
                <div class="pc-bloc">
                    <h3>Défauts lus sur {{ $annee }} — {{ count($defauts) }}</h3>
                    <ul>
                        @foreach ($defauts as $defaut)
                            <li>{{ $defaut['message'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="pc-bloc">
                <h3>Lecture de la grille</h3>
                <ul>
                    <li><b>Grain.</b> Une ligne = une tâche porteuse de {{ $annee }} (sous-tâche, ou tâche sans
                        enfant). Le compte et le titre viennent de sa nomenclature.</li>
                    <li><b>Année N.</b> Rappel AE/CP lu sur les tâches, jamais ressaisi. Une case orange signale un
                        rappel du CDMT différent des tâches : enregistrez pour l'aligner.</li>
                    <li><b>AE · CP · LR/MN.</b> {{ $annee + 1 }} à {{ $annee + 3 }}. LR/MN est la <i>part</i> de
                        mesure nouvelle de l'année : elle ne peut dépasser les CP de la même année (refusée à
                        l'enregistrement, marquée rouge à l'écran).</li>
                    <li><b>Plafond.</b> Recompté à chaque frappe, titre par titre et année par année, face au CBMT
                        {{ $plafond['numero'] ?? 'absent' }}.</li>
                    <li><b>Sous-totaux.</b> Toujours ceux de toutes les lignes du niveau : le filtre ne déplace
                        aucun total, il ne fait que masquer des lignes.</li>
                </ul>
            </div>
        </div>

        <p class="pc-note">
            <b>Note.</b> Les montants se saisissent en francs entiers, sans signe négatif : une frappe non conforme
            bloque l'enregistrement et est nommée. La grille écrit dans le CDMT {{ $document ? $document['numero'].' (version '.$document['version'].')' : 'de '. $annee.', créé au premier enregistrement' }}
            — créer une ligne y attache la reconduction de l'AE et des CP de la tâche sur les trois années : les
            cases non touchées ressortent remplies, ce ne sont pas des zéros. Un investissement déclaré à la main
            sans visa de maturité est refusé par son nom, et se corrige depuis la fiche du document (onglet Lignes).
            Le total de l'arbre exclut les mesures nouvelles hors tâche, comptées à
            part ; le coût du triennat est rappel N + les CP des trois années. Pour l'état complet du triennat et ses
            exports, voir le rapport CBMT/CDMT.
        </p>
    </div>
</x-filament-panels::page>

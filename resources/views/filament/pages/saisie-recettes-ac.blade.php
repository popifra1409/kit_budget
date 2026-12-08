<x-filament-panels::page>

    @php
        $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
        $ecart = fn ($v) => $v > 0.5 ? 'sa-positif' : ($v < -0.5 ? 'sa-negatif' : 'sa-nul');
    @endphp

    <style>
        .sa-wrap { font-family: inherit; }
        .sa-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; margin-bottom: 1rem; }
        .sa-bar select, .sa-bar input {
            background: var(--color-background-secondary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-md);
            padding: .35rem .6rem; font-size: .82rem;
            color: var(--color-text-primary);
        }
        .sa-bar input { min-width: 220px; }

        .sa-kpi { display: grid; grid-template-columns: repeat(4, 1fr); gap: .75rem; margin-bottom: 1rem; }
        @media (max-width: 768px) { .sa-kpi { grid-template-columns: repeat(2, 1fr); } }
        .sa-kpi > div {
            background: var(--color-background-secondary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-lg);
            padding: .8rem 1rem;
        }
        .sa-kpi b { display: block; font-size: 1.05rem; font-variant-numeric: tabular-nums; }
        .sa-kpi span { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em;
            color: var(--color-text-tertiary); }

        .sa-bandeau {
            border: 1px solid var(--color-border-tertiary);
            border-left: 4px solid #b45309;
            background: var(--color-background-secondary);
            border-radius: var(--border-radius-md);
            padding: .6rem .9rem; font-size: .8rem; margin-bottom: 1rem;
        }

        table.sa-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        .sa-table th, .sa-table td {
            border: 1px solid var(--color-border-tertiary);
            padding: .3rem .5rem; vertical-align: middle;
        }
        .sa-table thead th {
            background: var(--color-background-secondary);
            font-size: .7rem; text-transform: uppercase; letter-spacing: .03em;
            color: var(--color-text-secondary);
        }
        .sa-table .num { text-align: right; font-variant-numeric: tabular-nums; }
        .sa-table .code { text-align: center; white-space: nowrap; color: var(--color-text-secondary); }
        .sa-emis { color: #1e40af; }
        .sa-reel { color: #166534; }
        .sa-ac { color: #7c2d12; }
        .sa-positif { color: #b45309; }
        .sa-negatif { color: #991b1b; }
        .sa-nul { color: var(--color-text-tertiary); }
        .sa-table tfoot td { font-weight: 700; background: var(--color-background-secondary); }

        .sa-table input.sa-in {
            width: 120px; text-align: right; font-variant-numeric: tabular-nums;
            background: var(--color-background-primary);
            border: 1px solid var(--color-border-tertiary);
            border-radius: var(--border-radius-md);
            padding: .2rem .4rem; font-size: .8rem; color: var(--color-text-primary);
        }
        .sa-in:focus { outline: 2px solid #7c2d12; outline-offset: -1px; }
        .sa-in.sa-invalide { border-color: #991b1b; background: #fef2f2; }
        .sa-ligne-sans-cellule td { opacity: .55; }
        .sa-note { font-size: .72rem; color: var(--color-text-tertiary); margin-top: .9rem; line-height: 1.5; }

        .sa-aide {
            font-size: .78rem; line-height: 1.55; margin: 0 0 .7rem;
            padding: .55rem .75rem;
            border-left: 3px solid #7c2d12;
            background: var(--color-background-secondary);
            border-radius: var(--border-radius-md);
        }
        .sa-actions {
            display: flex; flex-wrap: wrap; align-items: center; gap: .8rem;
            margin-top: 1rem; padding-top: .9rem;
            border-top: 1px solid var(--color-border-tertiary);
        }
        .sa-actions span { font-size: .76rem; color: var(--color-text-tertiary); }
    </style>

    <div class="sa-wrap">

        <div class="sa-bar">
            <select wire:change="changerExercice($event.target.value)">
                @foreach ($exercices as $id => $annee)
                    <option value="{{ $id }}" @selected($id == $exerciceId)>Exercice {{ $annee }}</option>
                @endforeach
            </select>

            @if (count($previsions) > 1)
                <select wire:change="changerPrevision($event.target.value)">
                    @foreach ($previsions as $id => $libelle)
                        <option value="{{ $id }}" @selected($id == $previsionId)>{{ $libelle }}</option>
                    @endforeach
                </select>
            @endif

            <select wire:change="changerMois($event.target.value)" title="Mois du registre">
                @foreach ($moisLabels as $m => $label)
                    <option value="{{ $m }}" @selected($m == $mois)>{{ $label }}</option>
                @endforeach
            </select>

            <input type="text" wire:model.live.debounce.300ms="search"
                   placeholder="🔍 Filtrer un compte ou un libellé…">

            @if ($search)
                <button wire:click="$set('search', '')"
                        style="background:none;border:none;cursor:pointer;color:var(--color-text-tertiary);">✕</button>
            @endif
        </div>

        @if ($colonneAbsente)
            <div class="sa-bandeau">
                Cette base ne porte pas encore la colonne <b>montant_percu_ac</b> : le registre est consultable
                en lecture seule. Jouer la migration
                <code>2026_12_04_000001_montant_percu_ac_mensuelle</code> avant toute saisie.
            </div>
        @elseif (! $peutSaisir)
            <div class="sa-bandeau">
                Lecture seule : la permission <b>update_prevision_recette</b> est nécessaire pour enregistrer
                le registre de l'AC.
            </div>
        @endif

        <div class="sa-kpi">
            <div><span>Émissions du mois</span><b class="sa-emis">{{ $f($totaux['attendu']) }} F</b></div>
            <div><span>Recettes réelles</span><b class="sa-reel">{{ $f($totaux['encaisse']) }} F</b></div>
            <div><span>Perçues par l'AC</span><b class="sa-ac">{{ $f($totaux['ac']) }} F</b></div>
            <div><span>Écart AC − réelles</span>
                <b>{{ $f($totaux['ac'] - $totaux['encaisse']) }} F</b></div>
        </div>

        <p class="sa-aide">
            <b>Pour enregistrer le mois.</b> Choisir le mois en haut, taper ce que l'Agent Comptable a perçu
            dans la colonne <b>Recettes de l'AC</b>, puis cliquer sur <b>Enregistrer le mois</b> — en tête de page
            ou sous le tableau. Le compteur de la barre basse rappelle les cases portant un montant et le
            total du mois.
        </p>

        <table class="sa-table">
            <thead>
                <tr>
                    <th style="width:7%">Compte</th>
                    <th>Désignation</th>
                    <th style="width:10%" class="num">Prévu<br>du mois</th>
                    <th style="width:12%" class="num sa-emis">T. Émissions</th>
                    <th style="width:12%" class="num sa-reel">T. Recettes<br>réelles</th>
                    <th style="width:13%" class="num sa-ac">Recettes<br>de l'AC</th>
                    <th style="width:11%" class="num">Écart<br>Émis − Réel</th>
                    <th style="width:11%" class="num">Écart<br>AC − Réel</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($data as $r)
                    <tr @class(['sa-ligne-sans-cellule' => $r['sansCellule']])>
                        <td class="code">{{ $r['code'] }}</td>
                        <td>{{ $r['libelle'] }}
                            @if ($r['sansCellule'])
                                <em style="font-size:.68rem;color:#b45309;">— mois absent</em>
                            @endif
                        </td>
                        <td class="num">{{ $f($r['prevu']) }}</td>
                        <td class="num sa-emis">{{ $f($r['attendu']) }}</td>
                        <td class="num sa-reel">{{ $f($r['encaisse']) }}</td>
                        <td class="num">
                            <input type="text" inputmode="numeric" autocomplete="off"
                                   value="{{ $r['frappe'] }}"
                                   class="sa-in @if ($r['invalide']) sa-invalide @endif"
                                   wire:model.live.debounce.500ms="saisie.{{ $r['id'] }}"
                                   wire:key="ac-{{ $r['id'] }}-{{ $mois }}-{{ $previsionId }}"
                                   placeholder="—"
                                   @if ($colonneAbsente || ! $peutSaisir) disabled @endif>
                        </td>
                        <td class="num {{ $ecart($r['ecartEmisReel']) }}">{{ $f($r['ecartEmisReel']) }}</td>
                        <td class="num {{ $ecart($r['ecartAcReel']) }}">{{ $f($r['ecartAcReel']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align:center;color:var(--color-text-tertiary);padding:1rem;">
                            Aucune ligne de prévision de recettes pour cet exercice
                            — saisir d'abord une prévision et régénérer ses 12 mois.
                        </td>
                    </tr>
                @endforelse
            </tbody>
            @if (count($data) > 0)
                <tfoot>
                    <tr>
                        <td colspan="3">{{ $totaux['lignes'] }} imputation(s), {{ $totaux['saisies'] }} ligne(s) portée(s) par la frappe</td>
                        <td class="num sa-emis">{{ $f($totaux['attendu']) }}</td>
                        <td class="num sa-reel">{{ $f($totaux['encaisse']) }}</td>
                        <td class="num sa-ac">{{ $f($totaux['ac']) }}</td>
                        <td class="num {{ $ecart($totaux['attendu'] - $totaux['encaisse']) }}">
                            {{ $f($totaux['attendu'] - $totaux['encaisse']) }}</td>
                        <td class="num {{ $ecart($totaux['ac'] - $totaux['encaisse']) }}">
                            {{ $f($totaux['ac'] - $totaux['encaisse']) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>

        @if (count($data) > 0)
            <div class="sa-actions">
                <x-filament::button color="success" icon="heroicon-o-check-circle"
                                    wire:click="enregistrer">
                    Enregistrer le mois
                </x-filament::button>

                <x-filament::button color="gray" icon="heroicon-o-arrow-uturn-left"
                                    outlined wire:click="recharger">
                    Annuler les frappes
                </x-filament::button>

                <span>{{ collect($data)->filter(fn ($r) => $r['frappe'] !== '')->count() }}
                    case(s) portant un montant sur {{ $totaux['lignes'] }}
                    — total du mois {{ mb_strtolower($moisLabels[$mois]) }} : {{ $f($totaux['ac']) }} F.</span>
            </div>
        @endif

        <p class="sa-note">
            <b>Note de lecture.</b> T. Émissions = montant émis des recettes saisies du mois
            (constaté à défaut d'encaissé), T. Recettes réelles = montant encaissé saisi dans le logiciel
            de gestion, Recettes de l'AC = montant porté au registre de l'Agent Comptable.
            Écart Émis − Réel = émission − encaissé (le reste à recouvrer du mois) ;
            Écart AC − Réel = perçu par l'AC − encaissé — positif quand le registre porte plus que la saisie,
            négatif quand la caisse a encaissé un montant que l'AC n'a pas porté.
            Une case vide laisse la perception à <b>NULL</b> — rien n'est porté ;
            un <b>0</b> tapé est une perception nulle saisie. Le GAB du tableau de suivi reste, lui,
            émission − perçu AC : les deux chiffres diffèrent de l'écart Émis − Réel du mois.
        </p>
    </div>
</x-filament-panels::page>

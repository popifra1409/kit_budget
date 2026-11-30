<?php

namespace App\Services\Budget;

use App\Models\Exercice;
use App\Models\PrevisionRecetteMensuelle;
use App\Models\RecetteReelle;
use Illuminate\Support\Collection;

/**
 * État des recettes réelles SAISIES, pour le contrôle de la saisie (pointage avec les pièces).
 *
 * Deux rendus :
 *  - « Par ligne de recettes » : une grille par CODE de nomenclature — les saisies d'un même code
 *    sont regroupées et sommées, rangées sous le bandeau de leur groupe de nomenclature, avec un
 *    sous-total par groupe. C'est l'état que l'on imprime pour pointer une période ;
 *  - « Par débiteur » et « Chronologique » : le tableau détaillé, une ligne par recette saisie
 *    (numéro, date, pièce) — le seul où le numéro et la date ont un sens.
 *
 * La sélection de recettes (impression groupée) reste détaillée : le pointage porte sur les pièces.
 */
class EtatRecettesSaisiesService
{
    public const MOIS = [1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
        7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'];

    public const REGROUPEMENTS = ['ligne' => 'Par ligne de recettes', 'debiteur' => 'Par débiteur / payeur', 'chronologique' => 'Chronologique'];

    public const PERIODES = ['mois' => 'Mois', 'trimestre' => 'Trimestre', 'semestre' => 'Semestre', 'annee' => 'Année entière'];

    /** Ordinaux français des tranches de l'année : « 2e trimestre », « 2d semestre ». */
    public const ORDINAUX = [1 => '1er', 2 => '2d', 3 => '3e', 4 => '4e'];

    /** Panier final de la grille : une ligne sans groupe doit rester imprimable. */
    public const SANS_GROUPE = 'Sans groupe de nomenclature';

    /** Options du second champ de la période, selon le type choisi. */
    public static function optionsPeriode(string $type): array
    {
        return match ($type) {
            'trimestre' => [1 => '1er trimestre — janvier à mars', 2 => '2e trimestre — avril à juin',
                3 => '3e trimestre — juillet à septembre', 4 => '4e trimestre — octobre à décembre'],
            'semestre' => [1 => '1er semestre — janvier à juin', 2 => '2d semestre — juillet à décembre'],
            'annee' => [1 => 'Les douze mois'],
            default => self::MOIS,
        };
    }

    /**
     * Résout le type de période et sa tranche en mois à filtrer + libellé d'en-tête.
     *
     * « Année entière » ne filtre aucun mois : une recette saisie hors des douze mois retenus
     * doit rester imprimable plutôt que disparaître d'un total annuel.
     *
     * @return array{mois: list<int>|null, libelle: string}
     */
    public static function periode(string $type, ?int $valeur, int $annee): array
    {
        $mois = match ($type) {
            'trimestre' => $valeur ? range(3 * ($valeur - 1) + 1, 3 * $valeur) : null,
            'semestre' => $valeur ? range(6 * ($valeur - 1) + 1, 6 * $valeur) : null,
            'annee' => null,
            default => $valeur ? [$valeur] : null,
        };

        if ($mois !== null) {
            $mois = array_values(array_filter($mois, fn(int $m): bool => isset(self::MOIS[$m])));
            $libelle = match ($type) {
                'trimestre', 'semestre' => self::ORDINAUX[$valeur] . ' ' . mb_strtolower($type) . ' ' . $annee
                    . ' (' . self::MOIS[$mois[0]] . ' à ' . self::MOIS[end($mois)] . ')',
                default => self::MOIS[$valeur] . ' ' . $annee,
            };

            return ['mois' => $mois, 'libelle' => $libelle];
        }

        return ['mois' => null, 'libelle' => 'Année ' . $annee];
    }

    /**
     * @param array|null $mois mois de l'exercice (1..12) ; null = tous les mois de l'exercice
     * @param array|null $ids  recettes précises (impression d'une sélection) ; prioritaire sur les autres filtres
     */
    public function construire(?int $exerciceId, ?array $mois = null, string $regroupement = 'ligne',
                               ?int $tiersId = null, ?array $ids = null, ?string $libellePeriode = null): array
    {
        // withTrashed() sur la ligne et la nomenclature : une recette ancienne dont la nomenclature est
        // passée à la corbeille doit tout de même se ranger dans son groupe, pas en « sans groupe ».
        $recettes = RecetteReelle::query()
            ->with([
                'tiers',
                'previsionRecetteMensuelle.lignePrevisionRecette'        => fn ($q) => $q->withTrashed(),
                'previsionRecetteMensuelle.lignePrevisionRecette.nomenclature' => fn ($q) => $q->withTrashed(),
                'previsionRecetteMensuelle.lignePrevisionRecette.nomenclature.groupe',
            ])
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->when(! $ids && $exerciceId, fn ($q) => $q->where('exercice_id', $exerciceId))
            ->when(! $ids && $mois, fn ($q) => $q->whereIn('mois', $mois))
            ->when(! $ids && $tiersId, fn ($q) => $q->where('tiers_recette_id', $tiersId))
            ->where('statut', '!=', 'prevue')
            ->orderBy('mois')->orderBy('date_recette')->orderBy('numero')
            ->get()
            ->map(function ($r) {
                $groupe = $r->previsionRecetteMensuelle?->lignePrevisionRecette?->nomenclature?->groupe;

                return [
                    'id'         => $r->id,
                    'numero'     => $r->numero,
                    'date'       => $r->date_recette,
                    'mois'       => (int) $r->mois,
                    'code'       => trim((string) $r->code_nomenclature),
                    'ligne'      => $r->previsionRecetteMensuelle?->lignePrevisionRecette?->libelle_nomenclature ?? $r->libelle,
                    'ligne_id'   => $r->previsionRecetteMensuelle?->ligne_prevision_recette_id,
                    'groupe'     => $groupe?->libelle ?? self::SANS_GROUPE,
                    'groupe_code' => $groupe?->code,
                    'groupe_ordre' => $groupe?->ordre ?? PHP_INT_MAX,
                    'debiteur'   => $r->tiers?->nom ?? $r->payeur ?? '—',
                    'attendu'    => (float) ($r->montant_constate ?? $r->montant),
                    'encaisse'   => (float) $r->montant,
                    'rar'        => (float) $r->reste_a_recouvrer,
                    'mode'       => $r->mode_paiement,
                    'reference'  => $r->reference_paiement,
                    'statut'     => RecetteReelle::STATUTS[$r->statut] ?? $r->statut,
                    'observations' => $r->observations,
                ];
            });

        // La prévision est celle d'une période de l'exercice : sans exercice retenu (sélection) ou
        // avec un filtre débiteur (qui ne porte que sur une partie des saisies de la ligne), la
        // comparaison n'a plus de sens — c'est le tableau détaillé qui rend l'état.
        $grille = $regroupement === 'ligne' && ! $ids && ! $tiersId && $exerciceId;

        $sections = $grille ? [] : match ($regroupement) {
            'debiteur' => $this->sectionsPlates($recettes->groupBy('debiteur')->sortKeys()),
            'chronologique' => $this->sectionsPlates($recettes->groupBy(fn ($r) => self::MOIS[$r['mois']] ?? $r['mois'])),
            default => $this->sectionsPlates(collect(['Recettes saisies' => $recettes])),
        };

        return [
            'exercice'     => $exerciceId ? Exercice::find($exerciceId) : null,
            'mois'         => $mois,
            'periode_libelle' => $libellePeriode ?? ($mois
                ? implode(', ', array_map(fn ($m) => self::MOIS[$m] ?? $m, $mois))
                : null),
            'regroupement' => self::REGROUPEMENTS[$regroupement] ?? $regroupement,
            'selection'    => (bool) $ids,
            'grille'       => $grille ? $this->parCode($recettes, $exerciceId, $mois) : null,
            'sections'     => $sections,
            'totaux' => [
                'nombre'   => $recettes->count(),
                'attendu'  => (float) $recettes->sum('attendu'),
                'encaisse' => (float) $recettes->sum('encaisse'),
                'rar'      => (float) $recettes->sum('rar'),
            ],
            'controle' => $grille ? collect() : $this->controlePrevu($recettes, $exerciceId, $mois),
        ];
    }

    /**
     * La grille par code : les saisies d'une même imputation sont additionnées, la prévision de
     * la période ajoutée, et l'ensemble rangé sous le bandeau de son groupe de nomenclature.
     *
     * Un code prévu sans aucune saisie reste imprimé (c'est l'oubli à signaler) ; un code saisi
     * sans prévision pour la période aussi. L'écart est la différence Attendu − Encaissé plutôt que
     * la somme des restes à recouvrer : un encaissement supérieur à l'attendu doit se lire en
     * négatif au lieu de s'effacer dans un total.
     *
     * @return array{groupes: list<array>, lignes: list<array>, totaux: array}
     */
    protected function parCode(Collection $recettes, int $exerciceId, ?array $mois): array
    {
        $codes = [];

        // Le groupe retenu pour un code est celui de sa ligne de prévision, qui porte la
        // nomenclature ; les saisies ne rattachent pas la nomenclature ( colonne vide partout).
        foreach ($this->previsionsDePeriode($exerciceId, $mois) as $mensuelle) {
            $ligne = $mensuelle->lignePrevisionRecette;
            $code = trim((string) $ligne?->code_nomenclature);
            if ($code === '') {
                continue;
            }

            $groupe = $ligne?->nomenclature?->groupe;
            $this->case($codes, $code, $ligne?->libelle_nomenclature,
                $groupe?->libelle ?? self::SANS_GROUPE, $groupe?->ordre ?? PHP_INT_MAX);
            $codes[$code]['prevision'] += (float) $mensuelle->montant_prevu;
        }

        foreach ($recettes as $r) {
            $code = $r['code'] !== '' ? $r['code'] : '(sans imputation)';
            $this->case($codes, $code, $r['ligne'], $r['groupe'], $r['groupe_ordre']);
            $codes[$code]['attendu'] += $r['attendu'];
            $codes[$code]['encaisse'] += $r['encaisse'];
            $codes[$code]['nombre']++;
        }

        $lignes = [];
        foreach ($codes as $code => $c) {
            // Une clé numérique devient un entier côté PHP : sans ce cast, une imputation à
            // zéro initial (010203) s'imprimerait 10203 et son tri serait faux.
            $c['code'] = (string) $code;
            if ($c['nombre'] === 0 && $c['prevision'] <= 0 && $c['attendu'] <= 0 && $c['encaisse'] <= 0) {
                // Ni prévision sur la période ni saisie : rien à pointer, rien à additionner.
                continue;
            }

            $c['ecart'] = round($c['attendu'] - $c['encaisse'], 2);
            $c['taux'] = $this->taux($c['prevision'], $c['encaisse']);
            $c['observation'] = $this->observation($c);
            $lignes[] = $c;
        }

        // ordre du groupe, puis code en numérique paddingé (l'ordre lexicographique placerait 601 avant 61)
        usort($lignes, fn (array $a, array $b) => [$a['groupe_ordre'], $a['tri']] <=> [$b['groupe_ordre'], $b['tri']]);

        $groupes = [];
        foreach ($lignes as $ligne) {
            if (! isset($groupes[$ligne['groupe']])) {
                $groupes[$ligne['groupe']] = ['libelle' => $ligne['groupe'], 'groupe_ordre' => $ligne['groupe_ordre'],
                    'lignes' => [], 'prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'nombre' => 0, 'codes' => 0];
            }

            $groupes[$ligne['groupe']]['lignes'][] = $ligne;
            $groupes[$ligne['groupe']]['codes']++;
            $this->accumuler($groupes[$ligne['groupe']], $ligne);
        }

        $groupes = array_values($groupes);
        usort($groupes, fn (array $a, array $b) => $a['groupe_ordre'] <=> $b['groupe_ordre'] ?: strcmp($a['libelle'], $b['libelle']));

        $totaux = ['prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'ecart' => 0.0, 'nombre' => 0, 'codes' => 0];
        foreach ($groupes as &$groupe) {
            $this->accumuler($totaux, $groupe);
            $totaux['codes'] += $groupe['codes'];
            $groupe['ecart'] = round($groupe['attendu'] - $groupe['encaisse'], 2);
            $groupe['taux'] = $this->taux($groupe['prevision'], $groupe['encaisse']);
        }
        unset($groupe);

        $totaux['ecart'] = round($totaux['attendu'] - $totaux['encaisse'], 2);
        $totaux['taux'] = $this->taux($totaux['prevision'], $totaux['encaisse']);

        return ['groupes' => $groupes, 'lignes' => $lignes, 'totaux' => $totaux];
    }

    /**
     * Ouvre (ou retrouve) la case d'un code. Une réplique du même code — la nomenclature en porte
     * — ne remplace pas l'en-tête déjà renseigné : seule la première lecture affichée compte.
     *
     * @param array<string, array> $codes
     */
    protected function case(array &$codes, string $code, ?string $libelle, string $groupe, int $groupeOrdre): void
    {
        if (! isset($codes[$code])) {
            $codes[$code] = ['code' => $code, 'tri' => str_pad($code, 6, '0'),
                'libelle' => $this->propre((string) $libelle), 'groupe' => $groupe, 'groupe_ordre' => $groupeOrdre,
                'prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'ecart' => 0.0, 'nombre' => 0];

            return;
        }

        $codes[$code]['libelle'] = $codes[$code]['libelle'] !== '' ? $codes[$code]['libelle'] : $this->propre((string) $libelle);
        $codes[$code]['groupe'] = $codes[$code]['groupe'] === self::SANS_GROUPE ? $groupe : $codes[$code]['groupe'];
        $codes[$code]['groupe_ordre'] = $codes[$code]['groupe_ordre'] === PHP_INT_MAX ? $groupeOrdre : $codes[$code]['groupe_ordre'];
    }

    /** @param array<string, int|float> $total */
    protected function accumuler(array &$total, array $ligne): void
    {
        foreach (['prevision', 'attendu', 'encaisse'] as $cle) {
            $total[$cle] += (float) $ligne[$cle];
        }

        $total['nombre'] += (int) $ligne['nombre'];
    }

    /** @param array<string, int|float> $ligne */
    protected function taux(float $prevision, float $encaisse): ?float
    {
        return $prevision > 0 ? round($encaisse / $prevision * 100, 1) : null;
    }

    /**
     * Ce que l'impression doit signaler à l'agent : la colonne reste sinon libre à écrire à la main.
     *
     * @param array<string, mixed> $ligne
     */
    protected function observation(array $ligne): string
    {
        if ($ligne['nombre'] === 0) {
            return $ligne['prevision'] > 0 ? 'Aucune saisie : oubli ?' : '';
        }

        if ($ligne['prevision'] <= 0) {
            return 'Sans prévision pour la période : vérifier l\'imputation';
        }

        if ($ligne['encaisse'] > $ligne['attendu']) {
            return 'Encaissé supérieur à l\'attendu';
        }

        return '';
    }

    /** Les prévisions mensuelles de la période, avec leur ligne et la nomenclature de cette ligne. */
    protected function previsionsDePeriode(int $exerciceId, ?array $mois): Collection
    {
        return PrevisionRecetteMensuelle::with([
                'lignePrevisionRecette' => fn ($q) => $q->withTrashed(),
                'lignePrevisionRecette.nomenclature' => fn ($q) => $q->withTrashed(),
                'lignePrevisionRecette.nomenclature.groupe',
            ])
            ->where('exercice_id', $exerciceId)
            ->when($mois, fn ($q) => $q->whereIn('mois', $mois))
            ->get();
    }

    /**
     * Un seul niveau : « Par ligne de recettes » est le seul regroupement à afficher
     * les bandeaux de groupe de nomenclature ; les autres rendent exactement l'état plat d'avant.
     *
     * @return list<array{libelle: ?string, lignes: array}>
     */
    protected function sectionsPlates(Collection $groupes): array
    {
        return $groupes->map(function (Collection $g, $libelle) {
            $totaux = $this->totaux($g);

            return ['libelle' => null, 'lignes' => [
                ['libelle' => (string) $libelle, 'recettes' => $g->values()] + $totaux,
            ]] + $totaux;
        })->values()->all();
    }

    /** @return array{nombre: int, attendu: float, encaisse: float, rar: float} */
    protected function totaux(Collection $recettes): array
    {
        return [
            'nombre'   => $recettes->count(),
            'attendu'  => (float) $recettes->sum('attendu'),
            'encaisse' => (float) $recettes->sum('encaisse'),
            'rar'      => (float) $recettes->sum('rar'),
        ];
    }

    /** Par ligne de recettes : prévu des mois retenus face à l'encaissé saisi. */
    protected function controlePrevu(Collection $recettes, ?int $exerciceId, ?array $mois): Collection
    {
        if (!$exerciceId) {
            return collect();
        }

        $prevus = $this->previsionsDePeriode($exerciceId, $mois)->groupBy('ligne_prevision_recette_id');

        return $prevus->map(function ($m, $ligneId) use ($recettes) {
            $l = $m->first()->lignePrevisionRecette;
            $saisi = (float) $recettes->where('ligne_id', $ligneId)->sum('encaisse');
            $prevu = (float) $m->sum('montant_prevu');

            return [
                'code' => $l?->code_nomenclature, 'libelle' => $l?->libelle_nomenclature,
                'prevu' => $prevu, 'encaisse' => $saisi, 'ecart' => $saisi - $prevu,
                'taux' => $prevu > 0 ? round($saisi / $prevu * 100, 1) : null,
                'nombre' => $recettes->where('ligne_id', $ligneId)->count(),
            ];
        })
            ->filter(fn ($c) => $c['prevu'] > 0 || $c['encaisse'] > 0)
            ->sortBy('code')->values();
    }

    /** Les libellés de la nomenclature portent des espaces parasites. */
    protected function propre(string $texte): string
    {
        return trim(preg_replace('/\s+/u', ' ', $texte) ?? $texte);
    }
}

<?php

namespace App\Services\Budget;

use App\Models\Exercice;
use App\Models\GroupeNomenclature;
use App\Models\PrevisionRecetteMensuelle;
use App\Models\RecetteReelle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * État des recettes réelles SAISIES, pour le contrôle de la saisie (pointage avec les pièces).
 *
 * Deux rendus :
 *  - « Par ligne de recettes » : une grille par CODE de nomenclature — les saisies d'un même code
 *    sont regroupées et sommées, rangées sous le bandeau de leur groupe de nomenclature, avec un
 *    sous-total par groupe. C'est l'état que l'on imprime pour pointer une période ;
 *  - « Par mois » : la MÊME grille, mais la ligne est le mois de l'exercice. Les colonnes ne
 *    changent pas et les douze lignes ferment sur le TOTAL de la grille par imputation ; ce grain
 *    seul rend les cases (imputation × mois) prévues et jamais saisies ;
 *  - « Par débiteur » et « Chronologique » : le tableau détaillé, une ligne par recette saisie
 *    (numéro, date, pièce) — le seul où le numéro et la date ont un sens.
 *
 * La grille se lit contre le registre des recettes perçues par l'agent comptable : la colonne
 * « Recettes AC » est le montant porté au registre pour les mois retenus, l'écart AC ce que le
 * registre porte EN PLUS de l'encaissé saisi (Recettes AC − Encaissé, positif quand l'AC a perçu
 * davantage que ce que la saisie rend), et le taux le rapport AC ÷ Émission (la colonne « attendu »
 * de la grille, que l'impression nomme « Émission ») — c'est le registre, pas la saisie, qui
 * sert de base à la projection budgétaire.
 *
 * La sélection de recettes (impression groupée) reste détaillée : le pointage porte sur les pièces.
 */
class EtatRecettesSaisiesService
{
    public const MOIS = [1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
        7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'];

    public const REGROUPEMENTS = ['ligne' => 'Par ligne de recettes', 'mois' => 'Par mois (montants consolidés)',
        'debiteur' => 'Par débiteur / payeur', 'chronologique' => 'Chronologique'];

    public const PERIODES = ['mois' => 'Mois', 'trimestre' => 'Trimestre', 'semestre' => 'Semestre', 'annee' => 'Année entière'];

    /** Ordinaux français des tranches de l'année : « 2e trimestre », « 2d semestre ». */
    public const ORDINAUX = [1 => '1er', 2 => '2d', 3 => '3e', 4 => '4e'];

    /** Panier final de la grille : une ligne sans groupe doit rester imprimable. */
    public const SANS_GROUPE = 'Sans groupe de nomenclature';

    /** Valeur du radio « Modèle de recettes » qui ne filtre rien. */
    public const TOUTES = 'toutes';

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
     * Les modèles de recettes proposés au modal : tout, ou un groupe de nomenclature de recette.
     *
     * Les groupes se lisent dans la base : les libellés diffèrent d'une structure à l'autre
     * (« Subventions de l'État » ici, « DOTATIONS ET SUBVENTIONS » ailleurs) et rien ne doit être
     * codé en dur. Les groupes inactifs restent proposés — leurs recettes saisies doivent pouvoir
     * se pointer.
     *
     * @return array<string, string>
     */
    public static function optionsGroupe(): array
    {
        return [self::TOUTES => 'Toutes les recettes'] + GroupeNomenclature::query()
            ->recettes()->ordonne()->orderBy('libelle')
            ->pluck('libelle', 'id')
            ->mapWithKeys(fn ($libelle, $id): array => [(string) $id => trim((string) $libelle)])
            ->all();
    }

    /**
     * La valeur soumise du radio « Modèle de recettes » → identifiant de groupe, ou null.
     * Une frappe hors liste ne filtre rien : elle rend l'ensemble plutôt qu'un périmètre inventé.
     */
    public static function groupeChoisi(?string $modele): ?int
    {
        return $modele && $modele !== self::TOUTES && ctype_digit($modele) ? (int) $modele : null;
    }


    /**
     * Le registre de l'AC est-il installé sur cette structure ? Un parc dont le schéma n'a pas
     * encore reçu la migration doit imprimer l'état avec une note plutôt qu'une colonne vide à 0.
     */
    public static function registreInstalle(): bool
    {
        return Schema::hasColumn('previsions_recettes_mensuelles', 'montant_percu_ac');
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
     * @param int|null   $groupeId modèle de recettes : un seul groupe de nomenclature, null = toutes
     */
    public function construire(?int $exerciceId, ?array $mois = null, string $regroupement = 'ligne',
                               ?int $tiersId = null, ?array $ids = null, ?string $libellePeriode = null,
                               ?int $groupeId = null): array
    {
        $registre = self::registreInstalle();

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
                    'groupe_id'  => $groupe?->id,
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

        // Le modèle se filtre ici, avant tout le reste : la grille, les sections et les totaux
        // doivent rendre le même périmètre. Filtrage en PHP et non whereHas() — la nomenclature est
        // sous scope d'exercice et porte la corbeille, une sous-requête perdrait les lignes anciennes.
        $modele = null;
        if ($groupeId) {
            $modele = $this->propre((string) GroupeNomenclature::find($groupeId)?->libelle);
            $recettes = $recettes->filter(fn (array $r): bool => $r['groupe_id'] === $groupeId)->values();
        }

        // La prévision est celle d'une période de l'exercice : sans exercice retenu (sélection) ou
        // avec un filtre débiteur (qui ne porte que sur une partie des saisies de la ligne), la
        // comparaison n'a plus de sens — c'est le tableau détaillé qui rend l'état.
        $grille = in_array($regroupement, ['ligne', 'mois'], true) && ! $ids && ! $tiersId && $exerciceId;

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
            'modele'       => $modele,
            'registre_ac'  => $registre,
            'selection'    => (bool) $ids,
            'grille'       => $grille
                ? ($regroupement === 'mois'
                    ? $this->parMois($recettes, $exerciceId, $mois, $groupeId, $registre)
                    : $this->parCode($recettes, $exerciceId, $mois, $groupeId, $registre))
                : null,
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
     * La grille par code : les saisies d'une même imputation sont additionnées, la prévision et le
     * perçu du registre de l'AC pour la période ajoutés, et l'ensemble rangé sous le bandeau de son
     * groupe de nomenclature.
     *
     * Un code prévu sans aucune saisie reste imprimé (c'est l'oubli à signaler) ; un code saisi
     * sans prévision pour la période aussi, de même qu'un code que seul le registre de l'AC
     * mentionne. L'écart est la différence Émission − Encaissé plutôt que la somme des restes à
     * recouvrer : un encaissement supérieur à l'émission doit se lire en négatif au lieu de
     * s'effacer dans un total.
     *
     * @return array{groupes: list<array>, lignes: list<array>, totaux: array}
     */
    protected function parCode(Collection $recettes, int $exerciceId, ?array $mois,
                               ?int $groupeId = null, bool $registre = true): array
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
            if ($groupeId && $groupe?->id !== $groupeId) {
                continue;
            }

            $this->case($codes, $code, $ligne?->libelle_nomenclature,
                $groupe?->libelle ?? self::SANS_GROUPE, $groupe?->ordre ?? PHP_INT_MAX);
            $codes[$code]['prevision'] += (float) $mensuelle->montant_prevu;

            // Le perçu de l'AC se lit sur la MÊME ligne mensuelle que la prévision. Une case vide
            // n'est pas un 0 F : elle ne s'additionne pas et ne compte pas, sinon un registre
            // silencieusement non tenu se lirait « 0 % de recouvrement ».
            if ($registre && $mensuelle->montant_percu_ac !== null) {
                $codes[$code]['percu_ac'] += (float) $mensuelle->montant_percu_ac;
                $codes[$code]['cases_ac']++;
            }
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
            if ($c['nombre'] === 0 && $c['prevision'] <= 0 && $c['attendu'] <= 0
                && $c['encaisse'] <= 0 && $c['percu_ac'] <= 0) {
                // Ni prévision, ni saisie, ni perçu au registre sur la période : rien à pointer.
                continue;
            }

            $this->finaliser($c);
            $c['observation'] = $this->observation($c);
            $lignes[] = $c;
        }

        // ordre du groupe, puis code en numérique paddingé (l'ordre lexicographique placerait 601 avant 61)
        usort($lignes, fn (array $a, array $b) => [$a['groupe_ordre'], $a['tri']] <=> [$b['groupe_ordre'], $b['tri']]);

        $groupes = [];
        foreach ($lignes as $ligne) {
            if (! isset($groupes[$ligne['groupe']])) {
                $groupes[$ligne['groupe']] = ['libelle' => $ligne['groupe'], 'groupe_ordre' => $ligne['groupe_ordre'],
                    'lignes' => [], 'prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0,
                    'percu_ac' => 0.0, 'cases_ac' => 0, 'nombre' => 0, 'codes' => 0];
            }

            $groupes[$ligne['groupe']]['lignes'][] = $ligne;
            $groupes[$ligne['groupe']]['codes']++;
            $this->accumuler($groupes[$ligne['groupe']], $ligne);
        }

        $groupes = array_values($groupes);
        usort($groupes, fn (array $a, array $b) => $a['groupe_ordre'] <=> $b['groupe_ordre'] ?: strcmp($a['libelle'], $b['libelle']));

        $totaux = ['prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'percu_ac' => 0.0, 'cases_ac' => 0,
            'ecart' => 0.0, 'nombre' => 0, 'codes' => 0];
        foreach ($groupes as &$groupe) {
            $this->accumuler($totaux, $groupe);
            $totaux['codes'] += $groupe['codes'];
            $this->finaliser($groupe);
        }
        unset($groupe);

        $this->finaliser($totaux);

        return ['forme' => 'code', 'groupes' => $groupes, 'lignes' => $lignes, 'totaux' => $totaux];
    }

    /**
     * La grille par mois : les mêmes colonnes que parCode(), la ligne change — le mois de l'exercice
     * remplace l'imputation. Elle se construit sur les mêmes lectures et les mêmes sauts (code de
     * nomenclature vide, modèle retenu, case muette du registre), jamais en résumant la grille par
     * code : résumer l'état qu'on doit rejoindre ne prouverait rien de ses trous.
     *
     * Ce que le grain du mois rend et que l'imputation ne peut pas dire : les cases
     * (imputation × mois) prévues ce mois-là sans aucune saisie. Aucune des douze lignes n'est vide,
     * c'est la case qui manque.
     *
     * Un mois hors 1..12 — une saisie datée en treizième, une prévision sans mois — ne se perd pas :
     * il tombe en « Hors des douze mois », sinon la grille mensuelle ne fermerait plus sur le TOTAL
     * de la grille par imputation, qui compte ces recettes-là.
     *
     * @return array{forme: string, groupes: list<array>, lignes: list<array>, totaux: array}
     */
    protected function parMois(Collection $recettes, int $exerciceId, ?array $mois,
                               ?int $groupeId = null, bool $registre = true): array
    {
        $lignes = [];
        foreach ($mois ?: range(1, 12) as $m) {
            if (isset(self::MOIS[$m])) {
                $lignes[(int) $m] = $this->caseMois((int) $m, self::MOIS[$m]);
            }
        }
        $lignes['hors'] = $this->caseMois(0, 'Hors des douze mois de l\'exercice');

        // La clé de rattachement d'un mois : un mois retenu, tout le reste se nomme au lieu de s'effacer.
        $cle = fn (int $m): string => isset($lignes[$m]) ? (string) $m : 'hors';

        foreach ($this->previsionsDePeriode($exerciceId, $mois) as $mensuelle) {
            $ligne = $mensuelle->lignePrevisionRecette;
            $code = trim((string) $ligne?->code_nomenclature);
            if ($code === '') {
                continue;
            }

            $groupe = $ligne?->nomenclature?->groupe;
            if ($groupeId && $groupe?->id !== $groupeId) {
                continue;
            }

            $l = $cle((int) $mensuelle->mois);
            $lignes[$l]['prevision'] += (float) $mensuelle->montant_prevu;
            $lignes[$l]['prev_montants'][$code]
                = ($lignes[$l]['prev_montants'][$code] ?? 0.0) + (float) $mensuelle->montant_prevu;

            if ($registre && $mensuelle->montant_percu_ac !== null) {
                $lignes[$l]['percu_ac'] += (float) $mensuelle->montant_percu_ac;
                $lignes[$l]['cases_ac']++;
                $lignes[$l]['ac_codes'][$code] = true;
            }
        }

        foreach ($recettes as $r) {
            $l = $cle((int) $r['mois']);
            $lignes[$l]['attendu'] += $r['attendu'];
            $lignes[$l]['encaisse'] += $r['encaisse'];
            $lignes[$l]['nombre']++;
            $lignes[$l]['sai_codes'][$r['code'] !== '' ? $r['code'] : '(sans imputation)'] = true;
        }

        $rendues = [];
        $union = [];
        foreach ($lignes as $l => $c) {
            if ($l === 'hors' && $c['nombre'] === 0 && $c['cases_ac'] === 0) {
                continue;
            }

            // Une case prévue à 0 F n'est pas une attente : son silence n'est pas un oubli, et son
            // imputation ne se compte pas — parCode() rend la même ligne en moins (rien à pointer).
            $prevues = array_keys(array_filter($c['prev_montants'], fn ($m): bool => (float) $m > 0));
            $saisies = array_keys($c['sai_codes']);

            $c['codes'] = count(array_unique(array_merge($prevues, $saisies, array_keys($c['ac_codes']))));
            $c['oublis'] = count(array_diff($prevues, $saisies));
            $c['hors_prev'] = count(array_diff($saisies, $prevues));
            foreach ($prevues as $code) {
                $union[$code] = true;
            }
            foreach (array_merge($saisies, array_keys($c['ac_codes'])) as $code) {
                $union[$code] = true;
            }

            $this->finaliser($c);
            $c['libelle'] .= ' — ' . $c['codes'] . ' imputation(s), ' . $c['nombre'] . ' recette(s) saisie(s)';
            $c['observation'] = $this->observationMois($c);
            $rendues[] = $c;
        }

        $totaux = ['prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'percu_ac' => 0.0, 'cases_ac' => 0,
            'ecart' => 0.0, 'nombre' => 0, 'codes' => count($union), 'oublis' => 0, 'hors_prev' => 0];
        foreach ($rendues as $ligne) {
            $this->accumuler($totaux, $ligne);
            $totaux['oublis'] += $ligne['oublis'];
            $totaux['hors_prev'] += $ligne['hors_prev'];
        }
        $this->finaliser($totaux);

        return [
            'forme' => 'mois',
            // Un seul niveau, sans bandeau : `libelle` nul fait l'impression d'un tableau plat, comme
            // les rendus détaillés — le TOTAL ferme sur les douze lignes, un sous-total le doublerait.
            'groupes' => [['libelle' => null, 'lignes' => $rendues] + $totaux],
            'lignes' => $rendues,
            'totaux' => $totaux,
        ];
    }

    /** Une ligne de la grille mensuelle, ouverte à zéro (le mois vide doit s'imprimer). */
    protected function caseMois(int $m, string $libelle): array
    {
        return ['mois' => $m, 'code' => $m ? str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '—',
            'libelle' => $libelle, 'prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0,
            'percu_ac' => 0.0, 'cases_ac' => 0, 'ecart' => 0.0, 'nombre' => 0,
            'prev_montants' => [], 'sai_codes' => [], 'ac_codes' => []];
    }

    /**
     * Signaux du mois : les mêmes que l'imputation, plus les deux compteurs de cases que seul ce
     * grain rend. La colonne Observation reste imprimable avec ces pointages, l'agent y ajoute sa
     * mention à la main.
     *
     * @param array<string, mixed> $ligne
     */
    protected function observationMois(array $ligne): string
    {
        $signaux = [];

        if ($ligne['nombre'] === 0 && $ligne['prevision'] > 0) {
            $signaux[] = 'Aucune saisie du mois : oubli ?';
        } elseif ($ligne['prevision'] <= 0 && $ligne['attendu'] > 0) {
            $signaux[] = 'Sans prévision pour le mois : vérifier l\'imputation';
        }

        if ($ligne['encaisse'] > $ligne['attendu']) {
            $signaux[] = 'Encaissé supérieur à l\'émission';
        }

        if ($ligne['oublis'] > 0) {
            $signaux[] = $ligne['oublis'] . ' imputation(s) prévue(s) sans saisie';
        }

        if ($ligne['hors_prev'] > 0) {
            $signaux[] = $ligne['hors_prev'] . ' imputation(s) saisie(s) sans prévision du mois';
        }

        return implode(' · ', $signaux);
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
                'prevision' => 0.0, 'attendu' => 0.0, 'encaisse' => 0.0, 'percu_ac' => 0.0, 'cases_ac' => 0,
                'ecart' => 0.0, 'nombre' => 0];

            return;
        }

        $codes[$code]['libelle'] = $codes[$code]['libelle'] !== '' ? $codes[$code]['libelle'] : $this->propre((string) $libelle);
        $codes[$code]['groupe'] = $codes[$code]['groupe'] === self::SANS_GROUPE ? $groupe : $codes[$code]['groupe'];
        $codes[$code]['groupe_ordre'] = $codes[$code]['groupe_ordre'] === PHP_INT_MAX ? $groupeOrdre : $codes[$code]['groupe_ordre'];
    }

    /** @param array<string, int|float> $total */
    protected function accumuler(array &$total, array $ligne): void
    {
        foreach (['prevision', 'attendu', 'encaisse', 'percu_ac'] as $cle) {
            $total[$cle] += (float) $ligne[$cle];
        }

        // Les compteurs ne s'additionnent pas comme les montants : ce sont des entiers.
        $total['nombre'] += (int) $ligne['nombre'];
        $total['cases_ac'] += (int) $ligne['cases_ac'];
    }

    /**
     * Les trois lectures dérivées d'une ligne, d'un sous-total de groupe ou du TOTAL : même règle
     * aux trois niveaux, sinon le sous-total ne ferme plus sur ses lignes.
     *
     * @param array<string, int|float|null> $c
     */
    protected function finaliser(array &$c): void
    {
        $c['ac'] = $c['cases_ac'] > 0 ? round((float) $c['percu_ac'], 2) : null;
        $c['ecart'] = round((float) $c['attendu'] - (float) $c['encaisse'], 2);
        $c['ecart_ac'] = $c['ac'] === null ? null : round((float) $c['percu_ac'] - (float) $c['encaisse'], 2);
        $c['taux'] = $this->taux((float) $c['attendu'], (float) $c['percu_ac'], (int) $c['cases_ac']);
    }

    /**
     * Taux de la grille : le perçu du registre de l'AC rapporté à l'attendu — la projection
     * budgétaire se construit sur le registre, pas sur les pièces saisies. Un registre muet
     * (aucune case remplie sur la période) ne se lit pas 0 %, et un attendu nul ne se divise pas.
     */
    protected function taux(float $attendu, float $percuAc, int $cases): ?float
    {
        return $cases > 0 && $attendu > 0 ? round($percuAc / $attendu * 100, 1) : null;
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
            return 'Encaissé supérieur à l\'émission';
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

<?php

namespace App\Services;

use App\Models\Exercice;
use App\Models\NomenclatureBudgetaire;
use Illuminate\Support\Collection;

/**
 * Trame commune des états budgétaires « conformes au classeur soumis ».
 *
 * Le collectif budgétaire et l'état du budget programme rendent le même tableau : plan de
 * colonnes, niveaux retenus de la nomenclature, bandeaux de groupe, sous-totaux, décision
 * « montant / zéro / case vide ». Ce qui relève de l'état et non du gabarit est laissé aux
 * enfants : la fenêtre d'années, l'origine des montants, les années chiffrables et le
 * vocabulaire (titre, cartouche, notes).
 */
abstract class EtatBudgetaireGabarit
{
    private const NIVEAUX_ATTENDUS = [2, 3, 6];

    /**
     * Le plan de colonnes et les années couvertes de la section en cours de construction :
     * `ligne()` y puise les cellules, pour que l'Excel et le PDF rendent le même octet.
     */
    protected array $colonnesCourantes = [];
    protected array $couvertesCourantes = [];

    /**
     * Le plan de colonnes d'une feuille : [genre, années portées, libellé d'en-tête].
     */
    abstract protected function colonnes(string $type, array $annees): array;

    /**
     * Prévision et réalisation d'une année, agrégées PAR CODE de nomenclature.
     *
     * L'année est passée avec son exercice (peut être absent) : un état peut chiffrer une
     * année pour laquelle il n'existe pas d'exercice, l'autre non.
     *
     * @return array<string, array{prev: float, real: float}>
     */
    abstract protected function montantsParCode(string $type, int $annee, ?int $exerciceId): array;

    /**
     * Ce que « prévision » et « réalisation » veulent dire pour cet état : la note bas de tableau.
     */
    abstract protected function note(string $type): string;

    /**
     * La phrase qui explique les colonnes restées vides.
     *
     * @param list<int> $absentes
     */
    abstract protected function noteAbsentesPour(array $absentes): string;

    /**
     * Les années que l'état peut chiffrer : une colonne d'une année absente de cette liste
     * reste vide, et un total qui la traverse n'est pas calculé non plus.
     *
     * @param array<string, int> $annees
     * @param Collection<int, Exercice> $exercices indexés par année
     * @return list<int>
     */
    protected function couvertes(array $annees, Collection $exercices): array
    {
        return array_values(array_filter(
            array_values($annees),
            fn(int $annee): bool => $exercices->has($annee)
        ));
    }

    /**
     * @param array<string, int> $annees
     * @return Collection<int, Exercice> indexés par année
     */
    protected function exercices(array $annees): Collection
    {
        return Exercice::whereIn('annee', array_values($annees))->get()->keyBy('annee');
    }

    /**
     * @param array<string, int> $annees
     * @param list<int> $couvertes
     */
    protected function noteAbsentes(array $annees, array $couvertes): ?string
    {
        $absentes = array_values(array_diff(array_values($annees), $couvertes));

        return $absentes === [] ? null : $this->noteAbsentesPour($absentes);
    }

    /**
     * Une section (dépenses ou recettes) : en-têtes de titres et de rubriques,
     * lignes d'articles, sous-totaux de rubrique, total du groupe, total général.
     *
     * @param array<string, int> $annees
     * @param Collection<int, Exercice> $exercices
     * @param list<int> $couvertes
     */
    protected function section(string $type, array $annees, Collection $exercices, array $couvertes): array
    {
        $codes = $this->codesOrdonnes($type);
        $this->colonnesCourantes = $this->colonnes($type, $annees);
        $this->couvertesCourantes = $couvertes;

        $series = [];
        foreach ($annees as $annee) {
            $series[$annee] = in_array($annee, $couvertes, true)
                ? $this->montantsParCode($type, $annee, $exercices->get($annee)?->id)
                : [];
        }

        $lignes = [];
        $totalGroupe = [];
        $totauxGroupes = [];
        $general = $this->vecteurVide($annees);

        $groupeCourant = null;
        $titreCourant = null;
        $rubriqueCourante = null;
        $sousTotalRubrique = null;
        $libelleRubrique = null;

        $fermerRubrique = function () use (&$lignes, &$sousTotalRubrique, &$rubriqueCourante, &$libelleRubrique, &$totalGroupe) {
            if ($sousTotalRubrique === null) {
                return;
            }
            $totalGroupe = $this->accumuler($totalGroupe, $sousTotalRubrique);
            $lignes[] = $this->ligne('total_rubrique', null, 'Total ' . $libelleRubrique, $sousTotalRubrique);
            $sousTotalRubrique = null;
            $rubriqueCourante = null;
        };

        foreach ($codes as $code => $entete) {
            if ($entete['groupe'] !== $groupeCourant) {
                $fermerRubrique();
                if ($groupeCourant !== null) {
                    $ligneTotal = $this->ligne('total_groupe', null, 'TOTAL ' . mb_strtoupper($groupeCourant), $totalGroupe);
                    $lignes[] = $ligneTotal;
                    $totauxGroupes[] = $ligneTotal;
                    $general = $this->accumuler($general, $totalGroupe);
                }
                $groupeCourant = $entete['groupe'];
                $titreCourant = null;
                $totalGroupe = $this->vecteurVide($annees);
                $lignes[] = $this->ligne('groupe', null, mb_strtoupper((string) $groupeCourant), $this->vecteurVide($annees));
            }

            if ($entete['longueur'] !== 6) {
                // Le classeur ne porte des montants qu'au niveau article (6 chiffres) :
                // les titres et les rubriques ne sont que des lignes d'en-tête.
                continue;
            }

            $montants = $this->montantsDeLigne($code, $annees, $series);

            $titre = substr($code, 0, 2);
            if ($titre !== $titreCourant) {
                $fermerRubrique();
                $titreCourant = $titre;
                // Le gabarit ne montre des titres que sur la feuille des recettes :
                // côté dépenses, le bandeau de groupe tient déjà ce rôle.
                if ($type === 'recette' && isset($codes[$titre])) {
                    $lignes[] = $this->ligne('titre', $titre, $codes[$titre]['libelle'], $this->vecteurVide($annees));
                }
            }

            $rubrique = substr($code, 0, 3);
            if ($rubrique !== $rubriqueCourante) {
                $fermerRubrique();
                $rubriqueCourante = $rubrique;
                $libelleRubrique = $entete['libelle_rubrique'] ?? $rubrique;
                $sousTotalRubrique = $this->vecteurVide($annees);
                $lignes[] = $this->ligne('rubrique', $rubrique, mb_strtoupper((string) $libelleRubrique), $this->vecteurVide($annees));
            }

            $lignes[] = $this->ligne('article', $code, $entete['libelle'], $montants);
            $sousTotalRubrique = $this->accumuler($sousTotalRubrique, $montants);
        }

        $fermerRubrique();
        if ($groupeCourant !== null) {
            $ligneTotal = $this->ligne('total_groupe', null, 'TOTAL ' . mb_strtoupper($groupeCourant), $totalGroupe);
            $lignes[] = $ligneTotal;
            $totauxGroupes[] = $ligneTotal;
            $general = $this->accumuler($general, $totalGroupe);
        }

        $libelleGeneral = $type === 'depense' ? 'TOTAL GÉNÉRAL DES DÉPENSES' : 'TOTAL GÉNÉRAL DES RECETTES';
        $totalGeneral = $this->ligne('total_general', null, $libelleGeneral, $general);
        $lignes[] = $totalGeneral;

        return [
            'type'            => $type,
            'annees'          => $annees,
            'colonnes'        => $this->colonnesCourantes,
            'lignes'          => $lignes,
            'totaux_groupes'  => $totauxGroupes,
            'total_general'   => $totalGeneral,
            'general'         => $general,
            'sans_montant'    => $this->compterSansLigne($lignes),
            'note'            => $this->note($type),
        ];
    }

    /**
     * Les codes de nomenclature dans l'ordre du classeur : les titres (2 chiffres)
     * ouvrent leurs rubriques (3 chiffres), qui ouvrent leurs articles (6 chiffres).
     * Le tri numérique paddingé évite l'ordre lexicographique qui place « 601 » avant « 61 ».
     *
     * @return array<string, array<string, mixed>>
     */
    protected function codesOrdonnes(string $type): array
    {
        $nomenclatures = NomenclatureBudgetaire::query()
            ->where('actif', true)
            ->where('type', $type)
            ->with('groupe')
            ->orderByRaw("rpad(code, 6, '0')")
            ->orderBy('id')
            ->get();

        $codes = [];
        foreach ($nomenclatures as $nomenclature) {
            $code = trim((string) $nomenclature->code);
            if ($code === '' || in_array(strlen($code), self::NIVEAUX_ATTENDUS, true) === false) {
                continue;
            }
            if (isset($codes[$code])) {
                // Code porté par plusieurs lignes de nomenclature : la première lecture
                // devient l'en-tête affiché, les montants sont agrégés par code de toute façon.
                continue;
            }
            $codes[$code] = [
                'code'             => $code,
                'tri'              => str_pad($code, 6, '0'),
                'longueur'         => strlen($code),
                'libelle'          => $this->propre((string) $nomenclature->libelle),
                'groupe'           => $this->propre((string) ($nomenclature->groupe?->libelle ?? 'NON RATTACHÉES À UN GROUPE')),
                'groupe_ordre'     => $nomenclature->groupe?->ordre ?? 9999,
                'libelle_rubrique' => null,
            ];
        }

        foreach ($codes as $code => $entete) {
            if ($entete['longueur'] !== 6) {
                continue;
            }
            $codes[$code]['libelle_rubrique'] = $this->propre((string) ($codes[substr($code, 0, 3)]['libelle'] ?? substr($code, 0, 3)));
        }

        uasort($codes, fn($a, $b) => [$a['groupe_ordre'], $a['tri']] <=> [$b['groupe_ordre'], $b['tri']]);

        return $codes;
    }

    /**
     * @param array<string, int> $annees
     * @param array<int, array<string, array{prev: float, real: float}>> $series indexées par année
     */
    protected function montantsDeLigne(string $code, array $annees, array $series): array
    {
        $montants = [];
        foreach ($annees as $annee) {
            $montants[$annee] = [
                'prev' => (float) ($series[$annee][$code]['prev'] ?? 0),
                'real' => (float) ($series[$annee][$code]['real'] ?? 0),
            ];
        }

        return $montants;
    }

    protected function ligne(string $niveau, ?string $code, string $libelle, array $montants): array
    {
        return [
            'niveau'   => $niveau,
            'code'     => $code,
            'libelle'  => $libelle,
            'montants' => $montants,
            'cellules' => $this->cellules($niveau, $code, $libelle, $montants),
        ];
    }

    /**
     * Les cellules d'une ligne, dans l'ordre du plan de colonnes. C'est le seul endroit
     * où l'état décide entre une valeur, un zéro et une case vide : l'Excel et le PDF
     * lisent le même tableau, ils ne peuvent plus diverger.
     *
     * Une année non couverte n'est pas rendue : la colonne reste vide plutôt que
     * d'afficher un 0 qui se lirait « rien n'était prévu cette année-là ».
     */
    protected function cellules(string $niveau, ?string $code, string $libelle, array $montants): array
    {
        $entete = in_array($niveau, ['groupe', 'titre', 'rubrique'], true);

        return array_map(function (array $col) use ($entete, $code, $libelle, $montants) {
            [$genre, $annees] = $col;

            if ($genre === 'code')    return $code ?? '';
            if ($genre === 'libelle') return $libelle;
            if ($entete)              return '';

            if ($genre === 'taux') {
                if (! in_array($annees, $this->couvertesCourantes, true)) {
                    return '';
                }
                $prev = (float) ($montants[$annees]['prev'] ?? 0);
                $real = (float) ($montants[$annees]['real'] ?? 0);
                return $prev > 0 ? round($real / $prev, 4) : '';
            }

            $valeures = [];
            foreach ((array) $annees as $annee) {
                if (! in_array($annee, $this->couvertesCourantes, true)) {
                    return '';
                }
                $cle = $genre === 'real' ? 'real' : 'prev';
                $valeures[] = (float) ($montants[$annee][$cle] ?? 0);
            }

            return array_sum($valeures);
        }, $this->colonnesCourantes);
    }

    /**
     * @param array<string, int> $annees
     */
    protected function vecteurVide(array $annees): array
    {
        $vecteur = [];
        foreach ($annees as $annee) {
            $vecteur[$annee] = ['prev' => 0.0, 'real' => 0.0];
        }

        return $vecteur;
    }

    protected function vecteurNonNul(array $montants): bool
    {
        foreach ($montants as $valueurs) {
            if ($valueurs['prev'] != 0 || $valueurs['real'] != 0) {
                return true;
            }
        }

        return false;
    }

    protected function accumuler(array $total, array $montants): array
    {
        foreach ($montants as $annee => $valueurs) {
            $total[$annee]['prev'] = ($total[$annee]['prev'] ?? 0.0) + $valueurs['prev'];
            $total[$annee]['real'] = ($total[$annee]['real'] ?? 0.0) + $valueurs['real'];
        }

        return $total;
    }

    protected function compterSansLigne(array $lignes): int
    {
        $compteur = 0;
        foreach ($lignes as $ligne) {
            if ($ligne['niveau'] === 'article' && ! $this->vecteurNonNul($ligne['montants'])) {
                $compteur++;
            }
        }

        return $compteur;
    }

    /**
     * Les libellés de la nomenclature portent des espaces parasites : sans ce nettoyage
     * l'Excel et le PDF n'afficheraient pas le même texte (le HTML fond les espaces, pas le xlsx).
     */
    protected function propre(string $texte): string
    {
        return trim(preg_replace('/\s+/u', ' ', $texte) ?? $texte);
    }
}

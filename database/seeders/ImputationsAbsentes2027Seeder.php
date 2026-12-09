<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use RuntimeException;

/**
 * #197 — donner un support aux **imputations du document 2027 que `TachesAeCp2027Seeder` refuse de
 * porter**, soit **2 107 000 000 F sur 24 codes**. La règle 1 du seeder de portage exige d'une imputation qu'elle ait
 * **à la fois** une ligne au classeur `BUD-2027` et au moins une tâche porteuse de 2027 sur la MÊME
 * nomenclature : mesuré avant la passe, 84 des 107 imputations chiffrées remplissaient la règle, les 23
 * autres non. Ce fichier-ci
 * écrit ce qui manque — nomenclature d'exercice, ligne de classeur, tâche porteuse — et **ne dose rien** :
 * les AE et CP restent écrits par `TachesAeCp2027Seeder`, qui garde la main sur la répartition grainée et
 * sur les cinq colonnes. L'ordre est donc celui-là : ce seeder d'abord, le portage ensuite.
 *
 * Mesuré sur kit_budget le 2026-12-09 (`harnais/sonde_lignes_absentes_197.php`, passe #196 rejouée dans une
 * transaction annulée), les 23 se rangent en quatre besoins :
 *   - **12 imputations n'attendent qu'une ligne au classeur** (545 000 000 F) : 244416 40 M, 244417 50 M,
 *     244418 25 M, 244419 20 M, 244420 55 M, 244422 25 M, 244423 50 M, 244424 25 M, 244426 70 M,
 *     244427 80 M, 244428 25 M, 244430 80 M. Leur nomenclature 2027 est en place (ids 1352-1365, créés à la
 *     main, compte parent 244) et leurs tâches aussi — 17 pour 244416, une pour chacun des autres.
 *   - **2 sont dotées au classeur mais n'ont aucune tâche** (285 000 000 F) : 243100 (ligne 654, à 0 F) et
 *     244415 (ligne 670, à 135 000 000 F).
 *   - **9 n'ont ni ligne ni tâche** (1 275 000 000 F) : 244429 (sa nomenclature 1364 existe) et huit qui
 *     n'ont pas non plus de nomenclature — 241134, 241235, 244431, 244432, 244433, 244434, 244435, 614703.
 *
 * Les 16 tâches 2027 sans nomenclature sont relues une à une : ce sont toutes des **parents** (356
 * « Réhabiliter et réaménager les services de soins », 542 « Autres services consommés »…), donc jamais
 * porteuses au sens du portage. Aucune ne nomme un des huit codes orphelins — imputer ces parents-là ne
 * rendrait rien portable, il faut créer les tâches.
 *
 * **#198 — la 24ᵉ entrée, 606609.** Le fichier 2027 ne tape pas la « 2027 » de 26 de ses lignes de code :
 * la cellule tient `=+F{r}+J{r}`, et `getValue()` en lecture `setReadDataOnly(true)` ne rend que le texte de
 * la formule. 11 d'entre elles portent 96 500 000 F que le portage avait donc laissés hors champ ; elles
 * entrent dans `DEPENSES_2027` (107 → 118 imputations, 14 792 624 038 → 14 889 124 038 F, le « TOTAL GENERAL
 * DES DEPENSES » de la feuille). Mesuré le 09/12 (`/tmp/sonde_11codes.php` sur kit_budget) : 11/11 ont leur
 * nomenclature ET leur ligne du classeur, 10/11 ont déjà une tâche porteuse — endormie à 0 F parce que le
 * portage ne les dosait plus — donc le portage les sert sans que ce fichier ait rien à poser. Une seule
 * manque la règle : **606609 « Medecine du travail » (2 000 000 F au document), dont aucune tâche du parc
 * ne porte la nomenclature 1152**, dont la ligne 552 existe (10 000 000 F, marquée « issue du document »).
 * Elle rejoint la table pour son seul rang 3. Son activité d'accueil est 162 ACT2 « Appuyer les services en
 * consommables médicaux » — la fratrie mesurée de ses voisins de titre 3 : 606605, 606606, 606607, 606610
 * y sont tous posés. `creeTache` refuse tout code de tâche déjà pris : T599 est libre, la plus haute étant
 * T598 posée par la passe du 08/12.
 *
 * Quatre règles commandent l'écriture :
 *   1. LES MONTANTS NE SONT PAS ICI. La table ci-dessous ne porte que des mots — rubrique du document,
 *     compte parent, activité d'accueil, intitulé de tâche. Les francs viennent de
 *     `TachesAeCp2027Seeder::DEPENSES_2027`, lu par réflexion : deux listes du même chiffre finiraient par
 *     diverger. Un code absent du document, une somme partielle qui ne retombe plus sur 2 107 000 000 F ou
 *     une somme totale autre que 14 889 124 038 F sont des refus nommés avant toute écriture.
 *   2. RIEN N'EST TOUCHÉ DEUX FOIS. Chaque rang est créé seulement s'il manque : la nomenclature est
 *     cherchée par (exercice, code, type) hors corbeille, la ligne par (classeur, nomenclature) — c'est
 *     l'index unique —, la tâche porteuse par la règle de porté du portage. Une ligne déjà dotée n'est
 *     JAMAIS réécrite, même si son montant difforme du document (243100 est à 0 F) : la correction d'une
 *     dotation existante n'est pas ce geste-là, et `budget:aligner-lignes` la fera puisque la ligne n'est
 *     pas marquée « issue du document ». Deux exécutions rendent donc le même état et la seconde ne crée
 *     rien.
 *   3. UNE LIGNE CRÉÉE PORTÉ LE MONTANT DU DOCUMENT ET LA MARQUE « issue du document ». Elle sort du
 *     document, pas de la Σ AE : `est_issue_document` à vrai la garde hors de portée de l'alignement, et
 *     comme le portage pose exactement ce montant sur ses tâches, la règle #159 « une ligne vaut Σ AE de
 *     ses tâches » y est satisfaite sans manipulation. Le total du classeur est reposé par
 *     `Budget::recalculerTotaux()` — la maison le stocke sur la ligne `budgets.budget_total`.
 *   4. RIEN NE DÉCLENCHE LES CROCHETS. Écriture en SQL brut, comme le portage : `Tache::saved` (#159 ⑤.2)
 *     alignerait la ligne sur une Σ AE encore à 0 F, et `NomenclatureBudgetaire::saving` refuse un doublon
 *     de code par exercice — règle que ce fichier reproduit explicitement avant d'insérer.
 *
 * **Surfaçage, pas une correction.** 244430 est nommé « Acquisition des téléviseurs » en base alors que la
 * ligne 226 du document appelle « Acquisition d'un appareil d'échographie » — et le téléviseur est la
 * ligne 231, code 244435. La table ci-dessous suit le CODE, clé comptable, donc : 244430 reçoit sa ligne
 * (80 000 000 F sur la tâche « Acquérir des téléviseurs », id 571) et 244435 est créé avec sa nomenclature,
 * sa ligne et sa tâche. Le seeder imprime l'homonymie plutôt que de la deviner ; à trancher à l'écran, au
 * choix renommer la nomenclature 1365 en « Acquisition d'un appareil d'échographie », ou la recoder à
 * 244435 et supprimer l'entrée 244435 de ce fichier.
 */
class ImputationsAbsentes2027Seeder extends Seeder
{
    private const ANNEE = 2027;

    /**
     * Σ des 24 imputations à soutenir, vérifiée contre `TachesAeCp2027Seeder::DEPENSES_2027` : c'est
     * l'empreinte qui dit que les deux fichiers parlent encore du même papier. 23 pour 2 105 000 000 F
     * depuis la passe du 08/12, plus les 2 000 000 F de 606609 remis par #198.
     */
    private const SOMME_DU_DOCUMENT = 2107000000;

    /** Σ des 118 imputations chiffrées — la somme que le portage doit rendre après ce geste. */
    private const SOMME_DU_PORTAGE = 14889124038;

    /**
     * code => [rubrique telle que la feuille `DEPENSES` la nomme, id du compte parent de la nomenclature à
     * créer, id de l'activité d'accueil, code court de la tâche, libellé de la tâche]. `null` sur un rang
     * veut dire « l'objet est déjà en place » : le recensement le vérifie et refuse si le rang manque
     * finalement sans être décrit.
     *
     * Les comptes parents sont lus sur l'arbre 2027 : 993 = 241 « AMENAGEMENT DES CONSTRUCTIONS »
     * (classe 2, groupe 2 DEPI), 994 = 244 « MATÉRIEL ET MOBILIER MÉDICAL » (classe 2, groupe 2),
     * 999 = 614 « FRAIS D'ETUDES, DE RECHERCHE ET D'ASSISTANCE TECHNIQUE » (classe 6, groupe 1 DEPF).
     * Sous l'un de ces comptes, jamais sous un sous-compte : mesuré, les lignes 241230-241233, 243100,
     * 244410-244415 et 614700-614702 ont toutes un compte pour parent, quel que soit leur code.
     * Les activités : 131 ACT1 réhabiliter les bâtiments, 137 ACT2 acquérir les équipements prioritaires,
     * 167 ACT45 pôles d'excellence, 202 ACT3 services extérieurs et entretien — celle que la fratrie de
     * l'imputation choisit déjà, mesuré sur les tâches voisines.
     */
    private const IMPUTATIONS = [
        '241134' => ['Renovation du Laboratoire central', 993, 131, 'T588', 'Rénover le laboratoire central'],
        '241235' => ["Aménagement d'une piscine", 993, 131, 'T589', 'Aménager une piscine'],
        '243100' => ['Acquisition du matériel roulant', null, 137, 'T590', 'Acquérir le matériel roulant'],
        '244415' => ['Fourniture et installation des équipements médicaux en Neurochirurgie', null, 167,
            'T591', 'Installer les équipements médicaux de neurochirurgie'],
        '244416' => ['Acquisition d’appareils pour la Medecine du travail', null, null, null, null],
        '244417' => ["Acquisition de nouveaux lits au centre d'Hémodialyse", null, null, null, null],
        '244418' => ['Acquisition des appareils de Dermatologie', null, null, null, null],
        '244419' => ['Acquisition de 04 bistouris électriques', null, null, null, null],
        '244420' => ['Acquisition d’une colonne complète de cœlioscope 3K à fluorescence', null, null, null, null],
        '244422' => ['Acquisition d’un Ostéodensitométrie', null, null, null, null],
        '244423' => ['Consommables de radiologie interventionnelle bi-plan', null, null, null, null],
        '244424' => ['Acquisition des saturomètres pédiatriques et acquisition des chaises adaptées',
            null, null, null, null],
        '244426' => ["Acquisition d'une colonne d'endoscopie chirurgicale avec 04 boîtes de pinces",
            null, null, null, null],
        '244427' => ["Acquisition d'appareils et dispositifs complet d'échographie pré opératoire",
            null, null, null, null],
        '244428' => ['Renouvellement de l’instrument de chirurgie orthopédique (boîte à os et table)',
            null, null, null, null],
        '244429' => ['Acquisition d’équipements medicaux', null, 137, 'T592',
            'Acquérir des ordinateurs complets avec onduleurs'],
        '244430' => ["Acquisition d'un appareil d'échographie", null, null, null, null],
        '244431' => ['Acquisition d’un Angiographe', 994, 137, 'T593', 'Acquérir un angiographe'],
        '244432' => ["Acquisition d'un ascenseur", 994, 137, 'T594', "Acquérir un ascenseur"],
        '244433' => ['Scanner de lames en Anapathologie', 994, 137, 'T595',
            "Acquérir un scanner de lames pour l'anatomopathologie"],
        '244434' => ['acquisition d’un groupe électrogène', 994, 137, 'T596', 'Acquérir un groupe électrogène'],
        '244435' => ['Acquisition des téléviseurs', 994, 131, 'T597', 'Acquérir les téléviseurs des chambres'],
        '606609' => ['Medecine du travail', null, 162, 'T599',
            'Acquérir les fournitures et consommables de la médecine du travail'],
        '614703' => ['Système de maintenance préventive', 999, 202, 'T598',
            'Mettre en place le système de maintenance préventive'],
    ];

    /** La marque que porte une ligne importée du document (#159 ①.5c) — elle la garde hors d'alignement. */
    private const OBSERVATION = 'Créée par #197 : imputation du document 2027 absente du classeur';

    public function run(): void
    {
        $exercice = Exercice::query()->whereNull('deleted_at')->where('annee', self::ANNEE)->first();

        if (! $exercice) {
            throw new RuntimeException('Aucun exercice ' . self::ANNEE . ' sur ce parc : #197 n\'a rien à créer ici.');
        }

        $classeurs = Budget::query()->whereNull('deleted_at')
            ->where('exercice_id', $exercice->id)->orderBy('id')->get();

        if ($classeurs->count() !== 1) {
            throw new RuntimeException('Classeur de ' . self::ANNEE . ' non unique (' . $classeurs->count()
                . ' classeur(s)) : #197 refuse de choisir.');
        }

        $classeur = $classeurs->first();
        $document = $this->document();
        $montants = $this->montantsDuDocument($document);

        $this->dire(sprintf('Classeur %s (id %d, %d lignes, total %s F) · exercice %d (id %d) · document %s F sur %d imputations · %d à soutenir',
            $classeur->code, $classeur->id,
            DB::table('lignes_budgetaires')->whereNull('deleted_at')->where('budget_id', $classeur->id)->count(),
            $this->f($classeur->budget_total), self::ANNEE, $exercice->id, $this->f(array_sum($document)),
            count($document), count(self::IMPUTATIONS)));

        [$etat, $alertes] = $this->recense($exercice, $classeur);

        $creees = ['nomenclature' => 0, 'ligne' => 0, 'tache' => 0];
        $tenues = ['nomenclature' => 0, 'ligne' => 0, 'tache' => 0];
        $lignes = [];
        $total_cree = 0.0;
        $total_avant = (float) $classeur->budget_total;
        $relue = [];

        DB::transaction(function () use ($exercice, $classeur, $montants, $etat, $document, $total_avant,
            &$creees, &$tenues, &$lignes, &$alertes, &$total_cree, &$relue) {

            foreach (self::IMPUTATIONS as $code => [$rubrique, $compteId, $activiteId, $codeTache, $libelleTache]) {
                $montant = $montants[$code];
                $etatactuel = $etat[$code];
                $tr = ['code' => $code, 'montant' => $montant, 'rubrique' => $rubrique];

                // — rang 1 : la nomenclature de l'exercice
                if ($etatactuel['nomenclature'] === null) {
                    $tr['nomenclature'] = 'CRÉÉE ' . $this->creeNomenclature($exercice, $code, $rubrique,
                        $compteId, $alertes);
                    $creees['nomenclature']++;
                } else {
                    $n = $etatactuel['nomenclature'];
                    $tr['nomenclature'] = "en place (id $n->id, « " . $this->serre($n->libelle) . ' »)';
                    $tenues['nomenclature']++;
                }

                $nomenclatureId = $etatactuel['nomenclature']->id ?? $this->idDeNomenclature($exercice, $code);

                // — rang 2 : la ligne du classeur
                if ($etatactuel['ligne'] === null) {
                    $id = $this->creeLigne($classeur, $nomenclatureId, $montant);
                    $tr['ligne'] = "CRÉÉE (id $id, " . $this->f($montant) . ' F, marquée « issue du document »)';
                    $creees['ligne']++;
                    $total_cree += (float) $montant;
                } else {
                    $l = $etatactuel['ligne'];
                    $tr['ligne'] = 'en place (id ' . $l->id . ', ' . $this->f($l->budget_initial) . ' F'
                        . (abs((float) $l->budget_initial - $montant) > 0.5 ? ' · DIFFÉRENT DU DOCUMENT' : '')
                        . ')';
                    $tenues['ligne']++;
                }

                // — rang 3 : la tâche porteuse
                if ($etatactuel['porteuses'] === 0) {
                    $id = $this->creeTache($exercice, $nomenclatureId, $activiteId, $codeTache, $libelleTache, $code);
                    $tr['tache'] = "CRÉÉE (id $id, $codeTache, « " . $this->serre($libelleTache)
                        . " », activité $activiteId)";
                    $creees['tache']++;
                } else {
                    $tr['tache'] = 'en place (' . $etatactuel['porteuses'] . ' tâche(s) porteuse(s))';
                    $tenues['tache']++;
                }

                $lignes[] = $tr;
            }

            $classeur->recalculerTotaux();

            // La post-condition est relue DANS la transaction : un support annoncé mais invisible au
            // portage annule la passe entière plutôt que de laisser la moitié des lignes posées.
            $relue = $this->controle($exercice, $classeur, $document, $total_avant + $total_cree);
        });

        foreach ($alertes as $a) {
            $this->dire('  attention · ' . $a);
        }

        $this->bilan($lignes, $creees, $tenues, $relue, $montants);
    }

    /**
     * Les 118 imputations chiffrées, lues chez le seeder de portage (règle 1). Refus si la constante a
     * disparu ou si sa somme n'est plus l'empreinte mesurée : c'est le document qui a bougé, et #197 ne
     * crée pas des supports pour un papier qu'il n'a pas recensé.
     *
     * @return array<string, int|float>
     */
    private function document(): array
    {
        $constantes = (new ReflectionClass(TachesAeCp2027Seeder::class))->getConstants();
        $depenses = $constantes['DEPENSES_2027'] ?? null;

        if (! is_array($depenses)) {
            throw new RuntimeException('TachesAeCp2027Seeder::DEPENSES_2027 introuvable : #197 ne devine '
                . 'aucun montant, il les lit chez le seeder qui dose.');
        }

        $somme = (float) array_sum($depenses);

        if (abs($somme - self::SOMME_DU_PORTAGE) > 0.5) {
            throw new RuntimeException('Le document qui dose vaut ' . $this->f($somme) . ' F sur '
                . count($depenses) . ' imputations, et non ' . $this->f(self::SOMME_DU_PORTAGE)
                . ' F : #197 est ancré sur le papier du 2026-12-09. Recenser avant de créer ('
                . 'harnais/sonde_lignes_absentes_197.php).');
        }

        return $depenses;
    }

    /**
     * Le seul sous-ensemble que #197 a à soutenir, vérifié en deux points : chaque code de la table est
     * bien dosé par le document, et leur somme retombe sur l'empreinte des 24 orphelines.
     *
     * @param  array<string, int|float>  $document
     * @return array<string, int|float>
     */
    private function montantsDuDocument(array $document): array
    {
        $horsDocument = array_diff_key(self::IMPUTATIONS, $document);

        if ($horsDocument !== []) {
            throw new RuntimeException('Imputation(s) de la table #197 absentes du document qui dose : '
                . implode(', ', array_keys($horsDocument)) . ' — le portage ne les écrirait jamais.');
        }

        $montants = array_intersect_key($document, self::IMPUTATIONS);
        $somme = (float) array_sum($montants);

        if (abs($somme - self::SOMME_DU_DOCUMENT) > 0.5) {
            throw new RuntimeException('Empreinte du document changée : les ' . count($montants)
                . ' imputations de #197 valent ' . $this->f($somme) . ' F et non '
                . $this->f(self::SOMME_DU_DOCUMENT) . ' F. Recenser avant de créer ('
                . 'harnais/sonde_lignes_absentes_197.php).');
        }

        return $montants;
    }

    /**
     * Ce qui manque, rang par rang, pour chacun des 24 codes — dans les termes mêmes du portage : la ligne
     * doit rejoindre la nomenclature de l'exercice, et la tâche doit être porteuse (sous-tâche, ou tâche
     * sans enfant vivant) sur CETTE nomenclature, jamais sur le code seul (#137).
     *
     * @return array{0: array<string, array>, 1: array<int, string>}
     */
    private function recense(Exercice $exercice, Budget $classeur): array
    {
        $codes = array_keys(self::IMPUTATIONS);
        $alertes = [];

        $nomenclatures = DB::table('nomenclature_budgetaire')
            ->whereNull('deleted_at')->where('exercice_id', $exercice->id)->where('type', 'depense')
            ->whereIn('code', $codes)->get()->groupBy('code');

        $lignes = DB::table('lignes_budgetaires as l')
            ->whereNull('l.deleted_at')->where('l.budget_id', $classeur->id)
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 'l.nomenclature_id')
            ->whereNull('n.deleted_at')->whereIn('n.code', $codes)
            ->get(['l.id', 'l.budget_initial', 'l.est_issue_document', 'l.nomenclature_id', 'n.code'])
            ->keyBy('nomenclature_id');

        $porteuses = DB::table('taches as t')
            ->whereNull('t.deleted_at')->where('t.exercice_id', $exercice->id)
            ->whereIn('t.nomenclature_id', function ($q) use ($codes) {
                $q->select('id')->from('nomenclature_budgetaire')
                    ->whereNull('deleted_at')->whereIn('code', $codes);
            })
            ->where(function ($q) {
                $q->where('t.niveau', 'sous_tache')->orWhere(function ($s) {
                    $s->where('t.niveau', 'tache')->whereNotExists(function ($e) {
                        $e->selectRaw('1')->from('taches as st')
                            ->whereColumn('st.parent_id', 't.id')->where('st.niveau', 'sous_tache')
                            ->whereNull('st.deleted_at');
                    });
                });
            })->get(['t.nomenclature_id'])->countBy('nomenclature_id');

        $etat = [];

        foreach ($codes as $code) {
            $ns = $nomenclatures->get($code, collect());

            if ($ns->count() > 1) {
                throw new RuntimeException("Deux nomenclatures vivantes de l'exercice " . self::ANNEE
                    . ' portent le code ' . $code . ' (ids ' . $ns->pluck('id')->implode(', ')
                    . ') : l\'index unique a cédé, #197 refuse de choisir.');
            }

            $n = $ns->first();
            $liee = $n === null ? null : $lignes->get($n->id);
            $doublons = $n === null ? 0 : $lignes->filter(fn ($l) => (string) $l->code === (string) $code)->count();

            if ($doublons > 1) {
                throw new RuntimeException('Deux lignes vivantes du classeur ' . $classeur->code
                    . ' sur le code ' . $code . ' : l\'index unique (budget_id, nomenclature_id) a cédé, '
                    . '#197 refuse de choisir.');
            }

            $etatactuel = [
                'nomenclature' => $n,
                'ligne' => $liee,
                'porteuses' => $n === null ? 0 : (int) ($porteuses[$n->id] ?? 0),
            ];

            if ($n === null) {
                $ombres = DB::table('nomenclature_budgetaire')->whereNull('deleted_at')
                    ->where('code', $code)->where('exercice_id', '!=', $exercice->id)
                    ->where('type', 'depense')->count();

                if ($ombres > 0) {
                    $alertes[] = "$code : $ombres nomenclature(s) de ce code dans une autre couronne, aucune en "
                        . self::ANNEE . ' — la nouvelle ne reconduit personne (reconduit_de_id laissé vide).';
                }
            } else {
                $homonymes = DB::table('nomenclature_budgetaire')->whereNull('deleted_at')
                    ->where('exercice_id', $exercice->id)->where('type', 'depense')
                    ->where('id', '!=', $n->id)
                    ->whereRaw('lower(trim(libelle)) = ?', [mb_strtolower(trim($n->libelle))])->get();

                if ($homonymes->isNotEmpty()) {
                    $alertes[] = "$code : la nomenclature $n->id porte le même libellé que "
                        . $homonymes->pluck('id')->implode(', ')
                        . ' — ' . $homonymes->map(fn ($h) => "« $h->code $h->libelle »")->implode(', ') . '.';
                }
            }

            $corbeille = DB::table('nomenclature_budgetaire')->whereNotNull('deleted_at')
                ->where('exercice_id', $exercice->id)->where('code', $code)->count();

            if ($corbeille > 0) {
                $alertes[] = "$code : $corbeille nomenclature(s) de ce code à la corbeille de l'exercice "
                    . self::ANNEE . ' — elles ne sont pas remplacées.';
            }

            $etat[$code] = $etatactuel;
        }

        return [$etat, $alertes];
    }

    /** La nomenclature manquante, rattachée au compte dit par la table. Retourne son libellé posé. */
    private function creeNomenclature(Exercice $exercice, string $code, string $rubrique,
        ?int $compteId, array &$alertes): string
    {
        if ($compteId === null) {
            throw new RuntimeException("Nomenclature $code absente de l'exercice " . self::ANNEE
                . ' et la table #197 ne dit pas sous quel compte la créer.');
        }

        $compte = DB::table('nomenclature_budgetaire')->whereNull('deleted_at')->where('id', $compteId)->first();

        if (! $compte || $compte->exercice_id != $exercice->id || $compte->niveau !== 'compte') {
            throw new RuntimeException("Compte parent $compteId inutilisable pour $code : "
                . ($compte ? "niveau $compte->niveau, couronne $compte->exercice_id" : 'ligne absente') . '.');
        }

        $groupe = DB::table('groupes_nomenclature')->where('id', $compte->groupe_id)->first();

        if (! $groupe || $groupe->type !== 'depense') {
            throw new RuntimeException("Groupe $compte->groupe_id du compte $compteId : "
                . ($groupe ? 'type ' . $groupe->type : 'introuvable') . ', non conforme à une dépense '
                . '(règle du modèle NomenclatureBudgetaire::saving).');
        }

        $maintenant = now()->toDateTimeString();

        DB::table('nomenclature_budgetaire')->insert([
            'code' => $code,
            'libelle' => $rubrique,
            'classe' => $compte->classe,
            'type' => 'depense',
            'niveau' => 'ligne',
            'parent_id' => $compte->id,
            'version' => 1,
            'ordre' => 0,
            'actif' => true,
            'date_mise_en_vigueur' => '2026-01-01',
            'exercice' => self::ANNEE,
            'exercice_id' => $exercice->id,
            'groupe_id' => $compte->groupe_id,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);

        $alertes[] = "$code : nomenclature créée sous le compte $compte->code « $compte->libelle », classe "
            . "$compte->classe, groupe $groupe->code « $groupe->libelle ».";

        return $this->serre($rubrique);
    }

    /** L'id de la nomenclature qui vient d'être posée — relue, pas supposée. */
    private function idDeNomenclature(Exercice $exercice, string $code): int
    {
        $id = DB::table('nomenclature_budgetaire')->whereNull('deleted_at')
            ->where('exercice_id', $exercice->id)->where('type', 'depense')->where('code', $code)->value('id');

        if ($id === null) {
            throw new RuntimeException("Nomenclature $code annoncée créée et introuvable : la passe s'est "
                . 'arrêtée avant son écriture.');
        }

        return (int) $id;
    }

    /** La ligne du classeur, au montant du document, marquée « issue du document » (règle 3). */
    private function creeLigne(Budget $classeur, int $nomenclatureId, int $montant): int
    {
        $maintenant = now()->toDateTimeString();

        return (int) DB::table('lignes_budgetaires')->insertGetId([
            'budget_id' => $classeur->id,
            'nomenclature_id' => $nomenclatureId,
            'budget_initial' => $montant,
            'montant_initial' => 0,
            'budget_rectifie' => $montant,
            'virements_entrants' => 0,
            'virements_sortants' => 0,
            'engage' => 0,
            'ordonne' => 0,
            'liquide' => 0,
            'paye' => 0,
            'disponible_engagement' => $montant,
            'disponible_ordonnancement' => 0,
            'est_issue_document' => true,
            'est_issue_collectif' => false,
            'observations' => self::OBSERVATION,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);
    }

    /**
     * La tâche porteuse : une `tache` sans enfant, posée sur la nomenclature de l'exercice, les cinq
     * colonnes vides — c'est `TachesAeCp2027Seeder` qui les héritera de l'activité d'accueil (règle 4 du
     * portage), et qui dosera l'AE et le CP.
     */
    private function creeTache(Exercice $exercice, int $nomenclatureId, ?int $activiteId,
        ?string $codeTache, ?string $libelle, string $code): int
    {
        if ($activiteId === null || $codeTache === null || $libelle === null) {
            throw new RuntimeException("Aucune tâche porteuse pour $code sur la nomenclature $nomenclatureId"
                . ' et la table #197 n\'en donne pas les trois éléments (activité, code, libellé).');
        }

        $activite = DB::table('activites')->whereNull('deleted_at')->where('id', $activiteId)->first();

        if (! $activite || $activite->exercice_id != $exercice->id) {
            throw new RuntimeException("Activité d'accueil $activiteId hors de l'exercice " . self::ANNEE
                . " pour la tâche de $code : "
                . ($activite ? 'couronne ' . $activite->exercice_id : 'introuvable') . '.');
        }

        $prise = DB::table('taches')->whereNull('deleted_at')->where('code', $codeTache)
            ->get(['id', 'exercice_id', 'libelle']);

        if ($prise->isNotEmpty()) {
            throw new RuntimeException("Le code de tâche $codeTache est déjà pris ("
                . $prise->pluck('id')->implode(', ') . ') : #197 ne renomme pas une tâche existante — '
                . 'prendre le suivant et vérifier le témoin.');
        }

        $maintenant = now()->toDateTimeString();

        return (int) DB::table('taches')->insertGetId([
            'activite_id' => $activiteId,
            'nomenclature_id' => $nomenclatureId,
            'code' => $codeTache,
            'libelle' => $libelle,
            'niveau' => 'tache',
            'exercice_id' => $exercice->id,
            'ordre' => 0,
            'actif' => true,
            'masquee' => false,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);
    }

    /**
     * La post-condition, relue dans la transaction : les 24 supports sont en place, donc les 118
     * imputations du document sont désormais portables, la somme qu'elles valent est celle du document, et
     * le total du classeur a suivi les lignes créées. Un seul de ces trois points faux annule la passe.
     *
     * @param  array<string, int|float>  $document
     * @return array{lignes:int, dotation:float, portables:int, somme_portee:int, taches:int, total:float, motifs:string}
     */
    private function controle(Exercice $exercice, Budget $classeur, array $document, float $total_attendu): array
    {
        $lignes = DB::table('lignes_budgetaires as l')
            ->whereNull('l.deleted_at')->where('l.budget_id', $classeur->id)
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 'l.nomenclature_id')->whereNull('n.deleted_at')
            ->get(['l.budget_initial', 'n.id as nomenclature_id', 'n.code']);

        $parCode = $lignes->groupBy('code');
        $dotation = (float) $lignes->sum('budget_initial');
        $total_stocke = (float) DB::table('budgets')->where('id', $classeur->id)->value('budget_total');

        $porteuses = DB::table('taches as t')
            ->whereNull('t.deleted_at')->where('t.exercice_id', $exercice->id)->whereNotNull('t.nomenclature_id')
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 't.nomenclature_id')->whereNull('n.deleted_at')
            ->where(function ($q) {
                $q->where('t.niveau', 'sous_tache')->orWhere(function ($s) {
                    $s->where('t.niveau', 'tache')->whereNotExists(function ($e) {
                        $e->selectRaw('1')->from('taches as st')
                            ->whereColumn('st.parent_id', 't.id')->where('st.niveau', 'sous_tache')
                            ->whereNull('st.deleted_at');
                    });
                });
            })->get(['t.id', 'n.id as nomenclature_id', 'n.code']);

        $porteusesParCode = $porteuses->groupBy('code');

        $portables = 0;
        $somme = 0;
        $dosees = 0;
        $manquants = [];

        foreach ($document as $code => $montant) {
            $auClasseur = $parCode->get($code);
            $auPorteur = $porteusesParCode->get($code);

            if ($auClasseur === null) {
                $manquants[] = "$code sans ligne au classeur";
                continue;
            }

            if ($auPorteur === null) {
                $manquants[] = "$code sans tâche porteuse";
                continue;
            }

            $commune = $auPorteur->pluck('nomenclature_id')->intersect($auClasseur->pluck('nomenclature_id'))
                ->unique();

            if ($commune->count() !== 1) {
                $manquants[] = "$code sans nomenclature commune";
                continue;
            }

            $portables++;
            $somme += (float) $montant;
            $dosees += $auPorteur->filter(fn ($t) => (int) $t->nomenclature_id === (int) $commune->first())->count();
        }

        if ($manquants !== []) {
            throw new RuntimeException('Post-condition remplie à l\'envers — ' . count($manquants)
                . ' imputation(s) sans support après la passe : ' . implode(', ', $manquants) . '.');
        }

        if ($portables !== count($document)) {
            throw new RuntimeException('Post-condition remplie à l\'envers : ' . $portables . ' imputations '
                . 'relues portables pour ' . count($document) . ' chiffrées au document.');
        }

        if (abs($somme - self::SOMME_DU_PORTAGE) > 0.5) {
            throw new RuntimeException('Les imputations portables valent ' . $this->f($somme) . ' F et non '
                . $this->f(self::SOMME_DU_PORTAGE) . ' F.');
        }

        if (abs($total_stocke - $total_attendu) > 0.5) {
            throw new RuntimeException('Total du classeur faux : ' . $this->f($total_stocke) . ' F stocké, '
                . $this->f($total_attendu) . ' F attendu — `Budget::recalculerTotaux()` n\'a pas suivi '
                . 'les lignes créées de ' . $classeur->code . '.');
        }

        return [
            'lignes' => DB::table('lignes_budgetaires')->whereNull('deleted_at')
                ->where('budget_id', $classeur->id)->count(),
            'dotation' => $dotation,
            'portables' => $portables,
            'chiffrées' => count($document),
            'somme_portee' => $somme,
            'taches' => $dosees,
            'total' => $total_stocke,
            'motifs' => '',
        ];
    }

    private function bilan(array $lignes, array $creees, array $tenues, array $relue, array $montants): void
    {
        $this->dire('');

        foreach ($lignes as $t) {
            $this->dire(sprintf('  %s %15s F', $t['code'], $this->f($t['montant'])));
            $this->dire('      nomenclature : ' . $t['nomenclature']);
            $this->dire('      ligne        : ' . $t['ligne']);
            $this->dire('      tâche        : ' . $t['tache']);
        }

        $this->dire('');
        $this->dire('  créées : ' . $creees['nomenclature'] . ' nomenclatures, ' . $creees['ligne']
            . ' lignes, ' . $creees['tache'] . ' tâches · déjà en place : ' . $tenues['nomenclature']
            . ' nomenclatures, ' . $tenues['ligne'] . ' lignes, ' . $tenues['tache']
            . ' groupes de tâches');

        $this->dire('  classeur relu : ' . $relue['lignes'] . ' lignes vivantes · dotation '
            . $this->f($relue['dotation']) . ' F · total ' . $this->f($relue['total']) . ' F');
        $this->dire('  supports : ' . $relue['portables'] . ' imputations du document portables ('
            . $relue['chiffrées'] . ' chiffrées, dont ' . count($montants)
            . ' soutenues ici) — ligne ET tâche porteuse sur la même nomenclature · '
            . $this->f($relue['somme_portee']) . ' F sur ' . $relue['taches'] . ' tâches');

        $this->dire('  rien n\'est dosé ici : relancer `php artisan db:seed --class=TachesAeCp2027Seeder` '
            . 'pour porter les ' . $this->f(array_sum($montants)) . ' F manquants et remplir les cinq '
            . 'colonnes (Σ AE de l\'exercice attendue : ' . $this->f(self::SOMME_DU_PORTAGE) . ' F).');
    }

    private function serre(?string $v, int $n = 46): string
    {
        return str_replace("\n", ' ', mb_substr(trim((string) $v), 0, $n));
    }

    private function f(int|float $v): string
    {
        return number_format((float) $v, 0, ',', ' ');
    }

    /** `Illuminate\Database\Seeder` ne définit ni line() ni info() : sur STDOUT hors commande. */
    private function dire(string $ligne): void
    {
        if ($this->command) {
            $this->command->line($ligne);

            return;
        }

        fwrite(STDOUT, $ligne . PHP_EOL);
    }
}

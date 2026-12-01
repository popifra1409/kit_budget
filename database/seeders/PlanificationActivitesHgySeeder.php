<?php

namespace Database\Seeders;

use App\Models\Activite;
use App\Models\Indicateur;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Remplit les six colonnes du rapport « Activités d’un sous-programme » pour l’Hôpital Général
 * de Yaoundé : Désignation (déjà en base), Objectif, Extrant(s), Indicateurs, Baseline, Cible,
 * Zone d’exécution.
 *
 * Périmètre : 93 des 103 activités de SP-410, SP-412, SP-413 et SP-414.
 *   — les 8 lignes #7 à #14 (ACT1 à ACT8 de 414-A2) sont des titres de chapitres de la
 *     nomenclature, pas des activités : elles ne sont pas touchées ;
 *   — les 2 activités de 414-A13 (#95 veille juridique, #96 sécurisation des conventions)
 *     restent en attente : le référentiel `services` n’a ni direction juridique, ni cellule des
 *     marchés, ni audit interne, donc aucune zone fidèle ne peut leur être donnée.
 *
 * Trois règles commandent l’écriture :
 *   1. `indicateurable_type` doit valoir l’alias du morph map (« activite »), pas la FQCN : le
 *      blade du rapport lit `activites.indicateurs.valeur_reference` et `.valeur_cible`. Un
 *      indicateur laissé au sous-programme n’apparaît jamais dans ces deux colonnes. L’écriture
 *      passe donc par `$activite->indicateurs()`, qui résout l’alias tout seul.
 *   2. `indicateurs.code` est UNIQUE en global (pas par propriétaire) : les codes sont alloués à
 *      l’exécution, `withTrashed()` compris, à la suite des IND déjà posés — IND117 en base de
 *      production, donc la série démarre à IND118.
 *   3. Mode additif, JAMAIS DUPLICATA : une colonne déjà renseignée est sautée ; et si l’activité
 *      porte DÉJÀ au moins un extrant (respectivement un indicateur), tous ceux prévus pour elle
 *      sont passés, même sous une autre formulation. La base de production a sa propre wording sur
 *      12 extrants et 5 indicateurs : poser la nôtre en plus ferait deux lignes de même sens dans
 *      le rapport. Les lignes ainsi écartées sont imprimées à la fin, jamais tues.
 *
 * Baseline : `valeur_reference` reste NULL (marquée « à sourcer ») sauf pour les activités
 * nouvelles où partir de zéro est une donnée certaine (0). La source à consulter est écrite dans
 * `source_verification`, la formule dans `mode_calcul`. Les cibles exprimées en variation relative
 * versus 2026 laissent `valeur_cible` NULL et portent la variation dans `mode_calcul`.
 *
 * Ligne par ligne, l’identifiant est verrouillé par une empreinte (`numero`, et `lib` pour les 6
 * activités héritées sans numero) plus le code du sous-programme. Une activité passée en corbeille
 * est refusée elle aussi — `withoutGlobalScopes()` neutralise la portée `SoftDeletes`, donc la
 * ligne serait trouvée et écrite sans jamais revenir à l’écran. Une seule empreinte fausse fait
 * refuser TOUTE l’exécution : le seed ne s’exécute pas sur un parc qui n’est pas celui qui a été
 * audité.
 *
 * `created_by` reste NULL (aucune session d’authentification en CLI) : les lignes injectées ne sont
 * attribuées à personne, contrairement à une saisie à l’écran.
 *
 * Parc audité : `kit_budget` (la base de production). Les 87 lignes à `numero` y tombent sur les
 * mêmes identifiants que lors de l’audit ; les 6 activités héritées ont été RENOMMÉES en base, leurs
 * empreintes `lib` portent donc la wording de production (#2 « Réhabiliter… », #4 « Améliorer la
 * disponibilité… », #6 « Prendre en charge les cas sociaux… »). #7 à #14 de SP-414 y sont aussi
 * devenues des activités nommées : elles restent HORS périmètre (décision du 2026-12-01), ce sont
 * des lignes de fonctionnement, pas des activités du rapport.
 *
 * Lancement (production) :
 *   DB_DATABASE=kit_budget php artisan db:seed --class=PlanificationActivitesHgySeeder
 */
class PlanificationActivitesHgySeeder extends Seeder
{
    private const ANNEE_BASE = 2026;

    private const ANNEE_CIBLE = 2027;

    /** `Illuminate\Database\Seeder` ne définit ni line() ni info() : on écrit via la commande, sinon sur STDOUT. */
    private function say(string $ligne): void
    {
        if ($this->command ?? null) { $this->command->line($ligne); return; }

        fwrite(STDOUT, $ligne."\n");
    }

    public function run(): void
    {
        $base = (string) config('database.connections.'.config('database.default').'.database');
        $this->say('Base visée : '.config('database.default').' → '.$base);

        $refus = [];
        $ecrit = ['objectif' => 0, 'zone' => 0, 'extrant' => 0, 'indicateur' => 0];
        $saute = ['objectif' => 0, 'zone' => 0];
        $doublon = ['extrant' => [], 'indicateur' => []];
        $lignes = 0;

        try {
            DB::transaction(function () use (&$refus, &$ecrit, &$saute, &$doublon, &$lignes) {
                $suivant = $this->prochainCodeIndice();

                foreach (self::LIGNES as $ligne) {
                    $act = $this->verifier($ligne, $refus);
                    if (! $act) {
                        continue;
                    }
                    $lignes++;

                    $ecrit['objectif'] += $this->poserChamp($act, 'objectif', $ligne['obj'], $saute);
                    $ecrit['zone'] += $this->poserChamp($act, 'zone_execution', $ligne['zone'], $saute);

                    // La garde est « l'activité porte déjà UNE ligne », non « déjà la MÊME » : la base
                    // de production a sa propre formulation sur 12 extrants et 5 indicateurs, et poser
                    // la nôtre à côté ferait deux lignes de même sens au rapport. `withTrashed()` : une
                    // ligne jetée à l'écran est un choix, pas une place libre à reboucher.
                    if ($act->extrants()->withTrashed()->exists()) {
                        $doublon['extrant'][] = "#{$act->id} (".count($ligne['extr']).')';
                    } else {
                        foreach ($ligne['extr'] as $e) {
                            $act->extrants()->create([
                                'libelle' => $e[0],
                                'quantite_prevue' => $e[1],
                                'unite_mesure' => $e[2],
                            ]);
                            $ecrit['extrant']++;
                        }
                    }

                    if ($act->indicateurs()->withTrashed()->exists()) {
                        $doublon['indicateur'][] = "#{$act->id} (".count($ligne['ind']).')';
                    } else {
                        foreach ($ligne['ind'] as $i) {
                            $act->indicateurs()->create([
                                'code' => 'IND'.($suivant++),
                                'libelle' => $i['lib'],
                                'unite_mesure' => $i['u'],
                                'sens' => $i['sens'],
                                'periodicite_mesure' => $i['per'],
                                'valeur_reference' => $i['base'] ?? null,
                                'annee_reference' => self::ANNEE_BASE,
                                'valeur_cible' => $i['cible'] ?? null,
                                'annee_cible' => self::ANNEE_CIBLE,
                                'source_verification' => $i['src'] ?? null,
                                'mode_calcul' => $i['mode'] ?? null,
                                'objectif_associe' => isset($i['roll']) ? 'Remonte vers '.$i['roll'].' du sous-programme' : null,
                            ]);
                            $ecrit['indicateur']++;
                        }
                    }
                }

                if ($refus) {
                    throw new RuntimeException('empreintes non conformes');
                }
            });
        } catch (RuntimeException) {
            $this->say('');
            $this->say('<error>EXÉCUTION REFUSÉE — rien n’a été écrit.</error> La base n’est pas celle qui a été auditée :');
            foreach ($refus as $r) {
                $this->say('  · '.$r);
            }

            return;
        }

        $this->say('');
        $this->say('<info>Activités traitées : '.$lignes.'/'.count(self::LIGNES).'</info>');
        $this->say('écrits   : objectif '.$ecrit['objectif'].', zone '.$ecrit['zone'].
            ', extrants '.$ecrit['extrant'].', indicateurs '.$ecrit['indicateur']);
        $this->say('déjà-là  : objectif '.$saute['objectif'].', zone '.$saute['zone']);
        $this->say('non posés, activité déjà pourvue d’un autre libellé : '.
            count($doublon['extrant']).' ligne(s) d’extrant, '.count($doublon['indicateur']).' ligne(s) d’indicateur');
        foreach (['extrant', 'indicateur'] as $c) {
            foreach ($doublon[$c] as $d) {
                $this->say('  · '.$c.' '.$d.' — à saisir à la main si la formulation de la base ne suffit pas');
            }
        }
        $this->say('Baseline laissées vides (à sourcer) : '.
            Indicateur::whereNull('valeur_reference')->where('indicateurable_type', 'activite')->count().' indicateurs');
        $this->say('Ne pas oublier : `php artisan cache:clear` si un panneau Filament tourne, et le `filter()` du blade');
        $this->say('qui rend « — » une baseline ou une cible égale à 0 (#7-#14 et les lignes posées à 0 ici).');
    }

    /**
     * Plus haut INDnn déjà pris, suppressions comprises : la contrainte `indicateurs_code_unique`
     * couvre les lignes en corbeille.
     */
    private function prochainCodeIndice(): int
    {
        $max = Indicateur::withTrashed()->pluck('code')
            ->map(fn ($c) => preg_match('/^IND(\d+)$/i', trim((string) $c), $m) ? (int) $m[1] : 0)
            ->max() ?? 0;

        return $max + 1;
    }

    /** @return Activite|null null = ligne refusée (motif déjà poussé dans $refus) */
    private function verifier(array $ligne, array &$refus): ?Activite
    {
        $act = Activite::withoutGlobalScopes()->find($ligne['id']);

        if (! $act) {
            $refus[] = "#{$ligne['id']} n’existe pas (attendu {$ligne['sp']} / {$ligne['num']})";

            return null;
        }
        if ($act->trashed()) {
            $refus[] = "#{$ligne['id']} est en corbeille (supprimé le {$act->deleted_at}) : aucune écriture";

            return null;
        }
        if ($ligne['num'] !== null && $act->numero !== $ligne['num']) {
            $refus[] = "#{$ligne['id']} porte le numero ".($act->numero ?? 'NULL').", attendu {$ligne['num']}";

            return null;
        }
        if ($ligne['lib'] !== null && ! str_starts_with(mb_strtolower(trim($act->libelle)), mb_strtolower($ligne['lib']))) {
            $refus[] = "#{$ligne['id']} se nomme « ".trim($act->libelle)." », attendu « {$ligne['lib']}… »";

            return null;
        }

        $sp = $act->action?->sousProgrammeEp?->code;
        if ($sp !== $ligne['sp']) {
            $refus[] = "#{$ligne['id']} est rattaché à ".($sp ?? 'aucun sous-programme').", attendu {$ligne['sp']}";

            return null;
        }

        return $act;
    }

    /** Écrit la colonne si elle est vide. Renvoie 1 si écrit, 0 si sautée. */
    private function poserChamp(Activite $act, string $colonne, string $valeur, array &$saute): int
    {
        $cle = $colonne === 'zone_execution' ? 'zone' : 'objectif';

        if (filled($act->{$colonne})) {
            $saute[$cle]++;
            if (trim((string) $act->{$colonne}) !== trim($valeur)) {
                $this->say("  #{$act->id} : {$colonne} déjà renseigné, non écrasé");
            }

            return 0;
        }

        $act->{$colonne} = $valeur;
        $act->save();

        return 1;
    }

    /**
     * Une ligne = une activité. Clés : id (clé d’accès), num (numero attendu, null = activité
     * héritée sans numero), lib (début de libellé, seul empreinte possible des héritées),
     * sp (sous-programme attendu), obj, zone (codes du référentiel `services`),
     * extr = [libellé, quantité prévue, unité], ind = indicateur rattaché à l’activité.
     */
    private const LIGNES = [

        /* ───────────────────────── SP-410 · Prévention de la maladie en milieu hospitalier ───── */

        ['id' => 15, 'num' => 'ACT-2026-00001', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Réduire la méconnaissance des signes d’alerte des cancers du col, du sein et de la prostate',
            'zone' => 'SCE, SEONC, SE',
            'extr' => [['Campagne de sensibilisation aux signes d’alerte réalisée', 4, 'campagne']],
            'ind' => [
                ['lib' => 'Taux de personnes sensibilisées déclarant connaître au moins deux signes d’alerte',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 60,
                    'src' => 'Fiches de campagne 2026 (SCE, SEONC)', 'mode' => 'réponses positives / personnes sensibilisées × 100'],
            ],
        ],

        ['id' => 16, 'num' => 'ACT-2026-00002', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Disposer, dans chaque service médical, d’un relais formé à la détection des maladies non transmissibles',
            'zone' => 'TLSM, SDRH',
            'extr' => [
                ['Session de formation du personnel aux MNT', 2, 'session'],
                ['Agent attesté en détection et orientation', 60, 'agent'],
            ],
            'ind' => [
                ['lib' => 'Taux de services médicaux couverts par au moins un agent formé',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 70,
                    'src' => 'Registre des attestations SDRH', 'mode' => 'services avec ≥ 1 agent attesté / services médicaux × 100'],
            ],
        ],

        ['id' => 23, 'num' => 'ACT-2026-00009', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Raccourcir le délai entre un dépistage positif et la première consultation spécialisée',
            'zone' => 'SCE, SEONC, SAM',
            'extr' => [['Protocole de circuit de référence rapide signé', 1, 'protocole']],
            'ind' => [
                ['lib' => 'Délai médian entre dépistage positif et première consultation spécialisée',
                    'u' => 'jours', 'sens' => 'baisse', 'per' => 'semestrielle', 'cible' => 7,
                    'src' => 'Registres SCE / SEONC 2026', 'mode' => 'médiane des délais sur les cas adressés'],
            ],
        ],

        ['id' => 24, 'num' => 'ACT-2026-00010', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Faire des patients chroniques des acteurs de leur traitement',
            'zone' => 'SENDROCRINO, SCARDIO, SNEPHRO, SEPHRE',
            'extr' => [
                ['Programme d’éducation thérapeutique écrit', 1, 'programme'],
                ['Séance d’éducation thérapeutique tenue', 12, 'séance'],
            ],
            'ind' => [
                ['lib' => 'Taux de patients diabétiques ou hypertendus vus au moins deux fois dans l’année',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 50,
                    'src' => 'Carnets de suivi SENDROCRINO, SCARDIO', 'mode' => 'patients vus ≥ 2 fois / file active × 100'],
            ],
        ],

        ['id' => 25, 'num' => 'ACT-2026-00011', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Prévenir les complications invalidantes chez les patients suivis',
            'zone' => 'SENDROCRINO, SEPHRE, SNEPHRO',
            'extr' => [['Grille de dépistage du pied diabétique diffusée', 1, 'grille']],
            'ind' => [
                ['lib' => 'Taux de patients diabétiques examinés au moins une fois dans l’année',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 60,
                    'src' => 'Registres SENDROCRINO', 'mode' => 'patients examinés / file active diabète × 100'],
            ],
        ],

        ['id' => 26, 'num' => 'ACT-2026-00012', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Utiliser le temps d’attente pour transmettre le message de prévention',
            'zone' => 'SCE, SUM, BACCOU, SPN',
            'extr' => [
                ['Kit de supports bilingues de prévention', 1, 'kit'],
                ['Séance d’éducation en salle d’attente', 48, 'séance'],
            ],
            'ind' => [
                ['lib' => 'Taux de séances d’éducation pour la santé tenues / programmées',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'base' => 0, 'cible' => 80,
                    'src' => 'Planning et feuilles de présence (SCE, SERCOM)', 'mode' => 'séances tenues / séances planifiées × 100'],
            ],
        ],

        ['id' => 27, 'num' => 'ACT-2026-00013', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Donner au sous-programme un dispositif minimal de surveillance épidémiologique',
            'zone' => 'CSIS, SG, DG',
            'extr' => [
                ['Registre des maladies à déclaration obligatoire', 1, 'registre'],
                ['Point focal de surveillance désigné et formé', 1, 'agent'],
            ],
            'ind' => [
                ['lib' => 'Taux de cas à notification obligatoire déclarés dans les vingt-quatre heures',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'base' => 0, 'cible' => 90,
                    'src' => 'Registre MDO / antenne régionale du MINSANTE', 'mode' => 'cas déclarés ≤ 24 h / cas détectés × 100'],
            ],
        ],

        ['id' => 28, 'num' => 'ACT-2026-00014', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Tenir trois mois de besoin en situation d’afflux massif',
            'zone' => 'DAT, SERVEC, SSTERILI',
            'extr' => [['Dotation de contingence réceptionnée (EPI, tests rapides, désinfectants)', 1, 'dotation']],
            'ind' => [
                ['lib' => 'Taux de disponibilité du stock de contingence',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 80,
                    'src' => 'Inventaire DAT / SERVEC au 31/12/2026', 'mode' => 'rubriques au-dessus du seuil / rubriques suivies × 100'],
            ],
        ],

        ['id' => 17, 'num' => 'ACT-2026-00003', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Empêcher qu’un cas suspect de maladie émergente devienne une transmission nosocomiale',
            'zone' => 'SUM, S-ANESTHE-REA, LABO, SG',
            'extr' => [
                ['Procédure de prise en charge des cas suspects (Mpox, Ebola, choléra)', 1, 'procédure'],
                ['Revue du dispositif de veille', 4, 'revue'],
            ],
            'ind' => [
                ['lib' => 'Délai médian entre suspicion et isolement du cas',
                    'u' => 'heures', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => 2,
                    'src' => 'Registres SUM / dossiers des cas 2026', 'mode' => 'médiane (heure d’isolement − heure de suspicion)'],
            ],
        ],

        ['id' => 18, 'num' => 'ACT-2026-00004', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Faire fonctionner le comité PCI comme un organe qui décide et dont les décisions sont exécutées',
            'zone' => 'SG, BLOP, TLSM',
            'extr' => [
                ['Plan annuel du comité PCI adopté', 1, 'plan'],
                ['Procès-verbal de session du comité PCI', 4, 'PV'],
            ],
            'ind' => [
                ['lib' => 'Taux de décisions du comité PCI mises en œuvre',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 75,
                    'src' => 'PV du comité PCI / suivi SSTERILI', 'mode' => 'décisions soldées / décisions prises × 100'],
            ],
        ],

        ['id' => 32, 'num' => 'ACT-2026-00018', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Connaître le risque infectieux post-opératoire réel de l’HGY',
            'zone' => 'BLOP, S-ANESTHE-REA, SC-DIG-VISCE, SC-ORTHO-TRAUMA',
            'extr' => [
                ['Registre des infections du site opératoire', 1, 'registre'],
                ['Rapport trimestriel de surveillance des ISO', 4, 'rapport'],
            ],
            'ind' => [
                ['lib' => 'Taux d’infections du site opératoire',
                    'u' => '%', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => null,
                    'src' => 'Registre ISO / enquête de prévalence un jour',
                    'mode' => 'ISO / interventions × 100 — cible 2027 : −25 % versus baseline 2026', 'roll' => 'IND01'],
            ],
        ],

        ['id' => 33, 'num' => 'ACT-2026-00019', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Porter l’hygiène des mains et la production locale de solution hydroalcoolique à un niveau vérifiable',
            'zone' => 'TLSM, SSTERILI, SERVEC',
            'extr' => [
                ['Audit d’hygiène des mains', 4, 'audit'],
                ['Unité de production de solution hydroalcoolique en service', 1, 'unité'],
            ],
            'ind' => [
                ['lib' => 'Taux d’observation favorable à l’hygiène des mains',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 70,
                    'src' => 'Grilles d’audit PCI 2026', 'mode' => 'gestes conformes / occasions observées × 100'],
                ['lib' => 'Part de la solution hydroalcoolique produite localement',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 50,
                    'src' => 'Production SSTERILI / bons de commande SERVEC', 'mode' => 'litres produits sur place / litres consommés × 100'],
            ],
        ],

        ['id' => 34, 'num' => 'ACT-2026-00020', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Ramener la prescription aux antibiotiques tracés et adaptés',
            'zone' => 'LABO, SELABA, TLSM, DEPHARM',
            'extr' => [
                ['Antibiogramme annuel de l’hôpital', 1, 'rapport'],
                ['Liste des antibiotiques essentiels arrêtée', 1, 'liste'],
            ],
            'ind' => [
                ['lib' => 'Taux de prescriptions conformes à la liste des antibiotiques essentiels',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 80,
                    'src' => 'Revues d’ordonnances DEPHARM / LABO', 'mode' => 'prescriptions conformes / prescriptions revues × 100'],
                ['lib' => 'Taux de résistance des trois germes traceurs',
                    'u' => '%', 'sens' => 'baisse', 'per' => 'semestrielle', 'cible' => null,
                    'src' => 'Registres LABO 2026', 'mode' => 'isolats résistants / isolats testés × 100 — cible 2027 : −25 % versus baseline'],
            ],
        ],

        ['id' => 35, 'num' => 'ACT-2026-00021', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Garantir que tout dispositif médical critique arrive stérile et tracé',
            'zone' => 'SSTERILI, BLOP, DAT',
            'extr' => [['Système de traçabilité des dispositifs médicaux installé', 1, 'système']],
            'ind' => [
                ['lib' => 'Taux de dispositifs médicaux critiques stérilisés et tracés',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Registres SSTERILI', 'mode' => 'DM tracés / DM critiques utilisés × 100', 'roll' => 'IND08'],
            ],
        ],

        ['id' => 36, 'num' => 'ACT-2026-00022', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Faire de l’incinérateur un équipement qui tourne et du tri un réflexe',
            'zone' => 'ENTRE, UJ, BLOP, SUM',
            'extr' => [
                ['Procédure de tri des déchets à la source diffusée', 1, 'procédure'],
                ['Procès-verbal mensuel de fonctionnement de l’incinérateur', 12, 'PV'],
            ],
            'ind' => [
                ['lib' => 'Taux de jours de fonctionnement de l’incinérateur',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 85,
                    'src' => 'Journal de l’incinérateur / ENTRE', 'mode' => 'jours de fonctionnement / jours ouvrables × 100'],
            ],
        ],

        ['id' => 37, 'num' => 'ACT-2026-00023', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Protéger le personnel exposé et ne plus perdre un accident d’exposition au sang sans suivi',
            'zone' => 'SDRH, SG, TLSM, SUM',
            'extr' => [
                ['Campagne de vaccination hépatite B du personnel', 1, 'campagne'],
                ['Registre des accidents d’exposition au sang', 1, 'registre'],
            ],
            'ind' => [
                ['lib' => 'Taux de personnel éligible vacciné contre l’hépatite B',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 80,
                    'src' => 'Fichier vaccination SDRH', 'mode' => 'agents à trois doses / personnel exposé × 100'],
                ['lib' => 'Taux d’accidents d’exposition au sang déclarés et suivis à six mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 100,
                    'src' => 'Registre AES / SDRH', 'mode' => 'AES clôturés à six mois / AES déclarés × 100'],
            ],
        ],

        ['id' => 19, 'num' => 'ACT-2026-00005', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Réduire la transmission en milieu hospitalier des maladies à prévention vaccinale',
            'zone' => 'TLSM, SE, SF',
            'extr' => [
                ['Plan annuel de prévention des maladies transmissibles', 1, 'plan'],
                ['Support de prévention affiché dans les services', 12, 'support'],
            ],
            'ind' => [
                ['lib' => 'Taux de services dotés du kit de prévention affiché',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Tournées de contrôle PCI / SERCOM', 'mode' => 'services avec kit visible / services visités × 100'],
            ],
        ],

        ['id' => 29, 'num' => 'ACT-2026-00015', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Atteindre la couverture vaccinale du-né à l’HGY',
            'zone' => 'SPN, BACCOU, SCTA',
            'extr' => [['Registre de vaccination du-né tenu à jour', 1, 'registre']],
            'ind' => [
                ['lib' => 'Taux d’enfants de moins d’un an complètement vaccinés (PNE)',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 90,
                    'src' => 'DHIS2 / registre SPN', 'mode' => 'enfants à schéma complet / cohorte de 12-23 mois × 100'],
            ],
        ],

        ['id' => 30, 'num' => 'ACT-2026-00016', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Supprimer la transmission mère-enfant du VIH et de l’hépatite B',
            'zone' => 'BACCOU, SEGY, SCTA, CTA, SPN',
            'extr' => [['Protocole PTME appliqué et tracé', 1, 'protocole']],
            'ind' => [
                ['lib' => 'Taux de femmes enceintes VIH+ mises sous TARV',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 95,
                    'src' => 'Registres CPN / PTME (PNLVLS)', 'mode' => 'femmes sous TARV / femmes dépistées positives × 100', 'roll' => 'IND03'],
                ['lib' => 'Taux d’enfants exposés testés avant l’âge de deux mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Registre SCTA / prophylaxie néonatale', 'mode' => 'enfants testés < 2 mois / enfants exposés × 100'],
            ],
        ],

        ['id' => 31, 'num' => 'ACT-2026-00017', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Rendre l’enceinte hospitalière défavorable aux vecteurs',
            'zone' => 'ENTRE, UJ, CUI, SPN',
            'extr' => [['Calendrier annuel de lutte antivectorielle', 1, 'calendrier']],
            'ind' => [
                ['lib' => 'Taux de points de contrôle sous le seuil d’infestation',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 80,
                    'src' => 'Relevés d’indices / ENTRE', 'mode' => 'points sous seuil / points inspectés × 100'],
            ],
        ],

        ['id' => 20, 'num' => 'ACT-2026-00006', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Ne plus refuser un patient critique faute de plateau technique',
            'zone' => 'SUM, S-ANESTHE-REA, HJ',
            'extr' => [
                ['Dotation des urgences et de la réanimation complétée', 1, 'dotation'],
                ['Tableau d’astreintes spécialisé publié', 12, 'tableau'],
            ],
            'ind' => [
                ['lib' => 'Taux de disponibilité des lits de réanimation',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 85,
                    'src' => 'Registres SUM / réanimation 2026', 'mode' => 'lits libres et fonctionnels / lits installés × 100'],
            ],
        ],

        ['id' => 21, 'num' => 'ACT-2026-00007', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Disposer d’un plan d’urgence hospitalier connu, actualisé et testé',
            'zone' => 'DG, SG, SUM, S-ANESTHE-REA',
            'extr' => [['Plan d’urgence hospitalier actualisé et validé', 1, 'plan']],
            'ind' => [
                ['lib' => 'Plan d’urgence hospitalier actualisé dans l’année',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 100,
                    'src' => 'Secrétariat DG / PV de validation', 'mode' => '1 si le plan a moins de douze mois, sinon 0'],
            ],
        ],

        ['id' => 39, 'num' => 'ACT-2026-00025', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Sauver le maximum de vies lors d’un afflux massif de victimes',
            'zone' => 'SUM, S-ANESTHE-REA, TRAUMATO, SDRH',
            'extr' => [['Session de formation au triage de masse', 4, 'session']],
            'ind' => [
                ['lib' => 'Taux de personnel d’astreinte formé au triage de masse',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 60,
                    'src' => 'Registre de formation SDRH / tableaux d’astreinte', 'mode' => 'agents d’astreinte attestés / agents d’astreinte × 100'],
            ],
        ],

        ['id' => 40, 'num' => 'ACT-2026-00026', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Éprouver le plan grandeur nature avec les services de secours',
            'zone' => 'SUM, USE, SG, CUI, BUA',
            'extr' => [['Exercice de simulation avec les services de secours', 2, 'exercice']],
            'ind' => [
                ['lib' => 'Délai de montée en charge lors d’un exercice plan blanc',
                    'u' => 'minutes', 'sens' => 'baisse', 'per' => 'semestrielle', 'cible' => 30,
                    'src' => 'PV d’exercice / chronométrage CSIS — aucun exercice de référence en 2026, première mesure à créer'],
            ],
        ],

        ['id' => 42, 'num' => 'ACT-2026-00028', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Garantir l’évacuation des personnes non autonomes',
            'zone' => 'USE, DAT, TLSM, BLOP',
            'extr' => [
                ['Certificat de conformité sécurité incendie', 1, 'certificat'],
                ['Exercice d’évacuation', 4, 'exercice'],
            ],
            'ind' => [
                ['lib' => 'Taux de points de non-conformité incendie levés',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 80,
                    'src' => 'Diagnostic incendie DAT / USE', 'mode' => 'points levés / points relevés au diagnostic × 100'],
            ],
        ],

        ['id' => 22, 'num' => 'ACT-2026-00008', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Rendre lisible le risque iatrogène par un système de notification',
            'zone' => 'DEPHARM, TLSM, SUM, CSIS',
            'extr' => [
                ['Comité de pharmacovigilance installé', 1, 'comité'],
                ['Registre de notifications de pharmacovigilance', 1, 'registre'],
            ],
            'ind' => [
                ['lib' => 'Nombre de notifications de pharmacovigilance pour 1000 admissions',
                    'u' => 'pour 1000 admissions', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 5,
                    'src' => 'Registre DEPHARM / admissions DHIS2', 'mode' => 'notifications × 1000 / admissions du trimestre'],
            ],
        ],

        ['id' => 38, 'num' => 'ACT-2026-00024', 'lib' => null, 'sp' => 'SP-410',
            'obj' => 'Savoir déclarer, analyser et corriger les erreurs médicamenteuses',
            'zone' => 'DEPHARM, SDRH, SAM',
            'extr' => [['Session de formation à la notification (prescripteurs, pharmaciens, soignants)', 4, 'session']],
            'ind' => [
                ['lib' => 'Taux de notifications analysées sous trente jours',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 70,
                    'src' => 'Registre de pharmacovigilance DEPHARM', 'mode' => 'notifications analysées ≤ 30 j / notifications reçues × 100'],
            ],
        ],

        /* ───────────────── SP-412 · Renforcement des capacités techniques et infrastructurelles ───── */

        ['id' => 2, 'num' => null, 'lib' => 'Réhabiliter et réaménager', 'sp' => 'SP-412',
            'obj' => 'Disposer des espaces de consultation et d’hospitalisation conformes aux normes de la carte sanitaire',
            'zone' => 'DAT, ENTRE, SCE, HJ',
            'extr' => [['Opération d’aménagement réceptionnée (PV de réception)', 2, 'opération']],
            'ind' => [
                ['lib' => 'Taux d’exécution physique des aménagements',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 80,
                    'src' => 'DAT — journal de chantier au 31/12/2026', 'mode' => 'montants décaissés validés sur site / marché notifié × 100'],
            ],
        ],

        ['id' => 63, 'num' => 'ACT-2026-00049', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Sortir de la gestion au jour le jour des travaux',
            'zone' => 'DAT, DG, CAB-PCA, SBUD',
            'extr' => [
                ['Schéma directeur immobilier validé au Conseil d’administration', 1, 'document'],
                ['Programme triennal de travaux validé', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux de travaux engagés issus du programme triennal',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 60,
                    'src' => 'DAT / SBUD — aucun schéma directeur écrit en 2026', 'mode' => 'opérations du programme lancées / opérations du programme × 100'],
            ],
        ],

        ['id' => 64, 'num' => 'ACT-2026-00050', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Ne plus interrompre un acte de soin faute d’eau ou de courant',
            'zone' => 'DAT, ENTRE, BLOP, SUM, SEHEM, S-ANESTHE-REA, SPN',
            'extr' => [
                ['Adduction ou forage réhabilité', 1, 'équipement'],
                ['Groupe électrogène révisé', 2, 'équipement'],
            ],
            'ind' => [
                ['lib' => 'Taux de jours avec eau et électricité garanties dans les services critiques',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 95,
                    'src' => 'Journal DAT / registres des groupes SUM et BLOP 2026', 'mode' => 'jours sans coupure sur les 2 services vitaux / jours du trimestre × 100'],
            ],
        ],

        ['id' => 65, 'num' => 'ACT-2026-00051', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Ouvrir les espaces cancer et rééducation que l’hôpital ne peut pas assurer aujourd’hui',
            'zone' => 'SEONC, SEPHRE, SREPRO, DAT',
            'extr' => [
                ['Unité d’oncologie de jour aménagée', 1, 'unité'],
                ['Plateau de physiothérapie aménagé', 1, 'plateau'],
            ],
            'ind' => [
                ['lib' => 'Taux de créneaux de physiothérapie ouverts / créneaux planifiés',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 85,
                    'src' => 'SEPHRE — espace inexistant en 2026', 'mode' => 'créneaux tenus / créneaux planifiés × 100'],
            ],
        ],

        ['id' => 66, 'num' => 'ACT-2026-00052', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Conserver le patrimoine bâti entre deux grands travaux',
            'zone' => 'ENTRE, UJ, BUA, HOTEL, CUI',
            'extr' => [
                ['Plan d’entretien annuel du bâti et de la voirie', 1, 'plan'],
                ['Fiche d’intervention close', 12, 'fiche'],
            ],
            'ind' => [
                ['lib' => 'Taux d’interventions préventives réalisées / planifiées',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 75,
                    'src' => 'Registre ENTRE 2026', 'mode' => 'interventions préventives tenues / planifiées × 100'],
            ],
        ],

        ['id' => 3, 'num' => null, 'lib' => 'Acquérir les équipements prioritaires', 'sp' => 'SP-412',
            'obj' => 'Redonner à l’imagerie et à la dialyse leur capacité minimale',
            'zone' => 'SIMR, RAD, SEHEM, SEONC, DEPHARM',
            'extr' => [['Équipement lourd réceptionné (scanner, échographes, générateurs de dialyse, préparateur cytotoxiques)', 4, 'équipement']],
            'ind' => [
                ['lib' => 'Taux de disponibilité fonctionnelle des équipements critiques',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 85,
                    'src' => 'Inventaire DAT + journal des pannes 2026', 'mode' => 'jours de fonctionnement / jours ouvrables × 100', 'roll' => 'IND08'],
            ],
        ],

        ['id' => 67, 'num' => 'ACT-2026-00053', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Bâtir l’investissement sur un inventaire et non sur une demande orale',
            'zone' => 'DAT, SBUD, DAAF, CSIS',
            'extr' => [
                ['Inventaire du parc technique validé', 1, 'document'],
                ['Plan pluriannuel d’équipement', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux d’acquisitions traçant vers le plan pluriannuel d’équipement',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 90,
                    'src' => 'DA / BC de l’exercice 2026', 'mode' => 'montants engagés au plan / montants engagés en équipement × 100'],
            ],
        ],

        ['id' => 68, 'num' => 'ACT-2026-00054', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Rétablir l’offre de radiothérapie et de médecine nucléaire sur place',
            'zone' => 'RATHE, MENU, SEONC, SG',
            'extr' => [
                ['Autorisation d’exploitation des sources radioactives obtenue', 1, 'dossier'],
                ['Équipe minimale formée (radiothérapeutes, physicien, manipulateurs)', 1, 'équipe'],
            ],
            'ind' => [
                ['lib' => 'Nombre de séances de radiothérapie réalisées',
                    'u' => 'séance', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 600,
                    'src' => 'Registre RATHE — activité arrêtée en 2026', 'mode' => 'cumul annuel des séances administrées'],
            ],
        ],

        ['id' => 69, 'num' => 'ACT-2026-00055', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Remettre l’ORL, l’ophtalmologie et l’odontostomatologie au niveau de plateau requis',
            'zone' => 'ORL, SCOPHTA, SODONTO, BLOP',
            'extr' => [['Plateau technique équipé et réceptionné', 3, 'plateau']],
            'ind' => [
                ['lib' => 'Taux d’actes spécialisés ORL, ophtalmo et odontostomato non réorientés vers l’extérieur',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 70,
                    'src' => 'Registres DPM / orientations 2026', 'mode' => 'actes réalisés à l’HGY / demandes d’actes × 100'],
            ],
        ],

        ['id' => 70, 'num' => 'ACT-2026-00056', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Décider en connaissance de cause pour la chirurgie robotique',
            'zone' => 'SCCARD, SC-CARDIO-VAS-THORA, DAT, DAAF, CAB-PCA',
            'extr' => [
                ['Étude de faisabilité technico-financière remise au CA', 1, 'étude'],
                ['Business plan sur cinq ans', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Nombre d’études de faisabilité d’équipement lourd remises au Conseil d’administration',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 1,
                    'src' => 'PV du Conseil d’administration', 'mode' => 'études déposées au CA dans l’année'],
            ],
        ],

        ['id' => 71, 'num' => 'ACT-2026-00057', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Connaître l’état réel du parc à tout moment',
            'zone' => 'DAT, CSIS, SIMR, LABO',
            'extr' => [
                ['Gestion de maintenance assistée par ordinateur paramétrée', 1, 'outil'],
                ['Inventaire exhaustif du parc à jour', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux d’équipements critiques suivis en GMAO',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 90,
                    'src' => 'Inventaire DAT 2026', 'mode' => 'équipements critiques fichés GMAO / équipements critiques × 100'],
            ],
        ],

        ['id' => 72, 'num' => 'ACT-2026-00058', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Passer des contrats de maintenance qui engagent le fournisseur',
            'zone' => 'DAT, DAAF, CFS, AC',
            'extr' => [['Contrat de maintenance renégocié avec engagement de délai signé', 6, 'contrat']],
            'ind' => [
                ['lib' => 'Taux de pannes résolues dans le délai contractuel',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 80,
                    'src' => 'Journal DAT des interventions 2026', 'mode' => 'interventions dans le SLA / interventions déclarées × 100'],
            ],
        ],

        ['id' => 73, 'num' => 'ACT-2026-00059', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Subir moins de pannes que prévu',
            'zone' => 'DAT, BLOP, SIMR, SEHEM, S-ANESTHE-REA',
            'extr' => [
                ['Plan de maintenance préventive', 1, 'plan'],
                ['Relevé mensuel de maintenance', 12, 'mois'],
            ],
            'ind' => [
                ['lib' => 'Taux de maintenances préventives réalisées / planifiées',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 85,
                    'src' => 'Journal DAT 2026', 'mode' => 'visites préventives tenues / planifiées × 100'],
            ],
        ],

        ['id' => 74, 'num' => 'ACT-2026-00060', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Ne plus dépendre du fabricant pour redémarrer un équipement',
            'zone' => 'DAT, SDRH, SIMR, LABO',
            'extr' => [
                ['Technicien biomédical formé', 12, 'agent'],
                ['Attestation de transfert de technologie', 1, 'attestation'],
            ],
            'ind' => [
                ['lib' => 'Taux d’interventions closes sans appel au fabricant',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 60,
                    'src' => 'Journal d’incidents DAT 2026', 'mode' => 'interventions closes en interne / interventions closes × 100'],
            ],
        ],

        ['id' => 41, 'num' => 'ACT-2026-00027', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Tenir l’hôpital ouvert malgré une coupure',
            'zone' => 'DAT, SUM, BLOP, S-ANESTHE-REA, CSIS',
            'extr' => [
                ['Plan de continuité (électricité, eau, oxygène, SI) validé', 1, 'plan'],
                ['Exercice de bascule sur moyens de secours', 1, 'exercice'],
            ],
            'ind' => [
                ['lib' => 'Taux de sites critiques couverts par le plan de continuité',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 100,
                    'src' => 'DAT / CSIS — aucun plan écrit en 2026', 'mode' => 'sites critiques couverts / sites critiques (SUM, BLOP, réa, dialyse, SI) × 100'],
            ],
        ],

        ['id' => 75, 'num' => 'ACT-2026-00061', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Faire de l’HGY un site de formation certifié',
            'zone' => 'TLSM, SG, SDRH, SPN, BACCOU, SUM',
            'extr' => [
                ['Convention d’accueil des apprenants signée', 1, 'convention'],
                ['Planning d’encadrement publié', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux d’exécution du plan d’encadrement des apprenants',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 90,
                    'src' => 'Registres de stage 2026', 'mode' => 'stages encadrés conformément au plan / stages du plan × 100', 'roll' => 'IND11'],
            ],
        ],

        ['id' => 76, 'num' => 'ACT-2026-00062', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Soumettre les protocoles et recherches à un avis éthique',
            'zone' => 'SG, SEONC, SPN, LABO, DG, CAB-PCA',
            'extr' => [
                ['Comité d’éthique institutionnel installé', 1, 'comité'],
                ['Session du comité d’éthique', 4, 'session'],
            ],
            'ind' => [
                ['lib' => 'Taux de projets de recherche autorisés avant démarrage',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 90,
                    'src' => 'Registres recherche / PV du comité 2026', 'mode' => 'projets avec avis préalable / projets conduits × 100'],
            ],
        ],

        ['id' => 77, 'num' => 'ACT-2026-00063', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Financer la recherche-action sur des fonds dédiés',
            'zone' => 'SBUD, DAAF, SG, AC',
            'extr' => [
                ['Ligne budgétaire recherche-action affectée', 1, 'ligne'],
                ['Projet de recherche-action financé', 3, 'projet'],
            ],
            'ind' => [
                ['lib' => 'Taux d’exécution de la ligne budgétaire recherche-action',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 75,
                    'src' => 'Comptabilité auxiliaire (ligne dédiée 2026)', 'mode' => 'montants ordonnancés / crédits ouverts × 100'],
            ],
        ],

        ['id' => 78, 'num' => 'ACT-2026-00064', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Rendre visibles les travaux produits à l’HGY',
            'zone' => 'SG, SDPM, BIBLI, TLSM',
            'extr' => [
                ['Journée scientifique annuelle éditée', 1, 'édition'],
                ['Prime de publication versée', 1, 'dispositif'],
            ],
            'ind' => [
                ['lib' => 'Nombre de publications scientifiques indexées impliquant le personnel de l’HGY',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 8,
                    'src' => 'BIBLI / base des affiliations 2026', 'mode' => 'publications avec rattachement HGY dans une indexation reconnue', 'roll' => 'IND10'],
            ],
        ],

        ['id' => 79, 'num' => 'ACT-2026-00065', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Ancrer des partenariats qui ramènent de la compétence',
            'zone' => 'DG, DPM, SDRH, CAB-PCA',
            'extr' => [
                ['Convention de coopération signée', 4, 'convention'],
                ['Tableau de suivi des conventions', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux de conventions de coopération avec au moins une activité réalisée dans l’année',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 70,
                    'src' => 'Registre des conventions DG 2026', 'mode' => 'conventions actives / conventions en vigueur × 100'],
            ],
        ],

        ['id' => 80, 'num' => 'ACT-2026-00066', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Transférer les gestes de haute technicité, pas seulement des équipements',
            'zone' => 'SCCARD, NEPH-CHIR, RATHE, SCARDIO, SDRH',
            'extr' => [['Stage ou mission d’échange réalisée (chirurgie cardiaque, transplantation, radiothérapie, cardiologie interventionnelle)', 6, 'mission']],
            'ind' => [
                ['lib' => 'Nombre de gestes de haute technicité réalisés en autonomie après mission',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 20,
                    'src' => 'Registres des blocs SCCARD / NEPH-CHIR', 'mode' => 'gestes réalisés sans équipe extérieure après un binôme'],
            ],
        ],

        ['id' => 81, 'num' => 'ACT-2026-00067', 'lib' => null, 'sp' => 'SP-412',
            'obj' => 'Accueillir les équipes de compagnonnage dans un cadre clair',
            'zone' => 'SCCARD, S-ANESTHE-REA, SIMR, HOTEL, DPM',
            'extr' => [
                ['Calendrier d’accueil des équipes étrangères', 1, 'document'],
                ['Procès-verbal de mission par équipe accueillie', 4, 'PV'],
            ],
            'ind' => [
                ['lib' => 'Nombre d’équipes médicales de compagnonnage accueillies',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 4,
                    'src' => 'Registre des missions DG / DPM 2026', 'mode' => 'équipes accueillies avec PV de mission'],
            ],
        ],

        /* ───────────────── SP-413 · Prise en charge des cas spécialisés et hospitaliers ───── */

        ['id' => 43, 'num' => 'ACT-2026-00029', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Supprimer l’attente comme première image de l’hôpital',
            'zone' => 'SCE, SE, SF, ZERFACC',
            'extr' => [
                ['Guichet d’accueil réorganisé', 3, 'guichet'],
                ['Système d’appel des patients installé', 1, 'système'],
            ],
            'ind' => [
                ['lib' => 'Délai moyen d’attente en consultation externe',
                    'u' => 'minutes', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => 60,
                    'src' => 'Chronométrage SE / SCE 2026', 'mode' => 'moyenne (heure de passage − heure d’enregistrement)'],
            ],
        ],

        ['id' => 44, 'num' => 'ACT-2026-00030', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Qu’un patient traverse l’hôpital sans avoir à demander son chemin',
            'zone' => 'SCE, SE, SIMR, LABO, BLOP',
            'extr' => [
                ['Plan de signalétique posé', 1, 'plan'],
                ['Circuit du patient écrit et affiché', 1, 'circuit'],
            ],
            'ind' => [
                ['lib' => 'Taux d’usagers orientés dès le premier passage',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 80,
                    'src' => 'Enquête accueil 2026', 'mode' => 'usagers sans détour / usagers enquêtés × 100'],
            ],
        ],

        ['id' => 45, 'num' => 'ACT-2026-00031', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Uniformiser la posture d’accueil',
            'zone' => 'SCE, SE, SF, SDRH, SERCOM',
            'extr' => [
                ['Session de formation à l’accueil', 4, 'session'],
                ['Agent attesté', 60, 'agent'],
            ],
            'ind' => [
                ['lib' => 'Score de satisfaction de l’accueil',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 75,
                    'src' => 'Enquête de satisfaction (SERCOM / CSIS) 2026', 'mode' => 'satisfaits / usagers enquêtés × 100'],
            ],
        ],

        ['id' => 6, 'num' => null, 'lib' => 'Prendre en charge les cas sociaux', 'sp' => 'SP-413',
            'obj' => 'Ne refuser un soin à personne faute de moyens',
            'zone' => 'ACSO, SF, SAM, DG',
            'extr' => [
                ['Procédure de prise en charge sociale formalisée', 1, 'procédure'],
                ['Registre des cas sociaux', 1, 'registre'],
            ],
            'ind' => [
                ['lib' => 'Taux de demandes d’aide sociale instruites dans le mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'base' => 0, 'cible' => 100,
                    'src' => 'Registre ACSO — aucune procédure écrite en 2026', 'mode' => 'demandes instruites à la fin du mois / demandes reçues × 100'],
            ],
        ],

        ['id' => 46, 'num' => 'ACT-2026-00032', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Traiter une plainte au lieu de la subir',
            'zone' => 'SG, SERCOM, SF, SCE',
            'extr' => [
                ['Dispositif de traitement des plaintes installé (boîte, registre, délai)', 1, 'dispositif'],
                ['Rapport trimestriel des plaintes', 4, 'rapport'],
            ],
            'ind' => [
                ['lib' => 'Taux de plaintes closes dans le délai de trente jours',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 80,
                    'src' => 'Registre des plaintes — dispositif inexistant en 2026', 'mode' => 'plaintes closes ≤ 30 j / plaintes reçues × 100'],
            ],
        ],

        ['id' => 47, 'num' => 'ACT-2026-00033', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Fiabiliser le paiement à l’entrée par la couverture assurance',
            'zone' => 'ZERFACC, SF, RECO, SDPM, DPM',
            'extr' => [
                ['Guichet CSU et assurances ouvert', 1, 'guichet'],
                ['Convention de prise en charge signée', 4, 'convention'],
            ],
            'ind' => [
                ['lib' => 'Taux de patients pris en charge par un tiers payant opérationnel',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => null,
                    'src' => 'RECO / ZERFACC 2026', 'mode' => 'patients couverts / patients facturés × 100 — cible 2027 : +20 % versus 2026'],
            ],
        ],

        ['id' => 48, 'num' => 'ACT-2026-00034', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Mesurer la satisfaction au lieu de la supposer',
            'zone' => 'SCE, SPN, BACCOU, SUM, CSIS',
            'extr' => [['Enquête de satisfaction conduite et publiée', 2, 'enquête']],
            'ind' => [
                ['lib' => 'Taux de satisfaction globale des usagers',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 75,
                    'src' => 'Enquêtes 2026 (CSIS)', 'mode' => 'score global de satisfaction × 100'],
            ],
        ],

        ['id' => 49, 'num' => 'ACT-2026-00035', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Élargir la gamme d’actes réalisés à l’HGY',
            'zone' => 'SEONC, NEPH-CHIR, SCCARD, SEPHRE, MENU',
            'extr' => [['Nouvelle prestation de soin mise en service', 4, 'prestation']],
            'ind' => [
                ['lib' => 'Nombre d’actes spécialisés réalisés par trimestre',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => null,
                    'src' => 'DHIS2 2026', 'mode' => 'cumul des actes des créneaux spécialisés — cible 2027 : +25 % versus 2026'],
            ],
        ],

        ['id' => 4, 'num' => null, 'lib' => 'Améliorer la disponibilité des médicaments', 'sp' => 'SP-413',
            'obj' => 'Rompre le moins possible en pharmacie centrale',
            'zone' => 'DEPHARM, SERVEC, SBUD, TLSM',
            'extr' => [
                ['Plan d’approvisionnement annuel de la pharmacie', 1, 'plan'],
                ['Billet trimestriel de suivi des ruptures', 4, 'trimestre'],
            ],
            'ind' => [
                ['lib' => 'Taux de rupture des médicaments essentiels',
                    'u' => '%', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => 5,
                    'src' => 'Registre de rupture DEPHARM 2026', 'mode' => 'mois de rupture cumulés / (rubriques × mois) × 100'],
            ],
        ],

        ['id' => 5, 'num' => null, 'lib' => 'Appuyer les services en consommables', 'sp' => 'SP-413',
            'obj' => 'Donner aux services les consommables au moment du soin',
            'zone' => 'SERVEC, DEPHARM, BLOP, SUM, SPN',
            'extr' => [['État de besoins des services servi', 4, 'état']],
            'ind' => [
                ['lib' => 'Taux de demandes de consommables servies',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Bons de sortie SERVEC 2026', 'mode' => 'lignes servies / lignes demandées × 100'],
            ],
        ],

        ['id' => 54, 'num' => 'ACT-2026-00040', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Savoir quoi suivre et quoi exiger',
            'zone' => 'DEPHARM, SSTERILI, DAT, SG',
            'extr' => [['Liste arrêtée des médicaments traceurs et des dispositifs médicaux essentiels', 1, 'liste']],
            'ind' => [
                ['lib' => 'Taux de disponibilité des médicaments traceurs',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 90,
                    'src' => 'Inventaire DEPHARM — liste non arrêtée en 2026', 'mode' => 'traceurs en stock / traceurs de la liste × 100'],
            ],
        ],

        ['id' => 55, 'num' => 'ACT-2026-00041', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Ne jamais arrêter une séance de dialyse par manque de consommable',
            'zone' => 'SEHEM, SNEPHRO, DEPHARM, SERVEC',
            'extr' => [
                ['Stock de sécurité de trois mois de consommables de dialyse', 1, 'stock'],
                ['Contrat cadre de fourniture de consommables de dialyse', 1, 'contrat'],
            ],
            'ind' => [
                ['lib' => 'Taux de séances de dialyse réalisées / séances programmées',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 95,
                    'src' => 'Registres SEHEM 2026', 'mode' => 'séances administrées / séances prescrites × 100'],
            ],
        ],

        ['id' => 56, 'num' => 'ACT-2026-00042', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Faire cesser la vente informelle de médicaments dans l’enceinte',
            'zone' => 'USE, DEPHARM, SG, ACSO',
            'extr' => [
                ['Arrêté d’interdiction affiché dans l’enceinte', 1, 'arrêté'],
                ['Contrôle conjoint des ventes informelles', 12, 'contrôle'],
            ],
            'ind' => [
                ['lib' => 'Nombre d’infractions de vente informelle relevées par semestre',
                    'u' => 'nombre', 'sens' => 'baisse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 0,
                    'src' => 'PV de contrôle USE / DEPHARM — aucun relevé en 2026', 'mode' => 'PV d’infraction sur la période ; 100 % des cas transmis au parquet'],
            ],
        ],

        ['id' => 57, 'num' => 'ACT-2026-00043', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Livrer stérile et le prouver',
            'zone' => 'SSTERILI, BLOP, TRAUMATO, SCE',
            'extr' => [
                ['Protocole de stérilisation écrit et appliqué', 1, 'protocole'],
                ['Contrôle biologique mensuel de stérilisation', 12, 'lot'],
            ],
            'ind' => [
                ['lib' => 'Taux de lots conformes aux contrôles de stérilisation',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 98,
                    'src' => 'Registres SSTERILI 2026', 'mode' => 'lots conformes / lots contrôlés × 100'],
            ],
        ],

        ['id' => 58, 'num' => 'ACT-2026-00044', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Apprendre des événements indésirables plutôt que les cacher',
            'zone' => 'SG, TLSM, BLOP, SUM, DEPHARM',
            'extr' => [
                ['Formulaire de déclaration d’événement indésirable', 1, 'formulaire'],
                ['Analyse trimestrielle des événements indésirables', 4, 'analyse'],
            ],
            'ind' => [
                ['lib' => 'Taux d’événements indésirables déclarés et analysés',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'base' => 0, 'cible' => 70,
                    'src' => 'Registre EIG / SG — aucun registre en 2026', 'mode' => 'EIG analysés / EIG survenus (estimation d’audit) × 100', 'roll' => 'IND04'],
            ],
        ],

        ['id' => 59, 'num' => 'ACT-2026-00045', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Assurer un plateau opératoire et une réanimation la nuit et le week-end',
            'zone' => 'SUM, S-ANESTHE-REA, BLOP, SIMR, LABO, SDRH',
            'extr' => [
                ['Tableau d’astreintes publié', 12, 'mois'],
                ['Registre de garde tenu', 12, 'mois'],
            ],
            'ind' => [
                ['lib' => 'Taux de couvertures de garde satisfaites',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 90,
                    'src' => 'Registre de garde SDRH 2026', 'mode' => 'postes de garde pourvus / postes planifiés × 100', 'roll' => 'IND04'],
            ],
        ],

        ['id' => 60, 'num' => 'ACT-2026-00046', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Occuper les lits sans allonger le séjour',
            'zone' => 'TLSM, SAM, SG, HS, HJ',
            'extr' => [['Tableau de bord hebdomadaire d’occupation des lits', 52, 'semaine']],
            'ind' => [
                ['lib' => 'Durée moyenne de séjour',
                    'u' => 'jours', 'sens' => 'baisse', 'per' => 'mensuelle', 'cible' => 7,
                    'src' => 'SAM / DHIS2 2026', 'mode' => 'journées d’hospitalisation / sorties × 100'],
                ['lib' => 'Taux d’occupation des lits',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'hebdomadaire', 'cible' => 80,
                    'src' => 'Statistiques SAM', 'mode' => 'lits occupés / lits installés × 100'],
            ],
        ],

        ['id' => 61, 'num' => 'ACT-2026-00047', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Supprimer l’erreur d’identité avant l’acte',
            'zone' => 'BLOP, SUM, S-ANESTHE-REA, SPN, SEGY, TLSM',
            'extr' => [
                ['Dotation de bracelets et procédure d’identitovigilance posée', 1, 'dispositif'],
                ['Audit d’identitovigilance', 4, 'audit'],
            ],
            'ind' => [
                ['lib' => 'Taux de patients identifiés avant un acte invasif',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 95,
                    'src' => 'Grilles d’audit PCI 2026', 'mode' => 'actes avec bracelet contrôlé / actes invasifs audités × 100', 'roll' => 'IND04'],
            ],
        ],

        ['id' => 62, 'num' => 'ACT-2026-00048', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Rendre la propreté des salles de soin contrôlable',
            'zone' => 'BUA, TLSM, SG, SSTERILI, BACCOU',
            'extr' => [
                ['Référentiel de propreté diffusé', 1, 'référentiel'],
                ['Grille d’inspection mensuelle', 12, 'mois'],
            ],
            'ind' => [
                ['lib' => 'Score de propreté des services de soins',
                    'u' => 'score /100', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 80,
                    'src' => 'Inspections SG / grilles 2026', 'mode' => 'points obtenus / points contrôlés × 100'],
            ],
        ],

        ['id' => 50, 'num' => 'ACT-2026-00036', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Uniformiser la pratique sur des protocoles vivants',
            'zone' => 'DPM, SDPM, TLSM, SG',
            'extr' => [['Protocole de soins par spécialité validé et diffusé', 12, 'protocole']],
            'ind' => [
                ['lib' => 'Taux de spécialités dotées d’un protocole de moins de deux ans',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 90,
                    'src' => 'DPM / bibliothèque de protocoles 2026', 'mode' => 'spécialités à protocole à jour / spécialités × 100'],
            ],
        ],

        ['id' => 51, 'num' => 'ACT-2026-00037', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Fixer à l’HGY les actes aujourd’hui évacués',
            'zone' => 'SCCARD, SC-CARDIO-VAS-THORA, NEPH-CHIR, SEONC, SODONTO',
            'extr' => [['Pôle d’excellence doté d’un projet d’activité et d’une équipe', 4, 'pôle']],
            'ind' => [
                ['lib' => 'Nombre d’actes de pôle réalisés sur place par semestre',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => null,
                    'src' => 'Registres SCCARD / NEPH-CHIR 2026', 'mode' => 'cumul des actes des quatre pôles — cible 2027 : +30 % versus 2026'],
            ],
        ],

        ['id' => 52, 'num' => 'ACT-2026-00038', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Comprendre chaque décès maternel et néonatal',
            'zone' => 'BACCOU, GEOB, SEGY, SPN, SG, SUM',
            'extr' => [
                ['Revue de morbidité-mortalité tenue', 4, 'revue'],
                ['Registre des décès analysés', 1, 'registre'],
            ],
            'ind' => [
                ['lib' => 'Taux de décès maternels et néonatals revus sous trente jours',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 100,
                    'src' => 'Registre des décès BACCOU / SPN 2026', 'mode' => 'décès revus ≤ 30 j / décès × 100', 'roll' => 'IND05 et IND06'],
            ],
        ],

        ['id' => 53, 'num' => 'ACT-2026-00039', 'lib' => null, 'sp' => 'SP-413',
            'obj' => 'Décider à partir d’un examen rendu à temps',
            'zone' => 'LABO, SELABA, SIMR, RAD, SAP, SANATO',
            'extr' => [
                ['Engagement de délai par type d’examen', 1, 'référentiel'],
                ['Suivi mensuel des délais de rendu', 12, 'mois'],
            ],
            'ind' => [
                ['lib' => 'Taux de résultats rendus dans le délai engagé (biologie 48 h, imagerie 72 h)',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 80,
                    'src' => 'Horodatage LABO / SIMR 2026', 'mode' => 'résultats dans le délai / examens réalisés × 100'],
            ],
        ],

        ['id' => 1, 'num' => null, 'lib' => 'Améliorer la prise en charge des maladies', 'sp' => 'SP-413',
            'obj' => 'Stabiliser et suivre au long cours les patients chroniques',
            'zone' => 'SCTA, CTA, SCARDIO, SENDROCRINO, SNEPHRO, SPN',
            'extr' => [['File active de suivi constituée par pathologie', 1, 'file']],
            'ind' => [
                ['lib' => 'Taux de suppression de la charge virale des PVVIH suivies à l’HGY',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 95,
                    'src' => 'Registres CTA / PNLVLS 2026', 'mode' => 'charges virales indétectables / patientes sous TARV × 100 — ⚠ IND07 est en sens « baisse » au sous-programme', 'roll' => 'IND07'],
                ['lib' => 'Taux de patients hypertendus ou diabétiques contrôlés à douze mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 60,
                    'src' => 'Carnets SCARDIO / SENDROCRINO', 'mode' => 'patients à objectifs tensionnels et glycémiques / cohorte × 100'],
            ],
        ],

        /* ───────────────── SP-414 · Gouvernance hospitalière et pilotage stratégique ───── */

        ['id' => 82, 'num' => 'ACT-2026-00068', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Disposer avant chaque instance d’une photo unique et datée de l’exécution du plan',
            'zone' => 'DG, CSIS, SBUD, DAAF, DPM, DAT',
            'extr' => [['Tableau de bord trimestriel de pilotage diffusé', 4, 'trimestre']],
            'ind' => [
                ['lib' => 'Taux de données consolidées disponibles à quinze jours de la fin du trimestre',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 100,
                    'src' => 'CSIS / SBUD — quatre trimestres 2026', 'mode' => 'rubriques renseignées à J+15 / rubriques attendues × 100', 'roll' => 'IND12'],
            ],
        ],

        ['id' => 83, 'num' => 'ACT-2026-00069', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Faire du Conseil d’administration un organe qui tranche, dont les décisions sont soldées',
            'zone' => 'DG, CAB-PCA, SECO, DAAF, SERCOM',
            'extr' => [
                ['Session du Conseil d’administration tenue', 4, 'session'],
                ['Registre de suivi des résolutions du CA', 1, 'registre'],
            ],
            'ind' => [
                ['lib' => 'Taux de résolutions du Conseil d’administration soldées dans le délai assigné',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 80,
                    'src' => 'PV du CA — aucun registre de suivi en 2026', 'mode' => 'résolutions soldées dans le délai / résolutions × 100', 'roll' => 'IND12'],
            ],
        ],

        ['id' => 87, 'num' => 'ACT-2026-00073', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Sortir du budget de reconduction pour un budget adossé au PSP',
            'zone' => 'SBUD, DAAF, DG, CSIS',
            'extr' => [
                ['Programme sous-tendant le budget (PSP) déposé dans les délais', 1, 'document'],
                ['Budget programme déposé dans les délais', 1, 'document'],
                ['Rapport d’exécution (RAP) déposé dans les délais', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux de documents de programmation déposés dans les délais réglementaires',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 100,
                    'src' => 'CBMT / MINFI — accusés de dépôt 2024 à 2026', 'mode' => 'documents déposés dans le délai (PSP 30/09, budget 31/12, RAP 31/03) / 3 × 100', 'roll' => 'IND12'],
            ],
        ],

        ['id' => 88, 'num' => 'ACT-2026-00074', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'N’engager aucun marché hors plan et hors crédit ouvert',
            'zone' => 'DAAF, SBUD, CFS, DAT, DEPHARM',
            'extr' => [
                ['Plan de passation des marchés publié', 1, 'document'],
                ['Tableau d’avancement du plan de passation', 12, 'mois'],
            ],
            'ind' => [
                ['lib' => 'Taux de marchés engagés figurant au plan de passation',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Registre des marchés 2026 (DA / BC)', 'mode' => 'marchés au plan / marchés engagés × 100', 'roll' => 'IND13'],
            ],
        ],

        ['id' => 89, 'num' => 'ACT-2026-00075', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Produire des comptes réguliers, rapprochés et apurés',
            'zone' => 'AC, DAAF, SCM, SF, CFS',
            'extr' => [
                ['État de rapprochement bancaire', 12, 'mois'],
                ['Compte financier annuel produit', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux de rapprochements bancaires arrêtés à dix jours',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 100,
                    'src' => 'Agence Comptable — balance au 31/12/2026', 'mode' => 'rapprochements faits ≤ J+10 / comptes bancaires × 100', 'roll' => 'IND13'],
                ['lib' => 'Nombre d’écarts de comptabilité non apurés depuis plus de quatre-vingt-dix jours',
                    'u' => 'nombre', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => 5,
                    'src' => 'Balance auxiliaire AC 2026', 'mode' => 'écarts anciens ouverts en fin de trimestre'],
            ],
        ],

        ['id' => 90, 'num' => 'ACT-2026-00076', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Ne plus payer de pénalité fiscale ni sociale',
            'zone' => 'AC, DAAF, SDRH, CFS',
            'extr' => [
                ['Déclaration et attestation CNPS ou fiscales déposées', 12, 'attestation'],
                ['Tableau de suivi des échéances fiscales et sociales', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Nombre de redressements ou pénalités notifiés à l’HGY',
                    'u' => 'nombre', 'sens' => 'baisse', 'per' => 'annuelle', 'cible' => 0,
                    'src' => 'Courriers notifiés AC / CNPS / DGI 2026', 'mode' => 'notifications de pénalité reçues dans l’année', 'roll' => 'IND13'],
            ],
        ],

        ['id' => 91, 'num' => 'ACT-2026-00077', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Facturer tout service rendu et encaisser ce qui est facturé',
            'zone' => 'RECO, ZERFACC, SF, AC, SE, CSIS',
            'extr' => [
                ['Convention de reversement signée avec un tiers payant', 1, 'convention'],
                ['Tableau de bord des créances sur tiers payants', 4, 'trimestre'],
            ],
            'ind' => [
                ['lib' => 'Taux de recouvrement des recettes propres',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 85,
                    'src' => 'RECO / ZERFACC — exécution 2026', 'mode' => 'recettes encaissées / recettes attendues × 100', 'roll' => 'IND14'],
                ['lib' => 'Délai moyen de paiement des tiers payants',
                    'u' => 'jours', 'sens' => 'baisse', 'per' => 'trimestrielle', 'cible' => 90,
                    'src' => 'Livre des recettes / états CNPS et assurances 2026', 'mode' => 'moyenne (date d’encaissement − date de facturation)'],
            ],
        ],

        ['id' => 97, 'num' => 'ACT-2026-00083', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Couvrir toute la chaîne de soin par le système d’information, de l’accueil à la facturation',
            'zone' => 'CSIS, SCE, SE, SF, ZERFACC, LABO, DEPHARM, TLSM',
            'extr' => [['Module du système d’information en production dans les services concernés', 3, 'module']],
            'ind' => [
                ['lib' => 'Taux de disponibilité du Système d’Information Hospitalier (SIH)',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 95,
                    'src' => 'Journal d’exploitation CSIS — année de référence 2026', 'mode' => 'heures de service disponibles / heures ouvrées × 100', 'roll' => 'IND16'],
                ['lib' => 'Taux de services médicaux équipés en module patient',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 70,
                    'src' => 'Inventaire CSIS 2026', 'mode' => 'services en saisie SIH / services médicaux × 100'],
            ],
        ],

        ['id' => 98, 'num' => 'ACT-2026-00084', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Garantir le réseau et connaître le parc informatique',
            'zone' => 'CSIS, DAT, DG, USE',
            'extr' => [
                ['Schéma directeur du réseau', 1, 'document'],
                ['Inventaire du parc informatique', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Taux de disponibilité du réseau dans les services critiques',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 95,
                    'src' => 'Journal de incidents CSIS 2026', 'mode' => 'heures de service réseau / heures ouvrées × 100', 'roll' => 'IND16'],
                ['lib' => 'Taux de postes informatiques conformes à l’inventaire',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'base' => 0, 'cible' => 85,
                    'src' => 'Aucun inventaire exhaustif en 2026', 'mode' => 'matériels rapprochés / matériels déclarés × 100'],
            ],
        ],

        ['id' => 99, 'num' => 'ACT-2026-00085', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Supprimer le double classement papier de la gestion du personnel et de la paie',
            'zone' => 'SDRH, RH, CSIS, AC, DAAF',
            'extr' => [
                ['Module de gestion du personnel et de paie paramétré', 1, 'outil'],
                ['Base personnel apurée', 1, 'document'],
            ],
            'ind' => [
                ['lib' => 'Nombre d’erreurs de paie corrigées après virement',
                    'u' => 'nombre', 'sens' => 'baisse', 'per' => 'mensuelle', 'cible' => 1,
                    'src' => 'États de paie et régularisations AC 2026', 'mode' => 'titres de régularisation émis après virement du salaire'],
                ['lib' => 'Taux d’agents dotés d’un dossier administratif complet',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 98,
                    'src' => 'Fichier SDRH 2026', 'mode' => 'dossiers avec les pièces obligatoires / effectif × 100'],
            ],
        ],

        ['id' => 100, 'num' => 'ACT-2026-00086', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Que les chiffres de l’hôpital et ceux remontés au MINSANTE concordent',
            'zone' => 'CSIS, SAM, SDPM, TLSM',
            'extr' => [
                ['Import DHIS2 validé', 12, 'mois'],
                ['Procédure supprimant la double saisie', 1, 'procédure'],
            ],
            'ind' => [
                ['lib' => 'Taux de soumissions DHIS2 validées avant le dix du mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 95,
                    'src' => 'Journal DHIS2 CSIS 2026', 'mode' => 'soumissions validées ≤ J+10 / soumissions attendues × 100'],
            ],
        ],

        ['id' => 101, 'num' => 'ACT-2026-00087', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Auditer sur risque cartographié et solder les recommandations',
            'zone' => 'DG, CFS, DAAF, AC, SBUD',
            'extr' => [
                ['Cartographie des risques', 1, 'document'],
                ['Plan annuel d’audit validé au Conseil d’administration', 1, 'plan'],
                ['Mission d’audit réalisée', 4, 'mission'],
            ],
            'ind' => [
                ['lib' => 'Taux de mise en œuvre des recommandations d’audit',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 80,
                    'src' => 'Rapports d’audit et de la CAC 2025 — aucune baseline saisie', 'mode' => 'recommandations soldées / recommandations émises × 100', 'roll' => 'IND15'],
            ],
        ],

        ['id' => 102, 'num' => 'ACT-2026-00088', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Réinstaller le dispositif de lutte contre la corruption avec des cas traités',
            'zone' => 'DG, CFS, SG, USE, SERCOM',
            'extr' => [
                ['Arrêté de reconstitution du comité signé', 1, 'arrêté'],
                ['Session du comité de lutte contre la corruption', 4, 'session'],
                ['Canal de signalement ouvert', 1, 'dispositif'],
            ],
            'ind' => [
                ['lib' => 'Nombre de sessions du comité de lutte contre la corruption tenues',
                    'u' => 'nombre', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 4,
                    'src' => 'PV du comité — comité inactif en 2026', 'mode' => 'sessions tenues avec quorum'],
                ['lib' => 'Taux de signalements traités dans le mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'base' => 0, 'cible' => 60,
                    'src' => 'Registre de signalement — canal inexistant en 2026', 'mode' => 'signalements clôturés ≤ 30 j / signalements reçus × 100'],
            ],
        ],

        ['id' => 103, 'num' => 'ACT-2026-00089', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Faire remonter l’activité et les délais, pas seulement les dépenses',
            'zone' => 'CSIS, SBUD, DAAF, DG',
            'extr' => [['Rapport mensuel de performance diffusé', 12, 'mois']],
            'ind' => [
                ['lib' => 'Taux de rapports mensuels de performance diffusés à dix jours',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 100,
                    'src' => 'Diffusions CSIS 2026', 'mode' => 'rapports diffusés ≤ J+10 / mois × 100', 'roll' => 'IND12'],
            ],
        ],

        ['id' => 84, 'num' => 'ACT-2026-00070', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Recruter sur besoin exprimé par service, non sur demande individuelle',
            'zone' => 'SDRH, DAAF, DG, TLSM',
            'extr' => [
                ['Carte des besoins en personnel validée', 1, 'document'],
                ['Plan de recrutement exécuté', 1, 'plan'],
            ],
            'ind' => [
                ['lib' => 'Taux de réalisation du plan de recrutement',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 80,
                    'src' => 'SDRH — mouvements 2026', 'mode' => 'postes pourvus / postes du plan × 100', 'roll' => 'IND12'],
                ['lib' => 'Taux de postes critiques pourvus',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 90,
                    'src' => 'Carte des besoins (spécialités en tension)', 'mode' => 'postes critiques pourvus / postes critiques vacants × 100'],
            ],
        ],

        ['id' => 85, 'num' => 'ACT-2026-00071', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Rendre la carrière de chaque agent lisible et notée',
            'zone' => 'SDRH, RH, SAM, CSIS',
            'extr' => [
                ['Fichier unique du personnel', 1, 'document'],
                ['Campagne d’avancement traitée', 1, 'campagne'],
            ],
            'ind' => [
                ['lib' => 'Taux d’agents ayant un dossier de carrière complet',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'semestrielle', 'cible' => 95,
                    'src' => 'Fichier SDRH 2026', 'mode' => 'dossiers complets / effectif × 100'],
                ['lib' => 'Délai moyen de régularisation d’un avancement',
                    'u' => 'mois', 'sens' => 'baisse', 'per' => 'semestrielle', 'cible' => 6,
                    'src' => 'Registre des avancements SDRH 2026', 'mode' => 'moyenne (date de régularisation − date d’éligibilité)'],
            ],
        ],

        ['id' => 86, 'num' => 'ACT-2026-00072', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Rétablir le dialogue institutionnel et reconnaître le mérite',
            'zone' => 'DG, CAB-PCA, SERCOM, ACSO, SDRH, TLSM',
            'extr' => [
                ['Assemblée générale du personnel tenue', 1, 'édition'],
                ['Journée de l’excellence organisée', 1, 'édition'],
            ],
            'ind' => [
                ['lib' => 'Taux de participation du personnel aux instances',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 70,
                    'src' => 'Feuilles de présence AG / journée de l’excellence', 'mode' => 'présents / effectif × 100'],
            ],
        ],

        ['id' => 92, 'num' => 'ACT-2026-00078', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Donner à l’HGY un discours unique et un calendrier',
            'zone' => 'SERCOM, DG, CAB-PCA, DAAF',
            'extr' => [
                ['Plan annuel de communication', 1, 'plan'],
                ['Revue d’exécution du plan de communication', 4, 'revue'],
            ],
            'ind' => [
                ['lib' => 'Taux d’exécution du plan de communication',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'trimestrielle', 'cible' => 85,
                    'src' => 'SERCOM — année de référence 2026', 'mode' => 'actions réalisées / actions du plan × 100', 'roll' => 'IND17'],
            ],
        ],

        ['id' => 93, 'num' => 'ACT-2026-00079', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Occuper les canaux que les usagers consultent vraiment',
            'zone' => 'SERCOM, CSIS, BIBLI, SECO',
            'extr' => [
                ['Publication sur site web et réseaux sociaux', 12, 'mois'],
                ['Numéro du magazine institutionnel', 4, 'numéro'],
            ],
            'ind' => [
                ['lib' => 'Taux de canaux de communication mis à jour dans le mois',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'mensuelle', 'cible' => 100,
                    'src' => 'Statistiques SERCOM 2026', 'mode' => 'canaux mis à jour / canaux ouverts × 100', 'roll' => 'IND17'],
                ['lib' => 'Délai moyen de réponse à un message reçu',
                    'u' => 'jours', 'sens' => 'baisse', 'per' => 'mensuelle', 'cible' => 7,
                    'src' => 'Journal des messages SERCOM / standard 2026', 'mode' => 'moyenne (date de réponse − date de réception)'],
            ],
        ],

        ['id' => 94, 'num' => 'ACT-2026-00080', 'lib' => null, 'sp' => 'SP-414',
            'obj' => 'Que le bilinguisme soit une capacité de guichet, pas une intention',
            'zone' => 'SDRH, SERCOM, SCE, SE, ACC, TLSM',
            'extr' => [
                ['Session de formation linguistique', 2, 'session'],
                ['Agent attesté dans la seconde langue', 60, 'agent'],
            ],
            'ind' => [
                ['lib' => 'Taux d’agents des points d’accueil attestés dans les deux langues',
                    'u' => '%', 'sens' => 'hausse', 'per' => 'annuelle', 'cible' => 60,
                    'src' => 'Registre de formation SDRH 2026', 'mode' => 'agents attestés / agents en accueil × 100', 'roll' => 'IND17'],
            ],
        ],

    ];
}

<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use App\Models\LignePrevisionRecette;
use App\Models\NomenclatureBudgetaire;
use App\Models\PrevisionRecette;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Remplace les trois années closes que le classeur « Budget Programme 2025-2027 HGY.xlsx » a vécues :
 * 2023, 2024 et 2025, côté dépenses ET côté recettes. C'est #99 étape 3b-2 — sans elle, l'état de
 * collectif laisse les colonnes « Prévisions 2023/2024/2025 » et « Réalisations » vides, et sa note
 * l'imprime elle-même (« aucun exercice … »).
 *
 * Cinq règles commandent l'écriture :
 *   1. LE CLASSEUR PARLE, LA BASE TAIT. Une case vide n'est pas un zéro : la ligne n'est écrite que
 *      si le document la chiffre. Les rares zéros du document sont eux des arbitrages — portés et
 *      nommés. Une réalisation sans prévision (mesuré : 601501 en 2023, 244396 en 2024) passe avec
 *      0 F de dotation et tombe dans la liste des anomalies imprimées.
 *   2. LA RÉALISATION EST ÉCRITE DANS `realisation`, JAMAIS DANS UN AGRÉGAT. C'est l'objet des
 *      migrations 2026_12_03_000001 et 2026_12_03_000002 : `lignes_budgetaires.paye` et
 *      `lignes_previsions_recettes.montant_recouvre` sont recalculés par des observateurs à chaque
 *      écriture d'exécution — une valeur historique écrite là serait remise à 0 à la première
 *      sauvegarde. `realisation`, elle, ne recopie rien et n'entre dans aucun calcul.
 *   3. LA Nomenclature EST RECONSTITUÉE, JAMAIS INVENTÉE. Une imputation de 2023/2024/2025 est
 *      reconnue à son CODE dans la nomenclature de 2026 (seule complète en base) et clonée dans
 *      l'année avec ses parents ; ce qui existe déjà dans l'année est gardé tel quel. Aucun code
 *      nouveau n'est créé : une imputation du document absente de 2026 est nommée et non écrite.
 *   4. RIEN N'EST ACTIVÉ. Les classeurs posés sont « adoptés » non actifs. Le seul geste sur une ligne
 *      existante est le RECLASSEMENT d'un classeur vide dont le propre code nomme une autre année que
 *      l'exercice où il est rangé (mesuré sur kit_budget : BUD-2023 rangé en 2025, BUD-2025 rangé en
 *      2024, tous deux à zéro ligne) : il rejoint l'année que son code réclame, ses lignes ne bougent pas.
 *      Un classeur portant la moindre ligne — corbeille comprise — n'est pas déplacé.
 *   5. UNE ANNÉE SANS RECETTES EST DITE. Le document ne chiffre les recettes qu'à partir de 2024 (sa
 *      fenêtre n'est que de deux années closes) : 2023 reçoit ses dépenses seules.
 *   6. TOUT EST VÉRIFIÉ AVANT D'ÉCRIRE. `code` est UNIQUE sur `budgets` comme sur `previsions_recettes`
 *      (index non partiel : une ligne à la corbeille occupe le code). Un classeur du document en corbeille,
 *      un classeur rempli rangé à la mauvaise année, une année qui porte deux classeurs ou un classeur non
 *      modifiable sont donc des obstacles à lever AVANT la passe, pas des erreurs SQL en cours d'écriture :
 *      le préalable les liste toutes et n'écrit rien. Sur kit_budget, BUD-2023 (n°3) et BUD-2025 (n°2) sont
 *      à la corbeille — le refus nomme la commande `corbeille:restaurer` qui les fait revenir.
 *      La non-modifiability n'écarte que les classeurs d'autrui : `PrevisionRecette::estModifiable()` est
 *      faux dès que l'exercice est clôturé, donc la relance se refuserait elle-même. Un classeur qui porte
 *      la griffe de ce seed dans `observations` est le sien : ses chiffres sont ceux du document, la
 *      seconde passe les compte sans les réécrire.
 *
 * Le total 2025 tombe à 13 813 352 346 F de crédits contre 13 788 352 246 F de recettes : l'écart de
 * 25 000 100 F est celui du document, il est imprimé et non corrigé — rééquilibrer est une saisie.
 *
 * L'arbitrage du 2026-12-03 sur 231301 est appliqué dans la constante : le document code DEUX lignes
 * 231301 (l135 « salles mortuaires », l136 « Réfection du bâtiment VVIP » — le libellé de 231304).
 * Les montants sont sommés et portés sous 231304.
 *
 * Deux colonnes sont DES PRÉREQUIS, pas du confort : sans elles la passe meurt en SQLSTATE 42703. Le
 * contrôle ci-dessous les nomme — `php artisan migrate` passe donc AVANT ce seed.
 *
 * Lancement (production) :
 *   php artisan migrate --force
 *   php artisan corbeille:etat                                 # BUD-2023 / BUD-2025 y sont sur kit_budget
 *   php artisan corbeille:restaurer budgets --id=2 --id=3 --appliquer
 *   DB_DATABASE=kit_budget php artisan db:seed --class=ExercicesClosClasseurSeeder
 *   php artisan view:clear
 */
class ExercicesClosClasseurSeeder extends Seeder
{
    /** La griffe laissée dans `observations` : ce classeur est l'ouvrage de ce seed, pas d'un agent. */
    private const MARQUE = 'ExercicesClosClasseurSeeder';

    /** Les années closes portées par le document, traitées dans cet ordre. */
    public array $annees = [2023, 2024, 2025];

    /** Année dont la nomenclature sert de référence : la seule complète en base. */
    public int $anneeReference = 2026;

    /**
     * Feuilles DÉPENSES du classeur, colonnes C à H : [prev2023, real2023, prev2024, real2024,
     * prev2025, real2025] en francs CFA ; `null` = case vide du document.
     *
     * Clé = CODE d'imputation, pas l'identifiant de nomenclature : les identifiants diffèrent d'un
     * parc à l'autre, seul le code suit la ligne d'une année à l'autre. Les colonnes J et K (2026,
     * 2027) sont absentes par construction : 2026 vit dans la base, 2027 dans
     * `Previsions2027ClasseurSeeder`.
     */
    private const DEPENSES = [
        '171400' => [null, null, null, null, null, null],  // Dettes bancaire
        '211100' => [5000000, null, 5000000, null, 5000000, null],  // Immatriculation du domaine foncier HGY
        '211102' => [5000000, 4825625, 10000000, null, 10000000, null],  // Etudes des projets de marchés et maturation
        '211103' => [15000000, 4889250, 15000000, null, 35000000, 34976025],  // Maitrise d'œuvres
        '211106' => [5000000, null, 5000000, 4994786, 13000000, null],  // Inventaire général de base
        '231300' => [null, null, null, null, 535000000, 532021950],  // Construction d'un bâtiment (R+2 avec sous-sol et maitrise
        '231302' => [null, null, null, null, 200000000, 199863000],  // Peinture sur les bâtiments de l'HGY
        '231303' => [5000000, null, null, null, null, null],  // Mise à niveau des tableaux électriques
        '231304' => [351535500, null, null, null, 350000000, 349105625],  // Réfection du bâtiment VVIP / VIP (2 lignes du classeur fus
        '241210' => [null, null, null, null, 40000000, null],  // Réfection des résidences et des bureaux de l'HGY
        '241211' => [null, null, null, null, 75000000, 74996325],  // Réamenagement et rénovation des urgences
        '241213' => [null, null, null, null, 60000000, null],  // Réamenagement et rénovation de la pédiatrie
        '241214' => [null, null, null, null, 60000000, null],  // Rénovation du haut standing
        '241215' => [null, null, null, null, null, null],  // Réamenagement d'un entrepôt et amenagement de la laverie
        '241216' => [null, null, null, null, 50000000, 44981356],  // Acquisition des équipements d'ORL
        '241217' => [null, null, null, null, 40000000, null],  // Acquisition des équipements d'ophtalmologie
        '241218' => [null, null, null, null, 50000000, 31710460],  // Réamenagement Centrale d'oxygène
        '241219' => [null, null, null, null, 30000000, null],  // Réamenagement parking exterieur
        '241220' => [null, null, null, null, 25000000, null],  // Réamenagement et acquisition d'autres équipements
        '241221' => [null, null, null, null, 100000000, 99991125],  // Climatisation des salles de soins et des services
        '241222' => [5000000, null, 5000000, null, 5000000, null],  // Mises à niveau de l'éclairage à l'HGY
        '241223' => [10000000, null, 10000000, null, 40000000, null],  // Réhabilitation de la buanderie (équipements dédiés à la co
        '241224' => [25000000, 14648470, null, null, 25000000, null],  // Réfection de la salle de conférences et salle des réunions
        '241225' => [null, null, null, null, 60000000, null],  // Réfection chambres mortuaires (ancienne morgue)
        '241226' => [null, null, null, null, 60000000, null],  // Réhabilitation du service des consultation externe
        '241227' => [10000000, null, 10000000, null, null, null],  // Extension de la vidéo surveillance
        '241228' => [null, null, null, null, null, null],  // Rénovation des éléments de sécurité incendie (extincteurs)
        '241229' => [null, null, 30000000, 9560273, 25000000, null],  // Extension, délocalisation et équipements de Physiothérapie
        '241230' => [null, null, null, null, null, null],  // Réamenagement de la Réanimation
        '241231' => [null, null, null, null, null, null],  // Aménagement et équipement d'un gymnase
        '241232' => [null, null, null, null, null, null],  // Aménagement entrée principale HGY
        '241233' => [5000000, null, null, null, null, null],  // Réhabilitation des voies et réseaux interne (plomberie et
        '243100' => [null, null, null, null, 20000000, null],  // Acquisition du matériel roulant
        '244390' => [5000000, null, null, null, 15000000, 14821134],  // Acquisition des talkie walkie
        '244391' => [null, null, null, null, 5000000, 4125000],  // Acquisition Scooter et tricycles
        '244392' => [5000000, null, 5000000, null, 5000000, null],  // Acquisition du matériel et produits d'entretien
        '244393' => [35000000, 7208663, 5000000, null, 40000000, 32315215],  // Acquisition équipements et matériels informatiques
        '244394' => [null, null, 20000000, 42075434, null, null],  // Acquisition d'un logiciel informatique
        '244395' => [15000000, 3378293, 140228766, 154626680, 175000000, 154626660],  // Matériel et mobilier de bureau
        '244396' => [700000000, null, null, 119368063, 812000000, 812000000],  // Acquisition de générateurs de dialyse et salles d'eau
        '244397' => [null, null, 382052613, 404259809, null, null],  // Acquisition d'un incinérateur
        '244398' => [120000000, null, 119368063, null, 97000000, 97000000],  // Matériel du Bloc Opératoire (microscope opératoire, tables
        '244399' => [5000000, 3990500, null, null, 15000000, 13236750],  // Matériel des Soins Intensifs
        '244400' => [null, null, 5000000, null, 548696325, 356319000],  // Acquisition appareil de levage (ascensseurs)
        '244401' => [10000000, null, null, null, 50000000, null],  // Equipements de Buanderie et acquisition du matériel de cou
        '244402' => [null, null, 25000000, null, null, null],  // Equipement de stérilisation
        '244403' => [95000000, null, null, null, 245000000, 244635100],  // Matériel d'Hospitalisation et des soins
        '244404' => [125000000, null, 140000000, 53183409, 515000000, 472185081],  // Autres acquisitions d'équipements médicaux (équipements St
        '244405' => [20000000, 11205487, 140000000, 53183409, 160968803, 99853988],  // Réhabilitation et installation des équipements de la cuisi
        '244406' => [null, null, 30000000, 9560273, 25000000, null],  // Extension, délocalisation et équipements de Physiothérapie
        '244407' => [null, null, 20000000, null, 260000000, 260000000],  // Acquisition d'un scanner
        '244408' => [null, null, null, null, 400000000, 400000000],  // Acquisition d'un nouveau scanner
        '244409' => [110000000, null, 107987510, null, 14250832, 14250731],  // Immobilisations corporelles et autres aménagements (équipe
        '244410' => [null, null, null, null, null, null],  // Acquisition des équipements médicaux de pointe
        '244411' => [null, null, null, null, null, null],  // Acquisition du matériel médical
        '244412' => [null, null, null, null, null, null],  // Acquisition d'appareil de robotique
        '244413' => [null, null, null, null, null, null],  // Acquisition des couveuses mobiles
        '244414' => [null, null, null, null, null, null],  // Confection de 5 000 draps
        '244415' => [null, null, null, null, null, null],  // Fourniture et installation des équipements de chirurgie
        '601300' => [20000000, 19934743, 25000000, 34389115, 35000000, 14778751],  // Fournitures de bureau
        '601301' => [5000000, 2520000, 5000000, 4935000, 5697171, 5697171],  // Documentation et Bibliothèque
        '601500' => [73000000, 63981146, 85000000, 82406318, 71000000, 23662413],  // Fournitures Informatiques
        '601501' => [null, 19328052, 30000000, 28681385, 30000000, 12240947],  // Produits de lessive, de Nettoyage et d'entretien
        '601502' => [15000000, 13247565, 20000000, 19904035, 30500000, 25367415],  // Hygiène et assainissement
        '601900' => [15000000, 13337855, 20000000, 17214746, 21000000, 17413500],  // Autres produits et petit matériel
        '605090' => [26000000, 25970035, 50000000, 26455205, 30100000, 30036229],  // Eau
        '605190' => [151000000, 147377957, 175000000, 123895614, 577080975, 528214537],  // Electricité
        '605300' => [5000000, 2427200, 5000000, 1213600, 2000000, 1500000],  // Gaz butane
        '605500' => [10000000, 9939600, 10000000, 9936000, 25000000, 18878400],  // Gasoil
        '605600' => [35000000, 28270000, 35000000, 33410000, 60000000, 59911000],  // Carburants et lubrifiants
        '606040' => [20000000, 19809177, 30000000, 29880175, 52500000, 33851270],  // Frais d'impression documents
        '606600' => [500000000, 476054684, 500000000, 220109656, 500000000, 221009203],  // Traitement du Cancer (médicaments anticancéreux)
        '606601' => [null, null, null, null, null, null],  // Prise en charges patients
        '606602' => [32000000, 26670570, 35000000, 32561338, 35000000, 9502500],  // Produits médicaux consommés
        '606603' => [10000000, 9668492, 20000000, null, 15000000, 3560000],  // Fourniture de cardiologie interventionnelle
        '606604' => [null, null, 15000000, null, null, null],  // Prise en charge en chirurgie cardiaque
        '606605' => [5000000, 4172000, 10000000, 9947725, 15000000, 13434998],  // Fournitures Anatomopathologie
        '606606' => [102434424, 96116702, 160000000, 156037881, 185000000, 168153749],  // Fournitures de Laboratoire et modernisation salle bactério
        '606607' => [6000000, 5973000, 90000000, 87802000, 10000000, null],  // Fournitures de fluides médicaux
        '606608' => [440000000, 437809003, 435000000, 429277670, 337548379, 331992749],  // Denrées alimentaires, fournitures cuisine
        '606609' => [2000000, null, 2000000, null, null, null],  // Medecine du travail
        '606610' => [60000000, 23837262, 55000000, 53733802, 31000000, 26860475],  // Fourniture de Radiologie
        '606611' => [920000000, 881296718, 900000000, 891089141, 888000000, 416954266],  // Consommables de dialyse
        '606612' => [20000000, null, 25000000, null, 15000000, null],  // Maitrise d'œuvres hémodialyse
        '606613' => [7000000, 19975232, 45000000, 32729850, 257000000, 211581795],  // Transplantation rénale -soins et médicaments
        '606614' => [25000000, 20602008, 25000000, 12371550, 70000000, 24870046],  // Autres matières et fournitures imprévues
        '606615' => [70000000, 30682130, 25000000, 15866333, 25000000, 15640525],  // Pièces de rechange et accessoires
        '606616' => [40000000, 23014454, 20000000, 4946273, 54500000, 28141924],  // Habillement (lit, personnel et bloc opératoire)
        '610301' => [400000000, 356455508, 500000000, 416910791, 800000000, 781943966],  // Achat Produits pharmaceutiques
        '611040' => [4000000, null, 2000000, 1900000, 19000000, null],  // Autres frais de transport (Fret, droits de douanes ....)
        '611101' => [3000000, 2315000, 8000000, 1722820, 3000000, null],  // Transport du personnel
        '611690' => [1000000, 200000, 2938664, 2930000, 30000000, null],  // Frais de mission
        '613200' => [19000000, 18065988, 22000000, 9316750, 7000000, 5133000],  // Honoraires et frais d'actes et contentieux
        '614300' => [5000000, 491906, 10000000, 3492997, 5000000, null],  // Entretien des voies et réseau internes
        '614301' => [2000000, null, 5000000, null, 5000000, null],  // Mise en conformité des plaques d'orientation au bilinguism
        '614302' => [null, null, 5000000, null, 10000000, 3750000],  // Entretien des terrains et espaces verts
        '614700' => [461000000, 460898161, 350000000, 189701930, 147000000, 21061917],  // Maintenance Plateau Technique d'Imagerie et autres équipem
        '614701' => [5000000, 4988518, 10000000, 4979903, 85000000, 28763100],  // Maintenance des appareils de levage de l'HGY
        '614702' => [2000000, null, 15000000, null, 23105621, 10000000],  // Maintenance équipements d'Hémodialyse et des autres appare
        '617100' => [20000000, 19215216, 35000000, 30997904, 130000000, 113415141],  // Fêtes et cérémonies
        '619000' => [16000000, 14592438, 30000000, 23437086, 31000000, 31050307],  // Frais de Postes et Télécommucations
        '619001' => [null, null, 8000000, 4650750, 16000000, 11439338],  // Communication hospitalière
        '619010' => [null, null, 19332648, null, 60000000, 40250000],  // Remises et cas sociaux - indigences
        '619011' => [500000, 103760, 600000, null, 600000, null],  // Frais de tenue de compte (banque)
        '619030' => [500000, null, 500000, null, 500000, null],  // Frais de location véhicules
        '619051' => [5000000, null, 5000000, null, 3000000, null],  // Honoraire traducteur bilingue
        '619080' => [6000000, 4950000, 10000000, 9900000, 3000000, 2250000],  // Annonces légales
        '619120' => [5000000, 3000000, 10000000, 9258954, 12000000, 12238475],  // Entretien des constructions
        '619130' => [5000000, 4442127, 20000000, 16293013, 15000000, 10000000],  // Entretien du matériel de transport
        '619140' => [22000000, 17620990, 50000000, 31132441, 35083294, 22947513],  // Entretien du matériels, équipements et mobiliers
        '619300' => [80000000, 74393397, 82000000, 81395280, 7874946, null],  // Frais de gardiennage (materiel de securité)
        '641400' => [60000000, 59595810, 72000000, 63319817, 80000000, 70891358],  // Frais de Session du Conseil d'Administation
        '641402' => [35000000, 31320000, 30000000, 23239071, 30000000, 16695000],  // Frais de gestion des Comités et des Commissions
        '641403' => [25000000, 13681949, 15000000, 295759, 5000000, null],  // Droits de régulation MP et LC (0,50%)
        '641404' => [15000000, 12488012, 20000000, 19455160, 20000000, 4474634],  // Assurances matériel de transport
        '641405' => [3000000, 1700000, 3000000, 2615536, 13000000, 2285664],  // Frais de colloques et séminaires
        '641406' => [796058808, 105116987, 120000000, 63876700, 70000000, 12497600],  // Autres dons
        '641408' => [5000000, 1825664, 5000000, 1259462, 17000000, 2123887],  // Frais d'étude et de Recherche Médicales
        '641409' => [250000000, 127213575, 847226102, 706584667, 10000000, 8215212],  // Dette commerciale (dette antérieure)
        '641900' => [27000000, null, 30000000, 5186500, 20000000, 21613056],  // Autres pertes diverses (personnels 75%)
        '641901' => [null, null, null, null, 5000000, null],  // Autres pertes diverses (Evadés)
        '641902' => [null, null, null, null, 20000000, 83586689],  // Autres pertes diverses (Remises, gratuités)
        '641903' => [null, null, null, null, null, null],  // Dette fiscale
        '642100' => [1000000, 500000, 5000000, 1844545, 6000000, null],  // Frais d'activités sportives internes
        '642102' => [1000000, null, 2000000, null, 2000000, null],  // Lutte contre la corruption
        '642103' => [null, null, null, null, null, null],  // Convention pour l'acquisition d'un angiographe
        '642500' => [35000000, 34999365, 30000000, 30279544, 35000000, 33890684],  // Frais de gestion de la Commission de passation des Marchés
        '661000' => [777716144, 697866014, 835000000, 687362543, 800000000, 763363214],  // Salaires de base
        '662001' => [35000000, 34290000, 40000000, 36570000, 45000000, 40138000],  // Prime de prestations de soins
        '662003' => [157000000, 154712115, 170000000, 152101122, 170000000, 150149673],  // Prime d'ancieneté
        '662004' => [50000000, 37621000, 50000000, 48182000, 112846000, 102319000],  // Prime de garde
        '662005' => [190266063, 175750002, 205000000, 174577744, 220000000, 191164493],  // Prime de non logement
        '662006' => [35017000, 24968700, 40000000, 25362500, 50000000, 25744100],  // Prime de Technicité
        '662007' => [10000000, 4450000, 12000000, 5250000, 12000000, 8200000],  // Indemnité de Caisse
        '662008' => [145108000, 130627200, 155000000, 145680000, 177000000, 163383900],  // Indemnité de Transport
        '662009' => [15000000, 11055000, 16000000, 10857000, 26000000, 18573000],  // Indemnité entretien de véhicules
        '662010' => [6000000, 4285716, 6500000, 4285716, 6500000, 4142859],  // Indemnité de Représentation
        '662011' => [25000000, 15916000, 30000000, 15380000, 40000000, 21171000],  // Indemnité de sujétion
        '662012' => [58000000, 56067996, 60000000, 51067996, 66000000, 62521996],  // Autres Indemnités diverses
        '662260' => [130099000, 95112400, 140000000, 94458000, 132000000, 110137400],  // Prime d'astreinte et Santé Publique
        '664200' => [235000000, 224120035, 250000000, 259682320, 285000000, 247436599],  // Caisse Nationale de Prévoyance Sociale
        '666300' => [2000000, 2000000, 3000000, 1400000, 3000000, 2100000],  // Frais funéraires
        '669100' => [15000000, 8974273, 12000000, 9266485, 32000000, 14774286],  // Gratifications
        '669600' => [240212845, 253047080, 255000000, 251021546, 287000000, 270844458],  // Prime de rendement
        '669700' => [2000000, 1525000, 2500000, 1441107, 17000000, 15000000],  // Indemnités pour travaux spéciaux
        '669701' => [20000000, 17604093, 20000000, 15223084, 38000000, 26681327],  // Autres frais de personnel (bonne séparation)
        '669702' => [80000000, 72814982, 85000000, 78840632, 156000000, 155008546],  // Prime de Panier
        '669703' => [null, null, null, null, 37000000, null],  // Prime et Bonifications
        '669704' => [null, null, null, null, 30000000, null],  // Prime sur les prescriptions
        '669705' => [190000000, 191654841, 220000000, 219877293, 569000000, 323092823],  // Prime quotes parts pour tous
        '669706' => [null, null, null, null, 35000000, null],  // Gratifications personnels d'hémodialyse (CSU)
        '669707' => [7000000, 1525000, 7500000, 3246000, 12000000, 4607750],  // Frais de stage, de formation et coopération
        '679100' => [500000, null, 500000, null, null, null],  // Intérêts sur découverts bancaires
        '679101' => [500000, null, 500000, null, null, null],  // Intérêts sur emprunts à LMT
        '679102' => [500000, null, 500000, null, null, null],  // Autres frais financiers
    ];

    /**
     * Feuille RECETTES, colonnes C, D, F, G : [prev2024, real2024, prev2025, real2025]. Le document
     * ne chiffre ni 2023 ni les réalisations 2026.
     */
    private const RECETTES = [
        '112000' => [null, null, null, null],  // Fonds de reserve au fonctionnement
        '140001' => [382052613, 379260000, null, null],  // Subvention Spéciale (paiement arriérés acquisition des gén
        '140002' => [185000000, null, 95918857, null],  // Subvention Spéciale pour construction d'un forage à l'HGY
        '140004' => [182898775, null, 182898775, 182898775],  // Subvention spéciale MINEPAT pour acquisition ascenseurs
        '140005' => [350000000, null, 350000000, 350000000],  // Subvention spéciale MINSANTE pour aménagement et réfection
        '140006' => [100000000, null, 100000000, null],  // Subvention spéciale MINSANTE pour acquisition des équipeme
        '140007' => [365797550, null, 365797550, 365797550],  // Subvention spéciale MINFI (acquisition des ascenseurs)
        '140008' => [97000000, null, 97000000, 97000000],  // Subvention spéciale MINEPAT pour acquisition d'un microsco
        '140009' => [400000000, null, 400000000, 400000000],  // Subvention spéciale MINSANTE pour acquisition ascenseur
        '140010' => [812000000, null, 812000000, 812000000],  // Subvention spéciale MINFI (acquisition des générateurs d'h
        '140011' => [null, null, null, null],  // Subvention spéciale MINFI (acquisition des nouveaux équipe
        '140012' => [null, null, null, null],  // Subvention spéciale MINFI (renouvellement des équipements
        '140013' => [null, null, null, null],  // Subvention spéciale MINEPAT pour acquisition des équipemen
        '143110' => [56269700, 21258500, 135000000, null],  // Dons et legs destinés à l'Investissement
        '143111' => [null, null, 266500000, null],  // Don Matériel de Chirugie cardiaque
        '151001' => [0, 0, 1000000000, 1000000000],  // Emprunt à LMT auprès de Atlantique Bank Cameroon
        '151002' => [0, 0, 260000000, 260000000],  // Emprunt à MT auprès d'Union Bank of Cameroon
        '151003' => [0, 0, 0, 0],  // Emprunt à LMT auprès de BGFI Bank
        '701000' => [625080962, 412675647, 850000000, 650567374],  // Ventes des produits pharmaceutiques
        '722200' => [70000000, 74237796, 150000000, 62864720],  // Produits hospitalisation VVIP (Haut Standing)
        '722201' => [null, null, 60000000, null],  // Produits hospitalisation VIP (CIBA)
        '722300' => [1000000, null, null, null],  // Produits de restauration (Self service)
        '722400' => [1000000, 630000, 1000000, 1837000],  // Produits d'Ambulances
        '722500' => [280000000, 325801181, 390000000, 410945230],  // Produits de Thanatopraxie
        '722502' => [5000000, 540000, 1500000, 4200960],  // Produits de crémation
        '723100' => [450000000, 320395224, 500000000, 682025203],  // Produits de Laboratoire
        '723101' => [120000000, 121253022, 160000000, 227359893],  // Produits de Cardiologie
        '723102' => [75000000, 71234700, 90000000, 86225785],  // Produits de gastro entérologie
        '723103' => [10000000, 400800, 500000, 106800],  // Produits cartes patients perdues
        '723104' => [3000000, 1272000, 5000000, 2693750],  // Produits de psychiatrie
        '723105' => [15000000, 17821200, 30000000, 6944861],  // Produits d'endocrinologie
        '723106' => [15000000, 23004468, 35000000, 39744114],  // Produits de maladies infectieuses
        '723107' => [12500000, 9549700, 15000000, 9632248],  // Produits de rhumatologie
        '723108' => [null, null, 5000000, 848917],  // Produits de Pneumologie
        '723109' => [5000000, 1320000, 5000000, 8148786],  // Produits de dermatologie
        '723110' => [20050000, 6210000, 20000000, null],  // Produits de Radiologie Interventionnelle
        '723111' => [900000000, 519397503, 1050000000, 764569580],  // Produits d'Imagerie
        '723112' => [35000000, 102114977, 115000000, 16971789],  // Produits de chirurgie cardiaque
        '723114' => [null, null, 10000000, null],  // Produits de Chirurgie Cardique: convention avec SHISSONG
        '723115' => [13000000, 13584780, 25000000, 22361907],  // Produits d'Urologie
        '723116' => [12000000, 9230040, 20000000, 32235038],  // Produits d'Ophtalmologie
        '723117' => [240000000, 89192868, 150000000, 163898033],  // Produits des Urgences
        '723118' => [25000000, 21995196, 35000000, 29255852],  // Produits d'ORL
        '723119' => [25000000, 19626864, 35000000, 26908368],  // Produits de Physiothérapie
        '723120' => [125000000, 124958450, 140000000, 72219018],  // Produits de Neurochirurgie
        '723121' => [30000000, 40130472, 50000000, 61245894],  // Produits d'Orthopedie et Traumatologie
        '723122' => [45000000, 49380744, 70000000, 187134734],  // Produits de Chirurgie Générale et Vicérale
        '723123' => [15000000, 10207728, 20000000, 17339943],  // Produits d'Anatomo-pathologie
        '723124' => [20000000, 224798026, 35000000, 33992915],  // Produits de Pédiatrie et néonatalogie
        '723125' => [120000000, 105792528, 130000000, 135920297],  // Produits de Médecine Générale
        '723127' => [80000000, 25972008, 40000000, 28482283],  // Produits de Néphrologie
        '723128' => [100000000, 92323844, 120000000, 147229683],  // Produits d'Oncologie
        '723129' => [50000000, 264463103, 240000000, 18853300],  // Produits du Programme CAFIP
        '723130' => [5000000, null, null, null],  // Produits de Radiothérapie
        '723131' => [15000000, 13262280, 25000000, 16029089],  // Produits de Stomatologie
        '723132' => [60000000, 52913232, 70000000, 54397863],  // Produits d'Anesthésie
        '723133' => [125000000, 119996160, 135000000, 48054451],  // Produits de Réanimation
        '723134' => [75000000, 88454964, 100000000, 125975877],  // Produits de Gynécologie-Obstétrique
        '723136' => [30000000, 26984304, 40000000, 40754059],  // Produits de Neurologie
        '723137' => [140000000, null, null, null],  // Produits de Transplantation rénale
        '723138' => [null, null, null, null],  // Produits issus des carnets et dossiers médicaux
        '723900' => [5000000, 3198000, 10000000, 5449000],  // Produits de formation et recherche
        '723901' => [20000000, 14251848, 30000000, 3155724],  // Produits de Stérilisation
        '723902' => [1000000, null, null, null],  // Soins à domicile
        '723903' => [null, null, null, null],  // Produits de d'hémathologie
        '723904' => [null, null, null, null],  // Produits des actes infirmiers
        '723905' => [null, null, null, null],  // Produits de médecine légale
        '731200' => [1600000000, 1140735776, 1600000000, 1600000000],  // Subvention de fonctionnement versée par l'Etat
        '731201' => [null, null, 150000000, 150000000],  // Subvention MINFI pour la transplantation rénale
        '731202' => [null, null, 382180975, 382180975],  // Subvention MINFI pour la prise en charge de la dette relat
        '731203' => [500000000, 500000000, 500000000, 500000000],  // Subvention de Chimiothérapie (MINFI)
        '731204' => [null, null, null, null],  // Subvention de Radiothérapie (MINSANTE)
        '731205' => [null, null, 97000000, 97000000],  // Subvention spéciale MINSANTE pour la réparation et mise en
        '731206' => [900000000, 900000000, 900000000, 900000000],  // Subvention de Dialyse
        '731207' => [null, null, null, null],  // Subvention Spéciale de l'Etat
        '749001' => [100000000, 26519000, 250000000, 8950000],  // Dons et legs reçus destinés au fonctionnement
        '749002' => [20000000, 15399200, 20000000, 15375000],  // Dons et legs reçus de l'ONG MAX FUNDATION
        '749005' => [357000000, 148641079, 203500000, 250859178],  // Créances à recouvrer (Tiers payant et autres)
        '749006' => [null, null, null, null],  // Créances à recouvrer (Prise en charge médicale de M. Jean
        '779001' => [221000000, null, 357556089, 357556089],  // Report Pharmacie
        '779002' => [null, null, 250000000, 250000000],  // Report bancaire (Trésor)
    ];

    /** Dans quel rang de cases du tableau ci-dessus tombe chaque année. */
    private const RANGS = [
        'depense' => [2023 => 0, 2024 => 1, 2025 => 2],
        'recette' => [2024 => 0, 2025 => 1],
    ];

    /** Tables dont la colonne de saisie doit exister avant d'écrire quoi que ce soit. */
    private const PREREQUIS = [
        'lignes_budgetaires' => 'migration 2026_12_03_000001_realisation_ligne_budgetaire',
        'lignes_previsions_recettes' => 'migration 2026_12_03_000002_realisation_ligne_prevision_recette',
    ];

    public function run(): void
    {
        $ce_qui_manque = $this->schemaManquant();
        if ($ce_qui_manque !== []) {
            throw new RuntimeException(
                'Schéma en retard sur cette base : ' . implode(' · ', $ce_qui_manque)
                . '. `php artisan migrate` passe AVANT ce seed. Rien écrit.'
            );
        }

        $reference = Exercice::where('annee', $this->anneeReference)->first();
        if (! $reference) {
            throw new RuntimeException(
                "Aucun exercice {$this->anneeReference} sur cette base : sa nomenclature est la seule que"
                . ' ce seed sait reconstituer année par année. Rien écrit.'
            );
        }

        $parAnnee_lu = [];
        foreach ($this->annees as $annee) {
            $parAnnee_lu[$annee] = Exercice::where('annee', $annee)->first();
        }

        $obstacles = $this->préalable($parAnnee_lu);
        if ($obstacles !== []) {
            foreach ($obstacles as $obstacle) {
                $this->say("  ✗ $obstacle");
            }

            throw new RuntimeException('Ce seed ne tranche ni la corbeille ni les classeurs remplis : '
                . count($obstacles) . " obstacle(s) nommé(s) ci-dessus. Rien écrit — la passe suivante "
                . 'recommencera depuis le début, ce qui est déjà porté ne sera pas réécrit.');
        }

        $parAnnee = [];
        foreach ($this->annees as $annee) {
            $parAnnee[$annee] = $this->exercice($annee);
        }

        // Un classeur vide qui porte le code d'une année doit être rangé à cette année AVANT que le
        // traitement des années ne lise « qui est rangé ici ? » : sinon l'année d'accueil emprunterait
        // le classeur d'une voisine et le code de la voisine se retrouverait pris à son tour.
        $this->rangerSelonLeCode($parAnnee);

        $creees = 0;
        $conformes = 0;

        foreach ($parAnnee as $annee => $exercice) {
            $this->say("— $annee (exercice n°{$exercice->id}, {$exercice->getBadgeStatut()}) —");

            $dep = $this->porter($exercice, $reference, 'depense');
            $rec = $this->porter($exercice, $reference, 'recette');
            $this->equilibre($annee, $dep, $rec);

            foreach ([$dep, $rec] as $bilan) {
                if (! ($bilan['silence'] ?? false)) {
                    $creees += (int) $bilan['creees'];
                    $conformes += (int) $bilan['conformes'];
                }
            }

            $this->say('');
        }

        $this->say("✓ Exercices clos peuplés : $creees ligne(s) créée(s), $conformes déjà conforme(s)."
            . ' Relance idempotente : ce qui est porté est compté, pas réécrit.');
        $this->say('  Les réalisations sont lues « à défaut » par l\'état de collectif — une ligne sans');
        $this->say('  `realisation` retombe sur les engagements définitifs (dépenses) ou les mois agrégés (recettes).');
        $this->say('✓ php artisan view:clear (et optimize:clear si les caches sont posés) pour que les états relisent la base.');
    }

    /**
     * Ce qui empêche la passe d'écrire, repéré SANS RIEN ÉCRIRE. La corbeille et les classeurs remplis
     * ne se décrètent pas : `code` est UNIQUE (index non partiel), donc créer « BUD-2023 » pendant que
     * le BUD-2023 de la corbeille existe meurt en SQLSTATE 23505 à mi-passe, la moitié des années écrite.
     *
     * Seuls les volets que le document chiffre sont contrôlés : 2023 n'a aucune recette portée, son
     * classeur de recettes n'a donc jamais lieu d'exister.
     *
     * @param  array<int,Exercice|null>  $parAnnee  les exercices lus, null quand l'année n'existe pas
     * @return list<string>
     */
    private function préalable(array $parAnnee): array
    {
        $obstacles = [];

        foreach ($parAnnee as $annee => $exercice) {
            foreach (['depense', 'recette'] as $type) {
                $config = $this->config($type);
                $model = $config['model'];
                $code = $config['prefix'] . '-' . $annee;

                $chiffrees = 0;
                foreach ($this->payload($type, (int) $annee) as $valeurs) {
                    if ($valeurs[0] !== null || $valeurs[1] !== null) {
                        $chiffrees++;
                    }
                }
                if ($chiffrees === 0) {
                    continue;
                }

                $en_corbeille = $model::withTrashed()
                    ->where('code', $code)->whereNotNull('deleted_at')->orderBy('id')->get();

                if ($en_corbeille->isNotEmpty()) {
                    $drapeaux = $en_corbeille->map(fn ($r) => "--id={$r->id}")->implode(' ');
                    $nom = $en_corbeille->count() > 1 ? $config['nom_pluriel'] : $config['nom'];
                    $obstacles[] = "le code $code est pris par " . $en_corbeille->count() . " $nom"
                        . " de $annee à la corbeille (n°" . $en_corbeille->pluck('id')->implode(', ')
                        . ") : `code` est UNIQUE. Faire revenir — php artisan corbeille:restaurer {$config['classeurs']}"
                        . " $drapeaux --appliquer — ou purger, avant ce seed.";
                    continue;
                }

                $attendu = $model::where('code', $code)->first();

                if ($attendu && $exercice && (int) $attendu->exercice_id !== (int) $exercice->id) {
                    $lignes = $this->lignesSur($config, (int) $attendu->id);
                    if ($lignes > 0) {
                        $obstacles[] = "$code (n°{$attendu->id}) est rangé à l'exercice #{$attendu->exercice_id}"
                            . " avec $lignes ligne(s) : ce seed ne déménage pas un classeur rempli."
                            . " Redéplacer-le à $annee depuis l'écran, ou corriger ses lignes.";
                        continue;
                    }
                }

                if (! $exercice) {
                    continue;
                }

                $rangés = $model::where('exercice_id', $exercice->id)->orderBy('id')->get();

                if ($rangés->count() > 1) {
                    $obstacles[] = "$annee porte " . $rangés->count() . ' ' . $config['nom_pluriel'] . ' ('
                        . $rangés->pluck('code')->implode(', ') . ') : lequel reçoit les chiffres du document'
                        . ' est une décision, pas un tri.';
                    continue;
                }

                $occupant = $rangés->first();
                if ($occupant && ! $occupant->estModifiable() && ! $this->pose_par_ce_seed($occupant)) {
                    $obstacles[] = "le {$config['nom']} {$occupant->code} (n°{$occupant->id}) de $annee n'est"
                        . " pas modifiable (statut {$occupant->statut}) et ne porte pas la griffe de ce seed :"
                        . " ses chiffres se reprennent à l'écran, pas par lui.";
                }
            }
        }

        return $obstacles;
    }

    /** @param array<string, mixed> $config */
    private function lignesSur(array $config, int $classeurId): int
    {
        // Corbeille comprise : une ligne supprimée reste une trace que le classeur a servi.
        return DB::table($config['lignes'])->where($config['cle'], $classeurId)->count();
    }

    /**
     * Range chaque classeur vide sous l'année que son PROPRE CODE nomme. Itératif parce que les années
     * se disputent parfois un exercice : 2023 libère l'exercice 2025 que 2025 réclame.
     *
     * @param  array<int,Exercice>  $parAnnee
     */
    private function rangerSelonLeCode(array $parAnnee): void
    {
        foreach (['depense', 'recette'] as $type) {
            $config = $this->config($type);
            $model = $config['model'];

            for ($passe = 0; $passe < count($parAnnee); $passe++) {
                $bouge = false;

                foreach ($parAnnee as $annee => $exercice) {
                    $code = $config['prefix'] . '-' . $annee;
                    $attendu = $model::where('code', $code)->first();

                    if (! $attendu || (int) $attendu->exercice_id === (int) $exercice->id) {
                        continue;
                    }
                    if ($this->lignesSur($config, (int) $attendu->id) > 0) {
                        continue;
                    }
                    if ($model::where('exercice_id', $exercice->id)->exists()) {
                        $this->say("  ⚠ $code est vide mais rangé à l'exercice #{$attendu->exercice_id} :"
                            . " non reclasse, $annee porte déjà un " . $config['nom'] . '.');
                        continue;
                    }

                    $attendu->exercice_id = $exercice->id;
                    $attendu->exercice = $annee;
                    $attendu->save();
                    $bouge = true;

                    $this->say("  · reclassement : $code (n°{$attendu->id}) rangé à l'exercice $annee — il était"
                        . ' vide et son propre code nommait cette année.');
                }

                if (! $bouge) {
                    break;
                }
            }
        }
    }

    /**
     * Une année, un volet : reconstituer les imputations, poser le classeur, écrire les montants.
     *
     * @return array<string, int|float|list<string>|bool>
     */
    private function porter(Exercice $exercice, Exercice $reference, string $type): array
    {
        $payload = $this->payload($type, (int) $exercice->annee);

        $codes = [];
        foreach ($payload as $code => $valeurs) {
            if ($valeurs[0] !== null || $valeurs[1] !== null) {
                $codes[] = $code;
            }
        }

        $config = $this->config($type);

        if ($codes === []) {
            $this->say("  · {$config['nom']} $exercice->annee : le document ne chiffre aucune imputation"
                . " de cette année — rien porté.");
            return ['silence' => true, 'creees' => 0, 'conformes' => 0];
        }

        $imputations = $this->imputations($reference, $exercice, $type, $codes);
        $classeur = $this->classeur($exercice, $type);

        $bilan = [
            'silence' => false,
            'annee' => (int) $exercice->annee,
            'type' => $type,
            'classeur' => $classeur->code,
            'attendues' => count($codes),
            'portees' => 0,
            'creees' => 0,
            'conformes' => 0,
            'prev' => 0.0,
            'real' => 0.0,
            'reelles' => 0,
            'sans_dotation' => [],
            'refusees' => [],
        ];

        $model = $config['ligne'];
        $cle = $config['cle'];
        $colonne_prev = $config['prev'];
        $deja = $this->lignesParCode($model, $cle, (int) $classeur->id);

        foreach ($codes as $code) {
            $prev = round((float) $payload[$code][0], 2);
            $saisie = $payload[$code][1] === null ? null : round((float) $payload[$code][1], 2);

            if ($payload[$code][0] !== null && $payload[$code][0] < 0
                || $payload[$code][1] !== null && $payload[$code][1] < 0) {
                $bilan['refusees'][] = "$code : un montant négatif ne se porte pas dans une colonne de"
                    . ' prévision ni de réalisation';
                continue;
            }

            if (! isset($imputations['parCode'][$code])) {
                $bilan['refusees'][] = "$code : aucune imputation de {$exercice->annee} pour ce code"
                    . " (absent de la nomenclature de {$this->anneeReference})";
                continue;
            }

            if ($payload[$code][0] === null) {
                $bilan['sans_dotation'][] = "$code : " . number_format((float) $saisie, 0, ',', ' ')
                    . ' F exécutés sans prévision au document';
            }

            $ligne = $deja[$code] ?? null;

            if ($ligne === null) {
                $model::create([
                    $cle => $classeur->id,
                    'nomenclature_id' => $imputations['parCode'][$code],
                    $colonne_prev => $prev,
                    'realisation' => $saisie,
                ]);
                $bilan['creees']++;
            } elseif ($this->a_bouger($ligne, $colonne_prev, $prev, $saisie)) {
                $ligne->{$colonne_prev} = $prev;
                $ligne->realisation = $saisie;
                $ligne->save();
            } else {
                $bilan['conformes']++;
            }

            $bilan['portees']++;
            $bilan['prev'] += $prev;
            if ($saisie !== null) {
                $bilan['real'] += $saisie;
                $bilan['reelles']++;
            }
        }

        $classeur->refresh()->recalculerTotaux();

        $this->direPortee($bilan, $imputations);

        return $bilan;
    }

    /** La ligne porte-t-elle autre chose que ce que dit le document ? */
    private function a_bouger(
        LigneBudgetaire|LignePrevisionRecette $ligne,
        string $colonne,
        float $prev,
        ?float $saisie
    ): bool {
        $en_place = (float) $ligne->{$colonne};
        $realisation = $ligne->realisation === null ? null : (float) $ligne->realisation;

        return abs($en_place - $prev) >= 0.005
            || ($realisation === null) !== ($saisie === null)
            || ($realisation !== null && $saisie !== null && abs($realisation - $saisie) >= 0.005);
    }

    /**
     * Les imputations de l'année, reconstituées par code depuis la nomenclature de référence, avec
     * leurs parents.
     *
     * @param  list<string>  $codes
     * @return array{parCode: array<string,int>, creees:int, deja:int, orphelins:list<string>}
     */
    private function imputations(Exercice $source, Exercice $cible, string $type, array $codes): array
    {
        $lignes = NomenclatureBudgetaire::sansExercice()
            ->where('exercice_id', $source->id)->where('type', $type)
            ->get();

        $parId = [];
        $parCode_source = [];
        foreach ($lignes as $n) {
            $parId[(int) $n->id] = $n;
            $parCode_source[trim((string) $n->code)] = $n;
        }

        // Closure d'ascendance : une ligne séparée de son compte (et le compte de son chapitre)
        // s'affiche hors hiérarchie à l'écran et hors groupe à l'impression.
        $a_poser = [];
        foreach ($codes as $code) {
            $curseur = $parCode_source[$code] ?? null;

            while ($curseur !== null) {
                $cle = trim((string) $curseur->code);
                if (isset($a_poser[$cle])) {
                    break;
                }
                $a_poser[$cle] = $curseur;
                $curseur = $curseur->parent_id ? ($parId[(int) $curseur->parent_id] ?? null) : null;
            }
        }

        // Racines d'abord : le mapping du parent doit être prêt quand l'enfant s'écrit.
        uasort($a_poser, fn ($a, $b) => $this->profondeur($a, $parId) <=> $this->profondeur($b, $parId));

        $parCode = [];
        $creees = 0;
        $deja = 0;
        $orphelins = [];

        foreach ($a_poser as $code => $nomenclature) {
            $existe = NomenclatureBudgetaire::parExercice($cible->id)
                ->where('type', $type)
                ->whereRaw('btrim(code) = ?', [$code])
                ->orderBy('id')
                ->first();

            if ($existe) {
                $parCode[$code] = (int) $existe->id;
                $deja++;
                continue;
            }

            $nouvelle = $nomenclature->replicate();
            $nouvelle->exercice_id = $cible->id;
            $nouvelle->exercice = $cible->annee;
            $nouvelle->version = 1;
            $nouvelle->reconduit_de_id = $nomenclature->id;

            if ($nomenclature->parent_id) {
                $parent = $parId[(int) $nomenclature->parent_id] ?? null;
                $code_parent = $parent ? trim((string) $parent->code) : null;
                $nouvelle->parent_id = $code_parent ? ($parCode[$code_parent] ?? null) : null;

                if ($nouvelle->parent_id === null) {
                    $orphelins[] = "$code (parent " . ($code_parent ?? "n°{$nomenclature->parent_id}")
                        . ' hors de la nomenclature de référence)';
                }
            } else {
                $nouvelle->parent_id = null;
            }

            $nouvelle->save();
            $parCode[$code] = (int) $nouvelle->id;
            $creees++;
        }

        return ['parCode' => $parCode, 'creees' => $creees, 'deja' => $deja, 'orphelins' => $orphelins];
    }

    private function profondeur(NomenclatureBudgetaire $n, array $parId): int
    {
        $profondeur = 0;
        $curseur = $n;
        $vus = [];

        while ($curseur->parent_id && ! isset($vus[$curseur->id])) {
            $vus[$curseur->id] = true;
            $curseur = $parId[(int) $curseur->parent_id] ?? null;
            if ($curseur === null) {
                break;
            }
            $profondeur++;
        }

        return $profondeur;
    }

    /**
     * Le classeur de l'année : celui qui y est rangé (reclassé par `rangerSelonLeCode()` quand son code
     * la nommait), sinon un nouveau. `préalable()` a déjà écarté la corbeille et les classeurs remplis ;
     * les gardes ci-dessous sont le second lecteur, celui qui tient compte des classeurs que CE seed
     * vient de créer pour les années précédentes.
     */
    private function classeur(Exercice $exercice, string $type): Budget|PrevisionRecette
    {
        $config = $this->config($type);
        $model = $config['model'];
        $code = $config['prefix'] . '-' . $exercice->annee;

        $rangés = $model::where('exercice_id', $exercice->id)->orderBy('id')->get();

        if ($rangés->count() > 1) {
            throw new RuntimeException($exercice->annee . ' porte ' . $rangés->count() . ' '
                . $config['nom_pluriel'] . ' (' . $rangés->pluck('code')->implode(', ') . ') : lequel reçoit les'
                . ' chiffres du document est une décision, pas un tri. Rien écrit.');
        }

        $classeur = $rangés->first();

        if ($classeur !== null) {
            $this->direClasseurExistant($classeur, $config, $exercice);

            return $classeur;
        }

        if ($model::withTrashed()->where('code', $code)->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException("Le code $code est pris par un " . $config['nom'] . ' en corbeille :'
                . ' `code` est UNIQUE. Restaurez-le, ou purgez la corbeille avant ce seed.');
        }

        // Sans cette garde, la passe mourrait sur `budgets_code_unique` / `previsions_recettes_code_unique` :
        // le code est vivant ailleurs et `rangerSelonLeCode()` n'a pas pu le déplacer.
        $vivant_ailleurs = $model::where('code', $code)->first();
        if ($vivant_ailleurs !== null) {
            throw new RuntimeException("$code (n°{$vivant_ailleurs->id}) vit à l'exercice #"
                . $vivant_ailleurs->exercice_id . ' et porte '
                . $this->lignesSur($config, (int) $vivant_ailleurs->id) . ' ligne(s) : `code` est UNIQUE,'
                . ' un second ' . $config['nom'] . " ne peut pas le porter. Rien écrit pour {$exercice->annee}.");
        }

        $classeur = $model::create([
            'exercice_id' => $exercice->id,
            'exercice' => $exercice->annee,
            'code' => $code,
            'libelle' => ($config['libelle'])($exercice->annee),
            'statut' => 'adopte',
            'actif' => false,
            'observations' => 'Posé par ' . self::MARQUE . ' — chiffres du classeur'
                . ' « Budget Programme 2025-2027 HGY ».',
        ]);

        $this->say("  · {$config['nom']} créé : $code (n°{$classeur->id}), « adopte », non activé.");

        return $classeur;
    }

    private function direClasseurExistant(Budget|PrevisionRecette $classeur, array $config, Exercice $exercice): void
    {
        $ecart_annee = (int) $classeur->exercice !== (int) $exercice->annee
            || ! preg_match('/' . $exercice->annee . '\z/', (string) $classeur->code);

        $this->say("  · {$config['nom']} existant : {$classeur->code} (n°{$classeur->id}, statut "
            . "{$classeur->statut}, " . ($classeur->actif ? 'ACTIF' : 'non activé') . ')'
            . ($ecart_annee ? " — son code et son exercice ne se correspondent pas : les chiffres sont "
                . 'rangés par exercice, pas par nom' : '') . '.');

        if (! $classeur->estModifiable() && ! $this->pose_par_ce_seed($classeur)) {
            throw new RuntimeException('Le ' . $config['nom'] . ' ' . $classeur->code . ' de '
                . $exercice->annee . " n'est pas modifiable (statut : {$classeur->statut}) : ses chiffres se"
                . " reprennent à l'écran, pas par ce seed. Rien écrit.");
        }
    }

    /**
     * Le classeur que CE seed a posé porte sa signature dans `observations`. Sauf écart d'année, ses
     * chiffres sont ceux du document : le relancer ne dépose rien sur un travail d'autrui. Sans cette
     * reconnaissance, `PrevisionRecette::estModifiable()` — faux dès que l'exercice est clôturé, ce qui
     * est le cas de 2023 à 2025 — interdirait la seconde passe comme la première.
     */
    private function pose_par_ce_seed(Budget|PrevisionRecette $classeur): bool
    {
        return str_contains((string) $classeur->observations, 'Posé par ' . self::MARQUE);
    }

    /** @return array<string, LigneBudgetaire|LignePrevisionRecette> indexé par code trimé */
    private function lignesParCode(string $model, string $cle, int $classeurId): array
    {
        $lignes = $model::query()
            ->where($cle, $classeurId)
            ->whereNull('deleted_at')
            ->with(['nomenclature' => fn ($q) => $q->sansExercice()->withTrashed()])
            ->get();

        $parCode = [];
        foreach ($lignes as $ligne) {
            $code = trim((string) ($ligne->nomenclature->code ?? ''));
            if ($code !== '') {
                $parCode[$code] = $ligne;
            }
        }

        return $parCode;
    }

    /**
     * @return array<string, mixed> les colonnes, classes et libellés du volet
     */
    private function config(string $type): array
    {
        return $type === 'depense'
            ? ['model' => Budget::class, 'ligne' => LigneBudgetaire::class, 'lignes' => 'lignes_budgetaires',
                'classeurs' => 'budgets',
                'cle' => 'budget_id', 'prev' => 'budget_initial', 'prefix' => 'BUD',
                'nom' => 'classeur de dépenses', 'nom_pluriel' => 'classeurs de dépenses',
                'libelle' => fn (int $a) => "BUDGET PRIMITIF $a"]
            : ['model' => PrevisionRecette::class, 'ligne' => LignePrevisionRecette::class,
                'lignes' => 'lignes_previsions_recettes', 'cle' => 'prevision_recette_id',
                'classeurs' => 'previsions_recettes',
                'prev' => 'montant_prevu_initial', 'prefix' => 'PREV-REC', 'nom' => 'prévision de recettes',
                'nom_pluriel' => 'prévisions de recettes',
                'libelle' => fn (int $a) => "Prévision des Recettes par ligne d'imputation $a"];
    }

    /**
     * [code => [prévision, réalisation]] pour l'année demandée. Vide si le document ne chiffre pas ce
     * volet cette année-là : c'est ce qui rend 2023 sans recettes.
     *
     * @return array<string, array{0: float|null, 1: float|null}>
     */
    private function payload(string $type, int $annee): array
    {
        $rang = self::RANGS[$type][$annee] ?? null;

        if ($rang === null) {
            return [];
        }

        $brut = $type === 'depense' ? self::DEPENSES : self::RECETTES;
        $out = [];
        foreach ($brut as $code => $slots) {
            $out[$code] = [$slots[$rang * 2] ?? null, $slots[$rang * 2 + 1] ?? null];
        }

        return $out;
    }

    private function exercice(int $annee): Exercice
    {
        $exercice = Exercice::where('annee', $annee)->first();
        if ($exercice) {
            return $exercice;
        }

        $exercice = Exercice::create([
            'annee' => $annee,
            'libelle' => "Exercice budgétaire $annee",
            'description' => 'Recréé par ExercicesClosClasseurSeeder pour porter les chiffres du classeur'
                . ' « Budget Programme 2025-2027 HGY ».',
            'statut' => 'cloture',
            'date_debut' => "$annee-01-01",
            'date_fin' => "$annee-12-31",
            'actif' => false,
            'reconduction_effectuee' => true,
        ]);

        $this->say("  · exercice $annee créé (n°{$exercice->id}, clôturé, non actif) — il manquait à cette base");

        return $exercice;
    }

    /** @return list<string> ce qui bloque, vide si la base est prête */
    private function schemaManquant(): array
    {
        $manques = [];
        foreach (self::PREREQUIS as $table => $migration) {
            if (! Schema::hasColumn($table, 'realisation')) {
                $manques[] = "`$table.realisation` absente ($migration)";
            }
        }

        return $manques;
    }

    private function direPortee(array $bilan, array $imputations): void
    {
        $config = $this->config($bilan['type']);

        $this->say("    imputations de {$bilan['annee']} : {$imputations['creees']} reconstituées depuis "
            . $this->anneeReference . ', ' . $imputations['deja'] . ' déjà en place');
        $this->say("    {$config['nom']} {$bilan['classeur']} : {$bilan['attendues']} imputation(s) chiffrée(s)"
            . ' au document, ' . $bilan['portees'] . ' portées (' . $bilan['creees'] . ' créée(s), '
            . $bilan['conformes'] . ' déjà conforme(s))');
        $this->say('      prévisions ' . number_format($bilan['prev'], 2, ',', ' ') . ' F · réalisations '
            . number_format($bilan['real'], 2, ',', ' ') . ' F sur ' . $bilan['reelles'] . ' ligne(s)');

        foreach ($imputations['orphelins'] as $detail) {
            $this->say("      ⚠ imputation $detail posée hors hiérarchie.");
        }

        foreach ($bilan['sans_dotation'] as $detail) {
            $this->say("      ⚠ $detail — 0 F de prévision portée pour la garder.");
        }

        foreach ($bilan['refusees'] as $detail) {
            $this->say("      ⚠ non écrit : $detail");
        }
    }

    private function equilibre(int $annee, array $dep, array $rec): void
    {
        if ($dep['silence'] || $rec['silence']) {
            return;
        }

        $ecart = $dep['prev'] - $rec['prev'];

        if (abs($ecart) < 0.005) {
            $this->say('  · ' . $annee . ' équilibré : ' . number_format($dep['prev'], 2, ',', ' ') . ' F des deux côtés');
            return;
        }

        $this->say('  ⚠ Déséquilibre ' . $annee . ' : crédits ' . number_format($dep['prev'], 2, ',', ' ')
            . ' F contre recettes ' . number_format($rec['prev'], 2, ',', ' ') . ' F, écart de '
            . number_format($ecart, 2, ',', ' ') . ' F. C\'est celui du document ; le rétablir est une saisie.');
    }

    /** `Illuminate\Database\Seeder` ne définit ni line() ni info() : sur STDOUT hors commande. */
    private function say(string $ligne): void
    {
        if ($this->command) {
            $this->command->line($ligne);

            return;
        }

        fwrite(STDOUT, $ligne . PHP_EOL);
    }
}

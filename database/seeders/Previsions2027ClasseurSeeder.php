<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use App\Models\LignePrevisionRecette;
use App\Models\NomenclatureBudgetaire;
use App\Models\PrevisionRecette;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Porte dans le classeur 2027 les PRÉVISIONS telles qu'elles figurent au fichier
 * `COLLECTIF_2026_CB-2026-004_20261130_193200(1).xlsx` pour les DÉPENSES (feuille DEPENSES, colonne K
 * « Prévisions 2027 » — 187 imputations dont 154 chiffrées, 34 d'entre elles arbitrées à 0 F,
 * 33 cases vides, 15 353 595 802,00 F), et au classeur
 * `Budget Programme 2025-2027 HGY.xlsx` pour les RECETTES (feuille RECETTES, colonne J — 81 imputations).
 * Arbitrage du 03/12 : « récupérer les montants à partir du fichier excel », la colonne K du collectif
 * faisant foi côté dépenses ; le volet recettes n'a pas été redit, il garde sa source — les deux volets
 * viennent donc de DEUX documents différents, ce que le nom de la constance ne dit plus tout seul.
 *
 * Le fichier prime aussi sur les annotations des cadres logiques SP-410 et SP-412 (« fichier fait foi ») :
 * sur les 13 codes annotés, 5 étaient déjà absorbés par la colonne K (601701, 606040, 606100, 617315,
 * 641408) ; les 8 autres voient leur montant PDF effacé ou ignoré — 617314, 618202, 633106, 638101 tenus
 * à 0 F, 611101 et 641405 gardant leur case du fichier, 669707 à 32 900 000 F, et 638200 que ni le
 * fichier, ni le classeur 2027, ni la dotation 2026 ne connaissent : le PDF demande une imputation que
 * personne ne porte. Soit 20 200 000 F de PDF non portés. Les quatre zéros sont nommés au bilan ; les
 * autres écarts n'y apparaissent pas — le fichier les a tranchés, pas le seeder.
 *
 * Quatre règles commandent l'écriture :
 *   1. LE DOCUMENT PARLE, 2026 RETOMBE, SINON RIEN. Une imputation du document reçoit sa valeur 2027
 *      quand la case est chiffrée — y compris chiffrée à 0 F, un zéro est un arbitrage. Case vide ⇒
 *      dotation finale 2026, c'est-à-dire ce que la recopie a posé (`getBudgetRectifieReel()` /
 *      `getMontantRectifieReel()`, jamais le montant initial de 2026). Ni case ni dotation ⇒ la ligne
 *      est nommée et laissée telle quelle. Un code que le document ne liste pas n'est pas touché.
 *      Les 14 imputations du personnel (661000, 662001→662260, 664200) sont chiffrées au fichier depuis
 *      sa révision du 03/12, chacune à sa dotation 2026 × 1,29098 arrondie au franc — sauf 662260, tenue
 *      à 168 571 726 F là où l'indexation rend 169 571 726,35 F : 1 000 000 F de moins, nommé au défaut
 *      G05 de la sonde et non corrigé. 669600 porte 369 814 025 F, la valeur de l'export, plus sa
 *      retapée de 286 460 000 F. 642103 est passée à 600 000 000 F pile : la règle d'arrondi au franc de
 *      #71 n'a plus rien à mordre sur elle.
 *   2. ON ÉCRIT LA COLONNE DE SAISIE, JAMAIS LE RECTIFIÉ. Dépenses : `budget_initial`, que le crochet
 *      `saving` du modèle aligne seul sur la dotation réelle. Recettes : `montant_prevu_initial` PUIS
 *      `recalculerRectifie()` — le crochet `saving` des recettes n'aligne pas le rectifié, il ne calcule
 *      qu'écart et taux. Sans cet appel, `LignePrevisionRecetteObserver::updated()` redistribue les douze
 *      mois de la ligne sur le VIEUX rectifié (il relit la colonne en SQL brut) : la prévision annuelle
 *      serait neuve, son fractionnement mensuel pas. Aucune valeur n'est calculée ici.
 *   3. UNE IMPUTATION SANS LIGNE EST NOMMÉE, JAMAIS CRÉÉE — SAUF CELLES QUE LE DOCUMENT OUVERTE.
 *      `CREATIONS_DEPENSE` nomme les imputations chiffrées au fichier qui n'ont pas de ligne au classeur :
 *      arbitrage du 03/12, « les lignes ajoutées, ces lignes aussi ». L'ouverture est passée AVANT le
 *      portage, refusée en bloc si une seule des imputations n'est pas vivante et unique dans la
 *      nomenclature de l'exercice — la garde de doublon de `LigneBudgetaire` ferait sinon voler la moitié
 *      des écritures. Une imputation chiffrée hors cette liste reste nommée sans ligne : ouvrir est une
 *      décision écrite dans le seeder, pas un effet de bord d'une colonne.
 *
 * Mesuré sur kit_budget le 2026-12-03, après la révision du fichier (commits 987748d…c78b8c7), par la
 * sonde `harnais/sonde_previsions_2027.php` (129 témoins, 0 KO) : le classeur 2027 tient 156 lignes,
 * toutes listées par lui, et 31 imputations chiffrées sans ligne — les ouvertures de CREATIONS_DEPENSE,
 * 32 050 000 F dont 28 à 0 F. 71 des 156 lignes reçoivent un chiffre (30 en baisse, 41 en hausse,
 * 6 remises à 0 F dont 244412 venue de 1 500 000 000 F), 85 sont déjà conformes ; les 33 retombées sur
 * la dotation 2026 se répartissent entre ces deux lots. Le portage déplace la dépense de
 * 15 524 083 775 F à 15 790 025 802 F (+265 942 027 F) ; avec les ouvertures, le classeur tient
 * 15 822 075 802,00 F, soit 187 lignes. Côté recettes, sur 81 imputations listées (57 chiffrées dont
 * 151003 à 0 F, 24 vides, 140004 et 140007 sans ligne 2026 non plus), 7 lignes sont écrites — 5 parce
 * que leur case est vide et que leur dotation 2026 diffère du classeur —, 72 sont conformes, 22
 * retombées : le volet retombe à 14 781 073 213,00 F. L'écart de 1 041 002 589,00 F en faveur des
 * dépenses est celui des deux documents ; il est imprimé et non corrigé — tenir l'équilibre est une
 * saisie de prévisions de recettes à l'écran, pas un effet de bord d'un seed.
 *
 * Côté dépenses, 231304 (fusion du 03/12) est vide au document et sa dotation 2026 est à 0 F : retombée,
 * donc laissée à 0 F. Côté recettes, 140003 est la seule ligne du classeur que le document ne liste pas :
 * laissée telle quelle, nommée à l'impression. 140004 et 140007, vides au document et sans ligne 2026,
 * sont nommées sans être écrites.
 *
 * Lancement (production, APRÈS la recopie 2026 → 2027) :
 *   DB_DATABASE=kit_budget php artisan db:seed --class=ReconductionExercice2027Seeder
 *   DB_DATABASE=kit_budget php artisan db:seed --class=Previsions2027ClasseurSeeder
 */
class Previsions2027ClasseurSeeder extends Seeder
{
    public int $annee = 2027;

    public int $anneeSource = 2026;

/**
 * Feuille « Dépenses », colonne « Prévisions 2027 » (colonne K) de
 * `COLLECTIF_2026_CB-2026-004_20261130_193200(1).xlsx` — 187 imputations, dont 154 chiffrées
 * (34 arbitrées à 0 F) et 33 vides, total 15 353 595 802,00 F.
 * `null` = la case est vide AU DOCUMENT : ce n'est pas un zéro, la ligne retombe sur sa dotation 2026.
 * Les 14 imputations du personnel (661000, 662001→662260, 664200) sont chiffrées, chacune à sa dotation
 * 2026 × 1,29098 arrondie au franc — sauf 662260, 1 000 000 F sous son indexation. 669600 est tenu à
 * 369 814 025 F.
 * Les 31 codes ci-dessous sont chiffrés au document SANS ligne au classeur : ils sont listés ici pour
 * le porter, et ouverts par CREATIONS_DEPENSE.
 */
    // colonne K du fichier
    private const PREVISIONS_DEPENSES = [
        '171400' => 350000000,  // Dettes bancaires
        '211100' => 5000000,  // Immatriculation du domaine foncier HGY
        '211102' => 10000000,  // Etudes des projets de marchés et maturation
        '211103' => 35000000,  // Maitrise d'oeuvres
        '211106' => 5000000,  // Inventaire général de base
        '231300' => 1000000000,  // Construction d'un bâtiment (R+4) pour  HGY
        '231301' => null,  // Construction de deux salles mortuaires de 250 places chacune
        '231302' => 100000000,  // Peinture sur les bâtiments de l'HGY
        '231303' => null,  // Mise à niveau des tableaux électriques
        '231304' => null,  // Réfection du bâtiment VVIP (Haut-standing)/Bâtiment VIP(CIBA)
        '241210' => 120000000,  // Réfection des résidences et des bureaux de l'HGY (réhabilitation)
        '241211' => null,  // Réaménagement et rénovation des urgences
        '241213' => null,  // Réamenagement et rénovation de la pédiatrie
        '241214' => null,  // Rénovation du haut standing
        '241215' => null,  // Réaménagement d'un entrepôt et aménagement de la laverie
        '241216' => 0,  // Acquisition des équipements d'ORL
        '241217' => 400000000,  // Acquisition des équipements d'ophtalmologie
        '241218' => null,  // Réaménagement Centrale d'oxygène
        '241219' => null,  // Réaménagement Parking extérieur
        '241220' => 25000000,  // Réaménagement et acquisition d'autres équipements
        '241221' => 50000000,  // Climatisation des salles de soins et des services
        '241222' => 15000000,  // Mise à niveau de l'éclairage à l'HGY
        '241223' => 40000000,  // Réhabilitation de la buanderie (équipements dédiés à la couture)
        '241224' => null,  // Réfection de la salle de conférences et salle des réunions de la DG de l'HGY
        '241225' => 60000000,  // Réfection chambres mortuaires (ancienne morgue)
        '241226' => null,  // Réhabilitation du service des consultation externe
        '241227' => 25000000,  // Extension de la vidéo surveillance
        '241228' => 10000000,  // Rénovation des éléments de sécurité incendie (extincteurs)
        '241229' => 0,  // Extension, délocalisation et équipements de Physiothérapie
        '241230' => null,  // Réaménagent de la réanimation
        '241231' => 0,  // Aménagement et équipement d'un gymnase
        '241232' => null,  // Aménagement entrée principale HGY
        '241233' => 50000000,  // Réhabilitation des voies et réseaux interne (plomberie et réhabilitation des …
        '243100' => null,  // Acquisition du matériel roulant
        '244390' => null,  // Acquisition des talkie-walkie
        '244391' => null,  // Acquisition Scooter et tricycles
        '244392' => 10000000,  // Acquisition du matériel et produits d'entretien
        '244393' => 150000000,  // Acquisition équipements et matériels informatique
        '244394' => 250000000,  // Acquisition d'un logiciel informatique
        '244395' => 75000000,  // Materiel de mobilier de bureau
        '244396' => null,  // Acquisition de générateurs de dialyse et salles d'eau
        '244397' => null,  // Acquisition d'un incinérateur
        '244398' => null,  // Matériel du Bloc Opératoire (microscope opératoire, tables opératoires et bis…
        '244399' => 50000000,  // Matériel des Soins Intensifs
        '244400' => null,  // Acquisition appareil de levage (ascenseurs)
        '244401' => null,  // Equipements de Buanderie et acquisition du materiel de couture
        '244402' => 30000000,  // Equipement de stérilisation
        '244403' => 100000000,  // Matériel d'Hospitalisation et des soins
        '244404' => 200000000,  // Autres acquisitions d'équipements médicaux (équipements Stomatologie)
        '244405' => null,  // Réhabilitation et installation des équipements de la cuisine
        '244406' => null,  // Extension, délocalisation et équipement de physiothérapie
        '244407' => null,  // Acquisition d'un scanner
        '244408' => null,  // Acquisition d'un nouveau scanner
        '244409' => 50000000,  // Immobilisations corporelles et autres aménagement (équipement électriques, gr…
        '244410' => 0,  // Acquisition des équipements médicaux de pointe
        '244411' => 400000000,  // Acquisition du matériel médical
        '244412' => 0,  // Acquisition d'appareil de robotique
        '244413' => 50000000,  // Acquisition des couveuses mobiles
        '244414' => 10000000,  // Confection de 5000 draps
        '244415' => 135000000,  // Fourniture et instllation des équipements de Neurochirurgie
        '601300' => 200000000,  // Fournitures de bureau
        '601301' => 15855350,  // Documentation et Bibliothèque
        '601500' => 150000000,  // Fournitures Informatiques
        '601501' => 12000000,  // Produits de lessive, de Nettoyage et d'entretien
        '601502' => 50000000,  // Hygiène et assainissement
        '601701' => 10100000,  // Frais d'acquisition des kits, intrants, produits et consommables médicaux et …
        '601800' => 0,  // Acquisition des kits pour les maladies non transmissibles
        '601801' => 0,  // Achats de consommables et matériels médicaux de dépistage
        '601805' => 0,  // Acquisition des produits et consommables de prévention des maladies émergente…
        '601806' => 0,  // Acquisition des intrants et consommables pour la fabrication des solutions hy…
        '601810' => 0,  // Acquisition des kits pour les maladies transmissibles
        '601900' => null,  // Autres produits et petit matériel
        '605090' => 35000000,  // Eau
        '605190' => 200000000,  // Electricité
        '605300' => null,  // Gaz butane
        '605500' => 50000000,  // Gasoil
        '605600' => 60000000,  // Carburants et lubrifiants
        '606040' => 30300000,  // Frais d'impression documents
        '606100' => 3700000,  // Frais d'acquisition, de production et de diffusion des supports de communicat…
        '606102' => 0,  // Édition, impression et diffusion du guide local d'antibiothérapie.
        '606103' => 0,  // Acquisition des supports de communication pour les maladies transmissibles
        '606502' => 0,  // Supports et fournitures pour les audits trimestriels d'observance de l'hygièn…
        '606503' => 0,  // Production et édition des rapports semestriels de résistance bactérienne du l…
        '606600' => 500000000,  // Traitement du Cancer (médicaments anticancéreux)
        '606601' => 40000000,  // Prise en charge des patients
        '606602' => null,  // Produits médicaux consommés
        '606603' => null,  // Fourniture de cardiologie interventionnelle
        '606604' => null,  // Prise en charge en chirurgie cardiaque
        '606605' => 20000000,  // Fournitures Anatomopathologie
        '606606' => 300000000,  // Fournitures de Laboratoire et modernisation salle bactérie
        '606607' => 15000000,  // Fourniture de fluides médicaux
        '606608' => 380000000,  // Denrées alimentaires, fournitures cuisine
        '606609' => 10000000,  // Médecine du travail
        '606610' => 70000000,  // Fourniture de Radiologie
        '606611' => 1300000000,  // Consommables de Dialyse
        '606612' => 25000000,  // Maitrise d'oeuvres hémodialyse
        '606613' => 10000000,  // Transplantation rénale-soins et médicaments
        '606614' => 200000000,  // Autres matières et fournitures imprévues
        '606615' => 60000000,  // Pieces de rechange et accessoires
        '606616' => 20000000,  // Habillement (lit, personnel et bloc opératoire)
        '610301' => 1000000000,  // Achat Produit pharmaceutiques
        '611040' => 10000000,  // Autres frais de transport (Fret, droits de douanes...)
        '611101' => 7000000,  // Transport du personnel
        '611200' => 0,  // Fournitures et prestations de service pour édition, impression et distributio…
        '611690' => 10000000,  // Frais de mission
        '613200' => 15000000,  // Honoraires et frais d'actes et contentieux
        '614300' => 5000000,  // Entretien des voies et réseau internes
        '614301' => 10000000,  // Mise en Conformité des plaques d'orientation au bilinguisme
        '614302' => null,  // Entretien des terrains et espaces verts
        '614700' => 150000000,  // Maintenance Plateau Technique d'imagerie et autres équipements
        '614701' => 40000000,  // Maintenance des appareils de levage de l'HGY
        '614702' => 115000000,  // Maintenance équipements d'Hémodialyse et des autres appareils
        '617100' => 150000000,  // Fêtes et cérémonies
        '617200' => 0,  // Frais d'études, de recherches et de prestations intellectuelles
        '617300' => 0,  // Frais de colloques, séminaires et conférences (Organiser des activités de pro…
        '617305' => 0,  // Frais de colloques, séminaires et conférences (réunions trimestrielles du com…
        '617306' => 0,  // Frais de colloques, séminaires et conférences (ateliers d'élaboration et de v…
        '617308' => 0,  // Ateliers d'élaboration des protocoles de gestion des déchets
        '617314' => 0,  // Frais de communication, de promotion de la santé et d'organisation des activi…
        '617315' => 18250000,  // Organisation des journées scientifiques annuelles de l'HGY
        '617902' => 0,  // Autres frais de relations publiques et de communication (Éditer et imprimer q…
        '617903' => 0,  // Autres frais de relations publiques et de communication (organisation des cam…
        '617904' => 0,  // Autres frais de relations publiques et de communication (accompagner le fonct…
        '618202' => 0,  // Organisation de séminaires, colloques, conférences, comités et groupes de tra…
        '619000' => 40000000,  // Frais de postes et Télécommunications
        '619001' => 5000000,  // Communication hospitalière
        '619010' => 125000000,  // Remises et cas sociaux-indigences
        '619011' => 600000,  // Frais de tenue de compte (banque)
        '619030' => 500000,  // Frais de location véhicules
        '619051' => 3000000,  // Honoraire traducteur bilingue
        '619080' => 3000000,  // Annonces légales
        '619120' => 12000000,  // Entretien des constructions
        '619130' => 12000000,  // Entretien du matériel de transport
        '619140' => 10000000,  // Entretien du matériel, équipements et mobiliers
        '619300' => 10000000,  // Frais de gardiennage (materiel de sécurité)
        '633100' => 0,  // Frais de formation et de perfectionnement du personnel (prévention, dépistage…
        '633101' => 0,  // Frais de formation et de perfectionnement du personnel (renforcement des capa…
        '633103' => 0,  // Frais de formation et de perfectionnement du personnel (organisation des simu…
        '633104' => 0,  // Frais de formation et de perfectionnement du personnel (fAtelier sur les mesu…
        '633105' => 0,  // Frais de formation et de perfectionnement du personnel (Atelier sur les mesur…
        '633106' => 0,  // Frais de formation et de renforcement des capacités du personnel en préventio…
        '638100' => 0,  // Frais de transport et de logistique des équipes de terrain pour les activités…
        '638101' => 0,  // Frais de mission et de tournée à l'intérieur (transport et logistique des équ…
        '641400' => 80000000,  // Frais de Session du Conseil d'Administration
        '641402' => 30000000,  // Frais de gestions des Comités et des Commissions
        '641403' => 10000000,  // Droits de régulations MP et LC (0,50%)
        '641404' => 10000000,  // Assurances materiel de transport
        '641405' => 5000000,  // Frais de colloques et séminaires
        '641406' => 10000000,  // Autres dons
        '641408' => 23800000,  // Frais d'etude et Recherche Médicales
        '641409' => 400000000,  // Dette commerciale (dette antérieure)
        '641900' => 15000000,  // Autres pertes diverses (personnels 75%)
        '641901' => 5000000,  // Autres pertes diverses (Evadés)
        '641902' => 20000000,  // Autres pertes diverses (Remises, gratuités)
        '641903' => 100000000,  // Dette fiscale
        '642100' => 6000000,  // Frais d'activités sportives internes
        '642102' => 2000000,  // Lutte contre la corruption
        '642103' => 600000000,  // Convention pour l'acquisition d'un angiographe
        '642500' => 60000000,  // Frais de gestion de la Commission de passation des Marchés
        '661000' => 1331000000,  // Salaires de base
        '662001' => 66981704,  // Prime de prestations de soins
        '662003' => 186639059,  // Prime d'ancieneté
        '662004' => 223362714,  // Prime de garde
        '662005' => 273345259,  // Prime de non-logement
        '662006' => 36169609,  // Prime de Technicité
        '662007' => 15369113,  // Indemnité de Caisse
        '662008' => 244088449,  // Indemnité de Transport
        '662009' => 35018339,  // Indemnité entretien de véhicules
        '662010' => 7192604,  // Indemnité de représentation
        '662011' => 35618128,  // Indemnité de sujétion
        '662012' => 94733564,  // Autres Indemnités diverses
        '662260' => 168571726,  // Prime d'astreinte et Santé Publique
        '664200' => 370686159,  // Caisse Nationale de Prévoyance Sociale
        '666300' => 3000000,  // Frais funéraires
        '669100' => 10000000,  // Gratifications
        '669600' => 369814025,  // Prime de rendement
        '669700' => 25000000,  // Indemnités pour travaux spéciaux
        '669701' => 30000000,  // Autres frais de personnel (bonne séparation)
        '669702' => 0,  // Prime de Panier
        '669703' => 20000000,  // Prime et Bonifications
        '669704' => 5000000,  // Prime sur les prescriptions
        '669705' => 1024000000,  // Prime quotes parts pour tous
        '669706' => 35000000,  // Gratifications personnels d'hémodialyse (CSU)
        '669707' => 32900000,  // Frais de stage, de formation et coopération
        '679100' => null,  // Intérêts sur découverts bancaires
        '679101' => 5000000,  // Intérêts sur emprunts a LMT
        '679102' => null,  // Autres frais financiers
    ];

/**
 * Imputations chiffrées au document et vivantes dans la nomenclature 2027, mais sans ligne au classeur 2027 : 31 codes, total 32,050,000 F. Ouvrir est la décision du 03/12 — « les lignes ajoutées, ces lignes
 * aussi ». Une imputation absente de la nomenclature de l'exercice n'est pas ouverte : elle est nommée.
 */
    // code => montant 2027 du document
    private const CREATIONS_DEPENSE = [
        '601701' => 10100000,  // Frais d'acquisition des kits, intrants, produits et consommables médicaux et …
        '601800' => 0,  // Acquisition des kits pour les maladies non transmissibles
        '601801' => 0,  // Achats de consommables et matériels médicaux de dépistage
        '601805' => 0,  // Acquisition des produits et consommables de prévention des maladies émergente…
        '601806' => 0,  // Acquisition des intrants et consommables pour la fabrication des solutions hy…
        '601810' => 0,  // Acquisition des kits pour les maladies transmissibles
        '606100' => 3700000,  // Frais d'acquisition, de production et de diffusion des supports de communicat…
        '606102' => 0,  // Édition, impression et diffusion du guide local d'antibiothérapie.
        '606103' => 0,  // Acquisition des supports de communication pour les maladies transmissibles
        '606502' => 0,  // Supports et fournitures pour les audits trimestriels d'observance de l'hygièn…
        '606503' => 0,  // Production et édition des rapports semestriels de résistance bactérienne du l…
        '611200' => 0,  // Fournitures et prestations de service pour édition, impression et distributio…
        '617200' => 0,  // Frais d'études, de recherches et de prestations intellectuelles
        '617300' => 0,  // Frais de colloques, séminaires et conférences (Organiser des activités de pro…
        '617305' => 0,  // Frais de colloques, séminaires et conférences (réunions trimestrielles du com…
        '617306' => 0,  // Frais de colloques, séminaires et conférences (ateliers d'élaboration et de v…
        '617308' => 0,  // Ateliers d'élaboration des protocoles de gestion des déchets
        '617314' => 0,  // Frais de communication, de promotion de la santé et d'organisation des activi…
        '617315' => 18250000,  // Organisation des journées scientifiques annuelles de l'HGY
        '617902' => 0,  // Autres frais de relations publiques et de communication (Éditer et imprimer q…
        '617903' => 0,  // Autres frais de relations publiques et de communication (organisation des cam…
        '617904' => 0,  // Autres frais de relations publiques et de communication (accompagner le fonct…
        '618202' => 0,  // Organisation de séminaires, colloques, conférences, comités et groupes de tra…
        '633100' => 0,  // Frais de formation et de perfectionnement du personnel (prévention, dépistage…
        '633101' => 0,  // Frais de formation et de perfectionnement du personnel (renforcement des capa…
        '633103' => 0,  // Frais de formation et de perfectionnement du personnel (organisation des simu…
        '633104' => 0,  // Frais de formation et de perfectionnement du personnel (fAtelier sur les mesu…
        '633105' => 0,  // Frais de formation et de perfectionnement du personnel (Atelier sur les mesur…
        '633106' => 0,  // Frais de formation et de renforcement des capacités du personnel en préventio…
        '638100' => 0,  // Frais de transport et de logistique des équipes de terrain pour les activités…
        '638101' => 0,  // Frais de mission et de tournée à l'intérieur (transport et logistique des équ…
    ];

/**
 * Feuille « RECETTES », colonne I « Prévisions 2027 » de
 * `COLLECTIF_2026_2025-2027_CB-2026-004_20261205_181449.xlsx` — 86 lignes pour 85 imputations distinctes
 * (voir `731207`), dont 80 chiffrées — 25 d'entre elles à 0 F — et 6 vides ; somme des lignes
 * 13 454 563 811,00 F.
 * Deux singularités du document sont écrites telles quelles :
 *   - `731207` tient DEUX lignes : r114 vide, r115 à 658 665 036 F. Une clé ne peut paraître qu'une fois
 *     dans le tableau — la case chiffrée fait foi, la vide est ignorée.
 *   - `731206` est stocké en TEXTE ('900 000 000') et non en nombre. La lecture normalise les espaces
 *     insécables ; sans ça la ligne retomberait sur sa dotation 2026 au lieu de recevoir son chiffre.
 * Le TOTAL GÉNÉRAL imprimé (r135) est 13 981 073 213,00 F, soit 526 509 402,00 F de plus que la somme des
 * lignes : 67 000 000,00 F sur le bloc « recettes propres » (r71) et 459 509 402,00 F sur le bloc
 * « dotations » (r129). La cause est que les sous-totaux sont tapés à la main et se contredisent
 * eux-mêmes — r22 +11 000 000, r66 +426 000 000, r116 −258 665 036, r123 +61 185 000,
 * r128 +656 989 438, et r70 laissé vide alors que ses deux lignes font 770 000 000,00 F. C'est la
 * colonne, ligne à ligne, qui fait foi.
 * `null` = la case est vide AU DOCUMENT : ce n'est pas un zéro, la ligne retombe sur sa dotation
 * 2026. Libellés du document, à titre de rapprochement seulement.
 */
    private const PREVISIONS_RECETTES = [
        '112000' => 0,  // Fonds de réserve au fonctionnement
        '701000' => 1200000000,  // Ventes des produits pharmaceutiques
        '722200' => 100000000,  // Produits hospitalisation VVIP (Haut Standing)
        '722201' => 50000000,  // Produits hospitalisation VIP (CIBA)
        '722300' => 0,  // Produits de restauration (Self Service)
        '722400' => 7000000,  // Produits d'Ambulances
        '722500' => 700000000,  // Produits de Thanatopraxie
        '722502' => 10000000,  // Produits de crémation
        '723100' => 800000000,  // Produits de Laboratoire
        '723101' => 350000000,  // Produits de Cardiologie
        '723102' => 125000000,  // Produits de gastro entérologie
        '723103' => null,  // Produits cartes patients perdues
        '723104' => 3000000,  // Produits de psychiatrie
        '723105' => 40000000,  // Produits d'endocrinologie
        '723106' => 50000000,  // Produits de maladies infectieuses
        '723107' => 15000000,  // Produits de rhumatologie
        '723108' => 15000000,  // Produits de Pneumologie
        '723109' => 10000000,  // Produits de dermatologie
        '723110' => 20000000,  // Produits de Radiologie Interventionnelle
        '723111' => 1300000000,  // Produits d'imagerie
        '723112' => 60000000,  // Produits de Chirurgie Cardiaque
        '723114' => null,  // Produits de Chirurgie Cardiaque: convention avec SHISSONG
        '723115' => 50000000,  // Produits d'Urologie
        '723116' => 50000000,  // Produits d'Ophtalmologie
        '723117' => 200000000,  // Produits des Urgences
        '723118' => 55000000,  // Produits d'ORL
        '723119' => 40000000,  // Produits de Physiothérapie
        '723120' => 100000000,  // Produits de Neurochirurgie
        '723121' => 100000000,  // Produits d'Orthopédie et Traumatologie
        '723122' => 175000000,  // Produits de Chirurgie Générale et Viscérale
        '723123' => 45000000,  // Produits d'Anatomo-pathologie
        '723124' => 75000000,  // Produits de Pédiatrie et néonatalogie
        '723125' => 170000000,  // Produits de Médecine Générale
        '723127' => 10000000,  // Produits de Néphrologie
        '723128' => 150000000,  // Produits d'Oncologie
        '723129' => 50000000,  // Produits du Programme CAFIP
        '723130' => 0,  // Produits de Radiothérapie
        '723131' => 30000000,  // Produits de Stomatologie
        '723132' => 120000000,  // Produits d'Anesthésie
        '723133' => 175000000,  // Produits de Réanimation
        '723134' => 100000000,  // Produits de Gynécologie-Obstétrique
        '723136' => 70000000,  // Produits de Neurologie
        '723137' => 40000000,  // Produits de Transplantation rénale
        '723138' => 20000000,  // Produits issus des carnets et dossiers médicaux
        '723900' => 8000000,  // Produits de formation et de recherche
        '723901' => 10000000,  // Produits de Stérilisation
        '723902' => null,  // Soins à domicile
        '723903' => 10000000,  // Produits d'hémathologie
        '723904' => 200000000,  // Produits des actes infirmiers
        '723905' => 5000000,  // Produits de médecine légale
        '724100' => 20000000,  // Produits loyers — inconnu de toute nomenclature, nommé sans ligne
        '724500' => 750000000,  // Produits hotel sanitaire — inconnu de toute nomenclature, nommé sans ligne
        '123901' => 0,  // Produits de Stérilisation (rubrique reprise du bloc 723)
        '140001' => 0,  // Subvention Spéciale (paiement arriérés acquisition de générateurs de dia
        '140002' => 0,  // Subvention Spéciale pour construction d'un forage à l'HGY (MINEPAT)
        '140003' => 0,  // Subvention spéciale MINSANTE
        '140004' => 0,  // Subvention Spéciale MINEPAT pour acquisition ascenseur
        '140005' => 0,  // Subvention spéciale MINSANTE pour aménagement et réfection des bâtiment
        '140006' => 0,  // Subvention spéciale MINSANTE pour l'acquisition des équipements de Chiru
        '140007' => 0,  // Subvention spéciale MINFI (l'acquisition des ascenseurs)
        '140008' => 0,  // Subvention Spéciale MINEPAT pour acquisition d'un microscope opératoire
        '140009' => 0,  // Subvention spéciale MINSANTE pour acquisition ascenseur
        '140010' => 0,  // Subvention spéciale MINFI (acquisition des générateurs d'hémodialyse)
        '140011' => 0,  // SUBVENTION SPECIALE MINFI (ACQUISITION DES NOUVEAUX EQUIPEMENTS DE STOMO
        '140012' => 0,  // Subvention speciale MINFI (Renouvellement des equipements de dialyse)
        '140013' => 182898775,  // Subvention spéciale MINEPAT pour aquisition des équipements médicaux
        '143110' => 130000000,  // Dons et legs destinés à l'investissement
        '143111' => 0,  // Don matériel de Chirurgie cardiaque
        '151001' => 0,  // Emprunt à LMT auprès de Atlantique Bank Cameroon
        '151002' => 0,  // Emprunt à MT auprès d'Union Bank of Cameroon
        '151003' => 0,  // Emprunt bancaire
        '731200' => 3000000000,  // Subvention de fonctionnement versés par l'Etat
        '731201' => 0,  // Subvention MINFI pour la transplantation rénale
        '731202' => 0,  // Subvention MINFI pour la prise en charge de la dette relative aux impayé
        '731203' => 500000000,  // Subvention de Chimiothérapie (MINFI)
        '731204' => 0,  // Subvention de Radiothérapie (MINSANTE)
        '731205' => 0,  // Subvention spéciale MINSANTE pour la réparation et mise en fonctionnemen
        '731206' => 900000000,  // Subvention de Dialyse — case stockée en TEXTE au document
        '731207' => 658665036,  // Subvention speciale de l'etat pour l'ophtalmologie — ligne r115, r114 vide
        '749001' => 50000000,  // Dons legs reçus destinés au fonctionnement
        '749002' => null,  // Dons et legs reçus de l'ONG MAX FUNDATION
        '749005' => 350000000,  // Créances à recouvrer (Tiers payant et autres)
        '749006' => null,  // Créances a recouvrer (Prise en charge médicale de M. Jean Paul AKONO)
        '779001' => null,  // Report Pharmacie
        '779002' => 0,  // Report bancaire (Trésor)
    ];

    public function run(): void
    {
        $exercice = $this->exercice($this->annee);
        $reference = $this->exercice($this->anneeSource);

        $obstacles = $this->préalable($exercice, $reference);
        if ($obstacles !== []) {
            throw new RuntimeException(
                "Prévisions {$exercice->annee} non portées — " . count($obstacles)
                . " obstacle(s) nommé(s), aucune ligne écrite :\n  • " . implode("\n  • ", $obstacles)
            );
        }

        $ouvertes = $this->ouvrirLignes($exercice);

        $bilans = [];
        foreach (['depense', 'recette'] as $type) {
            $bilans[$type] = $this->porter(
                $type,
                $this->classeur($exercice, $type),
                $this->classeur($reference, $type)
            );
        }

        $this->direBilan($exercice, $bilans, $ouvertes);
    }

    /**
     * Ouvre les imputations que `CREATIONS_DEPENSE` chiffre et que le classeur ne liste pas.
     *
     * Deux temps, comme pour `préalable()` : la nomenclature de l'exercice est résolue pour TOUS les codes
     * avant la première sauvegarde. Un code sans imputation 2027, une imputation en corbeille ou deux
     * imputations du même code refusent toute la passe — ouvrir dix lignes et échouer à la onzième laisse
     * un classeur augmenté malgré lui, et la relance ne le démonte pas.
     *
     * Une ligne déjà ouverte n'est pas un obstacle : c'est le signe que la passe est déjà passée, et elle
     * est épargnée — `porter()` vérifiera son montant.
     *
     * @return array{ouvertes: list<string>, déjà: list<string>, montant: float}
     */
    private function ouvrirLignes(Exercice $exercice): array
    {
        $classeur = $this->classeur($exercice, 'depense');
        $lignes = $this->lignesParCode($classeur->id, 'depense');

        $bilan = ['ouvertes' => [], 'déjà' => [], 'montant' => 0.0];
        $obstacles = [];
        $àouvrir = [];

        foreach (self::CREATIONS_DEPENSE as $code => $montant) {
            if (isset($lignes[$code])) {
                $bilan['déjà'][] = $code;
                continue;
            }

            $imputations = NomenclatureBudgetaire::withoutGlobalScopes()
                ->withTrashed()
                ->where('exercice_id', $exercice->id)
                ->whereRaw('trim(code) = ?', [$code])
                ->get();

            $vivantes = $imputations->reject->trashed();

            if ($imputations->isEmpty()) {
                $obstacles[] = "$code : aucune imputation {$exercice->annee} dans la nomenclature — le"
                    . ' document chiffre une imputation que l\'exercice ne connaît pas.';
                continue;
            }

            if ($vivantes->isEmpty()) {
                $obstacles[] = "$code : imputation {$exercice->annee} n°{$imputations->first()->id} en"
                    . ' corbeille — rouvrir la nomenclature est une décision d\'écran.';
                continue;
            }

            if ($vivantes->count() > 1) {
                $obstacles[] = "$code : " . $vivantes->count() . " imputations {$exercice->annee} vivantes pour ce"
                    . ' code (' . $vivantes->pluck('id')->implode(', ') . ') : laquelle ouvrir est une'
                    . ' décision, pas un tri.';
                continue;
            }

            $àouvrir[$code] = [$vivantes->first()->id, (float) $montant];
        }

        if ($obstacles !== []) {
            throw new RuntimeException(
                "Aucune ligne ouverte, aucun montant porté — " . count($obstacles)
                . " imputation(s) du document impossible(s) à ouvrir :\n  • " . implode("\n  • ", $obstacles)
            );
        }

        foreach ($àouvrir as $code => [$nomenclatureId, $montant]) {
            LigneBudgetaire::create([
                'budget_id' => $classeur->id,
                'nomenclature_id' => $nomenclatureId,
                'budget_initial' => $montant,
                'observations' => "Ouverte d'après COLLECTIF_2026_2025-2027_CB-2026-004_20261205_181449"
                    . " (feuille DEPENSES, colonne I"
                    . " « Prévisions {$exercice->annee} ») — le classeur {$exercice->annee} ne la listait pas.",
            ]);

            $bilan['ouvertes'][] = "$code : " . number_format($montant, 0, ',', ' ') . ' F';
            $bilan['montant'] += $montant;
        }

        $classeur->recalculerTotaux();

        return $bilan;
    }

    /**
     * Tout ce qui ferait écrire la passe à côté est écarté AVANT la première sauvegarde : la moitié des
     * prévisions portée et l'autre refusée ne se relit pas.
     *
     * @return list<string>
     */
    private function préalable(Exercice $exercice, Exercice $reference): array
    {
        $obstacles = [];

        foreach (['depense', 'recette'] as $type) {
            $config = $this->config($type);

            foreach ([[$exercice, 'cible', 'écrire'], [$reference, 'source', 'écrire']] as [$ex, $role, $verbe]) {
                $classeurs = $config['classeur']::where('exercice_id', $ex->id)->orderBy('id')->get();

                if ($classeurs->isEmpty()) {
                    $obstacles[] = "pas de {$config['nom']} pour {$ex->annee} ($role) : rien à $verbe."
                        . ' La recopie ' . $reference->annee . ' → ' . $exercice->annee . ' pose le classeur cible.';

                    continue;
                }

                if ($classeurs->count() > 1) {
                    $obstacles[] = "{$config['nom']} de {$ex->annee} ($role) multiple ("
                        . $classeurs->pluck('code')->implode(', ') . ") : lequel $verbe est une décision, pas"
                        . ' un tri. Laissez-en un seul.';

                    continue;
                }

                // La cible seule est gardée : la source, elle, est justement close — on y lit une dotation.
                if ($role === 'cible' && ! $classeurs->first()->estModifiable()) {
                    $obstacles[] = "{$config['nom']} {$classeurs->first()->code} de {$ex->annee} n'est pas"
                        . ' modifiable (statut ' . $classeurs->first()->statut . ") : les prévisions se reprennent"
                        . " à l'écran ou par un collectif, pas par ce seed.";
                }
            }
        }

        return $obstacles;
    }

    /**
     * La passe d'un volet : décider chaque imputation que le document liste, écrire celles qui bougent.
     *
     * @return array{classeur:string,portees:int,conformes:int,retombees:int,marquees:list<string>,
     *               zeros:list<string>,sans_ligne:list<string>,sans_source:list<string>,
     *               hors_document:list<string>,ambigues:list<string>,avant:float,apres:float}
     */
    private function porter(string $type, Budget|PrevisionRecette $cible, Budget|PrevisionRecette $source): array
    {
        $config = $this->config($type);
        $colonne = $config['prev'];

        $dotations = $this->dotations($source, $type);
        $lignes = $this->lignesParCode($cible->id, $type);

        $bilan = [
            'classeur' => $cible->code . ' (statut ' . $cible->statut . ')',
            'portees' => 0, 'conformes' => 0, 'retombees' => 0, 'marquees' => [],
            'zeros' => [], 'sans_ligne' => [], 'sans_source' => [], 'hors_document' => [], 'ambigues' => [],
            'avant' => $this->total($lignes, $colonne), 'apres' => $this->total($lignes, $colonne),
        ];

        foreach ($config['payload'] as $code => $valeur) {
            $du_document = $valeur !== null;

            if (! $du_document && ! isset($dotations[$code])) {
                $bilan['sans_source'][] = "$code : case vide au document et aucune ligne $this->anneeSource"
                    . (isset($lignes[$code]) ? ', alors que la ligne ' . $this->annee . ' tient '
                        . number_format((float) $lignes[$code][0]->{$colonne}, 0, ',', ' ') . ' F' : '');
                continue;
            }

            $decide = $du_document ? 'le document' : "la dotation $this->anneeSource";
            $montant = round((float) ($du_document ? $valeur : $dotations[$code]), 2);

            if (! $du_document) {
                $bilan['retombees']++;
            } elseif ($montant === 0.0) {
                $bilan['zeros'][] = "$code : 0 F au document, la ligne $this->annee"
                    . (isset($lignes[$code]) ? ' tient '
                        . number_format((float) $lignes[$code][0]->{$colonne}, 0, ',', ' ') . ' F' : ' absente');
            }

            if (! isset($lignes[$code])) {
                $bilan['sans_ligne'][] = "$code : " . number_format($montant, 0, ',', ' ') . " F ($decide)";
                continue;
            }

            if (count($lignes[$code]) > 1) {
                $bilan['ambigues'][] = "$code (" . count($lignes[$code]) . ' lignes portant '
                    . number_format($montant, 0, ',', ' ') . ' F décidés)';
                continue;
            }

            $ligne = $lignes[$code][0];

            // #159 ①.5c — « chiffrée au document » qualifie la DÉCISION, pas seulement l'écriture : une
            // ligne déjà au montant du classeur est documentée elle aussi, et la concordance doit la
            // refuser sans la case « écraser ». Les dépenses seulement — les prévisions de recettes
            // restent manuelles par son arbitrage, et `lignes_previsions_recettes` n'a pas la colonne.
            if ($du_document && $type === 'depense' && ! $ligne->est_issue_document) {
                $ligne->est_issue_document = true;
                $bilan['marquees'][] = $code . ' à ' . number_format($montant, 0, ',', ' ') . ' F';
            }

            if (abs((float) $ligne->{$colonne} - $montant) < 0.005) {
                $bilan['conformes']++;

                // La marque seule se sauve SANS hook : `LigneBudgetaire::saving` recalcule
                // `budget_rectifie`, et le refaire sur une ligne dont seul le drapeau change ferait bouger
                // un montant que personne n'a décidé de bouger.
                if ($ligne->isDirty()) {
                    $ligne->saveQuietly();
                }

                continue;
            }

            $ligne->{$colonne} = $montant;
            $ligne->save();
            if ($type === 'recette') {
                $ligne->recalculerRectifie();
            }
            $bilan['portees']++;
        }

        foreach ($lignes as $code => $les) {
            if (! array_key_exists($code, $config['payload'])) {
                $bilan['hors_document'][] = "$code portant "
                    . number_format($this->total([$les], $colonne), 0, ',', ' ') . ' F';
            }
        }

        $cible->refresh();
        $cible->recalculerTotaux();
        $bilan['apres'] = $this->total($this->lignesParCode($cible->id, $type), $colonne);

        return $bilan;
    }

    /**
     * @param array<string, array> $bilans
     * @param array{ouvertes: list<string>, déjà: list<string>, montant: float} $ouvertes
     */
    private function direBilan(Exercice $exercice, array $bilans, array $ouvertes): void
    {
        if ($ouvertes['ouvertes'] !== []) {
            $this->say("Lignes ouvertes d'après le document — " . count($ouvertes['ouvertes'])
                . ' imputation(s) du classeur ' . $exercice->annee . ' pour '
                . number_format($ouvertes['montant'], 0, ',', ' ') . ' F :');
            foreach (array_slice($ouvertes['ouvertes'], 0, 12) as $d) {
                $this->say("     • $d");
            }
            if (count($ouvertes['ouvertes']) > 12) {
                $this->say('     • … et ' . (count($ouvertes['ouvertes']) - 12) . ' autre(s)');
            }
        } elseif ($ouvertes['déjà'] !== []) {
            $this->say('Lignes du document déjà ouvertes dans le classeur : ' . count($ouvertes['déjà'])
                . ' (' . implode(', ', $ouvertes['déjà']) . ') — aucune ligne ajoutée.');
        }

        foreach ($bilans as $type => $b) {
            $config = $this->config($type);
            $this->say("{$config['nom']} {$exercice->annee} — classeur {$b['classeur']} :");
            $this->say('  · ' . count($config['payload']) . " imputations listées au document,"
                . " {$b['portees']} portée(s), {$b['conformes']} déjà conforme(s),"
                . " {$b['retombees']} retombée(s) sur leur dotation $this->anneeSource");

            if ($b['marquees'] !== []) {
                $this->say('  · ' . count($b['marquees'])
                    . " ligne(s) marquée(s) « issue du document » — leur dotation est arbitrée à la main :"
                    . ' la concordance tâches → ligne la refuse sans la case « écraser » '
                    . '(commande `budget:marquer-lignes-document` pour les lignes déjà portées)');
            }
            $this->say('  · ' . number_format($b['avant'], 2, ',', ' ') . ' F → '
                . number_format($b['apres'], 2, ',', ' ') . ' F (écart '
                . ($b['apres'] >= $b['avant'] ? '+' : '−')
                . number_format(abs($b['apres'] - $b['avant']), 2, ',', ' ') . ' F)');

            foreach ([
                'zeros' => 'imputation(s) du document chiffrée(s) à 0 F — un arbitrage, pas une absence :',
                'sans_ligne' => "imputation(s) chiffrée(s) sans ligne dans {$b['classeur']} — aucune ligne n'est créée :",
                'sans_source' => "imputation(s) vide(s) au document et sans ligne $this->anneeSource — non touchées :",
                'hors_document' => "ligne(s) du classeur absente(s) du document — non touchée(s) :",
                'ambigues' => 'imputation(s) portant plusieurs lignes — non écrite(s) :',
            ] as $cle => $titre) {
                if ($b[$cle] === []) {
                    continue;
                }
                $this->say('  ⚠ ' . count($b[$cle]) . " $titre");
                foreach (array_slice($b[$cle], 0, 12) as $d) {
                    $this->say("     • $d");
                }
                if (count($b[$cle]) > 12) {
                    $this->say('     • … et ' . (count($b[$cle]) - 12) . ' autre(s)');
                }
            }
        }

        $ecart = $bilans['depense']['apres'] - $bilans['recette']['apres'];
        if (abs($ecart) > 0.005) {
            $this->say('');
            $this->say('  ⚠ Déséquilibre ' . $exercice->annee . ' : dépenses '
                . number_format($bilans['depense']['apres'], 2, ',', ' ') . ' F contre recettes '
                . number_format($bilans['recette']['apres'], 2, ',', ' ') . ' F, écart de '
                . number_format($ecart, 2, ',', ' ') . " F. C'est celui du document ; le rétablir est une"
                . " saisie de prévisions de recettes à l'écran.");
        }

        $this->say('');
        $this->say('✓ Prévisions ' . $exercice->annee . ' alignées sur le document — relance idempotente :'
            . ' ce qui est déjà porté est compté, pas réécrit.');
        $this->say('✓ php artisan view:clear (et optimize:clear si les caches sont posés) pour que les états relisent la base.');
    }

    /**
     * Colonnes de chaque volet : mêmes règles, tables et colonnes différentes.
     *
     * @return array{nom:string,classeur:class-string,ligne:class-string,cle:string,prev:string,reel:string,payload:array<string,int|float|null>}
     */
    /**
     * La colonne K d'un volet, telle qu'arbitrée au document (`null` = case vide, PAS un zéro).
     *
     * Publique pour que `budget:marquer-lignes-document` marque les lignes déjà portées sans dupliquer
     * la transcription du fichier : deux copies de 187 imputations est la façon la plus sûre de faire
     * diverger la règle et le chiffre.
     *
     * @return array<string, int|float|null>
     */
    public static function previsions(string $type): array
    {
        return $type === 'depense' ? self::PREVISIONS_DEPENSES : self::PREVISIONS_RECETTES;
    }

    private function config(string $type): array
    {
        return $type === 'depense'
            ? [
                'nom' => 'classeur de dépenses',
                'classeur' => Budget::class,
                'ligne' => LigneBudgetaire::class,
                'cle' => 'budget_id',
                'prev' => 'budget_initial',
                'reel' => 'getBudgetRectifieReel',
                'payload' => self::previsions('depense'),
            ]
            : [
                'nom' => 'prévision de recettes',
                'classeur' => PrevisionRecette::class,
                'ligne' => LignePrevisionRecette::class,
                'cle' => 'prevision_recette_id',
                'prev' => 'montant_prevu_initial',
                'reel' => 'getMontantRectifieReel',
                'payload' => self::previsions('recette'),
            ];
    }

    /**
     * Les lignes vivantes du classeur, indexées par CODE d'imputation.
     *
     * La clé est le code et non l'identifiant de nomenclature : les imputations sont portées exercice
     * par exercice, seul le code suit la ligne de 2026 à 2027. `trim()` est décisif — deux imputations
     * dont le code ne diffère que par un espace final ramènent à la même clé et tombent sous le refus
     * d'ambiguïté, au lieu d'en faire écrire une et oublier l'autre. L'imputation est lue `withTrashed()`
     * pour que la ligne en corbeille soit Nommée avec son code, pas masquée.
     *
     * @return array<string, list<LigneBudgetaire|LignePrevisionRecette>>
     */
    private function lignesParCode(int $classeurId, string $type): array
    {
        $config = $this->config($type);
        $parCode = [];

        foreach ($config['ligne']::withoutGlobalScopes()
            ->with(['nomenclature' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()])
            ->where($config['cle'], $classeurId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get() as $ligne) {
            $code = trim((string) ($ligne->nomenclature->code ?? $ligne->code_nomenclature ?? ''));
            if ($code === '') {
                continue;
            }
            $parCode[$code][] = $ligne;
        }

        return $parCode;
    }

    /**
     * La dotation finale $anneeSource par code : la valeur sur laquelle retombe une case vide du
     * document, c'est-à-dire ce que la recopie 2026 → 2027 a posé. Un code portant plusieurs lignes les
     * cumule — la décision est prise au total, et l'écriture refusée plus haut par la garde d'ambiguïté.
     *
     * @return array<string, float>
     */
    private function dotations(Budget|PrevisionRecette $source, string $type): array
    {
        $config = $this->config($type);
        $reel = $config['reel'];
        $dotations = [];

        foreach ($this->lignesParCode($source->id, $type) as $code => $les) {
            $dotations[$code] = round(array_sum(array_map(fn ($l) => $l->{$reel}(), $les)), 2);
        }

        return $dotations;
    }

    /** @param list<list<LigneBudgetaire|LignePrevisionRecette>> $lignes */
    private function total(array $lignes, string $colonne): float
    {
        $s = 0.0;
        foreach ($lignes as $les) {
            foreach ($les as $l) {
                $s += (float) $l->{$colonne};
            }
        }

        return round($s, 2);
    }

    private function exercice(int $annee): Exercice
    {
        $exercice = Exercice::where('annee', $annee)->first();

        if (! $exercice) {
            throw new RuntimeException("Aucun exercice $annee sur cette base : rien où porter ni sur quoi"
                . ' retomber. Créez-le en préparation, puis relancez ce seed.');
        }

        return $exercice;
    }

    /**
     * Le classeur unique de l'année. `préalable()` a déjà compté : cette garde protège l'appel direct,
     * et nomme le même obstacle sans compter sur son appelant.
     *
     * @return Budget|PrevisionRecette
     */
    private function classeur(Exercice $exercice, string $type)
    {
        $config = $this->config($type);
        $classeurs = $config['classeur']::where('exercice_id', $exercice->id)->orderBy('id')->get();

        if ($classeurs->count() !== 1) {
            throw new RuntimeException("{$config['nom']} de {$exercice->annee} non unique ("
                . $classeurs->count() . ' classeur(s)) : la passe refuse de deviner.');
        }

        return $classeurs->first();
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

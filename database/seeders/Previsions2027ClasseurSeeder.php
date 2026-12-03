<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use App\Models\LignePrevisionRecette;
use App\Models\PrevisionRecette;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Porte dans le classeur 2027 les PRÉVISIONS telles qu'elles figurent au classeur
 * `Budget Programme 2025-2027 HGY.xlsx`, pour les DEUX volets : colonne « Prévisions 2027 » de la
 * feuille Dépenses (K), colonne « Prévisions 2027 » de la feuille Recettes (J). C'est l'arbitrage du
 * 03/12 — « appliquer le fichier » — qui ÉCRASE le portage du collectif CB-2026-004 posé le 02/12.
 * C'est #99 étape 3c : 2c portait le collectif, cette passe porte le fichier, sur les deux volets.
 *
 * Trois règles commandent l'écriture :
 *   1. LE DOCUMENT PARLE, 2026 RETOMBE, SINON RIEN. Une imputation du document reçoit sa valeur 2027
 *      quand la case est chiffrée — y compris chiffrée à 0 F, un zéro est un arbitrage. Case vide ⇒
 *      dotation finale 2026, c'est-à-dire ce que la recopie a posé (`getBudgetRectifieReel()` /
 *      `getMontantRectifieReel()`, jamais le montant initial de 2026). Ni case ni dotation ⇒ la ligne
 *      est nommée et laissée telle quelle. Un code que le document ne liste pas n'est pas touché.
 *   2. ON ÉCRIT LA COLONNE DE SAISIE, JAMAIS LE RECTIFIÉ. Dépenses : `budget_initial`, que le crochet
 *      `saving` du modèle aligne seul sur la dotation réelle. Recettes : `montant_prevu_initial` PUIS
 *      `recalculerRectifie()` — le crochet `saving` des recettes n'aligne pas le rectifié, il ne calcule
 *      qu'écart et taux ; sans cet appel l'état afficherait l'ancienne prévision. Dans les deux cas le
 *      modèle refait ses douze mois, aucune valeur n'est calculée ici.
 *   3. UNE IMPUTATION SANS LIGNE EST NOMMÉE, JAMAIS CRÉÉE. Ouvrir une imputation est une décision d'écran.
 *
 * Mesuré sur kit_budget le 2026-12-03 (sonde lecture seule /tmp/probe_27d.php) : 155 codes côté
 * dépenses dont 135 chiffrés → 55 lignes à réécrire, dont 231300 que le collectif avait montée à
 * 1 000 000 000 F alors que le document la laisse vide et que 2026 la donne à 0 F. 81 codes côté
 * recettes dont 56 chiffrés → 1 ligne à réécrire (151003, ramenée de 1 500 000 000 F à 0 F). Les totaux
 * tombent à 15 524 083 775 F de dépenses contre 14 024 083 775 F de recettes : l'écart de
 * 1 500 000 000 F est celui du document, il est imprimé et non corrigé — tenir l'équilibre est une
 * saisie de prévisions de recettes, pas un effet de bord d'un seed.
 *
 * Le document ne dit rien de 231304 (fusion du 03/12, portée à 0 F sur le classeur 2027) ni de 140003 :
 * ces deux lignes sont laissées telles quelles et nommées à l'impression. 140004 et 140007, vides au
 * document et sans ligne 2026, sont nommées sans être écrites.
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
 * `Budget Programme 2025-2027 HGY.xlsx` — 155 imputations, dont 0 arbitrées à 0 F,
 * total 15 524 083 775,00 F.
 * `null` = la case est vide AU DOCUMENT : ce n'est pas un zéro, la ligne retombe sur sa dotation
 * 2026. Libellés du document, à titre de rapprochement seulement.
 */
    private const PREVISIONS_DEPENSES = [
        '171400' => 794575000,  // Dettes bancaire
        '211100' => 5000000,  // Immatriculation du domaine foncier HGY
        '211102' => 10000000,  // Etudes des projets de marchés et maturation
        '211103' => 35000000,  // Maitrise d'œuvres
        '211106' => 5000000,  // Inventaire général de base
        '231300' => null,  // Construction d'un bâtiment (R+2 avec sous-sol et maitrise 
        '231301' => null,  // Construction de deux salles mortuaires de 250 places chacu
        '231302' => 100000000,  // Peinture sur les bâtiments de l'HGY
        '231303' => null,  // Mise à niveau des tableaux électriques
        '241210' => 120000000,  // Réfection des résidences et des bureaux de l'HGY
        '241211' => null,  // Réamenagement et rénovation des urgences
        '241213' => 60000000,  // Réamenagement et rénovation de la pédiatrie
        '241214' => 60000000,  // Rénovation du haut standing
        '241215' => 85000000,  // Réamenagement d'un entrepôt et amenagement de la laverie
        '241216' => 75425000,  // Acquisition des équipements d'ORL
        '241217' => 45521757,  // Acquisition des équipements d'ophtalmologie
        '241218' => null,  // Réamenagement Centrale d'oxygène
        '241219' => 30000000,  // Réamenagement parking exterieur
        '241220' => 25000000,  // Réamenagement et acquisition d'autres équipements
        '241221' => 100000000,  // Climatisation des salles de soins et des services
        '241222' => 15000000,  // Mises à niveau de l'éclairage à l'HGY
        '241223' => 40000000,  // Réhabilitation de la buanderie (équipements dédiés à la co
        '241224' => 25000000,  // Réfection de la salle de conférences et salle des réunions
        '241225' => 60000000,  // Réfection chambres mortuaires (ancienne morgue)
        '241226' => 60000000,  // Réhabilitation du service des consultation externe
        '241227' => 25000000,  // Extension de la vidéo surveillance
        '241228' => 10000000,  // Rénovation des éléments de sécurité incendie (extincteurs)
        '241229' => 41000000,  // Extension, délocalisation et équipements de Physiothérapie
        '241230' => 60000000,  // Réamenagement de la Réanimation
        '241231' => 40000000,  // Aménagement et équipement d'un gymnase
        '241232' => 30000000,  // Aménagement entrée principale HGY
        '241233' => 40000000,  // Réhabilitation des voies et réseaux interne (plomberie et 
        '243100' => null,  // Acquisition du matériel roulant
        '244390' => 20000000,  // Acquisition des talkie walkie
        '244391' => 5000000,  // Acquisition Scooter et tricycles
        '244392' => 15000000,  // Acquisition du matériel et produits d'entretien
        '244393' => 139000000,  // Acquisition équipements et matériels informatiques
        '244394' => 40000000,  // Acquisition d'un logiciel informatique
        '244395' => 76520000,  // Matériel et mobilier de bureau
        '244396' => null,  // Acquisition de générateurs de dialyse et salles d'eau
        '244397' => null,  // Acquisition d'un incinérateur
        '244398' => null,  // Matériel du Bloc Opératoire (microscope opératoire, tables
        '244399' => 50000000,  // Matériel des Soins Intensifs
        '244400' => null,  // Acquisition appareil de levage (ascensseurs)
        '244401' => 18480000,  // Equipements de Buanderie et acquisition du matériel de cou
        '244402' => 30000000,  // Equipement de stérilisation
        '244403' => 100000000,  // Matériel d'Hospitalisation et des soins
        '244404' => 613478243,  // Autres acquisitions d'équipements médicaux (équipements St
        '244405' => null,  // Réhabilitation et installation des équipements de la cuisi
        '244406' => null,  // Extension, délocalisation et équipements de Physiothérapie
        '244407' => null,  // Acquisition d'un scanner
        '244408' => null,  // Acquisition d'un nouveau scanner
        '244409' => 5000000,  // Immobilisations corporelles et autres aménagements (équipe
        '244410' => 3898775,  // Acquisition des équipements médicaux de pointe
        '244411' => 400000000,  // Acquisition du matériel médical
        '244412' => 1500000000,  // Acquisition d'appareil de robotique
        '244413' => 50000000,  // Acquisition des couveuses mobiles
        '244414' => 30000000,  // Confection de 5 000 draps
        '244415' => 135000000,  // Fourniture et installation des équipements de chirurgie
        '601300' => 242591000,  // Fournitures de bureau
        '601301' => 15855350,  // Documentation et Bibliothèque
        '601500' => 141000000,  // Fournitures Informatiques
        '601501' => 138409000,  // Produits de lessive, de Nettoyage et d'entretien
        '601502' => 50000000,  // Hygiène et assainissement
        '601900' => null,  // Autres produits et petit matériel
        '605090' => 35000000,  // Eau
        '605190' => 213000000,  // Electricité
        '605300' => null,  // Gaz butane
        '605500' => 69945000,  // Gasoil
        '605600' => 60000000,  // Carburants et lubrifiants
        '606040' => 30000000,  // Frais d'impression documents
        '606600' => 500000000,  // Traitement du Cancer (médicaments anticancéreux)
        '606601' => 41185000,  // Prise en charges patients
        '606602' => null,  // Produits médicaux consommés
        '606603' => null,  // Fourniture de cardiologie interventionnelle
        '606604' => 5000000,  // Prise en charge en chirurgie cardiaque
        '606605' => 20000000,  // Fournitures Anatomopathologie
        '606606' => 341494093,  // Fournitures de Laboratoire et modernisation salle bactério
        '606607' => 15000000,  // Fournitures de fluides médicaux
        '606608' => 411505907,  // Denrées alimentaires, fournitures cuisine
        '606609' => 2000000,  // Medecine du travail
        '606610' => 70000000,  // Fourniture de Radiologie
        '606611' => 900000000,  // Consommables de dialyse
        '606612' => 25000000,  // Maitrise d'œuvres hémodialyse
        '606613' => 10000000,  // Transplantation rénale -soins et médicaments
        '606614' => 186909000,  // Autres matières et fournitures imprévues
        '606615' => 77664000,  // Pièces de rechange et accessoires
        '606616' => 20000000,  // Habillement (lit, personnel et bloc opératoire)
        '610301' => 1000000000,  // Achat Produits pharmaceutiques
        '611040' => 7364000,  // Autres frais de transport (Fret, droits de douanes ....)
        '611101' => 7000000,  // Transport du personnel
        '611690' => 10000000,  // Frais de mission
        '613200' => 12000000,  // Honoraires et frais d'actes et contentieux
        '614300' => 5000000,  // Entretien des voies et réseau internes
        '614301' => 1000000,  // Mise en conformité des plaques d'orientation au bilinguism
        '614302' => 10000000,  // Entretien des terrains et espaces verts
        '614700' => 155000000,  // Maintenance Plateau Technique d'Imagerie et autres équipem
        '614701' => 43144650,  // Maintenance des appareils de levage de l'HGY
        '614702' => 74500000,  // Maintenance équipements d'Hémodialyse et des autres appare
        '617100' => 150000000,  // Fêtes et cérémonies
        '619000' => 40000000,  // Frais de Postes et Télécommucations
        '619001' => 16000000,  // Communication hospitalière
        '619010' => 90000000,  // Remises et cas sociaux - indigences
        '619011' => 600000,  // Frais de tenue de compte (banque)
        '619030' => 500000,  // Frais de location véhicules
        '619051' => 3000000,  // Honoraire traducteur bilingue
        '619080' => 3000000,  // Annonces légales
        '619120' => 12000000,  // Entretien des constructions
        '619130' => 12000000,  // Entretien du matériel de transport
        '619140' => 4500000,  // Entretien du matériels, équipements et mobiliers
        '619300' => 10000000,  // Frais de gardiennage (materiel de securité)
        '641400' => 80000000,  // Frais de Session du Conseil d'Administation
        '641402' => 30000000,  // Frais de gestion des Comités et des Commissions
        '641403' => 4780000,  // Droits de régulation MP et LC (0,50%)
        '641404' => 6470000,  // Assurances matériel de transport
        '641405' => 11000000,  // Frais de colloques et séminaires
        '641406' => 13755000,  // Autres dons
        '641408' => 3000000,  // Frais d'étude et de Recherche Médicales
        '641409' => 323213659,  // Dette commerciale (dette antérieure)
        '641900' => 15000000,  // Autres pertes diverses (personnels 75%)
        '641901' => 5000000,  // Autres pertes diverses (Evadés)
        '641902' => 7972903,  // Autres pertes diverses (Remises, gratuités)
        '641903' => 36000000,  // Dette fiscale
        '642100' => 6000000,  // Frais d'activités sportives internes
        '642102' => 2000000,  // Lutte contre la corruption
        '642103' => 500000000,  // Convention pour l'acquisition d'un angiographe
        '642500' => 62275000,  // Frais de gestion de la Commission de passation des Marchés
        '661000' => 1031000000,  // Salaires de base
        '662001' => 51884400,  // Prime de prestations de soins
        '662003' => 144571653,  // Prime d'ancieneté
        '662004' => 173018000,  // Prime de garde
        '662005' => 211734757,  // Prime de non logement
        '662006' => 28017180,  // Prime de Technicité
        '662007' => 11905000,  // Indemnité de Caisse
        '662008' => 189072270,  // Indemnité de Transport
        '662009' => 27125400,  // Indemnité entretien de véhicules
        '662010' => 5571431,  // Indemnité de Représentation
        '662011' => 27590000,  // Indemnité de sujétion
        '662012' => 73381145,  // Autres Indemnités diverses
        '662260' => 131351202,  // Prime d'astreinte et Santé Publique
        '664200' => 287135560,  // Caisse Nationale de Prévoyance Sociale
        '666300' => 3000000,  // Frais funéraires
        '669100' => 30000000,  // Gratifications
        '669600' => 286460000,  // Prime de rendement
        '669700' => 25475000,  // Indemnités pour travaux spéciaux
        '669701' => 38000000,  // Autres frais de personnel (bonne séparation)
        '669702' => 20000000,  // Prime de Panier
        '669703' => 20394000,  // Prime et Bonifications
        '669704' => 2400000,  // Prime sur les prescriptions
        '669705' => 1024000000,  // Prime quotes parts pour tous
        '669706' => 35000000,  // Gratifications personnels d'hémodialyse (CSU)
        '669707' => 18464440,  // Frais de stage, de formation et coopération
        '679100' => null,  // Intérêts sur découverts bancaires
        '679101' => 5000000,  // Intérêts sur emprunts à LMT
        '679102' => null,  // Autres frais financiers
    ];

/**
 * Feuille « Recettes », colonne « Prévisions 2027 » (colonne J) de
 * `Budget Programme 2025-2027 HGY.xlsx` — 81 imputations, dont 1 arbitrées à 0 F,
 * total 11 500 000 000,00 F.
 * `null` = la case est vide AU DOCUMENT : ce n'est pas un zéro, la ligne retombe sur sa dotation
 * 2026. Libellés du document, à titre de rapprochement seulement.
 */
    private const PREVISIONS_RECETTES = [
        '112000' => null,  // Fonds de reserve au fonctionnement
        '140001' => null,  // Subvention Spéciale (paiement arriérés acquisition des gén
        '140002' => null,  // Subvention Spéciale pour construction d'un forage à l'HGY 
        '140004' => null,  // Subvention spéciale MINEPAT pour acquisition ascenseurs
        '140005' => null,  // Subvention spéciale MINSANTE pour aménagement et réfection
        '140006' => null,  // Subvention spéciale MINSANTE pour acquisition des équipeme
        '140007' => null,  // Subvention spéciale MINFI (acquisition des ascenseurs)
        '140008' => null,  // Subvention spéciale MINEPAT pour acquisition d'un microsco
        '140009' => null,  // Subvention spéciale MINSANTE pour acquisition ascenseur
        '140010' => null,  // Subvention spéciale MINFI (acquisition des générateurs d'h
        '140011' => null,  // Subvention spéciale MINFI (acquisition des nouveaux équipe
        '140012' => null,  // Subvention spéciale MINFI (renouvellement des équipements 
        '140013' => null,  // Subvention spéciale MINEPAT pour acquisition des équipemen
        '143110' => 130000000,  // Dons et legs destinés à l'Investissement
        '143111' => null,  // Don Matériel de Chirugie cardiaque
        '151001' => null,  // Emprunt à LMT auprès de Atlantique Bank Cameroon
        '151002' => null,  // Emprunt à MT auprès d'Union Bank of Cameroon
        '151003' => 0,  // Emprunt à LMT auprès de BGFI Bank
        '701000' => 1600000000,  // Ventes des produits pharmaceutiques
        '722200' => 100000000,  // Produits hospitalisation VVIP (Haut Standing)
        '722201' => 150000000,  // Produits hospitalisation VIP (CIBA)
        '722300' => 12000000,  // Produits de restauration (Self service)
        '722400' => 5000000,  // Produits d'Ambulances
        '722500' => 600000000,  // Produits de Thanatopraxie
        '722502' => 11000000,  // Produits de crémation
        '723100' => 1000000000,  // Produits de Laboratoire
        '723101' => 325000000,  // Produits de Cardiologie
        '723102' => 100000000,  // Produits de gastro entérologie
        '723103' => 500000,  // Produits cartes patients perdues
        '723104' => 3500000,  // Produits de psychiatrie
        '723105' => 25000000,  // Produits d'endocrinologie
        '723106' => 50000000,  // Produits de maladies infectieuses
        '723107' => 15000000,  // Produits de rhumatologie
        '723108' => 5000000,  // Produits de Pneumologie
        '723109' => 15000000,  // Produits de dermatologie
        '723110' => 20000000,  // Produits de Radiologie Interventionnelle
        '723111' => 1300000000,  // Produits d'Imagerie
        '723112' => 60000000,  // Produits de chirurgie cardiaque
        '723114' => 10000000,  // Produits de Chirurgie Cardique: convention avec SHISSONG
        '723115' => 40000000,  // Produits d'Urologie
        '723116' => 50000000,  // Produits d'Ophtalmologie
        '723117' => 200000000,  // Produits des Urgences
        '723118' => 50000000,  // Produits d'ORL
        '723119' => 35000000,  // Produits de Physiothérapie
        '723120' => 140000000,  // Produits de Neurochirurgie
        '723121' => 85000000,  // Produits d'Orthopedie et Traumatologie
        '723122' => 75000000,  // Produits de Chirurgie Générale et Vicérale
        '723123' => 30000000,  // Produits d'Anatomo-pathologie
        '723124' => 60000000,  // Produits de Pédiatrie et néonatalogie
        '723125' => 170000000,  // Produits de Médecine Générale
        '723127' => 240000000,  // Produits de Néphrologie
        '723128' => 200000000,  // Produits d'Oncologie
        '723129' => 200000000,  // Produits du Programme CAFIP
        '723130' => null,  // Produits de Radiothérapie
        '723131' => 25000000,  // Produits de Stomatologie
        '723132' => 83500000,  // Produits d'Anesthésie
        '723133' => 150000000,  // Produits de Réanimation
        '723134' => 83500000,  // Produits de Gynécologie-Obstétrique
        '723136' => 60000000,  // Produits de Neurologie
        '723137' => 30000000,  // Produits de Transplantation rénale
        '723138' => 160000000,  // Produits issus des carnets et dossiers médicaux
        '723900' => 6000000,  // Produits de formation et recherche
        '723901' => 15000000,  // Produits de Stérilisation
        '723902' => 5000000,  // Soins à domicile
        '723903' => 50000000,  // Produits de d'hémathologie
        '723904' => 50000000,  // Produits des actes infirmiers
        '723905' => 50000000,  // Produits de médecine légale
        '731200' => 1600000000,  // Subvention de fonctionnement versée par l'Etat
        '731201' => null,  // Subvention MINFI pour la transplantation rénale
        '731202' => null,  // Subvention MINFI pour la prise en charge de la dette relat
        '731203' => 500000000,  // Subvention de Chimiothérapie (MINFI)
        '731204' => null,  // Subvention de Radiothérapie (MINSANTE)
        '731205' => null,  // Subvention spéciale MINSANTE pour la réparation et mise en
        '731206' => 1100000000,  // Subvention de Dialyse
        '731207' => null,  // Subvention Spéciale de l'Etat
        '749001' => 50000000,  // Dons et legs reçus destinés au fonctionnement
        '749002' => 20000000,  // Dons et legs reçus de l'ONG MAX FUNDATION
        '749005' => 350000000,  // Créances à recouvrer (Tiers payant et autres)
        '749006' => null,  // Créances à recouvrer (Prise en charge médicale de M. Jean 
        '779001' => null,  // Report Pharmacie
        '779002' => null,  // Report bancaire (Trésor)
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

        $bilans = [];
        foreach (['depense', 'recette'] as $type) {
            $bilans[$type] = $this->porter(
                $type,
                $this->classeur($exercice, $type),
                $this->classeur($reference, $type)
            );
        }

        $this->direBilan($exercice, $bilans);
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

            foreach ([[$exercice, 'cible', 'réécrire'], [$reference, 'source', 'lire']] as [$ex, $role, $verbe]) {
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
     * @return array{classeur:string,portees:int,conformes:int,retombees:int,zeros:list<string>,
     *               sans_ligne:list<string>,sans_source:list<string>,hors_document:list<string>,
     *               ambigues:list<string>,avant:float,apres:float}
     */
    private function porter(string $type, Budget|PrevisionRecette $cible, Budget|PrevisionRecette $source): array
    {
        $config = $this->config($type);
        $colonne = $config['prev'];

        $dotations = $this->dotations($source, $type);
        $lignes = $this->lignesParCode($cible->id, $type);

        $bilan = [
            'classeur' => $cible->code . ' (statut ' . $cible->statut . ')',
            'portees' => 0, 'conformes' => 0, 'retombees' => 0,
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

            if (abs((float) $ligne->{$colonne} - $montant) < 0.005) {
                $bilan['conformes']++;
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

    /** @param array<string, array> $bilans */
    private function direBilan(Exercice $exercice, array $bilans): void
    {
        foreach ($bilans as $type => $b) {
            $config = $this->config($type);
            $this->say("{$config['nom']} {$exercice->annee} — classeur {$b['classeur']} :");
            $this->say('  · ' . count($config['payload']) . " imputations listées au document,"
                . " {$b['portees']} portée(s), {$b['conformes']} déjà conforme(s),"
                . " {$b['retombees']} retombée(s) sur leur dotation $this->anneeSource");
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
                'payload' => self::PREVISIONS_DEPENSES,
            ]
            : [
                'nom' => 'prévision de recettes',
                'classeur' => PrevisionRecette::class,
                'ligne' => LignePrevisionRecette::class,
                'cle' => 'prevision_recette_id',
                'prev' => 'montant_prevu_initial',
                'reel' => 'getMontantRectifieReel',
                'payload' => self::PREVISIONS_RECETTES,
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

<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Remplit les **AE et CP des tâches de 2027, et les cinq colonnes que le document ne dicte pas**, sur les
 * montants d'imputation tels que les porte le document `PROJET DES RECETTES ET DEPENSES DEFINITIVES
 * 2027(1).xlsx` (feuille `DEPENSES`, colonne « 2027 » : 174 imputations à six chiffres listées sur 175
 * lignes (231301 revient deux fois), **118 chiffrées > 0 F pour 14 889 124 038 F** depuis #198, 6 à 0 F,
 * 36 vides, 26 dont la cellule tient la formule `=+F{r}+J{r}` — 15 de ces formules retombent à 0 F, 11
 * portent 96 500 000 F que #198 remet dans le portage. Le « TOTAL GENERAL DES DEPENSES » de la feuille
 * (cellule L234, = I134 côté recettes) tombe au franc près sur cette somme, ce qui prouve
 * que la colonne qui parle est la 12). Instruction du 08/12 : AE = CP pour toute tâche liée à une ligne
 * d'imputation ; une tâche seule sur sa ligne en reçoit le montant; plusieurs tâches se le partagent
 * « aléatoirement mais raisonnablement », total compris; une tâche dont la ligne n'a pas de prévision 2027
 * retombe à 0 F. Instruction du 09/12 (#196) : compléter délai, guichet, service responsable, indicateur de
 * résultat et résultat attendu — **par transposition de l'exercice entier**, les 89 délais déjà écrits en
 * mots de 2026 suivent les 19 vides.
 *
 * Cinq règles commandent l'écriture :
 *   1. UNE TÂCHE NE PORTE QUE CE QUE SA LIGNE PORTE. Une imputation n'est servie que si elle a **à la
 *      fois** une ligne au classeur 2027 et au moins une tâche porteuse de 2027 sur la MÊME nomenclature
 *      — `nomenclature_id` commun, jamais le code seul : les nomenclatures sont dupliquées par exercice
 *      (#137). Ce seeder ne crée ni nomenclature, ni ligne, ni tâche : arbitrage du 08/12, « tâches
 *      seulement, écart surfacé », et le bilan nomme alors code par code et motif par motif ce qui reste.
 *      Mesuré avant #197, **84 des 107 imputations remplissaient la règle, soit 12 687 624 038 F sur 131
 *      tâches**, et les 23 autres — 12 sans ligne au classeur (545 000 000 F), 2 avec ligne mais sans tâche
 *      (285 000 000 F), 9 sans l'une ni l'autre (1 275 000 000 F) — laissaient **2 105 000 000 F** sous le
 *      total. C'est la matière de #197 (`ImputationsAbsentes2027Seeder`), qui pose les supports sans jamais
 *      doser, et de #198, qui y ajoute la tâche de 606609. Supports courus, les **118 imputations sont
 *      toutes portables : 14 889 124 038 F sur 181 tâches**.
 *   2. AE = CP, AU FRANC, SOMME EXACTE. Chaque part est un franc entier, la somme des parts d'une
 *      imputation lui est exacte (méthode du plus fort reste : aucun franc perdu, aucun inventé), et
 *      aucune tâche d'une imputation chiffrée n'est laissée à 0 F — la répartition le refuse.
 *      L'aléa est **grainé** (`ALEA`) : deux exécutions rendent les mêmes montants, donc le témoin peut
 *      ancrer des valeurs et le classeur reste reproductible. Changer la graine est le seul moyen de
 *      changer les parts.
 *   3. RIEN NE DÉCLENCHE LE CROCHET `Tache::saved`. Écriture en SQL brut, pas par Eloquent : le crochet
 *      #159 ⑤.2 alignerait chaque ligne du classeur sur la Σ AE de ses tâches et journaliserait une
 *      alerte à chaque écriture. Le portage sur les lignes est l'étape d'APRÈS, demandée séparément
 *      (« et après on va appliquer cela sur les prévisions de dépenses 2027 »). À savoir avant de l'actionner :
 *        - la ligne de commande NE PORTERA PAS ce que ce seeder pose. 175 des 208 lignes du classeur
 *          (17 173 595 802 F) portent la marque « issue du document » (#159 ①.5c : 154 venues du collectif,
 *          21 posées par #197), et `budget:aligner-lignes` ne lève jamais cette porte — la commande ne passe
 *          jamais `$forcer` : seul le geste « Appliquer la programmation » de la liste des tâches, case
 *          « écraser » cochée, le fait. Mesuré le 08/12, avant ré-ancrage : 12 lignes écrites seulement,
 *          123 refus dont 80 pour ligne documentée.
 *        - ce qui porte la Σ AE du seeder se range exactement ainsi, **ré-ancré le 09/12 sur les 84 imputations
 *          courtes** (`/home/nollenina/Documents/Qoder/2026-10-09/9e96fa8a/harnais/diag9_portage_reancre.php`) :
 *          27 comptes déjà conformes (3 374 485 135 F) + 55 bloqués « issue du document »
 *          (9 276 138 903 F) + 2 que la commande écrit (37 000 000 F) = 12 687 624 038 F. Le portage ne crée
 *          donc aucun franc que ce fichier n'ait posé, mais il en laisse 9 276 138 903 F derrière lui.
 *        - les 43 lignes sans aucune tâche porteuse (dont **7 chiffrées pour 2 195 100 000 F**) ne tombent
 *          PAS à 0 F : refusées pour absence de porteuse, leur dotation reste telle quelle.
 *      Son garde-fou refusera aussi les lignes qui ont déjà des mouvements ou des engagements.
 *   4. LES CINQ COLONNES S'HÉRITENT, ELLES NE S'INVENTENT PAS. La feuille `DEPENSES` ne porte qu'un code,
 *      une rubrique et un montant : le document est muet sur le délai, le guichet, le service, l'indicateur
 *      et le résultat attendu. Un champ vide prend, dans cet ordre et jusqu'à ce que quelqu'un réponde, la
 *      tâche de 2026 sur le MÊME CODE, puis la valeur la plus fréquente des tâches de la même ACTIVITÉ, de
 *      la même ACTION, de la même IMPUTATION. Il n'est écrit que sur une tâche que le document dose — une
 *      tâche à 0 F n'a pas de programmation à dater. Une fratrie ne répond-elle pas, le champ reste vide et
 *      le bilan le compte ; la passe #198 ajoute les 11 tâches dosées, dont celle de 606609 créée par
 *      #197, qui prend ses cinq colonnes de la fratrie de son activité 162.
 *   5. LE DÉLAI SE DATE, PARTOUT OÙ IL SE DATE SANS AMBIGUÏTÉ. Une année à quatre chiffres antérieure à
 *      2027 passe à 2027 ; deux chiffres collés à un nom de mois passent au mois transposé (« Jan 26 » →
 *      « Jan 27 »), car « 12 Mois » ou « 11 » sont des durées et non des dates. La transposition s'applique
 *      **aux 188 délais déjà posés de l'exercice comme aux 19 vides** (arbitrage du 09/12). Ce qui reste
 *      ambigu après repli — un « S1 25 » sans mois — n'est pas deviné : la tâche est nommée au bilan et sa
 *      valeur laissée telle quelle. Idémpotent : « Jan 27 » ne matche plus aucun motif.
 *
 * Mesuré sur kit_budget. **Avant la première passe, le 08/12** : 317 tâches de 2027, 301 liées à une
 * nomenclature, les 301 porteuses au sens du modèle (aucune parente ne double un enfant), AE = CP partout
 * déjà, Σ AE = 20 134 044 675 F dont 14 726 426 611 F sur les 301 liées et **5 407 618 064 F sur les 16 sans
 * nomenclature posée** ; touchées : 141 tâches alimentées, 176 remises à 0 F pour 7 814 948 873 F d'AE
 * effacée. **Sur l'état semé par #197 puis #196, ré-ancré le 09/12 pour #198** : 170 tâches alimentées
 * pour 14 792 624 038 F, et les 11 codes formulés dormaient à 0 F sur leurs 10 tâches porteuses — 606609
 * n'en avait aucune — pour **96 500 000 F**. Cette remise les dose à leur tour : 181 tâches alimentées pour
 * 14 889 124 038 F, 208 remises à 0 F. Les 16 tâches sans nomenclature posée sont à 0 F depuis la première
 * passe : rien de plus à effacer.
 *
 * Le classeur est `BUD-2027` (statut `elaboration`, **208 lignes, Σ `budget_initial` 18 392 075 802 F**
 * depuis les 21 ouvertures de #197) : ses 187 premières lignes viennent du collectif
 * `COLLECTIF_2026_CB-2026-004_20261130_193200(1).xlsx` porté par `Previsions2027ClasseurSeeder`, pas du
 * document de ce jour. **C'est pourquoi la Σ AE reste très inférieure à la Σ des lignes de prévision 2027**
 * : les deux chiffres ne viennent pas du même papier. Mesuré le 09/12 avant #197 — 187 lignes /
 * 16 422 075 802 F en face de 12 687 624 038 F d'AE (`/home/nollenina/Documents/Qoder/2026-10-09/9e96fa8a/
 * harnais/diag10_pont_exact.php`) —, l'écart de 3 734 451 764 F se rend au franc près :
 *   - 86 codes seulement sont au classeur ET au document ; sur les 84 que ce seeder pose, le document donne
 *     145 578 236 F DE PLUS que la dotation du classeur (l'AE dépasse donc la ligne, et non l'inverse) ;
 *   - 101 comptes dotés au classeur (3 880 030 000 F) ne sont pas financés du tout par le document :
 *     231300 1 000 000 000 F, 642103 600 000 000 F, 244411 400 000 000 F, 171400 350 000 000 F …
 *   - 3 880 030 000 − 145 578 236 = 3 734 451 764 F.
 * En face, sur les 14 792 624 038 F que rendait le premier jet, 2 105 000 000 F ne sont pas posés :
 * 1 820 000 000 F sur 21 codes sans ligne au classeur et 285 000 000 F sur 2 codes (243100, 244415) qui ont
 * leur ligne mais aucune tâche. Ce sont les 23 imputations du bilan, et la matière de #197, courue depuis.
 * #198 y ajoute les 96 500 000 F des 11 cellules formulées, dont un seul rang 3 à poser (la tâche de
 * 606609). Deux de ces onziè codes voient leur ligne du classeur rester en désaccord avec la Σ AE nouvelle
 * — 606604 à 5 000 000 F pour 30 000 000 F de document, non marquée et donc rattrapable par la commande,
 * et 606609 à 10 000 000 F pour 2 000 000 F, marquée « issue du document » et donc hors de portée d'elle.
 */
class TachesAeCp2027Seeder extends Seeder
{
    /**
     * Feuille `DEPENSES`, colonne « 2027 » : les 118 imputations chiffrées au document. Une case à 0 F
     * ou vide n'y figure pas — elle n'a rien à porter, et ses tâches retombent à 0 F.
     * Σ = 14 889 124 038 F, le « TOTAL GENERAL DES DEPENSES » du document (cellule L234, = I134 côté
     * recettes).
     *
     * Ré-ancré le 2026-12-09 sur le fichier courant (`PROJET DES RECETTES ET DEPENSES DEFINITIVES
     * 2027(1).xlsx`, modifié le 08/12 à 20:40, après la première écriture de ce seeder).
     *
     * #198 — les 11 cellules formulées. Sur les 175 lignes de code de la feuille, 26 ne tapent pas leur
     * « 2027 » : la cellule tient la formule `=+F{r}+J{r}` (prévision 2026 + réalisation 2026). En lecture
     * `setReadDataOnly(true)`, `getValue()` ne rend QUE le texte de la formule — le nombre est dans le cache
     * du classeur, donc dans `getFormattedValue()`. Le premier jet de ce seeder les a prises pour des
     * non-valeurs et laissées hors du portage, ce qui donnait 107 imputations et 14 792 624 038 F, soit
     * 96 500 000 F de moins que le total imprimé en bas de la même colonne. Les voici remises, d'après la
     * valeur calculée relue dans le fichier : 15 des 26 formulaires retombent à 0 F (231300, 231301 deux
     * fois, 241211, 244396, 244397, 244398, 244405, 244406, 244407, 244408, 601900, 605300, 606602, 606603 —
     * ni F ni J), et 11 portent 96 500 000 F : 606604 30 M, 606612 25 M, 641900 15 M, 642100 6 M, 614300
     * 5 M, 641901 5 M, 619051 3 M, 619080 3 M, 606609 2 M, 642102 2 M, 619030 0,5 M.
     * 14 792 624 038 + 96 500 000 = 14 889 124 038 F.
     */
    private const DEPENSES_2027 = [
        '211106' => 10000000, '231302' => 100000000, '231303' => 600000000, '241134' => 40000000,
        '241217' => 658665036, '241221' => 100000000, '241229' => 250000000, '241235' => 50000000,
        '243100' => 150000000, '244390' => 10000000, '244391' => 27000000, '244392' => 20000000,
        '244393' => 150000000, '244394' => 200000000, '244395' => 75000000, '244415' => 135000000,
        '244416' => 40000000, '244417' => 50000000, '244418' => 25000000, '244419' => 20000000,
        '244420' => 55000000, '244422' => 25000000, '244423' => 50000000, '244424' => 25000000,
        '244426' => 70000000, '244427' => 80000000, '244428' => 25000000, '244429' => 50000000,
        '244430' => 80000000, '244431' => 590000000, '244432' => 50000000, '244433' => 75000000,
        '244434' => 350000000, '244435' => 50000000, '601300' => 150000000, '601301' => 25000000,
        '601500' => 100000000, '601501' => 100000000, '601502' => 50000000, '605090' => 35000000,
        '605190' => 215000000, '605500' => 60000000, '605600' => 60000000, '606040' => 30000000,
        '606600' => 500000000, '606604' => 30000000, '606605' => 25000000, '606606' => 350000000,
        '606607' => 20000000, '606608' => 500000000, '606609' => 2000000, '606610' => 70000000,
        '606611' => 900000000, '606612' => 25000000, '606613' => 40000000, '606614' => 150000000,
        '606615' => 150000000, '606616' => 40000000, '610301' => 1000000000, '611040' => 20000000,
        '611101' => 25000000, '611690' => 15000000, '613200' => 15000000, '614300' => 5000000,
        '614301' => 5000000, '614302' => 10000000, '614700' => 100000000, '614701' => 15000000,
        '614702' => 25000000, '614703' => 20000000, '617100' => 150000000, '619000' => 35000000,
        '619010' => 50000000, '619011' => 1000000, '619030' => 500000, '619051' => 3000000,
        '619080' => 3000000, '619120' => 15000000, '619130' => 15000000, '619140' => 10000000,
        '619300' => 10000000, '641400' => 75000000, '641402' => 30000000, '641403' => 10000000,
        '641404' => 10000000, '641405' => 50000000, '641406' => 15000000, '641408' => 50000000,
        '641409' => 135000000, '641900' => 15000000, '641901' => 5000000, '641902' => 30000000,
        '641903' => 100000000, '642100' => 6000000, '642102' => 2000000, '642500' => 60000000,
        '661000' => 1431000000, '662001' => 50000000, '662003' => 214634918,
        '662004' => 170000000, '662005' => 382750000, '662006' => 30000000, '662007' => 15369113,
        '662008' => 364088449, '662009' => 30000000, '662010' => 7192604, '662011' => 35618128,
        '662012' => 94733564, '662260' => 168571726, '664200' => 315000000, '666300' => 3000000,
        '669100' => 15000000, '669600' => 359000500, '669700' => 10000000, '669701' => 35000000,
        '669705' => 1050000000, '669707' => 50000000, '679101' => 5000000,
    ];

    /** Graine de la répartition : la maison est reproductible tant qu'elle est posée. */
    private const ALEA = 20271208;

    private const ANNEE = 2027;

    /**
     * Les cinq colonnes que le document ne dicte pas — la feuille `DEPENSES` ne porte qu'un code, une
     * rubrique et un montant. Elles se remplissent par héritage (règle 4) ; le `delai`, lui, se transpose
     * aussi où il est déjà posé (règle 5).
     */
    private const CHAMPS = ['delai', 'guichet', 'service_id', 'indicateur_resultat', 'resultat_attendu'];

    /**
     * Un « 26 » écrit à côté d'un nom de mois date de 2026. Le groupe de deux chiffres ne se transpose
     * DONC QUE collé à un mois : « 12 Mois », « 11 Mois » ou « 12 » sont des durées, pas des dates, et les
     * 64 tâches qui les portent doivent les garder telles quelles. Le mois est capturé pour être ré-émis
     * — sans ça, remplacer mangé le mois et « Jan 26 » rendait « 27 ».
     */
    private const MOIS = '(janvier|janv\.?|jan|f[ée]vrier|f[ée]v\.?|fevr?\.?|mars|avr\.?|mai|juin|'
        . 'jui\.?|juil\.?|ao[ûu]t|sept\.?|oct\.?|nov\.?|d[ée]c\.?|dec\.?)';

    /** Une année à quatre chiffres antérieure à l'année de l'exercice. */
    private const ANNEE_QUATRE = '~\b20(?:0\d|1\d|2[0-6])\b~u';

    /**
     * Ce qui reste une année d'avant 2027 une fois transposé. 2027 ne doit PAS y figurer : le premier
     * jeton « (19|20)\d\d » faisait refuser chaque valeur que la règle venait de corriger.
     */
    private const ANNEE_ANCIENNE = '~\b(?:19\d\d|20[0-1]\d|202[0-6])\b|\b2[0-6]\b~u';

    public function run(): void
    {
        $exercice = Exercice::query()->whereNull('deleted_at')->where('annee', self::ANNEE)->first();

        if (! $exercice) {
            throw new RuntimeException('Aucun exercice ' . self::ANNEE . ' : le seeder refuse de deviner une année.');
        }

        $classeurs = Budget::query()->whereNull('deleted_at')
            ->where('exercice_id', $exercice->id)->orderBy('id')->get();

        if ($classeurs->count() !== 1) {
            throw new RuntimeException('Classeur de ' . self::ANNEE . ' non unique (' . $classeurs->count()
                . ' classeur(s)) : le seeder refuse de choisir.');
        }

        $classeur = $classeurs->first();

        // Les lignes du classeur, par code de nomenclature. Deux lignes sur des nomenclatures
        // différentes pour un même code laisseraient la répartition partager entre deux comptes.
        $lignes = DB::table('lignes_budgetaires as l')
            ->whereNull('l.deleted_at')->where('l.budget_id', $classeur->id)
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 'l.nomenclature_id')
            ->whereNull('n.deleted_at')
            ->get(['l.id', 'n.id as nomenclature_id', 'n.code', 'l.budget_initial'])
            ->groupBy('code');

        foreach ($lignes as $code => $g) {
            if ($g->pluck('nomenclature_id')->unique()->count() !== 1) {
                throw new RuntimeException("Imputation $code portée par " . $g->count() . ' lignes du classeur '
                    . $classeur->code . ' sur des nomenclatures différentes ('
                    . $g->pluck('nomenclature_id')->implode(', ') . ') : la répartition refuse de partager.');
            }
        }

        // Les tâches porteuses de l'année — `Tache::scopePorteusesBudget()`, rendu en SQL brut pour ne
        // jamais passer par un modèle dont le crochet écrirait dans le classeur.
        $taches = DB::table('taches as t')
            ->whereNull('t.deleted_at')->where('t.exercice_id', $exercice->id)
            ->whereNotNull('t.nomenclature_id')
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 't.nomenclature_id')
            ->whereNull('n.deleted_at')
            ->where(function ($q) {
                $q->where('t.niveau', 'sous_tache')->orWhere(function ($t) {
                    $t->where('t.niveau', 'tache')->whereNotExists(function ($e) {
                        $e->selectRaw('1')->from('taches as st')
                            ->whereColumn('st.parent_id', 't.id')
                            ->where('st.niveau', 'sous_tache')
                            ->whereNull('st.deleted_at');
                    });
                });
            })
            ->orderBy('t.id')
            ->get(['t.id', 't.libelle', 't.niveau', 't.ae', 't.cp', 'n.id as nomenclature_id', 'n.code'])
            ->groupBy('code');

        mt_srand(self::ALEA);

        $aEcrire = [];     // id de tâche => part
        $portes = [];      // code => [montant, tâches]
        $orphelines = [];  // code => [montant, motif]

        foreach (self::DEPENSES_2027 as $code => $montant) {
            $liees = $lignes->get($code);
            $ouvrees = $taches->get($code);

            if ($liees === null || $ouvrees === null) {
                $orphelines[$code] = [$montant, implode(' · ', array_filter([
                    $liees === null ? 'sans ligne au classeur' : null,
                    $ouvrees === null ? 'sans tâche ' . self::ANNEE : null,
                ]))];
                continue;
            }

            $commune = $ouvrees->pluck('nomenclature_id')->intersect($liees->pluck('nomenclature_id'))->unique();

            if ($commune->count() !== 1) {
                $orphelines[$code] = [$montant, 'ligne (' . $liees->pluck('nomenclature_id')->implode('/')
                    . ') et tâches (' . $ouvrees->pluck('nomenclature_id')->implode('/')
                    . ') sans nomenclature commune'];
                continue;
            }

            $porteuses = $ouvrees->filter(fn ($t) => $t->nomenclature_id === $commune->first())->values();
            $parts = $this->partager($code, $montant, $porteuses->count());

            foreach ($porteuses as $i => $t) {
                $aEcrire[$t->id] = $parts[$i];
            }

            $portes[$code] = [$montant, $porteuses->count()];
        }

        // Les tâches de l'année sans nomenclature posée n'ont pas de ligne du tout : « tu ramènes les AE
        // et CP à zéro » les couvre aussi. Ce sont elles que nomme `$sansAttache` au bilan.
        $vivantes = DB::table('taches')->whereNull('deleted_at')->where('exercice_id', $exercice->id)
            ->orderBy('id')->get(['id', 'libelle', 'code', 'ae', 'activite_id', 'nomenclature_id',
                'delai', 'guichet', 'service_id', 'indicateur_resultat', 'resultat_attendu']);
        $lieesAuxTaches = $taches->flatten()->pluck('id')->all();
        $sansAttache = $vivantes->reject(fn ($t) => in_array($t->id, $lieesAuxTaches))->all();
        $aZero = $vivantes->reject(fn ($t) => array_key_exists($t->id, $aEcrire))->pluck('id')->all();
        $efface = (int) round((float) $vivantes->reject(fn ($t) => array_key_exists($t->id, $aEcrire))
            ->sum('ae'));
        $effaceSansAttache = (int) round((float) array_sum(array_column($sansAttache, 'ae')));

        // Le recensement des cinq colonnes se fait AVANT l'écriture : les fratries lisent l'état de
        // l'exercice tel qu'il est, pas celui que la passe précédente viendrait de poser.
        $cinq = $this->cinqColonnes($vivantes, $aEcrire);

        $total = array_sum(array_map(fn ($p) => $p[0], $portes));

        DB::transaction(function () use ($aEcrire, $aZero, $cinq) {
            $champs = $cinq['ecrits'];

            foreach ($aEcrire as $id => $part) {
                DB::table('taches')->where('id', $id)
                    ->update(array_merge(['ae' => $part, 'cp' => $part], $champs[$id] ?? []));
            }

            if ($aZero !== []) {
                DB::table('taches')->whereIn('id', $aZero)->update(['ae' => 0, 'cp' => 0]);
            }

            // Les tâches remises à 0 F voient aussi leur délai daté de l'année : la remise à zéro est
            // groupée, les dates ne le sont pas — elles passent une par une, après elle. Une tâche déjà
            // écrite au-dessus ne repasse pas ici.
            foreach ($champs as $id => $v) {
                if (! array_key_exists($id, $aEcrire)) {
                    DB::table('taches')->where('id', $id)->update($v);
                }
            }
        });

        $this->bilan($classeur, $portes, $aEcrire, $aZero, $orphelines, $total, $sansAttache,
            $efface, $effaceSansAttache, $cinq);
    }

    /**
     * Règle 5 — « Jan 26 -Déc 26 » sur une tâche de 2027 est la date de l'an dernier recopiée par la
     * reconduction : la transposition la datte. Renvoie `null` quand une année d'avant survit au repli —
     * un « 2ᵉ trimestre 26 » sans mois, un « S1 25 » — auquel cas le seeder ne devine pas la date, il nomme
     * la tâche au bilan. Idémpotent par construction : « Jan 27 » ne matche plus aucun des deux motifs,
     * donc deux exécutions rendent la même valeur.
     */
    private function transposerDelai(string $brut): ?string
    {
        $v = trim($brut);

        if ($v === '') {
            return null;
        }

        $v = preg_replace(self::ANNEE_QUATRE, '2027', $v);
        $v = preg_replace('~' . self::MOIS . '(\s*)(2[0-6])\b~iu', '${1}${2}27', $v);

        return preg_match(self::ANNEE_ANCIENNE, $v) === 1 ? null : $v;
    }

    /**
     * Règle 4 — les cinq colonnes. Un champ vide s'hérite, dans cet ordre et jusqu'à ce que quelqu'un
     * réponde : la tâche de l'année précédente sur le MÊME CODE, puis la valeur la plus fréquente parmi
     * les tâches de la même ACTIVITÉ, de la même ACTION, de la même IMPUTATION. Il n'est écrit que sur une
     * tâche que le document dose — une tâche à 0 F n'a pas de programmation à datte. Le `delai` hérité,
     * comme le `delai` posé, passe par la transposition.
     *
     * Mesuré sur kit_budget le 2026-12-09 : 90 champs vides sur les 131 tâches dosées (delai 19,
     * service_id 19, guichet 17, indicateur 17, resultat 18), tous pourvus par une fratrie — 7 par le code
     * de 2026, 12 par l'activité, 31 par l'action, 40 par l'imputation — et 124 délais à dater sur les 188
     * que tiennent les 317 tâches de l'exercice, 0 refus.
     *
     * @return array{ecrits: array<int, array<string, string|int>>, comptes: array<string, array<string, int>>, refuses: array<int, string>}
     */
    private function cinqColonnes(Collection $vivantes, array $dosees): array
    {
        $precedent = Exercice::query()->whereNull('deleted_at')->where('annee', self::ANNEE - 1)->value('id');

        $codePrecutant = $precedent === null ? collect() : DB::table('taches')
            ->whereNull('deleted_at')->where('exercice_id', $precedent)->orderBy('id')->get()->groupBy('code');

        // L'activité porte l'action : c'est par elle que deux tâches se disent « du même morceau de
        // programme ». La clé est l'id d'activité, la valeur l'id d'action.
        $actionDe = DB::table('activites')->get(['id', 'action_id'])->pluck('action_id', 'id');

        // Un `service_id` hérité d'une tâche voisine ne doit pas pointer une structure jetée à la
        // corbeille (#84) : la fiche tâche n'afficherait plus rien et le cadre logique non plus.
        $services = DB::table('services')->whereNull('deleted_at')->pluck('nom', 'id');

        $ecrits = [];
        $refuses = [];
        $comptes = [];

        foreach ($vivantes as $t) {
            foreach (self::CHAMPS as $c) {
                $pose = trim((string) $t->$c);

                if ($pose !== '') {
                    $comptes[$c]['posé'] = ($comptes[$c]['posé'] ?? 0) + 1;

                    if ($c !== 'delai') {
                        continue;
                    }

                    $datte = $this->transposerDelai($pose);

                    if ($datte === null) {
                        $refuses[] = "tâche $t->id · délai posé « $pose » : une année d'avant "
                            . self::ANNEE . ' y survit après transposition, il est laissé tel quel';
                        $comptes[$c]['refusé'] = ($comptes[$c]['refusé'] ?? 0) + 1;

                        continue;
                    }

                    if ($datte !== $pose) {
                        $ecrits[$t->id][$c] = $datte;
                        $comptes[$c]['transposé'] = ($comptes[$c]['transposé'] ?? 0) + 1;
                    } else {
                        $comptes[$c]['déjà daté'] = ($comptes[$c]['déjà daté'] ?? 0) + 1;
                    }

                    continue;
                }

                $comptes[$c]['vide'] = ($comptes[$c]['vide'] ?? 0) + 1;

                if (! array_key_exists($t->id, $dosees)) {
                    $comptes[$c]['hors document'] = ($comptes[$c]['hors document'] ?? 0) + 1;
                    continue;
                }

                $action = $actionDe[$t->activite_id] ?? null;

                $fratries = [
                    'tâche ' . (self::ANNEE - 1) . ' du même code' => $codePrecutant->get($t->code) ?? collect(),
                    'majorité de l\'activité' => $vivantes->where('activite_id', $t->activite_id)
                        ->reject(fn ($x) => $x->id === $t->id),
                    'majorité de l\'action' => $action === null ? collect() : $vivantes->filter(
                        fn ($x) => $x->id !== $t->id && ($actionDe[$x->activite_id] ?? null) === $action),
                    'majorité de l\'imputation' => $vivantes->where('nomenclature_id', $t->nomenclature_id)
                        ->reject(fn ($x) => $x->id === $t->id),
                ];

                foreach ($fratries as $source => $freres) {
                    $brut = $this->majorite($freres, $c);

                    if ($brut === null) {
                        continue;
                    }

                    if ($c === 'delai') {
                        $datte = $this->transposerDelai($brut);

                        if ($datte === null) {
                            $refuses[] = "tâche $t->id · délai hérité de la $source « $brut » : année "
                                . 'ambiguë, la fratrie suivante est tentée';

                            continue;
                        }

                        $brut = $datte;
                    }

                    if ($c === 'service_id' && ! $services->has((int) $brut)) {
                        $refuses[] = "tâche $t->id · service $brut hérité de la $source : hors de la table "
                            . 'des services vivants, rien n\'est écrit';
                        $comptes[$c]['refusé'] = ($comptes[$c]['refusé'] ?? 0) + 1;

                        continue;
                    }

                    $ecrits[$t->id][$c] = $c === 'service_id' ? (int) $brut : $brut;
                    $comptes[$c]['hérité'] = ($comptes[$c]['hérité'] ?? 0) + 1;
                    $comptes[$c]['par ' . $source] = ($comptes[$c]['par ' . $source] ?? 0) + 1;

                    continue 2;   // la première fratrie qui borne les trois autres
                }

                $comptes[$c]['sans source'] = ($comptes[$c]['sans source'] ?? 0) + 1;
            }
        }

        return ['ecrits' => $ecrits, 'comptes' => $comptes, 'refuses' => $refuses];
    }

    /**
     * La valeur la plus représentée d'une fratrie ; à fréquence égale, la première rencontrée. Les
     * collections sont ordonnées par `id`, donc le départage est reproductible d'une exécution à l'autre.
     */
    private function majorite(Collection $freres, string $c): ?string
    {
        $vals = $freres->map(fn ($x) => trim((string) $x->$c))->reject(fn ($v) => $v === '')->values();

        if ($vals->isEmpty()) {
            return null;
        }

        return $vals->countBy()->sortDesc()->keys()->first();
    }

    /**
     * Répartition « aléatoire mais raisonnable » : chaque tâche tire un poids entre 55 % et 165 % de la
     * part égale ; le plus fort reste distribue les francs tronqués. Exact au franc, aucune part à 0 F.
     */
    private function partager(string $code, int $montant, int $n): array
    {
        if ($montant < $n) {
            throw new RuntimeException("Imputation $code : $montant F ne se partage pas entre $n tâche(s) "
                . 'sans en laisser une à 0 F.');
        }

        $poids = [];
        for ($i = 0; $i < $n; $i++) {
            $poids[] = 0.55 + (mt_rand() / mt_getrandmax()) * 1.10;
        }

        $somme = array_sum($poids);
        $parts = [];
        $restes = [];

        foreach ($poids as $i => $w) {
            $exact = $montant * $w / $somme;
            $parts[$i] = (int) floor($exact);
            $restes[$i] = $exact - floor($exact);
        }

        arsort($restes);
        $manquant = $montant - array_sum($parts);

        foreach (array_keys($restes) as $i) {
            if ($manquant <= 0) {
                break;
            }
            $parts[$i]++;
            $manquant--;
        }

        if (min($parts) < 1) {
            throw new RuntimeException("Imputation $code : la graine " . self::ALEA . ' laisse une des '
                . $n . " tâches à 0 F — soit changer la graine, soit trancher la ligne à la main.");
        }

        return $parts;
    }

    /** Ce que la base tient APRÈS l'écriture : le bilan se lit sur les valeurs relues, pas sur les calculs. */
    private function bilan(Budget $classeur, array $portes, array $aEcrire, array $aZero,
        array $orphelines, int $total, array $sansAttache, int $efface, int $effaceSansAttache,
        array $cinq): void
    {
        $relue = (int) round((float) DB::table('taches')
            ->whereNull('deleted_at')->whereIn('id', array_keys($aEcrire))->sum('ae'));
        $relueCp = (int) round((float) DB::table('taches')
            ->whereNull('deleted_at')->whereIn('id', array_keys($aEcrire))->sum('cp'));
        $tout = (int) round((float) DB::table('taches as t')
            ->whereNull('t.deleted_at')->where('t.exercice_id', $classeur->exercice_id)->sum('t.ae'));

        $this->dire('Classeur ' . $classeur->code . ' (id ' . $classeur->id . ', '
            . DB::table('lignes_budgetaires')->whereNull('deleted_at')->where('budget_id', $classeur->id)->count()
            . ' lignes) — graine ' . self::ALEA);
        $this->dire('  imputations du document : ' . count(self::DEPENSES_2027) . ' chiffrées, '
            . $this->f(array_sum(self::DEPENSES_2027)) . ' F');
        $this->dire('  portées (ligne + tâche) : ' . count($portes) . ' imputations, '
            . count($aEcrire) . ' tâches écrites, ' . $this->f($total) . ' F');
        $this->dire('  dont réparties entre plusieurs tâches : '
            . count(array_filter($portes, fn ($p) => $p[1] > 1)) . ' imputations, '
            . array_sum(array_map(fn ($p) => $p[1], array_filter($portes, fn ($p) => $p[1] > 1))) . ' tâches');
        $this->dire('  remises à 0 F : ' . count($aZero) . ' tâches — ' . $this->f($efface) . ' F d\'AE effacée'
            . ' dont ' . $this->f($effaceSansAttache) . ' F sur ' . count($sansAttache)
            . ' tâche(s) sans nomenclature posée');
        foreach ($sansAttache as $t) {
            $ae = (int) round((float) $t->ae);
            $this->dire('    tâche ' . $t->id . ' ' . ($t->code ?: 'sans code') . ' · '
                . ($t->libelle ?: 'sans libellé') . ' · ' . $this->f($ae) . ' F d\'AE portée à 0');
        }
        $this->dire('  Σ AE relu ' . $this->f($relue) . ' F · Σ CP relu ' . $this->f($relueCp) . ' F'
            . ' · Σ AE des tâches de ' . self::ANNEE . ' ' . $this->f($tout) . ' F');

        if ($relue !== $total || $relueCp !== $total || $tout !== $total) {
            throw new RuntimeException('Bilan faux : le relu ne rend pas le calculé (' . $this->f($relue)
                . '/' . $this->f($relueCp) . '/' . $this->f($tout) . ' contre ' . $this->f($total) . ' F).');
        }

        $manque = array_sum(self::DEPENSES_2027) - $total;
        $this->dire('  ÉCART NON PORTÉ avec le document : ' . $this->f($manque) . ' F sur '
            . count($orphelines) . ' imputations — le seeder ne crée ni ligne, ni tâche, ni nomenclature.');

        foreach ($orphelines as $code => [$m, $motif]) {
            $this->dire('    ' . $code . ' ' . $this->f($m) . ' F · ' . $motif);
        }

        $this->bilanCinq($cinq);
    }

    /** Les cinq colonnes, relues une par une : ce qui est annoncé au bilan est ce qui est en base. */
    private function bilanCinq(array $cinq): void
    {
        $ecrits = $cinq['ecrits'];
        $comptes = $cinq['comptes'];

        $relues = $ecrits === [] ? [] : DB::table('taches')
            ->whereIn('id', array_keys($ecrits))->get()->keyBy('id')->all();

        $manquants = [];

        foreach ($ecrits as $id => $champs) {
            foreach ($champs as $c => $v) {
                $tenu = trim((string) ($relues[$id]->$c ?? "\0"));

                if ($tenu !== trim((string) $v)) {
                    $manquants[] = "tâche $id · $c attendu « $v » · relu « " . ($tenu === "\0" ? 'ligne absente' : $tenu) . ' »';
                }
            }
        }

        $this->dire('  cinq colonnes (délai, guichet, service, indicateur, résultat attendu) : '
            . count($ecrits) . ' tâches touchées, ' . array_sum(array_map('count', $ecrits)) . ' champs écrits');

        foreach (self::CHAMPS as $c) {
            $k = $comptes[$c] ?? [];
            $freres = array_filter($k, fn ($n, $cle) => str_starts_with($cle, 'par '), ARRAY_FILTER_USE_BOTH);

            $this->dire('    ' . str_pad($c, 21)
                . 'posé ' . ($k['posé'] ?? 0) . ' · vide ' . ($k['vide'] ?? 0)
                . (empty($k['hors document']) ? '' : ' dont ' . $k['hors document'] . ' non dosée')
                . ' · écrit ' . count(array_filter($ecrits, fn ($ch) => array_key_exists($c, $ch)))
                . (empty($k['hérité']) ? '' : ' (hérité ' . $k['hérité'] . ')')
                . (isset($k['transposé']) ? ' · délai transposé ' . $k['transposé'] . ', déjà daté ' . ($k['déjà daté'] ?? 0) : '')
                . ' · refusé ' . ($k['refusé'] ?? 0) . ' · sans source ' . ($k['sans source'] ?? 0)
                . (empty($freres) ? '' : ' · ' . implode(', ', array_map(
                    fn ($n, $cle) => $n . ' ' . substr($cle, 4), $freres, array_keys($freres)))));
        }

        foreach ($cinq['refuses'] as $r) {
            $this->dire('      ' . $r);
        }

        if ($manquants !== []) {
            throw new RuntimeException('Bilan faux : ' . count($manquants) . ' champ(s) annoncé(s) ne sont pas '
                . 'en base — ' . implode(' | ', array_slice($manquants, 0, 5)) . '.');
        }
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

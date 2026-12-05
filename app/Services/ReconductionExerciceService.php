<?php

namespace App\Services;

use App\Models\Exercice;
use App\Models\Programme;
use App\Models\Action;
use App\Models\Activite;
use App\Models\Tache;
use App\Models\Budget;
use App\Models\LigneBudgetaire;
use App\Models\NomenclatureBudgetaire;
use App\Models\PrevisionRecette;
use App\Models\LignePrevisionRecette;
use App\Models\PrevisionRecetteMensuelle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;

class ReconductionExerciceService
{
    protected array $mapping = [];
    protected array $stats = [
        'programmes' => 0,
        'actions' => 0,
        'activites' => 0,
        'taches' => 0,
        'nomenclatures' => 0,
        'budgets' => 0,
        'lignes_budgetaires' => 0,
        'previsions_recettes' => 0,
        'lignes_recettes' => 0,
        'mensuelles_recettes' => 0,
    ];

    /**
     * Lignes de la source déjà présentes dans la cible, donc recopiées une seconde fois.
     * Tenu à part de `stats` : un relancement qui ne RAMÈNE RIEN est un succès incrémental, pas une
     * recopie, et l'opérateur doit pouvoir lire les deux nombres séparément.
     */
    protected array $dejaRecopies = [
        'programmes' => 0,
        'actions' => 0,
        'activites' => 0,
        'taches' => 0,
        'nomenclatures' => 0,
        'budgets' => 0,
        'lignes_budgetaires' => 0,
        'previsions_recettes' => 0,
        'lignes_recettes' => 0,
    ];

    /**
     * Les lignes du budget source restées sans écriture, chacune NOMMÉE : « ligne 163 641903 : son
     * imputation … en corbeille ». Un saut silencieux est la masse qui disparaît du budget reconduit —
     * c'est un choix à dire à l'opérateur, pas un détail du journal.
     */
    protected array $lignesBudgetSansCible = [];

    /**
     * Même chose côté recettes : ligne source non posée dans la prévision cible, ou posée sans ses
     * douze mois. Le second cas vient de l'observateur du modèle, qui capture l'exception de
     * répartition mensuelle et se contente d'un `\Log::warning` : sans ce relevé, la passe annoncerait
     * une prévision reconduite alors que le tableau de suivi des recettes 2027 serait vide.
     */
    protected array $lignesRecetteSansCible = [];

    /**
     * Reconduire un exercice vers un nouvel exercice
     */
    public function reconduire(
        Exercice $exerciceSource,
        Exercice $exerciceCible,
        array $options = []
    ): array {
        // Options par défaut
        $options = array_merge([
            'reconduire_programmes' => true,
            'reconduire_nomenclature' => false,
            'reconduire_budget' => true,
            'reconduire_recettes' => true,
            'ajuster_montants' => false,
            'pourcentage_ajustement' => 0,
        ], $options);

        // Le budget se raccroche à une ligne de nomenclature de la CIBLE, par son code : sans
        // nomenclature reconduite, aucune de ses lignes ne pourrait être posée. L'option demande donc
        // l'autre au lieu de produire un budget vide.
        $options = static::optionsEffectives($options);

        // Réinitialiser le mapping et stats
        $this->mapping = [];
        $this->stats = array_fill_keys(array_keys($this->stats), 0);
        $this->dejaRecopies = array_fill_keys(array_keys($this->dejaRecopies), 0);
        $this->lignesBudgetSansCible = [];
        $this->lignesRecetteSansCible = [];

        // Garde du cycle de vie : la recopie ne peut atterrir que dans un exercice non lancé,
        // ni verrouillé par l'arbitrage ou l'adoption. Le modal de l'écran et la commande console
        // testent la même règle — ici, elle tient quel que soit l'appelant.
        if (! $exerciceCible->estCibleReconduction()) {
            return [
                'success' => false,
                'error' => "L'exercice {$exerciceCible->annee} ne peut pas recevoir de recopie "
                    . "(statut : {$exerciceCible->getBadgeStatut()}"
                    . ($exerciceCible->actif ? ', exercice lancé' : '') . ').',
                'stats' => $this->stats,
            ];
        }

        // Lu AVANT la passe : le marqueur est reposé sur cette même instance plus bas, et le message
        // ne pourrait plus distinguer un premier lancement d'une relance (défaut A3 de ②.4).
        $dejaConduite = $exerciceCible->dejaConduit();

        DB::beginTransaction();

        try {
            // 1. Reconduire la nomenclature (optionnel)
            if ($options['reconduire_nomenclature']) {
                $this->reconduireNomenclature($exerciceSource, $exerciceCible);
            }

            // 2. Reconduire les programmes
            if ($options['reconduire_programmes']) {
                $this->reconduireProgrammes(
                    $exerciceSource,
                    $exerciceCible,
                    $options
                );
            }

            // 3. Reconduire le budget — APRÈS la nomenclature (ses lignes s'y accrochent par le code)
            //    et après les tâches (la concordance AE/CP d'une ligne se résout par les tâches
            //    porteuses du même code, dans l'exercice du budget).
            if ($options['reconduire_budget']) {
                $this->reconduireBudget($exerciceSource, $exerciceCible);
            }

            // 4. Reconduire les recettes — même dépendance que le budget : une ligne de prévision
            //    s'accroche à l'imputation de l'année cible, par son code.
            if ($options['reconduire_recettes']) {
                $this->reconduireRecettes($exerciceSource, $exerciceCible);
            }

            // 5. Marquer la reconduction comme effectuée
            $exerciceCible->reconduction_effectuee = true;
            $exerciceCible->exercice_source_id = $exerciceSource->id;
            $exerciceCible->save();

            DB::commit();

            return [
                'success' => true,
                'stats' => $this->stats,
                'deja_recopies' => $this->dejaRecopies,
                'lignes_budget_sans_cible' => $this->lignesBudgetSansCible,
                'lignes_recette_sans_cible' => $this->lignesRecetteSansCible,
                'message' => $this->getMessageSucces($dejaConduite),
            ];
        } catch (\Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'stats' => $this->stats,
            ];
        }
    }

    /**
     * La ligne déjà présente dans la cible pour cette ligne source, ou null si elle reste à créer.
     *
     * Deux niveaux de reconnaissance, dans cet ordre :
     *  1. `reconduit_de_id` — la provenance posée par ce service. C'est le SEUL test fiable là où le
     *     code n'est pas une clé : 9 groupes de tâches partagent (activité, parent, code) sur les 208
     *     lignes vivantes de kit_budget_HGY, et une relance indexée sur le code prendrait l'un des
     *     jumeaux pour l'autre — donc perdrait une ligne source sans le dire.
     *  2. À défaut, la clé métier `$cle`. Une seule ligne la porte : c'est le clone recopié avant la
     *     colonne de provenance ; on lui pose sa provenance (adoption) et on le réutilise. Deux ou
     *     plus : on ne devine pas, on refuse en nommant la clé et les identifiants — le `rollBack()`
     *     de `reconduire()` laisse alors la cible telle quelle, et l'opérateur sait quoi trier.
     *
     * Les cinq modèles portent `SoftDeletes`, donc un clone jeté en corbeille n'est PAS reconnu : son
     * code est libre (les deux clefs uniques sont partielles `WHERE deleted_at IS NULL`) et la recopie
     * en fabrique un neuf. Effacer un clone est un choix, pas une ligne à ressusciter.
     *
     * Note Postgres : `where('parent_id', null)` compile en `IS NULL`, ce qui est exactement le
     * parent cherché pour une racine — ce n'est pas une comparaison à valeur qui serait toujours fausse.
     */
    protected function dejaRecopie(string $modele, int $sourceId, int $exerciceCible, array $cle): ?Model
    {
        $clone = $modele::sansExercice()
            ->where('exercice_id', $exerciceCible)
            ->where('reconduit_de_id', $sourceId)
            ->first();

        if ($clone) {
            return $clone;
        }

        $candidats = $modele::sansExercice()
            ->where('exercice_id', $exerciceCible)
            ->where($cle)
            // Un clone qui porte déjà sa provenance recopie une AUTRE ligne source : ce n'est pas un
            // candidat. Sans ce filtre, deux tâches homonymes du même parent (mesuré : « T1 » sous
            // l'activité ACT2, ids 35 et 144) fusionnaient silencieusement — la seconde perdait son
            // clone, donc son AE (1 320 028 243 F).
            ->whereNull('reconduit_de_id')
            ->orderBy('id')
            ->get();

        if ($candidats->count() > 1) {
            throw new \RuntimeException(
                'Relance refusée : ' . $candidats->count() . ' lignes de ' . class_basename($modele)
                . " portent la même clé dans l'exercice cible (" . json_encode($cle)
                . ', ids ' . $candidats->pluck('id')->implode(', ') . ') et aucune ne porte sa '
                . 'provenance. Laquelle recopie la ligne source n°' . $sourceId . ' ? '
                . 'Laissez-en une seule, ou renseignez « reconduit_de_id ».'
            );
        }

        $adoptee = $candidats->first();

        if ($adoptee) {
            // La clé métier désigne la ligne, la provenance dit laquelle elle recopiait : sans ce
            // tampon, la passe suivante re-tomberait dans l'ambiguïté qu'on vient de refuser.
            $adoptee->reconduit_de_id = $sourceId;
            $adoptee->save();
        }

        return $adoptee;
    }

    /**
     * Reconduire la nomenclature budgétaire
     *
     * LECTURES HORS PORTEE : le filtre global `HasExercice` (config/app.php → filter_by_exercice)
     * borne toute requête à l'exercice de session. Posé sur la recopie, il rendait le service sourd
     * aux lignes de la source — il répondait « 0 programme reconduit » comme un succès. Chaque lecture
     * de l'arbre demande donc `sansExercice()` ; les écritures, elles, posent `exercice_id` en dur.
     */
    protected function reconduireNomenclature(Exercice $exerciceSource, Exercice $exerciceCible): void
    {
        $nomenclatures = NomenclatureBudgetaire::sansExercice()
            ->where('exercice_id', $exerciceSource->id)
            ->orderBy('niveau')
            ->orderBy('code')
            ->get();

        foreach ($nomenclatures as $nomenclature) {
            $existe = $this->dejaRecopie(
                NomenclatureBudgetaire::class,
                (int) $nomenclature->id,
                (int) $exerciceCible->id,
                ['code' => $nomenclature->code, 'type' => $nomenclature->type]
            );

            if ($existe) {
                $this->mapping['nomenclatures'][$nomenclature->id] = $existe->id;
                $this->dejaRecopies['nomenclatures']++;
                continue;
            }

            $nouvelle = $nomenclature->replicate();
            $nouvelle->exercice_id = $exerciceCible->id;
            $nouvelle->exercice = $exerciceCible->annee;
            $nouvelle->version = 1;
            $nouvelle->reconduit_de_id = $nomenclature->id;

            // Gérer le parent (mapping)
            if ($nomenclature->parent_id) {
                $nouvelle->parent_id = $this->mapping['nomenclatures'][$nomenclature->parent_id] ?? null;
            }

            $nouvelle->save();

            // Stocker le mapping
            $this->mapping['nomenclatures'][$nomenclature->id] = $nouvelle->id;
            $this->stats['nomenclatures']++;
        }
    }

    /**
     * Reconduire les programmes (et toute la hiérarchie)
     */
    protected function reconduireProgrammes(
        Exercice $exerciceSource,
        Exercice $exerciceCible,
        array $options
    ): void {
        // Récupérer les programmes principaux uniquement
        $programmes = Programme::sansExercice()
            ->where('exercice_id', $exerciceSource->id)
            ->whereNull('parent_id')
            ->where('niveau', 'programme')
            ->orderBy('code')
            ->get();

        foreach ($programmes as $programme) {
            $this->reconduireProgramme($programme, $exerciceCible, $options);
        }
    }

    /**
     * Reconduire un programme (et ses sous-programmes)
     */
    protected function reconduireProgramme(
        Programme $programme,
        Exercice $exerciceCible,
        array $options,
        ?int $parentId = null
    ): void {
        // Dupliquer le programme — ou retrouver celui que la passe précédente a déjà posé.
        $clone = $this->dejaRecopie(
            Programme::class,
            (int) $programme->id,
            (int) $exerciceCible->id,
            ['code' => $programme->code]
        );

        if ($clone) {
            $this->mapping['programmes'][$programme->id] = $clone->id;
            $this->dejaRecopies['programmes']++;
        } else {
            $nouveau = $programme->replicate();
            $nouveau->exercice_id = $exerciceCible->id;
            $nouveau->annee = $exerciceCible->annee;
            $nouveau->parent_id = $parentId;
            $nouveau->reconduit_de_id = $programme->id;

            // `replicate()` laisse `original` vide : toute colonne est donc « dirty », et la garde
            // d'étape 4 de `Programme::boot()` refuse `niveau='sous_programme'` dès qu'il est posé par
            // une écriture neuve. Un parc qui tient encore des sous-programmes hérités voyait la garde
            // refuser le clone, et le rollBack du service effaçait même le programme recopie : la
            // reconduction entière était morte. Rendre l'attribut « propre » dit exactement la vérité :
            // le clone ne CHOISIT pas son niveau, il reçoit celui de la ligne qu'il recopie — et son
            // rattachement non plus (`parent_id` porte la même garde, sur la même hypothèse).
            $nouveau->syncOriginalAttributes(['niveau', 'parent_id']);

            $nouveau->save();

            // Stocker le mapping
            $this->mapping['programmes'][$programme->id] = $nouveau->id;
            $this->stats['programmes']++;
            $clone = $nouveau;
        }

        // Reconduire les sous-programmes — TOUJOURS, même sur un programme adopté : c'est ce qui rend
        // la relance incrémenteuse (l'enfant ajouté après coup dans la source doit passer).
        foreach ($programme->sousProgrammes()->sansExercice()->get() as $sousProgramme) {
            $this->reconduireProgramme($sousProgramme, $exerciceCible, $options, $clone->id);
        }

        // Reconduire les actions de ce programme
        foreach ($programme->actions()->sansExercice()->get() as $action) {
            $this->reconduireAction($action, $exerciceCible, $clone->id, $options);
        }
    }

    /**
     * Reconduire une action
     */
    protected function reconduireAction(
        Action $action,
        Exercice $exerciceCible,
        int $programmeId,
        array $options
    ): void {
        $clone = $this->dejaRecopie(
            Action::class,
            (int) $action->id,
            (int) $exerciceCible->id,
            ['programme_id' => $programmeId, 'code' => $action->code]
        );

        if ($clone) {
            $this->mapping['actions'][$action->id] = $clone->id;
            $this->dejaRecopies['actions']++;
        } else {
            $nouvelle = $action->replicate();
            $nouvelle->exercice_id = $exerciceCible->id;
            $nouvelle->programme_id = $programmeId;
            $nouvelle->reconduit_de_id = $action->id;
            $nouvelle->save();

            // Stocker le mapping
            $this->mapping['actions'][$action->id] = $nouvelle->id;
            $this->stats['actions']++;
            $clone = $nouvelle;
        }

        // Reconduire les activités
        foreach ($action->activites()->sansExercice()->get() as $activite) {
            $this->reconduireActivite($activite, $exerciceCible, $clone->id, $options);
        }
    }

    /**
     * Reconduire une activité
     */
    protected function reconduireActivite(
        Activite $activite,
        Exercice $exerciceCible,
        int $actionId,
        array $options
    ): void {
        $clone = $this->dejaRecopie(
            Activite::class,
            (int) $activite->id,
            (int) $exerciceCible->id,
            ['action_id' => $actionId, 'code' => $activite->code]
        );

        if ($clone) {
            $this->mapping['activites'][$activite->id] = $clone->id;
            $this->dejaRecopies['activites']++;
        } else {
            $nouvelle = $activite->replicate();
            $nouvelle->exercice_id = $exerciceCible->id;
            $nouvelle->action_id = $actionId;
            $nouvelle->reconduit_de_id = $activite->id;
            // `numero` est une clé globale (`activites_numero_unique`) : recopié tel quel, chaque clone
            // redemande le numéro de sa source et la contrainte refuse. Mis à null, le hook `creating`
            // d'`Activite` le fabrique — c'est lui qui connaît le compteur.
            $nouvelle->numero = null;
            $nouvelle->save();

            // Stocker le mapping
            $this->mapping['activites'][$activite->id] = $nouvelle->id;
            $this->stats['activites']++;
            $clone = $nouvelle;
        }

        // Reconduire les tâches — les RACINES seulement. `Activite::taches()` est un `hasMany` sans
        // `whereNull('parent_id')` : sans ce filtre la boucle haute prend la sous-tâche pour une
        // tâche, puis `sousTaches()` la recopie une seconde fois, orpheline de son parent.
        foreach ($activite->taches()->sansExercice()->whereNull('parent_id')->get() as $tache) {
            $this->reconduireTache($tache, $exerciceCible, $clone->id, $options);
        }
    }

    /**
     * Reconduire une tâche (et ses sous-tâches)
     */
    protected function reconduireTache(
        Tache $tache,
        Exercice $exerciceCible,
        int $activiteId,
        array $options,
        ?int $parentId = null
    ): void {
        // La clé d'une tâche est (activité, parent, code) : le code seul ne suffit pas, `T1` désigne
        // une trentaine de lignes du parc. La provenance tranche de toute façon quand deux tâches du
        // même parent portent le même code (mesuré : 9 groupes sur 208 lignes vivantes).
        $clone = $this->dejaRecopie(
            Tache::class,
            (int) $tache->id,
            (int) $exerciceCible->id,
            ['activite_id' => $activiteId, 'parent_id' => $parentId, 'code' => $tache->code]
        );

        if ($clone) {
            $this->mapping['taches'][$tache->id] = $clone->id;
            $this->dejaRecopies['taches']++;
        } else {
            $nouvelle = $tache->replicate();
            $nouvelle->exercice_id = $exerciceCible->id;
            $nouvelle->activite_id = $activiteId;
            $nouvelle->parent_id = $parentId;
            $nouvelle->reconduit_de_id = $tache->id;

            // Ajuster les montants si demandé
            if ($options['ajuster_montants'] && $options['pourcentage_ajustement'] != 0) {
                $facteur = 1 + ($options['pourcentage_ajustement'] / 100);
                $nouvelle->ae = $tache->ae * $facteur;
                $nouvelle->cp = $tache->cp * $facteur;
            }

            // Mapper la nomenclature si elle a été reconduite
            if ($tache->nomenclature_id && isset($this->mapping['nomenclatures'][$tache->nomenclature_id])) {
                $nouvelle->nomenclature_id = $this->mapping['nomenclatures'][$tache->nomenclature_id];
            }

            $nouvelle->save();

            // Stocker le mapping
            $this->mapping['taches'][$tache->id] = $nouvelle->id;
            $this->stats['taches']++;
            $clone = $nouvelle;
        }

        // Les enfants se reconnaissent au parent, jamais au `niveau` : mesuré sur kit_budget, 75 lignes
        // portent `parent_id` avec `niveau = 'tache'` (séquelle de la dé-ramification #77). `sousTaches()`
        // les filtre, et la boucle d'activité ne prend que les `parent_id IS NULL` : ces lignes
        // n'étaient visibles d'aucune des deux, donc jamais recopiées (10 327 054 097 F d'AE).
        foreach (Tache::sansExercice()->where('parent_id', $tache->id)->orderBy('id')->get() as $enfant) {
            $this->reconduireTache($enfant, $exerciceCible, $activiteId, $options, $clone->id);
        }
    }

    /**
     * Reconduire le budget : un classeur dans l'exercice cible, une ligne par ligne du budget source.
     *
     * Ce qui voyage est `getBudgetRectifieReel()` — initial + virements exécutés + mouvements de
     * collectifs ADOPTÉS — et non `budget_initial`. Le budget reconduit d'un exercice clos est son
     * collectif voté : mesuré sur kit_budget, les deux diffèrent de 2 241 134 964 F
     * (13 282 948 811 → 15 524 083 775) pour 157 lignes. Reprendre l'initial rouvrirait 2027 en
     * dessous des crédits réellement votés — c'est déjà le défaut que produisait l'affichage du rapport budget
     * programme triennal (le repli sur `budget_initial` dans `BudgetProgrammeService::getPrevision()`, classe
     * supprimée par #135⑦ avec l'état triennal).
     *
     * Les flux d'exécution (engage/ordonne/liquide/paye) ne passent pas : ils statuent sur la source.
     * Une ligne neuve voit `calculerMontants()` (crochet `saving` du modèle) poser
     * `budget_rectifie = budget_initial` et les deux disponibles avec — la formule vient du modèle,
     * aucune valeur n'est inventée ici.
     *
     * La reconnaissance se fait au CODE de nomenclature, pas à une colonne de provenance :
     * `lignes_budgetaires` n'en porte pas, et ici le code EST une clé sûre — l'index
     * `nomenclature_exercice_code_type_active` est UNIQUE `(exercice_id, code, type) WHERE deleted_at
     * IS NULL`, donc un code désigne une seule ligne de la nomenclature cible. Le code est aussi la
     * règle métier du modèle : `interdireDoublonDeCode()` refuse deux lignes du même code dans un même
     * budget, donc indexer la recopie sur autre chose (l'id de nomenclature, que la unique
     * `lignes_budgetaires_budget_nomenclature_active` autorise pourtant) laisserait deux lignes
     * identiques à l'écran.
     *
     * Le stock de codes déjà posés se lit sur les TABLES, en une requête : `LigneBudgetaire::doublonDeCode()`
     * est pourtant devenu sourd à la portée de session (son `whereHas('nomenclature')` passe par
     * `sansExercice()` — corrigé sous ②.5, témoin `harnais/doublon_portee_exercice.php`), mais il répond
     * ligne par ligne. Appeler l'helper 157 fois au lieu de charger une fois la liste ferait dépendre la
     * relance du nombre de requêtes, alors que c'est le même ensemble de codes qu'il faut connaître.
     */
    protected function reconduireBudget(Exercice $exerciceSource, Exercice $exerciceCible): void
    {
        $budgetSource = $this->budgetDeReference($exerciceSource);

        if (! $budgetSource) {
            return;
        }

        $dejaUnClasseur = Budget::sansExercice()
            ->where('exercice_id', $exerciceCible->id)
            ->exists();

        $budgetCible = $this->budgetCible($exerciceSource, $exerciceCible, $budgetSource);

        if ($dejaUnClasseur) {
            $this->dejaRecopies['budgets']++;
        } else {
            $this->stats['budgets']++;
        }

        $codesDejaPoses = DB::table('lignes_budgetaires as lb')
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 'lb.nomenclature_id')
            ->whereNull('lb.deleted_at')
            ->whereNull('n.deleted_at')
            ->where('lb.budget_id', $budgetCible->id)
            ->pluck('n.code')
            ->all();

        // `sansExercice()` sur la nomenclature : la portée de session rendrait sourd à la source dès
        // qu'on recopie un autre exercice que celui affiché (2025 → 2026 depuis un écran en 2026).
        // `withTrashed()` : une ligne source pendue à une imputation jetée en corbeille doit être Nommée
        // avec son code, pas seulement « nomenclature absente » (mesuré : ligne 163 → 641903, id 296
        // corbeillé le 11/10/2026, pendant que 641903 vit sous les ids 304 et 750).
        foreach ($budgetSource->lignesBudgetaires()
            ->with(['nomenclature' => fn ($q) => $q->sansExercice()->withTrashed()])
            ->orderBy('id')->get() as $ligne) {
            $nomenclature = $ligne->nomenclature;

            if (! $nomenclature) {
                $this->lignesBudgetSansCible[] = "ligne {$ligne->id} : aucune imputation au bout";
                continue;
            }

            if (! $nomenclature->code) {
                $this->lignesBudgetSansCible[] = "ligne {$ligne->id} : imputation sans code";
                continue;
            }

            if ($nomenclature->trashed()) {
                $this->lignesBudgetSansCible[] = "ligne {$ligne->id} {$nomenclature->code} : son imputation (n°"
                    . $nomenclature->id . ') est en corbeille le '
                    . date('d/m/Y', strtotime((string) $nomenclature->deleted_at))
                    . ' — la recopie ne réactive pas une imputation morte';
                continue;
            }

            $imputation = NomenclatureBudgetaire::sansExercice()
                ->where('exercice_id', $exerciceCible->id)
                ->where('code', $nomenclature->code)
                ->where('type', $nomenclature->type)
                ->first();

            if (! $imputation) {
                $this->lignesBudgetSansCible[] = "ligne {$ligne->id} {$nomenclature->code}";
                continue;
            }

            if (in_array($nomenclature->code, $codesDejaPoses, true)) {
                $this->dejaRecopies['lignes_budgetaires']++;
                continue;
            }

            (new LigneBudgetaire([
                'budget_id'           => $budgetCible->id,
                'nomenclature_id'     => $imputation->id,
                'budget_initial'      => round((float) $ligne->getBudgetRectifieReel(), 2),
                'virements_entrants'  => 0,
                'virements_sortants'  => 0,
                'engage'              => 0,
                'ordonne'             => 0,
                'liquide'             => 0,
                'paye'                => 0,
                'montant_initial'     => 0,
                'est_issue_collectif' => false,
                'observations'        => 'Reconduit du budget ' . $budgetSource->code . ' : dotation finale '
                    . $exerciceSource->annee . '.',
            ]))->save();

            $this->stats['lignes_budgetaires']++;
        }

        // L'arithmetic du classeur se relit sur ses lignes : c'est `recalculerTotaux()` qui le dit.
        $budgetCible->recalculerTotaux();
    }

    /**
     * Le classeur dont on recopie les crédits : le budget courant de l'exercice.
     *
     * Plusieurs budgets vivants ne se départagent pas ici — lequel porte les crédits votés est une
     * décision, pas un tri. `first()` recopierait un classeur au hasard et le rollBack du service
     * emporterait la recopie des tâches déjà posées, donc on refuse en les nommant.
     */
    protected function budgetDeReference(Exercice $exercice): ?Budget
    {
        $vivants = Budget::sansExercice()
            ->where('exercice_id', $exercice->id)
            ->orderBy('id')
            ->get();

        if ($vivants->isEmpty()) {
            return null;
        }

        $actifs = $vivants->where('actif', true);

        if ($actifs->count() > 1 || ($actifs->isEmpty() && $vivants->count() > 1)) {
            throw new \RuntimeException(
                'Reconduction du budget refusée : ' . $vivants->count() . ' budgets vivants pour l\'exercice '
                . $exercice->annee . ' (' . $vivants->map(
                    fn ($b) => "n°{$b->id} {$b->code}" . ($b->actif ? ', actif' : '')
                )->implode(', ') . '). Lequel porte la dotation à reconduire ? Laissez-en un seul actif.'
            );
        }

        return $actifs->first() ?? $vivants->first();
    }

    /**
     * Le classeur qui reçoit la recopie — celui de l'exercice cible s'il existe, sinon créé ici.
     *
     * Un budget par exercice : `budgets.code` est UNIQUE sans exclure la corbeille, et l'écran
     * `BudgetResource` n'offre que quatre statuts, `elaboration` par défaut. Le nouveau classeur naît
     * NON ACTIF, volontairement : une bonne dizaine d'écrans listent `Budget::where('actif', true)`
     * SANS portée d'exercice (engagements, BC, DA, ordonnances, virements…), donc un 2027 actif
     * ajouterait un choix à trancher au milieu de la saisie de 2026.
     */
    protected function budgetCible(Exercice $exerciceSource, Exercice $exerciceCible, Budget $budgetSource): Budget
    {
        $existants = Budget::sansExercice()
            ->where('exercice_id', $exerciceCible->id)
            ->orderBy('id')
            ->get();

        if ($existants->count() > 1) {
            throw new \RuntimeException(
                'Reconduction du budget refusée : ' . $existants->count() . ' budgets vivants dans l\'exercice '
                . $exerciceCible->annee . ' (' . $existants->map(fn ($b) => "n°{$b->id} {$b->code}")->implode(', ')
                . '). Dans lequel recopier la dotation ? Laissez-en un seul.'
            );
        }

        if ($existants->isNotEmpty()) {
            return $existants->first();
        }

        // Le nomme du source, année remplacée : un parc qui écrit « BP 2026 » obtient « BP 2027 ».
        $code = str_replace((string) $budgetSource->exercice, (string) $exerciceCible->annee, (string) $budgetSource->code);

        if ($code === $budgetSource->code) {
            $code = 'BUD-' . $exerciceCible->annee;
        }

        $prenu = Budget::withTrashed()->where('code', $code)->first();

        if ($prenu) {
            throw new \RuntimeException(
                "Reconduction du budget refusée : le code {$code} est déjà porté par le budget n°{$prenu->id}"
                . ($prenu->deleted_at ? ", jeté en corbeille le {$prenu->deleted_at}" : '') . '.'
                . ' La clef `budgets.code` n\'exclut pas la corbeille : restaure-le (page Corbeille) ou'
                . ' renomme-le, puis relance.'
            );
        }

        $nouveau = new Budget([
            'exercice_id' => $exerciceCible->id,
            'exercice'    => $exerciceCible->annee,
            'code'        => $code,
            'libelle'     => str_replace((string) $budgetSource->exercice, (string) $exerciceCible->annee,
                (string) $budgetSource->libelle),
            'statut'      => 'elaboration',
            'actif'       => false,
        ]);
        $nouveau->save();

        return $nouveau;
    }

    /**
     * Reconduire la prévision de recettes : un document dans l'exercice cible, une ligne par ligne
     * vivante de la prévision source, et les douze mois de chaque ligne neuve.
     *
     * Ce qui voyage est `getMontantRectifieReel()` — prévision initiale + mouvements de recettes des
     * collectifs ADOPTÉS — la dotation FINALE 2026, symétrique de `getBudgetRectifieReel()` côté
     * dépense. Mesuré sur kit_budget : 15 524 083 775 F de rectifié contre 16 182 948 811 F d'initial
     * (658 865 036 F de retraits en cours d'année). Reprendre l'initial ouvrirait 2027 avec des recettes
     * que le collectif 2026 a pourtant supprimées, et déséquilibrerait un budget qui, lui, passe à
     * l'identique. `montant_recouvre` (13 040 315 055 F) ne voyage pas : la ligne neuve n'a rien
     * encaissé, et le recouvrement se constate dans l'année cible.
     *
     * La clé de reconnaissance est le CODE (`code_nomenclature`, dénormalisé sur la ligne) : l'index
     * `lignes_prev_recettes_prevision_code_active` est UNIQUE `(prevision_recette_id, code_nomenclature)
     * WHERE deleted_at IS NULL`, donc un code ne désigne qu'une ligne de la prévision cible — et c'est
     * déjà la règle métier du modèle, `interdireDoublonDeCode()` refusant deux lignes du même code dans
     * la même prévision. `lignes_previsions_recettes` ne porte pas de colonne de provenance.
     *
     * Les douze mois ne sont pas écrits ici : `LignePrevisionRecetteObserver::created()` appelle
     * `alignerMensuelles()`, qui pose la répartition au douzième et recalcule écart / taux / cumulés.
     * Le service ne fait que CONTRÔLER le résultat sur la table et nommer la ligne qui n'aurait pas ses
     * douze mois — l'observateur capture son exception dans un `\Log::warning`, donc « ligne créée » ne
     * veut pas dire « saisie mensuelle ouverte ».
     *
     * `sansExercice()` partout où la portée de session parlerait : `PrevisionRecette` utilise le trait,
     * et la nomenclature aussi. Le modèle de ligne, lui, ne porte pas la portée.
     */
    protected function reconduireRecettes(Exercice $exerciceSource, Exercice $exerciceCible): void
    {
        $previsionSource = $this->previsionDeReference($exerciceSource);

        if (! $previsionSource) {
            return;
        }

        $dejaUnDocument = PrevisionRecette::sansExercice()
            ->where('exercice_id', $exerciceCible->id)
            ->exists();

        $previsionCible = $this->previsionCible($exerciceSource, $exerciceCible, $previsionSource);

        if ($dejaUnDocument) {
            $this->dejaRecopies['previsions_recettes']++;
        } else {
            $this->stats['previsions_recettes']++;
        }

        $codesDejaPoses = DB::table('lignes_previsions_recettes')
            ->whereNull('deleted_at')
            ->where('prevision_recette_id', $previsionCible->id)
            ->pluck('code_nomenclature')
            ->all();

        // `withTrashed()` sur l'imputation : une ligne source pendue à une nomenclature jetée en corbeille
        // doit être Nommée avec son code, pas comptée comme une recette reconduite de plus.
        foreach ($previsionSource->lignesPrevisions()
            ->with(['nomenclature' => fn ($q) => $q->sansExercice()->withTrashed()])
            ->orderBy('id')->get() as $ligne) {
            $nomenclature = $ligne->nomenclature;

            if (! $nomenclature) {
                $this->lignesRecetteSansCible[] = "ligne {$ligne->id} : aucune imputation au bout";
                continue;
            }

            $code = $ligne->code_nomenclature ?: $nomenclature->code;

            if (! $code) {
                $this->lignesRecetteSansCible[] = "ligne {$ligne->id} : imputation sans code";
                continue;
            }

            if ($nomenclature->trashed()) {
                $this->lignesRecetteSansCible[] = "ligne {$ligne->id} $code : son imputation (n°"
                    . $nomenclature->id . ') est en corbeille le '
                    . date('d/m/Y', strtotime((string) $nomenclature->deleted_at))
                    . ' — la recopie ne réactive pas une imputation morte';
                continue;
            }

            $imputation = NomenclatureBudgetaire::sansExercice()
                ->where('exercice_id', $exerciceCible->id)
                ->where('code', $code)
                ->where('type', $nomenclature->type)
                ->first();

            if (! $imputation) {
                $this->lignesRecetteSansCible[] = "ligne {$ligne->id} $code";
                continue;
            }

            if (in_array($code, $codesDejaPoses, true)) {
                $this->dejaRecopies['lignes_recettes']++;
                continue;
            }

            // Le `creating` du modèle remplit `montant_rectifie` depuis l'initial quand il est vide, et
            // le `saving` en déduit écart et taux : aucune de ces colonnes n'est calculée ici.
            // `code_nomenclature` et `libelle_nomenclature` sont passés EN DUR parce que le même hook
            // relit la nomenclature par `find()` — sous la portée de session, l'imputation de l'année
            // cible y devient invisible et le hook répond « Nomenclature budgétaire introuvable ».
            $nouvelle = new LignePrevisionRecette([
                'prevision_recette_id'  => $previsionCible->id,
                'nomenclature_id'       => $imputation->id,
                'code_nomenclature'     => $imputation->code,
                'libelle_nomenclature'  => $imputation->libelle,
                'montant_prevu_initial' => round((float) $ligne->getMontantRectifieReel(), 2),
                'montant_recouvre'      => 0,
                'ordre'                 => $ligne->ordre,
                'actif'                 => true,
                'est_issue_collectif'   => false,
                'observations'          => 'Reconduit de la prévision ' . $previsionSource->code
                    . ' : dotation finale ' . $exerciceSource->annee . '.',
            ]);
            $nouvelle->save();

            $codesDejaPoses[] = $code;
            $this->stats['lignes_recettes']++;

            $mois = DB::table('previsions_recettes_mensuelles')
                ->whereNull('deleted_at')
                ->where('ligne_prevision_recette_id', $nouvelle->id)
                ->count();

            if ($mois !== 12) {
                $this->lignesRecetteSansCible[] = "ligne {$nouvelle->id} $code : {$mois} prévision(s) mensuelle(s) au lieu de 12"
                    . ' — la ligne est posée, sa répartition annuelle non';
                continue;
            }

            $this->stats['mensuelles_recettes'] += $mois;
        }
    }

    /**
     * La prévision dont on recopie les recettes : le document courant de l'exercice.
     *
     * Comme pour le classeur, deux documents vivants ne se départagent pas ici — lequel porte les
     * prévisions votées est une décision. `first()` recopierait un document au hasard et le rollBack du
     * service emporterait la recopie du budget déjà posée : on refuse en les nommant.
     */
    protected function previsionDeReference(Exercice $exercice): ?PrevisionRecette
    {
        $vivantes = PrevisionRecette::sansExercice()
            ->where('exercice_id', $exercice->id)
            ->orderBy('id')
            ->get();

        if ($vivantes->isEmpty()) {
            return null;
        }

        $actives = $vivantes->where('actif', true);

        if ($actives->count() > 1 || ($actives->isEmpty() && $vivantes->count() > 1)) {
            throw new \RuntimeException(
                'Reconduction des recettes refusée : ' . $vivantes->count() . ' prévisions vivantes pour l\'exercice '
                . $exercice->annee . ' (' . $vivantes->map(
                    fn ($p) => "n°{$p->id} {$p->code}" . ($p->actif ? ', active' : '')
                )->implode(', ') . '). Laquelle porte les prévisions à reconduire ? Laissez-en une seule active.'
            );
        }

        return $actives->first() ?? $vivantes->first();
    }

    /**
     * Le document qui reçoit la recopie — celui de l'exercice cible s'il existe, sinon créé ici.
     *
     * `previsions_recettes.code` est UNIQUE sans exclure la corbeille : le code hérité de la source,
     * année remplacée, peut donc être retenu par un document jeté — il est nommé, pas écrasé.
     *
     * Le nouveau document naît EN ÉLABORATION et NON ACTIF, comme le classeur du budget :
     * `PrevisionRecette::estModifiable()` n'accepte la saisie que sur `elaboration`, donc un document
     * recopié « adopté » serait figé dès l'écriture ; et les écrans de collectif prennent
     * `$exercice->previsionRecettes()->where('actif', true)`, donc l'activer serait le proposer aux
     * mouvements d'un autre exercice avant que l'opérateur l'ait validé.
     */
    protected function previsionCible(
        Exercice $exerciceSource,
        Exercice $exerciceCible,
        PrevisionRecette $previsionSource
    ): PrevisionRecette {
        $existants = PrevisionRecette::sansExercice()
            ->where('exercice_id', $exerciceCible->id)
            ->orderBy('id')
            ->get();

        if ($existants->count() > 1) {
            throw new \RuntimeException(
                'Reconduction des recettes refusée : ' . $existants->count() . ' prévisions vivantes dans l\'exercice '
                . $exerciceCible->annee . ' (' . $existants->map(fn ($p) => "n°{$p->id} {$p->code}")->implode(', ')
                . '). Dans laquelle recopier les prévisions ? Laissez-en une seule.'
            );
        }

        if ($existants->isNotEmpty()) {
            return $existants->first();
        }

        $code = str_replace(
            (string) $previsionSource->exercice,
            (string) $exerciceCible->annee,
            (string) $previsionSource->code
        );

        if ($code === $previsionSource->code) {
            $code = 'PREV-REC-' . $exerciceCible->annee;
        }

        // `sansExercice()` : la clef est globale, la portée de session rendrait sourd au document
        // corbeillé de l'année cible et l'INSERT suivant casserait sur l'index unique.
        $prenu = PrevisionRecette::sansExercice()->withTrashed()->where('code', $code)->first();

        if ($prenu) {
            throw new \RuntimeException(
                "Reconduction des recettes refusée : le code {$code} est déjà porté par la prévision n°{$prenu->id}"
                . ($prenu->deleted_at ? ", jetée en corbeille le {$prenu->deleted_at}" : '') . '.'
                . ' La clef `previsions_recettes.code` n\'exclut pas la corbeille : restaure-la (page'
                . ' Corbeille) ou renomme-la, puis relance.'
            );
        }

        $nouvelle = new PrevisionRecette([
            'exercice_id' => $exerciceCible->id,
            'exercice'    => $exerciceCible->annee,
            'code'        => $code,
            'libelle'     => str_replace(
                (string) $exerciceSource->annee,
                (string) $exerciceCible->annee,
                (string) $previsionSource->libelle
            ),
            'statut'      => 'elaboration',
            'actif'       => false,
        ]);
        $nouvelle->save();

        return $nouvelle;
    }

    /**
     * Obtenir le message de succès
     */
    protected function getMessageSucces(bool $dejaConduite = false): string
    {
        // Le marqueur est LU ici : « effectuée avec succès » seul ne disait pas si la passe recopiait
        // tout ou ne ramenait que des lignes déjà en place (défaut A3 de ②.4).
        $message = $dejaConduite
            ? "Relance incrémenteuse terminée :\n"
            : "Reconduction effectuée avec succès :\n";
        $message .= "- {$this->stats['programmes']} programme(s)\n";
        $message .= "- {$this->stats['actions']} action(s)\n";
        $message .= "- {$this->stats['activites']} activité(s)\n";
        $message .= "- {$this->stats['taches']} tâche(s)\n";

        if ($this->stats['nomenclatures'] > 0) {
            $message .= "- {$this->stats['nomenclatures']} nomenclature(s)\n";
        }

        if ($this->stats['budgets'] > 0 || $this->stats['lignes_budgetaires'] > 0) {
            $message .= "- {$this->stats['budgets']} classeur(s) budgétaire(s) et "
                . "{$this->stats['lignes_budgetaires']} ligne(s) de crédits\n";
        }

        if ($this->stats['previsions_recettes'] > 0 || $this->stats['lignes_recettes'] > 0) {
            $message .= "- {$this->stats['previsions_recettes']} prévision(s) de recettes, "
                . "{$this->stats['lignes_recettes']} ligne(s) et {$this->stats['mensuelles_recettes']} mois répartis\n";
        }

        // Des lignes source restées sans écriture ne sont pas un succès muet : c'est la masse qui
        // manquerait au budget 2027. Autant de noms que possible, mais la notification Filament n'est
        // pas une console — au-delà, le compte et le détail sont dans le rapport retourné.
        if ($this->lignesBudgetSansCible !== []) {
            $montres = array_slice($this->lignesBudgetSansCible, 0, 12);
            $message .= '- ' . count($this->lignesBudgetSansCible)
                . ' ligne(s) source sans écriture dans la cible : ' . implode(', ', $montres)
                . (count($this->lignesBudgetSansCible) > 12 ? ' …' : '') . "\n";
        }

        // Côté recettes, la liste comprend aussi la ligne posée mais restée sans ses douze mois :
        // incomplète, elle se dit de la même façon.
        if ($this->lignesRecetteSansCible !== []) {
            $montres = array_slice($this->lignesRecetteSansCible, 0, 12);
            $message .= '- ' . count($this->lignesRecetteSansCible)
                . ' ligne(s) de recette source sans écriture complète dans la cible : ' . implode(', ', $montres)
                . (count($this->lignesRecetteSansCible) > 12 ? ' …' : '') . "\n";
        }

        // Une relance qui ne RAMÈNE rien doit se lire comme telle : « succès » seul ne distinguait
        // pas 0 ligne recopiée de 5 000 (défaut I6b), et l'opérateur ne savait pas si sa seconde
        // passe avait travaillé.
        $deja = array_filter($this->dejaRecopies);
        if ($deja !== []) {
            $message .= '- déjà en place, non recopiés : '
                . implode(', ', array_map(
                    fn ($nom, $nb) => "$nb $nom",
                    array_keys($deja),
                    array_values($deja)
                )) . "\n";
        }

        return $message;
    }

    /**
     * Obtenir les lignes de la source déjà présentes dans la cible (relance incrémente).
     */
    public function getDejaRecopies(): array
    {
        return $this->dejaRecopies;
    }

    /**
     * Les options telles que la passe les applique.
     *
     * Une seule définition pour le service et pour les deux surfaces qui préviennent (commande, modal) :
     * afficher « nomenclature : non » alors que la recopie du budget vient de l'imposer ferait annoncer
     * un aperçu différent de ce qui est écrit.
     *
     * Le budget et les recettes imposent la même chose : leurs lignes à tous deux s'accrochent à
     * l'imputation de l'année cible, par son code. Sans nomenclature reconduite, la passe écrirait un
     * classeur et une prévision vides, qu'elle annoncerait comme un succès.
     */
    public static function optionsEffectives(array $options): array
    {
        if (($options['reconduire_budget'] ?? true) || ($options['reconduire_recettes'] ?? true)) {
            $options['reconduire_nomenclature'] = true;
        }

        return $options;
    }

    /**
     * La phrase d'aperçu du budget, des deux côtés du classeur.
     *
     * `apercuLignes()` ne convient pas ici : il indexe sur `reconduit_de_id`, colonne que
     * `budgets` et `lignes_budgetaires` ne portent pas. La reconnaissance de ces lignes se fait au code
     * de nomenclature, donc l'aperçu doit dire le classeur, pas une provenance.
     *
     * Requêtes sur les TABLES : dans le modal, la portée `HasExercice` borne la nomenclature à
     * l'exercice de session et masquerait les lignes du classeur cible.
     */
    public static function apercuBudget(Exercice $source, ?Exercice $cible): string
    {
        $vivants = fn (int $exerciceId) => DB::table('budgets')
            ->whereNull('deleted_at')
            ->where('exercice_id', $exerciceId)
            ->orderBy('id')
            ->get();

        $source_vivants = $vivants($source->id);

        if ($source_vivants->isEmpty()) {
            return "aucun budget vivant dans {$source->annee} — rien à reconduire";
        }

        if ($source_vivants->count() > 1) {
            return $source_vivants->count() . " budgets vivants dans {$source->annee} ("
                . $source_vivants->pluck('code')->implode(', ') . ') : la passe refuse, laissez-en un seul';
        }

        $budgetSource = $source_vivants->first();
        $nbSource = DB::table('lignes_budgetaires')
            ->whereNull('deleted_at')
            ->where('budget_id', $budgetSource->id)
            ->count();

        $entete = "{$budgetSource->code} ({$nbSource} lignes) dans {$source->annee}";

        if (! $cible) {
            return "$entete · cible non choisie";
        }

        $cible_vivants = $vivants($cible->id);

        if ($cible_vivants->isEmpty()) {
            return "$entete · {$cible->annee} sans classeur : la passe en crée un (non actif, en élaboration)";
        }

        if ($cible_vivants->count() > 1) {
            return $entete . ' · ' . $cible_vivants->count() . " classeurs dans {$cible->annee} ("
                . $cible_vivants->pluck('code')->implode(', ') . ') : la passe refuse, laissez-en un seul';
        }

        $classeur = $cible_vivants->first();
        $dejaPosees = DB::table('lignes_budgetaires as lb')
            ->join('nomenclature_budgetaire as n', 'n.id', '=', 'lb.nomenclature_id')
            ->whereNull('lb.deleted_at')
            ->whereNull('n.deleted_at')
            ->where('lb.budget_id', $classeur->id)
            ->count();

        return "$entete · {$classeur->code} dans {$cible->annee} ({$dejaPosees} ligne(s) déjà posée(s))";
    }

    /**
     * La phrase d'aperçu de la prévision de recettes, des deux côtés du classeur.
     *
     * Même raison que `apercuBudget()` : `apercuLignes()` indexe sur `reconduit_de_id`, colonne que
     * `previsions_recettes` et `lignes_previsions_recettes` ne portent pas — la reconnaissance se fait
     * au document d'un côté, au code de nomenclature de l'autre.
     */
    public static function apercuRecettes(Exercice $source, ?Exercice $cible): string
    {
        $vivantes = fn (int $exerciceId) => DB::table('previsions_recettes')
            ->whereNull('deleted_at')
            ->where('exercice_id', $exerciceId)
            ->orderBy('id')
            ->get();

        $source_vivantes = $vivantes($source->id);

        if ($source_vivantes->isEmpty()) {
            return "aucune prévision de recettes vivante dans {$source->annee} — rien à reconduire";
        }

        if ($source_vivantes->count() > 1) {
            return $source_vivantes->count() . " prévisions vivantes dans {$source->annee} ("
                . $source_vivantes->pluck('code')->implode(', ') . ') : la passe refuse, laissez-en une seule';
        }

        $previsionSource = $source_vivantes->first();
        $nbSource = DB::table('lignes_previsions_recettes')
            ->whereNull('deleted_at')
            ->where('prevision_recette_id', $previsionSource->id)
            ->count();

        $entete = "{$previsionSource->code} ({$nbSource} lignes) dans {$source->annee}";

        if (! $cible) {
            return "$entete · cible non choisie";
        }

        $cible_vivantes = $vivantes($cible->id);

        if ($cible_vivantes->isEmpty()) {
            return "$entete · {$cible->annee} sans prévision de recettes : la passe en crée une"
                . ' (non active, en élaboration)';
        }

        if ($cible_vivantes->count() > 1) {
            return $entete . ' · ' . $cible_vivantes->count() . " prévisions dans {$cible->annee} ("
                . $cible_vivantes->pluck('code')->implode(', ') . ') : la passe refuse, laissez-en une seule';
        }

        $document = $cible_vivantes->first();
        $dejaPosees = DB::table('lignes_previsions_recettes')
            ->whereNull('deleted_at')
            ->where('prevision_recette_id', $document->id)
            ->count();

        return "$entete · {$document->code} dans {$cible->annee} ({$dejaPosees} ligne(s) déjà posée(s))";
    }

    /**
     * La phrase d'aperçu d'un type de ligne, des DEUX côtés du classeur.
     *
     * Le modal et la commande ne comptaient que la source : une relance qui ne ramenait rien
     * s'annonçait comme un premier lancement, et l'opérateur ne voyait pas ce que la cible tient déjà
     * (défauts E2c / E4 de ②.4). La provenance rend le nombre lisible AVANT de lancer.
     *
     * Les lignes en corbeille ne comptent pas, des deux côtés : la recopie les ignore et en refabrique
     * de neuves (série T de ②.4c-1).
     */
    public static function apercuLignes(string $modele, Exercice $source, ?Exercice $cible): string
    {
        $dunExercice = fn (?int $id) => $modele::sansExercice()->where('exercice_id', $id);

        $nbSource = $dunExercice($source->id)->count();

        if (! $cible) {
            return "{$nbSource} dans {$source->annee} · cible non choisie";
        }

        $nbCible = $dunExercice($cible->id)->count();
        $nbDeja = $modele::sansExercice()
            ->where('exercice_id', $cible->id)
            ->whereIn('reconduit_de_id', $dunExercice($source->id)->pluck('id'))
            ->count();

        return "{$nbSource} dans {$source->annee} · {$nbCible} dans {$cible->annee}"
            . ", dont {$nbDeja} déjà recopiés de {$source->annee}";
    }

    /**
     * Obtenir les statistiques
     */
    public function getStats(): array
    {
        return $this->stats;
    }
}

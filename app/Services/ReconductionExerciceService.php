<?php

namespace App\Services;

use App\Models\Exercice;
use App\Models\Programme;
use App\Models\Action;
use App\Models\Activite;
use App\Models\Tache;
use App\Models\NomenclatureBudgetaire;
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
    ];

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
            'ajuster_montants' => false,
            'pourcentage_ajustement' => 0,
        ], $options);

        // Réinitialiser le mapping et stats
        $this->mapping = [];
        $this->stats = [
            'programmes' => 0,
            'actions' => 0,
            'activites' => 0,
            'taches' => 0,
            'nomenclatures' => 0,
        ];
        $this->dejaRecopies = array_fill_keys(array_keys($this->dejaRecopies), 0);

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

            // 3. Marquer la reconduction comme effectuée
            $exerciceCible->reconduction_effectuee = true;
            $exerciceCible->exercice_source_id = $exerciceSource->id;
            $exerciceCible->save();

            DB::commit();

            return [
                'success' => true,
                'stats' => $this->stats,
                'deja_recopies' => $this->dejaRecopies,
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

        // Reconduire les sous-tâches
        foreach ($tache->sousTaches()->sansExercice()->get() as $sousTache) {
            $this->reconduireTache($sousTache, $exerciceCible, $activiteId, $options, $clone->id);
        }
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

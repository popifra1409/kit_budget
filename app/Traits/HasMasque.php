<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #177 — masquer une ligne de la programmation, et par elle toute sa branche.
 *
 * Le masque n'est pas `actif`. Mesuré sur kit_budget : 24 activités et 2 tâches portent déjà
 * `actif = false`, et `scopeActives()` n'est appelé par aucune ligne du produit — la colonne
 * dit « cette ligne peut- encore équiper un document neuf », pas « cette ligne se voit-elle
 * dans les états ». Rendre `actif` visible aurait fait disparaître ces 26 lignes de tous les
 * états au déploiement, sans que personne ne l'ait demandé.
 *
 * La mécanique est celle de HasCorbeille (jeter / entraîner / revenir par le jeton), avec trois
 * écarts, chacun pour une raison :
 *
 * 1. Le jeton est FRAPPÉ NEUF à chaque geste et le balayage comme l'effacement sont Bornés à
 *    l'exercice de la ligne gestuelle. La reconduction réplique les colonnes (`replicate()`
 *    n'est surchargé nulle part) : le jeton 2026 se retrouve copié sur la branche 2027. Non
 *    borné, démasquer une action de 2026 aurait fait réapparaître les activités de 2027.
 * 2. Un enfant DÉJÀ masqué n'est pas re-frappé : son jeton est celui du geste de l'utilisateur,
 *    et démasquer le parent ne doit pas défaire un geste plus ancien et plus précis.
 * 3. Affiche refusée tant qu'un ascendant est masqué : sans cette porte, afficher une tâche
 *    rendrait une ligne visible au milieu d'une branche que l'écran ne montre plus.
 *
 * Deux hypothèques, comme pour la corbeille : la table porte `masquee` + `masque_group`
 * (2026_12_08_000002), et le modèle définit `motifsDesactivation()` (#72) — c'est la règle
 * « non utilisée pendant l'exercice » qui autorise le geste.
 */
trait HasMasque
{
    /**
     * Relations `hasMany` dont les lignes se masquent avec le parent. À redéfinir dans chaque
     * modèle câblé. Un pivot n'y a rien à faire : la relation rend l'autre bout, pas la ligne
     * de jointure.
     */
    public static function masqueEnfants(): array
    {
        return [];
    }

    /** Relations `belongsTo` dont le masque tient cette ligne masquée. */
    public static function masqueAscendants(): array
    {
        return [];
    }

    /**
     * Le mot que l'utilisateur lit dans le refus d'afficher : « l'activité », pas « Activite ».
     * Le nom seul ne dit pas dans quelle liste aller, et l'article fait la phrase. À surcharger
     * dans chaque modèle câblé (le défaut, basename minuscule, reste lisible sur une table neuve).
     */
    public static function masqueNom(): string
    {
        return mb_strtolower(class_basename(static::class));
    }

    /**
     * Pont public sur la colonne d'exercice : le balayage descend chez l'ENFANT, dont
     * `getExerciceColumn()` est protégée, et une portée protégée ne se lit pas de travers.
     */
    public static function colonneExercice(): string
    {
        return static::getExerciceColumn();
    }

    /** Ce qu'un état doit rendre : la branche que personne n'a masquée. */
    public function scopeNonMasquees($query)
    {
        return $query->where('masquee', false);
    }

    public function estMasquee(): bool
    {
        return $this->masquee === true;
    }

    /**
     * Motif qui empêche de masquer — null = masquable. Un ascendant masqué n'est pas un motif :
     * la branche l'est déjà, et le geste reste permis (il ne fera que ne rien ajouter).
     */
    public function motifMasquage(): ?string
    {
        $motifs = $this->motifsDesactivation();

        return $motifs === [] ? null : implode(' ; ', $motifs);
    }

    /**
     * Masquer la ligne et entraîner sa branche. Retourne le nombre de lignes frappées, pour que
     * l'écran dise ce qu'il vient de faire disparaître.
     *
     * @throws \RuntimeException la ligne est utilisée : c'est le refus de #72, et lui seul.
     */
    public function masquer(): int
    {
        $motif = $this->motifMasquage();
        if ($motif !== null) {
            throw new \RuntimeException("Masque refusé, la ligne est utilisée : $motif.");
        }

        // Le jeton se relit sur l'instance : une ligne déjà masquée par ce geste garde le même,
        // sinon sa branche porterait deux jetons et n'en aurait plus qu'à moitié.
        return DB::transaction(
            fn (): int => $this->masquerDepuis($this->masque_group ?: (string) Str::uuid())
        );
    }

    /**
     * Le query builder de BASE de la table, hors portées : l'écriture du masque.
     *
     * PUBLIQUE pour la même raison que `masquerDepuis()` — la descente frappe une classe voisine,
     * et une méthode privée ou protégée d'un trait appartient à la classe qui l'a recopiée.
     *
     * Ni `save()` ni `Eloquent\Builder::update()` : le second ajoute `updated_at` tout seul
     * (`addUpdatedAtColumn()`) et le premier rejouerait les hooks `saving`. Or masquer n'est pas
     * modifier la ligne : une programmation masquée ne doit ni remonter dans les listes triées sur
     * « modifié le », ni contredire l'historique. La corbeille, elle, touche `updated_at` à dessein
     * — jeter une ligne EST une modification.
     */
    public function ecritureMasque(): \Illuminate\Database\Query\Builder
    {
        return $this->newQueryWithoutScopes()->getQuery();
    }

    /**
     * Frappe cette ligne, puis descend dans ses enfants déclarés, borné à son exercice.
     *
     * PUBLIQUE alors que rien à l'écran ne l'appelle : une méthode protégée d'un trait est
     * RECOPIÉE dans chaque classe qui l'utilise, donc `Action::masquerDepuis()` n'a pas accès à
     * celle de `Activite` — la descente s'arrête à la première marche. Le type du balayage est
     * `Model` et non `self` pour la même raison : `self`, dans un trait, est la classe gestuelle,
     * et l'enfant est d'une autre.
     */
    public function masquerDepuis(string $jeton): int
    {
        $colonne = static::colonneExercice();
        $exercice = $this->{$colonne};

        // Écriture en masse sur le query builder, pas de `save()` : les hooks `saving` des trois
        // modèles bornent ou refusent la saisie (verrou AE/CP de Tache), et `runSoftDelete()`
        // l'a montré pour la corbeille, un attribut sali dans un hook part avec l'événement.
        // Le `where('masquee', false)` est LA borne du compte, pas un détail : la requête du parent
        // rassemble d'un coup la tâche et sa sous-tâche (toutes deux visibles au fetch), la descente
        // de la première frappe la seconde, et le second tour de boucle la frapperait UNE DEUXIÈME
        // FOIS — `masquer()` rendrait alors 5 lignes à l'écran pour 4 réellement masquées.
        $frappe = $this->ecritureMasque()
            ->where($this->getKeyName(), $this->getKey())
            ->where('masquee', false)
            ->update([
                'masquee' => true,
                'masque_group' => $jeton,
            ]);

        $this->masquee = true;
        if ($frappe > 0) {
            $this->masque_group = $jeton;
        }
        $this->syncOriginalAttribute('masquee');
        $this->syncOriginalAttribute('masque_group');

        $total = $frappe > 0 ? 1 : 0;

        foreach (static::masqueEnfants() as $relation) {
            $query = $this->{$relation}()->withoutGlobalScopes();
            $enfant = $query->getRelated();

            $query->where('masquee', false);
            if ($exercice !== null) {
                $query->where($enfant->qualifyColumn($enfant::colonneExercice()), $exercice);
            }

            $query->get()->each(function (Model $ligne) use ($jeton, &$total): void {
                $total += $ligne->masquerDepuis($jeton);
            });
        }

        return $total;
    }

    /**
     * Faire revenir la ligne, et seulement ce que SON geste avait masqué. Retourne le nombre de
     * lignes rendues.
     *
     * @throws \RuntimeException un ascendant tient toujours la branche masquée.
     */
    public function afficher(): int
    {
        $ascendant = $this->ascendantMasque();
        if ($ascendant !== null) {
            // Le refus est lu par l'utilisateur sous forme de notification : il doit dire QUELLE
            // ligne afficher d'abord. `class_basename` seul ou « cet ascendant » laissent l'écran
            // muet sur le geste à faire, et le code — pas le libellé seul — est ce qui se retrouve
            // dans la liste.
            $code = (string) ($ascendant->code ?? ('#' . $ascendant->getKey()));
            $libelle = trim((string) ($ascendant->libelle ?? ''));

            throw new \RuntimeException(sprintf(
                'Masque conservé : cette ligne est masquée par %s %s%s. Affichez d\'abord %s.',
                $ascendant::masqueNom(),
                $code,
                $libelle !== '' ? " « $libelle »" : '',
                $code
            ));
        }

        $colonne = static::colonneExercice();
        $exercice = $this->{$colonne};
        $jeton = $this->masque_group;

        return DB::transaction(function () use ($jeton, $exercice): int {
            $rendues = $this->ecritureMasque()
                ->where($this->getKeyName(), $this->getKey())
                ->where('masquee', true)
                ->update(['masquee' => false, 'masque_group' => null]);

            $this->masquee = false;
            $this->masque_group = null;
            $this->syncOriginalAttribute('masquee');
            $this->syncOriginalAttribute('masque_group');

            // Le jeton porte la branche entière : c'est par lui, et par lui seul, qu'elle revient.
            return (int) $rendues + ($jeton === null ? 0 : static::retablirDescendants($jeton, $exercice));
        });
    }

    /** Ramener, pour un geste donné, tout ce qui porte son jeton dans l'exercice. */
    public static function retablirDescendants(string $jeton, ?int $exercice, array $deja = []): int
    {
        if (in_array(static::class, $deja, true)) {
            return 0;
        }
        $deja[] = static::class;

        $total = 0;

        foreach (static::masqueEnfants() as $relation) {
            $enfant = (new static)->{$relation}()->getRelated();
            $classe = get_class($enfant);

            $cles = $enfant->newQueryWithoutScopes()
                ->where('masque_group', $jeton)
                ->where('masquee', true)
                ->when($exercice !== null, fn ($q) => $q->where(
                    $enfant->qualifyColumn($classe::colonneExercice()), $exercice
                ))
                ->pluck($enfant->getKeyName());

            if ($cles->isEmpty()) {
                continue;
            }

            $total += $enfant->ecritureMasque()
                ->whereIn($enfant->getKeyName(), $cles)
                ->update(['masquee' => false, 'masque_group' => null]);

            $total += $classe::retablirDescendants($jeton, $exercice, $deja);
        }

        return $total;
    }

    /**
     * L'ascendant qui tient cette ligne masquée, le plus proche d'abord — null si la ligne est
     * masquée pour son propre compte ou pas masquée du tout.
     *
     * La relecture hors portée n'est pas décorative : en web, la `BelongsTo` subit la portée
     * d'exercice de la session. Une ligne vue hors de son exercice (liste « tous les exercices »)
     * rendrait un ascendant null, donc un faux « aucun ascendant masqué », et l'affichage
     * rouvrirait un trou dans une branche que l'écran ne montre plus.
     *
     * `$deja` non plus n'est pas décoratif : `parent_id` se choisit dans la liste des tâches de
     * l'activité, rien n'empêche deux sauvegardes successives de faire A→B puis B→A. Sans piste
     * parcourue, la remontée bouclerait jusqu'à la panne de mémoire.
     */
    public function ascendantMasque(array $deja = []): ?Model
    {
        // La piste est tenue par CLÉ QUALIFIÉE, pas par la clé seule : les ids des trois tables
        // se recouvrent (mesuré : sur chacun des quatre parcs, une tâche porte `id = activite_id`,
        // et 32 sous-tâches sur 256 sont parentées hors de leur activité sur kit_budget). Une clé
        // seule ferait SAUTER le contrôle d'un ascendant dont l'id égale celui d'une ligne déjà
        // visitée — la tâche se ravirait sous une branche masquée.
        if (in_array(static::class . '#' . $this->getKey(), $deja, true)) {
            return null;
        }
        $deja[] = static::class . '#' . $this->getKey();

        foreach (static::masqueAscendants() as $relation) {
            $ascendant = $this->{$relation}
                ?: $this->{$relation}()->withoutGlobalScopes()->first();

            if ($ascendant === null) {
                continue;
            }

            if ($ascendant->estMasquee()) {
                return $ascendant;
            }

            $plus_haut = $ascendant->ascendantMasque($deja);
            if ($plus_haut !== null) {
                return $plus_haut;
            }
        }

        return null;
    }
}

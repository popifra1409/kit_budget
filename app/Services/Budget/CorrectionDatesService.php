<?php

namespace App\Services\Budget;

use App\Models\ActivityLog;
use App\Models\Avenant;
use App\Models\BonCommande;
use App\Models\DecisionAdministrative;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\Liquidation;
use App\Models\OrdonnancePaiement;
use App\Models\RegieAvance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use DomainException;
use InvalidArgumentException;

/**
 * L'avenant de date — lecture puis geste.
 *
 * `prevoir()` ne corrige rien : il répond à « si je remets cette pièce source au
 * <nouvelle date>, qu'est-ce que ça déplace, et est-ce que c'est encore vrai ? », pour que
 * l'écran affiche le verdict avant la première écriture. `appliquer()` écrit ce verdict, dans
 * une transaction, et ne peut pas être appelé sans lui. Trois règles, arbitrées le 2026-12-10 :
 *
 *  1. **Chaîne complète, un seul geste** : la date se corrige sur la pièce tête de
 *     circuit (bon de commande, décision administrative, ou certificat porté à la main).
 *     Tout ce qui descend — certificat, liquidation, ordonnance, paiement — suit du même
 *     nombre de jours. Une translation rigide ne peut pas inverser deux dates qui
 *     bougent ensemble : l'antériorité BC ≤ CE ≤ liquidation ≤ OP ≤ paiement se tient
 *     donc d'elle-même, et toute violation signalée est une incohérence déjà en base.
 *  2. **Recalculer et le dire** : `date_engagement` et `date_emission` sont au nombre des
 *     champs qui gelent. Déplacer la date défait l'état de ligne imprimé, et les
 *     observateurs le reposent sans trace (`config/audit.php` exclut le préfixe
 *     `snapshot_`). La prévision rend l'état d'avant et l'état projeté, chiffre par
 *     chiffre.
 *  3. **Refuser le franchissement** : aucune pièce ne sort de la fenêtre
 *     `exercices.date_debut` → `date_fin` de SON exercice. On ne rattache rien, on ne
 *     re-numérote rien — une référence officielle porte l'année : elle devient fausse, et
 *     c'est une alerte nommée, pas un silence.
 *
 * ⚠ La descente de chaîne ne passe PAS par `$source->engagements()` : la morph map est
 *   imposée (`AppServiceProvider::boot()` → `Relation::enforceMorphMap()`), donc
 *   `BonCommande::getMorphClass()` rend `bon_commande` alors que les 553 lignes
 *   `engagements.engageable_type` de kit_budget portent `App\Models\BonCommande`. La
 *   relation MorphMany du côté parent rend 0 ligne — `Engagement::formesDuType()` est le
 *   seul chemin qui couvre les deux écritures.
 */
class CorrectionDatesService
{
    /**
     * Les colonnes du circuit, pièce par pièce.
     *
     * `ancre`   : la colonne qui porte la date du document.
     * `mobiles` : décalées du delta — les dates de l'acte lui-même, y compris ses
     *             horodatages de workflow (validation, certification, visa, échéance).
     *             Les laisser en place daterait une signature avant l'acte signé.
     * `fixes`   : faits matériels ou horodatages d'un autre geste. Ils ne se corrigent pas
     *             ici, mais les contrôles les regardent.
     */
    public const CIRCUIT = [
        BonCommande::class => [
            'libelle' => 'Bon de commande',
            'ancre'   => 'date_emission',
            'mobiles' => [
                'date_emission'         => 'Date du bon de commande',
                'date_livraison_prevue' => 'Délai de livraison prévu',
                'date_engagement'       => 'Date d\'engagement du bon',
                'date_validation'       => 'Validation du bon',
            ],
            'fixes' => [
                'date_livraison_effective' => 'Livraison constatée',
            ],
        ],
        DecisionAdministrative::class => [
            'libelle' => 'Décision administrative',
            'ancre'   => 'date_decision',
            'mobiles' => [
                'date_decision'   => 'Date de la décision',
                'date_effet'      => 'Date d\'effet',
                'date_fin'        => 'Fin de l\'effet',
                'date_engagement' => 'Date d\'engagement de la décision',
                'date_validation' => 'Validation de la décision',
            ],
            'fixes' => [],
        ],
        Engagement::class => [
            'libelle' => 'Certificat d\'engagement',
            'ancre'   => 'date_engagement',
            'mobiles' => [
                'date_engagement' => 'Date du certificat',
                'date_validation' => 'Passage en définitif',
            ],
            'fixes' => [
                'date_annulation' => 'Date d\'annulation',
            ],
        ],
        Liquidation::class => [
            'libelle' => 'Liquidation',
            'ancre'   => 'date_liquidation',
            'mobiles' => [
                'date_liquidation'       => 'Date de liquidation',
                'date_certification'     => 'Certification du service fait',
                'date_visa'              => 'Visa du contrôle financier',
                'date_echeance_paiement' => 'Délai de paiement',
            ],
            'fixes' => [
                'date_service_fait' => 'Date du service fait',
            ],
        ],
        OrdonnancePaiement::class => [
            'libelle' => 'Ordonnance de paiement',
            'ancre'   => 'date_emission',
            'mobiles' => [
                'date_emission'          => 'Date de l\'ordonnance',
                'date_echeance_paiement' => 'Délai de paiement',
                'date_paiement'          => 'Date du paiement',
            ],
            'fixes' => [],
        ],
    ];

    /** Les pièces sur lesquelles l'action se pose. */
    public const TETES = [BonCommande::class, DecisionAdministrative::class, Engagement::class];

    /**
     * L'ordre que le circuit doit garder, en couples (classe A, colonne A) → (classe B,
     * colonne B), avec la portée qui dit DEUX PIÈCES sont comparables :
     *
     *  - `tête` : la pièce source contre tous ses certificats (une seule tête par chaîne) ;
     *  - `certificat` : deux pièces rattachées AU MÊME certificat — sinon un circuit voisin,
     *    plus tôt ou plus tard, ferait un faux positif ;
     *  - `pièce` : deux colonnes du même papier (service fait → liquidation, ordonnance →
     *    paiement). Une date interne ne se compare qu'à elle-même.
     *
     * Une date non saisie n'est pas une incohérence : le couple se contrôle seulement
     * quand les deux bouts existent.
     */
    public const ANTERIORITE = [
        [BonCommande::class, 'date_emission', Engagement::class, 'date_engagement', 'tête'],
        [DecisionAdministrative::class, 'date_decision', Engagement::class, 'date_engagement', 'tête'],
        [Engagement::class, 'date_engagement', Liquidation::class, 'date_service_fait', 'certificat'],
        [Liquidation::class, 'date_service_fait', Liquidation::class, 'date_liquidation', 'pièce'],
        [Liquidation::class, 'date_liquidation', OrdonnancePaiement::class, 'date_emission', 'certificat'],
        [Engagement::class, 'date_engagement', OrdonnancePaiement::class, 'date_emission', 'certificat'],
        [OrdonnancePaiement::class, 'date_emission', OrdonnancePaiement::class, 'date_paiement', 'pièce'],
        [OrdonnancePaiement::class, 'date_emission', OrdonnancePaiement::class, 'date_echeance_paiement', 'pièce'],
    ];

    /** L'état de ligne que le certificat imprime, et que le décalage va reposer. */
    public const COLONNES_IMPRIMEES = [
        'dotation_finale',
        'total_engage_avant',
        'disponible_avant',
        'disponible_apres',
    ];

    /**
     * La date du pied de page : le jour suit l'ancre corrigee, l'heure reste celle de l'audit.
     *
     * @param  Model|null  $piece  la piece que l'on imprime
     * @param  mixed       $audit  l'heure de reference (now() pour l'impression, created_at pour la creation)
     */
    public static function datePiedDePage(?Model $piece, $audit): ?Carbon
    {
        $portee = self::datePortee($piece);
        $audit = $audit === null ? null : Carbon::parse($audit);

        if ($audit === null) {
            return $portee;
        }
        if ($portee === null) {
            return $audit;
        }

        return $audit
            ->setDate($portee->year, $portee->month, $portee->day)
            ->setTime($audit->hour, $audit->minute, $audit->second);
    }

    /** L'ancre du circuit pour cette piece, ou null si la piece n'a pas d'ancre declaree. */
    public static function datePortee(?Model $piece): ?Carbon
    {
        if ($piece === null) {
            return null;
        }

        $reglage = self::CIRCUIT[$piece::class] ?? null;
        if ($reglage === null) {
            return null;
        }

        $valeur = $piece->getAttribute($reglage['ancre']);

        return $valeur === null ? null : Carbon::parse($valeur);
    }

    /**
     * La prévision complète — aucune écriture, aucun `save()`, tout se lit.
     *
     * @param  Model  $source       BonCommande | DecisionAdministrative | Engagement
     * @param  mixed  $nouvelleDate Carbon|string|DateTimeInterface : la nouvelle ancre de la tête
     * @return array{source:array,delta:int,pieces:array,controles:array,gel:array,alertes:array,refus:array}
     */
    public function prevoir(Model $source, $nouvelleDate): array
    {
        if (! in_array($source::class, self::TETES, true)) {
            throw new InvalidArgumentException(
                'La date se corrige sur la pièce tête de circuit : bon de commande, décision administrative ou certificat.'
            );
        }

        $ancre = self::CIRCUIT[$source::class]['ancre'];
        $avant = $this->date($source->$ancre);
        $apres = $this->date($nouvelleDate);

        if ($avant === null) {
            throw new InvalidArgumentException(sprintf(
                'Aucune date de référence sur cette pièce (%s) : rien à décaler.',
                $ancre
            ));
        }
        if ($apres === null) {
            throw new InvalidArgumentException('La nouvelle date est vide.');
        }

        // Delta en jours calendaires : un passage d'heure ne doit pas voler une journée.
        $delta = (int) $avant->copy()->startOfDay()->diffInDays($apres->copy()->startOfDay(), false);

        $pieces = $this->piecesDe($source, $delta);

        $controles = [
            'fenetre'     => $this->controleFenetre($pieces),
            'antériorité' => $this->controleAnteriorite($pieces),
        ];

        return [
            'source' => [
                'classe'  => $source::class,
                'libelle' => self::CIRCUIT[$source::class]['libelle'],
                'id'      => $source->getKey(),
                'numero'  => (string) ($source->numero ?? ''),
                'champ'   => $ancre,
                'avant'   => $avant->copy(),
                'apres'   => $apres->copy()->startOfDay(),
            ],
            'delta'     => $delta,
            'pieces'    => $pieces,
            'controles' => $controles,
            'gel'       => $this->impactGel($pieces, $delta),
            'alertes'   => $this->alertes($pieces),
            'refus'     => array_merge(
                $controles['fenetre']['refus'],
                $controles['antériorité']['refus']
            ),
        ];
    }

    // ════════════════════════════════════════════════════════
    // DESCENTE DE LA CHAÎNE
    // ════════════════════════════════════════════════════════

    /**
     * Toutes les pièces du circuit sous une tête, avec leurs dates décalées.
     *
     * @return array{pieces:array,hors_chaine:array,peripherie:array,corbeille:array}
     */
    public function piecesDe(Model $source, int $delta): array
    {
        $vues   = [];
        $pieces = [];

        $ajouter = function (Model $piece, string $role, ?int $certificat) use (&$pieces, &$vues, $delta): void {
            $cle = $piece::class . '#' . $piece->getKey();
            if (isset($vues[$cle])) {
                return;
            }
            $vues[$cle]   = true;
            $pieces[$cle] = $this->rendPiece($piece, $role, $delta, $certificat);
        };

        $ajouter($source, 'tête', $source instanceof Engagement ? $source->getKey() : null);

        foreach ($this->engagementsDe($source) as $engagement) {
            $certificat = (int) $engagement->getKey();
            $ajouter($engagement, 'certificat', $certificat);

            foreach (Liquidation::withTrashed()->where('engagement_id', $engagement->getKey())->get() as $liquidation) {
                $ajouter($liquidation, 'liquidation', $certificat);
            }
            foreach (OrdonnancePaiement::withTrashed()->where('engagement_id', $engagement->getKey())->get() as $op) {
                $ajouter($op, 'ordonnance', $certificat);
            }
        }

        return [
            'pieces'     => array_values(array_filter($pieces, fn ($p) => $p['joue'])),
            'corbeille'  => array_values(array_filter($pieces, fn ($p) => ! $p['joue'])),
            'hors_chaine' => $this->horsChaine($source, $vues),
            'peripherie'  => $this->peripherie($source),
        ];
    }

    /**
     * Les certificats nés d'une pièce source, les deux écritures du type polymorphe.
     *
     * `Engagement::engageable` (MorphTo) se résout bien, lui : il lit la valeur stockée.
     */
    protected function engagementsDe(Model $source): array
    {
        if ($source instanceof Engagement) {
            return [$source];
        }

        return Engagement::withTrashed()
            ->where('engageable_id', $source->getKey())
            ->whereIn('engageable_type', Engagement::formesDuType($source->getMorphClass()))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** Une pièce réduite à ce que l'écran affiche. */
    protected function rendPiece(Model $piece, string $role, int $delta, ?int $certificat): array
    {
        $reglage = self::CIRCUIT[$piece::class];
        $mobiles = $reglage['mobiles'] ?? [];
        $jette   = $this->estJete($piece);
        $dates   = [];

        foreach ($mobiles + ($reglage['fixes'] ?? []) as $colonne => $libelle) {
            $avant = $this->date($piece->$colonne ?? null);
            if ($avant === null) {
                continue;
            }

            // Un document de la corbeille ne se re-date pas : son retour est un autre geste.
            $mobile = $jette ? false : array_key_exists($colonne, $mobiles);

            $dates[] = [
                'champ'   => $colonne,
                'libelle' => $libelle,
                'avant'   => $avant,
                'apres'   => $mobile ? $avant->copy()->addDays($delta) : $avant->copy(),
                'mobile'  => $mobile,
                // Les deux bornes qui défont un papier déjà timbré.
                'gelee'   => in_array($colonne, $this->champsQuiGelent($piece), true),
            ];
        }

        return [
            'role'           => $role,
            'classe'         => $piece::class,
            'libelle'        => $reglage['libelle'],
            'id'             => $piece->getKey(),
            'numero'         => (string) ($piece->numero ?? ''),
            'statut'         => $piece->getAttribute('statut'),
            'exercice_id'    => $piece->exercice_id ?? null,
            // La racine chronologique du papier : le certificat lui-même, ou celui dont il descend.
            'certificat_id'  => $certificat,
            'montant'        => $this->montantDe($piece),
            'joue'           => ! $jette,
            'a_la_corbeille' => $jette,
            'payee'          => $piece instanceof OrdonnancePaiement && $piece->statut === 'payee',
            'dates'          => $dates,
        ];
    }

    /** Les colonnes dont la modification repose le gel de cette pièce. */
    protected function champsQuiGelent(Model $piece): array
    {
        return match (true) {
            $piece instanceof Engagement         => HistoriqueLigneBudgetaireService::CHAMPS_QUI_GELENT,
            $piece instanceof OrdonnancePaiement => GelOrdonnancePaiementService::CHAMPS_QUI_GELENT,
            default                             => [],
        };
    }

    protected function montantDe(Model $piece): float
    {
        return match (true) {
            $piece instanceof Engagement         => (float) $piece->montant_engage,
            $piece instanceof OrdonnancePaiement => (float) $piece->montant_brut,
            $piece instanceof Liquidation         => (float) $piece->montant_liquide,
            default                             => (float) ($piece->montant_total ?? $piece->montant_brut ?? 0),
        };
    }

    protected function estJete(Model $piece): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($piece), true)
            && $piece->getAttribute('deleted_at') !== null;
    }

    /**
     * Les certificats rattachés à la tête par la seule colonne dénormalisée
     * `engagements.bon_commande_id` : la chaîne officielle ne les voit pas, et deux dates
     * du même papier divergeraient.
     */
    protected function horsChaine(Model $source, array $vues): array
    {
        if (! $source instanceof BonCommande) {
            return [];
        }

        return Engagement::withTrashed()
            ->where('bon_commande_id', $source->getKey())
            ->where(fn (Builder $q) => $q->whereNull('engageable_id')->orWhere('engageable_id', '!=', $source->getKey()))
            ->get()
            ->reject(fn (Engagement $e) => isset($vues[Engagement::class . '#' . $e->getKey()]))
            ->map(fn (Engagement $e) => [
                'role'    => 'hors chaîne',
                'numero'  => (string) $e->numero,
                'statut'  => $e->statut,
                'date'    => $e->date_engagement ? Carbon::parse($e->date_engagement) : null,
                'motif'   => 'rattaché au bon de commande par `bon_commande_id` seul, sans `engageable`',
            ])
            ->values()
            ->all();
    }

    /**
     * Ce qui touche la tête mais reste hors du périmètre du geste : les avances de caisse
     * (autre circuit, autre numérotation, `date_cloture` pilotée par la clôture de régie).
     */
    protected function peripherie(Model $source): array
    {
        $lisiere = [];

        if ($source instanceof DecisionAdministrative) {
            $regies = RegieAvance::query()->where('decision_administrative_id', $source->getKey())->get();
            if ($regies->isNotEmpty()) {
                $lisiere[] = [
                    'libelle' => 'Régie d\'avance',
                    'nombre'  => $regies->count(),
                    'dates'   => $regies->pluck('date_creation')->filter()->map(fn ($d) => Carbon::parse($d)->format('d/m/Y'))->all(),
                    'motif'   => 'circuit des régies, hors engagement-liquidation-ordonnancement',
                ];
            }
        }

        return $lisiere;
    }

    // ════════════════════════════════════════════════════════
    // CONTRÔLES
    // ════════════════════════════════════════════════════════

    /**
     * Règle 3 : aucune pièce mobile ne franchit le bord de SON exercice.
     *
     * Une date qu'on ne décale pas peut déjà être hors fenêtre : elle est reportée sans
     * être refusée, parce que la correction n'en est pas responsable.
     */
    public function controleFenetre(array $pieces): array
    {
        $sorties = [];
        $refus   = [];
        $cache   = [];

        foreach ($pieces['pieces'] as $piece) {
            $fenetre  = $this->fenetre($piece['exercice_id'], $cache);
            $identite = trim($piece['libelle'] . ' ' . $piece['numero']);

            foreach ($piece['dates'] as $date) {
                if ($fenetre === null) {
                    continue;
                }

                if ($date['apres']->lt($fenetre['debut']) || $date['apres']->gt($fenetre['fin'])) {
                    $sorties[] = [
                        'piece'  => $identite,
                        'champ'  => $date['libelle'],
                        'date'   => $date['apres'],
                        'exercice' => $fenetre['annee'],
                        'debut'  => $fenetre['debut'],
                        'fin'    => $fenetre['fin'],
                        'mobile' => $date['mobile'],
                    ];

                    if ($date['mobile']) {
                        $refus[] = sprintf(
                            '%s — %s : la date corrigée (%s) sortirait de l\'exercice %s (%s → %s). '
                            . 'Le geste ne rattache aucune pièce à un autre exercice.',
                            $identite,
                            $date['libelle'],
                            $date['apres']->format('d/m/Y'),
                            $fenetre['annee'],
                            $fenetre['debut']->format('d/m/Y'),
                            $fenetre['fin']->format('d/m/Y')
                        );
                    }
                }
            }
        }

        return ['ok' => $refus === [], 'sorties' => $sorties, 'refus' => $refus];
    }

    /**
     * Le circuit garde-t-il son ordre après décalage ? BC ≤ certificat ≤ liquidation ≤
     * ordonnance ≤ paiement.
     *
     * Une translation rigide préserve l'ordre entre dates mobiles : une violation signalée
     * ici est donc antérieure au geste. La refuser ferme le trou par lequel l'avenant de
     * date servirait d'écrasement à un circuit mal saisi.
     *
     * La portée du couple est decisive : sans elle, deux circuits voisins de la même tête
     * se compareraient entre eux — l'ordonnance d'un autre certificat ferait un faux
     * positif, et le couple interne (date du papier → date du paiement) serait masque par
     * la garde anti-double qui ne distinguait pas deux colonnes du meme papier.
     */
    public function controleAnteriorite(array $pieces): array
    {
        $parClasse = [];
        foreach ($pieces['pieces'] as $piece) {
            $parClasse[$piece['classe']][] = $piece;
        }

        $violations = [];
        $refus      = [];

        $signaler = function (array $a, array $dateA, array $b, array $dateB) use (&$violations, &$refus): void {
            $libelleA = trim($a['libelle'] . ' ' . $a['numero']) . ' — ' . $dateA['libelle'];
            $libelleB = trim($b['libelle'] . ' ' . $b['numero']) . ' — ' . $dateB['libelle'];

            $violations[] = [
                'avant' => $libelleA, 'apres' => $libelleB,
                'valeur_avant' => $dateA['apres'], 'valeur_apres' => $dateB['apres'],
            ];
            $refus[] = sprintf(
                'Antériorité : %s (%s) se retrouverait après %s (%s). '
                . 'Le circuit est déjà incohérent en base — ces dates-là ne se corrigent pas d\'un seul geste.',
                $libelleA,
                $dateA['apres']->format('d/m/Y'),
                $libelleB,
                $dateB['apres']->format('d/m/Y')
            );
        };

        foreach (self::ANTERIORITE as [$classeA, $colA, $classeB, $colB, $portee]) {
            if ($portee === 'pièce') {
                foreach ($parClasse[$classeA] ?? [] as $a) {
                    $dateA = $this->chercheDate($a, $colA);
                    $dateB = $this->chercheDate($a, $colB);

                    if ($dateA !== null && $dateB !== null && $dateB['apres']->lt($dateA['apres'])) {
                        $signaler($a, $dateA, $a, $dateB);
                    }
                }

                continue;
            }

            foreach ($parClasse[$classeA] ?? [] as $a) {
                foreach ($parClasse[$classeB] ?? [] as $b) {
                    if ($portee === 'certificat' && $a['certificat_id'] !== $b['certificat_id']) {
                        continue;
                    }

                    $dateA = $this->chercheDate($a, $colA);
                    $dateB = $this->chercheDate($b, $colB);
                    if ($dateA === null || $dateB === null || ! $dateB['apres']->lt($dateA['apres'])) {
                        continue;
                    }

                    $signaler($a, $dateA, $b, $dateB);
                }
            }
        }

        return ['ok' => $refus === [], 'violations' => $violations, 'refus' => $refus];
    }

    /**
     * Règle 2 : l'état de ligne que le certificat imprime, avant et après.
     *
     * La projection passe par une copie non enregistrée du certificat portant la nouvelle
     * date : `etatAuJourDuPapier()` ne lit la borne que par `Engagement::dateEmission()`,
     * donc elle se déplace toute seule, et rien n'est écrit. Exact sous translation
     * rigide — l'ordre relatif des certificats de la chaîne vis-à-vis de la coupure ne
     * change pas — sous la réserve de la tête de classe : les autres dossiers de la même
     * ligne sont supposés rester en place.
     */
    public function impactGel(array $pieces, int $delta): array
    {
        $historique = app(HistoriqueLigneBudgetaireService::class);
        $impact     = [];

        foreach ($pieces['pieces'] as $piece) {
            if ($piece['classe'] !== Engagement::class) {
                continue;
            }

            $date = $this->chercheDate($piece, 'date_engagement');
            if ($date === null) {
                continue;
            }

            $engagement = Engagement::find($piece['id']);
            if ($engagement === null || $engagement->nomenclature_principale_id === null) {
                $impact[] = [
                    'engagement_id' => $piece['id'],
                    'numero'        => $piece['numero'],
                    'gele'          => false,
                    'motif'         => 'pas de ligne d\'imputation : le papier n\'imprime aucun état de ligne',
                ];
                continue;
            }

            $projete = clone $engagement;
            $projete->date_engagement = $date['apres'];

            $avant = $this->extrait($historique->etatAuJourDuPapier($engagement));
            $apres = $this->extrait($historique->etatAuJourDuPapier($projete));

            $ecarts = [];
            foreach (self::COLONNES_IMPRIMEES as $colonne) {
                if (abs($avant[$colonne] - $apres[$colonne]) >= 0.005) {
                    $ecarts[$colonne] = $apres[$colonne] - $avant[$colonne];
                }
            }

            $impact[] = [
                'engagement_id' => $piece['id'],
                'numero'        => $piece['numero'],
                'exercice_id'   => $engagement->exercice_id,
                'gele'          => true,
                'avant'         => $avant,
                'apres'         => $apres,
                'ecarts'        => $ecarts,
                'repose_le_gel' => $ecarts !== [],
            ];
        }

        return $impact;
    }

    /** Les quatre nombres que le certificat imprime. */
    protected function extrait(array $etat): array
    {
        $extrait = [];
        foreach (self::COLONNES_IMPRIMEES as $colonne) {
            $extrait[$colonne] = (float) ($etat[$colonne] ?? 0);
        }

        return $extrait;
    }

    /**
     * Ce que la correction dit sans l'empêcher : dix-sept numérotations officielles
     * incorporent l'année, et elles ne se refont pas (règle 3 — le geste reste traçable).
     */
    public function alertes(array $pieces): array
    {
        $alertes = [];

        foreach ($pieces['pieces'] as $piece) {
            $tete = $piece['dates'][0]['apres'] ?? null;
            if ($tete === null || $piece['numero'] === '') {
                continue;
            }

            $annee = $this->anneePortee($piece['numero']);
            if ($annee === null || $annee === (int) $tete->format('Y')) {
                continue;
            }

            $alertes[] = [
                'piece'   => trim($piece['libelle'] . ' ' . $piece['numero']),
                'annee'   => $annee,
                'nouvelle' => (int) $tete->format('Y'),
                'message' => sprintf(
                    'Référence périmée : %s porte l\'année %s alors que sa date corrigée est en %s. '
                    . 'La numérotation officielle n\'est posée qu\'à la création : le geste ne la refait pas.',
                    trim($piece['libelle'] . ' ' . $piece['numero']),
                    $annee,
                    $tete->format('Y')
                ),
            ];
        }

        return $alertes;
    }

    /** L'année que porte une référence officielle : `BE26-0156`, `OP-DA26-002`, `2026-…`. */
    protected function anneePortee(string $numero): ?int
    {
        if (preg_match('/\b20(\d{2})\b/', $numero, $m) === 1) {
            return 2000 + (int) $m[1];
        }

        return preg_match('/(?:OP-DA|BE|RAV|LIQ|MD|BC|DA|OP)-?(\d{2})\b/', $numero, $m) === 1
            ? 2000 + (int) $m[1]
            : null;
    }

    // ════════════════════════════════════════════════════════
    // MENUS OBJETS
    // ════════════════════════════════════════════════════════

    protected function chercheDate(array $piece, string $colonne): ?array
    {
        foreach ($piece['dates'] as $date) {
            if ($date['champ'] === $colonne) {
                return $date;
            }
        }

        return null;
    }

    /** La fenêtre d'un exercice, lue une fois par prévision. */
    protected function fenetre(?int $exerciceId, array &$cache): ?array
    {
        if ($exerciceId === null) {
            return null;
        }
        if (array_key_exists($exerciceId, $cache)) {
            return $cache[$exerciceId];
        }

        $exercice = Exercice::find($exerciceId);
        if ($exercice === null || $exercice->date_debut === null || $exercice->date_fin === null) {
            return $cache[$exerciceId] = null;
        }

        return $cache[$exerciceId] = [
            'annee' => (int) $exercice->annee,
            'debut' => Carbon::parse($exercice->date_debut)->startOfDay(),
            'fin'   => Carbon::parse($exercice->date_fin)->endOfDay(),
        ];
    }

    protected function date($valeur): ?Carbon
    {
        return $valeur === null || $valeur === '' ? null : Carbon::parse($valeur);
    }

    /** L'action se propose-t-elle sur cette fiche ? (pour le `visible()` du bouton) */
    public function estPossible(Model $source): bool
    {
        if (! in_array($source::class, self::TETES, true)) {
            return false;
        }
        $ancre = self::CIRCUIT[$source::class]['ancre'];

        return $this->date($source->$ancre ?? null) !== null;
    }

    public function ancreDe(Model $piece): ?string
    {
        return self::CIRCUIT[$piece::class]['ancre'] ?? null;
    }

    // ════════════════════════════════════════════════════════
    // ÉCRITURE DU GESTE
    // ════════════════════════════════════════════════════════

    /** Les deux pièces dont le hook `updating()` tient les dates hors de portée. */
    protected const AVEC_LISTE_BLANCHE = [BonCommande::class, DecisionAdministrative::class];

    /** Les colonnes gelées dont un mouvement se journalise, par classe. */
    protected const COLONNES_GELEES = [
        Engagement::class => [
            'snapshot_budget_initial',
            'snapshot_budget_rectifie',
            'snapshot_modifications',
            'snapshot_total_engage_avant',
            'snapshot_disponible_avant',
            'snapshot_disponible_apres',
        ],
        OrdonnancePaiement::class => [
            'snapshot_montant_brut',
            'snapshot_montant_net',
            'snapshot_montant_retenu',
            'snapshot_imputation',
        ],
    ];

    /**
     * Le geste, écrit cette fois : translation des dates mobiles, avenant posé, gel re-projeté
     * et tracé — le tout dans une transaction, rollsée au premier refus.
     *
     * La prévision est relue à l'intérieur : l'aperçu de l'écran ne sert pas de blanc-seing, un
     * document modifié entre-temps change le verdict. Les écritures passent par `save()`, jamais
     * par `updateQuietly()` — ce sont `EngagementObserver::updating()` et
     * `OrdonnancePaiementObserver::updating()` qui reposent le gel à la nouvelle coupure.
     *
     * Le gel est ensuite re-posé en seconde passe : la première écrit les pièces l'une après
     * l'autre, donc un certificat se fige pendant que son voisin de chaîne porte encore son
     * ancienne date. Sans elle, l'état imprimé dépendrait de l'ordre des UPDATE.
     *
     * @throws ValidationException le motif manque, ou la date ne décale rien
     * @throws DomainException    la prévision refuse, ou une pièce n'est plus écrivable
     */
    public function appliquer(Model $source, $nouvelleDate, string $motif): Avenant
    {
        if (! filled($motif)) {
            throw ValidationException::withMessages([
                'motif' => "Un avenant de date se justifie : le motif est obligatoire.",
            ]);
        }

        return DB::transaction(function () use ($source, $nouvelleDate, $motif) {
            $tete = $this->recharge($source::class, $source->getKey());
            if ($tete === null) {
                throw new DomainException(sprintf(
                    'La pièce %s #%s est introuvable : aucune écriture n\'a été faite.',
                    self::CIRCUIT[$source::class]['libelle'] ?? class_basename($source),
                    $source->getKey()
                ));
            }

            $prevision = $this->prevoir($tete, $nouvelleDate);

            // Rien à décaler n'est pas un avenant : la série de numéros et le journal se
            // rempliraient d'un geste qui n'a rien corrigé.
            if ($prevision['delta'] === 0) {
                throw ValidationException::withMessages([
                    'date' => sprintf(
                        'La nouvelle date est celle que porte déjà %s : rien à décaler.',
                        $prevision['source']['numero'] !== ''
                            ? $prevision['source']['libelle'] . ' ' . $prevision['source']['numero']
                            : 'cette pièce'
                    ),
                ]);
            }

            if ($prevision['refus'] !== []) {
                throw new DomainException(
                    "L'avenant de date est refusé :\n - " . implode("\n - ", $prevision['refus'])
                );
            }

            $certificat = $this->certificatDeTrace($prevision);
            if ($certificat === null) {
                throw new DomainException(
                    'Aucun certificat d\'engagement sous cette pièce : un avenant se rattache à une '
                    . 'ligne budgétaire, et il n\'y en a aucune à reprendre ici.'
                );
            }

            $chaine = $this->ecrireLesDates($prevision);
            $gels   = $this->reposerLesGels($prevision);

            $engagement = $this->recharge(Engagement::class, $certificat['id']);

            $avenant = Avenant::create([
                // Les 158 avenants posés portent la classe complète : la MorphTo lit la valeur
                // stockée, elle se résout bien. Ce n'est pas la relation du côté parent, morte
                // sous `enforceMorphMap` (voir la note en tête de classe).
                'document_source_type'   => $source::class,
                'document_source_id'     => $source->getKey(),
                'document_corrige_type'  => $source::class,
                'document_corrige_id'    => $source->getKey(),
                'engagement_original_id' => $certificat['id'],
                'numero_avenant'         => Avenant::prochainNumero((int) $certificat['id']),
                'motif'                  => $motif,
                'type_correction'        => Avenant::TYPE_DATE,

                // La translation est chronologique : aucun montant, aucune ligne ne bouge.
                'montant_original'       => 0,
                'montant_corrige'        => 0,
                'delta_montant'          => 0,
                'montant_taxes_original' => 0,
                'montant_taxes_corrige'  => 0,
                'corriger_ordonnances'   => false,

                'nomenclature_originale_id' => $engagement->nomenclature_principale_id ?? null,
                'nomenclature_corrigee_id'  => $engagement->nomenclature_principale_id ?? null,

                'statut'           => 'applique',
                'applique_par'     => auth()->id(),
                'date_application' => now(),
                'created_by'       => auth()->id(),
                'donnees_correction' => [
                    'ancre'  => $prevision['source']['champ'],
                    'avant'  => $prevision['source']['avant']->format('Y-m-d'),
                    'apres'  => $prevision['source']['apres']->format('Y-m-d'),
                    'delta'  => $prevision['delta'],
                    'chaine' => $chaine,
                    'gel'    => array_map(fn (array $g) => [
                        'piece'     => $g['piece'],
                        'reposee'   => $g['reposee'],
                        'mouvement' => $g['mouvement'],
                        'fige_le'   => $g['fige_le'],
                    ], $gels),
                    'alertes' => array_column($prevision['alertes'], 'message'),
                    'corbeille' => array_map(
                        fn (array $p) => trim($p['libelle'] . ' ' . $p['numero']),
                        $prevision['pieces']['corbeille']
                    ),
                    'hors_chaine' => count($prevision['pieces']['hors_chaine']),
                ],
            ]);

            $this->tracer($tete, $avenant, $prevision, $motif, $chaine, $gels);

            return $avenant;
        });
    }

    /**
     * Pose les nouvelles dates, pièce par pièce, et se rend compte qu'elles sont en base.
     *
     * La relure n'est pas un détail : `ordonnances_paiement.date_echeance_paiement` n'est pas
     * dans `$fillable` et `bons_commande`/`decisions_administratives` tiennent leurs dates hors
     * de portée hors brouillon — sans elle, le geste dirait « corrigé » sur une colonne que
     * personne n'a écrite.
     *
     * @return array<int, array{piece:string,classe:string,id:int,dates:array}>
     */
    protected function ecrireLesDates(array $prevision): array
    {
        $censee = [];

        foreach ($prevision['pieces']['pieces'] as $piece) {
            $modele = $this->recharge($piece['classe'], $piece['id']);
            if ($modele === null) {
                throw new DomainException(sprintf(
                    '%s %s : la pièce a disparu entre l\'aperçu et l\'écriture. Rien n\'est enregistré.',
                    $piece['libelle'],
                    $piece['numero'] !== '' ? $piece['numero'] : '#' . $piece['id']
                ));
            }

            $mouvements = [];
            $attendues  = [];

            foreach ($piece['dates'] as $date) {
                if (! $date['mobile']) {
                    continue;
                }

                $modele->{$date['champ']} = $date['apres'];
                $mouvements[$date['champ']] = [
                    'libelle' => $date['libelle'],
                    'avant'   => $date['avant']->format('d/m/Y'),
                    'apres'   => $date['apres']->format('d/m/Y'),
                ];
                $attendues[$date['champ']] = $date['apres']->copy()->startOfDay();
            }

            if ($mouvements === []) {
                continue;
            }

            if (in_array($piece['classe'], self::AVEC_LISTE_BLANCHE, true)) {
                $modele->autorise_avenant_date = true;
            }

            $modele->save();

            $relue = $this->recharge($piece['classe'], $piece['id']);
            foreach ($attendues as $colonne => $attendue) {
                $constatee = $this->date($relue->{$colonne} ?? null);

                if ($constatee === null || $constatee->copy()->startOfDay()->ne($attendue)) {
                    throw new DomainException(sprintf(
                        'Écriture non rendue : %s %s — la colonne `%s` porte %s au lieu de %s. '
                        . 'Rien n\'est enregistré.',
                        $piece['libelle'],
                        $piece['numero'] !== '' ? $piece['numero'] : '#' . $piece['id'],
                        $colonne,
                        $constatee === null ? 'rien' : $constatee->format('d/m/Y'),
                        $attendue->format('d/m/Y')
                    ));
                }
            }

            $censee[] = [
                'piece'  => trim($piece['libelle'] . ' ' . $piece['numero']),
                'classe' => $piece['classe'],
                'id'     => $piece['id'],
                'dates'  => $mouvements,
            ];
        }

        return $censee;
    }

    /**
     * Seconde passe du gel, chaîne entière déjà re-datée : l'état de ligne ne doit rien à
     * l'ordre dans lequel les UPDATE sont partis.
     *
     * @return array<int, array{modele:Model,piece:string,reposee:bool,avant:array,apres:array,mouvement:array,fige_le:array}>
     */
    protected function reposerLesGels(array $prevision): array
    {
        $historique = app(HistoriqueLigneBudgetaireService::class);
        $gelOp      = app(GelOrdonnancePaiementService::class);
        $trace      = [];

        foreach ($prevision['pieces']['pieces'] as $piece) {
            if (! array_key_exists($piece['classe'], self::COLONNES_GELEES)) {
                continue;
            }

            $modele = $this->recharge($piece['classe'], $piece['id']);
            if ($modele === null) {
                continue;
            }

            $avant  = $this->gelDe($modele);
            $repos  = $modele instanceof Engagement
                ? $historique->geler($modele)
                : $gelOp->geler($modele);
            $apres  = $this->gelDe($modele);

            // `snapshot_fige_le` change à chaque re-projection : le compter dans le mouvement
            // journaliserait un horodateur au lieu de l'écart d'état de ligne recherché.
            $mouvement = [];
            foreach (self::COLONNES_GELEES[$piece['classe']] as $colonne) {
                if ($this->empreinte($avant[$colonne]) !== $this->empreinte($apres[$colonne])) {
                    $mouvement[$colonne] = ['avant' => $avant[$colonne], 'apres' => $apres[$colonne]];
                }
            }

            $trace[] = [
                'modele'    => $modele,
                'piece'     => trim($piece['libelle'] . ' ' . $piece['numero']),
                'reposee'   => $repos,
                'avant'     => $avant,
                'apres'     => $apres,
                'mouvement' => $mouvement,
                'fige_le'   => ['avant' => $avant['snapshot_fige_le'], 'apres' => $apres['snapshot_fige_le']],
            ];
        }

        return $trace;
    }

    /** Le certificat que l'avenant rattache : `engagement_original_id` est NOT NULL. */
    protected function certificatDeTrace(array $prevision): ?array
    {
        foreach ($prevision['pieces']['pieces'] as $piece) {
            if ($piece['classe'] === Engagement::class && $piece['role'] === 'certificat') {
                return $piece;
            }
        }

        foreach ($prevision['pieces']['pieces'] as $piece) {
            if ($piece['classe'] === Engagement::class) {
                return $piece;
            }
        }

        return null;
    }

    /** Les colonnes gelées d'une pièce, telles qu'elles sont en base. */
    protected function gelDe(Model $piece): array
    {
        $gel = [];
        foreach (self::COLONNES_GELEES[$piece::class] as $colonne) {
            $gel[$colonne] = $piece->{$colonne};
        }

        $figee = $this->date($piece->getAttribute('snapshot_fige_le'));
        $gel['snapshot_fige_le'] = $figee === null ? null : $figee->format('Y-m-d H:i:s');

        return $gel;
    }

    /** Un nombre au franc près, un tableau par sa structure : sinon chaque re-lecture ment. */
    protected function empreinte($valeur): string
    {
        if (is_array($valeur)) {
            $cles = array_keys($valeur);
            sort($cles);

            return implode('|', array_map(fn ($cle) => $cle . '=' . $this->empreinte($valeur[$cle]), $cles));
        }

        if (is_numeric($valeur)) {
            return number_format((float) $valeur, 2, '.', '');
        }

        return (string) ($valeur ?? '');
    }

    /**
     * La trace du geste. Les colonnes `snapshot_` ne sont journalisées par rien — `logOnly()`
     * des modèles les ignore et `config/audit.php` exclut le préfixe : sans ces lignes, l'état
     * de ligne re-projeté à une autre date serait invisible au journal.
     */
    protected function tracer(Model $tete, Avenant $avenant, array $prevision, string $motif, array $chaine, array $gels): void
    {
        $colonnes = 0;
        foreach ($chaine as $piece) {
            $colonnes += count($piece['dates']);
        }

        ActivityLog::logAction($tete, 'corriger_dates', [
            'avenant_id'     => $avenant->getKey(),
            'numero_avenant' => $avenant->numero_avenant,
            'motif'          => $motif,
            'ancre'          => $prevision['source']['champ'],
            'avant'          => $prevision['source']['avant']->format('Y-m-d'),
            'apres'          => $prevision['source']['apres']->format('Y-m-d'),
            'delta_jours'    => $prevision['delta'],
            'pieces_datees'  => count($chaine),
            'colonnes_dates' => $colonnes,
            'chaine'         => $chaine,
            'alertes'        => array_column($prevision['alertes'], 'message'),
        ]);

        foreach ($gels as $gel) {
            // Une pièce re-projetée se journalise même quand ses nombres retombent à l'identique :
            // `snapshot_fige_le` a bougé, l'état imprimé a été refait sur une autre coupure. Le dire
            // est le seul endroit où le journal le peut — les colonnes `snapshot_` sont exclues de
            // l'audit par `config/audit.php` et par les `logOnly()` des modèles.
            if ($gel['reposee'] !== true) {
                continue;
            }

            ActivityLog::logAction($gel['modele'], 'gel_repose', [
                'avenant_id'  => $avenant->getKey(),
                'motif'       => $motif,
                'delta_jours' => $prevision['delta'],
                'colonnes'    => $gel['mouvement'],
                'fige_le'     => $gel['fige_le'],
            ]);
        }

        Log::info('Avenant de date #199 appliqué', [
            'avenant'  => $avenant->getKey(),
            'tete'     => $tete::class . '#' . $tete->getKey(),
            'delta'    => $prevision['delta'],
            'pieces'   => count($chaine),
            'gels'     => count(array_filter($gels, fn (array $g) => $g['reposee'] === true)),
            'agent'    => auth()->id(),
        ]);
    }

    /** Relire hors du scope `exercice` : la couronne affichée à l'écran n'a rien à voir avec le geste. */
    protected function recharge(string $classe, $id): ?Model
    {
        return $classe::withoutGlobalScope('exercice')->find($id);
    }
}

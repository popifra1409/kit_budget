<?php
// app/Filament/Programmation/Pages/ProgrammationCdmt.php

namespace App\Filament\Programmation\Pages;

use App\Filament\Programmation\Resources\CdmtExerciceResource;
use App\Models\Exercice;
use App\Services\Programmation\CdmtProgrammationService;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Throwable;

/**
 * La grille de programmation du CDMT (#135) : l'arbre Sous-programme → Action → Activité → Tâche,
 * le rappel de l'année N venu des tâches, et la saisie de N+1 → N+3 en AE, CP et part de mesure
 * nouvelle — le classeur « Tableau de programmation CDMT » du guide d'arrimage.
 *
 * La page ne réinvente aucun calcul : elle affiche ce que rend `CdmtProgrammationService` et lui
 * renvoie la frappe. Elle recompte en revanche, pendant la frappe, tout ce qui change avec elle :
 * sous-totaux de l'arbre, coût triennal, mentions manquantes et plafond du CBMT. Une valeur tapée
 * domine la valeur en base ; la base reprend la main dès que la frappe est annulée ou enregistrée.
 *
 * Le document pivot est le CDMT de l'année N : absent, il est créé par le premier enregistrement.
 * Une case effacée ne vaut pas écriture — `0` tapé est une saisie, vider une case ne touche à rien.
 */
class ProgrammationCdmt extends Page
{
    protected static string $view = 'filament.programmation.pages.programmation-cdmt';

    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';
    protected static ?string $navigationGroup = 'Cadrage Pluriannuel (CBMT/CDMT)';
    protected static ?string $navigationLabel = 'Programmation du CDMT';
    protected static ?int $navigationSort = 1;

    /** Année de référence (N) de la grille. */
    public ?int $annee = null;

    public string $search = '';

    /** « t-12 » => colonne => valeur tapée. Absent de la table = la case n'a pas été touchée. */
    public array $saisie = [];

    /** Les motifs du dernier refus, lus au-dessus de la grille en plus de la notification. */
    public array $motifs = [];

    protected ?array $etat = null;

    /** @var array{0: list<array>, 1: list<array>, 2: list<array>}|null arbre ajusté, lignes de l'arbre, lignes libres */
    protected ?array $ajustement = null;

    /** @var array<string, mixed>|null */
    protected ?array $frappes = null;

    public function getTitle(): string
    {
        return 'Programmation du CDMT — N ' . ($this->annee ?: '—');
    }

    public function mount(): void
    {
        $exercice = $this->service()->exercicePour();
        $this->annee = $exercice ? (int) $exercice->annee : null;
    }

    // =========================================================
    // DROITS
    // =========================================================

    /** La grille écrit des lignes de CDMT : c'est la permission du document qui garde la porte. */
    public function peutSaisir(): bool
    {
        $u = auth()->user();

        return $u && ($u->hasAnyRole(['super_admin', 'admin']) || $u->can('update_cdmt_exercice'));
    }

    private function refus(string $titre, string $message): void
    {
        Notification::make()->danger()->title($titre)->body($message)->persistent()->send();
    }

    // =========================================================
    // DONNÉES
    // =========================================================

    protected function service(): CdmtProgrammationService
    {
        return app(CdmtProgrammationService::class);
    }

    /** L'état du service, construit une fois par requête : la frappe ne change pas les tâches lues. */
    protected function etat(): array
    {
        return $this->etat ??= $this->service()->construire($this->annee);
    }

    /** L'année N réellement rendue : celle de l'exercice trouvé par le service. */
    public function anneeCourante(): int
    {
        return (int) ($this->etat()['annee'] ?? $this->annee ?? 0);
    }

    /**
     * L'arbre ajusté de la frappe, avec ses sous-totaux recalculés niveau par niveau.
     *
     * Les totaux portent TOUTES les lignes du niveau : le filtre d'affichage n'en déplace aucun, sinon
     * la bande d'un sous-programme filtré contredirait le pied de page et le plafond.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<array>}
     */
    protected function ajustee(): array
    {
        if ($this->ajustement !== null) {
            return $this->ajustement;
        }

        $annee = $this->anneeCourante();
        $arbre = [];
        $plates = [];

        foreach ($this->etat()['sous_programmes'] as $i => $sp) {
            $lignesSp = [];

            foreach ($sp['actions'] as $j => $ac) {
                $lignesAction = [];

                foreach ($ac['activites'] as $k => $av) {
                    $av['lignes'] = array_map(fn (array $r) => $this->appliquerFrappe($r, $annee), $av['lignes']);
                    $av['totaux'] = CdmtProgrammationService::cumuls($av['lignes']);
                    $sp['actions'][$j]['activites'][$k] = $av;

                    $lignesAction = array_merge($lignesAction, $av['lignes']);
                }

                $sp['actions'][$j]['totaux'] = CdmtProgrammationService::cumuls($lignesAction);

                $lignesSp = array_merge($lignesSp, $lignesAction);
            }

            $sp['totaux'] = CdmtProgrammationService::cumuls($lignesSp);

            $arbre[] = $sp;
            $plates = array_merge($plates, $lignesSp);
        }

        $libres = array_map(fn (array $r) => $this->appliquerFrappe($r, $annee), $this->etat()['lignes_libres']);

        return $this->ajustement = [$arbre, $plates, $libres];
    }

    /** Une ligne augmentée de sa frappe : cellules effectives, dérivés recomptés, flags de rendu. */
    protected function appliquerFrappe(array $r, int $annee): array
    {
        $cle = self::cle($r['frappe']);
        $base = $r['cellules'];
        $frappe = (array) ($this->saisie[$cle] ?? []);

        $cellules = $base;
        $invalide = [];
        $touchees = [];
        $videes = [];

        foreach ($frappe as $colonne => $brut) {
            $colonne = (string) $colonne;
            $brut = trim((string) $brut);

            if (! array_key_exists($colonne, $cellules)) {
                // Une clé hors grille ne s'invente pas un montant : elle est dite, pas écrite.
                $invalide[] = $colonne;

                continue;
            }

            if ($brut === '') {
                $videes[] = $colonne;

                continue;
            }

            $net = self::normaliser($brut);
            if ($net === null) {
                $invalide[] = $colonne;

                continue;
            }

            $cellules[$colonne] = (float) $net;
            $touchees[] = $colonne;
        }

        $depassees = [];
        foreach (CdmtProgrammationService::HORIZON as $d) {
            if ($cellules["n_plus_{$d}_mn"] > $cellules["n_plus_{$d}_cp"]) {
                $depassees[] = $annee + $d;
            }
        }

        $affichage = [];
        foreach ($cellules as $colonne => $valeur) {
            $affichage[$colonne] = array_key_exists($colonne, $frappe)
                ? trim((string) $frappe[$colonne])
                : (string) (int) round((float) $valeur);
        }

        $deriv = CdmtProgrammationService::derives($cellules, (float) $r['rappel']['cp'], $annee);

        return [
            'type' => ! empty($r['tache_id']) ? 'tache' : 'libre',
            'cle' => $cle,
            'base' => $base,
            'cellules' => $cellules,
            'frappe' => $frappe,
            'affichage' => $affichage,
            'invalide' => $invalide,
            'touchees' => $touchees,
            'videes' => $videes,
            'mn_depasse' => $depassees,
            'manquants' => $deriv['manquants'],
            'complete' => $deriv['complete'],
            'cout_total' => $deriv['cout_total'],
        ] + $r;
    }

    // =========================================================
    // RENDU
    // =========================================================

    /**
     * Les lignes du tableau, dans l'ordre : la bande de chaque niveau avec ses sous-totaux, puis ses
     * tâches, puis les mesures nouvelles hors tâche.
     *
     * @return list<array<string, mixed>>
     */
    public function lignes(): array
    {
        [$arbre, , $libres] = $this->ajustee();
        $needle = mb_strtolower(trim($this->search));

        $rendu = [];

        foreach ($arbre as $sp) {
            $sous = [];

            foreach ($sp['actions'] as $ac) {
                $lignesAction = [];

                foreach ($this->visible($ac['activites'], $needle) as $av) {
                    $lignesAction[] = $this->bande('activite', $av['activite'], $av['totaux']);
                    $lignesAction = array_merge($lignesAction, $av['lignes']);
                }

                if ($lignesAction === []) {
                    continue;
                }

                $sous[] = $this->bande('action', $ac['action'], $ac['totaux']);
                $sous = array_merge($sous, $lignesAction);
            }

            if ($sous === [] && ! $this->correspond($needle, $sp['sous_programme'])) {
                continue;
            }

            $rendu[] = $this->bande('sp', $sp['sous_programme'], $sp['totaux']);
            $rendu = array_merge($rendu, $sous);
        }

        $libresVues = array_values(array_filter($libres,
            fn (array $r) => $needle === '' || $this->touche($needle, $r)));

        if ($libresVues !== []) {
            $rendu[] = $this->bande('libres',
                ['libelle' => 'Mesures nouvelles hors tâche — rattachement à corriger depuis la fiche de la ligne'],
                $this->totauxLibres());
            $rendu = array_merge($rendu, $libresVues);
        }

        return $rendu;
    }

    /** Les activités dont il reste des lignes affichables ; une bande que le filtre nomme garde les siennes. */
    protected function visible(array $activites, string $needle): array
    {
        $visibles = [];

        foreach ($activites as $av) {
            $lignes = $needle === '' || $this->correspond($needle, $av['activite'])
                ? $av['lignes']
                : array_values(array_filter($av['lignes'], fn (array $r) => $this->touche($needle, $r)));

            if ($lignes !== []) {
                $visibles[] = ['activite' => $av['activite'], 'totaux' => $av['totaux'], 'lignes' => $lignes];
            }
        }

        return $visibles;
    }

    /** La bande d'un niveau : son libellé et les cumuls du niveau, frappes comprises. */
    protected function bande(string $type, ?array $noeud, array $totaux): array
    {
        return [
            'type' => $type,
            'code' => trim((string) ($noeud['code'] ?? '')),
            'libelle' => trim((string) ($noeud['libelle'] ?? '')),
            'totaux' => $totaux,
        ];
    }

    protected function correspond(string $needle, ?array $noeud): bool
    {
        if ($needle === '' || $noeud === null) {
            return false;
        }

        return str_contains(mb_strtolower((string) ($noeud['code'] ?? '')), $needle)
            || str_contains(mb_strtolower((string) ($noeud['libelle'] ?? '')), $needle);
    }

    protected function touche(string $needle, array $r): bool
    {
        return str_contains(mb_strtolower($r['code']), $needle)
            || str_contains(mb_strtolower($r['libelle']), $needle)
            || str_contains(mb_strtolower((string) $r['service']), $needle);
    }

    /** Les lignes de l'arbre seules : l'assiette des totaux et du plafond, comme dans le document. */
    public function lignesArbre(): array
    {
        return $this->ajustee()[1];
    }

    public function lignesLibres(): array
    {
        return $this->ajustee()[2];
    }

    public function totaux(): array
    {
        return CdmtProgrammationService::cumuls($this->lignesArbre());
    }

    public function totauxLibres(): array
    {
        return CdmtProgrammationService::cumuls($this->lignesLibres());
    }

    /**
     * Le plafond du CBMT face à la programmation, titre par titre et année par année, recompté avec la
     * frappe. Un dépassement est nommé sans bloquer : la porte d'écriture du CDMT est le refus du
     * service (verrou du document, maturité, mesure nouvelle), pas une enveloppe tenue à la main.
     *
     * @return array<string, mixed>
     */
    public function plafond(): array
    {
        $plafond = $this->etat()['plafond'];
        if ($plafond === []) {
            return [];
        }

        $programme = [];
        foreach ($this->lignesArbre() as $r) {
            $titre = (int) $r['titre'];
            foreach (CdmtProgrammationService::HORIZON as $d) {
                $programme[$titre]["n_plus_$d"] = ($programme[$titre]["n_plus_$d"] ?? 0.0)
                    + (float) $r['cellules']["n_plus_{$d}_cp"];
            }
        }

        $titres = array_unique(array_merge(array_keys($plafond['par_titre']), array_keys($programme)));
        sort($titres);

        $lignes = [];
        foreach ($titres as $titre) {
            $annees = [];
            foreach (CdmtProgrammationService::HORIZON as $d) {
                $plaf = (float) ($plafond['par_titre'][$titre]["n_plus_$d"] ?? 0);
                $prog = (float) ($programme[$titre]["n_plus_$d"] ?? 0);
                $annees[$d] = ['plafond' => $plaf, 'programme' => $prog, 'ecart' => $plaf - $prog];
            }

            $lignes[] = [
                'titre' => $titre,
                'libelle' => $plafond['par_titre'][$titre]['libelle'] ?? ($titre ? "Titre $titre" : 'Sans titre'),
                'sans_plafond' => ! isset($plafond['par_titre'][$titre]),
                'annees' => $annees,
            ];
        }

        $n = $this->anneeCourante();
        $total = [];
        foreach (CdmtProgrammationService::HORIZON as $d) {
            $cle = "n_plus_$d";
            $plaf = (float) ($plafond['total'][$cle] ?? 0);
            $prog = array_sum(array_map(fn (array $l) => $l['annees'][$d]['programme'], $lignes));
            $total[$cle] = ['annee' => $n + $d, 'plafond' => $plaf, 'programme' => $prog, 'ecart' => $plaf - $prog];
        }

        return ['numero' => $plafond['numero'], 'lignes' => $lignes, 'total' => $total];
    }

    /** Le contrôle collectif : l'écart est dit, il ne bloque pas la saisie. */
    public function collectif(): array
    {
        return $this->etat()['collectif'];
    }

    public function defauts(): array
    {
        return $this->etat()['defauts'];
    }

    public function document(): ?array
    {
        return $this->etat()['cdmt'];
    }

    public function cbmt(): ?array
    {
        return $this->etat()['cbmt'];
    }

    public function exercice(): ?array
    {
        return $this->etat()['exercice'];
    }

    // =========================================================
    // LA FRAPPE
    // =========================================================

    /**
     * Ce que porte la frappe : les cellules qui diffèrent réellement de la base — les seules envoyées —
     * et les compteurs de la barre basse. Une case qui reprend son montant en base n'est pas une saisie :
     * l'envoyer marquerait des centaines de lignes « modifiées » pour rien.
     *
     * @return array{frappes:array<string,array<string,int>>, codes:list<string>, modifiees:int, frappees:int, invalide:int, videes:int, lignes:int}
     */
    public function modifications(): array
    {
        if ($this->frappes !== null) {
            return $this->frappes;
        }

        $frappes = [];
        $codes = [];
        $modifiees = $frappees = $invalide = $videes = 0;

        foreach (array_merge($this->lignesArbre(), $this->lignesLibres()) as $r) {
            $en_attente = false;

            foreach ($r['frappe'] as $colonne => $brut) {
                $colonne = (string) $colonne;
                $frappees++;

                if (! array_key_exists($colonne, $r['base'])) {
                    $invalide++;
                    $en_attente = true;

                    continue;
                }

                if (trim((string) $brut) === '') {
                    $videes++;

                    continue;
                }

                if (in_array($colonne, $r['invalide'], true)) {
                    $invalide++;
                    $en_attente = true;

                    continue;
                }

                if (abs((float) $r['cellules'][$colonne] - (float) $r['base'][$colonne]) < 0.5) {
                    continue;
                }

                $modifiees++;
                $en_attente = true;
                $frappes[$r['cle']][$colonne] = (int) $r['cellules'][$colonne];
            }

            if ($en_attente) {
                $codes[] = $r['code'] !== '' ? $r['code'] : ($r['libelle'] !== '' ? $r['libelle'] : $r['cle']);
            }
        }

        return $this->frappes = [
            'frappes' => $frappes,
            'codes' => $codes,
            'modifiees' => $modifiees,
            'frappees' => $frappees,
            'invalide' => $invalide,
            'videes' => $videes,
            'lignes' => count($codes),
        ];
    }

    /** Clé de frappe : « t:12 » devient « t-12 », seul format qui traverse sans histoire une liaison Livewire. */
    public static function cle(string $frappe): string
    {
        return str_replace(':', '-', $frappe);
    }

    /**
     * Les clés du service pour la frappe de la grille : le service ne reconnaît que « t:12 » / « l:7 »,
     * et la page ne peut pas les frapper telles quelles — un deux-points casse le chemin de liaison.
     *
     * @param array<string, array<string, int>> $frappes
     * @return array<string, array<string, int>>
     */
    public static function frappesDuService(array $frappes): array
    {
        $rendu = [];
        foreach ($frappes as $cle => $saisies) {
            $rendu[str_replace('-', ':', (string) $cle)] = $saisies;
        }

        return $rendu;
    }

    /** « 1 234 567 » → 1234567. Null si la frappe n'est pas un franc entier positif. */
    public static function normaliser(string $brut): ?int
    {
        $net = str_replace(["\u{00A0}", "\u{202F}", ' ', "\t"], '', trim($brut));

        return preg_match('/^\d+$/', $net) ? (int) $net : null;
    }

    // =========================================================
    // FILTRES
    // =========================================================

    /** @return array<int, string> année => libellé du sélecteur */
    public function annees(): array
    {
        $options = [];

        foreach ($this->service()->anneesDisponibles() as $a) {
            $options[$a['annee']] = 'Exercice ' . $a['annee']
                . ' · ' . (Exercice::STATUTS[$a['statut']] ?? $a['statut'])
                . ($a['avec_cdmt'] ? ' · CDMT existant' : ' · CDMT à créer');
        }

        if ($this->annee && ! isset($options[$this->annee])) {
            $options = [$this->annee => 'Exercice ' . $this->annee . ' · sélectionné'] + $options;
        }

        return $options;
    }

    /** Une frappe non enregistrée serait jetée par le changement d'année : elle est refusée, pas perdue. */
    protected function refuserFrapesEnAttente(): bool
    {
        $m = $this->modifications();

        if ($m['codes'] === []) {
            return false;
        }

        $this->refus('Frapes non enregistrées',
            $m['lignes'] . ' imputation(s) portent une valeur différente de la base : '
            . implode(' · ', array_slice($m['codes'], 0, 6)) . ($m['lignes'] > 6 ? ' …' : '')
            . '. Enregistrez la programmation ou annulez les frappes avant de changer d\'année — '
            . 'passer à une autre année sans cela jetterait la saisie.');

        return true;
    }

    public function changerAnnee(int $annee): void
    {
        if ($annee === $this->annee) {
            return;
        }

        if ($this->refuserFrapesEnAttente()) {
            return;
        }

        $this->annee = $annee;
        $this->saisie = [];
        $this->motifs = [];
        $this->viderCache();
    }

    public function recharger(): void
    {
        $this->saisie = [];
        $this->motifs = [];
        $this->viderCache();

        Notification::make()->color('gray')->title('Frapes annulées')
            ->body('Les cases sont revenues aux montants enregistrés.')->send();
    }

    protected function viderCache(): void
    {
        $this->etat = null;
        $this->ajustement = null;
        $this->frappes = null;
    }

    // =========================================================
    // ENREGISTREMENT
    // =========================================================

    public function enregistrer(): void
    {
        if (! $this->peutSaisir()) {
            $this->refus('Action non autorisée',
                'Il faut la permission « update_cdmt_exercice » pour programmer le CDMT. '
                . 'La grille reste consultable.');

            return;
        }

        $m = $this->modifications();

        if ($m['invalide'] > 0) {
            $this->motifs = [$m['invalide']
                . ' case(s) frappée(s) ne sont pas des francs entiers positifs : la grille se saisit sans '
                . 'signe négatif ni séparateur décimal. Corrigez-les ou annulez les frappes.'];
            $this->refus('Rien n\'a été enregistré', implode(' | ', $this->motifs));

            return;
        }

        if ($m['frappes'] === []) {
            Notification::make()->color('gray')->title('Rien à enregistrer')
                ->body($m['frappees'] > 0
                    ? $m['frappees'] . ' case(s) frappée(s), aucune ne diffère du montant déjà en base'
                        . ($m['videes'] > 0 ? ' (' . $m['videes'] . ' vide(s), donc non touchée(s)).' : '.')
                    : 'Aucune case n\'a été touchée.')
                ->send();

            return;
        }

        try {
            $bilan = $this->service()->enregistrer($this->annee, $this->frappesDuService($m['frappes']));
        } catch (DomainException $e) {
            $this->motifs = preg_split('/\R/', trim($e->getMessage())) ?: [$e->getMessage()];
            $this->refus('Rien n\'a été enregistré', implode(' | ', $this->motifs));

            return;
        } catch (Throwable $e) {
            $this->motifs = [$e->getMessage()];
            $this->refus('Échec de l\'enregistrement', $e->getMessage());

            return;
        }

        $this->saisie = [];
        $this->motifs = [];
        $this->viderCache();

        Notification::make()->success()->title('CDMT ' . $bilan['numero'] . ' — programmation ' . $bilan['annee'] . '→')
            ->body($bilan['cellules'] . ' cellule(s) sur ' . ($bilan['creees'] + $bilan['modifiees'])
                . ' imputation(s) : ' . $bilan['creees'] . ' ligne(s) créée(s), '
                . $bilan['modifiees'] . ' mise(s) à jour.')
            ->persistent()->send();
    }

    /** @return list<int> les trois années programmées */
    public function anneesProjection(): array
    {
        $n = $this->anneeCourante();

        return array_map(fn (int $d) => $n + $d, CdmtProgrammationService::HORIZON);
    }

    // =========================================================
    // VUE
    // =========================================================

    protected function getViewData(): array
    {
        $n = $this->anneeCourante();

        $years = [];
        foreach (CdmtProgrammationService::HORIZON as $d) {
            $years[$d] = $n + $d;
        }

        return [
            'lignes' => $this->lignes(),
            'totaux' => $this->totaux(),
            'totauxLibres' => $this->totauxLibres(),
            'plafond' => $this->plafond(),
            'collectif' => $this->collectif(),
            'defauts' => $this->defauts(),
            'document' => $this->document(),
            'cbmt' => $this->cbmt(),
            'exercice' => $this->exercice(),
            'annees' => $this->annees(),
            'annee' => $n,
            'years' => $years,
            'axes' => array_keys(CdmtProgrammationService::SENS),
            'sens' => CdmtProgrammationService::SENS,
            'modifs' => $this->modifications(),
            'peutSaisir' => $this->peutSaisir(),
            'motifs' => $this->motifs,
        ];
    }

    protected function getHeaderActions(): array
    {
        $document = $this->document();

        return [
            Action::make('lignes')
                ->label('Lignes du CDMT')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->outlined()
                ->visible(fn () => $document !== null)
                ->url(fn () => CdmtExerciceResource::getUrl('edit', ['record' => $document['id']]))
                ->openUrlInNewTab(),

            Action::make('recharger')
                ->label('Annuler les frappes')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->outlined()
                ->action(fn () => $this->recharger()),

            Action::make('enregistrer')
                ->label('Enregistrer la programmation')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->action(fn () => $this->enregistrer()),
        ];
    }
}

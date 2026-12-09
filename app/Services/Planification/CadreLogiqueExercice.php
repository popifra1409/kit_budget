<?php

namespace App\Services\Planification;

use App\Models\Exercice;
use App\Models\SousProgrammeEp;
use Illuminate\Support\Collection;

/**
 * Cadre logique de l'EXERCICE : la matière d'un seul état pour TOUS les sous-programmes.
 *
 * Ce service n'invente aucune règle de descente. Il range un `CadreLogiqueEtendu` par
 * sous-programme — donc les trois partis pris de celui-ci (la porteuse suit sa mère, `actif`
 * ne filtre rien, l'exercice vient du constructeur et jamais de la session) — et se contente
 * d'additionner ce que chaque matrice rend déjà. C'est ce qui garantit qu'un chiffre lu ici
 * se relit à l'identique dans l'état d'un sous-programme seul.
 *
 * Deux partis pris propres à l'état entier :
 *
 *  - TOUS les sous-programmes sortent, y compris ceux sans aucune action. Les écarter rendrait
 *    « rien à programmer » et « rien ici » identiques, et le lecteur ne pourrait plus dire si
 *    l'année est vide ou si la structure manque. `sansAction()` les nomme au chapeau.
 *
 *  - les anomalies restent SOUS leur sous-programme. Une liste Fusionnée des quatre matrice
 *    perdrait le code du sous-programme qui porte la tâche, et c'est lui que le gestionnaire
 *    doit retrouver pour relier un compte.
 *
 * L'ordre suit `SousProgrammeEp::code`, jamais l'identifiant : l'état se relit comme le
 * document de programmation.
 */
class CadreLogiqueExercice
{
    /** @var Collection<int, CadreLogiqueEtendu>|null une descente par sous-programme, une seule fois */
    private ?Collection $rapports = null;

    public function __construct(public readonly Exercice $exercice) {}

    /** @return Collection<int, SousProgrammeEp> */
    public function sousProgrammes(): Collection
    {
        return SousProgrammeEp::orderBy('code')->orderBy('id')->get();
    }

    /** @return Collection<int, CadreLogiqueEtendu> un rapport par sous-programme, dans l'ordre des codes */
    public function rapports(): Collection
    {
        return $this->rapports ??= $this->sousProgrammes()
            ->map(fn (SousProgrammeEp $sp) => new CadreLogiqueEtendu($sp, $this->exercice))
            ->values();
    }

    /** @return Collection<int, CadreLogiqueEtendu> les sous-programmes sans aucune action pour l'exercice */
    public function sansAction(): Collection
    {
        return $this->rapports()->filter(fn (CadreLogiqueEtendu $r) => $r->estVide())->values();
    }

    /**
     * Une ligne par sous-programme : ce que lit l'onglet « Synthèse » comme le chapeau du PDF.
     *
     * @return Collection<int, array{code: ?string, libelle: ?string, titre: string, actions: int,
     *     lignes: int, sans_compte: int, ae: float, cp: float, vide: bool}>
     */
    public function synthese(): Collection
    {
        return $this->rapports()->map(function (CadreLogiqueEtendu $r) {
            $anomalies = $r->anomalies();

            return [
                'code' => $r->sousProgramme->code,
                'libelle' => $r->sousProgramme->libelle,
                'titre' => $r->titre(),
                'actions' => $r->actions()->count(),
                'lignes' => count($r->lignes()),
                'sans_compte' => count($anomalies['sans_budget']),
                'ae' => $r->totalAe(),
                'cp' => $r->totalCp(),
                'vide' => $r->estVide(),
            ];
        })->values();
    }

    public function totalAe(): float
    {
        return (float) $this->rapports()->sum(fn (CadreLogiqueEtendu $r) => $r->totalAe());
    }

    public function totalCp(): float
    {
        return (float) $this->rapports()->sum(fn (CadreLogiqueEtendu $r) => $r->totalCp());
    }

    public function nbLignes(): int
    {
        return (int) $this->rapports()->sum(fn (CadreLogiqueEtendu $r) => count($r->lignes()));
    }

    /** @return array{reclassees: int, absentes: int, sans_budget: int} les trois listes, additionnées */
    public function anomalies(): array
    {
        $n = ['reclassees' => 0, 'absentes' => 0, 'sans_budget' => 0];

        foreach ($this->rapports() as $r) {
            foreach ($r->anomalies() as $cle => $liste) {
                $n[$cle] += count($liste);
            }
        }

        return $n;
    }

    /** L'intitulé demandé pour l'état : l'exercice, rien d'autre. */
    public function titre(): string
    {
        return "Cadre Logique exercice {$this->exercice->annee}";
    }

    /** Le nom du fichier téléchargé, sans le mot « étendu ». */
    public function nomFichier(): string
    {
        return "cadre-logique-exercice-{$this->exercice->annee}";
    }

    public static function formatMontant(float $montant): string
    {
        return CadreLogiqueEtendu::formatMontant($montant);
    }
}

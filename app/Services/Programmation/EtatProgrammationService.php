<?php

namespace App\Services\Programmation;

use App\Models\SousProgrammeEp;

/**
 * L'état « tableau de programmation », une seule fois : les blocs du classeur soumis — un par sous-programme,
 * l'arbre action → activité → tâche, les sous-totaux de chaque niveau, le total du bloc — et leur trame.
 *
 * #135 étape 7 : l'écran, l'Excel et le PDF partent d'ici. Ils ne peuvent pas diverger sur une case.
 *
 * La trame est mesurée sur `Tableau de programmation CDMT_2027-2029 HGY.xlsx` (feuilles `SP1`…`SP4`) :
 * **une ligne 1 = le titre du sous-programme, une ligne 2 = son objectif (l'une et l'autre fusionnées sur les
 * vingt colonnes), deux lignes d'en-tête (3 et 4), puis une rangée par niveau de l'arbre à partir de la 5.**
 * Les neuf intitulés descriptifs courent sur la ligne 3 — `Actions · Activités · Tâches · Services
 * bénéficiaires · Code budgétaire · Nature économique · Coût total · Nature (I ou F) · Maturité (VISA /
 * NON VISA)` — chacun fusionné sur les lignes 3-4 (`A3:A4`…`I3:I4`) ; les colonnes A..I sont donc les neuf de
 * `CHAMPS`, aucune colonne « Titre ». Viennent les onze colonnes de montants : l'année fusionnée sur ses sens
 * (`J3:K3` = N, `L3:N3` = N+1, `O3:Q3` = N+2, `R3:T3` = N+3) et la ligne 4 portant `AE · CP · LR/MN`. Trois
 * mots diffèrent du fichier — `Services` et `Coût` accentués, `VISA / NON VISA` espacé — pour suivre le français
 * de l'écran ; `sonde_bp_cablage.php` les admet. Les montants sont au format `#,##0`, la volette est figée en
 * `B5`, la feuille est paysage ajustée en largeur.
 *
 * Le classeur écrit l'action sur sa propre ligne, l'activité sur la suivante (`B6:B14` fusionné), la tâche
 * sur la suivante et ses lignes de nomenclature dessous : c'est l'escalier que rend déjà l'écran, et
 * `blocs()` le produit dans cet ordre.
 */
class EtatProgrammationService
{
    /** Libellés de maturité du classeur, repris de la fiche de ligne du CDMT. */
    public const MATURITES = [
        'etudes'      => 'Études / faisabilité',
        'dao'         => 'Projet de DAO',
        'en_cours'    => 'En cours de réalisation',
        'mature'      => 'Mature (visa obtenu)',
        'non_requise' => 'Non requise (hors investissement)',
    ];

    /**
     * Les neuf intitulés descriptifs de la trame, dans l'ordre du classeur : [intitulé, clé de rangée, genre].
     * L'en-tête de l'écran (`budget-programme-entete.blade.php`) reprend ces mêmes mots, et le témoin juge
     * l'un contre l'autre.
     */
    public const CHAMPS = [
        ['Actions', 'action', 'texte'],
        ['Activités', 'activite', 'texte'],
        ['Tâches', 'tache', 'texte'],
        ['Services bénéficiaires', 'service', 'texte'],
        ['Code budgétaire', 'code', 'texte'],
        ['Nature économique', 'nature_economique', 'texte'],
        ['Coût total', 'cout_total', 'nombre'],
        ['Nature (I ou F)', 'nature_if', 'texte'],
        ['Maturité (VISA / NON VISA)', 'maturite', 'texte'],
    ];

    /** @return list<array{annee:string, sens:string, cle:string}> les onze colonnes de montants, après les neuf champs */
    public static function colonnesDeMontant(int $annee, array $years): array
    {
        $colonnes = [
            ['annee' => (string) $annee, 'sens' => CdmtProgrammationService::SENS['ae'], 'cle' => 'n_ae'],
            ['annee' => (string) $annee, 'sens' => CdmtProgrammationService::SENS['cp'], 'cle' => 'n_cp'],
        ];

        foreach (CdmtProgrammationService::HORIZON as $d) {
            foreach (CdmtProgrammationService::SENS as $cle => $libelle) {
                $colonnes[] = [
                    'annee' => (string) ($years[$d] ?? $annee + $d),
                    'sens'  => $libelle,
                    'cle'   => "n_plus_{$d}_{$cle}",
                ];
            }
        }

        return $colonnes;
    }

    /** Les années projetées telles que le classeur les annote : 1 => 2027, 2 => 2028, 3 => 2029. */
    public static function years(array $etat): array
    {
        $n = (int) ($etat['annee'] ?? now()->year);
        $years = [];
        foreach (CdmtProgrammationService::HORIZON as $d) {
            $years[$d] = $n + $d;
        }

        return $years;
    }

    /** Le payload des deux exports : les données du service + ce que le gabarit rend. */
    public function rendus(?int $annee = null): array
    {
        $etat = app(CdmtProgrammationService::class)->construire($annee);

        return $etat + [
            'years' => self::years($etat),
            'sens'  => CdmtProgrammationService::SENS,
            'blocs' => self::blocs($etat),
        ];
    }

    /**
     * Les blocs de l'état, un par sous-programme, dans l'ordre du classeur : titre, objectif, puis les rangées
     * plates (action · activité · tâche · total), les montants de chaque niveau venant de ses sous-totaux.
     * Les mesures nouvelles hors tâche ferment l'état en un dernier bloc.
     *
     * @return list<array{code:string, titre:string, objectif:string, hors_bloque:bool, rangs:list<array>}>
     */
    public static function blocs(array $etat): array
    {
        $objectifs = SousProgrammeEp::query()->pluck('objectif', 'id')->all();
        $blocs = [];

        foreach ($etat['sous_programmes'] ?? [] as $bloc) {
            $sp = $bloc['sous_programme'];
            $rangs = [];

            foreach ($bloc['actions'] as $noeudAction) {
                $rangs[] = self::rangee('action',
                    ['action' => self::libelleNoeud('Action', $noeudAction['action'])], $noeudAction['totaux']);

                foreach ($noeudAction['activites'] as $noeudActivite) {
                    $rangs[] = self::rangee('activite',
                        ['activite' => self::libelleNoeud('Activité', $noeudActivite['activite'])], $noeudActivite['totaux']);

                    foreach ($noeudActivite['lignes'] as $ligne) {
                        $rangs[] = self::rangee('tache', [
                            'tache'             => $ligne['libelle'],
                            'service'           => $ligne['service'] ?: '—',
                            'code'              => $ligne['code'] !== '' ? $ligne['code'] : '—',
                            'nature_economique' => $ligne['libelle_titre'] ?: '—',
                            'nature_if'         => self::natureIf($ligne),
                            'maturite'          => self::MATURITES[$ligne['maturite']] ?? ($ligne['maturite'] ?: '—'),
                        ], self::montants($ligne));
                    }
                }
            }

            $rangs[] = self::rangee('total',
                ['action' => 'Total sous-programme ' . ($sp['code'] ?? '')], $bloc['totaux']);

            $blocs[] = [
                'code'        => (string) ($sp['code'] ?? ''),
                'titre'       => $sp ? self::libelleNoeud('Sous-Programme', $sp) : 'Sous-programme non rattaché',
                'objectif'    => (string) ($sp ? ($objectifs[$sp['id']] ?? '') : ''),
                'hors_bloque' => $sp === null,
                'rangs'       => $rangs,
            ];
        }

        $libres = $etat['lignes_libres'] ?? [];
        if ($libres !== []) {
            $rangs = [];
            foreach ($libres as $ligne) {
                $rangs[] = self::rangee('tache', [
                    'tache'             => $ligne['libelle'],
                    'service'           => '—',
                    'code'              => $ligne['code'] !== '' ? $ligne['code'] : '—',
                    'nature_economique' => $ligne['libelle_titre'] ?: '—',
                    'nature_if'         => self::natureIf($ligne),
                    'maturite'          => self::MATURITES[$ligne['maturite']] ?? ($ligne['maturite'] ?: '—'),
                ], self::montants($ligne));
            }
            $rangs[] = self::rangee('total', ['action' => 'Total des mesures nouvelles hors tâche'],
                CdmtProgrammationService::cumuls($libres));

            $blocs[] = [
                'code'        => '',
                'titre'       => 'Mesures nouvelles hors tâche',
                'objectif'    => 'Lignes posées dans le CDMT sans tâche porteuse : non comprises dans les '
                    . 'sous-totaux des blocs ci-dessus.',
                'hors_bloque' => true,
                'rangs'       => $rangs,
            ];
        }

        return $blocs;
    }

    /** Une rangée du gabarit : ses neuf cases descriptives et ses montants, complétés par défaut. */
    protected static function rangee(string $niveau, array $cases, array $montants): array
    {
        return $cases + [
            'action' => '', 'activite' => '', 'tache' => '', 'service' => '', 'code' => '',
            'nature_economique' => '', 'nature_if' => '', 'maturite' => '',
        ] + [
            'niveau'     => $niveau,
            'cout_total' => (float) ($montants['cout_total'] ?? 0),
            'montants'   => $montants,
        ];
    }

    /** Les montants d'une rangée, sous la forme unique que lit le gabarit : rappel N, neuf cellules, coût. */
    public static function montants(array $noeud): array
    {
        return isset($noeud['cellules'])
            ? $noeud['cellules'] + [
                'n_ae'       => $noeud['rappel']['ae'],
                'n_cp'       => $noeud['rappel']['cp'],
                'cout_total' => $noeud['cout_total'],
            ]
            : $noeud;
    }

    /** La « Nature (I ou F) » du classeur : investissement ou fonctionnement, tel qu'il le note. */
    public static function natureIf(array $ligne): string
    {
        return $ligne['est_investissement'] ? 'I' : 'F';
    }

    /** Le libellé d'un niveau de l'arbre, tel que le classeur l'écrit : « Action 1.1 : Prévention… ». */
    public static function libelleNoeud(string $bande, ?array $noeud): string
    {
        if (! $noeud) {
            return '';
        }

        return $bande . ($noeud['code'] !== '' ? ' ' . $noeud['code'] : '')
            . ($noeud['libelle'] !== '' ? ' : ' . $noeud['libelle'] : '');
    }

    /**
     * Les deux lignes d'en-tête de la trame, dans l'ordre des vingt colonnes : la première porte les neuf
     * intitulés descriptifs puis l'année (répétée sur chacun de ses sens, le writer fond les cases), la seconde
     * porte `AE · CP · LR/MN`. Mesurée sur `SP3` : `A3:A4`…`I3:I4` puis `J3:K3`, `L3:N3`, `O3:Q3`, `R3:T3`.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function entetes(int $annee, array $years): array
    {
        $haute  = array_column(self::CHAMPS, 0);
        $basse  = array_fill(0, count(self::CHAMPS), '');

        foreach (self::colonnesDeMontant($annee, $years) as $col) {
            $haute[] = $col['annee'];
            $basse[] = $col['sens'];
        }

        return [$haute, $basse];
    }

    /**
     * Les colonnes de montants groupées par année, pour les fusions de la ligne d'en-tête : la première année
     * occupe `J`-`K` (deux sens), les trois suivantes `L`-`N`, `O`-`Q`, `R`-`T` (trois sens).
     *
     * @return list<array{annee:string, debut:int, fin:int}>
     */
    public static function groupesAnnees(int $annee, array $years): array
    {
        $groupes = [];
        $i = count(self::CHAMPS);

        foreach (self::colonnesDeMontant($annee, $years) as $col) {
            $i++;
            $dernier = $groupes === [] ? null : $groupes[count($groupes) - 1];

            if ($dernier !== null && $dernier['annee'] === $col['annee']) {
                $groupes[count($groupes) - 1]['fin'] = $i;
                continue;
            }

            $groupes[] = ['annee' => $col['annee'], 'debut' => $i, 'fin' => $i];
        }

        return $groupes;
    }

    /**
     * Une rangée plate de la trame : les vingt valeurs dans l'ordre des colonnes. Le vide sort en `null` —
     * `fromArray()` laisse la case blanche, comme sur la feuille soumise où seule la colonne du niveau rempli
     * porte un texte. L'écran, lui, imprime « — », parce qu'un blanc sur papier se lit comme une absence.
     *
     * @return list<int|string|null>
     */
    public static function rangeeDeValeurs(array $rang, int $annee, array $years): array
    {
        $valeurs = array_map(
            fn (array $champ) => self::valeur($rang[$champ[1]] ?? '', $champ[2]),
            self::CHAMPS
        );

        $montants = $rang['montants'];
        foreach (self::colonnesDeMontant($annee, $years) as $col) {
            $valeurs[] = self::valeur($montants[$col['cle']] ?? 0, 'nombre');
        }

        return $valeurs;
    }

    /** Une case de la trame : la chaîne telle quelle, le franc en nombre ou rien. */
    protected static function valeur(mixed $valeur, string $genre): mixed
    {
        if ($genre === 'nombre') {
            return (float) $valeur > 0 ? round((float) $valeur) : null;
        }

        return $valeur === '' ? null : (string) $valeur;
    }

    /**
     * Le nom de feuille Excel — 31 caractères, sans `[]:*?/\`, unique dans le classeur. Le classeur soumis
     * numérote ses feuilles `SP1`…`SP4` ; la position n'a pas de sens ici (un sous-programme peut être absent
     * d'une année à l'autre), c'est le code du sous-programme qui nomme la feuille.
     */
    public static function titreFeuille(array $bloc, array $prises = []): string
    {
        $nom = $bloc['code'] !== '' ? $bloc['code'] : ($bloc['hors_bloque'] ? 'Mesures nouvelles' : 'Sans code');
        $nom = trim(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $nom));

        $i = 1;
        while (in_array($nom, $prises, true)) {
            $suffixe = ' ' . ++$i;
            $nom = mb_substr(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $bloc['titre']), 0, 31 - mb_strlen($suffixe)) . $suffixe;
        }

        return mb_substr($nom, 0, 31);
    }
}

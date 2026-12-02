<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Exercice;
use App\Models\LigneBudgetaire;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Porte dans le classeur 2027 les PRÉVISIONS DE DÉPENSES telles qu'elles ont été arbitrées au
 * collectif CB-2026-004, et elles seules : la colonne « Prévisions 2027 » de la feuille DÉPENSES du
 * classeur `COLLECTIF_2026_CB-2026-004_20261130_193200.xlsx`, recopiée ci-dessous imputation par
 * imputation. C'est #99 étape 2c, après `ReconductionExercice2027Seeder` — la recopie pose la
 * dotation finale 2026, ce seed-la pose l'arbitrage du collectif sur 2027.
 *
 * Trois règles commandent l'écriture :
 *   1. LE CLASSEUR PARLE, LA BASE TAIT. Une imputation n'est réécrite que si le classeur la chiffre.
 *      Les 48 lignes 2027 que le classeur laisse vides gardent leur reconduction : une case vide
 *      n'est pas un « 0 », c'est l'absence d'arbitrage. Les zéros du classeur, eux, sont des
 *      arbitrages — ils sont portés et nommés à l'impression.
 *   2. ON ÉCRIT `budget_initial`, JAMAIS `budget_rectifie`. Le modèle recalcule le rectifié, les
 *      deux disponibles et le total du classeur à chaque sauvegarde ; écrire le rectifié directement
 *      laisserait la ligne se réécrire elle-même à la première sauvegarde d'écran.
 *   3. UNE IMPUTATION SANS LIGNE EST NOMMÉE, JAMAIS CRÉÉE. Ce seed ne fabrique aucune ligne de
 *      budget : une imputation chiffrée au classeur et absente du classeur 2027 est reportée en
 *      liste, c'est une décision d'ouverture de ligne, pas un import.
 *
 * Le total 2027 tombe à 14 996 817 788.02 F quand les recettes reconduites restent à
 * 15 524 083 775 F : l'écart de 527 265 986.98 F est imprimé, pas corrigé. Tenir l'équilibre est un
 * geste de saisie (la prévision de recette reste modifiable à l'écran), pas un effet de bord d'un seed.
 *
 * Vérifié sur kit_budget le 2026-12-02 (harnais/sonde_previsions_2027.php, tout en rollBack) :
 * 27/27 vertes, et 18 des 19 mutants tués à la vérification annoncée. Les quatre refus (année
 * absente, année sans classeur, deux classeurs, classeur non modifiable) comme l'ambiguïté de code
 * sont posés sur fixtures — le doublon légal vient d'un code padded d'un espace, seul état que les
 * deux index uniques laissent passer. Le survivant est nommé : retirer `sansExercice()` ne change
 * rien en console, la portée globale de `HasExercice` se désactive seule hors tests — la méthode est
 * une porte défensive pour un futur appel depuis un écran, pas la raison d'être de la clé par code.
 *
 * Lancement (production, après la recopie 2026 → 2027) :
 *   DB_DATABASE=kit_budget php artisan db:seed --class=ReconductionExercice2027Seeder
 *   DB_DATABASE=kit_budget php artisan db:seed --class=Previsions2027ClasseurSeeder
 */
class Previsions2027ClasseurSeeder extends Seeder
{
    public int $annee = 2027;

    /**
     * « Prévisions 2027 » de la feuille DÉPENSES du classeur CB-2026-004, en francs CFA.
     * Clé = CODE d'imputation (la clé métier des lignes, cf. `LigneBudgetaire::doublonDeCode()`),
     * pas l'identifiant de nomenclature : les identifiants diffèrent d'un parc à l'autre.
     */
    private const PREVISIONS = [
        '171400' => 350000000,
        '211100' => 5000000,
        '211102' => 10000000,
        '211103' => 35000000,
        '211106' => 5000000,
        '231300' => 1000000000,
        '231302' => 100000000,
        '241210' => 120000000,
        '241216' => 0,
        '241217' => 400000000,
        '241220' => 25000000,
        '241221' => 50000000,
        '241222' => 15000000,
        '241223' => 40000000,
        '241225' => 60000000,
        '241227' => 25000000,
        '241228' => 10000000,
        '241229' => 0,
        '241231' => 0,
        '241233' => 50000000,
        '244392' => 10000000,
        '244393' => 150000000,
        '244394' => 250000000,
        '244395' => 75000000,
        '244399' => 50000000,
        '244402' => 30000000,
        '244403' => 100000000,
        '244404' => 200000000,
        '244409' => 50000000,
        '244410' => 0,
        '244411' => 400000000,
        '244412' => 0,
        '244413' => 50000000,
        '244414' => 10000000,
        '244415' => 135000000,
        '601300' => 200000000,
        '601301' => 15855350,
        '601500' => 150000000,
        '601501' => 12000000,
        '601502' => 50000000,
        '601701' => 10100000,
        '601800' => 0,
        '601801' => 0,
        '601805' => 0,
        '601806' => 0,
        '601810' => 0,
        '605090' => 35000000,
        '605190' => 200000000,
        '605500' => 50000000,
        '605600' => 60000000,
        '606040' => 30300000,
        '606100' => 3700000,
        '606102' => 0,
        '606103' => 0,
        '606502' => 0,
        '606503' => 0,
        '606600' => 500000000,
        '606601' => 40000000,
        '606605' => 20000000,
        '606606' => 300000000,
        '606607' => 15000000,
        '606608' => 380000000,
        '606609' => 10000000,
        '606610' => 70000000,
        '606611' => 1300000000,
        '606612' => 25000000,
        '606613' => 10000000,
        '606614' => 200000000,
        '606615' => 60000000,
        '606616' => 20000000,
        '610301' => 1000000000,
        '611040' => 10000000,
        '611101' => 7000000,
        '611200' => 0,
        '611690' => 10000000,
        '613200' => 15000000,
        '614300' => 5000000,
        '614301' => 10000000,
        '614700' => 150000000,
        '614701' => 40000000,
        '614702' => 115000000,
        '617100' => 150000000,
        '617200' => 0,
        '617300' => 0,
        '617305' => 0,
        '617306' => 0,
        '617308' => 0,
        '617314' => 0,
        '617315' => 18250000,
        '617902' => 0,
        '617903' => 0,
        '617904' => 0,
        '618202' => 0,
        '619000' => 40000000,
        '619001' => 5000000,
        '619010' => 125000000,
        '619011' => 600000,
        '619030' => 500000,
        '619051' => 3000000,
        '619080' => 3000000,
        '619120' => 12000000,
        '619130' => 12000000,
        '619140' => 10000000,
        '619300' => 10000000,
        '633100' => 0,
        '633101' => 0,
        '633103' => 0,
        '633104' => 0,
        '633105' => 0,
        '633106' => 0,
        '638100' => 0,
        '638101' => 0,
        '641400' => 80000000,
        '641402' => 30000000,
        '641403' => 10000000,
        '641404' => 10000000,
        '641405' => 5000000,
        '641406' => 10000000,
        '641408' => 23800000,
        '641409' => 400000000,
        '641900' => 15000000,
        '641901' => 5000000,
        '641902' => 20000000,
        '641903' => 100000000,
        '642100' => 6000000,
        '642102' => 2000000,
        '642103' => 600000000.02,
        '642500' => 60000000,
        '666300' => 3000000,
        '669100' => 10000000,
        '669600' => 286460000,
        '669700' => 25000000,
        '669701' => 30000000,
        '669702' => 0,
        '669703' => 20000000,
        '669704' => 5000000,
        '669705' => 1024000000,
        '669706' => 35000000,
        '679101' => 5000000,
    ];

    public function run(): void
    {
        $exercice = Exercice::where('annee', $this->annee)->first();

        if (! $exercice) {
            throw new RuntimeException(
                "Aucun exercice {$this->annee} sur cette base : rien où porter les prévisions. "
                . 'Lancez d\'abord `php artisan db:seed --class=ReconductionExercice2027Seeder`.'
            );
        }

        // `sansExercice()` ne pèse qu'hors console : en CLI la portée globale de `HasExercice`
        // se désactive seule — mutant M19, 27/27 bornes restent vertes sans elle.
        $budgets = Budget::sansExercice()->where('exercice_id', $exercice->id)->orderBy('id')->get();

        if ($budgets->isEmpty()) {
            throw new RuntimeException(
                "Exercice {$this->annee} sans classeur de dépenses : les prévisions du collectif "
                . 'n\'ont rien à réécrire. La recopie 2026 → 2027 pose le classeur.'
            );
        }

        if ($budgets->count() > 1) {
            throw new RuntimeException('Exercice ' . $this->annee . ' portant ' . $budgets->count()
                . ' classeurs (' . $budgets->pluck('code')->implode(', ')
                . ') : lequel reçoit l\'arbitrage est une décision, pas un tri. Laissez-en un seul actif.');
        }

        $budget = $budgets->first();

        if (! $budget->estModifiable()) {
            throw new RuntimeException("Le classeur {$budget->code} n'est pas modifiable (statut : "
                . $budget->statut . ') : les crédits 2027 se portent par un collectif à l\'écran, '
                . 'pas par ce seed.');
        }

        $lignes = $this->lignesParCode($budget->id);
        $totalAvant = $this->totalDuClasseur($budget->id);

        $portees = 0;
        $dejaConformes = 0;
        $remisesAZero = [];
        $sansLigne = [];
        $ambigues = [];

        foreach (self::PREVISIONS as $code => $montant) {
            $montant = round((float) $montant, 2);

            if (! isset($lignes[$code])) {
                $sansLigne[] = "$code (" . number_format($montant, 0, ',', ' ') . ' F)';
                continue;
            }

            if (count($lignes[$code]) > 1) {
                $ambigues[] = "$code (" . count($lignes[$code]) . ' lignes)';
                continue;
            }

            $ligne = $lignes[$code][0];

            if (abs((float) $ligne->budget_initial - $montant) < 0.005) {
                $dejaConformes++;
                continue;
            }

            if ($montant === 0.0) {
                $remisesAZero[] = "$code (" . number_format((float) $ligne->budget_initial, 0, ',', ' ')
                    . ' F reconduits)';
            }

            $ligne->budget_initial = $montant;
            $ligne->save();
            $portees++;
        }

        $budget->refresh()->load('lignesBudgetaires');
        $budget->recalculerTotaux();

        $totalApres = $this->totalDuClasseur($budget->id);
        $recettes = (float) DB::selectOne('select coalesce(sum(coalesce(l.montant_rectifie, l.montant_prevu_initial, 0)), 0) s
            from lignes_previsions_recettes l join previsions_recettes p on p.id = l.prevision_recette_id
            where p.exercice_id = ?', [$exercice->id])->s;

        $ce_qui_reste = count($lignes) - ($portees + $dejaConformes);

        $this->say("Classeur {$budget->code} (exercice {$exercice->annee}, statut {$budget->statut}) :");
        $this->say('  · ' . count(self::PREVISIONS) . " imputations chiffrées au collectif CB-2026-004, "
            . $portees . ' portées, ' . $dejaConformes . ' déjà conformes');
        $this->say("  · " . number_format($totalAvant, 2, ',', ' ') . ' F → '
            . number_format($totalApres, 2, ',', ' ') . ' F de crédits 2027 ('
            . ($totalApres >= $totalAvant ? '+' : '−') . number_format(abs($totalApres - $totalAvant), 2, ',', ' ') . ' F)');
        $this->say("  · $ce_qui_reste ligne(s) du classeur 2027 non nommées par le collectif : "
            . 'leur reconduction est gardée');

        if ($remisesAZero !== []) {
            $this->say('  ⚠ ' . count($remisesAZero) . ' imputation(s) ramenée(s) à 0 F par le collectif :');
            foreach ($remisesAZero as $d) {
                $this->say("     • $d");
            }
        }

        if ($sansLigne !== []) {
            $this->say('  ⚠ ' . count($sansLigne) . " imputation(s) chiffrée(s) au collectif sans ligne dans {$budget->code}"
                . ' — aucune ligne n\'est créée ici :');
            foreach (array_slice($sansLigne, 0, 20) as $d) {
                $this->say("     • $d");
            }
            if (count($sansLigne) > 20) {
                $this->say('     • … et ' . (count($sansLigne) - 20) . ' autre(s)');
            }
        }

        if ($ambigues !== []) {
            $this->say('  ⚠ ' . count($ambigues) . " imputation(s) portant plusieurs lignes dans {$budget->code}"
                . ', non écrites : ' . implode(', ', $ambigues));
        }

        if (abs($totalApres - $recettes) > 0.005) {
            $this->say('  ⚠ Déséquilibre 2027 : dépenses ' . number_format($totalApres, 2, ',', ' ')
                . ' F contre recettes ' . number_format($recettes, 2, ',', ' ') . ' F, écart de '
                . number_format($totalApres - $recettes, 2, ',', ' ')
                . ' F. Rétablir l\'équilibre est une saisie de prévision de recettes à l\'écran.');
        }

        $this->say('');
        $this->say("✓ Prévisions 2027 alignées sur l'arbitrage du collectif — relance idempotente : "
            . 'les valeurs déjà portées sont comptées, pas réécrites.');
        $this->say('✓ php artisan view:clear (et optimize:clear si les caches sont posés) pour que les états relisent la base.');
    }

    /**
     * Les lignes du classeur, indexées par CODE d'imputation.
     *
     * La clé est le code et non l'identifiant de nomenclature : les imputations sont portées exercice
     * par exercice, seul le code suit la ligne de 2026 à 2027. Le `trim()` est décisif — deux
     * imputations vivantes dont le code ne diffère que par un espace final (le `varchar` garde les
     * espaces, l'index unique les voit donc distinctes) ramènent à la même clé et tombent sous le
     * refus d'ambiguïté, au lieu d'en faire écrire une et oublier l'autre.
     *
     * @return array<string, list<LigneBudgetaire>>
     */
    private function lignesParCode(int $budgetId): array
    {
        $lignes = LigneBudgetaire::where('budget_id', $budgetId)
            ->with('nomenclature')
            ->get();

        $parCode = [];
        foreach ($lignes as $ligne) {
            $code = trim((string) ($ligne->nomenclature->code ?? ''));
            if ($code === '') {
                continue;
            }
            $parCode[$code][] = $ligne;
        }

        return $parCode;
    }

    private function totalDuClasseur(int $budgetId): float
    {
        return (float) DB::selectOne('select coalesce(sum(coalesce(budget_rectifie, budget_initial, 0)), 0) s
            from lignes_budgetaires where budget_id = ? and deleted_at is null', [$budgetId])->s;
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

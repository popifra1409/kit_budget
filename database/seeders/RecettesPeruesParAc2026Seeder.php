<?php

namespace Database\Seeders;

use App\Models\Exercice;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * #130 — porte dans le logiciel les RECETTES RÉELLEMENT PERÇUES PAR L'AGENT COMPTABLE en 2026,
 * fragmentées sur les lignes d'imputation.
 *
 * Source : `SCAN_00/SCAN0000.PDF`, « SITUATION DES RECETTES DU 1er JANVIER AU 30 NOVEMBRE — (CAISSE) »,
 * onzième montant en dur dans la constance ci-dessous. Arbitrage du 04/12 : le scan est bien celui de
 * 2026, et le total qui fait foi est celui des **lignes imprimées**, 3 810 079 197 F. Le pied manuscrit
 * 4 425 205 698 F a été écarté : il ne retombe pas sur sa propre colonne (écart 615 126 501 F, facteur
 * 1,161447) et ne correspond à aucune agrégation de la base — caisse principale janvier→novembre =
 * 5 131 292 664 F, tous tiers = 12 409 974 749 F, tous tiers en attendu = 13 329 170 677 F.
 *
 * La clé de répartition, telle qu'il l'a dictée le 04/12 :
 *   1. SEULES LES LIGNES QUI ONT DÉJÀ PERÇU. Une imputation sans aucun montant de recette réelle sur
 *      les douze mois de 2026 ne reçoit rien : 64 des 80 lignes de la prévision sont servies,
 *      16 restent hors du registre.
 *   2. POIDS CUMULÉ JANVIER→m, ASSIETTE TOUS TIERS. Le mois `m` du scan est éclaté à la part de chaque
 *      ligne dans le encaissé cumulé de janvier à `m`, tous tiers confondus. Le mensuel sec était
 *      inutilisable : la caisse principale n'a qu'UNE ligne enregistrée en novembre (307 500 F), ce qui
 *      y aurait jeté les 393 810 233 F du mois entiers sur « 723112 Produits de Chirurgie Cardiaque ».
 *   3. FRANC ENTIER, SOLDE À LA PLUS GROSSE PART (#71). Chaque mois retombe à l'unité près sur son
 *      montant du scan — vérifié les onze mois, écart 0.
 *   4. DÉCEMBRE N'EST PAS SAISI. Le document s'arrête au 30 novembre : la cellule de décembre reste
 *      NULL, ce qui n'est pas un 0.
 *   5. UNE PART NULLE N'EST PAS UNE SAISIE. 19 des 704 cases (64 imputations × 11 mois) valent 0 F —
 *      une imputation encore sans historique ce mois-là (`140011` de janvier à avril, par exemple).
 *      Elles ne sont pas écrites : la cellule reste NULL comme décembre. Le registre porte donc
 *      685 cellules, pas 704.
 *
 * Conséquence à connaître : les miettes. `723130 Produits de Radiothérapie` reçoit 337 F en juillet,
 * 1 376 F sur l'année, parce que son historique résiduel pèse ce qu'il pèse. C'est la règle appliquée
 * au pied de la lettre, pas une perception réelle.
 *
 * Trois garde-fous avant la première écriture : la colonne doit exister (`migrate`), chaque code doit
 * désigner exactement UNE ligne active de la prévision de l'année, et une cellule déjà chiffrée
 * DIFFÉREMMENT n'est jamais écrasée — elle est nommée dans le bilan. Le seeder est donc idempotent :
 * la seconde passe écrit 0 cellule et répète le même bilan.
 *
 * Lancement :
 *   DB_DATABASE=kit_budget php artisan migrate
 *   DB_DATABASE=kit_budget php artisan db:seed --class=RecettesPeruesParAc2026Seeder
 */
class RecettesPeruesParAc2026Seeder extends Seeder
{
    private const ANNEE = 2026;

    private const COLONNE = 'montant_percu_ac';

    /** Mois du scan, dans l'ordre janvier → novembre. Décembre n'y est pas. */
    private const MOIS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];

    /**
     * code de nomenclature => montant perçu par l'AC, mois 1 à 11, en francs entiers.
     * Total 3 810 079 197 F, 64 imputations.
     */
    private const PERCU_AC = [
        '140009' => [9326051, 9824672, 11636983, 9632978, 9584738, 10542126, 9828174, 9300082, 9602467, 10409324, 11635566], // 111 323 161
        '140011' => [0, 0, 0, 0, 3157525, 2894099, 2312657, 1914843, 1757425, 1714585, 1742334], // 15 493 468
        '140012' => [9326051, 9824672, 11636983, 9632978, 9584738, 10542126, 9828174, 9300082, 9602467, 10409324, 11635566], // 111 323 161
        '140013' => [4264308, 4492302, 5320975, 4404650, 4382592, 4820355, 4493903, 4252434, 4390699, 4759632, 5320327], // 50 902 177
        '143110' => [3030966, 3193018, 3782019, 3130718, 3115040, 3426191, 3194156, 3022527, 3120802, 3383030, 3781559], // 36 180 026
        '151003' => [34972691, 36842522, 43638687, 36123668, 35942769, 39532971, 36855653, 34875308, 36009250, 39034965, 43633374], // 417 461 858
        '701000' => [37304200, 30812131, 33718220, 25299563, 26912291, 28859143, 26859134, 25400208, 26169215, 28604798, 29067736], // 319 006 639
        '722200' => [1587704, 1504332, 1291354, 1061792, 1131089, 1282569, 1231348, 1279089, 1450061, 1725336, 1753258], // 15 297 932
        '722201' => [335738, 387934, 533614, 436549, 607886, 646234, 619688, 599783, 627749, 770775, 783249], // 6 349 199
        '722300' => [0, 147370, 232740, 216742, 230034, 263553, 252724, 244127, 224058, 218596, 222134], // 2 252 078
        '722400' => [97364, 72506, 70520, 68924, 82467, 93298, 94014, 95628, 120799, 142587, 144895], // 1 083 002
        '722500' => [20830154, 15265312, 16785897, 14088570, 17543068, 19206509, 17450026, 15876789, 15848664, 17978665, 18269630], // 189 143 284
        '722502' => [0, 135089, 213345, 198680, 210864, 241590, 231664, 223783, 205386, 200380, 203622], // 2 064 403
        '723100' => [14737576, 15641299, 18687897, 15437560, 18975551, 21006367, 19496382, 18400305, 19002106, 20982306, 21321882], // 203 689 231
        '723101' => [4751614, 5294969, 6348252, 5177047, 5866244, 6445412, 5911582, 5537710, 5671007, 6778419, 6888120], // 64 670 376
        '723102' => [1863285, 2028234, 2515858, 2185751, 2724612, 2973344, 2827851, 2652341, 2746642, 2982839, 3031113], // 28 531 870
        '723103' => [0, 6140, 9698, 9031, 9585, 10981, 10530, 10172, 9336, 9108, 9256], // 93 837
        '723104' => [91209, 76632, 74942, 59387, 67975, 72952, 65119, 61939, 62224, 68452, 69560], // 770 391
        '723105' => [1582422, 1285633, 1327842, 1047917, 1125597, 1166477, 1064660, 987906, 982918, 1053797, 1070852], // 12 696 021
        '723106' => [302444, 415878, 728754, 787236, 1043007, 1198516, 1130188, 1054220, 1088741, 1173194, 1192180], // 10 114 358
        '723107' => [154160, 243455, 331072, 292324, 309980, 349699, 339970, 331710, 343651, 385827, 392071], // 3 473 919
        '723108' => [50920, 113763, 202146, 173400, 193004, 201201, 188542, 174711, 186808, 203458, 206750], // 1 894 703
        '723109' => [31336, 50548, 65516, 72609, 96672, 106005, 98987, 99711, 111199, 128547, 130628], // 991 758
        '723110' => [15668, 14737, 116014, 153485, 200465, 220206, 203000, 198642, 222579, 252276, 256359], // 1 853 431
        '723111' => [16566471, 17417257, 22279752, 19103056, 22715009, 24366060, 22569521, 21224954, 22094286, 24295224, 24688416], // 237 320 006
        '723112' => [312180, 880345, 852258, 750231, 754545, 841873, 731248, 639017, 622431, 637888, 657970], // 7 679 986
        '723114' => [0, 10611, 37704, 34462, 54345, 62146, 55768, 49314, 49677, 55117, 56009], // 465 153
        '723115' => [689348, 731177, 1123453, 915396, 1038238, 1201576, 1154564, 1093338, 1097303, 1235397, 1255390], // 11 535 180
        '723116' => [459986, 474179, 625319, 565122, 717392, 889564, 949577, 943281, 1053800, 1199386, 1218797], // 9 096 403
        '723117' => [3234469, 2554763, 2525365, 1867082, 1752078, 1812666, 1623435, 1489670, 1482580, 1591677, 1617436], // 21 551 221
        '723118' => [609084, 712402, 994862, 876396, 1087213, 1194431, 1135753, 1064767, 1075027, 4232499, 4300997], // 17 283 431
        '723119' => [503341, 535434, 713427, 616495, 765428, 851383, 781984, 846207, 876891, 965700, 981329], // 8 437 619
        '723120' => [2490212, 1995018, 1939415, 1420120, 1483333, 1522511, 1287308, 1172359, 1148246, 1227517, 1247383], // 16 933 422
        '723121' => [5149273, 2803660, 3304731, 2374381, 2724070, 2796285, 2452857, 2242132, 2261324, 2743625, 2788027], // 31 640 365
        '723122' => [4666952, 3827325, 4089334, 3323086, 3838748, 4189723, 3792066, 3511349, 3619275, 4128054, 4194863], // 43 180 775
        '723123' => [719542, 842641, 1045784, 867354, 961572, 1047760, 970619, 865240, 868667, 976984, 992796], // 10 158 959
        '723124' => [1213354, 1353637, 1765783, 1631375, 1807687, 1928558, 1810960, 1638844, 1687548, 1937381, 1968735], // 18 743 862
        '723125' => [2987311, 2425972, 2178079, 1537843, 1502663, 1529842, 1352252, 1222592, 1220965, 1294689, 1315642], // 18 567 850
        '723127' => [0, 56336, 87817, 125828, 167444, 175771, 177355, 164424, 195261, 227216, 230893], // 1 608 345
        '723128' => [2632552, 2665387, 3133995, 2720778, 3340071, 3639119, 3336526, 3118498, 3211849, 3507077, 3563835], // 34 869 687
        '723129' => [0, 84001, 237394, 530498, 753007, 928062, 932720, 955674, 1079075, 1181802, 1200928], // 7 883 161
        '723130' => [0, 0, 0, 0, 0, 0, 337, 279, 256, 250, 254], // 1 376
        '723131' => [453148, 510616, 625175, 608472, 735265, 822681, 729304, 675477, 695445, 763000, 775349], // 7 393 932
        '723132' => [1627125, 2026001, 2809710, 2333381, 2849533, 3258443, 3007611, 2789799, 2846817, 3060954, 3110493], // 29 719 867
        '723133' => [1830040, 2759401, 3446112, 3144135, 4078496, 4416954, 4298078, 4171170, 4334173, 4666382, 4741902], // 41 886 843
        '723134' => [2881968, 2919814, 3731364, 3116959, 3621876, 4002930, 3725572, 3345114, 3399435, 4080324, 4146360], // 38 971 716
        '723136' => [491263, 878818, 1358122, 1283022, 1608753, 1750582, 1656085, 1593954, 1722263, 1949682, 1981236], // 16 273 780
        '723137' => [472551, 608933, 700314, 595752, 683545, 726304, 664205, 643106, 664784, 730396, 742217], // 7 232 107
        '723138' => [0, 186883, 176547, 252947, 411020, 481940, 473990, 445955, 475262, 531098, 539693], // 3 975 335
        '723900' => [139891, 207055, 221685, 192449, 292934, 323314, 292897, 256464, 241142, 239636, 243514], // 2 650 981
        '723901' => [0, 184213, 290925, 270928, 287542, 329441, 315906, 305159, 280072, 273245, 277667], // 2 815 098
        '723902' => [97924, 112984, 137704, 115596, 115975, 128263, 120044, 113926, 104560, 102011, 103662], // 1 252 649
        '723903' => [201163, 720001, 617536, 420124, 377318, 371983, 319338, 282752, 274166, 293590, 298341], // 4 176 312
        '723904' => [3920981, 6874464, 10064901, 9070998, 11218848, 12237301, 11253717, 10434783, 10738486, 11586465, 11773979], // 109 174 923
        '723905' => [0, 2358, 2793, 5202, 243759, 443050, 529542, 439010, 405736, 396845, 403268], // 2 871 563
        '731200' => [37304203, 39298691, 46547930, 38531915, 38338953, 42168505, 39312698, 37200327, 38409867, 41637291, 46542264], // 445 292 644
        '731203' => [11657564, 12280841, 14546229, 12041223, 11980923, 13177657, 12285218, 11625103, 12003083, 13011655, 14544458], // 139 153 954
        '731206' => [25646640, 27017850, 32001704, 27152957, 26885191, 29474026, 27413586, 25894916, 26700192, 28911898, 32288697], // 309 387 657
        '731207' => [32641178, 34386354, 40729441, 33715423, 33546585, 36897440, 34398609, 32550287, 33608633, 36432634, 40724483], // 389 631 067
        '749001' => [1165756, 1228084, 1454623, 1204122, 1198092, 1317766, 1228522, 1162510, 1200308, 1301166, 1454446], // 13 915 395
        '749002' => [466303, 491234, 581849, 481649, 479237, 527106, 491409, 465004, 480123, 520466, 581778], // 5 566 158
        '749005' => [8160295, 8596589, 10182360, 8428856, 8386646, 9224360, 8599652, 8137572, 8402158, 9108159, 10181121], // 97 407 768
        '749006' => [960233, 1011573, 1198173, 991835, 986869, 1085444, 1011933, 957560, 988694, 1071770, 1198027], // 11 462 111
        '779001' => [2331513, 2456168, 2909246, 2408244, 2396185, 2635531, 2457043, 2325020, 2133881, 2081865, 2115557], // 26 250 253
    ];

    public function run(): void
    {
        if (! Schema::hasColumn('previsions_recettes_mensuelles', self::COLONNE)) {
            throw new RuntimeException(
                'COLONNE ABSENTE : `previsions_recettes_mensuelles.' . self::COLONNE . '` n\'existe pas sur cette base. '
                . 'Lancez `php artisan migrate` (migration 2026_12_04_000001_montant_percu_ac_mensuelle) avant ce seed.'
            );
        }

        $exercice = Exercice::where('annee', self::ANNEE)->first();
        if (! $exercice) {
            throw new RuntimeException('Aucun exercice ' . self::ANNEE . ' sur cette base : le scan de l\'Agent '
                . 'Comptable n\'a où être porté.');
        }

        $lignes = DB::table('lignes_previsions_recettes as lp')
            ->join('previsions_recettes as p', 'p.id', '=', 'lp.prevision_recette_id')
            ->where('p.exercice_id', $exercice->id)
            ->where('lp.actif', true)
            ->whereNull('lp.deleted_at')
            ->selectRaw('lp.id, lp.code_nomenclature, lp.libelle_nomenclature')
            ->get()->groupBy('code_nomenclature');

        $absents  = array_values(array_diff(array_keys(self::PERCU_AC), $lignes->keys()->all()));
        $ambigus  = $lignes->filter(fn($g) => $g->count() > 1)->keys()->all();
        if ($absents || $ambigus) {
            throw new RuntimeException('EXÉCUTION REFUSÉE — ' . count($absents) . ' code(s) du scan sans ligne '
                . 'active de prévision pour ' . self::ANNEE . ' [' . implode(', ', $absents) . '] et '
                . count($ambigus) . ' code(s) à ligne multiple [' . implode(', ', $ambigus) . ']. '
                . 'La passe refuse d\'écrire une fraction du document.');
        }

        $ecrites = $conformes = $protegees = $sansCellule = $sommeProtegee = $nulles = 0;
        $detailsProtegees = [];

        foreach (self::PERCU_AC as $code => $valeurs) {
            $ligneId = $lignes[$code]->first()->id;

            foreach (self::MOIS as $i => $mois) {
                $attendu = (float) $valeurs[$i];

                //  Une part nulle de la clé de répartition n'est pas une perception de 0 F : c'est
                //  l'absence de perception portée par l'allocation. La cellule reste NULL.
                if ($attendu === 0.0) {
                    $nulles++;

                    continue;
                }

                $cellule = DB::table('previsions_recettes_mensuelles')
                    ->where('ligne_prevision_recette_id', $ligneId)
                    ->where('mois', $mois)
                    ->whereNull('deleted_at')
                    ->selectRaw('id, CAST(' . self::COLONNE . ' AS FLOAT) deja')
                    ->first();

                if (! $cellule) {
                    $sansCellule++;
                    $this->say('  SANS CELLULE  ' . $code . ' mois ' . $mois . ' — la ligne n\'a pas de '
                        . 'fractionnement mensuel pour ' . self::ANNEE . ' : régénérer les 12 mois, puis relancer.');

                    continue;
                }

                if ($cellule->deja !== null && round((float) $cellule->deja, 2) == $attendu) {
                    $conformes++;

                    continue;
                }

                if ($cellule->deja !== null) {
                    $protegees++;
                    $sommeProtegee += $attendu;
                    $detailsProtegees[] = $code . ' mois ' . $mois . ' : '
                        . number_format((float) $cellule->deja, 0, ',', ' ') . ' F en base, le scan dit '
                        . number_format($attendu, 0, ',', ' ') . ' F';

                    continue;
                }

                DB::table('previsions_recettes_mensuelles')
                    ->where('id', $cellule->id)
                    ->update([self::COLONNE => $attendu, 'updated_at' => now()->toDateTimeString()]);
                $ecrites++;
            }
        }

        $total = array_sum(array_map(fn($v) => array_sum($v), self::PERCU_AC));

        $this->say('── Recettes perçues par l\'Agent Comptable ' . self::ANNEE . ' ──');
        $this->say('  document : 11 mois · ' . count(self::PERCU_AC) . ' imputations · '
            . number_format($total, 0, ',', ' ') . ' F');
        $this->say('  cellules écrites      : ' . $ecrites);
        $this->say('  déjà conformes         : ' . $conformes);
        $this->say('  parts nulles           : ' . $nulles . ' — la clé donne 0 F, rien n\'est porté');
        $this->say('  déjà saisies AUTREMENT : ' . $protegees . ' — laissés intacts, le scan n\'écrase pas une saisie');
        $this->say('  sans cellule mensuelle : ' . $sansCellule);

        foreach ($detailsProtegees as $d) $this->say('    PROTÉGÉ  ' . $d);

        $portes = DB::table('previsions_recettes_mensuelles as m')
            ->join('lignes_previsions_recettes as lp', 'lp.id', '=', 'm.ligne_prevision_recette_id')
            ->join('previsions_recettes as p', 'p.id', '=', 'lp.prevision_recette_id')
            ->where('p.exercice_id', $exercice->id)->whereNull('m.deleted_at')
            ->whereNotNull('m.' . self::COLONNE)
            ->selectRaw('SUM(CAST(m.' . self::COLONNE . ' AS FLOAT)) s, COUNT(*) n')->first();

        $this->say('  en base après la passe : ' . number_format((float) $portes->s, 0, ',', ' ')
            . ' F sur ' . $portes->n . ' cellules · document moins les protégées : '
            . number_format($total - $sommeProtegee, 0, ',', ' ')
            . ' F sur ' . (count(self::PERCU_AC) * count(self::MOIS) - $protegees - $sansCellule - $nulles) . ' cellules');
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

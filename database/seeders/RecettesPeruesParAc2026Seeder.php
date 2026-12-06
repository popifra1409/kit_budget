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
 * La clé de répartition, telle qu'il l'a dictée le 04/12 et corrigée le 06/12 :
 *   1. LES LIGNES DE RECETTES PROPRES, À L'EXCLUSION DE TOUTES LES AUTRES. Le document est la caisse :
 *      il ne porte aucune subvention. Une imputation est servie si et seulement si sa nomenclature
 *      rattache son groupe au groupe de recettes « propres » de la structure. Sur les 80 lignes actives
 *      de la prévision 2026, 50 sont propres et 30 sont des subventions : seules 49 lignes sont servies,
 *      la 50ᵉ (`112000`) n'ayant aucun encaissement 2026, donc un poids nul tous les mois.
 *   1 bis. LA MÊME ENVELOPPE, MOINS DE LIGNES. Le total ne bouge pas : 3 810 079 197 F, réparti sur les
 *      seules lignes propres, chacune retombant à l'unité près sur son montant du scan.
 *   2. POIDS CUMULÉ JANVIER→m, ASSIETTE TOUS TIERS. Le mois `m` du scan est éclaté à la part de chaque
 *      ligne propre dans le encaissé cumulé de janvier à `m`, tous tiers confondus. Le mensuel sec était
 *      inutilisable : la caisse principale n'a qu'UNE ligne enregistrée en novembre (307 500 F), ce qui
 *      y aurait jeté les 393 810 233 F du mois entiers sur « 723112 Produits de Chirurgie Cardiaque ».
 *   3. FRANC ENTIER, SOLDE À LA PLUS GROSSE PART (#71). Chaque mois retombe à l'unité près sur son
 *      montant du scan — vérifié les onze mois, écart 0.
 *   4. DÉCEMBRE N'EST PAS SAISI. Le document s'arrête au 30 novembre : la cellule de décembre reste
 *      NULL, ce qui n'est pas un 0.
 *   5. UNE PART NULLE N'EST PAS UNE SAISIE. 15 des 539 cases (49 imputations × 11 mois) valent 0 F —
 *      une imputation propre encore sans historique ce mois-là. Elles ne sont pas écrites : la cellule
 *      reste NULL comme décembre. Le registre porte donc 524 cellules. Chacune de ces 15 cases portait
 *      déjà 0 F dans la clé du 04/12, donc rien n'y avait jamais été écrit ; la passe rend malgré tout
 *      à NULL toute valeur que la clé ne donnerait plus, si la clé tourne.
 *
 * Conséquence à connaître : les miettes. `723130 Produits de Radiothérapie` reçoit 770 F en juillet,
 * 3 162 F sur l'année, parce que son historique résiduel pèse ce qu'il pèse. C'est la règle appliquée
 * au pied de la lettre, pas une perception réelle.
 *
 * Le 06/12, la première version avait éclaté le même document sur TOUTES les lignes de recettes :
 * 15 imputations de subvention portaient 2 180 750 858 F. La table `DEJA_REPARTI` conserve cette
 * répartition, non pour la réécrire, mais pour la RECONNAÎTRE : une case qui porte exactement l'un
 * de ces montants est une écriture du seeder, donc une correction lui est rendue (effacement hors du
 * périmètre, remplacement à l'intérieur). Toute autre valeur est une saisie de l'agent comptable :
 * elle n'est jamais touchée, elle est nommée ligne par ligne dans le bilan.
 *
 * Quatre garde-fous avant la première écriture : la colonne doit exister (`migrate`), la structure doit
 * porter un groupe de recettes dont le libellé dit « propres », chaque code doit désigner exactement UNE
 * ligne active de la prévision de l'année ET cette ligne doit être de ce groupe, et une cellule saisie
 * à la main n'est jamais écrasée. Le seeder est donc idempotent : la seconde passe écrit 0 cellule,
 * efface 0 cellule et répète le même bilan.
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
     * Total 3 810 079 197 F, 49 imputations — toutes du groupe « recettes propres ».
     */
    private const PERCU_AC = [
        '701000' => [86270285, 75772508, 83118390, 62599158, 61150756, 65819971, 61412452, 58371103, 60196444, 64199177, 68780423], // 747690667
        '722200' => [3671750, 3699420, 3183302, 2627210, 2570087, 2925196, 2815434, 2939419, 3335541, 3872257, 4148580], // 35788196
        '722201' => [776433, 953999, 1315405, 1080160, 1381253, 1473888, 1416895, 1378334, 1443997, 1729888, 1853332], // 14803584
        '722300' => [0, 362409, 573724, 536289, 522688, 601094, 577846, 561018, 515394, 490605, 525615], // 5266682
        '722400' => [225165, 178305, 173838, 170540, 187384, 212787, 214959, 219759, 277871, 320015, 342851], // 2523474
        '722500' => [48172142, 37540116, 41378720, 34859600, 39861782, 43804902, 39898864, 36485753, 36456314, 40350414, 43229815], // 442038422
        '722502' => [0, 332209, 525914, 491598, 479131, 551003, 529692, 514267, 472445, 449722, 481814], // 4827795
        '723100' => [34082350, 38464733, 46067317, 38197429, 43116705, 47909895, 44577786, 42284933, 43710105, 47091636, 50452089], // 475954978
        '723101' => [10988656, 13021270, 15649002, 12809660, 13329421, 14700259, 13516622, 12725969, 13044887, 15213143, 16298751], // 151297640
        '723102' => [4309061, 4987789, 6201811, 5408243, 6190929, 6781402, 6465780, 6095227, 6318038, 6694534, 7172256], // 66625070
        '723103' => [0, 15101, 23905, 22346, 21779, 25046, 24077, 23376, 21475, 20442, 21901], // 219448
        '723104' => [210931, 188453, 184739, 146943, 154454, 166383, 148892, 142338, 143132, 153630, 164593], // 1804488
        '723105' => [3659533, 3161600, 3273248, 2592880, 2557610, 2660420, 2434308, 2270264, 2260984, 2365089, 2533862], // 29769798
        '723106' => [699436, 1022719, 1796444, 1947872, 2369946, 2733493, 2584136, 2422658, 2504406, 2633057, 2820951], // 23535118
        '723107' => [356512, 598700, 816122, 723303, 704343, 797570, 777329, 762289, 790491, 865931, 927723], // 8120313
        '723108' => [117759, 279764, 498307, 429048, 438548, 458887, 431094, 401495, 429709, 456630, 489215], // 4430456
        '723109' => [72467, 124306, 161503, 179657, 219660, 241770, 226331, 229142, 255789, 288505, 309092], // 2308222
        '723110' => [36234, 36241, 285984, 379771, 455502, 502231, 464152, 456490, 511993, 566197, 606600], // 4301395
        '723111' => [38311881, 42832130, 54921557, 47267032, 51613591, 55572454, 51604408, 48776136, 50822976, 54526984, 58418023], // 554667172
        '723112' => [721953, 2164924, 2100891, 1856309, 1714496, 1920087, 1671973, 1468496, 1431764, 1431644, 1556896], // 18039433
        '723114' => [0, 26093, 92943, 85270, 123485, 141738, 127511, 113326, 114270, 123703, 132530], // 1080869
        '723115' => [1594197, 1798094, 2769411, 2264981, 2359110, 2740474, 2639869, 2512552, 2524101, 2772663, 2970519], // 26945971
        '723116' => [1063770, 1166090, 1541465, 1398291, 1630074, 2028857, 2171175, 2167713, 2424032, 2691842, 2883932], // 21167241
        '723117' => [7480084, 6282616, 6225247, 4619755, 3981113, 4134206, 3711927, 3423344, 3410344, 3572280, 3827197], // 50668113
        '723118' => [1408578, 1751923, 2452423, 2168483, 2470392, 2724176, 2596860, 2446894, 2472859, 9499208, 10177071], // 40168867
        '723119' => [1164034, 1316727, 1758660, 1525405, 1739224, 1941777, 1787978, 1944632, 2017093, 2167368, 2322031], // 19684929
        '723120' => [5758903, 4906103, 4780830, 3513828, 3370466, 3472439, 2943384, 2694147, 2641285, 2754977, 2951571], // 39787933
        '723121' => [11908289, 6894698, 8146454, 5874974, 6189697, 6377576, 5608372, 5152545, 5201672, 6157654, 6597064], // 74108995
        '723122' => [10792866, 9412073, 10080569, 8222370, 8722495, 9555636, 8670424, 8069277, 8325334, 9264799, 9925933], // 101041776
        '723123' => [1664024, 2072205, 2577951, 2146111, 2184908, 2389659, 2219286, 1988371, 1998174, 2192694, 2349165], // 23782548
        '723124' => [2806021, 3328834, 4352811, 4036540, 4107469, 4398524, 4140696, 3766155, 3881828, 4348160, 4658445], // 43825483
        '723125' => [6908503, 5965897, 5369157, 3805112, 3414387, 3489161, 3091877, 2809584, 2808558, 2905734, 3113087], // 43681057
        '723127' => [0, 138540, 216476, 311340, 380469, 400886, 405516, 377856, 449154, 509952, 546342], // 3736531
        '723128' => [6088081, 6554661, 7725574, 6732070, 7589391, 8299856, 7628849, 7166484, 7388141, 7871108, 8432790], // 81477005
        '723129' => [0, 206573, 585198, 1312620, 1711001, 2116660, 2132631, 2196193, 2482172, 2652377, 2841650], // 18237075
        '723130' => [0, 0, 0, 0, 0, 0, 770, 641, 589, 561, 601], // 3162
        '723131' => [1047958, 1255695, 1541112, 1505553, 1670688, 1876316, 1667528, 1552283, 1599717, 1712440, 1834639], // 17263929
        '723132' => [3762916, 4982296, 6926182, 5773525, 6474777, 7431636, 6876795, 6411114, 6548466, 6869853, 7360084], // 69417644
        '723133' => [4232179, 6785858, 8494971, 7779590, 9267257, 10073889, 9827404, 9585583, 9969797, 10472994, 11220345], // 97709867
        '723134' => [6664884, 7180341, 9198141, 7712348, 8229714, 9129611, 8518388, 7687260, 7819641, 9157676, 9811166], // 91109170
        '723136' => [1136102, 2161170, 3347891, 3174603, 3655447, 3992609, 3786580, 3662996, 3961682, 4375769, 4688024], // 37942873
        '723137' => [1092829, 1497475, 1726335, 1474079, 1553168, 1656505, 1518682, 1477894, 1529187, 1639264, 1756242], // 16921660
        '723138' => [0, 459578, 435204, 625870, 933929, 1099175, 1083761, 1024829, 1093234, 1191969, 1277028], // 9224577
        '723900' => [323514, 509185, 546472, 476180, 665611, 737392, 669699, 589369, 554693, 537826, 576205], // 6186146
        '723901' => [0, 453012, 717155, 670361, 653360, 751368, 722307, 701272, 644243, 613257, 657019], // 6583354
        '723902' => [226460, 277847, 339453, 286021, 263522, 292533, 274477, 261809, 240518, 228949, 245287], // 2936876
        '723903' => [465213, 1770611, 1522281, 1039521, 857350, 848394, 730156, 649779, 630659, 658918, 705938], // 9878820
        '723904' => [9067722, 16905528, 24810869, 22444531, 25491737, 27910005, 25731224, 23979718, 24701490, 26004081, 27859729], // 254906634
        '723905' => [0, 5799, 6885, 12871, 553875, 1010479, 1210779, 1008871, 933306, 890659, 954217], // 6587741
    ];

    /**
     * La répartition du 04/12, éclatée sur TOUTES les lignes de recettes (64 imputations, dont 15 de
     * subvention pour 2 180 750 858 F). Aucune ligne ne la relit : elle sert uniquement à reconnaître
     * une écriture du seeder d'une saisie de l'agent comptable, pour que la correction remake les
     * cases qu'elle a posées elle-même et ne touche jamais les autres.
     */
    private const DEJA_REPARTI = [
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

        //  La ligne porte son groupe de nomenclature : c'est lui qui dit si la recette est « propre ».
        //  Le libellé est celui paramétré par la structure (« RECETTES PROPRES » comme « Recettes
        //  propres de la caisse ») — aucun identifiant n'est codé en dur.
        $lignes = DB::table('lignes_previsions_recettes as lp')
            ->join('previsions_recettes as p', 'p.id', '=', 'lp.prevision_recette_id')
            ->leftJoin('nomenclature_budgetaire as nb', function ($q) {
                $q->on('nb.id', '=', 'lp.nomenclature_id')->whereNull('nb.deleted_at');
            })
            ->leftJoin('groupes_nomenclature as g', 'g.id', '=', 'nb.groupe_id')
            ->where('p.exercice_id', $exercice->id)
            ->where('lp.actif', true)
            ->whereNull('lp.deleted_at')
            ->whereNull('p.deleted_at')
            ->selectRaw('lp.id, TRIM(lp.code_nomenclature) code_nomenclature, lp.libelle_nomenclature,
                         g.id groupe_id, TRIM(g.libelle) groupe')
            ->get()->groupBy('code_nomenclature');

        $groupes = $lignes->flatten()->unique('groupe_id')->pluck('groupe')->filter()->values()->all();
        $propres = $lignes->flatten()
            ->filter(fn($l) => $this->estPropre($l->groupe))
            ->pluck('groupe_id')->filter()->unique()->values()->all();

        if (! $propres) {
            throw new RuntimeException('EXÉCUTION REFUSÉE — aucun groupe de recettes de cette structure ne '
                . 'porte le mot « propres » dans son libellé. Groupes de la prévision ' . self::ANNEE . ' : ['
                . ($groupes ? implode(', ', $groupes) : 'aucun groupe rattaché') . ']. '
                . 'Rattacher les nomenclatures de caisse à un groupe « recettes propres », puis relancer : '
                . 'sans périmètre, la répartition n\'a plus de lignes où se poser.');
        }

        $absents  = array_values(array_diff(array_keys(self::PERCU_AC), $lignes->keys()->all()));
        $ambigus  = $lignes->filter(fn($g) => $g->count() > 1)->keys()->all();
        $mauvais  = [];
        foreach (self::PERCU_AC as $code => $v) {
            //  `has()` d'abord : un code absent de la prévision ne doit pas faire mourir la passe avant
            //  le refus qui est écrit pour le nommer (`$lignes[$code]` vaut alors null).
            $l = $lignes->has($code) ? $lignes[$code]->first() : null;
            if ($l && ! $this->estPropre($l->groupe)) $mauvais[] = $code . ' (' . ($l->groupe ?: 'sans groupe') . ')';
        }
        if ($absents || $ambigus || $mauvais) {
            throw new RuntimeException('EXÉCUTION REFUSÉE — ' . count($absents) . ' code(s) du scan sans ligne '
                . 'active de prévision pour ' . self::ANNEE . ' [' . implode(', ', $absents) . '], '
                . count($ambigus) . ' code(s) à ligne multiple [' . implode(', ', $ambigus) . '] et '
                . count($mauvais) . ' code(s) hors du groupe « propres » [' . implode(', ', $mauvais) . ']. '
                . 'La passe refuse d\'écrire une fraction du document.');
        }

        //  ── Passe 1 : les cases posées HORS du périmètre par la répartition du 04/12 ──────────
        //  Une case qui porte exactement l'un des montants de `DEJA_REPARTI` est une écriture du
        //  seeder : elle est rendue à NULL. Toute autre valeur est une saisie de l'agent comptable,
        //  elle reste et est nommée.
        $effacees = $horsAProteger = $sommeEffacee = 0;
        $detailsHors = [];

        $dejaPosees = DB::table('previsions_recettes_mensuelles as m')
            ->join('lignes_previsions_recettes as lp', 'lp.id', '=', 'm.ligne_prevision_recette_id')
            ->join('previsions_recettes as p', 'p.id', '=', 'lp.prevision_recette_id')
            ->leftJoin('nomenclature_budgetaire as nb', function ($q) {
                $q->on('nb.id', '=', 'lp.nomenclature_id')->whereNull('nb.deleted_at');
            })
            ->leftJoin('groupes_nomenclature as g', 'g.id', '=', 'nb.groupe_id')
            ->where('p.exercice_id', $exercice->id)->whereNull('m.deleted_at')
            ->whereNull('lp.deleted_at')
            ->whereNotNull('m.' . self::COLONNE)
            ->where(function ($q) use ($propres) {
                $q->whereNull('g.id')->orWhereNotIn('g.id', $propres);
            })
            ->selectRaw('m.id, TRIM(lp.code_nomenclature) code, m.mois, '
                . 'COALESCE(TRIM(g.libelle), \'sans groupe\') groupe, CAST(m.' . self::COLONNE . ' AS FLOAT) deja')
            ->orderBy('code')->orderBy('m.mois')->get();

        foreach ($dejaPosees as $c) {
            $ancienne = self::DEJA_REPARTI[$c->code][$c->mois - 1] ?? null;

            if ($ancienne === null || round((float) $c->deja, 2) !== round((float) $ancienne, 2)) {
                $horsAProteger++;
                $detailsHors[] = 'hors périmètre ' . $c->code . ' [' . $c->groupe . '] mois ' . $c->mois
                    . ' : ' . number_format((float) $c->deja, 0, ',', ' ')
                    . ' F saisi à la main — le seeder ne l\'efface pas';

                continue;
            }

            DB::table('previsions_recettes_mensuelles')->where('id', $c->id)
                ->update([self::COLONNE => null, 'updated_at' => now()->toDateTimeString()]);
            $effacees++;
            $sommeEffacee += (float) $c->deja;
        }

        //  ── Passe 2 : le document sur les seules lignes propres ────────────────────────────────
        $ecrites = $conformes = $remplacees = $protegees = $sansCellule = $sommeProtegee = $nulles = 0;
        $rendues = $sommeRendue = 0;
        $detailsProtegees = [];

        foreach (self::PERCU_AC as $code => $valeurs) {
            $ligneId = $lignes[$code]->first()->id;

            foreach (self::MOIS as $i => $mois) {
                $attendu = (float) $valeurs[$i];
                $ancienne = self::DEJA_REPARTI[$code][$i] ?? null;

                $cellule = DB::table('previsions_recettes_mensuelles')
                    ->where('ligne_prevision_recette_id', $ligneId)
                    ->where('mois', $mois)
                    ->whereNull('deleted_at')
                    ->selectRaw('id, CAST(' . self::COLONNE . ' AS FLOAT) deja')
                    ->first();

                if (! $cellule) {
                    //  Rien à porter ni à effacer : la case absente ne manque à personne.
                    if ($attendu === 0.0) {
                        $nulles++;

                        continue;
                    }

                    $sansCellule++;
                    $this->say('  SANS CELLULE  ' . $code . ' mois ' . $mois . ' — la ligne n\'a pas de '
                        . 'fractionnement mensuel pour ' . self::ANNEE . ' : régénérer les 12 mois, puis relancer.');

                    continue;
                }

                //  Une part nulle de la clé de répartition n'est pas une perception de 0 F : c'est
                //  l'absence de perception portée par l'allocation. La cellule reste NULL — et une
                //  case que la répartition du 04/12 avait remplie y retourne.
                if ($attendu === 0.0) {
                    $nulles++;

                    if ($cellule->deja === null) {
                        continue;
                    }

                    if ($ancienne === null || round((float) $cellule->deja, 2) !== round((float) $ancienne, 2)) {
                        $protegees++;
                        $detailsProtegees[] = $code . ' mois ' . $mois . ' : '
                            . number_format((float) $cellule->deja, 0, ',', ' ') . ' F en base, la clé '
                            . self::ANNEE . ' donne 0 F — saisie laissée';

                        continue;
                    }

                    DB::table('previsions_recettes_mensuelles')->where('id', $cellule->id)
                        ->update([self::COLONNE => null, 'updated_at' => now()->toDateTimeString()]);
                    $rendues++;
                    $sommeRendue += (float) $cellule->deja;

                    continue;
                }

                if ($cellule->deja !== null && round((float) $cellule->deja, 2) == $attendu) {
                    $conformes++;

                    continue;
                }

                if ($cellule->deja !== null) {
                    //  Une case qui porte la répartition du 04/12 est la nôtre : la correction la
                    //  remplace. Le reste est une saisie, elle est laissée et nommée.
                    if ($ancienne === null || round((float) $cellule->deja, 2) !== round((float) $ancienne, 2)) {
                        $protegees++;
                        $sommeProtegee += $attendu;
                        $detailsProtegees[] = $code . ' mois ' . $mois . ' : '
                            . number_format((float) $cellule->deja, 0, ',', ' ') . ' F en base, le scan dit '
                            . number_format($attendu, 0, ',', ' ') . ' F';

                        continue;
                    }

                    $remplacees++;
                }

                DB::table('previsions_recettes_mensuelles')
                    ->where('id', $cellule->id)
                    ->update([self::COLONNE => $attendu, 'updated_at' => now()->toDateTimeString()]);
                $ecrites++;
            }
        }

        $total = array_sum(array_map(fn($v) => array_sum($v), self::PERCU_AC));

        $this->say('── Recettes perçues par l\'Agent Comptable ' . self::ANNEE . ' ──');
        $this->say('  périmètre : ' . count($propres) . ' groupe(s) « propres » · '
            . $lignes->flatten()->filter(fn($l) => $this->estPropre($l->groupe))->count() . ' lignes de la prévision');
        $this->say('  document : 11 mois · ' . count(self::PERCU_AC) . ' imputations · '
            . number_format($total, 0, ',', ' ') . ' F');
        $this->say('  cellules écrites      : ' . $ecrites . ' (dont ' . $remplacees
            . ' remplacement(s) de la répartition du 04/12)');
        $this->say('  effacées hors périmètre : ' . $effacees . ' — '
            . number_format($sommeEffacee, 0, ',', ' ') . ' F rendus à NULL (subventions, groupes étrangers)');
        $this->say('  remises à NULL dans le périmètre : ' . $rendues . ' — '
            . number_format($sommeRendue, 0, ',', ' ') . ' F que la clé de ' . self::ANNEE . ' ne donne plus');
        $this->say('  déjà conformes         : ' . $conformes);
        $this->say('  parts nulles           : ' . $nulles . ' — la clé donne 0 F, rien n\'est porté');
        $this->say('  saisies protégées      : ' . ($protegees + $horsAProteger)
            . ' — le scan n\'écrase ni n\'efface une valeur qui n\'est pas la sienne');
        $this->say('  sans cellule mensuelle : ' . $sansCellule);

        foreach ($detailsProtegees as $d) $this->say('    PROTÉGÉ  ' . $d);
        foreach ($detailsHors as $d) $this->say('    PROTÉGÉ  ' . $d);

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

    /**
     * Le groupe porte-t-il les recettes de la caisse ? La maison écrit « RECETTES PROPRES », une autre
     * structure écrira « recettes propres de la caisse » ; aucune n'a le même identifiant.
     */
    private function estPropre(?string $groupe): bool
    {
        return $groupe !== null && preg_match('/propre/i', $groupe) === 1;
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

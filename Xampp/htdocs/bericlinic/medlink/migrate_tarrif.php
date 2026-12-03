<?php
// Tariff sync from the old MED LABS dump (medecine table: lab tests, medication, consumables, nursing/other acts).
// For each old row: if BERI CLINIC already has it (by OLD code, by the dump name, or by the matched BERI CLINIC name listed below)
//   -> rename it to the dump name and set the dump prices; otherwise -> create it.
// Lab / acts go to service_catalog (+ insurance_procedure_prices); medication / consumables go to items (+ item_insurance_prices).
// Prices: service price_non_insured = old "price"; item unit_price = old "price", selling_price = old "private_price".
// Insurer prices (MMI, URWEGO, RWANDABAR, SANLAM, PRIME, RSSB->all public insurers) are written only when the old value is > 0;
// brand-new services also get the standard price for every other insurer.
// Idempotent. Backups (*_bak_tarrif) are created once, never overwritten. Add ?dry=1 (or `php migrate_tarrif.php dry`) to preview: everything is rolled back.
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/includes/database.php';
$dry = isset($_GET['dry']) || (PHP_SAPI === 'cli' && in_array('dry', $argv ?? [], true));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$norm = fn($s) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$s)));

// [old id, old name, price, private_price, [rssb, mmi, urwego, rw_bar, sanlam, prime], target, matched BERI CLINIC name or null]
// target: S:<speciality> = service_catalog | I:<category_id>:<is_medication> = items
$rows = [
    [1,"NFS",6278.0,6000.0,[6278.0,6278.0,6000.0,6278.0,6278.0,6278.0],"S:Laboratory",null],
    [2,"GR",1166.0,1166.0,[1166.0,1166.0,1166.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [3,"HB",1166.0,1166.0,[1166.0,1166.0,1166.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [4,"HEMATOCRITE",1166.0,1166.0,[1166.0,1166.0,1166.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [5,"PLAQUETTES",1166.0,1166.0,[1166.0,1166.0,1166.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [6,"T.S.",897.0,1000.0,[897.0,897.0,1000.0,1000.0,897.0,897.0],"S:Laboratory",null],
    [7,"T.C.",897.0,1000.0,[897.0,897.0,1000.0,1000.0,897.0,897.0],"S:Laboratory",null],
    [8,"BLOOD GROUP",4484.0,4000.0,[4484.0,4484.0,4000.0,4484.0,4484.0,4484.0],"S:Laboratory","BLOOD GROUP"],
    [9,"VITESSE DE SÉDIMENTATION",1166.0,1500.0,[1166.0,1166.0,1500.0,1500.0,1166.0,1166.0],"S:Laboratory",null],
    [10,"GB",1166.0,1166.0,[1166.0,1166.0,1166.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [11,"FORMULE LEUCOCYTAIRE",1346.0,1346.0,[1346.0,1346.0,1346.0,1346.0,1346.0,1346.0],"S:Laboratory",null],
    [12,"TEST D'EMMEL",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory","SICKLE CELL TEST (EMMEL'S TEST)"],
    [13,"RÉTICU LOCYTES",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [14,"T.P.",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [15,"T.H.",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [16,"T.C.K.",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [17,"FIBRINOGÈNE",8071.0,8071.0,[8071.0,8071.0,8071.0,8071.0,8071.0,8071.0],"S:Laboratory",null],
    [18,"ELECTROPHORÈSE DE L'HB",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [19,"MYELOGRAMME",23914.0,23914.0,[23914.0,23914.0,23914.0,23914.0,23914.0,23914.0],"S:Laboratory",null],
    [20,"FERRITINE",10870.0,10870.0,[10870.0,10870.0,10870.0,10870.0,10870.0,10870.0],"S:Laboratory",null],
    [21,"GLYCÉMIE/BLOOD SUGAR",2332.0,3000.0,[2332.0,2332.0,3000.0,3000.0,2332.0,2332.0],"S:Laboratory",null],
    [22,"URÉE/ UREA",2332.0,3000.0,[2332.0,2332.0,3000.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [23,"CRÉATININE",2332.0,3000.0,[2332.0,2332.0,3000.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [24,"ACIDE URIQUE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory","URIC ACID/ACIDE URIQUE"],
    [25,"CHOLESTÉROL",2332.0,2500.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [26,"BILIRUBINE TOTALE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [27,"BILIRUBINE DIRECTE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [28,"SGOT-ASAT",2332.0,3000.0,[2332.0,2332.0,3000.0,2332.0,2332.0,2332.0],"S:Laboratory","SGOT ASAT"],
    [29,"SGPT -ALAT",2332.0,3000.0,[2332.0,2332.0,3000.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [30,"GAMMA GT/ YGT",2332.0,3000.0,[2332.0,2332.0,3000.0,2332.0,2332.0,2332.0],"S:Laboratory","GAMMA GT"],
    [31,"FER SÉRIQUE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [32,"PHOSPHORE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [33,"TIBC",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [34,"CALCIUM TOTAL",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory","CALCIUM TOTAL"],
    [35,"MAGNÉSIUM",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [36,"ALBUMINE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [37,"CI-",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [38,"PROTIDES",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [39,"SIDÉROPHILLINE",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [40,"LOH",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [41,"C.P.K",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [42,"AMYLASE",6995.0,6000.0,[6995.0,6995.0,6000.0,6000.0,6995.0,6995.0],"S:Laboratory","A-AMYLASE"],
    [43,"PAL",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [44,"NA + (SODIUM)",6995.0,6000.0,[6995.0,6995.0,6000.0,6995.0,6995.0,6995.0],"S:Laboratory","NA + (SODIUM)"],
    [45,"K+ (POTASSIUM)",6995.0,6000.0,[6995.0,6995.0,6000.0,6995.0,6995.0,6995.0],"S:Laboratory","K + (POTASSIUM)"],
    [46,"CA + (CALICIUM)",6995.0,6000.0,[6995.0,6995.0,6000.0,6995.0,6995.0,6995.0],"S:Laboratory","CA+"],
    [47,"ELECTROPHORÈSE DES PROTÉINES",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [48,"GAZ DU SANG",13990.0,13990.0,[13990.0,13990.0,13990.0,13990.0,13990.0,13990.0],"S:Laboratory",null],
    [49,"HYPERGLYCEMIE PROVOQUEE",14349.0,14349.0,[14349.0,14349.0,14349.0,14349.0,14349.0,14349.0],"S:Laboratory",null],
    [50,"TRIGLYCERIDES",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory","TRIGLYCERIDES"],
    [51,"CHOLESTÉROL HDL",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory",null],
    [52,"CHOLESTEROL LDL",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory","LDL-CHOLESTEROL"],
    [53,"LIPASES",8968.0,8000.0,[8968.0,8968.0,8000.0,8000.0,8968.0,8968.0],"S:Laboratory",null],
    [54,"GLYCATED HEMOGLOBIN",13452.0,14000.0,[13452.0,13452.0,14000.0,13452.0,13452.0,13452.0],"S:Laboratory",null],
    [55,"CK-MB",7473.0,7473.0,[7473.0,7473.0,7473.0,7473.0,7473.0,7473.0],"S:Laboratory",null],
    [56,"CA15-3",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [57,"LCR: COL. SPÉCIALES",897.0,897.0,[897.0,897.0,897.0,897.0,897.0,897.0],"S:Laboratory",null],
    [58,"CRACHATS: COLORATION I.F",1076.0,1076.0,[1076.0,1076.0,1076.0,1076.0,1076.0,1076.0],"S:Laboratory",null],
    [59,"EXAMENS DES URINES DIRECT",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [60,"CHIMIE",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [61,"ECBU (URINE SEDIMENT)",2332.0,2500.0,[2332.0,2332.0,2500.0,2332.0,2332.0,2332.0],"S:Laboratory","URINALYSIS (URINE SEDIMENT)"],
    [62,"COLORATION DE GRAM SUR SÉDIMENT",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [63,"URINOCULTURE",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [64,"ALBIMINURIE",1346.0,2000.0,[1346.0,1346.0,2000.0,2000.0,1346.0,1346.0],"S:Laboratory",null],
    [65,"GLUCOSURIE",1346.0,2000.0,[1346.0,1346.0,2000.0,2000.0,1346.0,1346.0],"S:Laboratory",null],
    [66,"LCR: EX. DIRECT",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [67,"LIQUIDE PONET.: EX. DIR.",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [68,"CRACHATS: CULTURE BK",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [69,"COPROCU ITURE",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [70,"HÉMOCULTURES",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [71,"LCR: CULTURE",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [72,"LIQUIDE PONET.: CULTURE",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [73,"CULT. MIL. SPÉCIAUX",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [74,"CULTURES DIVERSES",6995.0,6995.0,[6995.0,6995.0,6995.0,6995.0,6995.0,6995.0],"S:Laboratory",null],
    [75,"ECBU (URINE GRAM STAINING)",2332.0,2500.0,[2332.0,2332.0,2500.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [76,"FROTTIS VAGINAL/ VAGINAL SWAB",2243.0,2500.0,[2243.0,2243.0,2500.0,2243.0,2243.0,2243.0],"S:Laboratory","VAGINAL SWAB"],
    [78,"FROTTIS CERVICO-VAGINAL",2243.0,2500.0,[2243.0,2243.0,2500.0,2500.0,2243.0,2243.0],"S:Laboratory",null],
    [79,"FROTTIS URÉTRAL/ URETHRAL SWAB (GRAM STAINING)",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [80,"FROTTIS URÉTRAL/ URETHRAL SWAB (SEDIMENT)",2332.0,2500.0,[2332.0,2332.0,2500.0,2500.0,2332.0,2332.0],"S:Laboratory",null],
    [81,"EXAMENS DES SELLES (STOOL)",1166.0,2500.0,[1166.0,1166.0,2500.0,1166.0,1166.0,1166.0],"S:Laboratory",null],
    [82,"GE (BLOOD SMEAR)",1346.0,2500.0,[1346.0,1346.0,2500.0,1346.0,1346.0,1346.0],"S:Laboratory","BLOOD THIN SMEAR"],
    [83,"EXAMENS DES SELLES ENRICHIS",3407.0,3407.0,[3407.0,3407.0,3407.0,3407.0,3407.0,3407.0],"S:Laboratory",null],
    [84,"VDRL RPR",6995.0,7000.0,[6995.0,6995.0,7000.0,7000.0,6995.0,6995.0],"S:Laboratory","RPR (VDRL)"],
    [85,"VDRL -TPHA",6995.0,7000.0,[6995.0,6995.0,7000.0,7000.0,6995.0,6995.0],"S:Laboratory","SYPHILIS (VDRL/TPHA)"],
    [86,"WIDAL",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory","WIDAL"],
    [87,"WRIGHT",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory",null],
    [88,"WAALER-ROSE",4484.0,4484.0,[4484.0,4484.0,4484.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [89,"M.N.I. TEST",4484.0,4484.0,[4484.0,4484.0,4484.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [90,"TEST VIH",3228.0,5000.0,[3228.0,3228.0,5000.0,5000.0,3228.0,3228.0],"S:Laboratory",null],
    [91,"ASLO",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory",null],
    [92,"ARTHRITEST",4484.0,4000.0,[4484.0,4484.0,4000.0,4000.0,4484.0,4484.0],"S:Laboratory",null],
    [93,"CRP",4484.0,4000.0,[4484.0,4484.0,4000.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [94,"TOXOPLASMOSIS RAPID TEST",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory","TOXOPLASMOSIS RAPID TEST IGM/IGG"],
    [95,"TOXOPLASMOSE: IGG, IGM",3500.0,3500.0,[3500.0,3500.0,3500.0,3500.0,3500.0,17935.0],"S:Laboratory",null],
    [96,"ROSE BENGALE",4484.0,4484.0,[4484.0,4484.0,4484.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [97,"RUBÉOLE: DOSAGE QUANTITATIF",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [99,"SEROLOGIE A CHLAMIDIA TRACHOMATIS",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [100,"P.B.D.",4484.0,4484.0,[4484.0,4484.0,4484.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [101,"ASDOR",4484.0,4484.0,[4484.0,4484.0,4484.0,4484.0,4484.0,4484.0],"S:Laboratory",null],
    [102,"DIAGNOSTIC DE GROSSESSE (PREGNANCY TEST)",3587.0,3000.0,[3587.0,3587.0,3000.0,3000.0,3587.0,3587.0],"S:Laboratory","PREGNANCY TEST/TEST DE GROSSESSE"],
    [103,"SPERMOGRAMME",6995.0,10000.0,[6995.0,6995.0,10000.0,10000.0,6995.0,6995.0],"S:Laboratory","SPERMOGRAMME"],
    [104,"HÉPATITE B",3000.0,5000.0,[3000.0,3000.0,500.0,3000.0,3000.0,3000.0],"S:Laboratory",null],
    [105,"HÉPATITE B-EIA ANTICORPS HBS/LMMUNOANALYSE ELA-QUANTITATIF",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [106,"HÉPATITE B-EIA ANTICORPS HBCLLMMUNOANALYSE ELA-QUANTITATIF",17935.0,17935.0,[17935.0,17935.0,17935.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [107,"HÉPATITE C",3000.0,5000.0,[3000.0,3000.0,5000.0,3000.0,3000.0,3000.0],"S:Laboratory",null],
    [108,"DOSAGES HORMONAUX/ PAR HORMONE",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [109,"TEST COMPLET",77101.0,77101.0,[77101.0,77101.0,77101.0,77101.0,77101.0,77101.0],"S:Laboratory",null],
    [110,"BIOPSIES ANY SAMPLE (LARGE, MEDIUM, SMALL)",2332.0,2332.0,[2332.0,2332.0,2332.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [111,"ANA ( ANTI NUCLEAR ANTIBODY)",18975.0,18975.0,[18975.0,18975.0,18975.0,18975.0,18975.0,18975.0],"S:Laboratory","Anti - Nuclear Antibody (ANA )"],
    [112,"BETA HCG SANG QUANTITATIF",3252.0,3500.0,[3252.0,3252.0,3252.0,3252.0,3252.0,3252.0],"S:Laboratory",null],
    [113,"D-DIMER",18000.0,18000.0,[18000.0,18000.0,18000.0,18000.0,18000.0,18000.0],"S:Laboratory","D-Dimer"],
    [114,"FREE PSA",17225.0,17225.0,[3500.0,17225.0,17225.0,17225.0,17225.0,17225.0],"S:Laboratory",null],
    [115,"PAP SMEAR",20900.0,20900.0,[20900.0,20900.0,20900.0,20900.0,20900.0,20900.0],"S:Laboratory","PAP SMEAR"],
    [116,"TOTAL PSA",17227.0,17227.0,[3500.0,17227.0,17227.0,17227.0,17227.0,17227.0],"S:Laboratory",null],
    [117,"TROPININ I",16900.0,16900.0,[16900.0,16900.0,16900.0,16900.0,16900.0,16900.0],"S:Laboratory",null],
    [118,"VITAMINE - D",28750.0,28750.0,[28750.0,28750.0,28750.0,28750.0,28750.0,28750.0],"S:Laboratory",null],
    [119,"VITAMINE B12",24900.0,24900.0,[24900.0,24900.0,24900.0,24900.0,24900.0,24900.0],"S:Laboratory",null],
    [120,"AC ANTI-CCP",20900.0,20900.0,[20900.0,20900.0,20900.0,20900.0,20900.0,20900.0],"S:Laboratory",null],
    [121,"APTT (TEMPS DE THROMBOPLASTIN PARTIELLE",2789.0,2789.0,[2789.0,2789.0,2789.0,2789.0,2789.0,2789.0],"S:Laboratory",null],
    [122,"CA 125 (TITRES)",17210.0,17210.0,[17210.0,17210.0,17210.0,17210.0,17210.0,17210.0],"S:Laboratory",null],
    [123,"FACT VII",49900.0,49900.0,[49900.0,49900.0,49900.0,49900.0,49900.0,49900.0],"S:Laboratory",null],
    [124,"FACTORS VIII",49900.0,49900.0,[49900.0,49900.0,49900.0,49900.0,49900.0,49900.0],"S:Laboratory",null],
    [125,"RAST",20900.0,20900.0,[20900.0,20900.0,20900.0,20900.0,20900.0,20900.0],"S:Laboratory",null],
    [126,"RHEUMATOID FACTOR IGM/IGG/IGA",3599.0,3500.0,[3599.0,3599.0,3500.0,3500.0,3599.0,3599.0],"S:Laboratory",null],
    [127,"TSH",16880.0,14000.0,[16880.0,16880.0,14000.0,16880.0,16880.0,16880.0],"S:Laboratory","TSH"],
    [128,"HBV DNA",100900.0,100900.0,[100900.0,100900.0,100900.0,100900.0,100900.0,100900.0],"S:Laboratory",null],
    [129,"HCV RNA",100900.0,100900.0,[100900.0,100900.0,100900.0,100900.0,100900.0,100900.0],"S:Laboratory",null],
    [130,"CREPE BANDAGE 4M*7CM",2040.0,2500.0,[540.0,2040.0,2500.0,2040.0,2040.0,2040.0],"I:2:0",null],
    [131,"ELASTIC BANDAGE",2040.0,2500.0,[2040.0,2040.0,2500.0,2500.0,2040.0,2040.0],"I:2:0",null],
    [132,"GAUZE SWABS STERILE",54.0,200.0,[66.0,66.0,200.0,54.0,54.0,54.0],"I:2:0",null],
    [133,"CATHETER",114.0,1000.0,[114.0,114.0,1000.0,1000.0,114.0,114.0],"I:2:0","Catheter"],
    [134,"SUCTION CATHETER",180.0,1000.0,[180.0,180.0,1000.0,1000.0,180.0,180.0],"I:2:0","Suction catheter"],
    [135,"GLOVES NON STERILE/ GANTS PROPRE",42.0,200.0,[42.0,42.0,200.0,42.0,42.0,42.0],"I:2:0","Non Sterile latex gloves"],
    [136,"STERILE GLOVES/ GANTS STERILE",336.0,1000.0,[336.0,336.0,1000.0,336.0,336.0,336.0],"I:2:0","STERILE GLOVES"],
    [137,"INFUSION SET/ TROUSSE",288.0,1000.0,[288.0,288.0,1000.0,288.0,288.0,288.0],"I:2:0",null],
    [138,"NEBULIZER MASK/ADULTE",2160.0,4000.0,[2160.0,2160.0,4000.0,4000.0,2160.0,2160.0],"I:2:0",null],
    [139,"NEBULIZER MASK/ENFANT",2160.0,4000.0,[2160.0,2160.0,4000.0,4000.0,2160.0,2160.0],"I:2:0",null],
    [140,"NYLON 2.0 75CM",5697.0,5000.0,[5697.0,5697.0,5000.0,5000.0,5697.0,5697.0],"I:2:0",null],
    [141,"NYLON 4.0 75CM",8448.0,5000.0,[8448.0,8448.0,5000.0,5000.0,8448.0,8448.0],"I:2:0",null],
    [142,"OXYGEN MASK/ ADULT",900.0,4000.0,[900.0,900.0,4000.0,4000.0,900.0,900.0],"I:2:0",null],
    [143,"OXYGEN MASK/ ENFANT",900.0,4000.0,[900.0,900.0,4000.0,4000.0,900.0,900.0],"I:2:0",null],
    [144,"SYRINGE+ NEEDLE/10ML",66.0,200.0,[66.0,66.0,200.0,66.0,66.0,66.0],"I:2:0","Syringe 10ml"],
    [145,"SYRINGE+ NEEDLE/5ML",66.0,200.0,[66.0,66.0,200.0,66.0,66.0,66.0],"I:2:0",null],
    [146,"SYRINGE20ML",96.0,200.0,[96.0,96.0,200.0,200.0,96.0,96.0],"I:2:0",null],
    [147,"SYRINGE 50ML",720.0,1500.0,[720.0,720.0,1500.0,1500.0,720.0,720.0],"I:2:0",null],
    [148,"VICRYL 1",7720.0,5000.0,[7720.0,7720.0,5000.0,5000.0,7720.0,7720.0],"I:2:0",null],
    [149,"VICRYL 2",7720.0,5000.0,[7720.0,7720.0,5000.0,5000.0,7720.0,7720.0],"I:2:0",null],
    [150,"VICRYL 2/0",5614.0,5000.0,[5614.0,5614.0,5000.0,5000.0,5614.0,5614.0],"I:2:0",null],
    [151,"VICRYL 3/0",6510.0,5000.0,[6510.0,6510.0,5000.0,5000.0,6510.0,6510.0],"I:2:0",null],
    [152,"VICRYL 4/0",6670.0,5000.0,[6670.0,6670.0,5000.0,5000.0,6670.0,6670.0],"I:2:0",null],
    [153,"OXYGEN CANULA/ ADULT",600.0,3500.0,[600.0,600.0,3500.0,3500.0,600.0,600.0],"I:2:0",null],
    [154,"OXYGEN CANULA/ ENFANT",600.0,2500.0,[600.0,600.0,2500.0,2500.0,600.0,600.0],"I:2:0",null],
    [155,"ADRENALINE INJ. 1MG/ML",467.0,1000.0,[467.0,467.0,1000.0,467.0,467.0,467.0],"I:1:1",null],
    [156,"ADRENELINE 0.5MG/ML",467.0,1000.0,[467.0,467.0,1000.0,467.0,467.0,467.0],"I:1:1",null],
    [157,"VITAMIN K1 10MG/ML",276.0,1000.0,[276.0,276.0,1000.0,276.0,276.0,276.0],"I:1:1",null],
    [158,"VITAMIN K1 INJ 1MG/ML",266.0,1000.0,[192.0,240.0,1000.0,266.0,266.0,266.0],"I:1:1",null],
    [159,"POVIDONE IODINE 10%",960.0,1500.0,[980.0,960.0,1500.0,960.0,960.0,1680.0],"I:1:1",null],
    [160,"PARACETAMOL IV",1602.0,2000.0,[1602.0,1602.0,1602.0,1602.0,1602.0,1602.0],"I:1:1",null],
    [161,"PARACETAMOL 125MG",187.0,200.0,[187.0,187.0,200.0,187.0,187.0,187.0],"I:1:1",null],
    [162,"PARACETAMOL 250MG",184.0,200.0,[200.0,184.0,200.0,184.0,184.0,184.0],"I:1:1",null],
    [163,"DICLOFENAC 75MG/ML INJ.",267.0,500.0,[267.0,267.0,500.0,267.0,267.0,267.0],"I:1:1",null],
    [164,"HYDROCORTISONE 100MG",650.0,1500.0,[650.0,650.0,1500.0,650.0,650.0,650.0],"I:1:1",null],
    [165,"TRAMADOL INJ.",534.0,1500.0,[534.0,534.0,1500.0,534.0,534.0,534.0],"I:1:1",null],
    [166,"GLUCOSE 50%",1762.0,2000.0,[1762.0,1762.0,2000.0,1762.0,1762.0,1762.0],"I:1:1",null],
    [167,"GLUCOSE 5%",1001.0,1500.0,[1001.0,1001.0,1500.0,1001.0,1001.0,1001.0],"I:1:1",null],
    [168,"NORMALE SALINE",900.0,2000.0,[900.0,868.0,2000.0,900.0,900.0,868.0],"I:1:1",null],
    [169,"RINGER LACTATE 500ML",1001.0,2000.0,[1001.0,1001.0,2000.0,1001.0,1001.0,1001.0],"I:1:1",null],
    [170,"METOCLOPRAMIDE 10MG/ML",334.0,1000.0,[334.0,334.0,1000.0,334.0,334.0,334.0],"I:1:1",null],
    [171,"CEFOTAXIME INJ.",534.0,1500.0,[534.0,534.0,1000.0,534.0,534.0,534.0],"I:1:1",null],
    [172,"CEFTRIAXONE INJ.",668.0,1500.0,[668.0,668.0,1500.0,668.0,668.0,668.0],"I:1:1",null],
    [173,"CEFUROXIME",1137.0,1500.0,[1137.0,1137.0,1500.0,1137.0,1137.0,1137.0],"I:1:1",null],
    [174,"OXYTOCINE INJ.",668.0,1500.0,[668.0,668.0,1500.0,668.0,668.0,668.0],"I:1:1",null],
    [175,"VAT (ANT-TETANIC VACCIN)",2400.0,2500.0,[2400.0,2500.0,2500.0,2400.0,2400.0,2400.0],"I:1:1",null],
    [176,"LIDOCAINE 2%",1320.0,1320.0,[1320.0,1320.0,1320.0,1320.0,1320.0,1320.0],"I:1:1",null],
    [177,"SALBUTAMOL INJ. 0.5MG/ML",2670.0,2670.0,[2670.0,2670.0,2670.0,2670.0,2670.0,2670.0],"I:1:1",null],
    [178,"VENTOLIN NEBULISER 2.5MG/ML",668.0,1000.0,[668.0,668.0,1000.0,668.0,668.0,668.0],"I:1:1",null],
    [179,"CIMETIDINE 200MG/ML",134.0,1000.0,[134.0,471.0,1000.0,134.0,134.0,134.0],"I:1:1",null],
    [180,"VIT B COMPLEXE INJ.",374.0,1000.0,[374.0,374.0,1000.0,374.0,374.0,374.0],"I:1:1",null],
    [181,"METRONIDAZOLE INJ. 500MG/ML",661.0,1500.0,[661.0,661.0,1500.0,661.0,661.0,661.0],"I:1:1",null],
    [182,"WATER FOR INJECTION 10ML",73.0,500.0,[73.0,73.0,500.0,73.0,73.0,73.0],"I:1:1",null],
    [183,"EMITINO",2136.0,2500.0,[2136.0,1335.0,2500.0,2136.0,2136.0,2136.0],"I:1:1",null],
    [184,"BUSCOPAN, 20MG",360.0,1500.0,[360.0,437.0,1500.0,360.0,360.0,360.0],"I:1:1",null],
    [185,"DIAZEPAM",1101.0,1500.0,[1101.0,1101.0,1500.0,1101.0,1101.0,1101.0],"I:1:1",null],
    [186,"HELICOBACTER PYLORI (STOOL)",2801.0,5000.0,[2801.0,2801.0,5000.0,2801.0,2801.0,2801.0],"S:Laboratory",null],
    [187,"MALARIA AG",3500.0,3500.0,[3500.0,3500.0,3500.0,3500.0,3500.0,3500.0],"S:Laboratory",null],
    [195,"H. PYLORY BLOOD",3000.0,3000.0,[3000.0,3000.0,3000.0,3000.0,3000.0,3000.0],"S:Laboratory",null],
    [196,"MEDICAL CERTIFICATE",5000.0,5000.0,[0.0,0.0,0.0,0.0,5000.0,0.0],"S:Consultation",null],
    [197,"PRIAPICAL X- RAY",5000.0,5000.0,[3587.0,3587.0,3587.0,3587.0,5000.0,3587.0],"S:Dentistry",null],
    [198,"PULPOTOMY",15000.0,15000.0,[0.0,0.0,15000.0,0.0,15000.0,0.0],"S:Dentistry",null],
    [199,"CHLORE(Cl-)",2332.0,2500.0,[2332.0,2332.0,2500.0,2332.0,2332.0,2332.0],"S:Laboratory",null],
    [200,"FSH",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory","FSH"],
    [201,"PROGESTERONE",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory","PROGESTERONE"],
    [202,"LH",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory","LH"],
    [203,"TESTOSTERONE",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory","TESTOSTERONE"],
    [204,"T4",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [205,"T3",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [206,"PROLACTINE",16880.0,14000.0,[16880.0,16880.0,14000.0,17935.0,16880.0,17935.0],"S:Laboratory",null],
    [207,"KETONE",1346.0,3000.0,[1346.0,1346.0,3000.0,1346.0,1346.0,1346.0],"S:Laboratory","KETONE"],
    [208,"BLEEDING TIME",897.0,1000.0,[897.0,897.0,1000.0,897.0,897.0,897.0],"S:Laboratory","BLEEDING TIME"],
    [209,"CLOTTING TIME",897.0,1000.0,[897.0,897.0,1000.0,897.0,897.0,897.0],"S:Laboratory",null],
    [210,"ZIEHL NEELSEN STAIN - TB",0.0,15000.0,[0.0,0.0,15000.0,0.0,0.0,0.0],"S:Laboratory",null],
    [211,"ESOMEPRAZOLE INJ.",5340.0,6000.0,[5340.0,5340.0,6000.0,5340.0,5340.0,5340.0],"I:1:1",null],
    [212,"ESTROGEN/ESTRADIOL",17935.0,14000.0,[17935.0,17935.0,14000.0,17935.0,17935.0,17935.0],"S:Laboratory",null],
    [213,"NASAL WASHOUT",0.0,2000.0,[0.0,0.0,2000.0,0.0,0.0,0.0],"S:Medical Procedures",null],
    [214,"OXYGEN/ HOUR",1200.0,2000.0,[1200.0,1200.0,2000.0,1200.0,1200.0,1200.0],"I:1:1",null],
    [215,"ARTESUNATE AMPOULE",4673.0,5000.0,[4673.0,4673.0,4673.0,4673.0,4673.0,4673.0],"I:1:1",null],
    [216,"BANDE PLATRE 15CM",2500.0,2500.0,[0.0,0.0,0.0,2500.0,2500.0,2500.0],"I:2:0",null],
    [217,"HSV-1 IGG/IGM Rapid test(rubella)",3500.0,3500.0,[3500.0,3500.0,3500.0,3500.0,3500.0,3500.0],"S:Laboratory",null],
    [218,"HSV-2 IGG/IGM Rapid test(rubella)",3500.0,3500.0,[3500.0,3500.0,3500.0,3500.0,3500.0,3500.0],"S:Laboratory",null],
    [219,"COVID-19 RAPID TEST",0.0,5000.0,[0.0,0.0,0.0,0.0,0.0,0.0],"S:Laboratory",null],
    [220,"Dexamethasone 5mg/3ml OR 4mg/ml",267.0,300.0,[267.0,267.0,300.0,267.0,267.0,267.0],"I:1:1",null],
];

echo ($dry ? "DRY RUN (rolled back)" : "APPLY") . ": " . count($rows) . " old tariff rows\n";

// ---- insurers ----
$co = $pdo->query("SELECT id, code, tariff_group FROM insurance_companies WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC);
$byCode = array_column($co, 'id', 'code');
$cols = [
    'rssb'   => array_map('intval', array_column(array_filter($co, fn($c) => $c['tariff_group'] === 'public'), 'id')),
    'mmi'    => [(int)($byCode['MMI'] ?? 0)],
    'urwego' => [(int)($byCode['URWEGO'] ?? 0)],
    'rw_bar' => [(int)($byCode['RWANDABAR'] ?? 0)],
    'sanlam' => [(int)($byCode['SANLAM'] ?? 0)],
    'prime'  => [(int)($byCode['PRIME'] ?? 0)],
];
$colNames = array_keys($cols);
$mappedIds = [];
foreach ($cols as $ids) foreach ($ids as $i) if ($i) $mappedIds[$i] = 1;
$otherIds = array_values(array_diff(array_map('intval', array_column($co, 'id')), array_keys($mappedIds)));

// ---- backups (once) ----
if (!$dry) {
    foreach (['service_catalog', 'insurance_procedure_prices', 'items', 'item_insurance_prices'] as $t)
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$t}_bak_tarrif AS SELECT * FROM $t");
    echo "backups ready: *_bak_tarrif\n";
}

// ---- indexes of what BERI CLINIC has now ----
$sCode = $sName = $iCode = $iName = [];
foreach ($pdo->query("SELECT id, ichi_code, procedure_name, price_non_insured FROM service_catalog ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ($r['ichi_code'] !== null) $sCode[$r['ichi_code']] ??= $r;
    $sName[$norm($r['procedure_name'])] ??= $r;
}
foreach ($pdo->query("SELECT id, item_code, name, selling_price FROM items ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $iCode[$r['item_code']] ??= $r;
    $iName[$norm($r['name'])] ??= $r;
}

$sUpd = $pdo->prepare("UPDATE service_catalog SET procedure_name=?, primary_health_facility=?, secondary_health_facility=?, price_non_insured=?, is_active=1 WHERE id=?");
$sIns = $pdo->prepare("INSERT INTO service_catalog (speciality, ichi_code, procedure_name, primary_health_facility, secondary_health_facility, price_non_insured, is_active) VALUES (?,?,?,?,?,?,1)");
$sIp  = $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price, primary_price, secondary_price) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price), primary_price=VALUES(primary_price), secondary_price=VALUES(secondary_price)");
$iUpd = $pdo->prepare("UPDATE items SET name=?, unit_price=?, selling_price=?, is_active=1 WHERE id=?");
$iIns = $pdo->prepare("INSERT INTO items (item_code, name, category_id, unit_price, selling_price, is_medication, is_active) VALUES (?,?,?,?,?,?,1)");
$iIp  = $pdo->prepare("INSERT INTO item_insurance_prices (item_id, insurance_id, price, insurance_pays, patient_topup) VALUES (?,?,?,?,0) ON DUPLICATE KEY UPDATE price=VALUES(price), insurance_pays=VALUES(insurance_pays)");

$n = ['s_upd' => 0, 's_new' => 0, 'i_upd' => 0, 'i_new' => 0, 'same' => 0, 'ins' => 0];
$claimed = [];
$pdo->beginTransaction();
try {
    foreach ($rows as [$oid, $name, $price, $priv, $ins, $target, $pair]) {
        $eff = $price > 0 ? $price : $priv;
        $sell = $priv > 0 ? $priv : $eff;
        $isS = $target[0] === 'S';
        $code = ($isS ? 'OLDT' : 'OLDMED') . str_pad((string)$oid, 4, '0', STR_PAD_LEFT);
        $idx = $isS ? $sName : $iName;
        $cur = ($isS ? ($sCode[$code] ?? null) : ($iCode[$code] ?? null)) ?? ($idx[$norm($name)] ?? null) ?? ($pair ? ($idx[$norm($pair)] ?? null) : null);
        if ($cur && isset($claimed[$target[0]][$cur['id']])) $cur = null;   // already taken by another old row
        if ($cur) $claimed[$target[0]][$cur['id']] = 1;

        if ($isS) {
            if ($cur) {
                $sid = (int)$cur['id'];
                $changed = $cur['procedure_name'] !== $name || abs((float)$cur['price_non_insured'] - $eff) > 0.005;
                if ($changed) echo "  service #$sid: {$cur['procedure_name']} ({$cur['price_non_insured']}) => $name ($eff)\n";
                $sUpd->execute([$name, $eff, $eff, $eff, $sid]);
                $changed ? $n['s_upd']++ : $n['same']++;
            } else {
                [, $spec] = explode(':', $target, 2);
                $sIns->execute([$spec, $code, $name, $eff, $eff, $eff]);
                $sid = (int)$pdo->lastInsertId();
                $n['s_new']++; echo "  new service [$spec]: $name = $eff\n";
                foreach ($otherIds as $iid) { $sIp->execute([$sid, $iid, $eff, $eff, $eff]); $n['ins']++; }
            }
            foreach ($colNames as $k => $c) {
                $v = (float)$ins[$k]; if ($v <= 0) continue;
                foreach ($cols[$c] as $iid) if ($iid) { $sIp->execute([$sid, $iid, $v, $v, $v]); $n['ins']++; }
            }
        } else {
            if ($cur) {
                $id = (int)$cur['id'];
                $changed = $cur['name'] !== $name || abs((float)$cur['selling_price'] - $sell) > 0.005;
                if ($changed) echo "  item #$id: {$cur['name']} ({$cur['selling_price']}) => $name ($sell)\n";
                $iUpd->execute([$name, $eff, $sell, $id]);
                $changed ? $n['i_upd']++ : $n['same']++;
            } else {
                [, $cat, $med] = explode(':', $target);
                $iIns->execute([$code, $name, (int)$cat, $eff, $sell, (int)$med]);
                $id = (int)$pdo->lastInsertId();
                $n['i_new']++; echo "  new item: $name = $sell\n";
            }
            foreach ($colNames as $k => $c) {
                $v = (float)$ins[$k]; if ($v <= 0) continue;
                foreach ($cols[$c] as $iid) if ($iid) { $iIp->execute([$id, $iid, $v, $v]); $n['ins']++; }
            }
        }
    }
    $dry ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); echo "ERROR, rolled back: " . $e->getMessage() . "\n"; exit; }
echo "services: updated {$n['s_upd']}, new {$n['s_new']} | items: updated {$n['i_upd']}, new {$n['i_new']} | unchanged {$n['same']} | insurer price rows {$n['ins']}\n";
echo $dry ? "Done (dry run, nothing changed).\n" : "Done.\n";

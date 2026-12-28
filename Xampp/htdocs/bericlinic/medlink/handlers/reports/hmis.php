<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/reports/hmis.php — HMIS Monthly / Weekly Report auto-generator
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/finance_posting.php';
require_once __DIR__ . '/../../includes/hmis_access.php';
require_once __DIR__ . '/../../includes/hmis_ledger.php';
require_once __DIR__ . '/../../includes/hmis_schema.php';
require_once __DIR__ . '/../../includes/hmis_dxmap.php';
require_once __DIR__ . '/../../includes/hmis_malaria.php';
require_once __DIR__ . '/../../includes/hmis_ledger.php';
require_once __DIR__ . '/../../includes/hmis_fp.php';

header('Content-Type: application/json');
function jr($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function ok($d){jr(['success'=>true,'data'=>$d]);}
function err($m,$s=400){jr(['success'=>false,'message'=>$m],$s);}

if($_SERVER['REQUEST_METHOD']!=='GET') err('GET only',405);

$year  = isset($_GET['year'])  ? (int)$_GET['year']  : (int)date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
if($year<2000||$year>2100||$month<1||$month>12) err('Invalid year/month',422);
// Weekly report: ?year=&week= is an ISO week (Monday to Sunday); $year is then the ISO week-year. Without it the report is monthly.
$week = isset($_GET['week']) ? (int)$_GET['week'] : null;
if($week!==null && ($week<1 || $week>53 || (int)(new DateTime())->setISODate($year,$week)->format('o')!==$year)) err('Invalid week for this year',422);

// HMIS access follows the Reports > HMIS page grant in Roles & Access.
require_once __DIR__ . '/../../includes/auth.php';
if (!isUserAdmin($pdo) && !canUsePage($pdo, 'report.php?module=reports&sub=hmis')) {
    err('Access denied: you do not have permission to view the HMIS report.', 403);
}

$from = sprintf('%04d-%02d-01',$year,$month);
$to   = date('Y-m-t', strtotime($from));
$days = (int)date('t', strtotime($from));
if($week!==null){
    $monday = (new DateTime())->setISODate($year,$week);
    $from = $monday->format('Y-m-d');
    $to   = $monday->modify('+6 days')->format('Y-m-d');
    $days = 7;
}
$hmisRefTs = min(strtotime($to.' 23:59:59'), time());

// insurance_companies.id of "Private" = self-pay (same as FIN_PRIVATE_INSURER in includes/finance_posting.php)
const HMIS_PRIVATE_INSURER = FIN_PRIVATE_INSURER;

// Insured = billed to a real insurer. In this app invoices.insurance_id is the insurance COMPANY id; visits.insurance_id is a
// patient_insurance row id, so every visit query below (and baq() in hmis_ledger.php) turns it into the company id first.
function isInsured($payType, $insId){
    return in_array($payType, ['insurance','mixed'], true) && (int)$insId > 0 && (int)$insId !== HMIS_PRIVATE_INSURER;
}

// Age in whole years at the end of the reporting month
function calcAge($dob){
    global $to;
    if(!$dob || !strtotime($dob)) return 99;
    return (new DateTime($dob))->diff(new DateTime($to))->y;
}

// Classify into u5m/u5f/a5m/a5f buckets
function buckets(array $rows, $dobCol='date_of_birth', $gCol='gender'){
    $b=['u5m'=>0,'u5f'=>0,'a5m'=>0,'a5f'=>0];
    foreach($rows as $r){
        $age=calcAge($r[$dobCol]??null);
        $g=strtoupper(substr($r[$gCol]??'M',0,1));
        $slot=($age<5?'u5':'a5').($g==='F'?'f':'m');
        $b[$slot]++;
    }
    return $b;
}


// SQL "any keyword" condition on $col (already lower-cased); ".*" keywords become REGEXP, the rest LIKE '%kw%'
function kwSql(string $col, array $kws): array {
    $sql=[]; $params=[];
    foreach($kws as $k){
        $k=strtolower($k);
        // Keywords starting with "~" are explicit regular expressions. This is
        // needed for short words such as UTI, where LIKE '%uti%' would match
        // "évolutive"/"volutive" inside a completely different diagnosis.
        $explicitRe=str_starts_with($k,'~');
        if($explicitRe) $k=substr($k,1);
        $re=$explicitRe||str_contains($k,'.*');
        $sql[]=$col.($re?' REGEXP ?':' LIKE ?');
        $params[]=$re?$k:"%$k%";
    }
    return ['('.implode(' OR ',$sql).')',$params];
}

try {
$data=[];
hmis_ensure_schema($pdo);
$dxMap=hmis_dx_map_load($pdo);

// ── Visits for the month (all OPD) ────────────────────────────────────
// We load once and process in PHP to avoid dozens of slow subqueries
$stmtV=$pdo->prepare("
    SELECT v.id, v.patient_id, v.visit_date, v.visit_no, v.payment_type,
           COALESCE((SELECT pi.company_id FROM patient_insurance pi WHERE pi.id=v.insurance_id),0) AS insurance_id, v.visit_type,
           v.status, v.department_id, v.chief_complaint, v.referred_from, v.referred_from_name, ".L_PAT.", ".L_DOC_V.",
           p.gender, p.date_of_birth, p.address, p.national_id, p.nationality,
           p.province_id, p.district_id, p.sector_id, p.cell_id, p.village_id,
           sec.name as sector_name, dist.name as district_name, prov.name as province_name,
           (LOWER(COALESCE(dep.name,'')) LIKE 'laborator%' AND NOT EXISTS (SELECT 1 FROM consultations cx WHERE cx.visit_id=v.id)) AS lab_only
    FROM visits v
    JOIN patients p ON p.id=v.patient_id
    LEFT JOIN departments dep ON dep.id=v.department_id
    LEFT JOIN provinces prov ON prov.id=p.province_id
    LEFT JOIN districts dist ON dist.id=p.district_id
    LEFT JOIN sectors sec ON sec.id=p.sector_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
");
$stmtV->execute([$from,$to]);
$allVisits=$stmtV->fetchAll(PDO::FETCH_ASSOC);

// ── Consultations for the month ───────────────────────────────────────
$stmtC=$pdo->prepare("
    SELECT c.id as consult_id, c.visit_id, c.patient_id, c.diagnosis, c.icd_code,
           c.temperature, c.chief_complaint, c.history, c.treatment_plan, c.prescription,
           c.outcome, c.referred_to_dept, v.visit_date, v.visit_no, ".L_PAT.", ".L_DOC_C.",
           p.gender, p.date_of_birth
    FROM consultations c
    JOIN visits v ON v.id=c.visit_id
    JOIN patients p ON p.id=c.patient_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
    ORDER BY v.visit_date, c.id
");
$stmtC->execute([$from,$to]);
$allConsults=$stmtC->fetchAll(PDO::FETCH_ASSOC);

// ── Per-patient first-visit lookup ─────────────────────────────────────
// The first visit is the earliest visit DATE, not the lowest auto-increment id.
// Imported/backdated visits would otherwise make a returning patient look new.
// Lab-only visits (Laboratory department, no consultation) are not consultations, so they never make the patient's first OPD visit.
$stmtFirst=$pdo->query("SELECT v.patient_id, v.id FROM visits v LEFT JOIN departments dep ON dep.id=v.department_id
    WHERE v.status<>'cancelled' AND NOT (LOWER(COALESCE(dep.name,'')) LIKE 'laborator%' AND NOT EXISTS (SELECT 1 FROM consultations cx WHERE cx.visit_id=v.id))
    ORDER BY v.patient_id, v.visit_date, v.id");
$firstVisit=[];
foreach($stmtFirst->fetchAll(PDO::FETCH_ASSOC) as $r){
    $pid=(int)$r['patient_id'];
    if(!isset($firstVisit[$pid])) $firstVisit[$pid]=(int)$r['id'];
}

// ── OPD visits only ────────────────────────────────────────────────────
$opdTypes=['outpatient','follow_up','opd','consultation','emergency',''];
$opdVisits=array_filter($allVisits, function($v) use($opdTypes){
    if(!empty($v['lab_only'])) return false; // came only for lab tests: counted in the Laboratory section, not as an OPD case
    $t=strtolower($v['visit_type']??'');
    return in_array($t,$opdTypes)||$t==='';
});

$newCases=[]; $oldCases=[];
foreach($opdVisits as $v){
    $pid=(int)$v['patient_id'];
    if(isset($firstVisit[$pid]) && $firstVisit[$pid]==(int)$v['id']){
        $newCases[]=$v;
    } else {
        $oldCases[]=$v;
    }
}
$nc=buckets($newCases); $nc['total']=count($newCases);
$nc['insured']=count(array_filter($newCases,fn($r)=>isInsured($r['payment_type'],$r['insurance_id'])));
$oc=buckets($oldCases); $oc['total']=count($oldCases);
// Ledger: same age/sex slot rule as buckets() (u5/5p x m/f)
foreach(['nc'=>$newCases,'oc'=>$oldCases] as $lp=>$lrows){
    foreach($lrows as $v){
        $slot=(calcAge($v['date_of_birth']??null)<5?'u5':'5p').(strtoupper(substr($v['gender']??'M',0,1))==='F'?'f':'m');
        $rk=recV($v);
        lg('opd',"hv-$lp-$slot",$rk);
        lg('opd',"hv-$lp-tot",$rk);
        if($lp==='nc' && isInsured($v['payment_type'],$v['insurance_id'])) lg('opd','hv-nc-ins',$rk);
    }
}

// Visit ids that are genuinely new this month. The priority-diagnosis table is
// titled "New Cases", so every count below must be restricted to these visits.
$newVisitIds = [];
foreach ($newCases as $nv) { $newVisitIds[(int)$nv['id']] = true; }

// Referrals to other levels = consultation closed with outcome "referred" (referred_to_dept is an internal referral)
$refRows=array_filter($allConsults,fn($c)=>($c['outcome']??'')==='referred');
$refOut=count($refRows);
foreach($refRows as $c) lg('opd','hv-ref-out',recC($c));
$data['opd_summary']=['new_cases'=>$nc,'old_cases'=>$oc];
// Counter-referrals received = visits opened with "Referred from: another health facility" (Reception > Open Visit)
$refInRows=array_filter($allVisits,fn($v)=>($v['referred_from']??'')==='facility');
foreach($refInRows as $v) lg('opd','hv-ref-in',recV($v));
$data['referrals']=['referred_out'=>$refOut,'counter_referred_in'=>count($refInRows)];

// Origin: from_zone, outside_zone, international (hors pays)
// The catchment area comes only from Settings > Hospital Settings > Hospital Zoning (sectors). Nothing is assumed:
// with no zoning saved, zone and hors zone are both null instead of being guessed.
$zoneSectorIds = [];
try {
    $zs = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key='hospital_zones'")->fetchColumn();
    foreach ((json_decode((string)$zs, true) ?: []) as $z) { if ((int)($z['sector_id'] ?? 0) > 0) $zoneSectorIds[(int)$z['sector_id']] = true; }
} catch (Throwable $e) { /* hospital_settings not created yet = no zoning */ }
$zoningSet = (bool)$zoneSectorIds;

$intlCount = 0; $outZoneCount = 0; $inZoneCount = 0; $unknownOriginCount = 0;

foreach ($newCases as $ncRow) {
    $addr     = strtolower(trim((string)($ncRow['address'] ?? '')));
    $secId    = (int)($ncRow['sector_id'] ?? 0);
    $secName  = strtolower(trim((string)($ncRow['sector_name'] ?? '')));
    $distId   = (int)($ncRow['district_id'] ?? 0);
    $distName = strtolower(trim((string)($ncRow['district_name'] ?? '')));
    $provId   = (int)($ncRow['province_id'] ?? 0);
    $nat      = strtolower(trim((string)($ncRow['nationality'] ?? '')));

    // Explicit foreign nationality or foreign address keywords
    $isForeignNat  = (!empty($nat) && !in_array($nat, ['rwanda','rwandan','rwandese','rw','rwandais','rwandaise']));
    $isForeignAddr = (!empty($addr) && preg_match('/(foreign|international|congo|uganda|burundi|tanzania|kenya|usa|uk|canada|france|belgium|drc|rdc|hors pays|autre pays|expat)/i', $addr));

    $ork = recV($ncRow);
    if ($isForeignNat || $isForeignAddr) {
        $intlCount++; lg('opd', 'hv-orig-intl', $ork);
        continue;
    }

    // 1. From the hospital zone: the patient's sector is one of the zoning sectors
    if ($zoningSet && isset($zoneSectorIds[$secId])) {
        $inZoneCount++; lg('opd', 'hv-orig-zone', $ork);
        continue;
    }

    // 2. Outside zone (hors zone): another Rwandan location. Only meaningful once zoning is set.
    $hasRwandaLocation = ($provId > 0 || $distId > 0 || $secId > 0 || ($addr !== '' && !$isForeignAddr));
    if ($hasRwandaLocation) {
        if ($zoningSet) { $outZoneCount++; lg('opd', 'hv-orig-out', $ork); }
        continue;
    }

    // 3. No address recorded: this is unknown, NOT an international patient.
    // Missing data must stay visible as its own bucket instead of inflating "Hors pays".
    $unknownOriginCount++; lg('opd', 'hv-orig-unknown', $ork);
}
$data['origin'] = [
    'zoning_set'    => $zoningSet,
    'from_zone'     => $zoningSet ? $inZoneCount : null,
    'outside_zone'  => $zoningSet ? $outZoneCount : null,
    'international' => $intlCount,
    'unknown'       => $unknownOriginCount,
];

// ── II-E Priority diagnoses & Disease Maps ──────────────────────────────
$diagMap2=hmis_priority_rules();
$diagMap=$diagMap2;

// Eye / ear / oral rows. Words as written in the diagnosis list (English, French, dental FDI tooth numbers 11-85).
// "!x" excludes, "~x" is a regular expression (see matchAny in includes/hmis_dxmap.php).
$eyeMap=[
    ['glaucoma','glaucome','H40'],['cataract','catarac','H29'],['refractive','myopia','myopie','hypermetrop','astigmat','ametrop','H52'],['pinguecula'],
    ['uveitis','uveit','H20'],['presbyopia','presbyt'],['diabetic retinopathy','H36'],
    ['retinopathy.*prematurity'],['allergic conjunctivitis','~conj[ou]nctivit.*(allerg|atopi)','~(allerg|atopi).*conj[ou]nctivit'],
    ['infectious conjunctivitis','~conj[ou]nctivit','!allerg','!atopi'],
    ['eye trauma','S05','~(eye|ocul|oeil|orbit).*(trauma|injur|contusion)'],['pterygium','pterygion'],
    ['other eye','H57','ptosis','chalazion','orgelet','~\bstye\b','blephar','kerat','eyelid','paupi','~\boeil\b','~\bocular\b','dry eye'],
    ['eye cases consulted','eye screened'],
];
$earMap=[
    ['otitis externa','otite externe'],['external ear','earlobe','pavillon'],
    ['~(otit|otite).*(suppur|supprat)','~(suppur|supprat).*(otit|otite)','otite moyenne suppur','!non suppur','!non-suppur','!non supp'],
    ['hearing impairment','hearing loss','deafness','surdité','surdite'],['acute mastoiditis'],['chronic mastoiditis'],
    ['other ear','cerumen','ear wax','earwax','~non[- ]suppur','otite aigu','otite non','~\boreille\b'],
];
$oralMap=[
    ['oro-buccal','orobuccal','dental cases','oral cases'],
    ['periodont','parodont','pericoronit','percoronit','~hopeless\s*[1-8][1-8]','~\blpip\b','~\bsrp\b','K05'],
    ['tooth development','deciduous','decidous','exfoliat','~(\b[1-8][1-8]\b.*eruption|eruption.*\b[1-8][1-8]\b|(delayed|normal|ectopic|tooth) eruption)','erupting','erupted','~ectopic\s*(of\s*)?[1-8][1-8]','enamel hypoplasia','dentinogenesis','amelogenesis','teething','~\bpe?s?ri?s?is?t[ae]n','!non erupted','K00'],
    ['impacted teeth','impacted tooth','non erupted','unerupted','~impact(ed|ion)\s+(of\s+)?[1-8][1-8]\b','~\b[1-8][1-8]\b.*impact','dent de sagesse','wisdom','dent incluse','~\binclus.*\b[1-8][1-8]\b','K01'],
    ['dental caries','caries','carie','decay','~(dentinal|enamel|deep|early|carious)\s*cavit','~cavit(y|ies)\s*(of\s*)?[1-8][1-8]','K02'],
    ['hard tissues.*teeth','tooth wear','~sensitiv.*(teeth|tooth|\b[1-8][1-8]\b)','~(teeth|tooth)\s*(hyper)?sensitiv','attrition','~ab+ras+ion','~\berosion\b.*\b[1-8][1-8]\b','K03'],
    ['pulp','periapical','apical','~\bsip\b','~\baip\b','~necrotic\s*[1-8][1-8]','~\brct\b','root canal','dental abscess','abcès dentaire','abces dentaire','~ab?c[eè]?s+.*\b[1-8][1-8]\b','K04'],
    ['gingivit','gingivt','~\bgpig\b','~\blpig\b','K05'],
    ['gingiva','edentul','edentol','gingival recession','K06'],
    ['malocclusion','dentofacial','crowding','orthodont','ortho treatment','overjet','overbite','diastema','open bite','cross bite','crossbite','K07'],
    ['other teeth','other oral','retained root','root reminant','root remnant','~mobil+i?ty?.*\b[1-8][1-8]\b','tooth mobility','physiological mobil','~avulsion.*\b[1-8][1-8]\b','avulsed tooth','tooth avulsion','~missing (of\s*)?[1-8][1-8]','~previously treated','enamel fracture','~dentin(al)?\s*fracture','ellis',
     '~fracture.*\b[1-8][1-8]\b','~trauma.*\b[1-8][1-8]\b','tooth mobility','stomatit','apht','dry socket','retained dental root','~intrusion\s*[1-8][1-8]','~cellulitis of\s*[1-8][1-8]','~oral\s*candid','candidose oro','herpes gingiv','tooth loss','K08'],
];
// "Total eye cases" and "Total oro-buccal cases" are totals of their tables: a consultation that matches any row counts.
// Exclusions ("!x") belong to their own row only, so they are left out of the totals.
$posKw = fn(array $rows) => array_values(array_unique(array_filter(array_merge(...$rows), fn($k) => $k === '' || $k[0] !== '!')));
$eyeMap[13]=$posKw($eyeMap);
$oralMap[0]=$posKw($oralMap);
$dentalProcMap=[
    ['examination.*oral','clinical oral','dental consultation','consultation dentaire','dental exam','oral exam','1000'],
    ['radiograph','cbct','panoram','~\bopg\b','dental x','periapical x','2100'],
    ['polishing','cleaning','scaling','11100'],
    ['caries.*control','pain control','pulpotomy','pulp cap','temporary filling','desensiti','fluoride','flouride','root canal','apexi','20100'],
    ['restoration','permanent filling','glass ionomer','~filling with (glass|gic|composite)','core build','reconstruction of fractured crown','coronal radicular','crown and bridge','veneer','23000'],
    ['periodontal.*surgical','gingivectomy','gingivoplasty','~curr?etage of periodontal','frenectomy','operculectomy','42000'],
    ['root plan','43400'],
    ['denture complete','51000'],['denture.*repair','55000'],
    ['tissue conditioning','56500'],
    ['extraction.*erupted','extraction adult','extraction of decidous','extraction of deciduous','extraction of an ectopic','extraction of ankylosed','71000'],
    ['residual root','retained root','~extraction of (retained|residual) root','72300'],
];

if (!function_exists('ageSexBuckets3')) {
    function ageSexBuckets3(array $rows, array $kws, $dobCol='date_of_birth', $gCol='gender', ?string $tb=null, int $row=0): array {
        $b=['a1m'=>0,'a1f'=>0,'a2m'=>0,'a2f'=>0,'a3m'=>0,'a3f'=>0];
        $cols=array_flip(array_keys($b));
        foreach($rows as $r){
            $hay=strtolower(($r['diagnosis']??'').' '.($r['icd_code']??''));
            if(!matchAny($hay,$kws)) continue;
            $age=calcAge($r[$dobCol]??null);
            $g=strtoupper(substr($r[$gCol]??'M',0,1));
            if($age<=19) $ag='a1'; elseif($age<=39) $ag='a2'; else $ag='a3';
            $slot=$ag.strtolower($g==='F'?'f':'m');
            $b[$slot]++;
            if($tb!==null) lg('opd',lg_cell($tb,$row,$cols[$slot]),recC($r));
        }
        return $b;
    }
}

$diagCounts=[];
foreach($diagMap2 as $n=>$kws){
    $diagCounts[$n]=['u5m'=>0,'u5f'=>0,'a5m'=>0,'a5f'=>0];
}
$unrevRows=[];
$newConsults=[]; $seenVisit=[];   // new-case consultations, one per visit (a visit can hold several consultations)
foreach($allConsults as $c){
    // "New cases" table: only the patient's first OPD visit of the period (newVisitIds).
    $vid=(int)($c['visit_id'] ?? 0);
    if (!isset($newVisitIds[$vid]) || isset($seenVisit[$vid])) continue;
    $seenVisit[$vid]=true; $newConsults[]=$c;
    // A saved diagnosis mapping decides first; keywords only judge diagnoses nobody has reviewed. One row per consultation.
    $n=hmis_priority_row($c,$diagMap2,$dxMap,$unrev);
    if($n===null){ if($unrev){ $unrevRows[]=$c; lg('opd','hv-unmapped',recC($c)); } continue; }
    $age=calcAge($c['date_of_birth']??null);
    $g=strtoupper(substr($c['gender']??'M',0,1));
    $slot=($age<5?'u5':'a5').($g==='F'?'f':'m');
    $diagCounts[$n][$slot]++;
    lg('opd',lg_cell('hmis-opde2-tbody',$n-1,array_search($slot,['u5m','u5f','a5m','a5f'])),recC($c));
}
$data['dx_review']=['unreviewed'=>count($unrevRows)];
$data['priority_diagnoses']=$diagCounts;

// ── III. Malaria ────────────────────────────────────────────────────────
// Helper for age bucket [u5, 5p, total]
function malBkt(array $rows, ?string $tb = null, int $row = 0){
    $b = ['u5' => 0, '5p' => 0, 'total' => 0];
    foreach($rows as $r){
        $age = calcAge($r['date_of_birth'] ?? null);
        if($age < 5) $b['u5']++; else $b['5p']++;
        $b['total']++;
        if($tb !== null){ $rk = recAny($r); lg('malaria', lg_cell($tb,$row,$age < 5 ? 0 : 1), $rk); lg('malaria', lg_cell($tb,$row,2), $rk); }
    }
    return $b;
}

// 1. All fever cases
$feverRows = array_filter($allConsults, function($c){
    $t = (float)($c['temperature'] ?? 0);
    $text = strtolower(($c['chief_complaint']??'').' '.($c['diagnosis']??'').' '.($c['history']??''));
    return $t >= 37.5 || stripos($text, 'fever') !== false || stripos($text, 'fièvre') !== false || stripos($text, 'fievre') !== false || stripos($text, 'r50') !== false || stripos($text, 'malaria') !== false || stripos($text, 'palud') !== false;
});

// All malaria cases
$malRows = array_filter($allConsults, function($c){
    $hay = strtolower(($c['diagnosis'] ?? '') . ' ' . ($c['icd_code'] ?? ''));
    return stripos($hay, 'malaria') !== false || stripos($hay, 'palud') !== false
        || preg_match('/B5[0-4]/', $c['icd_code'] ?? '') || preg_match('/1F4[0-5]/', $c['icd_code'] ?? '');
});

// Severe malaria referred to a higher level = malaria consultation closed with outcome "referred"
$malSevere = array_filter($malRows, fn($c) => ($c['outcome'] ?? '') === 'referred');

// Simple = not severe and not referred
$malSimple = array_filter($malRows, function($c){
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['treatment_plan']??''));
    return stripos($hay, 'severe') === false && stripos($hay, 'grave') === false && stripos($hay, 'cerebral') === false
        && ($c['outcome'] ?? '') !== 'referred';
});

// Subsets of Simple Malaria
$malSimplePreg = array_filter($malSimple, function($c){
    $g = strtoupper(substr($c['gender']??'M',0,1));
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['history']??''));
    return $g === 'F' && (stripos($hay, 'pregnan') !== false || stripos($hay, 'grossesse') !== false || stripos($hay, 'gravid') !== false || stripos($hay, 'gestat') !== false);
});

$malSimplePP = array_filter($malSimple, function($c){
    $g = strtoupper(substr($c['gender']??'M',0,1));
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['history']??''));
    return $g === 'F' && (stripos($hay, 'post-partum') !== false || stripos($hay, 'postpartum') !== false || stripos($hay, 'post partum') !== false || stripos($hay, 'accouch') !== false);
});

$malSimpleDigest = array_filter($malSimple, function($c){
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['history']??''));
    return stripos($hay, 'digest') !== false || stripos($hay, 'vomit') !== false || stripos($hay, 'nausea') !== false || stripos($hay, 'diarrh') !== false || stripos($hay, 'vomiss') !== false;
});

$malSimpleDigestPreg = array_filter($malSimpleDigest, function($c){
    $g = strtoupper(substr($c['gender']??'M',0,1));
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['history']??''));
    return $g === 'F' && (stripos($hay, 'pregnan') !== false || stripos($hay, 'grossesse') !== false || stripos($hay, 'gravid') !== false);
});

$malSimpleDigestPP = array_filter($malSimpleDigest, function($c){
    $g = strtoupper(substr($c['gender']??'M',0,1));
    $hay = strtolower(($c['diagnosis']??'').' '.($c['chief_complaint']??'').' '.($c['history']??''));
    return $g === 'F' && (stripos($hay, 'post-partum') !== false || stripos($hay, 'postpartum') !== false || stripos($hay, 'post partum') !== false);
});

$malSimpleDigestNotPreg = array_filter($malSimpleDigest, function($c) use ($malSimpleDigestPreg, $malSimpleDigestPP){
    return !in_array($c, $malSimpleDigestPreg, true) && !in_array($c, $malSimpleDigestPP, true);
});

$malSimpleNotPreg = array_filter($malSimple, function($c) use ($malSimplePreg, $malSimplePP, $malSimpleDigest){
    return !in_array($c, $malSimplePreg, true) && !in_array($c, $malSimplePP, true) && !in_array($c, $malSimpleDigest, true);
});

// Treatment Queries
$stmtTx = $pdo->prepare("
    SELECT pi.id, p.visit_id, v.patient_id, i.name as med_name, pi.dosage, pi.quantity, v.visit_date, v.visit_no,
           CONCAT_WS(' ',pat.first_name,pat.last_name) AS pname, pat.patient_no, ".L_DOC_V.",
           pat.gender, pat.date_of_birth
    FROM pharmacy_prescription_items pi
    JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id
    JOIN items i ON i.id = pi.item_id
    JOIN visits v ON v.id = p.visit_id
    JOIN patients pat ON pat.id = v.patient_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
");
$stmtTx->execute([$from, $to]);
$allPrescriptions = $stmtTx->fetchAll(PDO::FETCH_ASSOC);

// Persons treated (one row per patient): pharmacy prescription lines, plus drugs written in the consultation's prescription / plan
$uniqPatients = function(array $rows){ $u=[]; foreach($rows as $r) $u[$r['patient_id']]=$r; return array_values($u); };
$txFind = fn(string $re) => $uniqPatients(array_merge(
    array_filter($allPrescriptions, fn($p) => preg_match($re, $p['med_name'])),
    array_filter($allConsults, fn($c) => preg_match($re, ($c['prescription'] ?? '').' '.($c['treatment_plan'] ?? '')))
));
$txAL = $txFind('/(artemether|lumefantrine|coartem|\bal\b)/i');
$txDHAP = $txFind('/(dihydroartemisinin|piperaquine|dhap|duo-cotecxin|duocotecxin|eurartesim)/i');
$txASPY = $txFind('/(artesunate.*pyronaridine|pyronaridine|aspy|pyramax)/i');
$txACTTotal = $uniqPatients(array_merge($txAL, $txDHAP, $txASPY));

$malSummary = ['u5m' => 0, 'u5f' => 0, 'a5m' => 0, 'a5f' => 0, 'total' => 0];
foreach($malRows as $r){
    $age = calcAge($r['date_of_birth'] ?? null);
    $g = strtoupper(substr($r['gender'] ?? 'M', 0, 1));
    $slot = ($age < 5 ? 'u5' : 'a5') . ($g === 'F' ? 'f' : 'm');
    $malSummary[$slot]++;
    $malSummary['total']++;
    $lrk = recC($r);
    lg('malaria', lg_cell('hmis-mal-summary-tbody', 0, array_search($slot, ['u5m','u5f','a5m','a5f'])), $lrk);
    lg('malaria', lg_cell('hmis-mal-summary-tbody', 0, 4), $lrk);
}

// ── Second-line treatment and treatment failure (30-day rule) ───────────────────────────────────────
// A malaria consultation of the month is a SUSPECTED FAILURE when the same patient already had a malaria consultation in the
// 30 days before it at which an ACT (AL / DHAP / ASPY) was given: the first treatment did not hold. The failed drug is the one
// given first. SECOND-LINE = the drug given at the repeat consultation. CONFIRMED = a positive malaria smear / RDT on the repeat visit.
$malCondSql="(LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code)) LIKE '%malaria%' OR LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code)) LIKE '%palud%' OR c.icd_code REGEXP 'B5[0-4]|1F4[0-5]')";
$malWin=cq($pdo,date('Y-m-d',strtotime("$from -30 days")),$to,$malCondSql,[],'','c.prescription, c.treatment_plan');
$malVids=array_values(array_unique(array_map(fn($r)=>(int)$r['visit_id'],$malWin)));
$malMeds=[]; $malPosVisit=[];
if($malVids){
    $inV=implode(',',$malVids);
    foreach($pdo->query("SELECT p.visit_id, GROUP_CONCAT(i.name SEPARATOR ' ; ') meds FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id=pi.prescription_id JOIN items i ON i.id=pi.item_id WHERE p.visit_id IN ($inV) GROUP BY p.visit_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $malMeds[(int)$r['visit_id']]=$r['meds'];
    foreach($pdo->query("SELECT DISTINCT mo.visit_id FROM medical_orders mo WHERE mo.order_type='lab' AND mo.visit_id IN ($inV)
        AND LOWER(mo.description) REGEXP 'smear|malaria|plasmodium|rdt|rapid|goutte'
        AND LOWER(mo.result) REGEXP 'falciparum|vivax|malariae|knowlesi|positive|positif' AND LOWER(mo.result) NOT LIKE '%negative%'")->fetchAll(PDO::FETCH_COLUMN) as $vid) $malPosVisit[(int)$vid]=true;
}
$actOf=function(array $r) use ($malMeds): ?string {
    $t=($malMeds[(int)$r['visit_id']]??'').' '.($r['prescription']??'').' '.($r['treatment_plan']??'');
    if(preg_match('/(artesunate.*pyronaridine|pyronaridine|aspy|pyramax)/i',$t)) return 'aspy';
    if(preg_match('/(dihydroartemisinin|piperaquine|dhap|duo-cotecxin|duocotecxin|eurartesim)/i',$t)) return 'dhap';
    if(preg_match('/(artemether|lumefantrine|coartem|\bal\b)/i',$t)) return 'al';
    return null;
};
$byPatient=[]; foreach($malWin as $r) $byPatient[(int)$r['patient_id']][]=$r;
$sl=['al'=>[],'dhap'=>[],'aspy'=>[]]; $sus=['al'=>[],'dhap'=>[],'aspy'=>[]]; $con=['al'=>[],'dhap'=>[],'aspy'=>[]];
foreach($byPatient as $pid=>$list){
    usort($list,fn($a,$b)=>[$a['visit_date'],$a['consult_id']]<=>[$b['visit_date'],$b['consult_id']]);
    $seenFail=[];
    foreach($list as $i=>$cur){
        if($cur['visit_date']<$from) continue;
        $prev=null;
        for($j=$i-1;$j>=0;$j--){
            $gap=(strtotime($cur['visit_date'])-strtotime($list[$j]['visit_date']))/86400;
            if($gap>30) break;
            if($list[$j]['consult_id']!==$cur['consult_id'] && $actOf($list[$j])!==null){ $prev=$list[$j]; break; }
        }
        if(!$prev) continue;
        $failed=$actOf($prev);
        if(isset($seenFail[$failed])) continue; // one failure per patient and drug in the month
        $seenFail[$failed]=true;
        $sus[$failed][]=$cur;
        if(!empty($malPosVisit[(int)$cur['visit_id']])) $con[$failed][]=$cur;
        $now=$actOf($cur);
        if($now!==null) $sl[$now][]=$cur;
    }
}
$malTx2=[];$malSusp=[];$malConf=[];
foreach(['al','dhap','aspy'] as $ri=>$dk){
    $malTx2[$dk]=malBkt($sl[$dk],'hmis-mal-tx2-tbody',$ri);
    $malSusp[$dk]=malBkt($sus[$dk],'hmis-mal-fail-susp-tbody',$ri);
    $malConf[$dk]=malBkt($con[$dk],'hmis-mal-fail-conf-tbody',$ri);
}

// ── Second-line treatment and treatment failure (30-day rule, see includes/hmis_malaria.php) ───────────
$stmtMalWin=$pdo->prepare("
    SELECT c.id AS consult_id, c.visit_id, c.patient_id, c.prescription, c.treatment_plan, c.diagnosis, c.icd_code, v.visit_date,
           p.gender, p.date_of_birth
    FROM consultations c
    JOIN visits v ON v.id=c.visit_id
    JOIN patients p ON p.id=c.patient_id
    WHERE DATE(v.visit_date) BETWEEN DATE_SUB(?, INTERVAL 30 DAY) AND ? AND v.status<>'cancelled'
      AND (LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code)) LIKE '%malaria%' OR LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code)) LIKE '%palud%'
           OR c.icd_code REGEXP 'B5[0-4]|1F4[0-5]')
    ORDER BY v.visit_date, c.id
");
$stmtMalWin->execute([$from,$to]);
$malWin=$stmtMalWin->fetchAll(PDO::FETCH_ASSOC);
$malVids=array_values(array_unique(array_map(function($r){ return (int)$r['visit_id']; },$malWin)));
$malMeds=[]; $malPosVisit=[];
if($malVids){
    $inV=implode(',',$malVids);
    foreach($pdo->query("SELECT p.visit_id, GROUP_CONCAT(i.name SEPARATOR ' ; ') meds FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id=pi.prescription_id JOIN items i ON i.id=pi.item_id WHERE p.visit_id IN ($inV) GROUP BY p.visit_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $malMeds[(int)$r['visit_id']]=$r['meds'];
    // Lab results are stored as JSON [{"test_name","value",...}]: read the values in PHP (positive / pos / +, 1+ ... / species name)
    foreach($pdo->query("SELECT visit_id, description, result FROM medical_orders WHERE order_type='lab' AND visit_id IN ($inV) AND result IS NOT NULL AND result<>''
        AND LOWER(description) REGEXP 'smear|malaria|plasmodium|rdt|rapid|goutte'")->fetchAll(PDO::FETCH_ASSOC) as $o){
        $vals=json_decode($o['result'],true);
        $txt=is_array($vals)?implode(' ; ',array_map(function($x){ return is_array($x)?(string)($x['value']??''):(string)$x; },$vals)):(string)$o['result'];
        if(preg_match('/falciparum|vivax|malariae|knowlesi|positive|positif|^\s*pos\b|^\s*[1-4]?\+/i',$txt) && !preg_match('/negative|n[eé]gatif|\bneg\b/i',$txt)) $malPosVisit[(int)$o['visit_id']]=true;
    }
}
[$mlSl,$mlSus,$mlCon]=hmis_malaria_failures($malWin,$malMeds,$malPosVisit,$from);
$malTx2=[]; $malSusp=[]; $malConf=[];
foreach(['al','dhap','aspy'] as $dk){
    $malTx2[$dk]=malBkt($mlSl[$dk]); $malSusp[$dk]=malBkt($mlSus[$dk]); $malConf[$dk]=malBkt($mlCon[$dk]);
}

$data['malaria'] = [
    'simple' => [
        'all_fever'                => malBkt(array_values($feverRows), 'hmis-mal-simple-tbody', 0),
        'simple_not_preg'          => malBkt(array_values($malSimpleNotPreg), 'hmis-mal-simple-tbody', 1),
        'simple_preg'              => malBkt(array_values($malSimplePreg), 'hmis-mal-simple-tbody', 2),
        'simple_postpart'          => malBkt(array_values($malSimplePP), 'hmis-mal-simple-tbody', 3),
        'simple_digest_not_preg'   => malBkt(array_values($malSimpleDigestNotPreg), 'hmis-mal-simple-tbody', 4),
        'simple_digest_preg'       => malBkt(array_values($malSimpleDigestPreg), 'hmis-mal-simple-tbody', 5),
        'simple_digest_pp'         => malBkt(array_values($malSimpleDigestPP), 'hmis-mal-simple-tbody', 6),
    ],
    'severe' => [
        'severe_referred'          => malBkt(array_values($malSevere), 'hmis-mal-severe-tbody', 0),
    ],
    'treatment_first_line' => [
        'acts_total'               => malBkt(array_values($txACTTotal), 'hmis-mal-tx1-tbody', 0),
        'dhap'                     => malBkt(array_values($txDHAP), 'hmis-mal-tx1-tbody', 1),
        'aspy'                     => malBkt(array_values($txASPY), 'hmis-mal-tx1-tbody', 2),
    ],
    'treatment_second_line' => $malTx2,
    'suspected_failure'     => $malSusp,
    'confirmed_failure'     => $malConf,
    'summary' => $malSummary,
];

// ── IV. Chronic ─────────────────────────────────────────────────────────
$chrMap=[
  1=>['cancer','neoplas','carcinom','malignan','lymphom','leukemi','leucémi','sarcom','myelom','metasta','~\bC[0-9]{2}'],
  2=>['asthma','asthme','J45','J46','!asthmatiform'],
  3=>['chronic respirat','copd','bpco','J40','J41','J42','J43','J44','J47'],
  4=>['~diab[eè]te?s?\W*(type)?\W*(1|i)\b','insulino-d','insulinod','E10','!gestation','!grossesse','!pregnan'],
  // type 2, and any diabetes whose type is not written (most adults)
  5=>['~diab[eè]t','E11','!~diab[eè]te?s?\W*(type)?\W*(1|i)\b','!insulino-d','!insulinod','!insipid','!gestation','!grossesse','!pregnan'],
  6=>['gestational diab','diabète sur gross','~diab[eè]t.*(gestation|grossesse|pregnan)','O24'],
  7=>['hypertension','hypertensi','I10','I11','I12','!intracran','!portal','!pulmonary','!blouse blanche','!white coat'],
];
$chrCounts=[];
foreach($chrMap as $n=>$kws){
    $chrCounts[$n]=['nc_ym'=>0,'nc_yf'=>0,'nc_om'=>0,'nc_of'=>0,
                    'oc_ym'=>0,'oc_yf'=>0,'oc_om'=>0,'oc_of'=>0];
}
// A chronic case is new the first time the patient is diagnosed with that condition, old after that
$chrSeen=[];
$monthPids=array_unique(array_map('intval',array_column($allConsults,'patient_id')));
if($monthPids){
    $sPrior=$pdo->prepare("SELECT c.patient_id, CONCAT_WS(' ',c.diagnosis,c.icd_code) hay FROM consultations c JOIN visits v ON v.id=c.visit_id
        WHERE c.patient_id IN (".implode(',',$monthPids).") AND v.visit_date < ? AND v.status<>'cancelled'");
    $sPrior->execute([$from]);
    foreach($sPrior->fetchAll(PDO::FETCH_ASSOC) as $r){
        foreach($chrMap as $n=>$kws){ if(matchAny($r['hay'],$kws)) $chrSeen[(int)$r['patient_id']][$n]=true; }
    }
}
foreach($allConsults as $c){ // ordered by visit date, so a second diagnosis in the same month is old
    $hay=($c['diagnosis']??'').' '.($c['icd_code']??'');
    $pid=(int)$c['patient_id'];
    foreach($chrMap as $n=>$kws){
        if(!matchAny($hay,$kws)) continue;
        $age=calcAge($c['date_of_birth']??null);
        $g=strtoupper(substr($c['gender']??'M',0,1));
        $pfx=empty($chrSeen[$pid][$n])?'nc_':'oc_';
        $chrSeen[$pid][$n]=true;
        $chrSlot=$pfx.($age<40?'y':'o').($g==='F'?'f':'m');
        $chrCounts[$n][$chrSlot]++;
        lg('chronic',lg_cell('hmis-chronic-tbody',$n-1,array_search($chrSlot,['nc_ym','nc_yf','nc_om','nc_of','oc_ym','oc_yf','oc_om','oc_of'])),recC($c));
    }
}
$data['chronic']=$chrCounts;

// ── V. Injuries ─────────────────────────────────────────────────────────
$injCounts=['road'=>['u5'=>0,'5p'=>0],'burns'=>['u5'=>0,'5p'=>0],'other'=>['u5'=>0,'5p'=>0]];
foreach($allConsults as $c){
    $hay=strtolower(($c['diagnosis']??'').' '.($c['icd_code']??''));
    $age=calcAge($c['date_of_birth']??null);
    $bkt=$age<5?'u5':'5p';
    $injRow=null;
    if(matchAny($hay,['road traffic','road accid','cycling','traffic accid','~accident de (la )?route','~\bmoto\b','motorcycl','~\bV[0-9]{2}'])){
        $injCounts['road'][$bkt]++; $injRow=0;
    } elseif(matchAny($hay,['burn','~\bfire\b','brûlure','brulure','T20','T21','T22','T23','T24','T25','T26','T27','T28','T29','T30','T31','!post burn','!contracture'])){
        $injCounts['burns'][$bkt]++; $injRow=1;
    } elseif(matchAny($hay,['trauma','injur','wound','plaie','blessure','contusion','fracture','dislocat','luxation','sprain','entorse','~\bbite\b','morsure','gun shot','T07','T14',
        '!atraumat','!post operative','!post-operative','!postoperative','!dehiscence','!diabetic','!chronic wound','!abscess wound','!other than fracture'])){
        $injCounts['other'][$bkt]++; $injRow=2;
    }
    if($injRow!==null) lg('injuries',lg_cell('hmis-inj-tbody',$injRow,$age<5?0:1),recC($c));
}
$data['injuries']=$injCounts;

// ── VI. Hospitalization ─────────────────────────────────────────────────
// Present at start of month
$baStart=baq($pdo,"DATE(ba.created_at) < ? AND (ba.discharged_at IS NULL OR ba.discharged_at >= ?)",[$from,$from]); $hospA=count($baStart);

// Admissions this month
// A move to another bed (assignment_type 'transfer') continues the same stay: it is not a new admission,
// and the assignment it replaces (status 'transferred') is not a discharge.
$baAdm=baq($pdo,"ba.created_at >= ? AND ba.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND COALESCE(ba.assignment_type,'admission')<>'transfer'",[$from,$to]); $hospB=count($baAdm);

// Discharges this month by outcome. New rows store bed_assignments.discharge_status; older rows only carry a
// "[Discharge Status: x]" tag in notes, so both are read (column missing = notes only).
$hasDsCol = false;
try { $hasDsCol = (bool)$pdo->query("SHOW COLUMNS FROM bed_assignments LIKE 'discharge_status'")->fetch(); } catch (Throwable $e) {}
$dsCond = function (string $value, string $legacy) use ($hasDsCol): string {
    $note = "COALESCE(ba.notes,'') LIKE '%[Discharge Status: $legacy]%'";
    return $hasDsCol ? "(COALESCE(ba.discharge_status,'') = '$value' OR (ba.discharge_status IS NULL AND $note))" : $note;
};
$dsDead = $dsCond('deceased', 'deceased');
$dsAway = '(' . $dsCond('dama', 'dama') . ' OR ' . $dsCond('absconded', 'absconding') . ')';
$dsXfer = $dsCond('transferred', 'transfer');
$dsRows = function(string $cond) use ($pdo,$from,$to): array {
    return baq($pdo,"ba.discharged_at >= ? AND ba.discharged_at < DATE_ADD(?, INTERVAL 1 DAY) AND ba.status<>'transferred' AND $cond",[$from,$to]);
};
$baC1=$dsRows("NOT ($dsDead OR $dsAway OR $dsXfer)"); $hospC1=count($baC1); // cured / improved
$baC2=$dsRows($dsDead);                               $hospC2=count($baC2); // deaths
$baC3=$dsRows($dsAway);                               $hospC3=count($baC3); // left against advice / absconded
$baC4=$dsRows($dsXfer);                               $hospC4=count($baC4); // transferred to another facility

// Beds
$bedRows=$pdo->query("SELECT b.id, b.bed_number, b.bed_label, w.name AS ward_name FROM beds b LEFT JOIN rooms r ON r.id=b.room_id LEFT JOIN wards w ON w.id=r.ward_id WHERE b.status!='maintenance' ORDER BY b.id")->fetchAll(PDO::FETCH_ASSOC);
$hospE=count($bedRows);

// Insured admissions
$baIns=baq($pdo,"ba.created_at >= ? AND ba.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND v.payment_type IN ('insurance','mixed') AND v.insurance_id IN (SELECT pi.id FROM patient_insurance pi WHERE pi.company_id<>".HMIS_PRIVATE_INSURER.")",[$from,$to]);
$hospF=count($baIns);

// Actual hospitalization days (same rule as before: days of each stay that fall inside the month, both ends counted)
$baDays=baq($pdo,"ba.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND (ba.discharged_at IS NULL OR ba.discharged_at >= ?)",[$to,$from]);
$baDaysQ=[];
$hospH=0;
foreach($baDays as $b){
    $end=min(!empty($b['discharged_at'])?ldate($b['discharged_at']):$to,$to);
    $start=max(ldate($b['created_at']),$from);
    // the day of a bed move is already counted on the bed it left
    if(($b['assignment_type']??'')==='transfer' && ldate($b['created_at'])>=$from) $start=date('Y-m-d',strtotime($start.' +1 day'));
    $q=(int)round((strtotime($end)-strtotime($start))/86400)+1;
    $baDaysQ[]=[$b,$q]; $hospH+=$q;
}

// Total length of stay of patients discharged this month (admission to discharge, at least 1 day)
$baLos=baq($pdo,"ba.discharged_at >= ? AND ba.discharged_at < DATE_ADD(?, INTERVAL 1 DAY) AND ba.status<>'transferred'",[$from,$to]);
$baLosQ=[];
$hospI=0;
foreach($baLos as $b){
    $q=max((int)round((strtotime(ldate($b['discharged_at']))-strtotime(ldate($b['stay_start']??$b['created_at'])))/86400),1); // from the first bed of the stay
    $baLosQ[]=[$b,$q]; $hospI+=$q;
}

// Admissions by age / deaths by age
$jAdmRows=$baAdm;
$jAdm=['u1'=>0,'1t4'=>0,'5p'=>0];
$ageKey=fn($a)=>$a<1?'u1':($a<5?'1t4':'5p');
$ageCell=['u1'=>['ju1','du1'],'1t4'=>['j14','d14'],'5p'=>['j5p','d5p']];
foreach($jAdmRows as $r){ $k=$ageKey(calcAge($r['date_of_birth']??null)); $jAdm[$k]++; lg('hosp','hv-hosp-'.$ageCell[$k][0],recBA($r)); }
$jDthRows=$dsRows($dsDead);
$jDth=['u1'=>0,'1t4'=>0,'5p'=>0];
foreach($jDthRows as $r){ $k=$ageKey(calcAge($r['date_of_birth']??null)); $jDth[$k]++; lg('hosp','hv-hosp-'.$ageCell[$k][1],recBA($r)); }

// Movement ledger
foreach($baStart as $b) lg('hosp','hv-hosp-a',recBA($b));
foreach($baAdm as $b)   lg('hosp','hv-hosp-b',recBA($b));
foreach($baC1 as $b)    lg('hosp','hv-hosp-c1',recBA($b));
foreach($baC2 as $b)    lg('hosp','hv-hosp-c2',recBA($b));
foreach($baC3 as $b)    lg('hosp','hv-hosp-c3',recBA($b));
foreach($baC4 as $b)    lg('hosp','hv-hosp-c4',recBA($b));
// a stay is identified by its visit, so a bed move does not make the patient look present twice
$stayKey=fn($b)=>!empty($b['visit_id'])?'v'.$b['visit_id']:'b'.$b['id'];
$leftIds=[]; foreach(array_merge($baC1,$baC2,$baC3,$baC4) as $b) $leftIds[$stayKey($b)]=true;
$presentEnd=[]; foreach(array_merge($baStart,$baAdm) as $b) if(!isset($leftIds[$stayKey($b)])) $presentEnd[$stayKey($b)]=$b;
foreach($presentEnd as $b) lg('hosp','hv-hosp-d',recBA($b));
foreach($baIns as $b)   lg('hosp','hv-hosp-f',recBA($b));
foreach($bedRows as $bd){
    $bx=['dx'=>lcut(trim(($bd['ward_name']?:'Ward').' · bed '.($bd['bed_label']?:$bd['bed_number']))),'src'=>'Ward module › bed #'.$bd['id']];
    lg('hosp','hv-hosp-e',recOther('bed'.$bd['id'],'Bed',$bx));
    lg('hosp','hv-hosp-g',recOther('bedg'.$bd['id'],'Bed',$bx+['q'=>$days]));
}
foreach($baDaysQ as [$b,$q]) lg('hosp','hv-hosp-h',recBA($b,['q'=>$q]));
foreach($baLosQ as [$b,$q])  lg('hosp','hv-hosp-i',recBA($b,['q'=>$q]));
// ── Inpatient Morbidity & Consultations (from ward.php / bed_assignments / admissions) ──
$stmtInpBa = $pdo->prepare("
    SELECT ba.id, ba.patient_id, ba.visit_id, ba.bed_id, ba.room_id, ba.ward_id,
           ba.created_at as admitted_at, ba.assigned_at, ba.discharged_at, ba.status, ba.notes,
           p.gender, p.date_of_birth, p.address, p.national_id, p.district_id, p.province_id,
           v.payment_type, v.status as visit_status, v.visit_date, v.visit_no, ".L_PAT.", ".L_DOC_V.",
           ar.diagnosis as ar_diagnosis
    FROM bed_assignments ba
    JOIN patients p ON p.id = ba.patient_id
    LEFT JOIN visits v ON v.id = ba.visit_id
    LEFT JOIN admission_requests ar ON (ar.visit_id = ba.visit_id AND ar.patient_id = ba.patient_id)
    WHERE ba.created_at >= ? AND ba.created_at < DATE_ADD(?, INTERVAL 1 DAY)
");
$stmtInpBa->execute([$from, $to]);
$inpatientAdmissions = $stmtInpBa->fetchAll(PDO::FETCH_ASSOC);

$stmtInpC = $pdo->prepare("
    SELECT c.id as consult_id, c.visit_id, c.patient_id, c.diagnosis, c.icd_code,
           c.temperature, c.chief_complaint, c.history, c.treatment_plan, c.prescription,
           c.outcome, c.referred_to_dept, c.admit_ward,
           p.gender, p.date_of_birth, p.address, p.national_id, p.district_id, p.province_id,
           v.payment_type, v.visit_date, v.visit_no, ".L_PAT.", ".L_DOC_C."
    FROM consultations c
    JOIN visits v ON v.id = c.visit_id
    JOIN patients p ON p.id = c.patient_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
      AND (
          v.visit_type IN ('inpatient','admission','hospitalized')
          OR v.status = 'admitted'
          OR c.outcome = 'admitted'
          OR (c.admit_ward IS NOT NULL AND c.admit_ward != '')
          OR v.id IN (SELECT visit_id FROM bed_assignments WHERE visit_id IS NOT NULL)
          OR v.id IN (SELECT visit_id FROM admission_requests WHERE visit_id IS NOT NULL)
      )
");
$stmtInpC->execute([$from, $to]);
$inpatientConsults = $stmtInpC->fetchAll(PDO::FETCH_ASSOC);

$knownVisitIds = array_column($inpatientConsults, 'visit_id');
foreach ($inpatientAdmissions as $adm) {
    if (!empty($adm['visit_id']) && in_array($adm['visit_id'], $knownVisitIds)) continue;
    $diagText = trim(($adm['ar_diagnosis'] ?? '') . ' ' . ($adm['notes'] ?? ''));
    if (!empty($diagText)) {
        $inpatientConsults[] = [
            'consult_id' => 0,
            'visit_id'   => $adm['visit_id'],
            'patient_id' => $adm['patient_id'],
            'diagnosis'  => $diagText,
            'icd_code'   => '',
            'temperature'=> 0,
            'chief_complaint' => '',
            'history'    => '',
            'treatment_plan' => '',
            'prescription'   => '',
            'outcome'    => 'admitted',
            'referred_to_dept' => null,
            'admit_ward' => (string)($adm['ward_id'] ?? ''),
            'gender'     => $adm['gender'],
            'date_of_birth' => $adm['date_of_birth'],
            'address'    => $adm['address'],
            'national_id'=> $adm['national_id'],
            'district_id'=> $adm['district_id'],
            'province_id'=> $adm['province_id'],
            'payment_type'=> $adm['payment_type'],
            'visit_date' => $adm['visit_date'] ?? ($adm['admitted_at'] ?? ''),
            'visit_no'   => $adm['visit_no'] ?? '',
            'pname'      => $adm['pname'] ?? '',
            'patient_no' => $adm['patient_no'] ?? '',
            'doctor'     => $adm['doctor'] ?? '',
        ];
    }
}

// Inpatient Priority Diagnoses (1 to 23): same mapping and one-row-per-consultation rule as the OPD table
$hospPriority = [];
foreach ($diagMap2 as $rowNum => $kws) $hospPriority[$rowNum] = ['u5m' => 0, 'u5f' => 0, 'a5m' => 0, 'a5f' => 0];
foreach ($inpatientConsults as $c) {
    $rowNum = hmis_priority_row($c, $diagMap2, $dxMap);
    if ($rowNum === null) continue;
    $age = calcAge($c['date_of_birth'] ?? null);
    $g = strtoupper(substr($c['gender'] ?? 'M', 0, 1));
    $slot = ($age < 5 ? 'u5' : 'a5') . ($g === 'F' ? 'f' : 'm');
    $hospPriority[$rowNum][$slot]++;
    lg('hosp', lg_cell('hmis-hosp-diag-tbody', $rowNum - 1, array_search($slot, ['u5m','u5f','a5m','a5f'])), recC($c));
}

$data['hospitalization']=[
    'present_start'=>$hospA,'admissions'=>$hospB,
    'discharged'=>$hospC1,'deaths'=>$hospC2,
    'unauthorized'=>$hospC3,'referred_out'=>$hospC4,
    'present_end'=>max(0,$hospA+$hospB-$hospC1-$hospC2-$hospC3-$hospC4),
    'beds'=>$hospE,'insured_adm'=>$hospF,
    'potential_days'=>$hospE*$days,'actual_days'=>$hospH,'total_stay'=>$hospI,
    'age_admissions'=>$jAdm,'age_deaths'=>$jDth,
    'priority'=>$hospPriority,
];

// ── ANC ─────────────────────────────────────────────────────────────────
$ancVisits=array_filter($allVisits,function($v){
    // ANC dept by department_id — also check by visit_type or dept name
    return stripos($v['visit_type']??'','anc')!==false
        || stripos($v['visit_type']??'','prenatal')!==false
        || stripos($v['visit_type']??'','maternit')!==false;
});
// ANC clinic = department named ANC / prenatal / antenatal (whole word, so "Finance" or "Maintenance" don't match).
// Per patient: ANC visits this month, and in the 9 months before (one pregnancy).
$sAnc=$pdo->prepare("
    SELECT v.patient_id, p.date_of_birth,
           MAX(CASE WHEN v.visit_date >= ? THEN v.id END) AS last_vid,
           SUM(v.visit_date >= ?) AS this_month,
           SUM(v.visit_date < ?)  AS before_month
    FROM visits v
    JOIN departments d ON d.id=v.department_id
    JOIN patients p ON p.id=v.patient_id
    WHERE v.visit_date >= DATE_SUB(?, INTERVAL 9 MONTH) AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
      AND LOWER(d.name) REGEXP '(^|[^a-z])anc([^a-z]|$)|pr[eé]natal|ante ?natal'
    GROUP BY v.patient_id, p.date_of_birth
    HAVING this_month > 0
");
$sAnc->execute([$from,$from,$from,$from,$to]);
$ancNew=[]; $ancFour=0;
$visitById=[]; foreach($allVisits as $v) $visitById[(int)$v['id']]=$v;
foreach($sAnc->fetchAll(PDO::FETCH_ASSOC) as $r){
    $ancRk=isset($visitById[(int)$r['last_vid']]) ? recV($visitById[(int)$r['last_vid']]) : null; // one record per woman: her latest ANC visit this month
    if((int)$r['before_month']===0){ // first ANC visit of this pregnancy
        $ancAge=calcAge($r['date_of_birth']); $ancNew[]=$ancAge;
        lg('anc',lg_cell('hmis-anc-tbody',0,0),$ancRk);
        if($ancAge<14) lg('anc',lg_cell('hmis-anc-tbody',1,0),$ancRk);
        if($ancAge>=14&&$ancAge<=17) lg('anc',lg_cell('hmis-anc-tbody',2,0),$ancRk);
        if($ancAge>=18&&$ancAge<=19) lg('anc',lg_cell('hmis-anc-tbody',3,0),$ancRk);
    }
    if((int)$r['before_month']<4 && $r['before_month']+$r['this_month']>=4){ $ancFour++; lg('anc',lg_cell('hmis-anc-tbody',5,0),$ancRk); } // reached 4th visit this month
}

$data['anc']=[
    'new_registrations'=>count($ancNew),
    'under_14'=>count(array_filter($ancNew,fn($a)=>$a<14)),
    'age_14_17'=>count(array_filter($ancNew,fn($a)=>$a>=14&&$a<=17)),
    'age_18_19'=>count(array_filter($ancNew,fn($a)=>$a>=18&&$a<=19)),
    'first_visit_12w'=>0,'four_visits'=>$ancFour,'risk_detected'=>0,
];

// ── Deliveries ───────────────────────────────────────────────────────────
// The old query counted visits in any department whose name contained
// "labor" — which also matched "Laboratory". Deliveries are now taken from the
// same diagnosis-based 29-row table used by the visible report (see $delivCounts
// below), so the two delivery sections can no longer disagree.
// Stillbirths are counted from the recorded diagnosis, not assumed to be zero.
$sStillFresh=$pdo->prepare("SELECT COUNT(*) FROM consultations c JOIN visits v ON v.id=c.visit_id WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled' AND (LOWER(c.diagnosis) LIKE '%fresh still%' OR LOWER(c.diagnosis) LIKE '%still birth fresh%' OR LOWER(c.diagnosis) LIKE '%mort né frais%' OR LOWER(c.diagnosis) LIKE '%mort-ne frais%')");
$sStillFresh->execute([$from,$to]); $stillFresh=(int)$sStillFresh->fetchColumn();

$sStillMac=$pdo->prepare("SELECT COUNT(*) FROM consultations c JOIN visits v ON v.id=c.visit_id WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled' AND (LOWER(c.diagnosis) LIKE '%macerated still%' OR LOWER(c.diagnosis) LIKE '%still birth macer%' OR LOWER(c.diagnosis) LIKE '%mort né macér%' OR LOWER(c.diagnosis) LIKE '%mort-ne macer%')");
$sStillMac->execute([$from,$to]); $stillMac=(int)$sStillMac->fetchColumn();

// Maternal deaths: deaths of women with an obstetric/delivery diagnosis, not every ward death.
$sMatDth=$pdo->prepare("
    SELECT COUNT(DISTINCT c.id)
    FROM consultations c
    JOIN visits v ON v.id=c.visit_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
      AND (c.outcome='deceased' OR EXISTS (SELECT 1 FROM bed_assignments ba WHERE ba.visit_id=v.id AND $dsDead))
      AND LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code,c.treatment_plan))
          REGEXP 'matern|deliver|accouch|caesar|cesar|pregnan|grossesse|obstetr|postpartum|post-partum|eclamps|hemorrhage|hémorragie'
");
$sMatDth->execute([$from,$to]); $maternalDeaths=(int)$sMatDth->fetchColumn();



// ── XIV. Finances ────────────────────────────────────────────────────────
// Receipts = money actually received in the month.
// Insurers: settlements posted in the month (bank + withholding tax; write-offs are not receipts).
// Patients: payment_records, split by whether the invoice is billed to a real insurer (co-payment) or not (OOP).
$sSettle=$pdo->prepare("
    SELECT je.id AS je_id, je.entry_date, je.reference, je.description, MAX(ca.linked_insurance_id) AS ins_id,
           SUM(CASE WHEN ca.linked_insurance_id IS NULL AND COALESCE(jl.line_description,'') NOT LIKE '%Insurance write-off%'
                    THEN jl.debit-jl.credit ELSE 0 END) AS received
    FROM journal_entries je
    JOIN journal_entry_lines jl ON jl.journal_entry_id=je.id
    JOIN chart_of_accounts ca ON ca.id=jl.account_id
    WHERE (je.reference_type='insurance_settlement'
           OR (je.reference_type='reversal' AND je.reference_id IN (SELECT id FROM journal_entries WHERE reference_type='insurance_settlement')))
      AND je.entry_date >= ? AND je.entry_date <= ?
    GROUP BY je.id
");
$sSettle->execute([$from,$to]);
$settleRows=$sSettle->fetchAll(PDO::FETCH_ASSOC);

$insNames=$pdo->query("SELECT id, LOWER(name) FROM insurance_companies")->fetchAll(PDO::FETCH_KEY_PAIR);
// HMIS revenue rows 0-10, matched on insurer name (first match wins, so Mutuelle UR is tested before Mutuelle RSSB).
// Sanlam took over SORAS; Old Mutual took over UAP. Unlisted insurers go to "Other revenues".
$revRowKws=[9=>['mutuelle ur','university of rwanda'],0=>['mutuelle','cbhi'],1=>['rama','rssb'],2=>['mmi','military'],
            3=>['soras','sanlam'],4=>['radiant'],5=>['saham'],6=>['uap','old mutual','oldmutual'],7=>['britam'],8=>['prime'],10=>['farg']];
$revs=array_fill(0,16,0.0);
foreach($settleRows as $r){
    $row=15;
    foreach($revRowKws as $i=>$kws){ if(matchAny($insNames[(int)$r['ins_id']]??'',$kws)){ $row=$i; break; } }
    $revs[$row]+=(float)$r['received'];
    if((float)$r['received']!=0){
        $rk=recOther('je'.$r['je_id'],'Insurance settlement',['dx'=>lcut(trim(($insNames[(int)$r['ins_id']]??'insurer').' — '.($r['description']??''))),
            'd'=>ldate($r['entry_date']),'src'=>'Finance module › journal entry #'.$r['je_id'].(($r['reference']??'')!==''?' ('.$r['reference'].')':''),'amt'=>(float)$r['received']]);
        lg('finances',lg_cell('hmis-rev-tbody',$row,0),$rk); lg('finances',lg_cell('hmis-rev-tbody',16,0),$rk);
    }
}

$sPat=$pdo->prepare("SELECT pr.id, pr.amount_paid, pr.created_at, pr.payment_method, pr.receipt_number, pr.patient_id, i.invoice_no, i.payment_type, i.insurance_id,
        v.visit_no, ".L_PAT.", ".L_DOC_V."
    FROM payment_records pr JOIN invoices i ON i.id=pr.invoice_id LEFT JOIN visits v ON v.id=i.visit_id LEFT JOIN patients p ON p.id=pr.patient_id
    WHERE pr.created_at >= ? AND pr.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND pr.status='completed' ORDER BY pr.id");
$sPat->execute([$from,$to]);
foreach($sPat->fetchAll(PDO::FETCH_ASSOC) as $r){
    $prow=isInsured($r['payment_type'],$r['insurance_id'])?11:12;
    $revs[$prow]+=(float)$r['amount_paid'];
    if((float)$r['amount_paid']!=0){
        $rk=recOther('pr'.$r['id'],'Patient payment',['pid'=>(int)$r['patient_id'],'pn'=>$r['pname']??'','pno'=>$r['patient_no']??'','dr'=>$r['doctor']??'','vn'=>$r['visit_no']??'',
            'dx'=>lcut('Invoice '.($r['invoice_no']??'').' · '.($r['payment_method']??'').(($r['receipt_number']??'')!==''?' · receipt '.$r['receipt_number']:'')),
            'd'=>ldate($r['created_at']),'src'=>'Finance module › payment #'.$r['id'],'amt'=>(float)$r['amount_paid']]);
        lg('finances',lg_cell('hmis-rev-tbody',$prow,0),$rk); lg('finances',lg_cell('hmis-rev-tbody',16,0),$rk);
    }
}
// Expenditures of the month, mapped to the four HMIS rows:
// 0 = medicines/consumables, 1 = capital, 2 = operating recurrent, 3 = digital health.
$expenditures=[0.0,0.0,0.0,0.0];
try {
    $hasExpTable = (bool)$pdo->query("SHOW TABLES LIKE 'finance_expenses'")->fetch();
    if ($hasExpTable) {
        $sExp=$pdo->prepare("
            SELECT fe.id, fe.expense_date, fe.payee, fe.reference, fe.description, COALESCE(ca.account_name,'Unclassified') AS account_name, fe.amount AS amount
            FROM finance_expenses fe
            LEFT JOIN chart_of_accounts ca ON ca.id=fe.expense_account_id
            WHERE fe.expense_date >= ? AND fe.expense_date <= ? AND fe.status <> 'voided'
            ORDER BY fe.id
        ");
        $sExp->execute([$from,$to]);
        foreach ($sExp->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $n=strtolower((string)$er['account_name']);
            $idx=2; // operating recurrent by default
            if (preg_match('/medic|drug|pharm|consum|suppl|reagent|dressing|glove|syringe|lab/',$n)) $idx=0;
            elseif (preg_match('/capital|equip|asset|vehicle|build|furniture|machine|hardware/',$n)) $idx=1;
            elseif (preg_match('/digital|software|computer|internet|system|licen[cs]e|\bit\b/',$n)) $idx=3;
            $expenditures[$idx]+=(float)$er['amount'];
            if((float)$er['amount']!=0){
                $rk=recOther('fe'.$er['id'],'Expense',['dx'=>lcut(implode(' · ',array_filter([$er['account_name'],$er['payee']??'',$er['description']??''],fn($x)=>trim((string)$x)!==''))),
                    'd'=>ldate($er['expense_date']),'src'=>'Finance module › expense #'.$er['id'].(($er['reference']??'')!==''?' ('.$er['reference'].')':''),'amt'=>(float)$er['amount']]);
                lg('finances','hmis-exp-'.$idx,$rk); lg('finances','hmis-exp-total',$rk);
            }
        }
    }
} catch (Throwable $e) {
    // Keep the report usable on older databases that do not have the expenses table yet.
}
$data['finances']=[
    'revenues'=>$revs,
    'total_revenue'=>array_sum($revs),
    'expenditures'=>$expenditures,
    'total_expenditure'=>array_sum($expenditures),
];

// ── XV. Staffing ─────────────────────────────────────────────────────────
$sStaff=$pdo->query("SELECT id, employee_no, first_name, last_name, position, gender, date_of_birth, status, nationality FROM employees WHERE status='active'");
$staffRows=$sStaff->fetchAll(PDO::FETCH_ASSOC);

$staffCatMap=[
    1=>['specialist','surgeon specia'],2=>['doctor','physician','médecin'],
    // "Dentist therapist" must be tested before the plain "dentist" row,
    // otherwise the therapist is counted as a dental surgeon.
    6=>['dentist therapist'],
    3=>['dental surgeon','dentist'],
    4=>['nurse','infirmier'],5=>['midwife','sage-femme'],
    7=>['pharmacist','pharmacien'],
    8=>['lab tech','laborantin'],9=>['ophthalm','eye officer'],
    10=>['anesthes'],11=>['nutritionist'],12=>['mental health'],
    13=>['imagery','radiology tech'],14=>['environmental health'],
    15=>['biomedical'],16=>['physio'],17=>['health information','data manager'],
    18=>['social worker'],19=>['psychologist'],20=>['admin','support'],
];
$staffCounts=[];
for($i=1;$i<=20;$i++) $staffCounts[$i]=['m'=>0,'f'=>0,'a1'=>0,'a2'=>0,'a3'=>0,'a4'=>0,'a5'=>0,'a6'=>0,'rw'=>0,'fo'=>0];

foreach($staffRows as $r){
    $pos=strtolower($r['position']??'');
    $cat=20;
    foreach($staffCatMap as $n=>$kws){ if(matchAny($pos,$kws)){$cat=$n;break;} }
    $g=strtoupper(substr($r['gender']??'M',0,1));
    $age=calcAge($r['date_of_birth']??null);
    $ak=$age<25?'a1':($age<35?'a2':($age<45?'a3':($age<55?'a4':($age<65?'a5':'a6'))));
    $natE=strtolower(trim((string)($r['nationality']??'')));
    $nk=($natE===''||in_array($natE,['rwanda','rwandan','rwandese','rw','rwandais','rwandaise']))?'rw':'fo'; // HR > Employees > Nationality
    if($g==='F') $staffCounts[$cat]['f']++; else $staffCounts[$cat]['m']++;
    $staffCounts[$cat][$ak]++;
    $staffCounts[$cat][$nk]++;
    $erk=recOther('em'.$r['id'],'Employee',['pn'=>trim($r['first_name'].' '.$r['last_name']),'pno'=>$r['employee_no']??'','dx'=>lcut(($r['position']??'(no position)').' · age '.$age.' · '.($g==='F'?'F':'M')),
        'src'=>'HR module › employee #'.$r['id']]);
    $stfCols=['m'=>0,'f'=>1,'a1'=>2,'a2'=>3,'a3'=>4,'a4'=>5,'a5'=>6,'a6'=>7,'rw'=>8,'fo'=>9];
    foreach([$g==='F'?'f':'m',$ak,$nk] as $stfK) lg('staffing',lg_cell('hmis-staff-tbody',$cat-1,$stfCols[$stfK]),$erk);
}
$data['staffing']=$staffCounts;

// ── XIX. LABORATORY ──────────────────────────────────────────────────────────
// Pull from medical_orders / lab_test_parameters where available
// Checks lab_test_parameters for positive/negative configuration,
// evaluates structured/unstructured results, and shows completed exams for quantitative tests.
$lab = [];

// 1. Fetch all parameters defined in lab_test_parameters with service names
$stmtParams = $pdo->query("SELECT sc.id as service_id, LOWER(sc.procedure_name) as procedure_name, p.test_name, p.param_type, p.options, p.normal_value FROM service_catalog sc JOIN lab_test_parameters p ON p.service_id = sc.id");
$allLabParams = $stmtParams ? $stmtParams->fetchAll(PDO::FETCH_ASSOC) : [];

$checkParamHasPosNeg = function(array $keywords) use ($allLabParams): bool {
    foreach ($allLabParams as $p) {
        $pname = $p['procedure_name'] ?? '';
        foreach ($keywords as $kw) {
            if (str_contains($pname, strtolower($kw))) {
                $ptype = $p['param_type'] ?? '';
                $opts = strtolower($p['options'] ?? '');
                if ($ptype === 'pos_neg' || str_contains($opts, 'positive') || str_contains($opts, 'negative') || str_contains($opts, 'reactive') || str_contains($opts, 'non-reactive')) {
                    return true;
                }
            }
        }
    }
    return false;
};

// 2. Fetch completed lab orders in the period
$stmtOrders = $pdo->prepare("SELECT mo.id, mo.description, mo.result, mo.status, mo.patient_id, v.visit_no,
    CONCAT_WS(' ',p.first_name,p.last_name) AS pname, p.patient_no,
    COALESCE((SELECT CONCAT_WS(' ',u.first_name,u.last_name) FROM users u WHERE u.id=mo.ordered_by), NULLIF(v.doctor_name,'')) AS doctor,
    v.visit_date, TIMESTAMPDIFF(YEAR, p.date_of_birth, v.visit_date) as age, p.gender
    FROM medical_orders mo
    JOIN visits v ON v.id = mo.visit_id
    LEFT JOIN patients p ON p.id = mo.patient_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
      AND mo.order_type = 'lab'
      AND LOWER(mo.description) NOT LIKE '%ambulance%'
      AND LOWER(mo.description) NOT LIKE '%consultation%'
      AND (mo.status = 'completed' OR (mo.result IS NOT NULL AND TRIM(mo.result) != '' AND mo.result NOT LIKE 'Sample collected%'))");
$stmtOrders->execute([$from, $to]);
$labOrders = $stmtOrders->fetchAll(PDO::FETCH_ASSOC);

$evalOrder = function(array $order): array {
    $raw = trim((string)($order['result'] ?? ''));
    $res = ['status' => 'neutral', 'species' => null, 'parasites' => [], 'dip' => false];
    if ($raw === '') return $res;
    
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        foreach ($decoded as $param) {
            $tname = strtolower((string)($param['test_name'] ?? ''));
            $val = trim((string)($param['value'] ?? ''));
            $ptype = (string)($param['param_type'] ?? '');
            if ($val === '') continue;
            $lval = strtolower($val);
            
            if (str_contains($tname, 'diplococcus') || str_contains($lval, 'diplococcus')) {
                if ($lval === 'positive' || str_contains($lval, 'pos') || $lval === '+') $res['dip'] = true;
            }
            if ($ptype === 'text' && str_contains($tname, 'gram stain')) {
                if (preg_match('/(positive|positif|pos)|\+/', $lval)) $res['status'] = 'pos';
                elseif (preg_match('/(negative|négatif|neg)/u', $lval) && $res['status'] !== 'pos') $res['status'] = 'neg';
            }
            if ($ptype === 'pos_neg') {
                if (in_array($lval, ['positive','pos','reactive','réactif','+','positif'])) $res['status'] = 'pos';
                elseif (in_array($lval, ['negative','neg','non-reactive','non-réactif','-','négatif'])) {
                    if ($res['status'] !== 'pos') $res['status'] = 'neg';
                }
            }
            if (str_contains($lval, 'falciparum')) { $res['species'] = 'pf'; $res['status'] = 'pos'; }
            elseif (str_contains($lval, 'malariae') || (str_contains($lval, 'malaria') && !str_contains($lval, 'rapid') && !str_contains($lval, 'test'))) { $res['species'] = 'pm'; $res['status'] = 'pos'; }
            elseif (str_contains($lval, 'vivax')) { $res['species'] = 'pv'; $res['status'] = 'pos'; }
            elseif (str_contains($lval, 'knowlesi')) { $res['species'] = 'pk'; $res['status'] = 'pos'; }
            elseif (str_contains($lval, 'plasmodium')) { $res['status'] = 'pos'; }
            
            if (str_contains($lval, 'ascaris')) { $res['parasites'][] = 'ascaris'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'trichur') || str_contains($lval, 'tricocephale')) { $res['parasites'][] = 'trichuris'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'ankylostoma') || str_contains($lval, 'hookworm')) { $res['parasites'][] = 'ankylostoma'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'schisto')) { $res['parasites'][] = 'schisto'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'taenia')) { $res['parasites'][] = 'taenia'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'entamoeba') || str_contains($lval, 'amoeba')) { $res['parasites'][] = 'entamoeba'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'giardia')) { $res['parasites'][] = 'giardia'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'enterobius') || str_contains($lval, 'oxyure')) { $res['parasites'][] = 'enterobius'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'strongyloid') || str_contains($lval, 'anguillule')) { $res['parasites'][] = 'strongyloides'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'trichomonas')) { $res['parasites'][] = 'trichomonas'; $res['status'] = 'pos'; }
            if (str_contains($lval, 'levure') || str_contains($lval, 'kyste') || str_contains($lval, 'parasit')) {
                if (empty($res['parasites'])) $res['parasites'][] = 'other_stool';
                $res['status'] = 'pos';
            }
            if (in_array($lval, ['ras', 'no sample', 'nil', 'rien à signaler', 'rien a signaler'])) {
                if ($res['status'] !== 'pos') $res['status'] = 'neg';
            }
            if (in_array($lval, ['positive', 'positif', 'reactive', 'pos'])) $res['status'] = 'pos';
            elseif (in_array($lval, ['negative', 'négatif', 'non-reactive', 'neg'])) {
                if ($res['status'] !== 'pos') $res['status'] = 'neg';
            }
        }
        // The lab's own "Overall result" (Positive / Negative) decides over what the findings' words suggest
        foreach ($decoded as $param) {
            if (($param['test_name'] ?? '') !== 'Overall result') continue;
            $ov = ['Positive' => 'pos', 'Negative' => 'neg'][$param['value'] ?? ''] ?? null;
            if ($ov) $res['status'] = $ov;
        }
    } else {
        $lres = strtolower($raw);
        if (str_contains($lres, 'diplococcus') && (str_contains($lres, 'pos') || str_contains($lres, '+'))) $res['dip'] = true;
        if (str_contains($lres, 'falciparum')) { $res['species'] = 'pf'; $res['status'] = 'pos'; }
        elseif (str_contains($lres, 'malariae') || (str_contains($lres, 'malaria') && !str_contains($lres, 'rapid'))) { $res['species'] = 'pm'; $res['status'] = 'pos'; }
        elseif (str_contains($lres, 'vivax')) { $res['species'] = 'pv'; $res['status'] = 'pos'; }
        elseif (str_contains($lres, 'knowlesi')) { $res['species'] = 'pk'; $res['status'] = 'pos'; }
        elseif (str_contains($lres, 'plasmodium')) { $res['status'] = 'pos'; }
        
        if (str_contains($lres, 'ascaris')) { $res['parasites'][] = 'ascaris'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'trichur') || str_contains($lres, 'tricocephale')) { $res['parasites'][] = 'trichuris'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'ankylostoma') || str_contains($lres, 'hookworm')) { $res['parasites'][] = 'ankylostoma'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'schisto')) { $res['parasites'][] = 'schisto'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'taenia')) { $res['parasites'][] = 'taenia'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'entamoeba')) { $res['parasites'][] = 'entamoeba'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'giardia')) { $res['parasites'][] = 'giardia'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'enterobius') || str_contains($lres, 'oxyure')) { $res['parasites'][] = 'enterobius'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'strongyloid')) { $res['parasites'][] = 'strongyloides'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'trichomonas')) { $res['parasites'][] = 'trichomonas'; $res['status'] = 'pos'; }
        if (str_contains($lres, 'levure') || str_contains($lres, 'kyste')) {
            if (empty($res['parasites'])) $res['parasites'][] = 'other_stool';
            $res['status'] = 'pos';
        }
        if (preg_match('/\b(positive|positif|reactive|réactif|\+)\b/i', $lres)) $res['status'] = 'pos';
        elseif (preg_match('/\b(negative|négatif|non-reactive|non-réactif|ras|nil|normal|-)\b/i', $lres)) {
            if ($res['status'] !== 'pos') $res['status'] = 'neg';
        }
    }
    return $res;
};

// Evaluate each order
foreach ($labOrders as &$o) {
    $o['eval'] = $evalOrder($o);
}
unset($o);

$matchKeywords = function(string $desc, array $kws): bool {
    $ld = strtolower($desc);
    foreach ($kws as $k) {
        if (str_contains($ld, strtolower($k))) return true;
    }
    return false;
};

$assigned = [];
$assignOrder = function($oid) use (&$assigned){ $assigned[$oid] = true; };

$summarizeOrders = function(array $orders, array $keywords, bool $defaultHasPN = true, ?string $px = null) use ($checkParamHasPosNeg): array {
    $pos = 0; $neg = 0; $u5 = 0; $p5 = 0; $tot = 0;
    foreach ($orders as $o) {
        $tot++;
        $st = $o['eval']['status'] ?? 'neutral';
        $age = $o['age'] !== null ? (int)$o['age'] : 99;
        if ($st === 'pos') $pos++;
        elseif ($st === 'neg') $neg++;
        if ($age < 5) $u5++; else $p5++;
        if ($px !== null) {
            $lrk = recLab($o);
            lg('lab', "hv-lab-$px-tot", $lrk);
            if ($st === 'pos') lg('lab', "hv-lab-$px-pos", $lrk);
            elseif ($st === 'neg') lg('lab', "hv-lab-$px-neg", $lrk);
            lg('lab', "hv-lab-$px-" . ($age < 5 ? 'u5' : '5p'), $lrk);
        }
    }
    $hasPNParam = $checkParamHasPosNeg($keywords);
    // Do not infer a positive/negative test just because a numeric result was
    // parsed as "negative" (e.g. a normal FBC). Only the configured parameter
    // type or the explicit default decides whether Pos/Neg columns apply.
    $hasPosNeg = $hasPNParam || $defaultHasPN;
    return [
        'pos' => $pos,
        'neg' => $neg,
        'tot' => $tot,
        'completed' => $tot,
        'u5'  => $u5,
        'p5'  => $p5,
        'has_pos_neg' => $hasPosNeg
    ];
};

// 1. Blood Smears
$bsKeywords = ['blood smear','malaria smear','plasmodium','thick film','thin smear','goutte epaisse'];
$bsOrders = array_filter($labOrders, fn($o) => $matchKeywords($o['description'], $bsKeywords));
foreach ($bsOrders as $o) $assignOrder($o['id']);
$bs = $summarizeOrders($bsOrders, $bsKeywords, true, 'bs');
$lab['bs_pos'] = $bs['pos'];
$lab['bs_neg'] = $bs['neg'];
$lab['bs_u5']  = $bs['u5'];
$lab['bs_5p']  = $bs['p5'];
$lab['bs_tot'] = $bs['tot'];
$lab['bs_has_pos_neg'] = true;

// Subspecies
$speciesCounts = [
    'pf' => ['pos' => 0, 'neg' => 0, 'tot' => 0],
    'pm' => ['pos' => 0, 'neg' => 0, 'tot' => 0],
    'pv' => ['pos' => 0, 'neg' => 0, 'tot' => 0],
    'pk' => ['pos' => 0, 'neg' => 0, 'tot' => 0]
];
foreach ($bsOrders as $o) {
    $sp = $o['eval']['species'] ?? null;
    if ($sp && isset($speciesCounts[$sp])) {
        $speciesCounts[$sp]['pos']++;
        $speciesCounts[$sp]['tot']++;
        $lrk = recLab($o);
        lg('lab', "hv-lab-$sp-pos", $lrk); lg('lab', "hv-lab-$sp-tot", $lrk);
    }
}
foreach (['pf','pm','pv','pk'] as $sk) {
    $lab[$sk.'_pos'] = $speciesCounts[$sk]['pos'];
    $lab[$sk.'_neg'] = $speciesCounts[$sk]['neg'];
    $lab[$sk.'_tot'] = $speciesCounts[$sk]['tot'];
    $lab[$sk.'_has_pos_neg'] = true;
}

// 2. RDT
$rdtKeywords = ['rapid diagnostic','rdt','rdts','malaria rapid','hrp2'];
$rdtOrders = array_filter($labOrders, fn($o) => $matchKeywords($o['description'], $rdtKeywords));
foreach ($rdtOrders as $o) $assignOrder($o['id']);
$rdt = $summarizeOrders($rdtOrders, $rdtKeywords, true, 'rdt');
$lab['rdt_pos'] = $rdt['pos'];
$lab['rdt_neg'] = $rdt['neg'];
$lab['rdt_u5']  = $rdt['u5'];
$lab['rdt_5p']  = $rdt['p5'];
$lab['rdt_tot'] = $rdt['tot'];
$lab['rdt_has_pos_neg'] = true;

// 3. Stools
$stoolKeywords = ['stool','selle','coprologie'];
$stoolOrders = array_filter($labOrders, fn($o) => $matchKeywords($o['description'], $stoolKeywords) && !$matchKeywords($o['description'], ['serology','antigen','pylori']));
foreach ($stoolOrders as $o) $assignOrder($o['id']);
$st = $summarizeOrders($stoolOrders, $stoolKeywords, true, 'st');
$lab['st_pos'] = $st['pos'];
$lab['st_neg'] = $st['neg'];
$lab['st_u5']  = $st['u5'];
$lab['st_5p']  = $st['p5'];
$lab['st_tot'] = $st['tot'];
$lab['st_has_pos_neg'] = true;

// Stool parasites by age group (0-4, 5-15, 16+)
$stoolParasites = [
    'ascaris'      => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'trichuris'    => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'ankylostoma'  => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'schisto'      => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'taenia'       => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'entamoeba'    => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'giardia'      => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'enterobius'   => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'strongyloides'=> ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'trichomonas'  => ['a1'=>0, 'a2'=>0, 'a3'=>0],
    'other_stool'  => ['a1'=>0, 'a2'=>0, 'a3'=>0],
];
foreach ($stoolOrders as $o) {
    $age = $o['age'] !== null ? (int)$o['age'] : 99;
    $ag = $age <= 4 ? 'a1' : ($age <= 15 ? 'a2' : 'a3');
    foreach ($o['eval']['parasites'] as $pk) {
        if (isset($stoolParasites[$pk])) {
            $stoolParasites[$pk][$ag]++;
            $lrk = recLab($o);
            $spRow = array_search($pk, array_keys($stoolParasites));
            lg('lab', lg_cell('hmis-stool-tbody', $spRow, (int)substr($ag, 1) - 1), $lrk);
            lg('lab', lg_cell('hmis-stool-tbody', $spRow, 3), $lrk);
        }
    }
}
$lab['stool_parasites'] = $stoolParasites;

// 4. Urine
$urineMap = [
    // Urine only: a blood sugar ("GLYCEMIA (RANDOM BLOOD SUGAR)") or a serum ALBUMIN is not a urine test
    '41' => ['keywords' => ['urine glucose','glucose urine','urine sugar','glucosur','glucosir','dipstick glucose'], 'defaultPN' => true],
    '42' => ['keywords' => ['albuminur','proteinur','protein urine','urine protein','urine albumin','dipstick albumin','albumine urin'], 'defaultPN' => true],
    '43' => ['keywords' => ['pregnancy test','urine preg','test de grossesse'], 'defaultPN' => true],
];
foreach ($urineMap as $k => $cfg) {
    $kws = $cfg['keywords'];
    $uOrders = array_filter($labOrders, function($o) use ($kws, $k, $matchKeywords) {
        if ($k === '43' && $matchKeywords($o['description'], ['blood','serum'])) return false;
        return $matchKeywords($o['description'], $kws);
    });
    foreach ($uOrders as $o) $assignOrder($o['id']);
    $lab['u'.$k] = $summarizeOrders($uOrders, $kws, $cfg['defaultPN'], 'u'.$k);
}

// 5. Bacteriology
// One test name can cover both sexes ("Cervical/vaginal/urethral swab"): a woman's swab is vaginal/cervical, a man's urethral.
// Without "stain"/"gram" it is the fresh (direct) exam, with it the Gram stain.
$swabSite = function(array $o) use ($matchKeywords): ?string {
    $d = $o['description'];
    $vag = $matchKeywords($d, ['vaginal','cervical','fv']); $ure = $matchKeywords($d, ['urethral','uretral','urétral','uretre','fu']);
    if ($vag && $ure) return strtoupper(substr((string)($o['gender'] ?? ''), 0, 1)) === 'M' ? 'ure' : 'vag';
    return $vag ? 'vag' : ($ure ? 'ure' : null);
};
$isGram  = fn($d) => $matchKeywords($d, ['gram','stain','coloration']);
$isFresh = fn($d) => $matchKeywords($d, ['fresh','frais','direct','swab','prélèvement','prelevement']) && !$isGram($d);
$bactMap = [
    'b51af' => fn($o) => $swabSite($o) === 'vag' && $isFresh($o['description']),
    'b51ag' => fn($o) => $swabSite($o) === 'vag' && $isGram($o['description']),
    'b52af' => fn($o) => $swabSite($o) === 'ure' && $isFresh($o['description']),
    'b52ag' => fn($o) => $swabSite($o) === 'ure' && $isGram($o['description']),
    'b53af' => fn($o) => $matchKeywords($o['description'], ['urine','urinalysis']) && $matchKeywords($o['description'], ['fresh','frais','sediment','urine sed','microscop']),
    'b53ag' => fn($o) => $matchKeywords($o['description'], ['urine','ecbu']) && $matchKeywords($o['description'], ['gram','culture']),
];
foreach ($bactMap as $bk => $fn) {
    $bOrders = array_filter($labOrders, fn($o) => $fn($o));
    foreach ($bOrders as $o) $assignOrder($o['id']);
    $s = $summarizeOrders($bOrders, ['gram stain', 'swab'], true, $bk);
    $s['dip'] = count(array_filter($bOrders, fn($o) => !empty($o['eval']['dip'])));
    foreach ($bOrders as $o) if (!empty($o['eval']['dip'])) lg('lab', "hv-lab-$bk-dip", recLab($o));
    $lab[$bk] = $s;
}

// 6. Blood
$bloodMap = [
    'b61'  => ['keywords' => ['rpr','vdrl','syphilis','tpha'], 'defaultPN' => true],
    'b62'  => ['keywords' => ['hiv','vih'], 'defaultPN' => true],
    'b63'  => ['keywords' => ['esr','sedimentation rate','vitesse de s'], 'defaultPN' => false],
    'b64'  => ['keywords' => ['full blood','fbc','nfs','cbc','hemogramme'], 'defaultPN' => false],
    'b65'  => ['keywords' => ['alat','gpt','alanine','sgpt'], 'defaultPN' => false],
    'b66'  => ['keywords' => ['creatinin','créatinin'], 'defaultPN' => false], // not CREATINE PHOSPHO KINASE (CPK)
    'b67'  => ['keywords' => ['blood glucose','glucose gen','glycemia','glycémie','glycemie','blood sugar','glucose tolerance','hyperglycemie provoquee'], 'defaultPN' => false],
    'b68'  => ['keywords' => ['amylase'], 'defaultPN' => false],
    'b69'  => ['keywords' => ['cd4'], 'defaultPN' => false],
    'b610' => ['keywords' => ['pregnancy test blood','serum pregnancy','bhcg','beta hcg','b-hcg','β-hcg'], 'defaultPN' => true],
    'b611' => ['keywords' => ['crag','cryptococ'], 'defaultPN' => true],
    // Hepatitis screening tests only: an immunity test (anti-HBs) or a viral load of a known patient is not a screening
    'b612' => ['keywords' => ['hbv','hepatitis b','hepatite b','hbs','aghbs'], 'defaultPN' => true, 'not' => ['anti-hbs','surface antibody','viral load','dna','anti-hbe','hbe ']],
    'b613' => ['keywords' => ['hcv','hepatitis c','hepatite c','anti-hcv'], 'defaultPN' => true, 'not' => ['viral load','rna']],
];
foreach ($bloodMap as $k => $cfg) {
    $kws = $cfg['keywords']; $not = $cfg['not'] ?? [];
    $bOrders = array_filter($labOrders, fn($o) => $matchKeywords($o['description'], $kws) && !($not && $matchKeywords($o['description'], $not)));
    foreach ($bOrders as $o) $assignOrder($o['id']);
    $lab[$k] = $summarizeOrders($bOrders, $kws, $cfg['defaultPN'], $k);
}

// 7. CSF
$csfKeywords = ['csf','cerebrospinal','lcr'];
$csfOrders = array_filter($labOrders, fn($o) => $matchKeywords($o['description'], $csfKeywords));
foreach ($csfOrders as $o) $assignOrder($o['id']);
$lab['csf'] = $summarizeOrders($csfOrders, $csfKeywords, false, 'csf');

// 8. Other Lab tests
$othOrders = array_filter($labOrders, fn($o) => empty($assigned[$o['id']]));
$othSummary = $summarizeOrders($othOrders, ['other'], false, 'oth');
$lab['oth'] = $othSummary;

// Grand totals
$grandPos = 0; $grandNeg = 0; $grandTot = count($labOrders);
foreach ($labOrders as $o) {
    $st = $o['eval']['status'] ?? 'neutral';
    $lrk = recLab($o);
    lg('lab', 'hv-lab-grand-tot', $lrk);
    if ($st === 'pos') { $grandPos++; lg('lab', 'hv-lab-grand-pos', $lrk); }
    elseif ($st === 'neg') { $grandNeg++; lg('lab', 'hv-lab-grand-neg', $lrk); }
}
$lab['grand_pos'] = $grandPos;
$lab['grand_neg'] = $grandNeg;
$lab['grand_tot'] = $grandTot;
$data['lab'] = $lab;

// ── IX. SURGERY ───────────────────────────────────────────────────────────────
$surgery=[];

// Map category_index => keywords to match in surgeries.procedure_name or consultations.diagnosis
$surgMap=[
  'general_0'=>['appendicectomy','appendectomy'],
  'general_1'=>['hernioraphy','herniorrhaphy','herniorraphy'],
  'general_2'=>['laparotomy'],
  'general_3'=>['thyroidectomy'],
  'general_4'=>['adenomectomy'],
  'general_5'=>['breast surgery','mastectomy'],
  'general_6'=>['hydrocele'],
  'general_7'=>['testis torsion','testicular torsion'],
  'general_8'=>['hemorrhoidectomy','haemorrhoidectomy','hemorrohoidectomy'],
  'general_9'=>['tissue debridement'],
  'general_10'=>['skin graft'],
  'general_11'=>['hernia repair'],
  'general_12'=>['ascariasis'],
  'gyneco_0'=>['caesarean','cesarean','c-section'],
  'gyneco_1'=>['dilatation','curettage','d&c','d and c'],
  'gyneco_2'=>['gynecological hysterectomy'],
  'gyneco_3'=>['obstetrical hysterectomy'],
  'gyneco_4'=>['uterine rupture'],
  'gyneco_5'=>['ectopic pregnancy','laparotomy ectopic'],
  'gyneco_6'=>['uterine repair'],
  'gyneco_7'=>['myomectomy'],
  'gyneco_8'=>['vesico vaginal fistula','vesicovaginal'],
  'gyneco_9'=>['recto vaginal fistula','rectovaginal'],
  'gyneco_10'=>['ureteric vaginal fistula'],
  'gyneco_11'=>['tubal ligation'],
  'gyneco_12'=>['vasectomy'],
  'gyneco_13'=>['episiotomy'],
  'gyneco_14'=>['other gyneco','other obstetric'],
  'ortho_0'=>['amputation'],
  'ortho_1'=>['open fracture','external fixation'],
  'ortho_2'=>['clubfoot'],
  'ortho_3'=>['closed fracture','closed treatment'],
  'ortho_4'=>['joint dislocation'],
  'ortho_5'=>['osteomyelitis','septic arthritis'],
  'ortho_6'=>['orthopedic other','orthopaedic other'],
  'ophtha_0'=>['glaucoma'],
  'ophtha_1'=>['trachoma'],
  'ophtha_2'=>['cataract'],
  'ophtha_3'=>['eye trauma'],
  'ophtha_4'=>['ophthalmological other','eye surgery other'],
  'ophtha_5'=>['cornea transplant'],
  'ophtha_6'=>['pterygium'],
  'plastic_0'=>['cleft palate','cleft lip','bec de lievre'],
  'plastic_1'=>['other plastic'],
  'other_0'=>['neonatal abdominal'],
  'other_1'=>['colostomy','imperforate anus'],
  'other_2'=>['cystostomy'],
  'other_3'=>['chest tube'],
  'other_4'=>['tracheostomy','cricothyroidotomy'],
  'other_5'=>['circumcision','circoncision','posthectomy'],
  'other_6'=>['suturing wound','wound suture','suture of wound','suture','suturing'],
  'other_7'=>['wound debridement','debridement of necrotizing','debridement and/or'],
  'other_8'=>['incision and drainage','incision and dranage','abscess drainage','abcess drainage'],
];

// Try surgeries table first, fall back to consultations diagnosis
$hasSurgTable=false;
try{$pdo->query("SELECT 1 FROM surgeries LIMIT 1");$hasSurgTable=true;}catch(Exception $e){}

// Operations of the month whose name matches any keyword (one row per operation, with patient / surgeon / visit):
// theatre bookings (surgeries, not cancelled or postponed) and procedures done on the ward / in minor surgery (Procedures page).
$sgq=function(array $kws, string $extra='', array $extraP=[]) use ($pdo,$from,$to): array {
    $likes=implode(' OR ',array_fill(0,count($kws),"LOWER(s.procedure_name) LIKE ?"));
    $kp=array_map(fn($k)=>"%$k%",$kws);
    $st=$pdo->prepare("SELECT s.id, s.patient_id, s.visit_id, s.procedure_name, s.surgeon_name, s.scheduled_date, s.status, v.visit_no, ".L_PAT."
        FROM surgeries s LEFT JOIN patients p ON p.id=s.patient_id LEFT JOIN visits v ON v.id=s.visit_id
        WHERE s.scheduled_date >= ? AND s.scheduled_date < DATE_ADD(?, INTERVAL 1 DAY) AND COALESCE(s.status,'') NOT IN ('cancelled','postponed') AND ($likes) $extra ORDER BY s.id");
    $st->execute(array_merge([$from,$to],$kp,$extraP));
    $rows=$st->fetchAll(PDO::FETCH_ASSOC);
    if($extra==='') {
        $lk=str_replace('s.procedure_name','mo.description',$likes);
        $st=$pdo->prepare("SELECT mo.id, mo.patient_id, mo.visit_id, mo.description AS procedure_name, mo.status, mo.ordered_at AS scheduled_date, v.visit_no, 'proc' AS kind,
                (SELECT CONCAT_WS(' ',u.first_name,u.last_name) FROM users u WHERE u.id=mo.ordered_by) AS surgeon_name, ".L_PAT."
            FROM medical_orders mo JOIN visits v ON v.id=mo.visit_id LEFT JOIN patients p ON p.id=mo.patient_id
            WHERE mo.order_type='procedure' AND v.status<>'cancelled' AND mo.ordered_at >= ? AND mo.ordered_at < DATE_ADD(?, INTERVAL 1 DAY) AND ($lk) ORDER BY mo.id");
        $st->execute(array_merge([$from,$to],$kp));
        $rows=array_merge($rows,$st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $rows;
};
// Consultations of the month whose diagnosis matches any keyword
$dxq=function(array $kws, string $extra='') use ($pdo,$from,$to): array {
    $likes=implode(' OR ',array_fill(0,count($kws),"LOWER(c.diagnosis) LIKE ?"));
    return cq($pdo,$from,$to,"($likes) $extra",array_map(fn($k)=>"%$k%",$kws));
};

// Row of each procedure in the page table: every group has a header row, then its items
$surgGroupSize=['general'=>13,'gyneco'=>15,'ortho'=>7,'ophtha'=>7,'plastic'=>2,'other'=>9];
$surgOffset=[]; $surgAcc=0;
foreach($surgGroupSize as $gcat=>$gsz){ $surgOffset[$gcat]=$surgAcc+1; $surgAcc+=$gsz+1; } // +1 = header row
$surgTotRow=$surgAcc;

$surgTotalRows=[]; $surgInfRows=[];
foreach($surgMap as $key=>$kws){
    [$gcat,$gidx]=explode('_',$key);
    $srow=$surgOffset[$gcat]+(int)$gidx;
    $total=0; $infect=0;
    if($hasSurgTable){
        $rows=$sgq($kws);
        $total=count($rows);
        foreach($rows as $r){ $rk=recSurg($r); lg('surgery',lg_cell('hmis-surgery-tbody',$srow,0),$rk); $surgTotalRows[]=$rk; }
        // Post-surgical infection: look for follow-up diagnosis
        $inf=$dxq($kws,"AND LOWER(c.diagnosis) LIKE '%infection%'");
        $infect=count($inf);
        foreach($inf as $r){ $rk=recC($r); lg('surgery',lg_cell('hmis-surgery-tbody',$srow,1),$rk); $surgInfRows[]=$rk; }
    } else {
        // Fall back to consultations
        $rows=$dxq($kws);
        $total=count($rows);
        foreach($rows as $r){ $rk=recC($r); lg('surgery',lg_cell('hmis-surgery-tbody',$srow,0),$rk); $surgTotalRows[]=$rk; }
    }
    $surgery[$key]=['total'=>$total,'infection'=>$infect];
}

// Totals
$majorKws=['caesarean','laparotomy','hysterectomy','thyroidectomy','mastectomy','appendicectomy','amputation','cataract','hernia repair'];
$minorKws=['circumcision','circoncision','suture','suturing','wound debridement','incision and drainage','incision and dranage','abcess drainage','abscess drainage','episiotomy','wound'];
$surgBig=function(array $kws, int $srow) use ($hasSurgTable,$sgq,$dxq): int {
    $rows=$hasSurgTable ? $sgq($kws) : $dxq($kws);
    foreach($rows as $r) lg('surgery',lg_cell('hmis-surgery-tbody',$srow,0),$hasSurgTable?recSurg($r):recC($r));
    return count($rows);
};
$major=$surgBig($majorKws,$surgTotRow+1);
$minor=$surgBig($minorKws,$surgTotRow+2);
$totalAll=array_sum(array_column($surgery,'total'));
$infectAll=array_sum(array_column($surgery,'infection'));
foreach($surgTotalRows as $rk) lg('surgery',lg_cell('hmis-surgery-tbody',$surgTotRow,0),$rk);
foreach($surgInfRows as $rk)   lg('surgery',lg_cell('hmis-surgery-tbody',$surgTotRow,1),$rk);
$surgery['totals']=['total'=>$totalAll,'infection'=>$infectAll,'major'=>$major,'minor'=>$minor];

// Anesthesia
$anesMap=['general'=>['general anesthesia','general anaesthesia'],'regional'=>['regional anesthesia','spinal','epidural'],'local'=>['local anesthesia','local anaesthesia']];
$surgery['anesthesia']=[]; $typedAnesVisits=[];
foreach($anesMap as $ak=>$akws){
    $anes=0;
    if($hasSurgTable){
        $alk=['general'=>['%general%'],'regional'=>['%regional%','%spinal%','%epidural%'],'local'=>['%local%']][$ak];
        $st=$pdo->prepare("SELECT s.id, s.patient_id, s.visit_id, s.procedure_name, s.surgeon_name, s.scheduled_date, s.status, v.visit_no, ".L_PAT."
            FROM surgeries s LEFT JOIN patients p ON p.id=s.patient_id LEFT JOIN visits v ON v.id=s.visit_id
            WHERE s.scheduled_date >= ? AND s.scheduled_date < DATE_ADD(?, INTERVAL 1 DAY) AND (".implode(' OR ',array_fill(0,count($alk),'LOWER(s.anesthesia_type) LIKE ?')).") ORDER BY s.id");
        $st->execute(array_merge([$from,$to],$alk));
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r){ lg('surgery','hv-anes-'.$ak,recSurg($r)); $anes++; $typedAnesVisits[(int)$r['visit_id']]=true; }
    }
    // consultations whose diagnosis mentions the anesthesia, for surgeries that have no anesthesia type recorded
    foreach($dxq($akws) as $r){ if(isset($typedAnesVisits[(int)$r['visit_id']])) continue; lg('surgery','hv-anes-'.$ak,recC($r)); $anes++; }
    $surgery['anesthesia'][$ak]=$anes;
}

// Waiting list from surgeries table if available
$surgery['waiting_list']=['u1m_major'=>0,'u1m_minor'=>0,'o1m_major'=>0,'o1m_minor'=>0,'o3m_done'=>0];
if($hasSurgTable){
    $wl=$pdo->prepare("SELECT s.id, s.patient_id, s.visit_id, s.procedure_name, s.surgeon_name, s.scheduled_date, s.status, v.visit_no, ".L_PAT.",
            DATEDIFF(NOW(),s.created_at) AS age_days, DATEDIFF(s.scheduled_date,s.created_at) AS lead_days
        FROM surgeries s LEFT JOIN patients p ON p.id=s.patient_id LEFT JOIN visits v ON v.id=s.visit_id WHERE s.status='scheduled' ORDER BY s.id");
    $wl->execute();
    $wlc=['u1m_major'=>0,'o1m_major'=>0,'o3m_done'=>0];
    foreach($wl->fetchAll(PDO::FETCH_ASSOC) as $r){
        $rk=recSurg($r);
        if((int)$r['age_days']<30){ $wlc['u1m_major']++; lg('surgery','hv-wl-u1m-major',$rk); lg('surgery','hv-wl-u1m-tot',$rk); }
        if((int)$r['age_days']>=30){ $wlc['o1m_major']++; lg('surgery','hv-wl-o1m-major',$rk); lg('surgery','hv-wl-o1m-tot',$rk); }
        if((int)$r['lead_days']>90 && ldate($r['scheduled_date'])>=$from && ldate($r['scheduled_date'])<=$to){ $wlc['o3m_done']++; lg('surgery','hv-wl-o3m-done',$rk); }
    }
    $surgery['waiting_list']=['u1m_major'=>$wlc['u1m_major'],'u1m_minor'=>0,'o1m_major'=>$wlc['o1m_major'],'o1m_minor'=>0,'o3m_done'=>$wlc['o3m_done']];
}
$data['surgery']=$surgery;

// ── XII. OBSTETRICAL COMPLICATIONS ───────────────────────────────────────────
$obsMap = [
    ['abortion','avortement'],
    ['spontaneous abortion','fausse couche'],
    ['complication.*abortion','avortement compliqué','O04','O03'],
    ['threatened abortion','menace.*avortement'],
    ['ectopic pregnancy','grossesse ectopique','O00'],
    ['antepartum hemorrhage','hémorragie prénatale','O46'],
    ['post.*partum hemorrhage','hémorragie post.*partum','O72'],
    ['post.*cesarean hemorrhage','hémorragie post.*cesarienne'],
    ['eclampsia','eclampsie','O15'],
    ['severe pre.*eclampsia','pre.*eclampsie sévère','O14'],
    ['post.*section infection onsite','infection post.*cesarienne','O85'],
    ['post.*section infection.*peritonitis','peritonite post'],
    ['postpartum infection','infection puerpérale','O86'],
    ['obstructed labor','travail prolongé','O66'],
    ['uterine rupture','rupture utérine','S37'],
    ['amniotic embolism','embolie amniotique'],
    ['anesthesia complication','complication.*anesthésie'],
    ['gestational trophoblastic','trophoblastique','GTN'],
    ['hyperemesis','hyperémèse'],
    ['intrauterine fetal death','IUFD','mort foetale'],
    ['deep vein thrombosis','DVT','thrombose veineuse'],
    ['obstetrical fistula','fistule obstétricale'],
    ['other direct obstetric','autre complication directe','O75'],
    ['severe anemia','anémie sévère','O99'],
    ['HIV.*opportunistic','VIH.*opportuniste','O98'],
    ['pulmonary embolism','embolie pulmonaire'],
    ['pneumonia.*pregnancy','pneumonie.*grossesse'],
    ['asthma.*pregnancy','asthme.*grossesse'],
    ['diabetes.*pregnancy','diabète.*grossesse'],
    ['chronic kidney','insuffisance rénale chronique','CKD'],
    ['puerperal psychosis','psychose puerpérale','dépression post'],
    ['epilepsia','épilepsie.*grossesse'],
    ['cellulitis','cellulite'],
    ['ileus paralytic','iléus paralytique'],
    ['severe malnutrition','malnutrition sévère'],
    ['urinary tract infection','infection urinaire','~\\buti\\b'],
    ['obstetrical cancer','cancer obstétrical'],
    ['other indirect obstetric','autre complication indirecte'],
];

// Diagnosis text + ICD code, so code keywords (O04, O72…) match too
$diagHay="LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code))";
// Died = consultation outcome deceased, or ward discharge status deceased for that visit
$diedSql="(c.outcome='deceased' OR EXISTS (SELECT 1 FROM bed_assignments ba WHERE ba.visit_id=v.id AND $dsDead))";
$obsCases=[];
foreach($obsMap as $oi=>$kws){
    [$cond,$kp]=kwSql($diagHay,$kws);
    // OPD new cases
    $opd=lgc('obs',lg_cell('hmis-obs-tbody',$oi,0),cq($pdo,$from,$to,"v.visit_type IN ('outpatient','follow_up','opd','consultation','') AND $cond",$kp));
    // Hospitalized (one per consultation, even with several bed assignments)
    $hosp=lgc('obs',lg_cell('hmis-obs-tbody',$oi,1),cq($pdo,$from,$to,$cond,$kp,'JOIN bed_assignments ba ON ba.visit_id=v.id'));
    // Deaths
    $deaths=lgc('obs',lg_cell('hmis-obs-tbody',$oi,2),cq($pdo,$from,$to,"$diedSql AND $cond",$kp));
    $obsCases[]=['opd'=>$opd,'hosp'=>$hosp,'deaths'=>$deaths];
}
// B. EONC
$eoncMap=[
    ['antibiotic','IV.*antibiotic','IM.*antibiotic','antibiotique intraveineuse'],
    ['uterotonic','oxytocin','misoprostol','utérotonique'],
    ['manual removal.*placenta','délivrance manuelle'],
    ['post.*abortion care','manual vacuum aspiration','aspiration manuelle','MVA'],
    ['vacuum extraction','ventouse','forceps'],
    ['magnesium sulfate','sulfate de magnésium','eclampsia.*magnesium'],
    ['blood transfusion','transfusion sanguine'],
    ['referred.*obstetric','transferée.*complications'],
];
$eoncCounts=[];
$diagPlanHay="LOWER(CONCAT_WS(' ',c.diagnosis,c.icd_code,c.treatment_plan))";
foreach($eoncMap as $ei=>$kws){
    [$cond,$kp]=kwSql($diagPlanHay,$kws);
    $eoncCounts[]=lgc('obs',lg_cell('hmis-eonc-tbody',$ei,0),cq($pdo,$from,$to,$cond,$kp));
}
// C. Deliveries (29 indicators)
$delivMap=[
    ['delivery','accouchement','childbirth'],
    ['caesarean','cesarean','c-section','O82'],
    ['perineal tear','déchirure périnéale'],
    ['birth trauma','traumatisme.*nouveau'],
    ['cleft palate','cleft lip','bec de lievre','fente labio'],
    ['congenital malformation','malformation congénitale'],
    ['delivery.*under 14','accouchement.*moins 14'],
    ['delivery.*14.*17','accouchement.*14.*17'],
    ['delivery.*18.*19','accouchement.*18.*19'],
    ['multiple.*preg','twin','triplet','jumeau','triplet'],
    ['premature.*delivery.*24.*34','menace.*accouchement.*24.*34'],
    ['corticosteroid','cortisostéroide'],
    ['PPROM','rupture premature','rupture prématurée'],
    ['prophylactic antibiotic.*rupture','antibiotique.*rupture'],
    ['oxytocin.*third stage','oxytocine.*troisième stade'],
    ['maternal death','décès maternel'],
    ['live birth','naissance vivante'],
    ['birth weight.*2500','poids.*2500'],
    ['premature.*newborn','nouveau.*né.*prématuré'],
    ['birth weight.*2.*kg','poids.*2000'],
    ['still.*birth.*fresh','mort né.*frais'],
    ['still.*birth.*macerated','mort né.*macéré'],
    ['still.*birth.*2500','mort né.*2500'],
    ['death.*birth.*30 minutes','décès.*naissance.*30'],
    ['breastfed.*1 hour','allaité.*1 heure'],
    ['not cry','not breathe','n\'a pas crié','n\'a pas respiré'],
    ['resuscitated','réanimé.*succès'],
    ['accompanied.*partner','accompagné.*conjoint'],
    ['disability','handicap','personne handicapée'],
];
$delivCounts=[];
foreach($delivMap as $di=>$kws){
    [$cond,$kp]=kwSql($diagHay,$kws);
    $delivCounts[]=lgc('obs',lg_cell('hmis-deliv2-tbody',$di,0),cq($pdo,$from,$to,$cond,$kp));
}
$data['obstetrics']=['cases'=>$obsCases,'eonc'=>$eoncCounts,'deliveries'=>$delivCounts];

// Keep the legacy 6-value deliveries block consistent with the 29-row table.
// Indexes follow $delivMap above: 0=delivery, 1=caesarean, 15=maternal death,
// 20=fresh stillbirth, 21=macerated stillbirth.
$deliveryTotal = (int)($delivCounts[0] ?? 0);
$data['deliveries'] = [
    'total'           => $deliveryTotal,
    'caesarean'       => (int)($delivCounts[1] ?? 0),
    'live_births'     => max(0, $deliveryTotal - $stillFresh - $stillMac),
    'still_fresh'     => $stillFresh,
    'still_mac'       => $stillMac,
    'maternal_deaths' => $maternalDeaths,
];

// ── E/F OPD PRIORITY + EYE/EAR/ORAL ─────────────────────────────────────────
// Use the same new-case, one-row-per-case calculation as priority_diagnoses.
// The old code looped over every consultation and allowed one case to land in
// several rows, so the two HMIS sections disagreed with each other.
$priority2 = $diagCounts;

$eyeData=[]; foreach($eyeMap as $i=>$kws) $eyeData[]=ageSexBuckets3($allConsults,$kws,'date_of_birth','gender','hmis-eye-tbody',$i);
$earData=[]; foreach($earMap as $i=>$kws) $earData[]=ageSexBuckets3($allConsults,$kws,'date_of_birth','gender','hmis-ear-tbody',$i);
$oralData=[]; foreach($oralMap as $i=>$kws) $oralData[]=ageSexBuckets3($allConsults,$kws,'date_of_birth','gender','hmis-oral-tbody',$i);

// Dental procedures from invoice_items by description keyword
$dentalData=[];
foreach($dentalProcMap as $di=>$kws){
    array_pop($kws); // last element is the code
    [$cond,$kp]=kwSql('LOWER(ii.description)',$kws);
    $st=$pdo->prepare("SELECT ii.id, ii.description, ii.quantity, i.invoice_no, i.created_at, i.patient_id, i.visit_id, v.visit_no, ".L_PAT.", ".L_DOC_V."
        FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id LEFT JOIN patients p ON p.id=i.patient_id LEFT JOIN visits v ON v.id=i.visit_id
        WHERE i.created_at >= ? AND i.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND i.status<>'cancelled' AND $cond ORDER BY ii.id");
    $st->execute(array_merge([$from,$to],$kp));
    $dq=0;
    foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r){
        $dq+=(float)$r['quantity'];
        lg('opd',lg_cell('hmis-dental-tbody',$di,0),recOther('ii'.$r['id'],'Invoice line',['pid'=>(int)$r['patient_id'],'pn'=>$r['pname']??'','pno'=>$r['patient_no']??'',
            'dx'=>lcut($r['description']),'dr'=>$r['doctor']??'','d'=>ldate($r['created_at']),'vn'=>$r['visit_no']??'','src'=>'Invoicing module › invoice '.($r['invoice_no']??'').' line #'.$r['id'],'q'=>(float)$r['quantity']]));
    }
    $dentalData[]=(int)$dq;
}
$data['opd2']=['priority'=>$priority2,'eye'=>$eyeData,'ear'=>$earData,'oral'=>$oralData,'dental'=>$dentalData];

// ── III. MENTAL HEALTH ────────────────────────────────────────────────────────
$mhKeywords=['anxiety','ptsd','stress disorder','schizophrenia','psychosis','somatoform',
    'substance use','alcohol disorder','depression','suicide','bipolar','autism','adhd',
    'hyperactivity','personality disorder','conduct disorder','mental','epilepsy',
    'migraine','parkinson','delirium','dementia','démence','dépression','anxiété','épilepsie','epilepsie','insomn','psychosomat','hysteri','alcool','toxicoman'];

$mhLike=implode(' OR ',array_fill(0,count($mhKeywords),"LOWER(c.diagnosis) LIKE ?"));
$mhParams=array_merge([$from,$to],array_map(fn($k)=>"%$k%",$mhKeywords));

// A. Summary
// One person is counted once: the first record found for that patient is the one listed.
$onePerPatient=function(array $rows): array { $u=[]; foreach($rows as $r){ $pid=(int)$r['patient_id']; if(!isset($u[$pid])) $u[$pid]=$r; } return array_values($u); };

$mhFollowRows=$onePerPatient($dxq($mhKeywords));
foreach($mhFollowRows as $r) lg('mh',lg_cell('hmis-mh-summary-tbody',0,0),recC($r));
$mhFollowUp=count($mhFollowRows);

$mhHospRows=$onePerPatient(baq($pdo,"ba.created_at >= ? AND ba.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND ba.visit_id IN (SELECT c.visit_id FROM consultations c WHERE ($mhLike))",
    [$from,$to,...array_slice($mhParams,2)]));
foreach($mhHospRows as $r) lg('mh',lg_cell('hmis-mh-summary-tbody',1,0),recBA($r));
$mhHosp=count($mhHospRows);

$mhRef=lgc('mh',lg_cell('hmis-mh-summary-tbody',2,0),$dxq($mhKeywords,"AND c.outcome='referred'"));

// Patients on medication - from prescriptions
$sMed=$pdo->prepare("SELECT DISTINCT pp.id, pp.patient_id, pp.prescription_no, pp.diagnosis AS rx_dx, v.visit_no, v.visit_date, ".L_PAT.", ".L_DOC_V."
    FROM pharmacy_prescriptions pp JOIN visits v ON v.id=pp.visit_id JOIN patients p ON p.id=pp.patient_id
    WHERE v.visit_date >= ? AND v.visit_date < DATE_ADD(?, INTERVAL 1 DAY) AND v.status<>'cancelled'
      AND pp.visit_id IN (SELECT c.visit_id FROM consultations c WHERE ($mhLike)) ORDER BY pp.id");
$sMed->execute($mhParams);
$mhMedRows=$onePerPatient($sMed->fetchAll(PDO::FETCH_ASSOC));
foreach($mhMedRows as $r){
    lg('mh',lg_cell('hmis-mh-summary-tbody',3,0),recOther('pp'.$r['id'],'Prescription',['pid'=>(int)$r['patient_id'],'pn'=>$r['pname'],'pno'=>$r['patient_no'],
        'dx'=>lcut('Prescription '.($r['prescription_no']??'').' · '.($r['rx_dx']??'')),'dr'=>$r['doctor']??'','d'=>ldate($r['visit_date']),'vn'=>$r['visit_no']??'','src'=>'Pharmacy module › prescription #'.$r['id']]));
}
$mhMed=count($mhMedRows);

// 5. Psychological interventions: mental-health consultations whose plan / notes record counselling or psychotherapy
$mhPsyRows=$onePerPatient(cq($pdo,$from,$to,"($mhLike) AND LOWER(CONCAT_WS(' ',c.treatment_plan,c.notes,c.prescription)) REGEXP 'counsel|psychotherap|psycho-?educ|psychological|psychosocial|cbt'",array_slice($mhParams,2)));
foreach($mhPsyRows as $r) lg('mh',lg_cell('hmis-mh-summary-tbody',4,0),recC($r));
// 6. Lost to follow-up: a mental-health follow-up date fell in the month and the patient had no visit in the 30 days after it (those 30 days have passed)
$mhLostRows=$onePerPatient(cq($pdo,$from,$to,"($mhLike) AND c.follow_up_date IS NOT NULL AND c.follow_up_date >= ? AND c.follow_up_date <= ? AND DATE_ADD(c.follow_up_date, INTERVAL 30 DAY) < CURDATE()
    AND NOT EXISTS (SELECT 1 FROM visits v3 WHERE v3.patient_id=c.patient_id AND v3.status<>'cancelled' AND v3.visit_date >= c.follow_up_date AND v3.visit_date <= DATE_ADD(c.follow_up_date, INTERVAL 30 DAY))",
    array_merge(array_slice($mhParams,2),[$from,$to])));
foreach($mhLostRows as $r) lg('mh',lg_cell('hmis-mh-summary-tbody',5,0),recC($r));
// 7. Referred by school counselors: visits opened with "Referred from: school counselor"
$mhSchoolRows=$onePerPatient(array_values(array_filter($allVisits,fn($v)=>($v['referred_from']??'')==='school_counselor')));
foreach($mhSchoolRows as $r) lg('mh',lg_cell('hmis-mh-summary-tbody',6,0),recV($r));

$data['mental_health']['summary']=[$mhFollowUp,$mhHosp,$mhRef,$mhMed,count($mhPsyRows),count($mhLostRows),count($mhSchoolRows)];

// B. Diagnosis breakdown by age group (0-14,15-19,20-64,65+) and new vs old
$mhDiagMap=[
    ['anxiety','6B00'],['ptsd','post-traumatic','stress disorder','6B40'],
    ['schizophrenia','psychosis','6A20'],['somatoform','6C20'],
    ['substance use','drug abuse','toxicomanie','6C4E'],['alcohol disorder','alcool','alcoolisme','6C91'],
    ['depression','dépression','6A70'],['suicide'],
    ['bipolar','6A60'],['autism','6A02'],['adhd','hyperactivity','6A05'],
    ['personality disorder','6D10'],['conduct disorder','dissocial'],
    ['other mental','autre.*mental','psychosomat','hysteri','insomn'],['epilepsy','épilepsie','epilepsie','8A60'],
    ['migraine','8A80'],['parkinson','8A00'],['delirium','6D70'],['dementia','démence','6C84'],
];

$mhDiagResults=[];
foreach($mhDiagMap as $mi=>$kws){
    // Remove ICD codes (short uppercase patterns) from keyword list for SQL
    $sqlKws=array_filter($kws,fn($k)=>!preg_match('/^[0-9A-Z]{3,6}$/',$k));
    if(empty($sqlKws)){ $mhDiagResults[]=['nc'=>[],'oc'=>[]]; continue; }
    [$likes,$kp]=kwSql('LOWER(c.diagnosis)',$sqlKws);
    $rows=cq($pdo,$from,$to,$likes,$kp,'',"(SELECT 1 FROM visits v2 WHERE v2.patient_id=v.patient_id AND v2.id<v.id LIMIT 1) AS is_old");

    $nc=['a1m'=>0,'a1f'=>0,'a2m'=>0,'a2f'=>0,'a3m'=>0,'a3f'=>0,'a4m'=>0,'a4f'=>0];
    $oc=['a1m'=>0,'a1f'=>0,'a2m'=>0,'a2f'=>0,'a3m'=>0,'a3f'=>0,'a4m'=>0,'a4f'=>0];
    $mhSlots=array_keys($nc);
    foreach($rows as $r){
        $age=calcAge($r['date_of_birth']??null);
        $g=strtolower(strtoupper(substr($r['gender']??'M',0,1))==='F'?'f':'m');
        $ag=$age<=14?'a1':($age<=19?'a2':($age<=64?'a3':'a4'));
        $isOld=!empty($r['is_old']);
        if(!$isOld) $nc[$ag.$g]++; else $oc[$ag.$g]++;
        lg('mh',lg_cell('hmis-mh-diag-tbody',$mi,($isOld?8:0)+array_search($ag.$g,$mhSlots)),recC($r));
    }
    $mhDiagResults[]=['nc'=>$nc,'oc'=>$oc];
}
$data['mental_health']['diagnoses']=$mhDiagResults;
// ── CANCER SCREENING ─────────────────────────────────────────────────────────
$csMap=[
    ['cervical cancer','dépistage col','cervical screen','cancer du col'],
    ['breast cancer','dépistage sein','breast screen','mammograph'],
    ['biopsy','biopsie'],
    ['HPV positive.*thermoablation','HPV positive.*cryotherapy','VIA.*thermoablation','HPV pos.*cryoth'],
    ['thermoablation','cryotherapy','cryothérapie'],
    ['VIA only','cervical.*VIA'],
    ['VIA negative','negative.*VIA','VIA.*négatif'],
    ['VIA positive','positive.*VIA','VIA.*positif'],
];
$csData=[];
foreach($csMap as $ci=>$kws){
    [$cond,$kp]=kwSql($diagPlanHay,$kws);
    $csData[]=lgc('cancer',lg_cell('hmis-cancer-tbody',$ci,0),cq($pdo,$from,$to,$cond,$kp));
}
$data['cancer_screening']=$csData;

// ── INSURANCE SUMMARY ─────────────────────────────────────────────────────────
// visits/invoices.insurance_id hold the insurance company id. "Private" (self-pay) counts as non-insured.
// Column → insurer name keywords, tested in this order (Mutuelle UR before Mutuelle/CBHI).
// Sanlam took over SORAS/SAHAM; Old Mutual took over UAP. Anything else goes to "other".
$insProvMap=[
    'ur'      =>['mutuelle ur','university of rwanda'],
    'cbhi'    =>['cbhi','mutuelle'],
    'rama'    =>['rama','rssb'],
    'mmi'     =>['mmi','military'],
    'radiant' =>['radiant'],
    'uap'     =>['uap','old mutual','oldmutual'],
    'sanlam'  =>['sanlam','soras','saham'],
    'britam'  =>['britam'],
    'prime'   =>['prime'],
    'eden'    =>['eden'],
];
$insCol=function($payType,$insId) use ($insProvMap,$insNames){
    if(!isInsured($payType,$insId)) return 'noninsured';
    foreach($insProvMap as $k=>$kws){ if(matchAny($insNames[(int)$insId]??'',$kws)) return $k; }
    return 'other';
};

$insSummary=[];
foreach(['cbhi','rama','mmi','ur','radiant','uap','sanlam','britam','prime','eden','other','noninsured'] as $k)
    $insSummary[$k]=['opd'=>0,'hosp'=>0,'copay'=>0,'billed'=>0,'paid'=>0,'social_cases'=>0,'social_billed'=>0];

// Ledger cell of the insurance table: row (opd, hosp, copay, billed, paid ...) x insurer column
$insRowIdx=['opd'=>0,'hosp'=>1,'copay'=>2,'billed'=>3,'paid'=>4];
$insColIdx=['cbhi'=>0,'rama'=>1,'mmi'=>2,'ur'=>3,'radiant'=>4,'uap'=>5,'sanlam'=>6,'britam'=>7,'prime'=>8,'eden'=>9,'other'=>10,'noninsured'=>11];
$insLg=function(string $row,string $prov,string $rk) use ($insRowIdx,$insColIdx){ lg('ins',lg_cell('hmis-ins-tbody',$insRowIdx[$row],$insColIdx[$prov]),$rk); };

// OPD visits
foreach($opdVisits as $v){ $ik=$insCol($v['payment_type'],$v['insurance_id']); $insSummary[$ik]['opd']++; $insLg('opd',$ik,recV($v)); }

// Hospitalizations (admissions this month)
foreach(baq($pdo,"ba.created_at >= ? AND ba.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND v.id IS NOT NULL",[$from,$to]) as $r){
    $ik=$insCol($r['payment_type'],$r['insurance_id']); $insSummary[$ik]['hosp']++; $insLg('hosp',$ik,recBA($r));
}

// Invoices of the month: patient share = total × package co-pay %, insurer share = the rest
// (same rule as fin_copay / fin_invoice_plan in includes/finance_posting.php)
$finStmt=$pdo->prepare("
    SELECT i.id, i.invoice_no, i.created_at, i.patient_id, i.visit_id, v.visit_no, ".L_PAT.", ".L_DOC_V.",
           i.payment_type, i.insurance_id, i.total, i.paid_amount, i.beri_share,
           COALESCE(" . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . ",
             (SELECT ip.copayment_percentage FROM patient_insurance pi JOIN insurance_packages ip ON ip.id=pi.package_id
               WHERE pi.patient_id=i.patient_id AND pi.company_id=i.insurance_id ORDER BY pi.is_primary DESC, pi.id LIMIT 1),
             (SELECT copayment_percentage FROM insurance_packages WHERE company_id=i.insurance_id AND status='active' ORDER BY id LIMIT 1),
             100) AS copay_pct
    FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id LEFT JOIN visits v ON v.id=i.visit_id
    WHERE i.created_at >= ? AND i.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND i.status<>'cancelled'
");
$finStmt->execute([$from,$to]);
foreach($finStmt->fetchAll(PDO::FETCH_ASSOC) as $r){
    $k=$insCol($r['payment_type'],$r['insurance_id']);
    $total=(float)$r['total'];
    $b=(float)$r['beri_share']>0 ? beri_split($pdo,(int)$r['id']) : null;   // BERI employee with another insurer
    // One record per invoice and cell, because the same invoice counts for a different amount in each cell
    $invRec=fn(string $kind,float $amt,string $what)=>recOther('inv'.$r['id'].$kind,'Invoice',['pid'=>(int)$r['patient_id'],'pn'=>$r['pname']??'','pno'=>$r['patient_no']??'',
        'dx'=>lcut('Invoice '.($r['invoice_no']??'').' · '.$what),'dr'=>$r['doctor']??'','d'=>ldate($r['created_at']),'vn'=>$r['visit_no']??'','src'=>'Invoicing module › invoice #'.$r['id'],'amt'=>$amt]);
    // the part BERI insurance pays is billed to it, not to the patient
    if($b){
        $bk=$insCol('insurance',beri_insurer_id($pdo));
        $insSummary[$bk]['billed']+=$b['beri']; $insLg('billed',$bk,$invRec('e',(float)$b['beri'],'covered by BERI (employee)'));
        $total-=$b['beri'];
    }
    if($k==='noninsured'){
        $insSummary[$k]['billed']+=$total;
        $insSummary[$k]['paid']+=(float)$r['paid_amount'];
        if($total!=0) $insLg('billed',$k,$invRec('b',$total,'total billed (self-pay)'));
        if((float)$r['paid_amount']!=0) $insLg('paid',$k,$invRec('p',(float)$r['paid_amount'],'paid by the patient'));
        continue;
    }
    $pct=(float)$r['copay_pct'];
    $patientPart=$b ? $b['patient'] : beri_patient_due($pdo,(int)$r['id'],fin_split($total,$pct)['patient'],$total);
    $insSummary[$k]['copay']+=$patientPart;
    $insSummary[$k]['billed']+=$total-$patientPart;
    if($patientPart!=0) $insLg('copay',$k,$invRec('c',(float)$patientPart,'patient co-payment '.$pct.'%'));
    if($total-$patientPart!=0) $insLg('billed',$k,$invRec('i',(float)($total-$patientPart),'billed to the insurer'));
}

// Paid by insurers: settlements cleared for this month's bills (Insurance > Settlement saves the bills' month and year).
// A week has no billing period of its own, so the weekly report takes the settlements posted during the week instead.
// Received = bank + withholding tax; write-offs are not receipts.
try{
    $sPaid=$pdo->prepare("SELECT id, insurance_id, entry_date, reference, net_amount+wht_amount AS received FROM insurance_settlement_payments WHERE ".($week!==null ? 'entry_date >= ? AND entry_date < DATE_ADD(?, INTERVAL 1 DAY)' : 'year=? AND month=?'));
    $sPaid->execute($week!==null ? [$from,$to] : [$year,$month]);
    foreach($sPaid->fetchAll(PDO::FETCH_ASSOC) as $r){
        $ik=$insCol('insurance',$r['insurance_id']);
        $insSummary[$ik]['paid']+=(float)$r['received'];
        if((float)$r['received']!=0) $insLg('paid',$ik,recOther('sp'.$r['id'],'Insurance settlement',['dx'=>lcut(($insNames[(int)$r['insurance_id']]??'insurer').' — settlement'),
            'd'=>ldate($r['entry_date']),'src'=>'Insurance module › settlement #'.$r['id'].(($r['reference']??'')!==''?' ('.$r['reference'].')':''),'amt'=>(float)$r['received']]));
    }
}catch(PDOException $e){ /* settlement table not created yet = nothing settled */ }

$data['insurance_summary']=$insSummary;

// ── Family Planning (see includes/hmis_fp.php) ───────────────────────────────────────────────────────────
$fpReady = (bool)$pdo->query("SHOW TABLES LIKE 'fp_visits'")->fetch() && (bool)$pdo->query("SHOW COLUMNS FROM items LIKE 'fp_method'")->fetch();
$data['family_planning'] = ['ready' => $fpReady, 'methods' => [], 'age' => [], 'unrecorded' => 0];
if ($fpReady) {
    [$fpS, $fpT, $fpUnrec] = hmis_fp_load($pdo, $from, $to);
    $fp = fp_compute($fpS, $fpT, $from, $to);
    $fpTagged = array_flip($pdo->query("SELECT DISTINCT fp_method FROM items WHERE fp_method IS NOT NULL AND fp_method<>''")->fetchAll(PDO::FETCH_COLUMN));
    $fpCols = ['new_acceptors' => 'acceptors', 'ppfp' => 'ppfp', 'new_users' => 'new_users', 'stopped' => 'stopped', 'active' => 'active'];
    $ri = 0;
    foreach (FP_METHODS as $k => $m) {
        $row = ['key' => $k, 'label' => $m[0], 'tracked' => $m[1] !== null && (isset($fpTagged[$k]) || in_array($k, ['implanon', 'iud_copper'], true))];
        $ci = 0;
        foreach ($fpCols as $out => $src) {
            $row[$out] = count($fp['methods'][$k][$src]);
            foreach ($fp['methods'][$k][$src] as $rk) lg('fp', lg_cell('hmis-fp-tbody', $ri, $ci), $rk);
            $ci++;
        }
        $data['family_planning']['methods'][] = $row; $ri++;
    }
    foreach (['acceptors', 'emergency', 'post_abortion'] as $ri2 => $key) {
        $line = [];
        foreach ($fp['age'][$key] as $band => $list) { $line[] = count($list); foreach ($list as $rk) lg('fp', lg_cell('hmis-fp-age-tbody', $ri2, $band), $rk); }
        $data['family_planning']['age'][] = $line;
    }
    foreach ($fpUnrec as $rk) lg('fp', 'hv-fp-unrecorded', $rk);
    $data['family_planning']['unrecorded'] = count($fpUnrec);
}
// Keyword rules behind each row, so the report's "?" buttons can show where a number comes from
$labRules=['bs'=>$bsKeywords,'rdt'=>$rdtKeywords,'st'=>$stoolKeywords,'csf'=>$csfKeywords,
    'b51af'=>['vaginal/cervical swab, fresh/direct exam (a swab named for both sexes counts here for women)'],'b51ag'=>['vaginal/cervical swab + gram/stain'],
    'b52af'=>['urethral swab, fresh/direct exam (a swab named for both sexes counts here for men)'],'b52ag'=>['urethral swab + gram/stain'],
    'b53af'=>['urine/urinalysis + fresh/sediment/microscopic'],'b53ag'=>['urine/ecbu + gram/culture']];
foreach(['pf','pm','pv','pk'] as $k) $labRules[$k]=$bsKeywords;
foreach($urineMap as $k=>$cfg) $labRules['u'.$k]=$cfg['keywords'];
foreach($bloodMap as $k=>$cfg) $labRules[$k]=$cfg['keywords'];
$data['_rules']=[
    'priority'=>$diagMap2,'eye'=>$eyeMap,'ear'=>$earMap,'oral'=>$oralMap,
    'dental'=>array_map(fn($k)=>array_slice($k,0,-1),$dentalProcMap),
    'chronic'=>$chrMap,'obs'=>$obsMap,'eonc'=>$eoncMap,'deliv'=>$delivMap,'cancer'=>$csMap,
    'mh'=>array_map(fn($k)=>array_values(array_filter($k,fn($x)=>!preg_match('/^[0-9A-Z]{3,6}$/',$x))),$mhDiagMap),
    'surgery'=>array_values($surgMap),'surgery_major'=>$majorKws,'surgery_minor'=>$minorKws,
    'surgery_src'=>$hasSurgTable?'surgeries':'consultations',
    'staff'=>$staffCatMap,'lab'=>$labRules,
];

// Only the sections this user may see leave the server (Settings > Roles > Page Access > HMIS), numbers and records alike.
$allowedSecs = hmis_user_sections($pdo, (int)($_SESSION['user_id'] ?? 0));
foreach (HMIS_DATA_SECTION as $dk => $sec) { if (!in_array($sec, $allowedSecs, true)) unset($data[$dk]); }
$data['_sections'] = $allowedSecs;
$data['_period'] = ['type'=>$week!==null?'week':'month','from'=>$from,'to'=>$to,'visits'=>count($allVisits),
    'last_visit'=>$pdo->query("SELECT DATE(MAX(visit_date)) FROM visits WHERE status<>'cancelled' AND visit_date < CURDATE() + INTERVAL 1 DAY")->fetchColumn() ?: null];
$data['_ledger'] = ledger_for($allowedSecs);

ok($data);
} catch(PDOException $e){ err('DB error: '.$e->getMessage(),500); }
?>

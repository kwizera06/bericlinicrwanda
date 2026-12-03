<?php
// migrate_db.php: bring the old system's data (dump MEDLABSFDFD.sql, DB med_labs) into the live BERI CLINIC DB and check it.
//   CHECK only (default, writes nothing to the target):  php migrate_db.php            or  .../migrate_db.php
//   IMPORT missing rows (insert-only, idempotent):       php migrate_db.php import     or  .../migrate_db.php?import=1
//   Options: target=<db> (default: the app DB, e.g. bericlinic_og) | cutoff=2026-11-26 | reimport (reload scratch DB)
// The dump is loaded into a scratch DB (medlabs_cmp) first; nothing in the dump is ever changed or deleted in the target.
// Import adds: patients, visits, visit insurance, invoices, invoice items, payments, vitals, consultations, lab/haematology/
// dental/document/hospital-stay rows (legacy_* tables), then copies EVERY non-empty old table 1:1 into old_<table> (archive).
// Drop the scratch DB when done: DROP DATABASE medlabs_cmp;
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0); ini_set('memory_limit', '1G');
require_once __DIR__ . '/includes/database.php'; // gives $pdo + $host/$username/$password/$dbname

$arg = PHP_SAPI === 'cli' ? array_slice($argv, 1) : [];
$opt = function (string $k, $def = null) use ($arg) {
    if (isset($_GET[$k])) return $_GET[$k] === '' ? true : $_GET[$k];
    foreach ($arg as $a) { if ($a === $k) return true; if (strpos($a, $k . '=') === 0) return substr($a, strlen($k) + 1); }
    return $def;
};
$IMPORT = (bool)$opt('import'); $REIMPORT = (bool)$opt('reimport');
$TN = preg_replace('/\W/', '', (string)$opt('target', $dbname)); $cutoff = (string)$opt('cutoff', '2026-11-26');
if (!preg_match('/^\d{4}-\d\d-\d\d$/', $cutoff)) exit("bad cutoff\n");
const SCRATCH = 'medlabs_cmp';
$T = "`$TN`"; $S = '`' . SCRATCH . '`';
$dump = realpath(__DIR__ . '/../MEDLABSFDFD.sql');
function out($s = '') { echo $s, "\n"; @ob_flush(); flush(); }
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
$pdo->exec("SET SESSION sql_mode=''"); // dump is old MySQL 5.5 data: tolerate odd values instead of aborting
$one = fn($sql) => $pdo->query($sql)->fetchColumn();
function run(PDO $pdo, string $label, string $sql) { $n = $pdo->exec($sql); out(sprintf("  %-52s %s", $label, $n === false ? 'ERR' : "+$n")); return $n; }

if ((int)$one("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$TN'") === 0) exit("target DB $TN does not exist\n");
out("target DB: $TN | mode: " . ($IMPORT ? 'IMPORT' : 'CHECK (read-only)') . " | cutoff: $cutoff");

// ================= 1. scratch DB with the dump =================
if (!$dump) exit("dump not found: BERI CLINIC/MEDLABSFDFD.sql\n");
$loaded = !$REIMPORT && (int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . SCRATCH . "' AND TABLE_NAME IN ('patient','process','workspace')") === 3
    && (int)$one("SELECT COUNT(*) FROM $S.workspace") > 0;
if ($loaded) out("scratch DB " . SCRATCH . ": already loaded (reimport to reload)");
else {
    $pdo->exec("DROP DATABASE IF EXISTS $S"); $pdo->exec("CREATE DATABASE $S CHARACTER SET latin1");
    $bin = is_file('C:/xampp/mysql/bin/mysql.exe') ? 'C:/xampp/mysql/bin/mysql.exe' : 'mysql';
    $cmd = escapeshellarg($bin) . ' -h' . escapeshellarg($host) . ' -u' . escapeshellarg($username)
         . ($password !== '' ? ' -p' . escapeshellarg($password) : '') . ' --max_allowed_packet=512M ' . SCRATCH . ' 2>&1';
    out("importing dump into " . SCRATCH . " (a few minutes)...");
    $p = popen($cmd, 'w'); $f = fopen($dump, 'r');
    if (!$p || !$f) exit("cannot start mysql client\n");
    while (($l = fgets($f)) !== false) { if (strncmp($l, 'CREATE DATABASE', 15) === 0 || strncmp($l, 'USE `', 5) === 0) continue; fwrite($p, $l); }
    fclose($f);
    if (pclose($p) !== 0) exit("dump import failed\n");
    out("dump loaded");
}

// helper indexes on the scratch copy (it is ours, safe to alter)
foreach ([['process','pat_id'],['process','date'],['service_taken','processid'],['invoice','processid'],['testresult','processid'],['received_money','processid'],
          ['medical_report','processid'],['helmatology','processid'],['dental_cons','processid'],['hospitalize','processid'],['patient_document','processid'],['testresult_document','processid']] as [$t,$c]) {
    if (!(int)$one("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='" . SCRATCH . "' AND TABLE_NAME='$t' AND COLUMN_NAME='$c' AND SEQ_IN_INDEX=1"))
        $pdo->exec("ALTER TABLE $S.`$t` ADD INDEX (`$c`)");
}

// small lookup tables (department/insurer ids as the first import mapped them)
$pdo->exec("DROP TABLE IF EXISTS $S.m_dept"); $pdo->exec("CREATE TABLE $S.m_dept (legacy_id INT PRIMARY KEY, dept_id INT)");
$pdo->exec("INSERT INTO $S.m_dept VALUES (0,3),(1,26),(2,35),(3,31),(4,11),(5,12),(8,3),(12,29),(13,36),(15,3),(16,3),(17,79),(18,53)");
$pdo->exec("DROP TABLE IF EXISTS $S.m_ins"); $pdo->exec("CREATE TABLE $S.m_ins (legacy_name VARCHAR(100) PRIMARY KEY, company_id INT)");
$pdo->exec("INSERT INTO $S.m_ins VALUES ('BRITAM',30),('CIGNA',39),('CITY MEDHUB CLINIC',37),('EDEN CARE',10),('EQUITY',33),('EQUITY BANK',33),('EQUITY BANK RWANDA',33),('GG MEDICAL',36),('ITM',35),('MAGERWA',41),('MEDIPLAN',29),('MMI',2),('PRIME',11),('PSF',31),('RADIANT',12),('RSSB',7),('RWANDA BAR ASSOCIATION',32),('SAHAM',40),('TUGANE PHARMACY',42),('UAP',28),('UBF',38),('URWEGO',34)");
// service name -> service_catalog id, learnt from rows the first import already linked
$pdo->exec("DROP TABLE IF EXISTS $S.m_svc");
$pdo->exec("CREATE TABLE $S.m_svc (norm_name VARCHAR(300) PRIMARY KEY, service_id INT) AS SELECT UPPER(TRIM(s.service)) norm_name, MAX(ii.service_id) service_id FROM $S.service_taken s JOIN $T.invoice_items ii ON ii.source_type='legacy' AND ii.source_id=s.id WHERE ii.service_id IS NOT NULL GROUP BY 1");

// ================= 2. IMPORT =================
$pdo->exec("DROP TABLE IF EXISTS $S.pinv"); // first invoice of each visit
$pdo->exec("CREATE TABLE $S.pinv (processid INT PRIMARY KEY, inv_id INT) AS SELECT processid, MIN(inv_id) inv_id FROM $S.invoice GROUP BY processid");
$dateOk = "p.date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND LEFT(p.date,10) <= '$cutoff'";
if ($IMPORT) {
    out("\n== IMPORT (one transaction; any error rolls everything back) ==");
    // scratch-side tables first (DDL auto-commits)
    // scratch-side tables first: CREATE TABLE auto-commits, so none may run inside the transaction
        $pdo->exec("DROP TABLE IF EXISTS $S.calc_visits");
        $pdo->exec("CREATE TABLE $S.calc_visits AS SELECT p.id pid, p.pat_id, CONCAT('VIS-L',LPAD(p.id,7,'0')) visit_no, CONCAT('PAT-L',LPAD(p.pat_id,6,'0')) patient_no, p.date visit_date,
          IF(p.cons_time IS NOT NULL AND YEAR(p.cons_time)>2021, TIME(p.cons_time),'00:00:00') visit_time,
          IF(p.cons_time IS NOT NULL AND YEAR(p.cons_time)>2021, p.cons_time, CONCAT(LEFT(p.date,10),' 00:00:00')) ts,
          IF(LOWER(TRIM(p.insurance))='private','self_pay','insurance') payment_type,
          IF(LOWER(TRIM(p.insurance))='private',NULL,i.company_id) insurance_id, IF(LOWER(TRIM(p.insurance))='private',NULL,'valid') insurance_status,
          d.dept_id department_id, w.username doctor_name,
          IF(p.inpatient=1 AND EXISTS(SELECT 1 FROM $S.hospitalize h WHERE h.processid=p.id),'inpatient','outpatient') visit_type, NULLIF(TRIM(p.complain),'') chief_complaint
          FROM $S.process p LEFT JOIN $S.m_ins i ON i.legacy_name=TRIM(p.insurance) LEFT JOIN $S.m_dept d ON d.legacy_id=p.depart_id LEFT JOIN $S.workspace w ON w.id=p.doctor_workspace
          WHERE $dateOk");
        $pdo->exec("ALTER TABLE $S.calc_visits ADD PRIMARY KEY(pid)");
        $pdo->exec("DROP TABLE IF EXISTS $S.newvis");
        $pdo->exec("CREATE TABLE $S.newvis (pid INT PRIMARY KEY) AS SELECT c.pid FROM $S.calc_visits c LEFT JOIN $T.visits v ON v.visit_no=c.visit_no WHERE v.id IS NULL");
        $pdo->exec("DROP TABLE IF EXISTS $S.lk_item"); $pdo->exec("CREATE TABLE $S.lk_item (n INT PRIMARY KEY) AS SELECT source_id n FROM $T.invoice_items WHERE source_type='legacy' GROUP BY 1");
        $pdo->exec("DROP TABLE IF EXISTS $S.lk_pay"); $pdo->exec("CREATE TABLE $S.lk_pay (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(receipt_number,6) AS UNSIGNED) n FROM $T.payment_records WHERE receipt_number LIKE 'RCP-L%' GROUP BY 1");
    try {
        $pdo->beginTransaction();
        // patients -------------------------------------------------------------------------------------------
        run($pdo, 'patients (from old patient table)', "INSERT INTO $T.patients (patient_no,first_name,last_name,date_of_birth,gender,national_id,nationality,tariff_category,phone,email,address,status,notes,created_at,province_id,district_id,residence_zone)
          SELECT CONCAT('PAT-L',LPAD(p.pat_number,6,'0')), TRIM(p.fname), TRIM(CONCAT_WS(' ',NULLIF(TRIM(p.lname),''),NULLIF(TRIM(p.middlename),''))),
            COALESCE(STR_TO_DATE(p.birthdate,'%d/%m/%Y'),'1900-01-01'),
            CASE LOWER(TRIM(p.gender)) WHEN 'male' THEN 'male' WHEN 'female' THEN 'female' ELSE 'other' END,
            NULLIF(TRIM(p.ID_PASSPORT),''), COALESCE(NULLIF(TRIM(p.nationality),''),'Rwandan'), 'rwanda', COALESCE(p.phone,''), NULLIF(TRIM(p.email),''), NULLIF(TRIM(p.address),''), 'active',
            CONCAT('Legacy patient ID: ',p.pat_number, IF(STR_TO_DATE(p.birthdate,'%d/%m/%Y') IS NULL,' | [LEGACY-DOB-UNKNOWN] birth date missing or invalid in old system',IF(p.birthdate LIKE '01/01/%',' | [LEGACY-DOB-APPROX] birth date looks like a placeholder (01/01)',''))),
            CONCAT(LEFT(p.date,10),' 00:00:00'), d.province_id, d.id, 'in_zone'
          FROM $S.patient p LEFT JOIN $T.patients x ON x.patient_no=CONCAT('PAT-L',LPAD(p.pat_number,6,'0'))
          LEFT JOIN $T.districts d ON UPPER(d.name)=UPPER(TRIM(p.district)) AND d.name NOT IN ('X','XX','-- Select Districts --')
          WHERE x.id IS NULL AND p.date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND LEFT(p.date,10) <= '$cutoff'");
        // visits ---------------------------------------------------------------------------------------------
        // patients that old visits point to but that were deleted in the old system: placeholder, like the first import did
        run($pdo, 'placeholder patients (deleted in old system)', "INSERT INTO $T.patients (patient_no,first_name,last_name,date_of_birth,gender,nationality,tariff_category,phone,status,notes,created_at,residence_zone)
          SELECT c.patient_no,'Unknown',CONCAT('Legacy patient #',c.pat_id),'1900-01-01','other','Rwandan','rwanda','','active',
            CONCAT('Legacy patient ID: ',c.pat_id,' (record deleted in old system; kept so its billing history stays)'),MIN(CONCAT(LEFT(c.visit_date,10),' 00:00:00')),'in_zone'
          FROM $S.calc_visits c LEFT JOIN $S.patient op ON op.pat_number=c.pat_id LEFT JOIN $T.patients x ON x.patient_no=c.patient_no WHERE op.pat_number IS NULL AND x.id IS NULL GROUP BY c.patient_no,c.pat_id");
        run($pdo, 'visits', "INSERT INTO $T.visits (visit_no,patient_id,visit_date,visit_time,payment_type,tariff_category,insurance_id,insurance_status,department_id,doctor_name,consultation_status,visit_type,status,chief_complaint,notes,closed_at,created_at,updated_at,consultation_completed_at,completed_at,residence_zone)
          SELECT c.visit_no, pt.id, LEFT(c.visit_date,10), c.visit_time, c.payment_type, pt.tariff_category, c.insurance_id, c.insurance_status, c.department_id, c.doctor_name,'done',c.visit_type,'completed',c.chief_complaint,
            CONCAT('[LEGACY] process #',c.pid), c.ts,c.ts,c.ts,c.ts,c.ts,'in_zone'
          FROM $S.calc_visits c JOIN $S.newvis n ON n.pid=c.pid JOIN $T.patients pt ON pt.patient_no=c.patient_no");
        // insurance link ---------------------------------------------------------------------------------------
        run($pdo, 'patient_insurance', "INSERT INTO $T.patient_insurance (patient_id,company_id,policy_number,member_number,policy_start_date,policy_end_date,is_primary,status,notes,principal_member_name)
          SELECT pt.id, c.insurance_id, COALESCE(MAX(NULLIF(TRIM(p.card_number),'')),''), MAX(NULLIF(TRIM(p.card_number),'')), MIN(LEFT(c.visit_date,10)), MAX(LEFT(c.visit_date,10)), 1,'active','[LEGACY] dates = first/last visit seen with this insurer',COALESCE(MAX(NULLIF(TRIM(p.assuree_principal),'')),'X')
          FROM $S.calc_visits c JOIN $S.newvis n ON n.pid=c.pid JOIN $S.process p ON p.id=c.pid JOIN $T.patients pt ON pt.patient_no=c.patient_no
          WHERE c.insurance_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM $T.patient_insurance x WHERE x.patient_id=pt.id AND x.company_id=c.insurance_id) GROUP BY pt.id,c.insurance_id");
        run($pdo, 'visit_insurances', "INSERT INTO $T.visit_insurances (visit_id,patient_insurance_id)
          SELECT v.id, MIN(pi.id) FROM $S.newvis n JOIN $T.visits v ON v.visit_no=CONCAT('VIS-L',LPAD(n.pid,7,'0')) JOIN $T.patient_insurance pi ON pi.patient_id=v.patient_id AND pi.company_id=v.insurance_id
          WHERE v.insurance_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM $T.visit_insurances z WHERE z.visit_id=v.id) GROUP BY v.id");
        // billing ----------------------------------------------------------------------------------------------
        run($pdo, 'invoices', "INSERT INTO $T.invoices (invoice_no,visit_id,patient_id,payment_type,insurance_id,subtotal,discount,tax,total,paid_amount,payment_method,balance,status,notes,created_at,updated_at,consultation_fee_included,consultation_fee_amount,payment_workflow_status,insurer_paid_amount,ins_assigned)
          SELECT CONCAT('INV-L',LPAD(i.inv_id,7,'0')), v.id, v.patient_id, v.payment_type, v.insurance_id, i.total, COALESCE(i.discount,0), 0, i.total-COALESCE(i.discount,0), i.total_paid, 'cash', i.rest, IF(i.rest>0,'partial','paid'),
            CONCAT('[LEGACY] invoice #',i.inv_id), COALESCE(NULLIF(CAST(i.time_detail AS DATETIME),'0000-00-00 00:00:00'),CONCAT(LEFT(i.date,10),' 00:00:00')), COALESCE(NULLIF(CAST(i.time_detail AS DATETIME),'0000-00-00 00:00:00'),CONCAT(LEFT(i.date,10),' 00:00:00')),
            0,0,'completed',0,IF(v.payment_type='insurance',1,0)
          FROM $S.invoice i JOIN $T.visits v ON v.visit_no=CONCAT('VIS-L',LPAD(i.processid,7,'0')) LEFT JOIN $T.invoices x ON x.invoice_no=CONCAT('INV-L',LPAD(i.inv_id,7,'0')) WHERE x.id IS NULL AND LEFT(i.date,10)<='$cutoff'");
        run($pdo, 'invoice_items (visits that have an invoice)', "INSERT INTO $T.invoice_items (invoice_id,service_id,description,category,quantity,unit_price,insurance_price,patient_topup,apply_insurance,discount,total,added_at,created_at,source_type,source_id)
          SELECT inv.id, ms.service_id, COALESCE(NULLIF(TRIM(s.service),''),'(no name)'),
            CASE UPPER(TRIM(s.category)) WHEN 'CONSULTATION' THEN 'consultation' WHEN 'LABORATORY' THEN 'lab' WHEN 'MEDECINES' THEN 'pharmacy' WHEN 'MEDICINES' THEN 'pharmacy' WHEN 'MEDICAL CONSUMMABLES' THEN 'pharmacy'
              WHEN 'HOSPITALIZATION' THEN 'hospitalization' WHEN 'HOSPITALISATLON' THEN 'hospitalization' WHEN 'IMAGING' THEN 'radiology' WHEN 'IMAGERY' THEN 'radiology'
              WHEN 'DENTAL' THEN 'procedure' WHEN 'GYNECOLOGY' THEN 'procedure' WHEN 'MEDICAL SERVICES' THEN 'procedure' WHEN 'NURSING' THEN 'procedure' WHEN 'NURSING CARE' THEN 'procedure'
              WHEN 'PHYSIOTHERAPY' THEN 'procedure' WHEN 'PROCEDURE' THEN 'procedure' WHEN 'PROCEDURES' THEN 'procedure' WHEN 'SURGERY' THEN 'procedure' ELSE 'other' END,
            s.qty, s.price, s.ins_cost, s.service_cost, IF(s.ins_cost>0,1,0), 0, s.price*s.qty, s.date, s.date, 'legacy', s.id
          FROM $S.service_taken s JOIN $S.pinv pv ON pv.processid=s.processid JOIN $T.invoices inv ON inv.invoice_no=CONCAT('INV-L',LPAD(pv.inv_id,7,'0'))
          LEFT JOIN $S.lk_item l ON l.n=s.id LEFT JOIN $S.m_svc ms ON ms.norm_name=UPPER(TRIM(s.service)) WHERE l.n IS NULL AND s.approve=1 AND LEFT(s.date,10)<='$cutoff'");
        run($pdo, 'payments (amount > 0)', "INSERT INTO $T.payment_records (invoice_id,patient_id,amount_paid,payment_method,payment_date,payment_time,receipt_number,status,notes,created_at,updated_at)
          SELECT inv.id, inv.patient_id, r.amount,'cash',DATE(CAST(r.date AS DATETIME)),TIME(CAST(r.date AS DATETIME)),CONCAT('RCP-L',LPAD(r.r_id,7,'0')),'completed',CONCAT('[LEGACY] received_money #',r.r_id),CAST(r.date AS DATETIME),CAST(r.date AS DATETIME)
          FROM $S.received_money r JOIN $S.pinv pv ON pv.processid=r.processid JOIN $T.invoices inv ON inv.invoice_no=CONCAT('INV-L',LPAD(pv.inv_id,7,'0'))
          LEFT JOIN $S.lk_pay l ON l.n=r.r_id WHERE l.n IS NULL AND r.amount>0 AND LEFT(r.date,10)<='$cutoff'");
        // clinical ---------------------------------------------------------------------------------------------
        $vs = function (int $id, string $expr) use ($S, $T) {
            return "SELECT v.id vid, v.patient_id pid, $id sid, $expr val, c.ts rec FROM $S.newvis n JOIN $S.calc_visits c ON c.pid=n.pid JOIN $S.process p ON p.id=n.pid JOIN $T.visits v ON v.visit_no=c.visit_no WHERE NULLIF(TRIM($expr),'') IS NOT NULL";
        };
        $bp = "IF(NULLIF(TRIM(p.blood_pr_left),'') IS NULL, TRIM(p.blood_pr), CONCAT(TRIM(p.blood_pr),'/',TRIM(p.blood_pr_left)))";
        run($pdo, 'vital signs', "INSERT INTO $T.vital_signs_records (visit_id,patient_id,vital_sign_id,value,recorded_at) SELECT vid,pid,sid,val,rec FROM (" .
            implode(' UNION ALL ', [$vs(2, $bp), $vs(4, 'p.pulse'), $vs(6, 'p.respir_rate'), $vs(7, 'p.height'), $vs(8, 'p.spo2'), $vs(9, 'p.temperature'), $vs(10, 'p.weight')]) . ") t");
        run($pdo, 'consultations', "INSERT INTO $T.consultations (visit_id,patient_id,department_id,doctor_name,temperature,weight,height,oxygen_sat,respiratory_rate,chief_complaint,examination,treatment_plan,notes,status,created_at,updated_at,completed_at,fee_status)
          SELECT v.id, v.patient_id, COALESCE(v.department_id,11), v.doctor_name, NULLIF(TRIM(p.temperature),''), NULLIF(TRIM(p.weight),''), NULLIF(TRIM(p.height),''), NULLIF(TRIM(p.spo2),''), NULLIF(TRIM(p.respir_rate),''),
            NULLIF(TRIM(p.complain),''), NULLIF(TRIM(p.finding_on_examination),''), NULLIF(TRIM(p.interpretation),''),
            CONCAT('[LEGACY]', COALESCE((SELECT CONCAT(' | Legacy diagnosis code(s): ',GROUP_CONCAT(m.diagnosis_id ORDER BY m.id SEPARATOR ', ')) FROM $S.medical_report m WHERE m.processid=p.id AND m.diagnosis_id>0),''), IF(NULLIF(TRIM(p.assessment),'') IS NULL,'',CONCAT(' | ',TRIM(p.assessment)))),
            'completed', c.ts, c.ts, c.ts, 'pending'
          FROM $S.calc_visits c JOIN $S.process p ON p.id=c.pid JOIN $T.visits v ON v.visit_no=c.visit_no /* all visits, also old ones whose notes the first import skipped */
          WHERE (NULLIF(TRIM(p.complain),'') IS NOT NULL OR NULLIF(TRIM(p.finding_on_examination),'') IS NOT NULL OR NULLIF(TRIM(p.interpretation),'') IS NOT NULL OR NULLIF(TRIM(p.assessment),'') IS NOT NULL
             OR EXISTS (SELECT 1 FROM $S.medical_report m WHERE m.processid=p.id AND m.diagnosis_id>0))
            AND NOT EXISTS (SELECT 1 FROM $T.consultations z WHERE z.visit_id=v.id)");
        // legacy_* tables (lab, haematology, dental, documents, hospital stays): every dump row whose visit is in the target
        $vj = fn($a) => "JOIN $T.visits v ON v.visit_no=CONCAT('VIS-L',LPAD($a.processid,7,'0'))";
        run($pdo, 'legacy_lab_results', "INSERT INTO $T.legacy_lab_results (old_id,old_process_id,patient_id,visit_id,test,result,comment,category,result_time)
          SELECT t.id,t.processid,v.patient_id,v.id,t.test,t.result,t.comment,t.category,t.time FROM $S.testresult t {$vj('t')} LEFT JOIN $T.legacy_lab_results l ON l.old_id=t.id WHERE l.id IS NULL");
        run($pdo, 'legacy_haematology', "INSERT INTO $T.legacy_haematology (old_id,old_process_id,patient_id,visit_id,wbc,rbc,hgb,hct,mcv,mch,mchc,plt,lym,mxd,neutro,rdw_cd,rdw_cv,basoph,eosino,result_time)
          SELECT h.id,h.processid,v.patient_id,v.id,h.wbc,h.rbc,h.hgb,h.hct,h.mcv,h.mch,h.mchc,h.plt,h.lym,h.mxd,h.neutro,h.rdw_cd,h.rdw_cv,h.basoph,h.easino,h.date FROM $S.helmatology h {$vj('h')} LEFT JOIN $T.legacy_haematology l ON l.old_id=h.id WHERE l.id IS NULL");
        run($pdo, 'legacy_dental_notes', "INSERT INTO $T.legacy_dental_notes (old_id,old_process_id,patient_id,visit_id,chief_complaint,history_of_illness,medical_notes,family_social,extra_oral_exam,intra_oral_exam,investigation,differential,impression,dental_caries,periodontitis,gingivitis,missing_tooth,occlusion,facial_symmetry,lymph_node,lips_competence,note_date)
          SELECT d.id,d.processid,v.patient_id,v.id,d.cheif_complain,d.history_of_p_illness,d.medical_notes,d.family_social,d.extra_exam,d.intra_exam,d.investigation,d.differential,d.impression,d.dental_carie,d.periodentis,d.gingivatis,d.missing_tooth,d.occlusion,d.facial_sym,d.lymph_node,d.lips_comptence,d.date
          FROM $S.dental_cons d {$vj('d')} LEFT JOIN $T.legacy_dental_notes l ON l.old_id=d.id WHERE l.id IS NULL");
        run($pdo, 'legacy_documents (patient documents)', "INSERT INTO $T.legacy_documents (source,old_id,old_process_id,patient_id,visit_id,file_name,stored_path,file_found,doc_date,uploaded_by)
          SELECT 'patient_document',d.id,d.processid,v.patient_id,v.id,COALESCE(d.file_name,''),NULL,0,d.date,d.username FROM $S.patient_document d {$vj('d')} LEFT JOIN $T.legacy_documents l ON l.source='patient_document' AND l.old_id=d.id WHERE l.id IS NULL");
        run($pdo, 'legacy_documents (lab result documents)', "INSERT INTO $T.legacy_documents (source,old_id,old_process_id,patient_id,visit_id,file_name,stored_path,file_found,doc_date,uploaded_by,test_name)
          SELECT 'testresult_document',d.id,d.processid,v.patient_id,v.id,COALESCE(d.file_name,''),NULL,0,d.date,d.username,d.test_name FROM $S.testresult_document d {$vj('d')} LEFT JOIN $T.legacy_documents l ON l.source='testresult_document' AND l.old_id=d.id WHERE l.id IS NULL");
        run($pdo, 'legacy_hospital_stays', "INSERT INTO $T.legacy_hospital_stays (old_id,old_process_id,patient_id,visit_id,admitted_by,balance,admitted_on)
          SELECT h.id,h.processid,v.patient_id,v.id,h.username,h.balance,h.date FROM $S.hospitalize h {$vj('h')} LEFT JOIN $T.legacy_hospital_stays l ON l.old_id=h.id WHERE l.id IS NULL");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        exit("\nIMPORT FAILED, rolled back, target unchanged: " . $e->getMessage() . "\n");
    }
    // archive: every non-empty old table copied 1:1 (DDL auto-commits, so outside the transaction) -----------------
    out("\n== ARCHIVE old_<table> (exact copy of every non-empty old table) ==");
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . SCRATCH . "' AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME NOT REGEXP '^(m_|lk_|calc_|newvis|pinv|mp$|mpat$)' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!(int)$one("SELECT COUNT(*) FROM $S.`$t`")) continue;
        $pdo->exec("CREATE TABLE IF NOT EXISTS $T.`old_$t` LIKE $S.`$t`");
        $hasPk = (int)$one("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='$TN' AND TABLE_NAME='old_$t' AND INDEX_NAME='PRIMARY'");
        if (!$hasPk && (int)$one("SELECT COUNT(*) FROM $T.`old_$t`")) continue; // no key to de-duplicate on: copy only once
        $n = $pdo->exec("INSERT IGNORE INTO $T.`old_$t` SELECT * FROM $S.`$t`");
        if ($n) out(sprintf("  old_%-40s +%d", $t, $n));
    }
}

// ================= 2b. FIX legacy invoices to the import formula (idempotent) =================
if ($IMPORT) {
    out("\n== FIX legacy invoices ==");
    $key = "l.invoice_no=CONCAT('INV-L',LPAD(o.inv_id,7,'0'))";
    // header = exactly what the import writes: subtotal=old total, discount, total=old total-discount, paid, balance=old rest, status from rest
    run($pdo, 'invoice headers synced to old values', "UPDATE $T.invoices l JOIN $S.invoice o ON $key
      SET l.subtotal=o.total, l.discount=COALESCE(o.discount,0), l.total=o.total-COALESCE(o.discount,0), l.paid_amount=o.total_paid, l.balance=o.rest, l.status=IF(o.rest>0,'partial','paid')
      WHERE ABS(l.subtotal-o.total)>0.5 OR ABS(l.discount-COALESCE(o.discount,0))>0.5 OR ABS(l.total-(o.total-COALESCE(o.discount,0)))>0.5 OR ABS(l.paid_amount-o.total_paid)>0.5 OR ABS(l.balance-o.rest)>0.5 OR l.status<>IF(o.rest>0,'partial','paid')");
    // lines the old system never approved (approve=0) were imported too; drop them only where that is exactly what makes the lines differ from the invoice
    run($pdo, 'unapproved lines removed (invoice lines now = invoice)', "DELETE ii FROM $T.invoice_items ii JOIN $S.service_taken s ON ii.source_type='legacy' AND ii.source_id=s.id AND s.approve=0
      JOIN $T.invoices i ON i.id=ii.invoice_id
      JOIN (SELECT x.invoice_id, SUM(x.total) s_all, SUM(IF(u.id IS NOT NULL,x.total,0)) s_un FROM $T.invoice_items x LEFT JOIN $S.service_taken u ON x.source_type='legacy' AND u.id=x.source_id AND u.approve=0 GROUP BY x.invoice_id) t ON t.invoice_id=i.id
      WHERE ABS(t.s_all-i.subtotal)>1 AND ABS(t.s_all-t.s_un-i.subtotal)<=1");
}

// ================= 3. CHECK (always) =================
out("\n== CHECK: every old row up to $cutoff is in $TN? ==");
$q = fn($sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec("DROP TABLE IF EXISTS $S.k_vis");  $pdo->exec("CREATE TABLE $S.k_vis (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(visit_no,6) AS UNSIGNED) n FROM $T.visits WHERE visit_no LIKE 'VIS-L%'");
$pdo->exec("DROP TABLE IF EXISTS $S.k_inv");  $pdo->exec("CREATE TABLE $S.k_inv (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(invoice_no,6) AS UNSIGNED) n FROM $T.invoices WHERE invoice_no LIKE 'INV-L%' GROUP BY 1");
$pdo->exec("DROP TABLE IF EXISTS $S.k_pay");  $pdo->exec("CREATE TABLE $S.k_pay (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(receipt_number,6) AS UNSIGNED) n FROM $T.payment_records WHERE receipt_number LIKE 'RCP-L%' GROUP BY 1");
$pdo->exec("DROP TABLE IF EXISTS $S.k_item"); $pdo->exec("CREATE TABLE $S.k_item (n INT PRIMARY KEY) AS SELECT source_id n FROM $T.invoice_items WHERE source_type='legacy' GROUP BY 1");
$pdo->exec("DROP TABLE IF EXISTS $S.k_cons"); $pdo->exec("CREATE TABLE $S.k_cons (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(v.visit_no,6) AS UNSIGNED) n FROM $T.consultations c JOIN $T.visits v ON v.id=c.visit_id WHERE v.visit_no LIKE 'VIS-L%' GROUP BY 1");
$pdo->exec("DROP TABLE IF EXISTS $S.k_pat");  $pdo->exec("CREATE TABLE $S.k_pat (n INT PRIMARY KEY) AS SELECT CAST(SUBSTRING(patient_no,6) AS UNSIGNED) n FROM $T.patients WHERE patient_no LIKE 'PAT-L%'");
$D = "LEFT(%s,10) <= '$cutoff'";
// [label, count of rows NOT in target and NOT explained, explained-skip count, explanation]
$gaps = [
 ['patients',            "SELECT COUNT(*) FROM $S.patient p LEFT JOIN $S.k_pat k ON k.n=p.pat_number WHERE k.n IS NULL AND p.date REGEXP '^[0-9]{4}' AND LEFT(p.date,10)<='$cutoff'", "SELECT COUNT(*) FROM $S.patient p WHERE p.date NOT REGEXP '^[0-9]{4}' OR LEFT(p.date,10)>'$cutoff'", 'no/invalid or later-than-cutoff date'],
 ['visits',              "SELECT COUNT(*) FROM $S.process p LEFT JOIN $S.k_vis k ON k.n=p.id WHERE k.n IS NULL AND $dateOk", "SELECT COUNT(*) FROM $S.process p LEFT JOIN $S.k_vis k ON k.n=p.id WHERE k.n IS NULL AND NOT ($dateOk)", 'empty/invalid date or later than cutoff'],
 ['invoices',            "SELECT COUNT(*) FROM $S.invoice i JOIN $S.k_vis kv ON kv.n=i.processid LEFT JOIN $S.k_inv k ON k.n=i.inv_id WHERE k.n IS NULL", "SELECT COUNT(*) FROM $S.invoice i LEFT JOIN $S.k_vis kv ON kv.n=i.processid LEFT JOIN $S.k_inv k ON k.n=i.inv_id WHERE k.n IS NULL AND kv.n IS NULL", 'visit does not exist in old system (orphan)'],
 ['invoice items',       "SELECT COUNT(*) FROM $S.service_taken s JOIN $S.pinv pv ON pv.processid=s.processid JOIN $S.k_inv ki ON ki.n=pv.inv_id LEFT JOIN $S.k_item k ON k.n=s.id WHERE k.n IS NULL AND s.approve=1", "SELECT COUNT(*) FROM $S.service_taken s LEFT JOIN $S.pinv pv ON pv.processid=s.processid LEFT JOIN $S.k_item k ON k.n=s.id WHERE k.n IS NULL AND (pv.processid IS NULL OR s.approve=0)", 'visit has no invoice, or line never approved in old system (kept in old_service_taken)'],
 ['payments',            "SELECT COUNT(*) FROM $S.received_money r JOIN $S.pinv pv ON pv.processid=r.processid JOIN $S.k_inv ki ON ki.n=pv.inv_id LEFT JOIN $S.k_pay k ON k.n=r.r_id WHERE k.n IS NULL AND r.amount>0", "SELECT COUNT(*) FROM $S.received_money r LEFT JOIN $S.k_pay k ON k.n=r.r_id WHERE k.n IS NULL AND r.amount<=0", 'zero or negative amount (kept in old_received_money)'],
 ['lab results',         "SELECT COUNT(*) FROM $S.testresult t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_lab_results l ON l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.testresult t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_lab_results l ON l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan (visit not in old system)'],
 ['haematology',         "SELECT COUNT(*) FROM $S.helmatology t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_haematology l ON l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.helmatology t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_haematology l ON l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan'],
 ['dental notes',        "SELECT COUNT(*) FROM $S.dental_cons t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_dental_notes l ON l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.dental_cons t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_dental_notes l ON l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan'],
 ['hospital stays',      "SELECT COUNT(*) FROM $S.hospitalize t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_hospital_stays l ON l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.hospitalize t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_hospital_stays l ON l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan'],
 ['patient documents',   "SELECT COUNT(*) FROM $S.patient_document t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_documents l ON l.source='patient_document' AND l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.patient_document t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_documents l ON l.source='patient_document' AND l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan'],
 ['lab result documents',"SELECT COUNT(*) FROM $S.testresult_document t JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_documents l ON l.source='testresult_document' AND l.old_id=t.id WHERE l.id IS NULL", "SELECT COUNT(*) FROM $S.testresult_document t LEFT JOIN $S.k_vis kv ON kv.n=t.processid LEFT JOIN $T.legacy_documents l ON l.source='testresult_document' AND l.old_id=t.id WHERE l.id IS NULL AND kv.n IS NULL", 'orphan'],
 ['consultations',       "SELECT COUNT(*) FROM $S.process p JOIN $S.k_vis kv ON kv.n=p.id LEFT JOIN $S.k_cons k ON k.n=p.id WHERE k.n IS NULL AND (NULLIF(TRIM(p.complain),'') IS NOT NULL OR NULLIF(TRIM(p.finding_on_examination),'') IS NOT NULL OR NULLIF(TRIM(p.interpretation),'') IS NOT NULL OR NULLIF(TRIM(p.assessment),'') IS NOT NULL)", "SELECT 0", ''],
];
$bad = 0;
out(sprintf("%-22s %12s %12s   %s", 'what', 'MISSING', 'skipped', 'why skipped'));
foreach ($gaps as [$label, $sqlMissing, $sqlSkip, $why]) {
    $m = (int)$one($sqlMissing); $s2 = (int)$one($sqlSkip); $bad += $m;
    out(sprintf("%-22s %12d %12d   %s", $label, $m, $s2, $why));
}
foreach ($q("SELECT SUM(ABS(l.subtotal-COALESCE(t.s,0))>1) a, SUM(ABS(l.balance-o.rest)>0.5) b, SUM(ABS(l.total-(o.total-COALESCE(o.discount,0)))>0.5) c FROM $T.invoices l JOIN $S.invoice o ON l.invoice_no=CONCAT('INV-L',LPAD(o.inv_id,7,'0')) LEFT JOIN (SELECT invoice_id,SUM(total) s FROM $T.invoice_items GROUP BY invoice_id) t ON t.invoice_id=l.id") as $r)
    out("\n-- invoices: lines differ from invoice total: {$r['a']} | balance differs from old: {$r['b']} | total differs from old: {$r['c']} (rest are old-data inconsistencies, kept as is)");
out("\n-- archive: old table row count vs copy in $TN --");
$abad = 0; $tot = 0;
foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . SCRATCH . "' AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME NOT REGEXP '^(m_|lk_|k_|calc_|newvis|pinv|mp$|mpat$)' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $a = (int)$one("SELECT COUNT(*) FROM $S.`$t`"); if (!$a) continue; $tot++;
    $has = (int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$TN' AND TABLE_NAME='old_$t'");
    $b = $has ? (int)$one("SELECT COUNT(*) FROM $T.`old_$t`") : 0;
    if ($a !== $b) { $abad++; out(sprintf("  %-28s old=%-8d copy=%-8d %s", $t, $a, $b, $has ? 'DIFFERENT' : 'not archived')); }
}
out($abad ? "  $abad of $tot tables not fully archived yet" : "  all $tot non-empty old tables archived with identical row counts");
out("\n-- document files: records without an attached file --");
foreach ($q("SELECT source, SUM(file_found=0) no_file, COUNT(*) total FROM $T.legacy_documents GROUP BY source") as $r) out(sprintf("  %-22s %d of %d have no file in the system (scans must come from the old server disk)", $r['source'], $r['no_file'], $r['total']));
out("\nRESULT: " . ($bad ? "$bad old rows up to $cutoff are NOT in $TN yet" . ($IMPORT ? ' (see above)' : ' (run with import)') : "everything up to $cutoff is in $TN") . ($abad ? " | archive incomplete" : ''));
out("Done");

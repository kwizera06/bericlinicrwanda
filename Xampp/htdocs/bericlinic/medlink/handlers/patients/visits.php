<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/patients/visits.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/activity_log.php';
require_once __DIR__ . '/../../includes/referral_schema.php';
require_once __DIR__ . '/../../includes/insurance_limits.php';
require_once __DIR__ . '/../../includes/billing-calc.php';
require_once __DIR__ . '/../../includes/duty_status.php';
require_once __DIR__ . '/../../includes/record_lock.php';
require_once __DIR__ . '/../../includes/dept_scope.php';
require_once __DIR__ . '/../../includes/clinical_guard.php'; // a closed visit cannot be sent / routed again
if (!$pdo->inTransaction()) record_lock_schema($pdo);

function jsonResponse($data, $status = 200) { http_response_code($status); echo json_encode($data); exit(); }
function success($data = null, $msg = 'Success', $status = 200) { jsonResponse(['success'=>true,'message'=>$msg,'data'=>$data], $status); }
function error($msg, $status = 400) { jsonResponse(['success'=>false,'message'=>$msg], $status); }

/** Completed consultations, one row per visit x department: (visit_id, department_id, patient_id, done_at, done_date).
 *  A consultation counts once a doctor completed it, whatever the visit became afterwards; a visit marked done without a
 *  completed consultation record (older data) counts on its own department. Cancelled visits never count. */
function dq_done_rows_sql(): string {
    return "SELECT c.visit_id, c.department_id, v.patient_id, COALESCE(c.completed_at, c.updated_at, v.visit_date) AS done_at,
                   DATE(COALESCE(c.completed_at, c.updated_at, v.visit_date)) AS done_date
              FROM consultations c JOIN visits v ON v.id = c.visit_id
             WHERE c.status = 'completed' AND v.status <> 'cancelled'
            UNION ALL
            SELECT v.id, v.department_id, v.patient_id, COALESCE(v.completed_at, v.updated_at, v.visit_date), DATE(COALESCE(v.completed_at, v.updated_at, v.visit_date))
              FROM visits v
             WHERE v.consultation_status = 'done' AND v.status <> 'cancelled'
               AND NOT EXISTS (SELECT 1 FROM consultations c2 WHERE c2.visit_id = v.id AND c2.department_id = v.department_id AND c2.status = 'completed')";
}
/** Row details for the Completed tab, keyed "visit_id|department_id" (department = where the consultation was done). */
function dq_done_details(PDO $pdo, array $pairs): array {
    if (!$pairs) return [];
    $vids = implode(',', array_unique(array_map(fn($p) => (int)$p['visit_id'], $pairs)));
    $want = []; foreach ($pairs as $p) $want[$p['visit_id'] . '|' . $p['department_id']] = $p;
    $q = $pdo->query("
        SELECT v.id, v.id AS visit_id, v.visit_no, v.queue_no, v.consultation_status, v.patient_id, v.visit_date, v.created_at,
               d.department_id, v.payment_type, v.insurance_id, v.tariff_category, v.chief_complaint, v.closed_at,
               CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no, p.phone AS patient_phone,
               c.diagnosis, COALESCE(c.doctor_name, v.doctor_name) AS doctor_name, c.doctor_id, c.id AS consultation_id, c.completed_at AS done_at,
               dd.name AS department_name,
               (SELECT COUNT(*) FROM invoices bi WHERE bi.visit_id = v.id AND bi.status NOT IN ('cancelled','void')) AS invoice_count,
               (SELECT COUNT(*) FROM invoices bi WHERE bi.visit_id = v.id AND bi.status NOT IN ('paid','cancelled','void')) AS unpaid_count,
               (SELECT GROUP_CONCAT(bi.invoice_no ORDER BY bi.id SEPARATOR ', ') FROM invoices bi WHERE bi.visit_id = v.id AND bi.status = 'paid') AS paid_invoice_nos,
               COALESCE(ic.id, v.insurance_id) AS company_id, COALESCE(ic.name, '') AS company_name,
               COALESCE(ip.name, '') AS package_name, COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, 100) AS copayment_percentage
          FROM visits v
          JOIN (SELECT DISTINCT visit_id, department_id FROM consultations WHERE visit_id IN ($vids)
                UNION SELECT id, department_id FROM visits WHERE id IN ($vids)) d ON d.visit_id = v.id
          JOIN patients p ON p.id = v.patient_id
          LEFT JOIN departments dd ON dd.id = d.department_id
          LEFT JOIN consultations c ON c.id = (SELECT c3.id FROM consultations c3 WHERE c3.visit_id = v.id AND c3.department_id = d.department_id ORDER BY (c3.status = 'completed') DESC, c3.id DESC LIMIT 1)
          LEFT JOIN patient_insurance pi ON pi.id = (SELECT x.id FROM patient_insurance x WHERE x.patient_id = v.patient_id AND (x.id = v.insurance_id OR x.company_id = v.insurance_id) ORDER BY x.id DESC LIMIT 1)
          LEFT JOIN patient_insurance pi_fallback ON pi_fallback.id = (SELECT y.id FROM patient_insurance y WHERE y.patient_id = v.patient_id AND y.is_primary = 1 ORDER BY y.id DESC LIMIT 1) AND pi.id IS NULL
          LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pi_fallback.company_id, v.insurance_id)
          LEFT JOIN insurance_packages ip ON ip.id = COALESCE(pi.package_id, pi_fallback.package_id)
         WHERE v.id IN ($vids)");
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $r['visit_id'] . '|' . $r['department_id'];
        if (isset($want[$k]) && !isset($out[$k])) $out[$k] = $r;
    }
    return $out;
}

// Generate unique visit number: VIS-YYYYMMDD-XXXX
function generateVisitNo(PDO $pdo): string {
    $date   = date('Ymd');
    $prefix = "VIS-{$date}-";
    $stmt   = $pdo->prepare("SELECT visit_no FROM visits WHERE visit_no LIKE ? ORDER BY visit_no DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -4) + 1) : 1;
    return $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);
}

// Saves company/plan/member no. on the patient's insurance rows (used when a visit is opened or its insurance edited).
function saveVisitInsurance(PDO $pdo, int $pid, int $insId, array $input, bool $primary = true): int {
    $planId = !empty($input['insurance_plan_id']) ? (int)$input['insurance_plan_id'] : null;
    // Typed coverage %: reuse (or create once) a "Custom N%" plan for this company so billing keeps reading the plan's copay.
    if (isset($input['coverage_percent']) && $input['coverage_percent'] !== '' && is_numeric($input['coverage_percent'])) {
        $cov = round((float)$input['coverage_percent'], 2);
        if ($cov < 0 || $cov > 100) error('Coverage % must be between 0 and 100', 422);
        $code = 'CUSTOM-' . $insId . '-' . str_replace('.', '_', (string)$cov);
        $q = $pdo->prepare("SELECT id FROM insurance_packages WHERE code = ?");
        $q->execute([$code]);
        $planId = $q->fetchColumn();
        if (!$planId) {
            $pdo->prepare("INSERT INTO insurance_packages (company_id, name, code, coverage_limit, copayment_percentage, effective_date, covered_services, exclusions, status, notes) VALUES (?, ?, ?, 0, ?, CURDATE(), '', '', 'active', 'Auto-created from Open Visit')")
                ->execute([$insId, "Custom {$cov}% coverage", $code, 100 - $cov]);
            $planId = (int)$pdo->lastInsertId();
        }
        $planId = (int)$planId;
    }
    $memNum = trim($input['member_number'] ?? '');
    // One row per (patient, company): switching company must not rewrite the old company's row,
    // because earlier visits resolve their company/plan/member no. through it.
    $exist  = $pdo->prepare("SELECT id FROM patient_insurance WHERE patient_id = ? AND company_id = ? ORDER BY is_primary DESC, id DESC LIMIT 1");
    $exist->execute([$pid, $insId]);
    $existId = $exist->fetchColumn();
    if ($existId) {
        $pdo->prepare("UPDATE patient_insurance SET package_id = COALESCE(?, package_id), member_number = COALESCE(NULLIF(?, ''), member_number), principal_member_name = COALESCE(?, principal_member_name), principal_phone = COALESCE(?, principal_phone), principal_member_number = COALESCE(?, principal_member_number), employer_name = COALESCE(?, employer_name), is_primary = IF(?, 1, is_primary), status = 'active' WHERE id = ?")
             ->execute([$planId, $memNum, isset($input['principal_member_name']) ? trim($input['principal_member_name']) : null, isset($input['principal_phone']) ? trim($input['principal_phone']) : null, isset($input['principal_member_number']) ? trim($input['principal_member_number']) : null, isset($input['employer_name']) ? trim($input['employer_name']) : null, (int)$primary, $existId]);
        if ($primary) $pdo->prepare("UPDATE patient_insurance SET is_primary = 0 WHERE patient_id = ? AND id <> ?")->execute([$pid, $existId]);
        return (int)$existId;
    } else {
        if ($primary) $pdo->prepare("UPDATE patient_insurance SET is_primary = 0 WHERE patient_id = ?")->execute([$pid]);
        $pdo->prepare("INSERT INTO patient_insurance (patient_id, company_id, package_id, policy_number, member_number, principal_member_name, principal_phone, principal_member_number, employer_name, policy_start_date, policy_end_date, is_primary, status)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), '9999-12-31', ?, 'active')")
             ->execute([$pid, $insId, $planId, 'POL-' . $pid . '-' . date('Ymd'), $memNum, trim($input['principal_member_name'] ?? ''), trim($input['principal_phone'] ?? ''), trim($input['principal_member_number'] ?? ''), trim($input['employer_name'] ?? ''), (int)$primary]);
        return (int)$pdo->lastInsertId();
    }
}

// Links the visit's extra insurers (several insurances per visit; the cashier assigns one to each invoice at invoicing). Replaces any earlier list.
function saveVisitExtras(PDO $pdo, int $visitId, int $pid, int $primaryCompany, int $primaryPi, array $input): void {
    $pdo->prepare("DELETE FROM visit_insurances WHERE visit_id = ?")->execute([$visitId]);
    $extras = array_filter((array)($input['extra_insurances'] ?? []), fn($x) => !empty($x['insurance_id']) && (int)$x['insurance_id'] !== $primaryCompany);
    if (!$extras) return;
    $link = $pdo->prepare("INSERT IGNORE INTO visit_insurances (visit_id, patient_insurance_id) VALUES (?, ?)");
    $link->execute([$visitId, $primaryPi]);
    foreach ($extras as $x) {
        $link->execute([$visitId, saveVisitInsurance($pdo, $pid, (int)$x['insurance_id'], ['insurance_plan_id' => $x['insurance_plan_id'] ?? null, 'coverage_percent' => $x['coverage_percent'] ?? null, 'member_number' => $x['member_number'] ?? ''], false)]);
    }
}

// Validate insurance for a patient: returns status + note
function checkInsurance(PDO $pdo, int $patientId): array {
    $stmt = $pdo->prepare("
        SELECT pi.id, pi.company_id, pi.package_id, pi.member_number,
               pi.status AS ins_status, pi.policy_end_date,
               ic.name AS company_name, ic.code AS company_code,
               ip.name AS package_name, ip.code AS package_code,
               ip.coverage_limit, ip.copayment_percentage
        FROM patient_insurance pi
        JOIN insurance_companies ic ON ic.id = pi.company_id
        LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
        WHERE pi.patient_id = ?
        ORDER BY pi.is_primary DESC, pi.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$patientId]);
    $ins = $stmt->fetch();

    if (!$ins) {
        return ['has_insurance' => false, 'insurance_status' => null, 'insurance_id' => null, 'insurance_data' => null];
    }

    $coverage = null;
    // Policy end date is deliberately ignored: an 'active' policy stays valid even past its end date (hospital rule)
    if ($ins['ins_status'] === 'active') {
        $status = 'valid';
        $note   = "Valid — {$ins['company_name']} (" . ($ins['package_name'] ?: 'No package') . ")";
        $coverage = ins_limit_status($pdo, $patientId, (int)$ins['company_id'], (int)$ins['id'], (float)($ins['coverage_limit'] ?? 0));
    } else {
        $status = 'not_covered';
        $note   = "{$ins['company_name']} policy status: {$ins['ins_status']}";
    }

    return [
        'has_insurance'    => true,
        'insurance_status' => $status,
        'insurance_id'     => (int)$ins['id'],
        'insurance_note'   => $note,
        'insurance_data'   => $ins,
        'coverage'         => $coverage
    ];
}

// Departments a visit is in right now: main department, pending referrals, and departments with a live consultation fee
function visitDeptIds(PDO $pdo, int $visitId): array {
    $q = $pdo->prepare("SELECT department_id FROM visits WHERE id = ? AND department_id IS NOT NULL
        UNION SELECT department_id FROM visit_department_history WHERE visit_id = ? AND status IN ('pending','in_progress')
        UNION SELECT COALESCE(i.department_id, v.department_id) FROM invoices i JOIN invoice_items ii ON ii.invoice_id = i.id JOIN visits v ON v.id = i.visit_id
              WHERE i.visit_id = ? AND i.status <> 'cancelled' AND ii.category = 'consultation'");
    $q->execute([$visitId, $visitId, $visitId]);
    return array_values(array_unique(array_filter(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)))));
}

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

try {

// ===== GET =====
if ($method === 'GET') {

    // GET /visits?action=departments — list all departments
    if (isset($_GET['action']) && $_GET['action'] === 'departments') {
        // visit_kind 'hidden' = support departments (admin, finance, stores...) that never receive patients
        $stmt = $pdo->query("SELECT id, name, visit_kind FROM departments WHERE visit_kind <> 'hidden'" . (isset($_GET['active']) ? " AND is_active = 1" : "") . " ORDER BY name ASC");
        success($stmt->fetchAll());
    }

    // GET /visits?action=consult_rule&department_id=X&(patient_id=Y | visit_id=Z) — 3/14-day consultation fee rule + allowed fees
    if (isset($_GET['action']) && $_GET['action'] === 'consult_rule') {
        $deptId = (int)($_GET['department_id'] ?? 0);
        $vid = (int)($_GET['visit_id'] ?? 0);
        $pid = (int)($_GET['patient_id'] ?? 0);
        if ($vid) { $q = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?"); $q->execute([$vid]); $pid = (int)$q->fetchColumn(); }
        if (!$deptId || !$pid) error('department_id and patient_id (or visit_id) are required', 422);
        $r = consultRule($pdo, $pid, $deptId, $vid, !empty($_GET['ignore_rule']));
        $r['company_id'] = consultCompanyId($pdo, $vid, (int)($_GET['insurance_id'] ?? 0));   // 0 = self pay: standard prices
        // region of the open visit, or of the patient for a new one (used for self pay only)
        $tq = $pdo->prepare($vid ? "SELECT tariff_category FROM visits WHERE id = ?" : "SELECT tariff_category FROM patients WHERE id = ?");
        $tq->execute([$vid ?: $pid]);
        $r['services'] = consultServicesFor($pdo, $deptId, $r['rule'], $r['company_id'], (string)$tq->fetchColumn());
        $r['can_edit_price'] = consultCanEditPrice($pdo);
        $nm = $pdo->prepare("SELECT name FROM insurance_companies WHERE id = ?"); $nm->execute([$r['company_id']]);
        $r['company_name'] = $r['company_id'] ? (string)$nm->fetchColumn() : '';
        $r['current'] = null;
        if ($vid) {
            $c = $pdo->prepare("SELECT ii.service_id, i.invoice_no, (i.paid_amount > 0 OR i.status = 'paid') AS paid FROM invoices i JOIN invoice_items ii ON ii.invoice_id = i.id JOIN visits v ON v.id = i.visit_id
                                WHERE i.visit_id = ? AND i.status <> 'cancelled' AND ii.category = 'consultation' AND COALESCE(i.department_id, v.department_id) = ? ORDER BY i.id DESC LIMIT 1");
            $c->execute([$vid, $deptId]);
            $r['current'] = $c->fetch() ?: null;
        }
        success($r);
    }

    // GET /visits?action=visit_departments&visit_id=X — services (departments) the visit is in, main one first ("Dep" button on Open Visit)
    if (isset($_GET['action']) && $_GET['action'] === 'visit_departments') {
        $vid = (int)($_GET['visit_id'] ?? 0);
        ensure_referral_schema($pdo);
        $main = $pdo->prepare("SELECT department_id FROM visits WHERE id = ?"); $main->execute([$vid]); $main = (int)$main->fetchColumn();
        $ids = visitDeptIds($pdo, $vid);
        usort($ids, fn($a, $b) => ($b === $main) <=> ($a === $main));
        success($ids);
    }

    // GET /visits?action=consult_all — every active consultation service (full + follow-up), for the Invoicing edit dropdown
    if (isset($_GET['action']) && $_GET['action'] === 'consult_all') {
        success(consultServicesFor($pdo, 0, 'full'));
    }

    // GET /visits?action=extra_insurers&visit_id=X — the visit's additional insurers (primary excluded), to prefill the Change Insurance modal
    if (isset($_GET['action']) && $_GET['action'] === 'extra_insurers') {
        $vid = (int)($_GET['visit_id'] ?? 0);
        $pc = $pdo->prepare("SELECT insurance_id FROM visits WHERE id = ?");
        $pc->execute([$vid]);
        $primary = (int)$pc->fetchColumn();
        $rows = array_values(array_filter(visitInsurers($pdo, $vid), fn($r) => (int)$r['company_id'] !== $primary));
        success($rows);
    }

    // GET /visits?action=users_by_dept&department_id=X — list users in a department
    if (isset($_GET['action']) && $_GET['action'] === 'users_by_dept') {
        $deptId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
        if (!$deptId) error('department_id is required', 422);
        $clin = "'doctor','nurse','specialist','surgeon','midwife','clinical_officer','consultant','clinical_director'";
        $stmt = $pdo->prepare("
            SELECT u.id, u.first_name, u.last_name, u.username, u.email, u.role,
                   r.name AS role_name,
                   (SELECT COUNT(*) FROM consultations c
                      JOIN visits v ON v.id = c.visit_id AND v.department_id = c.department_id
                     WHERE c.doctor_id = u.id
                       AND v.status IN ('open', 'in_progress')
                       AND v.consultation_status IN ('waiting', 'in_consultation', 'now_serving')
                       AND v.visit_date >= CURDATE() AND v.visit_date < CURDATE() + INTERVAL 1 DAY) AS queue_count
            FROM users u
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE u.department_id = ?
              AND u.is_active = 1
              AND u.is_blocked = 0
              AND (r.slug IN ($clin) OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r2 ON r2.id = ur.role_id WHERE ur.user_id = u.id AND r2.slug IN ($clin)))
            ORDER BY u.first_name, u.last_name
        ");
        $stmt->execute([$deptId]);
        $users = $stmt->fetchAll();
        $duty = duty_on_duty_map($pdo, array_column($users, 'id'));
        foreach ($users as &$u) $u['on_duty'] = !empty($duty[(int)$u['id']]);
        unset($u);
        usort($users, fn($x, $y) => $y['on_duty'] <=> $x['on_duty']); // on duty first (stable order otherwise)
        success($users);
    }

    // GET /visits?action=lab_only_visits — patients who came only for lab tests (visit in the Laboratory department), for the nurse. No amounts.
    if (isset($_GET['action']) && $_GET['action'] === 'lab_only_visits') {
        $labDept = (int)$pdo->query("SELECT id FROM departments WHERE code = 'LAB' OR name LIKE 'Laboratory%' ORDER BY (code = 'LAB') DESC, id LIMIT 1")->fetchColumn();
        if (!$labDept) success([]);
        $days = min(60, max(1, (int)($_GET['days'] ?? 7)));
        $q = $pdo->prepare("
            SELECT v.id, v.visit_no, v.patient_id, v.visit_date, v.created_at, v.status AS visit_status,
                   p.patient_no, CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.gender, p.date_of_birth, p.phone,
                   (SELECT COUNT(*) FROM medical_orders mo WHERE mo.visit_id = v.id AND mo.order_type = 'lab' AND mo.status NOT IN ('cancelled','no_sample')) AS tests,
                   (SELECT COUNT(*) FROM medical_orders mo WHERE mo.visit_id = v.id AND mo.order_type = 'lab' AND mo.status = 'completed') AS done,
                   " . payStatusSql('v.id', "ii.category IN ('lab','laboratory')", 'pay') . "
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            WHERE v.department_id = ? AND v.status <> 'cancelled' AND v.visit_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
            ORDER BY v.id DESC LIMIT 200");
        $q->execute([$labDept, $days]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) unset($r['pay_balance']);
        unset($r);
        success($rows);
    }

    // GET /visits?action=department_queue&department_id=X — queue of patients for a department
    if (isset($_GET['action']) && $_GET['action'] === 'department_queue') {
        // department_id=all (admin view) = every department; $deptId 0 disables the filter below
        $allDepts = ($_GET['department_id'] ?? '') === 'all';
        $deptId = $allDepts ? 0 : (isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0);
        if (ds_dept($pdo) !== null) { $allDepts = false; $deptId = ds_dept($pdo); }   // a doctor: their own department only
        if (!$deptId && ds_dept($pdo) === 0) error('You have no department yet. Ask an administrator to assign one.', 403);
        $given = ds_dept($pdo) !== null ? ds_given($pdo) : '0';   // patients an administrator gave to this doctor are listed too
        if (!$deptId && !$allDepts) error('department_id is required', 422);
        
        // Date range support (defaults to today if not provided)
        $dateFrom = isset($_GET['date_from']) && $_GET['date_from'] ? $_GET['date_from'] : date('Y-m-d');
        $dateTo = isset($_GET['date_to']) && $_GET['date_to'] ? $_GET['date_to'] : date('Y-m-d');
        
        ensure_referral_schema($pdo);
        // Nurse Portal (nurse=1), also listed until their vital signs are recorded:
        //  - a nursing patient, even if another department already finished;
        //  - a patient of today who already went through (consultation done / visit completed) without vital signs, when the
        //    department uses the nurse's vital signs. A closed visit is locked, so it cannot come back.
        $nurseExtra = ($allDepts && !empty($_GET['nurse'])) ? 'OR ' . cg_needs_vitals_sql('v') . "
                   OR (v.closed_at IS NULL AND v.status <> 'cancelled' AND d.id IS NOT NULL
                       AND (v.visit_date = CURDATE() OR DATE(v.queued_at) = CURDATE())
                       AND d.name NOT REGEXP 'minor *surg|dental|dentist|physio|laborator|reception|radiolog|imaging|pharmac'
                       AND NOT EXISTS (SELECT 1 FROM vital_signs_records tv WHERE tv.visit_id = v.id)
                       AND NOT EXISTS (SELECT 1 FROM inpatient_vitals ti WHERE ti.visit_id = v.id))" : '';
        // Waiting list — patients in queue assigned to this dept (all active, no date limit)
        $waiting = $pdo->prepare("
            SELECT v.id, v.visit_no, v.queue_no, v.queued_at, v.created_at, v.consultation_status,
                   v.patient_id, v.department_id, v.visit_date, v.payment_type, v.insurance_id, v.tariff_category,
                   v.doctor_id, v.doctor_name, v.chief_complaint,
                   (SELECT h.priority FROM visit_department_history h WHERE h.visit_id = v.id AND h.department_id = v.department_id ORDER BY h.id DESC LIMIT 1) AS referral_priority,
                   v.updated_at AS consultation_started_at,
                   d.name AS department_name,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                   p.patient_no, p.gender, p.date_of_birth, p.phone, p.allergies,
                   v.status AS visit_status,
                   (SELECT COUNT(*) FROM vital_signs_records vr WHERE vr.visit_id = v.id) + (SELECT COUNT(*) FROM inpatient_vitals iv WHERE iv.visit_id = v.id) AS vitals_count,
                   COALESCE(ic.id, v.insurance_id) AS company_id,
                   COALESCE(ic.name, '') AS company_name,
                   COALESCE(ip.name, '') AS package_name,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, 100) AS copayment_percentage
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id
            LEFT JOIN patient_insurance pi ON pi.patient_id = v.patient_id AND (pi.id = v.insurance_id OR pi.company_id = v.insurance_id)
            LEFT JOIN patient_insurance pi_fallback ON pi_fallback.patient_id = v.patient_id AND pi_fallback.is_primary = 1 AND pi.id IS NULL
            LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pi_fallback.company_id, v.insurance_id)
            LEFT JOIN insurance_packages ip ON ip.id = COALESCE(pi.package_id, pi_fallback.package_id)
            WHERE (? = 0 OR v.department_id = ? OR v.id IN ($given) OR EXISTS (SELECT 1 FROM visit_department_history x WHERE x.visit_id = v.id AND x.department_id = ? AND x.status IN ('pending','in_progress')))
              AND ((v.status IN ('open', 'in_progress')
                   OR (v.status = 'completed' AND v.consultation_status IN ('waiting', 'in_consultation', 'now_serving')))
                   AND (v.consultation_status IS NULL OR v.consultation_status IN ('', 'waiting', 'in_consultation', 'now_serving'))
                   -- another service of the same visit still pending for this department, even if the main one is done
                   OR (? <> 0 AND v.status <> 'cancelled' AND EXISTS (SELECT 1 FROM visit_department_history y WHERE y.visit_id = v.id AND y.department_id = ? AND y.status IN ('pending','in_progress')))
                   $nurseExtra)
            ORDER BY v.queue_no ASC, v.queued_at ASC, v.created_at ASC
        ");
        $waiting->execute([$deptId, $deptId, $deptId, $deptId, $deptId]);
        $baseList = $waiting->fetchAll();

        // A patient referred to several departments waits in each one: add a row per extra pending department
        $waitingList = [];
        $pendDepts = [];
        if ($baseList) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $baseList));
            $hq = $pdo->query("SELECT h.visit_id, h.department_id, h.status, d.name, (SELECT CONCAT(u.first_name, ' ', u.last_name) FROM users u WHERE u.id = h.assigned_to) AS doctor FROM visit_department_history h JOIN departments d ON d.id = h.department_id WHERE h.status IN ('pending','in_progress') AND h.visit_id IN ($ids)");
            foreach ($hq->fetchAll() as $h) $pendDepts[$h['visit_id']][] = $h;
        }
        foreach ($baseList as $v) {
            if (!$deptId || (int)$v['department_id'] === $deptId || in_array((string)$v['id'], explode(',', $given), true)) $waitingList[] = $v;
            foreach ($pendDepts[$v['id']] ?? [] as $h) {
                if ((int)$h['department_id'] === (int)$v['department_id'] || ($deptId && (int)$h['department_id'] !== $deptId)) continue;
                $waitingList[] = array_merge($v, ['department_id' => (int)$h['department_id'], 'department_name' => $h['name'], 'consultation_status' => $h['status'] === 'in_progress' ? 'in_consultation' : 'waiting', 'doctor_name' => $h['doctor']]);
            }
        }

        // Consultation & Diagnosis (department.php sends consult_queue=1): Minor Surgery and Nursing patients are served by the nurses
        // (Nurse Portal / Procedures), not in the doctors' waiting queue. Other pages using this list are not filtered.
        if (!empty($_GET['consult_queue'])) {
            $waitingList = array_values(array_filter($waitingList, fn($r) => !preg_match('/minor\s*surg|\bnursing\b/i', (string)($r['department_name'] ?? ''))));
        }

        // Separate waiting vs in_consultation vs now_serving
        $waitingPatients = [];
        $inConsultationPatients = [];
        $currentServing = null;
        foreach ($waitingList as $v) {
            if ($v['consultation_status'] === 'now_serving') {
                $inConsultationPatients[] = $v;
                $currentServing = $v;
            } else if ($v['consultation_status'] === 'in_consultation') {
                $inConsultationPatients[] = $v;
            } else {
                $waitingPatients[] = $v;
            }
        }

        // Completed: every consultation a doctor completed (one per visit x department), whatever happened to the visit
        // afterwards (lab results, transfer, payment...). Grouped by PATIENT: one row each, on their latest completed visit,
        // with visits_count; the patient's file (action=patient_completed) lists all their visits.
        // done_per>0 = paging over patients (done_page, 1-based); done_per=all = every patient; none = newest 300.
        // done_q = search (name, patient no, phone, visit no, diagnosis, doctor): searches ALL dates, so a returning patient is found.
        // done_dept = department id.
        $doneAll = ($_GET['done_per'] ?? '') === 'all';
        $donePer = max(0, min(200, (int)($_GET['done_per'] ?? 0)));
        $doneLimit = $doneAll ? '1000000' : ($donePer ? (max(1, (int)($_GET['done_page'] ?? 1)) - 1) * $donePer . ',' . $donePer : '300');
        $q = trim((string)($_GET['done_q'] ?? ''));
        $dn = (int)trim((string)($_GET['done_dept'] ?? ''));
        $where = ["(? = 0 OR r.department_id = ? OR r.visit_id IN ($given))"]; $args = [$deptId, $deptId];
        if ($dn) { $where[] = 'r.department_id = ?'; $args[] = $dn; }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = "(EXISTS (SELECT 1 FROM patients sp WHERE sp.id = r.patient_id AND (CONCAT(sp.first_name,' ',sp.last_name) LIKE ? OR sp.patient_no LIKE ? OR sp.phone LIKE ?))
                OR EXISTS (SELECT 1 FROM visits sv WHERE sv.id = r.visit_id AND (sv.visit_no LIKE ? OR sv.chief_complaint LIKE ?))
                OR EXISTS (SELECT 1 FROM consultations sc WHERE sc.visit_id = r.visit_id AND sc.department_id = r.department_id AND (sc.diagnosis LIKE ? OR sc.doctor_name LIKE ?)))";
            array_push($args, $like, $like, $like, $like, $like, $like, $like);
        } else {
            $where[] = 'r.done_date >= ? AND r.done_date <= ?'; array_push($args, $dateFrom, $dateTo);
        }
        $rowsSql = 'SELECT r.* FROM (' . dq_done_rows_sql() . ') r WHERE ' . implode(' AND ', $where);
        // tile / tab count = completed consultations; pager = patients
        $cnt = $pdo->prepare("SELECT COUNT(*) AS n, COUNT(DISTINCT r.patient_id) AS p FROM ($rowsSql) r");
        $cnt->execute($args);
        $counts = $cnt->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'p' => 0];
        $doneList = [];
        // done_flat=1 (Patient Board): every completed consultation is its own row too, newest first, even without a search
        if ($q !== '' || !empty($_GET['done_flat'])) {
            // a search (or done_flat) shows every time the patient came: one row per completed consultation, newest first
            $counts['p'] = $counts['n'];
            $sq = $pdo->prepare("SELECT r.visit_id, r.department_id, r.patient_id, r.done_at FROM ($rowsSql) r ORDER BY r.done_at DESC, r.visit_id DESC LIMIT $doneLimit");
            $sq->execute($args);
            $hits = $sq->fetchAll(PDO::FETCH_ASSOC);
            $det = $hits ? dq_done_details($pdo, $hits) : [];
            foreach ($hits as $h) {
                $row = $det[$h['visit_id'] . '|' . $h['department_id']] ?? null;
                if ($row) $doneList[] = array_merge($row, ['visits_count' => 1, 'records_count' => 1]);
            }
            $patients = [];
        } else {
            $pg = $pdo->prepare("SELECT r.patient_id, MAX(r.done_at) AS last_done, COUNT(*) AS n FROM ($rowsSql) r GROUP BY r.patient_id ORDER BY last_done DESC LIMIT $doneLimit");
            $pg->execute($args);
            $patients = $pg->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($patients) {
            // the latest completed consultation of each patient on this page (same filters)
            $pids = implode(',', array_map(fn($p) => (int)$p['patient_id'], $patients));
            $lq = $pdo->prepare("SELECT r.visit_id, r.department_id, r.patient_id, r.done_at FROM ($rowsSql) r WHERE r.patient_id IN ($pids) ORDER BY r.done_at DESC, r.visit_id DESC");
            $lq->execute($args);
            $latest = [];
            foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) $latest[(int)$r['patient_id']] ??= $r;
            // all completed visits of these patients (any date, same department scope), for the "N visits" badge
            $aq = $pdo->prepare("SELECT r.patient_id, COUNT(DISTINCT r.visit_id) AS v, COUNT(*) AS n FROM (" . dq_done_rows_sql() . ") r WHERE (? = 0 OR r.department_id = ?) AND r.patient_id IN ($pids) GROUP BY r.patient_id");
            $aq->execute([$deptId, $deptId]);
            $allCount = []; foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $a) $allCount[(int)$a['patient_id']] = $a;
            $det = dq_done_details($pdo, array_values($latest));
            foreach ($patients as $p) {
                $l = $latest[(int)$p['patient_id']] ?? null;
                $row = $l ? ($det[$l['visit_id'] . '|' . $l['department_id']] ?? null) : null;
                if (!$row) continue;
                $row['visits_count'] = (int)($allCount[(int)$p['patient_id']]['v'] ?? 1);    // different visits
                $row['records_count'] = (int)($allCount[(int)$p['patient_id']]['n'] ?? 1);   // completed consultations (a visit seen by 2 departments = 2)
                $doneList[] = $row;
            }
        }

        success([
            'waiting' => $waitingPatients,
            'in_consultation' => $inConsultationPatients,
            'done' => $doneList,
            'current_serving' => $currentServing,
            'stats' => [
                'waiting' => count($waitingPatients),
                'in_consultation' => count($inConsultationPatients),
                'done_today' => (int)$counts['n'],      // completed consultations in the range / search
                'done_patients' => (int)$counts['p']    // patients (one row each in the Completed tab)
            ]
        ]);
    }

    // GET ?action=patient_completed&patient_id=X&department_id=Y|all — the patient's file: every completed consultation, newest first
    if (isset($_GET['action']) && $_GET['action'] === 'patient_completed') {
        $pid = (int)($_GET['patient_id'] ?? 0);
        if (!$pid) error('patient_id required', 422);
        $dep = ($_GET['department_id'] ?? '') === 'all' ? 0 : (int)($_GET['department_id'] ?? 0);
        if (ds_dept($pdo) !== null) $dep = ds_dept($pdo) ?: -1;   // a doctor: their own department only
        $q = $pdo->prepare("SELECT r.visit_id, r.department_id, r.patient_id, r.done_at FROM (" . dq_done_rows_sql() . ") r
                            WHERE r.patient_id = ? AND (? = 0 OR r.department_id = ?) ORDER BY r.done_at DESC, r.visit_id DESC");
        $q->execute([$pid, $dep, $dep]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $det = dq_done_details($pdo, $rows);
        $out = [];
        foreach ($rows as $r) {
            $k = $r['visit_id'] . '|' . $r['department_id'];
            if (isset($det[$k])) $out[] = array_merge($det[$k], ['done_at' => $r['done_at']]);   // date shown = date the consultation was completed
        }
        success($out);
    }

    // GET /visits?action=lab_pending&department_id=X|all — visits with lab orders still ordered/in progress (any date)
    if (isset($_GET['action']) && $_GET['action'] === 'lab_pending') {
        $allDepts = ($_GET['department_id'] ?? '') === 'all';
        $deptId = $allDepts ? 0 : (int)($_GET['department_id'] ?? 0);
        // Non-admin users with a department are locked to it, whatever the client sends
        $ud = $_SESSION['user_data'] ?? [];
        $isAdm = !empty($ud['is_admin']) || in_array(strtolower($ud['role'] ?? ''), ['admin','administrator'], true)
            || in_array('admin', $ud['role_slugs'] ?? [], true) || in_array('administrator', $ud['role_slugs'] ?? [], true)
            || in_array(strtolower($_SESSION['user_role'] ?? ''), ['admin','administrator'], true);
        $ownDept = (int)($ud['department_id'] ?? 0);
        if (!$ownDept && !empty($_SESSION['user_id'])) {
            $o = $pdo->prepare('SELECT department_id FROM users WHERE id = ?');
            $o->execute([(int)$_SESSION['user_id']]);
            $ownDept = (int)$o->fetchColumn();
        }
        if (!$isAdm && $ownDept) { $allDepts = false; $deptId = $ownDept; }
        if (ds_dept($pdo) !== null) { $allDepts = false; $deptId = ds_dept($pdo); }   // a doctor: their own department only
        if (!$deptId && !$allDepts) error('department_id is required', 422);
        $q = $pdo->prepare("
            SELECT v.id, v.visit_no, v.visit_date, v.patient_id, v.doctor_name,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
                   d.name AS department_name,
                   COUNT(mo.id) AS pending_count,
                   GROUP_CONCAT(mo.description ORDER BY mo.id SEPARATOR ', ') AS tests,
                   MIN(mo.ordered_at) AS ordered_at
            FROM medical_orders mo
            JOIN visits v ON v.id = mo.visit_id
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id
            WHERE mo.order_type = 'lab' AND mo.status IN ('ordered','in_progress')
              AND v.status <> 'cancelled' AND (? = 0 OR v.department_id = ?)
            GROUP BY v.id
            ORDER BY ordered_at DESC
            LIMIT 200
        ");
        $q->execute([$deptId, $deptId]);
        success($q->fetchAll());
    }

    // GET /visits?action=lab_results&department_id=X|all — resulted lab/radiology orders of visits whose consultation is not closed yet
    if (isset($_GET['action']) && $_GET['action'] === 'lab_results') {
        $deptId = ($_GET['department_id'] ?? '') === 'all' ? 0 : (int)($_GET['department_id'] ?? 0);
        $ud = $_SESSION['user_data'] ?? [];
        $isAdm = !empty($ud['is_admin']) || in_array(strtolower($ud['role'] ?? ''), ['admin','administrator'], true)
            || in_array('admin', $ud['role_slugs'] ?? [], true) || in_array('administrator', $ud['role_slugs'] ?? [], true)
            || in_array(strtolower($_SESSION['user_role'] ?? ''), ['admin','administrator'], true);
        $ownDept = (int)($ud['department_id'] ?? 0);
        if (!$ownDept && !empty($_SESSION['user_id'])) {
            $o = $pdo->prepare('SELECT department_id FROM users WHERE id = ?');
            $o->execute([(int)$_SESSION['user_id']]);
            $ownDept = (int)$o->fetchColumn();
        }
        if (!$isAdm && $ownDept) $deptId = $ownDept;
        if (ds_dept($pdo) !== null) $deptId = ds_dept($pdo) ?: -1;   // a doctor: their own department only
        $closed = ($_GET['state'] ?? 'open') === 'closed';
        $q = $pdo->prepare("
            SELECT v.id, v.visit_no, v.visit_date, v.patient_id,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
                   d.name AS department_name,
                   (SELECT c.diagnosis FROM consultations c WHERE c.visit_id = v.id AND c.diagnosis <> '' ORDER BY c.id DESC LIMIT 1) AS diagnosis,
                   COUNT(mo.id) AS result_count,
                   GROUP_CONCAT(mo.description ORDER BY mo.id SEPARATOR ', ') AS tests,
                   MAX(mo.completed_at) AS completed_at
            FROM medical_orders mo
            JOIN visits v ON v.id = mo.visit_id
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id
            WHERE mo.order_type IN ('lab','radiology') AND mo.status = 'completed'
              AND v.status <> 'cancelled' AND " . ($closed ? "v.consultation_status = 'done'" : "(v.consultation_status IS NULL OR v.consultation_status <> 'done')") . "

              AND (? = 0 OR v.department_id = ?)
            GROUP BY v.id
            ORDER BY completed_at DESC
            LIMIT 200
        ");
        $q->execute([$deptId, $deptId]);
        success($q->fetchAll());
    }

    // GET /visits?action=my_referrals&date_from=&date_to= — patients the signed-in nurse sent, with progress
    if (isset($_GET['action']) && $_GET['action'] === 'my_referrals') {
        ensure_referral_schema($pdo);
        $from = !empty($_GET['date_from']) ? $_GET['date_from'] : date('Y-m-d');
        $to   = !empty($_GET['date_to']) ? $_GET['date_to'] : date('Y-m-d');
        $q = $pdo->prepare("
            SELECT h.id, h.visit_id, h.patient_id, h.department_id, h.priority, h.critical_info, h.referred_at, h.status AS hist_status, h.completed_at,
                   v.visit_no, v.consultation_status, v.status AS visit_status, v.doctor_name,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no, d.name AS department_name,
                   EXISTS (SELECT 1 FROM bed_assignments ba WHERE ba.visit_id = v.id AND ba.created_at >= h.referred_at) AS admitted
            FROM visit_department_history h
            JOIN visits v ON v.id = h.visit_id
            JOIN patients p ON p.id = h.patient_id
            LEFT JOIN departments d ON d.id = h.department_id
            WHERE h.referred_by = ? AND h.referred_at >= ? AND h.referred_at < DATE_ADD(?, INTERVAL 1 DAY)
            ORDER BY h.referred_at DESC LIMIT 200
        ");
        $q->execute([(int)($_SESSION['user_id'] ?? 0), $from, $to]);
        $rows = $q->fetchAll();
        foreach ($rows as &$r) {
            $r['progress'] = $r['admitted'] ? 'admitted'
                : (($r['hist_status'] === 'completed' || $r['consultation_status'] === 'done') ? 'attended'
                : (($r['hist_status'] === 'in_progress' || in_array($r['consultation_status'], ['in_consultation', 'now_serving'], true)) ? 'received' : 'waiting'));
            $r['critical_info'] = $r['critical_info'] ? json_decode($r['critical_info'], true) : null;
        }
        unset($r);
        success($rows);
    }

    // GET /visits?action=note_comments&visit_id=X — nurse/doctor comment thread on the consultation notes
    if (isset($_GET['action']) && $_GET['action'] === 'note_comments') {
        ensure_referral_schema($pdo);
        $vid = (int)($_GET['visit_id'] ?? 0);
        if (!$vid) error('visit_id required', 422);
        $q = $pdo->prepare("SELECT c.id, c.comment, c.created_at, COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS author
                            FROM clinical_note_comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.visit_id = ? ORDER BY c.id ASC");
        $q->execute([$vid]);
        success($q->fetchAll());
    }

    // GET /visits?action=patient_visits&patient_id=X — list visits for a patient
    if (isset($_GET['action']) && $_GET['action'] === 'patient_visits') {
        $pid = (int)($_GET['patient_id'] ?? 0);
        if (!$pid) error('patient_id required', 422);
        $stmt = $pdo->prepare("
            SELECT id, visit_no, visit_date, visit_type, status
            FROM visits
            WHERE patient_id = ? AND " . ds_sql($pdo, 'id') . "
            ORDER BY visit_date DESC, id DESC
            LIMIT 200
        ");
        $stmt->execute([$pid]);
        success(['visits' => $stmt->fetchAll()]);
    }

    // GET /visits?action=patient_history&patient_id=X — every visit with its invoices + items (report modal)
    if (isset($_GET['action']) && $_GET['action'] === 'patient_history') {
        $pid = (int)($_GET['patient_id'] ?? 0);
        if (!$pid) error('patient_id required', 422);
        $vs = $pdo->prepare("SELECT v.id, v.visit_no, v.visit_date, v.visit_type, v.status, d.name AS department_name
            FROM visits v LEFT JOIN departments d ON d.id = v.department_id
            WHERE v.patient_id = ? AND " . ds_sql($pdo, 'v.id') . " ORDER BY v.visit_date DESC, v.id DESC LIMIT 200");
        $vs->execute([$pid]);
        $visits = $vs->fetchAll();
        $ids = array_column($visits, 'id');
        $invByVisit = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $is = $pdo->prepare("SELECT id, visit_id, invoice_no, total, paid_amount, balance, status FROM invoices WHERE visit_id IN ($in) ORDER BY id");
            $is->execute($ids);
            $invs = $is->fetchAll();
            $itemsByInv = [];
            if ($invs) {
                $iids = array_column($invs, 'id');
                $in2 = implode(',', array_fill(0, count($iids), '?'));
                $it = $pdo->prepare("SELECT invoice_id, description, category, quantity, unit_price, total FROM invoice_items WHERE invoice_id IN ($in2) ORDER BY id");
                $it->execute($iids);
                foreach ($it->fetchAll() as $r) $itemsByInv[$r['invoice_id']][] = $r;
            }
            foreach ($invs as $inv) {
                $inv['items'] = $itemsByInv[$inv['id']] ?? [];
                $invByVisit[$inv['visit_id']][] = $inv;
            }
        }
        foreach ($visits as &$v) $v['invoices'] = $invByVisit[$v['id']] ?? [];
        success(['visits' => $visits]);
    }

    // GET /visits?action=medical_orders&visit_id=X&order_type=lab — list orders for a visit
    if (isset($_GET['action']) && $_GET['action'] === 'medical_orders') {
        $vid = (int)($_GET['visit_id'] ?? 0);
        if (!$vid) error('visit_id required', 422);
        $orderType = $_GET['order_type'] ?? '';
        $params = [$vid];
        if ($orderType) {
            $typeSQL = ' AND order_type = ?';
            $params[] = $orderType;
        }
        $stmt = $pdo->prepare("
            SELECT id, order_type, description, status, result, ordered_at, completed_at
            FROM medical_orders
            WHERE visit_id = ? AND status <> 'no_sample' $typeSQL
            ORDER BY ordered_at ASC
        ");
        $stmt->execute($params);
        success(['orders' => $stmt->fetchAll()]);
    }

    // GET /visits?action=external_prescription&visit_id=X — get prescription for a visit
    if (isset($_GET['action']) && $_GET['action'] === 'external_prescription') {
        $vid = (int)($_GET['visit_id'] ?? 0);
        if (!$vid) error('visit_id required', 422);

        // 1. Visit & Patient details
        $vStmt = $pdo->prepare("
            SELECT v.id, v.visit_no, v.visit_date, v.visit_time, v.payment_type, v.tariff_category,
                   p.id AS patient_id, CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                   p.patient_no, p.gender, p.date_of_birth, p.phone, p.address,
                   COALESCE(ic.name, '') AS insurance_name,
                   COALESCE(pi.member_number, '') AS member_number
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN patient_insurance pi ON pi.patient_id = v.patient_id AND (pi.id = v.insurance_id OR pi.company_id = v.insurance_id)
            LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, v.insurance_id)
            WHERE v.id = ?
        ");
        $vStmt->execute([$vid]);
        $visit = $vStmt->fetch();
        if (!$visit) error('Visit not found', 404);

        $items = [];
        $doctorName = '';
        $deptName = '';
        $prescDate = $visit['visit_date'];
        $notes = '';

        // 2. Check consultations table (primary for OPD consultations)
        $cStmt = $pdo->prepare("
            SELECT c.id, c.prescription, c.doctor_name, c.diagnosis, c.created_at, c.notes,
                   d.name AS department_name
            FROM consultations c
            LEFT JOIN departments d ON d.id = c.department_id
            WHERE c.visit_id = ?
              AND c.prescription IS NOT NULL
              AND c.prescription != ''
              AND c.prescription != '[]'
              AND c.prescription != 'null'
            ORDER BY c.id DESC
        ");
        $cStmt->execute([$vid]);
        $consultRows = $cStmt->fetchAll();

        foreach ($consultRows as $c) {
            if (!empty($c['doctor_name']) && empty($doctorName)) $doctorName = $c['doctor_name'];
            if (!empty($c['department_name']) && empty($deptName)) $deptName = $c['department_name'];
            if (!empty($c['created_at'])) $prescDate = substr($c['created_at'], 0, 10);
            if (!empty($c['notes']) && empty($notes)) $notes = $c['notes'];

            $raw = json_decode($c['prescription'], true);
            if (is_array($raw)) {
                foreach ($raw as $rx) {
                    $items[] = [
                        'drug' => $rx['medication'] ?? $rx['drug'] ?? '',
                        'dosage' => $rx['dosage'] ?? '',
                        'frequency' => $rx['frequency'] ?? '',
                        'duration' => $rx['duration'] ?? '',
                        'quantity' => $rx['quantity'] ?? ''
                    ];
                }
            }
        }

        // 3. Also check external_prescriptions table (used in ward/inpatient)
        $epStmt = $pdo->prepare("
            SELECT ep.id, ep.prescription_no, ep.prescription_date, ep.notes,
                   COALESCE(CONCAT(u.first_name, ' ', u.last_name), u.username) AS doctor_name,
                   ep.created_at
            FROM external_prescriptions ep
            LEFT JOIN users u ON u.id = ep.created_by
            WHERE ep.visit_id = ? AND ep.status = 'active'
            ORDER BY ep.id DESC
        ");
        $epStmt->execute([$vid]);
        $epRows = $epStmt->fetchAll();

        foreach ($epRows as $ep) {
            if (!empty($ep['doctor_name']) && empty($doctorName)) $doctorName = $ep['doctor_name'];
            if (!empty($ep['prescription_date'])) $prescDate = $ep['prescription_date'];
            if (!empty($ep['notes']) && empty($notes)) $notes = $ep['notes'];

            $epiStmt = $pdo->prepare("SELECT medication_name AS drug, dosage, frequency, duration, quantity FROM external_prescription_items WHERE prescription_id = ?");
            $epiStmt->execute([$ep['id']]);
            $epiRows = $epiStmt->fetchAll();
            foreach ($epiRows as $epi) {
                $items[] = [
                    'drug' => $epi['drug'] ?? '',
                    'dosage' => $epi['dosage'] ?? '',
                    'frequency' => $epi['frequency'] ?? '',
                    'duration' => $epi['duration'] ?? '',
                    'quantity' => (float)$epi['quantity'] // 10, not 10.00, on the printed paper
                ];
            }
        }

        success([
            'has_prescription' => !empty($items),
            'visit' => $visit,
            'doctor_name' => $doctorName,
            'department_name' => $deptName,
            'prescription_date' => $prescDate,
            'notes' => $notes,
            'items' => $items
        ]);
    }

    // GET /visits?check_insurance=1&patient_id=X  — insurance check before opening visit
    if (isset($_GET['check_insurance']) && isset($_GET['patient_id'])) {
        $pid = (int)$_GET['patient_id'];
        $result = checkInsurance($pdo, $pid);
        success($result, 'Insurance checked');
    }

    // GET /visits?id=X — single visit
    if ($id) {
        $stmt = $pdo->prepare("
            SELECT v.*, " . cg_needs_vitals_sql('v') . " AS needs_vitals,
                   p.first_name, p.last_name, p.patient_no, p.phone, p.gender, p.date_of_birth,
                   d.name AS department_name,
                   COALESCE(ic.id, v.insurance_id) AS company_id,
                   COALESCE(ic.name, '') AS company_name,
                   COALESCE(ip.name, '') AS package_name, ip.id AS package_id,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, 100) AS copayment_percentage,
                   COALESCE(pi.member_number, pi_fallback.member_number, (SELECT pi3.member_number FROM patient_insurance pi3 WHERE pi3.patient_id = v.patient_id ORDER BY pi3.is_primary DESC, pi3.id DESC LIMIT 1), '') AS member_number,
                   COALESCE((
                       SELECT 1 FROM consultations c 
                       WHERE c.visit_id = v.id 
                         AND c.prescription IS NOT NULL 
                         AND c.prescription != '' 
                         AND c.prescription != '[]' 
                         AND c.prescription != 'null' 
                       LIMIT 1
                   ), (
                       SELECT 1 FROM external_prescriptions ep 
                       WHERE ep.visit_id = v.id 
                         AND ep.status = 'active' 
                       LIMIT 1
                   ), 0) AS has_prescription
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id
            LEFT JOIN patient_insurance pi ON pi.patient_id = v.patient_id AND (pi.id = v.insurance_id OR pi.company_id = v.insurance_id)
            LEFT JOIN patient_insurance pi_fallback ON pi_fallback.patient_id = v.patient_id AND pi_fallback.is_primary = 1 AND pi.id IS NULL
            LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pi_fallback.company_id, v.insurance_id)
            LEFT JOIN insurance_packages ip ON ip.id = COALESCE(pi.package_id, pi_fallback.package_id)
            WHERE v.id = ?
        ");
        $stmt->execute([$id]);
        $visit = $stmt->fetch();
        if (!$visit) error('Visit not found', 404);
        success($visit);
    }

    // GET list
    $search      = trim($_GET['search'] ?? '');
    $patientId   = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    $status      = $_GET['status'] ?? '';
    $date        = $_GET['date'] ?? '';
    $dateFrom    = $_GET['date_from'] ?? '';
    $dateTo      = $_GET['date_to'] ?? '';
    $page        = max(1, (int)($_GET['page'] ?? 1));
    $limit       = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    $offset      = ($page - 1) * $limit;

    $where = ds_dept($pdo) === null ? [] : [ds_sql($pdo, 'v.id')]; $params = [];   // a doctor: visits of their own department
    if ($search !== '') {
        $like = "%$search%";
        $where[] = "(v.visit_no LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? OR p.patient_no LIKE ? OR pi.member_number LIKE ? OR pi_fallback.member_number LIKE ? OR ic.name LIKE ?)";
        $params  = array_merge($params, [$like,$like,$like,$like,$like,$like,$like]);
    }
    if ($patientId > 0) { $where[] = "v.patient_id = ?"; $params[] = $patientId; }
    // status may be a comma list, e.g. "open,in_progress" (nurse screens: unpaid open visits count too)
    $statusList = array_values(array_filter(array_map('trim', explode(',', $status))));
    $orderBy = 'v.visit_date DESC, v.visit_time DESC'; $billedCol = '';
    $billedSql = "(EXISTS (SELECT 1 FROM invoices pinv WHERE pinv.visit_id = v.id AND pinv.status = 'paid') AND NOT EXISTS (SELECT 1 FROM invoices uinv WHERE uinv.visit_id = v.id AND uinv.status IN ('issued','partial','draft')))";
    if ($statusList) {
        $stSql = "v.status IN (" . implode(',', array_fill(0, count($statusList), '?')) . ")"; $params = array_merge($params, $statusList);
        // paid_last=1 (nurse procedures): also list visits already billed (paid invoice), whether or not the visit is closed, after the others
        if (!empty($_GET['paid_last'])) {
            $stSql = "($stSql OR (1=1";
            if ($dateFrom !== '') { $stSql .= " AND v.visit_date >= ?"; $params[] = $dateFrom; }
            if ($dateTo !== '')   { $stSql .= " AND v.visit_date <= ?"; $params[] = $dateTo; }
            $stSql .= " AND v.status <> 'cancelled' AND $billedSql))";
            $orderBy = "$billedSql ASC, $orderBy";
            $billedCol = ", ($billedSql) AS billed";
        }
        $where[] = $stSql;
    }
    // Skip date filter for active/in_progress visits — they should show regardless of start date
    $skipDateFilter = $statusList && !array_diff($statusList, ['open', 'in_progress']);
    if (!$skipDateFilter) {
        if ($date !== '')     { $where[] = "v.visit_date = ?";  $params[] = $date; }
        if ($dateFrom !== '')  { $where[] = "v.visit_date >= ?"; $params[] = $dateFrom; }
        if ($dateTo !== '')    { $where[] = "v.visit_date <= ?"; $params[] = $dateTo; }
    }
    $paymentType = $_GET['payment_type'] ?? '';
    if ($paymentType !== '') { $where[] = "v.payment_type = ?"; $params[] = $paymentType; }
    // Visit frequency: patient's total visits in the whole system (1, 2, >5, >20); date range only picks which visits are listed
    $freq = [ '1' => '= 1', '2' => '= 2', 'gt5' => '> 5', 'gt20' => '> 20' ][$_GET['visit_count'] ?? ''] ?? '';
    if ($freq !== '') $where[] = "v.patient_id IN (SELECT vc.patient_id FROM visits vc GROUP BY vc.patient_id HAVING COUNT(*) $freq)";
    $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cnt = $pdo->prepare("SELECT COUNT(DISTINCT v.id) FROM visits v JOIN patients p ON p.id = v.patient_id LEFT JOIN patient_insurance pi ON pi.patient_id = v.patient_id AND (pi.id = v.insurance_id OR pi.company_id = v.insurance_id) LEFT JOIN patient_insurance pi_fallback ON pi_fallback.patient_id = v.patient_id AND pi_fallback.is_primary = 1 AND pi.id IS NULL LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pi_fallback.company_id, v.insurance_id) $ws");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT v.id, " . cg_needs_vitals_sql('v') . " AS needs_vitals, v.visit_no, v.visit_date, v.visit_time, v.payment_type, v.tariff_category$billedCol, v.beri_employee,
               (SELECT COALESCE(SUM(bi.beri_share), 0) FROM invoices bi WHERE bi.visit_id = v.id AND bi.status <> 'cancelled') AS beri_share,
               v.insurance_status, v.visit_type, v.status, v.closed_at, v.chief_complaint,
               v.department_id, v.doctor_id, v.doctor_name, v.insurance_id, v.opened_by, v.cancelled_by, v.completed_by,
               v.created_at, v.cancelled_at, v.completed_at,
               COALESCE(CONCAT(ob.first_name,' ',ob.last_name), ob.username) AS opened_by_name,
               COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS cancelled_by_name,
               COALESCE(CONCAT(cob.first_name,' ',cob.last_name), cob.username) AS completed_by_name,
               p.id AS patient_id, p.first_name, p.last_name, p.patient_no, p.phone,
               d.name AS department_name,
               COALESCE(ic.id, v.insurance_id) AS company_id,
               COALESCE(ic.name, '') AS company_name,
               COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, 100) AS copayment_percentage,
               COALESCE(ip.name, '') AS package_name,
               COALESCE(pi.member_number, pi_fallback.member_number, (SELECT pi3.member_number FROM patient_insurance pi3 WHERE pi3.patient_id = v.patient_id ORDER BY pi3.is_primary DESC, pi3.id DESC LIMIT 1), '') AS member_number,
               COALESCE((SELECT SUM(inv.balance) FROM invoices inv WHERE inv.visit_id = v.id AND inv.status IN ('issued','partial')), 0) AS pending_amount,
               COALESCE((SELECT SUM(inv.paid_amount) FROM invoices inv WHERE inv.visit_id = v.id), 0) AS paid_amount,
               COALESCE((SELECT COUNT(*) FROM invoices inv WHERE inv.visit_id = v.id), 0) AS invoice_count,
               (SELECT GROUP_CONCAT(CONCAT(ii.description, ' (', COALESCE(NULLIF(TRIM(CONCAT(u.first_name,' ',u.last_name)),''), u.username, '—'), ')') SEPARATOR '; ')
                  FROM invoice_items ii JOIN invoices iv ON iv.id = ii.invoice_id
                  LEFT JOIN users u ON u.id = COALESCE(ii.ordered_by, ii.added_by, iv.created_by)
                  WHERE iv.visit_id = v.id AND ii.category = 'pharmacy') AS medications,
               (SELECT GROUP_CONCAT(CONCAT(ii.description, ' (', COALESCE(NULLIF(TRIM(CONCAT(u.first_name,' ',u.last_name)),''), u.username, '—'), ')') SEPARATOR '; ')
                  FROM invoice_items ii JOIN invoices iv ON iv.id = ii.invoice_id
                  LEFT JOIN users u ON u.id = COALESCE(ii.ordered_by, ii.added_by, iv.created_by)
                  WHERE iv.visit_id = v.id AND ii.category = 'procedure') AS procedures_ordered,
               COALESCE((
                   SELECT 1 FROM consultations c 
                   WHERE c.visit_id = v.id 
                     AND c.prescription IS NOT NULL 
                     AND c.prescription != '' 
                     AND c.prescription != '[]' 
                     AND c.prescription != 'null' 
                   LIMIT 1
               ), (
                   SELECT 1 FROM external_prescriptions ep 
                   WHERE ep.visit_id = v.id 
                     AND ep.status = 'active' 
                   LIMIT 1
               ), 0) AS has_prescription
        FROM visits v
        JOIN patients p ON p.id = v.patient_id
        LEFT JOIN departments d ON d.id = v.department_id
        LEFT JOIN users ob ON ob.id = v.opened_by
        LEFT JOIN users cb ON cb.id = v.cancelled_by
        LEFT JOIN users cob ON cob.id = v.completed_by
        LEFT JOIN patient_insurance pi ON pi.id = (
            SELECT pi2.id FROM patient_insurance pi2 
            WHERE pi2.patient_id = v.patient_id AND (pi2.id = v.insurance_id OR pi2.company_id = v.insurance_id)
            ORDER BY (pi2.id = v.insurance_id) DESC, pi2.is_primary DESC, pi2.id DESC 
            LIMIT 1
        )
        LEFT JOIN patient_insurance pi_fallback ON pi_fallback.id = (
            SELECT pi3.id FROM patient_insurance pi3 
            WHERE pi3.patient_id = v.patient_id AND pi3.is_primary = 1
            ORDER BY pi3.id DESC 
            LIMIT 1
        ) AND pi.id IS NULL
        LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pi_fallback.company_id, v.insurance_id)
        LEFT JOIN insurance_packages ip ON ip.id = COALESCE(pi.package_id, pi_fallback.package_id)
        $ws ORDER BY $orderBy
        LIMIT $limit OFFSET $offset
    ");
    $stmt->execute($params);
    $visits = $stmt->fetchAll();

    // every department the visit was sent to (main first, then referrals / extra consultations), for the Department column
    $vIds = array_column($visits, 'id');
    $deptsByVisit = [];
    if ($vIds) {
        $in = implode(',', array_map('intval', $vIds));
        $dq = $pdo->query("SELECT x.visit_id, d.name FROM (
                SELECT id AS visit_id, department_id, 0 AS ord FROM visits WHERE id IN ($in) AND department_id IS NOT NULL
                UNION SELECT visit_id, department_id, 1 FROM visit_department_history WHERE visit_id IN ($in) AND status <> 'cancelled'
                UNION SELECT visit_id, department_id, 1 FROM consultations WHERE visit_id IN ($in) AND department_id IS NOT NULL
            ) x JOIN departments d ON d.id = x.department_id ORDER BY x.ord, d.name");
        foreach ($dq->fetchAll() as $r) $deptsByVisit[$r['visit_id']][$r['name']] = true;
    }
    // paid_last=1 (nurse procedures): turn = who to serve first (1 = 1st). Visits still waiting (not billed) with medication or a
    // procedure ordered, ranked by when the first of them was written, whatever page or search is shown.
    $turn = [];
    if (!empty($_GET['paid_last']) && $visits) {
        $tq = $pdo->query("SELECT v.id FROM visits v
                JOIN invoices iv ON iv.visit_id = v.id AND iv.status <> 'cancelled'
                JOIN invoice_items ii ON ii.invoice_id = iv.id AND ii.category IN ('pharmacy','procedure')
            WHERE v.status IN ('open','in_progress') AND NOT $billedSql
            GROUP BY v.id ORDER BY MIN(COALESCE(ii.created_at, ii.added_at, iv.created_at)) ASC, v.id ASC LIMIT 2000");
        foreach ($tq->fetchAll(PDO::FETCH_COLUMN) as $i => $vid) $turn[(int)$vid] = $i + 1;
    }
    foreach ($visits as &$v) {
        $v['patient_name'] = $v['first_name'] . ' ' . $v['last_name'];
        $v['departments'] = array_keys($deptsByVisit[$v['id']] ?? []);
        if ($turn) $v['turn'] = $turn[(int)$v['id']] ?? null;
    }

    $stats = $pdo->query("
        SELECT COUNT(*) AS total,
               SUM(CASE WHEN status='open' THEN 1 ELSE 0 END) AS open_visits,
               SUM(CASE WHEN status='in_progress' THEN 1 ELSE 0 END) AS in_progress,
               SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed,
               SUM(CASE WHEN visit_date >= CURDATE() AND visit_date < CURDATE() + INTERVAL 1 DAY THEN 1 ELSE 0 END) AS today
        FROM visits
    ")->fetch();

    success([
        'visits'     => $visits,
        'stats'      => $stats,
        'pagination' => ['total'=>$total,'page'=>$page,'limit'=>$limit,'total_pages'=>(int)ceil($total/max($limit,1))]
    ]);
}

// ===== POST — Open Visit / Call Next =====
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    // POST /visits?action=set_consult_price {service_id, insurance_id (0 = self pay), price_primary, price_secondary} — admin / reception / finance
    if (isset($_GET['action']) && $_GET['action'] === 'set_consult_price') {
        if (!consultCanEditPrice($pdo)) error('Only admin, reception or finance can change prices', 403);
        $pp = (float)($input['price_primary'] ?? -1); $ps = (float)($input['price_secondary'] ?? -1);
        if ($pp <= 0 || $ps <= 0) error('Enter both prices (greater than 0)', 422);
        try { consultSavePrice($pdo, (int)($input['service_id'] ?? 0), (int)($input['insurance_id'] ?? 0), $pp, $ps); }
        catch (RuntimeException $e) { error($e->getMessage(), 422); }
        success(null, 'Price saved');
    }

    // POST /visits?action=call_next&department_id=X — call next waiting patient
    if (isset($_GET['action']) && $_GET['action'] === 'call_next') {
        $deptId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
        if (ds_dept($pdo) !== null) $deptId = ds_dept($pdo);   // a doctor: their own department only
        if (!$deptId) error('department_id is required', 422);

        // Find the next waiting patient (oldest queued first)
        $stmt = $pdo->prepare("
            SELECT v.id, v.visit_no, v.queue_no, v.patient_id,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                   p.patient_no
            FROM visits v
            JOIN patients p ON p.id = v.patient_id
            WHERE v.department_id = ?
              AND (v.consultation_status IS NULL OR v.consultation_status IN ('', 'waiting'))
              AND v.status IN ('open', 'in_progress')
              AND v.visit_date >= CURDATE() AND v.visit_date < CURDATE() + INTERVAL 1 DAY
            ORDER BY v.queue_no ASC, v.queued_at ASC, v.created_at ASC
            LIMIT 1
        ");
        $stmt->execute([$deptId]);
        $next = $stmt->fetch();

        if (!$next) error('No waiting patients', 404);

        // Mark as in_consultation and set status
        $pdo->prepare("UPDATE visits SET consultation_status = 'in_consultation', status = 'in_progress' WHERE id = ? AND closed_at IS NULL")
            ->execute([$next['id']]);

        // Update department history if exists
        $pdo->prepare("UPDATE visit_department_history SET status = 'in_progress' WHERE visit_id = ? AND department_id = ?")
            ->execute([$next['id'], $deptId]);

        log_activity($pdo, 'UPDATE', 'department', 'Called next patient: ' . $next['patient_name'] . ' (Visit: ' . $next['visit_no'] . ', Queue: ' . $next['queue_no'] . ')', $next['id'], $next['visit_no']);
        success($next, 'Patient called');
    }

    // POST /visits?action=add_note_comment — comment on a doctor's notes (comments only: notes are never edited here)
    if (isset($_GET['action']) && $_GET['action'] === 'add_note_comment') {
        ensure_referral_schema($pdo);
        $vid = (int)($input['visit_id'] ?? 0);
        $text = trim($input['comment'] ?? '');
        if (!$vid || $text === '') error('visit_id and comment are required', 422);
        $pdo->prepare("INSERT INTO clinical_note_comments (visit_id, consultation_id, user_id, comment) VALUES (?, ?, ?, ?)")
            ->execute([$vid, !empty($input['consultation_id']) ? (int)$input['consultation_id'] : null, (int)($_SESSION['user_id'] ?? 0) ?: null, $text]);
        success(['id' => (int)$pdo->lastInsertId()], 'Comment added', 201);
    }

    // POST /visits?action=add_authorization — insurer authorization letter; the authorized amount raises the coverage limit
    if (isset($_GET['action']) && $_GET['action'] === 'add_authorization') {
        ensure_insurance_authorizations($pdo);
        $piId = (int)($input['patient_insurance_id'] ?? 0);
        $amt  = (float)($input['authorized_amount'] ?? 0);
        if (!$piId || $amt <= 0) error('Insurance and a positive authorized amount are required', 422);
        $vf = trim((string)($input['valid_from'] ?? '')); $vt = trim((string)($input['valid_to'] ?? ''));
        if ($vf !== '' && !strtotime($vf)) error('valid_from is not a valid date', 422);
        if ($vt !== '' && !strtotime($vt)) error('valid_to is not a valid date', 422);
        if ($vf !== '' && $vt !== '' && $vt < $vf) error('The authorization cannot end before it starts', 422);
        if ($vt !== '' && $vt < date('Y-m-d')) error('This authorization has already expired (valid to ' . $vt . ').', 422);
        $an = trim((string)($input['auth_no'] ?? ''));
        if ($an !== '') {
            ensure_insurance_authorizations($pdo);
            $ad = $pdo->prepare("SELECT 1 FROM insurance_authorizations WHERE auth_no = ? LIMIT 1");
            $ad->execute([$an]);
            if ($ad->fetchColumn()) error("Authorization number $an has already been recorded.", 409);
        }
        $chk = $pdo->prepare("SELECT id FROM patient_insurance WHERE id = ?");
        $chk->execute([$piId]);
        if (!$chk->fetch()) error('Insurance record not found', 404);
        $d = fn($k) => !empty($input[$k]) ? $input[$k] : null;
        $pdo->prepare("INSERT INTO insurance_authorizations (patient_insurance_id, visit_id, auth_no, authorized_amount, valid_from, valid_to, document_id, created_by) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$piId, !empty($input['visit_id']) ? (int)$input['visit_id'] : null, trim($input['auth_no'] ?? '') ?: null, $amt, $d('valid_from'), $d('valid_to'), !empty($input['document_id']) ? (int)$input['document_id'] : null, (int)($_SESSION['user_id'] ?? 0) ?: null]);
        $authId = (int)$pdo->lastInsertId();
        log_activity($pdo, 'CREATE', 'visits', 'Insurance authorization added: ' . $amt . ' for patient_insurance #' . $piId, $authId);
        success(['id' => $authId], 'Authorization saved', 201);
    }

    // POST /visits — Open Visit

    if (empty($input['patient_id'])) error('patient_id is required', 422);
    if (empty($input['department_id'])) error('department_id is required', 422);
    if (isset($input['principal_phone'])) $input['principal_phone'] = preg_replace('/\D/', '', (string)$input['principal_phone']);
    $patientStatus = in_array($input['patient_status'] ?? '', ['active', 'admitted', 'critical'], true) ? $input['patient_status'] : null;
    $pid = (int)$input['patient_id'];

    // Verify patient exists
    $pStmt = $pdo->prepare("SELECT id, first_name, last_name, patient_no, tariff_category, beri_employee FROM patients WHERE id = ?");
    $pStmt->execute([$pid]);
    $patient = $pStmt->fetch();
    if (!$patient) error('Patient not found', 404);

    // One active visit per patient, enforced here as well as in the browser (DAT-05)
    $act = $pdo->prepare("SELECT id, visit_no FROM visits WHERE patient_id = ? AND status IN ('open','in_progress') LIMIT 1");
    $act->execute([$pid]);
    $active = $act->fetch();
    $activeNo = $active['visit_no'] ?? null;
    if ($active && ($owed = visitDebt($pdo, (int)$active['id'])) > 0)
        error('This patient has a debt of ' . number_format($owed) . " RWF on visit $activeNo, which stays open until it is paid. Collect it in Invoicing > Debt, or continue on that visit.", 409);
    if ($activeNo) error("This patient already has an active visit ($activeNo). Complete or cancel it first.", 409);

    // Get current user ID from session
    $userId = $_SESSION['user_id'] ?? null;

    // Determine insurance
    $insCheck    = checkInsurance($pdo, $pid);
    $paymentType = $input['payment_type'] ?? 'self_pay';
    $insId       = null;
    $insStatus   = null;
    $insNote     = null;

    if ($paymentType === 'insurance' || $paymentType === 'mixed') {
        // Use insurance_id from request if provided (selected at visit time)
        if (!empty($input['insurance_id'])) {
            $insId = (int)$input['insurance_id'];
            $insStatus = 'valid';
            $insNote = 'Insurance selected at visit';
        } elseif ($insCheck['has_insurance']) {
            $insId     = $insCheck['insurance_id'];
            $insStatus = $insCheck['insurance_status'];
            $insNote   = $insCheck['insurance_note'];
        } else if (empty($input['insurance_id'])) {
            // No insurance selected and no insurance on file
            $paymentType = 'self_pay';
            $insNote     = 'No insurance selected — self-pay';
        }
    }

    $visitNo = generateVisitNo($pdo);
    $deptId  = !empty($input['department_id']) ? (int)$input['department_id'] : null;

    require_once __DIR__ . '/../../includes/hmis_schema.php';
    hmis_ensure_schema($pdo); // outside the transaction: DDL commits
    ensureVisitInsurers($pdo);
    $refFrom = in_array($input['referred_from'] ?? '', ['facility','school_counselor'], true) ? $input['referred_from'] : null;
    $refName = $refFrom ? (mb_substr(trim((string)($input['referred_from_name'] ?? '')), 0, 150) ?: null) : null;

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("
        INSERT INTO visits
            (visit_no, patient_id, visit_date, visit_time, payment_type, insurance_id,
             insurance_status, insurance_note, department_id, visit_type,
             status, chief_complaint, notes, opened_by, created_at, tariff_category, doctor_id, doctor_name, referred_from, referred_from_name)
        VALUES
            (?, ?, CURDATE(), CURTIME(), ?, ?, ?, ?, ?, ?, 'open', ?, ?, ?, NOW(), ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $visitNo,
        $pid,
        $paymentType,
        $insId,
        $insStatus,
        $insNote,
        $deptId,
        $input['visit_type']       ?? 'outpatient',
        $input['chief_complaint']  ?? null,
        $input['notes']            ?? null,
        $userId,
        $patient['tariff_category'],
        !empty($input['doctor_id']) ? (int)$input['doctor_id'] : null,
        !empty($input['doctor_id']) ? (trim($input['doctor_name'] ?? '') ?: null) : null,
        $refFrom,
        $refName,
    ]);
    $visitId = (int)$pdo->lastInsertId();
    // BERI employee: the receptionist's choice at the desk, else the mark the patient already has (before any invoice is made)
    $beriEmp = isset($input['beri_employee']) && beri_can_mark($pdo) ? (int)(bool)$input['beri_employee'] : (int)$patient['beri_employee'];
    $pdo->prepare("UPDATE visits SET beri_employee = ? WHERE id = ?")->execute([$beriEmp, $visitId]);
    if ($beriEmp !== (int)$patient['beri_employee']) {
        $pdo->prepare("UPDATE patients SET beri_employee = ? WHERE id = ?")->execute([$beriEmp, $pid]);
        log_activity($pdo, 'UPDATE', 'patients', 'Patient ' . $patient['patient_no'] . ($beriEmp ? ' marked as BERI employee' : ' no longer marked as BERI employee'), $pid, $patient['patient_no']);
    }
    if ($patientStatus) $pdo->prepare("UPDATE patients SET status = ? WHERE id = ?")->execute([$patientStatus, $pid]);
    log_activity($pdo, 'CREATE', 'visits',
        'Visit opened: ' . $visitNo . ' for ' . $patient['first_name'] . ' ' . $patient['last_name'] .
        ' (' . $patient['patient_no'] . ')' .
        ' | Type: ' . ($input['visit_type'] ?? 'outpatient') .
        ' | Payment: ' . $paymentType .
        ($insStatus ? ' | Insurance: ' . $insStatus : '') .
        ' | Opened by: ' . ($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''),
        $visitId, $visitNo
    );

    // Insurance details are captured here only: save company/plan/member no. on the patient's primary insurance row.
    // policy_number/start/end are NOT NULL legacy columns, filled with placeholders on insert.
    if ($insId && ($paymentType === 'insurance' || $paymentType === 'mixed') && !empty($input['insurance_id'])) {
        $primaryPi = saveVisitInsurance($pdo, $pid, $insId, $input);
        saveVisitExtras($pdo, $visitId, $pid, $insId, $primaryPi, $input);
    }

    // Consultation fee picked at the desk (department required, price editable): goes straight to the cashier as an invoice (rolled back with the visit on error)
    if (!empty($input['consultation_service_id'])) {
        $cs = $pdo->prepare("SELECT 1 FROM service_catalog sc, departments d WHERE sc.id = ? AND (sc.speciality = 'Consultation' OR sc.procedure_name LIKE 'MEDICAL CERTIFICAT%') AND sc.is_active = 1 AND d.id = ?");
        $cs->execute([(int)$input['consultation_service_id'], (int)$input['department_id']]);
        $override = isset($input['consultation_price']) && $input['consultation_price'] !== '' ? (float)$input['consultation_price'] : null;
        if (!$cs->fetchColumn() || !createConsultationInvoice($pdo, $visitId, (int)$input['consultation_service_id'], $userId ? (int)$userId : null, null, $override)) {
            $pdo->rollBack(); error('Invalid consultation fee', 422);
        }
    }

    // Follow-up appointment: opening the visit is the arrival confirmation (rolled back with the visit on error)
    if (!empty($input['appointment_id'])) {
        require_once __DIR__ . '/../../includes/appointments.php';
        try { ap_mark_arrived($pdo, (int)$input['appointment_id'], $visitId, $pid, (int)$userId); }
        catch (RuntimeException $e) { $pdo->rollBack(); error($e->getMessage(), (int)$e->getCode() ?: 400); }
    }

    $pdo->commit();

    success([
        'id'           => $visitId,
        'appointment_id' => !empty($input['appointment_id']) ? (int)$input['appointment_id'] : null,
        'visit_no'     => $visitNo,
        'patient_no'   => $patient['patient_no'],
        'patient_name' => $patient['first_name'] . ' ' . $patient['last_name'],
        'payment_type' => $paymentType,
        'tariff_category' => $patient['tariff_category'],
        'insurance'    => $insCheck['has_insurance'] ? $insCheck['insurance_data'] : null,
        'insurance_status' => $insStatus,
        'insurance_note'   => $insNote,
        'member_number'    => !empty($input['member_number']) ? trim($input['member_number']) : ($insCheck['insurance_data']['member_number'] ?? '')
    ], 'Visit opened successfully', 201);
}

// ===== PUT — Update / Close visit =====
if ($method === 'PUT') {
    if (!$id) error('Visit ID required', 422);

    $chk = $pdo->prepare("SELECT id, status FROM visits WHERE id = ?");
    $chk->execute([$id]);
    $visit = $chk->fetch();
    if (!$visit) error('Visit not found', 404);
    // BERI employee mark, on any visit (previous, finished or closed ones too): it changes who pays, never the medical record. Receptionist only.
    $beriIn = json_decode(file_get_contents('php://input'), true) ?? [];
    if (($beriIn['action'] ?? '') === 'set_beri_employee') {
        if (!beri_can_mark($pdo)) error('Only the receptionist can mark a BERI employee.', 403);
        $on = !empty($beriIn['beri_employee']);
        try { $res = beri_mark_visit($pdo, (int)$id, $on, (int)($_SESSION['user_id'] ?? 0)); }
        catch (RuntimeException $e) { if ($e instanceof PDOException) throw $e; error($e->getMessage(), 409); }
        log_activity($pdo, 'UPDATE', 'visits', 'Visit #' . $id . ($on ? ' marked as BERI employee: ' . number_format($res['covered']) . ' RWF covered by BERI' : ': BERI employee mark removed'), $id);
        success($res, $on ? 'Marked as BERI employee' : 'BERI employee mark removed');
    }

    // A closed visit is not changed here: its records can only be viewed. Only an admin reopens it (Visit closure tab,
    // directly or by approving a staff request). Another service or a new problem needs a new visit.
    cg_require_open($pdo, (int)$id, 'reopen or change it; its records can only be viewed. Open a new visit for the patient');

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $input['action'] ?? 'update';

    if ($action === 'close') {
        if (($owed = visitDebt($pdo, (int)$id)) > 0) error('This visit has a debt of ' . number_format($owed) . ' RWF. It can be closed once the debt is paid.', 409);
        cg_require_vitals($pdo, (int)$id, true); // nursing patients: vital signs first
        // Get visit details before updating
        $vChk = $pdo->prepare("SELECT v.*, CONCAT(p.first_name, ' ', p.last_name) as patient_name, p.patient_no FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ?");
        $vChk->execute([$id]);
        $visitDetails = $vChk->fetch();
        
        $userId = $_SESSION['user_id'] ?? null;
        // Finished here, but not closed: only the Visit closure tab or a completed consultation closes (and locks) a visit
        $pdo->prepare("UPDATE visits SET status='completed', completed_by=?, completed_at=NOW() WHERE id = ? AND closed_at IS NULL")->execute([$userId, $id]);
        
        // Get user name for detailed logging
        $userStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) as user_name FROM users WHERE id = ?");
        $userStmt->execute([$userId]);
        $userData = $userStmt->fetch();
        $completedByName = $userData ? $userData['user_name'] : ('User #' . $userId);
        
        log_activity($pdo, 'UPDATE', 'visits', 
            'Visit completed: ' . ($visitDetails ? $visitDetails['visit_no'] . ' for ' . $visitDetails['patient_name'] . ' (' . $visitDetails['patient_no'] . ')' : 'Visit #' . $id) .
            ' | Completed by: ' . $completedByName,
            $id, $visitDetails ? $visitDetails['visit_no'] : null);
        success(null, 'Visit closed');
    }

    // Correct the payment/insurance of a visit that is still open or in progress
    if ($action === 'change_insurance') {
        if (!in_array($visit['status'], ['open', 'in_progress'], true)) error('Only open or in-progress visits can be edited', 409);
        $vRow = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?");
        $vRow->execute([$id]);
        $pid = (int)$vRow->fetchColumn();

        $paymentType = $input['payment_type'] ?? 'self_pay';
        if (!in_array($paymentType, ['self_pay', 'insurance', 'mixed'], true)) error('Invalid payment type', 422);
        $insId = null; $insStatus = null; $insNote = null;
        if ($paymentType !== 'self_pay') {
            $insId = (int)($input['insurance_id'] ?? 0);
            if (!$insId) error('Insurance company is required', 422);
            if (empty($input['insurance_plan_id']) && !is_numeric($input['coverage_percent'] ?? null)) error('Coverage % is required', 422);
            $insStatus = 'valid';
            $insNote = 'Insurance corrected on open visit';
        }

        ensureVisitInsurers($pdo);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE visits SET payment_type = ?, insurance_id = ?, insurance_status = ?, insurance_note = ? WHERE id = ?")
            ->execute([$paymentType, $insId, $insStatus, $insNote, $id]);
        if ($insId) saveVisitExtras($pdo, $id, $pid, $insId, saveVisitInsurance($pdo, $pid, $insId, $input), $input); else $pdo->prepare("DELETE FROM visit_insurances WHERE visit_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM visit_ins_rates WHERE visit_id = ?")->execute([$id]);   // the % typed here is the visit's rate now
        $pdo->commit();
        beri_refresh_self_bills($pdo, (int)$id);

        log_activity($pdo, 'UPDATE', 'visits', 'Visit #' . $id . ' insurance changed to ' . $paymentType . ($insId ? ' (company ' . $insId . ')' : ''), $id);
        success(null, 'Visit insurance updated');
    }

    // "Dep" button (Open Visit): set the services (departments) of an open visit (no fees: each doctor sets their own).
    // Moves the waiting patient / consultation record, replaces unpaid fees, never touches a paid fee. {departments:[{department_id, service_id|null}]}, first = main
    // "Resend" (Open Visit): a patient whose visit is not completed goes to another service as a NEW, separate visit
    // (own visit no., own invoices, counted on its own in the reports). Same patient, same payment/insurance. {department_id, service_id|null}
    if ($action === 'resend') {
        if (!in_array($visit['status'], ['open', 'in_progress'], true)) error('Only a visit that is not completed can be resent', 409);
        $deptId = (int)($input['department_id'] ?? 0);
        if (!$deptId) error('Select the new service', 422);
        $dq = $pdo->prepare("SELECT name FROM departments WHERE id = ? AND is_active = 1");
        $dq->execute([$deptId]);
        $deptName = $dq->fetchColumn();
        if ($deptName === false) error('Service not found', 404);
        if (in_array($deptId, visitDeptIds($pdo, (int)$id), true)) error('The patient is already in ' . $deptName . ' on this visit. Choose another service.', 422);
        $sq = $pdo->prepare("SELECT * FROM visits WHERE id = ?");
        $sq->execute([$id]);
        $src = $sq->fetch(PDO::FETCH_ASSOC);
        ensureVisitInsurers($pdo);
        if (!$pdo->query("SHOW COLUMNS FROM visits LIKE 'resent_from_visit_id'")->fetch()) $pdo->exec("ALTER TABLE visits ADD COLUMN resent_from_visit_id INT NULL"); // DDL outside the transaction
        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
        $sid = !empty($input['service_id']) ? (int)$input['service_id'] : 0;
        // Payment: the current visit's, unless the receptionist changed it in the Resend window
        $pay = $input['payment_type'] ?? null;
        if ($pay === null) { $payType = $src['payment_type']; $insId = $src['insurance_id']; $insStatus = $src['insurance_status']; $insNote = $src['insurance_note']; }
        else {
            if (!in_array($pay, ['self_pay', 'insurance'], true)) error('Invalid payment type', 422);
            $payType = $pay; $insId = null; $insStatus = null; $insNote = null;
            if ($pay === 'insurance') {
                $insId = (int)($input['insurance_id'] ?? 0);
                if (!$insId) error('Insurance company is required', 422);
                if (empty($input['insurance_plan_id']) && !is_numeric($input['coverage_percent'] ?? null)) error('Coverage % is required', 422);
                $insStatus = 'valid'; $insNote = 'Insurance selected at resend';
            } else $insNote = 'Self-pay (resend)';
        }
        $visitNo = generateVisitNo($pdo);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO visits (visit_no, patient_id, visit_date, visit_time, payment_type, insurance_id, insurance_status, insurance_note,
                    department_id, visit_type, status, notes, opened_by, created_at, tariff_category, resent_from_visit_id, beri_employee)
                VALUES (?, ?, CURDATE(), CURTIME(), ?, ?, ?, ?, ?, 'outpatient', 'open', ?, ?, NOW(), ?, ?, ?)")
                ->execute([$visitNo, $src['patient_id'], $payType, $insId, $insStatus, $insNote,
                    $deptId, 'Resent from ' . $src['visit_no'], $uid, $src['tariff_category'], (int)$id, (int)$src['beri_employee']]);
            $newId = (int)$pdo->lastInsertId();
            if ($pay === null) $pdo->prepare("INSERT IGNORE INTO visit_insurances (visit_id, patient_insurance_id) SELECT ?, patient_insurance_id FROM visit_insurances WHERE visit_id = ?")->execute([$newId, $id]);
            elseif ($insId) saveVisitExtras($pdo, $newId, (int)$src['patient_id'], $insId, saveVisitInsurance($pdo, (int)$src['patient_id'], $insId, $input), $input);
            if ($sid) {
                $cs = $pdo->prepare("SELECT 1 FROM service_catalog sc WHERE sc.id = ? AND (sc.speciality = 'Consultation' OR sc.procedure_name LIKE 'MEDICAL CERTIFICAT%') AND sc.is_active = 1");
                $cs->execute([$sid]);
                if (!$cs->fetchColumn() || !createConsultationInvoice($pdo, $newId, $sid, $uid, null)) throw new RuntimeException('Invalid consultation fee');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e instanceof RuntimeException ? $e->getMessage() : 'Could not resend: ' . $e->getMessage(), 422); }
        log_activity($pdo, 'CREATE', 'visits', 'Visit opened: ' . $visitNo . ' (resent from ' . $src['visit_no'] . ' to ' . $deptName . ')', $newId, $visitNo);
        success(['id' => $newId, 'visit_no' => $visitNo, 'department' => $deptName], 'New visit ' . $visitNo . ' opened for ' . $deptName, 201);
    }

    if ($action === 'change_departments') {
        cg_require_open($pdo, (int)$id, 'change its departments; open a new visit for the patient');
        if (!in_array($visit['status'], ['open', 'in_progress'], true)) error('Only open or in-progress visits can be changed', 409);
        $want = []; $feeSet = [];
        foreach ((array)($input['departments'] ?? []) as $x) {
            $d = (int)($x['department_id'] ?? 0);
            if (!$d) error('Select a service on every row', 422);
            if (array_key_exists($d, $want)) error('A service is selected twice', 422);
            $want[$d] = !empty($x['service_id']) ? (int)$x['service_id'] : null;
            if (array_key_exists('service_id', $x)) $feeSet[$d] = true; // fee only touched when the caller sends service_id (Open Visit extras)
        }
        if (!$want) error('At least one service is required', 422);
        // One visit = one service, for everyone (another service needs its own visit)
        if (count($want) > 1) error('A visit can only have one service. Open a new visit for the other service.', 422);
        ensure_referral_schema($pdo);
        $vq = $pdo->prepare("SELECT patient_id, department_id, consultation_status FROM visits WHERE id = ?");
        $vq->execute([$id]);
        $v = $vq->fetch(PDO::FETCH_ASSOC);
        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
        $oldMain = (int)$v['department_id'];
        $newMain = array_key_first($want);
        $wasSent = in_array($v['consultation_status'], ['waiting', 'in_consultation', 'now_serving'], true);
        $sent = true; // saving services always puts every not-yet-started service in the pending queue
        $pdo->beginTransaction();
        try {
            // keep each fee tied to its department before the main department moves
            if ($oldMain) $pdo->prepare("UPDATE invoices i SET i.department_id = ? WHERE i.visit_id = ? AND i.department_id IS NULL AND EXISTS (SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = i.id AND ii.category = 'consultation')")->execute([$oldMain, $id]);
            $dn = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
            // 1) services taken away (even if consultation started; saved consultation records are kept); unpaid fee cancelled, paid fee stays
            foreach (array_diff(visitDeptIds($pdo, $id), array_keys($want)) as $d) {
                $dn->execute([$d]); $name = $dn->fetchColumn() ?: ('#' . $d);
                $pdo->prepare("DELETE FROM visit_department_history WHERE visit_id = ? AND department_id = ? AND status IN ('pending','in_progress')")->execute([$id, $d]);
                $pdo->prepare("DELETE FROM consultations WHERE visit_id = ? AND department_id = ? AND status = 'draft'")->execute([$id, $d]);
                setVisitConsultationFee($pdo, $id, $d, null, $uid);
            }
            // 2) services kept / added: no fee here (each department's doctor bills the consultation as a normal procedure); (patient already waiting) the queue + consultation record
            foreach ($want as $d => $svc) {
                $dn->execute([$d]); $name = $dn->fetchColumn() ?: ('#' . $d);
                if (isset($feeSet[$d])) { // consultation fee of this service: its own invoice, tied to the department
                    try { consultCheckService($pdo, 'full', $svc); } catch (RuntimeException $e) { throw new RuntimeException("$name: " . $e->getMessage()); }
                    setVisitConsultationFee($pdo, $id, $d, $svc, $uid);
                }
                $cs = $pdo->prepare("SELECT status FROM consultations WHERE visit_id = ? AND department_id = ?"); $cs->execute([$id, $d]);
                $cst = $cs->fetchColumn();
                if ($sent && ($cst === false || $cst === 'draft')) { // a service already in consultation / done is not queued again
                    $h = $pdo->prepare("SELECT id FROM visit_department_history WHERE visit_id = ? AND department_id = ? AND status IN ('pending','in_progress')"); $h->execute([$id, $d]);
                    if (!$h->fetch()) $pdo->prepare("INSERT INTO visit_department_history (visit_id, patient_id, department_id, assigned_by, status, referred_by, priority, referred_at) VALUES (?,?,?,?, 'pending', ?, 'routine', NOW())")
                        ->execute([$id, $v['patient_id'], $d, $uid, $uid]);
                    $c = $pdo->prepare("SELECT id FROM consultations WHERE visit_id = ? AND department_id = ?"); $c->execute([$id, $d]);
                    if (!$c->fetch()) $pdo->prepare("INSERT INTO consultations (visit_id, patient_id, department_id, status, created_at) VALUES (?,?,?, 'draft', NOW())")->execute([$id, $v['patient_id'], $d]);
                }
            }
            // 3) main department (the waiting list / queue follows it); the old department's doctor no longer applies
            if ($newMain !== $oldMain || !$wasSent) {
                if ($newMain !== $oldMain) $pdo->prepare("UPDATE visits SET department_id = ?, doctor_id = NULL, doctor_name = NULL WHERE id = ?")->execute([$newMain, $id]);
                if ($sent) {
                    $qn = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(queue_no, 3) AS UNSIGNED)), 0) + 1 FROM visits WHERE department_id = ? AND visit_date >= CURDATE() AND visit_date < CURDATE() + INTERVAL 1 DAY AND queue_no IS NOT NULL");
                    $qn->execute([$newMain]);
                    $pdo->prepare("UPDATE visits SET queue_no = ?, queued_at = NOW(), consultation_status = 'waiting', status = 'in_progress' WHERE id = ? AND closed_at IS NULL")->execute(['Q' . str_pad($qn->fetchColumn(), 2, '0', STR_PAD_LEFT), $id]);
                }
            }
            $pdo->commit();
        } catch (RuntimeException $e) { $pdo->rollBack(); error($e->getMessage(), 422); }
        log_activity($pdo, 'UPDATE', 'visits', 'Visit #' . $id . ' services set: dept ids ' . implode(',', array_keys($want)), $id);
        success(null, 'Services updated');
    }

    if ($action === 'assign_consultation') {
        cg_require_open($pdo, (int)$id, 'send it to consultation; open a new visit for the patient');
        $deptId     = isset($input['department_id']) ? (int)$input['department_id'] : null;
        $doctorName = isset($input['doctor_name']) ? trim($input['doctor_name']) : null;
        if (!$deptId) error('department_id is required', 422);

        // Get visit details
        $vStmt = $pdo->prepare("SELECT patient_id, status FROM visits WHERE id = ?");
        $vStmt->execute([$id]);
        $visit = $vStmt->fetch();
        if (!$visit) error('Visit not found', 404);

        // Create department history entry for tracking
        $doctorId = isset($input['doctor_id']) ? (int)$input['doctor_id'] : null;
        $sessUser = (int)($_SESSION['user_id'] ?? 0) ?: null; // the sender is the signed-in user, never the request body
        ensure_referral_schema($pdo);
        $priority = in_array($input['priority'] ?? '', ['urgent', 'critical'], true) ? $input['priority'] : 'routine';
        $crit = ($priority !== 'routine' && !empty($input['critical_info']) && is_array($input['critical_info'])) ? json_encode($input['critical_info'], JSON_UNESCAPED_UNICODE) : null;
        $chk = $pdo->prepare("SELECT id FROM visit_department_history WHERE visit_id = ? AND department_id = ? AND status = 'pending'");
        $chk->execute([$id, $deptId]);
        $created = !$chk->fetch(); // false = patient already waiting for this department: no second row (callers must not bill again)
        if ($created) {
            $pdo->prepare("
                INSERT INTO visit_department_history (visit_id, patient_id, department_id, assigned_by, assigned_to, status, doctor_notes, referred_by, priority, critical_info, referred_at)
                VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, NOW())
            ")->execute([$id, $visit['patient_id'], $deptId, $sessUser, $doctorId, $input['notes'] ?? null, $sessUser, $priority, $crit]);
            if ($priority !== 'routine') {
                $pn = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM patients WHERE id = ?");
                $pn->execute([$visit['patient_id']]);
                $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role) VALUES ('critical_referral', ?, ?, ?, ?, 'doctor')")
                    ->execute([strtoupper($priority) . ' referral', ($pn->fetchColumn() ?: 'Patient') . ' referred by nurse' . (!empty($input['critical_info']['condition']) ? ': ' . $input['critical_info']['condition'] : ''), $id, $visit['patient_id']]);
            }
        }

        $pdo->prepare("UPDATE visits SET department_id=?, doctor_id=COALESCE(?, doctor_id), doctor_name=?, consultation_status='waiting', status='in_progress' WHERE id=? AND closed_at IS NULL")
            ->execute([$deptId, $doctorId ?: null, $doctorName ?: null, $id]);

        // Create a consultation record so the doctor sees the patient
        $existConsult = $pdo->prepare("SELECT id FROM consultations WHERE visit_id=? AND department_id=?");
        $existConsult->execute([$id, $deptId]);
        if (!$existConsult->fetch()) {
            $pdo->prepare("
                INSERT INTO consultations (visit_id, patient_id, department_id, doctor_id, doctor_name, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'draft', NOW())
            ")->execute([$id, $visit['patient_id'], $deptId, $doctorId, $doctorName ?: null]);
        }

        log_activity($pdo, 'UPDATE', 'visits', 'Visit #' . $id . ' assigned to consultation: dept_id=' . $deptId . ($doctorName ? ', doctor=' . $doctorName : ''), $id, null);
        success(['created' => $created], 'Consultation assigned');
    }

    if ($action === 'send_to_department') {
        cg_require_open($pdo, (int)$id, 'send it to a department; open a new visit for the patient');
        $deptId  = isset($input['department_id']) ? (int)$input['department_id'] : null;
        $userId  = (int)($_SESSION['user_id'] ?? 0) ?: null; // the sender is the signed-in user, never the request body
        $notes   = $input['notes'] ?? null;
        ensure_referral_schema($pdo);
        if (!$deptId) error('department_id is required', 422);
        $dc = $pdo->prepare("SELECT COUNT(*) FROM departments WHERE id = ? AND is_active = 1");
        $dc->execute([$deptId]);
        if (!$dc->fetchColumn()) error('That department does not exist or is not active.', 422);

        // Get visit's patient
        $vStmt = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?");
        $vStmt->execute([$id]);
        $visit = $vStmt->fetch();
        if (!$visit) error('Visit not found', 404);

        // Check if already assigned
        $chk = $pdo->prepare("SELECT id FROM visit_department_history WHERE visit_id = ? AND department_id = ?");
        $chk->execute([$id, $deptId]);
        if ($chk->fetch()) error('Visit already assigned to this department', 409);

        // Create department history entry
        $pdo->prepare("
            INSERT INTO visit_department_history (visit_id, patient_id, department_id, assigned_by, assigned_to, status, doctor_notes, referred_by, priority, referred_at)
            VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, 'routine', NOW())
        ")->execute([$id, $visit['patient_id'], $deptId, $userId, $input['assigned_to'] ?? null, $notes, $userId]);

        // Get next queue number for the department today
        $qStmt = $pdo->prepare("
            SELECT COALESCE(MAX(CAST(SUBSTRING(queue_no, 3) AS UNSIGNED)), 0) + 1
            FROM visits 
            WHERE department_id = ? AND visit_date >= CURDATE() AND visit_date < CURDATE() + INTERVAL 1 DAY AND queue_no IS NOT NULL
        ");
        $qStmt->execute([$deptId]);
        $nextQ = str_pad($qStmt->fetchColumn(), 2, '0', STR_PAD_LEFT);
        $queueNo = 'Q' . $nextQ;

        // Update visit with department, queue info, and consultation_status
        $pdo->prepare("UPDATE visits SET department_id = ?, status = 'in_progress', queue_no = ?, queued_at = NOW(), consultation_status = 'waiting' WHERE id = ? AND closed_at IS NULL")
            ->execute([$deptId, $queueNo, $id]);

        log_activity($pdo, 'UPDATE', 'visits', 'Visit #' . $id . ' sent to department ID=' . $deptId . ', queue: ' . $queueNo, $id, $queueNo);
        success(['queue_no' => $queueNo], 'Patient sent to department successfully');
    }

    // A doctor of an ADDED department (not the visit's main one) starts: only that department's queue row moves.
    // The visit-wide status and the main department's doctor are left alone.
    if (!empty($input['for_department_id']) && ($input['consultation_status'] ?? '') === 'in_consultation') {
        $fd = (int)$input['for_department_id'];
        $md = $pdo->prepare("SELECT department_id FROM visits WHERE id = ?");
        $md->execute([$id]);
        if ($fd && (int)$md->fetchColumn() !== $fd) {
            $pdo->prepare("UPDATE visit_department_history SET status = 'in_progress', assigned_to = ? WHERE visit_id = ? AND department_id = ? AND status IN ('pending','in_progress')")
                ->execute([$_SESSION['user_id'] ?? null, $id, $fd]);
            success(null, 'Consultation started');
        }
    }

    $fields = []; $params = [];
    $allowed = ['payment_type','insurance_id','insurance_status','insurance_note','department_id','doctor_id','doctor_name','visit_type','status','chief_complaint','notes','consultation_status'];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $input)) { $fields[] = "$f = ?"; $params[] = $input[$f]; }
    }
    if (!$fields) error('Nothing to update', 422);

    // Block cancellation if there are pending/issued invoices
    if (isset($input['status']) && $input['status'] === 'cancelled') {
        $invCheck = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE visit_id = ? AND status IN ('issued','partial')");
        $invCheck->execute([$id]);
        $pendingInvoices = (int)$invCheck->fetchColumn();
        if ($pendingInvoices > 0) {
            error('Cannot cancel this visit. There are ' . $pendingInvoices . ' pending invoice(s) that must be paid or cancelled first.', 422);
        }
        // Add cancelled_by and cancelled_at when cancelling
        $userId = $_SESSION['user_id'] ?? null;
        $fields[] = "cancelled_by = ?";
        $fields[] = "cancelled_at = NOW()";
        $params[] = $userId;
    }

    // Handle completion - add completed_by and completed_at when marking as completed
    if (isset($input['status']) && $input['status'] === 'completed') {
        $userId = $_SESSION['user_id'] ?? null;
        $fields[] = "completed_by = ?";
        $fields[] = "completed_at = NOW()";
        $params[] = $userId;
    }

    $params[] = $id;
    $pdo->prepare("UPDATE visits SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
    
    // Create detailed logs based on what was updated
    $logDescription = 'Visit #' . $id . ' updated';
    $visitRef = null;
    
    if (isset($input['status'])) {
        // Get visit details for detailed logging
        $vChk = $pdo->prepare("SELECT v.*, CONCAT(p.first_name, ' ', p.last_name) as patient_name, p.patient_no FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ?");
        $vChk->execute([$id]);
        $visitDetails = $vChk->fetch();
        $visitRef = $visitDetails ? $visitDetails['visit_no'] : null;
        $patientInfo = $visitDetails ? $visitDetails['patient_name'] . ' (' . $visitDetails['patient_no'] . ')' : '';
        
        if ($input['status'] === 'cancelled') {
            $userId = $_SESSION['user_id'] ?? null;
            $userStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) as user_name FROM users WHERE id = ?");
            $userStmt->execute([$userId]);
            $userData = $userStmt->fetch();
            $cancelledByName = $userData ? $userData['user_name'] : ('User #' . $userId);
            
            $logDescription = 'Visit cancelled: ' . ($visitRef ?: 'Visit #' . $id) . ' for ' . $patientInfo . ' | Cancelled by: ' . $cancelledByName;
        } elseif ($input['status'] === 'completed') {
            $userId = $_SESSION['user_id'] ?? null;
            $userStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) as user_name FROM users WHERE id = ?");
            $userStmt->execute([$userId]);
            $userData = $userStmt->fetch();
            $completedByName = $userData ? $userData['user_name'] : ('User #' . $userId);
            
            $logDescription = 'Visit completed: ' . ($visitRef ?: 'Visit #' . $id) . ' for ' . $patientInfo . ' | Completed by: ' . $completedByName;
        }
    }
    
    log_activity($pdo, 'UPDATE', 'visits', $logDescription, $id, $visitRef);
    success(null, 'Visit updated');
}

// ===== DELETE =====
if ($method === 'DELETE') {
    if (!$id) error('Visit ID required', 422);
    $chk = $pdo->prepare("SELECT id, visit_no FROM visits WHERE id = ?");
    $chk->execute([$id]);
    $delVisit = $chk->fetch();
    if (!$delVisit) error('Visit not found', 404);
    cg_require_open($pdo, (int)$id, 'delete it; its records can only be viewed');
    // Nothing cascades in the database: cancel what is still waiting on this visit so no queue (nurse, lab, departments) keeps it
    $pdo->prepare("UPDATE medical_orders SET status = 'cancelled' WHERE visit_id = ? AND status NOT IN ('completed','cancelled')")->execute([$id]);
    try { $pdo->prepare("UPDATE visit_department_history SET status = 'cancelled' WHERE visit_id = ? AND status IN ('pending','in_progress')")->execute([$id]); } catch (PDOException $e) {}
    $pdo->prepare("DELETE FROM visits WHERE id = ?")->execute([$id]);
    log_activity($pdo, 'DELETE', 'visits', 'Visit deleted: ' . $delVisit['visit_no'], $id, $delVisit['visit_no']);
    success(null, 'Visit deleted');
}

error('Method not allowed', 405);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error('Database error: ' . $e->getMessage(), 500);
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error('Server error: ' . $e->getMessage(), 500);
}
?>

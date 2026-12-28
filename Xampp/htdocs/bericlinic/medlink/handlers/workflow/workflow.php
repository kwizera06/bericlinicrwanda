<?php
// handlers/workflow/workflow.php
// Visit closure (checks, then close) and patient transfers (internal bed moves, external referrals). A transfer is requested here,
// approved by an admin here (transfer_decide), then prepared, sent and completed here.
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/billing-calc.php';
require_once __DIR__ . '/../../includes/tariff.php';
require_once __DIR__ . '/../../includes/transfer_schema.php';
require_once __DIR__ . '/../../includes/clinical_guard.php'; // who may close a visit; a closed visit's records are locked
require_once __DIR__ . '/../../includes/visit_reopen.php';   // completed consultations: reopened only through Approvals > Visit Requests

function jsonResponse($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }
function success($d = null, $m = 'Success', $s = 200) { jsonResponse(['success' => true, 'message' => $m, 'data' => $d], $s); }
function error($m, $s = 400) { jsonResponse(['success' => false, 'message' => $m], $s); }
function wf_log(PDO $pdo, $a, $mod, $d, $id = null, $ref = null) { if (function_exists('log_activity')) log_activity($pdo, $a, $mod, $d, $id, $ref); }
function wf_user_name(PDO $pdo, int $id): string {
    $q = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id = ?"); $q->execute([$id]);
    return $q->fetchColumn() ?: 'A user';
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$uid = (int)($_SESSION['user_id'] ?? 0);
$input = json_decode(file_get_contents('php://input'), true) ?? [];
tr_ensure_schema($pdo); // DDL, so before any transaction
cg_boot($pdo);
// Reopening a closed visit: an admin reopens directly; other staff ask, and an admin approves or rejects (admin-reopened rows are stored approved)
schema_once('visit_reopen_requests_v1', function () use ($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_reopen_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        visit_id INT NOT NULL,
        reason TEXT NOT NULL,
        status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
        requested_by INT NULL,
        requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        review_note TEXT NULL,
        KEY idx_vrr_visit (visit_id, status),
        KEY idx_vrr_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
});
vr_schema($pdo); // kind ('visit' | 'consultation') + department_id on visit_reopen_requests
// reopened_at: set when an admin reopens the visit. From then on every doctor and nurse may work on it and close it (cg_close_denied).
schema_once('visit_reopened_at_v1', function () use ($pdo) {
    if (!$pdo->query("SHOW COLUMNS FROM visits LIKE 'reopened_at'")->fetch()) $pdo->exec("ALTER TABLE visits ADD COLUMN reopened_at DATETIME NULL, ADD COLUMN reopened_by INT NULL");
});

// Unlock a closed visit (inside the caller's transaction). It is open to every doctor and nurse, not to one department.
function wf_reopen_visit(PDO $pdo, array $v, int $uid, string $reason): string {
    $pdo->prepare("UPDATE visits SET closed_at = NULL, status = 'in_progress', consultation_status = 'in_consultation', completed_at = NULL, completed_by = NULL, reopened_at = NOW(), reopened_by = ? WHERE id = ?")
        ->execute([$uid ?: null, $v['id']]);
    // Its consultations become editable again; completing one closes the visit again as usual
    $pdo->prepare("UPDATE consultations SET status = 'draft' WHERE visit_id = ? AND status = 'completed'")->execute([$v['id']]);
    wf_log($pdo, 'UPDATE', 'visits', "Visit reopened: {$v['visit_no']} for {$v['patient_name']} | Reason: $reason", (int)$v['id'], $v['visit_no']);
    return "Visit {$v['visit_no']} reopened. Every doctor and nurse can now work on it.";
}

// Who decides reopen requests and may reopen directly: an admin, or anyone granted Approvals > Visit Requests in Roles & Access
function wf_can_reopen(PDO $pdo): bool { return appr_can($pdo, APPR_VISIT_PAGE); }

// A department's completed consultation on an open visit (kind = consultation), locked for update
function wf_lock_done_consult(PDO $pdo, int $visitId, int $deptId): array {
    $q = $pdo->prepare("SELECT v.id, v.visit_no, v.patient_id, v.closed_at, CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
            c.id AS consultation_id, c.status AS consultation_status, d.name AS department
        FROM visits v JOIN patients p ON p.id = v.patient_id
        LEFT JOIN consultations c ON c.id = (SELECT MAX(c2.id) FROM consultations c2 WHERE c2.visit_id = v.id AND c2.department_id = ?)
        LEFT JOIN departments d ON d.id = ? WHERE v.id = ? FOR UPDATE");
    $q->execute([$deptId, $deptId, $visitId]);
    $v = $q->fetch(PDO::FETCH_ASSOC);
    if (!$v) { $pdo->rollBack(); error('Visit not found', 404); }
    if ($v['closed_at']) { $pdo->rollBack(); error('This visit is closed: ask to reopen the visit instead.', 409); }
    if ($v['consultation_status'] !== 'completed') { $pdo->rollBack(); error('This consultation is not completed: it can be worked on without approval.', 409); }
    return $v;
}

// Who may ask for a reopen: Visit closure users, and every doctor and nurse (they ask from My Department too)
function wf_need_request(PDO $pdo, int $uid): void {
    if (canUsePage($pdo, 'workflow.php?module=workflow&sub=closure')) return;
    $q = $pdo->prepare("SELECT (SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug IN ('doctor','nurse')) + (LOWER(u.role) IN ('doctor','nurse')) FROM users u WHERE u.id = ?");
    $q->execute([$uid]);
    if (!(int)$q->fetchColumn()) error('Only a doctor or a nurse can ask to reopen a visit.', 403);
}

function wf_lock_closed_visit(PDO $pdo, int $visitId): array {
    $v = $pdo->prepare("SELECT v.id, v.visit_no, v.status, v.closed_at, CONCAT(p.first_name, ' ', p.last_name) AS patient_name FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ? FOR UPDATE");
    $v->execute([$visitId]);
    $v = $v->fetch(PDO::FETCH_ASSOC);
    if (!$v) { $pdo->rollBack(); error('Visit not found', 404); }
    if (!$v['closed_at']) { $pdo->rollBack(); error('This visit is not closed.', 409); }
    return $v;
}

// Access follows the sidebar: a role may use a step only if that step's menu item is granted to it
function wf_need(PDO $pdo, int $uid, string $sub): void {
    if (!canUsePage($pdo, "workflow.php?module=workflow&sub=$sub")) error('Your role does not have access to this step.', 403);
}

// Simple invoice for the transfer charges (ambulance km + extra cost lines), priced at the visit's tariff
function wf_invoice(PDO $pdo, int $patientId, int $visitId, array $lines, int $uid, string $note): int {
    $v = $pdo->prepare("SELECT payment_type, insurance_id FROM visits WHERE id = ?");
    $v->execute([$visitId]);
    $v = $v->fetch(PDO::FETCH_ASSOC) ?: ['payment_type' => 'self_pay', 'insurance_id' => null];
    $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,0,0,0,'issued',?,?,NOW())")
        ->execute([generateInvoiceNo($pdo), $visitId, $patientId, $v['payment_type'], $v['insurance_id'], $note, $uid ?: null]);
    $invId = (int)$pdo->lastInsertId();
    foreach ($lines as $l) {
        $sid = $l['service_id'] ?? null;
        $price = (float)($l['unit_price'] ?? 0);
        if ($sid) {
            // Insurer's agreed price (Insurance Prices) on an insured visit, else the self-pay / regional price
            $insCo = (in_array($v['payment_type'], ['insurance', 'mixed'], true) && $v['insurance_id'] && !visitForeignTariff($pdo, $visitId)) ? (int)$v['insurance_id'] : null;
            $cat = servicePrice($pdo, (int)$sid, $insCo, visitTariff($pdo, $visitId, $patientId));
            $price = $cat ?: (float)($l['fallback_price'] ?? 0);
        }
        $qty = max(1, (int)$l['quantity']);
        $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, total) VALUES (?,?,?,?,?,?,?)")
            ->execute([$invId, $sid, $l['description'], $l['category'], $qty, $price, $price * $qty]);
    }
    recalcInvoice($pdo, $invId);
    return $invId;
}

// What stops (or should slow down) closing a visit. Blockers cannot be skipped; warnings need a confirmation.
function wf_visit_checks(PDO $pdo, int $visitId): array {
    $bed = $pdo->prepare("SELECT COUNT(*) FROM bed_assignments WHERE visit_id = ? AND status = 'active'");
    $bed->execute([$visitId]);
    $inv = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN status IN ('issued','partial') THEN balance ELSE 0 END), 0) AS unpaid FROM invoices WHERE visit_id = ? AND status <> 'cancelled'");
    $inv->execute([$visitId]);
    $inv = $inv->fetch();
    $ord = $pdo->prepare("SELECT COUNT(*) FROM medical_orders WHERE visit_id = ? AND status IN ('ordered','in_progress')");
    $ord->execute([$visitId]);
    return ['admitted' => (int)$bed->fetchColumn(), 'invoices' => (int)$inv['n'], 'unpaid' => round((float)$inv['unpaid'], 2), 'pending_orders' => (int)$ord->fetchColumn()];
}

const WF_VISIT_SELECT = "SELECT v.id, v.patient_id, v.reopened_at, v.visit_no, v.visit_date, v.visit_type, v.status, v.payment_type, v.consultation_status, v.completed_at, v.closed_at, v.beri_employee,
        CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
        v.doctor_name AS doctor_name, d.name AS department,
        (SELECT COUNT(*) FROM bed_assignments b WHERE b.visit_id = v.id AND b.status = 'active') AS admitted,
        (SELECT COUNT(*) FROM invoices i WHERE i.visit_id = v.id AND i.status <> 'cancelled') AS invoices,
        (SELECT COALESCE(SUM(i.balance), 0) FROM invoices i WHERE i.visit_id = v.id AND i.status IN ('issued','partial')) AS unpaid,
        (SELECT COUNT(*) FROM medical_orders m WHERE m.visit_id = v.id AND m.status IN ('ordered','in_progress')) AS pending_orders,
        CONCAT(cb.first_name, ' ', cb.last_name) AS closed_by_name
    FROM visits v JOIN patients p ON p.id = v.patient_id
    LEFT JOIN departments d ON d.id = v.department_id LEFT JOIN users cb ON cb.id = v.completed_by";

try {
    if ($method === 'GET' && $action === 'closure_list') {
        wf_need($pdo, $uid, 'closure');
        $closed = ($_GET['view'] ?? 'open') === 'closed';
        // Open = not closed yet. A visit finished elsewhere (ward discharge, transfer, payment) still waits here until a doctor closes it.
        $q = trim($_GET['search'] ?? '');
        // Closed: the last 30 days, or any date when searching (to find an older visit to reopen)
        $w = [$closed ? "v.closed_at IS NOT NULL" . ($q === '' ? " AND v.closed_at >= CURDATE() - INTERVAL 30 DAY" : '') : "v.closed_at IS NULL AND v.status <> 'cancelled'"];
        $p = [];
        if ($q !== '') {
            $w[] = "(CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR p.patient_no LIKE ? OR v.visit_no LIKE ?)";
            array_push($p, ...array_fill(0, 4, "%$q%"));
        }
        $s = $pdo->prepare(WF_VISIT_SELECT . ' WHERE ' . implode(' AND ', $w) . ($closed ? ' ORDER BY v.closed_at DESC LIMIT 200' : ' ORDER BY v.reopened_at IS NULL, v.visit_date, v.id LIMIT 500'));
        $s->execute($p);
        $rows = $s->fetchAll();
        if (!$closed) foreach ($rows as &$r) { $r['close_denied'] = cg_close_denied($pdo, (int)$r['id']); } // why this user may not close it (null = may)
        unset($r);
        if ($closed && $rows) { // a reopen request already waiting for this visit
            $pend = $pdo->query("SELECT r.visit_id, r.id, r.requested_by, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS by_name
                FROM visit_reopen_requests r LEFT JOIN users u ON u.id = r.requested_by WHERE r.status = 'pending' AND r.kind = 'visit' AND r.visit_id IN (" . implode(',', array_map(fn($r) => (int)$r['id'], $rows)) . ")")->fetchAll(PDO::FETCH_ASSOC);
            $byVisit = array_column($pend, null, 'visit_id');
            foreach ($rows as &$r) $r['reopen_request'] = $byVisit[$r['id']] ?? null;
            unset($r);
        }
        success($rows);
    }

    // ---- Reopen a closed visit ----
    // scope=inbox: Approvals > Visit Requests (everyone's requests, for those who decide). Otherwise: the caller's own requests (Visit closure).
    if ($method === 'GET' && $action === 'reopen_requests') {
        $inbox = ($_GET['scope'] ?? '') === 'inbox';
        if ($inbox) { if (!wf_can_reopen($pdo)) error('You do not have access to Visit Requests.', 403); }
        else wf_need_request($pdo, $uid);
        $w = []; $p = [];
        if ($inbox && ($_GET['view'] ?? 'pending') === 'decided') {
            $w[] = "r.status IN ('approved','rejected')";
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
            $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
            $w[] = 'DATE(r.reviewed_at) BETWEEN ? AND ?'; array_push($p, $from, $to);
        } else {
            $w[] = "r.status = 'pending'";
        }
        if (!$inbox) { $w[] = 'r.requested_by = ?'; $p[] = $uid; }
        $s = $pdo->prepare("SELECT r.*, v.patient_id, v.visit_no, v.visit_date, v.closed_at, v.doctor_name, COALESCE(rd.name, d.name) AS department,
                CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
                TRIM(CONCAT(COALESCE(rq.first_name,''),' ',COALESCE(rq.last_name,''))) AS requested_by_name,
                TRIM(CONCAT(COALESCE(rv.first_name,''),' ',COALESCE(rv.last_name,''))) AS reviewed_by_name
            FROM visit_reopen_requests r JOIN visits v ON v.id = r.visit_id JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id LEFT JOIN departments rd ON rd.id = r.department_id LEFT JOIN users rq ON rq.id = r.requested_by LEFT JOIN users rv ON rv.id = r.reviewed_by
            WHERE " . implode(' AND ', $w) . ' ORDER BY r.id DESC LIMIT 200');
        $s->execute($p);
        success($s->fetchAll(PDO::FETCH_ASSOC));
    }

    // Admin / Visit Requests access: reopen now. Anyone else with Visit closure access: send a request to Approvals > Visit Requests.
    if ($method === 'POST' && $action === 'reopen') {
        $admin = wf_can_reopen($pdo);
        if (!$admin) wf_need_request($pdo, $uid);
        $visitId = (int)($input['visit_id'] ?? 0);
        $reason = trim((string)($input['reason'] ?? ''));
        if (!$visitId) error('visit_id required', 422);
        if ($reason === '') error('Give the reason for reopening the visit', 422);
        if (($input['kind'] ?? 'visit') === 'consultation') { // a completed consultation on an open visit
            $deptId = (int)($input['department_id'] ?? 0);
            if (!$deptId) error('department_id required', 422);
            $pdo->beginTransaction();
            $v = wf_lock_done_consult($pdo, $visitId, $deptId);
            $dup = $pdo->prepare("SELECT id FROM visit_reopen_requests WHERE visit_id = ? AND kind = 'consultation' AND department_id = ? AND status = 'pending' FOR UPDATE");
            $dup->execute([$visitId, $deptId]);
            $pendingId = (int)$dup->fetchColumn();
            $what = "consultation of {$v['department']}, visit {$v['visit_no']} ({$v['patient_name']})";
            if (!$admin) {
                if ($pendingId) { $pdo->rollBack(); error('A reopen request for this consultation is already waiting for approval.', 409); }
                $pdo->prepare("INSERT INTO visit_reopen_requests (visit_id, kind, department_id, reason, requested_by) VALUES (?,'consultation',?,?,?)")
                    ->execute([$visitId, $deptId, $reason, $uid ?: null]);
                wf_log($pdo, 'CREATE', 'consultations', "Reopen requested: $what | Reason: $reason", $visitId, $v['visit_no']);
                $pdo->commit();
                appr_notify($pdo, APPR_VISIT_PAGE, 'reopen_request', 'Reopen request: completed consultation', wf_user_name($pdo, $uid) . " asks to reopen the $what. Reason: $reason", $visitId, (int)$v['patient_id'], $uid);
                success(null, 'Reopen request sent. It waits in Approvals > Visit Requests.');
            }
            vr_reopen_consultation($pdo, $visitId, $deptId);
            if ($pendingId) $pdo->prepare("UPDATE visit_reopen_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?")->execute([$uid, $reason, $pendingId]);
            else $pdo->prepare("INSERT INTO visit_reopen_requests (visit_id, kind, department_id, reason, status, requested_by, reviewed_by, reviewed_at) VALUES (?,'consultation',?,?,'approved',?,?,NOW())")
                ->execute([$visitId, $deptId, $reason, $uid ?: null, $uid ?: null]);
            wf_log($pdo, 'UPDATE', 'consultations', "Consultation reopened: $what | Reason: $reason", $visitId, $v['visit_no']);
            $pdo->commit();
            appr_settle($pdo, 'reopen_request', $visitId, $uid);
            success(null, "The $what is reopened.");
        }
        $pdo->beginTransaction();
        $v = wf_lock_closed_visit($pdo, $visitId);
        $dup = $pdo->prepare("SELECT id, requested_by FROM visit_reopen_requests WHERE visit_id = ? AND kind = 'visit' AND status = 'pending' FOR UPDATE");
        $dup->execute([$visitId]);
        $pending = $dup->fetch(PDO::FETCH_ASSOC);
        if (!$admin) {
            if ($pending) { $pdo->rollBack(); error('A reopen request for this visit is already waiting for approval.', 409); }
            $pdo->prepare("INSERT INTO visit_reopen_requests (visit_id, reason, requested_by) VALUES (?,?,?)")
                ->execute([$visitId, $reason, $uid ?: null]);
            wf_log($pdo, 'CREATE', 'visits', "Reopen requested: {$v['visit_no']} for {$v['patient_name']} | Reason: $reason", $visitId, $v['visit_no']);
            $pdo->commit();
            appr_notify($pdo, APPR_VISIT_PAGE, 'reopen_request', 'Reopen request: closed visit', wf_user_name($pdo, $uid) . " asks to reopen visit {$v['visit_no']} ({$v['patient_name']}). Reason: $reason", $visitId, null, $uid);
            success(null, "Reopen request sent. It waits in Approvals > Visit Requests.");
        }
        $msg = wf_reopen_visit($pdo, $v, $uid, $reason);
        // A request someone else left waiting is settled by this reopen
        if ($pending) $pdo->prepare("UPDATE visit_reopen_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?")->execute([$uid, $reason, $pending['id']]);
        else $pdo->prepare("INSERT INTO visit_reopen_requests (visit_id, reason, status, requested_by, reviewed_by, reviewed_at) VALUES (?,?,'approved',?,?,NOW())")
            ->execute([$visitId, $reason, $uid ?: null, $uid ?: null]);
        $pdo->commit();
        success(null, $msg);
    }

    if ($method === 'POST' && $action === 'reopen_decide') {
        if (!wf_can_reopen($pdo)) error('You do not have access to Visit Requests.', 403);
        $decision = $input['decision'] ?? '';
        if (!in_array($decision, ['approve', 'reject'], true)) error('Unknown decision', 422);
        $note = trim((string)($input['note'] ?? ''));
        if ($decision === 'reject' && $note === '') error('Give a reason for rejecting', 422);
        $pdo->beginTransaction();
        $r = $pdo->prepare("SELECT * FROM visit_reopen_requests WHERE id = ? FOR UPDATE");
        $r->execute([(int)($input['id'] ?? 0)]);
        $r = $r->fetch(PDO::FETCH_ASSOC);
        if (!$r) { $pdo->rollBack(); error('Request not found', 404); }
        if ($r['status'] !== 'pending') { $pdo->rollBack(); error("This request is already {$r['status']}.", 409); }
        if ((int)$r['requested_by'] === $uid && !isUserAdmin($pdo)) { $pdo->rollBack(); error('You cannot decide your own request.', 403); }
        $isConsult = ($r['kind'] ?? 'visit') === 'consultation';
        $vq = $pdo->prepare("SELECT v.visit_no, v.patient_id, d.name AS department FROM visits v LEFT JOIN departments d ON d.id = ? WHERE v.id = ?");
        $vq->execute([(int)$r['department_id'], (int)$r['visit_id']]);
        $vi = $vq->fetch(PDO::FETCH_ASSOC) ?: ['visit_no' => '#' . $r['visit_id'], 'patient_id' => null, 'department' => ''];
        $what = $isConsult ? "consultation of {$vi['department']} (visit {$vi['visit_no']})" : "visit {$vi['visit_no']}";
        if ($decision === 'reject') {
            $pdo->prepare("UPDATE visit_reopen_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?")->execute([$uid, $note, $r['id']]);
            wf_log($pdo, 'UPDATE', 'visits', "Reopen request #{$r['id']} rejected ($what) | $note", (int)$r['visit_id']);
            $pdo->commit();
            appr_settle($pdo, 'reopen_request', (int)$r['visit_id'], $uid);
            appr_tell($pdo, (int)$r['requested_by'], 'reopen_decision', 'Reopen request rejected', "Your request to reopen the $what was rejected. Reason: $note", (int)$r['visit_id'], (int)$vi['patient_id']);
            success(null, 'Request rejected');
        }
        if ($isConsult) {
            wf_lock_done_consult($pdo, (int)$r['visit_id'], (int)$r['department_id']);
            vr_reopen_consultation($pdo, (int)$r['visit_id'], (int)$r['department_id']);
            wf_log($pdo, 'UPDATE', 'consultations', "Consultation reopened: $what | Reason: {$r['reason']}" . ($note !== '' ? " (approver: $note)" : ''), (int)$r['visit_id'], $vi['visit_no']);
            $msg = "The $what is reopened. The doctor can add to it now.";
        } else {
            $v = wf_lock_closed_visit($pdo, (int)$r['visit_id']);
            $msg = wf_reopen_visit($pdo, $v, $uid, $r['reason'] . ($note !== '' ? " (approver: $note)" : ''));
        }
        $pdo->prepare("UPDATE visit_reopen_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?")->execute([$uid, $note ?: null, $r['id']]);
        $pdo->commit();
        appr_settle($pdo, 'reopen_request', (int)$r['visit_id'], $uid);
        appr_tell($pdo, (int)$r['requested_by'], 'reopen_decision', 'Reopen request approved', "Your request to reopen the $what was approved. You can work on it now." . ($note !== '' ? " Note: $note" : ''), (int)$r['visit_id'], (int)$vi['patient_id']);
        success(null, $msg);
    }

    if ($method === 'POST' && $action === 'reopen_cancel') { // the requester withdraws their own request
        wf_need_request($pdo, $uid);
        $c = $pdo->prepare("UPDATE visit_reopen_requests SET status = 'cancelled' WHERE id = ? AND status = 'pending' AND requested_by = ?");
        $c->execute([(int)($input['id'] ?? 0), $uid]);
        if (!$c->rowCount()) error('Request not found or already decided', 404);
        success(null, 'Request withdrawn');
    }

    if ($method === 'POST' && $action === 'closure_close') {
        wf_need($pdo, $uid, 'closure');
        $visitId = (int)($input['visit_id'] ?? 0);
        if (!$visitId) error('visit_id required', 422);
        if ($why = cg_close_denied($pdo, $visitId)) error($why, 403); // doctors of the department the patient is in
        $pdo->beginTransaction();
        $v = $pdo->prepare("SELECT v.id, v.visit_no, v.status, v.closed_at, CONCAT(p.first_name, ' ', p.last_name) AS patient_name FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ? FOR UPDATE");
        $v->execute([$visitId]);
        $v = $v->fetch();
        if (!$v) { $pdo->rollBack(); error('Visit not found', 404); }
        if ($v['closed_at']) { $pdo->rollBack(); error('This visit is already closed.', 409); }
        if ($v['status'] === 'cancelled') { $pdo->rollBack(); error('This visit was cancelled.', 409); }
        $c = wf_visit_checks($pdo, $visitId);
        if ($c['admitted'] > 0) { $pdo->rollBack(); error('The patient is still admitted to a bed. Discharge the patient first.', 409); }
        if ($c['unpaid'] > 0) { $pdo->rollBack(); error('The visit still has unpaid invoices (' . number_format($c['unpaid']) . ' RWF). Collect the payment or cancel the invoice first.', 409); }
        if ($c['pending_orders'] > 0 && empty($input['confirm_pending'])) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'code' => 'confirm_pending', 'message' => "{$c['pending_orders']} lab / imaging / procedure order(s) are not finished yet. Close the visit anyway?"], 409);
        }
        $pdo->prepare("UPDATE visits SET status = 'completed', consultation_status = 'done', closed_at = NOW(), completed_by = ?, completed_at = COALESCE(completed_at, NOW()) WHERE id = ?")->execute([$uid, $visitId]);
        // referrals to other departments still waiting end with the visit: the patient leaves every waiting list
        $pdo->prepare("UPDATE visit_department_history SET status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE visit_id = ? AND status IN ('pending','in_progress')")->execute([$visitId]);
        $note = trim((string)($input['note'] ?? ''));
        wf_log($pdo, 'UPDATE', 'visits', "Visit closed: {$v['visit_no']} for {$v['patient_name']}" . ($c['pending_orders'] ? " (closed with {$c['pending_orders']} unfinished order(s))" : '') . ($note !== '' ? " | $note" : ''), $visitId, $v['visit_no']);
        $pdo->commit();
        success(null, "Visit {$v['visit_no']} closed");
    }

    if ($method === 'GET' && $action === 'transfer_history') {
        wf_need($pdo, $uid, 'transfers');
        $s = $pdo->query("SELECT n.id, n.assigned_at, n.notes, CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
                wo.name AS from_ward, ro.room_number AS from_room, bo.bed_number AS from_bed,
                wn.name AS to_ward, rn.room_number AS to_room, bn.bed_number AS to_bed, CONCAT(u.first_name, ' ', u.last_name) AS by_name
            FROM bed_assignments n
            JOIN patients p ON p.id = n.patient_id
            JOIN beds bn ON bn.id = n.bed_id JOIN rooms rn ON rn.id = n.room_id JOIN wards wn ON wn.id = n.ward_id
            LEFT JOIN bed_assignments o ON o.id = (SELECT o2.id FROM bed_assignments o2 WHERE o2.patient_id = n.patient_id AND o2.visit_id <=> n.visit_id AND o2.id < n.id ORDER BY o2.id DESC LIMIT 1)
            LEFT JOIN beds bo ON bo.id = o.bed_id LEFT JOIN rooms ro ON ro.id = o.room_id LEFT JOIN wards wo ON wo.id = o.ward_id
            LEFT JOIN users u ON u.id = n.created_by
            WHERE n.assignment_type = 'transfer' ORDER BY n.id DESC LIMIT 200");
        success($s->fetchAll());
    }

    // ---- Patient transfers: requested -> approved (approvals page) -> prepared -> in transit -> completed ----
    if ($method === 'GET' && $action === 'transfer_list') {
        wf_need($pdo, $uid, 'transfers');
        $type = $_GET['type'] ?? '';
        $typed = in_array($type, ['internal', 'external'], true);
        $s = $pdo->prepare(AP_TRANSFER_SELECT . ($typed ? ' WHERE t.transfer_type = ?' : '') . ' ORDER BY t.id DESC LIMIT 300');
        $s->execute($typed ? [$type] : []);
        success($s->fetchAll());
    }

    if ($method === 'GET' && $action === 'transfer_costs') {
        wf_need($pdo, $uid, 'transfers');
        $s = $pdo->prepare("SELECT c.service_id, c.description, c.quantity, c.unit_price FROM patient_transfer_costs c WHERE c.transfer_id = ? ORDER BY c.id");
        $s->execute([(int)($_GET['id'] ?? 0)]);
        success($s->fetchAll());
    }

    if ($method === 'GET' && $action === 'cost_services') { // catalog lines for the cost editor
        wf_need($pdo, $uid, 'transfers');
        $q = '%' . trim($_GET['q'] ?? '') . '%';
        $s = $pdo->prepare("SELECT id, procedure_name FROM service_catalog WHERE procedure_name LIKE ? OR rhic LIKE ? ORDER BY procedure_name LIMIT 20");
        $s->execute([$q, $q]);
        success($s->fetchAll());
    }

    if ($method === 'POST' && $action === 'transfer_create') {
        wf_need($pdo, $uid, 'transfers');
        $type = $input['type'] ?? '';
        $reason = trim((string)($input['reason'] ?? ''));
        if (!in_array($type, ['internal', 'external'], true)) error('Choose internal or external transfer', 422);
        if ($reason === '') error('The reason for the transfer is required', 422);
        $urgency = in_array($input['urgency'] ?? '', ['routine', 'urgent', 'emergency'], true) ? $input['urgency'] : 'routine';
        $scope = $type === 'external' && ($input['scope'] ?? '') === 'partial' ? 'partial' : 'complete'; // partial: the patient goes out for a service and comes back
        $a = $pdo->prepare("SELECT id, patient_id, visit_id, bed_id FROM bed_assignments WHERE id = ? AND status = 'active'");
        $a->execute([(int)($input['assignment_id'] ?? 0)]);
        $a = $a->fetch();
        if (!$a) error('This patient is no longer admitted', 404);
        $open = $pdo->prepare("SELECT transfer_no FROM patient_transfers WHERE patient_id = ? AND status IN ('requested','approved','prepared','in_transit') LIMIT 1");
        $open->execute([$a['patient_id']]);
        if ($no = $open->fetchColumn()) error("This patient already has an open transfer ($no).", 409);

        $toBed = $toRoom = $toWard = null;
        $facility = trim((string)($input['to_facility'] ?? ''));
        if ($type === 'internal') {
            $b = $pdo->prepare("SELECT b.id, b.room_id, r.ward_id FROM beds b JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.status = 'available' AND b.is_active = 1");
            $b->execute([(int)($input['to_bed_id'] ?? 0)]);
            $b = $b->fetch();
            if (!$b) error('Choose a free destination bed', 422);
            if ((int)$b['id'] === (int)$a['bed_id']) error('The patient is already in that bed', 422);
            [$toBed, $toRoom, $toWard] = [(int)$b['id'], (int)$b['room_id'], (int)$b['ward_id']];
            $facility = '';
        } elseif ($facility === '') {
            error('The receiving facility is required', 422);
        }
        // Ambulance charge: the tariff line "Ambulance per 1km" x the distance (external transfers only)
        $km = $type === 'external' ? max(0, (int)($input['km'] ?? 0)) : 0;
        $svc = null;
        if ($km > 0) {
            $c = $pdo->prepare("SELECT id FROM service_catalog WHERE rhic = ? LIMIT 1");
            $c->execute([TR_AMBULANCE_RHIC]);
            if (!($svc = $c->fetchColumn())) error('The tariff line ' . TR_AMBULANCE_RHIC . ' (Ambulance per 1km) is missing from the service catalog.', 422);
        }
        $txt = fn($k) => ($v = trim((string)($input[$k] ?? ''))) === '' ? null : $v;
        if ($type === 'external' && $txt('consent_by') === null) error('Record who gave consent for the transfer (the patient or the guardian).', 422);
        $pdo->beginTransaction();
        $no = next_doc_no($pdo, 'patient_transfers', 'transfer_no', 'TRF-' . date('Ym') . '-');
        $pdo->prepare("INSERT INTO patient_transfers (transfer_no, transfer_type, patient_id, visit_id, assignment_id, urgency, reason, clinical_condition, to_ward_id, to_room_id, to_bed_id, to_facility, transport, accompanied_by, service_id, charge_qty, requested_by, scope)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$no, $type, $a['patient_id'], $a['visit_id'], $a['id'], $urgency, $reason, $txt('clinical_condition'), $toWard, $toRoom, $toBed, $facility ?: null,
                       $txt('transport'), $txt('accompanied_by'), $svc, max(1, $km), $uid, $scope]);
        $newId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE patient_transfers SET oxygen_monitoring = ?, consent_by = ?, referral_documents = ? WHERE id = ?")->execute([$txt('oxygen_monitoring'), $txt('consent_by'), $txt('referral_documents'), $newId]);
        wf_log($pdo, 'CREATE', 'ward', "Transfer requested: $no ($type, $urgency)", $newId, $no);
        $pdo->commit();
        success(['id' => $newId, 'transfer_no' => $no], "Transfer $no requested. It waits for admin approval.");
    }

    if ($method === 'POST' && $action === 'transfer_decide') {
        if (!isUserAdmin($pdo)) error('Only an admin can decide patient transfers.', 403);
        $decision = $input['decision'] ?? '';
        if (!in_array($decision, ['approve', 'reject'], true)) error('Unknown decision', 422);
        $note = trim((string)($input['note'] ?? ''));
        if ($decision === 'reject' && $note === '') error('Give a reason for rejecting', 422);
        $pdo->beginTransaction();
        $t = $pdo->prepare("SELECT id, transfer_no, status FROM patient_transfers WHERE id = ? FOR UPDATE");
        $t->execute([(int)($input['id'] ?? 0)]);
        $t = $t->fetch();
        if (!$t) { $pdo->rollBack(); error('Transfer not found', 404); }
        if ($t['status'] !== 'requested') { $pdo->rollBack(); error("This transfer is already {$t['status']}.", 409); }
        $new = $decision === 'approve' ? 'approved' : 'rejected';
        $pdo->prepare("UPDATE patient_transfers SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ?")->execute([$new, $uid, $note ?: null, $t['id']]);
        wf_log($pdo, 'UPDATE', 'ward', "Transfer {$t['transfer_no']} $new", (int)$t['id'], $t['transfer_no']);
        $pdo->commit();
        success(null, "Transfer {$t['transfer_no']} $new");
    }
    if ($method === 'POST' && ($action === 'transfer_step' || $action === 'transfer_cancel')) {
        wf_need($pdo, $uid, 'transfers');
        $pdo->beginTransaction();
        $t = $pdo->prepare("SELECT * FROM patient_transfers WHERE id = ? FOR UPDATE");
        $t->execute([(int)($input['id'] ?? 0)]);
        $t = $t->fetch();
        if (!$t) { $pdo->rollBack(); error('Transfer not found', 404); }
        $st = $t['status'];

        if ($action === 'transfer_cancel') {
            if (!in_array($st, ['requested', 'approved', 'prepared'], true)) { $pdo->rollBack(); error("A transfer that is $st cannot be cancelled.", 409); }
            $pdo->prepare("UPDATE patient_transfers SET status = 'cancelled' WHERE id = ?")->execute([$t['id']]);
            wf_log($pdo, 'UPDATE', 'ward', "Transfer cancelled: {$t['transfer_no']}", (int)$t['id'], $t['transfer_no']);
            $pdo->commit();
            success(null, 'Transfer cancelled');
        }

        $step = $input['step'] ?? '';
        $need = ['prepare' => 'approved', 'depart' => 'prepared', 'complete' => 'in_transit', 'return' => 'completed'][$step] ?? null;
        if (!$need) { $pdo->rollBack(); error('Unknown step', 422); }
        if ($st !== $need) { $pdo->rollBack(); error("This transfer is $st; it must be $need for this step.", 409); }
        $note = trim((string)($input['handover_note'] ?? ''));
        $invoiceMsg = '';
        if ($step === 'return' && $t['scope'] !== 'partial') { $pdo->rollBack(); error('Only a partial transfer has a return step.', 422); }
        // Extra costs (oxygen, escort, ...) are edited at the Prepare and Complete steps: the list sent replaces the saved one
        if (in_array($step, ['prepare', 'complete'], true) && isset($input['costs']) && is_array($input['costs'])) {
            $pdo->prepare("DELETE FROM patient_transfer_costs WHERE transfer_id = ?")->execute([$t['id']]);
            foreach ($input['costs'] as $c) {
                $svcId = (int)($c['service_id'] ?? 0) ?: null;
                $desc = trim((string)($c['description'] ?? ''));
                if ($desc === '') continue;
                $pdo->prepare("INSERT INTO patient_transfer_costs (transfer_id, service_id, description, quantity, unit_price, created_by) VALUES (?,?,?,?,?,?)")
                    ->execute([$t['id'], $svcId, $desc, max(1, (int)($c['quantity'] ?? 1)), max(0, (float)($c['unit_price'] ?? 0)), $uid ?: null]);
            }
        }

        if ($step === 'prepare') {
            $pdo->prepare("UPDATE patient_transfers SET status = 'prepared', prepared_at = NOW(), handover_note = COALESCE(NULLIF(?, ''), handover_note), facility_accepted = ?,
                    transport = COALESCE(NULLIF(?, ''), transport), accompanied_by = COALESCE(NULLIF(?, ''), accompanied_by) WHERE id = ?")
                ->execute([$note, !empty($input['facility_accepted']) ? 1 : 0, trim((string)($input['transport'] ?? '')), trim((string)($input['accompanied_by'] ?? '')), $t['id']]);
        } elseif ($step === 'depart') {
            $pdo->prepare("UPDATE patient_transfers SET status = 'in_transit', departed_at = NOW() WHERE id = ?")->execute([$t['id']]);
        } elseif ($step === 'return') {
            $pdo->prepare("UPDATE patient_transfers SET status = 'returned', returned_at = NOW(), handover_note = COALESCE(NULLIF(?, ''), handover_note) WHERE id = ?")->execute([$note, $t['id']]);
        } else {
            $a = $pdo->prepare("SELECT id, bed_id, patient_id, visit_id FROM bed_assignments WHERE id = ? AND status = 'active' FOR UPDATE");
            $a->execute([$t['assignment_id']]);
            $a = $a->fetch();
            if (!$a) { $pdo->rollBack(); error('The patient is no longer in that bed.', 409); }
            if ($t['transfer_type'] === 'internal') {
                $claim = $pdo->prepare("UPDATE beds SET status = 'occupied' WHERE id = ? AND status = 'available' AND is_active = 1");
                $claim->execute([$t['to_bed_id']]);
                if ($claim->rowCount() !== 1) { $pdo->rollBack(); error('The destination bed is no longer available. Cancel and request again with another bed.', 409); }
                $pdo->prepare("UPDATE beds SET status = 'available' WHERE id = ?")->execute([$a['bed_id']]);
                $pdo->prepare("UPDATE bed_assignments SET status = 'transferred', discharged_at = NOW() WHERE id = ?")->execute([$a['id']]);
                $pdo->prepare("INSERT INTO bed_assignments (patient_id, visit_id, bed_id, room_id, ward_id, assignment_type, status, notes, created_by) VALUES (?,?,?,?,?,'transfer','active',?,?)")
                    ->execute([$a['patient_id'], $a['visit_id'], $t['to_bed_id'], $t['to_room_id'], $t['to_ward_id'], "{$t['transfer_no']}: {$t['reason']}", $uid]);
                $pdo->prepare("UPDATE admission_requests SET assigned_bed_id = ? WHERE patient_id = ? AND assigned_bed_id = ?")->execute([$t['to_bed_id'], $a['patient_id'], $a['bed_id']]);
            } elseif ($t['scope'] !== 'partial') {
                // Leaves this hospital for good: same effect as a discharge with outcome "transferred"
                $pdo->prepare("UPDATE bed_assignments SET status = 'discharged', discharged_at = NOW(), discharged_by = ?, discharge_status = 'transferred', transfer_facility = ?,
                        discharge_notes = COALESCE(discharge_notes, ?), notes = CONCAT(COALESCE(notes,''), ?) WHERE id = ?")
                    ->execute([$uid ?: null, $t['to_facility'], "Transfer {$t['transfer_no']}", " [Discharge Status: transfer] {$t['transfer_no']} to {$t['to_facility']}", $a['id']]);
                $pdo->prepare("UPDATE beds SET status = 'cleaning' WHERE id = ?")->execute([$a['bed_id']]);
                if ($a['visit_id']) $pdo->prepare("UPDATE visits SET status = ?, consultation_status = 'done' WHERE id = ?")->execute([visitDebt($pdo, (int)$a['visit_id']) > 0 ? 'in_progress' : 'completed', $a['visit_id']]); // a debt keeps the visit open
            } // partial transfer: the bed and the visit stay open until the patient returns
            $pdo->prepare("UPDATE patient_transfers SET status = 'completed', arrived_at = NOW(), completed_at = NOW(), completed_by = ?, handover_note = COALESCE(NULLIF(?, ''), handover_note) WHERE id = ?")
                ->execute([$uid, $note, $t['id']]);
        }
        wf_log($pdo, 'UPDATE', 'ward', "Transfer {$t['transfer_no']}: $step", (int)$t['id'], $t['transfer_no']);
        $pdo->commit();

        // The ambulance km and the extra cost lines go on one invoice once the patient has really moved (never for a transfer that did not happen).
        // Every line is priced at the patient's tariff (insurer / foreign / facility) by createWardOrderInvoice.
        if ($step === 'complete' && $t['visit_id']) {
            $lines = [];
            if ($t['service_id']) {
                $sc = $pdo->prepare("SELECT procedure_name, GREATEST(COALESCE(primary_health_facility,0), COALESCE(secondary_health_facility,0), COALESCE(tertiary_health_facility,0)) AS price FROM service_catalog WHERE id = ?");
                $sc->execute([$t['service_id']]);
                $sc = $sc->fetch();
                if ($sc && (float)$sc['price'] > 0) {
                    $lines[] = ['service_id' => (int)$t['service_id'], 'description' => $sc['procedure_name'] . ' (' . (int)$t['charge_qty'] . ' km)', 'quantity' => (int)$t['charge_qty'], 'category' => 'emergency'];
                } else {
                    $invoiceMsg = ' No price is set for the ambulance charge in the tariff, so it was not invoiced.';
                }
            }
            $cs = $pdo->prepare("SELECT service_id, description, quantity, unit_price FROM patient_transfer_costs WHERE transfer_id = ? ORDER BY id");
            $cs->execute([$t['id']]);
            foreach ($cs->fetchAll() as $c) {
                $line = ['description' => $c['description'], 'quantity' => (int)$c['quantity'], 'category' => 'emergency'];
                if ($c['service_id']) { $line['service_id'] = (int)$c['service_id']; $line['unit_price'] = 0; $line['fallback_price'] = (float)$c['unit_price']; }
                else { $line['unit_price'] = (float)$c['unit_price']; }
                $lines[] = $line;
            }
            if ($lines) {
                try {
                    $invId = wf_invoice($pdo, (int)$t['patient_id'], (int)$t['visit_id'], $lines, $uid, "Patient transfer {$t['transfer_no']}");
                    $pdo->prepare("UPDATE patient_transfers SET invoice_id = ? WHERE id = ?")->execute([$invId, $t['id']]);
                    $invoiceMsg = ' Charges added to a new invoice.';
                } catch (Throwable $e) {
                    error_log('transfer invoice: ' . $e->getMessage());
                    $invoiceMsg = ' The charges could not be invoiced; add them by hand.';
                }
            }
        }
        success(null, 'Transfer ' . ['prepare' => 'prepared', 'depart' => 'in transit', 'complete' => 'completed', 'return' => 'marked as returned'][$step] . '.' . $invoiceMsg);
    }

    error('Unknown action', 404);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error('DB: ' . $e->getMessage(), 500);
}

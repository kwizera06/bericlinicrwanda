<?php
// includes/visit_reopen.php — a completed consultation is locked until an approver reopens it.
// Once a department's consultation is completed (visit still open: waiting for payment, referred...), nobody adds to it: no field,
// no prescription, no new lab / imaging / pharmacy order from that department. The doctor presses "Request reopen"; the request
// waits in Approvals > Visit Requests (same tab as closed visits, kind = 'consultation'). An approver reopens it, then work goes on.
// Hospitalised patients and patients in observation / emergency care are never locked this way (their care goes on every day).
require_once __DIR__ . '/approvers.php';

/** visit_reopen_requests (created by handlers/workflow/workflow.php) also holds consultation requests: kind + department_id. */
function vr_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return; $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_reopen_requests (
            id INT AUTO_INCREMENT PRIMARY KEY, visit_id INT NOT NULL, reason TEXT NOT NULL,
            status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
            requested_by INT NULL, requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_by INT NULL, reviewed_at DATETIME NULL, review_note TEXT NULL,
            KEY idx_vrr_visit (visit_id, status), KEY idx_vrr_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!$pdo->query("SHOW COLUMNS FROM visit_reopen_requests LIKE 'kind'")->fetch())
            $pdo->exec("ALTER TABLE visit_reopen_requests ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT 'visit' AFTER visit_id, ADD COLUMN department_id INT NULL AFTER kind");
    } catch (Throwable $e) { error_log('vr_schema: ' . $e->getMessage()); }
}

/** Hospitalised, waiting for admission, or in emergency triage / treatment / observation. */
function vr_inpatient(PDO $pdo, int $visitId): bool {
    $sql = ["SELECT 1 FROM bed_assignments WHERE visit_id = ? AND status = 'active'",
            "SELECT 1 FROM consultations WHERE visit_id = ? AND outcome = 'admitted'"];
    if ($pdo->query("SHOW TABLES LIKE 'emergency_cases'")->fetchColumn()) $sql[] = "SELECT 1 FROM emergency_cases WHERE visit_id = ? AND status IN ('triage','treatment','observation')";
    if ($pdo->query("SHOW TABLES LIKE 'admission_requests'")->fetchColumn()) $sql[] = "SELECT 1 FROM admission_requests WHERE visit_id = ? AND status = 'pending'";
    foreach ($sql as $s) { $q = $pdo->prepare($s . ' LIMIT 1'); $q->execute([$visitId]); if ($q->fetchColumn()) return true; }
    return false;
}

/**
 * The completed consultation that locks this visit for this department, or null when work may go on.
 * With a department: that department's consultation. Without: locked only when every consultation of the visit is completed.
 * A closed visit is not handled here (cg_require_open locks it).
 */
function vr_locked_consult(PDO $pdo, int $visitId, int $deptId = 0): ?array {
    if (!$visitId) return null;
    $v = $pdo->prepare("SELECT closed_at FROM visits WHERE id = ?"); $v->execute([$visitId]);
    if ($v->fetchColumn()) return null;
    $sel = "SELECT c.id, c.department_id, c.status, c.completed_at, d.name AS department FROM consultations c LEFT JOIN departments d ON d.id = c.department_id WHERE c.visit_id = ?";
    if ($deptId) {
        $q = $pdo->prepare("$sel AND c.department_id = ? ORDER BY c.id DESC LIMIT 1"); $q->execute([$visitId, $deptId]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c || $c['status'] !== 'completed') return null;
    } else {
        $q = $pdo->prepare("$sel ORDER BY c.id DESC"); $q->execute([$visitId]);
        $all = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$all) return null;
        foreach ($all as $r) if ($r['status'] !== 'completed') return null;
        $c = $all[0];
    }
    return vr_inpatient($pdo, $visitId) ? null : $c;
}

/** Stop a write to a completed consultation (409, code consultation_completed). */
function vr_require_active(PDO $pdo, int $visitId, int $deptId = 0): void {
    $c = vr_locked_consult($pdo, $visitId, $deptId);
    if (!$c) return;
    $msg = 'The consultation' . ($c['department'] ? ' of ' . $c['department'] : '') . ' for this visit is already completed. '
         . 'To add to it, press "Request reopen" (My Department > Completed): an approver in Approvals > Visit Requests must agree first.';
    $extra = ['code' => 'consultation_completed', 'visit_id' => $visitId, 'department_id' => (int)$c['department_id']];
    if (function_exists('cg_fail')) cg_fail($pdo, $msg, 409, $extra);
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => $msg] + $extra);
    exit();
}

/** Reopen a department's completed consultation (the visit stays open): back to draft and into today's queue. */
function vr_reopen_consultation(PDO $pdo, int $visitId, int $deptId): void {
    $pdo->prepare("UPDATE consultations SET status='draft' WHERE visit_id=? AND status='completed'" . ($deptId ? " AND department_id=?" : "") . " ORDER BY id DESC LIMIT 1")
        ->execute($deptId ? [$visitId, $deptId] : [$visitId]);
    if ($deptId) $pdo->prepare("UPDATE visit_department_history SET status='pending', completed_at=NULL WHERE visit_id=? AND department_id=? AND status='completed' ORDER BY id DESC LIMIT 1")
        ->execute([$visitId, $deptId]);
    $pdo->prepare("UPDATE visits SET status='in_progress', consultation_status='in_consultation', visit_date=CURDATE(), queued_at=NOW() WHERE id=? AND closed_at IS NULL")
        ->execute([$visitId]);
}

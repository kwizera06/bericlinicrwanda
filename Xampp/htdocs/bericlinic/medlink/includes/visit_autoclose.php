<?php
// includes/visit_autoclose.php
// A visit whose consultation was completed 48 hours ago and that nobody closed is closed automatically, under the same
// rules as the Visit Closure screen (handlers/workflow/workflow.php):
//  - never while the patient is hospitalised (active bed, or an admission request still waiting for a bed)
//  - never while the patient is in emergency observation / treatment
//  - never while the visit still has unpaid invoices (only fully paid visits close)
//  - not while a doctor is still writing in the visit (no consultation activity in the last 48 hours)
// There is no scheduler on XAMPP: api.php calls va_run() on every request and the job itself runs at most every 5 minutes.

const VA_HOURS = 48;          // hours after the consultation was completed
const VA_EVERY_MINUTES = 5;   // how often the check runs at most
const VA_BATCH = 200;         // visits closed per run at most

function va_run(PDO $pdo): void {
    if ($pdo->inTransaction()) return;
    try {
        if (!va_claim($pdo)) return;
        foreach (va_candidates($pdo) as $v) va_close($pdo, $v);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('visit auto-close: ' . $e->getMessage());
    }
}

/** One run per VA_EVERY_MINUTES across all users (an atomic UPDATE decides who runs it). */
function va_claim(PDO $pdo): bool {
    try {
        $u = $pdo->prepare("UPDATE app_job_runs SET last_run = NOW() WHERE job = 'visit_autoclose' AND last_run < NOW() - INTERVAL " . VA_EVERY_MINUTES . " MINUTE");
        $u->execute();
        if ($u->rowCount() > 0) return true;
        $c = $pdo->query("SELECT COUNT(*) FROM app_job_runs WHERE job = 'visit_autoclose'")->fetchColumn();
        if ((int)$c > 0) return false;
    } catch (PDOException $e) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_job_runs (job VARCHAR(60) PRIMARY KEY, last_run DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $i = $pdo->prepare("INSERT IGNORE INTO app_job_runs (job, last_run) VALUES ('visit_autoclose', NOW())");
    $i->execute();
    return $i->rowCount() > 0;
}

/** Open visits whose consultation was completed more than VA_HOURS ago and that nothing keeps open. */
function va_candidates(PDO $pdo): array {
    $h = (int)VA_HOURS;
    $hasEr = (bool)$pdo->query("SHOW TABLES LIKE 'emergency_cases'")->fetchColumn();
    $hasAr = (bool)$pdo->query("SHOW TABLES LIKE 'admission_requests'")->fetchColumn();
    $sql = "SELECT v.id, v.visit_no, CONCAT(p.first_name, ' ', p.last_name) AS patient_name
        FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE v.closed_at IS NULL AND v.status <> 'cancelled'
          AND EXISTS (SELECT 1 FROM consultations c WHERE c.visit_id = v.id AND c.status = 'completed' AND c.completed_at IS NOT NULL)
          AND (SELECT MAX(c.completed_at) FROM consultations c WHERE c.visit_id = v.id AND c.status = 'completed') <= NOW() - INTERVAL $h HOUR
          AND NOT EXISTS (SELECT 1 FROM consultations c WHERE c.visit_id = v.id AND COALESCE(c.updated_at, c.created_at) > NOW() - INTERVAL $h HOUR)
          AND NOT EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id AND b.status = 'active')
          AND NOT EXISTS (SELECT 1 FROM consultations c WHERE c.visit_id = v.id AND c.outcome = 'admitted'
                          AND NOT EXISTS (SELECT 1 FROM bed_assignments b2 WHERE b2.visit_id = v.id))"
        . ($hasAr ? " AND NOT EXISTS (SELECT 1 FROM admission_requests ar WHERE ar.visit_id = v.id AND ar.status = 'pending')" : '')
        . ($hasEr ? " AND NOT EXISTS (SELECT 1 FROM emergency_cases e WHERE e.visit_id = v.id AND e.status IN ('triage','treatment','observation'))" : '')
        . " AND (SELECT COALESCE(SUM(i.balance), 0) FROM invoices i WHERE i.visit_id = v.id AND i.status IN ('issued','partial')) <= 0
        ORDER BY v.id LIMIT " . (int)VA_BATCH;
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function va_close(PDO $pdo, array $v): void {
    $pdo->beginTransaction();
    $u = $pdo->prepare("UPDATE visits SET status = 'completed', consultation_status = 'done', closed_at = NOW(), completed_at = COALESCE(completed_at, NOW()) WHERE id = ? AND closed_at IS NULL");
    $u->execute([(int)$v['id']]);
    if (!$u->rowCount()) { $pdo->rollBack(); return; }
    $pdo->prepare("UPDATE visit_department_history SET status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE visit_id = ? AND status IN ('pending','in_progress')")->execute([(int)$v['id']]);
    $pdo->prepare("UPDATE patient_queue SET status = 'done', done_at = COALESCE(done_at, NOW()) WHERE visit_id = ? AND status <> 'done'")->execute([(int)$v['id']]);
    require_once __DIR__ . '/activity_log.php';
    if (function_exists('log_activity')) {
        log_activity($pdo, 'UPDATE', 'visits', "Visit closed automatically: {$v['visit_no']} for {$v['patient_name']} (" . VA_HOURS . " h after the consultation was completed)", (int)$v['id'], $v['visit_no']);
    }
    $pdo->commit();
}

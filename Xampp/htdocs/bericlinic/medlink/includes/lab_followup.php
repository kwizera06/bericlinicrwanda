<?php
// includes/lab_followup.php — "results ready" follow-up for reception, and the rule that reception never sees lab results.
// A visit is pending when every lab order on it (cancelled / no_sample ignored) is completed and nobody has closed it:
// closed = a doctor opened the results, or reception clicked "Patient notified". A later result change reopens it.

const LAB_FOLLOWUP_DAYS = 7; // older results are not listed

function lf_ensure_schema(PDO $pdo): void {
    schema_once('lab_followups', function () use ($pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lab_result_followups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            visit_id INT NOT NULL,
            results_at DATETIME NOT NULL,
            closed_how ENUM('doctor_viewed','patient_notified') NOT NULL,
            closed_by INT NULL,
            closed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_visit_results (visit_id, results_at)
        ) DEFAULT CHARSET=utf8mb4");
    });
}

function lf_roles(PDO $pdo, int $userId): array {
    static $cache = [];
    if (!isset($cache[$userId])) {
        $q = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?
                            UNION SELECT role FROM users WHERE id = ?");
        $q->execute([$userId, $userId]);
        $cache[$userId] = array_map('strtolower', array_filter($q->fetchAll(PDO::FETCH_COLUMN)));
    }
    return $cache[$userId];
}

// Receptionist with no role that is entitled to results.
function lf_reception_only(array $roles): bool {
    return in_array('receptionist', $roles, true)
        && !array_intersect($roles, ['admin', 'doctor', 'nurse', 'lab', 'lab_tech', 'laboratory', 'clinical_director', 'managing_director']);
}

// Visits waiting for a call. Deliberately returns no test names and no results.
function lf_pending(PDO $pdo, int $visitId = 0): array {
    lf_ensure_schema($pdo);
    $days = LAB_FOLLOWUP_DAYS;
    $q = $pdo->prepare("
        SELECT x.visit_id, x.results_at, v.visit_no, p.patient_no, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.phone
        FROM (SELECT visit_id, MAX(completed_at) AS results_at
              FROM medical_orders
              WHERE order_type = 'lab' AND status NOT IN ('cancelled','no_sample')
                AND visit_id IN (SELECT visit_id FROM medical_orders WHERE order_type = 'lab' AND status = 'completed'
                                 AND completed_at >= NOW() - INTERVAL $days DAY" . ($visitId ? " AND visit_id = ?" : '') . ")
              GROUP BY visit_id
              HAVING SUM(status <> 'completed') = 0) x
        JOIN visits v ON v.id = x.visit_id AND v.status <> 'cancelled'
        JOIN patients p ON p.id = v.patient_id
        LEFT JOIN lab_result_followups f ON f.visit_id = x.visit_id AND f.results_at >= x.results_at
        WHERE f.id IS NULL
        ORDER BY x.results_at DESC
        LIMIT 200");
    $q->execute($visitId ? [$visitId] : []);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

// Returns false when the visit is not pending (already closed, or results not complete).
function lf_close(PDO $pdo, int $visitId, string $how, int $userId): bool {
    $row = $visitId ? (lf_pending($pdo, $visitId)[0] ?? null) : null;
    if (!$row) return false;
    $pdo->prepare("INSERT IGNORE INTO lab_result_followups (visit_id, results_at, closed_how, closed_by) VALUES (?,?,?,?)")
        ->execute([$visitId, $row['results_at'], $how, $userId ?: null]);
    return true;
}

// Blanks lab results anywhere in a decoded JSON response.
function lf_scrub($value) {
    if (is_object($value)) {
        if (($value->order_type ?? null) === 'lab' || property_exists($value, 'test_name')) {
            foreach (['result', 'details'] as $k) if (property_exists($value, $k)) $value->$k = null;
        }
        foreach (get_object_vars($value) as $k => $v) $value->$k = lf_scrub($v);
    } elseif (is_array($value)) {
        foreach ($value as $k => $v) $value[$k] = lf_scrub($v);
    }
    return $value;
}

// Called by api.php for every authenticated request.
function lf_api_guard(PDO $pdo, string $endpoint, string $action): void {
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if (!$userId) return;
    $roles = lf_roles($pdo, $userId);

    // A doctor loading a visit's lab results closes the reception follow-up.
    if ($endpoint === 'consultation/consult' && $action === 'lab_results' && in_array('doctor', $roles, true)) {
        try { lf_close($pdo, (int)($_GET['visit_id'] ?? 0), 'doctor_viewed', $userId); } catch (Throwable $e) { /* never blocks the doctor */ }
    }

    if (!lf_reception_only($roles)) return;

    $blocked = $endpoint === 'lab/lab' || $endpoint === 'reports/hmis' || $endpoint === 'activity-log'
        || ($endpoint === 'consultation/consult' && in_array($action, ['lab_results', 'patient_results', 'orders', 'history', 'visit_orders_summary'], true))
        || ($endpoint === 'patients/visits' && $action === 'lab_results');
    if ($blocked) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Laboratory results are not available to reception.']);
        exit();
    }

    ob_start(function (string $body) use ($endpoint) {
        $json = json_decode($body);
        if (!is_object($json)) return $body;
        if ($endpoint === 'patients/patient-file' && isset($json->data)) {
            $json->data->lab = [];
            $json->data->blood_counts = [];
            // old-system documents include scanned lab results
            $json->data->documents = array_values(array_filter($json->data->documents ?? [], fn($d) => ($d->source ?? '') !== 'old system'));
        }
        if ($endpoint === 'notifications' && isset($json->data->notifications)) {
            $json->data->notifications = array_values(array_filter($json->data->notifications, fn($n) => !in_array($n->type ?? '', ['lab_ready', 'lab_no_sample'], true)));
        }
        return json_encode(lf_scrub($json), JSON_INVALID_UTF8_SUBSTITUTE);
    });
}

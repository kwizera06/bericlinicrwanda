<?php
// includes/clinical_guard.php
// Who may change a clinical record, and when.
//  - Every doctor / nurse can read every record of a patient.
//  - Only the author of a record can change or delete it (no admin override).
//  - Once the visit is closed (visits.closed_at set: Visit closure tab, or a consultation completed as treated / discharged / follow-up)
//    nothing can be added, changed or deleted. The author may change a record once after an admin approves a correction request.
//  - Consultation text fields are owned field by field: the first person to save a field owns it; others add their own
//    entries under it ("Add new"), which they alone can change.
//  - Fields 1 to 7 of the general consultation (CG_FIRST_DOCTOR_FIELDS) belong to the first doctor only: a doctor who takes
//    over the patient reads them, but cannot fill an empty one nor add an entry. The other fields stay open to them.
// Every change to an existing record goes to edit_audit_log (before / after, who, when, approved request if any).

require_once __DIR__ . '/edit_audit_schema.php';
require_once __DIR__ . '/activity_log.php';

// Consultation fields owned one by one. Group decides who owns legacy data (backfill): step1 = notes & history, step3 = diagnosis & plan.
const CG_CONSULT_FIELDS = [
    'chief_complaint'        => ['Chief complaints', 1],
    'history'                => ['Past medical history', 1],
    'antecedents'            => ['Antecedents', 1],
    'complement_anamnese'    => ['Complement d\'anamnese', 1],
    'examination'            => ['Physical examination', 1],
    'echographic'            => ['Echographic', 1],
    'review_of_systems'      => ['Review of systems', 1],
    'investigation'          => ['Investigation', 1],
    'extra_oral'             => ['Extra oral examination', 1],
    'intra_oral'             => ['Intra oral examination', 1],
    'differential_diagnosis' => ['Differential diagnosis', 1],
    'diagnosis'              => ['Final diagnosis', 3],
    'treatment_plan'         => ['Management and follow up', 3],
    'prescription_note'      => ['Medication note', 3],
    'notes'                  => ['Notes', 3],
];
// Fields 1 to 7 of consultation.php: written by the first doctor only. Not applied to dental consultations (consultation-dental.php).
const CG_FIRST_DOCTOR_FIELDS = ['chief_complaint', 'history', 'antecedents', 'complement_anamnese', 'examination', 'echographic', 'differential_diagnosis'];
// Dental notes (dental_consultations): owned as field "dental.<column>"
const CG_DENTAL_FIELDS = [
    'history_present_illness' => 'History of present illness',
    'family_social'           => 'Family & social history',
    'extra_oral'              => 'Extra oral examination',
    'intra_oral'              => 'Intra oral examination',
    'investigation'           => 'Investigation',
    'medical_notes'           => 'Medical notes',
];

// Record types guarded by author. sql returns: author, visit_id, label (one row by id).
const CG_TYPES = [
    'consult_field'  => "SELECT o.user_id AS author, c.visit_id, CONCAT('Consultation field: ', o.field) AS label FROM consultation_field_owners o JOIN consultations c ON c.id = o.consultation_id WHERE o.id = ?",
    'consult_entry'  => "SELECT author_id AS author, visit_id, CONCAT('Added entry: ', field) AS label FROM consultation_field_entries WHERE id = ?",
    'consult_diagnosis' => "SELECT o.user_id AS author, c.visit_id, 'Final diagnosis' AS label FROM consultations c LEFT JOIN consultation_field_owners o ON o.consultation_id = c.id AND o.field = 'diagnosis' WHERE c.id = ?",
    'consult_vital'  => "SELECT vr.recorded_by AS author, vr.visit_id, 'Vital sign' AS label FROM vital_signs_records vr WHERE vr.id = ?",
    'vital'          => "SELECT vr.recorded_by AS author, vr.visit_id, 'Vital sign' AS label FROM vital_signs_records vr WHERE vr.id = ?",
    'nursing_record' => "SELECT administered_by AS author, visit_id, CONCAT('Nursing record: ', description) AS label FROM nursing_records WHERE id = ?",
    'er_treatment'   => "SELECT t.administered_by AS author, e.visit_id, CONCAT('Emergency record: ', t.description) AS label FROM emergency_treatments t LEFT JOIN emergency_cases e ON e.id = t.case_id WHERE t.id = ?",
    'order'          => "SELECT ordered_by AS author, visit_id, CONCAT('Order: ', description) AS label FROM medical_orders WHERE id = ?",
    'surgery'        => "SELECT created_by AS author, visit_id, 'Surgery record' AS label FROM surgeries WHERE id = ?",
    'dept_form'      => "SELECT filled_by AS author, visit_id, 'Department form' AS label FROM visit_department_forms WHERE id = ?",
    'dental_tooth'   => "SELECT recorded_by AS author, visit_id, 'Dental chart entry' AS label FROM dental_tooth_records WHERE id = ?",
    'dental_plan'    => "SELECT created_by AS author, visit_id, 'Dental treatment plan' AS label FROM dental_treatment_plans WHERE id = ?",
    'dosage'         => "SELECT prescribed_by AS author, visit_id, CONCAT('Prescribed dose: ', drug_name) AS label FROM prescribed_dosage WHERE id = ?",
    'prescription'   => "SELECT COALESCE(created_by, NULLIF(doctor_id, 0)) AS author, visit_id, CONCAT('Prescription ', COALESCE(prescription_no, '')) AS label FROM pharmacy_prescriptions WHERE id = ?",
    'external_rx'    => "SELECT created_by AS author, visit_id, CONCAT('Take-home prescription ', prescription_no) AS label FROM external_prescriptions WHERE id = ?",
    // Items ordered from the consultation screen (edit_order_item / delete_order_item)
    'order_item_pharmacy'  => "SELECT COALESCE(p.created_by, p.doctor_id) AS author, p.visit_id, CONCAT('Medicine: ', COALESCE(i.name, pi.instructions, '')) AS label FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id WHERE pi.id = ?",
    'order_item_lab'       => "SELECT ordered_by AS author, visit_id, CONCAT('Lab order: ', description) AS label FROM medical_orders WHERE id = ?",
    // Invoice lines rarely carry their own author: the person who raised the invoice ordered them
    'order_item_procedure' => "SELECT COALESCE(ii.ordered_by, ii.added_by, inv.created_by) AS author, inv.visit_id, CONCAT('Procedure: ', ii.description) AS label FROM invoice_items ii JOIN invoices inv ON inv.id = ii.invoice_id WHERE ii.id = ?",
    'order_item_imaging'   => "SELECT COALESCE(ii.ordered_by, ii.added_by, inv.created_by) AS author, inv.visit_id, CONCAT('Imaging: ', ii.description) AS label FROM invoice_items ii JOIN invoices inv ON inv.id = ii.invoice_id WHERE ii.id = ?",
    // A lab / imaging / procedure result belongs to whoever entered it
    'result'         => "SELECT completed_by AS author, visit_id, CONCAT('Result: ', description) AS label FROM medical_orders WHERE id = ?",
];
// Correction of the caller's own lines of a take-home prescription (entity_id = consultation id). Not in CG_TYPES: a
// prescription holds lines of several prescribers, so the author check is "has lines in it" (cg_rx_has_lines).
const CG_RX_TYPE = 'consult_rx';

/** Tables + one-time backfill. DDL commits: call before any transaction opens. */
function cg_boot(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    cg_repair_edit_requests($pdo);
    schema_once('clinical_guard_v1', fn() => cg_install($pdo));
}

/**
 * Database changes for these rules (also run by migrate.php through migrations/clinical_guard.php).
 * Returns false when already installed. Runs once per database, even where the var/ marker cannot be written:
 * the backfill below must never run twice (it would close visits that were only finished, e.g. by a ward discharge).
 */
function cg_install(PDO $pdo): bool {
    if ($pdo->query("SHOW TABLES LIKE 'consultation_field_entries'")->fetchColumn()) return false;
    edit_audit_boot($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS consultation_field_owners (
        id INT AUTO_INCREMENT PRIMARY KEY,
        consultation_id INT NOT NULL,
        field VARCHAR(60) NOT NULL,
        user_id INT NULL,
        user_name VARCHAR(150) NULL,
        saved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_cfo (consultation_id, field)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Existing consultations: the field belongs to whoever saved that step (else the creator / doctor)
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultations'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (CG_CONSULT_FIELDS as $f => [$label, $step]) {
        if (!in_array($f, $cols, true)) continue;
        $who = $step === 1 ? 'COALESCE(c.step1_by, c.created_by, c.doctor_id)' : 'COALESCE(c.step3_by, c.completed_by, c.doctor_id, c.created_by)';
        $pdo->exec("INSERT IGNORE INTO consultation_field_owners (consultation_id, field, user_id, user_name, saved_at)
            SELECT c.id, '$f', $who, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), COALESCE(c.updated_at, c.created_at, NOW())
            FROM consultations c LEFT JOIN users u ON u.id = $who
            WHERE c.$f IS NOT NULL AND TRIM(c.$f) <> '' AND $who IS NOT NULL");
    }
    $dc = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dental_consultations'")->fetchColumn();
    if ($dc) {
        $dcols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dental_consultations'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_keys(CG_DENTAL_FIELDS) as $f) {
            if (!in_array($f, $dcols, true)) continue;
            $who = 'COALESCE(c.step1_by, c.created_by, c.doctor_id)';
            $pdo->exec("INSERT IGNORE INTO consultation_field_owners (consultation_id, field, user_id, user_name, saved_at)
                SELECT c.id, 'dental.$f', $who, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), COALESCE(c.updated_at, c.created_at, NOW())
                FROM dental_consultations d JOIN consultations c ON c.visit_id = d.visit_id AND c.department_id = d.department_id
                LEFT JOIN users u ON u.id = $who
                WHERE d.$f IS NOT NULL AND TRIM(d.$f) <> '' AND $who IS NOT NULL");
        }
    }
    // Visits completed before this rule existed count as closed
    $pdo->exec("UPDATE visits SET closed_at = COALESCE(completed_at, NOW()) WHERE status = 'completed' AND closed_at IS NULL");
    // Created last: its existence is the "already done" marker checked above
    $pdo->exec("CREATE TABLE IF NOT EXISTS consultation_field_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        consultation_id INT NOT NULL,
        visit_id INT NOT NULL,
        field VARCHAR(60) NOT NULL,
        content TEXT NOT NULL,
        author_id INT NOT NULL,
        author_name VARCHAR(150) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_cfe_consult (consultation_id, field),
        KEY idx_cfe_visit (visit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return true;
}

/**
 * Some databases hold edit_requests without a primary key / AUTO_INCREMENT (imported dump): every request then gets id 0,
 * and approving or using up "request 0" touches all of them. Give the rows ids and add the key. Cheap check, repairs once.
 */
function cg_repair_edit_requests(PDO $pdo): void {
    if ($pdo->inTransaction()) return;
    $hasTable = $pdo->query("SHOW TABLES LIKE 'edit_requests'")->fetchColumn();
    if (!$hasTable) return;
    $pk = $pdo->query("SHOW KEYS FROM edit_requests WHERE Key_name = 'PRIMARY'")->fetch();
    if ($pk) return;
    $max = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM edit_requests")->fetchColumn();
    $pdo->exec("SET @cg_n := $max");
    $pdo->exec("UPDATE edit_requests SET id = (@cg_n := @cg_n + 1) WHERE id = 0 ORDER BY requested_at");
    // Any other duplicate ids: keep the first, renumber the rest
    $dups = $pdo->query("SELECT id FROM edit_requests GROUP BY id HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($dups as $d) {
        $max = (int)$pdo->query("SELECT MAX(id) FROM edit_requests")->fetchColumn();
        $pdo->exec("SET @cg_n := $max");
        $pdo->exec("UPDATE edit_requests SET id = (@cg_n := @cg_n + 1) WHERE id = " . (int)$d . " ORDER BY requested_at LIMIT " . ((int)$pdo->query("SELECT COUNT(*) - 1 FROM edit_requests WHERE id = " . (int)$d)->fetchColumn()));
    }
    $pdo->exec("ALTER TABLE edit_requests MODIFY id INT NOT NULL AUTO_INCREMENT, ADD PRIMARY KEY (id)");
    $idx = $pdo->query("SHOW KEYS FROM edit_requests WHERE Key_name = 'idx_er_entity'")->fetch();
    if (!$idx) $pdo->exec("ALTER TABLE edit_requests ADD KEY idx_er_entity (entity_type, entity_id, status)");
}

function cg_uid(): int { return (int)($_SESSION['user_id'] ?? 0); }

function cg_user_name(PDO $pdo, ?int $uid): string {
    static $cache = [];
    if (!$uid) return 'unknown';
    if (!isset($cache[$uid])) {
        $q = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS n, username FROM users WHERE id = ?");
        $q->execute([$uid]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        $cache[$uid] = $r ? (trim((string)$r['n']) !== '' ? $r['n'] : (string)$r['username']) : ('user #' . $uid);
    }
    return $cache[$uid];
}

/** Stop the request with a JSON error (any open transaction is rolled back). */
function cg_fail(PDO $pdo, string $message, int $status = 403, array $extra = []): void {
    if (!empty($GLOBALS['lab_bulk'])) throw new RuntimeException($message); // Submit All reports per order instead of ending the request
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $message] + $extra);
    exit();
}

function cg_visit_closed(PDO $pdo, ?int $visitId): bool {
    if (!$visitId) return false;
    $q = $pdo->prepare("SELECT closed_at FROM visits WHERE id = ?");
    $q->execute([$visitId]);
    return (bool)$q->fetchColumn();
}

/** New records cannot be added to a closed visit. */
function cg_require_open(PDO $pdo, ?int $visitId, string $what = 'add records to it'): void {
    if (cg_visit_closed($pdo, $visitId)) cg_fail($pdo, "This visit is closed. You can no longer $what.", 409, ['code' => 'visit_closed']);
}

/**
 * Before a lab / imaging result is saved. On an open visit the lab's own rules apply. On a closed visit a test ordered
 * before closing may still receive its first result (the sample was already taken), but a result already entered can
 * only be changed by the person who entered it, with an approved correction. Returns the guard to pass to
 * cg_result_done() after the update, or null when nothing needs logging.
 */
function cg_result_guard(PDO $pdo, int $orderId): ?array {
    $q = $pdo->prepare("SELECT visit_id, status, result FROM medical_orders WHERE id = ?");
    $q->execute([$orderId]);
    $o = $q->fetch(PDO::FETCH_ASSOC);
    if (!$o || !cg_visit_closed($pdo, (int)$o['visit_id'])) return null;
    if ($o['status'] !== 'completed' || trim((string)$o['result']) === '') return null; // first result of a pending test
    $g = cg_guard($pdo, 'result', $orderId);
    $g['before'] = (string)$o['result'];
    return $g;
}
function cg_result_done(PDO $pdo, ?array $g, int $orderId, string $after): void {
    if ($g) cg_done($pdo, $g, 'result', $orderId, ['result' => $g['before']], ['result' => $after]);
}

/** Does this user have lines in the consultation's take-home prescription? (lines without an author belong to the consultation's doctor) */
function cg_rx_has_lines(PDO $pdo, int $cid, int $uid): bool {
    $q = $pdo->prepare("SELECT prescription, COALESCE(step3_by, completed_by, doctor_id, created_by) AS legacy FROM consultations WHERE id = ?");
    $q->execute([$cid]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c || !$uid) return false;
    foreach ((array)(json_decode((string)$c['prescription'], true) ?: []) as $r) {
        if (is_array($r) && (int)($r['by'] ?? $c['legacy'] ?? 0) === $uid) return true;
    }
    return false;
}

/** Author + visit of a guarded record, or null when it does not exist. */
function cg_record(PDO $pdo, string $type, int $id): ?array {
    if (!isset(CG_TYPES[$type]) || $id <= 0) return null;
    $q = $pdo->prepare(CG_TYPES[$type]);
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Approved correction request of this user for this record, or the pending one (status tells which). */
function cg_correction(PDO $pdo, string $type, int $id, int $uid): ?array {
    $q = $pdo->prepare("SELECT er.*, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS reviewer FROM edit_requests er LEFT JOIN users u ON u.id = er.reviewed_by
        WHERE er.entity_type = ? AND er.entity_id = ? AND er.requested_by = ? AND er.status IN ('approved','pending') ORDER BY er.status = 'approved' DESC, er.id DESC LIMIT 1");
    $q->execute([$type, $id, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * May the current user change (or delete) this record now? Stops the request when not.
 * Returns ['author','visit_id','label','request' => approved correction or null]. Pass the result to cg_done() after the change.
 */
/** Invoice of an ordered item ($type: pharmacy = prescription item id, lab = medical_orders id, procedure / imaging = invoice_items id); 0 = none found. */
function cg_order_invoice_id(PDO $pdo, string $type, int $id): int {
    try {
        if ($type === 'pharmacy') {
            if (!function_exists('rx_item_invoice_line')) return 0;
            $s = $pdo->prepare("SELECT pi.*, p.visit_id, p.created_at AS rx_created_at, i.name AS item_name FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id WHERE pi.id = ?");
            $s->execute([$id]);
            $pi = $s->fetch(PDO::FETCH_ASSOC);
            if (!$pi) return 0;
            $line = rx_item_invoice_line($pdo, $pi, (int)$pi['visit_id']);
            return $line ? (int)$line['invoice_id'] : 0;
        }
        if ($type === 'lab') {
            $s = $pdo->prepare("SELECT ii.invoice_id FROM medical_orders mo JOIN invoice_items ii ON ii.id = mo.invoice_item_id WHERE mo.id = ?");
            $s->execute([$id]);
            return (int)$s->fetchColumn();
        }
        if ($type === 'procedure' || $type === 'imaging') {
            $s = $pdo->prepare("SELECT invoice_id FROM invoice_items WHERE id = ?");
            $s->execute([$id]);
            return (int)$s->fetchColumn();
        }
    } catch (Throwable $e) { error_log('cg_order_invoice_id: ' . $e->getMessage()); }
    return 0;
}

/** The item's invoice is not paid (pending, or the cashier reverted the payment): its author may still change / remove it,
 *  even on a closed visit. Paid, part-paid or unbilled items keep the closed-visit lock. */
function cg_order_bill_open(PDO $pdo, string $type, int $id): bool {
    $inv = cg_order_invoice_id($pdo, $type, $id);
    if (!$inv) return false;
    $q = $pdo->prepare("SELECT status, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id = invoices.id AND pr.status IN ('completed','written_off')) AS pays FROM invoices WHERE id = ?");
    $q->execute([$inv]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r && in_array($r['status'], ['draft', 'issued'], true) && (float)$r['paid_amount'] <= 0 && !(int)$r['pays'];
}

// $billOpen: the item's invoice is unpaid (cg_order_bill_open), so a closed visit does not block its author
function cg_guard(PDO $pdo, string $type, int $id, bool $delete = false, ?array $rec = null, bool $billOpen = false): array {
    $rec = $rec ?? cg_record($pdo, $type, $id);
    if (!$rec) cg_fail($pdo, 'Record not found', 404);
    $uid = cg_uid();
    $author = (int)($rec['author'] ?? 0);
    if (!$author) cg_fail($pdo, 'This record has no recorded author, so nobody can change it.', 403, ['code' => 'not_author']);
    if ($author !== $uid) {
        $n = cg_user_name($pdo, $author);
        cg_fail($pdo, "This was recorded by $n. Only $n can change it. Add your own record instead.", 403, ['code' => 'not_author', 'author' => $n]);
    }
    $rec['request'] = null;
    if (!$billOpen && cg_visit_closed($pdo, (int)($rec['visit_id'] ?? 0))) {
        if ($delete) cg_fail($pdo, 'This visit is closed. Its records can no longer be deleted.', 409, ['code' => 'visit_closed']);
        $req = cg_correction($pdo, $type, $id, $uid);
        if ($req && $req['status'] === 'approved') { $rec['request'] = $req; return $rec; }
        if ($req) cg_fail($pdo, 'This visit is closed. Your correction request is waiting for admin approval.', 409, ['code' => 'correction_pending']);
        cg_fail($pdo, 'This visit is closed. To change your record, send a correction request to the administrator.', 409,
            ['code' => 'correction_needed', 'entity_type' => $type, 'entity_id' => $id, 'entity_name' => (string)($rec['label'] ?? $type)]);
    }
    return $rec;
}

/** After a guarded change: audit before / after and use up the approved correction. Call inside the caller's transaction. */
function cg_done(PDO $pdo, array $g, string $type, int $id, $before, $after, string $what = ''): void {
    $req = $g['request'] ?? null;
    $name = mb_substr(($what !== '' ? $what : (string)($g['label'] ?? $type)) . ' (visit #' . (int)($g['visit_id'] ?? 0) . ')', 0, 200);
    $changes = [];
    if (is_array($before) && is_array($after)) {
        foreach ($after as $k => $v) {
            if (!array_key_exists($k, $before) || (string)$before[$k] !== (string)$v) $changes[] = $k . ': "' . mb_substr((string)($before[$k] ?? ''), 0, 200) . '" → "' . mb_substr((string)$v, 0, 200) . '"';
        }
    } elseif ($after === null) {
        $changes[] = 'deleted';
    }
    $reason = $req ? 'Approved correction #' . $req['id'] . ' (approved by ' . ($req['reviewer'] ?: 'admin') . '): ' . $req['reason'] : ($after === null ? 'Deleted by author' : 'Edited by author');
    $pdo->prepare("INSERT INTO edit_audit_log (entity_type, entity_id, entity_name, edit_request_id, data_before, data_after, changed_fields, edited_by, reason) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$type, $id, $name, $req['id'] ?? null, json_encode($before), $after === null ? null : json_encode($after), implode("\n", $changes), cg_uid() ?: null, mb_substr($reason, 0, 255)]);
    if ($req) $pdo->prepare("DELETE FROM edit_requests WHERE id = ?")->execute([(int)$req['id']]);
}

// ---------------- Consultation fields ----------------

/**
 * Ownership rows saved before their consultation existed are leftovers (e.g. from deleted test data whose numbers
 * were reused). They would make someone else look like the author, so they are removed before ownership is read.
 */
function cg_purge_stale_owners(PDO $pdo, int $cid): void {
    static $done = [];
    if (isset($done[$cid])) return;
    $done[$cid] = true;
    $pdo->prepare("DELETE o FROM consultation_field_owners o JOIN consultations c ON c.id = o.consultation_id
        WHERE o.consultation_id = ? AND c.created_at IS NOT NULL AND o.saved_at < c.created_at - INTERVAL 1 MINUTE")->execute([$cid]);
}

function cg_field_owner(PDO $pdo, int $cid, string $field): ?array {
    cg_purge_stale_owners($pdo, $cid);
    $q = $pdo->prepare("SELECT * FROM consultation_field_owners WHERE consultation_id = ? AND field = ?");
    $q->execute([$cid, $field]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function cg_claim_field(PDO $pdo, int $cid, string $field, int $uid): void {
    cg_purge_stale_owners($pdo, $cid);
    $pdo->prepare("INSERT IGNORE INTO consultation_field_owners (consultation_id, field, user_id, user_name) VALUES (?,?,?,?)")
        ->execute([$cid, $field, $uid, cg_user_name($pdo, $uid)]);
}

/**
 * First doctor of a general consultation: whoever wrote first in fields 1 to 7. consultations.doctor_id cannot tell, a take-over
 * replaces it. Nurses do not count (notes taken before the doctor must not lock the doctor out). Null while no doctor has
 * written yet, and for dental consultations.
 */
function cg_first_doctor(PDO $pdo, int $cid): ?array {
    cg_purge_stale_owners($pdo, $cid);
    $in = "'" . implode("','", CG_FIRST_DOCTOR_FIELDS) . "'";
    $q = $pdo->prepare("SELECT o.user_id FROM consultation_field_owners o
        JOIN consultations c ON c.id = o.consultation_id
        LEFT JOIN departments d ON d.id = c.department_id
        LEFT JOIN users u ON u.id = o.user_id
        WHERE o.consultation_id = ? AND o.user_id IS NOT NULL AND o.field IN ($in)
          AND LOWER(COALESCE(d.name, '')) NOT LIKE '%dental%'
          AND (EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = o.user_id AND r.slug = 'doctor')
               OR LOWER(COALESCE(u.role, '')) = 'doctor'
               OR NOT (LOWER(COALESCE(u.role, '')) = 'nurse'
                       OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = o.user_id AND r.slug = 'nurse')))
        ORDER BY o.saved_at, o.id LIMIT 1");
    $q->execute([$cid]);
    $id = (int)$q->fetchColumn();
    return $id ? ['id' => $id, 'name' => cg_user_name($pdo, $id)] : null;
}

/** Stops the request when $field is one of fields 1 to 7 and the caller is not the first doctor. */
function cg_require_first_doctor(PDO $pdo, ?int $cid, string $field): void {
    if (!$cid || !in_array($field, CG_FIRST_DOCTOR_FIELDS, true)) return;
    $first = cg_first_doctor($pdo, $cid);
    if (!$first || $first['id'] === cg_uid()) return;
    cg_fail($pdo, '"' . cg_field_label($field) . "\" belongs to the first doctor, {$first['name']}. Only {$first['name']} can write in it.", 403,
        ['code' => 'first_doctor_only', 'field' => $field, 'author' => $first['name']]);
}

/**
 * Labels of the mandatory fields still empty when a general consultation is completed: fields 1 to 7 except Echographic (6),
 * the same list as validateStep1() in consultation.php. A field that was not sent counts with its saved text.
 * Dental consultations have their own form and check (consultation-dental.php): nothing is required here.
 */
function cg_missing_required(PDO $pdo, array $input, ?int $cid): array {
    $d = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
    $d->execute([(int)($input['department_id'] ?? 0)]);
    if (stripos((string)$d->fetchColumn(), 'dental') !== false) return [];
    $saved = [];
    if ($cid) {
        $q = $pdo->prepare("SELECT * FROM consultations WHERE id = ?");
        $q->execute([$cid]);
        $saved = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    $missing = [];
    foreach (array_diff(CG_FIRST_DOCTOR_FIELDS, ['echographic']) as $f) {
        $text = array_key_exists($f, $input) ? $input[$f] : ($saved[$f] ?? '');
        if (trim((string)$text) === '') $missing[] = cg_field_label($f);
    }
    return $missing;
}

function cg_field_label(string $field): string {
    if (str_starts_with($field, 'dental.')) return CG_DENTAL_FIELDS[substr($field, 7)] ?? $field;
    return CG_CONSULT_FIELDS[$field][0] ?? $field;
}

/**
 * Check the owned fields a save would write. $current = field => saved value, $incoming = field => new value (by reference: unchanged
 * fields are dropped). Refuses a change to someone else's field and, on a closed visit, any change without an approved correction.
 * Returns the fields to claim / audit after the write: [field => ['before' => .., 'after' => .., 'guard' => ..|null]].
 */
function cg_check_fields(PDO $pdo, ?int $cid, int $visitId, array $current, array &$incoming): array {
    $uid = cg_uid();
    $closed = cg_visit_closed($pdo, $visitId);
    $plan = [];
    foreach (array_keys($incoming) as $field) {
        $new = trim((string)($incoming[$field] ?? ''));
        $old = trim((string)($current[$field] ?? ''));
        if ($new === $old) { unset($incoming[$field]); continue; }
        $owner = $cid ? cg_field_owner($pdo, $cid, $field) : null;
        $label = cg_field_label($field);
        // Text the caller wrote themselves stays theirs to correct (e.g. a nurse's note taken before the doctor)
        if (!$owner || (int)$owner['user_id'] !== $uid) cg_require_first_doctor($pdo, $cid, $field);
        if ($owner && (int)$owner['user_id'] !== $uid) {
            $n = cg_user_name($pdo, (int)$owner['user_id']);
            cg_fail($pdo, "\"$label\" was written by $n. Only $n can change it. Use \"Add new\" under the field to add yours.", 403, ['code' => 'not_author', 'field' => $field, 'author' => $n]);
        }
        if (!$owner && $old !== '') cg_fail($pdo, "\"$label\" has no recorded author, so it cannot be changed. Use \"Add new\" to add yours.", 403, ['code' => 'not_author', 'field' => $field]);
        $g = null;
        if ($closed) {
            if (!$owner) cg_fail($pdo, 'This visit is closed. Nothing new can be written to it.', 409, ['code' => 'visit_closed']);
            $g = cg_guard($pdo, 'consult_field', (int)$owner['id'], false, ['author' => $owner['user_id'], 'visit_id' => $visitId, 'label' => $label]);
        }
        $plan[$field] = ['before' => $old, 'after' => $new, 'guard' => $g, 'owner_id' => $owner['id'] ?? null];
    }
    return $plan;
}

/** After the write: claim new fields, audit changed ones, use up corrections. */
function cg_fields_written(PDO $pdo, int $cid, int $visitId, array $plan): void {
    $uid = cg_uid();
    foreach ($plan as $field => $p) {
        if (!$p['owner_id']) { cg_claim_field($pdo, $cid, $field, $uid); continue; }
        if ($p['before'] === '' && !$p['guard']) continue; // first text in an owned-but-empty field: nothing to audit
        $g = $p['guard'] ?? ['visit_id' => $visitId, 'label' => cg_field_label($field), 'request' => null];
        cg_done($pdo, $g, 'consult_field', (int)$p['owner_id'], [$field => $p['before']], [$field => $p['after']], cg_field_label($field));
    }
}

/**
 * Take-home prescription rows carry their author ("by"). Rows of other people are kept exactly as saved; the caller's own rows
 * are replaced by what was sent. Returns the merged JSON. Legacy rows without "by" belong to $legacyOwner.
 */
function cg_merge_rx(PDO $pdo, ?string $oldJson, $incoming, int $visitId, ?int $legacyOwner, ?int $cid = null): string {
    $uid = cg_uid();
    $old = json_decode((string)$oldJson, true);
    $old = is_array($old) ? $old : [];
    $new = is_array($incoming) ? $incoming : (json_decode((string)$incoming, true) ?: []);
    $owner = fn($r) => (int)($r['by'] ?? $legacyOwner ?? 0);
    $others = array_values(array_filter($old, fn($r) => $owner($r) !== $uid));
    $mineOld = array_values(array_filter($old, fn($r) => $owner($r) === $uid));
    $mineNew = [];
    foreach ($new as $r) {
        if (!is_array($r) || trim((string)($r['medication'] ?? '')) === '') continue;
        if (isset($r['by']) && (int)$r['by'] && (int)$r['by'] !== $uid) continue; // someone else's row: the saved copy wins
        $r['by'] = $uid;
        $r['by_name'] = cg_user_name($pdo, $uid);
        $mineNew[] = $r;
    }
    $strip = fn($rows) => json_encode(array_map(fn($r) => array_diff_key($r, ['by_name' => 1, 'by' => 1]), $rows));
    $GLOBALS['cg_rx_pending'] = null;
    if ($strip($mineOld) !== $strip($mineNew) && cg_visit_closed($pdo, $visitId)) {
        // Closed visit: only the prescriber's own lines, once, after an administrator approved a correction
        $req = ($cid && $mineOld) ? cg_correction($pdo, CG_RX_TYPE, $cid, $uid) : null;
        if (!$mineOld || !$cid) cg_fail($pdo, 'This visit is closed. The take-home prescription can no longer be changed.', 409, ['code' => 'visit_closed']);
        if ($req && $req['status'] === 'pending') cg_fail($pdo, 'This visit is closed. Your correction request is waiting for admin approval.', 409, ['code' => 'correction_pending']);
        if (!$req) cg_fail($pdo, 'This visit is closed. To change your prescription lines, send a correction request to the administrator.', 409,
            ['code' => 'correction_needed', 'entity_type' => CG_RX_TYPE, 'entity_id' => $cid, 'entity_name' => 'Take-home prescription (visit #' . $visitId . ')']);
        $GLOBALS['cg_rx_pending'] = ['g' => ['visit_id' => $visitId, 'label' => 'Take-home prescription', 'request' => $req],
                                     'cid' => $cid, 'before' => $strip($mineOld), 'after' => $strip($mineNew)];
    }
    foreach ($others as &$r) { if (!isset($r['by']) && $legacyOwner) { $r['by'] = $legacyOwner; $r['by_name'] = cg_user_name($pdo, $legacyOwner); } }
    unset($r);
    return json_encode(array_merge($others, $mineNew));
}

/** After the consultation is saved: log an approved prescription correction and use the request up. */
function cg_rx_finish(PDO $pdo): void {
    $p = $GLOBALS['cg_rx_pending'] ?? null;
    if (!$p) return;
    $GLOBALS['cg_rx_pending'] = null;
    cg_done($pdo, $p['g'], CG_RX_TYPE, (int)$p['cid'], ['prescription' => $p['before']], ['prescription' => $p['after']]);
}

/** Correction already approved for the caller's prescription lines? (the save then goes through on a closed visit) */
function cg_rx_correcting(): bool { return !empty($GLOBALS['cg_rx_pending']); }

/** Owners and added entries of one consultation, for the screen. */
function cg_consult_ownership(PDO $pdo, int $cid): array {
    cg_purge_stale_owners($pdo, $cid);
    $o = $pdo->prepare("SELECT id, field, user_id, user_name, saved_at FROM consultation_field_owners WHERE consultation_id = ?");
    $o->execute([$cid]);
    $owners = [];
    foreach ($o->fetchAll(PDO::FETCH_ASSOC) as $r) $owners[$r['field']] = $r;
    $e = $pdo->prepare("SELECT id, field, content, author_id, author_name, created_at, updated_at FROM consultation_field_entries WHERE consultation_id = ? ORDER BY id");
    $e->execute([$cid]);
    return ['field_owners' => $owners, 'field_entries' => $e->fetchAll(PDO::FETCH_ASSOC), 'first_doctor' => cg_first_doctor($pdo, $cid)];
}

// ---------------- Nursing patients: vital signs first ----------------

/**
 * SQL condition: this visit (alias $v) is with the NURSING department, not closed, and has no vital signs yet.
 * Vital signs charted on the ward (inpatient_vitals) count as well.
 */
function cg_needs_vitals_sql(string $v = 'v'): string {
    $nurs = "(SELECT nd.id FROM departments nd WHERE nd.code = 'NURS' OR UPPER(TRIM(nd.name)) = 'NURSING')";
    return "($v.closed_at IS NULL AND $v.status IN ('open','in_progress')
        AND ($v.department_id IN $nurs OR EXISTS (SELECT 1 FROM visit_department_history nh WHERE nh.visit_id = $v.id AND nh.department_id IN $nurs AND nh.status IN ('pending','in_progress')))
        AND NOT EXISTS (SELECT 1 FROM vital_signs_records nvr WHERE nvr.visit_id = $v.id)
        AND NOT EXISTS (SELECT 1 FROM inpatient_vitals niv WHERE niv.visit_id = $v.id))";
}

function cg_needs_vitals(PDO $pdo, int $visitId): bool {
    if (!$visitId) return false;
    $q = $pdo->prepare('SELECT ' . cg_needs_vitals_sql('v') . ' FROM visits v WHERE v.id = ?');
    $q->execute([$visitId]);
    return (bool)$q->fetchColumn();
}

/** Signed-in user is a nurse and not also doctor / admin / reception. */
function cg_nurse_only(PDO $pdo): bool {
    $q = $pdo->prepare("SELECT LOWER(r.slug) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT LOWER(role) FROM users WHERE id = ?");
    $q->execute([cg_uid(), cg_uid()]);
    $roles = $q->fetchAll(PDO::FETCH_COLUMN);
    return in_array('nurse', $roles, true) && !array_intersect($roles, ['doctor', 'admin', 'administrator', 'receptionist']);
}

/** Only doctors (and administrators) write prescriptions; everyone else reads and prints them. */
function cg_can_prescribe(PDO $pdo): bool {
    $q = $pdo->prepare("SELECT LOWER(r.slug) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT LOWER(role) FROM users WHERE id = ?");
    $q->execute([cg_uid(), cg_uid()]);
    return (bool)array_intersect($q->fetchAll(PDO::FETCH_COLUMN), ['doctor', 'clinical_director', 'admin', 'administrator']);
}

/** Stops nursing work on a NURSING patient until the vital signs are recorded. $nurseOnly: for screens reception and doctors also use. */
function cg_require_vitals(PDO $pdo, ?int $visitId, bool $nurseOnly = false): void {
    if (!$visitId || ($nurseOnly && !cg_nurse_only($pdo)) || !cg_needs_vitals($pdo, $visitId)) return;
    cg_fail($pdo, 'Record the vital signs first. This patient is in the Waiting Queue of the Nurse Portal.', 409, ['code' => 'vitals_required']);
}

// ---------------- Closing a visit ----------------

/** Doctors of a department the patient is in now may close the visit. Returns null when allowed, else the reason. */
/** Has a doctor started on this visit? (in consultation now, wrote in a consultation, or completed one; empty routing drafts do not count) */
function cg_doctor_started(PDO $pdo, int $visitId): bool {
    $q = $pdo->prepare("SELECT (v.consultation_status IN ('in_consultation','now_serving'))
            OR EXISTS (SELECT 1 FROM consultations c WHERE c.visit_id = v.id AND c.status = 'completed')
            OR EXISTS (SELECT 1 FROM consultation_field_owners o JOIN consultations c ON c.id = o.consultation_id WHERE c.visit_id = v.id AND o.saved_at >= c.created_at - INTERVAL 1 MINUTE)
        FROM visits v WHERE v.id = ?");
    $q->execute([$visitId]);
    return (bool)$q->fetchColumn();
}

function cg_close_denied(PDO $pdo, int $visitId): ?string {
    $uid = cg_uid();
    $u = $pdo->prepare("SELECT u.department_id, u.role, (SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = 'doctor') AS is_doc FROM users u WHERE u.id = ?");
    $u->execute([$uid]);
    $u = $u->fetch(PDO::FETCH_ASSOC);
    $isDoc = $u && ((int)$u['is_doc'] || strtolower((string)$u['role']) === 'doctor');
    // Reception closes any patient's visit, whatever the department, once every bill of the visit is fully paid
    if (!$isDoc) {
        $rc = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'receptionist'");
        $rc->execute([$uid]);
        if ((int)$rc->fetchColumn() > 0 || ($u && strtolower((string)$u['role']) === 'receptionist')) {
            $due = $pdo->prepare("SELECT COALESCE(SUM(balance), 0) FROM invoices WHERE visit_id = ? AND status NOT IN ('paid','cancelled') AND balance > 0");
            $due->execute([$visitId]);
            $owed = (float)$due->fetchColumn();
            if ($owed <= 0) return null;
            // A receptionist who is also a nurse may still close under the nurse rule below; otherwise payment comes first
            $n = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'nurse'");
            $n->execute([$uid]);
            if (!(int)$n->fetchColumn()) return 'The patient still has ' . number_format($owed) . ' RWF to pay on this visit. Reception can close the visit once every bill is paid.';
        }
    }
    if (!$isDoc && cg_needs_vitals($pdo, $visitId)) return 'Record the vital signs of this nursing patient before closing the visit.';
    // A visit an admin reopened belongs to no department any more: every doctor and nurse works on it and may close it again
    $ro = $pdo->prepare("SELECT reopened_at FROM visits WHERE id = ?");
    $ro->execute([$visitId]);
    if ($ro->fetchColumn()) {
        if ($isDoc) return null;
        $n = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'nurse'");
        $n->execute([$uid]);
        return ((int)$n->fetchColumn() > 0 || ($u && strtolower((string)$u['role']) === 'nurse')) ? null : 'Only a doctor or a nurse can close a visit.';
    }
    if (!$isDoc) {
        // A nurse closes visits that never involved a doctor: nurse-only services (family planning, injections, dressings, ANC...)
        // and patients the nurse treated before any doctor started on them. Once a doctor has started, only a doctor closes.
        $n = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'nurse'");
        $n->execute([$uid]);
        $isNurse = (int)$n->fetchColumn() > 0 || ($u && strtolower((string)$u['role']) === 'nurse');
        if (!$isNurse) return 'Only a doctor or a nurse can close a visit.';
        return cg_doctor_started($pdo, $visitId)
            ? 'A doctor has started this patient\'s consultation, so only a doctor of that department can close the visit.'
            : null;
    }
    if (!(int)$u['department_id']) return 'Your account has no department, so you cannot close visits. Ask the administrator to set your department.';
    $d = $pdo->prepare("SELECT COUNT(*) FROM visits v WHERE v.id = ? AND (v.department_id = ? OR EXISTS (SELECT 1 FROM visit_department_history h WHERE h.visit_id = v.id AND h.department_id = ? AND h.status IN ('pending','in_progress')))");
    $d->execute([$visitId, (int)$u['department_id'], (int)$u['department_id']]);
    return $d->fetchColumn() ? null : 'Only a doctor of the department the patient is in can close this visit.';
}

// ---------------- Who may read clinical notes ----------------

/**
 * Laboratory, pharmacy and reception staff do their own work (tests, dispensing, registration) but do not read the clinical
 * notes: consultation fields, nursing notes, emergency treatments, department forms, dental notes, surgery records.
 * A person who also holds a clinical role (doctor, nurse, administrator, clinical director) reads everything.
 * Called by api.php for every GET; ends the request with 403 when refused.
 */
function cg_read_guard(PDO $pdo, string $endpoint, string $action): void {
    $uid = cg_uid();
    if (!$uid) return;
    $notes = ['consultation/consult' => ['', 'consultation', 'history', 'events', 'nursing_records', 'dental_notes', 'dental_data', 'get_forms', 'surgery', 'completed_list', 'my_referrals', 'patient_visits'],
              'departments/department-forms' => ['submitted']];
    $isNotes = isset($notes[$endpoint]) && in_array($action, $notes[$endpoint], true);
    if ($endpoint === 'consultation/consult' && $action === 'emergency' && ($_GET['sub_action'] ?? '') === 'treatments') $isNotes = true;
    if (strpos($endpoint, 'surgery/') === 0 || strpos($endpoint, 'obgyn/') === 0) $isNotes = true;   // Departments: surgical and OB/GYN records
    if (!$isNotes) return;
    $q = $pdo->prepare("SELECT LOWER(r.slug) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT LOWER(role) FROM users WHERE id = ?");
    $q->execute([$uid, $uid]);
    $roles = array_filter($q->fetchAll(PDO::FETCH_COLUMN));
    if (array_intersect($roles, ['doctor', 'nurse', 'admin', 'administrator', 'clinical_director'])) return;
    if (!array_intersect($roles, ['receptionist', 'lab_tech', 'lab', 'laboratory', 'pharmacist'])) return;
    cg_fail($pdo, 'Clinical notes are available to doctors and nurses only.', 403, ['code' => 'clinical_only']);
}

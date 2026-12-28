<?php
// includes/doctor_switch.php — an administrator gives a patient's visit from one doctor to another.
// Everything the old doctor owns on the visit (the authors clinical_guard.php checks: consultation fields, orders, prescriptions, results,
// forms...) becomes the new doctor's, and the old doctor can no longer open or change the visit (dsw_lost(), used by canAccessVisit()).
// Not touched: who raised an invoice or took a payment, signed documents, the surgeon's name, ward progress notes, who closed the visit.
// The original owner of every moved record is kept in visit_doctor_switches.moved.

const DSW_ROLES = ['doctor', 'dentist'];   // who can receive a patient

/** A refusal the user must read (shown as is). */
class DswRefused extends RuntimeException {}

/** DDL commits: call before any transaction opens. */
function dsw_boot(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_doctor_switches (
        id INT AUTO_INCREMENT PRIMARY KEY,
        visit_id INT NOT NULL,
        patient_id INT NOT NULL,
        from_user_id INT NOT NULL,
        from_name VARCHAR(150) NOT NULL,
        to_user_id INT NOT NULL,
        to_name VARCHAR(150) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        moved LONGTEXT NULL,
        switched_by INT NOT NULL,
        switched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_vds_visit (visit_id, id), KEY idx_vds_from (from_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** $uid is a doctor of visit v now. */
function dsw_mine_sql(int $uid): string {
    return "(v.doctor_id = $uid OR EXISTS (SELECT 1 FROM consultations c WHERE c.visit_id = v.id AND c.doctor_id = $uid)
        OR EXISTS (SELECT 1 FROM visit_department_history h WHERE h.visit_id = v.id AND h.assigned_to = $uid AND h.status IN ('pending','in_progress')))";
}

/**
 * What this doctor lost: the latest switch of a visit that names them took it from them, and nobody has given it back since (another
 * switch, or a new assignment). With the visit go the patient's other visits that existed then, unless the doctor treats them too;
 * a visit opened later is not concerned. 'patients': those where the doctor has no open visit left (nothing at all may be written).
 * ['visits' => [visit_id => new doctor], 'patients' => [patient_id => new doctor]]
 */
function dsw_lost(PDO $pdo, int $uid): array {
    static $memo = [];
    $none = ['visits' => [], 'patients' => []];
    if (!$uid) return $none;
    if (isset($memo[$uid])) return $memo[$uid];
    $mine = dsw_mine_sql($uid);
    $lost = "FROM visit_doctor_switches s WHERE s.from_user_id = $uid
        AND s.id = (SELECT MAX(x.id) FROM visit_doctor_switches x WHERE x.visit_id = s.visit_id AND (x.from_user_id = $uid OR x.to_user_id = $uid))
        AND NOT EXISTS (SELECT 1 FROM visits v WHERE v.id = s.visit_id AND $mine)";
    try {
        $rows = $pdo->query("SELECT s.patient_id, s.to_name, s.switched_at $lost ORDER BY s.id")->fetchAll(PDO::FETCH_ASSOC);
        $out = $none;
        $q = $pdo->prepare("SELECT v.id FROM visits v WHERE v.patient_id = ? AND v.created_at <= ? AND NOT $mine");
        $o = $pdo->prepare("SELECT 1 FROM visits v WHERE v.patient_id = ? AND v.closed_at IS NULL AND v.status IN ('open','in_progress') AND $mine LIMIT 1");
        foreach ($rows as $r) {
            $q->execute([$r['patient_id'], $r['switched_at']]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) $out['visits'][(int)$v] = $r['to_name'];
            $o->execute([$r['patient_id']]);
            if (!$o->fetchColumn()) $out['patients'][(int)$r['patient_id']] = $r['to_name'];
        }
        foreach ($pdo->query("SELECT s.visit_id, s.to_name $lost") as $r) $out['visits'][(int)$r['visit_id']] = $r['to_name'];
        return $memo[$uid] = $out;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return $memo[$uid] = $none;   // no switch was ever made on this database
        throw $e;
    }
}

/**
 * Visits and patients a write request is about, found through whatever record it names (order, bill line, admission, appointment, form...).
 * $p: query string + body. Returns ['visits' => ids, 'patients' => ids].
 */
function dsw_request_target(PDO $pdo, string $endpoint, array $p): array {
    $visits = []; $patients = [];
    $order = 'SELECT visit_id, patient_id FROM medical_orders WHERE id = ?';
    $line  = 'SELECT i.visit_id, i.patient_id FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id WHERE l.id = ?';
    $inv   = 'SELECT visit_id, patient_id FROM invoices WHERE id = ?';
    $cons  = 'SELECT visit_id, patient_id FROM consultations WHERE id = ?';
    $case  = 'SELECT visit_id, patient_id FROM emergency_cases WHERE id = ?';
    $rx    = 'SELECT visit_id, patient_id FROM pharmacy_prescriptions WHERE id = ?';
    $rxi   = 'SELECT r.visit_id, r.patient_id FROM pharmacy_prescription_items l JOIN pharmacy_prescriptions r ON r.id = l.prescription_id WHERE l.id = ?';
    $bed   = 'SELECT visit_id, patient_id FROM bed_assignments WHERE id = ?';
    $nr    = 'SELECT visit_id, patient_id FROM nursing_records WHERE id = ?';
    $adm   = 'SELECT visit_id, patient_id FROM admission_requests WHERE id = ?';
    $add = function (string $sql, $id) use ($pdo, &$visits, &$patients): void {
        if (!is_scalar($id) || !(int)$id) return;
        try { $q = $pdo->prepare($sql); $q->execute([(int)$id]); $r = $q->fetch(PDO::FETCH_NUM); }
        catch (PDOException $e) { if (in_array($e->getCode(), ['42S02', '42S22'], true)) return; throw $e; }   // module not installed
        if (!$r) return;
        if ((int)$r[0]) $visits[] = (int)$r[0];
        if ((int)($r[1] ?? 0)) $patients[] = (int)$r[1];
    };
    $no = function ($patientNo) use ($pdo, &$patients): void {   // forms that carry only the patient's number
        if (!is_scalar($patientNo) || trim((string)$patientNo) === '') return;
        $q = $pdo->prepare('SELECT id FROM patients WHERE patient_no = ?'); $q->execute([trim((string)$patientNo)]);
        if ($id = (int)$q->fetchColumn()) $patients[] = $id;
    };
    $action = is_scalar($p['action'] ?? '') ? (string)($p['action'] ?? '') : '';
    $id = $p['id'] ?? 0;

    if (!empty($p['visit_id']) && is_scalar($p['visit_id'])) $visits[] = (int)$p['visit_id'];
    if (!empty($p['patient_id']) && is_scalar($p['patient_id'])) $patients[] = (int)$p['patient_id'];
    foreach (['consultation_id' => $cons, 'order_id' => $order, 'case_id' => $case, 'prescription_id' => $rx, 'prescription_item_id' => $rxi, 'invoice_id' => $inv,
              'assignment_id' => $bed, 'schedule_id' => 'SELECT visit_id, patient_id FROM nursing_schedule WHERE id = ?', 'queue_id' => 'SELECT visit_id FROM patient_queue WHERE id = ?'] as $k => $sql)
        $add($sql, $p[$k] ?? 0);
    foreach ((array)($p['orders'] ?? []) as $o) if (is_array($o)) $add($order, $o['order_id'] ?? 0);   // lab: Submit All

    // {entity_type, entity_id} (delete / correct buttons) and {item_type, item_id} (consultation billing list)
    foreach ([['entity_type', 'entity_id'], ['item_type', 'item_id']] as [$kt, $ki]) {
        if (empty($p[$kt]) || empty($p[$ki]) || !is_scalar($p[$kt]) || !is_scalar($p[$ki])) continue;
        $t = (string)$p[$kt];
        $sql = ['procedure' => $line, 'item' => $line, 'imaging' => $line, 'lab' => $order, 'lab_order' => $order, 'consult_order' => $order, 'lab_result' => $order, 'lab_result_edit' => $order,
                'prescription_item' => $rxi, 'pharmacy' => $rxi, 'prescription' => $rx, 'invoice' => $inv, 'consult_rx' => $cons, 'consultation' => $cons][$t] ?? null;
        if ($sql) { $add($sql, $p[$ki]); continue; }
        require_once __DIR__ . '/clinical_guard.php';
        if ($r = cg_record($pdo, $t, (int)$p[$ki])) $visits[] = (int)$r['visit_id'];
    }
    if (!empty($p['item_id']) && empty($p['item_type'])) {
        if (in_array($endpoint, ['patients/billing', 'finance/invoices-enhanced'], true)) $add($line, $p['item_id']);
        elseif ($endpoint === 'consultation/consult' && str_starts_with($action, 'update_')) $add($rxi, $p['item_id']);
    }

    switch ($endpoint) {   // a bare id means a different record on each endpoint
        case 'consultation/consult':
            $add(['order' => $order, 'nursing_record' => $nr, 'surgery' => 'SELECT visit_id, patient_id FROM surgeries WHERE id = ?', 'take_home_rx' => 'SELECT visit_id, patient_id FROM external_prescriptions WHERE id = ?',
                  'prescribed_dosage_stop' => 'SELECT visit_id, patient_id FROM prescribed_dosage WHERE id = ?', 'dosage_alert_ack' => 'SELECT visit_id, patient_id FROM dosage_alerts WHERE id = ?',
                  'emergency' => ($p['sub_action'] ?? '') === 'treatment' ? 'SELECT e.visit_id, e.patient_id FROM emergency_treatments t JOIN emergency_cases e ON e.id = t.case_id WHERE t.id = ?' : $case][$action] ?? $cons, $id);
            break;
        case 'ward/ward-management':
            if (str_starts_with($action, 'act_')) $add(($p['kind'] ?? '') === 'nr' ? $nr : $line, $id);
            elseif ($action === 'discharge') $add($bed, $id);
            $add($adm, $p['request_id'] ?? 0);
            break;
        case 'procedures/procedures': case 'lab/lab': $add($order, $id); break;
        case 'pharmacy/prescriptions': $add($rx, $id); break;
        case 'patients/billing': case 'finance/invoices': case 'finance/invoices-enhanced': $add($inv, $id); break;
        case 'consultation/queue': $add('SELECT visit_id FROM patient_queue WHERE id = ?', $id); break;
        case 'appointments': $add('SELECT COALESCE(visit_id, source_visit_id), patient_id FROM appointments WHERE id = ?', $id); $add('SELECT id FROM visits WHERE id = ?', $p['source_visit_id'] ?? 0); break;
        case 'patients/patients': if (is_scalar($id) && (int)$id) $patients[] = (int)$id; break;
        case 'patients/visits': if (is_scalar($id) && (int)$id) $visits[] = (int)$id; break;
        case 'deletion-requests': $add('SELECT visit_id, patient_id FROM deletion_requests WHERE id = ?', $id); break;
        case 'documents': $add('SELECT visit_id FROM documents WHERE id = ?', $p['document_id'] ?? $id); break;
        case 'physiotherapy/packages':
            $add('SELECT visit_id, patient_id FROM physio_packages WHERE id = ?', $id);
            $add('SELECT k.visit_id, k.patient_id FROM physio_package_sessions s JOIN physio_packages k ON k.id = s.package_id WHERE s.id = ?', $p['session_id'] ?? 0);
            break;
        case 'documents/medical-documents': case 'surgery/registry': case 'surgery/flow':   // printed forms: the patient's number is inside the form
            $forms = [$p['document_data'] ?? null, $p['data'] ?? null, $p];
            try {
                if ($endpoint === 'documents/medical-documents' && is_scalar($id) && (int)$id) {
                    $q = $pdo->prepare('SELECT visit_id, document_data FROM medical_documents WHERE id = ?'); $q->execute([(int)$id]);
                    if ($r = $q->fetch(PDO::FETCH_ASSOC)) { if ((int)$r['visit_id']) $visits[] = (int)$r['visit_id']; $forms[] = json_decode((string)$r['document_data'], true); }
                }
                if ($endpoint === 'surgery/registry' && is_scalar($id) && (int)$id) {
                    $q = $pdo->prepare('SELECT patient_no, case_ref, data FROM surgery_registry WHERE id = ?'); $q->execute([(int)$id]);
                    if ($r = $q->fetch(PDO::FETCH_ASSOC)) { $no($r['patient_no']); $forms[] = ['case_ref' => $r['case_ref']]; }
                }
                foreach ($forms as $f) {
                    if (!is_array($f)) continue;
                    $no($f['hf'] ?? ''); $no($f['patient_no'] ?? '');
                    if (!empty($f['_pid']) && is_scalar($f['_pid'])) $patients[] = (int)$f['_pid'];
                    if (!empty($f['visit_id']) && is_scalar($f['visit_id'])) $visits[] = (int)$f['visit_id'];
                    if (!empty($f['case_ref']) && is_scalar($f['case_ref'])) {
                        $q = $pdo->prepare("SELECT DISTINCT patient_no FROM surgery_registry WHERE case_ref = ? AND patient_no <> ''"); $q->execute([(string)$f['case_ref']]);
                        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $x) $no($x);
                    }
                }
            } catch (PDOException $e) { if (!in_array($e->getCode(), ['42S02', '42S22'], true)) throw $e; }
            break;
    }
    return ['visits' => array_values(array_unique($visits)), 'patients' => array_values(array_unique($patients))];
}

/** Name of the doctor who has the patient now when this write is refused to $uid, else null. */
function dsw_write_refused(PDO $pdo, int $uid, string $endpoint, array $body, array $query): ?string {
    $lost = dsw_lost($pdo, $uid);
    if (!$lost['visits'] || isUserAdmin($pdo)) return null;   // almost everybody
    $t = array_merge_recursive(dsw_request_target($pdo, $endpoint, $body + $query), dsw_request_target($pdo, $endpoint, $query + $body));   // the same key may differ in the two
    foreach ($t['visits'] as $v) if (isset($lost['visits'][$v])) return $lost['visits'][$v];
    if ($t['visits']) return null;   // about a visit opened after the switch, or one this doctor still has
    foreach ($t['patients'] as $x) if (isset($lost['patients'][$x])) return $lost['patients'][$x];
    return null;
}

function dsw_name(PDO $pdo, int $uid): string {
    $q = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))),''), username) FROM users WHERE id = ?");
    $q->execute([$uid]);
    return (string)($q->fetchColumn() ?: '');
}

/** Doctors who can receive the patient. */
function dsw_candidates(PDO $pdo): array {
    $in = "'" . implode("','", DSW_ROLES) . "'";
    return $pdo->query("SELECT u.id, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), u.username) AS name, d.name AS department
        FROM users u LEFT JOIN departments d ON d.id = u.department_id
        WHERE u.is_active = 1 AND COALESCE(u.is_blocked, 0) = 0
          AND EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND LOWER(r.slug) IN ($in))
        ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}

/** Doctors treating this visit now (they are the visit's / a consultation's / a department's doctor, or a doctor who still owns records on it). */
function dsw_doctors(PDO $pdo, int $visitId): array {
    $in = "'" . implode("','", DSW_ROLES) . "'";
    $q = $pdo->prepare("SELECT u.id, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), u.username) AS name, MAX(x.main) AS main FROM (
            SELECT doctor_id AS uid, 2 AS main FROM visits WHERE id = :v1
            UNION ALL SELECT doctor_id, 1 FROM consultations WHERE visit_id = :v2
            UNION ALL SELECT assigned_to, 1 FROM visit_department_history WHERE visit_id = :v3 AND status <> 'cancelled'
            UNION ALL SELECT doctor_id, 1 FROM emergency_cases WHERE visit_id = :v4
            UNION ALL SELECT o.user_id, 0 FROM consultation_field_owners o JOIN consultations c ON c.id = o.consultation_id WHERE c.visit_id = :v5
            UNION ALL SELECT COALESCE(created_by, doctor_id), 0 FROM pharmacy_prescriptions WHERE visit_id = :v6
            UNION ALL SELECT ordered_by, 0 FROM medical_orders WHERE visit_id = :v7
        ) x JOIN users u ON u.id = x.uid
        WHERE x.main > 0 OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND LOWER(r.slug) IN ($in))
        GROUP BY u.id ORDER BY main DESC, u.id");
    $q->execute(array_fill_keys([':v1', ':v2', ':v3', ':v4', ':v5', ':v6', ':v7'], $visitId));
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Every owner column of a visit: [table, owner column, name column or null, rows of the visit (:v)]. */
function dsw_map(): array {
    $c = 'consultation_id IN (SELECT id FROM consultations WHERE visit_id = :v)';
    $v = 'visit_id = :v';
    return [
        ['visits', 'doctor_id', 'doctor_name', 'id = :v'],
        ['consultations', 'doctor_id', 'doctor_name', $v],
        ['consultations', 'created_by', null, $v],
        ['consultations', 'step1_by', 'step1_name', $v],
        ['consultations', 'step3_by', 'step3_name', $v],
        ['consultations', 'completed_by', 'completed_name', $v],
        ['consultation_field_owners', 'user_id', 'user_name', $c],
        ['consultation_field_entries', 'author_id', 'author_name', $v],
        ['visit_department_history', 'assigned_to', null, $v],
        ['visit_department_forms', 'filled_by', null, $v],
        ['pharmacy_prescriptions', 'doctor_id', null, $v],
        ['pharmacy_prescriptions', 'created_by', null, $v],
        ['prescription_batches', 'doctor_id', null, $v],
        ['external_prescriptions', 'created_by', null, $v],
        ['prescribed_dosage', 'prescribed_by', null, $v],
        ['dosage_alerts', 'prescribed_by', null, $v],
        ['medical_orders', 'ordered_by', null, $v],
        ['medical_orders', 'completed_by', null, $v],
        ['vital_signs_records', 'recorded_by', null, $v],
        ['nursing_records', 'administered_by', null, $v],
        ['nurse_doctor_links', 'doctor_id', null, $v],
        ['emergency_cases', 'doctor_id', null, $v],
        ['emergency_treatments', 'administered_by', null, 'case_id IN (SELECT id FROM emergency_cases WHERE visit_id = :v)'],
        ['surgeries', 'created_by', null, $v],
        ['dental_tooth_records', 'recorded_by', null, $v],
        ['dental_treatment_plans', 'created_by', null, $v],
        ['fp_visits', 'recorded_by', null, $v],
        ['admission_requests', 'requested_by', null, $v],
    ];
}

/** One visit, inside the caller's transaction. Returns the notes to show (appointments that could not move). */
function dsw_move(PDO $pdo, array $visit, int $from, int $to, string $fromName, string $toName, string $reason, int $by): array {
    $vid = (int)$visit['id']; $moved = []; $notes = [];
    $have = $pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME IN ('" . implode("','", array_unique(array_column(dsw_map(), 0))) . "')")->fetchAll(PDO::FETCH_COLUMN);
    foreach (dsw_map() as [$t, $col, $nameCol, $where]) {
        if (!in_array("$t.$col", $have, true)) continue;   // module not installed on this database
        $q = $pdo->prepare("SELECT id FROM $t WHERE $where AND $col = :f FOR UPDATE");
        $q->execute([':v' => $vid, ':f' => $from]);
        if (!$ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))) continue;
        $set = "$col = ?"; $args = [$to];
        if ($nameCol && in_array("$t.$nameCol", $have, true)) { $set .= ", $nameCol = ?"; $args[] = $toName; }
        $pdo->prepare("UPDATE $t SET $set WHERE id IN (" . implode(',', $ids) . ")")->execute($args);
        $moved["$t.$col"] = $ids;
    }
    // A take-over by saving updates only visits.doctor_name: the visit then follows its main department's consultation
    $pdo->prepare("UPDATE visits v JOIN consultations c ON c.visit_id = v.id AND c.department_id = v.department_id
        SET v.doctor_id = c.doctor_id, v.doctor_name = c.doctor_name WHERE v.id = ? AND c.doctor_id = ?")->execute([$vid, $to]);

    // Ordered lines of the bills: the owner is ordered_by, else who added the line, else who raised the invoice. Only ordered_by is written.
    $q = $pdo->prepare("SELECT ii.id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.visit_id = ? AND COALESCE(ii.ordered_by, ii.added_by, i.created_by) = ?");
    $q->execute([$vid, $from]);
    if ($ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))) {
        $pdo->prepare("UPDATE invoice_items SET ordered_by = ? WHERE id IN (" . implode(',', $ids) . ")")->execute([$to]);
        $moved['invoice_items.ordered_by'] = $ids;
    }

    // Take-home medicines: each line carries its author
    $q = $pdo->prepare("SELECT id, prescription FROM consultations WHERE visit_id = ? AND prescription IS NOT NULL FOR UPDATE");
    $q->execute([$vid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $rows = json_decode((string)$c['prescription'], true); $n = [];
        if (!is_array($rows)) continue;
        foreach ($rows as $i => &$r) if (is_array($r) && (int)($r['by'] ?? 0) === $from) { $r['by'] = $to; $r['by_name'] = $toName; $n[] = $i; }
        unset($r);
        if (!$n) continue;
        $pdo->prepare("UPDATE consultations SET prescription = ? WHERE id = ?")->execute([json_encode($rows), $c['id']]);
        $moved['consultations.prescription#' . $c['id']] = $n;
    }

    // Follow-up appointments still to come
    $q = $pdo->prepare("SELECT * FROM appointments WHERE (source_visit_id = ? OR visit_id = ?) AND doctor_id = ? AND status IN ('scheduled','arrived') FOR UPDATE");
    $q->execute([$vid, $vid, $from]);
    $clash = $pdo->prepare("SELECT 1 FROM appointments WHERE doctor_id = ? AND id <> ? AND status IN ('scheduled','arrived') AND appointment_date = ?
        AND appointment_time < ADDTIME(?, SEC_TO_TIME(? * 60)) AND ADDTIME(appointment_time, SEC_TO_TIME(duration_min * 60)) > ? LIMIT 1");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $clash->execute([$to, $a['id'], $a['appointment_date'], $a['appointment_time'], $a['duration_min'], $a['appointment_time']]);
        if ($a['status'] === 'scheduled' && $clash->fetchColumn()) {
            $notes[] = "The appointment of {$a['appointment_date']} at " . substr($a['appointment_time'], 0, 5) . " stays with $fromName: $toName is already booked at that time. Change it in Appointments.";
            continue;
        }
        $pdo->prepare("UPDATE appointments SET doctor_id = ?, reminded_before = 0, reminded_day = 0 WHERE id = ?")->execute([$to, $a['id']]);
        $moved['appointments.doctor_id'][] = (int)$a['id'];
    }
    $pdo->prepare("UPDATE notifications SET target_user_id = ? WHERE visit_id = ? AND target_user_id = ? AND is_read = 0")->execute([$to, $vid, $from]);

    if (!$moved) throw new DswRefused("$fromName has nothing on visit {$visit['visit_no']}.");
    $pdo->prepare("INSERT INTO visit_doctor_switches (visit_id, patient_id, from_user_id, from_name, to_user_id, to_name, reason, moved, switched_by) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$vid, $visit['patient_id'], $from, $fromName, $to, $toName, mb_substr($reason, 0, 255), json_encode($moved), $by]);
    return $notes;
}

/** Give the visit (or every visit of the patient the old doctor has) to another doctor. All or nothing. Returns the message to show. */
function dsw_switch(PDO $pdo, int $visitId, int $from, int $to, string $reason, bool $allVisits, int $by): string {
    dsw_boot($pdo);
    if (mb_strlen($reason) < 3) throw new DswRefused('Write the reason: it is kept in the history.');
    if (!$from || !$to || $from === $to) throw new DswRefused('Choose another doctor than the present one.');
    if (!in_array($to, array_map('intval', array_column(dsw_candidates($pdo), 'id')), true)) throw new DswRefused('The new doctor must be an active doctor account.');
    $q = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?"); $q->execute([$visitId]);
    if (!$pid = (int)$q->fetchColumn()) throw new DswRefused('Visit not found.');
    $fromName = dsw_name($pdo, $from); $toName = dsw_name($pdo, $to);

    $done = []; $notes = [];
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT id, visit_no, patient_id, status FROM visits WHERE " . ($allVisits ? 'patient_id' : 'id') . " = ? ORDER BY id FOR UPDATE");
        $q->execute([$allVisits ? $pid : $visitId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $v) {
            if (!in_array($from, array_map('intval', array_column(dsw_doctors($pdo, (int)$v['id']), 'id')), true)) {
                if ((int)$v['id'] === $visitId) throw new DswRefused("$fromName is not a doctor of visit {$v['visit_no']}. Refresh the page.");
                continue;
            }
            array_push($notes, ...dsw_move($pdo, $v, $from, $to, $fromName, $toName, $reason, $by));
            $done[] = $v;
        }
        $n = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM patients WHERE id = ?"); $n->execute([$pid]);
        $patient = (string)$n->fetchColumn(); $nos = implode(', ', array_column($done, 'visit_no'));
        $tell = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_user_id) VALUES ('doctor_switch', ?, ?, ?, ?, ?)");
        $tell->execute(['Patient given to you', "$patient ($nos), from $fromName. Reason: $reason", $visitId, $pid, $to]);
        $tell->execute(['Patient given to another doctor', "$patient ($nos) is now with $toName. Reason: $reason", $visitId, $pid, $from]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    // Timeline + activity log (may run DDL on first use: after the commit)
    foreach ($done as $v) consult_event($pdo, (int)$v['id'], 'Doctor changed', "$fromName → $toName. Reason: $reason");
    return "$patient is now with $toName (" . count($done) . (count($done) === 1 ? ' visit' : ' visits') . "). $fromName no longer has access." . ($notes ? "\n\n" . implode("\n", $notes) : '');
}

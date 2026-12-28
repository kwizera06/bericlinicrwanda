<?php
// includes/lab_rules.php — order-state rules shared by every place that records a lab/imaging result.
// medical_orders.status: ordered -> in_progress (sample collected / being processed) -> completed | cancelled.

// Adds the audit columns once (self-healing; DDL, so call outside a transaction).
function lab_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    schema_once('lab_orders', function () use ($pdo) {
    $have = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_orders'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['collected_by' => 'INT NULL', 'collected_at' => 'DATETIME NULL', 'verified_by' => 'INT NULL', 'verified_at' => 'DATETIME NULL'] as $c => $def) {
        if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE medical_orders ADD COLUMN $c $def");
    }
    $ct = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_orders' AND COLUMN_NAME = 'status'")->fetchColumn();
    if (stripos($ct, "'no_sample'") === false && stripos($ct, 'enum(') === 0) {
        $pdo->exec("ALTER TABLE medical_orders MODIFY COLUMN status ENUM('ordered','in_progress','completed','cancelled','no_sample') NOT NULL DEFAULT 'ordered'");
    }
    });
}

// Ends the request (409) when the order may not receive this result. $sampleCollected is the caller's explicit statement
// that the specimen has been collected (the results form's "Sample collected: Yes").
function lab_result_guard(PDO $pdo, int $orderId, string $newStatus, bool $sampleCollected): void {
    $st = $pdo->prepare("SELECT status, verified_by, description, result, order_type FROM medical_orders WHERE id = ?");
    $st->execute([$orderId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $cur = $row ? $row['status'] : false;
    if ($cur === false) { if (!empty($GLOBALS['lab_bulk'])) throw new RuntimeException('Order not found'); http_response_code(404); echo json_encode(['success' => false, 'message' => 'Order not found']); exit(); }
    $msg = null;
    // A lab result already sent to the doctor is locked: it changes only through an edit request approved by a doctor of the department
    if ($cur === 'completed' && $row['order_type'] === 'lab') lab_edit_require($pdo, $orderId);
    // A completed result stays editable, even after verification; overwriting a verified one is logged with the old value.
    if ($cur === 'completed' && $row['verified_by'] && function_exists('log_activity')) log_activity($pdo, 'UPDATE', 'lab', 'Verified result overwritten: "' . $row['description'] . '" (old result: ' . mb_substr((string)$row['result'], 0, 500) . ')', $orderId, null);
    if ($cur === 'completed' && $newStatus !== 'completed') $msg = 'A completed result cannot be moved back to draft.';
    elseif ($cur === 'no_sample') $msg = 'Sample was marked as not taken; this test is removed from billing and cannot receive a result.';
    elseif ($cur === 'cancelled') $msg = 'This order was cancelled and cannot receive a result.';
    elseif ($cur === 'ordered' && !$sampleCollected) $msg = 'Collect the sample first: a result cannot be entered for an order whose sample has not been collected.';
    // A first result is entered only once the test is paid (or covered / approved to pay later); see lab_unpaid_message()
    elseif ($row['order_type'] === 'lab' && $cur !== 'completed' && $newStatus === 'completed') $msg = lab_unpaid_message($pdo, $orderId);
    if ($msg && !empty($GLOBALS['lab_bulk'])) throw new RuntimeException($msg); // Submit All reports per order instead of ending the request
    if ($msg) { http_response_code(409); echo json_encode(['success' => false, 'message' => $msg]); exit(); }
}

/**
 * Payment status of one lab order's bill, the same rule as the badge on the Lab page (payStatusSql, its own bill line):
 * paid | covered (insurance) | approved (authorised to pay later) | partial | unpaid | null (nothing billed).
 */
function lab_pay_status(PDO $pdo, int $orderId): array {
    require_once __DIR__ . '/billing-calc.php';
    $q = $pdo->prepare("SELECT mo.visit_id, " . payStatusSql('mo.visit_id', "ii.category IN ('lab','laboratory','radiology','imaging')
            AND (ii.id = mo.invoice_item_id OR (mo.invoice_item_id IS NULL AND (ii.service_id = mo.service_id OR ii.description = mo.description OR ii.description LIKE CONCAT('% — ', mo.description, '%'))))") . "
        FROM medical_orders mo WHERE mo.id = ?");
    $q->execute([$orderId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: ['visit_id' => 0, 'pay_status' => null, 'pay_balance' => 0];
}

/**
 * Null when the lab may enter the result of this test; otherwise the reason it may not.
 * Unpaid or part-paid test = refused until the cashier receives the payment (or approves "pay later").
 * Hospitalised patients and patients in emergency / observation are billed later: never blocked.
 */
function lab_unpaid_message(PDO $pdo, int $orderId): ?string {
    $p = lab_pay_status($pdo, $orderId);
    if (!in_array($p['pay_status'], ['unpaid', 'partial'], true)) return null;
    require_once __DIR__ . '/visit_reopen.php';
    if ((int)$p['visit_id'] && vr_inpatient($pdo, (int)$p['visit_id'])) return null;
    $owed = (float)$p['pay_balance'] > 0 ? ' (' . number_format((float)$p['pay_balance']) . ' RWF still owed on the bill)' : '';
    return 'This test is not paid yet' . $owed . '. The patient must pay at the cashier first; the result can be entered once the bill is paid.';
}

// ---------------- Words the lab types, remembered per exam + parameter (suggested on the next patient) ----------------
// Only free words (Positive, Negative, "Few pus cells", 1/160 ...): numeric values are not remembered.
function lab_memory_schema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lab_value_memory (
            id INT AUTO_INCREMENT PRIMARY KEY,
            test_key VARCHAR(150) NOT NULL, param_key VARCHAR(100) NOT NULL DEFAULT '', value VARCHAR(191) NOT NULL,
            uses INT NOT NULL DEFAULT 1, last_used DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_lvm (test_key, param_key, value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('lab_memory_schema: ' . $e->getMessage()); }
}
/** After a result is saved: remember its typed words (call outside a transaction). */
function lab_remember_values(PDO $pdo, int $orderId): void {
    try {
        lab_memory_schema($pdo);
        $q = $pdo->prepare("SELECT description, result FROM medical_orders WHERE id = ? AND order_type = 'lab'");
        $q->execute([$orderId]);
        $o = $q->fetch(PDO::FETCH_ASSOC);
        if (!$o || trim((string)$o['result']) === '' || lab_is_placeholder((string)$o['result'])) return;
        $test = mb_strtolower(trim((string)$o['description']));
        $up = $pdo->prepare("INSERT INTO lab_value_memory (test_key, param_key, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE uses = uses + 1, last_used = NOW()");
        $rows = json_decode((string)$o['result'], true);
        if (!is_array($rows)) { $v = trim((string)$o['result']); if (mb_strlen($v) <= 191) $up->execute([mb_substr($test, 0, 150), '', $v]); return; }
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $v = trim((string)($r['value'] ?? '')); $t = (string)($r['param_type'] ?? 'numeric');
            if ($v === '' || $t === 'note' || mb_strlen($v) > 191 || ($t === 'numeric' && is_numeric($v))) continue;
            $up->execute([mb_substr($test, 0, 150), mb_substr(mb_strtolower(trim((string)($r['test_name'] ?? ''))), 0, 100), $v]);
        }
    } catch (Throwable $e) { error_log('lab_remember_values: ' . $e->getMessage()); }
}

// Second-person verification of a completed result (the person who entered it cannot verify it). Ends the request itself.
function order_verify_result(PDO $pdo, int $orderId, array $types): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $in = implode(',', array_fill(0, count($types), '?'));
    $st = $pdo->prepare("SELECT status, completed_by, verified_by, order_type, description FROM medical_orders WHERE id = ? AND order_type IN ($in)");
    $st->execute(array_merge([$orderId], $types));
    $o = $st->fetch();
    $fail = function (string $m, int $c) { http_response_code($c); echo json_encode(['success' => false, 'message' => $m]); exit(); };
    if (!$o) $fail('Order not found', 404);
    if ($o['status'] !== 'completed') $fail('Only a completed result can be verified.', 409);
    if ($o['verified_by']) $fail('This result is already verified.', 409);
    if ((int)$o['completed_by'] === $uid) $fail('The person who entered the result cannot verify it. Ask a colleague or the head of department.', 403);
    $pdo->prepare("UPDATE medical_orders SET verified_by = ?, verified_at = NOW() WHERE id = ?")->execute([$uid, $orderId]);
    if (function_exists('log_activity')) log_activity($pdo, 'APPROVE', $o['order_type'] === 'lab' ? 'lab' : 'imaging', 'Result verified: "' . $o['description'] . '"', $orderId, null);
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => 'Result verified', 'data' => ['id' => $orderId]]);
    exit();
}

/** Placeholder the Collect Sample step writes into medical_orders.result: not a result. */
function lab_is_placeholder(string $result): bool { return (bool)preg_match('/^\s*Sample collected\b/i', $result); }

/** Positive/Negative choice the result form adds to exams that only have free-text findings; when filled in, it decides the exam's outcome. */
const LAB_OVERALL = 'Overall result';
/** Exams without any parameter that still need that choice (JS + PHP regex, case-insensitive). */
const LAB_POSNEG_EXAMS = '^(?!.*(culture|taking|collection)).*(swab|frottis|\\bgram\\b|stool|selles|ecbu|urine sed)';

/** Positive / Negative read from the words of a result; '' when it says neither (or both). A malaria species or a named parasite is Positive. */
function lab_pos_neg(string $v): string {
    if (preg_match('/^\s*(ras|nil|rien [aà] signaler)\s*\.?\s*$/iu', $v)) return 'Negative';   // same reading as the HMIS report
    // "Gram negative bacilli" names a bacterium, it is not a negative result
    $v = preg_replace('/\bgram\s*[-(]?\s*(positi(?:f|ve)|negati(?:f|ve)|n[eé]gatif|pos|neg|[+-])\s*\)?\s*(?=\w*(cocc|bacill|rod))/iu', '', $v) ?? $v;
    if (preg_match('/^\s*(A|B|AB|O|Rh\w*)\s*(Rh\w*\s*)?[+-]?\s*(pos|neg|$)/i', $v)) return '';   // blood group
    $neg = preg_match('/\b(negati(f|ve)?|neg|non[- ]?reactive|absent|absence|not (seen|detected|reactive))\b|n[eé]gatif|\bno\b.*\b(seen|detected|parasites?|growth)\b/iu', $v);
    $species = preg_match('/plasmodium|falciparum|vivax|knowlesi/i', $v);
    $parasite = preg_match('/ascari|trichuri|tricocephal|ankylostom|hookworm|schisto|taenia|(entamoeba|ent\.?)\s*hist|giardia|enterobius|oxyure|strongyloid|ang?uillule|trichomonas|other parasites|gonoco|gonorrh/i', $v);
    $pos = preg_match('/\b(positi(f|ve)|pos)\b|(?<!non)(?<!non[- ])(?<!not )\breactive\b|^\s*[1-4]?\++/iu', $v);
    if ($neg) return $pos || ($parasite && str_contains($v, '+')) ? '' : 'Negative';
    if (!$pos && ($species || $parasite) && preg_match('/\b(no|not|non|without|pas|sans|aucune?)\b/iu', $v)) return '';   // "no giardia, no ascaris": not guessed
    return $pos || $species || $parasite ? 'Positive' : '';
}

/**
 * A saved result as plain rows for reports: [name, value, unit, range, flag, note]. flag = Positive | Negative | Low | High | Normal | Abnormal | ''.
 * A free-text result (test without parameters) gives one row named after the test.
 */
function lab_result_rows(string $result, string $testName): array {
    $list = (ltrim($result)[0] ?? '') === '[' ? json_decode($result, true) : null;
    if (!is_array($list)) return [['name' => $testName, 'value' => trim($result), 'unit' => '', 'range' => '', 'flag' => lab_pos_neg($result), 'note' => false, 'type' => '']];
    $out = [];
    foreach ($list as $p) {
        if (!is_array($p)) continue;
        $v = trim((string)($p['value'] ?? ''));
        $normal = trim((string)($p['normal_value'] ?? ''));
        $row = ['name' => (string)($p['test_name'] ?? $testName), 'value' => $v, 'unit' => (string)($p['unit'] ?? ''), 'range' => $normal, 'flag' => '', 'note' => ($p['param_type'] ?? '') === 'note', 'type' => (string)($p['param_type'] ?? '')];
        if ($row['note']) { $row['range'] = ''; $out[] = $row; continue; }
        $min = $p['normal_min'] ?? ''; $max = $p['normal_max'] ?? '';
        $hasRange = is_numeric($min) && is_numeric($max) && (float)$max > (float)$min;   // 0 - 0 = no range was set
        if ($hasRange) $row['range'] = (float)$min . ' - ' . (float)$max;
        $num = str_replace(',', '.', $v);
        if ($v !== '') {
            if (is_numeric($num)) { if ($hasRange) $row['flag'] = (float)$num < (float)$min ? 'Low' : ((float)$num > (float)$max ? 'High' : 'Normal'); }
            else {
                $row['flag'] = lab_pos_neg($v);
                if ($row['flag'] === '' && $normal !== '') $row['flag'] = strcasecmp($v, $normal) === 0 ? 'Normal' : 'Abnormal';
            }
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * One examination's outcome from its lab_result_rows(): Positive | Negative | Not stated | ''.
 * The "Overall result" decides when filled in, else any positive parameter makes it positive. 'Not stated' = an exam of the
 * Positive/Negative kind whose text says neither; '' = measured values only, or nothing to judge.
 */
function lab_exam_outcome(array $rows, string $testName): string {
    $flags = []; $judge = false;
    foreach ($rows as $x) {
        if ($x['note'] || $x['value'] === '') continue;
        if ($x['name'] === LAB_OVERALL && in_array($x['flag'], ['Positive', 'Negative'], true)) return $x['flag'];
        $flags[] = $x['flag'];
        if (in_array($x['type'], ['text', 'pos_neg', 'select', 'multi_select'], true)) $judge = true;
    }
    if (in_array('Positive', $flags, true)) return 'Positive';
    if (in_array('Negative', $flags, true)) return 'Negative';
    if (array_intersect($flags, ['Low', 'High', 'Normal', 'Abnormal'])) return '';
    return $flags && ($judge || preg_match('/' . LAB_POSNEG_EXAMS . '/iu', $testName)) ? 'Not stated' : '';
}

/** Summary of one test, e.g. "Positive 3 (Plasmodium Falciparum 3), Negative 10" or "Outside normal range: 2 of 8". $results = its saved results. */
function lab_outcome_summary(array $results, string $testName): string {
    $n = ['Positive' => 0, 'Negative' => 0, 'Not stated' => 0]; $species = []; $ranged = $outside = 0;
    foreach ($results as $r) {
        $flags = [];
        $rows = lab_result_rows((string)$r, $testName);
        foreach ($rows as $x) {
            if ($x['note'] || $x['flag'] === '') continue;
            $flags[] = $x['flag'];
            if ($x['flag'] === 'Positive' && preg_match('/plasmodium/i', $x['value'])) $species[$x['value']] = ($species[$x['value']] ?? 0) + 1;
        }
        $o = lab_exam_outcome($rows, $testName);   // one examination counts once
        if ($o !== '') $n[$o]++;
        if (array_intersect($flags, ['Low', 'High', 'Normal', 'Abnormal'])) { $ranged++; if (array_intersect($flags, ['Low', 'High', 'Abnormal'])) $outside++; }
    }
    arsort($species);
    $out = [];
    if (array_sum($n)) {
        $out[] = 'Positive ' . $n['Positive'] . ($species ? ' (' . implode(', ', array_map(fn($k, $c) => "$k $c", array_keys($species), $species)) . ')' : '');
        $out[] = 'Negative ' . $n['Negative'];
        if ($n['Not stated']) $out[] = 'Not stated ' . $n['Not stated'];
    }
    if ($ranged) $out[] = "Outside normal range: $outside of $ranged";
    return implode(', ', $out);
}

// ---------------- Lab result sent to the doctor: locked, edit only through an approved request ----------------
// Lab staff ask (edit_requests, entity_type 'lab_result', entity_id = medical_orders.id); an approver (an administrator, or anyone given
// Approvals > Lab Edit Requests in Roles & Access) approves; the requester then saves one change, which is logged in edit_audit_log and uses the request up.
const LAB_EDIT_TYPE = 'lab_result';

/** Department the lab order belongs to: its consultation's department, else the visit's. */
function lab_order_dept(PDO $pdo, int $orderId): int {
    $q = $pdo->prepare("SELECT COALESCE(c.department_id, v.department_id) FROM medical_orders mo LEFT JOIN consultations c ON c.id = mo.consultation_id LEFT JOIN visits v ON v.id = mo.visit_id WHERE mo.id = ?");
    $q->execute([$orderId]);
    return (int)$q->fetchColumn();
}

/** Doctors of a department (users.department_id), active accounts. */
function lab_dept_doctors(PDO $pdo, int $deptId): array {
    if (!$deptId) return [];
    $q = $pdo->prepare("SELECT DISTINCT u.id FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id
        WHERE u.department_id = ? AND (r.slug = 'doctor' OR LOWER(u.role) = 'doctor') AND COALESCE(u.status, 'active') = 'active'");
    try { $q->execute([$deptId]); } catch (PDOException $e) {   // no users.status column
        $q = $pdo->prepare("SELECT DISTINCT u.id FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id WHERE u.department_id = ? AND (r.slug = 'doctor' OR LOWER(u.role) = 'doctor')");
        $q->execute([$deptId]);
    }
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}

/** May the signed-in user approve lab edit requests? Admin, or Approvals > Lab Edit Requests given in Roles & Access. */
function lab_edit_can_review(PDO $pdo, int $orderId = 0, int $uid = 0): bool {
    require_once __DIR__ . '/approvers.php';
    return appr_can($pdo, APPR_LAB_PAGE);
}

/** Stops the request unless the caller holds an approved edit request for this result. Remembers it for lab_edit_done(). */
function lab_edit_require(PDO $pdo, int $orderId): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $q = $pdo->prepare("SELECT id, status FROM edit_requests WHERE entity_type = ? AND entity_id = ? AND requested_by = ? AND status IN ('approved','pending') ORDER BY status = 'approved' DESC, id DESC LIMIT 1");
    $q->execute([LAB_EDIT_TYPE, $orderId, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if ($r && $r['status'] === 'approved') { $GLOBALS['lab_edit_req'][$orderId] = (int)$r['id']; return; }
    $msg = $r ? 'Your edit request for this result is waiting for approval (Approvals > Lab Edit Requests).'
              : 'This result was already sent to the doctor and can no longer be edited. Use "Request edit": once an approver accepts it, you can change it one time.';
    if (!empty($GLOBALS['lab_bulk'])) throw new RuntimeException($msg);
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => $msg, 'code' => $r ? 'lab_edit_pending' : 'lab_edit_request_needed', 'order_id' => $orderId]);
    exit();
}

/** Approved edit in progress for this order? (the closed-visit correction is then not asked for again) */
function lab_edit_approved(int $orderId): bool { return !empty($GLOBALS['lab_edit_req'][$orderId]); }

/** After the result was changed with an approved request: log before / after and use the request up. */
function lab_edit_done(PDO $pdo, int $orderId, string $before, string $after): void {
    $reqId = (int)($GLOBALS['lab_edit_req'][$orderId] ?? 0);
    if (!$reqId) return;
    unset($GLOBALS['lab_edit_req'][$orderId]);
    $r = $pdo->prepare("SELECT er.reason, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS reviewer FROM edit_requests er LEFT JOIN users u ON u.id = er.reviewed_by WHERE er.id = ?");
    $r->execute([$reqId]);
    $req = $r->fetch(PDO::FETCH_ASSOC) ?: ['reason' => '', 'reviewer' => ''];
    try {
        $pdo->prepare("INSERT INTO edit_audit_log (entity_type, entity_id, entity_name, edit_request_id, data_before, data_after, changed_fields, edited_by, reason) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([LAB_EDIT_TYPE, $orderId, 'Lab result #' . $orderId, $reqId, json_encode(['result' => $before]), json_encode(['result' => $after]),
                       'result: "' . mb_substr($before, 0, 200) . '" → "' . mb_substr($after, 0, 200) . '"', ($_SESSION['user_id'] ?? null) ?: null,
                       mb_substr('Approved lab edit #' . $reqId . ' (approved by ' . ($req['reviewer'] ?: 'approver') . '): ' . $req['reason'], 0, 255)]);
    } catch (Throwable $e) { error_log('lab_edit_done audit: ' . $e->getMessage()); }
    $pdo->prepare("DELETE FROM edit_requests WHERE id = ?")->execute([$reqId]);
}
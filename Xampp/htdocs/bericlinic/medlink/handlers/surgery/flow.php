<?php
// handlers/surgery/flow.php: the Case Flow page API (case list, steps, alerts, sign / amend / refuse / resume / override / acknowledge).
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/workflow.php';
sxw_schema($pdo);

function fl_out($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }
function fl_ok($d = null, $m = 'Success') { fl_out(['success' => true, 'message' => $m, 'data' => $d]); }
function fl_err($m, $s = 409) { fl_out(['success' => false, 'message' => $m], $s); }

$method = $_SERVER['REQUEST_METHOD'];
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$act = (string)($_GET['action'] ?? $in['action'] ?? '');

function fl_case(PDO $pdo, string $case): array {
    $q = $pdo->prepare("SELECT id, patient_name, patient_no, data FROM surgery_registry WHERE kind = 'nmc_sur_01' AND case_ref = ? ORDER BY id LIMIT 1"); $q->execute([$case]);
    $r = $q->fetch(); if (!$r) fl_err('Case not found', 404);
    $r['data'] = json_decode($r['data'], true) ?: []; return $r;
}

if ($method === 'GET') {
    if ($act === 'alerts') {
        $dept = in_array($_GET['dept'] ?? '', ['anesthesia', 'surgery'], true) ? $_GET['dept'] : '';
        $q = $pdo->prepare("SELECT * FROM surgery_alerts WHERE ack_at IS NULL" . ($dept ? " AND to_dept = ?" : "") . " ORDER BY id DESC LIMIT 50");
        $q->execute($dept ? [$dept] : []); fl_ok($q->fetchAll());
    }
    if ($act === 'cases') {
        $s = trim((string)($_GET['search'] ?? '')); $par = []; $w = "kind = 'nmc_sur_01' AND case_ref <> ''";
        if ($s !== '') { $w .= " AND (patient_name LIKE ? OR patient_no LIKE ? OR case_ref LIKE ?)"; $par = ["%$s%", "%$s%", "%$s%"]; }
        $q = $pdo->prepare("SELECT id, case_ref, patient_name, patient_no, data, created_at FROM surgery_registry WHERE $w ORDER BY id DESC LIMIT 50"); $q->execute($par);
        $rows = $q->fetchAll();
        foreach ($rows as &$r) {
            $d = json_decode($r['data'], true) ?: []; $r['procedure'] = $d['procedure'] ?? ''; $r['priority'] = $d['priority'] ?? ''; unset($r['data']);
            $sg = sxw_signed($pdo, $r['case_ref']);
            $r['signed'] = count(array_filter(array_keys($sg), fn($k) => isset(SXW_STEPS[$k]))); $r['stopped'] = isset($sg['STOP']);
        }
        fl_ok($rows);
    }
    if ($act === 'case') {
        $case = trim((string)($_GET['case_ref'] ?? '')); $c = fl_case($pdo, $case); $sg = sxw_signed($pdo, $case);
        $steps = [];
        foreach (SXW_STEPS as $code => [$label, $kind, $store, $gate, $file, $sub, $part]) {
            $f = sxw_form($pdo, $code, $case);
            $filled = $f && ($part === '' || trim((string)($f['data'][$part] ?? '')) !== '');
            $steps[] = ['step' => $code, 'label' => $label, 'file' => $file, 'sub' => $sub, 'gate' => $gate, 'store' => $store,
                'status' => isset($sg[$code]) ? 'signed' : ($filled ? 'filled' : 'todo'),
                'signed_by' => $sg[$code]['user_name'] ?? null, 'signed_at' => $sg[$code]['created_at'] ?? null,
                'blocked' => isset($sg[$code]) ? null : sxw_gate($pdo, $case, $code)];
        }
        $al = $pdo->prepare("SELECT * FROM surgery_alerts WHERE case_ref = ? ORDER BY id"); $al->execute([$case]);
        $lg = $pdo->prepare("SELECT step, action, reason, user_name, created_at FROM surgery_step_log WHERE case_ref = ? ORDER BY id DESC LIMIT 40"); $lg->execute([$case]);
        fl_ok(['case' => ['case_ref' => $case, 'patient_name' => $c['patient_name'], 'patient_no' => $c['patient_no'], 'procedure' => $c['data']['procedure'] ?? '', 'priority' => $c['data']['priority'] ?? '',
                'emergency' => sxw_emergency($pdo, $case)],
            'stopped' => isset($sg['STOP']) ? ['reason' => $sg['STOP']['reason'], 'by' => $sg['STOP']['user_name'], 'at' => $sg['STOP']['created_at']] : null,
            'override' => isset($sg['OVERRIDE']) ? ['reason' => $sg['OVERRIDE']['reason'], 'by' => $sg['OVERRIDE']['user_name']] : null,
            'steps' => $steps, 'alerts' => $al->fetchAll(), 'log' => $lg->fetchAll()]);
    }
    fl_err('Unknown action', 400);
}

if ($method !== 'POST') fl_err('Method not allowed', 405);
[$uid, $uname] = sxw_user($pdo);
$reason = trim((string)($in['reason'] ?? ''));
$case = trim((string)($in['case_ref'] ?? '')); $step = (string)($in['step'] ?? '');

if ($act === 'ack') {   // anesthesia confirms it received the booking
    $id = (int)($in['id'] ?? 0);
    $n = $pdo->prepare("UPDATE surgery_alerts SET ack_by = ?, ack_at = NOW() WHERE id = ? AND ack_at IS NULL"); $n->execute([$uname, $id]);
    if (!$n->rowCount()) fl_err('Alert not found or already acknowledged', 404);
    $c = $pdo->prepare("SELECT case_ref FROM surgery_alerts WHERE id = ?"); $c->execute([$id]); sxw_log($pdo, (string)$c->fetchColumn(), 'F1', 'ack');
    fl_ok(null, 'Acknowledged');
}

fl_case($pdo, $case);
$sg = sxw_signed($pdo, $case);

if ($act === 'sign') {
    if (!isset(SXW_STEPS[$step])) fl_err('Unknown step', 422);
    if (isset($sg[$step])) fl_err('Already signed', 409);
    $gate = sxw_gate($pdo, $case, $step); if ($gate) fl_err($gate);
    $f = sxw_form($pdo, $step, $case); if (!$f) fl_err('Nothing to sign: save the form for this case first.');
    $part = SXW_STEPS[$step][6]; if ($part !== '' && trim((string)($f['data'][$part] ?? '')) === '') fl_err('This part of the checklist is not filled in yet (its time is empty).');
    $pdo->prepare("INSERT INTO surgery_case_steps (case_ref, step, form_id, user_id, user_name) VALUES (?,?,?,?,?)")->execute([$case, $step, $f['id'], $uid ?: null, $uname]);
    sxw_log($pdo, $case, $step, 'sign'); fl_ok(null, 'Signed');
}

if ($act === 'amend') {   // unsign for a correction; the signed copy is kept in the log
    if (!isset(SXW_STEPS[$step]) || !isset($sg[$step])) fl_err('That step is not signed', 422);
    if ($reason === '') fl_err('A reason is required', 422);
    foreach (SXW_STEPS as $c => $d) if (in_array($step, $d[3], true) && isset($sg[$c])) fl_err("$c {$d[0]} was signed after this step: amend it first.");
    $f = sxw_form($pdo, $step, $case);
    sxw_log($pdo, $case, $step, 'amend', $reason, $f ? json_encode(['form_id' => $f['id'], 'data' => $f['data']], JSON_UNESCAPED_UNICODE) : null);
    $pdo->prepare("DELETE FROM surgery_case_steps WHERE case_ref = ? AND step = ?")->execute([$case, $step]);
    fl_ok(null, 'Unlocked for correction. Sign again after the correction.');
}

if ($act === 'refuse') {   // F3 or F5 refused: the case stops and the surgeon is alerted
    if (!in_array($step, ['F3', 'F5'], true)) fl_err('Refusal applies to F3 or F5', 422);
    if ($reason === '') fl_err('A reason is required', 422);
    if (isset($sg['STOP'])) fl_err('Case already stopped');
    $pdo->prepare("INSERT INTO surgery_case_steps (case_ref, step, reason, user_id, user_name) VALUES (?,?,?,?,?)")->execute([$case, 'STOP', SXW_STEPS[$step][0] . ' refused: ' . $reason, $uid ?: null, $uname]);
    $c = fl_case($pdo, $case); sxw_alert($pdo, $case, 'surgery', SXW_STEPS[$step][0] . ' refused by the patient. Case stopped.', $c['patient_name']);
    sxw_log($pdo, $case, $step, 'refuse', $reason); fl_ok(null, 'Case stopped');
}

if ($act === 'resume') {
    if (!isset($sg['STOP'])) fl_err('Case is not stopped', 422);
    if ($reason === '') fl_err('A reason is required', 422);
    $pdo->prepare("DELETE FROM surgery_case_steps WHERE case_ref = ? AND step = 'STOP'")->execute([$case]);
    sxw_log($pdo, $case, 'STOP', 'resume', $reason); fl_ok(null, 'Case resumed');
}

if ($act === 'override') {   // emergency only: later steps skip the gates, with the reason on record
    if (!sxw_emergency($pdo, $case)) fl_err('Only a case booked as Emergency can override the gates');
    if ($reason === '') fl_err('A reason is required', 422);
    if (isset($sg['OVERRIDE'])) fl_err('Already overridden');
    $pdo->prepare("INSERT INTO surgery_case_steps (case_ref, step, reason, user_id, user_name) VALUES (?,?,?,?,?)")->execute([$case, 'OVERRIDE', $reason, $uid ?: null, $uname]);
    sxw_log($pdo, $case, 'OVERRIDE', 'override', $reason); fl_ok(null, 'Gates overridden for this case');
}
fl_err('Unknown action', 400);

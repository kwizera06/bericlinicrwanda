<?php
// handlers/surgery/registry.php: Surgery & Anaesthesia registers (list / add / edit / delete) for the entries that are filed, not printed.
// One row per entry; `kind` is the form code (nmc_sur_01 ...), `data` holds the field values as JSON.
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/workflow.php';
sxw_schema($pdo);

function reg_out($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }
function reg_ok($d = null, $m = 'Success') { reg_out(['success' => true, 'message' => $m, 'data' => $d]); }
function reg_err($m, $s = 400) { reg_out(['success' => false, 'message' => $m], $s); }

$pdo->exec("CREATE TABLE IF NOT EXISTS surgery_registry (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(30) NOT NULL,
    case_ref VARCHAR(30) NOT NULL DEFAULT '',
    patient_name VARCHAR(150) NOT NULL,
    patient_no VARCHAR(50) NOT NULL DEFAULT '',
    data LONGTEXT NOT NULL,
    created_by INT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL,
    KEY idx_kind (kind), KEY idx_case (case_ref), KEY idx_patient (patient_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$method = $_SERVER['REQUEST_METHOD'];
$uid = (int)($_SESSION['user_id'] ?? 0);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$kind = preg_match('/^nmc_(sur|ana|pacu)_\d{2}$/', (string)($_GET['kind'] ?? $in['kind'] ?? '')) ? ($_GET['kind'] ?? $in['kind']) : '';

if ($method === 'GET') {
    if (isset($_GET['id'])) {
        $q = $pdo->prepare("SELECT * FROM surgery_registry WHERE id = ?"); $q->execute([(int)$_GET['id']]);
        $r = $q->fetch(); if (!$r) reg_err('Not found', 404);
        $r['data'] = json_decode($r['data'], true); reg_ok($r);
    }
    $where = []; $par = [];
    if ($kind !== '') { $where[] = 'kind = ?'; $par[] = $kind; }
    if (!empty($_GET['case_ref'])) { $where[] = 'case_ref = ?'; $par[] = $_GET['case_ref']; }
    $s = trim($_GET['search'] ?? '');
    if ($s !== '') { $where[] = '(patient_name LIKE ? OR patient_no LIKE ? OR case_ref LIKE ?)'; array_push($par, "%$s%", "%$s%", "%$s%"); }
    $page = max(1, (int)($_GET['page'] ?? 1)); $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $c = $pdo->prepare("SELECT COUNT(*) FROM surgery_registry $w"); $c->execute($par); $total = (int)$c->fetchColumn();
    $q = $pdo->prepare("SELECT id, kind, case_ref, patient_name, patient_no, data, created_at, updated_at FROM surgery_registry $w ORDER BY id DESC LIMIT $limit OFFSET " . (($page - 1) * $limit));
    $q->execute($par); $rows = $q->fetchAll();
    foreach ($rows as &$r) $r['data'] = json_decode($r['data'], true);
    reg_ok(['rows' => $rows, 'pagination' => ['total' => $total, 'page' => $page, 'total_pages' => (int)ceil($total / $limit)]]);
}

if ($method === 'POST' || $method === 'PUT') {
    if ($kind === '') reg_err('kind required', 422);
    $data = is_array($in['data'] ?? null) ? $in['data'] : [];
    $name = trim((string)($data['name'] ?? '')); if ($name === '') reg_err('Patient name required', 422);
    if ($method === 'POST' && $kind !== 'nmc_sur_01') {   // carry the case; gated forms (F6, F10, F11) wait for the steps before them
        $data['case_ref'] = sxw_case($pdo, (string)($data['case_ref'] ?? ''), $name);
        if ($err = sxw_check_save($pdo, $kind, $data['case_ref'], $name)) reg_err($err, 409);
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    $no = mb_substr(trim((string)($data['hf'] ?? '')), 0, 50);
    if ($method === 'POST') {
        $case = mb_substr(trim((string)($data['case_ref'] ?? '')), 0, 30);
        $pdo->prepare("INSERT INTO surgery_registry (kind, case_ref, patient_name, patient_no, data, created_by) VALUES (?,?,?,?,?,?)")->execute([$kind, $case, $name, $no, $json, $uid ?: null]);
        $id = (int)$pdo->lastInsertId();
        if ($kind === 'nmc_sur_01' && $case === '') {   // a registration starts the case: its reference links the other forms
            $case = sprintf('CASE-%s-%04d', date('Ymd'), $id);
            $data['case_ref'] = $case;
            $pdo->prepare("UPDATE surgery_registry SET case_ref = ?, data = ? WHERE id = ?")->execute([$case, json_encode($data, JSON_UNESCAPED_UNICODE), $id]);
            sxw_alert($pdo, $case, 'anesthesia', 'Surgery booked: ' . trim((string)($data['procedure'] ?? '')) . ' (' . trim((string)($data['priority'] ?? '')) . '). Please confirm receipt.', $name);
        }
        if ($kind === 'nmc_sur_04') sxw_refusal_saved($pdo, $case, $name);   // (refusal is a printable form now; kept for old register entries)
        reg_ok(['id' => $id, 'case_ref' => $case], 'Saved');
    }
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0); if (!$id) reg_err('id required', 422);
    $old = $pdo->prepare("SELECT case_ref FROM surgery_registry WHERE id = ? AND kind = ?"); $old->execute([$id, $kind]);
    if (sxw_locked($pdo, $kind, (string)$old->fetchColumn(), $id)) reg_err('Signed and locked. Use Amend on the Case Flow page (with a reason) to correct it.', 423);
    $case = mb_substr(trim((string)($data['case_ref'] ?? '')), 0, 30);
    $pdo->prepare("UPDATE surgery_registry SET case_ref = ?, patient_name = ?, patient_no = ?, data = ?, updated_at = NOW() WHERE id = ? AND kind = ?")->execute([$case, $name, $no, $json, $id, $kind]);
    reg_ok(['id' => $id], 'Updated');
}

if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? $in['id'] ?? 0); if (!$id) reg_err('id required', 422);
    $old = $pdo->prepare("SELECT kind, case_ref FROM surgery_registry WHERE id = ?"); $old->execute([$id]); $o = $old->fetch();
    if ($o && sxw_locked($pdo, $o['kind'], $o['case_ref'], $id)) reg_err('Signed and locked. Use Amend on the Case Flow page (with a reason) to correct it.', 423);
    $pdo->prepare("DELETE FROM surgery_registry WHERE id = ?")->execute([$id]);
    reg_ok(null, 'Deleted');
}
reg_err('Method not allowed', 405);

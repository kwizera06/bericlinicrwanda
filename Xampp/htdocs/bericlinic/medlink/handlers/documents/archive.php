<?php
// handlers/documents/archive.php — Digital Archive API (institutional documents + correspondence), built on the existing
// documents / document_versions / document_access_log tables.
// GET  stats | list | get&id= | view&id= | download&id= | export | lookups | cases | case&id= | report&r=
// POST register | update | status | dispatch | forward | link | hold | archive | restore | delete | new_version | attach | org_save | case_status
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/numbering.php';
require_once __DIR__ . '/../../includes/upload_safe.php';
if (session_status() === PHP_SESSION_NONE && !defined('SESSION_RELEASED')) @session_start();

function ar_out(array $d, int $s = 200): void { http_response_code($s); echo json_encode($d); exit(); }
function ar_ok($d = null, string $m = 'Success'): void { ar_out(['success' => true, 'message' => $m, 'data' => $d]); }
function ar_fail(string $m, int $s = 400): void { ar_out(['success' => false, 'message' => $m], $s); }

$uid = (int)($_SESSION['user_id'] ?? 0);
if (!$uid) ar_fail('Not authenticated', 401);
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);
$in = is_array($input) ? $input : $_POST;
$action = (string)($_GET['action'] ?? ($in['action'] ?? ''));
$isAdmin = isUserAdmin($pdo);
if (!canUsePage($pdo, 'digital-archive.php')) ar_fail('You do not have access to the Digital Archive.', 403);

const AR_DIR = 'uploads/archive/';
const AR_DIRECTIONS = ['internal', 'incoming', 'outgoing'];
const AR_TYPES = ['financial', 'letter', 'invoice', 'contract', 'policy', 'report', 'minutes', 'procurement', 'hr_record', 'clinical_protocol', 'insurance', 'license', 'memo', 'other'];
const AR_CONF = ['public', 'internal', 'confidential', 'highly_confidential'];
const AR_PRIORITY = ['normal', 'important', 'urgent', 'critical'];
const AR_STATUS_IN = ['registered', 'forwarded', 'under_review', 'action_required', 'responded', 'closed'];
const AR_STATUS_OUT = ['draft', 'under_review', 'approved', 'dispatched', 'closed'];
const AR_RETENTION = ['' => null, '5y' => 5, '10y' => 10, '20y' => 20, 'permanent' => null];
const AR_MAX_BYTES = 20 * 1024 * 1024;
const AR_RSTATUS = ['pending' => "d.status = 'active' AND d.workflow_status IN ('registered','forwarded','under_review','action_required','draft')",
    'in_progress' => "d.status = 'active' AND d.workflow_status IN ('forwarded','under_review','action_required')",
    'approved' => "(d.workflow_status = 'approved' OR d.progress_status = 'approved')", 'treated' => "d.workflow_status IN ('responded','dispatched','closed')",
    'filed' => "d.status = 'archived'", 'overdue' => "d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN ('responded','closed','dispatched')"];   // Reports page status filter + cards
const AR_TASKS = [
    'tasks' => "d.task_type IS NOT NULL",
    'task_on_track' => "d.task_type IS NOT NULL AND d.progress_status = 'on_track'",
    'task_delayed' => "d.task_type IS NOT NULL AND (d.progress_status = 'delayed' OR (d.progress_status IS NULL AND d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN ('responded','closed','dispatched')))",
    'task_approved' => "d.task_type IS NOT NULL AND d.progress_status = 'approved'",
    'task_rejected' => "d.task_type IS NOT NULL AND d.progress_status = 'rejected'"];   // Progress page filters + cards
const AR_DONE = "('responded','closed','dispatched')";   // workflow states that need no more action

// ---- who is the user -------------------------------------------------------------------------------------------
$me = $pdo->prepare("SELECT department_id FROM users WHERE id = ?"); $me->execute([$uid]); $myDept = (int)$me->fetchColumn() ?: null;
$rn = $pdo->prepare("SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?"); $rn->execute([$uid]);
$myRoles = $rn->fetchAll(PDO::FETCH_COLUMN);
// admins, the Managing Director and the Clinical Director may open every document and approve / hold
$privileged = $isAdmin || (bool)array_intersect($myRoles, ['Managing Director', 'Clinical Director']);

// Confidentiality: public/internal = any user of the page; confidential = also the owning departments; highly confidential = registrar, assignee, uploader, privileged
function ar_visible(string $a = 'd'): array {
    global $privileged, $uid, $myDept;
    if ($privileged) return ['1=1', []];
    $own = "$a.uploaded_by = ? OR $a.registered_by = ? OR $a.assigned_officer_id = ? OR EXISTS (SELECT 1 FROM document_task_users tu WHERE tu.document_id = $a.id AND tu.user_id = ?)";
    $p = [$uid, $uid, $uid, $uid];
    $dept = '';
    if ($myDept) { $dept = " OR ($a.confidentiality = 'confidential' AND ? IN ($a.responsible_department_id, $a.assigned_department_id, $a.origin_department_id, $a.registration_department_id, $a.recipient_department_id))"; $p[] = $myDept; }
    return ["($a.confidentiality IN ('public','internal') OR $own$dept)", $p];
}
function ar_base(string $a = 'd'): array {   // live institutional documents the user may see
    [$v, $p] = ar_visible($a);
    return ["$a.status <> 'deleted' AND $a.direction IS NOT NULL AND $a.patient_id IS NULL AND $v", $p];   // direction is NULL on files of the older documents.php page
}
function ar_doc(PDO $pdo, int $id): array {
    [$w, $p] = ar_base();
    $q = $pdo->prepare("SELECT d.* FROM documents d WHERE d.id = ? AND $w");
    $q->execute(array_merge([$id], $p));
    $d = $q->fetch(PDO::FETCH_ASSOC);
    if (!$d) ar_fail('Document not found or you may not open it', 404);
    return $d;
}
function ar_log(PDO $pdo, int $docId, string $action, ?int $ver = null, ?string $detail = null): void {
    $pdo->prepare("INSERT INTO document_access_log (document_id, version_number, user_id, action, ip, detail) VALUES (?,?,?,?,?,?)")
        ->execute([$docId, $ver, (int)($_SESSION['user_id'] ?? 0) ?: null, $action, $_SERVER['REMOTE_ADDR'] ?? null, $detail]);
}
function ar_date($v): ?string {
    $v = trim((string)$v); if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) ar_fail("Invalid date: $v");
    return $v;
}
function ar_ref(PDO $pdo, $id, string $table): ?int {   // optional foreign id that must exist
    $id = (int)$id; if (!$id) return null;
    $q = $pdo->prepare("SELECT 1 FROM $table WHERE id = ?"); $q->execute([$id]);
    if (!$q->fetchColumn()) ar_fail("Unknown $table id $id");
    return $id;
}
function ar_s($v, int $max = 255): ?string { $v = trim((string)$v); return $v === '' ? null : mb_substr($v, 0, $max); }

// Save one uploaded file under uploads/archive/<year>/; returns [path, name, size, mime, ext, sha256]
function ar_store(array $f, string $prefix): array {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_INI_SIZE || ($f['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE) ar_fail('File too large. Server limit is ' . ini_get('upload_max_filesize') . '.');
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) ar_fail('File upload failed (code ' . ($f['error'] ?? '?') . ')');
    if ($f['size'] > AR_MAX_BYTES) ar_fail('File too large. Maximum 20MB.');
    $ext = upload_ext_from_mime($f['tmp_name']);
    if (!$ext) ar_fail('File type not allowed (PDF, Word, Excel, PowerPoint, images, text only).');
    $dir = __DIR__ . '/../../' . AR_DIR . date('Y') . '/';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) ar_fail('Upload folder is not writable.');
    $deny = __DIR__ . '/../../' . AR_DIR . '.htaccess';   // files are opened through this handler only, so confidentiality always applies
    if (!is_file($deny)) @file_put_contents($deny, "Require all denied\n");
    $name = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . $name)) ar_fail('Failed to save file.');
    $mimes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif'];
    return [AR_DIR . date('Y') . '/' . $name, mb_substr(basename($f['name']), 0, 255), (int)$f['size'], $mimes[$ext] ?? 'application/octet-stream', $ext, hash_file('sha256', $dir . $name)];
}
function ar_real(string $path): ?string {
    $root = realpath(__DIR__ . '/../../' . AR_DIR);
    $real = realpath(__DIR__ . '/../../' . $path);
    return ($real && $root && strpos($real, $root . DIRECTORY_SEPARATOR) === 0 && is_file($real)) ? $real : null;
}
function ar_notify(PDO $pdo, ?int $to, string $title, string $msg): void {
    if (!$to) return;
    $pdo->prepare("INSERT INTO notifications (type, title, message, target_user_id) VALUES ('archive_assigned', ?, ?, ?)")->execute([$title, $msg, $to]);
}
function ar_close_case_if_done(PDO $pdo, ?int $caseId): void {
    if (!$caseId) return;
    $q = $pdo->prepare("SELECT COUNT(*) FROM documents WHERE case_id = ? AND status <> 'deleted' AND workflow_status <> 'closed'"); $q->execute([$caseId]);
    if (!(int)$q->fetchColumn()) $pdo->prepare("UPDATE correspondence_cases SET status = 'closed', closed_at = NOW() WHERE id = ? AND status = 'open'")->execute([$caseId]);
}

// Filters shared by list, export and reports
function ar_filters(array $g): array {
    [$w, $p] = ar_base();
    $tab = $g['tab'] ?? '';
    if ($tab === 'internal') $w .= " AND d.direction = 'internal'";
    elseif ($tab === 'external') $w .= " AND d.direction = 'incoming'";
    elseif ($tab === 'outgoing') $w .= " AND d.direction = 'outgoing'";
    if (!empty($g['archived'])) $w .= " AND d.status = 'archived'"; else $w .= " AND d.status = 'active'";
    if (isset(AR_TASKS[$g['flt'] ?? ''])) $w .= ' AND ' . AR_TASKS[$g['flt']];
    switch ($g['flt'] ?? '') {
        case 'pending': $w .= " AND (d.workflow_status IN ('forwarded','under_review','action_required') OR (d.direction = 'incoming' AND d.workflow_status = 'registered'))"; break;
        case 'overdue': $w .= " AND d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN " . AR_DONE; break;
        case 'closed': $w .= " AND d.workflow_status = 'closed'"; break;
        case 'month': $w .= " AND d.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"; break;
        case 'hold': $w .= " AND d.legal_hold = 1"; break;
        case 'awaiting': $w .= " AND d.direction = 'incoming' AND d.response_required = 1 AND d.workflow_status NOT IN " . AR_DONE; break;
        case 'open': $w .= " AND d.workflow_status NOT IN ('responded','closed','dispatched')"; break;
    }
    if (!empty($g['direction']) && in_array($g['direction'], AR_DIRECTIONS, true)) { $w .= ' AND d.direction = ?'; $p[] = $g['direction']; }
    if (!empty($g['case_id'])) { $w .= ' AND d.case_id = ?'; $p[] = (int)$g['case_id']; }
    foreach (['document_type' => AR_TYPES, 'confidentiality' => AR_CONF, 'priority' => AR_PRIORITY] as $f => $allowed)
        if (!empty($g[$f]) && in_array($g[$f], $allowed, true)) { $w .= " AND d.$f = ?"; $p[] = $g[$f]; }
    if (!empty($g['workflow_status'])) { $w .= ' AND d.workflow_status = ?'; $p[] = (string)$g['workflow_status']; }
    if (!empty($g['registered_by'])) { $w .= ' AND d.registered_by = ?'; $p[] = (int)$g['registered_by']; }
    if (!empty($g['department_id'])) { $dd = (int)$g['department_id']; $w .= ' AND ? IN (d.responsible_department_id, d.assigned_department_id, d.origin_department_id, d.registration_department_id, d.recipient_department_id)'; $p[] = $dd; }
    if (!empty($g['organization_id'])) { $o = (int)$g['organization_id']; $w .= ' AND (d.origin_organization_id = ? OR d.recipient_organization_id = ?)'; array_push($p, $o, $o); }
    $df = ['document_date' => 'd.document_date', 'received_date' => 'd.received_date', 'registered' => 'DATE(d.created_at)'][$g['date_field'] ?? ''] ?? 'COALESCE(d.document_date, DATE(d.created_at))';
    if (!empty($g['date_from'])) { $w .= " AND $df >= ?"; $p[] = ar_date($g['date_from']); }
    if (!empty($g['date_to'])) { $w .= " AND $df <= ?"; $p[] = ar_date($g['date_to']); }
    $q = trim((string)($g['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . $q . '%';
        $w .= " AND (d.document_no LIKE ? OR d.reference_no LIKE ? OR d.title LIKE ? OR d.subject LIKE ? OR d.description LIKE ? OR d.tags LIKE ? OR d.sender_name LIKE ? OR d.recipient_name LIKE ?
                 OR oo.name LIKE ? OR ro.name LIKE ? OR od.name LIKE ? OR rd.name LIKE ? OR c.case_no LIKE ?)";
        array_push($p, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }
    return [$w, $p];
}
const AR_JOIN = " FROM documents d
    LEFT JOIN external_organizations oo ON oo.id = d.origin_organization_id
    LEFT JOIN external_organizations ro ON ro.id = d.recipient_organization_id
    LEFT JOIN departments od ON od.id = d.origin_department_id
    LEFT JOIN departments rd ON rd.id = d.recipient_department_id
    LEFT JOIN departments ad ON ad.id = d.assigned_department_id
    LEFT JOIN users au ON au.id = d.assigned_officer_id
    LEFT JOIN users ru ON ru.id = d.registered_by
    LEFT JOIN correspondence_cases c ON c.id = d.case_id ";
const AR_COLS = "d.id, d.file_extension, d.file_size, d.current_version, d.document_no, d.reference_no, d.title, d.subject, d.direction, d.document_type, d.document_date, d.received_date, d.dispatched_date, d.created_at,
    d.workflow_status, d.priority, d.confidentiality, d.response_required, d.response_deadline, d.start_date, d.task_description, d.task_type, d.progress_completed, d.progress_pending, d.progress_challenges, d.progress_support, d.progress_status, d.reject_reason,
    (SELECT da.advice FROM document_advice da WHERE da.document_id = d.id ORDER BY da.id DESC LIMIT 1) AS last_advice,
    (SELECT GROUP_CONCAT(tu.user_id) FROM document_task_users tu WHERE tu.document_id = d.id) AS task_user_ids,
    (SELECT GROUP_CONCAT(CONCAT(tx.first_name,' ',tx.last_name) SEPARATOR ', ') FROM document_task_users tu JOIN users tx ON tx.id = tu.user_id WHERE tu.document_id = d.id) AS task_team, d.assigned_department_id, d.assigned_officer_id, d.legal_hold, d.status, d.case_id, c.case_no,
    COALESCE(oo.name, od.name, d.sender_name) AS from_name, COALESCE(ro.name, rd.name, d.recipient_name) AS to_name, ad.name AS assigned_department,
    CONCAT(au.first_name,' ',au.last_name) AS assigned_officer, CONCAT(ru.first_name,' ',ru.last_name) AS registered_by_name,
    (d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN ('responded','closed','dispatched')) AS overdue";

// ===================================================== GET =====================================================
if ($method === 'GET') {
    if ($action === 'stats') {
        [$w, $p] = ar_base();
        $w .= " AND d.status = 'active'";
        $cnt = function (string $extra) use ($pdo, $w, $p) { $q = $pdo->prepare("SELECT COUNT(*) FROM documents d WHERE $w $extra"); $q->execute($p); return (int)$q->fetchColumn(); };
        $s = [
            'total' => $cnt(''), 'internal' => $cnt("AND d.direction = 'internal'"), 'external' => $cnt("AND d.direction = 'incoming'"), 'outgoing' => $cnt("AND d.direction = 'outgoing'"),
            'pending' => $cnt("AND (d.workflow_status IN ('forwarded','under_review','action_required') OR (d.direction = 'incoming' AND d.workflow_status = 'registered'))"),
            'overdue' => $cnt("AND d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN " . AR_DONE),
            'closed' => $cnt("AND d.workflow_status = 'closed'"), 'month' => $cnt("AND d.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"),
            'hold' => $cnt("AND d.legal_hold = 1"),
            'incoming_open' => $cnt("AND d.direction = 'incoming' AND d.workflow_status NOT IN ('responded','closed')"),
            'outgoing_month' => $cnt("AND d.direction = 'outgoing' AND d.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"),
            'awaiting' => $cnt("AND d.direction = 'incoming' AND d.response_required = 1 AND d.workflow_status NOT IN " . AR_DONE),
        ];
        $s['cases_closed'] = (int)$pdo->query("SELECT COUNT(*) FROM correspondence_cases WHERE status = 'closed'")->fetchColumn();
        $s['cases_open'] = (int)$pdo->query("SELECT COUNT(*) FROM correspondence_cases WHERE status = 'open'")->fetchColumn();
        [$w2, $p2] = ar_base(); $w2 .= " AND d.status <> 'deleted'";
        foreach (AR_TASKS as $k => $cond) { $q = $pdo->prepare("SELECT COUNT(*) FROM documents d WHERE $w2 AND d.status = 'active' AND $cond"); $q->execute($p2); $s[$k] = (int)$q->fetchColumn(); }
        foreach (AR_RSTATUS as $k => $cond) { $q = $pdo->prepare("SELECT COUNT(*) FROM documents d WHERE $w2 AND $cond"); $q->execute($p2); $s['st_' . $k] = (int)$q->fetchColumn(); }
        ar_ok($s);
    }

    if ($action === 'lookups') {
        ar_ok([
            'departments' => $pdo->query("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
            'organizations' => $pdo->query("SELECT id, name, org_type FROM external_organizations WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
            'users' => $pdo->query("SELECT id, CONCAT(first_name,' ',last_name) AS name, department_id FROM users WHERE is_active = 1 ORDER BY first_name, last_name")->fetchAll(PDO::FETCH_ASSOC),
            'cases' => $pdo->query("SELECT id, case_no, title FROM correspondence_cases WHERE status = 'open' ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC),
            'types' => AR_TYPES, 'me' => ['id' => $uid, 'department_id' => $myDept, 'privileged' => $privileged],
        ]);
    }

    if ($action === 'list' || $action === 'export') {
        [$w, $p] = ar_filters($_GET);
        if ($action === 'export') {
            $st = $pdo->prepare("SELECT " . AR_COLS . AR_JOIN . "WHERE $w ORDER BY d.id DESC LIMIT 5000"); $st->execute($p);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $lg = $pdo->prepare("INSERT INTO document_access_log (document_id, user_id, action, ip, detail) VALUES (?,?,'export',?,?)");
            foreach ($rows as $r) $lg->execute([$r['id'], $uid, $_SERVER['REMOTE_ADDR'] ?? null, 'list export']);
            header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="archive-documents-' . date('Ymd') . '.csv"');
            $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
            fputcsv($o, ['Document ID', 'Reference', 'Title', 'Direction', 'Type', 'From', 'To', 'Document date', 'Received', 'Dispatched', 'Registered', 'Status', 'Priority', 'Confidentiality', 'Case', 'Assigned department', 'Assigned officer', 'Registered by']);
            foreach ($rows as $r) fputcsv($o, [$r['document_no'], $r['reference_no'], $r['title'], $r['direction'], $r['document_type'], $r['from_name'], $r['to_name'], $r['document_date'], $r['received_date'],
                $r['dispatched_date'], $r['created_at'], $r['workflow_status'], $r['priority'], $r['confidentiality'], $r['case_no'], $r['assigned_department'], $r['assigned_officer'], $r['registered_by_name']]);
            exit();
        }
        $page = max(1, (int)($_GET['page'] ?? 1)); $limit = min(100, max(1, (int)($_GET['limit'] ?? 20))); $off = ($page - 1) * $limit;
        $t = $pdo->prepare("SELECT COUNT(*)" . AR_JOIN . "WHERE $w"); $t->execute($p); $total = (int)$t->fetchColumn();
        $st = $pdo->prepare("SELECT " . AR_COLS . AR_JOIN . "WHERE $w ORDER BY d.id DESC LIMIT $limit OFFSET $off"); $st->execute($p);
        ar_ok(['documents' => $st->fetchAll(PDO::FETCH_ASSOC), 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => max(1, (int)ceil($total / $limit))]]);
    }

    if ($action === 'get') {
        $d = ar_doc($pdo, (int)($_GET['id'] ?? 0)); $id = (int)$d['id'];
        $x = $pdo->prepare("SELECT " . AR_COLS . ", d.*, oo.name AS origin_org, ro.name AS recipient_org, od.name AS origin_dept, rd.name AS recipient_dept,
                (SELECT name FROM departments WHERE id = d.responsible_department_id) AS responsible_dept, (SELECT name FROM departments WHERE id = d.registration_department_id) AS registration_dept
            " . AR_JOIN . " WHERE d.id = ?");
        $x->execute([$id]); $doc = $x->fetch(PDO::FETCH_ASSOC);
        $q = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(PDO::FETCH_ASSOC); })();
        $doc['versions'] = $q("SELECT v.version_number, v.file_name, v.file_size, v.change_notes, v.checksum, v.created_at, CONCAT(u.first_name,' ',u.last_name) AS by_name FROM document_versions v LEFT JOIN users u ON u.id = v.uploaded_by WHERE v.document_id = ? ORDER BY v.version_number DESC", [$id]);
        $doc['attachments'] = $q("SELECT a.id, a.kind, a.file_name, a.file_size, a.confidentiality, a.created_at FROM document_attachments a WHERE a.document_id = ? ORDER BY a.id", [$id]);
        [$vw, $vp] = ar_base('r');
        $doc['links'] = $q("SELECT r.id, r.document_no, r.title, r.direction, l.relation FROM document_links l JOIN documents r ON r.id = IF(l.document_id = ?, l.related_document_id, l.document_id) WHERE (l.document_id = ? OR l.related_document_id = ?) AND $vw", array_merge([$id, $id, $id], $vp));
        $doc['forwards'] = $q("SELECT f.created_at, f.instruction, dp.name AS to_department, CONCAT(tu.first_name,' ',tu.last_name) AS to_user, CONCAT(fu.first_name,' ',fu.last_name) AS by_name FROM document_forwards f LEFT JOIN departments dp ON dp.id = f.to_department_id LEFT JOIN users tu ON tu.id = f.to_user_id LEFT JOIN users fu ON fu.id = f.forwarded_by WHERE f.document_id = ? ORDER BY f.id DESC", [$id]);
        $doc['history'] = $q("SELECT l.created_at, l.action, l.version_number, l.detail, CONCAT(u.first_name,' ',u.last_name) AS user_name FROM document_access_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.document_id = ? ORDER BY l.id DESC LIMIT 100", [$id]);
        if ($d['case_id']) $doc['case_documents'] = $q("SELECT x.id, x.document_no, x.title, x.direction, x.workflow_status, x.created_at FROM documents x WHERE x.case_id = ? AND x.status <> 'deleted' AND " . ar_base('x')[0] . " ORDER BY x.id", array_merge([(int)$d['case_id']], ar_base('x')[1]));
        $real = ar_real($d['file_path']);
        $doc['integrity'] = !$d['checksum'] ? 'none' : (!$real ? 'missing' : (hash_file('sha256', $real) === $d['checksum'] ? 'ok' : 'mismatch'));
        $doc['can_approve'] = $privileged || (int)$d['assigned_officer_id'] === $uid;
        $doc['can_hold'] = $privileged; $doc['can_delete'] = $isAdmin;
        ar_log($pdo, $id, 'view');
        ar_ok($doc);
    }

    if ($action === 'view' || $action === 'download') {
        $d = ar_doc($pdo, (int)($_GET['id'] ?? 0)); $id = (int)$d['id'];
        $path = $d['file_path']; $name = $d['file_name']; $ver = (int)$d['current_version']; $conf = $d['confidentiality'];
        if (!empty($_GET['att'])) {
            $a = $pdo->prepare("SELECT * FROM document_attachments WHERE id = ? AND document_id = ?"); $a->execute([(int)$_GET['att'], $id]); $a = $a->fetch(PDO::FETCH_ASSOC);
            if (!$a) ar_fail('Attachment not found', 404);
            // an attachment stricter than its document is limited to the same people as a highly confidential document
            if ($a['confidentiality'] === 'highly_confidential' && !$privileged && !in_array($uid, [(int)$d['registered_by'], (int)$d['uploaded_by'], (int)$d['assigned_officer_id']], true)) ar_fail('You may not open this attachment', 403);
            $path = $a['file_path']; $name = $a['file_name']; $ver = null;
        } elseif (!empty($_GET['v']) && (int)$_GET['v'] !== $ver) {
            $v = $pdo->prepare("SELECT * FROM document_versions WHERE document_id = ? AND version_number = ?"); $v->execute([$id, (int)$_GET['v']]); $v = $v->fetch(PDO::FETCH_ASSOC);
            if (!$v) ar_fail('Version not found', 404);
            $path = $v['file_path']; $name = $v['file_name']; $ver = (int)$v['version_number'];
        }
        $real = ar_real($path); if (!$real) ar_fail('File missing on server', 404);
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $inline = $action === 'view' && in_array($ext, ['pdf', 'jpg', 'png', 'gif'], true);
        $mimes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif'];
        if ($action === 'download') ar_log($pdo, $id, 'download', $ver); elseif (!empty($_GET['print'])) ar_log($pdo, $id, 'print', $ver);
        header_remove('Content-Type');
        header('Content-Type: ' . ($inline ? $mimes[$ext] : 'application/octet-stream'));
        header('Content-Length: ' . filesize($real));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($real); exit();
    }

    if ($action === 'cases') {
        [$w, $p] = ar_base('x');
        $where = '1=1'; $cp = [];
        if (!empty($_GET['status']) && in_array($_GET['status'], ['open', 'closed'], true)) { $where .= ' AND c.status = ?'; $cp[] = $_GET['status']; }
        if (trim((string)($_GET['q'] ?? '')) !== '') { $where .= ' AND (c.case_no LIKE ? OR c.title LIKE ? OR o.name LIKE ?)'; $l = '%' . trim($_GET['q']) . '%'; array_push($cp, $l, $l, $l); }
        $st = $pdo->prepare("SELECT c.*, o.name AS organization, (SELECT COUNT(*) FROM documents x WHERE x.case_id = c.id AND $w) AS doc_count
            FROM correspondence_cases c LEFT JOIN external_organizations o ON o.id = c.organization_id WHERE $where ORDER BY c.id DESC LIMIT 200");
        $st->execute(array_merge($p, $cp));
        ar_ok(array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => (int)$r['doc_count'] > 0 || $privileged)));
    }
    if ($action === 'case') {
        $c = $pdo->prepare("SELECT c.*, o.name AS organization FROM correspondence_cases c LEFT JOIN external_organizations o ON o.id = c.organization_id WHERE c.id = ?"); $c->execute([(int)($_GET['id'] ?? 0)]);
        $c = $c->fetch(PDO::FETCH_ASSOC); if (!$c) ar_fail('Case not found', 404);
        [$w, $p] = ar_base();
        $st = $pdo->prepare("SELECT " . AR_COLS . AR_JOIN . "WHERE d.case_id = ? AND $w ORDER BY d.created_at, d.id"); $st->execute(array_merge([(int)$c['id']], $p));
        $c['documents'] = $st->fetchAll(PDO::FETCH_ASSOC);
        ar_ok($c);
    }

    if ($action === 'report') {
        $r = (string)($_GET['r'] ?? '');
        [$w, $p] = ar_base();
        $w .= " AND d.status <> 'deleted'";
        if (!empty($_GET['date_from'])) { $w .= ' AND DATE(d.created_at) >= ?'; $p[] = ar_date($_GET['date_from']); }
        if (!empty($_GET['date_to'])) { $w .= ' AND DATE(d.created_at) <= ?'; $p[] = ar_date($_GET['date_to']); }
        if (in_array($_GET['direction'] ?? '', AR_DIRECTIONS, true)) { $w .= ' AND d.direction = ?'; $p[] = $_GET['direction']; }
        if (isset(AR_RSTATUS[$_GET['rstatus'] ?? ''])) $w .= ' AND ' . AR_RSTATUS[$_GET['rstatus']];
        if (!empty($_GET['department_id'])) { $w .= ' AND ? IN (d.responsible_department_id, d.assigned_department_id, d.origin_department_id, d.registration_department_id, d.recipient_department_id)'; $p[] = (int)$_GET['department_id']; }
        if (!empty($_GET['organization_id'])) { $o = (int)$_GET['organization_id']; $w .= ' AND (d.origin_organization_id = ? OR d.recipient_organization_id = ?)'; array_push($p, $o, $o); }
        $reg = fn(string $extra, string $order = 'd.id DESC') => ["SELECT d.document_no, d.reference_no, d.title, COALESCE(oo.name, od.name, d.sender_name) AS from_name, COALESCE(ro.name, rd.name, d.recipient_name) AS to_name,
                COALESCE(d.received_date, d.dispatched_date, d.document_date, DATE(d.created_at)) AS date_on, ad.name AS assigned_department, d.workflow_status, d.priority" . AR_JOIN . "WHERE $w $extra ORDER BY $order LIMIT 2000",
            ['Document ID', 'Reference', 'Title', 'From', 'To', 'Date', 'Assigned department', 'Status', 'Priority']];
        $grp = fn(string $sql, array $cols) => [$sql, $cols];
        $deptCol = 'COALESCE(d.responsible_department_id, d.assigned_department_id, d.registration_department_id)';
        $defs = [
            'all' => $reg(''),
            'incoming' => $reg("AND d.direction = 'incoming'"), 'outgoing' => $reg("AND d.direction = 'outgoing'"), 'internal' => $reg("AND d.direction = 'internal'"),
            'pending' => $reg("AND d.workflow_status NOT IN ('responded','closed','dispatched') AND (d.direction <> 'internal' OR d.workflow_status IN ('forwarded','under_review','action_required') OR d.response_required = 1)"),
            'overdue' => $reg("AND d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN " . AR_DONE, 'd.response_deadline'),
            'closed' => $reg("AND d.workflow_status = 'closed'"),
            'by_department' => $grp("SELECT COALESCE(dp.name, '(none)') AS name, SUM(d.direction = 'internal') AS internal_docs, SUM(d.direction = 'incoming') AS incoming_docs, SUM(d.direction = 'outgoing') AS outgoing_docs, COUNT(*) AS total
                FROM documents d LEFT JOIN departments dp ON dp.id = $deptCol WHERE $w GROUP BY dp.id ORDER BY total DESC", ['Department', 'Internal', 'Incoming', 'Outgoing', 'Total']),
            'by_organization' => $grp("SELECT o.name, SUM(d.direction = 'incoming') AS incoming_docs, SUM(d.direction = 'outgoing') AS outgoing_docs, COUNT(*) AS total
                FROM documents d JOIN external_organizations o ON o.id = COALESCE(d.origin_organization_id, d.recipient_organization_id) WHERE $w GROUP BY o.id ORDER BY total DESC", ['Organization', 'Incoming', 'Outgoing', 'Total']),
            'by_type' => $grp("SELECT d.document_type, YEAR(d.created_at) AS yr, COUNT(*) AS total FROM documents d WHERE $w GROUP BY d.document_type, yr ORDER BY yr DESC, total DESC", ['Document type', 'Year', 'Documents']),
            'by_employee' => $grp("SELECT CONCAT(u.first_name,' ',u.last_name) AS name, COUNT(*) AS total, MAX(d.created_at) AS last_on FROM documents d JOIN users u ON u.id = d.registered_by WHERE $w GROUP BY u.id ORDER BY total DESC", ['Registered by', 'Documents', 'Last registration']),
            'retention' => $grp("SELECT d.document_no, d.title, d.retention_category, d.retention_until, IF(d.legal_hold, 'Legal hold', IF(d.retention_until IS NULL, 'Permanent / not set', IF(d.retention_until < CURDATE(), 'Retention passed, can be disposed', 'Retained'))) AS state
                FROM documents d WHERE $w ORDER BY d.retention_until IS NULL, d.retention_until LIMIT 2000", ['Document ID', 'Title', 'Retention', 'Retain until', 'State']),
            'performance' => $grp("SELECT DATE_FORMAT(d.created_at, '" . (($_GET['period'] ?? '') === 'annual' ? '%Y' : '%Y-%m') . "') AS period, COUNT(*) AS registered, SUM(d.direction = 'incoming') AS incoming_docs, SUM(d.direction = 'outgoing') AS outgoing_docs,
                SUM(d.workflow_status = 'closed') AS closed_docs, SUM(d.response_required = 1 AND d.response_deadline < CURDATE() AND d.workflow_status NOT IN " . AR_DONE . ") AS overdue_docs
                FROM documents d WHERE $w GROUP BY period ORDER BY period DESC LIMIT 60", ['Period', 'Registered', 'Incoming', 'Outgoing', 'Closed', 'Overdue']),
        ];
        if ($r === 'access') {
            if (!$privileged) ar_fail('Only administrators and directors can read the access history', 403);
            $aw = '1=1'; $ap = [];
            if (!empty($_GET['date_from'])) { $aw .= ' AND DATE(l.created_at) >= ?'; $ap[] = ar_date($_GET['date_from']); }
            if (!empty($_GET['date_to'])) { $aw .= ' AND DATE(l.created_at) <= ?'; $ap[] = ar_date($_GET['date_to']); }
            $st = $pdo->prepare("SELECT l.created_at, d.document_no, d.title, l.action, CONCAT(u.first_name,' ',u.last_name) AS user_name, l.detail, l.ip FROM document_access_log l JOIN documents d ON d.id = l.document_id AND d.patient_id IS NULL
                LEFT JOIN users u ON u.id = l.user_id WHERE $aw ORDER BY l.id DESC LIMIT 2000"); $st->execute($ap);
            ar_ok(['columns' => ['When', 'Document ID', 'Title', 'Action', 'User', 'Detail', 'IP'], 'rows' => array_map('array_values', $st->fetchAll(PDO::FETCH_ASSOC))]);
        }
        if (!isset($defs[$r])) ar_fail('Unknown report');
        [$sql, $cols] = $defs[$r];
        $st = $pdo->prepare($sql); $st->execute($p);
        ar_ok(['columns' => $cols, 'rows' => array_map('array_values', $st->fetchAll(PDO::FETCH_ASSOC))]);
    }
    ar_fail('Unknown action');
}

// ===================================================== POST =====================================================
if ($method !== 'POST') ar_fail('Invalid request', 405);

if ($action === 'org_save') {
    $name = ar_s($in['name'] ?? '', 150); if (!$name) ar_fail('Organization name is required');
    $pdo->prepare("INSERT IGNORE INTO external_organizations (name, org_type, contact_person, phone, email) VALUES (?,?,?,?,?)")
        ->execute([$name, ar_s($in['org_type'] ?? 'other', 40) ?: 'other', ar_s($in['contact_person'] ?? '', 120), ar_s($in['phone'] ?? '', 40), ar_s($in['email'] ?? '', 150)]);
    $q = $pdo->prepare("SELECT id, name, org_type FROM external_organizations WHERE name = ?"); $q->execute([$name]);
    ar_ok($q->fetch(PDO::FETCH_ASSOC), 'Organization saved');
}

if ($action === 'register') {
    $dir = $in['direction'] ?? 'internal'; if (!in_array($dir, AR_DIRECTIONS, true)) ar_fail('Invalid category');
    $title = ar_s($in['title'] ?? '', 255); if (!$title) ar_fail('Document title is required');
    $type = $in['document_type'] ?? 'other'; if (!in_array($type, AR_TYPES, true)) ar_fail('Invalid document type');
    $conf = $in['confidentiality'] ?? 'internal'; if (!in_array($conf, AR_CONF, true)) ar_fail('Invalid confidentiality level');
    $prio = $in['priority'] ?? 'normal'; if (!in_array($prio, AR_PRIORITY, true)) ar_fail('Invalid priority');
    $ret = (string)($in['retention_category'] ?? ''); if (!array_key_exists($ret, AR_RETENTION)) ar_fail('Invalid retention category');
    if (empty($_FILES['file'])) ar_fail('Upload the original document (PDF, Word, Excel or image).');
    $oOrg = ar_ref($pdo, $in['origin_organization_id'] ?? 0, 'external_organizations'); $rOrg = ar_ref($pdo, $in['recipient_organization_id'] ?? 0, 'external_organizations');
    $oDep = ar_ref($pdo, $in['origin_department_id'] ?? 0, 'departments'); $rDep = ar_ref($pdo, $in['recipient_department_id'] ?? 0, 'departments');
    $respDep = ar_ref($pdo, $in['responsible_department_id'] ?? 0, 'departments'); $asgDep = ar_ref($pdo, $in['assigned_department_id'] ?? 0, 'departments');
    $asgUser = ar_ref($pdo, $in['assigned_officer_id'] ?? 0, 'users');
    if ($asgUser && !$asgDep) { $x = $pdo->prepare("SELECT department_id FROM users WHERE id = ?"); $x->execute([$asgUser]); $asgDep = (int)$x->fetchColumn() ?: null; }
    if ($dir === 'incoming' && !$oOrg && !ar_s($in['sender_name'] ?? '')) ar_fail('Incoming documents need the sender organization or sender name');
    if ($dir === 'outgoing' && !$rOrg && !$rDep && !ar_s($in['recipient_name'] ?? '')) ar_fail('Outgoing documents need a recipient');
    $respReq = !empty($in['response_required']) && $in['response_required'] !== 'false' && $in['response_required'] !== '0' ? 1 : 0;
    $deadline = ar_date($in['response_deadline'] ?? ''); if ($respReq && !$deadline) ar_fail('Set the response deadline');
    $docDate = ar_date($in['document_date'] ?? ''); $recv = ar_date($in['received_date'] ?? ''); $disp = ar_date($in['dispatched_date'] ?? '');
    $eff = ar_date($in['effective_date'] ?? ''); $exp = ar_date($in['expiry_date'] ?? '');
    if ($dir === 'incoming' && !$recv) $recv = date('Y-m-d');
    if ($eff && $exp && $exp < $eff) ar_fail('Expiry date is before the effective date');
    $years = AR_RETENTION[$ret]; $until = $years ? date('Y-m-d', strtotime("+$years years")) : null;
    $status = $dir === 'outgoing' ? 'draft' : 'registered';
    if ($asgUser && $dir !== 'outgoing') $status = 'forwarded';

    // case: reply to an existing document, or an explicit case, or a new one for correspondence
    $replyTo = (int)($in['reply_to'] ?? 0); $caseId = (int)($in['case_id'] ?? 0) ?: null; $orig = null;
    if ($replyTo) { $orig = ar_doc($pdo, $replyTo); $caseId = $orig['case_id'] ?: $caseId; }
    if ($caseId) ar_ref($pdo, $caseId, 'correspondence_cases');

    $file = ar_store($_FILES['file'], 'arc');
    $pdo->beginTransaction();
    try {
        if (!$caseId && ($dir !== 'internal' || $replyTo)) {
            $cn = next_doc_no($pdo, 'correspondence_cases', 'case_no', 'CASE-' . date('Y') . '-');
            $pdo->prepare("INSERT INTO correspondence_cases (case_no, title, organization_id, opened_by) VALUES (?,?,?,?)")->execute([$cn, $title, $oOrg ?: $rOrg, $uid]);
            $caseId = (int)$pdo->lastInsertId();
            if ($orig && !$orig['case_id']) $pdo->prepare("UPDATE documents SET case_id = ? WHERE id = ?")->execute([$caseId, $orig['id']]);
        }
        $refNo = ar_s($in['reference_no'] ?? '', 100);
        if (!$refNo && $dir === 'incoming') $refNo = next_doc_no($pdo, 'documents', 'reference_no', 'IN-' . date('Y') . '-');
        if (!$refNo && $dir === 'internal') $refNo = next_doc_no($pdo, 'documents', 'reference_no', 'INT-' . date('Y') . '-');
        $pdo->prepare("INSERT INTO documents (title, description, document_type, file_path, file_name, file_size, file_extension, mime_type, tags, uploaded_by, status,
                direction, case_id, reference_no, subject, origin_type, origin_organization_id, origin_department_id, sender_name, recipient_organization_id, recipient_department_id, recipient_name,
                responsible_department_id, document_date, received_date, dispatched_date, effective_date, expiry_date, registered_by, registration_department_id,
                purpose, action_required, assigned_department_id, assigned_officer_id, priority, response_required, response_deadline, workflow_status, remarks,
                confidentiality, archive_class, retention_category, retention_until, checksum)
            VALUES (?,?,?,?,?,?,?,?,?,?,'active', ?,?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?,?, ?,?,?,?,?)")
            ->execute([$title, ar_s($in['description'] ?? '', 5000), $type, $file[0], $file[1], $file[2], $file[4], $file[3], ar_s($in['tags'] ?? '', 500), $uid,
                $dir, $caseId, $refNo, ar_s($in['subject'] ?? ''), ar_s($in['origin_type'] ?? '', 20), $oOrg, $oDep, ar_s($in['sender_name'] ?? '', 150), $rOrg, $rDep, ar_s($in['recipient_name'] ?? '', 150),
                $respDep, $docDate, $recv, $disp, $eff, $exp, $uid, $myDept,
                ar_s($in['purpose'] ?? '', 5000), ar_s($in['action_required'] ?? '', 5000), $asgDep, $asgUser, $prio, $respReq, $deadline, $status, ar_s($in['remarks'] ?? '', 5000),
                $conf, ar_s($in['archive_class'] ?? '', 60), $ret ?: null, $until, $file[5]]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE documents SET document_no = ? WHERE id = ?")->execute([sprintf('DOC-%s-%06d', date('Y'), $id), $id]);
        $pdo->prepare("INSERT INTO document_versions (document_id, version_number, file_path, file_name, file_size, change_notes, uploaded_by, checksum) VALUES (?,1,?,?,?,'Initial registration',?,?)")
            ->execute([$id, $file[0], $file[1], $file[2], $uid, $file[5]]);
        if ($orig) {
            $pdo->prepare("INSERT IGNORE INTO document_links (document_id, related_document_id, relation, created_by) VALUES (?,?,?,?)")
                ->execute([$id, $orig['id'], $dir === 'incoming' ? 'acknowledgement' : 'response', $uid]);
            if ($dir === 'outgoing' && !in_array($orig['workflow_status'], ['responded', 'closed'], true))
                $pdo->prepare("UPDATE documents SET workflow_status = 'responded' WHERE id = ?")->execute([$orig['id']]);
            ar_log($pdo, (int)$orig['id'], 'link', null, 'linked ' . $dir . ' ' . sprintf('DOC-%s-%06d', date('Y'), $id));
        }
        // extra attachments
        $att = $_FILES['attachments'] ?? null; $saved = 0;
        if ($att && is_array($att['name'])) foreach ($att['name'] as $i => $nm) {
            if (($att['error'][$i] ?? 4) === UPLOAD_ERR_NO_FILE) continue;
            $f = ar_store(['name' => $nm, 'type' => $att['type'][$i], 'tmp_name' => $att['tmp_name'][$i], 'error' => $att['error'][$i], 'size' => $att['size'][$i]], 'att');
            $pdo->prepare("INSERT INTO document_attachments (document_id, kind, file_path, file_name, file_size, mime_type, checksum, confidentiality, uploaded_by) VALUES (?,'attachment',?,?,?,?,?,?,?)")
                ->execute([$id, $f[0], $f[1], $f[2], $f[3], $f[5], $conf, $uid]); $saved++;
        }
        ar_log($pdo, $id, 'register', 1, $dir . ($saved ? " +$saved attachment(s)" : ''));
        if ($asgUser) {
            $pdo->prepare("INSERT INTO document_forwards (document_id, to_department_id, to_user_id, instruction, forwarded_by) VALUES (?,?,?,?,?)")->execute([$id, $asgDep, $asgUser, ar_s($in['action_required'] ?? '', 2000), $uid]);
            ar_notify($pdo, $asgUser, 'New document assigned to you', $title);
        }
        $pdo->commit();
        ar_ok(['id' => $id, 'document_no' => sprintf('DOC-%s-%06d', date('Y'), $id), 'case_id' => $caseId], 'Document registered');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink(__DIR__ . '/../../' . $file[0]);
        ar_fail('Failed: ' . $e->getMessage());
    }
}

// everything below works on one existing document
$id = (int)($in['id'] ?? $_GET['id'] ?? 0);
if ($action === 'case_status') {
    $st = ($in['status'] ?? '') === 'open' ? 'open' : 'closed';
    $c = $pdo->prepare("SELECT id FROM correspondence_cases WHERE id = ?"); $c->execute([(int)($in['case_id'] ?? 0)]);
    if (!$c->fetchColumn()) ar_fail('Case not found', 404);
    $pdo->prepare("UPDATE correspondence_cases SET status = ?, closed_at = IF(? = 'closed', NOW(), NULL) WHERE id = ?")->execute([$st, $st, (int)$in['case_id']]);
    ar_ok(null, "Case $st");
}
$d = ar_doc($pdo, $id);

switch ($action) {
    case 'update':
        $map = ['title' => 255, 'reference_no' => 100, 'subject' => 255, 'description' => 5000, 'tags' => 500, 'sender_name' => 150, 'recipient_name' => 150, 'purpose' => 5000,
                'action_required' => 5000, 'task_description' => 5000, 'remarks' => 5000, 'archive_class' => 60];
        $set = []; $par = [];
        foreach ($map as $f => $max) if (array_key_exists($f, $in)) { $v = ar_s($in[$f], $max); if ($f === 'title' && !$v) ar_fail('Title cannot be empty'); $set[] = "$f = ?"; $par[] = $v; }
        foreach (['document_date', 'received_date', 'effective_date', 'expiry_date', 'response_deadline', 'start_date'] as $f) if (array_key_exists($f, $in)) { $set[] = "$f = ?"; $par[] = ar_date($in[$f]); }
        if (isset($in['document_type'])) { if (!in_array($in['document_type'], AR_TYPES, true)) ar_fail('Invalid document type'); $set[] = 'document_type = ?'; $par[] = $in['document_type']; }
        if (isset($in['priority'])) { if (!in_array($in['priority'], AR_PRIORITY, true)) ar_fail('Invalid priority'); $set[] = 'priority = ?'; $par[] = $in['priority']; }
        if (isset($in['confidentiality'])) { if (!in_array($in['confidentiality'], AR_CONF, true)) ar_fail('Invalid confidentiality level'); $set[] = 'confidentiality = ?'; $par[] = $in['confidentiality']; }
        if (isset($in['response_required'])) { $set[] = 'response_required = ?'; $par[] = !empty($in['response_required']) && $in['response_required'] !== 'false' ? 1 : 0; }
        if (isset($in['retention_category'])) {
            if (!array_key_exists($in['retention_category'], AR_RETENTION)) ar_fail('Invalid retention category');
            $y = AR_RETENTION[$in['retention_category']]; $set[] = 'retention_category = ?'; $par[] = $in['retention_category'] ?: null; $set[] = 'retention_until = ?'; $par[] = $y ? date('Y-m-d', strtotime("+$y years")) : null;
        }
        if (!$set) ar_fail('Nothing to update');
        $pdo->prepare("UPDATE documents SET " . implode(', ', $set) . " WHERE id = ?")->execute(array_merge($par, [$id]));
        ar_log($pdo, $id, 'update', null, 'edited: ' . implode(', ', array_map(fn($s) => explode(' ', $s)[0], $set)));
        ar_ok(null, 'Details updated');

    case 'status':
        $to = (string)($in['status'] ?? '');
        $allowed = $d['direction'] === 'outgoing' ? AR_STATUS_OUT : AR_STATUS_IN;
        if (!in_array($to, $allowed, true)) ar_fail('Status not valid for this document');
        if ($to === 'dispatched') ar_fail('Use Dispatch to record the dispatch details');
        if ($to === 'approved' && !($privileged || (int)$d['assigned_officer_id'] === $uid)) ar_fail('Only the assigned officer, a director or an administrator can approve', 403);
        if ($d['direction'] === 'outgoing' && $to === 'closed' && !in_array($d['workflow_status'], ['dispatched', 'closed'], true)) ar_fail('Dispatch the document before closing it');
        if ($d['workflow_status'] === 'closed' && $to !== 'closed' && !$privileged) ar_fail('Only a director or administrator can reopen a closed document', 403);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE documents SET workflow_status = ? WHERE id = ?")->execute([$to, $id]);
        if ($to === 'approved' && !$d['reference_no']) {
            $ref = next_doc_no($pdo, 'documents', 'reference_no', 'OUT-' . date('Y') . '-');
            $pdo->prepare("UPDATE documents SET reference_no = ? WHERE id = ?")->execute([$ref, $id]);
        }
        if ($to === 'closed') ar_close_case_if_done($pdo, $d['case_id'] ? (int)$d['case_id'] : null);
        elseif ($d['case_id']) $pdo->prepare("UPDATE correspondence_cases SET status = 'open', closed_at = NULL WHERE id = ?")->execute([$d['case_id']]);
        $note = ar_s($in['note'] ?? '', 150);
        ar_log($pdo, $id, 'status', null, $d['workflow_status'] . ' -> ' . $to . ($note ? ' | ' . $note : ''));
        $pdo->commit();
        ar_ok(null, 'Status set to ' . str_replace('_', ' ', $to));

    case 'dispatch':
        if ($d['direction'] !== 'outgoing') ar_fail('Only outgoing documents are dispatched');
        if ($d['workflow_status'] !== 'approved') ar_fail('Approve the document before dispatching it');
        $when = ar_date($in['dispatched_date'] ?? '') ?: date('Y-m-d');
        $rn = ar_s($in['recipient_name'] ?? '', 150) ?: $d['recipient_name'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE documents SET workflow_status = 'dispatched', dispatched_date = ?, recipient_name = ? WHERE id = ?")->execute([$when, $rn, $id]);
            if (!empty($_FILES['proof']) && $_FILES['proof']['error'] !== UPLOAD_ERR_NO_FILE) {
                $f = ar_store($_FILES['proof'], 'proof');
                $pdo->prepare("INSERT INTO document_attachments (document_id, kind, file_path, file_name, file_size, mime_type, checksum, confidentiality, uploaded_by) VALUES (?,'proof',?,?,?,?,?,?,?)")
                    ->execute([$id, $f[0], $f[1], $f[2], $f[3], $f[5], $d['confidentiality'], $uid]);
            }
            ar_log($pdo, $id, 'status', null, "dispatched on $when to " . ($rn ?: 'recipient'));
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); ar_fail('Failed: ' . $e->getMessage()); }
        ar_ok(null, 'Dispatch recorded');

    case 'forward':
        $dep = ar_ref($pdo, $in['department_id'] ?? 0, 'departments'); $usr = ar_ref($pdo, $in['user_id'] ?? 0, 'users');
        if (!$dep && !$usr) ar_fail('Choose a department or an officer');
        if ($usr && !$dep) { $x = $pdo->prepare("SELECT department_id FROM users WHERE id = ?"); $x->execute([$usr]); $dep = (int)$x->fetchColumn() ?: null; }
        $ins = ar_s($in['instruction'] ?? '', 2000);
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO document_forwards (document_id, to_department_id, to_user_id, instruction, forwarded_by) VALUES (?,?,?,?,?)")->execute([$id, $dep, $usr, $ins, $uid]);
        $pdo->prepare("UPDATE documents SET assigned_department_id = ?, assigned_officer_id = ?, workflow_status = IF(workflow_status IN ('registered','forwarded'), 'forwarded', workflow_status) WHERE id = ?")->execute([$dep, $usr, $id]);
        ar_log($pdo, $id, 'forward', null, 'to ' . ($usr ? "user #$usr" : "department #$dep"));
        $pdo->commit();
        ar_notify($pdo, $usr, 'Document forwarded to you', $d['title'] . ($ins ? ' — ' . $ins : ''));
        ar_ok(null, 'Document forwarded');

    case 'allocate':
        $type = (string)($in['task_type'] ?? '');
        if (!in_array($type, ['team', 'individual', 'department'], true)) ar_fail('Choose how to allocate the task');
        $uids = array_values(array_unique(array_filter(array_map('intval', (array)($in['user_ids'] ?? [])))));
        foreach ($uids as $u) ar_ref($pdo, $u, 'users');
        $dep = $type === 'department' ? ar_ref($pdo, $in['department_id'] ?? 0, 'departments') : null;
        if ($type === 'department' && !$dep) ar_fail('Select a department');
        if ($type === 'individual') { $uids = array_slice($uids, 0, 1); if (!$uids) ar_fail('Select an employee'); }
        if ($type === 'team') { if (count($uids) < 2) ar_fail('Select more than one employee for a team'); }
        else if ($type === 'department') $uids = [];
        $start = ar_date($in['start_date'] ?? ''); $dl = ar_date($in['response_deadline'] ?? '');
        if ($start && $dl && $dl < $start) ar_fail('The deadline cannot be before the starting date');
        $desc = ar_s($in['task_description'] ?? '', 5000);
        $officer = $type === 'individual' ? $uids[0] : null;
        if ($officer) { $x = $pdo->prepare("SELECT department_id FROM users WHERE id = ?"); $x->execute([$officer]); $dep = (int)$x->fetchColumn() ?: null; }
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE documents SET task_type = ?, assigned_department_id = ?, assigned_officer_id = ?, start_date = ?, response_deadline = ?, response_required = ?, task_description = ?,
            workflow_status = IF(workflow_status IN ('registered','forwarded'), 'forwarded', workflow_status) WHERE id = ?")->execute([$type, $dep, $officer, $start, $dl, $dl ? 1 : 0, $desc, $id]);
        $pdo->prepare("DELETE FROM document_task_users WHERE document_id = ?")->execute([$id]);
        foreach ($uids as $u) $pdo->prepare("INSERT INTO document_task_users (document_id, user_id) VALUES (?,?)")->execute([$id, $u]);
        $pdo->prepare("INSERT INTO document_forwards (document_id, to_department_id, to_user_id, instruction, forwarded_by) VALUES (?,?,?,?,?)")->execute([$id, $dep, $officer, $desc, $uid]);
        ar_log($pdo, $id, 'forward', null, "task allocated ($type)" . ($uids ? ': users ' . implode(',', $uids) : ($dep ? ": department #$dep" : '')));
        $pdo->commit();
        foreach ($uids as $u) ar_notify($pdo, $u, 'Task allocated to you', $d['title'] . ($desc ? ' — ' . $desc : ''));
        ar_ok(null, 'Task allocated');

    case 'progress':
        $st = (string)($in['progress_status'] ?? '');
        if (!in_array($st, ['on_track', 'delayed'], true)) ar_fail('Choose On track or Delayed');
        $pdo->prepare("UPDATE documents SET progress_completed = ?, progress_pending = ?, progress_challenges = ?, progress_support = ?, progress_status = ? WHERE id = ?")
            ->execute([ar_s($in['progress_completed'] ?? '', 5000), ar_s($in['progress_pending'] ?? '', 5000), ar_s($in['progress_challenges'] ?? '', 5000), ar_s($in['progress_support'] ?? '', 5000), $st, $id]);
        ar_log($pdo, $id, 'update', null, "progress reported: $st");
        ar_ok(null, 'Progress saved');

    case 'decide':
        $to = (string)($in['decision'] ?? '');
        if (!in_array($to, ['approved', 'rejected'], true)) ar_fail('Invalid decision');
        if (!$privileged) ar_fail('Only a director or administrator can approve or reject', 403);
        $why = ar_s($in['reason'] ?? '', 2000);
        if ($to === 'rejected' && !$why) ar_fail('Give a reason for rejecting');
        $pdo->prepare("UPDATE documents SET progress_status = ?, reject_reason = ? WHERE id = ?")->execute([$to, $to === 'rejected' ? $why : null, $id]);
        ar_log($pdo, $id, 'status', null, "task $to" . ($why && $to === 'rejected' ? ' | ' . $why : ''));
        ar_ok(null, 'Task ' . $to);

    case 'advise':
        $adv = ar_s($in['advice'] ?? '', 5000); if (!$adv) ar_fail('Write the advice first');
        $pdo->prepare("INSERT INTO document_advice (document_id, advice, user_id) VALUES (?,?,?)")->execute([$id, $adv, $uid]);
        ar_log($pdo, $id, 'update', null, 'advice given');
        foreach (array_filter(array_merge([(int)$d['assigned_officer_id']], array_map('intval', $pdo->query("SELECT user_id FROM document_task_users WHERE document_id = $id")->fetchAll(PDO::FETCH_COLUMN)))) as $u) ar_notify($pdo, (int)$u, 'Advice on your task', $d['title'] . ' — ' . $adv);
        ar_ok(null, 'Advice saved');

    case 'link':
        $other = ar_doc($pdo, (int)($in['related_id'] ?? 0));
        if ((int)$other['id'] === $id) ar_fail('A document cannot be linked to itself');
        $rel = ar_s($in['relation'] ?? 'related', 30) ?: 'related';
        $pdo->prepare("INSERT IGNORE INTO document_links (document_id, related_document_id, relation, created_by) VALUES (?,?,?,?)")->execute([$id, $other['id'], $rel, $uid]);
        if ($d['case_id'] && !$other['case_id']) $pdo->prepare("UPDATE documents SET case_id = ? WHERE id = ?")->execute([$d['case_id'], $other['id']]);
        ar_log($pdo, $id, 'link', null, 'linked ' . $other['document_no']);
        ar_ok(null, 'Documents linked');

    case 'hold':
        if (!$privileged) ar_fail('Only an administrator or director can set a legal hold', 403);
        $on = !empty($in['on']) && $in['on'] !== 'false' ? 1 : 0;
        $pdo->prepare("UPDATE documents SET legal_hold = ? WHERE id = ?")->execute([$on, $id]);
        ar_log($pdo, $id, 'hold', null, $on ? 'legal hold on' : 'legal hold released');
        ar_ok(null, $on ? 'Legal hold set' : 'Legal hold released');

    case 'archive':
    case 'restore':
        $to = $action === 'archive' ? 'archived' : 'active';
        $pdo->prepare("UPDATE documents SET status = ?, archived_at = IF(? = 'archived', NOW(), NULL), archived_by = IF(? = 'archived', ?, NULL) WHERE id = ?")->execute([$to, $to, $to, $uid, $id]);
        ar_log($pdo, $id, $action);
        ar_ok(null, $action === 'archive' ? 'Document archived' : 'Document restored');

    case 'delete':
        if ($d['legal_hold']) ar_fail('This document is under legal hold and cannot be disposed of.', 409);
        if ($d['retention_category'] === 'permanent' || ($d['retention_until'] && $d['retention_until'] > date('Y-m-d'))) ar_fail('Retention period has not ended' . ($d['retention_until'] ? ' (until ' . $d['retention_until'] . ')' : '') . '. Archive it instead.', 409);
        $reason = ar_s($in['reason'] ?? '', 500); if (!$reason) ar_fail('Give the reason for deletion');
        if (!$isAdmin) {   // everyone else files a request; an administrator decides
            $pdo->prepare("INSERT INTO deletion_requests (entity_type, entity_id, entity_name, remarks, requested_by) VALUES ('archive_document', ?, ?, ?, ?)")->execute([$id, $d['document_no'] . ' ' . $d['title'], $reason, $uid]);
            ar_log($pdo, $id, 'request_delete', null, $reason);
            ar_ok(null, 'Deletion request sent to the administrator');
        }
        $pdo->prepare("UPDATE documents SET status = 'deleted' WHERE id = ?")->execute([$id]);
        ar_log($pdo, $id, 'delete', null, $reason);
        ar_ok(null, 'Document deleted');

    case 'new_version':
    case 'attach':
        if (empty($_FILES['file'])) ar_fail('Choose a file');
        $pdo->beginTransaction();
        try {
            if ($action === 'new_version') {
                $f = ar_store($_FILES['file'], 'arc'); $v = (int)$d['current_version'] + 1;
                $pdo->prepare("INSERT INTO document_versions (document_id, version_number, file_path, file_name, file_size, change_notes, uploaded_by, checksum) VALUES (?,?,?,?,?,?,?,?)")
                    ->execute([$id, $v, $f[0], $f[1], $f[2], ar_s($in['notes'] ?? '', 1000) ?: 'New version', $uid, $f[5]]);
                $pdo->prepare("UPDATE documents SET current_version = ?, file_path = ?, file_name = ?, file_size = ?, file_extension = ?, mime_type = ?, checksum = ? WHERE id = ?")
                    ->execute([$v, $f[0], $f[1], $f[2], $f[4], $f[3], $f[5], $id]);
                ar_log($pdo, $id, 'new_version', $v);
                $msg = "Version $v saved. Earlier versions are kept.";
            } else {
                $f = ar_store($_FILES['file'], 'att');
                $pdo->prepare("INSERT INTO document_attachments (document_id, kind, file_path, file_name, file_size, mime_type, checksum, confidentiality, uploaded_by) VALUES (?,'attachment',?,?,?,?,?,?,?)")
                    ->execute([$id, $f[0], $f[1], $f[2], $f[3], $f[5], in_array($in['confidentiality'] ?? '', AR_CONF, true) ? $in['confidentiality'] : $d['confidentiality'], $uid]);
                ar_log($pdo, $id, 'update', null, 'attachment added: ' . $f[1]);
                $msg = 'Attachment added';
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); ar_fail('Failed: ' . $e->getMessage()); }
        ar_ok(null, $msg);
}
ar_fail('Unknown action');

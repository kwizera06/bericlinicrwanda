<?php
// handlers/edit-requests.php
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';

function jsonResp($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function ok($d=null,$m='Success'){jsonResp(['success'=>true,'message'=>$m,'data'=>$d]);}
function err($m,$s=400){jsonResp(['success'=>false,'message'=>$m],$s);}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

if (session_status() === PHP_SESSION_NONE && !isset($_SESSION)) session_start();
$userId = $_SESSION['user_id'] ?? 0;

// ===== GET =====
if ($method === 'GET') {

    // Check if entity has a pending/approved edit request
    if ($action === 'check') {
        $entityType = $_GET['entity_type'] ?? '';
        $entityId = (int)($_GET['entity_id'] ?? 0);
        if (!$entityType || !$entityId) err('entity_type and entity_id required');
        // A prescription holds several prescribers' lines: each one sees only their own request
        $stmt = $pdo->prepare("SELECT id, status FROM edit_requests WHERE entity_type=? AND entity_id=? AND status IN ('pending','approved') AND (entity_type <> 'consult_rx' OR requested_by = ?) ORDER BY requested_at DESC LIMIT 1");
        $stmt->execute([$entityType, $entityId, (int)$userId]);
        $existing = $stmt->fetch();
        ok($existing ?: null);
    }

    // Lab result edit requests, for those who decide them (admin, or Approvals > Lab Edit Requests). view=decided: the last 30 days' decisions
    if ($action === 'lab_pending') {
        require_once __DIR__ . '/../includes/lab_rules.php';
        $stmt = $pdo->prepare("SELECT er.id, er.entity_id AS order_id, er.entity_name, er.reason, er.requested_at,
                TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS requested_by_name, mo.description, mo.result, mo.visit_id, mo.patient_id
            FROM edit_requests er JOIN medical_orders mo ON mo.id = er.entity_id LEFT JOIN users u ON u.id = er.requested_by
            WHERE er.entity_type = ? AND er.status = 'pending' ORDER BY er.requested_at DESC LIMIT 100");
        if (!lab_edit_can_review($pdo)) err('You do not have access to Lab Edit Requests.', 403);
        $stmt->execute([LAB_EDIT_TYPE]);
        ok($stmt->fetchAll());
    }
    // Decided lab edit requests: approved ones are deleted once used, so the history comes from edit_audit_log + edit_requests still present
    if ($action === 'lab_decided') {
        require_once __DIR__ . '/../includes/lab_rules.php';
        if (!lab_edit_can_review($pdo)) err('You do not have access to Lab Edit Requests.', 403);
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
        $stmt = $pdo->prepare("SELECT er.id, er.entity_id AS order_id, er.entity_name, er.reason, er.requested_at, er.status, er.reviewed_at, er.review_notes, 0 AS used,
                TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS requested_by_name,
                TRIM(CONCAT(COALESCE(rv.first_name,''),' ',COALESCE(rv.last_name,''))) AS reviewed_by_name
            FROM edit_requests er LEFT JOIN users u ON u.id = er.requested_by LEFT JOIN users rv ON rv.id = er.reviewed_by
            WHERE er.entity_type = ? AND er.status IN ('approved','rejected') AND DATE(er.reviewed_at) BETWEEN ? AND ?
            UNION ALL
            SELECT a.edit_request_id, a.entity_id, a.entity_name, a.reason, a.edited_at, 'used', a.edited_at, a.changed_fields, 1,
                TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), ''
            FROM edit_audit_log a LEFT JOIN users u ON u.id = a.edited_by
            WHERE a.entity_type = ? AND DATE(a.edited_at) BETWEEN ? AND ?
            ORDER BY reviewed_at DESC LIMIT 300");
        $stmt->execute([LAB_EDIT_TYPE, $from, $to, LAB_EDIT_TYPE, $from, $to]);
        ok($stmt->fetchAll());
    }

    // List edit requests
    if (!$action || $action === 'list') {
        $status = $_GET['status'] ?? '';
        $entityType = $_GET['entity_type'] ?? '';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $where = [];
        $params = [];
        if ($status) { $where[] = "er.status = ?"; $params[] = $status; }
        if ($entityType) { $where[] = "er.entity_type = ?"; $params[] = $entityType; }
        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM edit_requests er $whereSQL");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $sql = "SELECT er.*, 
                    CONCAT(u1.first_name, ' ', u1.last_name) AS requested_by_name,
                    CONCAT(u2.first_name, ' ', u2.last_name) AS reviewed_by_name
                FROM edit_requests er
                LEFT JOIN users u1 ON u1.id = er.requested_by
                LEFT JOIN users u2 ON u2.id = er.reviewed_by
                $whereSQL
                ORDER BY er.requested_at DESC
                LIMIT $limit OFFSET $offset";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $requests = $stmt->fetchAll();

        $statsStmt = $pdo->query("SELECT status, COUNT(*) as cnt FROM edit_requests GROUP BY status");
        $statsRaw = $statsStmt->fetchAll();
        $stats = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ($statsRaw as $s) { $stats[$s['status']] = (int)$s['cnt']; }

        ok([
            'requests' => $requests,
            'stats' => $stats,
            'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total, 'total_pages' => ceil($total / $limit)]
        ]);
    }

    // Edit audit log
    if ($action === 'audit_log') {
        $entityType = $_GET['entity_type'] ?? '';
        $entityId = isset($_GET['entity_id']) ? (int)$_GET['entity_id'] : 0;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $where = [];
        $params = [];
        if ($entityType) { $where[] = "el.entity_type = ?"; $params[] = $entityType; }
        if ($entityId) { $where[] = "el.entity_id = ?"; $params[] = $entityId; }
        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare("SELECT el.*, CONCAT(u.first_name, ' ', u.last_name) AS edited_by_name
            FROM edit_audit_log el
            LEFT JOIN users u ON u.id = el.edited_by
            $whereSQL ORDER BY el.edited_at DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        ok($stmt->fetchAll());
    }
}

// ===== POST =====
if ($method === 'POST') {

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    // Create edit request
    if (!$action || $action === 'create') {
        $entityType = $input['entity_type'] ?? '';
        $entityId = (int)($input['entity_id'] ?? 0);
        $entityName = $input['entity_name'] ?? '';
        $reason = trim($input['reason'] ?? '');
        $requestedBy = (int)$userId;

        if (!$entityType) err('entity_type is required');
        if (!$entityId) err('entity_id is required');
        if (!$reason || strlen($reason) < 10) err('Detailed reason required (at least 10 characters)');

        // Lab result already sent to the doctor: the lab asks, an approver (Approvals > Lab Edit Requests) decides (includes/lab_rules.php)
        require_once __DIR__ . '/../includes/lab_rules.php';
        if ($entityType === LAB_EDIT_TYPE) {
            $o = $pdo->prepare("SELECT mo.id, mo.status, mo.order_type, mo.description, mo.visit_id, mo.patient_id, CONCAT(p.first_name,' ',p.last_name) AS patient_name
                FROM medical_orders mo LEFT JOIN patients p ON p.id = mo.patient_id WHERE mo.id = ?");
            $o->execute([$entityId]);
            $o = $o->fetch();
            if (!$o || $o['order_type'] !== 'lab') err('Lab order not found', 404);
            if ($o['status'] !== 'completed') err('This result has not been sent yet: you can still edit it directly.');
            $dup = $pdo->prepare("SELECT id FROM edit_requests WHERE entity_type = ? AND entity_id = ? AND status IN ('pending','approved')");
            $dup->execute([$entityType, $entityId]);
            if ($dup->fetch()) err('An edit request for this result is already waiting or approved.');
            $entityName = 'Lab result: ' . $o['description'] . ' (' . $o['patient_name'] . ', visit #' . (int)$o['visit_id'] . ')';
            $pdo->prepare("INSERT INTO edit_requests (entity_type, entity_id, entity_name, reason, requested_by) VALUES (?, ?, ?, ?, ?)")
                ->execute([$entityType, $entityId, mb_substr($entityName, 0, 200), $reason, $requestedBy]);
            $newId = (int)$pdo->lastInsertId();
            // Every approver is told (admins + Approvals > Lab Edit Requests); any of them may decide
            require_once __DIR__ . '/../includes/approvers.php';
            $who = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id = ?");
            $who->execute([$requestedBy]);
            $whoName = $who->fetchColumn() ?: 'The laboratory';
            appr_notify($pdo, APPR_LAB_PAGE, 'lab_edit_request', 'Lab result edit request',
                $whoName . ' asks to edit "' . $o['description'] . '" of ' . $o['patient_name'] . '. Reason: ' . mb_substr($reason, 0, 200),
                (int)$o['visit_id'] ?: null, (int)$o['patient_id'] ?: null, (int)$requestedBy);
            if (function_exists('log_activity')) log_activity($pdo, 'CREATE', 'lab', 'Edit requested for sent lab result: "' . $o['description'] . '" | Reason: ' . $reason, $entityId, null);
            ok(['id' => $newId], 'Edit request sent to Approvals > Lab Edit Requests. Edit the result once it is approved.');
        }

        // Clinical records: only their author may ask to correct them (includes/clinical_guard.php)
        require_once __DIR__ . '/../includes/clinical_guard.php';
        if ($entityType === CG_RX_TYPE) {
            // Take-home prescription: the prescriber of lines in it asks to correct their own lines
            $cv = $pdo->prepare("SELECT visit_id FROM consultations WHERE id = ?"); $cv->execute([$entityId]);
            $rxVisit = $cv->fetchColumn();
            if ($rxVisit === false) err('Record not found', 404);
            if (!cg_rx_has_lines($pdo, $entityId, $requestedBy)) err('Only a doctor who prescribed lines in this prescription can request a correction to them.', 403);
            if ($entityName === '') $entityName = 'Take-home prescription (visit #' . (int)$rxVisit . ')';
            $mine = $pdo->prepare("SELECT id FROM edit_requests WHERE entity_type=? AND entity_id=? AND requested_by=? AND status IN ('pending','approved')");
            $mine->execute([$entityType, $entityId, $requestedBy]);
            if ($mine->fetch()) err('An edit request already exists for this record');
            $stmt = $pdo->prepare("INSERT INTO edit_requests (entity_type, entity_id, entity_name, reason, requested_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$entityType, $entityId, $entityName, $reason, $requestedBy]);
            ok(['id' => (int)$pdo->lastInsertId()], 'Edit request submitted');
        }
        if (isset(CG_TYPES[$entityType])) {
            $rec = cg_record($pdo, $entityType, $entityId);
            if (!$rec) err('Record not found', 404);
            if ((int)($rec['author'] ?? 0) !== $requestedBy) err('Only the person who recorded this can request a correction to it.', 403);
            if ($entityName === '') $entityName = (string)$rec['label'] . ' (visit #' . (int)$rec['visit_id'] . ')';
        }

        // Check for existing pending/approved request
        $existing = $pdo->prepare("SELECT id FROM edit_requests WHERE entity_type=? AND entity_id=? AND status IN ('pending','approved')");
        $existing->execute([$entityType, $entityId]);
        if ($existing->fetch()) err('An edit request already exists for this record');

        $stmt = $pdo->prepare("INSERT INTO edit_requests (entity_type, entity_id, entity_name, reason, requested_by) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$entityType, $entityId, $entityName, $reason, $requestedBy]);
        ok(['id' => (int)$pdo->lastInsertId()], 'Edit request submitted');
    }

    // Approve or reject
    if ($action === 'review') {
        $reqId = (int)($input['id'] ?? 0);
        $status = $input['status'] ?? '';
        $reviewNotes = $input['review_notes'] ?? '';
        $reviewedBy = (int)$userId;

        if (!$reqId) err('Request ID required');
        if (!in_array($status, ['approved', 'rejected'])) err('Status must be approved or rejected');

        $stmt = $pdo->prepare("SELECT * FROM edit_requests WHERE id = ?");
        $stmt->execute([$reqId]);
        $req = $stmt->fetch();
        if (!$req) err('Request not found', 404);
        // Lab results: an approver (admin, or Approvals > Lab Edit Requests) decides; everything else: administrators
        require_once __DIR__ . '/../includes/lab_rules.php';
        if ($req['entity_type'] === LAB_EDIT_TYPE) {
            if (!lab_edit_can_review($pdo, (int)$req['entity_id'], $reviewedBy)) err('You do not have access to Lab Edit Requests: ask the administrator to give it to you in Roles & Access.', 403);
        } elseif (!isUserAdmin($pdo)) err('Only administrators can approve or reject edit requests.', 403);
        if ($req['status'] !== 'pending') err('Can only review pending requests');
        if ((int)$req['requested_by'] === $reviewedBy) err('You cannot approve or reject your own request.', 403);

        $pdo->prepare("UPDATE edit_requests SET status=?, reviewed_by=?, reviewed_at=NOW(), review_notes=? WHERE id=?")
            ->execute([$status, $reviewedBy, $reviewNotes, $reqId]);
        if ($req['entity_type'] === LAB_EDIT_TYPE) {
            // The other approvers' notices are settled; the lab person who asked is told the decision
            $pdo->prepare("UPDATE notifications n JOIN medical_orders mo ON mo.id = ? SET n.is_read = 1, n.read_by = ?, n.read_at = NOW()
                WHERE n.type = 'lab_edit_request' AND n.is_read = 0 AND n.visit_id <=> mo.visit_id")->execute([(int)$req['entity_id'], $reviewedBy]);
            $pdo->prepare("INSERT INTO notifications (type, title, message, target_role, target_user_id) VALUES ('lab_edit_decision', ?, ?, 'lab', ?)")
                ->execute(['Lab edit request ' . $status, $req['entity_name'] . ($status === 'approved' ? ': you can now edit the result one time.' : ': rejected.') . ($reviewNotes ? ' Note: ' . $reviewNotes : ''), (int)$req['requested_by'] ?: null]);
            if (function_exists('log_activity')) log_activity($pdo, $status === 'approved' ? 'APPROVE' : 'REJECT', 'lab', 'Lab result edit request ' . $status . ': ' . $req['entity_name'], (int)$req['entity_id'], null);
        }
        ok(null, 'Request ' . $status);
    }
}

err('Invalid request', 400);

<?php
// handlers/records/manage.php — Edit & Delete Records (manage-records.php and the buttons in Test Orders, Imaging, Pharmacy, Invoicing).
// Rules and rights: includes/record_manage.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/record_manage.php';

function rm_out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d); exit(); }
function rm_need(PDO $pdo, string $type, ?string $op = null): void {
    $ok = $op ? rm_can($pdo, $type, $op) : (rm_can($pdo, $type, 'edit') || rm_can($pdo, $type, 'delete'));
    if (!$ok) rm_out(['success' => false, 'message' => 'You do not have this right. An administrator can give it to you in Roles & Access (Edit & Delete Records).'], 403);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = (string)($_GET['action'] ?? '');
$in     = json_decode(file_get_contents('php://input'), true) ?: [];
$type   = (string)($_GET['type'] ?? $in['type'] ?? '');
$id     = (int)($_GET['id'] ?? $in['id'] ?? 0);

try {
    if ($method === 'GET' && $action === 'list') {
        rm_need($pdo, $type);
        $day = fn($k, $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET[$k] ?? '') ? $_GET[$k] : $d;
        $from = $day('from', date('Y-m-d', strtotime('-30 days'))); $to = $day('to', date('Y-m-d'));
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = 50; $off = ($page - 1) * $per;
        $who = "TRIM(CONCAT(COALESCE(pt.first_name,''),' ',COALESCE(pt.last_name,'')))";
        [$sel, $from_, $date, $name] = [
            'lab' => ["mo.id, mo.ordered_at AS at, mo.description AS name, 1 AS qty, mo.status, (mo.status = 'completed') AS has_result, ii.total, ii.unit_price, i.invoice_no, i.status AS inv_status, i.paid_amount",
                "medical_orders mo JOIN patients pt ON pt.id = mo.patient_id LEFT JOIN visits v ON v.id = mo.visit_id LEFT JOIN invoice_items ii ON ii.id = mo.invoice_item_id LEFT JOIN invoices i ON i.id = ii.invoice_id WHERE mo.order_type = 'lab'", 'mo.ordered_at', 'mo.description'],
            'imaging' => ["mo.id, mo.ordered_at AS at, mo.description AS name, 1 AS qty, mo.status, (mo.status = 'completed') AS has_result, ii.total, ii.unit_price, i.invoice_no, i.status AS inv_status, i.paid_amount",
                "medical_orders mo JOIN patients pt ON pt.id = mo.patient_id LEFT JOIN visits v ON v.id = mo.visit_id LEFT JOIN invoice_items ii ON ii.id = mo.invoice_item_id LEFT JOIN invoices i ON i.id = ii.invoice_id WHERE mo.order_type = 'radiology'", 'mo.ordered_at', 'mo.description'],
            'medicine' => ["pi.id, p.created_at AS at, COALESCE(it.name, pi.instructions) AS name, pi.quantity AS qty, pi.status, 0 AS has_result, ii.total, ii.unit_price, i.invoice_no, i.status AS inv_status, i.paid_amount",
                "pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id JOIN patients pt ON pt.id = p.patient_id LEFT JOIN visits v ON v.id = p.visit_id LEFT JOIN items it ON it.id = pi.item_id
                 LEFT JOIN invoice_items ii ON ii.id = (SELECT MAX(x.id) FROM invoice_items x WHERE x.source_type = 'rx_item' AND x.source_id = pi.id) LEFT JOIN invoices i ON i.id = ii.invoice_id WHERE 1=1", 'p.created_at', 'COALESCE(it.name, pi.instructions)'],
            'invoice' => ["ii.id, i.created_at AS at, ii.description AS name, ii.quantity AS qty, ii.category AS status, 0 AS has_result, ii.total, ii.unit_price, i.invoice_no, i.status AS inv_status, i.paid_amount",
                "invoice_items ii JOIN invoices i ON i.id = ii.invoice_id JOIN patients pt ON pt.id = i.patient_id LEFT JOIN visits v ON v.id = i.visit_id WHERE i.status <> 'cancelled'", 'i.created_at', 'ii.description'],
        ][$type];
        inv_link_cols($pdo); ensureOrderInvoiceLink($pdo);
        $sql = "$from_ AND $date >= ? AND $date < DATE_ADD(?, INTERVAL 1 DAY)";
        $p = [$from, $to];
        foreach (array_filter(preg_split('/\s+/', trim((string)($_GET['q'] ?? '')))) as $w) {
            $like = '%' . addcslashes($w, '%_\\') . '%';
            $sql .= " AND ($name LIKE ? OR $who LIKE ? OR pt.patient_no LIKE ? OR v.visit_no LIKE ? OR i.invoice_no LIKE ?)";
            array_push($p, $like, $like, $like, $like, $like);
        }
        $c = $pdo->prepare("SELECT COUNT(*) FROM $sql"); $c->execute($p); $total = (int)$c->fetchColumn();
        $q = $pdo->prepare("SELECT $sel, $who AS patient, pt.patient_no, v.visit_no FROM $sql ORDER BY $date DESC, 1 DESC LIMIT $per OFFSET $off");
        $q->execute($p);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($type === 'medicine') foreach ($rows as &$r) if (!$r['invoice_no']) {   // billed before lines were linked: find the bill the slow way
            $rx = rm_row($pdo, RM_RX_SQL . ' WHERE pi.id = ?', [(int)$r['id']]);
            if (($rx['destination'] ?? '') === 'external' || !$rx['visit_id'] || !($l = rx_item_invoice_line($pdo, $rx, (int)$rx['visit_id']))) continue;
            $i = rm_row($pdo, "SELECT invoice_no, status, paid_amount FROM invoices WHERE id = ?", [(int)$l['invoice_id']]);
            $r = array_merge($r, ['total' => $l['total'], 'unit_price' => $l['unit_price'], 'invoice_no' => $i['invoice_no'], 'inv_status' => $i['status'], 'paid_amount' => $i['paid_amount']]);
        }
        unset($r);
        rm_out(['success' => true, 'data' => ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per))]]);
    }

    // One record for the edit / delete window, with what is connected to it (never the result itself)
    if ($method === 'GET' && $action === 'get') {
        rm_need($pdo, $type);
        $c = rm_ctx($pdo, $type, $id);
        $o = $c['order']; $rx = $c['rx']; $l = $c['line'];
        rm_out(['success' => true, 'data' => [
            'name' => $c['name'],
            'kind' => $o ? $o['order_type'] : ($rx ? 'medicine' : 'line'),
            'has_result' => rm_has_result($o),
            'given' => rm_given($rx),
            'details' => $o['details'] ?? null,
            'dosage' => $rx['dosage'] ?? null, 'frequency' => $rx['frequency'] ?? null, 'duration' => $rx['duration'] ?? null,
            'quantity' => 0 + ($rx['quantity'] ?? $l['quantity'] ?? 1),
            'price' => $l ? 0 + $l['unit_price'] : null,
            'invoice_no' => $c['invoice']['invoice_no'] ?? null,
            'paid' => 0 + ($c['invoice']['paid_amount'] ?? 0),
            'nurse_line' => rm_is_nurse_line($pdo, $c),
            'connected' => rm_connected($pdo, $c),
        ]]);
    }

    if ($method === 'GET' && $action === 'get_invoice') {
        rm_need($pdo, 'invoice', 'delete');
        $inv = rm_row($pdo, "SELECT id, invoice_no, status, paid_amount FROM invoices WHERE id = ?", [$id]);
        if (!$inv || $inv['status'] === 'cancelled') throw new RmRefused('This invoice does not exist or is already cancelled.');
        $list = [];
        foreach (rm_invoice_ctxs($pdo, $id) as $c) {
            $extra = $c['order'] ? (rm_has_result($c['order']) ? ' — the order and ITS RESULT' : ' — the order too') : ($c['rx'] ? ' — the prescribed medicine too' . (rm_given($c['rx']) > 0 ? ', what was dispensed goes back to the store' : '') : '');
            $list[] = $c['name'] . $extra;
        }
        if ((float)$inv['paid_amount'] > 0) $list[] = number_format((float)$inv['paid_amount']) . ' RWF was already paid: it is to be refunded by the cashier';
        rm_out(['success' => true, 'data' => ['name' => 'Invoice ' . $inv['invoice_no'], 'connected' => $list]]);
    }

    // Another test / exam / medicine to put in its place
    if ($method === 'GET' && $action === 'options') {
        $kind = (string)($_GET['kind'] ?? '');
        rm_need($pdo, $type, 'edit');
        $words = array_slice(array_filter(preg_split('/\s+/', trim((string)($_GET['q'] ?? '')))), 0, 6);
        $med = $kind === 'medicine';
        if (!$med && !in_array($kind, ['lab', 'radiology'], true)) throw new RmRefused('Unknown list');
        $col = $med ? 'name' : 'procedure_name'; $p = [];
        $sql = $med ? "SELECT id, name FROM items WHERE is_active = 1" : "SELECT id, procedure_name AS name FROM service_catalog WHERE is_active = 1 AND ";
        if ($kind === 'lab') { $sql .= 'speciality IN (' . implode(',', array_fill(0, count(RM_LAB_SPECIALITIES), '?')) . ')'; $p = RM_LAB_SPECIALITIES; }
        if ($kind === 'radiology') $sql .= "speciality LIKE 'imaging%'";
        foreach ($words as $w) { $sql .= " AND $col LIKE ?"; $p[] = '%' . addcslashes($w, '%_\\') . '%'; }
        $q = $pdo->prepare("$sql ORDER BY $col LIMIT 30"); $q->execute($p);
        rm_out(['success' => true, 'data' => $q->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($method === 'POST' && in_array($action, ['edit', 'delete', 'delete_invoice'], true)) {
        $reason = trim((string)($in['reason'] ?? ''));
        rm_need($pdo, $action === 'delete_invoice' ? 'invoice' : $type, $action === 'edit' ? 'edit' : 'delete');
        if (mb_strlen($reason) < 3) throw new RmRefused('Write the reason: it is kept in the history.');
        $msg = $action === 'edit' ? rm_edit($pdo, $type, $id, $in, $reason)
             : ($action === 'delete' ? rm_delete($pdo, $type, $id, $reason) : rm_delete_invoice($pdo, $id, $reason));
        rm_out(['success' => true, 'message' => $msg]);
    }
    rm_out(['success' => false, 'message' => 'Unknown action'], 404);
} catch (PDOException $e) {
    error_log('records/manage: ' . $e->getMessage());
    rm_out(['success' => false, 'message' => 'Nothing was changed: the database refused the operation.'], 500);
} catch (RuntimeException $e) {   // RmRefused, and the billing refusals (outstanding debt, closed period)
    rm_out(['success' => false, 'message' => $e->getMessage()], 409);
} catch (Throwable $e) {
    error_log('records/manage: ' . $e->getMessage());
    rm_out(['success' => false, 'message' => 'Nothing was changed: ' . $e->getMessage()], 500);
}

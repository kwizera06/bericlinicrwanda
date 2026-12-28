<?php
// handlers/procurement/procurement.php — one API for every procurement form.
// Forms live in procurement_documents (fields in `data` JSON); suppliers live in the existing `suppliers` table.
// GET  list&type=a,b[&q=][&proc_ref=][&status=][&full=1]   get&id=   award_check&proc_ref=   suppliers&q=   supplier_get&id=   items&q=   last&type=
// POST save | delete&id= | supplier_save
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/numbering.php';
require_once __DIR__ . '/../../includes/procurement_posting.php';
require_once __DIR__ . '/../../includes/upload_safe.php';
require_once __DIR__ . '/../../includes/auth.php';
if (session_status() === PHP_SESSION_NONE) session_start();

function pr_out(array $d, int $s = 200): void { http_response_code($s); echo json_encode($d); exit(); }
function pr_fail(string $m, int $s = 400): void { pr_out(['success' => false, 'message' => $m], $s); }

// reads show supplier bank details and account balances: only people with a procurement page (writes are checked in api.php too)
if (!canUsePage($pdo, 'procurement.php')) pr_fail('You do not have access to Procurement and Purchasing.', 403);

const PR_TYPES = [   // doc_type => number prefix
    'proforma' => 'PFI', 'rfq' => 'RFQ', 'eval-single' => 'EVS', 'eval-three' => 'EV3',
    'notice-provisional' => 'PRN', 'notice-final' => 'FIN', 'appeal-submission' => 'APL', 'appeal-decision' => 'APD',
    'contract' => 'CON', 'purchase-order' => 'PO', 'delivery-note' => 'DN', 'delivery-evaluation' => 'DEV',
    'grn' => 'GRN', 'invoice' => 'INV', 'payment' => 'PAY',
];
const PR_STARTERS = ['proforma', 'rfq'];            // open a new procurement file (PROC-YYYY-NNNN)
const PR_PRIOR = [                                  // data.src must point to a FINAL document of one of these types, same proc_ref
    'eval-single' => ['proforma'], 'eval-three' => ['rfq'],
    'notice-provisional' => ['eval-single', 'eval-three'], 'notice-final' => ['notice-provisional'],
    'appeal-submission' => ['notice-provisional'], 'appeal-decision' => ['appeal-submission'],
    'contract' => ['notice-final'], 'purchase-order' => ['contract', 'notice-final'],
    'delivery-note' => ['purchase-order'], 'delivery-evaluation' => ['delivery-note'], 'grn' => ['delivery-evaluation'],
    'invoice' => ['grn'], 'payment' => ['invoice'],
];
const PR_APPEAL_DAYS = 7;
const PR_SUP_DOCS = ['registration', 'rssb', 'tax_clearance', 'bank'];   // required supplier documents (PDF uploads)
const PR_UPLOAD_DIR = __DIR__ . '/../../uploads/suppliers/';
const PR_MAX_SINGLE = [10, 25, 15, 20, 10, 10, 5, 5];   // evaluation criteria maximums (each totals 100)
const PR_MAX_THREE  = [10, 25, 15, 25, 10, 5, 5, 5];
const PR_PASS_MARK  = 70;
const PR_MAX_BIDDERS = 10;

function pr_src(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare("SELECT * FROM procurement_documents WHERE id = ?"); $s->execute([$id]);
    $r = $s->fetch(); if (!$r) return null;
    $r['data'] = json_decode((string)$r['data'], true) ?: []; return $r;
}
function pr_key(array $l): string { return (int)($l['item_id'] ?? 0) ? 'i' . (int)$l['item_id'] : 'n' . mb_strtolower(trim((string)($l['item'] ?? ''))); }

function pr_docs(PDO $pdo, array $types, string $ref, string $status = ''): array {
    $in = implode(',', array_fill(0, count($types), '?'));
    $sql = "SELECT * FROM procurement_documents WHERE proc_ref = ? AND doc_type IN ($in)" . ($status ? " AND status = ?" : '');
    $s = $pdo->prepare($sql);
    $s->execute(array_merge([$ref], $types, $status ? [$status] : []));
    return array_map(function ($r) { $r['data'] = json_decode((string)$r['data'], true) ?: []; return $r; }, $s->fetchAll());
}

/** Appeal window state for an award: deadline = latest provisional notice date + 7 days; open = appeals without a final decision. */
function pr_award_check(PDO $pdo, string $ref): array {
    $prov = pr_docs($pdo, ['notice-provisional'], $ref, 'final');
    if (!$prov) return ['has_provisional' => false, 'can_issue' => false, 'message' => 'Issue the provisional notification first.'];
    $last = max(array_map(fn($d) => (string)$d['doc_date'], $prov));
    $deadline = date('Y-m-d', strtotime("$last +" . PR_APPEAL_DAYS . ' days'));
    $decided = [];
    foreach (pr_docs($pdo, ['appeal-decision'], $ref, 'final') as $d) $decided[(string)($d['data']['appeal_ref'] ?? '')] = 1;
    $open = array_values(array_filter(array_map(fn($d) => $d['doc_no'], pr_docs($pdo, ['appeal-submission'], $ref, 'final')), fn($no) => !isset($decided[$no])));
    $expired = date('Y-m-d') > $deadline;   // the appeal period includes its last day
    $msg = !$expired ? "The appeal period runs until $deadline." : ($open ? 'Open appeals must be decided first: ' . implode(', ', $open) . '.' : '');
    return ['has_provisional' => true, 'deadline' => $deadline, 'period_over' => $expired, 'open_appeals' => $open,
            'can_issue' => $expired && !$open, 'message' => $msg];
}

/** Recompute evaluation totals / decision on the server so a tampered request cannot change the outcome. */
function pr_normalize_eval(string $type, array $d): array {
    $clamp = fn($v, $max) => max(0, min($max, round((float)$v, 2)));
    if ($type === 'eval-single') {
        $sc = []; foreach (PR_MAX_SINGLE as $i => $max) $sc[] = $clamp($d['scores'][$i] ?? 0, $max);
        $d['scores'] = $sc; $d['total'] = array_sum($sc);
        $d['decision'] = $d['total'] >= PR_PASS_MARK ? 'Successful' : 'Unsuccessful';
    } else {   // two to ten bidders: scores[bidder][criterion]
        $d['bidders'] = array_slice(array_values(array_filter($d['bidders'] ?? [], 'is_array')), 0, PR_MAX_BIDDERS);
        $tot = []; $sc = [];
        foreach ($d['bidders'] as $b => $_) {
            $tot[$b] = 0; $sc[$b] = [];
            foreach (PR_MAX_THREE as $c => $max) { $sc[$b][$c] = $clamp($d['scores'][$b][$c] ?? 0, $max); $tot[$b] += $sc[$b][$c]; }
        }
        $d['scores'] = $sc; $d['totals'] = $tot;
        $best = null; $tie = false;
        foreach ($tot as $b => $t) {
            $ok = !empty($d['bidders'][$b]['eligible']) && trim((string)($d['bidders'][$b]['name'] ?? '')) !== '';
            if (!$ok) continue;
            if ($best === null || $t > $tot[$best]) { $best = $b; $tie = false; } elseif ($t == $tot[$best]) $tie = true;
        }
        $d['winner'] = ($best !== null && !$tie) ? $best : null; $d['tie'] = $tie;
    }
    return $d;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? 'list';
$uid = (int)($_SESSION['user_id'] ?? 0);

try {
    if ($method === 'GET' && $action === 'list') {
        $types = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['type'] ?? '')))));
        $w = ['1=1']; $p = [];
        if ($types) { $w[] = 'doc_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; $p = array_merge($p, $types); }
        if (($ref = trim((string)($_GET['proc_ref'] ?? ''))) !== '') { $w[] = 'proc_ref = ?'; $p[] = $ref; }
        if (in_array($_GET['status'] ?? '', ['draft', 'final', 'cancelled'], true)) { $w[] = 'status = ?'; $p[] = $_GET['status']; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') {
            $w[] = '(doc_no LIKE ? OR proc_ref LIKE ? OR supplier_name LIKE ? OR title LIKE ?)';
            array_push($p, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $full = !empty($_GET['full']);
        $s = $pdo->prepare("SELECT id, doc_type, doc_no, proc_ref, supplier_id, supplier_name, title, amount, status, doc_date, created_at" . ($full ? ', data' : '') .
                           " FROM procurement_documents WHERE " . implode(' AND ', $w) . " ORDER BY id DESC LIMIT 200");
        $s->execute($p);
        $rows = $s->fetchAll();
        if ($full) foreach ($rows as &$r) $r['data'] = json_decode((string)$r['data'], true) ?: new stdClass();
        pr_out(['success' => true, 'data' => $rows]);
    }

    if ($method === 'GET' && $action === 'get') {
        $s = $pdo->prepare("SELECT * FROM procurement_documents WHERE id = ?");
        $s->execute([(int)($_GET['id'] ?? 0)]);
        $r = $s->fetch();
        if (!$r) pr_fail('Document not found', 404);
        $r['data'] = json_decode((string)$r['data'], true) ?: new stdClass();
        pr_out(['success' => true, 'data' => $r]);
    }

    if ($method === 'GET' && $action === 'last') {   // most recent document of a type: lets the next one reuse its committee
        $s = $pdo->prepare("SELECT data FROM procurement_documents WHERE doc_type = ? ORDER BY id DESC LIMIT 1");
        $s->execute([(string)($_GET['type'] ?? '')]);
        pr_out(['success' => true, 'data' => json_decode((string)$s->fetchColumn(), true) ?: new stdClass()]);
    }

    if ($method === 'GET' && $action === 'award_check') {
        pr_out(['success' => true, 'data' => pr_award_check($pdo, trim((string)($_GET['proc_ref'] ?? '')))]);
    }

    if ($method === 'GET' && $action === 'suppliers') {
        $q = trim((string)($_GET['q'] ?? ''));
        $s = $pdo->prepare("SELECT id, supplier_code, company_name, supplier_type, category, tax_id, registration_no, address, contact_person, phone, email, status, documents
                            FROM suppliers WHERE is_active = 1 AND (company_name LIKE ? OR supplier_code LIKE ? OR tax_id LIKE ?) ORDER BY company_name LIMIT " . min(500, max(1, (int)($_GET['limit'] ?? 20))));
        $s->execute(["%$q%", "%$q%", "%$q%"]);
        pr_out(['success' => true, 'data' => $s->fetchAll()]);
    }

    if ($method === 'GET' && $action === 'supplier_get') {
        $s = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
        $s->execute([(int)($_GET['id'] ?? 0)]);
        $r = $s->fetch();
        if (!$r) pr_fail('Supplier not found', 404);
        pr_out(['success' => true, 'data' => $r]);
    }

    if ($method === 'GET' && $action === 'items') {
        $q = trim((string)($_GET['q'] ?? ''));
        $s = $pdo->prepare("SELECT i.id, i.item_code, i.name, u.name AS uom, i.unit_price FROM items i LEFT JOIN item_uoms u ON u.id = i.uom_id
                            WHERE i.is_active = 1 AND (i.name LIKE ? OR i.item_code LIKE ? OR i.generic_name LIKE ?) ORDER BY i.name LIMIT 15");
        $s->execute(["%$q%", "%$q%", "%$q%"]);
        pr_out(['success' => true, 'data' => $s->fetchAll()]);
    }

    if ($method === 'GET' && $action === 'supplier_doc_file') {   // PDFs are served here, never by a direct link into uploads/
        $doc = (string)($_GET['doc'] ?? ''); $sid = (int)($_GET['supplier_id'] ?? 0);
        $q = $pdo->prepare("SELECT documents FROM suppliers WHERE id = ?"); $q->execute([$sid]);
        $file = (json_decode((string)$q->fetchColumn(), true) ?: [])[$doc]['file'] ?? '';
        $path = PR_UPLOAD_DIR . $sid . '/' . basename($file);
        if (!in_array($doc, PR_SUP_DOCS, true) || $file === '' || !is_file($path)) pr_fail('Document not found', 404);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="' . $doc . '.pdf"'); header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($path)); readfile($path); exit();
    }

    if ($method === 'POST' && ($action === 'supplier_doc_upload' || $action === 'supplier_doc_remove')) {
        $sid = (int)($_POST['supplier_id'] ?? $_GET['supplier_id'] ?? 0); $doc = (string)($_POST['doc'] ?? $_GET['doc'] ?? '');
        if (!in_array($doc, PR_SUP_DOCS, true)) pr_fail('Unknown document');
        $q = $pdo->prepare("SELECT documents FROM suppliers WHERE id = ? FOR UPDATE");
        $pdo->beginTransaction();
        $q->execute([$sid]);
        $raw = $q->fetchColumn();
        if ($raw === false) { $pdo->rollBack(); pr_fail('Supplier not found', 404); }
        $docs = json_decode((string)$raw, true) ?: [];
        $prev = $docs[$doc]['file'] ?? '';
        $dir = PR_UPLOAD_DIR . $sid . '/';
        if ($action === 'supplier_doc_remove') {
            $docs[$doc] = ['ok' => 0, 'expiry' => $docs[$doc]['expiry'] ?? ''];
        } else {
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) { $pdo->rollBack(); pr_fail('Choose a PDF file to upload.'); }
            if ($f['size'] > 10 * 1024 * 1024) { $pdo->rollBack(); pr_fail('The PDF is larger than 10 MB.'); }
            if (upload_ext_from_mime($f['tmp_name']) !== 'pdf') { $pdo->rollBack(); pr_fail('Only PDF files are accepted.'); }
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { $pdo->rollBack(); pr_fail('Cannot create the supplier upload folder.', 500); }
            if (!is_file(PR_UPLOAD_DIR . '.htaccess')) @file_put_contents(PR_UPLOAD_DIR . '.htaccess', "Require all denied\n");   // files are served by this handler only
            $name = $doc . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
            if (!move_uploaded_file($f['tmp_name'], $dir . $name)) { $pdo->rollBack(); pr_fail('Could not save the file.', 500); }
            $exp = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['expiry'] ?? '')) ? $_POST['expiry'] : ($docs[$doc]['expiry'] ?? '');
            $docs[$doc] = ['ok' => 1, 'expiry' => $exp, 'file' => $name, 'name' => mb_substr(basename((string)$f['name']), 0, 120), 'uploaded_at' => date('Y-m-d H:i:s')];
        }
        $pdo->prepare("UPDATE suppliers SET documents = ? WHERE id = ?")->execute([json_encode($docs), $sid]);
        $pdo->commit();
        if ($prev !== '' && ($docs[$doc]['file'] ?? '') !== $prev) @unlink($dir . basename($prev));
        pr_out(['success' => true, 'data' => $docs[$doc]]);
    }

    if ($method === 'POST' && $action === 'supplier_save') {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) pr_fail('Invalid request');
        $name = trim((string)($in['company_name'] ?? ''));
        if ($name === '') pr_fail('Supplier name is required');
        $types = ['Individual', 'Company', 'NGO', 'Cooperative', 'Other'];
        $cats = ['Manufacturer', 'Distributor', 'Wholesaler', 'Retailer', 'Service Provider', 'Other'];
        $status = in_array($in['status'] ?? 'active', ['active', 'inactive', 'suspended', 'blacklisted'], true) ? $in['status'] : 'active';
        $str = fn($k, $n) => ($v = trim((string)($in[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $n);
        $id = (int)($in['id'] ?? 0);
        $tin = $str('tax_id', 50);
        $dup = $pdo->prepare("SELECT company_name FROM suppliers WHERE id <> ? AND (LOWER(company_name) = LOWER(?)" . ($tin ? " OR tax_id = ?" : '') . ") LIMIT 1");
        $dup->execute($tin ? [$id, $name, $tin] : [$id, $name]);
        if ($d = $dup->fetchColumn()) pr_fail("A supplier with the same name or TIN already exists: $d", 409);
        $old = [];
        if ($id) { $o = $pdo->prepare("SELECT documents FROM suppliers WHERE id = ?"); $o->execute([$id]); $old = json_decode((string)$o->fetchColumn(), true) ?: []; }
        $docs = [];   // `ok` and the file belong to the upload action; here only the expiry date is taken from the form
        foreach (PR_SUP_DOCS as $k) {
            $exp = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['documents'][$k]['expiry'] ?? '')) ? $in['documents'][$k]['expiry'] : '';
            $docs[$k] = array_merge(['ok' => 0], $old[$k] ?? [], ['expiry' => $exp]);
        }
        $vals = [$name, in_array($in['supplier_type'] ?? '', $types, true) ? $in['supplier_type'] : null, $tin, $str('registration_no', 50),
                 $str('address', 500), $str('contact_person', 100), $str('phone', 30), $str('email', 100), $str('website', 100),
                 in_array($in['category'] ?? '', $cats, true) ? $in['category'] : null, $str('products_services', 2000), $str('payment_terms', 50),
                 $str('bank_name', 100), $str('bank_account', 60), json_encode($docs), $status, $str('status_reason', 255)];
        if ($id) {
            $pdo->prepare("UPDATE suppliers SET company_name=?, supplier_type=?, tax_id=?, registration_no=?, address=?, contact_person=?, phone=?, email=?, website=?,
                           category=?, products_services=?, payment_terms=?, bank_name=?, bank_account=?, documents=?, status=?, status_reason=?,
                           status_changed_at = IF(status <> ?, NOW(), status_changed_at), status_changed_by = IF(status <> ?, ?, status_changed_by) WHERE id=?")
                ->execute(array_merge($vals, [$status, $status, $uid ?: null, $id]));
            pr_out(['success' => true, 'data' => ['id' => $id]]);
        }
        $code = next_doc_no($pdo, 'suppliers', 'supplier_code', 'SUP-' . date('Y') . '-');
        $pdo->prepare("INSERT INTO suppliers (supplier_code, company_name, supplier_type, tax_id, registration_no, address, contact_person, phone, email, website,
                       category, products_services, payment_terms, bank_name, bank_account, documents, status, status_reason, created_by)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute(array_merge([$code], $vals, [$uid ?: null]));
        pr_out(['success' => true, 'data' => ['id' => (int)$pdo->lastInsertId(), 'supplier_code' => $code]]);
    }

    if ($method === 'GET' && $action === 'next_no') {   // the number the next save will get, shown on the form before saving
        $t = (string)($_GET['type'] ?? '');
        if ($t === 'supplier') pr_out(['success' => true, 'data' => ['doc_no' => next_doc_no($pdo, 'suppliers', 'supplier_code', 'SUP-' . date('Y') . '-')]]);
        if (!isset(PR_TYPES[$t])) pr_fail('Unknown document type');
        pr_out(['success' => true, 'data' => ['doc_no' => next_doc_no($pdo, 'procurement_documents', 'doc_no', PR_TYPES[$t] . '-' . date('Y') . '-'),
            'proc_ref' => in_array($t, PR_STARTERS, true) ? next_doc_no($pdo, 'procurement_documents', 'proc_ref', 'PROC-' . date('Y') . '-') : '']]);
    }

    if ($method === 'GET' && $action === 'stores') {
        pr_out(['success' => true, 'data' => $pdo->query("SELECT id, name FROM stores WHERE is_active = 1 ORDER BY name")->fetchAll()]);
    }

    if ($method === 'GET' && $action === 'cash_accounts') {
        $rows = fin_cash_accounts($pdo);
        $b = $pdo->prepare("SELECT COALESCE(SUM(debit - credit), 0) FROM journal_entry_lines WHERE account_id = ?");
        foreach ($rows as &$r) { $b->execute([$r['id']]); $r['balance'] = round((float)$b->fetchColumn(), 2); }
        pr_out(['success' => true, 'data' => $rows]);
    }

    if ($method === 'POST' && $action === 'save') {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) pr_fail('Invalid request');
        $type = (string)($in['doc_type'] ?? '');
        if (!isset(PR_TYPES[$type])) pr_fail('Unknown document type');
        $status = in_array($in['status'] ?? 'draft', ['draft', 'final', 'cancelled'], true) ? $in['status'] : 'draft';
        $final = $status === 'final';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['doc_date'] ?? '')) ? $in['doc_date'] : date('Y-m-d');
        $ref = trim((string)($in['proc_ref'] ?? ''));
        $data = is_array($in['data'] ?? null) ? $in['data'] : [];
        $id = (int)($in['id'] ?? 0);
        $amount = (float)($in['amount'] ?? 0);
        $supplierId = ($in['supplier_id'] ?? null) ? (int)$in['supplier_id'] : null;
        $supplierName = trim((string)($in['supplier_name'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));

        // every item line must be an item that exists in the system (inventory), never free text
        $itemIds = [];
        foreach (['items', 'lines'] as $k) foreach ($data[$k] ?? [] as $r) {
            if (trim((string)($r['item'] ?? '')) === '') continue;
            if (!(int)($r['item_id'] ?? 0)) pr_fail('Select “' . $r['item'] . '” from the items in the system (inventory list).');
            $itemIds[(int)$r['item_id']] = 1;
        }
        if ($itemIds) {
            $c = $pdo->query("SELECT COUNT(*) FROM items WHERE id IN (" . implode(',', array_keys($itemIds)) . ")")->fetchColumn();
            if ((int)$c !== count($itemIds)) pr_fail('An item on this document no longer exists in the system.');
        }

        // the earlier document of the chain must exist, be finalized and belong to the same procurement
        $src = null;
        if (isset(PR_PRIOR[$type])) {
            $src = pr_src($pdo, (int)($data['src'] ?? 0));
            if (!$src || $src['status'] !== 'final' || !in_array($src['doc_type'], PR_PRIOR[$type], true) || $src['proc_ref'] !== $ref || $ref === '')
                pr_fail('Choose the finalized earlier document first (' . implode(' / ', PR_PRIOR[$type]) . ').');
            if ($type === 'notice-final' && ($src['data']['outcome'] ?? '') !== 'successful') pr_fail('The final notification goes to the successful bidder only.');
            if (!in_array($type, ['eval-single', 'eval-three', 'notice-provisional', 'notice-final'], true)) {   // later stages inherit supplier and title
                $supplierId = $src['supplier_id'] ? (int)$src['supplier_id'] : $supplierId; $supplierName = $src['supplier_name'] ?: $supplierName; $title = $title ?: $src['title'];
            }
        }
        $me = $id;
        $sum = fn(array $rows, string $k) => array_sum(array_map(fn($r) => (float)($r[$k] ?? 0), $rows));
        $slugs = $_SESSION['user_data']['role_slugs'] ?? [];

        switch ($type) {
            case 'eval-single': case 'eval-three':
                $data = pr_normalize_eval($type, $data);
                if ($final && $type === 'eval-three') {
                    $names = array_map(fn($b) => mb_strtolower(trim((string)($b['name'] ?? ''))), $data['bidders']);
                    if (count($names) < 2 || in_array('', $names, true)) pr_fail('A multiple-bidder evaluation needs at least two bidders, each with a name.');
                    if (count(array_unique($names)) !== count($names)) pr_fail('The same bidder is listed twice.');
                }
                if ($final && $type === 'eval-three' && $data['winner'] === null)
                    pr_fail($data['tie'] ? 'The top eligible bidders have the same score: the committee must break the tie before finalizing' : 'No eligible bidder: tick "Eligible" for at least one bidder');
                break;
            case 'notice-final':
                if ($final) { $chk = pr_award_check($pdo, $ref); if (!$chk['can_issue']) pr_fail('The final notification is locked. ' . $chk['message'], 409); }
                break;
            case 'appeal-submission':
                if (($src['data']['outcome'] ?? '') !== 'unsuccessful') pr_fail('An appeal is made against the provisional notification sent to an unsuccessful bidder.');
                if ($final) {
                    $chk = pr_award_check($pdo, $ref);
                    if (pr_docs($pdo, ['notice-final'], $ref, 'final')) pr_fail('The final award was already issued: the appeal period is closed.', 409);
                    if ($date > $chk['deadline']) pr_fail('The appeal period ended on ' . $chk['deadline'] . '.', 409);
                }
                break;
            case 'appeal-decision':
                $data['appeal_ref'] = $src['doc_no'];
                if ($final) foreach (pr_docs($pdo, ['appeal-decision'], $ref, 'final') as $d0) if (($d0['data']['appeal_ref'] ?? '') === $src['doc_no'] && (int)$d0['id'] !== $me) pr_fail('This appeal already has a final decision.', 409);
                break;
            case 'contract':
                $award = (float)$pdo->query("SELECT amount FROM procurement_documents WHERE id = " . (int)$src['id'])->fetchColumn();
                if ($final && $award > 0 && $amount > $award + 1) pr_fail('The contract value (' . number_format($amount, 2) . ') cannot exceed the final award amount (' . number_format($award, 2) . ').');
                break;
            case 'purchase-order':
                if ($final && (float)$src['amount'] > 0) {
                    $others = 0.0; foreach (pr_docs($pdo, ['purchase-order'], $ref, 'final') as $o) if ((int)$o['id'] !== $me) $others += (float)$o['amount'];
                    if ($others + $amount > (float)$src['amount'] + 1) pr_fail('Purchase orders for this procurement would exceed ' . number_format((float)$src['amount'], 2) . ' (' . $src['doc_type'] . ' ' . $src['doc_no'] . ').');
                }
                break;
            case 'delivery-evaluation':
                if ($final) foreach ($data['lines'] ?? [] as $l) {
                    if ((float)($l['accepted'] ?? 0) < 0 || (float)($l['rejected'] ?? 0) < 0 || abs((float)($l['accepted'] ?? 0) + (float)($l['rejected'] ?? 0) - (float)($l['delivered'] ?? 0)) > 0.001)
                        pr_fail('For “' . ($l['item'] ?? 'item') . '”, accepted + rejected must equal the delivered quantity.');
                    if ((float)($l['accepted'] ?? 0) > 0 && !(int)($l['item_id'] ?? 0)) pr_fail('Pick “' . ($l['item'] ?? 'the item') . '” from the inventory list so the accepted goods can enter stock.');
                }
                break;
            case 'grn':
                $data['lines'] = $src['data']['lines'] ?? []; $data['delivery_note_no'] = $src['data']['delivery_note_no'] ?? '';   // the GRN is exactly what the inspection accepted
                $amount = array_sum(array_map(fn($l) => (float)($l['accepted'] ?? 0) * (float)($l['price'] ?? 0), $data['lines']));
                $data['partial'] = (bool)array_filter($data['lines'], fn($l) => (float)($l['accepted'] ?? 0) + 0.0001 < (float)($l['ordered'] ?? 0));
                if ($final) {
                    foreach (pr_docs($pdo, ['grn'], $ref, 'final') as $g0) if ((int)($g0['data']['src'] ?? 0) === (int)$src['id'] && (int)$g0['id'] !== $me) pr_fail('A GRN was already issued for this inspection.', 409);
                    $got = []; foreach (pr_docs($pdo, ['grn'], $ref, 'final') as $g0) foreach ($g0['data']['lines'] ?? [] as $l) $got[pr_key($l)] = ($got[pr_key($l)] ?? 0) + (float)$l['accepted'];
                    foreach ($data['lines'] as $l) if (($got[pr_key($l)] ?? 0) + (float)$l['accepted'] > (float)$l['ordered'] + 0.001) pr_fail('Accepted quantity of “' . $l['item'] . '” would exceed what was ordered.');
                }
                break;
            case 'invoice':
                if ($final) {
                    if (!array_intersect($slugs, ['admin', 'accountant', 'procurement', 'procurement_officer'])) pr_fail('Only administrators, accountants and procurement officers can record a supplier invoice.', 403);
                    if (trim((string)($data['invoice_number'] ?? '')) === '') pr_fail('Enter the supplier’s invoice number.');
                    if (abs($amount - (float)$src['amount']) > 1) pr_fail('Invoice does not match the goods received: invoice ' . number_format($amount, 2) . ', accepted on GRN ' . number_format((float)$src['amount'], 2) . '.');
                    foreach (pr_docs($pdo, ['invoice'], $ref, 'final') as $i0) if ((int)($i0['data']['src'] ?? 0) === (int)$src['id'] && (int)$i0['id'] !== $me) pr_fail('This GRN is already invoiced.', 409);
                }
                break;
            case 'payment':
                if ($final) {
                    $paid = 0.0; foreach (pr_docs($pdo, ['payment'], $ref, 'final') as $p0) if ((int)($p0['data']['src'] ?? 0) === (int)$src['id'] && (int)$p0['id'] !== $me) $paid += (float)$p0['amount'];
                    if ($amount <= 0 || $paid + $amount > (float)$src['amount'] + 0.005) pr_fail('Payment exceeds the invoice balance (' . number_format((float)$src['amount'] - $paid, 2) . ').');
                }
                break;
        }

        $cols = [$ref, $supplierId, $supplierName, $title, $amount, $status, $date, json_encode($data, JSON_UNESCAPED_UNICODE)];
        $pdo->beginTransaction();
        try {
            if ($id) {
                $cur = $pdo->prepare("SELECT status, doc_type, doc_no FROM procurement_documents WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $row = $cur->fetch();
                if (!$row || $row['doc_type'] !== $type) throw new PrError('Document not found');
                if ($row['status'] === 'final') throw new PrError('A finalized document cannot be edited');
                $pdo->prepare("UPDATE procurement_documents SET proc_ref=?, supplier_id=?, supplier_name=?, title=?, amount=?, status=?, doc_date=?, data=? WHERE id=?")->execute(array_merge($cols, [$id]));
                $docNo = $row['doc_no'];
            } else {
                if ($ref === '' && in_array($type, PR_STARTERS, true)) $cols[0] = $ref = next_doc_no($pdo, 'procurement_documents', 'proc_ref', 'PROC-' . date('Y') . '-');
                $docNo = next_doc_no($pdo, 'procurement_documents', 'doc_no', PR_TYPES[$type] . '-' . date('Y') . '-');
                $pdo->prepare("INSERT INTO procurement_documents (doc_type, doc_no, proc_ref, supplier_id, supplier_name, title, amount, status, doc_date, data, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute(array_merge([$type, $docNo], $cols, [$uid ?: null]));
                $id = (int)$pdo->lastInsertId();
            }
            if ($final) {   // stock and ledger side effects happen in the same transaction as the finalization
                $doc = ['id' => $id, 'doc_no' => $docNo, 'proc_ref' => $ref, 'supplier_id' => $supplierId, 'supplier_name' => $supplierName, 'amount' => $amount, 'doc_date' => $date];
                if ($type === 'grn') pr_post_grn($pdo, $doc, $data, $uid ?: null);
                if ($type === 'invoice') pr_post_invoice($pdo, $doc, $data, $src, $uid ?: null);
                if ($type === 'payment') pr_post_payment($pdo, $doc, $data, $uid ?: null);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        pr_out(['success' => true, 'data' => ['id' => $id, 'doc_no' => $docNo, 'proc_ref' => $ref, 'data' => $data, 'amount' => $amount]]);
    }

    if ($method === 'POST' && $action === 'supplier_delete') {   // only a supplier nothing refers to; otherwise set it inactive instead
        $sid = (int)($_GET['id'] ?? 0);
        $used = 0;
        foreach (['procurement_documents', 'goods_receiving_notes', 'purchase_orders', 'supplier_invoices', 'finance_supplier_payments'] as $t)
            { $q = $pdo->prepare("SELECT COUNT(*) FROM $t WHERE supplier_id = ?"); $q->execute([$sid]); $used += (int)$q->fetchColumn(); }
        if ($used) pr_fail('This supplier is used by procurement or finance records and cannot be deleted. Set its status to inactive instead.', 409);
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM chart_of_accounts WHERE linked_supplier_id = ? AND id NOT IN (SELECT account_id FROM journal_entry_lines)")->execute([$sid]);
        $s = $pdo->prepare("DELETE FROM suppliers WHERE id = ?"); $s->execute([$sid]);
        if (!$s->rowCount()) { $pdo->rollBack(); pr_fail('Supplier not found', 404); }
        $pdo->commit();
        $dir = PR_UPLOAD_DIR . $sid;
        if (is_dir($dir)) { foreach (glob("$dir/*") ?: [] as $f) @unlink($f); @rmdir($dir); }
        pr_out(['success' => true]);
    }

    if ($method === 'POST' && $action === 'delete') {
        $s = $pdo->prepare("DELETE FROM procurement_documents WHERE id = ? AND status = 'draft'");
        $s->execute([(int)($_GET['id'] ?? 0)]);
        if (!$s->rowCount()) pr_fail('Only draft documents can be deleted', 409);
        pr_out(['success' => true]);
    }

    pr_fail('Unknown action');
} catch (PrError $e) {
    pr_fail($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('procurement: ' . $e->getMessage());
    pr_fail('Server error', 500);
}

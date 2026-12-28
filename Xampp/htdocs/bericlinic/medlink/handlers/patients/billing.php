<?php
// handlers/patients/billing.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/billing-calc.php';
require_once __DIR__ . '/../../includes/visit-routing.php';
require_once __DIR__ . '/../../includes/tariff.php';
require_once __DIR__ . '/../../includes/finance_posting.php';

if (!function_exists('jsonResponse')) {
    function jsonResponse($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
}
if (!function_exists('success')) {
    function success($d=null,$m='Success',$s=200){jsonResponse(['success'=>true,'message'=>$m,'data'=>$d],$s);}
}
if (!function_exists('error')) {
    function error($m,$s=400){jsonResponse(['success'=>false,'message'=>$m],$s);}
}


function ensureInvoiceEditLogsTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_edit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            invoice_id INT NOT NULL,
            user_id INT NULL,
            user_name VARCHAR(150) NULL,
            action_type VARCHAR(50) NOT NULL DEFAULT 'edit',
            edit_summary TEXT NULL,
            old_values LONGTEXT NULL,
            new_values LONGTEXT NULL,
            edit_reason TEXT NULL,
            ip_address VARCHAR(50) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_invoice_id (invoice_id),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Clean up fractional amounts in invoices and payment_records (RWF has no cents)
        $pdo->exec("
            UPDATE invoices 
            SET balance = ROUND(balance, 0),
                paid_amount = ROUND(paid_amount, 0),
                total = ROUND(total, 0),
                subtotal = ROUND(subtotal, 0)
            WHERE balance != ROUND(balance, 0) 
               OR paid_amount != ROUND(paid_amount, 0) 
               OR total != ROUND(total, 0)
        ");
        $pdo->exec("
            UPDATE invoices
            SET balance = 0, status = 'paid'
            WHERE balance > 0 AND balance <= 1.05 AND paid_amount > 0 AND status IN ('issued','partial','draft')
        ");
        $pdo->exec("
            UPDATE invoices
            SET balance = 0
            WHERE status = 'paid' AND balance != 0 AND rate_due = 0   -- rate_due: owed on a paid bill after a rate change
        ");
        $pdo->exec("
            UPDATE payment_records
            SET amount_paid = ROUND(amount_paid, 0)
            WHERE amount_paid != ROUND(amount_paid, 0)
        ");
        $done = true;
    } catch(Exception $e) {}
}

ensureOrderInvoiceLink($pdo);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
if (empty($action) && in_array($method, ['POST', 'PUT', 'PATCH'])) {
    $rawInputJson = @json_decode(file_get_contents('php://input'), true);
    if (!empty($rawInputJson['action'])) {
        $action = $rawInputJson['action'];
    }
}
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

try {

// ===== Approvals (approvals.php): bills not paid yet; reception lets the service go ahead, paid later =====
if ($action === 'approvals' || $action === 'approve') {
    if (!canUsePage($pdo, 'approvals.php')) error('Only reception can approve services', 403);
    if ($method === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?? [];
        $note = trim($in['note'] ?? '');
        $ids = array_map('intval', (array)($in['invoice_ids'] ?? []));
        if (mb_strlen($note) < 3) error('Write why the patient may pay later', 422);
        if (!$ids) error('No bill selected', 422);
        $st = $pdo->prepare("UPDATE invoices SET approved_by = ?, approved_at = NOW(), approval_note = ?
                             WHERE id = ? AND balance > 0 AND approved_at IS NULL AND status <> 'cancelled'");
        $n = 0;
        foreach ($ids as $invId) { $st->execute([$_SESSION['user_id'] ?? null, $note, $invId]); $n += $st->rowCount(); }
        success(['approved' => $n], "$n bill(s) approved — the patient pays later");
    }
    // pending = still to pay on an open visit (approved "pay later" ones stay until paid);
    // approved = settled today, after a pay-later approval or paid straight away
    $where = ($_GET['show'] ?? '') === 'approved'
        ? "i.balance <= 0 AND (i.approved_at >= CURDATE() OR EXISTS (SELECT 1 FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status = 'completed' AND pr.payment_date >= CURDATE()))"
        : "i.balance > 0 AND v.status IN ('open','in_progress') AND NOT EXISTS (SELECT 1 FROM patient_debts pd WHERE pd.invoice_id = i.id AND pd.status = 'outstanding')";
    ensurePatientDebtsTable($pdo);
    success($pdo->query("SELECT i.id, i.invoice_no, i.total, i.balance, i.paid_amount, i.insurance_id, i.created_at, i.approved_at, i.approval_note,
            v.id AS visit_id, v.visit_no, v.tariff_category, v.payment_type, p.id AS patient_id, p.patient_no,
            CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
            (SELECT GROUP_CONCAT(DISTINCT ii.category) FROM invoice_items ii WHERE ii.invoice_id = i.id) AS categories,
            (SELECT GROUP_CONCAT(ii.description SEPARATOR ' · ') FROM invoice_items ii WHERE ii.invoice_id = i.id) AS items,
            TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS approved_by_name
        FROM invoices i JOIN visits v ON v.id = i.visit_id JOIN patients p ON p.id = i.patient_id
        LEFT JOIN users u ON u.id = i.approved_by
        WHERE i.status <> 'cancelled' AND $where ORDER BY i.approved_at IS NOT NULL, i.created_at LIMIT 500")->fetchAll());
}

// POST action=approval_clear {invoice_id, note}: reception clears an unpaid (test) request = cancels the bill (kept on record, journal reversed)
if ($method === 'POST' && $action === 'approval_clear') {
    if (!canUsePage($pdo, 'approvals.php')) error('Only reception can clear requests', 403);
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $invId = (int)($in['invoice_id'] ?? 0);
    $note = trim($in['note'] ?? '');
    if (!$invId) error('No bill selected', 422);
    if (mb_strlen($note) < 3) error('Write why the request is cleared', 422);
    $q = $pdo->prepare("SELECT i.invoice_no, i.paid_amount, i.status FROM invoices i WHERE i.id = ?");
    $q->execute([$invId]);
    $inv = $q->fetch();
    if (!$inv) error('Bill not found', 404);
    if ($inv['status'] === 'cancelled') error('Already cleared', 409);
    if (round((float)$inv['paid_amount']) > 0) error('This bill already has a payment, so it cannot be cleared here', 409);
    ensureInvoiceEditLogsTable($pdo); // DDL: before the transaction
    $pdo->beginTransaction();
    try {
        cancelInvoice($pdo, $invId, 'Request cleared: ' . $note);
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        error($e->getMessage(), 409);
    }
    $uid = $_SESSION['user_id'] ?? null;
    $uName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? '')) ?: ('User #' . $uid);
    $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
        ->execute([$invId, $uid, $uName, 'cancel', "Cleared request {$inv['invoice_no']}", $note, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    $pdo->commit();
    success(null, 'Request cleared');
}

// ===== Dashboard: today's revenue summary =====
if ($method === 'GET' && $action === 'today_summary') {
    $dateFrom = $_GET['date_from'] ?? date('Y-m-d');
    $dateTo   = $_GET['date_to']   ?? date('Y-m-d');
    // Billed = invoices of visits in range; outstanding = what patients still owe (invoices.balance: copay + top-ups − settled)
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(i.total), 0) AS total_amount,
            COALESCE(SUM(i.balance), 0) AS total_outstanding,
            COUNT(*) AS invoice_count
        FROM invoices i
        JOIN visits v ON v.id = i.visit_id
        WHERE v.visit_date BETWEEN ? AND ? AND i.status != 'cancelled'
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $row = $stmt->fetch();
    // Collected = cash actually received in the range (by payment date), whichever visit it was for
    $paid = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM payment_records WHERE status = 'completed' AND payment_date BETWEEN ? AND ?");
    $paid->execute([$dateFrom, $dateTo]);
    success([
        'total_revenue' => $row['total_amount'],
        'total_paid' => $paid->fetchColumn(),
        'total_outstanding' => $row['total_outstanding'],
        'invoice_count' => $row['invoice_count']
    ]);
}


// ===== Outstanding debts (balances transferred to Finance) =====
if ($method === 'GET' && $action === 'debts') {
    ensurePatientDebtsTable($pdo);
    $status = $_GET['status'] ?? 'outstanding';
    $stmt = $pdo->prepare("
        SELECT d.*, la.account_name AS loss_account_name, i.invoice_no, i.balance AS invoice_balance, i.status AS invoice_status, v.visit_no,
               p.patient_no, TRIM(CONCAT(p.first_name,' ',p.last_name)) AS patient_name, p.phone,
               TRIM(CONCAT(COALESCE(ut.first_name,''),' ',COALESCE(ut.last_name,''))) AS transferred_by_name,
               TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))) AS resolved_by_name
        FROM patient_debts d
        JOIN invoices i ON i.id = d.invoice_id
        JOIN patients p ON p.id = d.patient_id
        LEFT JOIN visits v ON v.id = i.visit_id
        LEFT JOIN users ut ON ut.id = d.transferred_by
        LEFT JOIN users ur ON ur.id = d.resolved_by
        LEFT JOIN chart_of_accounts la ON la.id = d.loss_account_id
        WHERE (? = 'all' OR d.status = ?)
        ORDER BY d.transferred_at DESC LIMIT 500");
    $stmt->execute([$status, $status]);
    success(['debts' => $stmt->fetchAll(), 'can_resolve' => isFinanceUser($pdo)]);
}

// Finance clears (payment received) or writes off (loss) a debt. Accountant/admin only, reason required for write-off.
if ($method === 'POST' && $action === 'debt_resolve') {
    if (!isFinanceUser($pdo)) error('Only Finance personnel (accountant) or administrators can clear or write off debts.', 403);
    ensurePatientDebtsTable($pdo);
    $input      = json_decode(file_get_contents('php://input'), true) ?? [];
    $debtId     = (int)($input['debt_id'] ?? 0);
    $resolution = $input['resolution'] ?? '';
    $accountId  = (int)($input['account_id'] ?? 0); // cash/bank when cleared, expense when written off
    $note       = trim($input['note'] ?? '');
    $payMethod  = ['bank' => 'bank_transfer', 'mtn_momo' => 'mobile_money'][$input['payment_method'] ?? 'cash'] ?? ($input['payment_method'] ?? 'cash');
    if (!in_array($payMethod, ['cash','card','bank_transfer','check','mobile_money'], true)) $payMethod = 'cash';
    if (!in_array($resolution, ['cleared', 'written_off'], true)) error('resolution must be cleared or written_off', 422);
    if (!$accountId) error('Select an account', 422);
    if ($resolution === 'written_off' && strlen($note) < 5) error('A reason is required to write off a debt', 422);

    $d = $pdo->prepare("SELECT d.*, i.invoice_no FROM patient_debts d JOIN invoices i ON i.id = d.invoice_id WHERE d.id = ?");
    $d->execute([$debtId]);
    $debt = $d->fetch();
    if (!$debt) error('Debt not found', 404);
    if ($debt['status'] !== 'outstanding') error('This debt is already ' . $debt['status'], 409);

    $amount    = round((float)$debt['amount']);
    $patientId = (int)$debt['patient_id'];
    $userId    = (int)($_SESSION['user_id'] ?? 0);
    $patientAccId = (int)(fin_private_ar_acct($pdo) ?: 7);
    $lastReceipt = $pdo->query("SELECT receipt_number FROM payment_records ORDER BY id DESC LIMIT 1")->fetchColumn();
    $rSeq = ($lastReceipt && preg_match('/(\d+)$/', $lastReceipt, $rm)) ? (int)$rm[1] + 1 : 1;
    $receiptNo = 'RCP-' . date('Ymd') . '-' . str_pad($rSeq, 4, '0', STR_PAD_LEFT);
    $isPaid = $resolution === 'cleared';
    $hasRbu3 = pr_ensure_receiver($pdo);

    $pdo->beginTransaction();
    try {
        // Reception collects debts too: look again once the bill is locked, so the same money is never recorded twice
        $pdo->prepare("SELECT id FROM invoices WHERE id = ? FOR UPDATE")->execute([$debt['invoice_id']]);
        $now = $pdo->prepare("SELECT amount FROM patient_debts WHERE id = ? AND status = 'outstanding' FOR UPDATE");
        $now->execute([$debtId]);
        if (round((float)$now->fetchColumn()) !== $amount) throw new RuntimeException('this debt changed just now (a payment was received). Reload the page: nothing was recorded.');
        $pdo->prepare("INSERT INTO payment_records (invoice_id, patient_id, amount_paid, payment_method, payment_date, payment_time, reference_number, receipt_number, status, notes, created_at)
                       VALUES (?,?,?,?,CURDATE(),CURTIME(),?,?,?,?,NOW())")
            ->execute([$debt['invoice_id'], $patientId, $amount, $payMethod, $input['reference'] ?? null, $receiptNo,
                       $isPaid ? 'completed' : 'written_off', 'Finance debt #' . $debtId . ($note ? ': ' . $note : '')]);
        $prId = (int)$pdo->lastInsertId();
        if ($hasRbu3) $pdo->prepare("UPDATE payment_records SET received_by_user = ? WHERE id = ?")->execute([$userId ?: null, $prId]);

        // Dr Cash/Bank (cleared) or Dr Expense (written off) — Cr Patient Receivable
        $pdo->prepare("INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_at, created_at) VALUES (CURDATE(),?,?,?,?,1,NOW(),NOW())")
            ->execute(['DEBT-' . date('Ymd') . '-' . $debtId, ($isPaid ? 'Debt cleared - ' : 'Debt written off - ') . $debt['invoice_no'] . ($note ? ' (' . $note . ')' : ''),
                       $isPaid ? 'payment' : 'write_off', $debt['invoice_id']]);
        $jeId = (int)$pdo->lastInsertId();
        $line = $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,?,?)");
        $line->execute([$jeId, $accountId, ($isPaid ? 'Debt payment - ' : 'Bad debt - ') . $debt['invoice_no'], $amount, 0]);
        $line->execute([$jeId, $patientAccId, 'Patient receivable - ' . $debt['invoice_no'], 0, $amount]);

        recalcInvoice($pdo, (int)$debt['invoice_id']);
        $pdo->prepare("UPDATE patient_debts SET status=?, resolved_by=?, resolved_at=NOW(), resolution_note=?, payment_record_id=? WHERE id=?")
            ->execute([$resolution, $userId ?: null, $note ?: null, $prId, $debtId]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: ' . $e->getMessage());
    }
    vrTryCloseForInvoice($pdo, (int)$debt['invoice_id']);   // the debt was keeping the visit open
    success(['receipt_no' => $receiptNo], $isPaid ? 'Debt cleared' : 'Debt written off');
}

// ===== Lab Test Parameters CRUD =====
if ($method === 'GET' && $action === 'lab_params') {
    $serviceId = isset($_GET['service_id']) ? (int)$_GET['service_id'] : 0;
    if (!$serviceId) error('service_id required', 422);
    $stmt = $pdo->prepare("SELECT * FROM lab_test_parameters WHERE service_id=? ORDER BY sort_order, id");
    $stmt->execute([$serviceId]);
    success($stmt->fetchAll());
}

if ($method === 'POST' && $action === 'lab_params') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $serviceId = (int)($input['service_id'] ?? 0);
    $testName = trim($input['test_name'] ?? '');
    if (!$serviceId || !$testName) error('service_id and test_name required', 422);
    $unit = trim($input['unit'] ?? '');
    $normalMin = isset($input['normal_min']) && $input['normal_min'] !== '' && $input['normal_min'] !== null ? (float)$input['normal_min'] : null;
    $normalMax = isset($input['normal_max']) && $input['normal_max'] !== '' && $input['normal_max'] !== null ? (float)$input['normal_max'] : null;

    $paramType = in_array($input['param_type'] ?? '', ['numeric','numeric_text','pos_neg','select','multi_select','text'], true) ? $input['param_type'] : 'numeric';
    $options = trim($input['options'] ?? '');
    $normalValue = trim($input['normal_value'] ?? '');

    if (!empty($input['id'])) {
        $pdo->prepare("UPDATE lab_test_parameters SET test_name=?, param_type=?, unit=?, normal_min=?, normal_max=?, options=?, normal_value=? WHERE id=?")
            ->execute([$testName, $paramType, $unit, $normalMin, $normalMax, $options, $normalValue, (int)$input['id']]);
        success(null, 'Parameter updated');
    } else {
        $pdo->prepare("INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, normal_min, normal_max, options, normal_value) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$serviceId, $testName, $paramType, $unit, $normalMin, $normalMax, $options, $normalValue]);
        success(['id' => (int)$pdo->lastInsertId()], 'Parameter created');
    }
}

if ($method === 'DELETE' && $action === 'lab_params') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $paramId = (int)($input['id'] ?? 0);
    if (!$paramId) error('id required', 422);
    $pdo->prepare("DELETE FROM lab_test_parameters WHERE id=?")->execute([$paramId]);
    success(null, 'Parameter deleted');
}

// ===== Dashboard: pending lab tests =====
if ($method === 'GET' && $action === 'pending_labs') {
    try {
        // Lab orders not yet completed (ordered = sample not started, in_progress = being processed)
        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS total, COALESCE(SUM(status = 'ordered'), 0) AS not_started
            FROM medical_orders
            WHERE order_type = 'lab' AND status IN ('ordered','in_progress') AND DATE(ordered_at) BETWEEN ? AND ?
        ");
        $stmt->execute([$_GET['date_from'] ?? date('Y-m-d'), $_GET['date_to'] ?? date('Y-m-d')]);
        $row = $stmt->fetch();
        success(['total' => (int)($row['total'] ?? 0), 'not_started' => (int)($row['not_started'] ?? 0)]);
    } catch(Exception $e) {
        success(['total' => 0, 'urgent' => 0]);
    }
}

// ===== GET invoice edit logs (Audit history) =====
if ($method === 'GET' && $action === 'invoice_logs') {
    $invId = $id ?: (int)($_GET['invoice_id'] ?? 0);
    if (!$invId) error('Invoice ID required', 422);
    ensureInvoiceEditLogsTable($pdo);
    $stmt = $pdo->prepare("
        SELECT l.*, 
               COALESCE(l.user_name, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))), 'Administrator') AS editor_name
        FROM invoice_edit_logs l
        LEFT JOIN users u ON u.id = l.user_id
        WHERE l.invoice_id = ?
        ORDER BY l.created_at DESC, l.id DESC
    ");
    $stmt->execute([$invId]);
    $logs = $stmt->fetchAll();
    foreach ($logs as &$lg) {
        $lg['old_data'] = json_decode($lg['old_values'] ?? '', true);
        $lg['new_data'] = json_decode($lg['new_values'] ?? '', true);
    }
    success($logs);
}

// ===== GET visits with invoice summary (for billing list) =====
// GET action=patient_insurers&patient_id= — the patient's active insurers (for "Apply insurance")
if ($method === 'GET' && $action === 'patient_insurers') {
    $q = $pdo->prepare("SELECT pi.company_id, ic.name AS company_name, ip.name AS package_name, ip.copayment_percentage, pi.member_number
        FROM patient_insurance pi JOIN insurance_companies ic ON ic.id = pi.company_id LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
        WHERE pi.patient_id = ? AND pi.status = 'active' AND (pi.policy_end_date IS NULL OR pi.policy_end_date >= CURDATE())
        ORDER BY pi.is_primary DESC, pi.id DESC");
    $q->execute([(int)($_GET['patient_id'] ?? 0)]);
    success($q->fetchAll());
}

// GET action=dup_check&patient_id=&visit_id=&names[]= — procedures already billed for this patient on this visit or today (nurse/doctor overlap warning)
// POST action=dup_override {names:[...], patient_id} — user chose "add anyway"; written to the activity log
if ($method === 'GET' && $action === 'dup_check') {
    $norm = fn($s) => strtolower(trim(preg_split('/\s+—\s+/u', str_replace(' [Insurance price]', '', (string)$s))[0]));
    $want = array_filter(array_map($norm, (array)($_GET['names'] ?? [])));
    $q = $pdo->prepare("SELECT ii.description, i.created_at, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS by_name,
            (SELECT GROUP_CONCAT(r.slug) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=i.created_by) AS slugs
        FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id LEFT JOIN users u ON u.id=i.created_by
        WHERE ii.category='procedure' AND i.status<>'cancelled' AND i.patient_id=? AND (i.visit_id=? OR DATE(i.created_at)=CURDATE())
        ORDER BY i.created_at DESC");
    $q->execute([(int)($_GET['patient_id'] ?? 0), (int)($_GET['visit_id'] ?? 0)]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $k = $norm($r['description']);
        if (!in_array($k, $want, true) || isset($out[$k])) continue;
        $s = (string)$r['slugs'];
        $out[$k] = ['name' => $r['description'], 'by' => $r['by_name'] ?: 'Unknown', 'role' => str_contains($s, 'doctor') ? 'Doctor' : (str_contains($s, 'nurse') ? 'Nurse' : 'Staff'), 'at' => $r['created_at']];
    }
    success(array_values($out));
}
if ($method === 'POST' && $action === 'dup_override') {
    $b = json_decode(file_get_contents('php://input'), true) ?: [];
    log_activity($pdo, 'CREATE', 'procedures', 'Added anyway despite duplicate warning: ' . implode(', ', array_map('strval', (array)($b['names'] ?? []))), (int)($b['patient_id'] ?? 0) ?: null, null);
    success(null, 'logged');
}
// GET action=visit_insurers&visit_id= — insurers of a multi-insurance visit (empty list = single insurer, nothing to assign)
if ($method === 'GET' && $action === 'visit_insurers') {
    success(visitInsurers($pdo, (int)($_GET['visit_id'] ?? 0)));
}

// GET action=final_invoice&visit_id= — everything the printed FINAL INVOICE needs (patient box, doctor, registrar, items with time, receipts)
if ($method === 'GET' && $action === 'final_invoice') {
    $vid = (int)($_GET['visit_id'] ?? 0);
    $q = $pdo->prepare("SELECT v.id, v.visit_no, v.visit_type, v.visit_date, v.visit_time, v.payment_type, v.insurance_id, v.doctor_id, v.doctor_name,
            p.id AS pid, p.patient_no, p.first_name, p.last_name, p.date_of_birth, p.gender, p.phone,
            d.name AS dept_name,
            TRIM(CONCAT(COALESCE(uo.first_name,''),' ',COALESCE(uo.last_name,''))) AS served_by,
            TRIM(CONCAT(COALESCE(ud.first_name,''),' ',COALESCE(ud.last_name,''))) AS doctor_user
        FROM visits v JOIN patients p ON p.id=v.patient_id
        LEFT JOIN departments d ON d.id=v.department_id
        LEFT JOIN users uo ON uo.id=COALESCE(v.opened_by, p.registered_by, p.created_by)
        LEFT JOIN users ud ON ud.id=v.doctor_id
        WHERE v.id=?");
    $q->execute([$vid]);
    $v = $q->fetch();
    if (!$v) error('Visit not found', 404);

    $un = "TRIM(CONCAT(COALESCE(%s.first_name,''),' ',COALESCE(%s.last_name,'')))";
    $c = $pdo->prepare("SELECT c.doctor_name, c.completed_name, c.step3_name, c.weight,
            " . sprintf($un,'ud','ud') . " AS u_doctor, " . sprintf($un,'uc','uc') . " AS u_completed, " . sprintf($un,'ur','ur') . " AS u_created
        FROM consultations c
        LEFT JOIN users ud ON ud.id=c.doctor_id LEFT JOIN users uc ON uc.id=c.completed_by LEFT JOIN users ur ON ur.id=c.created_by
        WHERE c.visit_id=? ORDER BY (c.status='completed') DESC, c.id DESC");
    $c->execute([$vid]);
    $cons = $c->fetchAll();
    // Doctor who diagnosed: consultation doctor, else who completed it, else visit doctor, else who ordered the billed services
    $cands = [];
    foreach ($cons as $r) array_push($cands, $r['doctor_name'], $r['u_doctor'], $r['completed_name'], $r['u_completed'], $r['step3_name'], $r['u_created']);
    array_push($cands, $v['doctor_name'], $v['doctor_user']);
    $o = $pdo->prepare("SELECT " . sprintf($un,'u','u') . " FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id JOIN users u ON u.id=ii.ordered_by WHERE i.visit_id=? AND ii.ordered_by IS NOT NULL ORDER BY ii.id LIMIT 1");
    $o->execute([$vid]);
    $cands[] = $o->fetchColumn();
    $doctor = '';
    foreach ($cands as $n) { if (trim((string)$n) !== '') { $doctor = trim($n); break; } }
    $weight = null;
    foreach ($cons as $r) { if ($r['weight'] !== null && (float)$r['weight'] > 0) { $weight = (float)$r['weight']; break; } }

    $ins = $pdo->prepare("SELECT pi.policy_number, pi.member_number, pi.principal_member_name, ic.name AS company, ip.name AS scheme, ip.copayment_percentage
        FROM patient_insurance pi JOIN insurance_companies ic ON ic.id=pi.company_id LEFT JOIN insurance_packages ip ON ip.id=pi.package_id
        WHERE pi.patient_id=? ORDER BY (pi.id=?) DESC, pi.is_primary DESC, pi.id DESC LIMIT 1");
    $ins->execute([(int)$v['pid'], (int)$v['insurance_id']]);
    $insurance = in_array($v['payment_type'], ['insurance','mixed']) ? ($ins->fetch() ?: null) : null;

    $inv = $pdo->prepare("SELECT id, invoice_no, status, payment_type, discount, total FROM invoices WHERE visit_id=? AND status!='cancelled' ORDER BY id");
    $inv->execute([$vid]);
    $invoices = $inv->fetchAll();
    $it = $pdo->prepare("SELECT ii.description, ii.category, ii.quantity, ii.unit_price, ii.discount, ii.total, ii.created_at FROM invoice_items ii WHERE ii.invoice_id=? ORDER BY ii.id");
    $rc = $pdo->prepare("SELECT receipt_number, payment_method, payment_date, amount_paid FROM payment_records WHERE invoice_id=? AND status='completed' ORDER BY id");
    foreach ($invoices as &$i) {
        $it->execute([(int)$i['id']]); $i['items'] = $it->fetchAll();
        $rc->execute([(int)$i['id']]); $i['receipts'] = $rc->fetchAll();
    }
    unset($i);
    // Hospitalization: first bed assignment = admission; last discharge only once no bed is still active
    $ba = $pdo->prepare("SELECT MIN(assigned_at) AS admitted_at, MAX(discharged_at) AS discharged_at, SUM(status='active') AS active_n FROM bed_assignments WHERE visit_id=?");
    $ba->execute([$vid]);
    $stay = $ba->fetch();
    $admittedAt = $stay['admitted_at'] ?? null;
    $dischargedAt = ($admittedAt && !(int)$stay['active_n']) ? $stay['discharged_at'] : null;
    // ponytail: no inpatient-number column exists, so derive it from the visit number (VIS-... -> IP-...)
    $inpatientNo = $admittedAt ? preg_replace('/^VIS-/', 'IP-', (string)$v['visit_no']) : '';
    // Emergency visit with no ward stay: the ER case supplies admission and discharge (discharge only once the case is closed)
    if (!$admittedAt) {
        $er = $pdo->prepare("SELECT admitted_at, discharged_at, status FROM emergency_cases WHERE visit_id=? ORDER BY id LIMIT 1");
        $er->execute([$vid]);
        if ($e = $er->fetch()) {
            $admittedAt = $e['admitted_at'];
            $dischargedAt = in_array($e['status'], ['triage','treatment','observation'], true) ? null : $e['discharged_at'];
        }
    }
    success(['visit' => $v, 'doctor' => $doctor, 'weight' => $weight, 'insurance' => $insurance, 'invoices' => $invoices,
        'admitted_at' => $admittedAt, 'discharged_at' => $dischargedAt, 'inpatient_no' => $inpatientNo]);
}

// ===== Per-line insurance price ("Ins" button on an invoice line) =====
// Company id behind invoices.insurance_id (it holds a patient_insurance id on some invoices, a company id on others)
function invItemCompanyId(PDO $pdo, array $inv): int {
    if (empty($inv['insurance_id']) || !in_array($inv['payment_type'], ['insurance', 'mixed'], true)) return 0;
    $q = $pdo->prepare("SELECT company_id FROM patient_insurance WHERE id = ? AND patient_id = ?");
    $q->execute([(int)$inv['insurance_id'], (int)$inv['patient_id']]);
    return (int)($q->fetchColumn() ?: $inv['insurance_id']);
}
// Where a line's agreed insurer price lives: drugs/consumables → item_insurance_prices, everything else → insurance_procedure_prices
function invItemPriceKey(array $it): array {
    if (in_array(strtolower($it['category']), DRUG_CATEGORIES, true)) { $id = (int)($it['item_id'] ?: $it['service_id']); return $id ? ['item', $id] : [null, 0]; }
    return $it['service_id'] ? ['service', (int)$it['service_id']] : [null, 0];
}
/** Price of a catalog service for the payer: insurer's agreed price (Insurance Prices) when $insId is set, else the self-pay price.
 *  $insId is normally the insurer company id; a patient_insurance id is mapped to its company. null = no price set anywhere (keep the sent price). */
function billRulePrice(PDO $pdo, int $serviceId, int $insId, int $visitId, int $patientId): ?float {
    $company = 0;
    if ($insId) {
        $q = $pdo->prepare("SELECT id FROM insurance_companies WHERE id = ?");
        $q->execute([$insId]);
        if ($q->fetchColumn()) $company = $insId;
        else {
            $q = $pdo->prepare("SELECT company_id FROM patient_insurance WHERE id = ? AND patient_id = ?");
            $q->execute([$insId, $patientId]);
            $company = (int)$q->fetchColumn();
        }
    }
    $p = servicePrice($pdo, $serviceId, $company ?: null, visitTariff($pdo, $visitId, $patientId));
    return $p > 0 ? $p : null;
}
function invItemListPrice(PDO $pdo, ?string $kind, int $id, int $companyId): ?float {
    if (!$kind) return null;
    $q = $pdo->prepare($kind === 'item' ? "SELECT price FROM item_insurance_prices WHERE item_id = ? AND insurance_id = ? LIMIT 1"
                                         : "SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = ? LIMIT 1");
    $q->execute([$id, $companyId]);
    $p = $q->fetchColumn();
    return $p === false ? null : (float)$p;
}
// Admin and receptionist may re-price invoices that already have payments
function invCanEditPaid(PDO $pdo): bool {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!empty($_SESSION['user_data']['is_admin']) || !empty($_SESSION['is_admin'])) return true;
    $st = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT role FROM users WHERE id = ?");
    $st->execute([$uid, $uid]);
    return (bool)array_intersect(['admin', 'administrator', 'isadmin', 'receptionist'], array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN)));
}
/** Who entered an invoice line: its own author, else the person who raised the invoice (every billing action makes its own invoice). */
function invLineAuthorId(PDO $pdo, array $line): int {
    if (!empty($line['ordered_by'])) return (int)$line['ordered_by'];
    if (isset($line['added_by']) && ctype_digit((string)$line['added_by']) && (int)$line['added_by']) return (int)$line['added_by'];
    if (array_key_exists('inv_created_by', $line)) return (int)$line['inv_created_by'];
    $q = $pdo->prepare("SELECT created_by FROM invoices WHERE id = ?");
    $q->execute([(int)($line['invoice_id'] ?? 0)]);
    return (int)$q->fetchColumn();
}
/** Only the person who entered a line may change or delete it (administrators may correct any line). Stops the request otherwise. */
function invRequireLineOwner(PDO $pdo, array $line, bool $pricingUnpriced = false): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (isUserAdmin($pdo)) return;
    // A line entered at 0 RWF (no price in the catalog) is priced by billing staff: setting its price is allowed, deleting it is not
    if ($pricingUnpriced && (float)($line['unit_price'] ?? 1) <= 0) return;
    $author = invLineAuthorId($pdo, $line);
    if ($author === $uid && $uid) return;
    if ($pdo->inTransaction()) $pdo->rollBack();
    $n = '';
    if ($author) { $u = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id = ?"); $u->execute([$author]); $n = (string)$u->fetchColumn(); }
    error($n !== ''
        ? '"' . ($line['description'] ?? 'This line') . "\" was entered by $n. Only $n (or an administrator) can change or delete it."
        : '"' . ($line['description'] ?? 'This line') . '" has no recorded author. Only an administrator can change or delete it.', 403);
}
function invItemLoad(PDO $pdo, int $itemId): array {
    $q = $pdo->prepare("SELECT ii.*, i.patient_id, i.visit_id, i.invoice_no, i.status AS inv_status, i.paid_amount AS inv_paid, i.payment_type, i.insurance_id, i.created_by AS inv_created_by
                        FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ?");
    $q->execute([$itemId]);
    $it = $q->fetch(PDO::FETCH_ASSOC);
    if (!$it) error('Invoice line not found', 404);
    if ($it['inv_status'] === 'cancelled') error('This invoice is cancelled, so its prices are locked', 409);
    $paid = round((float)$it['inv_paid']) > 0 || in_array($it['inv_status'], ['paid', 'partial'], true)
        || (int)$pdo->query("SELECT COUNT(*) FROM payment_records WHERE invoice_id = " . (int)$it['invoice_id'] . " AND status IN ('completed','written_off')")->fetchColumn() > 0;
    if ($paid && !invCanEditPaid($pdo)) error('Only an admin or receptionist can change the prices of an invoice that has payments', 403);
    return $it;
}

// GET action=item_ins_options&item_id= — insurers to choose from (the patient's own, or all if none) with their current list price
if ($method === 'GET' && $action === 'item_ins_options') {
    $it = invItemLoad($pdo, (int)($_GET['item_id'] ?? 0));
    [$kind, $keyId] = invItemPriceKey($it);
    if (!$kind) error('This line has no catalog item, so it has no insurer price list', 422);
    $q = $pdo->prepare("SELECT DISTINCT ic.id, ic.name FROM patient_insurance pi JOIN insurance_companies ic ON ic.id = pi.company_id
                        WHERE pi.patient_id = ? AND pi.status = 'active' ORDER BY ic.name");
    $q->execute([(int)$it['patient_id']]);
    $insurers = $q->fetchAll(PDO::FETCH_ASSOC);
    $isAll = !$insurers;
    if ($isAll) $insurers = $pdo->query("SELECT id, name FROM insurance_companies WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $cur = invItemCompanyId($pdo, $it);
    foreach ($insurers as &$r) $r['list_price'] = invItemListPrice($pdo, $kind, $keyId, (int)$r['id']);
    success(['description' => $it['description'], 'invoice_no' => $it['invoice_no'], 'unit_price' => (float)$it['unit_price'], 'quantity' => (int)$it['quantity'],
             'current_company_id' => $cur, 'all_insurers' => $isAll, 'insurers' => $insurers]);
}

// POST action=set_item_insurance_price {item_id, insurance_id, price, apply_unpaid}
// Sets the insurer's price on this line (and the same item on this invoice), saves it to the insurer's price list for future bills,
// and (apply_unpaid) re-prices the same item on the patient's other unpaid invoices of that insurer. Paid invoices are never touched.
if ($method === 'POST' && $action === 'set_item_insurance_price') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $price = round((float)($input['price'] ?? -1), 2);
    $companyId = (int)($input['insurance_id'] ?? 0);
    if ($price < 0) error('Enter a valid price', 422);
    $it = invItemLoad($pdo, (int)($input['item_id'] ?? 0));
    $co = $pdo->prepare("SELECT name FROM insurance_companies WHERE id = ?"); $co->execute([$companyId]);
    $coName = $co->fetchColumn();
    if (!$coName) error('Choose an insurance company', 422);
    [$kind, $keyId] = invItemPriceKey($it);
    if (!$kind) error('This line has no catalog item, so it has no insurer price list', 422);

    $pdo->beginTransaction();
    try {
        // 1) the insurer's price list (used by every future bill)
        if ($kind === 'item') {
            if (invItemListPrice($pdo, 'item', $keyId, $companyId) === null)
                $pdo->prepare("INSERT INTO item_insurance_prices (item_id, insurance_id, price) VALUES (?,?,?)")->execute([$keyId, $companyId, $price]);
            else
                $pdo->prepare("UPDATE item_insurance_prices SET price = ? WHERE item_id = ? AND insurance_id = ?")->execute([$price, $keyId, $companyId]);
        } else {
            $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price) VALUES (?,?,?) ON DUPLICATE KEY UPDATE price = VALUES(price)")->execute([$keyId, $companyId, $price]);
        }

        // 2) this invoice: the line becomes insured at that price; a self-pay invoice becomes an insurance invoice
        $keyCol = $kind === 'item' ? "COALESCE(item_id, service_id)" : "service_id";
        $setLine = "UPDATE invoice_items SET unit_price = ?, insurance_price = ?, patient_topup = 0, apply_insurance = 1, total = GREATEST(0, quantity * ? - discount)";
        if ((int)$it['is_private']) throw new RuntimeException('This item is charged as private. Give it back to the insurance first.');
        $pdo->prepare("$setLine WHERE invoice_id = ? AND $keyCol = ? AND is_private = 0")->execute([$price, $price, $price, (int)$it['invoice_id'], $keyId]);
        $touched = [(int)$it['invoice_id']];
        if (invItemCompanyId($pdo, $it) !== $companyId) {
            $pi = $pdo->prepare("SELECT id FROM patient_insurance WHERE patient_id = ? AND company_id = ? AND status = 'active' ORDER BY is_primary DESC, id DESC LIMIT 1");
            $pi->execute([(int)$it['patient_id'], $companyId]);
            $pdo->prepare("UPDATE invoices SET payment_type = 'insurance', insurance_id = ? WHERE id = ?")->execute([(int)($pi->fetchColumn() ?: $companyId), (int)$it['invoice_id']]);
        }

        // 3) the same item on other unpaid invoices of this insurer ("past ones that are not paid")
        $others = 0;
        if (!empty($input['apply_unpaid'])) {
            $drugs = "'" . implode("','", DRUG_CATEGORIES) . "'";
            $sel = $pdo->prepare("SELECT DISTINCT i.id FROM invoices i JOIN invoice_items x ON x.invoice_id = i.id
                WHERE i.id <> ? AND i.status IN ('issued','draft') AND i.paid_amount = 0 AND i.payment_type IN ('insurance','mixed')
                  AND COALESCE((SELECT pi.company_id FROM patient_insurance pi WHERE pi.id = i.insurance_id AND pi.patient_id = i.patient_id), i.insurance_id) = ?
                  AND " . ($kind === 'item' ? "COALESCE(x.item_id, x.service_id)" : "x.service_id") . " = ?
                  AND LOWER(x.category) " . ($kind === 'item' ? "IN ($drugs)" : "NOT IN ($drugs, 'tariff_adjustment')") . "
                  AND NOT EXISTS (SELECT 1 FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status IN ('completed','written_off'))");
            $sel->execute([(int)$it['invoice_id'], $companyId, $keyId]);
            $upd = $pdo->prepare("$setLine WHERE invoice_id = ? AND $keyCol = ? AND is_private = 0");
            foreach ($sel->fetchAll(PDO::FETCH_COLUMN) as $oid) { $upd->execute([$price, $price, $price, (int)$oid, $keyId]); $touched[] = (int)$oid; $others++; }
        }
        foreach ($touched as $tid) recalcInvoice($pdo, $tid);   // totals, patient/insurance split and the journal entry
        log_activity($pdo, 'UPDATE', 'invoices', "Insurance price set: {$it['description']} = " . number_format($price) . " ($coName) on invoice {$it['invoice_no']}" . ($others ? " + $others other unpaid invoice(s)" : ''), (int)$it['invoice_id'], $it['invoice_no']);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Failed: ' . $e->getMessage(), 500); }
    success(['other_invoices' => $others], 'Price updated for ' . $coName . ($others ? " (+ $others other unpaid invoice(s))" : ''));
}

// POST action=edit_item {item_id, price, reason} / delete_item {item_id, reason} — admin & receptionist, any invoice state except cancelled, reason mandatory.
foreach (['edit_item', 'delete_item'] as $__a) if ($method === 'POST' && $action === $__a) {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $reason = trim($input['reason'] ?? '');
    if ($reason === '') error('A reason is required', 422);
    if (!invCanEditPaid($pdo)) error('Only an admin or receptionist can edit or delete invoice lines', 403);
    $it = invItemLoad($pdo, (int)($input['item_id'] ?? 0));
    $isEdit = $__a === 'edit_item';
    $price = round((float)($input['price'] ?? -1), 2);
    invRequireLineOwner($pdo, $it, $isEdit && $price > 0); // nobody changes or deletes a line someone else entered (but anyone billing may price a 0 RWF line)
    $invId = (int)$it['invoice_id'];
    if ($isEdit && $price < 0) error('Enter a valid price', 422);
    ensureInvoiceEditLogsTable($pdo);
    $pdo->beginTransaction();
    try {
        if ($isEdit) {
            $pdo->prepare("UPDATE invoice_items SET unit_price = ?, insurance_price = IF(apply_insurance = 1, ?, 0), patient_topup = 0, total = GREATEST(0, quantity * ? - discount) WHERE id = ?")
                ->execute([$price, $price, $price, (int)$it['id']]);
            $summary = "{$it['description']}: " . number_format((float)$it['unit_price']) . " → " . number_format($price) . " RWF";
        } else {
            require_once __DIR__ . '/../../includes/stock.php';
            stock_return_nurse_line($pdo, (int)$it['id']);   // a nurse's medicine / consumable goes back to its store
            $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([(int)$it['id']]);
            $summary = "Line deleted: {$it['description']} (" . number_format((float)$it['total']) . " RWF)";
        }
        recalcInvoice($pdo, $invId);
        $new = $pdo->prepare("SELECT * FROM invoice_items WHERE id = ?"); $new->execute([(int)$it['id']]);
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $un = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id = ?"); $un->execute([$uid]);
        $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, old_values, new_values, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())")
            ->execute([$invId, $uid ?: null, $un->fetchColumn() ?: "User #$uid", $isEdit ? 'edit_item_price' : 'delete_item', $summary,
                       json_encode(['item' => $it]), json_encode(['item' => $new->fetch(PDO::FETCH_ASSOC) ?: null]), $reason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
        log_activity($pdo, $isEdit ? 'UPDATE' : 'DELETE', 'invoices', "$summary on invoice {$it['invoice_no']} — $reason", $invId, $it['invoice_no']);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Failed: ' . $e->getMessage(), 500); }
    success(null, $isEdit ? 'Line price updated' : 'Line deleted');
}

// "Cash" button: the standard (self-pay) price of a line. Drugs → items.selling_price; services → the service_catalog column servicePrice() reads for self-pay.
function invCashPriceCol(PDO $pdo, int $serviceId, string $tariff): string {
    if ($c = foreignPriceCol($tariff)) { if (foreignServicePrice($pdo, $serviceId, $tariff)) return $c; }
    $q = $pdo->prepare("SELECT COALESCE(price_non_insured, 0) FROM service_catalog WHERE id = ?"); $q->execute([$serviceId]);
    return (float)$q->fetchColumn() > 0 ? 'price_non_insured' : facilityPriceCol($pdo);
}
function invCashPrice(PDO $pdo, array $it): array { // [kind, keyId, price, column|null]
    [$kind, $keyId] = invItemPriceKey($it);
    if (!$kind) error('This line has no catalog item, so it has no standard price', 422);
    if ($kind === 'item') { $q = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?"); $q->execute([$keyId]); return [$kind, $keyId, (float)$q->fetchColumn(), null]; }
    $tariff = visitTariff($pdo, (int)$it['visit_id'], (int)$it['patient_id']);
    return [$kind, $keyId, servicePrice($pdo, $keyId, null, $tariff), invCashPriceCol($pdo, $keyId, $tariff)];
}

// GET action=item_cash_options&item_id= — current standard price of the line's item/service
if ($method === 'GET' && $action === 'item_cash_options') {
    $it = invItemLoad($pdo, (int)($_GET['item_id'] ?? 0));
    [, , $price] = invCashPrice($pdo, $it);
    success(['description' => $it['description'], 'invoice_no' => $it['invoice_no'], 'unit_price' => (float)$it['unit_price'], 'quantity' => (int)$it['quantity'], 'standard_price' => $price]);
}

// POST action=set_item_cash_price {item_id, price} — save the new standard price on the item/service, then bill this line at it as self pay.
// Same item on this invoice gets it too. If no insured line is left, the invoice becomes self pay. Paid invoices are never touched.
if ($method === 'POST' && $action === 'set_item_cash_price') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $price = round((float)($input['price'] ?? -1), 2);
    if ($price < 0) error('Enter a valid price', 422);
    $it = invItemLoad($pdo, (int)($input['item_id'] ?? 0));
    [$kind, $keyId, , $col] = invCashPrice($pdo, $it);

    $pdo->beginTransaction();
    try {
        if ($kind === 'item') $pdo->prepare("UPDATE items SET selling_price = ? WHERE id = ?")->execute([$price, $keyId]);
        else $pdo->prepare("UPDATE service_catalog SET `$col` = ? WHERE id = ?")->execute([$price, $keyId]);
        $keyCol = $kind === 'item' ? "COALESCE(item_id, service_id)" : "service_id";
        $pdo->prepare("UPDATE invoice_items SET unit_price = ?, insurance_price = 0, patient_topup = 0, apply_insurance = 0, total = GREATEST(0, quantity * ? - discount) WHERE invoice_id = ? AND $keyCol = ?")
            ->execute([$price, $price, (int)$it['invoice_id'], $keyId]);
        $left = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ? AND apply_insurance = 1");
        $left->execute([(int)$it['invoice_id']]);
        if (!(int)$left->fetchColumn()) $pdo->prepare("UPDATE invoices SET payment_type = 'self_pay', insurance_id = NULL WHERE id = ?")->execute([(int)$it['invoice_id']]);
        recalcInvoice($pdo, (int)$it['invoice_id']);
        log_activity($pdo, 'UPDATE', 'invoices', "Standard price set: {$it['description']} = " . number_format($price) . " (catalog updated) on invoice {$it['invoice_no']}", (int)$it['invoice_id'], $it['invoice_no']);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Failed: ' . $e->getMessage(), 500); }
    success(['price' => $price], 'Standard price saved: ' . number_format($price) . ' RWF');
}

// Receptionist / cashier (and admin, accountant): may charge an item as private and change the insurance rate, also on a paid bill
function invCanRate(PDO $pdo): bool {
    if (invCanEditPaid($pdo)) return true;
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $st = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT role FROM users WHERE id = ?");
    $st->execute([$uid, $uid]);
    return (bool)array_intersect(['cashier', 'accountant'], array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN)));
}
function invRateLog(PDO $pdo, int $invId, string $type, string $summary, string $reason): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $un = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id = ?"); $un->execute([$uid]);
    $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
        ->execute([$invId, $uid ?: null, $un->fetchColumn() ?: "User #$uid", $type, $summary, $reason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
}

// GET action=item_private_options&item_id= — price now and self-pay price of an invoice line
if ($method === 'GET' && $action === 'item_private_options') {
    $q = $pdo->prepare("SELECT ii.*, i.visit_id, i.patient_id, i.invoice_no, i.status AS inv_status, i.payment_type IN ('insurance','mixed') AS insured FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ?");
    $q->execute([(int)($_GET['item_id'] ?? 0)]);
    $it = $q->fetch(PDO::FETCH_ASSOC);
    if (!$it) error('Invoice line not found', 404);
    success(['description' => inv_no_share_note((string)$it['description']), 'invoice_no' => $it['invoice_no'], 'status' => $it['inv_status'], 'insured' => (bool)$it['insured'], 'unit_price' => (float)$it['unit_price'],
             'private_price' => invPrivatePrice($pdo, $it, (int)$it['visit_id'], (int)$it['patient_id'])]);
}

// POST action=set_item_private {item_ids[], private: 1|0} — charge items of an insured patient as private (patient pays 100%), or undo it
if ($method === 'POST' && $action === 'set_item_private') {
    if (!invCanRate($pdo)) error('Only the receptionist, cashier or an admin can charge an item as private', 403);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $on = !empty($input['private']);
    ensureInvoiceEditLogsTable($pdo);
    ensurePatientDebtsTable($pdo);
    $pdo->beginTransaction();
    try {
        $r = invSetPrivate($pdo, (array)($input['item_ids'] ?? []), $on);
        $undone = $r['insured'] ? 'Given back to the insurance' : 'Private mark removed';
        $summary = ($on ? 'Charged as PRIVATE: ' : "$undone: ") . implode(', ', $r['names']);
        invRateLog($pdo, $r['invoice_id'], $on ? 'item_private' : 'item_insured', $summary, $on ? 'Charged as private' : 'Private charge undone');
        log_activity($pdo, 'UPDATE', 'invoices', "$summary on invoice {$r['invoice_no']}", $r['invoice_id'], $r['invoice_no']);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), $e instanceof RuntimeException ? 409 : 500); }
    success($r, ($on ? 'Charged as private' : $undone) . ((float)$r['balance'] > 0 ? '. The patient still owes ' . number_format((float)$r['balance']) . ' RWF on this invoice.' : ''));
}

// POST action=set_visit_rate {visit_id, coverage_percent, reason} — insurance rate of this visit, also when it is paid (paid bills stay Paid)
if ($method === 'POST' && $action === 'set_visit_rate') {
    if (!invCanRate($pdo)) error('Only the receptionist, cashier or an admin can change the insurance rate', 403);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $cov = $input['coverage_percent'] ?? '';
    if (!is_numeric($cov) || $cov < 0 || $cov > 100) error('The insurance must cover between 0 and 100%', 422);
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') error('A reason is required', 422);
    ensureInvoiceEditLogsTable($pdo);
    ensurePatientDebtsTable($pdo);
    $pdo->beginTransaction();
    try {
        $r = invSetWholeVisitRate($pdo, (int)($input['visit_id'] ?? 0), round(100 - (float)$cov, 2), $reason, (int)($_SESSION['user_id'] ?? 0));
        $summary = 'Insurance rate of the visit: ' . (100 - $r['old_copay']) . '% → ' . (float)$cov . '%';
        foreach ($r['invoices'] as $b) invRateLog($pdo, $b['id'], 'insurance_rate', $summary, $reason);
        log_activity($pdo, 'UPDATE', 'invoices', "$summary (" . implode(', ', array_column($r['invoices'], 'invoice_no')) . ") — $reason", $r['visit_id']);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), $e instanceof RuntimeException ? 409 : 500); }
    success($r, 'Insurance now covers ' . (float)$cov . '% of this visit'
        . ($r['due'] > 0 ? '. The patient owes ' . number_format($r['due']) . ' RWF more on paid invoices (they stay in Paid)' : '')
        . ($r['refund'] > 0 ? '. The patient paid ' . number_format($r['refund']) . ' RWF too much: use "Record refund" on the invoice.' : ''));
}

// POST action=assign_invoice_insurance {invoice_id, pi_id} — pick which of the visit's insurers covers this invoice
if ($method === 'POST' && $action === 'assign_invoice_insurance') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invId = (int)($input['invoice_id'] ?? 0);
    $piId  = (int)($input['pi_id'] ?? -1); // 0 = self pay
    if ($piId < 0) error('Choose an insurance or self pay', 422);
    $q = $pdo->prepare("SELECT visit_id, paid_amount, status, payment_type FROM invoices WHERE id = ?");
    $q->execute([$invId]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) error('Invoice not found', 404);
    if (round((float)$inv['paid_amount']) > 0 || $inv['status'] === 'cancelled') error('Only unpaid invoices can be assigned an insurer', 409);
    $pick = null;
    $insurers = visitInsurers($pdo, (int)$inv['visit_id']);
    if (!$insurers) error('This visit has a single insurer', 422);
    if ($piId === 0) $pick = ['company_name' => 'Self pay'];
    else foreach ($insurers as $r) if ((int)$r['pi_id'] === $piId) $pick = $r;
    if (!$pick) error('Insurer does not belong to this visit', 422);
    if ($piId !== 0) {
        $pv = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ? AND is_private = 0"); $pv->execute([$invId]);
        if (!(int)$pv->fetchColumn()) error('Every item of this invoice is charged as private. Give an item back to the insurance first.', 409);
    }

    $pdo->beginTransaction();
    try {
        $drugs = "'" . implode("','", DRUG_CATEGORIES) . "'";
        if ($piId === 0) {
            // Back to self pay: catalog services at the self-pay price, no insurance share
            $pdo->prepare("UPDATE invoices SET payment_type = 'self_pay', insurance_id = NULL, ins_assigned = 1 WHERE id = ?")->execute([$invId]);
            $tariff = visitTariff($pdo, (int)$inv['visit_id']); // self pay now: a foreigner gets the regional price
            $items = $pdo->prepare("SELECT id, service_id FROM invoice_items WHERE invoice_id = ? AND service_id IS NOT NULL AND LOWER(category) NOT IN ($drugs, 'tariff_adjustment')");
            $items->execute([$invId]);
            $setPrice = $pdo->prepare("UPDATE invoice_items SET unit_price = ?, total = GREATEST(0, quantity * ? - discount) WHERE id = ?");
            foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $price = tariffServicePrice($pdo, (int)$it['service_id'], $tariff);
                if ($price > 0) $setPrice->execute([$price, $price, $it['id']]);
            }
            $pdo->prepare("UPDATE invoice_items SET insurance_price = 0, patient_topup = 0, apply_insurance = 0 WHERE invoice_id = ?")->execute([$invId]);
        } else {
            $pdo->prepare("UPDATE invoices SET payment_type = 'insurance', insurance_id = ?, ins_assigned = 1 WHERE id = ?")->execute([$piId, $invId]);
            // Coming back from self pay: insure the lines again
            if ($inv['payment_type'] === 'self_pay') $pdo->prepare("UPDATE invoice_items SET apply_insurance = 1 WHERE invoice_id = ? AND LOWER(category) <> 'tariff_adjustment' AND is_private = 0")->execute([$invId]);
            // Re-price with the chosen insurer's agreed prices (items it has no price for keep their current price)
            $pdo->prepare("UPDATE invoice_items ii JOIN insurance_procedure_prices ipp ON ipp.service_id = ii.service_id AND ipp.insurance_id = ?
                           SET ii.unit_price = ipp.price, ii.insurance_price = ipp.price, ii.apply_insurance = 1, ii.total = GREATEST(0, ii.quantity * ipp.price - ii.discount)
                           WHERE ii.invoice_id = ? AND ii.is_private = 0")->execute([(int)$pick['company_id'], $invId]);
        }
        recalcInvoice($pdo, $invId);
        log_activity($pdo, 'UPDATE', 'invoices', 'Invoice #' . $invId . ' assigned to ' . $pick['company_name'], $invId);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Failed: ' . $e->getMessage(), 500); }
    success(null, 'Assigned: ' . $pick['company_name']);
}

// GET action=sales_report&date_from=&date_to=&care=opd|hosp — one row per invoice (cancelled excluded) for the Sales Report modal.
// Doctor = who ordered/billed the lines; cashier = who received the money; insurance amount = total minus the patient's share.
if ($method === 'GET' && $action === 'sales_report') {
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-d');
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : $from;
    $hosp = "EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id=i.visit_id AND COALESCE(b.assigned_at,b.created_at) <= i.created_at)";
    $care = ($_GET['care'] ?? '') === 'hosp' ? "AND $hosp" : "AND NOT $hosp";
    $un = "TRIM(CONCAT(COALESCE(%s.first_name,''),' ',COALESCE(%s.last_name,'')))";
    $q = $pdo->prepare("
        SELECT i.id, i.invoice_no, i.patient_id, i.insurance_id, i.payment_type, i.total, i.paid_amount, i.payment_method, i.created_at, i.beri_share,
               COALESCE(i.department_id, v.department_id, 0) AS dept_id, p.first_name, p.last_name,
               COALESCE(NULLIF(" . sprintf($un,'ud','ud') . ",''), NULLIF(v.doctor_name,''), NULLIF(" . sprintf($un,'uv','uv') . ",''), '') AS doctor,
               COALESCE(NULLIF(" . sprintf($un,'uc','uc') . ",''), NULLIF(" . sprintf($un,'ur','ur') . ",''), '') AS cashier,
               COALESCE(ic.name, ic2.name) AS company,
               (SELECT COUNT(*) FROM payment_records x WHERE x.invoice_id=i.id) AS n_rec,
               (SELECT COALESCE(SUM(x.amount_paid),0) FROM payment_records x WHERE x.invoice_id=i.id AND x.status='completed') AS rec_paid
        FROM invoices i
        JOIN patients p ON p.id=i.patient_id
        JOIN visits v ON v.id=i.visit_id
        LEFT JOIN users ur ON ur.id=i.payment_received_by
        LEFT JOIN users uv ON uv.id=v.doctor_id
        LEFT JOIN users ud ON ud.id=(SELECT ii.ordered_by FROM invoice_items ii WHERE ii.invoice_id=i.id AND ii.ordered_by IS NOT NULL ORDER BY ii.id LIMIT 1)
        LEFT JOIN users uc ON uc.id=(SELECT x.created_by FROM payment_records x WHERE x.invoice_id=i.id AND x.status='completed' ORDER BY x.id DESC LIMIT 1)
        LEFT JOIN patient_insurance pi ON pi.id=i.insurance_id AND pi.patient_id=i.patient_id
        LEFT JOIN insurance_companies ic ON ic.id=pi.company_id
        LEFT JOIN insurance_companies ic2 ON ic2.id=i.insurance_id AND pi.id IS NULL
        WHERE i.status <> 'cancelled' AND DATE(i.created_at) BETWEEN ? AND ? $care
        ORDER BY i.created_at DESC, i.id DESC LIMIT 3000");
    $q->execute([$from, $to]);
    $rows = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $total = round((float)$r['total']);
        $insured = in_array($r['payment_type'], ['insurance', 'mixed'], true);
        $insAmt = 0;
        if ($insured) $insAmt = max(0, $total - invoicePatientShare($pdo, (int)$r['id'], invoiceCopay($pdo, (int)$r['id']), (float)$total));
        $cash = (int)$r['n_rec'] > 0 ? round((float)$r['rec_paid']) : ($r['payment_method'] === 'unpaid' ? 0 : round((float)$r['paid_amount']));
        // items of an insured patient charged as private
        $pvq = $pvq ?? $pdo->prepare("SELECT description, total FROM invoice_items WHERE invoice_id = ? AND is_private = 1 ORDER BY id");
        $pvq->execute([(int)$r['id']]);
        $pvLines = $pvq->fetchAll(PDO::FETCH_ASSOC);
        $pvAmt = round(array_sum(array_column($pvLines, 'total')));
        $pvNames = array_column($pvLines, 'description');
        // one row per patient + department: same department = summed, different departments stay separate rows
        $k = $r['patient_id'] . '|' . $r['dept_id'];
        $ins = ($insured && $r['company']) ? $r['company'] : 'private';
        if ($pvLines && $ins !== 'private') $ins .= ', private';   // so the "private" filter finds it
        // BERI employee with another insurer: the part BERI covers is its own row, under BERI insurance
        if (($beri = round((float)$r['beri_share'])) > 0) {
            $total -= $beri; $insAmt = max(0, $insAmt - $beri);
            $bk = $k . '|beri';
            if (isset($rows[$bk])) { $rows[$bk]['invoice_no'] .= ', ' . $r['invoice_no']; $rows[$bk]['total'] += $beri; $rows[$bk]['insurance_amount'] += $beri; }
            else $rows[$bk] = ['invoice_no' => $r['invoice_no'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'doctor' => $r['doctor'], 'cashier' => $r['cashier'],
                'insurance' => beri_insurer_name($pdo), 'total' => $beri, 'insurance_amount' => $beri, 'private_amount' => 0, 'private_items' => [], 'cash' => 0, 'debt' => 0,
                'date' => substr($r['created_at'], 0, 10), 'time' => substr($r['created_at'], 11, 8)];
        }
        $debt = max(0, $total - $insAmt - $cash);
        if (!isset($rows[$k])) {
            $rows[$k] = [
                'invoice_no' => $r['invoice_no'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'],
                'doctor' => $r['doctor'], 'cashier' => $r['cashier'], 'insurance' => $ins,
                'total' => $total, 'insurance_amount' => $insAmt, 'private_amount' => $pvAmt, 'private_items' => $pvNames, 'cash' => $cash, 'debt' => $debt,
                'date' => substr($r['created_at'], 0, 10), 'time' => substr($r['created_at'], 11, 8),   // newest invoice (rows are DESC)
            ];
            continue;
        }
        $g =& $rows[$k];
        $g['invoice_no'] .= ', ' . $r['invoice_no'];
        foreach (array_merge([['doctor', $r['doctor']], ['cashier', $r['cashier']]], array_map(fn($x) => ['insurance', $x], explode(', ', $ins))) as [$f, $v])
            if ($v !== '' && !in_array($v, explode(', ', $g[$f]), true)) $g[$f] = $g[$f] === '' ? $v : $g[$f] . ', ' . $v;
        $g['private_amount'] += $pvAmt; $g['private_items'] = array_merge($g['private_items'], $pvNames);
        $g['total'] += $total; $g['insurance_amount'] += $insAmt; $g['cash'] += $cash; $g['debt'] += $debt;
        unset($g);
    }
    success(array_values($rows));
}

// Months (YYYY-MM, given year) that still have unpaid invoices for one care type: red dot in the month dropdown
if ($method === 'GET' && $action === 'care_months') {
    ensurePatientDebtsTable($pdo);
    $care = ($_GET['care'] ?? '') === 'hosp' ? 'EXISTS' : 'NOT EXISTS';
    $y = (int)($_GET['year'] ?? date('Y'));
    $q = $pdo->prepare("SELECT DISTINCT DATE_FORMAT(v.visit_date, '%Y-%m') FROM invoices i JOIN visits v ON v.id = i.visit_id
        WHERE i.status IN ('issued','partial','draft') AND NOT EXISTS (SELECT 1 FROM patient_debts pd WHERE pd.invoice_id = i.id AND pd.status = 'outstanding') AND YEAR(v.visit_date) = ? AND $care (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)");
    $q->execute([$y]);
    success($q->fetchAll(PDO::FETCH_COLUMN));
}


// Badge counts for the OPD / Hospitalization switch: visits with unpaid (pending or partial) invoices
if ($method === 'GET' && $action === 'care_counts') {
    ensurePatientDebtsTable($pdo);
    $row = $pdo->query("
        SELECT COUNT(DISTINCT CASE WHEN b.visit_id IS NULL THEN v.id END) AS opd,
               COUNT(DISTINCT CASE WHEN b.visit_id IS NOT NULL THEN v.id END) AS hosp
        FROM invoices i
        JOIN visits v ON v.id = i.visit_id
        LEFT JOIN (SELECT DISTINCT visit_id FROM bed_assignments) b ON b.visit_id = v.id
        WHERE i.status IN ('issued','partial','draft') AND i.total > 0
          AND NOT EXISTS (SELECT 1 FROM patient_debts pd WHERE pd.invoice_id = i.id AND pd.status = 'outstanding')")->fetch(PDO::FETCH_ASSOC); // 0 RWF invoices: nothing to collect; bills in Debt are counted apart
    $debtVisits = (int)$pdo->query("SELECT COUNT(DISTINCT i.visit_id) FROM patient_debts d JOIN invoices i ON i.id = d.invoice_id WHERE d.status = 'outstanding' AND i.status <> 'cancelled'")->fetchColumn();
    success(['opd' => (int)$row['opd'], 'hosp' => (int)$row['hosp'], 'debt' => $debtVisits]);
}

// ===== Cancel a visit from Invoicing (reception) =====
// Cancel: all the visit's invoices -> cancelled (out of the ledger), visit -> cancelled. It stays listed under Pending as
// "Cancelled" for 12 hours, when it can be reopened (invoices and visit back exactly as they were). After 12 hours it is final.
// Refused when any money was received on the visit (refund first) or an invoice was deferred to debt.
if (!function_exists('vc_hours')) { function vc_hours(): int { return 12; } }
if (!function_exists('vc_schema')) { function vc_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_cancellations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        visit_id INT NOT NULL,
        prev_status VARCHAR(20) NOT NULL,
        invoices TEXT NOT NULL,
        reason VARCHAR(255) NOT NULL,
        cancelled_by INT NULL,
        cancelled_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        reopened_by INT NULL,
        reopened_at DATETIME NULL,
        INDEX idx_vc_visit (visit_id),
        INDEX idx_vc_open (reopened_at, expires_at)
    )");
} }
if (!function_exists('vc_can')) { function vc_can(PDO $pdo): void {
    $roles = function_exists('lf_roles') ? lf_roles($pdo, (int)($_SESSION['user_id'] ?? 0)) : [];
    if (!array_intersect($roles, ['receptionist', 'cashier', 'admin', 'administrator'])) error('Only reception can cancel or reopen a visit', 403);
} }

if ($method === 'POST' && $action === 'cancel_visit') {
    vc_can($pdo); vc_schema($pdo);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $reason = trim((string)($input['reason'] ?? ''));
    if (!$visitId) error('visit_id required', 422);
    if ($reason === '') error('Give the reason for cancelling', 422);
    $v = $pdo->prepare("SELECT id, visit_no, status FROM visits WHERE id = ?");
    $v->execute([$visitId]);
    $visit = $v->fetch(PDO::FETCH_ASSOC);
    if (!$visit) error('Visit not found', 404);
    if ($visit['status'] === 'cancelled') error('This visit is already cancelled', 409);

    $iq = $pdo->prepare("SELECT id, status, paid_amount FROM invoices WHERE visit_id = ? AND status <> 'cancelled'");
    $iq->execute([$visitId]);
    $invs = $iq->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map('intval', array_column($invs, 'id'));
    if ($ids) {
        $in = implode(',', $ids);
        $money = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id IN ($in) AND status = 'completed'")->fetchColumn();
        if ($money > 0 || array_sum(array_map('floatval', array_column($invs, 'paid_amount'))) > 0)
            error('Money was already received on this visit (' . number_format($money) . ' RWF). Refund it first, then cancel.', 409);
        ensurePatientDebtsTable($pdo);
        if ((int)$pdo->query("SELECT COUNT(*) FROM patient_debts WHERE invoice_id IN ($in) AND status = 'outstanding'")->fetchColumn()
            + (int)$pdo->query("SELECT COUNT(*) FROM payment_records WHERE invoice_id IN ($in) AND status = 'pending'")->fetchColumn())
            error('An invoice of this visit was deferred (debt). Settle or remove the debt first.', 409);
    }

    $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $pdo->beginTransaction();
    try {
        if ($ids) $pdo->exec("UPDATE invoices SET status = 'cancelled' WHERE id IN (" . implode(',', $ids) . ")");
        $pdo->prepare("UPDATE visits SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW() WHERE id = ?")->execute([$uid, $visitId]);
        $pdo->prepare("INSERT INTO visit_cancellations (visit_id, prev_status, invoices, reason, cancelled_by, cancelled_at, expires_at)
                       VALUES (?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL " . vc_hours() . " HOUR))")
            ->execute([$visitId, $visit['status'], json_encode(array_map(fn($i) => ['id' => (int)$i['id'], 'status' => $i['status']], $invs)), mb_substr($reason, 0, 255), $uid]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Could not cancel: ' . $e->getMessage()); }
    foreach ($ids as $iid) fin_post_invoice_safe($pdo, $iid);   // cancelled invoices leave the ledger
    log_activity($pdo, 'UPDATE', 'visits', 'Visit cancelled from Invoicing: ' . $visit['visit_no'] . ' (' . count($ids) . ' invoice(s)) — ' . $reason, $visitId, $visit['visit_no']);
    success(['hours' => vc_hours()], 'Visit cancelled. It can be reopened for ' . vc_hours() . ' hours.');
}

if ($method === 'POST' && $action === 'reopen_visit') {
    vc_can($pdo); vc_schema($pdo);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $q = $pdo->prepare("SELECT c.*, v.visit_no, v.status vstatus, (c.expires_at > NOW()) still_open FROM visit_cancellations c JOIN visits v ON v.id = c.visit_id
                        WHERE c.visit_id = ? AND c.reopened_at IS NULL ORDER BY c.id DESC LIMIT 1");
    $q->execute([$visitId]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) error('No cancellation to reopen for this visit', 404);
    if (!(int)$c['still_open']) error('More than ' . vc_hours() . ' hours have passed: this cancellation is final and cannot be reopened.', 409);
    if ($c['vstatus'] !== 'cancelled') error('This visit is not cancelled any more', 409);

    $prev = json_decode($c['invoices'], true) ?: [];
    $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE invoices SET status = ? WHERE id = ? AND visit_id = ? AND status = 'cancelled'");
        foreach ($prev as $p) $up->execute([$p['status'], (int)$p['id'], $visitId]);
        $pdo->prepare("UPDATE visits SET status = ?, cancelled_by = NULL, cancelled_at = NULL WHERE id = ?")->execute([$c['prev_status'], $visitId]);
        $pdo->prepare("UPDATE visit_cancellations SET reopened_by = ?, reopened_at = NOW() WHERE id = ?")->execute([$uid, $c['id']]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); error('Could not reopen: ' . $e->getMessage()); }
    foreach ($prev as $p) fin_post_invoice_safe($pdo, (int)$p['id']);   // invoices back in the ledger
    log_activity($pdo, 'UPDATE', 'visits', 'Cancelled visit reopened: ' . $c['visit_no'], $visitId, $c['visit_no']);
    success(null, 'Visit reopened');
}

// Visits cancelled less than 12 hours ago (still reopenable), shown on top of the Pending list
if ($method === 'GET' && $action === 'cancelled_visits') {
    vc_schema($pdo);
    $where = ["c.reopened_at IS NULL", "c.expires_at > NOW()", "v.status = 'cancelled'"]; $params = [];
    if (($_GET['care'] ?? '') === 'hosp') $where[] = 'EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';
    elseif (($_GET['care'] ?? '') === 'opd') $where[] = 'NOT EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';
    $search = trim($_GET['search'] ?? '');
    if ($search !== '') { $where[] = "(p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_no LIKE ? OR v.visit_no LIKE ? OR p.phone LIKE ?)"; $s = "%$search%"; array_push($params, $s, $s, $s, $s, $s); }
    $st = $pdo->prepare("SELECT c.visit_id, c.reason, c.cancelled_at, c.invoices, TIMESTAMPDIFF(SECOND, NOW(), c.expires_at) AS seconds_left,
            v.visit_no, v.visit_date, v.payment_type AS visit_payment_type, p.id AS patient_id, p.first_name, p.last_name, p.patient_no, p.date_of_birth, p.phone AS patient_phone,
            TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS cancelled_by_name
        FROM visit_cancellations c JOIN visits v ON v.id = c.visit_id JOIN patients p ON p.id = v.patient_id LEFT JOIN users u ON u.id = c.cancelled_by
        WHERE " . implode(' AND ', $where) . " ORDER BY c.cancelled_at DESC LIMIT 200");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $tq = $pdo->prepare("SELECT COALESCE(SUM(total),0) FROM invoices WHERE id = ?");
    foreach ($rows as &$r) {
        $ids = array_map(fn($x) => (int)$x['id'], json_decode($r['invoices'], true) ?: []);
        $r['invoice_count'] = count($ids);
        $sum = 0; foreach ($ids as $iid) { $tq->execute([$iid]); $sum += (float)$tq->fetchColumn(); }
        $r['total_amount'] = round($sum);
        unset($r['invoices']);
    }
    unset($r);
    success($rows);
}

if ($method === 'GET' && $action === 'visits_billing') {
    $dateFrom  = $_GET['date_from'] ?? '';
    $dateTo    = $_GET['date_to']   ?? '';
    $statusFilter = $_GET['inv_status'] ?? 'pending'; // pending | paid | all
    $search    = trim($_GET['search'] ?? '');
    // view=overview: the single Invoicing list. Every visit of the period (also those with nothing billed yet), each with its
    // payment status: none (nothing to pay yet) / pending / partial / paid. Cancelled visits are listed apart (cancelled_visits).
    $overview  = ($_GET['view'] ?? '') === 'overview';
    if ($overview) $statusFilter = 'all';

    $where = ["v.visit_date >= '1970-01-01'"]; // always true base
    if ($overview) $where[] = "v.status <> 'cancelled'";
    $params = [];

    // a visit also matches when one of its invoices was created in the range (orders added on a later day)
    $vr = []; $ir = [];
    if ($dateFrom) { $vr[] = 'v.visit_date >= ?'; $ir[] = 'DATE(i.created_at) >= ?'; $params[] = $dateFrom; }
    if ($dateTo)   { $vr[] = 'v.visit_date <= ?'; $ir[] = 'DATE(i.created_at) <= ?'; $params[] = $dateTo; }
    if ($vr) {
        $where[] = '((' . implode(' AND ', $vr) . ') OR (' . implode(' AND ', $ir) . '))';
        $params = array_merge($params, array_slice($params, -count($vr))); // same values again for the invoice-date half
    }
    // care=opd|hosp: hospitalization = the visit had an admission (bed assignment); omitted = everything
    if (($_GET['care'] ?? '') === 'hosp') $where[] = 'EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';
    elseif (($_GET['care'] ?? '') === 'opd') $where[] = 'NOT EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';

    if ($statusFilter === 'pending') {
        $where[] = "i.status IN ('issued','partial','draft')";
    } elseif ($statusFilter === 'paid') {
        $where[] = "i.status = 'paid'";
    }

    if ($search) {
        $where[] = "(p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_no LIKE ? OR v.visit_no LIKE ? OR p.phone LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ?)";
        $s = "%$search%";
        $params = array_merge($params, [$s, $s, $s, $s, $s, $s, $s]);
    }

    $ws = 'WHERE ' . implode(' AND ', $where);

    $stmt = $pdo->prepare("
        SELECT
            v.id AS visit_id,
            v.visit_no,
            v.visit_date,
            v.visit_time,
            v.payment_type AS visit_payment_type,
            p.id AS patient_id,
            p.first_name,
            p.last_name,
            p.patient_no,
            p.date_of_birth,
            p.phone AS patient_phone,
            COALESCE(ic.name, ic2.name, ic3.name) AS company_name,
            COALESCE(
                MAX(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . "),
                MAX(COALESCE(ip_chk.copayment_percentage, ip2_chk.copayment_percentage, ip3_chk.copayment_percentage)),
                (SELECT copayment_percentage FROM insurance_packages WHERE company_id = COALESCE(ic.id, ic2.id, ic3.id) AND status = 'active' ORDER BY id ASC LIMIT 1),
                100
            ) AS copayment_percentage,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,''))),'') SEPARATOR ', ') AS created_by_name,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))),'') SEPARATOR ', ') AS payment_received_by_name,
            COUNT(DISTINCT i.id) AS invoice_count,
            COALESCE(SUM(i.total), 0) AS total_amount,
            COALESCE(SUM(i.paid_amount), 0) AS total_paid,
            COALESCE(SUM(
                GREATEST(0,
                    ROUND(i.total * COALESCE(
                        ip_chk.copayment_percentage,
                        ip2_chk.copayment_percentage,
                        ip3_chk.copayment_percentage,
                        (SELECT copayment_percentage FROM insurance_packages WHERE company_id = COALESCE(ic.id, ic2.id, ic3.id) AND status = 'active' ORDER BY id ASC LIMIT 1),
                        100
                    ) / 100, 0)
                    - ROUND(i.paid_amount, 0)
                )
            ), 0) AS total_balance
        FROM visits v
        JOIN patients p ON p.id = v.patient_id
        " . ($overview ? 'LEFT JOIN' : 'JOIN') . " invoices i ON i.visit_id = v.id AND i.status != 'cancelled'
        LEFT JOIN users uc ON uc.id = i.created_by
        LEFT JOIN users ur ON ur.id = i.payment_received_by
        LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id AND pi.patient_id = v.patient_id
        LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
        LEFT JOIN insurance_packages ip_chk ON ip_chk.id = pi.package_id
        LEFT JOIN patient_insurance pi2 ON pi2.id = (SELECT x2.id FROM patient_insurance x2 WHERE x2.patient_id = v.patient_id AND x2.company_id = v.insurance_id ORDER BY x2.is_primary DESC, x2.id DESC LIMIT 1) AND pi.id IS NULL
        LEFT JOIN insurance_companies ic2 ON ic2.id = pi2.company_id AND pi.id IS NULL
        LEFT JOIN insurance_packages ip2_chk ON ip2_chk.id = pi2.package_id AND pi.id IS NULL
        LEFT JOIN patient_insurance pi3 ON pi3.patient_id = v.patient_id AND pi3.is_primary = 1 AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_companies ic3 ON ic3.id = pi3.company_id AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_packages ip3_chk ON ip3_chk.id = pi3.package_id AND pi.id IS NULL AND pi2.id IS NULL
        $ws
        GROUP BY v.id, v.visit_no, v.visit_date, v.visit_time, v.payment_type, p.id, p.first_name, p.last_name, p.patient_no, p.date_of_birth, p.phone, ic.name, ic2.name, ic3.name, ic.id, ic2.id, ic3.id
        " . ($overview ? '' : 'HAVING COUNT(DISTINCT i.id) > 0') . "
        ORDER BY v.visit_date DESC, v.visit_time DESC, v.id DESC
        LIMIT 500
    ");
    $stmt->execute($params);
    $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Invoices deferred (Finance debt or unpaid record) belong in the Deferred tab, not Pending
    ensurePatientDebtsTable($pdo);
    $deferredStmt = $pdo->prepare("SELECT (SELECT COUNT(*) FROM patient_debts WHERE invoice_id=? AND status='outstanding')
                                        + (SELECT COUNT(*) FROM payment_records WHERE invoice_id=? AND status='pending')");

    // Recalculate total_balance for each visit using invoice items
    foreach ($visits as &$visit) {
        $visitBalance = 0;
        $untouchedBalance = 0; // invoices with no payment yet — what the Pending tab shows
        $zeroBilled = 0; // unpaid invoices billed at 0 RWF: still listed so staff can see them
        $coveredAmount = 0; $covered = 0; // fully insurance-covered invoices waiting for staff confirmation
        // Get all invoices for this visit with copayment info
        $invStmt = $pdo->prepare("
            SELECT i.id, i.payment_type, i.total, i.paid_amount, i.balance, i.insurance_id, i.status, i.beri_share, '' AS company_name,
                   COALESCE(
                        " . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . ",
                        ip.copayment_percentage,
                        ip2.copayment_percentage,
                        ip3.copayment_percentage,
                        (SELECT copayment_percentage FROM insurance_packages WHERE company_id = COALESCE(ic.id, ic2.id, ic3.id) AND status = 'active' ORDER BY id ASC LIMIT 1),
                        100
                    ) as copayment_percentage
            FROM invoices i
            LEFT JOIN patient_insurance pi ON pi.id = i.insurance_id AND pi.patient_id = i.patient_id
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
            LEFT JOIN patient_insurance pi2 ON pi2.id = (SELECT x2.id FROM patient_insurance x2 WHERE x2.patient_id = i.patient_id AND x2.company_id = i.insurance_id ORDER BY x2.is_primary DESC, x2.id DESC LIMIT 1) AND pi.id IS NULL
            LEFT JOIN insurance_companies ic2 ON ic2.id = pi2.company_id AND pi.id IS NULL
            LEFT JOIN insurance_packages ip2 ON ip2.id = pi2.package_id AND pi.id IS NULL
            LEFT JOIN patient_insurance pi3 ON pi3.patient_id = i.patient_id AND pi3.is_primary = 1 AND pi.id IS NULL AND pi2.id IS NULL
            LEFT JOIN insurance_companies ic3 ON ic3.id = pi3.company_id AND pi.id IS NULL AND pi2.id IS NULL
            LEFT JOIN insurance_packages ip3 ON ip3.id = pi3.package_id AND pi.id IS NULL AND pi2.id IS NULL
            WHERE i.visit_id = ? AND i.status IN ('issued','partial','draft')
        ");
        $invStmt->execute([$visit['visit_id']]);
        $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($invoices as &$bInv) beri_invoice_view($pdo, $bInv);
        unset($bInv);
        if (array_filter($invoices, fn($x) => (float)$x['beri_share'] > 0)) $visit['company_name'] = beri_payer_label($pdo, $visit['company_name']);
        if (isset($invoices[0]['copayment_percentage'])) {
            $visit['copayment_percentage'] = $invoices[0]['copayment_percentage'];
        }
        
        foreach ($invoices as $inv) {
            $copayPct = floatval($inv['copayment_percentage'] ?? 100);
            $isInsurance = ($inv['payment_type'] === 'insurance' || $inv['payment_type'] === 'mixed');

            if ((float)$inv['total'] <= 0 && $inv['status'] !== 'paid') $zeroBilled++;
            $patientShare = invoicePatientShare($pdo, (int)$inv['id'], $isInsurance ? $copayPct : 100, (float)$inv['total']);

            // Insurance covers everything → patient owes nothing, but the invoice stays Pending until staff confirms it (confirm_covered)
            if ($isInsurance && $patientShare <= 0 && (float)$inv['total'] > 0) { $covered++; $coveredAmount += (float)$inv['total']; continue; }
            
            // Get total paid including write-offs (they reduce patient balance)
            $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM payment_records WHERE invoice_id = ? AND status IN ('completed', 'written_off')");
            $payStmt->execute([$inv['id']]);
            $totalPaid = round(floatval($payStmt->fetchColumn()));
            
            $itemBal = round($patientShare) - $totalPaid;
            if ($itemBal <= 1.05 || $inv['status'] === 'paid') $itemBal = 0;
            $visitBalance += max(0, $itemBal);
            $deferredStmt->execute([$inv['id'], $inv['id']]);
            if (!(int)$deferredStmt->fetchColumn()) $untouchedBalance += max(0, $itemBal);
        }

        // Bills in Debt are not Pending: they are listed and paid under Debt
        $visit['debt_amount'] = round(visitDebt($pdo, (int)$visit['visit_id']));
        $visit['total_balance'] = max(0, round($visitBalance) - $visit['debt_amount']);
        $visit['pending_balance'] = round($untouchedBalance);
        $visit['zero_billed'] = $zeroBilled;
        $visit['covered'] = $covered;
        $visit['covered_amount'] = round($coveredAmount);
        // medication / lab lines still at 0 RWF on an unpaid invoice (price to be set in Invoicing)
        $zq = $pdo->prepare("SELECT COUNT(*) FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.visit_id = ? AND i.status IN ('issued','partial','draft') AND ii.category IN ('pharmacy','lab','laboratory','procedure','radiology','imaging','nursing','emergency') AND ii.unit_price <= 0");
        $zq->execute([$visit['visit_id']]);
        $visit['zero_items'] = (int)$zq->fetchColumn();
        if ($overview) {
            // What was paid on the visit, and what was handed to Finance / left unpaid (deferred)
            $pq = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN pr.status = 'completed' THEN pr.amount_paid END), 0) AS paid,
                    COUNT(CASE WHEN pr.status IN ('pending','written_off') THEN 1 END) AS deferred_records
                FROM payment_records pr JOIN invoices i ON i.id = pr.invoice_id WHERE i.visit_id = ? AND i.status <> 'cancelled'");
            $pq->execute([$visit['visit_id']]);
            $pr = $pq->fetch(PDO::FETCH_ASSOC);
            $paidSum = round((float)$pr['paid'] ?: (float)$visit['total_paid']);
            $inDebt = $visit['debt_amount'] > 0;
            $deferred = (int)$pr['deferred_records'] > 0;
            $toCollect = (float)$visit['total_balance'] > 1.05 || $visit['covered'] > 0 || $visit['zero_items'] > 0;
            if ($inDebt && !$toCollect) $st = 'debt';
            elseif (!(int)$visit['invoice_count'] || (!$toCollect && (float)$visit['total_amount'] <= 0 && $paidSum <= 0)) $st = 'none';
            elseif ($toCollect) $st = ($paidSum > 0 || $deferred) ? 'partial' : 'pending';
            else $st = $deferred ? 'partial' : 'paid';
            $visit['pay_status'] = $st;
            $visit['paid_sum'] = $paidSum;
            $visit['deferred'] = $deferred || $inDebt ? 1 : 0;
        }
    }
    if ($overview) success(array_values($visits));

    // Filter out visits with zero balance
    $visits = array_filter($visits, function($v) {
        return floatval($v['total_balance']) > 1.05 || $v['zero_billed'] > 0 || $v['covered'] > 0 || ($v['zero_items'] ?? 0) > 0;
    });
    
    success(array_values($visits));
}

// ===== POST action=add_debt {visit_id, invoice_ids[], note}: reception (or admin) puts unpaid bills of a visit in Debt =====
// Their exams / medicines go ahead at once (approved_at, read by payStatusSql) and they leave Pending until paid.
// Only the bills that exist now: what is ordered later gets its own bill and is Pending again.
if ($method === 'POST' && $action === 'add_debt') {
    if (!invCanEditPaid($pdo)) error('Only the receptionist or an administrator can add a patient to Debt.', 403);
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $debtVisit = (int)($in['visit_id'] ?? 0);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['invoice_ids'] ?? [])))));
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 200);
    if (!$debtVisit || !$ids) error('Select at least one bill to add to Debt.', 422);
    if (mb_strlen($note) < 3) error('Write why the patient pays later.', 422);
    sort($ids);
    ensurePatientDebtsTable($pdo);      // DDL: before the transaction
    ensureInvoiceEditLogsTable($pdo);
    $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $uName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? '')) ?: ('User #' . $uid);
    $pdo->beginTransaction();
    try {
        $sum = 0; $nos = [];
        foreach ($ids as $invId) {
            $q = $pdo->prepare("SELECT id, invoice_no, status, visit_id, patient_id FROM invoices WHERE id = ? FOR UPDATE");
            $q->execute([$invId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['visit_id'] !== $debtVisit) throw new RuntimeException('A selected bill is not part of this visit. Reload the page.');
            if ($row['status'] === 'cancelled') throw new RuntimeException("{$row['invoice_no']} is cancelled.");
            if (invoiceInDebt($pdo, $invId)) throw new RuntimeException("{$row['invoice_no']} is already in Debt.");
            if ($row['status'] !== 'paid') recalcInvoice($pdo, $invId);   // the patient's share as of now
            $q = $pdo->prepare("SELECT balance FROM invoices WHERE id = ?");
            $q->execute([$invId]);
            $amount = round((float)$q->fetchColumn());
            if ($row['status'] === 'paid' || $amount <= 0) throw new RuntimeException("{$row['invoice_no']} has nothing left to pay.");
            $z = $pdo->prepare("SELECT description FROM invoice_items WHERE invoice_id = ? AND unit_price <= 0 AND category IN ('pharmacy','lab','laboratory','procedure','radiology','imaging','nursing','emergency') LIMIT 1");
            $z->execute([$invId]);
            if (($noPrice = $z->fetchColumn()) !== false) throw new RuntimeException("Set the price of \"$noPrice\" on {$row['invoice_no']} first.");
            $pdo->prepare("INSERT INTO patient_debts (invoice_id, patient_id, amount, transferred_by, note) VALUES (?,?,?,?,?)")
                ->execute([$invId, (int)$row['patient_id'], $amount, $uid, $note]);
            $pdo->prepare("UPDATE invoices SET approved_by = ?, approved_at = NOW(), approval_note = ? WHERE id = ?")->execute([$uid, 'Debt: ' . $note, $invId]);
            $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute([$invId, $uid, $uName, 'add_debt', 'Added to Debt: ' . number_format($amount) . ' RWF', $note, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
            $sum += $amount; $nos[] = $row['invoice_no'];
        }
        // a visit that was only finished (not closed) is open again: it cannot end while money is owed
        $pdo->prepare("UPDATE visits SET status = 'in_progress' WHERE id = ? AND status = 'completed' AND consultation_status = 'done' AND closed_at IS NULL")->execute([$debtVisit]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) throw $e;
        error($e->getMessage() . ' Nothing was added to Debt.', 409);
    }
    success(['amount' => $sum, 'invoices' => $nos], number_format($sum) . ' RWF added to Debt (' . implode(', ', $nos) . ').');
}

// ===== Revert to Pending (administrators; a receptionist / cashier only a paid consultation invoice, never a bill in Debt) =====
// A visit is usually paid in one go ("Pay all" makes one payment per invoice), so the screen offers all its paid invoices.
// GET  action=revert_preview&invoice_id : the invoices of that visit that have a payment to undo
// POST action=revert_payment {invoice_id, invoice_ids?, reason} : undo them together, or none of them
if (in_array($_GET['action'] ?? '', ['revert_preview', 'revert_payment'], true)) {
    require_once __DIR__ . '/../../includes/payment_revert.php';
    $revAdmin = isUserAdmin($pdo);
    if (!$revAdmin && !revertIsDesk($pdo)) error('Only an administrator can revert a paid invoice.', 403);
    // Receptionist / cashier: only the paid consultation invoices of the visit
    $revList = function (int $id) use ($pdo, $revAdmin): array {
        $rows = revertableInvoices($pdo, $id);
        return $revAdmin ? $rows : array_values(array_filter($rows, fn($r) => revertDeskAllowed($pdo, $r)));
    };

    ensurePatientDebtsTable($pdo);
    if ($method === 'GET') success($revList((int)($_GET['invoice_id'] ?? 0)));

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invoiceId = (int)($input['invoice_id'] ?? 0);
    $reason = trim($input['reason'] ?? '');
    if (!$invoiceId) error('invoice_id is required', 422);
    if ($reason === '') error('A reason / description for reverting this invoice is required.', 422);

    $q = $pdo->prepare("SELECT p.patient_no, i.invoice_no FROM invoices i JOIN patients p ON p.id = i.patient_id WHERE i.id = ?");
    $q->execute([$invoiceId]);
    $head = $q->fetch(PDO::FETCH_ASSOC);
    if (!$head) error('Invoice not found', 404);

    $ids = array_values(array_unique(array_map('intval', (array)($input['invoice_ids'] ?? [$invoiceId]))));
    $allowed = array_map('intval', array_column($revList($invoiceId), 'id'));
    if (!$revAdmin && array_diff($ids, $allowed))
        error('Receptionist and cashier can only revert a paid consultation invoice (not one in Debt). Ask an administrator for the others.', 403);
    if (!$allowed || $ids === [$invoiceId] && !in_array($invoiceId, $allowed, true)) error('This invoice has no payment to revert — it is already pending.', 422);
    if (!$ids) error('Select at least one invoice to revert.', 422);
    if (array_diff($ids, $allowed)) error('A selected invoice changed or is not part of this visit. Reload the page: nothing was reverted.', 409);
    sort($ids);

    revertPrepare($pdo);
    $userName = $_SESSION['user_name'] ?? ($_SESSION['name'] ?? ($_SESSION['username'] ?? 'Admin'));
    $pdo->beginTransaction();
    try {
        $done = [];
        foreach ($ids as $rid) $done[] = revertInvoicePayment($pdo, $rid, $reason, (int)($_SESSION['user_id'] ?? 0) ?: null, $userName);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error('Failed to revert, nothing was changed: ' . $e->getMessage(), $e instanceof RuntimeException && !($e instanceof PDOException) ? 409 : 500);
    }
    $due = array_sum(array_column($done, 'restored_balance'));
    success([
        'invoice_id' => $invoiceId,
        'invoice_no' => $head['invoice_no'],
        'patient_no' => $head['patient_no'],
        'status' => 'issued',
        'restored_balance' => $due,
        'invoices' => $done,
    ], count($done) . ' invoice(s) reverted to pending: ' . implode(', ', array_column($done, 'invoice_no')) . '. ' . number_format($due) . ' RWF to collect again.');
}

// POST action=confirm_covered {invoice_id}: staff confirms a fully insurance-covered invoice (patient owes 0) → Paid
if ($method === 'POST' && $action === 'confirm_covered') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $q = $pdo->prepare("SELECT id, patient_id, insurance_id, payment_type, total, status FROM invoices WHERE id = ?");
    $q->execute([(int)($input['invoice_id'] ?? 0)]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) error('Invoice not found', 404);
    if (!in_array($inv['status'], ['issued', 'partial', 'draft'], true)) error('Invoice is not pending', 409);
    $isIns = in_array($inv['payment_type'], ['insurance', 'mixed'], true) && (int)$inv['insurance_id'];
    $copay = $isIns ? invoiceCopay($pdo, (int)$inv['id']) : 100;
    if (!$isIns || invoicePatientShare($pdo, (int)$inv['id'], $copay, (float)$inv['total']) > 1.05) error('Patient still owes a share on this invoice', 409);
    $pdo->prepare("UPDATE invoices SET balance = 0, status = 'paid' WHERE id = ?")->execute([$inv['id']]);
    success(null, 'Invoice confirmed as paid');
}

// ===== GET services catalog =====
if ($method === 'GET' && $action === 'services') {
    $cat    = $_GET['category'] ?? '';
    $search = trim($_GET['search'] ?? '');
    $where  = []; $params = [];
    
    // Map category names to speciality patterns
    if ($cat) {
        $labSpecialities = ['Bacteriology','BIOCHEMISTRY','Hematology','Immuno-Serology','SEROLOGY','Parasitology','Molecular','Anatomical Pathology','Blood Transfusion','Laboratory'];
        if (strpos($cat, ',') !== false) {
            $cats = array_map('trim', explode(',', $cat));
            $likeClauses = [];
            foreach ($cats as $c) {
                if ($c === 'lab' || $c === 'laboratory') {
                    $labPlaceholders = implode(',', array_fill(0, count($labSpecialities), '?'));
                    $likeClauses[] = "s.speciality IN ($labPlaceholders)";
                    $params = array_merge($params, $labSpecialities);
                } elseif ($c === 'radiology' || $c === 'imaging') {
                    $likeClauses[] = "s.speciality LIKE 'Imaging%'";
                } else {
                    $likeClauses[] = "s.speciality LIKE ?";
                    $params[] = "%$c%";
                }
            }
            $where[] = '(' . implode(' OR ', $likeClauses) . ')';
        } else {
            if ($cat === 'lab' || $cat === 'laboratory') {
                $labPlaceholders = implode(',', array_fill(0, count($labSpecialities), '?'));
                $where[] = "s.speciality IN ($labPlaceholders)";
                $params = array_merge($params, $labSpecialities);
            } elseif ($cat === 'radiology' || $cat === 'imaging') {
                $where[] = "s.speciality LIKE 'Imaging%'";
            } else {
                $where[] = 's.speciality LIKE ?'; $params[] = "%$cat%";
            }
        }
    }
    if ($search) { $where[] = '(s.procedure_name LIKE ? OR s.ichi_code LIKE ? OR s.rhic LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; }
    $where[] = 's.is_active = 1';
    if (wantsPricedOnly()) $where[] = catalogPricedSql('s');   // doctors' / nurses' lists: nothing without a price
    $ws = $where ? 'WHERE '.implode(' AND ',$where) : '';
    
    // Get hospital facility category for pricing
    $facilityCategory = 'primary';
    try {
        $fcStmt = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key='facility_category' LIMIT 1");
        $fc = $fcStmt->fetchColumn();
        if ($fc) $facilityCategory = $fc;
    } catch(Exception $e) {}
    
    $priceCol = $facilityCategory === 'tertiary' ? 'tertiary_health_facility' : ($facilityCategory === 'secondary' ? 'secondary_health_facility' : 'primary_health_facility');
    // Foreign-tariff visit (visit_id) or tariff chosen at reception (tariff): list that tariff's prices
    $tariff = visitForeignTariff($pdo, (int)($_GET['visit_id'] ?? 0)) ?? ($_GET['tariff'] ?? 'rwanda');
    $priceSql = isset(FOREIGN_TARIFFS[$tariff]) ? tariffPriceSql($pdo, $tariff, 's') : "s.$priceCol";

    $stmt = $pdo->prepare("SELECT s.id, s.procedure_name AS name, s.ichi_code AS code, s.speciality AS category, $priceSql AS unit_price, s.rhic FROM service_catalog s $ws ORDER BY s.speciality, s.procedure_name LIMIT 2000");
    $stmt->execute($params);
    success($stmt->fetchAll());
}

// ===== GET invoice list or single =====
// ===== GET rule_price: the price a catalog service will be billed at on this visit (insurer's price or self-pay), same rule as invoice creation =====
if ($method === 'GET' && $action === 'rule_price') {
    $visitId = (int)($_GET['visit_id'] ?? 0); $serviceId = (int)($_GET['service_id'] ?? 0);
    if (!$visitId || !$serviceId) error('visit_id and service_id are required', 422);
    $v = $pdo->prepare("SELECT patient_id, payment_type, insurance_id FROM visits WHERE id = ?");
    $v->execute([$visitId]);
    $v = $v->fetch();
    if (!$v) error('Visit not found', 404);
    $insured = in_array($v['payment_type'], ['insurance', 'mixed'], true) && $v['insurance_id'] && !visitForeignTariff($pdo, $visitId);
    $ins = (int)($_GET['insurance_id'] ?? 0) ?: (int)$v['insurance_id'];
    $price = billRulePrice($pdo, $serviceId, $insured ? $ins : 0, $visitId, (int)$v['patient_id']);
    $agreed = false;
    if ($insured) { $q = $pdo->prepare("SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = ? AND price > 0 LIMIT 1"); $q->execute([$serviceId, $ins]); $agreed = (bool)$q->fetchColumn(); }
    success(['price' => $price, 'insured' => (bool)$insured, 'agreed' => $agreed]);
}

if ($method === 'GET' && $action !== 'services') {
    if ($id) {
        $stmt = $pdo->prepare("
            SELECT i.*, 
                   TRIM(CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,''))) AS created_by_name,
                   TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))) AS payment_received_by_name,
                   p.first_name, p.last_name, p.patient_no, p.date_of_birth, p.gender, p.phone, p.national_id,
                   v.visit_no, v.visit_date, v.visit_type,
                   COALESCE(ic.name, ic2.name, ic3.name) AS company_name,
                   COALESCE(ip.name, ip2.name, ip3.name) AS package_name,
                   COALESCE(" . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . ", ip.copayment_percentage, ip2.copayment_percentage, ip3.copayment_percentage, 100) AS copayment_percentage
            FROM invoices i
            JOIN patients p ON p.id=i.patient_id
            JOIN visits v ON v.id=i.visit_id
            LEFT JOIN users uc ON uc.id=i.created_by
            LEFT JOIN users ur ON ur.id=i.payment_received_by
            LEFT JOIN patient_insurance pi ON pi.id=i.insurance_id AND pi.patient_id=i.patient_id
            LEFT JOIN insurance_companies ic ON ic.id=pi.company_id
            LEFT JOIN insurance_packages ip ON ip.id=pi.package_id
            LEFT JOIN patient_insurance pi2 ON pi2.id = (SELECT x2.id FROM patient_insurance x2 WHERE x2.patient_id = i.patient_id AND x2.company_id = i.insurance_id ORDER BY x2.is_primary DESC, x2.id DESC LIMIT 1) AND pi.id IS NULL
            LEFT JOIN insurance_companies ic2 ON ic2.id=pi2.company_id AND pi.id IS NULL
            LEFT JOIN insurance_packages ip2 ON ip2.id=pi2.package_id AND pi.id IS NULL
            LEFT JOIN patient_insurance pi3 ON pi3.patient_id=i.patient_id AND pi3.is_primary=1 AND pi.id IS NULL AND pi2.id IS NULL
            LEFT JOIN insurance_companies ic3 ON ic3.id=pi3.company_id AND pi.id IS NULL AND pi2.id IS NULL
            LEFT JOIN insurance_packages ip3 ON ip3.id=pi3.package_id AND pi.id IS NULL AND pi2.id IS NULL
            WHERE i.id=?");
        $stmt->execute([$id]);
        $inv = $stmt->fetch();
        if (!$inv) error('Invoice not found',404);
        $iStmt = $pdo->prepare("SELECT ii.*, s.ichi_code AS service_code, s.procedure_name AS service_name FROM invoice_items ii LEFT JOIN service_catalog s ON s.id=ii.service_id WHERE ii.invoice_id=? ORDER BY ii.id");
        $iStmt->execute([$id]);
        $inv['items'] = $iStmt->fetchAll();
        beri_invoice_view($pdo, $inv);
        $inv['patient_share'] = beri_patient_due($pdo, (int)$id, itemsPatientShare($inv['items'], in_array($inv['payment_type'], ['insurance','mixed']) ? (float)$inv['copayment_percentage'] : 100, (float)$inv['total'], !empty($inv['discount_spread'])));
        // Attach payment_records for paid/deferred breakdown
        $prStmt = $pdo->prepare("
            SELECT pr.amount_paid, pr.payment_method, pr.payment_date, pr.receipt_number, pr.status, pr.created_by,
                   TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS received_by_name
            FROM payment_records pr
            LEFT JOIN users u ON u.id = pr.created_by
            WHERE pr.invoice_id=? ORDER BY pr.id ASC
        ");
        $prStmt->execute([$id]);
        $records = $prStmt->fetchAll();
        $inv['payment_records'] = $records;
        if (count($records)) {
            $completedRecords = array_values(array_filter($records, function($r) { return $r['status'] === 'completed'; }));
            $inv['paid_amount']   = round(array_sum(array_column($completedRecords, 'amount_paid')));
            $inv['unpaid_amount'] = round(array_sum(array_column(array_filter($records, function($r) { return $r['status'] === 'pending'; }),   'amount_paid')));
            if (empty($inv['payment_received_by_name']) && count($completedRecords) > 0) {
                $lastRec = end($completedRecords);
                if (!empty($lastRec['received_by_name'])) {
                    $inv['payment_received_by_name'] = $lastRec['received_by_name'];
                }
            }
        } else {
            $inv['paid_amount']   = round((float)$inv['paid_amount']);
            $inv['unpaid_amount'] = 0;
        }
        $inv['total']    = round((float)$inv['total']);
        $inv['subtotal'] = round((float)$inv['subtotal']);
        $inv['balance']  = round((float)$inv['balance']);
        if ($inv['status'] === 'paid' || ($inv['balance'] <= 1.05 && ($inv['paid_amount'] > 0 || ($inv['payment_type'] === 'insurance' && floatval($inv['copayment_percentage']) == 0)))) {
            $inv['balance'] = 0;
        }
        success($inv);
    }
    $visitId   = isset($_GET['visit_id'])   ? (int)$_GET['visit_id']   : 0;
    $patientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
    $status    = $_GET['status'] ?? '';
    $dateFrom  = $_GET['date_from'] ?? '';
    $dateTo    = $_GET['date_to']   ?? '';
    $where=[]; $params=[];
    if ($visitId)   { $where[]='i.visit_id=?';   $params[]=$visitId; }
    if ($patientId) { $where[]='i.patient_id=?';  $params[]=$patientId; }
    if ($status === 'pending') {
        $where[] = "i.status IN ('issued','partial','draft')";
    } elseif ($status && $status !== 'all') {
        $where[] = 'i.status=?';
        $params[] = $status;
    }
    if ($status !== 'cancelled') $where[] = "i.status != 'cancelled'"; // cancelled invoices only on explicit request
    // deferred=1: the Debt page, bills in Debt (or left unpaid / partly written off in the past)
    if (!empty($_GET['deferred'])) {
        ensurePatientDebtsTable($pdo);
        $where[] = "i.status <> 'paid' AND (EXISTS (SELECT 1 FROM patient_debts pd WHERE pd.invoice_id = i.id AND pd.status = 'outstanding')
                    OR EXISTS (SELECT 1 FROM payment_records dr WHERE dr.invoice_id = i.id AND dr.status IN ('pending','written_off')))";
    }
    // Server-side date range filter on visit_date
    // a visit also matches when the invoice was created or paid in the range (billed/paid days after the visit)
    // search = patient name / no / phone, visit no, invoice no, staff name: looks through ALL dates (the date range is ignored)
    $invQ = trim((string)($_GET['search'] ?? ''));
    if ($invQ !== '') {
        $l = '%' . addcslashes($invQ, '%_\\') . '%';
        $where[] = "(CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR p.patient_no LIKE ? OR p.phone LIKE ? OR v.visit_no LIKE ? OR i.invoice_no LIKE ?
                    OR CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,'')) LIKE ? OR CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,'')) LIKE ?)";
        array_push($params, $l, $l, $l, $l, $l, $l, $l, $l);
        $dateFrom = $dateTo = '';
    }
    $vr = []; $ir = []; $pr = []; $dp = [];
    if ($dateFrom) { $vr[] = 'v.visit_date >= ?'; $ir[] = 'DATE(i.created_at) >= ?'; $pr[] = 'pr.payment_date >= ?'; $dp[] = $dateFrom; }
    if ($dateTo)   { $vr[] = 'v.visit_date <= ?'; $ir[] = 'DATE(i.created_at) <= ?'; $pr[] = 'pr.payment_date <= ?'; $dp[] = $dateTo; }
    if ($vr) {
        $where[] = '((' . implode(' AND ', $vr) . ') OR (' . implode(' AND ', $ir) . ') OR EXISTS (SELECT 1 FROM payment_records pr WHERE pr.invoice_id = i.id AND ' . implode(' AND ', $pr) . '))';
        $params = array_merge($params, $dp, $dp, $dp);
    }
    if (($_GET['care'] ?? '') === 'hosp') $where[] = 'EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';
    elseif (($_GET['care'] ?? '') === 'opd') $where[] = 'NOT EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id)';
    ensureVisitInsurers($pdo);
    $ws = $where ? 'WHERE '.implode(' AND ',$where) : '';
    $stmt = $pdo->prepare("
        SELECT i.id,i.invoice_no,i.visit_id,
               IF(EXISTS(SELECT 1 FROM bed_assignments b WHERE b.visit_id=i.visit_id AND COALESCE(b.assigned_at,b.created_at) <= i.created_at),'hosp','opd') AS care,i.patient_id,i.payment_type,i.beri_share,i.ins_assigned,i.rate_due,i.insurer_paid_amount,i.subtotal,i.total,i.paid_amount,i.balance,i.status,i.created_at,i.insurance_id,
               i.payment_method,i.created_by,i.payment_received_by,
               TRIM(CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,''))) AS created_by_name,
               TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))) AS payment_received_by_name,
               p.first_name,p.last_name,p.patient_no,p.date_of_birth,p.gender,p.phone,p.national_id,
               v.visit_no,v.visit_date,v.visit_type,v.payment_type AS visit_payment_type,i.department_id,COALESCE(dp.name,vd.name) AS department_name,
               COALESCE(ic.name, ic2.name, ic3.name) AS company_name,
               COALESCE(ip.name, ip2.name, ip3.name) AS package_name,
               COALESCE(" . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . ", ip.copayment_percentage, ip2.copayment_percentage, ip3.copayment_percentage, (SELECT copayment_percentage FROM insurance_packages WHERE company_id = COALESCE(ic.id, ic2.id, ic3.id) AND status = 'active' ORDER BY id ASC LIMIT 1), 100) AS copayment_percentage,
               COALESCE(pi.member_number, pi2.member_number, pi3.member_number) AS membership_no
        FROM invoices i
        JOIN patients p ON p.id=i.patient_id
        JOIN visits v ON v.id=i.visit_id
        LEFT JOIN departments dp ON dp.id=i.department_id
        LEFT JOIN departments vd ON vd.id=v.department_id
        LEFT JOIN users uc ON uc.id=i.created_by
        LEFT JOIN users ur ON ur.id=i.payment_received_by
        LEFT JOIN patient_insurance pi ON pi.id=i.insurance_id AND pi.patient_id=i.patient_id
        LEFT JOIN insurance_companies ic ON ic.id=pi.company_id
        LEFT JOIN insurance_packages ip ON ip.id=pi.package_id
        LEFT JOIN patient_insurance pi2 ON pi2.id = (SELECT x2.id FROM patient_insurance x2 WHERE x2.patient_id = i.patient_id AND x2.company_id = i.insurance_id ORDER BY x2.is_primary DESC, x2.id DESC LIMIT 1) AND pi.id IS NULL
        LEFT JOIN insurance_companies ic2 ON ic2.id=pi2.company_id AND pi.id IS NULL
        LEFT JOIN insurance_packages ip2 ON ip2.id=pi2.package_id AND pi.id IS NULL
        LEFT JOIN patient_insurance pi3 ON pi3.patient_id=i.patient_id AND pi3.is_primary=1 AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_companies ic3 ON ic3.id=pi3.company_id AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_packages ip3 ON ip3.id=pi3.package_id AND pi.id IS NULL AND pi2.id IS NULL
        $ws ORDER BY v.visit_date DESC, i.created_at DESC LIMIT 1000");
    $stmt->execute($params);
    $invoiceRows = $stmt->fetchAll();

    // Attach payment_records to each invoice so UI can show paid vs unpaid breakdown
    $prStmt = $pdo->prepare("
        SELECT pr.amount_paid, pr.payment_method, pr.payment_date, pr.receipt_number, pr.status, pr.created_by,
               TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS received_by_name
        FROM payment_records pr
        LEFT JOIN users u ON u.id = pr.created_by
        WHERE pr.invoice_id=? ORDER BY pr.id ASC
    ");
    ensurePatientDebtsTable($pdo);
    $debtStmt = $pdo->prepare("SELECT COALESCE(SUM(d.amount),0) AS amount, MAX(d.transferred_at) AS at, MAX(d.note) AS note, MAX(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')))) AS by_name
        FROM patient_debts d LEFT JOIN users u ON u.id = d.transferred_by WHERE d.invoice_id=? AND d.status='outstanding'");
    foreach ($invoiceRows as &$invRow) {
        $prStmt->execute([(int)$invRow['id']]);
        $records = $prStmt->fetchAll();
        $invRow['payment_records'] = $records;
        // ?with_items=1: line items in this same response (callers used to fetch ?id=N per invoice)
        if (!empty($_GET['with_items'])) {
            $wiStmt = $wiStmt ?? $pdo->prepare("SELECT ii.*, s.ichi_code AS service_code, s.procedure_name AS service_name FROM invoice_items ii LEFT JOIN service_catalog s ON s.id=ii.service_id WHERE ii.invoice_id=? ORDER BY ii.id");
            $wiStmt->execute([(int)$invRow['id']]);
            $invRow['items'] = $wiStmt->fetchAll();
        }
        $debtStmt->execute([(int)$invRow['id']]);
        $dr = $debtStmt->fetch(PDO::FETCH_ASSOC);
        $invRow['debt_amount'] = round((float)$dr['amount']); // bill in Debt: who added it, when and why
        $invRow['debt_at'] = $dr['at']; $invRow['debt_by'] = $dr['by_name']; $invRow['debt_note'] = $dr['note'];
        beri_invoice_view($pdo, $invRow);
        $invRow['patient_share'] = invoicePatientShare($pdo, (int)$invRow['id'], in_array($invRow['payment_type'], ['insurance','mixed']) ? (float)$invRow['copayment_percentage'] : 100, (float)$invRow['total']);
        $completedRecords = array_values(array_filter($records, function($r) { return $r['status'] === 'completed'; }));
        if (count($records) > 0) {
            // Use payment_records as source of truth
            $invRow['paid_amount']       = round(array_sum(array_column($completedRecords, 'amount_paid')));
            $invRow['unpaid_amount']     = round(array_sum(array_column(array_filter($records, function($r) { return $r['status'] === 'pending'; }),     'amount_paid')));
            $invRow['writtenoff_amount'] = round(array_sum(array_column(array_filter($records, function($r) { return $r['status'] === 'written_off'; }), 'amount_paid')));
            if (empty($invRow['payment_received_by_name']) && count($completedRecords) > 0) {
                $lastRec = end($completedRecords);
                if (!empty($lastRec['received_by_name'])) {
                    $invRow['payment_received_by_name'] = $lastRec['received_by_name'];
                }
            }
        } else {
            // Legacy invoices with no payment_records rows — use invoice.paid_amount directly
            // Treat as completed if payment_method is not 'unpaid', otherwise as deferred
            $legacyMethod = $invRow['payment_method'] ?? '';
            if ($legacyMethod === 'unpaid') {
                $invRow['unpaid_amount'] = round((float)$invRow['paid_amount']);
                $invRow['paid_amount']   = 0;
            } else {
                $invRow['unpaid_amount'] = 0;
                $invRow['paid_amount']   = round((float)$invRow['paid_amount']);
            }
        }
        $invRow['total']    = round((float)$invRow['total']);
        $invRow['subtotal'] = round((float)$invRow['subtotal']);
        $invRow['balance']  = round((float)$invRow['balance']);
        if ($invRow['status'] === 'paid' || ($invRow['balance'] <= 1.05 && ($invRow['paid_amount'] > 0 || ($invRow['payment_type'] === 'insurance' && floatval($invRow['copayment_percentage']) == 0)))) {
            $invRow['balance'] = 0;
        }
    }
    unset($invRow);

    success($invoiceRows);
}

// ===== POST action=recalculate_visit — recalculate all invoices for a visit with correct insurance prices =====
if ($method === 'POST' && isset($_GET['action']) && $_GET['action'] === 'recalculate_visit') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    if (!$visitId || !$patientId) error('visit_id and patient_id required', 422);
    $onlyInvoice = (int)($input['invoice_id'] ?? 0); // optional: recalculate just this invoice
    // "Public" / "Private" / "Non-insured" label of a payer: the PRIVE insurer = self-pay
    $payerLabel = function ($insId, bool $insured) use ($pdo): string {
        if (!$insured || !$insId || (int)$insId === FIN_PRIVATE_INSURER) return 'Non-insured (self-pay)';
        $q = $pdo->prepare("SELECT name, tariff_group FROM insurance_companies WHERE id = ?");
        $q->execute([$insId]);
        $c = $q->fetch();
        return $c ? $c['name'] . ' (' . ($c['tariff_group'] === 'public' ? 'Public' : 'Private') . ' tariff)' : 'Unknown insurer #' . $insId;
    };
    $report = [];

    // "Apply insurance": switch an open self-pay visit to one of the patient's active insurers, then re-price only its unpaid invoices
    $applyCompanyId = (int)($input['apply_company_id'] ?? 0);
    $unpaidOnlySql = '';
    if ($applyCompanyId) {
        $chk = $pdo->prepare("SELECT v.status, v.payment_type, v.visit_no, (SELECT ic.name FROM patient_insurance pi JOIN insurance_companies ic ON ic.id = pi.company_id
                WHERE pi.patient_id = v.patient_id AND pi.company_id = ? AND pi.status = 'active' AND (pi.policy_end_date IS NULL OR pi.policy_end_date >= CURDATE()) LIMIT 1) AS company_name
            FROM visits v WHERE v.id = ? AND v.patient_id = ?");
        $chk->execute([$applyCompanyId, $visitId, $patientId]);
        $cv = $chk->fetch();
        if (!$cv) error('Visit not found', 404);
        if (!in_array($cv['status'], ['open', 'in_progress'], true)) error('Only open visits can be switched to insurance', 409);
        if ($cv['payment_type'] !== 'self_pay') error('Visit is not self-pay', 409);
        if (!$cv['company_name']) error('Patient has no active policy with this insurer', 422);
        $pdo->prepare("UPDATE visits SET payment_type = 'insurance', insurance_id = ?, insurance_status = 'valid', insurance_note = 'Insurance applied from invoicing' WHERE id = ?")->execute([$applyCompanyId, $visitId]);
        log_activity($pdo, 'UPDATE', 'invoices', 'Visit ' . $cv['visit_no'] . ' switched from self-pay to ' . $cv['company_name'] . '; unpaid invoices re-priced', $visitId, $cv['visit_no']);
        $unpaidOnlySql = " AND COALESCE(i.paid_amount,0) = 0 AND i.status NOT IN ('paid','cancelled','written_off')";
    }

    // Get visit info — strictly match patient_insurance for THIS patient
    $vStmt = $pdo->prepare("SELECT v.*,
               COALESCE(ic.id, ic2.id, ic3.id) AS company_id,
               COALESCE(ic.name, ic2.name, ic3.name) AS company_name,
               COALESCE(ip.copayment_percentage, ip2.copayment_percentage, ip3.copayment_percentage) AS copayment_percentage,
               COALESCE(pi.id, pi2.id, pi3.id) AS patient_insurance_id
        FROM visits v
        LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id AND pi.patient_id = v.patient_id
        LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
        LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
        LEFT JOIN patient_insurance pi2 ON pi2.id = (SELECT x2.id FROM patient_insurance x2 WHERE x2.patient_id = v.patient_id AND x2.company_id = v.insurance_id ORDER BY x2.is_primary DESC, x2.id DESC LIMIT 1) AND pi.id IS NULL
        LEFT JOIN insurance_companies ic2 ON ic2.id = pi2.company_id AND pi.id IS NULL
        LEFT JOIN insurance_packages ip2 ON ip2.id = pi2.package_id AND pi.id IS NULL
        LEFT JOIN patient_insurance pi3 ON pi3.patient_id = v.patient_id AND pi3.is_primary = 1 AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_companies ic3 ON ic3.id = pi3.company_id AND pi.id IS NULL AND pi2.id IS NULL
        LEFT JOIN insurance_packages ip3 ON ip3.id = pi3.package_id AND pi.id IS NULL AND pi2.id IS NULL
        WHERE v.id = ?");
    $vStmt->execute([$visitId]);
    $visit = $vStmt->fetch();
    if (!$visit) error('Visit not found', 404);

    $companyId = (int)($visit['company_id'] ?? 0);
    $patientInsuranceId = $visit['patient_insurance_id'] ?? null;
    $copayPct = visitRate($pdo, $visitId, (int)($patientInsuranceId ?: $visit['insurance_id'])) ?? getPatientCopayPercentage($pdo, $patientId, (int)($patientInsuranceId ?: $visit['insurance_id']));

    $isInsurance = ($visit['payment_type'] === 'insurance' || $visit['payment_type'] === 'mixed' || $companyId > 0);

    // Update the visit's insurance_id to match current patient insurance
    $correctInsId = $patientInsuranceId ?: $companyId;
    if ($isInsurance && $correctInsId && (int)$visit['insurance_id'] !== (int)$correctInsId) {
        $pdo->prepare("UPDATE visits SET insurance_id = ? WHERE id = ?")->execute([$correctInsId, $visitId]);
    }

    // Load all insurance_procedure_prices for this company
    $insPrices = [];
    if ($isInsurance && $companyId) {
        $ippStmt = $pdo->prepare("SELECT service_id, price FROM insurance_procedure_prices WHERE insurance_id = ?");
        $ippStmt->execute([$companyId]);
        foreach ($ippStmt->fetchAll() as $row) {
            $insPrices[(int)$row['service_id']] = (float)$row['price'];
        }
    }

    // Prices come from servicePrice(): insurer price, then Public/Private column; self-pay -> non-insured column
    $tariff = visitTariff($pdo, $visitId, $patientId);

    require_once __DIR__ . '/../../includes/physio_packages.php';   // a package the patient pays in advance keeps its price and stays Self Pay

    $updatedInvoices = 0;
    $updatedItems = 0;
    $removedItems = 0;
    $totalBefore = 0;
    $totalAfter = 0;

    $pdo->beginTransaction();
    try {
        // ===== Recalculate existing invoices (update prices, apply insurance, remove deleted items) =====
        // Fetch all existing invoices for this visit (needed for cleanup + recalc loop)
        $invStmt = $pdo->prepare("
            SELECT i.id, i.invoice_no, i.payment_type, i.paid_amount, i.balance,
                   i.insurance_id, i.total, i.discount, i.tax, i.status, i.department_id, i.created_at
            FROM invoices i
            WHERE i.visit_id = ? AND i.status <> 'cancelled'{$unpaidOnlySql}
              AND NOT EXISTS (SELECT 1 FROM physio_packages k WHERE k.invoice_id = i.id)
        ");
        $invStmt->execute([$visitId]);
        $invoices = $invStmt->fetchAll();
        // ===== CHECK EXECUTED DELETION REQUESTS =====
        // Remove invoice items linked to executed deletion requests for THIS visit only.
        // Only remove items when we can confirm the deletion belongs to this exact visit.
        
        // 1. Procedure deletions — SKIP. The execute action in deletion-requests.php
        //    already deletes the invoice_item directly when it executes a procedure deletion.
        //    No need to double-delete here.
        
        // 2. Lab order deletions — require visit_id match from entity_data (audit log)
        $labDelStmt = $pdo->prepare("
            SELECT dr.entity_id, dr.entity_name, dal.entity_data 
            FROM deletion_requests dr 
            LEFT JOIN deletion_audit_log dal ON dal.deletion_request_id = dr.id 
            WHERE dr.entity_type = 'lab_order' AND dr.status = 'executed'
        ");
        $labDelStmt->execute();
        $deletedLabOrders = $labDelStmt->fetchAll();
        
        foreach ($deletedLabOrders as $labOrder) {
            $labData = $labOrder['entity_data'] ? json_decode($labOrder['entity_data'], true) : null;
            
            // STRICT: skip if no entity_data (can't confirm visit_id)
            if (!$labData) continue;
            
            // STRICT: skip if visit_id doesn't match this visit
            $labVisitId = $labData['visit_id'] ?? null;
            if (!$labVisitId || (int)$labVisitId !== $visitId) continue;
            
            // Get the lab order description from the audit snapshot
            $labDescription = $labData['description'] ?? $labOrder['entity_name'] ?? '';
            if (!$labDescription) continue;
            
            // Try to find the invoice_item by service_id first (most precise)
            $labEntityId = (int)$labOrder['entity_id']; // This is the medical_orders.id
            $labServiceId = $labData['service_id'] ?? null;
            
            $matchedItems = [];
            
            if ($labServiceId) {
                // Best match: by service_id + visit_id + category
                $labItemStmt = $pdo->prepare("
                    SELECT ii.id FROM invoice_items ii 
                    JOIN invoices i ON i.id = ii.invoice_id 
                    WHERE i.visit_id = ? AND ii.service_id = ? 
                    AND ii.category IN ('lab', 'radiology', 'laboratory', 'procedure')
                ");
                $labItemStmt->execute([$visitId, $labServiceId]);
                $matchedItems = $labItemStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            
            // Fallback: exact description match (not LIKE/fuzzy)
            if (empty($matchedItems) && $labDescription) {
                $labItemStmt = $pdo->prepare("
                    SELECT ii.id FROM invoice_items ii 
                    JOIN invoices i ON i.id = ii.invoice_id 
                    WHERE i.visit_id = ? AND ii.description = ? 
                    AND ii.category IN ('lab', 'radiology', 'laboratory', 'procedure')
                ");
                $labItemStmt->execute([$visitId, $labDescription]);
                $matchedItems = $labItemStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            
            foreach ($matchedItems as $mi) {
                $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([$mi]);
                $removedItems++;
            }
        }
        
        // 3. Prescription deletions — require visit_id match from entity_data
        $rxDelStmt = $pdo->prepare("
            SELECT dr.entity_id, dr.entity_name, dal.entity_data 
            FROM deletion_requests dr 
            LEFT JOIN deletion_audit_log dal ON dal.deletion_request_id = dr.id 
            WHERE dr.entity_type = 'prescription' AND dr.status = 'executed'
        ");
        $rxDelStmt->execute();
        $deletedPrescriptions = $rxDelStmt->fetchAll();
        
        foreach ($deletedPrescriptions as $rxDel) {
            $rxData = $rxDel['entity_data'] ? json_decode($rxDel['entity_data'], true) : null;
            
            // STRICT: skip if no entity_data (can't confirm visit_id)
            if (!$rxData) continue;
            
            // STRICT: skip if visit_id doesn't match this visit
            $rxVisitId = $rxData['visit_id'] ?? null;
            if (!$rxVisitId || (int)$rxVisitId !== $visitId) continue;
            
            // Get item details from the audit data
            $rxItems = $rxData['items'] ?? [];
            
            if (!empty($rxItems)) {
                foreach ($rxItems as $rxItem) {
                    $itemId = $rxItem['item_id'] ?? null;
                    $drugName = $rxItem['name'] ?? $rxItem['item_name'] ?? $rxItem['drug_name'] ?? '';
                    if (!$itemId && !$drugName) continue;
                    
                    $matchedRxItems = [];
                    
                    // Best match: by item_id (service_id in invoice_items) + visit_id
                    if ($itemId) {
                        $rxInvStmt = $pdo->prepare("
                            SELECT ii.id FROM invoice_items ii 
                            JOIN invoices i ON i.id = ii.invoice_id 
                            WHERE i.visit_id = ? AND ii.service_id = ? 
                            AND ii.category IN ('medication', 'pharmacy', 'drug')
                        ");
                        $rxInvStmt->execute([$visitId, $itemId]);
                        $matchedRxItems = $rxInvStmt->fetchAll(PDO::FETCH_COLUMN);
                    }
                    
                    // Fallback: exact drug name match (not LIKE/fuzzy)
                    if (empty($matchedRxItems) && $drugName) {
                        $rxInvStmt = $pdo->prepare("
                            SELECT ii.id FROM invoice_items ii 
                            JOIN invoices i ON i.id = ii.invoice_id 
                            WHERE i.visit_id = ? AND ii.description = ? 
                            AND ii.category IN ('medication', 'pharmacy', 'drug')
                        ");
                        $rxInvStmt->execute([$visitId, $drugName]);
                        $matchedRxItems = $rxInvStmt->fetchAll(PDO::FETCH_COLUMN);
                    }
                    
                    foreach ($matchedRxItems as $rxItemId) {
                        $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([$rxItemId]);
                        $removedItems++;
                    }
                }
            }
            // NOTE: If no items in audit data AND no visit_id confirmed, we skip entirely.
            // This prevents accidental deletion of unrelated invoice items.
        }
        
        // Now clean up any invoices that lost all their items + fix journal entries
        foreach ($invoices as $inv) {
            $invoiceId = (int)$inv['id'];
            $remainStmt = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ?");
            $remainStmt->execute([$invoiceId]);
            $remaining = (int)$remainStmt->fetchColumn();
            
            if ($removedItems > 0) {
                // Same path as approved deletions: recalc share/balance/journal, or cancel (never erase) an emptied invoice
                $remaining === 0 ? cancelInvoice($pdo, $invoiceId, 'All items removed') : recalcInvoice($pdo, $invoiceId);
            }
        }
        
        // Re-fetch invoices after possible deletions
        $invStmt->execute([$visitId]);
        $invoices = $invStmt->fetchAll();

        $tariffSince = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key = 'tariff_applied_at'")->fetchColumn();
        foreach ($invoices as $inv) {
            $invoiceId = (int)$inv['id'];
            if ($onlyInvoice && $invoiceId !== $onlyInvoice) continue;
            $totalBefore += (float)$inv['total'];
            $rep = ['invoice_id' => $invoiceId, 'invoice_no' => $inv['invoice_no'], 'total_before' => (float)$inv['total'], 'balance_before' => (float)$inv['balance'],
                    'payer_before' => $payerLabel($inv['insurance_id'], in_array($inv['payment_type'], ['insurance', 'mixed'], true))];
            $rep += ['payer_after' => $rep['payer_before'], 'total_after' => $rep['total_before'], 'balance_after' => $rep['balance_before'], 'items' => []];
            // Invoices made before the current tariff keep their prices and payer
            if ($tariffSince && $inv['created_at'] < $tariffSince) { $totalAfter += (float)$inv['total']; $rep['note'] = 'Made before the new tariff: prices are locked'; $report[] = $rep; continue; }
            // Already-paid invoices keep their prices
            if ($inv['status'] === 'paid') { $totalAfter += (float)$inv['total']; $rep['note'] = 'Paid invoice: prices are locked'; $report[] = $rep; continue; }

            // Get items for this invoice
            $itemStmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
            $itemStmt->execute([$invoiceId]);
            $items = $itemStmt->fetchAll();

            // Items the cashier charged as private keep their price and stay with the patient
            if ($items && !array_filter($items, fn($x) => !(int)$x['is_private'])) { $totalAfter += (float)$inv['total']; $rep['note'] = 'Charged as private: not changed'; $report[] = $rep; continue; }
            $itemsChanged = false;
            foreach ($items as $item) {
                if ((int)$item['is_private']) continue;
                $serviceId = (int)($item['service_id'] ?? 0);
                $description = $item['description'] ?? '';
                // Consultation lines with a service_id are catalog services (insurer prices apply). Without one, the fee came from consultation_fees; name-matching it would re-price a small fee to a catalog price.
                if (!$serviceId && ($item['category'] ?? '') === 'consultation') {
                    // Same pick as bill_consultation_fee(): base_fee self-pay, insurance_fee insured
                    if (!preg_match('/^Consultation - (Initial|Follow_up|Emergency)$/', $description, $m)) continue;
                    $type = strtolower($m[1]);
                    $fq = $pdo->prepare("SELECT * FROM consultation_fees WHERE department_id=? AND consultation_type=? AND is_active=1 AND effective_from<=CURDATE() AND (effective_to IS NULL OR effective_to>=CURDATE()) ORDER BY effective_from DESC LIMIT 1");
                    $fq->execute([(int)$inv['department_id'], $type]);
                    $fee = $fq->fetch();
                    if (!$fee) continue; // no configured fee (auto-billing used a system default): keep current price
                    $newPrice = (float)(($isInsurance && $companyId !== FIN_PRIVATE_INSURER) ? $fee['insurance_fee'] : $fee['base_fee']);
                    if ($type === 'emergency') $newPrice += (float)($fee['emergency_surcharge'] ?? 0);
                    if ($newPrice > 0 && abs($newPrice - (float)$item['unit_price']) > 0.01) {
                        $newTotal = max(0, $newPrice - (float)$item['discount']);
                        $pdo->prepare("UPDATE invoice_items SET unit_price = ?, total = ? WHERE id = ?")->execute([$newPrice, $newTotal, $item['id']]);
                        $updatedItems++;
                        $itemsChanged = true;
                        $rep['items'][] = ['description' => $description, 'qty' => 1, 'price_before' => (float)$item['unit_price'], 'price_after' => $newPrice];
                    }
                    continue;
                }

                // Drug / consumable lines carry a drug id in item_id (service_id is empty): price from items + item_insurance_prices
                $category = strtolower($item['category'] ?? '');
                $isDrug = in_array($category, ['medication', 'pharmacy', 'drug']);
                $drugPrice = null;
                $uncovered = false;
                if ($isDrug) {
                    $drugId = (int)($item['item_id'] ?? 0);
                    if (!$drugId) { // older rows: match by name, minus the "Medication — " prefix
                        $dn = trim(preg_replace('/^(Medication|Consumable)\s*[\x{2014}\x{2013}\-]+\s*/u', '', $description));
                        $dq = $pdo->prepare("SELECT id FROM items WHERE name = ? LIMIT 1");
                        $dq->execute([$dn]);
                        $drugId = (int)$dq->fetchColumn();
                    }
                    if ($drugId) {
                        $dq = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?");
                        $dq->execute([$drugId]);
                        $drugPrice = (float)$dq->fetchColumn();
                        if ($isInsurance && $companyId && $companyId !== FIN_PRIVATE_INSURER && !foreignPriceCol($tariff)) {
                            $ip = insurerItemPrice($pdo, $drugId, $companyId);
                            if ($ip !== null) $drugPrice = $ip; elseif ($companyId !== beri_insurer_id($pdo)) $uncovered = true; // insurer doesn't cover it: self-pay price, patient pays in full (BERI insurance covers it at that price)
                        }
                    }
                }

                // If no service_id, try to find it from description matching service_catalog
                if (!$serviceId && !$isDrug && $description) {
                    // Extract test/procedure name from description patterns like "Lab Test — NAME" or just "NAME"
                    $cleanName = $description;
                    // Remove prefix like "Lab Test — " or "Procedure — " etc (handle em-dash, en-dash, hyphen)
                    $cleanName = preg_replace('/^(Lab Test|Procedure|Consultation Fee|Consultation)\s*[\x{2014}\x{2013}\-]+\s*/u', '', $cleanName);
                    $cleanName = preg_replace('/\s*\[.*\]$/', '', $cleanName); // remove [Ins. agreed: ...] suffix
                    $cleanName = preg_replace('/\s*\([\d\-]+\)$/', '', $cleanName); // remove (code) suffix like (89365-1)
                    $cleanName = trim($cleanName);
                    if ($cleanName) {
                        $matchStmt = $pdo->prepare("SELECT id FROM service_catalog WHERE procedure_name = ? LIMIT 1");
                        $matchStmt->execute([$cleanName]);
                        $matchedId = $matchStmt->fetchColumn();
                        if (!$matchedId) {
                            // Try LIKE match
                            $matchStmt2 = $pdo->prepare("SELECT id FROM service_catalog WHERE procedure_name LIKE ? LIMIT 1");
                            $matchStmt2->execute(['%'.$cleanName.'%']);
                            $matchedId = $matchStmt2->fetchColumn();
                        }
                        if ($matchedId) {
                            $serviceId = (int)$matchedId;
                            // Update the invoice_item to set service_id for future
                            $pdo->prepare("UPDATE invoice_items SET service_id = ? WHERE id = ?")->execute([$serviceId, $item['id']]);
                        }
                    }
                }

                if (!$serviceId && $drugPrice === null) continue;

                // Look up insurance-agreed price
                $newInsurancePrice = null;
                $newUnitPrice = null;
                $newTopup = 0;
                $newApplyIns = 0;
                
                // Drugs priced above (items / item_insurance_prices); services via servicePrice()
                $newPrice = $isDrug ? (float)$drugPrice : servicePrice($pdo, $serviceId, $isInsurance ? $companyId : null, $tariff);
                if ($newPrice > 0) {
                    $newInsurancePrice = ($isInsurance && !$uncovered) ? $newPrice : null;
                    $newApplyIns = ($isInsurance && !$uncovered) ? 1 : 0;
                    
                    $newUnitPrice = $newPrice; // no top-ups: the agreed price is the price
                    $newTopup = 0;
                }

                // Update item if price changed or insurance fields missing
                $needsUpdate = false;
                $qty = max(1, (int)$item['quantity']);
                $disc = (float)$item['discount'];
                
                if ($newUnitPrice !== null && abs($newUnitPrice - (float)$item['unit_price']) > 0.01) {
                    $needsUpdate = true;
                }
                
                // Also update if insurance fields are missing/wrong
                $currentInsPrice = (float)($item['insurance_price'] ?? 0);
                $currentTopup = (float)($item['patient_topup'] ?? 0);
                $currentApplyIns = (int)($item['apply_insurance'] ?? 0);
                
                if ($isInsurance && $newInsurancePrice !== null) {
                    if (abs($currentInsPrice - $newInsurancePrice) > 0.01 || 
                        abs($currentTopup - $newTopup) > 0.01 || 
                        $currentApplyIns != $newApplyIns) {
                        $needsUpdate = true;
                    }
                } elseif ($uncovered && ($currentApplyIns || $currentInsPrice > 0)) {
                    $needsUpdate = true;
                }

                if ($needsUpdate && $newUnitPrice !== null) {
                    $newTotal = max(0, ($qty * $newUnitPrice) - $disc);
                    $pdo->prepare("UPDATE invoice_items SET unit_price = ?, insurance_price = ?, patient_topup = ?, apply_insurance = ?, total = ? WHERE id = ?")
                        ->execute([$newUnitPrice, $newInsurancePrice ?? 0, $newTopup, $newApplyIns, $newTotal, $item['id']]);
                    $updatedItems++;
                    $itemsChanged = true;
                    $rep['items'][] = ['description' => $description, 'qty' => $qty, 'price_before' => (float)$item['unit_price'], 'price_after' => (float)$newUnitPrice];
                }
            }

            if ($itemsChanged || $isInsurance) {
                // Recalculate invoice totals
                $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(total),0) FROM invoice_items WHERE invoice_id = ?");
                $sumStmt->execute([$invoiceId]);
                $newSubtotal = (float)$sumStmt->fetchColumn();
                $discount = (float)$inv['discount'];
                $tax = (float)$inv['tax'];
                $newInvTotal = round(max(0, $newSubtotal - $discount + $tax));
                $paidAmount = round((float)$inv['paid_amount']);

                // Calculate patient balance based on copayment
                // copayPct=0 means insurance covers 100% → patient owes 0
                // copayPct=100 means private/self-pay → patient owes full amount
                if ($isInsurance && $copayPct < 100) {
                    $patientBalance = invoicePatientShare($pdo, $invoiceId, $copayPct, $newInvTotal) - $paidAmount;
                } else {
                    // Self-pay OR private insurance (copay=100) → patient pays full
                    $patientBalance = $newInvTotal - $paidAmount;
                }
                $patientBalance = max(0, round($patientBalance));
                if ($patientBalance <= 1.05 && ($paidAmount > 0 || ($isInsurance && $copayPct == 0))) {
                    $patientBalance = 0;
                }
                $newStatus = ($newInvTotal <= 0) ? 'issued' : ($patientBalance <= 0 && ($paidAmount > 0 || $inv['status'] === 'paid') ? 'paid' : ($paidAmount > 0 ? 'partial' : 'issued')); // covered-by-insurance stays Pending until confirmed
                $newStatus = inv_keep_paid($pdo, $invoiceId, (string)$inv['status'], $patientBalance, $newStatus);   // rate changed on a paid bill: it stays Paid

                $pdo->prepare("UPDATE invoices SET subtotal=?, total=?, balance=?, status=?, payment_type=?, insurance_id=? WHERE id=?")
                    ->execute([round($newSubtotal), $newInvTotal, $patientBalance, $newStatus, $isInsurance ? 'insurance' : $inv['payment_type'], $isInsurance ? $companyId : $inv['insurance_id'], $invoiceId]);
                // Drug-only invoice the insurer doesn't cover → self pay; then the single share calculation sets total / balance / status
                settleUncoveredDrugInvoice($pdo, $invoiceId);
                recalcInvoice($pdo, $invoiceId);
                $fq = $pdo->prepare("SELECT total, balance, payment_type, insurance_id FROM invoices WHERE id = ?"); $fq->execute([$invoiceId]);
                $f = $fq->fetch(PDO::FETCH_ASSOC);
                $newInvTotal = (float)$f['total']; $patientBalance = (float)$f['balance'];
                $updatedInvoices++;
                $totalAfter += $newInvTotal;
                fin_post_invoice_safe($pdo, $invoiceId); // ledger follows the new total
                $rep['total_after'] = $newInvTotal; $rep['balance_after'] = $patientBalance;
                $rep['payer_after'] = $payerLabel($isInsurance ? $companyId : $inv['insurance_id'], $isInsurance || in_array($inv['payment_type'], ['insurance', 'mixed'], true));
            } else {
                $totalAfter += (float)$inv['total'];
            }
            $report[] = $rep;
        }

        $pdo->commit();
        
        $message = "Recalculated: {$updatedInvoices} invoice(s), {$updatedItems} item(s) updated";
        if ($removedItems > 0) $message .= ", {$removedItems} deleted item(s) removed";
        $message .= ". Total: " . number_format($totalBefore, 0) . " → " . number_format($totalAfter, 0) . " RWF";
        
        success([
            'updated_invoices' => $updatedInvoices,
            'updated_items' => $updatedItems,
            'total_before' => $totalBefore,
            'total_after' => $totalAfter,
            'removed_items' => $removedItems,
            'invoices' => $report,
            'company_id' => $companyId,
            'copayment_percentage' => $copayPct
        ], $message);
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Recalculation failed: ' . $e->getMessage());
    }
}

// ===== POST action=record_payment_full — payment entry (Dr Bank, Cr Receivable) =====
if ($method === 'POST' && isset($_GET['action']) && $_GET['action'] === 'record_payment_full') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invoiceId = (int)($input['invoice_id'] ?? 0);
    $patientAmount = round((float)($input['patient_amount'] ?? 0));
    $insAmount = round((float)($input['insurance_amount'] ?? 0));
    $bankAccountIdRaw = (int)($input['bank_account_id'] ?? 0);
    $insuranceId = (int)($input['insurance_id'] ?? 0);
    $reference = $input['reference'] ?? '';
    $paymentMethodRaw = $input['payment_method'] ?? 'cash';
    
    // Don't allow bank_account_id = 0, use default
    $bankAccountId = $bankAccountIdRaw > 0 ? $bankAccountIdRaw : 1003;

    // A patient pays by Cash, POS or Mobile Money only. The money goes to that method's account
    // (Finance > Account Mapping: cash = Cash on hand, POS = Bank - main account, Mobile Money = MTN Mobile Money).
    if ($insAmount <= 0) {
        $paymentMethodRaw = ['pos' => 'card', 'momo' => 'mobile_money', 'mtn_momo' => 'mobile_money'][$paymentMethodRaw] ?? $paymentMethodRaw;
        if (!in_array($paymentMethodRaw, ['cash', 'card', 'mobile_money'], true)) error('Payment method must be Cash, POS or Mobile Money.', 422);
        try { $bankAccountId = fin_acct($pdo, ['cash' => 'cash', 'card' => 'bank', 'mobile_money' => 'momo'][$paymentMethodRaw]); }
        catch (Throwable $e) { $bankAccountId = $bankAccountIdRaw > 0 ? $bankAccountIdRaw : 1003; }
    }

    $totalPay = $patientAmount + $insAmount;
    if (!$invoiceId || $totalPay <= 0) error('invoice_id and amount required', 422);

    $inv = $pdo->prepare("SELECT * FROM invoices WHERE id=?"); $inv->execute([$invoiceId]);
    $invoice = $inv->fetch();
    if (!$invoice) error('Invoice not found', 404);

    // A bill in Debt is paid here like any other; debtSync() below lowers or clears its debt (write-offs stay with Finance: debt_resolve)
    ensurePatientDebtsTable($pdo);

    // Get patient receivable account (linked_client_id = patient_id under parent 7)
    $patientId = (int)$invoice['patient_id'];
    $patientAccId = fin_private_ar_acct($pdo);
    if (!$patientAccId) $patientAccId = 7; // fallback to general AR

    // Map payment method to a valid payment_records ENUM value
    $enumAllowed = ['cash','card','bank_transfer','check','insurance','mobile_money','mixed'];
    $methodMap = ['bank' => 'bank_transfer', 'mtn_momo' => 'mobile_money', 'unpaid' => 'cash'];
    $paymentMethodEnum = $methodMap[$paymentMethodRaw] ?? (in_array($paymentMethodRaw, $enumAllowed) ? $paymentMethodRaw : 'cash');


    // Generate receipt number for this payment
    $lastReceipt = $pdo->query("SELECT receipt_number FROM payment_records ORDER BY id DESC LIMIT 1")->fetchColumn();
    $rSeq = 1;
    if ($lastReceipt && preg_match('/(\d+)$/', $lastReceipt, $rm)) $rSeq = (int)$rm[1] + 1;
    $receiptNo = 'RCP-' . date('Ymd') . '-' . str_pad($rSeq, 4, '0', STR_PAD_LEFT);
    $hasRbu = pr_ensure_receiver($pdo);

    $pdo->beginTransaction();
    try {
        // One payment at a time per invoice: two receptionists (or two tabs) paying the same invoice wait for each other
        $lk = $pdo->prepare("SELECT status FROM invoices WHERE id = ? FOR UPDATE"); $lk->execute([$invoiceId]);
        if ($lk->fetchColumn() === 'cancelled') throw new RuntimeException("{$invoice['invoice_no']} is cancelled: no payment can be taken on it.");
        $userId = $_SESSION['user_id'] ?? ($input['received_by'] ?? ($input['created_by'] ?? null));
        $empId = null;
        if ($userId) {
            $chk = $pdo->prepare("SELECT id FROM employees WHERE id = ?");
            $chk->execute([$userId]);
            if ($chk->fetchColumn()) {
                $empId = (int)$userId;
            } else {
                $uStmt = $pdo->prepare("SELECT e.id FROM users u JOIN employees e ON e.employee_no = u.employee_id WHERE u.id = ?");
                $uStmt->execute([$userId]);
                $val = $uStmt->fetchColumn();
                if ($val) $empId = (int)$val;
            }
        }

        // --- Insert a payment_records row ---
        $prStatus = 'completed';
        $pdo->prepare("
            INSERT INTO payment_records
                (invoice_id, patient_id, amount_paid, payment_method,
                 payment_date, payment_time, reference_number, receipt_number, status, created_by, created_at)
            VALUES (?, ?, ?, ?, CURDATE(), CURTIME(), ?, ?, ?, ?, NOW())
        ")->execute([$invoiceId, $patientId, $totalPay, $paymentMethodEnum, $reference ?: null, $receiptNo, $prStatus, $empId]);
        if ($hasRbu) $pdo->prepare("UPDATE payment_records SET received_by_user = ? WHERE id = ?")->execute([$userId ?: null, (int)$pdo->lastInsertId()]);

        // --- Recalculate invoice totals ---
        // patient_share = what the patient is responsible for (total × copay%)
        // Insurance pays the rest; once patient_share is covered (via payment or write-off), the invoice is PAID.
        $invTotal   = round((float)$invoice['total']);
        $insIdInv  = (int)($invoice['insurance_id'] ?? 0);
        $patIdInv  = (int)($invoice['patient_id']   ?? 0);
        $copayPctInv = 100.0;
        if ($insIdInv) {
            $cpS = $pdo->prepare("SELECT ip.copayment_percentage FROM patient_insurance pi LEFT JOIN insurance_packages ip ON ip.id=pi.package_id WHERE pi.id=? AND pi.patient_id=?");
            $cpS->execute([$insIdInv, $patIdInv]); // patient_id: invoices.insurance_id may be a company id that equals another patient's patient_insurance.id
            $cpR = $cpS->fetch();
            if ($cpR && $cpR['copayment_percentage'] !== null) {
                $copayPctInv = (float)$cpR['copayment_percentage'];
            } elseif ($patIdInv) {
                $cpS2 = $pdo->prepare("SELECT ip.copayment_percentage FROM patient_insurance pi LEFT JOIN insurance_packages ip ON ip.id=pi.package_id WHERE pi.patient_id=? AND pi.company_id=? LIMIT 1");
                $cpS2->execute([$patIdInv, $insIdInv]);
                $cpR2 = $cpS2->fetch();
                if ($cpR2 && $cpR2['copayment_percentage'] !== null) {
                    $copayPctInv = (float)$cpR2['copayment_percentage'];
                }
            }
        }

        $copayPctInv = invoiceRate($pdo, $invoiceId) ?? $copayPctInv;   // rate changed for this visit
        $patientShare = invoicePatientShare($pdo, $invoiceId, $insIdInv ? $copayPctInv : 100, $invTotal);

        $prSumCompleted = $pdo->prepare("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id=? AND status='completed'");
        $prSumCompleted->execute([$invoiceId]);
        $totalPaidSoFar = round((float)$prSumCompleted->fetchColumn());

        $prSumWrittenOff = $pdo->prepare("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id=? AND status='written_off'");
        $prSumWrittenOff->execute([$invoiceId]);
        $totalWrittenOff = round((float)$prSumWrittenOff->fetchColumn());

        $totalSettled = $totalPaidSoFar + $totalWrittenOff;

        // Never more than the patient still owes: a second payment of the same invoice (already paid by someone else,
        // or a page that was not reloaded) would count money that was never received
        if ($insAmount <= 0) {
            // a self-pay invoice that still carries an insurance: Invoicing asks the full amount, so allow it here too
            $guardShare = $invoice['payment_type'] === 'self_pay' ? max($patientShare, invoicePatientShare($pdo, $invoiceId, 100, $invTotal)) : $patientShare;
            $stillDue = max(0, round($guardShare - ($totalSettled - $totalPay)));
            if ($totalPay > $stillDue + 5) throw new RuntimeException($stillDue > 0
                ? 'Only ' . number_format($stillDue) . " RWF is still to pay on {$invoice['invoice_no']}. Reload the page: nothing was recorded."
                : "{$invoice['invoice_no']} is already paid (maybe by someone else just now). Reload the page: nothing was recorded.");
        }

        // Balance = patient share minus what patient paid or had written off
        $newBalance = max(0, round($patientShare - $totalSettled));
        if ($newBalance <= 1.05 && ($totalSettled > 0 || $patientShare == 0)) {
            $newBalance = 0;
        }
        // Paid when patient's share is fully covered/written-off
        $newStatus  = inv_keep_paid($pdo, $invoiceId, $invoice['status'], $newBalance, $newBalance <= 0 ? 'paid' : ($totalSettled > 0 ? 'partial' : 'issued'));

        $pdo->prepare("UPDATE invoices SET paid_amount=?, balance=?, status=?, payment_method=?, transaction_reference=?, payment_received_by=? WHERE id=?")
            ->execute([$totalPaidSoFar, $newBalance, $newStatus, $paymentMethodRaw, $reference ?: null, $userId, $invoiceId]);
        debtSync($pdo, $invoiceId);

        // --- Generate journal reference ---
        $lastRef = $pdo->query("SELECT reference FROM journal_entries ORDER BY id DESC LIMIT 1")->fetchColumn();
        $seq = 1; if ($lastRef && preg_match('/(\d+)$/', $lastRef, $m)) $seq = (int)$m[1] + 1;
        $jeRef = 'PAY-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);

        // REAL PAYMENT ENTRY: Dr Cash/Bank, Cr Patient Receivable
        if ($patientAmount > 0) {
            $pdo->prepare("INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_at, created_at) VALUES (CURDATE(),?,?,'payment',?,1,NOW(),NOW())")
                ->execute([$jeRef, 'Payment received - '.$invoice['invoice_no'].($reference?' ('.$reference.')':''), $invoiceId]);
            $jeId = (int)$pdo->lastInsertId();

            // Dr: Cash/Bank account (asset increases — money received)
            $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,?,0)")
                ->execute([$jeId, $bankAccountId, 'Cash received - '.$invoice['invoice_no'], $patientAmount]);
            // Cr: Patient Receivable (patient debt decreases)
            $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,0,?)")
                ->execute([$jeId, (int)$patientAccId, 'Patient payment - '.$invoice['invoice_no'], $patientAmount]);
        }

        // If insurance pays now too (Dr Bank, Cr Insurance Receivable)
        // If insurance pays — Dr: Cash/Bank (money in), Cr: Insurance Receivable (debt cleared)
        if ($insAmount > 0 && $insuranceId) {
            $insAccId = $pdo->query("SELECT id FROM chart_of_accounts WHERE linked_insurance_id=$insuranceId AND parent_id=7 LIMIT 1")->fetchColumn();
            if (!$insAccId) $insAccId = 7;

            $jeRefIns = $jeRef . '-INS';
            $pdo->prepare("INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_at, created_at) VALUES (CURDATE(),?,?,'insurance_payment',?,1,NOW(),NOW())")
                ->execute([$jeRefIns, 'Insurance payment - '.$invoice['invoice_no'], $invoiceId]);
            $jeIdIns = (int)$pdo->lastInsertId();

            // Dr: Cash/Bank (insurance money received)
            $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,?,0)")
                ->execute([$jeIdIns, $bankAccountId, 'Insurance payment received - '.$invoice['invoice_no'], $insAmount]);
            // Cr: Insurance Receivable (insurance debt cleared)
            $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,0,?)")
                ->execute([$jeIdIns, (int)$insAccId, 'Insurance claim settled - '.$invoice['invoice_no'], $insAmount]);
        }

        $pdo->commit();
        vrTryCloseForInvoice($pdo, $invoiceId);   // last payment / deferral: the visit may close
        success(['journal_ref' => $jeRef, 'receipt_no' => $receiptNo], 'Payment posted. Journal: '.$jeRef);
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: '.$e->getMessage());
    }
}

// ===== POST action=record_payment — simple payment recording =====
if ($method === 'POST' && isset($_GET['action']) && $_GET['action'] === 'record_payment') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invoiceId = (int)($input['invoice_id'] ?? 0);
    $amount = round((float)($input['amount'] ?? 0));
    $method_pay = $input['payment_method'] ?? 'cash';
    $reference = $input['reference'] ?? '';
    $insuranceId = (int)($input['insurance_id'] ?? 0);

    if (!$invoiceId || !$amount) error('invoice_id and amount required', 422);

    // Get invoice
    $inv = $pdo->prepare("SELECT * FROM invoices WHERE id=?"); $inv->execute([$invoiceId]);
    $invoice = $inv->fetch();
    if (!$invoice) error('Invoice not found', 404);

    // Map payment method to a valid payment_records ENUM value
    $enumAllowed = ['cash','card','bank_transfer','check','insurance','mobile_money','mixed'];
    $methodMap = ['bank' => 'bank_transfer', 'mtn_momo' => 'mobile_money', 'unpaid' => 'cash'];
    $methodEnum = $methodMap[$method_pay] ?? (in_array($method_pay, $enumAllowed) ? $method_pay : 'cash');

    // Generate receipt number
    $lastReceipt2 = $pdo->query("SELECT receipt_number FROM payment_records ORDER BY id DESC LIMIT 1")->fetchColumn();
    $rSeq2 = 1;
    if ($lastReceipt2 && preg_match('/(\d+)$/', $lastReceipt2, $rm2)) $rSeq2 = (int)$rm2[1] + 1;
    $receiptNo2 = 'RCP-' . date('Ymd') . '-' . str_pad($rSeq2, 4, '0', STR_PAD_LEFT);

    $patientId2 = (int)$invoice['patient_id'];
    $hasRbu2 = pr_ensure_receiver($pdo);

    $pdo->beginTransaction();
    try {
        $lk = $pdo->prepare("SELECT status FROM invoices WHERE id = ? FOR UPDATE"); $lk->execute([$invoiceId]);
        if ($lk->fetchColumn() === 'cancelled') throw new RuntimeException("{$invoice['invoice_no']} is cancelled: no payment can be taken on it.");
        $userId2 = $_SESSION['user_id'] ?? ($input['received_by'] ?? ($input['created_by'] ?? null));
        $empId2 = null;
        if ($userId2) {
            $chk = $pdo->prepare("SELECT id FROM employees WHERE id = ?");
            $chk->execute([$userId2]);
            if ($chk->fetchColumn()) {
                $empId2 = (int)$userId2;
            } else {
                $uStmt = $pdo->prepare("SELECT e.id FROM users u JOIN employees e ON e.employee_no = u.employee_id WHERE u.id = ?");
                $uStmt->execute([$userId2]);
                $val = $uStmt->fetchColumn();
                if ($val) $empId2 = (int)$val;
            }
        }

        // --- Insert a new payment_records row ---
        $pdo->prepare("
            INSERT INTO payment_records
                (invoice_id, patient_id, amount_paid, payment_method,
                 payment_date, payment_time, reference_number, receipt_number, status, created_by, created_at)
            VALUES (?, ?, ?, ?, CURDATE(), CURTIME(), ?, ?, 'completed', ?, NOW())
        ")->execute([$invoiceId, $patientId2, $amount, $methodEnum, $reference ?: null, $receiptNo2, $empId2]);
        if ($hasRbu2) $pdo->prepare("UPDATE payment_records SET received_by_user = ? WHERE id = ?")->execute([$userId2 ?: null, (int)$pdo->lastInsertId()]);

        // --- Recalculate invoice totals from all payment_records rows ---
        $totalPaid2 = round((float)$pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id=$invoiceId AND status='completed'")->fetchColumn());
        $totalWO2 = round((float)$pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id=$invoiceId AND status='written_off'")->fetchColumn());
        $invTotal2 = round((float)$invoice['total']);
        $insIdInv2 = (int)($invoice['insurance_id'] ?? 0);
        $patIdInv2 = (int)($invoice['patient_id'] ?? 0);
        $copayPctInv2 = 100.0;
        if ($insIdInv2 && ($invoice['payment_type'] === 'insurance' || $invoice['payment_type'] === 'mixed')) {
            $copayPctInv2 = invoiceCopay($pdo, $invoiceId);
        }
        $patientShare2 = invoicePatientShare($pdo, $invoiceId, ($insIdInv2 && $copayPctInv2 < 100) ? $copayPctInv2 : 100, $invTotal2); // same share as everywhere else
        $totalSettled2 = $totalPaid2 + $totalWO2;
        if ($method_pay !== 'insurance') {   // never more than the patient still owes
            $stillDue2 = max(0, round($patientShare2 - ($totalSettled2 - $amount)));
            if ($amount > $stillDue2 + 5) throw new RuntimeException($stillDue2 > 0
                ? 'Only ' . number_format($stillDue2) . " RWF is still to pay on {$invoice['invoice_no']}. Reload the page: nothing was recorded."
                : "{$invoice['invoice_no']} is already paid. Reload the page: nothing was recorded.");
        }
        $newBalance = max(0, round($patientShare2 - $totalSettled2));
        if ($newBalance <= 1.05 && ($totalSettled2 > 0 || $patientShare2 == 0)) {
            $newBalance = 0;
        }
        $newStatus = inv_keep_paid($pdo, $invoiceId, $invoice['status'], $newBalance, $newBalance <= 0 ? 'paid' : ($totalSettled2 > 0 ? 'partial' : 'issued'));
        $pdo->prepare("UPDATE invoices SET paid_amount=?, balance=?, status=?, payment_method=?, payment_received_by=? WHERE id=?")->execute([$totalPaid2, $newBalance, $newStatus, $method_pay, $userId2, $invoiceId]);
        debtSync($pdo, $invoiceId);

        // Create journal entry
        $lastRef = $pdo->query("SELECT reference FROM journal_entries ORDER BY id DESC LIMIT 1")->fetchColumn();
        $seq = 1; if ($lastRef && preg_match('/(\d+)$/', $lastRef, $m)) $seq = (int)$m[1] + 1;
        $jeRef = 'PAY-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
        
        $pdo->prepare("INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_at, created_at) VALUES (CURDATE(),?,?,'payment',?,1,NOW(),NOW())")
            ->execute([$jeRef, 'Payment received - '.$invoice['invoice_no'], $invoiceId]);
        $jeId = (int)$pdo->lastInsertId();
        
        // Determine debit account (where money goes)
        $debitAccount = 3; // Default: Cash & Cash equivalents (id=3)
        if ($method_pay === 'bank') $debitAccount = 3; // Bank accounts are under 3
        if ($method_pay === 'mobile_money') $debitAccount = 3;
        
        // Determine credit account (where receivable is cleared)
        $creditAccount = fin_private_ar_acct($pdo); // Default: Receivable - Private
        if ($method_pay === 'insurance' && $insuranceId) {
            // Credit the insurance company's receivable account
            $insAcc = $pdo->query("SELECT id FROM chart_of_accounts WHERE linked_insurance_id=$insuranceId AND parent_id=7 LIMIT 1")->fetchColumn();
            if ($insAcc) $creditAccount = (int)$insAcc;
        }
        
        // Dr: Cash/Bank, Cr: Receivable/Insurance
        $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,?,0)")
            ->execute([$jeId, $debitAccount, 'Payment - '.$method_pay, $amount]);
        $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit) VALUES (?,?,?,0,?)")
            ->execute([$jeId, $creditAccount, 'Invoice '.$invoice['invoice_no'].' settled', $amount]);
        
        $pdo->commit();
        vrTryCloseForInvoice($pdo, $invoiceId);
        success(['journal_ref' => $jeRef], 'Payment recorded. Journal: '.$jeRef);
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: '.$e->getMessage());
    }
}

// ===== POST action=refund_surplus — money given back to a patient who paid more than their share =====
// (a line removed, a price lowered or an insurance added after payment). Recorded as a negative payment by whoever gave
// the money back, so it comes off their cash check and the ledger books it as a refund (fin_sync_payment).
if ($method === 'POST' && isset($_GET['action']) && $_GET['action'] === 'refund_surplus') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invoiceId = (int)($input['invoice_id'] ?? 0);
    $want = round((float)($input['amount'] ?? 0));
    $pm = (string)($input['payment_method'] ?? '');
    $pm = ['pos' => 'card', 'momo' => 'mobile_money'][$pm] ?? $pm;
    if (!$invoiceId) error('invoice_id required', 422);
    if (!in_array($pm, ['cash', 'card', 'mobile_money'], true)) error('Choose how the money was given back: Cash, POS or Mobile Money.', 422);
    $hasRbu4 = pr_ensure_receiver($pdo);
    $uid4 = (int)($_SESSION['user_id'] ?? 0);
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE"); $q->execute([$invoiceId]);
        $invoice = $q->fetch();
        if (!$invoice) throw new RuntimeException('Invoice not found');
        $plan = fin_invoice_plan($pdo, $invoiceId);
        $share = $invoice['status'] === 'cancelled' ? 0.0 : (float)($plan['patient_due'] ?? 0);
        $paid = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id = $invoiceId AND status = 'completed'")->fetchColumn();
        $wo = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid),0) FROM payment_records WHERE invoice_id = $invoiceId AND status = 'written_off'")->fetchColumn();
        $surplus = round($paid - $share);
        if ($surplus < 1) throw new RuntimeException("Nothing to give back on {$invoice['invoice_no']}: the patient did not pay more than their share.");
        $amt = $want > 0 ? min($want, $surplus) : $surplus;

        $last = $pdo->query("SELECT receipt_number FROM payment_records ORDER BY id DESC LIMIT 1")->fetchColumn();
        $seq = ($last && preg_match('/(\d+)$/', $last, $rm)) ? (int)$rm[1] + 1 : 1;
        $receipt = 'RCP-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
        $pdo->prepare("INSERT INTO payment_records (invoice_id, patient_id, amount_paid, payment_method, payment_date, payment_time, receipt_number, status, notes, created_at)
                       VALUES (?,?,?,?,CURDATE(),CURTIME(),?,'completed',?,NOW())")
            ->execute([$invoiceId, (int)$invoice['patient_id'], -$amt, $pm, $receipt, 'Refund to patient: paid more than their share']);
        $prId = (int)$pdo->lastInsertId();
        if ($hasRbu4) $pdo->prepare("UPDATE payment_records SET received_by_user = ? WHERE id = ?")->execute([$uid4 ?: null, $prId]);

        $newPaid = round($paid - $amt);
        $bal = max(0, round($share - $newPaid - $wo));
        if ($bal <= 1.05) $bal = 0;
        $st = $invoice['status'] === 'cancelled' ? 'cancelled' : ($bal <= 0 ? 'paid' : ($newPaid + $wo > 0 ? 'partial' : 'issued'));
        $pdo->prepare("UPDATE invoices SET paid_amount = ?, balance = ?, status = ? WHERE id = ?")->execute([$newPaid, $bal, $st, $invoiceId]);
        try { fin_sync_payment($pdo, $prId); } catch (Throwable $e) { error_log('refund_surplus ledger: ' . $e->getMessage()); }   // the safety net posts it otherwise
        if (function_exists('log_activity')) log_activity($pdo, 'UPDATE', 'payment_records', "Refund of $amt RWF ($pm) on {$invoice['invoice_no']}", $prId, $receipt, ['invoice_id' => $invoiceId, 'amount' => $amt]);
        $pdo->commit();
        success(['receipt_no' => $receipt, 'amount' => $amt, 'still_to_refund' => $surplus - $amt], 'Refund of ' . number_format($amt) . ' RWF recorded.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error($e->getMessage(), $e instanceof RuntimeException ? 409 : 500);
    }
}

// ===== POST action=lab_order — create lab/radiology order with invoice =====
if ($method === 'POST' && isset($_GET['action']) && $_GET['action'] === 'lab_order') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $orderType = $input['order_type'] ?? 'lab';
    $notes = $input['notes'] ?? '';
    $tests = $input['tests'] ?? [];
    $orderedBy = (int)($_SESSION['user_id'] ?? 0) ?: (int)($input['ordered_by'] ?? 0);   // the logged-in user is the one who ordered (and receives the results)
    
    if (!$visitId || !$patientId) error('visit_id and patient_id required', 422);
    if (empty($tests)) error('Select at least one test', 422);
    require_once __DIR__ . '/../../includes/clinical_guard.php';
    cg_require_vitals($pdo, $visitId, true); // a nurse records the vital signs of a nursing patient first (reception still bills)

    // A nurse (who is not also doctor / admin / reception) may order only lab tests, only on lab-only visits (Laboratory department)
    // or nursing visits (NURSING department: the patient came for nursing care, no doctor)
    $uRoles = lf_roles($pdo, (int)($_SESSION['user_id'] ?? 0));
    if (in_array('nurse', $uRoles, true) && !array_intersect($uRoles, ['doctor', 'admin', 'administrator', 'receptionist'])) {
        $labDeptId = (int)$pdo->query("SELECT id FROM departments WHERE code = 'LAB' OR name LIKE 'Laboratory%' ORDER BY (code = 'LAB') DESC, id LIMIT 1")->fetchColumn();
        $vdq = $pdo->prepare("SELECT department_id FROM visits WHERE id = ? AND patient_id = ?");
        $vdq->execute([$visitId, $patientId]);
        $vDept = $vdq->fetchColumn();
        $nurDeptId = (int)$pdo->query("SELECT id FROM departments WHERE code = 'NURS' OR name = 'NURSING' ORDER BY (code = 'NURS') DESC, id LIMIT 1")->fetchColumn();
        if ($vDept === false || !in_array((int)$vDept, array_filter([$labDeptId, $nurDeptId]), true)) error('Nurses can order lab tests only for Laboratory or Nursing visits. For a patient seen by a doctor, the doctor orders the tests.', 403);
        $orderType = 'lab'; // the same test may be ordered again on the visit (repeat test): no duplicate block
    }
    
    $pdo->beginTransaction();
    try {
        // Create invoice
        $lastInv = $pdo->query("SELECT invoice_no FROM invoices ORDER BY id DESC LIMIT 1")->fetchColumn();
        $seq = 1;
        if ($lastInv && preg_match('/(\d+)$/', $lastInv, $m)) $seq = (int)$m[1] + 1;
        $invoiceNo = 'INV-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
        
        // Get visit payment info
        $vStmt = $pdo->prepare("SELECT payment_type, insurance_id FROM visits WHERE id = ?");
        $vStmt->execute([$visitId]);
        $vData = $vStmt->fetch();
        $paymentType = $vData['payment_type'] ?? 'self_pay';
        $insuranceId = $input['insurance_id'] ?? $vData['insurance_id'] ?? null;
        if (visitForeignTariff($pdo, $visitId)) {
            $insuranceId = null;
            unset($input['copayment_percentage'], $input['payment_type']);
        }
        foreach ($tests as &$t) $t['price'] = tariffLinePrice($pdo, $visitId, (int)($t['service_id'] ?? 0) ?: null, (float)($t['price'] ?? 0), $orderType);
        unset($t);

        // Auto-fetch copayment percentage from insurance package
        $copayPct = 100.0;
        if (isset($input['copayment_percentage'])) {
            $copayPct = (float)$input['copayment_percentage'];
        } elseif ($insuranceId) {
            $copayPct = visitRate($pdo, $visitId, (int)$insuranceId) ?? getPatientCopayPercentage($pdo, $patientId, (int)$insuranceId);
        }
        // Determine payment type based on copayment
        // If input explicitly says insurance, respect it (e.g., Private insurance with 100% copay)
        $inputPaymentType = $input['payment_type'] ?? null;
        if ($insuranceId && $copayPct >= 100 && $inputPaymentType !== 'insurance') {
            $paymentType = 'self_pay';
            $insuranceId = null;
        } elseif ($insuranceId) {
            $paymentType = 'insurance';
        }
        // Each test at the payer's price (insurer's agreed price, else self-pay), whatever the browser sent
        if (!visitForeignTariff($pdo, $visitId)) {
            foreach ($tests as &$t) {
                if (empty($t['service_id'])) continue;
                $rp = billRulePrice($pdo, (int)$t['service_id'], $insuranceId ? (int)$insuranceId : 0, $visitId, $patientId);
                if ($rp !== null) $t['price'] = $rp;
            }
            unset($t);
        }

        $subtotal = round(array_sum(array_column($tests, 'price')));
        
        // Calculate patient balance based on insurance
        $patientBalance = $subtotal;
        if ($insuranceId && $copayPct < 100) {
            $patientBalance = round($subtotal * $copayPct / 100);
        }
        
        $invStmt = $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?, NOW())");
        $invStmt->execute([$invoiceNo, $visitId, $patientId, $insuranceId ? 'insurance' : $paymentType, $insuranceId, $subtotal, $subtotal, $patientBalance, $orderType . ' order' . ($notes ? ': ' . $notes : '') . ($insuranceId && $copayPct < 100 ? ' (Ins '.(100-$copayPct).'%)' : ''), $orderedBy]);
        $invoiceId = (int)$pdo->lastInsertId();
        
        // Insert invoice items
        $iiStmt = $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, insurance_price, patient_topup, apply_insurance, discount, total) VALUES (?, ?, ?, ?, 1, ?, 0, 0, 0, 0, ?)");
        foreach ($tests as $t) {
            $iiStmt->execute([$invoiceId, (int)$t['service_id'], $t['name'], $orderType, (float)$t['price'], (float)$t['price']]);
        }
        
        // Create medical orders for tracking
        $moStmt = $pdo->prepare("INSERT INTO medical_orders (consultation_id, visit_id, patient_id, service_id, order_type, description, details, status, ordered_by) VALUES (NULL, ?, ?, ?, ?, ?, ?, 'ordered', ?)");
        foreach ($tests as $t) {
            $moStmt->execute([$visitId, $patientId, (int)$t['service_id'] ?: null, $orderType, $t['name'], $notes, $orderedBy]);
        }
        
        $pdo->commit();
        linkVisitOrders($pdo, $visitId);
        success(['invoice_id' => $invoiceId, 'invoice_no' => $invoiceNo, 'total' => $subtotal], 'Order created with invoice');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: ' . $e->getMessage());
    }
}

// ===== POST — create invoice with items =====
if ($method === 'POST' && (empty($action) || $action === 'create')) {
    $input = json_decode(file_get_contents('php://input'),true) ?? [];
    foreach (['visit_id','patient_id','items'] as $f) {
        if (empty($input[$f])) error("Field '$f' required",422);
    }
    if (!is_array($input['items']) || !count($input['items'])) error('At least one item required',422);

    $visitId   = (int)$input['visit_id'];
    $patientId = (int)$input['patient_id'];
    $reqDept   = (int)($input['department_id'] ?? 0); // when set, duplicates only count within the same department of the visit

    // Verify visit belongs to patient
    $chk = $pdo->prepare("SELECT id, insurance_id, payment_type FROM visits WHERE id=? AND patient_id=?");
    $chk->execute([$visitId,$patientId]);
    $visit = $chk->fetch();
    if (!$visit) error('Visit not found for this patient',404);
    require_once __DIR__ . '/../../includes/clinical_guard.php';
    cg_require_vitals($pdo, $visitId, true); // a nurse records the vital signs of a nursing patient first (reception still bills)

    // ── Backend duplicate guard: block service_ids already invoiced this visit ──
    // Applies to procedure, radiology/imaging, and lab categories (not medications).
    $guardCategories = ['procedure','radiology','imaging','lab','laboratory'];
    // allow_repeat (sent by consultation, procedures and department pages): the same procedure / lab test given again on purpose, so those skip the block; imaging stays guarded
    $allowRepeatProc = !empty($input['allow_repeat']);
    $incomingServiceIds = [];
    foreach ($input['items'] as $item) {
        $cat = strtolower($item['category'] ?? '');
        $sid = (int)($item['service_id'] ?? 0);
        if ($allowRepeatProc && in_array($cat, ['procedure', 'lab', 'laboratory'], true)) continue;
        if ($sid > 0 && in_array($cat, $guardCategories)) {
            $incomingServiceIds[] = $sid;
        }
    }
    if (!empty($incomingServiceIds)) {
        $placeholders = implode(',', array_fill(0, count($incomingServiceIds), '?'));
        $dupStmt = $pdo->prepare("
            SELECT DISTINCT ii.service_id
            FROM invoice_items ii
            JOIN invoices i ON i.id = ii.invoice_id
            JOIN visits v ON v.id = i.visit_id
            WHERE i.visit_id = ? AND ii.service_id IN ($placeholders)
            AND ii.category IN ('procedure','radiology','imaging','lab','laboratory')
            " . ($reqDept ? "AND COALESCE(i.department_id, v.department_id) = ?" : "") . "
        ");
        $dupStmt->execute(array_merge([$visitId], $incomingServiceIds, $reqDept ? [$reqDept] : []));
        $dupIds = $dupStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($dupIds)) {
            error('Duplicate service(s) already invoiced in this visit. Remove duplicates and retry.', 409);
        }
    }
    // ──────────────────────────────────────────────────────────────────────────

    $paymentType = $input['payment_type'] ?? $visit['payment_type'] ?? 'self_pay';
    if (!in_array($paymentType, ['insurance', 'self_pay', 'mixed'], true)) $paymentType = 'self_pay'; // the lab/pharmacy queue sends 'cash': not an enum value, strict MySQL rejects the whole invoice
    $insId       = $input['insurance_id'] ?? $visit['insurance_id'] ?? null;
    $foreign     = visitForeignTariff($pdo, $visitId);
    if ($foreign) { $paymentType = 'self_pay'; $insId = null; $input['copayment_percentage'] = 100; }
    $discount    = (float)($input['discount'] ?? 0);
    $tax         = (float)($input['tax'] ?? 0);
    $notes       = $input['notes'] ?? null;

    // Auto-fetch copayment percentage from patient's insurance package
    $copaymentPct = 100.0;
    if (isset($input['copayment_percentage'])) {
        $copaymentPct = (float)$input['copayment_percentage'];
    } elseif ($insId) {
        $copaymentPct = visitRate($pdo, $visitId, (int)$insId) ?? getPatientCopayPercentage($pdo, $patientId, (int)$insId);
    }
    // Determine payment type based on copayment
    // If frontend explicitly passed payment_type=insurance, respect it (e.g., Private insurance with 100% copay still uses insurance prices)
    $inputPaymentType = $input['payment_type'] ?? null;
    if ($insId && $copaymentPct >= 100 && $inputPaymentType !== 'insurance') {
        $paymentType = 'self_pay';
        $insId = null;
    } elseif ($insId) {
        $paymentType = 'insurance';
    }

    // A drug line sent with its prescription item (source_type 'rx_item'): linked, so removing / changing that item later
    // touches exactly this line. Only an item of this visit's prescriptions is accepted.
    $rxLinks = [];
    $wantLink = array_filter(array_map(fn($it) => ($it['source_type'] ?? '') === 'rx_item' ? (int)($it['source_id'] ?? 0) : 0, $input['items']));
    if ($wantLink && inv_link_cols($pdo)) { // before the transaction (may ALTER)
        $lk = $pdo->prepare("SELECT pi.id FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id
                             WHERE p.visit_id = ? AND pi.id IN (" . implode(',', array_fill(0, count($wantLink), '?')) . ")");
        $lk->execute(array_merge([$visitId], array_values($wantLink)));
        $rxLinks = array_flip(array_map('intval', $lk->fetchAll(PDO::FETCH_COLUMN)));
    }
    $linkStmt = $rxLinks ? $pdo->prepare("UPDATE invoice_items SET source_type = 'rx_item', source_id = ? WHERE id = ?") : null;

    // drug lines store the drug id in item_id (service_id has an FK to service_catalog)
    $pdo->beginTransaction();

    $invoiceNo = generateInvoiceNo($pdo);
    $creatorUserId = $_SESSION['user_id'] ?? ($input['created_by'] ?? null);
    $stmt = $pdo->prepare("INSERT INTO invoices (invoice_no,visit_id,patient_id,payment_type,insurance_id,discount,tax,subtotal,total,balance,status,notes,created_by,created_at,department_id) VALUES (?,?,?,?,?,?,?,0,0,0,'draft',?,?,NOW(),?)");
    $stmt->execute([$invoiceNo,$visitId,$patientId,$paymentType,$insId,$discount,$tax,$notes,$creatorUserId,$reqDept ?: null]);
    $invoiceId = (int)$pdo->lastInsertId();

    // Insert items
    $iStmt = $pdo->prepare("INSERT INTO invoice_items (invoice_id,service_id,item_id,description,category,quantity,unit_price,insurance_price,patient_topup,apply_insurance,discount,total) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    foreach ($input['items'] as $item) {
        $qty           = max(1,(int)($item['quantity']??1));
        $price         = tariffLinePrice($pdo, $visitId, (int)($item['service_id'] ?? 0) ?: null, (float)($item['unit_price']??0), $item['category'] ?? 'consultation');
        // Catalog service (not a drug): the price of the invoice's payer, whatever the browser sent.
        // Insurance invoice: the insurer's agreed price (Insurance Prices), unless the line is explicitly marked "patient pays full" (apply_insurance = 0).
        // Self-pay invoice, or a line the patient pays in full: the self-pay price.
        if (!$foreign && !empty($item['service_id']) && !in_array(strtolower($item['category'] ?? ''), DRUG_CATEGORIES, true)) {
            $lineInsured = $paymentType === 'insurance' && $insId && (!array_key_exists('apply_insurance', $item) || !empty($item['apply_insurance']));
            if ($lineInsured || empty($item['apply_insurance'])) {
                $rulePrice = billRulePrice($pdo, (int)$item['service_id'], $lineInsured ? (int)$insId : 0, $visitId, $patientId);
                if ($rulePrice !== null) $price = $rulePrice;
            }
        }
        $isDrugLine    = in_array(strtolower($item['category'] ?? ''), DRUG_CATEGORIES, true);
        $itemDisc      = (float)($item['discount']??0);
        $insurancePrice= $foreign ? 0 : (float)($item['insurance_price']??0);
        $patientTopup  = 0; // top-ups removed
        $applyIns      = !$foreign && !empty($item['apply_insurance']) ? 1 : 0;
        $total         = max(0, ($qty * $price) - $itemDisc);
        $iStmt->execute([
            $invoiceId,
            $isDrugLine ? null : (!empty($item['service_id']) ? (int)$item['service_id'] : null),
            $isDrugLine ? ((int)($item['item_id'] ?? 0) ?: (int)($item['service_id'] ?? 0) ?: null) : null,
            $item['description'] ?? 'Service',
            $item['category'] ?? 'consultation',
            $qty, $price, $insurancePrice, $patientTopup, $applyIns, $itemDisc, $total
        ]);
        $srcId = ($item['source_type'] ?? '') === 'rx_item' ? (int)($item['source_id'] ?? 0) : 0;
        if ($linkStmt && $srcId && isset($rxLinks[$srcId])) $linkStmt->execute([$srcId, (int)$pdo->lastInsertId()]);
    }

    // Totals, patient share (copay + top-ups), balance and the single sale journal entry
    recalcInvoice($pdo, $invoiceId);

    // Update visit: append invoice reference to notes (do NOT overwrite department_id or doctor_name)
    // A closed visit keeps its status (late charges are billing, not a reopening of the clinical record)
    $pdo->prepare("UPDATE visits SET status=IF(closed_at IS NULL, 'in_progress', status), notes=CONCAT(COALESCE(notes,''), ' | Invoice: ', ?) WHERE id=?")
        ->execute([
            $invoiceNo,
            $visitId
        ]);

    $pdo->commit();
    linkVisitOrders($pdo, $visitId);

    // Return created invoice
    $finalStmt = $pdo->prepare("SELECT i.*,ii_count.cnt AS item_count FROM invoices i LEFT JOIN (SELECT invoice_id,COUNT(*) AS cnt FROM invoice_items GROUP BY invoice_id) ii_count ON ii_count.invoice_id=i.id WHERE i.id=?");
    $finalStmt->execute([$invoiceId]);
    success($finalStmt->fetch(), 'Invoice created successfully', 201);
}

// ===== POST remove_item: admin / receptionist delete one line; the last line cancels the invoice =====
if ($method === 'POST' && $action === 'remove_item') {
    if (!invCanEditPaid($pdo)) error('Only an admin or receptionist can delete invoice items', 403);
    ensureInvoiceEditLogsTable($pdo);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $itemId = (int)($input['item_id'] ?? 0);
    if (!$itemId) error('item_id required', 422);
    $q = $pdo->prepare("SELECT ii.description, ii.invoice_id, ii.ordered_by, ii.added_by, i.status, i.created_by AS inv_created_by FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ?");
    $q->execute([$itemId]);
    $row = $q->fetch();
    if (!$row) error('Invoice item not found', 404);
    invRequireLineOwner($pdo, $row);
    if ($row['status'] === 'cancelled') error('This invoice is cancelled', 409);
    $uid = $_SESSION['user_id'] ?? null;
    $uName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? '')) ?: ('User #' . $uid);
    $pdo->beginTransaction();
    try {
        removeInvoiceItem($pdo, $itemId);
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        error($e->getMessage(), 409);
    }
    $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
        ->execute([$row['invoice_id'], $uid, $uName, 'remove_item', "Deleted item '{$row['description']}'", 'Item deleted', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    $pdo->commit();
    success(null, 'Item deleted');
}

// ===== POST edit_invoice_full (Admin only - Price Only) =====
if ($method === 'POST' && $action === 'edit_invoice_full') {
    ensureInvoiceEditLogsTable($pdo);
    // any user with Invoicing access may edit; the audit log records who

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $invoiceId = (int)($input['invoice_id'] ?? $id ?? 0);
    if (!$invoiceId) error('invoice_id required', 422);

    $editReason = trim($input['edit_reason'] ?? $input['reason'] ?? '');
    if (empty($editReason)) {
        error('Please provide a reason for editing this invoice', 422);
    }

    // Fetch current invoice state
    $chk = $pdo->prepare("
        SELECT i.*, p.first_name, p.last_name, p.patient_no
        FROM invoices i
        JOIN patients p ON p.id = i.patient_id
        WHERE i.id = ?
    ");
    $chk->execute([$invoiceId]);
    $oldInvoice = $chk->fetch();
    if (!$oldInvoice) error('Invoice not found', 404);

    $itemStmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id=? ORDER BY id ASC");
    $itemStmt->execute([$invoiceId]);
    $oldItems = $itemStmt->fetchAll();

    if (empty($oldItems)) {
        error('Invoice has no items to edit', 422);
    }

    $items = $input['items'] ?? [];
    if (!is_array($items) || count($items) === 0) {
        error('Invoice must contain at least one item', 422);
    }

    $pdo->beginTransaction();

    // 1. Update invoice adjustments if provided (discount, tax, notes)
    $discount = isset($input['discount']) ? (float)$input['discount'] : (float)($oldInvoice['discount'] ?? 0);
    $tax = isset($input['tax']) ? (float)$input['tax'] : (float)($oldInvoice['tax'] ?? 0);
    $notes = $input['notes'] ?? $oldInvoice['notes'];

    $pdo->prepare("
        UPDATE invoices 
        SET discount=?, tax=?, notes=?, updated_at=NOW()
        WHERE id=?
    ")->execute([$discount, $tax, $notes, $invoiceId]);

    // 2. Update existing items by price ONLY (preserve description, category, service_id, quantity, apply_insurance)
    $oldItemsById = [];
    foreach ($oldItems as $idx => $oi) {
        $oldItemsById[(int)$oi['id']] = $oi;
    }

    $updateItemStmt = $pdo->prepare("
        UPDATE invoice_items 
        SET unit_price = ?, insurance_price = ?, patient_topup = ?, total = ?
        WHERE id = ? AND invoice_id = ?
    ");

    $priceSummaryParts = [];
    foreach ($items as $idx => $it) {
        $itemId = null;
        if (isset($it['id']) && isset($oldItemsById[(int)$it['id']])) {
            $itemId = (int)$it['id'];
        } elseif (isset($oldItems[$idx])) {
            $itemId = (int)$oldItems[$idx]['id'];
        }

        if (!$itemId || !isset($oldItemsById[$itemId])) {
            continue; // Do not insert new items - price edits only on existing items
        }

        $orig = $oldItemsById[$itemId];
        $qty = max(1, (int)$orig['quantity']);
        $newUnitPrice = max(0, (float)($it['unit_price'] ?? $orig['unit_price']));
        $newInsPrice = max(0, (float)($it['insurance_price'] ?? $orig['insurance_price']));

        // Consultation line switched to another consultation service: take its name and price (insurer-agreed price when insured)
        $newSvc = (int)($it['service_id'] ?? 0);
        if ($orig['category'] === 'consultation' && $newSvc && $newSvc !== (int)$orig['service_id']) {
            $sq = $pdo->prepare("SELECT procedure_name, " . facilityPriceColumn($pdo) . " AS price FROM service_catalog WHERE id = ? AND (speciality = 'Consultation' OR procedure_name LIKE 'MEDICAL CERTIFICAT%') AND is_active = 1");
            $sq->execute([$newSvc]);
            $svc = $sq->fetch(PDO::FETCH_ASSOC);
            if (!$svc) { $pdo->rollBack(); error('Invalid consultation service', 422); }
            $newUnitPrice = tariffLinePrice($pdo, (int)($oldInvoice['visit_id'] ?? 0), $newSvc, (float)$svc['price']); $newInsPrice = 0.0; // foreign self pay: regional price
            if (!empty($oldInvoice['insurance_id']) && (int)$orig['apply_insurance']) {
                $cq = $pdo->prepare("SELECT COALESCE((SELECT company_id FROM patient_insurance WHERE id = ? AND patient_id = ?), ?)");
                $cq->execute([(int)$oldInvoice['insurance_id'], (int)$oldInvoice['patient_id'], (int)$oldInvoice['insurance_id']]);
                $ip = $pdo->prepare("SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = ? LIMIT 1");
                $ip->execute([$newSvc, (int)$cq->fetchColumn()]);
                $agreed = $ip->fetchColumn();
                if ($agreed !== false) $newUnitPrice = $newInsPrice = (float)$agreed;
            }
            $pdo->prepare("UPDATE invoice_items SET service_id = ?, description = ? WHERE id = ?")->execute([$newSvc, 'Consultation Fee — ' . $svc['procedure_name'], $itemId]);
            $priceSummaryParts[] = "{$orig['description']} → {$svc['procedure_name']}";
        }
        if (abs((float)$orig['unit_price'] - $newUnitPrice) > 0.01 || abs((float)$orig['insurance_price'] - $newInsPrice) > 0.01 || ($newSvc && $newSvc !== (int)$orig['service_id'] && $orig['category'] === 'consultation')) {
            invRequireLineOwner($pdo, $orig + ['inv_created_by' => $oldInvoice['created_by'] ?? null], !($newSvc && $newSvc !== (int)$orig['service_id']) && $newUnitPrice > 0);
        }
        $newTopup = 0; // top-ups removed
        $itemDisc = (float)($orig['discount'] ?? 0);
        $lineTotal = max(0, ($qty * $newUnitPrice) - $itemDisc);

        $updateItemStmt->execute([
            $newUnitPrice,
            $newInsPrice,
            $newTopup,
            $lineTotal,
            $itemId,
            $invoiceId
        ]);

        if (abs((float)$orig['unit_price'] - $newUnitPrice) > 0.01) {
            $priceSummaryParts[] = "{$orig['description']}: " . number_format($orig['unit_price']) . " → " . number_format($newUnitPrice) . " RWF";
        }
    }

    // 3. Recalculate invoice totals & balance
    recalcInvoice($pdo, $invoiceId);

    // 4. Fetch updated invoice and items for audit log
    $newInvStmt = $pdo->prepare("SELECT * FROM invoices WHERE id=?");
    $newInvStmt->execute([$invoiceId]);
    $newInvoice = $newInvStmt->fetch();

    $newItemStmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id=? ORDER BY id ASC");
    $newItemStmt->execute([$invoiceId]);
    $newItems = $newItemStmt->fetchAll();

    // 5. Update Journal Entry
    $insIdForJe = !empty($newInvoice['insurance_id']) ? (int)$newInvoice['insurance_id'] : null;
    recalcJournalEntry($pdo, $invoiceId, (float)$newInvoice['total'], (int)$newInvoice['patient_id'], $insIdForJe);

    // 6. Formulate summary of changes
    $oldTotal = (float)($oldInvoice['total'] ?? 0);
    $newTotal = (float)($newInvoice['total'] ?? 0);
    $summaryParts = [];

    if (abs($oldTotal - $newTotal) > 0.01) {
        $summaryParts[] = "Total: " . number_format($oldTotal) . " → " . number_format($newTotal) . " RWF";
    }
    if (!empty($priceSummaryParts)) {
        $summaryParts[] = "Price adjustments: " . implode(', ', $priceSummaryParts);
    }
    if (empty($summaryParts)) {
        $summaryParts[] = "Invoice prices updated (" . count($newItems) . " items)";
    }
    $summaryText = implode('; ', $summaryParts);

    // 7. Record in audit log
    $adminUserId = $_SESSION['user_id'] ?? null;
    $adminUserName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? ''));
    if (empty($adminUserName) && $adminUserId) {
        $uStmt = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id=?");
        $uStmt->execute([$adminUserId]);
        $adminUserName = $uStmt->fetchColumn() ?: ('User #'.$adminUserId);
    }
    if (empty($adminUserName)) $adminUserName = 'Administrator';

    $pdo->prepare("
        INSERT INTO invoice_edit_logs 
        (invoice_id, user_id, user_name, action_type, edit_summary, old_values, new_values, edit_reason, ip_address, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,NOW())
    ")->execute([
        $invoiceId,
        $adminUserId,
        $adminUserName,
        'edit_invoice_price',
        $summaryText,
        json_encode(['invoice' => $oldInvoice, 'items' => $oldItems]),
        json_encode(['invoice' => $newInvoice, 'items' => $newItems]),
        $editReason,
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
    ]);

    $pdo->commit();

    success([
        'invoice' => $newInvoice,
        'items' => $newItems
    ], 'Invoice prices updated and journal entry synchronized successfully');
}

// ===== PUT — edit item price / update invoice =====
if ($method === 'PUT') {
    if (!$id) error('Invoice ID required',422);
    ensureInvoiceEditLogsTable($pdo);
    
    // Check admin authorization for modifications
    if (!isUserAdmin($pdo)) {
        error('Access denied: only Administrators or isAdmin are authorized to edit invoices.', 403);
    }

    $chk = $pdo->prepare("SELECT id, status, paid_amount, total, patient_id, insurance_id FROM invoices WHERE id=?");
    $chk->execute([$id]);
    $invoice = $chk->fetch();
    if (!$invoice) error('Invoice not found',404);

    $input = json_decode(file_get_contents('php://input'),true) ?? [];
    $action2 = $input['action'] ?? 'update';
    $editReason = trim($input['edit_reason'] ?? $input['reason'] ?? 'Invoice price modified by Admin');

    // Admin info for audit
    $adminUserId = $_SESSION['user_id'] ?? null;
    $adminUserName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? ''));
    if (empty($adminUserName) && $adminUserId) {
        $uStmt = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) FROM users WHERE id=?");
        $uStmt->execute([$adminUserId]);
        $adminUserName = $uStmt->fetchColumn() ?: ('User #'.$adminUserId);
    }
    if (empty($adminUserName)) $adminUserName = 'Administrator';

    if ($action2 === 'add_item') {
        error('Action not permitted: Adding new items is disabled. Invoices can only be edited by price.', 403);
    }

    if ($action2 === 'remove_item') {
        error('Action not permitted: Deleting items is disabled. Invoices can only be edited by price.', 403);
    }

    if ($action2 === 'edit_item') {
        $itemId = (int)($input['item_id']??0);
        if (!$itemId) error('item_id required',422);

        $itOldStmt = $pdo->prepare("SELECT * FROM invoice_items WHERE id=? AND invoice_id=?");
        $itOldStmt->execute([$itemId, $id]);
        $oldRow = $itOldStmt->fetch();
        if (!$oldRow) error('Invoice item not found', 404);

        $price = isset($input['unit_price']) ? (float)$input['unit_price'] : (float)$oldRow['unit_price'];
        $insPrice = isset($input['insurance_price']) ? (float)$input['insurance_price'] : (float)$oldRow['insurance_price'];
        $topup = 0; // top-ups removed
        $disc = isset($input['discount']) ? (float)$input['discount'] : (float)$oldRow['discount'];

        $qty = (int)$oldRow['quantity'];
        $total = max(0, ($qty * $price) - $disc);
        
        $pdo->prepare("UPDATE invoice_items SET unit_price=?, insurance_price=?, patient_topup=?, discount=?, total=? WHERE id=? AND invoice_id=?")
            ->execute([$price, $insPrice, $topup, $disc, $total, $itemId, $id]);
        recalcInvoice($pdo,$id);

        // Audit log
        $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
            ->execute([$id, $adminUserId, $adminUserName, 'edit_item_price', "Updated price for '{$oldRow['description']}' to " . number_format($price) . " RWF", $editReason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

        success(null,'Item price updated and journal entry synchronized');
    }

    if ($action2 === 'payment') {
        $paid = (float)($input['paid_amount']??0);
        $invStmt = $pdo->prepare("SELECT total FROM invoices WHERE id=?");
        $invStmt->execute([$id]);
        $total = (float)$invStmt->fetchColumn();
        $balance = max(0,$total-$paid);
        if ($balance <= 1.05 && ($paid > 0 || $total == 0)) {
            $balance = 0;
        }
        $status  = $balance<=0 ? 'paid' : ($paid>0 ? 'partial' : 'issued');
        $pdo->prepare("UPDATE invoices SET paid_amount=?,balance=?,status=? WHERE id=?")->execute([$paid,$balance,$status,$id]);
        debtSync($pdo, (int)$id);
        success(null,'Payment updated');
    }

    // General field update (discount, tax, notes)
    $allowed = ['discount','tax','notes'];
    $fields=[]; $params=[];
    foreach ($allowed as $f) {
        if (array_key_exists($f,$input)) { $fields[]="$f=?"; $params[]=$input[$f]; }
    }
    if ($fields) {
        $params[]=$id;
        $pdo->prepare("UPDATE invoices SET ".implode(',',$fields)." WHERE id=?")->execute($params);
        recalcInvoice($pdo,$id);

        // Audit log
        $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
            ->execute([$id, $adminUserId, $adminUserName, 'update_fields', "Updated invoice adjustments: " . implode(', ', array_keys($fields)), $editReason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    }
    success(null,'Invoice updated and journal entry synchronized');
}

// ===== DELETE =====
if ($method === 'DELETE') {
    if (!$id) error('Invoice ID required',422);
    ensureInvoiceEditLogsTable($pdo);
    if (!isUserAdmin($pdo)) {
        error('Access denied: only Administrators are authorized to delete invoices.', 403);
    }
    $pdo->beginTransaction();
    try {
        cancelInvoice($pdo, $id, 'Deleted by administrator');
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        error($e->getMessage(), 409);
    }
    $pdo->commit();
    success(null,'Invoice cancelled');
}

error('Method not allowed',405);

} catch(PDOException $e){
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    error('Database error: '.$e->getMessage(),500);
} catch(Exception $e){
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    error('Server error: '.$e->getMessage(),500);
}
?>

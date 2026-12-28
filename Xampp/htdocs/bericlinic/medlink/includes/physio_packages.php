<?php
// includes/physio_packages.php — Physiotherapy packages ("abonnement"): a self-pay patient pays all prescribed sessions in advance.
// One package = one invoice with one line (quantity = sessions, unit price = price of one session), so Billing, payment and reports
// work as for any bill. The sessions bought, the price and the payment are always read from that line, never stored a second time.
// Sessions are ticked off here (physio_package_sessions) without a new visit or a new bill, and only once the bill is fully paid.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/billing-calc.php';
require_once __DIR__ . '/tariff.php';
require_once __DIR__ . '/finance_posting.php';

const PHYSIO_PAGE = 'physiotherapy.php';
const PHYSIO_MAX_SESSIONS = 200;

/** Tables and the sidebar entry. DDL commits, so never inside a transaction. */
function physio_schema(PDO $pdo): void {
    try { $pdo->query("SELECT 1 FROM physio_package_sessions LIMIT 0"); return; } catch (PDOException $e) {}
    if ($pdo->inTransaction()) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS physio_packages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        visit_id INT NOT NULL,
        invoice_id INT NOT NULL,
        invoice_item_id INT NOT NULL,
        service_id INT NOT NULL,
        service_name VARCHAR(500) NOT NULL,
        per_week INT NOT NULL,
        weeks INT NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        notes TEXT NULL,
        stopped_at DATETIME NULL,
        stopped_by INT NULL,
        stop_reason VARCHAR(500) NULL,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pp_patient (patient_id), KEY idx_pp_visit (visit_id), KEY idx_pp_invoice (invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$pdo->query("SELECT 1 FROM nav_menu_items WHERE url LIKE '" . PHYSIO_PAGE . "%' LIMIT 1")->fetchColumn()) {
        $menu = (int)$pdo->query("SELECT menu_id FROM nav_menu_items WHERE url = 'department.php' LIMIT 1")->fetchColumn();
        if ($menu) {
            $pdo->prepare("INSERT INTO nav_menu_items (menu_id, title, url, icon, item_order, is_active) VALUES (?, 'Physiotherapy Packages', ?, 'fas fa-person-walking', 7, 1)")
                ->execute([$menu, PHYSIO_PAGE . '?module=physiotherapy']);
            $pdo->prepare("INSERT IGNORE INTO role_menu_access (role_id, menu_item_id) SELECT id, ? FROM roles WHERE slug IN ('admin','doctor','nurse','receptionist')")
                ->execute([(int)$pdo->lastInsertId()]);
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS physio_package_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        package_id INT NOT NULL,
        session_date DATE NOT NULL,
        notes TEXT NULL,
        done_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pps_package (package_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");   // last: its presence means everything above is done
}

/** Who gives treatments (records sessions): the receptionist only sells and follows the packages. */
function physio_is_clinical(PDO $pdo): bool {
    $q = $pdo->prepare("SELECT 1 FROM users u WHERE u.id = ? AND (u.role IN ('doctor','nurse','admin') OR EXISTS
        (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug IN ('doctor','nurse','admin')))");
    $q->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return (bool)$q->fetchColumn();
}

function physio_dept_id(PDO $pdo): ?int {
    return (int)$pdo->query("SELECT id FROM departments WHERE code = 'PHYSIO' OR name LIKE 'Physio%' ORDER BY (code = 'PHYSIO') DESC, id LIMIT 1")->fetchColumn() ?: null;
}

/** SQL: the visit is paid by the patient ("Private" insurer = self pay). */
function physio_self_pay_sql(string $v = 'v'): string {
    return "($v.payment_type = 'self_pay' OR $v.insurance_id IS NULL OR COALESCE((SELECT pi.company_id FROM patient_insurance pi WHERE pi.id = $v.insurance_id AND pi.patient_id = $v.patient_id), $v.insurance_id) = " . FIN_PRIVATE_INSURER . ")";
}

/** Packages with their bill and sessions used. $where uses k (package), p (patient). */
function physio_rows(PDO $pdo, string $where = '1=1', array $params = [], int $limit = 300): array {
    $q = $pdo->prepare("SELECT k.*, p.patient_no, CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.phone, v.visit_no,
            i.invoice_no, i.status AS invoice_status, i.total, i.balance, i.paid_amount, ii.quantity AS sessions, ii.unit_price,
            CONCAT(u.first_name, ' ', u.last_name) AS created_by_name,
            (SELECT COUNT(*) FROM physio_package_sessions s WHERE s.package_id = k.id) AS used,
            (SELECT MAX(s.session_date) FROM physio_package_sessions s WHERE s.package_id = k.id) AS last_session
        FROM physio_packages k JOIN patients p ON p.id = k.patient_id LEFT JOIN visits v ON v.id = k.visit_id
        LEFT JOIN invoices i ON i.id = k.invoice_id LEFT JOIN invoice_items ii ON ii.id = k.invoice_item_id AND ii.invoice_id = k.invoice_id
        LEFT JOIN users u ON u.id = k.created_by
        WHERE $where ORDER BY k.id DESC LIMIT $limit");
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['sessions'] = (int)$r['sessions']; $r['used'] = (int)$r['used'];
        $r['left'] = max(0, $r['sessions'] - $r['used']);
        $r['status'] = $r['stopped_at'] || !$r['sessions'] || $r['invoice_status'] === 'cancelled' ? 'stopped'
            : ($r['invoice_status'] !== 'paid' || (float)$r['balance'] > 0 ? 'unpaid' : ($r['left'] ? 'active' : 'finished'));
    }
    return $rows;
}
function physio_package(PDO $pdo, int $id): ?array { return physio_rows($pdo, 'k.id = ?', [$id], 1)[0] ?? null; }

/** New package: bills sessions × price on its own Self Pay invoice. Throws RuntimeException with a message for the user. */
function physio_create(PDO $pdo, array $in, int $uid): array {
    $visitId = (int)($in['visit_id'] ?? 0); $serviceId = (int)($in['service_id'] ?? 0);
    $perWeek = (int)($in['per_week'] ?? 0); $weeks = (int)($in['weeks'] ?? 0); $sessions = (int)($in['sessions'] ?? 0) ?: $perWeek * $weeks;
    if (!$visitId) throw new RuntimeException('Choose the patient.');
    if (!$serviceId) throw new RuntimeException('Choose the treatment.');
    if ($perWeek < 1 || $perWeek > 14 || $weeks < 1 || $weeks > 52) throw new RuntimeException('Enter the sessions per week (1 to 14) and the number of weeks (1 to 52).');
    if ($sessions < 2 || $sessions > PHYSIO_MAX_SESSIONS) throw new RuntimeException('A package has 2 to ' . PHYSIO_MAX_SESSIONS . ' sessions.');
    $start = (string)($in['start_date'] ?? '') ?: date('Y-m-d');
    $d = DateTime::createFromFormat('!Y-m-d', $start);
    if (!$d || $d->format('Y-m-d') !== $start) throw new RuntimeException('The start date is not valid.');
    ensureVisitInsurers($pdo);   // DDL (invoices.ins_assigned), before the transaction

    $pdo->beginTransaction();
    try {
        $v = $pdo->prepare("SELECT v.patient_id, v.status, v.closed_at, " . physio_self_pay_sql() . " AS self_pay FROM visits v WHERE v.id = ? FOR UPDATE");   // the lock also stops a double click
        $v->execute([$visitId]);
        $visit = $v->fetch(PDO::FETCH_ASSOC);
        if (!$visit) throw new RuntimeException('Visit not found.');
        if ($visit['closed_at'] || $visit['status'] === 'cancelled') throw new RuntimeException('This visit is closed. Open a new visit for the patient first.');
        if (!$visit['self_pay']) throw new RuntimeException('Packages are for self-pay patients only. This visit is paid by an insurance.');
        $s = $pdo->prepare("SELECT procedure_name FROM service_catalog WHERE id = ? AND speciality LIKE 'Physio%' AND is_active = 1");
        $s->execute([$serviceId]);
        $name = $s->fetchColumn();
        if ($name === false) throw new RuntimeException('This treatment is not in the Physiotherapy price list.');
        foreach (physio_rows($pdo, 'k.visit_id = ? AND k.service_id = ?', [$visitId, $serviceId]) as $r)
            if ($r['status'] === 'unpaid') throw new RuntimeException("This patient already has an unpaid package for this treatment (invoice {$r['invoice_no']}).");
        $patientId = (int)$visit['patient_id'];
        $price = servicePrice($pdo, $serviceId, null, visitTariff($pdo, $visitId, $patientId));
        if ($price <= 0) throw new RuntimeException('This treatment has no self-pay price. Set its price first.');
        $total = $price * $sessions; $dept = physio_dept_id($pdo);

        // ins_assigned: the payer of this bill was chosen on purpose, a later insurance on the visit does not take it over
        $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, ins_assigned, subtotal, total, balance, status, notes, created_by, created_at, department_id)
                       VALUES (?,?,?,'self_pay',NULL,1,0,0,0,'draft',?,?,NOW(),?)")
            ->execute([generateInvoiceNo($pdo), $visitId, $patientId, "Physiotherapy package: $sessions sessions paid in advance", $uid, $dept]);
        $invoiceId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, insurance_price, patient_topup, apply_insurance, discount, total, department_id)
                       VALUES (?,?,?,'procedure',?,?,0,0,0,0,?,?)")
            ->execute([$invoiceId, $serviceId, mb_substr($name, 0, 150) . " — package of $sessions sessions", $sessions, $price, $total, $dept]);
        $itemId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO physio_packages (patient_id, visit_id, invoice_id, invoice_item_id, service_id, service_name, per_week, weeks, start_date, end_date, notes, created_by)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$patientId, $visitId, $invoiceId, $itemId, $serviceId, $name, $perWeek, $weeks, $start, (clone $d)->modify('+' . ($weeks * 7 - 1) . ' days')->format('Y-m-d'),
                trim((string)($in['notes'] ?? '')) ?: null, $uid ?: null]);
        $id = (int)$pdo->lastInsertId();
        recalcInvoice($pdo, $invoiceId);
        fin_post_invoice_safe($pdo, $invoiceId);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return physio_package($pdo, $id);
}

/** Locks the package row and returns it: two people can never tick the same last session. */
function physio_lock(PDO $pdo, int $id): array {
    $q = $pdo->prepare("SELECT id FROM physio_packages WHERE id = ? FOR UPDATE");
    $q->execute([$id]);
    if (!$q->fetchColumn()) throw new RuntimeException('Package not found.');
    return physio_package($pdo, $id);
}

function physio_add_session(PDO $pdo, int $id, string $date, string $notes, int $uid): array {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date || $date > date('Y-m-d')) throw new RuntimeException('Enter the date of the session (today or earlier).');
    $pdo->beginTransaction();
    try {
        $k = physio_lock($pdo, $id);
        if ($k['status'] === 'unpaid') throw new RuntimeException("The package is not fully paid yet (invoice {$k['invoice_no']}, " . number_format((float)$k['balance']) . ' RWF left). The patient pays at reception first.');
        if ($k['status'] === 'finished') throw new RuntimeException("All {$k['sessions']} sessions are already used.");
        if ($k['status'] !== 'active') throw new RuntimeException('This package was stopped.');
        $pdo->prepare("INSERT INTO physio_package_sessions (package_id, session_date, notes, done_by) VALUES (?,?,?,?)")->execute([$id, $date, trim($notes) ?: null, $uid ?: null]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return physio_package($pdo, $id);
}

/** A session ticked by mistake: only by the person who recorded it, or an admin. */
function physio_remove_session(PDO $pdo, int $sessionId, int $uid): array {
    $q = $pdo->prepare("SELECT package_id FROM physio_package_sessions WHERE id = ?");
    $q->execute([$sessionId]);
    $id = (int)$q->fetchColumn();
    if (!$id) throw new RuntimeException('Session not found.');
    $pdo->beginTransaction();
    try {
        $k = physio_lock($pdo, $id);
        if ($k['status'] === 'stopped') throw new RuntimeException('This package was stopped; its sessions can no longer be changed.');
        $d = $pdo->prepare("DELETE FROM physio_package_sessions WHERE id = ?" . (isUserAdmin($pdo) ? '' : ' AND done_by = ' . $uid));
        $d->execute([$sessionId]);
        if (!$d->rowCount()) throw new RuntimeException('Only the person who recorded this session, or an admin, can remove it.');
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return physio_package($pdo, $id);
}

/** Ledger: after the bill was lowered, money received above it is owed to the patient (deposits), no longer a paid receivable. The cashier's refund clears it. */
function physio_surplus_to_deposit(PDO $pdo, int $invoiceId): void {
    $due = (float)$pdo->query("SELECT total FROM invoices WHERE id = $invoiceId")->fetchColumn();
    $q = $pdo->prepare("SELECT id, patient_id, amount_paid FROM payment_records WHERE invoice_id = ? AND status = 'completed' ORDER BY id");
    $q->execute([$invoiceId]);
    $before = $move = 0.0; $patient = 0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $after = $before + (float)$p['amount_paid']; $patient = (int)$p['patient_id'];
        if (fin_entries($pdo, 'payment_record', (int)$p['id'])) fin_sync_payment($pdo, (int)$p['id']);   // splits receivable / deposit again by itself
        else $move += max(0, $after - $due) - max(0, $before - $due);                                      // cashier screen payments are posted once, all on the receivable
        $before = $after;
    }
    if (($move = round($move, 2)) <= 0) return;
    fin_post($pdo, ['type' => 'physio_stop', 'ref_id' => $invoiceId, 'description' => 'Physiotherapy package stopped: money to give back to the patient', 'lines' => [
        ['account_id' => fin_patient_acct($pdo, $patient), 'debit' => $move, 'credit' => 0, 'desc' => 'Sessions not used'],
        ['account_id' => fin_acct($pdo, 'deposits'), 'debit' => 0, 'credit' => $move, 'desc' => 'To give back to the patient']]]);
}

/** The patient stops: only the sessions used stay on the bill. Money paid for the others is given back from Invoicing. Returns the package + 'refund'. */
function physio_stop(PDO $pdo, int $id, string $reason, int $uid): array {
    if (trim($reason) === '') throw new RuntimeException('Write the reason.');
    $pdo->beginTransaction();
    try {
        $k = physio_lock($pdo, $id);
        if ($k['status'] === 'stopped') throw new RuntimeException('This package is already stopped.');
        if ($k['status'] === 'finished') throw new RuntimeException('All sessions of this package are used.');
        $inv = (int)$k['invoice_id'];
        $debt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM patient_debts WHERE invoice_id = ? AND status = 'outstanding'");
        try { $debt->execute([$inv]); $open = (float)$debt->fetchColumn(); } catch (PDOException $e) { $open = 0; }   // table not created yet
        if ($open > 0) throw new RuntimeException('This bill is a debt with Finance. Finance must clear it first.');
        // Money received: the bill stays (at 0 when no session was used) so the cashier sees it and gives the money back there
        if (!$k['used'] && (float)$k['paid_amount'] <= 0) cancelInvoice($pdo, $inv, 'Physiotherapy package stopped before the first session');
        else {
            $pdo->prepare("UPDATE invoice_items SET discount = ROUND(discount * ? / quantity, 2), quantity = ?, total = GREATEST(0, ? * unit_price - discount), description = ? WHERE id = ?")
                ->execute([$k['used'], $k['used'], $k['used'], mb_substr($k['service_name'], 0, 140) . " — {$k['used']} of {$k['sessions']} sessions (package stopped)", (int)$k['invoice_item_id']]);
            recalcInvoice($pdo, $inv);
            fin_post_invoice_safe($pdo, $inv);
            physio_surplus_to_deposit($pdo, $inv);
        }
        $pdo->prepare("UPDATE physio_packages SET stopped_at = NOW(), stopped_by = ?, stop_reason = ? WHERE id = ?")->execute([$uid ?: null, mb_substr(trim($reason), 0, 500), $id]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $k = physio_package($pdo, $id);
    $k['refund'] = $k['invoice_status'] === 'cancelled' ? 0 : max(0, (float)$k['paid_amount'] - (float)$k['total']);
    return $k;
}

if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    try { physio_schema($GLOBALS['pdo']); } catch (Throwable $e) { error_log('physio_schema: ' . $e->getMessage()); }
}

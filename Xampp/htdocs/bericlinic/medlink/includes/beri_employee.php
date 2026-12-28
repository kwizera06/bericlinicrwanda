<?php
// includes/beri_employee.php — BERI Clinic employees who come with ANOTHER insurer (RSSB, BRITAM...).
// The receptionist marks the visit (visits.beri_employee). The insurer pays its % as usual, then "BERI CLINIC (Staff)" comes in:
//  - covered line: BERI pays the whole co-pay left, the employee 0
//  - line the insurer does not cover (also on a separate Self Pay bill of the visit): BERI pays 85%, the employee 15%, at the price on the bill
// BERI's part is invoices.beri_share, posted on its receivable account. With BERI insurance itself it pays 85% and the employee 15%
// of everything, also items it has no price for: beri_own_bill() keeps those on the BERI insurance bill.
// beri_items_split() is the only place that works the amounts out; reports read the stored invoices.beri_share or beri_split().

require_once __DIR__ . '/invoice_rate.php';   // private lines, insurance rate of one visit

const BERI_UNCOVERED_PCT = 15;   // % of a line the other insurer does not cover that the employee pays

/** Columns + the 85% plan of BERI insurance. ALTER commits, so never inside a transaction. */
function beri_schema(PDO $pdo): void {
    try { $pdo->query("SELECT beri_paid FROM invoices LIMIT 0"); return; } catch (PDOException $e) {}
    if ($pdo->inTransaction()) return;
    $add = function (string $table, string $col, string $def) use ($pdo) {
        if (!$pdo->query("SHOW COLUMNS FROM $table LIKE '$col'")->fetch()) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
    };
    $add('patients', 'beri_employee', 'TINYINT(1) NOT NULL DEFAULT 0');
    $add('visits', 'beri_employee', 'TINYINT(1) NOT NULL DEFAULT 0');
    $add('invoices', 'beri_share', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
    $id = beri_insurer_id($pdo);
    if ($id && !$pdo->query("SELECT 1 FROM insurance_packages WHERE company_id = $id LIMIT 1")->fetchColumn()) {
        $pdo->prepare("INSERT INTO insurance_packages (company_id, name, code, coverage_limit, copayment_percentage, effective_date, covered_services, exclusions, status, notes)
                       VALUES (?, 'BASIC 85%', ?, 0, 15, CURDATE(), '', '', 'active', 'BERI employees: 85% covered, 15% paid by the employee')")->execute([$id, 'CUSTOM-' . $id . '-85']);
    }
    $add('invoices', 'beri_paid', 'DECIMAL(12,2) NOT NULL DEFAULT 0');   // last: its presence means everything above is done
}

/** insurance_companies.id of "BERI CLINIC (Staff)"; 0 when this database has none (then nobody's co-pay is covered). */
function beri_insurer_id(PDO $pdo): int {
    static $id = null;
    return $id ??= (int)$pdo->query("SELECT id FROM insurance_companies WHERE name LIKE 'BERI CLINIC%' ORDER BY (id = 44) DESC, id LIMIT 1")->fetchColumn();
}
function beri_insurer_name(PDO $pdo): string {
    static $n = null;
    return $n ??= (string)($pdo->query("SELECT name FROM insurance_companies WHERE id = " . beri_insurer_id($pdo))->fetchColumn() ?: 'BERI CLINIC (Staff)');
}

/** Only the receptionist marks employees. */
function beri_can_mark(PDO $pdo): bool {
    $q = $pdo->prepare("SELECT 1 FROM users u WHERE u.id = ? AND (u.role = 'receptionist' OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = 'receptionist'))");
    $q->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return (bool)$q->fetchColumn();
}

/** Does the other insurer cover this line? Same rule as itemsPatientShare(): without any per-line flag the whole bill is covered. */
function beri_line_covered(array $line, bool $anyFlag): bool {
    return !$anyFlag || (int)($line['apply_insurance'] ?? 0) > 0;
}
function beri_any_flag(array $items): bool {
    foreach ($items as $l) if ((int)($l['apply_insurance'] ?? 0) > 0 || (float)($l['insurance_price'] ?? 0) > 0 || !empty($l['is_private'])) return true;
    return false;
}

/** The split of a marked visit's bill lines: patient + beri + insurer = $total; 'lines' = BERI's part per line (same keys as $items).
 *  $selfBill: a Self Pay bill of the insured visit, so no line is covered by the insurer. */
function beri_items_split(array $items, float $copay, float $total, bool $spread, bool $selfBill): array {
    require_once __DIR__ . '/billing-calc.php';
    $flag = beri_any_flag($items);
    $base = fn($l) => max(0, (float)($l['unit_price'] ?? 0) * (int)($l['quantity'] ?: 1) - (float)($l['discount'] ?? 0));
    $sum = array_sum(array_map($base, $items));
    $scale = ($spread || $selfBill) && $sum > 0 && $total < $sum ? $total / $sum : 1.0;   // bill discount shared over the lines
    if ($selfBill) { $open = round($total); $cop = 0.0; }
    else {
        $open = min($total, itemsPatientShare($items, 0, $total, $spread));                          // lines the insurer does not cover
        $cop  = max(0, min($total, itemsPatientShare($items, $copay, $total, $spread)) - $open);      // co-pay of the covered lines
    }
    $patient = 0.0; $weight = [];
    foreach ($items as $k => $l) {
        if (!$selfBill && beri_line_covered($l, $flag)) {
            $ip = (float)($l['insurance_price'] ?? 0);
            $weight[$k] = ($ip > 0 ? max(0, $ip * (int)($l['quantity'] ?: 1) - (float)($l['discount'] ?? 0)) : $base($l)) * $copay / 100;
        } else {
            $mine = !empty($l['is_private']) ? round($base($l)) : round($base($l) * BERI_UNCOVERED_PCT / 100);   // private line: all of it; per line, as the cashier screen shows it
            $patient += $mine; $weight[$k] = $base($l) - $mine;
        }
    }
    $patient = $sum > 0 ? round($patient * $scale) : round($open * BERI_UNCOVERED_PCT / 100);
    $patient = min($open, $patient);
    $beri = $cop + $open - $patient;
    // BERI's part line by line, in whole francs that add up to $beri
    $all = array_sum($weight); $run = 0.0; $given = 0.0; $lines = [];
    foreach ($weight as $k => $w) { $run += $w; $upTo = $all > 0 ? round($beri * $run / $all) : 0.0; $lines[$k] = $upTo - $given; $given = $upTo; }
    return ['patient' => $patient, 'beri' => $beri, 'insurer' => $selfBill ? 0.0 : round($total - $patient - $beri, 2), 'copay' => $copay, 'lines' => $lines];
}

/** Who pays what on an invoice of a marked visit, 'lines' keyed by invoice_items.id. Null = the normal rule applies (not marked, visit without
 *  insurance, BERI insurance itself, or nothing for BERI to cover). $total: the new total when it is not saved yet. */
function beri_split(PDO $pdo, int $invoiceId, ?float $total = null): ?array {
    $q = $pdo->prepare("SELECT i.total, i.patient_id, i.insurance_id, i.payment_type, i.discount_spread, v.payment_type AS visit_pay,
                               COALESCE(pi.company_id, i.insurance_id) AS company_id, COALESCE(pv.company_id, v.insurance_id) AS visit_company
                        FROM invoices i JOIN visits v ON v.id = i.visit_id
                        LEFT JOIN patient_insurance pi ON pi.id = i.insurance_id AND pi.patient_id = i.patient_id
                        LEFT JOIN patient_insurance pv ON pv.id = v.insurance_id AND pv.patient_id = v.patient_id
                        WHERE i.id = ? AND v.beri_employee = 1");
    $q->execute([$invoiceId]);
    $i = $q->fetch(PDO::FETCH_ASSOC);
    $beri = $i ? beri_insurer_id($pdo) : 0;
    if (!$beri) return null;
    require_once __DIR__ . '/billing-calc.php';
    $insured = fn($pay, $company) => in_array($pay, ['insurance', 'mixed'], true) && (int)$company > 0 && (int)$company !== PRIVE_INSURANCE_ID;
    $selfBill = !$insured($i['payment_type'], $i['company_id']);
    if ($selfBill ? (!$insured($i['visit_pay'], $i['visit_company']) || (int)$i['visit_company'] === $beri)
                  : ((int)$i['insurance_id'] === $beri || (int)$i['company_id'] === $beri)) return null;
    $copay = $selfBill ? 100.0 : invoiceCopay($pdo, $invoiceId);
    if (!$selfBill && $copay >= 100) return null;
    $it = $pdo->prepare("SELECT id, quantity, unit_price, insurance_price, patient_topup, apply_insurance, discount, is_private FROM invoice_items WHERE invoice_id = ? ORDER BY id");
    $it->execute([$invoiceId]);
    $items = array_column($it->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    $b = beri_items_split($items, $copay, $total ?? (float)$i['total'], (bool)$i['discount_spread'], $selfBill);
    return $b['beri'] > 0 ? $b : null;
}

/** Visit paid by BERI insurance: an item it has no price for (a drug) stays on its bill at the price charged, 85% BERI / 15% employee,
 *  instead of going to Self Pay. Called before every calculation of an invoice. Not touched: Self Pay bills with money received, and
 *  bills the cashier put on Self Pay by choice (ins_assigned). True when the bill was changed. */
function beri_own_bill(PDO $pdo, int $invoiceId): bool {
    $beri = beri_insurer_id($pdo);
    if (!$beri) return false;
    $q = $pdo->prepare("SELECT i.payment_type, i.status, i.paid_amount, i.ins_assigned, COALESCE(pi.company_id, i.insurance_id) AS company_id,
                               v.payment_type AS visit_pay, COALESCE(pv.company_id, v.insurance_id) AS visit_company
                        FROM invoices i JOIN visits v ON v.id = i.visit_id
                        LEFT JOIN patient_insurance pi ON pi.id = i.insurance_id AND pi.patient_id = i.patient_id
                        LEFT JOIN patient_insurance pv ON pv.id = v.insurance_id AND pv.patient_id = v.patient_id
                        WHERE i.id = ?");
    $q->execute([$invoiceId]);
    $i = $q->fetch(PDO::FETCH_ASSOC);
    if (!$i || $i['status'] === 'cancelled') return false;
    $insured = fn($pay, $company) => in_array($pay, ['insurance', 'mixed'], true) && (int)$company === $beri;
    $changed = 0;
    if ($i['payment_type'] === 'self_pay' && !(int)$i['ins_assigned'] && (float)$i['paid_amount'] <= 0 && $insured($i['visit_pay'], $i['visit_company']) && !inv_has_private($pdo, $invoiceId)) {
        $pdo->prepare("UPDATE invoices SET payment_type = 'insurance', insurance_id = ? WHERE id = ?")->execute([$beri, $invoiceId]);
        $changed = 1;
    } elseif (!$insured($i['payment_type'], $i['company_id'])) return false;
    $u = $pdo->prepare("UPDATE invoice_items SET apply_insurance = 1 WHERE invoice_id = ? AND COALESCE(apply_insurance, 0) = 0 AND is_private = 0");
    $u->execute([$invoiceId]);
    return $changed + $u->rowCount() > 0;
}

/** What the patient owes on the invoice when the visit is marked, else $normal. */
function beri_patient_due(PDO $pdo, int $invoiceId, float $normal, ?float $total = null): float {
    $b = beri_split($pdo, $invoiceId, $total);
    if ($b) return $b['patient'];
    // a line charged as private is paid in full by the patient: the flat % of the bill does not apply
    if (inv_has_private($pdo, $invoiceId)) {
        require_once __DIR__ . '/billing-calc.php';
        if ($total === null) { $q = $pdo->prepare("SELECT total FROM invoices WHERE id = ?"); $q->execute([$invoiceId]); $total = (float)$q->fetchColumn(); }
        return min($total, invoicePatientShare($pdo, $invoiceId, invoiceCopay($pdo, $invoiceId), $total));
    }
    return $normal;
}

/** "RSSB + BERI CLINIC (Staff)": who covers the invoice, for the screens and the printed invoice. */
function beri_payer_label(PDO $pdo, ?string $insurer): string {
    return trim((string)$insurer) === '' ? beri_insurer_name($pdo) : $insurer . ' + ' . beri_insurer_name($pdo);
}

/** Invoice row for the cashier screens: names both payers, and tells the page per line what % the employee pays (beri_patient_pct). */
function beri_invoice_view(PDO $pdo, array &$inv): void {
    if ((float)($inv['beri_share'] ?? 0) <= 0) return;
    $self = !in_array($inv['payment_type'] ?? '', ['insurance', 'mixed'], true);
    $inv['insurer_copayment'] = $inv['copayment_percentage'] ?? null;
    $inv['copayment_percentage'] = $self ? BERI_UNCOVERED_PCT : 0;
    $inv['company_name'] = $self ? beri_insurer_name($pdo) : beri_payer_label($pdo, $inv['company_name'] ?? '');
    if (empty($inv['items'])) return;
    $flag = beri_any_flag($inv['items']);
    foreach ($inv['items'] as &$l) $l['beri_patient_pct'] = !empty($l['is_private']) ? 100 : (!$self && beri_line_covered($l, $flag) ? 0 : BERI_UNCOVERED_PCT);
    unset($l);
}

/** After the visit's insurance changed: the Self Pay bills of an employee's or a BERI-insured visit follow the new payer. */
function beri_refresh_self_bills(PDO $pdo, int $visitId): void {
    require_once __DIR__ . '/billing-calc.php';
    require_once __DIR__ . '/finance_posting.php';
    $q = $pdo->prepare("SELECT i.id FROM invoices i JOIN visits v ON v.id = i.visit_id WHERE v.id = ? AND (v.beri_employee = 1 OR v.insurance_id = " . beri_insurer_id($pdo) . ") AND i.payment_type = 'self_pay' AND i.status <> 'cancelled'");
    $q->execute([$visitId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) { recalcInvoice($pdo, (int)$id); fin_post_invoice_safe($pdo, (int)$id); }
}

/**
 * Marks / unmarks a visit (any date, also finished or closed: only the bill changes, not the medical record) and re-works its invoices.
 * The patient keeps the mark for the next visits. Returns ['covered' => now on BERI, 'due' => patient still owes, 'refund' => paid too much].
 */
function beri_mark_visit(PDO $pdo, int $visitId, bool $on, int $uid): array {
    require_once __DIR__ . '/billing-calc.php';
    require_once __DIR__ . '/finance_posting.php';
    ensurePatientDebtsTable($pdo);   // DDL, before the transaction
    $pdo->beginTransaction();
    try {
        $v = $pdo->prepare("SELECT patient_id, status FROM visits WHERE id = ? FOR UPDATE");
        $v->execute([$visitId]);
        $v = $v->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw new RuntimeException('Visit not found');
        if ($v['status'] === 'cancelled') throw new RuntimeException('This visit was cancelled');
        if (!$on && (float)$pdo->query("SELECT COALESCE(SUM(beri_paid), 0) FROM invoices WHERE visit_id = $visitId AND status <> 'cancelled'")->fetchColumn() > 0)
            throw new RuntimeException('The BERI share of this visit was already settled in Insurance, so the employee mark cannot be removed.');
        $pdo->prepare("UPDATE visits SET beri_employee = ? WHERE id = ?")->execute([(int)$on, $visitId]);
        $pdo->prepare("UPDATE patients SET beri_employee = ? WHERE id = ?")->execute([(int)$on, (int)$v['patient_id']]);
        $out = ['covered' => 0.0, 'due' => 0.0, 'refund' => 0.0];
        foreach ($pdo->query("SELECT id, beri_share FROM invoices WHERE visit_id = $visitId AND status <> 'cancelled' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $inv) {
            $id = (int)$inv['id'];
            $b = beri_split($pdo, $id);
            if (!$b && (float)$inv['beri_share'] == 0) {   // not concerned: left exactly as it is
                $out['due'] += (float)$pdo->query("SELECT IF(status IN ('issued','partial'), balance, 0) FROM invoices WHERE id = $id")->fetchColumn();
                continue;
            }
            recalcInvoice($pdo, $id);
            if ($b) {
                fin_post_invoice($pdo, $id);   // ledger: patient, insurer and BERI receivables
                foreach ($pdo->query("SELECT id FROM payment_records WHERE invoice_id = $id AND amount_paid <> 0")->fetchAll(PDO::FETCH_COLUMN) as $pr)
                    if (fin_entries($pdo, 'payment_record', $pr)) fin_sync_payment($pdo, (int)$pr);   // money above the new share becomes a deposit to give back
                $paid = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM payment_records WHERE invoice_id = $id AND status = 'completed'")->fetchColumn();
                $out['refund'] += max(0, round($paid - $b['patient']));
                $out['covered'] += $b['beri'];
            }
            $bal = (float)$pdo->query("SELECT balance FROM invoices WHERE id = $id")->fetchColumn();
            if ($b && $bal <= 0) {   // nothing left to pay: no need for the cashier to confirm it, and a debt sent to Finance ends here
                $pdo->exec("UPDATE invoices SET status = 'paid' WHERE id = $id");
                $pdo->prepare("UPDATE patient_debts SET status = 'cleared', resolved_by = ?, resolved_at = NOW(), resolution_note = 'BERI employee: covered by BERI CLINIC (Staff)' WHERE invoice_id = ? AND status = 'outstanding'")
                    ->execute([$uid ?: null, $id]);
            } elseif ($b) {
                $pdo->prepare("UPDATE patient_debts SET amount = LEAST(amount, ?) WHERE invoice_id = ? AND status = 'outstanding'")->execute([$bal, $id]);
            }
            $out['due'] += $bal;
        }
        $pdo->commit();
        return $out;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    try { beri_schema($GLOBALS['pdo']); } catch (Throwable $e) { error_log('beri_schema: ' . $e->getMessage()); }
}

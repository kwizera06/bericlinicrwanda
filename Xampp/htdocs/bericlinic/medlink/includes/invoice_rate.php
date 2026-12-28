<?php
// includes/invoice_rate.php — two cashier corrections on an insured bill:
//  1. "Private" line: one procedure / medicine / other of an insured patient is charged at the self-pay price and paid in full by the patient.
//     invoice_items.is_private = 1 (label for screens and reports), apply_insurance = 0 (so every share calculation leaves it to the patient);
//     Also on a Self Pay bill of an insured visit (items the insurer does not cover).
//     private_prev keeps what the line was before, for "undo". A bill whose lines are ALL private becomes a Self Pay bill.
//  2. Insurance rate of ONE visit: visit_ins_rates (visit + insurer) wins over the % of the patient's plan, for the bills already made
//     (also paid ones) and the ones still to come. Other visits of the patient keep their own rate.
//     A bill that is Paid stays Paid: what the patient still owes because of the new rate is invoices.rate_due (and the balance).

/** Table + columns. ALTER commits, so never inside a transaction. */
function inv_rate_schema(PDO $pdo): void {
    try { $pdo->query("SELECT i.rate_due, r.copay_pct FROM invoices i, visit_ins_rates r LIMIT 0"); return; } catch (PDOException $e) {}
    if ($pdo->inTransaction()) return;
    $add = function (string $table, string $col, string $def) use ($pdo) {
        if (!$pdo->query("SHOW COLUMNS FROM $table LIKE '$col'")->fetch()) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
    };
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_ins_rates (
        visit_id INT NOT NULL,
        company_id INT NOT NULL,
        copay_pct DECIMAL(5,2) NOT NULL,
        reason VARCHAR(255) NULL,
        changed_by INT NULL,
        changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (visit_id, company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $add('invoice_items', 'is_private', 'TINYINT(1) NOT NULL DEFAULT 0');
    $add('invoice_items', 'private_prev', 'TEXT NULL');
    $add('invoices', 'rate_due', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
}

/** SQL: patient % set for this visit and insurer (NULL when none). $ins holds a company id or a patient_insurance id of patient $pat. */
function rateSql(string $visit, string $ins, string $pat): string {
    return "(SELECT vir.copay_pct FROM visit_ins_rates vir WHERE vir.visit_id = $visit
             AND vir.company_id = COALESCE((SELECT virp.company_id FROM patient_insurance virp WHERE virp.id = $ins AND virp.patient_id = $pat), $ins))";
}

/** Patient % set on the invoice's visit for its insurer; null = the patient's plan applies. */
function invoiceRate(PDO $pdo, int $invoiceId): ?float {
    $q = $pdo->prepare("SELECT " . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . " FROM invoices i WHERE i.id = ? AND i.payment_type IN ('insurance','mixed')");
    $q->execute([$invoiceId]);
    $v = $q->fetchColumn();
    return $v === false || $v === null ? null : (float)$v;
}
/** Same, for a bill that is about to be made. */
function visitRate(PDO $pdo, int $visitId, int $insuranceId): ?float {
    $q = $pdo->prepare("SELECT " . rateSql('v.id', (string)$insuranceId, 'v.patient_id') . " FROM visits v WHERE v.id = ?");
    $q->execute([$visitId]);
    $v = $q->fetchColumn();
    return $v === false || $v === null ? null : (float)$v;
}
/** Patient % of an invoice: 100 for self pay, the visit's rate when set, else the patient's plan. */
function invoiceCopay(PDO $pdo, int $invoiceId): float {
    require_once __DIR__ . '/billing-calc.php';
    $q = $pdo->prepare("SELECT patient_id, insurance_id, payment_type FROM invoices WHERE id = ?");
    $q->execute([$invoiceId]);
    $i = $q->fetch(PDO::FETCH_ASSOC);
    if (!$i || !(int)$i['insurance_id'] || !in_array($i['payment_type'], ['insurance', 'mixed'], true)) return 100.0;
    return invoiceRate($pdo, $invoiceId) ?? getPatientCopayPercentage($pdo, (int)$i['patient_id'], (int)$i['insurance_id']);
}

function inv_has_private(PDO $pdo, int $invoiceId): bool {
    $q = $pdo->prepare("SELECT 1 FROM invoice_items WHERE invoice_id = ? AND is_private = 1 LIMIT 1");
    $q->execute([$invoiceId]);
    return (bool)$q->fetchColumn();
}

/** A Paid bill whose rate was changed stays Paid while no more than the rate difference is owed. $new = the status it would get otherwise. */
function inv_keep_paid(PDO $pdo, int $invoiceId, ?string $old, float $balance, string $new): string {
    $q = $pdo->prepare("SELECT rate_due FROM invoices WHERE id = ?");
    $q->execute([$invoiceId]);
    $due = (float)$q->fetchColumn();
    if ($due <= 0) return $new;
    if ($balance <= 0) { $pdo->prepare("UPDATE invoices SET rate_due = 0 WHERE id = ?")->execute([$invoiceId]); return $new; }
    if ($old !== 'paid' || $balance > $due + 1.05) {   // left Paid (an item was made private, added…): a normal balance from now on
        $pdo->prepare("UPDATE invoices SET rate_due = 0 WHERE id = ?")->execute([$invoiceId]);
        return $new;
    }
    $pdo->prepare("UPDATE invoices SET rate_due = ? WHERE id = ?")->execute([$balance, $invoiceId]);   // part of it was collected
    return 'paid';
}

/** Money received + written off on an invoice (old bills without payment records: paid_amount). */
function inv_settled(PDO $pdo, int $invoiceId): float {
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_paid),0) AS s, COUNT(*) AS n FROM payment_records WHERE invoice_id = ? AND status IN ('completed','written_off')");
    $q->execute([$invoiceId]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if ((int)$r['n']) return round((float)$r['s']);
    $q = $pdo->prepare("SELECT paid_amount FROM invoices WHERE id = ?");
    $q->execute([$invoiceId]);
    return round((float)$q->fetchColumn());
}

/** Totals, shares, balance and ledger of a corrected bill; money above the new patient share becomes a deposit to give back. */
function inv_rework(PDO $pdo, int $invoiceId): void {
    require_once __DIR__ . '/billing-calc.php';
    require_once __DIR__ . '/finance_posting.php';
    recalcInvoice($pdo, $invoiceId);
    fin_post_invoice($pdo, $invoiceId);
    $q = $pdo->prepare("SELECT id FROM payment_records WHERE invoice_id = ? AND amount_paid <> 0 ORDER BY id");
    $q->execute([$invoiceId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $pr) if (fin_entries($pdo, 'payment_record', $pr)) fin_sync_payment($pdo, (int)$pr);
}

/** The insurer already paid its part: the bill can no longer be shared differently. */
function inv_require_unsettled(array $inv): void {
    if ((float)($inv['insurer_paid_amount'] ?? 0) > 0 || (float)($inv['beri_paid'] ?? 0) > 0)
        throw new RuntimeException("The insurance already paid its part of {$inv['invoice_no']}, so it can no longer be changed.");
}

/** Description without its "[Ins. agreed: … | Pt. pays: …]" note, which shows the old shares once a line is private or the rate changed. */
function inv_no_share_note(string $d): string { return preg_replace('/\s*\[Ins\. agreed:[^\]]*\]/u', '', $d) ?? $d; }

/** Self-pay price of a bill line; 0 when it has none. */
function invPrivatePrice(PDO $pdo, array $line, int $visitId, int $patientId): float {
    require_once __DIR__ . '/billing-calc.php';
    require_once __DIR__ . '/tariff.php';
    $drug = in_array(strtolower((string)$line['category']), DRUG_CATEGORIES, true);
    $itemId = (int)($line['item_id'] ?? 0) ?: ($drug ? (int)($line['service_id'] ?? 0) : 0);
    if ($itemId) {
        $q = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?");
        $q->execute([$itemId]);
        return (float)$q->fetchColumn();
    }
    return (int)($line['service_id'] ?? 0) ? servicePrice($pdo, (int)$line['service_id'], null, visitTariff($pdo, $visitId, $patientId)) : 0.0;
}

/**
 * Marks lines of ONE invoice as private ($on) or gives them back to the insurance. Call inside a transaction, after inv_rate_schema().
 * Returns ['invoice_id', 'invoice_no', 'names', 'status', 'balance', 'insured' => 1 when the bill has an insurer now].
 */
function invSetPrivate(PDO $pdo, array $lineIds, bool $on): array {
    require_once __DIR__ . '/billing-calc.php';
    require_once __DIR__ . '/tariff.php';
    $ids = array_values(array_unique(array_filter(array_map('intval', $lineIds))));
    if (!$ids) throw new RuntimeException('Choose an item of the invoice');
    $q = $pdo->prepare("SELECT * FROM invoice_items WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $q->execute($ids);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($lines) !== count($ids)) throw new RuntimeException('Invoice line not found. Reload the page.');
    if (count(array_unique(array_column($lines, 'invoice_id'))) > 1) throw new RuntimeException('The items must be on the same invoice');
    $invId = (int)$lines[0]['invoice_id'];
    $q = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE");
    $q->execute([$invId]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv || $inv['status'] === 'cancelled') throw new RuntimeException('This invoice is cancelled');
    inv_require_unsettled($inv);
    $insured = in_array($inv['payment_type'], ['insurance', 'mixed'], true) && (int)$inv['insurance_id'];

    if ($on) {
        if (!$insured) {   // bill the insurer does not cover (e.g. a medicine it has no price for): can be marked too, when the visit is insured
            $q = $pdo->prepare("SELECT 1 FROM visits v WHERE v.id = ? AND (v.payment_type IN ('insurance','mixed')
                                OR EXISTS (SELECT 1 FROM invoices x WHERE x.visit_id = v.id AND x.status <> 'cancelled' AND x.payment_type IN ('insurance','mixed')))");
            $q->execute([(int)$inv['visit_id']]);
            if (!$q->fetchColumn()) throw new RuntimeException('This patient has no insurance on this visit: everything is already private');
        }
        $q = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
        $q->execute([$invId]);
        $flagged = beri_any_flag($q->fetchAll(PDO::FETCH_ASSOC));
        // Bill without any per-line mark = insured as a whole: mark its lines, so that only the private one leaves the insurance
        if ($insured && !$flagged) $pdo->prepare("UPDATE invoice_items SET apply_insurance = 1 WHERE invoice_id = ?")->execute([$invId]);
        $up = $pdo->prepare("UPDATE invoice_items SET is_private = 1, private_prev = ?, description = ?, unit_price = ?, insurance_price = 0, patient_topup = 0, apply_insurance = 0, total = GREATEST(0, quantity * ? - discount) WHERE id = ?");
        // Paid bill whose rate was changed: remembered on the line, so that Undo brings it back to Paid
        $due = $inv['status'] === 'paid' ? (float)$inv['rate_due'] : 0.0;
        $q = $pdo->prepare("SELECT private_prev FROM invoice_items WHERE invoice_id = ? AND is_private = 1");
        $q->execute([$invId]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $j) $due = max($due, (float)(json_decode((string)$j, true)['rate_due'] ?? 0));
        foreach ($lines as $l) {
            if ((int)$l['is_private']) continue;
            $price = invPrivatePrice($pdo, $l, (int)$inv['visit_id'], (int)$inv['patient_id']) ?: (float)$l['unit_price'];   // no self-pay price: the current one
            $up->execute([json_encode(['unit_price' => (float)$l['unit_price'], 'insurance_price' => (float)$l['insurance_price'], 'apply_insurance' => $flagged || !$insured ? (int)$l['apply_insurance'] : 1,
                'payment_type' => $inv['payment_type'], 'insurance_id' => (int)$inv['insurance_id'], 'rate_due' => $due, 'description' => $l['description']], JSON_UNESCAPED_UNICODE), inv_no_share_note((string)$l['description']), $price, $price, (int)$l['id']]);
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ? AND is_private = 0");
        $q->execute([$invId]);
        if (!(int)$q->fetchColumn()) $pdo->prepare("UPDATE invoices SET payment_type = 'self_pay', insurance_id = NULL WHERE id = ?")->execute([$invId]);
    } else {
        $due = 0.0;
        $up = $pdo->prepare("UPDATE invoice_items SET is_private = 0, private_prev = NULL, description = ?, unit_price = ?, insurance_price = ?, apply_insurance = ?, total = GREATEST(0, quantity * ? - discount) WHERE id = ?");
        foreach ($lines as $l) {
            if (!(int)$l['is_private']) continue;
            $p = json_decode((string)$l['private_prev'], true) ?: [];
            if (!$p) throw new RuntimeException('What this item was before is not known, so it cannot be undone');
            $due = max($due, (float)($p['rate_due'] ?? 0));
            $up->execute([$p['description'] ?? $l['description'], $p['unit_price'], $p['insurance_price'], $p['apply_insurance'], $p['unit_price'], (int)$l['id']]);
            if (!$insured && $p['insurance_id']) {
                $pdo->prepare("UPDATE invoices SET payment_type = ?, insurance_id = ? WHERE id = ?")->execute([$p['payment_type'], $p['insurance_id'], $invId]);
                $insured = true;
            }
        }
    }
    inv_rework($pdo, $invId);
    if (!$on && $due > 0) $pdo->prepare("UPDATE invoices SET status = 'paid', rate_due = balance WHERE id = ? AND status = 'partial' AND balance > 0 AND balance <= ?")->execute([$invId, $due + 1.05]);
    $q = $pdo->prepare("SELECT status, balance, payment_type IN ('insurance','mixed') AS insured FROM invoices WHERE id = ?");
    $q->execute([$invId]);
    return ['invoice_id' => $invId, 'invoice_no' => $inv['invoice_no'], 'names' => array_map(fn($l) => inv_no_share_note((string)$l['description']), $lines)] + $q->fetch(PDO::FETCH_ASSOC);
}

/**
 * Changes the insurance rate of the visit behind $invoiceId ($copay = % the patient pays) and re-shares its bills of that insurer.
 * Paid bills stay Paid. Call inside a transaction. Returns ['visit_id', 'old_copay', 'due' => owed on paid bills, 'refund' => to give back, 'invoices' => [...]].
 */
function invSetVisitRate(PDO $pdo, int $invoiceId, float $copay, string $reason, int $uid): array {
    require_once __DIR__ . '/billing-calc.php';
    if ($copay < 0 || $copay > 100) throw new RuntimeException('The rate must be between 0 and 100%');
    $company = "COALESCE((SELECT x.company_id FROM patient_insurance x WHERE x.id = i.insurance_id AND x.patient_id = i.patient_id), i.insurance_id)";
    $q = $pdo->prepare("SELECT i.visit_id, i.status, $company AS company_id FROM invoices i WHERE i.id = ? AND i.payment_type IN ('insurance','mixed') AND i.insurance_id IS NOT NULL");
    $q->execute([$invoiceId]);
    $ref = $q->fetch(PDO::FETCH_ASSOC);
    if (!$ref || $ref['status'] === 'cancelled') throw new RuntimeException('This invoice has no insurance');
    $visitId = (int)$ref['visit_id'];
    $old = invoiceCopay($pdo, $invoiceId);

    $q = $pdo->prepare("SELECT i.* FROM invoices i WHERE i.visit_id = ? AND i.status <> 'cancelled' AND i.payment_type IN ('insurance','mixed') AND $company = ? ORDER BY i.id FOR UPDATE");
    $q->execute([$visitId, (int)$ref['company_id']]);
    $bills = $q->fetchAll(PDO::FETCH_ASSOC);
    foreach ($bills as $b) inv_require_unsettled($b);

    $pdo->prepare("INSERT INTO visit_ins_rates (visit_id, company_id, copay_pct, reason, changed_by) VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE copay_pct = VALUES(copay_pct), reason = VALUES(reason), changed_by = VALUES(changed_by), changed_at = NOW()")
        ->execute([$visitId, (int)$ref['company_id'], $copay, mb_substr($reason, 0, 255), $uid ?: null]);

    $out = ['visit_id' => $visitId, 'old_copay' => $old, 'due' => 0.0, 'refund' => 0.0, 'invoices' => []];
    foreach ($bills as $b) {
        $id = (int)$b['id'];
        $total = round((float)$b['total']);
        $share = invoicePatientShare($pdo, $id, $copay, $total);
        $diff = $share - inv_settled($pdo, $id);
        // Paid stays Paid: remember what the patient owes because of the new rate
        $pdo->prepare("UPDATE invoices SET rate_due = ? WHERE id = ?")->execute([$b['status'] === 'paid' && $diff > 1.05 ? $diff : 0, $id]);
        $q = $pdo->prepare("SELECT id, description FROM invoice_items WHERE invoice_id = ? AND description LIKE '%[Ins. agreed:%'");
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) $pdo->prepare("UPDATE invoice_items SET description = ? WHERE id = ?")->execute([inv_no_share_note((string)$l['description']), $l['id']]);
        inv_rework($pdo, $id);
        $q = $pdo->prepare("SELECT status, balance, rate_due FROM invoices WHERE id = ?");
        $q->execute([$id]);
        $now = $q->fetch(PDO::FETCH_ASSOC);
        if ($b['status'] === 'paid' && $now['status'] !== 'paid') {   // fully covered now, nothing was ever paid on it: it was confirmed before
            if ((float)$now['balance'] > 1.05) throw new RuntimeException("{$b['invoice_no']} would leave Paid; nothing was changed");
            $pdo->prepare("UPDATE invoices SET status = 'paid' WHERE id = ?")->execute([$id]);
            $now['status'] = 'paid';
        }
        $out['due'] += (float)$now['rate_due'];
        if ($diff < -1.05) $out['refund'] += -$diff;
        $out['invoices'][] = ['id' => $id, 'invoice_no' => $b['invoice_no'], 'status' => $now['status'], 'patient_share' => $share, 'balance' => (float)$now['balance']];
    }
    return $out;
}

/** The "Change rate" button: the new rate for everything of the visit, whatever insurer its bills have. Same transaction rule and result as invSetVisitRate(). */
function invSetWholeVisitRate(PDO $pdo, int $visitId, float $copay, string $reason, int $uid): array {
    $q = $pdo->prepare("SELECT MIN(i.id) FROM invoices i LEFT JOIN patient_insurance x ON x.id = i.insurance_id AND x.patient_id = i.patient_id
                        WHERE i.visit_id = ? AND i.status <> 'cancelled' AND i.payment_type IN ('insurance','mixed') AND i.insurance_id IS NOT NULL
                        GROUP BY COALESCE(x.company_id, i.insurance_id) ORDER BY 1");
    $q->execute([$visitId]);
    $refs = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$refs) throw new RuntimeException('This visit has no insurance invoice');
    $out = null;
    foreach ($refs as $id) {
        $r = invSetVisitRate($pdo, (int)$id, $copay, $reason, $uid);
        if (!$out) { $out = $r; continue; }
        $out['due'] += $r['due']; $out['refund'] += $r['refund']; $out['invoices'] = array_merge($out['invoices'], $r['invoices']);
    }
    return $out;
}

if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    try { inv_rate_schema($GLOBALS['pdo']); } catch (Throwable $e) { error_log('inv_rate_schema: ' . $e->getMessage()); }
}

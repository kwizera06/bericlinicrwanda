<?php
// includes/procurement_posting.php — what finalizing a GRN, supplier invoice or payment does to stock and the ledger.
// Called by handlers/procurement/procurement.php inside its transaction. Same tables and journal types as Finance
// (goods_receiving_*, supplier_invoices, finance_supplier_payments), so Finance > Suppliers shows these records.
require_once __DIR__ . '/finance_posting.php';

class PrError extends RuntimeException {}

/** GRN final: goods_receiving rows + stock batches/movements + ledger (Dr store inventory, Cr GRNI). Returns goods_receiving_notes.id. */
function pr_post_grn(PDO $pdo, array $doc, array $d, ?int $uid): int {
    $storeId = (int)($d['store_id'] ?? 0);
    $lines = array_values(array_filter($d['lines'] ?? [], fn($l) => (float)($l['accepted'] ?? 0) > 0));
    $anyStore = $pdo->prepare("SELECT 1 FROM stores WHERE id = ? AND is_active = 1"); $anyStore->execute([$storeId]);
    if ($lines && !$anyStore->fetchColumn()) throw new PrError('Choose the store that receives the goods.');
    foreach ($lines as $l) if (!(int)($l['item_id'] ?? 0)) throw new PrError('“' . ($l['item'] ?? 'item') . '” is not linked to an inventory item: pick it from the inventory list so it can enter stock.');

    $q = $pdo->prepare("SELECT id FROM goods_receiving_notes WHERE grn_number = ?"); $q->execute([$doc['doc_no']]);
    if ($q->fetchColumn()) throw new PrError('This GRN was already posted.');
    $quality = !$lines ? 'failed' : (!empty($d['partial']) ? 'partial' : 'passed');
    $pdo->prepare("INSERT INTO goods_receiving_notes (grn_number, po_id, supplier_id, received_date, delivery_note_number, receiving_type, quality_status, inspection_notes, store_id, notes, created_by)
                   VALUES (?,NULL,?,?,?,?,?,?,?,?,?)")
        ->execute([$doc['doc_no'], $doc['supplier_id'] ?: null, $doc['doc_date'], substr((string)($d['delivery_note_no'] ?? ''), 0, 50) ?: null,
                   !empty($d['partial']) ? 'partial' : 'full', $quality, (string)($d['observations'] ?? '') ?: null, $storeId ?: null, 'Procurement ' . $doc['proc_ref'], $uid]);
    $grnId = (int)$pdo->lastInsertId();

    $gi = $pdo->prepare("INSERT INTO goods_receiving_items (grn_id, item_id, batch_number, expiry_date, quantity_ordered, quantity_received, quantity_accepted, quantity_rejected, unit_cost) VALUES (?,?,?,?,?,?,?,?,?)");
    $sb = $pdo->prepare("INSERT INTO stock_batches (item_id, store_id, batch_number, quantity, unit_cost, expiry_date, received_date, is_active, created_by) VALUES (?,?,?,?,?,?,?,1,?)");
    $sm = $pdo->prepare("INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, reference_type, reference_id, quantity, unit_cost, notes, created_by) VALUES (?,?,NULL,?,'purchase','grn',?,?,?,?,?)");
    $value = 0.0;
    foreach ($d['lines'] ?? [] as $l) {
        $acc = (float)($l['accepted'] ?? 0); $cost = (float)($l['price'] ?? 0); $exp = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($l['expiry'] ?? '')) ? $l['expiry'] : null;
        $batch = substr((string)($l['batch'] ?? ''), 0, 50) ?: null;
        $gi->execute([$grnId, (int)($l['item_id'] ?? 0) ?: null, $batch, $exp, (float)($l['ordered'] ?? 0), (float)($l['delivered'] ?? 0), $acc, (float)($l['rejected'] ?? 0), $cost]);
        if ($acc <= 0) continue;
        $sb->execute([(int)$l['item_id'], $storeId, $batch, $acc, $cost, $exp, $doc['doc_date'], $uid]);
        $sm->execute([(int)$l['item_id'], (int)$pdo->lastInsertId(), $storeId, $grnId, $acc, $cost, 'GRN ' . $doc['doc_no'], $uid]);
        $value += $acc * $cost;
    }
    if ($value > 0) fin_post_stock($pdo, 'grn', (string)$grnId, $storeId, round($value, 2), fin_acct($pdo, 'grni'), 'Goods received ' . $doc['doc_no'] . ' - ' . $doc['supplier_name'], $doc['doc_date']);
    return $grnId;
}

/** Invoice final: supplier_invoices row, links the GRN, ledger (Dr GRNI, Cr supplier payable). Mirrors Finance's bill matching. */
function pr_post_invoice(PDO $pdo, array $doc, array $d, array $grnDoc, ?int $uid): int {
    $no = trim((string)($d['invoice_number'] ?? ''));
    $supplierId = (int)$doc['supplier_id'];
    if (!$supplierId) throw new PrError('The invoice has no supplier record.');
    $dup = $pdo->prepare("SELECT id FROM supplier_invoices WHERE supplier_id = ? AND invoice_number = ? AND status <> 'voided'"); $dup->execute([$supplierId, $no]);
    if ($dup->fetchColumn()) throw new PrError("Invoice $no from this supplier is already recorded.");
    $g = $pdo->prepare("SELECT id, supplier_invoice_id FROM goods_receiving_notes WHERE grn_number = ? FOR UPDATE"); $g->execute([$grnDoc['doc_no']]);
    $grn = $g->fetch();
    if (!$grn) throw new PrError('The goods received note was not posted to stock (nothing was accepted).');
    if ($grn['supplier_invoice_id']) throw new PrError('This GRN is already billed.');
    $amount = round((float)$doc['amount'], 2);
    $received = fin_grn_open_value($pdo, (int)$grn['id']);
    if (abs($amount - $received) > 1) throw new PrError('Invoice does not match goods received: invoice ' . number_format($amount, 2) . ', accepted on GRN ' . number_format($received, 2) . '.');
    $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['due_date'] ?? '')) ? $d['due_date'] : null;
    $pdo->prepare("INSERT INTO supplier_invoices (supplier_id, invoice_number, invoice_date, due_date, amount, notes, created_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([$supplierId, $no, $doc['doc_date'], $due, $amount, 'Procurement ' . $doc['doc_no'], $uid]);
    $sid = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE goods_receiving_notes SET supplier_invoice_id = ? WHERE id = ?")->execute([$sid, $grn['id']]);
    fin_post($pdo, ['date' => $doc['doc_date'], 'type' => 'supplier_invoice', 'ref_id' => $sid, 'description' => "Supplier invoice $no - " . $doc['supplier_name'], 'lines' => [
        ['account_id' => fin_acct($pdo, 'grni'), 'debit' => $received, 'desc' => 'Billed: ' . $grnDoc['doc_no']],
        ['account_id' => fin_acct($pdo, 'stock_adjust'), 'debit' => max(0, $amount - $received), 'credit' => max(0, $received - $amount), 'desc' => 'Rounding'],
        ['account_id' => fin_supplier_acct($pdo, $supplierId), 'credit' => $amount, 'desc' => "Invoice $no"],
    ]]);
    return $sid;
}

/** Payment final: finance_supplier_payments + ledger (Dr supplier payable, Cr bank/cash [+ withholding tax]); refuses overdraft and overpayment. */
function pr_post_payment(PDO $pdo, array $doc, array $d, ?int $uid): int {
    $slugs = $_SESSION['user_data']['role_slugs'] ?? [];
    if (!array_intersect($slugs, ['admin', 'accountant'])) throw new PrError('Only administrators and accountants can pay a supplier.');
    $supplierId = (int)$doc['supplier_id']; $amount = round((float)$doc['amount'], 2); $wht = round(max(0, (float)($d['wht_amount'] ?? 0)), 2);
    $payAcc = (int)($d['pay_account_id'] ?? 0);
    if ($amount <= 0) throw new PrError('The payment amount must be greater than zero.');
    if ($wht >= $amount) throw new PrError('Tax withheld must be less than the payment.');
    $ok = false; foreach (fin_cash_accounts($pdo) as $a) if ((int)$a['id'] === $payAcc) $ok = true;
    if (!$ok) throw new PrError('Choose a cash, bank or mobile-money account to pay from.');
    fin_supplier_acct($pdo, $supplierId);
    $lock = $pdo->prepare("SELECT account_name FROM chart_of_accounts WHERE id = ? AND parent_id = 3 AND status = 'active' FOR UPDATE"); $lock->execute([$payAcc]);
    if (!$lock->fetchColumn()) throw new PrError('Payment account is no longer active.');
    $bal = $pdo->prepare("SELECT COALESCE(SUM(debit - credit), 0) FROM journal_entry_lines WHERE account_id = ?");
    $net = round($amount - $wht, 2);
    $bal->execute([$payAcc]);
    if ($net > round((float)$bal->fetchColumn(), 2) + 0.005) throw new PrError('Insufficient balance in the payment account.');
    $bal->execute([fin_supplier_acct($pdo, $supplierId)]);
    $owed = -round((float)$bal->fetchColumn(), 2);
    if ($amount > $owed + 0.005) throw new PrError('This payment (' . number_format($amount, 2) . ') is more than we owe the supplier (' . number_format(max(0, $owed), 2) . ').');
    $pdo->prepare("INSERT INTO finance_supplier_payments (supplier_id, payment_date, amount, wht_amount, pay_account_id, reference, notes, created_by) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$supplierId, $doc['doc_date'], $amount, $wht, $payAcc, substr((string)($d['reference'] ?? ''), 0, 80) ?: null, 'Procurement ' . $doc['doc_no'], $uid]);
    $pid = (int)$pdo->lastInsertId();
    fin_post($pdo, ['date' => $doc['doc_date'], 'type' => 'supplier_payment', 'ref_id' => $pid, 'description' => 'Payment to supplier ' . $doc['supplier_name'], 'lines' => [
        ['account_id' => fin_supplier_acct($pdo, $supplierId), 'debit' => $amount, 'desc' => 'Payment to ' . $doc['supplier_name']],
        ['account_id' => $payAcc, 'credit' => $net, 'desc' => 'Paid ' . $doc['supplier_name']],
        ['account_id' => fin_acct($pdo, 'wht_payable'), 'credit' => $wht, 'desc' => 'Tax withheld from ' . $doc['supplier_name']],
    ]]);
    // allocate the supplier's payments to its invoices oldest-first (same rule as Finance)
    $paid = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM finance_supplier_payments WHERE supplier_id=$supplierId AND status='paid'")->fetchColumn();
    $q = $pdo->prepare("SELECT id, amount FROM supplier_invoices WHERE supplier_id=? AND status<>'voided' ORDER BY invoice_date, id"); $q->execute([$supplierId]);
    $upd = $pdo->prepare("UPDATE supplier_invoices SET paid_amount=?, status=? WHERE id=?");
    foreach ($q->fetchAll() as $inv) {
        $amt = (float)$inv['amount']; $alloc = min($amt, max(0, $paid)); $paid -= $alloc;
        $upd->execute([round($alloc, 2), $alloc <= 0.005 ? 'posted' : ($alloc + 0.005 < $amt ? 'partially_paid' : 'paid'), $inv['id']]);
    }
    return $pid;
}

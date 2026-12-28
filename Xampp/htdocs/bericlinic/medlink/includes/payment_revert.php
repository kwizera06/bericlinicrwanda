<?php
// includes/payment_revert.php
// Paid -> Pending: undo everything a payment did, on one invoice or on all the invoices of a visit that were paid together.
require_once __DIR__ . '/billing-calc.php';
require_once __DIR__ . '/finance_posting.php';

// Payment records that still count (what a revert has to undo)
const REVERT_ACTIVE = "'completed','written_off','pending'";

/** Invoices of the same visit that have something to undo: paid, partly paid or handed to Finance (a fully covered bill confirmed as paid has no payment record, but counts). */
function revertableInvoices(PDO $pdo, int $invoiceId): array {
    $q = $pdo->prepare("
        SELECT i.id, i.invoice_no, i.status, i.total, i.created_at,
               COALESCE((SELECT SUM(pr.amount_paid) FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status = 'completed'), i.paid_amount) AS paid,
               (SELECT MAX(pr.created_at) FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status IN (" . REVERT_ACTIVE . ")) AS paid_at,
               (SELECT GROUP_CONCAT(ii.description ORDER BY ii.id SEPARATOR ', ') FROM invoice_items ii WHERE ii.invoice_id = i.id) AS items,
               (SELECT COALESCE(SUM(d.amount), 0) FROM patient_debts d WHERE d.invoice_id = i.id AND d.status = 'outstanding') AS debt
        FROM invoices i
        WHERE (i.id = ? OR i.visit_id = (SELECT x.visit_id FROM invoices x WHERE x.id = ?)) AND i.status <> 'cancelled'
          AND (i.status IN ('paid','partial') OR i.paid_amount > 0
               OR EXISTS (SELECT 1 FROM patient_debts d WHERE d.invoice_id = i.id AND d.status = 'outstanding')
               OR EXISTS (SELECT 1 FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status IN (" . REVERT_ACTIVE . ")))
        ORDER BY i.id");
    $q->execute([$invoiceId, $invoiceId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Receptionist / cashier (not admin): may revert a paid consultation invoice only. */
function revertIsDesk(PDO $pdo): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND LOWER(r.slug) IN ('receptionist','cashier')");
    $st->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return (int)$st->fetchColumn() > 0;
}

/** What a receptionist / cashier may revert: a paid (or partly paid) invoice whose every line is a consultation, not in Debt. */
function revertDeskAllowed(PDO $pdo, array $row): bool {
    if ((float)($row['debt'] ?? 0) > 0) return false;
    if (!in_array($row['status'] ?? '', ['paid', 'partial'], true) && (float)($row['paid'] ?? 0) <= 0) return false;
    $q = $pdo->prepare("SELECT COUNT(*) AS n, SUM(category = 'consultation') AS c FROM invoice_items WHERE invoice_id = ?");
    $q->execute([(int)$row['id']]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return (int)$r['n'] > 0 && (int)$r['n'] === (int)$r['c'];
}

/** Schema work commits implicitly in MySQL: call this BEFORE opening the transaction. */
function revertPrepare(PDO $pdo): void {
    fin_boot($pdo);
    ensurePatientDebtsTable($pdo);
    $type = (string)($pdo->query("SHOW COLUMNS FROM patient_debts LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? '');
    if (strpos($type, "'reverted'") === false) {
        $pdo->exec("ALTER TABLE patient_debts MODIFY status ENUM('outstanding','cleared','written_off','reverted') NOT NULL DEFAULT 'outstanding'");
    }
}

/** Post the mirror image of a journal entry, with the reason of the revert. Returns the new reference. */
function revertMirrorEntry(PDO $pdo, array $je, string $type, string $refId, string $prefix, string $reason): string {
    $last = $pdo->query("SELECT reference FROM journal_entries ORDER BY id DESC LIMIT 1")->fetchColumn();
    $seq = ($last && preg_match('/(\d+)$/', $last, $m)) ? (int)$m[1] + 1 : 1;
    $ref = $prefix . '-' . date('Ymd') . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_at, created_by, created_at)
                   VALUES (CURDATE(), ?, ?, ?, ?, 1, NOW(), ?, NOW())")
        ->execute([$ref, 'Reversal: ' . $je['description'] . ' | Reason: ' . $reason, $type, $refId, (int)($_SESSION['user_id'] ?? 0) ?: null]);
    $pdo->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit, department_id)
                   SELECT ?, account_id, CONCAT('Reversal: ', COALESCE(NULLIF(line_description, ''), 'Payment line')), credit, debit, department_id
                   FROM journal_entry_lines WHERE journal_entry_id = ? ORDER BY id")
        ->execute([(int)$pdo->lastInsertId(), $je['id']]);
    return $ref;
}

/**
 * Put one invoice back to pending. Run inside a transaction, after revertPrepare().
 * Undone: payment records (kept as 'reversed'), their ledger entries, the paid / balance / method / reference / receiver on the
 * invoice, the part handed to Finance as a debt, and the visit that this payment had finished.
 * Not undone: what the insurer settled, and a visit that was closed (closed_at): its records stay locked.
 */
function revertInvoicePayment(PDO $pdo, int $invoiceId, string $reason, ?int $userId, string $userName): array {
    $q = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE");
    $q->execute([$invoiceId]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) throw new RuntimeException('Invoice not found');
    if ($inv['status'] === 'cancelled') throw new RuntimeException("{$inv['invoice_no']} is cancelled: there is nothing to revert.");

    $q = $pdo->prepare("SELECT id FROM payment_records WHERE invoice_id = ? AND status IN (" . REVERT_ACTIVE . ")");
    $q->execute([$invoiceId]);
    $payIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    $q = $pdo->prepare("SELECT COUNT(*) FROM patient_debts WHERE invoice_id = ? AND status = 'outstanding'");
    $q->execute([$invoiceId]);
    $openDebts = (int)$q->fetchColumn();
    // Nothing paid or deferred: reverting again would post a second reversal to the ledger
    if (!$payIds && round((float)$inv['paid_amount']) <= 0 && !$openDebts && !in_array($inv['status'], ['paid', 'partial'], true)) {
        throw new RuntimeException("{$inv['invoice_no']} has no payment to revert — it is already pending.");
    }

    // 1. Ledger. Entries keyed by invoice, posted since the last revert (earlier ones are already reversed).
    // 'invoice_revert' has its own type: 'payment_reversal' belongs to finance_posting.php, where the id is a payment, not an invoice.
    // Reverts made before that type existed are the 'payment_reversal' entries numbered REV-.
    $q = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM journal_entries WHERE reference_id = ?
                        AND (reference_type = 'invoice_revert' OR (reference_type = 'payment_reversal' AND reference LIKE 'REV-%'))");
    $q->execute([(string)$invoiceId]);
    $lastRev = (int)$q->fetchColumn();
    $q = $pdo->prepare("SELECT * FROM journal_entries WHERE reference_id = ? AND reference_type IN ('payment','write_off','insurance_payment','momo_payment','afrirem_payment') AND id > ? ORDER BY id");
    $q->execute([(string)$invoiceId, $lastRev]);
    $refs = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $je) $refs[] = revertMirrorEntry($pdo, $je, 'invoice_revert', (string)$invoiceId, 'REV', $reason);
    // Entries keyed by payment (refunds, payments derived again by finance_posting.php)
    foreach ($payIds as $pid) {
        $done = $pdo->prepare("SELECT 1 FROM journal_entries WHERE reference_type = 'payment_reversal' AND reference_id = ? AND reference LIKE 'PRV-%' LIMIT 1");
        $done->execute([(string)$pid]);
        if ($done->fetchColumn()) continue;
        foreach (fin_entries($pdo, 'payment_record', $pid) as $je) $refs[] = revertMirrorEntry($pdo, $je, 'payment_reversal', (string)$pid, 'PRV', $reason);
    }
    // Money on the invoice that never reached the ledger has nothing to reverse there: a reversal would take cash out that never came in.

    // 2. Debts handed to Finance: the patient pays at the cashier again
    $in = $payIds ? implode(',', $payIds) : '0';
    $q = $pdo->prepare("UPDATE patient_debts SET status = 'reverted', resolved_by = ?, resolved_at = NOW(),
                               resolution_note = CONCAT_WS(' | ', NULLIF(resolution_note, ''), ?)
                        WHERE invoice_id = ? AND (status = 'outstanding' OR (status IN ('cleared','written_off') AND payment_record_id IN ($in)))");
    $q->execute([$userId, 'Invoice reverted to pending: ' . $reason, $invoiceId]);
    $debts = $q->rowCount();

    // 3. Payment records stay for the audit trail, but no longer count
    $pdo->prepare("UPDATE payment_records SET status = 'reversed', notes = CONCAT(COALESCE(notes,''), ?) WHERE invoice_id = ? AND status IN (" . REVERT_ACTIVE . ")")
        ->execute([' | Reversed: ' . $reason, $invoiceId]);

    // 4. Invoice: nothing paid, the whole patient share is due again
    $copay = 100.0;
    if ((int)$inv['insurance_id'] && in_array($inv['payment_type'], ['insurance', 'mixed'], true)) {
        $copay = invoiceCopay($pdo, $invoiceId);
    }
    $balance = invoicePatientShare($pdo, $invoiceId, $copay, round((float)$inv['total']));
    $pdo->prepare("UPDATE invoices SET status = 'issued', paid_amount = 0, balance = ?, payment_method = NULL, payment_received_by = NULL,
                          transaction_reference = NULL, updated_at = NOW() WHERE id = ?")->execute([$balance, $invoiceId]);

    // A bill that comes back from Debt must be paid again before its exams go on: the "pay later" permission ends with the debt
    if ($debts) $pdo->prepare("UPDATE invoices SET approved_by = NULL, approved_at = NULL, approval_note = NULL WHERE id = ?")->execute([$invoiceId]);

    // 5. The visit the payment had finished (vrTryClose) is open again while money is due
    $reopened = false;
    if ($balance > 1.05) {
        $q = $pdo->prepare("UPDATE visits SET status = 'in_progress' WHERE id = ? AND status = 'completed' AND consultation_status = 'done' AND closed_at IS NULL");
        $q->execute([$inv['visit_id']]);
        $reopened = $q->rowCount() > 0;
    }

    // 6. Audit log
    $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, old_values, new_values, edit_reason, ip_address, created_at)
                   VALUES (?, ?, ?, 'revert_payment', ?, ?, ?, ?, ?, NOW())")
        ->execute([
            $invoiceId, $userId, $userName,
            'Payment reverted back to pending (issued).' . ($refs ? ' Reversal JE: ' . implode(', ', $refs) : '') . ($debts ? " Finance debts taken back: $debts." : ''),
            json_encode(['status' => $inv['status'], 'paid_amount' => $inv['paid_amount'], 'balance' => $inv['balance'], 'payment_records' => $payIds]),
            json_encode(['status' => 'issued', 'paid_amount' => 0, 'balance' => $balance, 'reversal_refs' => $refs, 'debts_reverted' => $debts, 'visit_reopened' => $reopened]),
            $reason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        ]);

    return ['invoice_id' => $invoiceId, 'invoice_no' => $inv['invoice_no'], 'restored_balance' => $balance, 'reversal_refs' => $refs,
            'payments_reversed' => count($payIds), 'debts_reverted' => $debts, 'visit_reopened' => $reopened];
}

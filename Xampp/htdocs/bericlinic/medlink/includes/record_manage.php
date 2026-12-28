<?php
// includes/record_manage.php — edit / delete a lab test, a medicine, an imaging exam or an invoice line, everywhere it is connected:
//   order (medical_orders) or prescription line  <->  its invoice line  ->  invoice totals, debt, journal  ->  store stock when it was dispensed.
// Who may do it: administrators, and whoever is given the matching "Edit & Delete Records" item in Roles & Access (role or person).
// Settings > Roles > Individual Role Management can still take only "edit" or only "delete" away from one person.
// This right does not depend on who recorded the line (unlike clinical_guard.php), so a reason is required and every change is audited.
require_once __DIR__ . '/finance_posting.php';
require_once __DIR__ . '/record_rights.php';
require_once __DIR__ . '/billing-calc.php';
require_once __DIR__ . '/tariff.php';
require_once __DIR__ . '/finance_schema.php';
require_once __DIR__ . '/payment_helpers.php';
require_once __DIR__ . '/stock.php';
require_once __DIR__ . '/lab_rules.php';
require_once __DIR__ . '/activity_log.php';
require_once __DIR__ . '/edit_audit_schema.php';

const RM_COGS_ACCOUNT = 49;   // Cost of Goods Sold, the account handlers/pharmacy/pharmacy.php debits when it dispenses

/** A refusal the user must read (shown as is). Anything else is an unexpected error. */
class RmRefused extends RuntimeException {}

function rm_row(PDO $pdo, string $sql, array $p): ?array {
    $q = $pdo->prepare($sql);
    $q->execute($p);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

const RM_RX_SQL = "SELECT pi.*, p.visit_id, p.patient_id, p.prescription_no, p.status AS rx_status, p.created_at AS rx_created_at, i.name AS item_name, i.unit_price AS item_cost
                   FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id";

/** The record with everything connected to it: order | rx | line (+ invoice). Call outside a transaction (it links old orders to their line). */
function rm_ctx(PDO $pdo, string $type, int $id): array {
    inv_link_cols($pdo);
    ensureOrderInvoiceLink($pdo);
    $order = $rx = $line = null;
    if ($type === 'lab' || $type === 'imaging') {
        $sql = "SELECT * FROM medical_orders WHERE id = ? AND order_type = ?";
        $p = [$id, $type === 'lab' ? 'lab' : 'radiology'];
        $order = rm_row($pdo, $sql, $p);
        if (!$order) throw new RmRefused('This record no longer exists. Refresh the page.');
        if (!$order['invoice_item_id']) { linkVisitOrders($pdo, (int)$order['visit_id']); $order = rm_row($pdo, $sql, $p); }
        if ($order['invoice_item_id']) $line = rm_row($pdo, "SELECT * FROM invoice_items WHERE id = ?", [(int)$order['invoice_item_id']]);
    } elseif ($type === 'medicine') {
        $rx = rm_row($pdo, RM_RX_SQL . " WHERE pi.id = ?", [$id]);
        if (!$rx) throw new RmRefused('This medicine no longer exists. Refresh the page.');
        if (($rx['destination'] ?? '') !== 'external' && $rx['visit_id']) $line = rx_item_invoice_line($pdo, $rx, (int)$rx['visit_id']);
    } elseif ($type === 'invoice') {
        $line = rm_row($pdo, "SELECT * FROM invoice_items WHERE id = ?", [$id]);
        if (!$line) throw new RmRefused('This invoice line no longer exists. Refresh the page.');
    } else {
        throw new RmRefused('Unknown record type');
    }
    $invoice = $line ? rm_row($pdo, "SELECT * FROM invoices WHERE id = ?", [(int)$line['invoice_id']]) : null;
    if ($type === 'invoice') {
        if (!$invoice) throw new RmRefused('This line has no invoice.');
        [$order, $rx] = rm_line_source($pdo, $line, (int)$invoice['visit_id']);
    }
    if ($invoice && $invoice['status'] === 'cancelled') {
        if ($type === 'invoice') throw new RmRefused('Invoice ' . $invoice['invoice_no'] . ' is already cancelled.');
        $line = $invoice = null;   // its bill is already void: only the clinical record is left
    }
    $visitId = (int)($invoice['visit_id'] ?? $order['visit_id'] ?? $rx['visit_id'] ?? 0);
    $name = $order['description'] ?? ($rx ? ($rx['item_name'] ?: $rx['instructions']) : null) ?? rm_clean_name((string)($line['description'] ?? ''));
    return ['type' => $type, 'id' => $id, 'order' => $order, 'rx' => $rx, 'line' => $line, 'invoice' => $invoice, 'visit_id' => $visitId,
            'patient_id' => (int)($invoice['patient_id'] ?? $order['patient_id'] ?? $rx['patient_id'] ?? 0), 'name' => (string)$name];
}

/** The order or the prescription item an invoice line bills: [order|null, rx|null]. */
function rm_line_source(PDO $pdo, array $line, int $visitId): array {
    if (!$visitId) return [null, null];
    linkVisitOrders($pdo, $visitId);
    $order = rm_row($pdo, "SELECT * FROM medical_orders WHERE invoice_item_id = ? ORDER BY id LIMIT 1", [(int)$line['id']]);
    if ($order) return [$order, null];
    if (!in_array(strtolower((string)$line['category']), DRUG_CATEGORIES, true)) return [null, null];
    if (($line['source_type'] ?? '') === 'rx_item') return [null, rm_row($pdo, RM_RX_SQL . " WHERE pi.id = ?", [(int)$line['source_id']])];
    // Sent to billing before the link existed: the prescription item whose own search lands on exactly this line
    $q = $pdo->prepare(RM_RX_SQL . " WHERE p.visit_id = ? AND COALESCE(pi.destination, 'hospital') <> 'external'");
    $q->execute([$visitId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $rx) {
        $l = rx_item_invoice_line($pdo, $rx, $visitId);
        if ($l && (int)$l['id'] === (int)$line['id']) return [null, $rx];
    }
    return [null, null];
}

/** "Lab Test — WIDAL [Ins. agreed: ...]" -> "WIDAL" */
function rm_clean_name(string $d): string { return trim(preg_replace(['/\s*\[Ins\. agreed:.*\]\s*$/u', '/^(Lab Test|Medication|Consumable|Imaging) — /u'], '', $d)); }

function rm_has_result(?array $order): bool {
    if (!$order) return false;
    $r = trim((string)$order['result']);
    return $order['status'] === 'completed' || ($r !== '' && !lab_is_placeholder($r));
}

/** Units the pharmacy already gave for this prescription item. */
function rm_given(?array $rx): float { return $rx ? (float)$rx['quantity_dispensed'] : 0.0; }

/** A line a nurse recorded straight from the store (no prescription): its quantity is what left the store. */
function rm_is_nurse_line(PDO $pdo, array $ctx): bool {
    if (!$ctx['line'] || $ctx['rx'] || !(int)$ctx['line']['item_id'] || !$ctx['visit_id']) return false;
    $q = $pdo->prepare("SELECT 1 FROM stock_movements WHERE reference_type = 'nurse_use' AND reference_id = ? AND item_id = ? LIMIT 1");
    $q->execute([$ctx['visit_id'], (int)$ctx['line']['item_id']]);
    return (bool)$q->fetchColumn();
}

/** Money that can no longer move: settled with the insurer, or in a closed accounting month. */
function rm_require_money_open(PDO $pdo, ?array $invoice): void {
    if (!$invoice) return;
    $id = (int)$invoice['id'];
    $q = $pdo->prepare("SELECT 1 FROM insurance_settlement_lines WHERE invoice_id = ? LIMIT 1");
    $q->execute([$id]);
    if ($q->fetchColumn()) throw new RmRefused('Invoice ' . $invoice['invoice_no'] . ' is already in an insurance settlement, so it can no longer be changed.');
    $q = $pdo->prepare("SELECT entry_date FROM journal_entries WHERE reference_type = 'invoice' AND reference_id = ?");
    $q->execute([(string)$id]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $d) {
        if (fin_period_closed($pdo, (string)$d)) throw new RmRefused('Invoice ' . $invoice['invoice_no'] . ' belongs to ' . substr((string)$d, 0, 7) . ', an accounting month Finance has closed. Finance must reopen it first.');
    }
    $q = $pdo->prepare("SELECT reason FROM record_locks WHERE entity_type = 'invoice' AND entity_id = ? LIMIT 1");
    try { $q->execute([$id]); $why = $q->fetchColumn(); } catch (PDOException $e) { $why = false; }   // table not created yet
    if ($why !== false) throw new RmRefused('Invoice ' . $invoice['invoice_no'] . ' is locked: ' . $why);
}

/** Refuses to erase a medicine the nurse has recorded as given to the patient. */
function rm_require_not_administered(PDO $pdo, ?array $rx): void {
    if (!$rx) return;
    $q = $pdo->prepare("SELECT COUNT(*) FROM medication_administrations WHERE prescription_item_id = ?");
    $q->execute([(int)$rx['id']]);
    if ((int)$q->fetchColumn()) throw new RmRefused('A nurse has already recorded giving this medicine to the patient, so it cannot be deleted or replaced.');
}

/** What a delete will also remove or change, in plain words (shown before the user confirms). */
function rm_connected(PDO $pdo, array $ctx): array {
    $o = [];
    if ($ctx['order']) {
        $kind = ['lab' => 'lab test', 'radiology' => 'imaging exam', 'procedure' => 'procedure'][$ctx['order']['order_type']] ?? 'order';
        $o[] = "The $kind order \"" . $ctx['order']['description'] . '"' . (rm_has_result($ctx['order']) ? ' WITH ITS RESULT' : '');
    }
    if ($ctx['rx']) {
        $o[] = 'The prescribed medicine "' . $ctx['name'] . '" on ' . $ctx['rx']['prescription_no'];
        if (rm_given($ctx['rx']) > 0) $o[] = 'The ' . (0 + rm_given($ctx['rx'])) . ' already dispensed go back to the store';
    }
    if ($ctx['line']) {
        $o[] = 'Its line on invoice ' . $ctx['invoice']['invoice_no'] . ' (' . number_format((float)$ctx['line']['total']) . ' RWF)';
        if (rm_is_nurse_line($pdo, $ctx)) $o[] = 'What the nurse took goes back to the store';
        $n = rm_row($pdo, "SELECT COUNT(*) AS n FROM invoice_items WHERE invoice_id = ?", [(int)$ctx['invoice']['id']]);
        if ((int)$n['n'] === 1) $o[] = 'Invoice ' . $ctx['invoice']['invoice_no'] . ' has no other line, so it is cancelled';
        if ((float)$ctx['invoice']['paid_amount'] > 0) $o[] = number_format((float)$ctx['invoice']['paid_amount']) . ' RWF was already paid on this invoice: the payment stays, any excess is to be refunded by the cashier';
    }
    return $o;
}

/** Puts $qty dispensed units back into the batches they came from, and reverses their cost. Caller owns the transaction. */
function rm_return_dispensed(PDO $pdo, array $rx, float $qty): float {
    if ($qty <= 0 || !(int)$rx['item_id']) return 0.0;
    $q = $pdo->prepare("SELECT m.id, m.batch_id, m.from_store_id, m.unit_cost,
                               m.quantity - COALESCE((SELECT SUM(r.quantity) FROM stock_movements r WHERE r.reference_type = 'prescription_return' AND r.reference_id = m.id), 0) AS open_qty
                          FROM stock_movements m
                         WHERE m.reference_type = 'prescription' AND m.movement_type = 'dispensing' AND m.reference_id = ? AND m.item_id = ? ORDER BY m.id DESC");
    $q->execute([(int)$rx['prescription_id'], (int)$rx['item_id']]);
    $ins = $pdo->prepare("INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
                          VALUES (?, ?, NULL, ?, 'return', ?, ?, 'prescription_return', ?, ?, ?, NOW())");
    $left = $qty; $store = 0; $first = 0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if ($left <= 0.0001) break;
        $d = min((float)$m['open_qty'], $left);
        if ($d <= 0.0001) continue;
        $pdo->prepare("UPDATE stock_batches SET quantity = quantity + ? WHERE id = ?")->execute([$d, (int)$m['batch_id']]);
        $ins->execute([(int)$rx['item_id'], (int)$m['batch_id'], (int)$m['from_store_id'], $d, (float)$m['unit_cost'], (int)$m['id'],
                       'Returned: ' . $rx['prescription_no'] . ' corrected', $_SESSION['user_id'] ?? null]);
        $first = $first ?: (int)$pdo->lastInsertId();
        $store = (int)$m['from_store_id'];
        $left -= $d;
    }
    $back = $qty - $left;
    // Dispensing posted quantity x items.unit_price to cost of goods: take the same back
    $value = round($back * (float)($rx['item_cost'] ?? 0), 2);
    if ($back > 0 && $value > 0) fin_post_stock($pdo, 'dispense_return', (string)$first, $store, $value, RM_COGS_ACCOUNT, 'Medicine returned to store - ' . $rx['prescription_no']);
    return $back;
}

/** Prescription header after its items changed: removed when empty, else its status follows what is left. */
function rm_sync_prescription(PDO $pdo, int $rxId): void {
    $c = rm_row($pdo, "SELECT COUNT(*) AS n, SUM(status = 'dispensed') AS given, SUM(status = 'pending' AND COALESCE(destination, 'hospital') <> 'external') AS waiting FROM pharmacy_prescription_items WHERE prescription_id = ?", [$rxId]);
    if (!(int)$c['n']) { $pdo->prepare("DELETE FROM pharmacy_prescriptions WHERE id = ?")->execute([$rxId]); return; }
    $st = !(int)$c['given'] ? 'active' : ((int)$c['waiting'] ? 'dispensed_partial' : 'dispensed_full');
    $pdo->prepare("UPDATE pharmacy_prescriptions SET status = ? WHERE id = ? AND status IN ('active','dispensed_partial','dispensed_full')")->execute([$st, $rxId]);
}

/** Deletes the clinical side (order or prescription item) of a record. Caller owns the transaction. */
function rm_drop_source(PDO $pdo, array $ctx): void {
    if ($o = $ctx['order']) {
        $pdo->prepare("DELETE FROM order_attachments WHERE order_id = ?")->execute([(int)$o['id']]);
        $pdo->prepare("DELETE FROM medical_orders WHERE id = ?")->execute([(int)$o['id']]);
        if ($o['order_type'] === 'lab') {
            // "Results ready, call the patient" is pointless once the visit has no result left
            $pdo->prepare("DELETE FROM lab_result_followups WHERE visit_id = ? AND closed_at IS NULL
                           AND NOT EXISTS (SELECT 1 FROM medical_orders mo WHERE mo.visit_id = lab_result_followups.visit_id AND mo.order_type = 'lab' AND mo.status = 'completed')")->execute([(int)$o['visit_id']]);
        }
    }
    if ($rx = $ctx['rx']) {
        rm_require_not_administered($pdo, $rx);
        rm_return_dispensed($pdo, $rx, rm_given($rx));
        $pdo->prepare("DELETE FROM pharmacy_prescription_items WHERE id = ?")->execute([(int)$rx['id']]);
        rm_sync_prescription($pdo, (int)$rx['prescription_id']);
    }
}

/** Physiotherapy packages read their sessions and price from the invoice line: they are cancelled in their own page. */
function rm_require_no_package(PDO $pdo, int $lineId): void {
    try {
        $q = $pdo->prepare("SELECT 1 FROM physio_packages WHERE invoice_item_id = ? LIMIT 1");
        $q->execute([$lineId]);
        $has = (bool)$q->fetchColumn();
    } catch (PDOException $e) { $has = false; }
    if ($has) throw new RmRefused('This line is a physiotherapy package. Change it in Physiotherapy Packages.');
}

/** Locks the invoice and the record, so a payment, a dispensing or a second click at the same moment cannot interleave. */
function rm_lock(PDO $pdo, array $ctx): array {
    $gone = fn() => throw new RmRefused('Somebody changed this record in the meantime. Refresh the page and try again.');
    if ($ctx['invoice']) {
        $ctx['invoice'] = rm_row($pdo, "SELECT * FROM invoices WHERE id = ? FOR UPDATE", [(int)$ctx['invoice']['id']]) ?? $gone();
        if ($ctx['invoice']['status'] === 'cancelled') $gone();
    }
    if ($ctx['line'])  $ctx['line']  = rm_row($pdo, "SELECT * FROM invoice_items WHERE id = ? FOR UPDATE", [(int)$ctx['line']['id']]) ?? $gone();
    if ($ctx['order']) $ctx['order'] = rm_row($pdo, "SELECT * FROM medical_orders WHERE id = ? FOR UPDATE", [(int)$ctx['order']['id']]) ?? $gone();
    if ($ctx['rx'])    $ctx['rx']    = rm_row($pdo, RM_RX_SQL . " WHERE pi.id = ? FOR UPDATE", [(int)$ctx['rx']['id']]) ?? $gone();
    return $ctx;
}

/** Runs $fn in one transaction: everything connected changes, or nothing does. */
function rm_tx(PDO $pdo, callable $fn) {
    edit_audit_boot($pdo); al_schema($pdo); pr_ensure_receiver($pdo); ensurePatientDebtsTable($pdo); fin_boot($pdo);   // DDL commits: before the transaction
    $pdo->beginTransaction();
    try { $r = $fn(); $pdo->commit(); return $r; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Full copy before / after in edit_audit_log, the invoice's own history, and the activity log. */
function rm_audit(PDO $pdo, string $verb, array $before, ?array $after, string $summary, string $reason): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $snap = fn(?array $c) => $c ? json_encode(array_intersect_key($c, array_flip(['order', 'rx', 'line', 'invoice'])), JSON_UNESCAPED_UNICODE) : null;
    $pdo->prepare("INSERT INTO edit_audit_log (entity_type, entity_id, entity_name, data_before, data_after, changed_fields, edited_by, reason) VALUES (?,?,?,?,?,?,?,?)")
        ->execute(['manage_' . $before['type'], $before['id'], mb_substr($before['name'] . ' (visit #' . $before['visit_id'] . ')', 0, 200), $snap($before), $snap($after), $summary, $uid ?: null, mb_substr($reason, 0, 255)]);
    $inv = $before['invoice'];
    if ($inv) {
        $n = rm_row($pdo, "SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS n FROM users WHERE id = ?", [$uid]);
        $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, old_values, new_values, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())")
            ->execute([(int)$inv['id'], $uid ?: null, ($n['n'] ?? '') ?: "User #$uid", $verb === 'DELETE' ? 'delete_item' : 'edit_item', $summary,
                       json_encode(['item' => $before['line']]), json_encode(['item' => $after['line'] ?? null]), $reason, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    }
    $module = ['lab' => 'lab', 'medicine' => 'pharmacy', 'imaging' => 'imaging', 'invoice' => 'invoices'][$before['type']];
    log_activity($pdo, $verb, $module, "$summary — $reason", $before['id'], $inv['invoice_no'] ?? null);
}

/** What the cashier must do now that the total of a (partly) paid invoice moved. */
function rm_money_note(PDO $pdo, ?array $invoice): string {
    if (!$invoice || (float)$invoice['paid_amount'] <= 0) return '';
    $i = rm_row($pdo, "SELECT invoice_no, status, balance, paid_amount FROM invoices WHERE id = ?", [(int)$invoice['id']]);
    if (!$i) return '';
    if ($i['status'] === 'cancelled') return ' Invoice ' . $i['invoice_no'] . ' is cancelled: ' . number_format((float)$i['paid_amount']) . ' RWF paid on it is to be refunded.';
    if ((float)$i['balance'] > 0) return ' The patient still has ' . number_format((float)$i['balance']) . ' RWF to pay on ' . $i['invoice_no'] . '.';
    $over = invoice_overpaid($pdo, (int)$invoice['id']);
    return $over > 0 ? ' The patient paid ' . number_format($over) . ' RWF too much on ' . $i['invoice_no'] . ': refund it in Invoicing.' : '';
}

function rm_delete(PDO $pdo, string $type, int $id, string $reason): string {
    $ctx = rm_ctx($pdo, $type, $id);
    return rm_tx($pdo, function () use ($pdo, $ctx, $reason) {
        $ctx = rm_lock($pdo, $ctx);
        if ($ctx['line']) { rm_require_money_open($pdo, $ctx['invoice']); rm_require_no_package($pdo, (int)$ctx['line']['id']); }
        rm_drop_source($pdo, $ctx);
        if ($ctx['line']) {
            $pdo->prepare("UPDATE dental_plan_items SET invoice_item_id = NULL WHERE invoice_item_id = ?")->execute([(int)$ctx['line']['id']]);
            removeInvoiceItem($pdo, (int)$ctx['line']['id']);   // totals, debt, journal; an emptied invoice is cancelled
        }
        rm_audit($pdo, 'DELETE', $ctx, null, 'Deleted: ' . $ctx['name'] . ($ctx['line'] ? ' (' . number_format((float)$ctx['line']['total']) . ' RWF on ' . $ctx['invoice']['invoice_no'] . ')' : ''), $reason);
        return 'Deleted everywhere.' . rm_money_note($pdo, $ctx['invoice']);
    });
}

/** Every line of an invoice with its connected records. */
function rm_invoice_ctxs(PDO $pdo, int $invoiceId): array {
    $q = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id = ? ORDER BY id");
    $q->execute([$invoiceId]);
    return array_map(fn($l) => rm_ctx($pdo, 'invoice', (int)$l), $q->fetchAll(PDO::FETCH_COLUMN));
}

/** Whole invoice: the orders and medicines it bills are deleted; the invoice itself is kept as cancelled and its journal reversed. */
function rm_delete_invoice(PDO $pdo, int $invoiceId, string $reason): string {
    $inv = rm_row($pdo, "SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
    if (!$inv) throw new RmRefused('Invoice not found.');
    if ($inv['status'] === 'cancelled') throw new RmRefused('This invoice is already cancelled.');
    $ctxs = rm_invoice_ctxs($pdo, $invoiceId);
    return rm_tx($pdo, function () use ($pdo, $inv, $ctxs, $reason) {
        rm_require_money_open($pdo, $inv);
        foreach ($ctxs as $c) {
            $c = rm_lock($pdo, $c);
            rm_require_no_package($pdo, (int)$c['line']['id']);
            rm_drop_source($pdo, $c);
            stock_return_nurse_line($pdo, (int)$c['line']['id']);
            $pdo->prepare("UPDATE dental_plan_items SET invoice_item_id = NULL WHERE invoice_item_id = ?")->execute([(int)$c['line']['id']]);
            rm_audit($pdo, 'DELETE', $c, null, 'Deleted with invoice ' . $inv['invoice_no'] . ': ' . $c['name'], $reason);
        }
        cancelInvoice($pdo, (int)$inv['id'], 'Deleted: ' . $reason);   // refuses while Finance has an outstanding debt on it
        log_activity($pdo, 'DELETE', 'invoices', 'Invoice deleted (cancelled) with everything it bills — ' . $reason, (int)$inv['id'], $inv['invoice_no']);
        return 'Invoice ' . $inv['invoice_no'] . ' deleted with everything connected to it.' . rm_money_note($pdo, $inv);
    });
}

/** Insurer company of an invoice (invoices.insurance_id holds a patient_insurance id or, on older rows, a company id); 0 = self pay. */
function rm_company(PDO $pdo, array $inv): int {
    if (empty($inv['insurance_id']) || !in_array($inv['payment_type'], ['insurance', 'mixed'], true)) return 0;
    $r = rm_row($pdo, "SELECT company_id FROM patient_insurance WHERE id = ? AND patient_id = ?", [(int)$inv['insurance_id'], (int)$inv['patient_id']]);
    return (int)($r['company_id'] ?? $inv['insurance_id']);
}

/** Whole number >= 1 typed by the user, or a refusal. */
function rm_qty($v): int {
    if (!is_numeric($v) || (float)$v != (int)$v || (int)$v < 1 || (int)$v > 100000) throw new RmRefused('Quantity must be a whole number, 1 or more.');
    return (int)$v;
}

/**
 * $in (only the keys sent are changed): service_id (another lab test / imaging exam), item_id (another medicine), details,
 * dosage, frequency, duration, quantity, price (unit price on this invoice; the price lists are not touched).
 */
function rm_edit(PDO $pdo, string $type, int $id, array $in, string $reason): string {
    $ctx = rm_ctx($pdo, $type, $id);
    if (!empty($in['service_id']) || !empty($in['item_id'])) tariff_boot_for_edit($pdo);
    return rm_tx($pdo, function () use ($pdo, $ctx, $in, $reason) {
        $ctx = rm_lock($pdo, $ctx);
        ['order' => $order, 'rx' => $rx, 'line' => $line, 'invoice' => $inv] = $ctx;
        $changes = [];
        $newName = null; $service = $item = null;

        // ---- another test / exam ----
        if (!empty($in['service_id'])) {
            if (!$order || !in_array($order['order_type'], ['lab', 'radiology'], true)) throw new RmRefused('Only a lab test or an imaging exam can be replaced by another one.');
            $service = rm_row($pdo, "SELECT id, procedure_name, speciality FROM service_catalog WHERE id = ? AND is_active = 1", [(int)$in['service_id']]);
            if (!$service || !rm_service_is($service['speciality'], $order['order_type'])) throw new RmRefused('Choose a test from the list.');
            if (rm_has_result($order)) throw new RmRefused('This test already has a result, and that result belongs to "' . $order['description'] . '". Delete it and order the right one instead.');
            $newName = trim((string)$service['procedure_name']);
            $changes['name'] = [$order['description'], $newName];
            $pdo->prepare("UPDATE medical_orders SET description = ?, service_id = ? WHERE id = ?")->execute([mb_substr($newName, 0, 255), (int)$service['id'], (int)$order['id']]);
        }
        if ($order && array_key_exists('details', $in)) {
            $changes['notes'] = [$order['details'], trim((string)$in['details'])];
            $pdo->prepare("UPDATE medical_orders SET details = ? WHERE id = ?")->execute([trim((string)$in['details']), (int)$order['id']]);
        }

        // ---- quantity: checked against what the pharmacy / nurse already took out of the store ----
        $qty = array_key_exists('quantity', $in) ? rm_qty($in['quantity']) : null;
        $oldQty = (float)($rx['quantity'] ?? $line['quantity'] ?? 1);
        if ($qty !== null && (float)$qty === $oldQty) $qty = null;
        if ($qty !== null && !$rx && $line && rm_is_nurse_line($pdo, $ctx)) throw new RmRefused('This quantity was taken from the store by the nurse. Delete the line (it goes back to the store) and record it again.');

        // ---- medicine ----
        if (!empty($in['item_id'])) {
            if (!$rx) throw new RmRefused('Only a prescribed medicine can be replaced by another one.');
            if (rm_given($rx) > 0) throw new RmRefused('The pharmacy already gave this medicine, so it cannot be replaced. Delete it (it goes back to the store) and prescribe the right one.');
            rm_require_not_administered($pdo, $rx);
            $item = rm_row($pdo, "SELECT id, name, selling_price, is_controlled FROM items WHERE id = ? AND is_active = 1", [(int)$in['item_id']]);
            if (!$item) throw new RmRefused('Choose a medicine from the list.');
            $newName = trim((string)$item['name']);
            $changes['name'] = [$ctx['name'], $newName];
            $pdo->prepare("UPDATE pharmacy_prescription_items SET item_id = ?, instructions = ?, is_controlled = ? WHERE id = ?")
                ->execute([(int)$item['id'], $newName, (int)$item['is_controlled'], (int)$rx['id']]);   // instructions = the medicine's name as written by "Send to Billing"
        }
        if ($rx) {
            foreach (['dosage', 'frequency', 'duration'] as $f) if (array_key_exists($f, $in)) {
                $v = mb_substr(trim((string)$in[$f]), 0, 100);
                $changes[$f] = [$rx[$f], $v];
                $pdo->prepare("UPDATE pharmacy_prescription_items SET $f = ? WHERE id = ?")->execute([$v, (int)$rx['id']]);
            }
            if ($qty !== null) {
                $given = rm_given($rx);
                if ($rx['status'] === 'dispensed' && $qty > $given) throw new RmRefused('The pharmacy already gave ' . (0 + $given) . '. To give more, prescribe the extra quantity as a new medicine.');
                if ($given > $qty) {
                    rm_return_dispensed($pdo, $rx, $given - $qty);
                    $pdo->prepare("UPDATE pharmacy_prescription_items SET quantity_dispensed = ? WHERE id = ?")->execute([$qty, (int)$rx['id']]);
                }
                $pdo->prepare("UPDATE pharmacy_prescription_items SET quantity = ? WHERE id = ?")->execute([$qty, (int)$rx['id']]);
            }
        }
        if ($qty !== null) $changes['quantity'] = [0 + $oldQty, $qty];

        // ---- the bill ----
        $price = null;
        if (isset($in['price']) && $in['price'] !== '') {
            if (!is_numeric($in['price']) || (float)$in['price'] < 0) throw new RmRefused('Enter a valid price.');
            if (!$line) throw new RmRefused('This record is not on an invoice, so it has no price to change.');
            $price = round((float)$in['price'], 2);
            if ($price === round((float)$line['unit_price'], 2) && !$newName) $price = null;
        }
        if ($line && ($newName !== null || $qty !== null || $price !== null)) {
            rm_require_money_open($pdo, $inv);
            rm_require_no_package($pdo, (int)$line['id']);
            $apply = (int)$line['apply_insurance'];
            $unit = $price ?? (float)$line['unit_price'];
            if ($newName !== null && $price === null) {   // the new test / medicine at the price of this invoice's payer
                $co = rm_company($pdo, $inv);
                if ($item) {
                    $agreed = $co ? insurerItemPrice($pdo, (int)$item['id'], $co) : null;
                    $unit = $agreed ?? (float)$item['selling_price'];
                    $apply = $agreed !== null ? 1 : 0;   // not on the insurer's list: the patient pays it
                } else {
                    $unit = servicePrice($pdo, (int)$service['id'], $co ?: null, visitTariff($pdo, $ctx['visit_id'], $ctx['patient_id']));
                }
                if ($unit <= 0) throw new RmRefused('"' . $newName . '" has no price for this patient. Type its price.');
            }
            // A stale "[Ins. agreed: ... | Pt. pays: ...]" note would show the old amounts
            $desc = preg_replace('/\s*\[Ins\. agreed:.*\]\s*$/u', '', (string)$line['description']);
            if ($newName !== null) $desc = (preg_match('/^(Lab Test|Medication|Consumable|Imaging) — /u', $desc, $m) ? $m[0] : '') . $newName;
            $lineQty = $qty ?? (int)$line['quantity'];
            $pdo->prepare("UPDATE invoice_items SET description = ?, service_id = ?, item_id = ?, quantity = ?, unit_price = ?, insurance_price = ?, patient_topup = 0, apply_insurance = ?, total = GREATEST(0, ? - discount) WHERE id = ?")
                ->execute([mb_substr($desc, 0, 200), $service ? (int)$service['id'] : $line['service_id'], $item ? (int)$item['id'] : $line['item_id'],
                           $lineQty, $unit, $apply ? $unit : 0, $apply, $lineQty * $unit, (int)$line['id']]);
            if ($rx) $pdo->prepare("UPDATE invoice_items SET source_type = 'rx_item', source_id = ? WHERE id = ?")->execute([(int)$rx['id'], (int)$line['id']]);   // matched once: linked from now on
            if ($unit != (float)$line['unit_price']) $changes['unit price'] = [0 + $line['unit_price'], 0 + $unit];
            recalcInvoice($pdo, (int)$inv['id']);
        }

        $changes = array_filter($changes, fn($c) => (string)$c[0] !== (string)$c[1]);
        if (!$changes) throw new RmRefused('Nothing was changed.');
        $after = $ctx;
        if ($order) $after['order'] = rm_row($pdo, "SELECT * FROM medical_orders WHERE id = ?", [(int)$order['id']]);
        if ($rx)    $after['rx']    = rm_row($pdo, RM_RX_SQL . " WHERE pi.id = ?", [(int)$rx['id']]);
        if ($line)  { $after['line'] = rm_row($pdo, "SELECT * FROM invoice_items WHERE id = ?", [(int)$line['id']]); $after['invoice'] = rm_row($pdo, "SELECT * FROM invoices WHERE id = ?", [(int)$inv['id']]); }
        $txt = implode('; ', array_map(fn($k, $c) => $k . ': "' . mb_substr((string)$c[0], 0, 150) . '" → "' . mb_substr((string)$c[1], 0, 150) . '"', array_keys($changes), $changes));
        rm_audit($pdo, 'UPDATE', $ctx, $after, 'Edited ' . $ctx['name'] . ' — ' . $txt, $reason);
        $moved = isset($changes['name']) || isset($changes['quantity']) || isset($changes['unit price']);
        return 'Saved everywhere.' . ($moved ? rm_money_note($pdo, $inv) : '');
    });
}

/** servicePrice() may add price columns the first time it runs; ALTER commits, so do it before the transaction. */
function tariff_boot_for_edit(PDO $pdo): void {
    require_once __DIR__ . '/tariff_schema.php';
    tariff_ensure_schema($pdo);
}

const RM_LAB_SPECIALITIES = ['Bacteriology', 'BIOCHEMISTRY', 'Hematology', 'Immuno-Serology', 'SEROLOGY', 'Parasitology', 'Molecular', 'Anatomical Pathology', 'Blood Transfusion', 'Laboratory'];   // same list as handlers/lab/lab.php

function rm_service_is(?string $speciality, string $orderType): bool {
    return $orderType === 'lab' ? in_array($speciality, RM_LAB_SPECIALITIES, true) : stripos((string)$speciality, 'imaging') === 0;
}

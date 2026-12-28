<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/consultation/consult.php
// Phase 2: Enhanced consultation system with forms and prescriptions
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/billing-calc.php'; // recalcInvoice: lab-consumption / Rx-quantity blocks kept from medlink
require_once __DIR__ . '/../../includes/request_schema.php';
require_once __DIR__ . '/../../includes/finance_posting.php';
require_once __DIR__ . '/../../includes/activity_log.php';
require_once __DIR__ . '/../../includes/tariff.php';
require_once __DIR__ . '/../../includes/numbering.php';
require_once __DIR__ . '/../../includes/allergy_check.php';
require_once __DIR__ . '/../../includes/vital_rules.php';
require_once __DIR__ . '/../../includes/lab_rules.php';
lab_ensure_schema($pdo);
require_once __DIR__ . '/../../includes/consult_events.php';
consult_events_boot($pdo); // DDL: must run before any transaction opens
require_once __DIR__ . '/../../includes/consult_schema.php';
consult_ensure_anamnesis_columns($pdo); // DDL: before any transaction (Antecedents, Complement d'anamnese, Echographic)
consult_fix_dental_notes($pdo);         // DDL: one dental notes row per visit + department
require_once __DIR__ . '/../../includes/dosage_schema.php';
if (preg_match('/^(prescribed_dosage|dosage_alert|nursing_record$)/', (string)($_GET['action'] ?? ''))) ensure_dosage_schema($pdo); // DDL: before any transaction
require_once __DIR__ . '/../../includes/stock.php';
require_once __DIR__ . '/../../includes/upload_safe.php';
require_once __DIR__ . '/../../includes/record_lock.php';
if (!$pdo->inTransaction()) record_lock_schema($pdo);
require_once __DIR__ . '/../../includes/clinical_guard.php'; // author-only changes, closed visits locked
cg_boot($pdo); // DDL: before any transaction
require_once __DIR__ . '/../../includes/visit_reopen.php'; // completed consultation locked until Approvals > Visit Requests reopens it
if (!$pdo->inTransaction()) vr_schema($pdo);

/**
 * Before a consultation save: drop unchanged fields, refuse changes to fields written by someone else, merge the take-home
 * prescription by row author, and on a closed visit refuse everything except an approved correction of the caller's own field.
 * Returns [input to write, field plan for cg_fields_written()].
 */
function consult_guard_save(PDO $pdo, array $input, ?int $cid, bool $isComplete): array {
    $visitId = (int)$input['visit_id'];
    $closed = cg_visit_closed($pdo, $visitId);
    if ($closed && $isComplete) cg_fail($pdo, 'This visit is already closed.', 409, ['code' => 'visit_closed']);
    if ($closed && !$cid) cg_fail($pdo, 'This visit is closed. Nothing new can be written to it.', 409, ['code' => 'visit_closed']);
    $cur = [];
    if ($cid) { $q = $pdo->prepare("SELECT * FROM consultations WHERE id = ?"); $q->execute([$cid]); $cur = $q->fetch(PDO::FETCH_ASSOC) ?: []; }

    $incoming = array_intersect_key($input, CG_CONSULT_FIELDS);
    $current = [];
    foreach ($incoming as $f => $_) $current[$f] = $cur[$f] ?? '';
    $dn = (!empty($input['dental_notes']) && is_array($input['dental_notes'])) ? $input['dental_notes'] : [];
    if ($dn) {
        $dq = $pdo->prepare("SELECT * FROM dental_consultations WHERE visit_id = ? AND department_id = ? ORDER BY id DESC LIMIT 1");
        $dq->execute([$visitId, (int)$input['department_id']]);
        $dOld = $dq->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (array_keys(CG_DENTAL_FIELDS) as $k) if (array_key_exists($k, $dn)) { $incoming["dental.$k"] = $dn[$k]; $current["dental.$k"] = $dOld[$k] ?? ''; }
    }
    $plan = cg_check_fields($pdo, $cid, $visitId, $current, $incoming);
    foreach (array_keys(CG_CONSULT_FIELDS) as $f) if (array_key_exists($f, $input) && !array_key_exists($f, $incoming)) unset($input[$f]);
    if ($dn) {
        foreach (array_keys(CG_DENTAL_FIELDS) as $k) if (array_key_exists($k, $dn) && !array_key_exists("dental.$k", $incoming)) unset($dn[$k]);
        $input['dental_notes'] = $dn;
    }
    if (!isset($plan['diagnosis']) && trim((string)($cur['icd_code'] ?? '')) !== '') unset($input['icd_code']); // the code follows the diagnosis

    if (array_key_exists('prescription', $input)) {
        $legacy = null;
        foreach (['step3_by', 'completed_by', 'doctor_id', 'created_by'] as $k) if (!empty($cur[$k])) { $legacy = (int)$cur[$k]; break; }
        $merged = cg_merge_rx($pdo, $cur['prescription'] ?? null, $input['prescription'], $visitId, $legacy, $cid);
        if (($closed && !cg_rx_correcting()) || $merged === (string)($cur['prescription'] ?? '')) unset($input['prescription']); else $input['prescription'] = $merged;
    }

    if ($closed) {
        $meta = ['visit_id','patient_id','department_id','created_by','doctor_id','doctor_name','action','dental_notes','icd_code','prescription',
                 'step1_by','step1_at','step1_name','step3_by','step3_at','step3_name','completed_by','completed_at','completed_name','status'];
        foreach ($input as $k => $v) {
            if (in_array($k, $meta, true) || array_key_exists($k, $incoming) || is_array($v) || !array_key_exists($k, $cur)) continue;
            $a = trim((string)$v); $b = trim((string)($cur[$k] ?? ''));
            $same = (is_numeric($a) && is_numeric($b)) ? (float)$a == (float)$b : $a === $b;
            if (!$same) cg_fail($pdo, 'This visit is closed. It can no longer be changed.', 409, ['code' => 'visit_closed']);
        }
        foreach (['step1_by','step1_at','step1_name','step3_by','step3_at','step3_name','completed_by','completed_at','completed_name','status','doctor_id','doctor_name'] as $k) unset($input[$k]);
    }
    return [$input, $plan];
}

/** New clinical record on a visit: refused once the visit is closed. */
function consult_require_open(PDO $pdo, $visitId): void { if ((int)$visitId) cg_require_open($pdo, (int)$visitId); }

// invoice_items.item_id (drug id) comes from the billing schema; ensured here, before any transaction opens (ALTER commits).
$GLOBALS['_ii_item_col'] = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && is_file(__DIR__ . '/../../includes/finance_schema.php')) {
    require_once __DIR__ . '/../../includes/finance_schema.php';
    if (function_exists('ensure_invoice_item_columns')) { ensure_invoice_item_columns($pdo); $GLOBALS['_ii_item_col'] = true; }
}
/** Insert an invoice line; a drug id goes to item_id, a service id to service_id (never mixed). */
function consult_invoice_line(PDO $pdo, int $invId, $serviceId, $itemId, string $desc, string $cat, $qty, $unit, $total): void {
    $serviceId = $serviceId ?: null; $itemId = $itemId ?: null;
    if ($GLOBALS['_ii_item_col']) {
        $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, item_id, description, category, quantity, unit_price, total) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$invId, $serviceId, $itemId, $desc, $cat, $qty, $unit, $total]);
    } else {
        $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, total) VALUES (?,?,?,?,?,?,?)")
            ->execute([$invId, $serviceId, $desc, $cat, $qty, $unit, $total]);
    }
}
/** Deduct lab consumables FIFO from $storeId: one stock movement and one lab_item_consumption row per item. The caller owns the transaction.
 *  $strict = refuse (RuntimeException) when the store holds less than asked; otherwise the shortfall goes negative on the last batch. */
function lab_consume_items(PDO $pdo, array $items, ?int $orderId, ?int $visitId, ?int $patientId, ?int $serviceId, int $storeId, string $notes, $userId, bool $strict = false): array {
    $deductedItems = [];

    foreach ($items as $it) {
        $itemId = (int)($it['item_id'] ?? 0);
        $qty = (float)($it['quantity'] ?? 0);
        $itemNotes = trim($it['notes'] ?? '');
        if (!$itemId || $qty <= 0) continue;
        if ($strict) {
            $av = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM stock_batches WHERE item_id = ? AND store_id = ? AND is_active = 1 AND quantity > 0");
            $av->execute([$itemId, $storeId]);
            $have = (float)$av->fetchColumn();
            if ($have + 0.00001 < $qty) {
                $nm = $pdo->prepare("SELECT name FROM items WHERE id = ?"); $nm->execute([$itemId]);
                $sn = $pdo->prepare("SELECT name FROM stores WHERE id = ?"); $sn->execute([$storeId]);
                throw new RuntimeException('Not enough ' . ($nm->fetchColumn() ?: 'item #' . $itemId) . ' in ' . ($sn->fetchColumn() ?: 'the store') . ' (available ' . $have . ', needed ' . $qty . ')');
            }
        }

        // FIFO deduction from stock_batches in selected store
        $batchesStmt = $pdo->prepare("
            SELECT id, quantity, unit_cost, batch_number 
            FROM stock_batches 
            WHERE item_id = ? AND store_id = ? AND is_active = 1 AND quantity > 0 
            ORDER BY received_date ASC, created_at ASC, id ASC
        ");
        $batchesStmt->execute([$itemId, $storeId]);
        $batches = $batchesStmt->fetchAll();

        $remaining = $qty;
        $totalCost = 0;
        $lastSmId = null;
        $lastBatchId = null;

        if (!empty($batches)) {
            foreach ($batches as $b) {
                if ($remaining <= 0) break;
                $deduct = min((float)$b['quantity'], $remaining);
                $newQty = (float)$b['quantity'] - $deduct;
                $pdo->prepare("UPDATE stock_batches SET quantity = ? WHERE id = ?")->execute([$newQty, $b['id']]);

                // Record stock movement for this batch
                $movementNote = 'Lab consumption' . ($orderId ? " [Order #$orderId]" : '') . ($itemNotes ? ": $itemNotes" : '');
                $pdo->prepare("
                    INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
                    VALUES (?, ?, ?, NULL, 'consumption', ?, ?, 'lab_consumption', ?, ?, ?, NOW())
                ")->execute([$itemId, $b['id'], $storeId, $deduct, (float)$b['unit_cost'], $orderId, $movementNote, $userId]);
                $lastSmId = (int)$pdo->lastInsertId();
                $lastBatchId = (int)$b['id'];

                $totalCost += $deduct * (float)$b['unit_cost'];
                $remaining -= $deduct;
            }
        }

        // If remaining quantity not covered by positive batches
        if ($remaining > 0) {
            // Find any batch in store or create default batch
            $anyBatch = $pdo->prepare("SELECT id, unit_cost FROM stock_batches WHERE item_id = ? AND store_id = ? ORDER BY id DESC LIMIT 1");
            $anyBatch->execute([$itemId, $storeId]);
            $bRow = $anyBatch->fetch();

            if ($bRow) {
                $batchId = (int)$bRow['id'];
                $unitCost = (float)$bRow['unit_cost'];
                $pdo->prepare("UPDATE stock_batches SET quantity = quantity - ? WHERE id = ?")->execute([$remaining, $batchId]);
            } else {
                $unitCost = 0.0;
                $pdo->prepare("INSERT INTO stock_batches (item_id, store_id, batch_number, quantity, unit_cost, is_active, created_by, created_at) VALUES (?, ?, 'DEFAULT', ?, ?, 1, ?, NOW())")
                    ->execute([$itemId, $storeId, -$remaining, $unitCost, $userId]);
                $batchId = (int)$pdo->lastInsertId();
            }

            $movementNote = 'Lab consumption' . ($orderId ? " [Order #$orderId]" : '') . ($itemNotes ? ": $itemNotes" : '');
            $pdo->prepare("
                INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
                VALUES (?, ?, ?, NULL, 'consumption', ?, ?, 'lab_consumption', ?, ?, ?, NOW())
            ")->execute([$itemId, $batchId, $storeId, $remaining, $unitCost, $orderId, $movementNote, $userId]);
            $lastSmId = (int)$pdo->lastInsertId();
            $lastBatchId = $batchId;

            $totalCost += $remaining * $unitCost;
        }

        $unitCostAvg = $qty > 0 ? ($totalCost / $qty) : 0.0;

        // Record in lab_item_consumption
        $licStmt = $pdo->prepare("
            INSERT INTO lab_item_consumption (order_id, visit_id, patient_id, service_id, item_id, store_id, batch_id, quantity, unit_cost, status, stock_movement_id, consumed_by, consumed_at, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', ?, ?, NOW(), ?)
        ");
        $licStmt->execute([$orderId, $visitId, $patientId, $serviceId, $itemId, $storeId, $lastBatchId, $qty, $unitCostAvg, $lastSmId, $userId, $notes ?: $itemNotes]);
        $licId = (int)$pdo->lastInsertId();

        $deductedItems[] = [
            'consumption_id' => $licId,
            'item_id' => $itemId,
            'quantity' => $qty,
            'unit_cost' => $unitCostAvg,
            'store_id' => $storeId
        ];
    }

    return $deductedItems;
}

/** An X-ray order (not ultrasound / other imaging) must carry an image before it counts as done. */
function consult_is_xray(string $desc): bool { return (bool)preg_match('/x-?ray|radiograph/i', $desc); }
function consult_result_has_attachment($result): bool {
    $d = is_array($result) ? $result : json_decode((string)$result, true);
    return is_array($d) && !empty($d['attachments']);
}
function jsonResponse($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function success($d=null,$m='Success',$s=200){jsonResponse(['success'=>true,'message'=>$m,'data'=>$d],$s);}
function error($m,$s=400){jsonResponse(['success'=>false,'message'=>$m],$s);}

/** A medicine the pharmacy already gave out (fully or partly) cannot be lowered: the bill would drop while the patient keeps the medicine. */
function rx_block_lower_dispensed(array $pi, float $newQty): void {
    if (($pi['status'] ?? '') === 'dispensed' && $newQty < (float)$pi['quantity'])
        error('The pharmacy has already given out this medicine, so its quantity cannot be lowered. If the patient returned some, ask the pharmacy to handle the return.', 409);
}

/** Raising an item on an invoice that already has money on it: ask first, because it cannot be lowered again until the cashier reverts that invoice. */
function order_confirm_raise(PDO $pdo, int $invoiceId, float $oldTotal, float $newTotal, bool $confirmed): void {
    if ($confirmed || $newTotal <= $oldTotal + 0.01) return;
    $s = $pdo->prepare("SELECT invoice_no, paid_amount FROM invoices WHERE id = ?");
    $s->execute([$invoiceId]);
    $inv = $s->fetch(PDO::FETCH_ASSOC);
    if (!$inv || (float)$inv['paid_amount'] <= 0) return;
    if ($pdo->inTransaction()) $pdo->rollBack();
    jsonResponse(['success' => false, 'needs_confirm' => true, 'message' => 'Invoice ' . $inv['invoice_no'] . ' already has ' . number_format((float)$inv['paid_amount'])
        . ' RWF paid. Raising this item adds ' . number_format($newTotal - $oldTotal) . ' RWF to the bill, and it cannot be lowered again until the cashier reverts that invoice.'], 409);
}

function syncInvoiceAndJournal(PDO $pdo, int $invoiceId): void {
    if (!$invoiceId) return;
    
    $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(total), 0) FROM invoice_items WHERE invoice_id = ?");
    $sumStmt->execute([$invoiceId]);
    $subtotal = (float)$sumStmt->fetchColumn();
    // Money already received on this invoice: lines may be added, never removed or reduced here (an emptied invoice used to be
    // deleted together with its payment records). The cashier reverts the payment first, then the item can be changed.
    $paidChk = $pdo->prepare("SELECT invoice_no, status, subtotal, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id = invoices.id AND pr.status IN ('completed','written_off')) AS pays FROM invoices WHERE id = ?");
    $paidChk->execute([$invoiceId]);
    $paidRow = $paidChk->fetch(PDO::FETCH_ASSOC);
    if ($paidRow && ($paidRow['status'] === 'paid' || (float)$paidRow['paid_amount'] > 0 || (int)$paidRow['pays'] > 0) && ($subtotal < (float)$paidRow['subtotal'] - 0.01 || $subtotal <= 0)) {
        throw new RuntimeException((float)$paidRow['paid_amount'] > 0
            ? 'this item is on invoice ' . $paidRow['invoice_no'] . ', which has ' . number_format((float)$paidRow['paid_amount']) . ' RWF already paid. Ask an administrator to revert invoice ' . $paidRow['invoice_no'] . ' to pending, then change the item.'
            : 'this item is on invoice ' . $paidRow['invoice_no'] . ', which is already settled. Ask the cashier to correct invoice ' . $paidRow['invoice_no'] . ' first.');
    }

    $invStmt = $pdo->prepare("
        SELECT i.id, i.visit_id, i.patient_id, i.insurance_id, i.discount, i.tax, i.paid_amount, i.status,
               COALESCE(
                   " . rateSql('i.visit_id', 'i.insurance_id', 'i.patient_id') . ",
                   (SELECT ip.copayment_percentage FROM patient_insurance pi JOIN insurance_packages ip ON ip.id = pi.package_id WHERE pi.patient_id = p.id AND (pi.id = i.insurance_id OR pi.id = v.insurance_id OR pi.company_id = i.insurance_id OR pi.company_id = v.insurance_id) ORDER BY pi.is_primary DESC LIMIT 1),
                   (SELECT ip.copayment_percentage FROM patient_insurance pi JOIN insurance_packages ip ON ip.id = pi.package_id WHERE pi.patient_id = p.id AND pi.is_primary = 1 LIMIT 1),
                   (SELECT ip.copayment_percentage FROM insurance_packages ip WHERE (ip.company_id = i.insurance_id OR ip.company_id = v.insurance_id) AND ip.status = 'active' LIMIT 1),
                   100
               ) AS copayment_percentage
        FROM invoices i
        JOIN patients p ON p.id = i.patient_id
        JOIN visits v ON v.id = i.visit_id
        WHERE i.id = ?
    ");
    $invStmt->execute([$invoiceId]);
    $inv = $invStmt->fetch();
    if (!$inv) return;

    $discount = (float)($inv['discount'] ?? 0);
    $tax = (float)($inv['tax'] ?? 0);
    $total = max(0, $subtotal - $discount + $tax);
    $paidAmount = (float)($inv['paid_amount'] ?? 0);
    $copayPct = (float)$inv['copayment_percentage'];

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ?");
    $countStmt->execute([$invoiceId]);
    $remainCount = (int)$countStmt->fetchColumn();

    if ($remainCount === 0 || $total <= 0) {
        fin_void_invoice($pdo, $invoiceId);
        $pdo->prepare("DELETE FROM payment_records WHERE invoice_id=?")->execute([$invoiceId]);
        $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id=?")->execute([$invoiceId]);
        $pdo->prepare("DELETE FROM invoices WHERE id=?")->execute([$invoiceId]);
        debtSync($pdo, $invoiceId);
        return;
    }

    $patientDue = beri_patient_due($pdo, $invoiceId, fin_split($total, $copayPct)['patient'], $total);
    $balance = max(0, $patientDue - $paidAmount);
    if ($balance <= 1.05 && $paidAmount > 0) $balance = 0; // rounding tolerance, same as billing.php
    $status = inv_keep_paid($pdo, $invoiceId, $inv['status'], $balance, $balance <= 0 && $total > 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'issued'));

    $pdo->prepare("UPDATE invoices SET subtotal=?, total=?, balance=?, status=? WHERE id=?")
        ->execute([$subtotal, $total, $balance, $status, $invoiceId]);
    debtSync($pdo, $invoiceId);

    fin_post_invoice_safe($pdo, $invoiceId);
}

/**
 * Bill the consultation fee when a consultation is completed.
 * Idempotent: a consultation already invoiced/paid/waived is skipped.
 * Uses consultation_fees for the department/type, with a system default when
 * the department has no fee configured.
 */
function bill_consultation_fee(PDO $pdo, int $consultId, int $visitId, int $patientId, int $deptId, ?int $userId): void {
    $q = $pdo->prepare("SELECT id, fee_status FROM consultations WHERE id = ?");
    $q->execute([$consultId]);
    $c = $q->fetch();
    if (!$c || in_array($c['fee_status'], ['invoiced', 'paid', 'waived'], true)) return;

    $vq = $pdo->prepare("SELECT visit_type, payment_type, insurance_id FROM visits WHERE id = ?");
    $vq->execute([$visitId]);
    $v = $vq->fetch();
    if (!$v) return;

    $type = 'initial';
    if (($v['visit_type'] ?? '') === 'emergency') {
        $type = 'emergency';
    } elseif (($v['visit_type'] ?? '') === 'follow_up') {
        $type = 'follow_up';
    } else {
        $prior = $pdo->prepare("SELECT COUNT(*) FROM consultations WHERE patient_id=? AND department_id=? AND status='completed' AND id<>? AND completed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
        $prior->execute([$patientId, $deptId, $consultId]);
        if ((int)$prior->fetchColumn() > 0) $type = 'follow_up';
    }

    $fq = $pdo->prepare("SELECT * FROM consultation_fees WHERE department_id=? AND consultation_type=? AND is_active=1 AND effective_from<=CURDATE() AND (effective_to IS NULL OR effective_to>=CURDATE()) ORDER BY effective_from DESC LIMIT 1");
    $fq->execute([$deptId, $type]);
    $fee = $fq->fetch();
    if (!$fee) {
        $fq = $pdo->prepare("SELECT * FROM consultation_fees WHERE department_id=? AND is_active=1 AND effective_from<=CURDATE() AND (effective_to IS NULL OR effective_to>=CURDATE()) ORDER BY effective_from DESC LIMIT 1");
        $fq->execute([$deptId]);
        $fee = $fq->fetch();
    }
    if (!$fee) {
        $base = $type === 'follow_up' ? 75 : ($type === 'emergency' ? 200 : 150);
        $fee = ['id' => null, 'base_fee' => $base, 'insurance_fee' => $type === 'follow_up' ? 50 : 100, 'emergency_surcharge' => 0];
    }

    $insured = in_array($v['payment_type'] ?? '', ['insurance', 'mixed'], true) && !empty($v['insurance_id']);
    $amount = (float)($insured ? $fee['insurance_fee'] : $fee['base_fee']);
    if ($type === 'emergency') $amount += (float)($fee['emergency_surcharge'] ?? 0);
    if ($amount <= 0) return;

    $iq = $pdo->prepare("SELECT id FROM invoices WHERE visit_id=? AND patient_id=? AND status IN ('draft','issued','partial') AND approved_at IS NULL ORDER BY id DESC LIMIT 1"); // never on a bill in Debt
    $iq->execute([$visitId, $patientId]);
    $invId = (int)$iq->fetchColumn();
    if ($invId) {
        // Per-consultation idempotency: a visit can legitimately have more than one
        // consultation (referrals), so do not key this off the invoice alone.
        $dup = $pdo->prepare("SELECT COUNT(*) FROM consultation_fee_history WHERE consultation_id=?");
        $dup->execute([$consultId]);
        if ((int)$dup->fetchColumn() > 0) {
            $pdo->prepare("UPDATE consultations SET fee_status='invoiced' WHERE id=? AND fee_status='pending'")->execute([$consultId]);
            return;
        }
    } else {
        $invNo = next_invoice_no($pdo);
        $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, department_id, consultation_fee_included, consultation_fee_amount, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,'issued',?,?,1,?,?,NOW())")
            ->execute([$invNo, $visitId, $patientId, $v['payment_type'], $v['insurance_id'], $amount, $amount, $amount, 'Consultation fee', $deptId, $amount, $userId]);
        $invId = (int)$pdo->lastInsertId();
    }

    $desc = 'Consultation - ' . ucfirst($type);
    $pdo->prepare("INSERT INTO invoice_items (invoice_id, description, category, quantity, unit_price, total) VALUES (?,?,?,1,?,?)")
        ->execute([$invId, $desc, 'consultation', $amount, $amount]);
    $pdo->prepare("UPDATE invoices SET consultation_fee_included=1, consultation_fee_amount=COALESCE(consultation_fee_amount,0)+?, department_id=COALESCE(department_id,?) WHERE id=?")
        ->execute([$amount, $deptId, $invId]);
    $pdo->prepare("UPDATE consultations SET consultation_fee_id=?, fee_amount=?, fee_status='invoiced' WHERE id=?")
        ->execute([!empty($fee['id']) ? (int)$fee['id'] : null, $amount, $consultId]);
    $pdo->prepare("INSERT INTO consultation_fee_history (consultation_id, consultation_fee_id, original_fee, adjusted_fee, adjustment_reason, adjusted_by) VALUES (?,?,?,?,?,(SELECT id FROM employees WHERE id = ?))") // adjusted_by FKs employees(id), $userId is a users.id: NULL when no such employee
        ->execute([$consultId, !empty($fee['id']) ? (int)$fee['id'] : null, $amount, $amount, 'Billed on completion', $userId]);
    syncInvoiceAndJournal($pdo, $invId);
}

// Emergency billing helpers (top level, so they exist before the request is handled: the 4-hour observation check runs first)
/** Visit that ER invoices hang on: the case's visit, else the patient's open one, else a new self-pay emergency visit (invoices.visit_id is required). */
function er_case_visit(PDO $pdo, int $caseId, ?int $patientId, ?int $visitId): ?int {
    if ($visitId) return $visitId;
    if (!$patientId) return null;
    $av = $pdo->prepare("SELECT id FROM visits WHERE patient_id=? AND status IN ('open','in_progress') ORDER BY id DESC LIMIT 1");
    $av->execute([$patientId]);
    $vid = (int)$av->fetchColumn();
    if (!$vid) {
        $prefix = 'VIS-' . date('Ymd') . '-';
        $last = $pdo->prepare("SELECT visit_no FROM visits WHERE visit_no LIKE ? ORDER BY visit_no DESC LIMIT 1");
        $last->execute([$prefix . '%']);
        $no = $prefix . str_pad(((int)substr((string)$last->fetchColumn(), -4)) + 1, 4, '0', STR_PAD_LEFT);
        $pdo->prepare("INSERT INTO visits (visit_no, patient_id, visit_date, visit_time, payment_type, visit_type, status, chief_complaint, opened_by, tariff_category)
            SELECT ?, id, CURDATE(), CURTIME(), 'self_pay', 'emergency', 'open', (SELECT chief_complaint FROM emergency_cases WHERE id=?), ?, tariff_category FROM patients WHERE id=?")
            ->execute([$no, $caseId, $_SESSION['user_id'] ?? null, $patientId]);
        $vid = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("UPDATE emergency_cases SET visit_id=? WHERE id=? AND visit_id IS NULL")->execute([$vid, $caseId]);
    return $vid ?: null;
}

/** Bills an ER record on its own invoice at the visit payer's price (insurer's price on an insured visit, else self-pay;
 *  0 = billed at 0 and shown in Invoicing as "Set price"). Unknown patient (no visit yet): stays unbilled. Returns the invoice no. */
function er_bill_record(PDO $pdo, int $caseId, array $case, int $tid, ?int $itemId, ?int $svcId, string $desc, float $qty, float $price): ?string {
    if ($qty <= 0 || !($price > 0 || $itemId || $svcId)) return null;
    $erVisit = er_case_visit($pdo, $caseId, $case['patient_id'] ? (int)$case['patient_id'] : null, $case['visit_id'] ? (int)$case['visit_id'] : null);
    if (!$erVisit) return null;
    $pv = $pdo->prepare("SELECT payment_type, insurance_id FROM visits WHERE id = ?"); $pv->execute([$erVisit]); $pv = $pv->fetch() ?: [];
    $erIns = (!visitForeignTariff($pdo, (int)$erVisit) && !empty($pv['insurance_id']) && in_array($pv['payment_type'] ?? '', ['insurance','mixed'], true) && (int)$pv['insurance_id'] !== 13) ? (int)$pv['insurance_id'] : 0;
    $covered = false;
    if ($itemId) {
        if ($erIns && ($ip = insurerItemPrice($pdo, (int)$itemId, $erIns)) !== null) { $price = $ip; $covered = true; }
        elseif ($price <= 0) { $sp = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?"); $sp->execute([$itemId]); $price = (float)$sp->fetchColumn(); }
    } elseif ($svcId) {
        $rp = servicePrice($pdo, (int)$svcId, $erIns ?: null, visitTariff($pdo, (int)$erVisit, (int)$case['patient_id']));
        if ($rp > 0) $price = $rp;
        $covered = (bool)$erIns;
    }
    $total = $qty * $price;
    $invoiceNo = next_invoice_no($pdo);
    $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,'issued',?, ?, NOW())")
        ->execute([$invoiceNo, $erVisit, $case['patient_id'], $covered ? 'insurance' : 'self_pay', $covered ? $erIns : null, $total, $total, $total, "Emergency treatments (ER case #$caseId)", $_SESSION['user_id'] ?? null]);
    $invId = (int)$pdo->lastInsertId();
    consult_invoice_line($pdo, $invId, $svcId, $itemId, $desc, 'emergency', $qty, $price, $total);
    $pdo->prepare("UPDATE emergency_treatments SET invoice_id=?, unit_price=? WHERE id=?")->execute([$invId, $price, $tid]);
    recalcInvoice($pdo, $invId);   // insurer / patient shares and balance
    fin_post_invoice_safe($pdo, $invId);
    return $invoiceNo;
}

/** Observation is charged only from 4 hours in the Emergency: admission -> discharge (or now while still there). */
function er_obs_due(PDO $pdo, int $caseId): bool {
    $q = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, COALESCE(admitted_at, created_at), COALESCE(discharged_at, NOW())) FROM emergency_cases WHERE id = ?");
    $q->execute([$caseId]);
    return (int)$q->fetchColumn() > 14400;   // more than 4 h 00 min 00 s (3 h 59 is never charged)
}
/** Patients who have now stayed 4 h get the charge (at most every 5 minutes, cases of the last 30 days, each one once). */
function er_obs_sweep(PDO $pdo): void {
    try {
        $last = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key = 'er_obs_sweep_at' LIMIT 1")->fetchColumn();
        if ($last && time() - (int)$last < 300) return;
        $pdo->prepare("INSERT INTO hospital_settings (setting_key, setting_value) VALUES ('er_obs_sweep_at', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([(string)time()]);
        $svc = $pdo->query("SELECT id FROM service_catalog WHERE (rhic = 'RHIC-HOSP-008' OR procedure_name = 'Observation in emergency room') AND is_active = 1 ORDER BY (rhic = 'RHIC-HOSP-008') DESC, id LIMIT 1")->fetchColumn();
        if (!$svc) return;
        $q = $pdo->prepare("SELECT e.id FROM emergency_cases e
            WHERE COALESCE(e.admitted_at, e.created_at) >= NOW() - INTERVAL 30 DAY
              AND TIMESTAMPDIFF(SECOND, COALESCE(e.admitted_at, e.created_at), COALESCE(e.discharged_at, NOW())) > 14400
              AND NOT EXISTS (SELECT 1 FROM emergency_treatments t WHERE t.case_id = e.id AND t.service_id = ?)
            LIMIT 50");
        $q->execute([(int)$svc]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $caseId) {
            try { $pdo->beginTransaction(); er_charge_observation($pdo, (int)$caseId); $pdo->commit(); }
            catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('ER observation (4 h), case ' . $caseId . ': ' . $e->getMessage()); }
        }
    } catch (Throwable $e) { error_log('ER observation sweep: ' . $e->getMessage()); }
}

/** "Observation in emergency room" (once per visit), as an ER record on the bill, only once the patient has stayed 4 hours. */
function er_charge_observation(PDO $pdo, int $caseId): ?string {
    if (!er_obs_due($pdo, $caseId)) return null;   // less than 4 h in the Emergency: no observation fee
    $svc = $pdo->query("SELECT id, procedure_name FROM service_catalog WHERE (rhic = 'RHIC-HOSP-008' OR procedure_name = 'Observation in emergency room') AND is_active = 1 ORDER BY (rhic = 'RHIC-HOSP-008') DESC, id LIMIT 1")->fetch();
    if (!$svc) return null;
    $c = $pdo->prepare("SELECT patient_id, visit_id FROM emergency_cases WHERE id=?"); $c->execute([$caseId]); $case = $c->fetch();
    if (!$case) return null;
    $has = $pdo->prepare("SELECT 1 FROM emergency_treatments t JOIN emergency_cases e ON e.id = t.case_id
                          WHERE t.service_id = ? AND (t.case_id = ? OR (e.visit_id IS NOT NULL AND e.visit_id = ?)) LIMIT 1");
    $has->execute([(int)$svc['id'], $caseId, (int)$case['visit_id']]);
    if ($has->fetchColumn()) return null;
    if ($case['visit_id']) { // already billed on this visit some other way
        $inv = $pdo->prepare("SELECT 1 FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.visit_id = ? AND ii.service_id = ? AND i.status <> 'cancelled' LIMIT 1");
        $inv->execute([(int)$case['visit_id'], (int)$svc['id']]);
        if ($inv->fetchColumn()) return null;
    }
    $pdo->prepare("INSERT INTO emergency_treatments (case_id, treatment_type, service_id, description, dosage, quantity, unit_price, notes, administered_by) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$caseId, 'procedure', (int)$svc['id'], $svc['procedure_name'], '', 1, 0, 'Charged automatically after 4 hours in Emergency', $_SESSION['user_id'] ?? null]);
    return er_bill_record($pdo, $caseId, $case, (int)$pdo->lastInsertId(), null, (int)$svc['id'], $svc['procedure_name'], 1, 0);
}

ensureOrderInvoiceLink($pdo);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
if ($method === 'CLI') return;
// Imaging requests (ultrasound / X-ray) are closed to lab technicians: they see lab tests only
if (in_array($action, ['imaging_worklist', 'imaging_results', 'imaging_result', 'imaging_order', 'upload_imaging_attachment'], true)) {
    require_once __DIR__ . '/../../includes/lab_only.php';
    if (pg_is_lab_only($pdo, (int)($_SESSION['user_id'] ?? 0))) error('Imaging requests are not open to laboratory technicians', 403);
}
er_obs_sweep($pdo);   // Emergency patients who reached 4 hours: observation fee added

// For POST requests, also check action from JSON body
if ($method === 'POST' && !$action) {
    $rawBody = file_get_contents('php://input');
    $bodyData = json_decode($rawBody, true) ?? [];
    if (!empty($bodyData['action'])) {
        $action = $bodyData['action'];
    }
    // Store for later use so we don't read php://input twice
    $GLOBALS['_parsed_input'] = $bodyData;
}
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

try {

// ============================================================
// PHASE 2 ACTIONS: Enhanced Consultation System
// ============================================================

// GET REQUIRED FORMS FOR A DEPARTMENT
// GET /consultation/consult?action=get_forms&department_id=X&visit_id=X
if ($method === 'GET' && $action === 'get_forms') {
    $deptId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
    $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
    
    if (!$deptId) error('department_id required', 422);
    
    // Get all active form templates for this department
    $stmt = $pdo->prepare("
        SELECT t.* FROM department_form_templates t
        WHERE t.department_id = ? AND t.status = 'active'
        ORDER BY t.sort_order ASC
    ");
    $stmt->execute([$deptId]);
    $templates = $stmt->fetchAll();
    
    // For each template, get fields and check if already submitted
    foreach ($templates as &$t) {
        $fStmt = $pdo->prepare("
            SELECT * FROM department_form_fields
            WHERE template_id = ?
            ORDER BY sort_order ASC
        ");
        $fStmt->execute([$t['id']]);
        $t['fields'] = $fStmt->fetchAll();
        
        // Decode field options
        foreach ($t['fields'] as &$f) {
            if ($f['field_options']) {
                $f['field_options'] = json_decode($f['field_options'], true);
            }
            if ($f['validation_rules']) {
                $f['validation_rules'] = json_decode($f['validation_rules'], true);
            }
        }
        
        // Check if already submitted
        if ($visitId) {
            // The caller's own form fills the template; forms of the same template by others come as read-only copies
            $sStmt = $pdo->prepare("
                SELECT f.id, f.form_data, f.status, f.filled_by, f.created_at, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS filled_by_name
                FROM visit_department_forms f LEFT JOIN users u ON u.id = f.filled_by
                WHERE f.visit_id = ? AND f.template_id = ? ORDER BY f.id
            ");
            $sStmt->execute([$visitId, $t['id']]);
            $all = $sStmt->fetchAll();
            $submitted = null; $t['other_forms'] = [];
            foreach ($all as $s) {
                if ((int)$s['filled_by'] === cg_uid()) $submitted = $s;
                else $t['other_forms'][] = ['id' => (int)$s['id'], 'filled_by_name' => $s['filled_by_name'], 'created_at' => $s['created_at'], 'form_data' => json_decode($s['form_data'], true)];
            }
            if ($submitted) {
                $t['is_submitted'] = true;
                $t['submission_id'] = $submitted['id'];
                $t['submission_status'] = $submitted['status'];
                $t['form_data'] = json_decode($submitted['form_data'], true);
            } else {
                $t['is_submitted'] = false;
                $t['submission_id'] = null;
                $t['form_data'] = [];
            }
        }
    }
    
    success($templates);
}

// Visits created without department_id: recover it from the visit, then its latest queue row
function consult_is_admin(PDO $pdo): bool {
    $q = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug IN ('admin','administrator') LIMIT 1");
    $q->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return (bool)$q->fetchColumn();
}
/** Invoices on the visit still owing money (cancelled ones ignored). */
function consult_unpaid_count(PDO $pdo, int $visitId): int {
    $q = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE visit_id = ? AND status <> 'cancelled' AND balance > 0");
    $q->execute([$visitId]);
    return (int)$q->fetchColumn();
}
/** Final Diagnosis (10) and Medication (11) cannot change while the visit has unpaid invoices; admin is exempt. $oldDx / $oldRx = what is saved now. */
function consult_pay_lock(PDO $pdo, int $visitId, ?string $newDx, $newRx, string $oldDx, $oldRx): void {
    return; // lock removed: Final Diagnosis / Medication editable before payment
    $norm = function ($v) { if (is_string($v)) $v = json_decode($v, true); return json_encode(is_array($v) ? array_values($v) : []); };
    $changed = ($newDx !== null && trim($newDx) !== trim($oldDx)) || ($newRx !== null && $norm($newRx) !== $norm($oldRx));
    if ($changed && !consult_is_admin($pdo) && ($n = consult_unpaid_count($pdo, $visitId)) > 0) {
        error("Final Diagnosis and Medication are locked until all invoices of this visit are paid ($n unpaid).", 423);
    }
}

function fillMissingDeptId(PDO $pdo, array $input): array {
    if (empty($input['department_id']) && !empty($input['visit_id'])) {
        $s = $pdo->prepare("SELECT COALESCE(NULLIF(v.department_id,0), (SELECT pq.department_id FROM patient_queue pq WHERE pq.visit_id=v.id ORDER BY pq.id DESC LIMIT 1)) FROM visits v WHERE v.id=?");
        $s->execute([(int)$input['visit_id']]);
        $input['department_id'] = (int)$s->fetchColumn();
    }
    return $input;
}

// The author of a consultation save is the signed-in user, never a name or id sent by the page (it may have been opened by someone else)
function consult_signed_input(PDO $pdo, array $input): array {
    if (!($uid = cg_uid())) return $input;
    foreach (['step1', 'step3', 'completed'] as $s) unset($input[$s . '_by'], $input[$s . '_at'], $input[$s . '_name']);   // stamped by the server
    $input['created_by'] = $uid;
    if (!empty($input['doctor_id'])) $input['doctor_id'] = $uid;
    if (!empty($input['doctor_name'])) $input['doctor_name'] = cg_user_name($pdo, $uid);
    return $input;
}

// SAVE CONSULTATION WITH FORMS AND PRESCRIPTIONS (ATOMIC)
// POST /consultation/consult?action=save_with_forms
if ($method === 'POST' && $action === 'save_with_forms') {
    $input = fillMissingDeptId($pdo, json_decode(file_get_contents('php://input'), true) ?? []);

    foreach (['visit_id', 'patient_id', 'department_id'] as $f) {
        if (empty($input[$f])) error("Field '$f' required", 422);
    }
    
    try {
        $pdo->beginTransaction();
        
        $visitId = (int)$input['visit_id'];
        $patientId = (int)$input['patient_id'];
        $deptId = (int)$input['department_id'];
        $oq = $pdo->prepare("SELECT diagnosis FROM consultations WHERE visit_id=? AND department_id=?");
        $oq->execute([$visitId, $deptId]);
        consult_pay_lock($pdo, $visitId, isset($input['diagnosis']) || isset($input['final_diagnosis']) ? (string)($input['final_diagnosis'] ?? $input['diagnosis']) : null,
            !empty($input['prescriptions']) ? $input['prescriptions'] : null, (string)$oq->fetchColumn(), null);
        $input = consult_signed_input($pdo, $input);
        
        // 1. Save or update consultation
        $consultFields = [
            'visit_id', 'patient_id', 'department_id', 'doctor_id', 'doctor_name',
            'bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'weight', 'height', 
            'oxygen_sat', 'respiratory_rate', 'chief_complaint', 'history', 'antecedents', 'complement_anamnese', 'examination', 'echographic', 'extra_oral', 'intra_oral', 'investigation', 
            'differential_diagnosis', 'diagnosis', 'icd_code', 'treatment_plan', 'notes', 'outcome', 'referred_to_dept', 
            'admit_ward', 'follow_up_date', 'status', 'created_by',
            'step1_by', 'step1_at', 'step1_name',
            'step3_by', 'step3_at', 'step3_name',
            'completed_by', 'completed_at', 'completed_name'
        ];

        // Resolve current user name for audit
        $auditUserId = $_SESSION['user_id'] ?? null;
        $auditUserName = $input['doctor_name'] ?? null;
        if (!$auditUserName && $auditUserId) {
            $uStmt = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM users WHERE id=?");
            $uStmt->execute([$auditUserId]);
            $auditUserName = $uStmt->fetchColumn() ?: ('User #' . $auditUserId);
        }

        // Determine which step is being saved and stamp it
        $isComplete = !empty($input['action']) && $input['action'] === 'complete';
        $hasStep1Fields = isset($input['chief_complaint']) || isset($input['history']) || isset($input['antecedents']) || isset($input['complement_anamnese']) || isset($input['examination']) || isset($input['echographic']) || isset($input['extra_oral']) || isset($input['intra_oral']) || isset($input['investigation']) || isset($input['differential_diagnosis']);
        $hasStep3Fields = isset($input['diagnosis']) || isset($input['final_diagnosis']) || isset($input['treatment_plan']) || isset($input['prescription']);

        if ($isComplete) {
            $input['completed_by']   = $auditUserId;
            $input['completed_at']   = date('Y-m-d H:i:s');
            $input['completed_name'] = $auditUserName;
            // Also stamp step3 if not already set
            $input['step3_by']   = $input['step3_by']   ?? $auditUserId;
            $input['step3_at']   = $input['step3_at']   ?? date('Y-m-d H:i:s');
            $input['step3_name'] = $input['step3_name'] ?? $auditUserName;
        } elseif ($hasStep1Fields && !$hasStep3Fields) {
            $input['step1_by']   = $auditUserId;
            $input['step1_at']   = date('Y-m-d H:i:s');
            $input['step1_name'] = $auditUserName;
        } elseif ($hasStep3Fields) {
            $input['step3_by']   = $auditUserId;
            $input['step3_at']   = date('Y-m-d H:i:s');
            $input['step3_name'] = $auditUserName;
        }
        
        // Check if consultation exists
        $chk = $pdo->prepare("SELECT id FROM consultations WHERE visit_id = ? AND department_id = ?");
        $chk->execute([$visitId, $deptId]);
        $existingId = $chk->fetchColumn();
        if (isset($input['final_diagnosis']) && !isset($input['diagnosis'])) $input['diagnosis'] = $input['final_diagnosis'];
        [$input, $fieldPlan] = consult_guard_save($pdo, $input, $existingId ? (int)$existingId : null, $isComplete);

        $consultId = $existingId;
        
        if ($existingId) {
            // Update existing
            $sets = [];
            $params = [];
            foreach ($consultFields as $f) {
                if (array_key_exists($f, $input) && !in_array($f, ['visit_id', 'patient_id', 'department_id', 'created_by'])) {
                    // the doctor who started the file stays on record; a later doctor is logged in consultation_events
                    $sets[] = $f === 'doctor_id' ? "$f = COALESCE($f, ?)" : ($f === 'doctor_name' ? "$f = COALESCE(NULLIF($f, ''), ?)" : "$f = ?");
                    $params[] = $input[$f] === '' ? null : $input[$f];
                }
            }
            if ($sets) {
                $params[] = $existingId;
                $pdo->prepare("UPDATE consultations SET " . implode(', ', $sets) . " WHERE id = ?")
                    ->execute($params);
            }
            log_activity($pdo, 'UPDATE', 'consultations', 'Consultation updated for visit #' . $visitId, $existingId, null);
            if (!$isComplete) consult_event($pdo, $visitId, $hasStep3Fields ? 'Step 3 saved (Diagnosis & Prescription)' : 'Step 1 saved (Notes & History)', '', (int)$existingId);
        } else {
            // Create new
            $cols = [];
            $vals = [];
            $params = [];
            foreach ($consultFields as $f) {
                if (array_key_exists($f, $input)) {
                    $cols[] = $f;
                    $vals[] = '?';
                    $params[] = $input[$f] === '' ? null : $input[$f];
                }
            }
            $pdo->prepare("INSERT INTO consultations (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")")
                ->execute($params);
            $consultId = (int)$pdo->lastInsertId();
            log_activity($pdo, 'CREATE', 'consultations', 'Consultation recorded for visit #'.$visitId, $consultId);
            consult_event($pdo, $visitId, 'Consultation started', '', (int)$consultId);
        }
        
        cg_fields_written($pdo, (int)$consultId, $visitId, $fieldPlan); // claim new fields, audit changed ones
        cg_rx_finish($pdo); // approved prescription correction: logged and used up

        // 2. Submit forms (if provided)
        if (!empty($input['forms'])) {
            $input['created_by'] = cg_uid() ?: null; // a form is filled by whoever is signed in
            foreach ($input['forms'] as $form) {
                $templateId = (int)$form['template_id'];
                $formData = $form['form_data'] ?? [];
                
                // The caller's own form of this template (someone else's stays theirs; this becomes a form of the caller's own)
                $existing = $pdo->prepare("SELECT id FROM visit_department_forms WHERE visit_id = ? AND template_id = ? AND filled_by = ? ORDER BY id DESC LIMIT 1");
                $existing->execute([$visitId, $templateId, (int)$input['created_by']]);
                $existingFormId = $existing->fetchColumn();
                
                if ($existingFormId) {
                    // Update: the author only (on a closed visit only with an approved correction)
                    $gf = cg_guard($pdo, 'dept_form', (int)$existingFormId);
                    $ofd = $pdo->prepare("SELECT form_data FROM visit_department_forms WHERE id = ?"); $ofd->execute([(int)$existingFormId]);
                    cg_done($pdo, $gf, 'dept_form', (int)$existingFormId, ['form_data' => (string)$ofd->fetchColumn()], ['form_data' => json_encode($formData)]);
                    $pdo->prepare("
                        UPDATE visit_department_forms
                        SET form_data = ?, status = ?, filled_by = ?, updated_at = NOW()
                        WHERE id = ?
                    ")->execute([
                        json_encode($formData),
                        $form['status'] ?? 'completed',
                        $input['created_by'] ?? null,
                        $existingFormId
                    ]);
                } else {
                    // Insert new
                    cg_require_open($pdo, $visitId, 'add forms to it');
                    $pdo->prepare("
                        INSERT INTO visit_department_forms (visit_id, patient_id, template_id, department_id, form_data, status, filled_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        $visitId,
                        $patientId,
                        $templateId,
                        $deptId,
                        json_encode($formData),
                        $form['status'] ?? 'completed',
                        $input['created_by'] ?? null
                    ]);
                    
                    $formId = (int)$pdo->lastInsertId();
                    
                    // Link form to consultation
                    $pdo->prepare("
                        INSERT INTO consultation_form_references (consultation_id, form_id)
                        VALUES (?, ?)
                    ")->execute([$consultId, $formId]);
                }
            }
        }
        
        // 3. Save prescription items (if provided)
        $prescriptionBatchId = null;
        if (!empty($input['prescriptions']) && is_array($input['prescriptions'])) {
            cg_require_open($pdo, $visitId, 'change its prescriptions');
            // Check if prescription batch exists
            $pBatch = $pdo->prepare("SELECT id FROM prescription_batches WHERE consultation_id = ?");
            $pBatch->execute([$consultId]);
            $existingBatchId = $pBatch->fetchColumn();
            
            if (!$existingBatchId) {
                // Create new prescription batch
                $prescriptionNo = 'RX-' . date('YmdHis') . '-' . $consultId;
                $pdo->prepare("
                    INSERT INTO prescription_batches (consultation_id, visit_id, patient_id, doctor_id, prescription_no, status)
                    VALUES (?, ?, ?, ?, ?, 'draft')
                ")->execute([$consultId, $visitId, $patientId, $input['doctor_id'] ?? null, $prescriptionNo]);
                $prescriptionBatchId = (int)$pdo->lastInsertId();
                log_activity($pdo, 'CREATE', 'consultations', 'Prescription created: ' . $prescriptionNo . ' for visit #' . $visitId, $prescriptionBatchId, $prescriptionNo);
            } else {
                $prescriptionBatchId = $existingBatchId;
                // Delete existing items for this batch
                $pdo->prepare("DELETE FROM prescription_items WHERE batch_id = ?")->execute([$prescriptionBatchId]);
            }
            
            // Add prescription items
            foreach ($input['prescriptions'] as $presc) {
                $pdo->prepare("
                    INSERT INTO prescription_items (batch_id, item_id, dosage, frequency, duration, quantity, unit, route, instructions, is_controlled, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $prescriptionBatchId,
                    (int)$presc['item_id'],
                    $presc['dosage'] ?? '',
                    $presc['frequency'] ?? '',
                    $presc['duration'] ?? '',
                    $presc['quantity'] ?? 0,
                    $presc['unit'] ?? 'tablet(s)',
                    $presc['route'] ?? 'oral',
                    $presc['instructions'] ?? '',
                    $presc['is_controlled'] ?? 0,
                    'pending'
                ]);
            }
        }
        
        // 4. Update consultation batch references
        if ($prescriptionBatchId) {
            $pdo->prepare("UPDATE consultations SET prescription_batch_id = ? WHERE id = ?")
                ->execute([$prescriptionBatchId, $consultId]);
        }
        
        // 5. Handle consultation completion
        if (($input['status'] ?? '') === 'completed') {
            $outcome = $input['outcome'] ?? null;
            $vStatus = match($outcome) {
                'admitted' => 'in_progress',
                'referred' => 'in_progress',
                'discharged', 'treated', 'follow_up' => 'completed',
                default => 'in_progress'
            };
            // Several departments can consult on one visit: another department still waiting / in consultation must not be closed by this one
            $op = $pdo->prepare("SELECT (SELECT COUNT(*) FROM visit_department_history WHERE visit_id = ? AND department_id <> ? AND status IN ('pending','in_progress'))
                                      + (SELECT COUNT(*) FROM consultations WHERE visit_id = ? AND department_id <> ? AND status <> 'completed')");
            $op->execute([$visitId, $deptId, $visitId, $deptId]);
            if ((int)$op->fetchColumn() === 0) {
                $pdo->prepare("UPDATE visits SET status = ?, consultation_status = 'done' WHERE id = ?")->execute([$vStatus, $visitId]);
                if ($vStatus === 'completed') // treated / discharged / follow-up: the visit is closed and its records locked
                    $pdo->prepare("UPDATE visits SET closed_at = COALESCE(closed_at, NOW()), completed_by = COALESCE(completed_by, ?), completed_at = COALESCE(completed_at, NOW()) WHERE id = ?")->execute([cg_uid() ?: null, $visitId]);
            } else { // only the main department's own status follows this consultation; the visit stays open for the others
                $pdo->prepare("UPDATE visits SET consultation_status = 'done' WHERE id = ? AND department_id = ?")->execute([$visitId, $deptId]);
            }
            
            $pdo->prepare("UPDATE patient_queue SET status = 'done', done_at = NOW() WHERE visit_id = ? AND department_id = ?")
                ->execute([$visitId, $deptId]);

            log_activity($pdo, 'UPDATE', 'consultations', 'Consultation completed for visit #' . $visitId . ($outcome ? ', outcome: ' . $outcome : ''), $consultId, null);
            consult_event($pdo, $visitId, 'Consultation completed', $outcome ? 'Outcome: ' . $outcome : '', (int)$consultId);
            
            // Update department history
            $pdo->prepare("UPDATE visit_department_history SET status = 'completed', completed_at = NOW() WHERE visit_id = ? AND department_id = ? AND status IN ('pending','in_progress')") /* DAT-07: a hand-off never started via Consult stays pending */
                ->execute([$visitId, $deptId]);

            // MON-01: bill the consultation fee in the same transaction
            bill_consultation_fee($pdo, $consultId, $visitId, $patientId, $deptId, $auditUserId ? (int)$auditUserId : null);
        }
        
        // 6. Fetch complete consultation with all data
        $fetchStmt = $pdo->prepare("
            SELECT c.*, d.name AS dept_name
            FROM consultations c
            LEFT JOIN departments d ON d.id = c.department_id
            WHERE c.id = ?
        ");
        $fetchStmt->execute([$consultId]);
        $result = $fetchStmt->fetch();
        
        // Get prescriptions
        if ($prescriptionBatchId) {
            $pStmt = $pdo->prepare("
                SELECT pi.*, i.name AS item_name
                FROM prescription_items pi
                LEFT JOIN items i ON i.id = pi.item_id
                WHERE pi.batch_id = ?
            ");
            $pStmt->execute([$prescriptionBatchId]);
            $result['prescriptions'] = $pStmt->fetchAll();
        }
        
        // Get orders
        $oStmt = $pdo->prepare("SELECT * FROM medical_orders WHERE consultation_id = ? ORDER BY ordered_at DESC");
        $oStmt->execute([$consultId]);
        $result['orders'] = $oStmt->fetchAll();
        
        $pdo->commit();
        
        success($result, $existingId ? 'Consultation updated with forms and prescriptions' : 'Consultation created with forms and prescriptions', 201);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ============================================================
// LEGACY CONSULTATION OPERATIONS
// ============================================================

if (!function_exists('consult_dashboard_counts')) {
    /** Clinic-wide counters used by the dashboard KPI cards (same rules as the screens they mirror). */
    function consult_dashboard_counts(PDO $pdo, string $f, string $t): array {
        $n = function (string $sql, array $p) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($p); return (int)$q->fetchColumn(); };
        return [
            'patients_today'  => $n("SELECT COUNT(DISTINCT patient_id) FROM visits WHERE visit_date BETWEEN ? AND ? AND status <> 'cancelled'", [$f, $t]),
            'in_queue'        => $n("SELECT COUNT(*) FROM patient_queue WHERE queue_date BETWEEN ? AND ? AND status IN ('waiting','called','in_consultation')", [$f, $t]),
            'hospitalization' => $n("SELECT COUNT(*) FROM bed_assignments WHERE status = 'active'", []),
            'emergency'       => $n("SELECT COUNT(*) FROM emergency_cases WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY", [$f, $t]),
            'completed'       => $n("SELECT COUNT(*) FROM visits WHERE visit_date BETWEEN ? AND ? AND status = 'completed'", [$f, $t]),
            'unclosed'        => $n("SELECT COUNT(*) FROM visits WHERE visit_date BETWEEN ? AND ? AND status IN ('open','in_progress')", [$f, $t]),
            'lab_pending'     => $n("SELECT COUNT(*) FROM medical_orders WHERE order_type = 'lab' AND status IN ('ordered','in_progress') AND ordered_at >= ? AND ordered_at < ? + INTERVAL 1 DAY", [$f, $t]),
            'lab_tests'       => $n("SELECT COUNT(*) FROM medical_orders WHERE order_type = 'lab' AND status <> 'cancelled' AND ordered_at >= ? AND ordered_at < ? + INTERVAL 1 DAY", [$f, $t]),
            'procedures'      => $n("SELECT COUNT(*) FROM medical_orders WHERE order_type = 'procedure' AND status <> 'cancelled' AND ordered_at >= ? AND ordered_at < ? + INTERVAL 1 DAY", [$f, $t]),
            'drugs_given'     => $n("SELECT COUNT(*) FROM nursing_records WHERE record_type IN ('medication','injection') AND administered_at >= ? AND administered_at < ? + INTERVAL 1 DAY", [$f, $t])
                               + $n("SELECT COUNT(*) FROM medication_administrations WHERE administered_at >= ? AND administered_at < ? + INTERVAL 1 DAY", [$f, $t]),
        ];
    }
}

// GET — load consultation + orders + patient history
// ---- Dental: tooth chart + treatment plans (writes only on Dental Clinic visits) ----
$DENTAL_CONDS = ['healthy','cavity','filled','crown','bridge','implant','missing','root_canal','extraction_needed','fractured','impacted'];
function dental_require_visit(PDO $pdo, int $visitId): void {
    cg_require_open($pdo, $visitId); // every dental write: refused once the visit is closed
    // Dental may be the main department or one added to the visit ("Also add service" / referral), or the one named in the request
    $q = $pdo->prepare("SELECT d.name FROM departments d WHERE d.id IN (
            SELECT department_id FROM visits WHERE id = ?
            UNION SELECT department_id FROM visit_department_history WHERE visit_id = ?
            UNION SELECT department_id FROM consultations WHERE visit_id = ?
            UNION SELECT department_id FROM invoices WHERE visit_id = ? AND status <> 'cancelled')");
    $q->execute([$visitId, $visitId, $visitId, $visitId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) if (stripos((string)$n, 'dent') !== false) return;
    $rd = (int)($_GET['department_id'] ?? ($GLOBALS['_parsed_input']['department_id'] ?? 0));
    if ($rd) {
        $q = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
        $q->execute([$rd]);
        if (stripos((string)$q->fetchColumn(), 'dent') !== false) return;
    }
    error('Dental records can only be written on a Dental Clinic visit', 403);
}
function dental_sync_plan(PDO $pdo, int $planId): void {
    $c = $pdo->prepare("SELECT COALESCE(SUM(status='done'),0), COALESCE(SUM(status<>'cancelled'),0) FROM dental_plan_items WHERE plan_id=?");
    $c->execute([$planId]);
    [$done, $live] = array_map('intval', $c->fetch(PDO::FETCH_NUM));
    $st = ($live > 0 && $done === $live) ? 'completed' : ($done > 0 ? 'in_progress' : 'approved');
    $pdo->prepare("UPDATE dental_treatment_plans SET status=? WHERE id=? AND status IN ('approved','in_progress','completed')")->execute([$st, $planId]);
}
// A finished treatment updates the tooth chart by itself. Only single-tooth work maps to a condition; scaling, X-rays etc. leave the chart alone.
function dental_chart_cond(string $rhic): ?string {
    if (in_array($rhic, ['RHIC-DENT-017','RHIC-DENT-018','RHIC-DENT-019','RHIC-DENT-020','RHIC-DENT-021','RHIC-DENT-022'], true)) return 'missing';
    if (in_array($rhic, ['RHIC-DENT-036','RHIC-DENT-037','RHIC-DENT-038','RHIC-DENT-039','RHIC-DENT-040','RHIC-DENT-041','RHIC-DENT-048','RHIC-DENT-043','RHIC-DENT-005','RHIC-DENT-007','RHIC-DENT-042'], true)) return 'filled';
    if ($rhic === 'RHIC-DENT-008') return 'crown';
    if (in_array($rhic, ['RHIC-DENT-045','RHIC-DENT-046','RHIC-DENT-047'], true)) return 'root_canal';
    if ($rhic === 'RHIC-DENT-044') return 'healthy';
    return null;
}
/** Take the service's linked supplies (service_catalog_items) out of the Dental Clinic store, oldest batch first. Never blocks: a shortage goes negative and is returned as a warning. */
function dental_consume_supplies(PDO $pdo, int $serviceId, int $visitId, int $planItemId, string $label): array {
    $warn = [];
    $store = $pdo->query("SELECT id FROM stores WHERE code='DEPT-26' LIMIT 1")->fetchColumn();
    if (!$store) return ['Dental store not found: no supplies deducted'];
    $links = $pdo->prepare("SELECT sci.item_id, sci.default_quantity, i.name FROM service_catalog_items sci JOIN items i ON i.id = sci.item_id WHERE sci.service_id = ?");
    $links->execute([$serviceId]);
    $bat = $pdo->prepare("SELECT id, quantity, unit_cost FROM stock_batches WHERE item_id=? AND store_id=? AND is_active=1 ORDER BY (quantity>0) DESC, received_date, id");
    $mov = $pdo->prepare("INSERT INTO stock_movements (item_id, batch_id, from_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by) VALUES (?,?,?,'consumption',?,?,'dental_consumption',?,?,?)");
    foreach ($links->fetchAll() as $l) {
        $need = (float)$l['default_quantity']; $have = 0.0;
        $bat->execute([$l['item_id'], $store]);
        $batches = $bat->fetchAll();
        foreach ($batches as $b) $have += max(0, (float)$b['quantity']);
        if ($have + 0.00001 < $need) $warn[] = "Low stock: {$l['name']} (have $have, used $need)";
        foreach ($batches as $k => $b) {
            if ($need <= 0) break;
            $last = ($k === array_key_last($batches));
            $take = $last ? $need : min(max(0, (float)$b['quantity']), $need);   // the last batch absorbs any shortage (goes negative)
            if ($take <= 0) continue;
            $pdo->prepare("UPDATE stock_batches SET quantity = quantity - ? WHERE id=?")->execute([$take, $b['id']]);
            $mov->execute([$l['item_id'], $b['id'], $store, $take, $b['unit_cost'], $planItemId, "Dental: $label (visit #$visitId)", $_SESSION['user_id'] ?? null]);
            $need -= $take;
        }
        if ($need > 0 && !$batches) $warn[] = "No stock record for {$l['name']}: nothing deducted";
    }
    return $warn;
}
// POST — after a dental order is billed: tie it to its invoice line (and create a plan item when it was ordered directly, so it is tracked too)
if ($method === 'POST' && $action === 'dental_order_link') {
    consult_ensure_schema($pdo);
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $vid = (int)($in['visit_id'] ?? 0); $pid = (int)($in['patient_id'] ?? 0); $sid = (int)($in['service_id'] ?? 0);
    $tooth = trim((string)($in['tooth'] ?? '')); $itemId = (int)($in['plan_item_id'] ?? 0);
    dental_require_visit($pdo, $vid);
    $pv = $pdo->prepare("SELECT patient_id FROM visits WHERE id=?"); $pv->execute([$vid]); $pid = (int)$pv->fetchColumn();   // the visit decides the patient
    $sv = $pdo->prepare("SELECT procedure_name FROM service_catalog WHERE id=? AND speciality LIKE 'Dentist%'"); $sv->execute([$sid]);
    $name = $sv->fetchColumn(); if (!$name) error('Not a dental service', 422);
    $c = $pdo->prepare("SELECT ii.id, ii.description FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
        WHERE i.visit_id=? AND i.status<>'cancelled' AND ii.service_id=? AND ii.id NOT IN (SELECT invoice_item_id FROM dental_plan_items WHERE invoice_item_id IS NOT NULL) ORDER BY ii.id");
    $c->execute([$vid, $sid]);
    $invId = 0; $want = "$name — Tooth $tooth";
    foreach ($c->fetchAll() as $r) if ($r['description'] === $want || str_starts_with($r['description'], "$want — ")) { $invId = (int)$r['id']; break; }
    if (!$invId) error('Invoice line not found for this treatment', 404);
    if (!$itemId) {   // ordered directly: one auto plan per visit holds these items
        $p = $pdo->prepare("SELECT id FROM dental_treatment_plans WHERE visit_id=? AND title='Visit treatments' LIMIT 1"); $p->execute([$vid]);
        $planId = (int)$p->fetchColumn();
        if (!$planId) { $pdo->prepare("INSERT INTO dental_treatment_plans (patient_id, visit_id, title, status, created_by) VALUES (?,?,'Visit treatments','approved',?)")->execute([$pid, $vid, $_SESSION['user_id'] ?? null]); $planId = (int)$pdo->lastInsertId(); }
        $pdo->prepare("INSERT INTO dental_plan_items (plan_id, service_id, procedure_name, tooth, stage, est_price, invoice_item_id) VALUES (?,?,?,?,1,?,?)")
            ->execute([$planId, $sid, $name, mb_substr($tooth, 0, 40), max(0, (float)($in['price'] ?? 0)), $invId]);
    } else {
        $pdo->prepare("UPDATE dental_plan_items SET invoice_item_id=? WHERE id=? AND invoice_item_id IS NULL")->execute([$invId, $itemId]);
    }
    success(null, 'Linked');
}
// Dental consultation notes (consultation-dental.php): one row per visit + department
// Take-home prescription of a hospitalised patient: medicines bought OUTSIDE the clinic. Free text, no stock movement, no invoice.
if ($method === 'GET' && $action === 'take_home_rx') {
    $visitId = (int)($_GET['visit_id'] ?? 0);
    if (!$visitId) error('visit_id required', 422);
    $pq = $pdo->prepare("SELECT CONCAT(p.first_name,' ',p.last_name) AS name, p.patient_no, p.gender, p.date_of_birth, v.visit_no FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ?");
    $pq->execute([$visitId]);
    $patient = $pq->fetch();
    if (!$patient) error('Visit not found', 404);
    $q = $pdo->prepare("SELECT id, prescription_no, notes, created_by, created_at FROM external_prescriptions WHERE visit_id = ? AND status = 'active' ORDER BY id DESC");
    $q->execute([$visitId]);
    $iq = $pdo->prepare("SELECT medication_name, dosage, frequency, duration, quantity FROM external_prescription_items WHERE prescription_id = ? ORDER BY id");
    $closed = cg_visit_closed($pdo, $visitId);
    $list = [];
    foreach ($q->fetchAll() as $rx) {
        $iq->execute([$rx['id']]);
        $rx['items'] = $iq->fetchAll();
        $rx['doctor_name'] = cg_user_name($pdo, (int)$rx['created_by']);
        $rx['can_cancel'] = !$closed && (int)$rx['created_by'] === cg_uid();
        $list[] = $rx;
    }
    success(['patient' => $patient, 'prescriptions' => $list]);
}
if ($method === 'GET' && $action === 'dental_notes') {
    $q = $pdo->prepare("SELECT history_present_illness, family_social, extra_oral, intra_oral, investigation, medical_notes FROM dental_consultations WHERE visit_id=? AND department_id=? ORDER BY id DESC LIMIT 1");
    $q->execute([(int)($_GET['visit_id'] ?? 0), (int)($_GET['department_id'] ?? 0)]);
    success($q->fetch() ?: null);
}
if ($method === 'GET' && $action === 'dental_data') {
    consult_ensure_schema($pdo);
    require_once __DIR__ . '/../../includes/dept_scope.php';
    $ds = '(visit_id IS NULL OR ' . ds_sql($pdo, 'visit_id') . ')';
    $pid = (int)($_GET['patient_id'] ?? 0);
    if (!$pid) error('patient_id required', 422);
    $r = $pdo->prepare("SELECT r.*, CONCAT(u.first_name,' ',u.last_name) AS by_name FROM dental_tooth_records r LEFT JOIN users u ON u.id = r.recorded_by WHERE r.patient_id=? AND " . str_replace('visit_id IS NULL OR (visit_id', 'r.visit_id IS NULL OR (r.visit_id', $ds) . " ORDER BY r.recorded_at DESC, r.id DESC");
    $r->execute([$pid]);
    $ps = $pdo->prepare("SELECT * FROM dental_treatment_plans WHERE patient_id=? AND $ds ORDER BY id DESC");
    $ps->execute([$pid]);
    $plans = $ps->fetchAll();
    // pay: unbilled (no invoice line yet) | unpaid | paid (invoice balance cleared, or fully covered by the insurer)
    $it = $pdo->prepare("SELECT x.*, IF(x.invoice_item_id IS NULL, 'unbilled', IF(inv.status <> 'cancelled' AND inv.balance <= 0, 'paid', 'unpaid')) AS pay
        FROM dental_plan_items x LEFT JOIN invoice_items ii ON ii.id = x.invoice_item_id LEFT JOIN invoices inv ON inv.id = ii.invoice_id WHERE x.plan_id=? ORDER BY x.stage, x.id");
    foreach ($plans as &$p) { $it->execute([$p['id']]); $p['items'] = $it->fetchAll(); }
    unset($p);
    success(['records' => $r->fetchAll(), 'plans' => $plans]);
}
if ($method === 'GET') {
    // A doctor reads only their own department's patients and visits (includes/dept_scope.php); $dsOnly(column) adds that to a query
    require_once __DIR__ . '/../../includes/dept_scope.php';
    $myScope = ds_dept($pdo);
    $dsOnly = fn(string $col): string => ds_sql($pdo, $col, (int)($_GET['visit_id'] ?? 0));

    // Optional department filter: a visit can be in several departments and each doctor sees only their own orders and bills.
    // An order/bill with no department belongs to the visit's main department. No department_id = everything (nurse portal, single-department views).
    consult_ensure_order_dept($pdo);
    $reqDept = (int)($_GET['department_id'] ?? 0);
    // hist=1 (a past visit opened from the history): a doctor reads their own department's part only, unless an administrator gave them the visit
    $histOwn = $myScope !== null && !empty($_GET['hist']) && !in_array((string)(int)($_GET['visit_id'] ?? 0), explode(',', ds_given($pdo)), true);
    if ($histOwn) $reqDept = $myScope ?: -1;
    $ownConsult = ds_own_consult($pdo, 'c');
    $moDept  = "COALESCE(mo.department_id, (SELECT c9.department_id FROM consultations c9 WHERE c9.id = mo.consultation_id), (SELECT v9.department_id FROM visits v9 WHERE v9.id = mo.visit_id))";
    $invDept = "COALESCE(inv.department_id, (SELECT v9.department_id FROM visits v9 WHERE v9.id = inv.visit_id))";

    // Is the Final Diagnosis / Medication part of this visit locked by unpaid invoices?
    if ($action === 'visit_pay_gate') {
        $vid = (int)($_GET['visit_id'] ?? 0);
        if (!$vid) error('visit_id required', 422);
        success(['unpaid' => consult_unpaid_count($pdo, $vid), 'admin' => consult_is_admin($pdo)]);
    }

    // Dashboard cards for doctor / nurse / admin. Clinic-wide counts; each uses the same rule as the screen it mirrors.
    if ($action === 'dashboard_counts') {
        $f = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-d');
        $t = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
        success(consult_dashboard_counts($pdo, $f, $t));
    }

    // Full doctor / nurse dashboard: KPI counters, department patient list, gender split,
    // top diagnoses, drugs administered and emergency / admission escalations.
    if ($action === 'dashboard_data') {
        $f = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-d');
        $t = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
        $dept = $myScope !== null ? ($myScope ?: -1) : max(0, (int)($_GET['department_id'] ?? 0));
        $uid  = (int)($_SESSION['user_id'] ?? 0);

        $counts = consult_dashboard_counts($pdo, $f, $t);

        // The logged-in doctor / nurse department (users.department_id).
        $myDeptId = 0; $myDeptName = '';
        if ($uid) {
            $q = $pdo->prepare("SELECT u.department_id, d.name FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = ?");
            $q->execute([$uid]);
            if ($row = $q->fetch()) {
                $myDeptId = (int)($row['department_id'] ?? 0);
                $myDeptName = (string)($row['name'] ?? '');
            }
        }

        // Departments that actually have visits in this range (for the filter).
        $dq = $pdo->prepare("SELECT d.id, d.name FROM departments d
            WHERE d.is_active = 1 OR d.id IN (SELECT v.department_id FROM visits v WHERE v.visit_date BETWEEN ? AND ? AND v.status <> 'cancelled')
            ORDER BY d.name");
        $dq->execute([$f, $t]);
        $departments = $dq->fetchAll();
        if ($myDeptId && $myDeptName) {
            $has = false;
            foreach ($departments as $d) { if ((int)$d['id'] === $myDeptId) { $has = true; break; } }
            if (!$has) array_unshift($departments, ['id' => $myDeptId, 'name' => $myDeptName]);
        }

        if ($myScope !== null) $departments = array_values(array_filter($departments, fn($d) => (int)$d['id'] === $myScope));

        // Department patient list (one row per visit), with patient number, age and insurance.
        $vq = $pdo->prepare("
            SELECT v.id, v.visit_no, v.visit_date, v.visit_time, v.visit_type, v.status, v.consultation_status,
                   v.payment_type, v.department_id,
                   p.id AS patient_id, p.first_name, p.last_name, p.patient_no, p.gender, p.date_of_birth, p.phone, p.created_at AS registered_at,
                   d.name AS department_name,
                   COALESCE(ic.name, '') AS insurance_name,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ",
                            (SELECT ip.copayment_percentage FROM insurance_packages ip WHERE ip.id = COALESCE(pi.package_id, pif.package_id)),
                            (SELECT ip.copayment_percentage FROM insurance_packages ip WHERE ip.company_id = ic.id AND ip.status = 'active' ORDER BY ip.id LIMIT 1)) AS copay_pct,
                   EXISTS(SELECT 1 FROM bed_assignments ba WHERE ba.visit_id = v.id AND ba.status = 'active') AS is_admitted,
                   EXISTS(SELECT 1 FROM emergency_cases ec WHERE ec.visit_id = v.id) AS is_er,
                   (SELECT COUNT(*) FROM medical_orders mo WHERE mo.visit_id = v.id AND mo.order_type = 'lab'
                      AND mo.status IN ('ordered','in_progress')) AS lab_pending
            FROM (SELECT * FROM visits WHERE visit_date BETWEEN ? AND ? AND status <> 'cancelled'
                  AND (? = 0 OR department_id = ?) ORDER BY visit_date DESC, visit_time DESC LIMIT 400) v
            JOIN patients p ON p.id = v.patient_id
            LEFT JOIN departments d ON d.id = v.department_id
            LEFT JOIN patient_insurance pi ON pi.id = (
                SELECT pi2.id FROM patient_insurance pi2
                WHERE pi2.patient_id = v.patient_id AND (pi2.id = v.insurance_id OR pi2.company_id = v.insurance_id)
                ORDER BY (pi2.id = v.insurance_id) DESC, pi2.is_primary DESC, pi2.id DESC
                LIMIT 1
            )
            LEFT JOIN patient_insurance pif ON pif.id = (
                SELECT pi3.id FROM patient_insurance pi3
                WHERE pi3.patient_id = v.patient_id AND pi3.is_primary = 1
                ORDER BY pi3.id DESC LIMIT 1
            ) AND pi.id IS NULL
            LEFT JOIN insurance_companies ic ON ic.id = COALESCE(pi.company_id, pif.company_id, v.insurance_id)
            ORDER BY v.visit_date DESC, v.visit_time DESC
        ");  /* newest 400 picked first (derived table), then joined: sorting 60k+ joined rows took ~3 s */
        $vq->execute([$f, $t, $dept, $dept]);
        $visits = $vq->fetchAll();

        $firstTimeRaw = '';
        foreach ($visits as $vv) {
            if (!empty($vv['visit_time']) && ($firstTimeRaw === '' || $vv['visit_time'] < $firstTimeRaw)) $firstTimeRaw = $vv['visit_time'];
        }

        $patients = [];
        foreach ($visits as $v) {
            require_once __DIR__ . '/../../includes/patient_age.php';
            $age = patient_age($v['date_of_birth'] ?? null);
            $cs = (string)($v['consultation_status'] ?? '');
            if ($v['status'] === 'completed') {
                $progress = 'completed'; $step = 4; $statusLabel = 'Completed';
            } elseif ((int)$v['lab_pending'] > 0) {
                $progress = 'lab'; $step = 3; $statusLabel = 'Lab pending';
            } elseif ($cs === 'in_consultation' || $cs === 'now_serving' || $v['status'] === 'in_progress') {
                $progress = 'consult'; $step = 3; $statusLabel = 'In consultation';
            } elseif ($cs === 'waiting') {
                $progress = 'waiting'; $step = 2; $statusLabel = 'Waiting';
            } elseif ($cs === 'done') {
                $progress = 'consult'; $step = 3; $statusLabel = 'In progress';
            } else {
                $progress = 'scheduled'; $step = 1; $statusLabel = 'Scheduled';
            }
            $ins = trim((string)($v['insurance_name'] ?? ''));
            $cover = null;
            if ($ins === '') {
                $ins = $v['payment_type'] === 'self_pay' ? 'Cash' : ($v['payment_type'] === 'mixed' ? 'Mixed' : 'Insurance');
            } elseif ($v['copay_pct'] !== null) {
                $cover = max(0, min(100, 100 - (float)$v['copay_pct'])); // package stores the patient's share; cover is the rest
            }
            // Type: Admitted (active bed) > Emergency > IPD > OPD (new visits and follow-ups)
            $typeLabel = (int)$v['is_admitted'] ? 'Admitted'
                : (((int)$v['is_er'] || $v['visit_type'] === 'emergency') ? 'Emergency'
                : ($v['visit_type'] === 'inpatient' ? 'IPD' : 'OPD'));
            $patients[] = [
                'id'              => (int)$v['id'],
                'patient_id'      => (int)$v['patient_id'],
                'name'            => trim($v['first_name'] . ' ' . $v['last_name']),
                'age'             => $age,
                'gender'          => (string)$v['gender'],
                'patient_no'      => (string)$v['patient_no'],
                'phone'           => (string)($v['phone'] ?? ''),
                'registered'      => !empty($v['registered_at']) ? date('d M Y', strtotime($v['registered_at'])) : date('d M Y', strtotime($v['visit_date'])),
                'visit_no'        => (string)$v['visit_no'],
                'visit_type'      => $typeLabel,
                'time'            => !empty($v['visit_time']) ? date('g:i A', strtotime($v['visit_time'])) : '',
                'insurance'       => $ins,
                'cover'           => $cover,
                'progress'        => $progress,
                'step'            => $step,
                'status_label'    => $statusLabel,
                'department_name' => (string)($v['department_name'] ?? ''),
            ];
        }

        // Gender / age split for today's patient activity donut (children under 5 counted separately).
        $gq = $pdo->prepare("
            SELECT
              SUM(CASE WHEN p.gender = 'male'   AND TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) >= 5 THEN 1 ELSE 0 END) AS male,
              SUM(CASE WHEN p.gender = 'female' AND TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) >= 5 THEN 1 ELSE 0 END) AS female,
              SUM(CASE WHEN TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) < 5 THEN 1 ELSE 0 END) AS child
            FROM (
                SELECT DISTINCT p.id, p.gender, p.date_of_birth
                FROM visits v JOIN patients p ON p.id = v.patient_id
                WHERE v.visit_date BETWEEN ? AND ? AND v.status <> 'cancelled' AND (? = 0 OR v.department_id = ?)
            ) p
        ");
        $gq->execute([$f, $t, $dept, $dept]);
        $g = $gq->fetch() ?: ['male' => 0, 'female' => 0, 'child' => 0];
        $gender = ['male' => (int)$g['male'], 'female' => (int)$g['female'], 'child' => (int)$g['child']];

        // Top diagnoses in range (doctor donut): top 3 + Other.
        $dxWhere = " FROM consultations c JOIN visits v ON v.id = c.visit_id
            WHERE v.visit_date BETWEEN ? AND ? AND v.status <> 'cancelled'
              AND c.diagnosis IS NOT NULL AND TRIM(c.diagnosis) <> ''
              AND (? = 0 OR v.department_id = ?)";
        $dxq = $pdo->prepare("SELECT TRIM(c.diagnosis) AS label, COUNT(*) AS c" . $dxWhere . " GROUP BY TRIM(c.diagnosis) ORDER BY c DESC LIMIT 3");
        $dxq->execute([$f, $t, $dept, $dept]);
        $dxRows = $dxq->fetchAll();
        $dxTotalQ = $pdo->prepare("SELECT COUNT(*)" . $dxWhere);
        $dxTotalQ->execute([$f, $t, $dept, $dept]);
        $dxTotal = (int)$dxTotalQ->fetchColumn();
        $shorten = function (string $s): string {
            $s = trim(preg_replace('/\s+/', ' ', $s));
            if (function_exists('mb_strlen') && mb_strlen($s) > 28) return mb_substr($s, 0, 27) . '…';
            if (!function_exists('mb_strlen') && strlen($s) > 28) return substr($s, 0, 27) . '…';
            return $s;
        };
        $diagnoses = [];
        $dxSum = 0;
        foreach ($dxRows as $r) {
            $diagnoses[] = ['label' => $shorten((string)$r['label']), 'full' => (string)$r['label'], 'count' => (int)$r['c']];
            $dxSum += (int)$r['c'];
        }
        if ($dxTotal > $dxSum) $diagnoses[] = ['label' => 'Other', 'full' => 'Other diagnoses', 'count' => $dxTotal - $dxSum];

        // Top drugs administered in range (nurse donut): nursing records + medication administrations.
        $drugWhere = " FROM (
                SELECT TRIM(nr.description) AS name, v.department_id
                FROM nursing_records nr LEFT JOIN visits v ON v.id = nr.visit_id
                WHERE nr.record_type IN ('medication','injection') AND nr.administered_at >= ? AND nr.administered_at < ? + INTERVAL 1 DAY
                UNION ALL
                SELECT COALESCE(i.name, 'Medication') AS name, v.department_id
                FROM medication_administrations ma
                LEFT JOIN visits v ON v.id = ma.visit_id
                LEFT JOIN pharmacy_prescription_items pi ON pi.id = ma.prescription_item_id
                LEFT JOIN items i ON i.id = pi.item_id
                WHERE ma.administered_at >= ? AND ma.administered_at < ? + INTERVAL 1 DAY
            ) x WHERE x.name <> '' AND (? = 0 OR x.department_id = ?)";
        $drq = $pdo->prepare("SELECT x.name AS label, COUNT(*) AS c" . $drugWhere . " GROUP BY x.name ORDER BY c DESC LIMIT 3");
        $drq->execute([$f, $t, $f, $t, $dept, $dept]);
        $drRows = $drq->fetchAll();
        $drTotalQ = $pdo->prepare("SELECT COUNT(*)" . $drugWhere);
        $drTotalQ->execute([$f, $t, $f, $t, $dept, $dept]);
        $drTotal = (int)$drTotalQ->fetchColumn();
        $drugs = [];
        $drSum = 0;
        foreach ($drRows as $r) {
            $drugs[] = ['label' => $shorten((string)$r['label']), 'full' => (string)$r['label'], 'count' => (int)$r['c']];
            $drSum += (int)$r['c'];
        }
        if ($drTotal > $drSum) $drugs[] = ['label' => 'Other', 'full' => 'Other drugs', 'count' => $drTotal - $drSum];

        // Escalations: emergency cases in range + currently admitted patients.
        $eq = $pdo->prepare("
            SELECT 'emergency' AS kind, e.patient_id, e.visit_id, e.triage_level, e.created_at AS at,
                   TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS name, p.patient_no, v.visit_no, '' AS ward
            FROM emergency_cases e
            JOIN patients p ON p.id = e.patient_id
            LEFT JOIN visits v ON v.id = e.visit_id
            WHERE e.created_at >= ? AND e.created_at < ? + INTERVAL 1 DAY AND (? = 0 OR v.department_id = ?)
            ORDER BY e.created_at DESC LIMIT 6
        ");
        $eq->execute([$f, $t, $dept, $dept]);
        $aq = $pdo->prepare("
            SELECT 'admitted' AS kind, b.patient_id, b.visit_id, '' AS triage_level, b.assigned_at AS at,
                   TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS name, p.patient_no, v.visit_no, COALESCE(w.name, '') AS ward
            FROM bed_assignments b
            JOIN patients p ON p.id = b.patient_id
            LEFT JOIN visits v ON v.id = b.visit_id
            LEFT JOIN wards w ON w.id = b.ward_id
            WHERE b.status = 'active' AND (? = 0 OR v.department_id = ?)
            ORDER BY b.assigned_at DESC LIMIT 6
        ");
        $aq->execute([$dept, $dept]);
        $escRows = array_merge($eq->fetchAll(), $aq->fetchAll());
        usort($escRows, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        $escRows = array_slice($escRows, 0, 8);
        $escalations = [];
        foreach ($escRows as $e) {
            $escalations[] = [
                'kind'       => (string)$e['kind'],
                'name'       => (string)$e['name'],
                'patient_no' => (string)$e['patient_no'],
                'visit_no'   => (string)($e['visit_no'] ?? ''),
                'time'       => !empty($e['at']) ? date('g:i A', strtotime($e['at'])) : '',
                'ward'       => (string)($e['ward'] ?? ''),
                'triage'     => (string)($e['triage_level'] ?? ''),
                'visit_id'   => (int)($e['visit_id'] ?? 0),
                'patient_id' => (int)($e['patient_id'] ?? 0),
            ];
        }

        success([
            'counts'          => $counts,
            'my_department'   => ['id' => $myDeptId, 'name' => $myDeptName],
            'departments'     => $departments,
            'patients'        => $patients,
            'first_time'      => $firstTimeRaw !== '' ? date('g:i A', strtotime($firstTimeRaw)) : '',
            'gender'          => $gender,
            'diagnoses'       => $diagnoses,
            'diagnoses_total' => $dxTotal,
            'drugs'           => $drugs,
            'drugs_total'     => $drTotal,
            'escalations'     => $escalations,
        ]);
    }

    // Consultation tabs: everything for one patient across visits (follow-ups included)
    if (in_array($action, ['patient_results', 'patient_meds', 'patient_invoicing', 'patient_visits', 'patient_tabs_sig', 'patient_nurse_links'], true)) {
        $pid = (int)($_GET['patient_id'] ?? 0);
        if (!$pid) error('patient_id required', 422);
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $nm = "COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username)";

        // Previous visits table: no billing fields. Doctors + departments come from every consultation on the visit.
        if ($action === 'patient_visits') {
            $q = $pdo->prepare("SELECT v.id AS visit_id, v.visit_no, v.visit_date, v.visit_type, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.phone,
                    COALESCE(ic.name, ic2.name) AS insurance,
                    (SELECT c.diagnosis FROM consultations c WHERE c.visit_id = v.id$ownConsult ORDER BY c.id DESC LIMIT 1) AS diagnosis,
                    (SELECT c.treatment_plan FROM consultations c WHERE c.visit_id = v.id$ownConsult ORDER BY c.id DESC LIMIT 1) AS doctor_notes,
                    (SELECT d.name FROM departments d WHERE d.id = v.department_id) AS department_name, v.doctor_name,
                    (SELECT COUNT(*) FROM pharmacy_prescription_items ppi JOIN pharmacy_prescriptions pp ON pp.id = ppi.prescription_id" . ($ownConsult ? ' LEFT JOIN consultations c ON c.id = pp.consultation_id' : '') . " WHERE pp.visit_id = v.id" . ($ownConsult ? " AND (COALESCE(c.department_id, v.department_id) = $myScope OR v.id IN (" . ds_given($pdo) . '))' : '') . ") AS med_count
                FROM visits v JOIN patients p ON p.id = v.patient_id
                LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id AND pi.patient_id = v.patient_id
                LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
                LEFT JOIN insurance_companies ic2 ON ic2.id = v.insurance_id AND pi.id IS NULL
                WHERE v.patient_id = ? AND v.id <> ? AND v.status <> 'cancelled' AND " . $dsOnly('v.id') . " ORDER BY v.visit_date DESC, v.id DESC LIMIT 200");
            $q->execute([$pid, (int)($_GET['visit_id'] ?? 0)]);
            $rows = $q->fetchAll();
            $dq = $pdo->prepare("SELECT DISTINCT COALESCE(NULLIF(c.doctor_name,''), CONCAT(u.first_name,' ',u.last_name)) AS doctor, d.name AS department
                FROM consultations c LEFT JOIN users u ON u.id = c.doctor_id LEFT JOIN departments d ON d.id = c.department_id WHERE c.visit_id = ?$ownConsult");
            foreach ($rows as &$r) {
                $dq->execute([$r['visit_id']]);
                $r['doctors'] = array_values(array_filter($dq->fetchAll(), fn($x) => trim((string)$x['doctor']) !== ''));
                if (!$r['doctors'] && trim((string)$r['doctor_name']) !== '') $r['doctors'] = [['doctor' => $r['doctor_name'], 'department' => $r['department_name']]];
            }
            unset($r);
            success($rows);
        }

        // Cheap change-detector the page polls instead of reloading every tab: 3 aggregate queries on indexed patient_id columns, one hash back.
        if ($action === 'patient_tabs_sig') {
            $one = function (string $sql) use ($pdo, $pid) { $q = $pdo->prepare($sql); $q->execute([$pid]); return implode('|', $q->fetch(PDO::FETCH_NUM)); };
            success(['sig' => md5(
                $one("SELECT COUNT(*), COALESCE(SUM(paid_amount),0), COALESCE(SUM(balance),0), MAX(updated_at), COALESCE(SUM(approved_at IS NOT NULL),0) FROM invoices WHERE patient_id = ? AND status <> 'cancelled'") . '#' .
                $one("SELECT COUNT(*), COALESCE(SUM(result IS NOT NULL),0), COALESCE(SUM(status='completed'),0), MAX(COALESCE(completed_at, ordered_at)) FROM medical_orders WHERE patient_id = ? AND order_type IN ('lab','radiology')") . '#' .
                $one("SELECT COUNT(*), COALESCE(SUM(pi.status='pending'),0), COALESCE(SUM(pi.status='dispensed'),0) FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id WHERE p.patient_id = ?")
            )]);
        }

        if ($action === 'patient_results') {
            $q = $pdo->prepare("SELECT mo.id, mo.visit_id, v.visit_no, mo.order_type, mo.description, mo.status, mo.result, mo.ordered_at, mo.completed_at, $nm AS ordered_by_name
                FROM medical_orders mo JOIN visits v ON v.id = mo.visit_id LEFT JOIN users u ON u.id = mo.ordered_by
                WHERE mo.patient_id = ? AND mo.order_type IN ('lab','radiology') AND mo.status <> 'cancelled'
                  AND (? = 0 OR $moDept = ?) AND " . $dsOnly('mo.visit_id') . " ORDER BY mo.ordered_at DESC LIMIT 300");
            $q->execute([$pid, $reqDept, $reqDept]);
            success($q->fetchAll());
        }

        // Procedures / prescriptions / samples a nurse recorded against a doctor for this patient
        if ($action === 'patient_nurse_links') {
            if (!function_exists('nurseLinksStillBilled')) {
                // A nurse's medicine/consumable note lists "Name dose xN, ..." and each item is billed as "Medication — Name" /
                // "Consumable — Name". Whatever was deleted from the bill since (by the nurse, the cashier or an approved
                // request) is no longer shown to the doctor; a note with nothing left disappears. "(not billed)" items and free
                // text that names no stock item stay as written.
                function nurseLinksStillBilled(PDO $pdo, int $pid, array $rows): array {
                    $b = $pdo->prepare("SELECT i.visit_id, ii.description, SUM(ii.quantity) AS qty FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                        WHERE i.patient_id = ? AND i.status <> 'cancelled' AND (ii.description LIKE 'Medication — %' OR ii.description LIKE 'Consumable — %')
                        GROUP BY i.visit_id, ii.description");
                    $b->execute([$pid]);
                    $billed = [];   // visit_id => [lower name => qty still unclaimed]
                    foreach ($b->fetchAll() as $r) {
                        $n = mb_strtolower(trim(preg_replace('/^(Medication|Consumable) — /u', '', $r['description'])));
                        $billed[(int)$r['visit_id']][$n] = ($billed[(int)$r['visit_id']][$n] ?? 0) + (float)$r['qty'];
                    }
                    $isItem = $pdo->prepare("SELECT 1 FROM items WHERE ? LIKE CONCAT(name, '%') LIMIT 1");
                    $out = [];
                    foreach (array_reverse($rows) as $r) {   // oldest first: earlier notes claim the billed quantities first
                        if (!in_array($r['kind'], ['prescription', 'consumable'], true) || !(int)$r['visit_id']) { $out[] = $r; continue; }
                        $have = &$billed[(int)$r['visit_id']];
                        if ($have === null) $have = [];
                        $keep = []; $notes = ''; $items = 0;
                        foreach (explode(', ', (string)$r['summary']) as $seg) {
                            if (!preg_match('/^(.*?) x(\d+)( \(not billed\))?( - .*)?$/su', $seg, $m)) { $keep[] = $seg; $items++; continue; }
                            if (!empty($m[4])) { $notes = $m[4]; $seg = substr($seg, 0, -strlen($m[4])); }
                            if (!empty($m[3])) { $keep[] = $seg; $items++; continue; }
                            $label = mb_strtolower(trim($m[1])); $hit = null;
                            foreach ($have as $name => $left) {
                                if ($left > 0 && ($label === $name || strpos($label, $name . ' ') === 0) && ($hit === null || strlen($name) > strlen($hit))) $hit = $name;
                            }
                            if ($hit !== null) { $have[$hit] -= (float)$m[2]; $keep[] = $seg; $items++; continue; }
                            $isItem->execute([trim($m[1])]);
                            if (!$isItem->fetchColumn()) { $keep[] = $seg; $items++; }   // free text, not a stock item: leave it
                        }
                        unset($have);
                        if (!$items) continue;   // everything in this note was deleted from the bill
                        $r['summary'] = implode(', ', $keep) . $notes;
                        $out[] = $r;
                    }
                    return array_reverse($out);
                }
            }
            try {
                $q = $pdo->prepare("SELECT l.id, l.visit_id, l.kind, l.summary, l.created_at, l.doctor_id, v.visit_no,
                        CONCAT(d.first_name,' ',d.last_name) AS doctor_name, CONCAT(n.first_name,' ',n.last_name) AS nurse_name
                    FROM nurse_doctor_links l
                    LEFT JOIN visits v ON v.id = l.visit_id
                    LEFT JOIN users d ON d.id = l.doctor_id
                    LEFT JOIN users n ON n.id = l.nurse_id
                    WHERE l.patient_id = ? AND (v.id IS NULL OR v.status <> 'cancelled') AND " . $dsOnly('l.visit_id') . " ORDER BY l.created_at DESC LIMIT 300");
                $q->execute([$pid]);
                $rows = $q->fetchAll();
            } catch (PDOException $e) { $rows = []; }   // table is created on the first nurse entry
            $rows = nurseLinksStillBilled($pdo, $pid, $rows);
            foreach ($rows as &$r) $r['mine'] = ((int)$r['doctor_id'] === $uid);
            success($rows);
        }

        if ($action === 'patient_meds') {
            $g = $pdo->prepare("SELECT x.* FROM (
                    SELECT nr.visit_id, nr.description AS medication, nr.dosage, nr.quantity, nr.administered_at AS given_at, $nm AS given_by
                      FROM nursing_records nr LEFT JOIN users u ON u.id = nr.administered_by
                     WHERE nr.patient_id = ? AND nr.record_type IN ('medication','injection')
                    UNION ALL
                    SELECT ma.visit_id, COALESCE(i.name,'Medication'), CONCAT_WS(' ', ma.dose_value, ma.dose_unit), NULL, ma.administered_at, $nm
                      FROM medication_administrations ma
                      LEFT JOIN pharmacy_prescription_items pi ON pi.id = ma.prescription_item_id LEFT JOIN items i ON i.id = pi.item_id
                      LEFT JOIN users u ON u.id = ma.administered_by
                     WHERE ma.patient_id = ?
                ) x WHERE " . $dsOnly('x.visit_id') . " ORDER BY x.given_at DESC LIMIT 300");
            $g->execute([$pid, $pid]);
            $h = $pdo->prepare("SELECT x.* FROM (
                    SELECT p.visit_id, p.created_at, COALESCE(i.name, pi.instructions, 'Medication') AS medication, pi.dosage, pi.frequency, pi.duration, pi.quantity
                      FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id
                     WHERE p.patient_id = ? AND pi.destination = 'external' AND pi.status <> 'cancelled'
                    UNION ALL
                    SELECT e.visit_id, e.created_at, ei.medication_name, ei.dosage, ei.frequency, ei.duration, ei.quantity
                      FROM external_prescription_items ei JOIN external_prescriptions e ON e.id = ei.prescription_id
                     WHERE e.patient_id = ? AND e.status = 'active'
                ) x WHERE " . $dsOnly('x.visit_id') . " ORDER BY x.created_at DESC LIMIT 300");
            $h->execute([$pid, $pid]);
            $pq = $pdo->prepare("SELECT COUNT(*) FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id
                WHERE p.patient_id = ? AND pi.status = 'pending' AND p.status IN ('active','dispensed_partial') AND " . $dsOnly('p.visit_id'));
            $pq->execute([$pid]);
            $takeHome = $h->fetchAll(); $rxNotes = [];
            // Typed take-home medication + note saved on each visit's consultation (section 12)
            $cq = $pdo->prepare("SELECT visit_id, COALESCE(updated_at, created_at) AS created_at, prescription, prescription_note FROM consultations WHERE patient_id = ? AND (prescription IS NOT NULL AND prescription <> '' OR prescription_note IS NOT NULL AND prescription_note <> '') AND " . $dsOnly('visit_id') . " ORDER BY id DESC LIMIT 300");
            $cq->execute([$pid]);
            foreach ($cq->fetchAll() as $c) {
                foreach ((json_decode((string)$c['prescription'], true) ?: []) as $r) {
                    if (!empty($r['medication'])) $takeHome[] = ['visit_id' => $c['visit_id'], 'created_at' => $c['created_at'], 'medication' => $r['medication'], 'dosage' => $r['dosage'] ?? '', 'frequency' => $r['frequency'] ?? '', 'duration' => $r['duration'] ?? '', 'quantity' => $r['quantity'] ?? ''];
                }
                if (trim((string)$c['prescription_note']) !== '') $rxNotes[] = ['visit_id' => $c['visit_id'], 'created_at' => $c['created_at'], 'note' => $c['prescription_note']];
            }
            usort($takeHome, fn($x, $y) => strcmp((string)$y['created_at'], (string)$x['created_at']));
            success(['given' => $g->fetchAll(), 'take_home' => $takeHome, 'rx_notes' => $rxNotes, 'pending' => (int)$pq->fetchColumn()]);
        }

        // patient_invoicing (OPD tab: visits never admitted; Hospitalization lives in hosp-invoicing.php): bills raised by the logged-in doctor (admin sees all). A follow-up is a visit with its own doctor_id, so it is covered.
        $rq = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug IN ('admin','administrator') LIMIT 1");
        $rq->execute([$uid]);
        $isAdm = (bool)$rq->fetchColumn();
        $mine = $isAdm ? '1=1' : "(i.visit_id = :cv OR i.created_by = :u1 OR v.doctor_id = :u2 OR EXISTS (SELECT 1 FROM invoice_items x WHERE x.invoice_id = i.id AND (x.ordered_by = :u3 OR x.added_by = :u4)))";
        $q = $pdo->prepare("SELECT i.id, i.invoice_no, i.visit_id, COALESCE(i.department_id, v.department_id) AS department_id, v.visit_no, v.visit_type, i.total, i.paid_amount, i.balance, i.payment_type, i.approved_at, i.created_at
            FROM invoices i JOIN visits v ON v.id = i.visit_id
            WHERE i.patient_id = :p AND i.status <> 'cancelled' AND $mine AND " . $dsOnly('i.visit_id') . " AND NOT EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = i.visit_id) AND (:d1 = 0 OR i.visit_id <> :cv3 OR COALESCE(i.department_id, v.department_id) = :d2) ORDER BY i.created_at DESC LIMIT 200");
        $params = [':p' => $pid, ':d1' => $reqDept, ':d2' => $reqDept, ':cv3' => (int)($_GET['visit_id'] ?? 0)];   // bills of the open visit: only this department's
        if (!$isAdm) $params += [':cv' => (int)($_GET['visit_id'] ?? 0), ':u1' => $uid, ':u2' => $uid, ':u3' => $uid, ':u4' => $uid];
        $q->execute($params);
        $rows = $q->fetchAll();
        $it = $pdo->prepare("SELECT description, category, quantity, total FROM invoice_items WHERE invoice_id = ?");
        foreach ($rows as &$r) {
            $bal = (float)$r['balance']; $paid = (float)$r['paid_amount'];
            $r['pay_status'] = $bal <= 0 ? ($paid == 0 && $r['payment_type'] === 'insurance' ? 'covered' : 'paid')
                : (empty($r['approved_at']) ? ($paid > 0 ? 'partial' : 'unpaid') : 'approved');
            $it->execute([$r['id']]);
            $r['items'] = $it->fetchAll();
            // status only: amounts never leave the server on this tab
            foreach (['total', 'paid_amount', 'balance'] as $k) unset($r[$k]);
            foreach ($r['items'] as &$li) unset($li['total']);
            unset($li);
        }
        unset($r);
        success($rows);
    }

    // Get prescriptions for a visit (emergency drug prescriptions)
    if ($action === 'prescriptions') {
        $vId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        if (!$vId) error('visit_id required', 422);
        $stmt = $pdo->prepare("
            SELECT pp.*,
                   COALESCE(CONCAT(d.first_name,' ',d.last_name), d.username) AS prescribed_by_name,
                   COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS created_by_name
            FROM pharmacy_prescriptions pp
            LEFT JOIN users d  ON d.id  = pp.doctor_id
            LEFT JOIN users cb ON cb.id = pp.created_by
            WHERE pp.visit_id = ? ORDER BY pp.created_at DESC");
        $stmt->execute([$vId]);
        $prescriptions = $stmt->fetchAll();
        foreach ($prescriptions as &$rx) {
            $iStmt = $pdo->prepare("SELECT pi.*, i.name AS item_name, i.item_code FROM pharmacy_prescription_items pi LEFT JOIN items i ON i.id = pi.item_id WHERE pi.prescription_id = ?");
            $iStmt->execute([$rx['id']]);
            $rx['items'] = $iStmt->fetchAll();
        }
        unset($rx);
        success($prescriptions);
    }

    // Get completed consultations for a department
    if ($action === 'completed_list') {
        $deptId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
        $date = $_GET['date'] ?? '';
        if ($myScope !== null) $deptId = $myScope;
        if (!$deptId) error('department_id required', 422);
        $where = ["c.department_id = ?", "c.status = 'completed'"];
        $params = [$deptId];
        if ($date) {
            $where[] = "c.created_at >= ? AND c.created_at < ? + INTERVAL 1 DAY";
            $params[] = $date;
            $params[] = $date;
        } else {
            // Default to today
            $where[] = "c.created_at >= CURDATE() AND c.created_at < CURDATE() + INTERVAL 1 DAY";
        }
        $ws = 'WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare("
            SELECT c.id, c.visit_id, c.patient_id, c.diagnosis, c.created_at, c.status,
                   CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no,
                   v.visit_no, v.payment_type, v.insurance_id,
                   COALESCE(ic.name, ic2.name) AS company_name,
                   COALESCE(ip.name, ip2.name) AS package_name,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, ip2.copayment_percentage) AS copayment_percentage
            FROM consultations c
            JOIN patients p ON p.id = c.patient_id
            JOIN visits v ON v.id = c.visit_id
            LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
            LEFT JOIN insurance_companies ic2 ON ic2.id = v.insurance_id AND pi.id IS NULL
            LEFT JOIN patient_insurance pi2 ON pi2.patient_id = v.patient_id AND pi2.is_primary = 1 AND pi.id IS NULL
            LEFT JOIN insurance_packages ip2 ON ip2.id = pi2.package_id AND pi.id IS NULL
            $ws
            ORDER BY c.created_at DESC
            LIMIT 50
        ");
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // Get referrals made by a specific doctor
    if ($action === 'my_referrals') {
        $doctorId = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
        if ($myScope !== null) $doctorId = (int)($_SESSION['user_id'] ?? 0);   // a doctor: their own referrals
        if (!$doctorId) error('doctor_id required', 422);
        $refQ = trim((string)($_GET['q'] ?? '')); // search: every referral of this doctor, any date (no search = newest 50)
        $stmt = $pdo->prepare("
            SELECT c.id, c.visit_id, c.patient_id, c.diagnosis, c.created_at, c.outcome,
                   c.referred_to_dept,
                   CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no,
                   v.visit_no, v.payment_type, v.insurance_id,
                   d.name AS referred_dept_name,
                   pq.status AS queue_status,
                   COALESCE(ic.name, ic2.name) AS company_name,
                   COALESCE(ip.name, ip2.name) AS package_name,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, ip2.copayment_percentage) AS copayment_percentage
            FROM consultations c
            JOIN patients p ON p.id = c.patient_id
            JOIN visits v ON v.id = c.visit_id
            LEFT JOIN departments d ON d.id = c.referred_to_dept
            LEFT JOIN patient_queue pq ON pq.visit_id = c.visit_id AND pq.department_id = c.referred_to_dept
            LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
            LEFT JOIN insurance_companies ic2 ON ic2.id = v.insurance_id AND pi.id IS NULL
            LEFT JOIN patient_insurance pi2 ON pi2.patient_id = v.patient_id AND pi2.is_primary = 1 AND pi.id IS NULL
            LEFT JOIN insurance_packages ip2 ON ip2.id = pi2.package_id AND pi.id IS NULL
            WHERE c.doctor_id = ? AND c.outcome = 'referred'" . ($refQ !== '' ? "
              AND (CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR p.patient_no LIKE ? OR p.phone LIKE ? OR v.visit_no LIKE ? OR d.name LIKE ? OR c.diagnosis LIKE ?)" : '') . "
            ORDER BY c.created_at DESC
            LIMIT " . ($refQ !== '' ? 300 : 50) . "
        ");
        $refLike = '%' . addcslashes($refQ, '%_\\') . '%';
        $stmt->execute($refQ !== '' ? array_merge([$doctorId], array_fill(0, 7, $refLike)) : [$doctorId]);
        success($stmt->fetchAll());
    }

    // Get consultation record for a visit
    if ($action === 'consultation') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        if (!$visitId) error('visit_id required', 422);
        $stmt = $pdo->prepare("
            SELECT c.*,
                   d.name AS department_name,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS created_by_name,
                   COALESCE(CONCAT(u1.first_name,' ',u1.last_name), u1.username) AS step1_by_name,
                   COALESCE(CONCAT(u3.first_name,' ',u3.last_name), u3.username) AS step3_by_name,
                   COALESCE(CONCAT(uc.first_name,' ',uc.last_name), uc.username) AS completed_by_name
            FROM consultations c
            LEFT JOIN departments d ON d.id = c.department_id
            LEFT JOIN users u  ON u.id  = c.created_by
            LEFT JOIN users u1 ON u1.id = c.step1_by
            LEFT JOIN users u3 ON u3.id = c.step3_by
            LEFT JOIN users uc ON uc.id = c.completed_by
            WHERE c.visit_id = ?" . ($histOwn ? $ownConsult : '') . "
            ORDER BY c.id DESC
        ");
        $stmt->execute([$visitId]);
        $results = $stmt->fetchAll();
        foreach ($results as &$r) $r += cg_consult_ownership($pdo, (int)$r['id']); // who wrote each field + entries added under it
        unset($r);
        success($results);
    }

    // Consultation timeline: every user who touched the file (audit)
    if ($action === 'events') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        if (!$visitId) error('visit_id required', 422);
        $stmt = $pdo->prepare("SELECT id, event, detail, user_id, user_name, is_handover, created_at FROM consultation_events WHERE visit_id = ? ORDER BY id ASC");
        $stmt->execute([$visitId]);
        success($stmt->fetchAll());
    }

    // Get lab results for a visit (from medical_orders)
    if ($action === 'lab_results') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        if (!$visitId) error('visit_id required', 422);
        $stmt = $pdo->prepare("
            SELECT mo.id, mo.description AS test_name, mo.order_type, mo.status, mo.result, mo.completed_at, mo.ordered_at, mo.ordered_by,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                   COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS completed_by_name
            FROM medical_orders mo
            LEFT JOIN users u ON u.id = mo.ordered_by
            LEFT JOIN users cb ON cb.id = mo.completed_by
            WHERE mo.visit_id = ? AND mo.order_type = 'lab' AND (? = 0 OR $moDept = ?)
            ORDER BY mo.id ASC
        ");
        $stmt->execute([$visitId, $reqDept, $reqDept]);
        success($stmt->fetchAll());
    }

    // Stock note for the prescribing picker (warning only)
    if ($action === 'stock_warning') {
        $itemId = (int)($_GET['item_id'] ?? 0);
        if (!$itemId) error('item_id required', 422);
        $nq = $pdo->prepare("SELECT name FROM items WHERE id=?"); $nq->execute([$itemId]);
        success(['warning' => stock_warning($pdo, $itemId, max(1, (float)($_GET['qty'] ?? 1)), (string)$nq->fetchColumn())]);
    }

    // Repeated-illness alert: how often this patient had this diagnosis inside the window (settings diag_recurrence_threshold / _window_days)
    if ($action === 'diagnosis_recurrence') {
        $pid = (int)($_GET['patient_id'] ?? 0);
        $diag = trim($_GET['diagnosis'] ?? '');
        if (!$pid || $diag === '') error('patient_id and diagnosis required', 422);
        success(recurrence_count($pdo, $pid, $diag, (int)($_GET['visit_id'] ?? 0)));
    }

    // Get imaging results for a visit or single order
    if ($action === 'imaging_results' || $action === 'imaging_result') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        $orderId = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
        if ($orderId) {
            $stmt = $pdo->prepare("
                SELECT mo.*,
                       COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                       COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS completed_by_name
                FROM medical_orders mo
                LEFT JOIN users u ON u.id = mo.ordered_by
                LEFT JOIN users cb ON cb.id = mo.completed_by
                WHERE mo.id = ?
            ");
            $stmt->execute([$orderId]);
            $row = $stmt->fetch();
            if ($row) success($row);
            else error('Order not found', 404);
        }
        if (!$visitId) error('visit_id required', 422);
        $stmt = $pdo->prepare("
            SELECT mo.id, mo.description AS imaging_name, mo.order_type, mo.status, mo.result, mo.details, mo.completed_at, mo.ordered_at,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                   COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS completed_by_name
            FROM medical_orders mo
            LEFT JOIN users u ON u.id = mo.ordered_by
            LEFT JOIN users cb ON cb.id = mo.completed_by
            WHERE mo.visit_id = ? AND mo.order_type = 'radiology' AND (? = 0 OR $moDept = ?)
            ORDER BY mo.id ASC
        ");
        $stmt->execute([$visitId, $reqDept, $reqDept]);
        success($stmt->fetchAll());
    }

    // Imaging worklist (imaging.php): every radiology order, filterable by status / date / text
    if ($action === 'imaging_worklist') {
        $where = ["mo.order_type = 'radiology'", "p.id IS NOT NULL AND (mo.visit_id IS NULL OR v.status <> 'cancelled')"]; $args = []; // deleted patient / cancelled or deleted visit: off the list
        $done = "(mo.status = 'completed' OR (mo.result IS NOT NULL AND mo.result <> ''))";
        $st = $_GET['status'] ?? 'waiting';
        if ($st === 'waiting') $where[] = "NOT $done";
        elseif ($st === 'reported') $where[] = $done;
        if (!empty($_GET['from'])) { $where[] = 'DATE(mo.ordered_at) >= ?'; $args[] = $_GET['from']; }
        if (!empty($_GET['to'])) { $where[] = 'DATE(mo.ordered_at) <= ?'; $args[] = $_GET['to']; }
        $q = trim($_GET['q'] ?? '');
        if ($q !== '') {
            $where[] = "(mo.description LIKE ? OR p.patient_no LIKE ? OR v.visit_no LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ?)";
            array_push($args, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $stmt = $pdo->prepare("
            SELECT mo.id, mo.visit_id, mo.patient_id, mo.description AS imaging_name, mo.details, mo.status, mo.result, mo.ordered_at, mo.completed_at,
                   p.first_name, p.last_name, p.patient_no, p.date_of_birth, p.gender, p.phone, v.visit_no,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS doctor_name,
                   (SELECT d.name FROM departments d WHERE d.id = $moDept) AS department_name,
                   $done AS is_reported
            FROM medical_orders mo
            LEFT JOIN patients p ON p.id = mo.patient_id
            LEFT JOIN visits v ON v.id = mo.visit_id
            LEFT JOIN users u ON u.id = mo.ordered_by
            WHERE " . implode(' AND ', $where) . "
            ORDER BY mo.ordered_at DESC LIMIT 5000");
        $stmt->execute($args);
        success($stmt->fetchAll());
    }

    // Get medical orders for a visit or single order
    if ($action === 'orders') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        $orderId = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
        if ($orderId) {
            $stmt = $pdo->prepare("SELECT mo.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name FROM medical_orders mo LEFT JOIN patients p ON p.id = mo.patient_id WHERE mo.id = ?");
            $stmt->execute([$orderId]);
            success($stmt->fetchAll());
        }
        if (!$visitId) error('visit_id required', 422);
        $stmt = $pdo->prepare("SELECT mo.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name FROM medical_orders mo LEFT JOIN patients p ON p.id = mo.patient_id WHERE mo.visit_id = ? ORDER BY mo.id DESC");
        $stmt->execute([$visitId]);
        success($stmt->fetchAll());
    }

    // Get all lab/radiology orders for lab.php
    if ($action === 'lab_orders') {
        $status = $_GET['status'] ?? '';
        $type = $_GET['type'] ?? 'lab';
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        $patientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
        $dateFrom = trim($_GET['date_from'] ?? '');
        $dateTo = trim($_GET['date_to'] ?? '');
        $search = trim($_GET['search'] ?? '');
        $limit = isset($_GET['limit']) ? min(1000, max(1, (int)$_GET['limit'])) : 500;

        $where = ["p.id IS NOT NULL AND (mo.visit_id IS NULL OR v.status <> 'cancelled')"];   // deleted patient / cancelled or deleted visit: off every lab list
        $params = [];
        if ($type && $type !== 'all') {
            $where[] = "mo.order_type = ?";
            $params[] = $type;
        } else {
            $where[] = "mo.order_type = 'lab'";
        }
        if ($status) { $where[] = "mo.status = ?"; $params[] = $status; }
        if ($visitId) { $where[] = "mo.visit_id = ?"; $params[] = $visitId; }
        if ($patientId) { $where[] = "mo.patient_id = ?"; $params[] = $patientId; }
        if ($dateFrom) {
            $where[] = "COALESCE(DATE(mo.ordered_at), v.visit_date) >= ?";
            $params[] = $dateFrom;
        }
        if ($dateTo) {
            $where[] = "COALESCE(DATE(mo.ordered_at), v.visit_date) <= ?";
            $params[] = $dateTo;
        }
        if ($search) {
            $cleanSearch = ltrim($search, '#');
            $like = "%$search%";
            $cleanLike = "%$cleanSearch%";
            $where[] = "(p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR CONCAT(p.last_name, ' ', p.first_name) LIKE ? OR p.patient_no LIKE ? OR mo.description LIKE ? OR mo.details LIKE ? OR v.visit_no LIKE ? OR mo.result LIKE ? OR ic.name LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR mo.id = ?)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $cleanLike;
            $params[] = $like;
            $params[] = $like;
            $params[] = $cleanLike;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = is_numeric($cleanSearch) ? (int)$cleanSearch : 0;
        }
        $ws = 'WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare("
            SELECT mo.*, 
                   CONCAT(p.first_name,' ',p.last_name) AS patient_name,
                   p.patient_no, p.gender, p.date_of_birth,
                   ic.name AS insurance_company,
                   v.visit_no, v.visit_date,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                   COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS completed_by_name,
                   " . payStatusSql('mo.visit_id', "ii.category IN ('lab','laboratory','radiology','imaging')
                       AND (ii.id = mo.invoice_item_id OR (mo.invoice_item_id IS NULL AND (ii.service_id = mo.service_id OR ii.description = mo.description OR ii.description LIKE CONCAT('% — ', mo.description, '%'))))") . "
            FROM medical_orders mo
            LEFT JOIN patients p ON p.id = mo.patient_id
            LEFT JOIN visits v ON v.id = mo.visit_id
            LEFT JOIN patient_insurance pi ON pi.id = (SELECT pi9.id FROM patient_insurance pi9 WHERE pi9.patient_id = p.id ORDER BY (pi9.id = v.insurance_id) DESC, (pi9.company_id = v.insurance_id) DESC, pi9.is_primary DESC, pi9.id DESC LIMIT 1)
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN users u ON u.id = mo.ordered_by
            LEFT JOIN users cb ON cb.id = mo.completed_by
            $ws
            ORDER BY mo.ordered_at DESC
            LIMIT $limit
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        // pay_block: an unpaid lab test waiting for its result cannot receive one (includes/lab_rules.php lab_unpaid_message)
        $inpat = [];
        foreach ($rows as &$r) {
            $r['pay_block'] = false;
            if (($r['order_type'] ?? '') !== 'lab' || in_array($r['status'], ['completed', 'cancelled', 'no_sample'], true) || !in_array($r['pay_status'] ?? null, ['unpaid', 'partial'], true)) continue;
            $vid = (int)$r['visit_id'];
            $r['pay_block'] = !($inpat[$vid] ??= ($vid && vr_inpatient($pdo, $vid)));
        }
        unset($r);
        success($rows);
    }

    // --- EMERGENCY CASES ---
    // ===== LAB CONSUMPTION ENDPOINTS =====
    // Get lab orders with mapped consumables and consumption status
    if ($action === 'lab_consumption_orders') {
        $statusFilter = $_GET['consumption_status'] ?? 'all'; // all, pending, consumed
        $dateFrom = $_GET['date_from'] ?? '';
        $dateTo   = $_GET['date_to']   ?? '';
        $search   = trim($_GET['search'] ?? '');
        $storeId  = (int)($_GET['store_id'] ?? 0) ?: lab_store_id($pdo); // default: Laboratory department store

        $where = ["mo.order_type IN ('lab','radiology')", "p.id IS NOT NULL AND (mo.visit_id IS NULL OR v.status <> 'cancelled')"];
        $params = [];

        if ($dateFrom) { $where[] = "(v.visit_date >= ? OR DATE(mo.ordered_at) >= ?)"; $params[] = $dateFrom; $params[] = $dateFrom; }
        if ($dateTo)   { $where[] = "(v.visit_date <= ? OR DATE(mo.ordered_at) <= ?)"; $params[] = $dateTo;   $params[] = $dateTo; }
        if ($search) {
            $like = "%$search%";
            $where[] = "(CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR p.patient_no LIKE ? OR mo.description LIKE ? OR v.visit_no LIKE ? OR CAST(mo.id AS CHAR) LIKE ?)";
            $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
        }

        $ws = 'WHERE ' . implode(' AND ', $where);

        $stmt = $pdo->prepare("
            SELECT mo.*,
                   CONCAT(p.first_name,' ',p.last_name) AS patient_name,
                   p.patient_no, p.gender, p.date_of_birth,
                   ic.name AS insurance_company,
                   v.visit_no, v.visit_date, v.status AS visit_status,
                   TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS ordered_by_name
            FROM medical_orders mo
            LEFT JOIN patients p ON p.id = mo.patient_id
            LEFT JOIN visits v ON v.id = mo.visit_id
            LEFT JOIN patient_insurance pi ON pi.id = (SELECT pi9.id FROM patient_insurance pi9 WHERE pi9.patient_id = p.id ORDER BY (pi9.id = v.insurance_id) DESC, (pi9.company_id = v.insurance_id) DESC, pi9.is_primary DESC, pi9.id DESC LIMIT 1)
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN users u ON u.id = mo.ordered_by
            $ws
            ORDER BY mo.ordered_at DESC, mo.id DESC
            LIMIT 300
        ");
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        // Load consumption records and mapped consumables for these orders
        $orderIds = array_map(function($o) { return (int)$o['id']; }, $orders);
        $consumptionsMap = [];
        if (!empty($orderIds)) {
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $cStmt = $pdo->prepare("
                SELECT lic.*, i.name AS item_name, i.item_code, iu.abbreviation AS uom_abbr,
                       s.name AS store_name,
                       TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS consumed_by_name
                FROM lab_item_consumption lic
                JOIN items i ON i.id = lic.item_id
                LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                LEFT JOIN stores s ON s.id = lic.store_id
                LEFT JOIN users u ON u.id = lic.consumed_by
                WHERE lic.order_id IN ($placeholders) AND lic.status = 'confirmed'
                ORDER BY lic.consumed_at ASC
            ");
            $cStmt->execute($orderIds);
            while ($row = $cStmt->fetch()) {
                $consumptionsMap[$row['order_id']][] = $row;
            }
        }

        // Cache service catalog item mappings
        $serviceMappings = [];
        $scAll = $pdo->query("
            SELECT sci.service_id, sci.item_id, sci.default_quantity, sci.notes,
                   sc.procedure_name, sc.speciality,
                   i.name AS item_name, i.item_code, ic.name AS category_name, iu.abbreviation AS uom_abbr,
                   COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND is_active = 1 AND quantity > 0), 0) AS total_stock,
                   COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND store_id = $storeId AND is_active = 1 AND quantity > 0), 0) AS store_stock
            FROM service_catalog_items sci
            JOIN service_catalog sc ON sc.id = sci.service_id
            JOIN items i ON i.id = sci.item_id
            LEFT JOIN item_categories ic ON ic.id = i.category_id
            LEFT JOIN item_uoms iu ON iu.id = i.uom_id
            ORDER BY sc.id, i.name
        ")->fetchAll();

        foreach ($scAll as $row) {
            $key = strtolower(trim($row['procedure_name']));
            $serviceMappings[$key][] = $row;
            $serviceMappings['sid_' . $row['service_id']][] = $row;
        }

        $resultOrders = [];
        foreach ($orders as $ord) {
            $consumedItems = $consumptionsMap[$ord['id']] ?? [];
            $isConsumed = !empty($consumedItems);

            // Find linked consumables by service_id or test description match
            $linkedConsumables = [];
            if (!empty($ord['service_id']) && !empty($serviceMappings['sid_' . $ord['service_id']])) {
                $linkedConsumables = $serviceMappings['sid_' . $ord['service_id']];
            } else {
                $testKey = strtolower(trim($ord['description'] ?? ''));
                $linkedConsumables = $serviceMappings[$testKey] ?? [];

                // If no exact match, try partial match
                if (empty($linkedConsumables)) {
                    foreach ($serviceMappings as $nameKey => $itemsList) {
                        if (strpos($nameKey, 'sid_') === 0) continue;
                        if (strpos($nameKey, $testKey) !== false || strpos($testKey, $nameKey) !== false) {
                            $linkedConsumables = $itemsList;
                            break;
                        }
                    }
                }
            }

            $ord['is_consumed'] = $isConsumed ? 1 : 0;
            $ord['consumed_items'] = $consumedItems;
            $ord['consumed_items_count'] = count($consumedItems);
            $ord['consumed_at'] = $isConsumed ? $consumedItems[0]['consumed_at'] : null;
            $ord['consumed_by_name'] = $isConsumed ? $consumedItems[0]['consumed_by_name'] : null;
            $ord['linked_consumables'] = $linkedConsumables;
            $ord['linked_consumables_count'] = count($linkedConsumables);

            // Filter by consumption status
            if ($statusFilter === 'pending' && $isConsumed) continue;
            if ($statusFilter === 'consumed' && !$isConsumed) continue;

            $resultOrders[] = $ord;
        }

        success($resultOrders);
    }

    // Get consumables details for a specific lab order or test
    if ($action === 'lab_order_consumables') {
        $orderId = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
        $serviceId = isset($_GET['service_id']) ? (int)$_GET['service_id'] : 0;
        $storeId = (int)($_GET['store_id'] ?? 0) ?: lab_store_id($pdo); // default: Laboratory department store
        $testName = trim($_GET['test_name'] ?? '');

        $order = null;
        if ($orderId > 0) {
            $oStmt = $pdo->prepare("
                SELECT mo.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no,
                       v.visit_no, v.visit_date
                FROM medical_orders mo
                LEFT JOIN patients p ON p.id = mo.patient_id
                LEFT JOIN visits v ON v.id = mo.visit_id
                WHERE mo.id = ?
            ");
            $oStmt->execute([$orderId]);
            $order = $oStmt->fetch();
            if ($order && !$testName) $testName = $order['description'];
        }

        // Find service catalog entry if not explicitly provided
        $service = null;
        if ($serviceId > 0) {
            $sStmt = $pdo->prepare("SELECT * FROM service_catalog WHERE id = ?");
            $sStmt->execute([$serviceId]);
            $service = $sStmt->fetch();
        } elseif ($testName) {
            $sStmt = $pdo->prepare("SELECT * FROM service_catalog WHERE procedure_name = ? OR procedure_name LIKE ? ORDER BY LENGTH(procedure_name) ASC LIMIT 1");
            $sStmt->execute([$testName, "%$testName%"]);
            $service = $sStmt->fetch();
            if ($service) $serviceId = (int)$service['id'];
        }

        // Get linked items from service_catalog_items
        $linkedItems = [];
        if ($serviceId > 0) {
            $liStmt = $pdo->prepare("
                SELECT sci.*, 
                       i.name AS item_name, i.item_code, i.generic_name, i.selling_price, i.unit_price,
                       ic.name AS category_name, iu.name AS uom_name, iu.abbreviation AS uom_abbr,
                       COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND is_active = 1 AND quantity > 0), 0) AS total_stock,
                       COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND store_id = ? AND is_active = 1 AND quantity > 0), 0) AS store_stock
                FROM service_catalog_items sci
                JOIN items i ON i.id = sci.item_id
                LEFT JOIN item_categories ic ON ic.id = i.category_id
                LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                WHERE sci.service_id = ?
                ORDER BY i.name ASC
            ");
            $liStmt->execute([$storeId, $serviceId]);
            $linkedItems = $liStmt->fetchAll();
        }

        // Check if already consumed for this order
        $consumedRecords = [];
        if ($orderId > 0) {
            $crStmt = $pdo->prepare("
                SELECT lic.*, i.name AS item_name, i.item_code, iu.abbreviation AS uom_abbr,
                       s.name AS store_name,
                       TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS consumed_by_name
                FROM lab_item_consumption lic
                JOIN items i ON i.id = lic.item_id
                LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                LEFT JOIN stores s ON s.id = lic.store_id
                LEFT JOIN users u ON u.id = lic.consumed_by
                WHERE lic.order_id = ? AND lic.status = 'confirmed'
                ORDER BY lic.consumed_at ASC
            ");
            $crStmt->execute([$orderId]);
            $consumedRecords = $crStmt->fetchAll();
        }

        success([
            'order' => $order,
            'service' => $service,
            'linked_items' => $linkedItems,
            'is_consumed' => !empty($consumedRecords),
            'consumed_records' => $consumedRecords,
            'store_id' => $storeId
        ]);
    }

    // Get consumption history log
    if ($action === 'lab_consumption_history') {
        $limit = min(200, max(1, (int)($_GET['limit'] ?? 50)));
        $stmt = $pdo->query("
            SELECT lic.*, 
                   i.name AS item_name, i.item_code, iu.abbreviation AS uom_abbr,
                   s.name AS store_name, s.code AS store_code,
                   mo.description AS test_name,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no,
                   v.visit_no,
                   TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS consumed_by_name
            FROM lab_item_consumption lic
            JOIN items i ON i.id = lic.item_id
            LEFT JOIN item_uoms iu ON iu.id = i.uom_id
            LEFT JOIN stores s ON s.id = lic.store_id
            LEFT JOIN medical_orders mo ON mo.id = lic.order_id
            LEFT JOIN patients p ON p.id = lic.patient_id
            LEFT JOIN visits v ON v.id = lic.visit_id
            LEFT JOIN users u ON u.id = lic.consumed_by
            ORDER BY lic.consumed_at DESC, lic.id DESC
            LIMIT $limit
        ");
        success($stmt->fetchAll());
    }

    // Stores the lab draws consumables from: the Laboratory department store first, then Microbiology
    if ($action === 'lab_stores') {
        $labId = lab_store_id($pdo);
        $stmt = $pdo->prepare("
            SELECT s.*,
                   (SELECT COUNT(*) FROM stock_batches sb WHERE sb.store_id = s.id AND sb.is_active = 1 AND sb.quantity > 0) AS active_batches_count
            FROM stores s
            WHERE s.is_active = 1 AND (s.id = ? OR s.code = 'DEPT-37')
            ORDER BY (s.id = ?) DESC, s.name ASC
        ");
        $stmt->execute([$labId, $labId]);
        success($stmt->fetchAll());
    }

    if ($action === 'emergency') {
        $status = $_GET['status'] ?? '';
        $subAction = $_GET['sub_action'] ?? '';
        
        // Get treatments for a case
        // Staff who can close a case; role is doctor/nurse when assigned (UI falls back to everyone if a role has nobody)
        if ($subAction === 'staff') {
            $stmt = $pdo->query("SELECT u.id, CONCAT(u.first_name,' ',u.last_name) AS name, MAX(CASE WHEN r.slug IN ('doctor','nurse') THEN r.slug END) AS role FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id WHERE u.is_active=1 GROUP BY u.id ORDER BY name");
            success(['staff' => $stmt->fetchAll(), 'me' => (int)($_SESSION['user_id'] ?? 0), 'admin' => isUserAdmin($pdo)]);
        }

        // ER cases with no patient file yet (unknown identity), to be completed at registration
        if ($subAction === 'unknown') {
            $stmt = $pdo->query("SELECT id, triage_level, chief_complaint, arrival_mode, consciousness, vitals_bp, status, created_at FROM emergency_cases WHERE patient_id IS NULL ORDER BY created_at DESC LIMIT 50");
            success($stmt->fetchAll());
        }

        // Patients with an open visit, for the New Admission patient picker (optional q filters name / patient no / visit no)
        if ($subAction === 'open_patients') {
            $q = trim((string)($_GET['q'] ?? '')); $like = '%' . addcslashes($q, '%_\\') . '%';
            $st = $pdo->prepare("SELECT p.id, p.patient_no, CONCAT(p.first_name,' ',p.last_name) AS name, v.id AS visit_id, v.visit_no FROM visits v JOIN patients p ON p.id=v.patient_id
                WHERE v.status IN ('open','in_progress') AND (? = '' OR CONCAT(p.first_name,' ',p.last_name) LIKE ? OR p.patient_no LIKE ? OR v.visit_no LIKE ?)
                ORDER BY v.id DESC LIMIT 50");
            $st->execute([$q, $like, $like, $like]);
            success($st->fetchAll());
        }

        if ($subAction === 'treatments') {
            $caseId = (int)($_GET['case_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT t.*, TRIM(CONCAT(u.first_name,' ',u.last_name)) AS by_name, inv.invoice_no FROM emergency_treatments t LEFT JOIN users u ON u.id=t.administered_by LEFT JOIN invoices inv ON inv.id=t.invoice_id WHERE t.case_id=? ORDER BY t.administered_at DESC, t.id DESC");
            $stmt->execute([$caseId]);
            $rows = $stmt->fetchAll();
            // who may edit / delete: the author only, while the visit is open (the PUT / DELETE re-check this)
            $cv = $pdo->prepare("SELECT visit_id FROM emergency_cases WHERE id = ?"); $cv->execute([$caseId]);
            $closed = cg_visit_closed($pdo, (int)$cv->fetchColumn());
            foreach ($rows as &$row) $row['can_change'] = !$closed && cg_uid() && (int)$row['administered_by'] === cg_uid();
            unset($row);
            success($rows);
        }
        
        $where = []; $params = [];
        if ($status === 'active') { $where[] = "e.status IN ('triage','treatment','observation') AND NOT EXISTS (SELECT 1 FROM visits cv WHERE cv.id = e.visit_id AND cv.closed_at IS NOT NULL)"; }
        // closed = discharged / transferred / deceased, or the visit was closed (Visit closure); admitted cases have their own tab
        else if ($status === 'closed') { $where[] = "(e.status IN ('discharged','transferred','deceased') OR (e.status <> 'admitted' AND EXISTS (SELECT 1 FROM visits cv WHERE cv.id = e.visit_id AND cv.closed_at IS NOT NULL)))"; }
        else if ($status) { $where[] = "e.status=?"; $params[] = $status; }
        $ws = $where ? 'WHERE '.implode(' AND ',$where) : '';
        // no status = full admission history, newest first; a status list keeps triage priority
        $order = $status === 'closed' ? 'ORDER BY COALESCE(e.discharged_at, e.created_at) DESC, e.id DESC LIMIT 200' : ($status ? "ORDER BY FIELD(e.triage_level,'red','orange','yellow','green','blue'), e.created_at DESC LIMIT 50" : 'ORDER BY e.admitted_at DESC, e.id DESC LIMIT 200');
        $stmt = $pdo->prepare("SELECT e.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no, (SELECT vv.visit_no FROM visits vv WHERE vv.id = e.visit_id) AS visit_no,
            CONCAT_WS(' / ', w.name, r.room_number, CONCAT('Bed ', b.bed_number)) AS bed_label,
            (SELECT GROUP_CONCAT(CONCAT(TRIM(CONCAT(u.first_name,' ',u.last_name)),' (',ct.role,')') SEPARATOR ', ') FROM emergency_care_team ct JOIN users u ON u.id=ct.user_id WHERE ct.case_id=e.id) AS team,
            (SELECT TRIM(CONCAT(u.first_name,' ',u.last_name)) FROM emergency_care_team ct JOIN users u ON u.id=ct.user_id WHERE ct.case_id=e.id AND ct.role='Doctor' LIMIT 1) AS doctor_name,
            (SELECT TRIM(CONCAT(u.first_name,' ',u.last_name)) FROM emergency_care_team ct JOIN users u ON u.id=ct.user_id WHERE ct.case_id=e.id AND ct.role='Nurse' LIMIT 1) AS nurse_name
            FROM emergency_cases e LEFT JOIN patients p ON p.id=e.patient_id LEFT JOIN wards w ON w.id=e.ward_id LEFT JOIN rooms r ON r.id=e.room_id LEFT JOIN beds b ON b.id=e.bed_id $ws $order");
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // --- SURGERIES ---
    if ($action === 'surgery') {
        $status = $_GET['status'] ?? '';
        $where = []; $params = [];
        if ($status) { $where[] = "s.status=?"; $params[] = $status; }
        $ws = $where ? 'WHERE '.implode(' AND ',$where) : '';
        $stmt = $pdo->prepare("SELECT s.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no, " . payStatusSql('s.visit_id', "ii.category = 'procedure' AND (ii.service_id = s.service_id OR ii.description = s.procedure_name)") . " FROM surgeries s LEFT JOIN patients p ON p.id=s.patient_id $ws ORDER BY s.scheduled_date DESC, s.scheduled_time DESC LIMIT 50");
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // --- DOSAGE: doctor's prescribed doses for a visit, and the nurse-deviation alerts waiting for a doctor ---
    if ($action === 'prescribed_dosage') {
        $q = $pdo->prepare("SELECT * FROM prescribed_dosage WHERE visit_id = ? ORDER BY active DESC, id DESC");
        $q->execute([(int)($_GET['visit_id'] ?? 0)]);
        success($q->fetchAll());
    }
    // Patients whose same diagnosis (ICD code when present) was treated threshold+ times in the window and who were not referred / justified since
    if ($action === 'repeat_visit_alerts') {
        consult_ensure_schema($pdo);
        $thr = recurrence_setting($pdo, 'diag_recurrence_threshold', 4);
        $win = recurrence_setting($pdo, 'diag_recurrence_window_days', 30);
        $q = $pdo->prepare("SELECT c.patient_id, CONCAT(p.first_name,' ',p.last_name) AS patient_name, COALESCE(NULLIF(TRIM(c.icd_code),''), TRIM(c.diagnosis)) AS diagnosis, COUNT(*) AS visits
            FROM consultations c JOIN patients p ON p.id = c.patient_id
            WHERE c.status = 'completed' AND c.completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND COALESCE(NULLIF(TRIM(c.icd_code),''), TRIM(c.diagnosis)) <> ''
              AND " . $dsOnly('c.visit_id') . "
              AND NOT EXISTS (SELECT 1 FROM consultations r WHERE r.patient_id = c.patient_id AND r.completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND r.referred_to_dept IS NOT NULL AND r.referred_to_dept <> '')
              AND NOT EXISTS (SELECT 1 FROM diagnosis_recurrence_flags f WHERE f.patient_id = c.patient_id AND f.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY))
            GROUP BY c.patient_id, diagnosis HAVING COUNT(*) >= ? ORDER BY visits DESC LIMIT 50");
        $q->execute([$win, $win, $win, $thr]);
        success($q->fetchAll());
    }
    if ($action === 'dosage_alerts') {
        $q = $pdo->query("SELECT a.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS nurse_name
            FROM dosage_alerts a JOIN patients p ON p.id = a.patient_id LEFT JOIN users u ON u.id = a.nurse_id
            WHERE a.acknowledged_at IS NULL AND " . $dsOnly('a.visit_id') . " ORDER BY a.id DESC LIMIT 50");
        success($q->fetchAll());
    }

    // --- NURSING RECORDS ---
    if ($action === 'nursing_records') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $dateFrom = $_GET['date_from'] ?? '';
        $dateTo = $_GET['date_to'] ?? '';
        
        $where = [];
        $params = [];
        if ($visitId) { $where[] = "nr.visit_id = ?"; $params[] = $visitId; }
        $nrQ = trim((string)($_GET['q'] ?? '')); // search: patient name / no / phone / visit no over ALL dates (the dates are ignored)
        if ($nrQ !== '') {
            $l = '%' . addcslashes($nrQ, '%_\\') . '%';
            $where[] = "(CONCAT(p.first_name,' ',p.last_name) LIKE ? OR CONCAT(p.last_name,' ',p.first_name) LIKE ? OR p.patient_no LIKE ? OR p.phone LIKE ? OR v.visit_no LIKE ?)";
            array_push($params, $l, $l, $l, $l, $l);
        } else {
            if ($dateFrom) { $where[] = "nr.created_at >= ?"; $params[] = $dateFrom; }
            if ($dateTo) { $where[] = "nr.created_at < DATE_ADD(?, INTERVAL 1 DAY)"; $params[] = $dateTo; }
        }
        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        
        $stmt = $pdo->prepare("SELECT nr.*, 
            CONCAT(p.first_name,' ',p.last_name) AS patient_name, 
            p.patient_no,
            v.visit_no,
            CONCAT(u.first_name,' ',u.last_name) AS nurse_name,
            CONCAT(u.first_name,' ',u.last_name) AS created_by_name,
            u.role AS entered_by_role,
            " . payStatusSql('nr.visit_id', "ii.invoice_id = nr.invoice_id") . "
            FROM nursing_records nr 
            LEFT JOIN patients p ON p.id=nr.patient_id 
            LEFT JOIN visits v ON v.id=nr.visit_id
            LEFT JOIN users u ON u.id=nr.administered_by
            $whereSQL
            ORDER BY nr.created_at DESC LIMIT ?");
        $params[] = $limit;
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        // who may edit / delete: the author only, while the visit is open (the PUT / DELETE re-check this)
        $uid = cg_uid();
        $closedV = [];
        foreach ($rows as &$row) {
            $v = (int)($row['visit_id'] ?? 0);
            if (!array_key_exists($v, $closedV)) $closedV[$v] = cg_visit_closed($pdo, $v);
            $row['can_change'] = $uid && (int)$row['administered_by'] === $uid && !$closedV[$v];
        }
        unset($row);
        success($rows);
    }

    // Dashboard cards + medicines / procedures charts for the new doctor / nurse / admin layout. dept 0 = all departments.
    if ($action === 'dashboard_overview') {
        $f = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-d');
        $t = preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
        $dept = $myScope !== null ? ($myScope ?: -1) : max(0, (int)($_GET['department_id'] ?? 0));
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $isAdm = isUserAdmin($pdo);
        $n = function (string $sql, array $p) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($p); $v = $q->fetchColumn(); return $v === null ? 0 : $v + 0; };
        $vd = $dept ? ' AND v.department_id = ' . $dept : '';
        $vw = "v.visit_date BETWEEN ? AND ? AND v.status <> 'cancelled'$vd";
        $notClosed = $n("SELECT COUNT(*) FROM visits v WHERE v.visit_date BETWEEN ? AND ? AND v.status NOT IN ('completed','cancelled')$vd", [$f, $t]);
        $totalVisits = $n("SELECT COUNT(*) FROM visits v WHERE $vw", [$f, $t]);
        $cards = ['total_visits' => $totalVisits, 'unclosed' => $notClosed];
        $cards['to_emergency'] = $n("SELECT COUNT(*) FROM emergency_cases e " . ($dept ? "JOIN visits v ON v.id = e.visit_id AND v.department_id = $dept " : '') . "WHERE DATE(e.created_at) BETWEEN ? AND ?", [$f, $t]);
        $cards['to_hospital'] = $n("SELECT COUNT(*) FROM admission_requests ar " . ($dept ? "JOIN visits v ON v.id = ar.visit_id AND v.department_id = $dept " : '') . "WHERE DATE(ar.created_at) BETWEEN ? AND ?", [$f, $t]);
        $cards['my_visits'] = $n("SELECT COUNT(DISTINCT c.visit_id) FROM consultations c JOIN visits v ON v.id = c.visit_id WHERE c.doctor_id = ? AND $vw", array_merge([$uid], [$f, $t]));
        $cards['in_queue'] = $n("SELECT COUNT(*) FROM visits v WHERE $vw AND (v.consultation_status IN ('waiting','in_consultation') OR (v.consultation_status IS NULL AND v.status NOT IN ('completed','cancelled')))", [$f, $t]);
        $cards['completed'] = $n("SELECT COUNT(*) FROM visits v WHERE $vw AND v.status = 'completed'", [$f, $t]);
        $cards['in_consultation'] = $n("SELECT COUNT(*) FROM visits v WHERE $vw AND v.consultation_status = 'in_consultation' AND v.status = 'in_progress'", [$f, $t]);
        if ($isAdm) {
            $inv = "FROM invoices i LEFT JOIN visits v ON v.id = i.visit_id WHERE i.status <> 'cancelled' AND i.created_at >= ? AND i.created_at < DATE_ADD(?, INTERVAL 1 DAY)$vd";
            $cards['revenue'] = $n("SELECT COALESCE(SUM(i.total),0) $inv", [$f, $t]);
            // Patient's share of an insured invoice = paid + still owed (whatever the package %); it moves from the insurance card to the private card
            $ps = "LEAST(i.total, GREATEST(0, i.paid_amount + i.balance))";
            $cards['revenue_private'] = $n("SELECT COALESCE(SUM(CASE WHEN i.payment_type = 'self_pay' THEN i.total WHEN i.payment_type IN ('insurance','mixed') THEN $ps ELSE 0 END),0) $inv", [$f, $t]);
            $cards['revenue_insurance'] = $n("SELECT COALESCE(SUM(i.total - $ps),0) $inv AND i.payment_type IN ('insurance','mixed')", [$f, $t]);
            $cards['emergency_total'] = $cards['to_emergency'];
            $cards['observation_total'] = $n("SELECT COUNT(*) FROM emergency_cases e " . ($dept ? "JOIN visits v ON v.id = e.visit_id AND v.department_id = $dept " : '') . "WHERE e.status = 'observation' AND DATE(e.created_at) BETWEEN ? AND ?", [$f, $t]);
            $cards['lab_pending'] = $n("SELECT COUNT(*) FROM medical_orders mo " . ($dept ? "JOIN visits v ON v.id = mo.visit_id AND v.department_id = $dept " : '') . "WHERE mo.order_type = 'lab' AND mo.status IN ('ordered','in_progress') AND DATE(mo.ordered_at) BETWEEN ? AND ?", [$f, $t]);
            $cards['unpaid'] = $n("SELECT COALESCE(SUM(i.balance),0) $inv AND i.status IN ('issued','partial')", [$f, $t]);
        }
        // Medicines prescribed and procedures done in the range (this department; doctors' own prescriptions are in the table below)
        $top = function (string $sql, array $p) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($p); return array_map(fn($r) => ['label' => $r['label'], 'full' => $r['label'], 'count' => (int)$r['c']], $q->fetchAll()); };
        $meds = $top("SELECT COALESCE(i.name, pi.instructions, 'Medication') label, COUNT(*) c FROM pharmacy_prescription_items pi
            JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id JOIN visits v ON v.id = p.visit_id LEFT JOIN items i ON i.id = pi.item_id
            WHERE $vw GROUP BY label ORDER BY c DESC LIMIT 8", [$f, $t]);
        $procs = $top("SELECT ii.description label, COUNT(*) c FROM invoice_items ii JOIN invoices inv ON inv.id = ii.invoice_id JOIN visits v ON v.id = inv.visit_id
            WHERE ii.category = 'procedure' AND inv.status <> 'cancelled' AND $vw GROUP BY ii.description ORDER BY c DESC LIMIT 8", [$f, $t]);
        success(['cards' => $cards, 'meds' => $meds, 'procedures' => $procs]);
    }

    // --- VISIT ORDERS SUMMARY (Active items added for current visit) ---
    if ($action === 'visit_orders_summary') {
        $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
        if (!$visitId) error('visit_id required', 422);

        $vStmt = $pdo->prepare("
            SELECT v.id, v.visit_no, v.status, v.patient_id, v.payment_type, v.insurance_id,
                   COALESCE(ic.name, ic2.name) AS company_name,
                   COALESCE(ip.name, ip2.name) AS package_name,
                   COALESCE(" . rateSql('v.id', 'v.insurance_id', 'v.patient_id') . ", ip.copayment_percentage, ip2.copayment_percentage) AS copayment_percentage
            FROM visits v
            LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id
            LEFT JOIN insurance_companies ic ON ic.id = pi.company_id
            LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
            LEFT JOIN insurance_companies ic2 ON ic2.id = v.insurance_id AND pi.id IS NULL
            LEFT JOIN patient_insurance pi2 ON pi2.patient_id = v.patient_id AND pi2.is_primary = 1 AND pi.id IS NULL
            LEFT JOIN insurance_packages ip2 ON ip2.id = pi2.package_id AND pi.id IS NULL
            WHERE v.id = ?
        ");
        $vStmt->execute([$visitId]);
        $visit = $vStmt->fetch();
        if (!$visit) error('Visit not found', 404);

        $isCompleted = ($visit['status'] === 'completed');

        // 1. Pharmacy / Prescriptions
        $rxStmt = $pdo->prepare("
            SELECT pi.id AS item_id, pi.prescription_id, pi.item_id AS inventory_item_id,
                   pi.dosage, pi.frequency, pi.duration, pi.quantity, pi.instructions, pi.status AS item_status,
                   p.prescription_no, p.created_at, p.status AS prescription_status, COALESCE(p.created_by, p.doctor_id) AS author_id,
                   (SELECT COALESCE(CONCAT(pu.first_name,' ',pu.last_name), pu.username) FROM users pu WHERE pu.id = p.doctor_id) AS prescribed_by_name,
                   COALESCE(i.name, pi.instructions, 'Medication') AS medication_name, i.name AS item_name
            FROM pharmacy_prescription_items pi
            JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id
            LEFT JOIN items i ON i.id = pi.item_id
            LEFT JOIN consultations pc ON pc.id = p.consultation_id
            WHERE p.visit_id = ? AND (? = 0 OR COALESCE(pc.department_id, (SELECT v9.department_id FROM visits v9 WHERE v9.id = p.visit_id)) = ?)
            ORDER BY pi.id DESC
        ");
        $rxStmt->execute([$visitId, $reqDept, $reqDept]);
        $pharmacyItems = $rxStmt->fetchAll();
        // Each item with the exact line it was billed on: the same medicine may be ordered more than once on a visit
        $rxInv = $pdo->prepare("SELECT status, balance FROM invoices WHERE id = ?");
        foreach ($pharmacyItems as &$px) {
            $ln = rx_item_invoice_line($pdo, ['id' => $px['item_id'], 'item_id' => $px['inventory_item_id'], 'instructions' => $px['instructions'],
                'item_name' => $px['item_name'], 'quantity' => $px['quantity'], 'rx_created_at' => $px['created_at']], $visitId);
            $iv = null;
            if ($ln) { $rxInv->execute([(int)$ln['invoice_id']]); $iv = $rxInv->fetch(); }
            $px += ['invoice_item_id' => $ln['id'] ?? null, 'invoice_id' => $ln['invoice_id'] ?? null, 'unit_price' => $ln['unit_price'] ?? null,
                'invoice_total' => $ln['total'] ?? null, 'invoice_status' => $iv['status'] ?? null, 'invoice_balance' => $iv['balance'] ?? null];
        }
        unset($px);

        // 2. Lab Orders
        ensureOrderInvoiceLink($pdo); // the column may not exist yet
        $labStmt = $pdo->prepare("
            SELECT mo.id AS order_id, mo.description AS test_name, mo.details, mo.status, mo.ordered_at, mo.ordered_by AS author_id,
                   COALESCE(CONCAT(lu.first_name,' ',lu.last_name), lu.username) AS ordered_by_name,
                   ii.id AS invoice_item_id, ii.invoice_id, ii.unit_price, ii.total AS invoice_total, inv.status AS invoice_status, inv.balance AS invoice_balance
            FROM medical_orders mo
            LEFT JOIN users lu ON lu.id = mo.ordered_by
            LEFT JOIN invoice_items ii ON ii.id = COALESCE(mo.invoice_item_id, (
                SELECT MAX(ii2.id) FROM invoice_items ii2 JOIN invoices i2 ON i2.id = ii2.invoice_id
                WHERE i2.visit_id = mo.visit_id AND ii2.category = 'lab' AND ii2.description LIKE CONCAT('%', mo.description, '%')))
            LEFT JOIN invoices inv ON inv.id = ii.invoice_id
            WHERE mo.visit_id = ? AND mo.order_type = 'lab' AND (? = 0 OR $moDept = ?)
            ORDER BY mo.id DESC
        ");
        $labStmt->execute([$visitId, $reqDept, $reqDept]);
        $labItems = $labStmt->fetchAll();

        // 3. Procedures
        $procStmt = $pdo->prepare("
            SELECT ii.id AS invoice_item_id, ii.invoice_id, ii.service_id, ii.description AS procedure_name,
                   ii.quantity, ii.unit_price, ii.total, ii.added_at, inv.invoice_no, inv.status AS invoice_status, inv.balance AS invoice_balance,
                   COALESCE(ii.ordered_by, ii.added_by, inv.created_by) AS author_id
            FROM invoice_items ii
            JOIN invoices inv ON inv.id = ii.invoice_id
            WHERE inv.visit_id = ? AND ii.category = 'procedure' AND (? = 0 OR $invDept = ?)
            ORDER BY ii.id DESC
        ");
        $procStmt->execute([$visitId, $reqDept, $reqDept]);
        $procItems = $procStmt->fetchAll();

        // 4. Imaging / Radiology
        $imgStmt = $pdo->prepare("
            SELECT mo.id AS order_id, $moDept AS dept_id, mo.description AS imaging_name, mo.details, mo.status, mo.ordered_at,
                   mo.result, mo.completed_at, mo.completed_by,
                   COALESCE(CONCAT(cb.first_name,' ',cb.last_name), cb.username) AS completed_by_name,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username) AS ordered_by_name,
                   ii.id AS invoice_item_id, ii.invoice_id, ii.unit_price, ii.total AS invoice_total, ii.invoice_status, ii.invoice_balance,
                   IF(ii.id IS NULL, mo.ordered_by, ii.author_id) AS author_id
            FROM medical_orders mo
            LEFT JOIN users u ON u.id = mo.ordered_by
            LEFT JOIN users cb ON cb.id = mo.completed_by
            LEFT JOIN (
                SELECT ii2.id, ii2.invoice_id, ii2.unit_price, ii2.total, ii2.description, inv.status AS invoice_status, inv.balance AS invoice_balance,
                       COALESCE(ii2.ordered_by, ii2.added_by, inv.created_by) AS author_id
                FROM invoice_items ii2
                JOIN invoices inv ON inv.id = ii2.invoice_id
                WHERE inv.visit_id = ? AND ii2.category = 'radiology'
            ) ii ON (ii.description LIKE CONCAT('%', mo.description, '%'))
            WHERE mo.visit_id = ? AND mo.order_type = 'radiology'
            ORDER BY mo.id DESC
        ");
        $imgStmt->execute([$visitId, $visitId]);
        $imgItems = $imgStmt->fetchAll();

        $imgInvStmt = $pdo->prepare("
            SELECT NULL AS order_id, $invDept AS dept_id, ii.description AS imaging_name, '' AS details, 'ordered' AS status,
                   NULL AS result, NULL AS completed_at, NULL AS completed_by,
                   NULL AS completed_by_name, NULL AS ordered_by_name,
                   ii.added_at AS ordered_at, ii.id AS invoice_item_id, ii.invoice_id, ii.unit_price, ii.total AS invoice_total, inv.status AS invoice_status, inv.balance AS invoice_balance,
                   COALESCE(ii.ordered_by, ii.added_by, inv.created_by) AS author_id
            FROM invoice_items ii
            JOIN invoices inv ON inv.id = ii.invoice_id
            WHERE inv.visit_id = ? AND ii.category = 'radiology'
            ORDER BY ii.id DESC
        ");
        $imgInvStmt->execute([$visitId]);
        $imgInvItems = $imgInvStmt->fetchAll();

        $seenInvIds = array_filter(array_column($imgItems, 'invoice_item_id'));
        $seenDescriptions = array_map(function($n){ return strtolower(trim($n)); }, array_column($imgItems, 'imaging_name'));
        foreach ($imgInvItems as $ii) {
            $descKey = strtolower(trim($ii['imaging_name']));
            if (!in_array($ii['invoice_item_id'], $seenInvIds) && !in_array($descKey, $seenDescriptions)) {
                // Ensure a medical_orders row exists for this invoice item
                try {
                    $insMo = $pdo->prepare("INSERT INTO medical_orders (visit_id, patient_id, order_type, description, details, status, ordered_at, department_id) VALUES (?, ?, 'radiology', ?, '', 'ordered', ?, ?)");
                    $insMo->execute([$visitId, $visit['patient_id'], $ii['imaging_name'], $ii['ordered_at'] ?: date('Y-m-d H:i:s'), $ii['dept_id'] ?: null]);
                    $ii['order_id'] = (int)$pdo->lastInsertId();
                } catch (Exception $e) {}
                $imgItems[] = $ii;
            }
        }

        if ($reqDept) $imgItems = array_values(array_filter($imgItems, fn($r) => (int)$r['dept_id'] === $reqDept));

        // 5. All billed lines with their invoice's payment state (read-only view, e.g. nurse portal)
        $biStmt = $pdo->prepare("
            SELECT ii.description, ii.category, ii.quantity, ii.unit_price, ii.total,
                   inv.invoice_no, inv.status AS invoice_status, inv.balance, ii.added_at,
                   COALESCE(CONCAT(ab.first_name,' ',ab.last_name), ab.username) AS added_by_name
            FROM invoice_items ii
            JOIN invoices inv ON inv.id = ii.invoice_id
            LEFT JOIN users ab ON ab.id = COALESCE(ii.added_by, inv.created_by)
            WHERE inv.visit_id = ? AND inv.status <> 'cancelled' AND (? = 0 OR $invDept = ?)
            ORDER BY ii.id DESC
        ");
        $biStmt->execute([$visitId, $reqDept, $reqDept]);
        $billedItems = $biStmt->fetchAll();

        success([
            'visit' => $visit,
            'is_completed' => $isCompleted,
            'pharmacy' => $pharmacyItems,
            'labs' => $labItems,
            'procedures' => $procItems,
            'imaging' => $imgItems,
            'billed_items' => $billedItems
        ]);
    }

    // Patient full history (past consultations)
    if ($action === 'history') {
        $pid = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
        if (!$pid) error('patient_id required', 422);
        $stmt = $pdo->prepare("
            SELECT c.id, c.visit_id, c.created_at, c.diagnosis, c.treatment_plan, c.notes, c.outcome, c.status,
                   d.name AS department_name, c.doctor_name,
                   v.visit_no, v.visit_date
            FROM consultations c
            JOIN visits v ON v.id=c.visit_id
            LEFT JOIN departments d ON d.id=c.department_id
            WHERE c.patient_id=? AND c.status='completed' AND " . $dsOnly('c.visit_id') . "$ownConsult
            ORDER BY c.created_at DESC LIMIT 20
        ");
        $stmt->execute([$pid]);
        $hist = $stmt->fetchAll();
        foreach ($hist as &$h) $h += cg_consult_ownership($pdo, (int)$h['id']); // entries other doctors added
        unset($h);
        success($hist);
    }

    // Single consultation with orders
    if ($id) {
        $stmt = $pdo->prepare("SELECT c.*, d.name AS dept_name FROM consultations c LEFT JOIN departments d ON d.id=c.department_id WHERE c.id=?");
        $stmt->execute([$id]);
        $c = $stmt->fetch();
        if (!$c) error('Consultation not found', 404);
        if (!ds_can_open($pdo, (int)$c['visit_id'], true)) error('This patient belongs to another department.', 403);
        $oStmt = $pdo->prepare("SELECT * FROM medical_orders WHERE consultation_id=? ORDER BY ordered_at DESC");
        $oStmt->execute([$id]);
        $c['orders'] = $oStmt->fetchAll();
        success($c);
    }

    // By visit_id
    $visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
    $deptId  = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
    if ($visitId) {
        $where = 'WHERE c.visit_id=?'; $params = [$visitId];
        if ($deptId) { $where .= ' AND c.department_id=?'; $params[] = $deptId; }
        $stmt = $pdo->prepare("
            SELECT c.*, d.name AS dept_name,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), u.username)   AS created_by_name,
                   COALESCE(CONCAT(u1.first_name,' ',u1.last_name), u1.username) AS step1_by_name,
                   COALESCE(CONCAT(u3.first_name,' ',u3.last_name), u3.username) AS step3_by_name,
                   COALESCE(CONCAT(uc.first_name,' ',uc.last_name), uc.username) AS completed_by_name
            FROM consultations c
            LEFT JOIN departments d  ON d.id  = c.department_id
            LEFT JOIN users u  ON u.id  = c.created_by
            LEFT JOIN users u1 ON u1.id = c.step1_by
            LEFT JOIN users u3 ON u3.id = c.step3_by
            LEFT JOIN users uc ON uc.id = c.completed_by
            $where ORDER BY c.created_at DESC" . (isset($_GET['all']) ? '' : ' LIMIT 1') . "
        ");
        $stmt->execute($params);
        // all=1: one row per department consultation of the visit (Previous Visits shows each as its own consultation)
        if (isset($_GET['all'])) {
            $all = $stmt->fetchAll();
            foreach ($all as &$row) $row += cg_consult_ownership($pdo, (int)$row['id']); // added entries are part of the record
            unset($row);
            success($all);
        }
        $c = $stmt->fetch();
        if ($c) {
            $oStmt = $pdo->prepare("SELECT * FROM medical_orders WHERE consultation_id=? ORDER BY ordered_at");
            $oStmt->execute([$c['id']]);
            $c['orders'] = $oStmt->fetchAll();
            // Who wrote each field, the entries others added under it, and whether the visit is closed (read-only screen)
            $c += cg_consult_ownership($pdo, (int)$c['id']);
            $c['visit_closed'] = cg_visit_closed($pdo, $visitId);
            $c['me'] = cg_uid();
        }
        success($c ?: null);
    }

    error('Missing parameters', 422);
}

// POST — save lab result
// POST — emergency case or treatment
// POST — confirm lab item consumption (deduct quantity from stock)
if ($method === 'POST' && $action === 'confirm_lab_consumption') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $orderId = !empty($input['order_id']) ? (int)$input['order_id'] : null;
    $visitId = !empty($input['visit_id']) ? (int)$input['visit_id'] : null;
    $patientId = !empty($input['patient_id']) ? (int)$input['patient_id'] : null;
    $serviceId = !empty($input['service_id']) ? (int)$input['service_id'] : null;
    $storeId = (int)($input['store_id'] ?? 0) ?: lab_store_id($pdo);
    $items = $input['items'] ?? [];
    $notes = trim($input['notes'] ?? '');
    $userId = $_SESSION['user_id'] ?? null;

    if (empty($items) || !is_array($items)) {
        error('At least one item is required for consumption', 422);
    }

    if ($orderId && (!$patientId || !$visitId)) {
        $ordStmt = $pdo->prepare("SELECT patient_id, visit_id, description FROM medical_orders WHERE id = ?");
        $ordStmt->execute([$orderId]);
        if ($oRow = $ordStmt->fetch()) {
            if (!$patientId) $patientId = (int)$oRow['patient_id'];
            if (!$visitId) $visitId = (int)$oRow['visit_id'];
        }
    }

    $pdo->beginTransaction();
    try {
        $deductedItems = lab_consume_items($pdo, $items, $orderId, $visitId, $patientId, $serviceId, $storeId, $notes, $userId);

        $pdo->commit();
        success([
            'order_id' => $orderId,
            'deducted_items' => $deductedItems,
            'count' => count($deductedItems)
        ], 'Stock quantity deducted and consumption confirmed successfully');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to deduct stock: ' . $e->getMessage(), 500);
    }
}

// POST — reverse lab item consumption
if ($method === 'POST' && $action === 'reverse_lab_consumption') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $consumptionId = (int)($input['consumption_id'] ?? 0);
    $reason = trim($input['reason'] ?? 'Lab consumption reversal');
    $userId = $_SESSION['user_id'] ?? null;

    if (!$consumptionId) error('consumption_id required', 422);

    $stmt = $pdo->prepare("SELECT * FROM lab_item_consumption WHERE id = ?");
    $stmt->execute([$consumptionId]);
    $lic = $stmt->fetch();
    if (!$lic) error('Consumption record not found', 404);
    if ($lic['status'] === 'reversed') error('Consumption record already reversed', 400);

    $pdo->beginTransaction();
    try {
        // Restore stock to stock_batches
        if (!empty($lic['batch_id'])) {
            $pdo->prepare("UPDATE stock_batches SET quantity = quantity + ? WHERE id = ?")
                ->execute([(float)$lic['quantity'], (int)$lic['batch_id']]);
        } else {
            $pdo->prepare("UPDATE stock_batches SET quantity = quantity + ? WHERE item_id = ? AND store_id = ? ORDER BY id DESC LIMIT 1")
                ->execute([(float)$lic['quantity'], (int)$lic['item_id'], (int)$lic['store_id']]);
        }

        // Record reversing stock movement
        $pdo->prepare("
            INSERT INTO stock_movements (item_id, batch_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
            VALUES (?, ?, ?, 'adjustment', ?, ?, 'lab_consumption_reversal', ?, ?, ?, NOW())
        ")->execute([(int)$lic['item_id'], $lic['batch_id'] ?: null, (int)$lic['store_id'], (float)$lic['quantity'], (float)$lic['unit_cost'], $consumptionId, "Reversal: $reason", $userId]);

        // Mark as reversed
        $pdo->prepare("UPDATE lab_item_consumption SET status = 'reversed', notes = CONCAT(COALESCE(notes,''), ' [REVERSED: ', ?, ']') WHERE id = ?")
            ->execute([$reason, $consumptionId]);

        $pdo->commit();
        success(null, 'Consumption reversed and stock restored successfully');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to reverse consumption: ' . $e->getMessage(), 500);
    }
}

// POST — update prescription item quantity (syncs prescription, invoice item, invoice totals, and journal entries)
if ($method === 'POST' && ($action === 'update_rx_item_quantity' || $action === 'update_prescription_quantity' || $action === 'update_prescription_item_qty')) {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $itemId = (int)($input['prescription_item_id'] ?? $input['item_id'] ?? $_GET['id'] ?? 0);
    $newQty = (int)($input['quantity'] ?? $_GET['quantity'] ?? 0);

    if (!$itemId || $newQty < 1) {
        error('Valid prescription item ID and quantity (minimum 1) are required.', 422);
    }

    // 1. Fetch prescription item details
    $piStmt = $pdo->prepare("
        SELECT ppi.*, pp.visit_id, pp.patient_id, pp.prescription_no, i.name AS item_name, i.item_code
        FROM pharmacy_prescription_items ppi
        JOIN pharmacy_prescriptions pp ON pp.id = ppi.prescription_id
        LEFT JOIN items i ON i.id = ppi.item_id
        WHERE ppi.id = ?
    ");
    $piStmt->execute([$itemId]);
    $pi = $piStmt->fetch(PDO::FETCH_ASSOC);

    if (!$pi) {
        error('Prescription item not found.', 404);
    }
    cg_guard($pdo, 'order_item_pharmacy', $itemId); // only the prescriber may change the quantity
    rx_block_lower_dispensed($pi, $newQty);

    $visitId = (int)$pi['visit_id'];
    $oldQty = (int)$pi['quantity'];
    $medItemId = (int)($pi['item_id'] ?? 0);
    $medName = $pi['item_name'] ?? $pi['instructions'] ?? '';

    $pdo->beginTransaction();
    try {
        // 2. Update pharmacy_prescription_items
        $pdo->prepare("UPDATE pharmacy_prescription_items SET quantity = ? WHERE id = ?")
            ->execute([$newQty, $itemId]);

        // 3. Find corresponding invoice item
        $invItemStmt = $pdo->prepare("
            SELECT ii.*, i.id AS inv_id
            FROM invoice_items ii
            JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.visit_id = ?
              AND ii.category IN ('medication', 'pharmacy', 'drug')
              AND (
                  ii.service_id = ?
                  OR (ii.description LIKE ? AND ii.description != '')
                  OR (ii.description LIKE ? AND ? != '')
              )
            ORDER BY ii.id DESC
            LIMIT 1
        ");
        $invItemStmt->execute([
            $visitId,
            $medItemId,
            "%{$medName}%",
            "%{$pi['item_code']}%",
            $pi['item_code'] ?? ''
        ]);
        $invItem = $invItemStmt->fetch(PDO::FETCH_ASSOC);

        $invoiceUpdated = false;
        $invoiceId = null;

        if ($invItem) {
            $invoiceId = (int)$invItem['inv_id'];
            $unitPrice = (float)$invItem['unit_price'];
            $discount = (float)($invItem['discount'] ?? 0);
            $newItemTotal = max(0, ($unitPrice * $newQty) - $discount);

            // Update invoice item
            $pdo->prepare("UPDATE invoice_items SET quantity = ?, total = ? WHERE id = ?")
                ->execute([$newQty, $newItemTotal, $invItem['id']]);

            // Totals, patient / insurance shares and the sale journal (includes/billing-calc.php)
            recalcInvoice($pdo, $invoiceId);
            $invoiceUpdated = true;
        }

        $pdo->commit();
        success([
            'prescription_item_id' => $itemId,
            'old_quantity' => $oldQty,
            'new_quantity' => $newQty,
            'invoice_updated' => $invoiceUpdated,
            'invoice_id' => $invoiceId
        ], "Quantity updated from $oldQty to $newQty.");
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to update quantity: ' . $e->getMessage());
    }
}


if ($method === 'POST' && $action === 'emergency') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $subAction = $_GET['sub_action'] ?? '';
    
    // Add a record (medication, procedure, vital, sample, note) to a case; a priced record can create its invoice right away
    if ($subAction === 'add_treatment') {
        $caseId = (int)($input['case_id'] ?? 0);
        if (!$caseId) error('case_id required', 422);
        consult_ensure_schema($pdo);
        $type = $input['treatment_type'] ?? 'other';
        if (!in_array($type, ['medication','procedure','iv_fluid','oxygen','dressing','other','vital','sample','note'], true)) error('Invalid record type', 422);
        $c = $pdo->prepare("SELECT patient_id, visit_id, status FROM emergency_cases WHERE id=?"); $c->execute([$caseId]); $case = $c->fetch();
        if (!$case) error('Case not found', 404);
        if (!in_array($case['status'], ['triage','treatment','observation'], true)) error('This case is closed', 409);
        consult_require_open($pdo, $case['visit_id']);
        $desc = trim((string)($input['description'] ?? '')) ?: 'Treatment';
        $qty = (float)($input['quantity'] ?? 1); $price = (float)($input['unit_price'] ?? 0);
        $itemId = !empty($input['item_id']) ? (int)$input['item_id'] : null;
        $svcId = !empty($input['service_id']) ? (int)$input['service_id'] : null;
        $uid = $_SESSION['user_id'] ?? null;
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO emergency_treatments (case_id, treatment_type, item_id, service_id, description, dosage, quantity, unit_price, notes, administered_by) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$caseId, $type, $itemId, $svcId, $desc, $input['dosage'] ?? '', $qty, $price, $input['notes'] ?? '', $uid]);
            $tid = (int)$pdo->lastInsertId();
            $invoiceNo = !empty($input['create_invoice']) ? er_bill_record($pdo, $caseId, $case, $tid, $itemId, $svcId, $desc, $qty, $price) : null;
            $pdo->prepare("UPDATE emergency_cases SET status='treatment' WHERE id=? AND status='triage'")->execute([$caseId]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Could not save record: ' . $e->getMessage(), 500); }
        success(['id' => $tid, 'invoice_no' => $invoiceNo], $invoiceNo ? "Record saved, invoice $invoiceNo created" : 'Record saved');
    }

    // New emergency admission: admission details, optional bed, care team
    $bedId = !empty($input['bed_id']) ? (int)$input['bed_id'] : null;
    $pdo->beginTransaction();
    try {
        if ($bedId) { // optional bed: reserve it so the ward does not hand it out twice
            $bd = $pdo->prepare("UPDATE beds SET status='reserved' WHERE id=? AND status='available' AND is_active=1");
            $bd->execute([$bedId]);
            if (!$bd->rowCount()) throw new RuntimeException('That bed is no longer available');
        }
        $at = !empty($input['admission_date']) && strtotime($input['admission_date']) ? date('Y-m-d H:i:s', strtotime($input['admission_date'])) : date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO emergency_cases (patient_id, visit_id, triage_level, chief_complaint, arrival_mode, consciousness, vitals_bp, vitals_pulse, vitals_temp, vitals_spo2, vitals_rr, admitted_at, admission_type, referral_source, on_parole, first_visit_year, ward_id, room_id, bed_id, bed_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([
            !empty($input['patient_id'])?(int)$input['patient_id']:null, !empty($input['visit_id'])?(int)$input['visit_id']:null,
            $input['triage_level']??'yellow', $input['chief_complaint']??'',
            $input['arrival_mode']??'walk_in', $input['consciousness']??'alert',
            $input['vitals_bp']??null, $input['vitals_pulse']??null,
            $input['vitals_temp']??null, $input['vitals_spo2']??null, $input['vitals_rr']??null,
            $at, $input['admission_type']??null, $input['referral_source']??null,
            !empty($input['on_parole'])?1:0, !empty($input['first_visit_year'])?1:0,
            !empty($input['ward_id'])?(int)$input['ward_id']:null, !empty($input['room_id'])?(int)$input['room_id']:null, $bedId, $input['bed_type']??null
        ]);
        $caseId = (int)$pdo->lastInsertId();
        $ct = $pdo->prepare("INSERT IGNORE INTO emergency_care_team (case_id, user_id, role) VALUES (?,?,?)");
        foreach (($input['care_team'] ?? []) as $m) {
            if (!empty($m['user_id']) && !empty($m['role'])) $ct->execute([$caseId, (int)$m['user_id'], substr((string)$m['role'], 0, 40)]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 409); }
    $obsInvoice = null; // the observation charge never blocks the admission
    try {
        $pdo->beginTransaction();
        $obsInvoice = er_charge_observation($pdo, $caseId);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('ER observation charge, case ' . $caseId . ': ' . $e->getMessage()); }
    success(['id'=>$caseId, 'invoice_no'=>$obsInvoice], 'Emergency case registered' . ($obsInvoice ? " — Observation in emergency room billed ($obsInvoice)" : ''));
}

/** Author or admin only; the record's invoice must still be changeable (not paid / cancelled / with payments / locked). Returns [record, line id|null]. */
function er_record_for_change(PDO $pdo, int $tid, bool $delete = false): array {
    $q = $pdo->prepare("SELECT * FROM emergency_treatments WHERE id=? FOR UPDATE"); $q->execute([$tid]); $t = $q->fetch();
    if (!$t) error('Record not found', 404);
    $t['_guard'] = cg_guard($pdo, 'er_treatment', $tid, $delete); // the author only; closed visit: approved correction, never a delete
    $lineId = null;
    if ($t['invoice_id']) {
        $st = $pdo->prepare("SELECT invoice_no, status, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id=invoices.id AND pr.status='completed') AS pays FROM invoices WHERE id=?");
        $st->execute([(int)$t['invoice_id']]); $i = $st->fetch();
        if ($i) {
            if ($i['status'] === 'paid' || $i['status'] === 'cancelled' || (float)$i['paid_amount'] > 0 || (int)$i['pays'] > 0)
                error("Invoice {$i['invoice_no']} is {$i['status']} or has payments: this record can no longer be changed here.", 409);
            record_require_unlocked($pdo, 'invoice', (int)$t['invoice_id']);
            $l = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id=? AND description=? AND category='emergency' ORDER BY id LIMIT 1");
            $l->execute([(int)$t['invoice_id'], $t['description']]);
            $lineId = (int)$l->fetchColumn() ?: null;
        }
    }
    return [$t, $lineId];
}

// DELETE — remove a whole emergency case registered by mistake: its records, their unpaid invoice lines (an emptied invoice is
// cancelled with its journal reversed), the care team and the bed hold. Admin, or whoever registered the case when every record on it is theirs.
// Refused once anything on it is paid. The visit stays unless the Emergency created it and nothing else remains on it (then it is cancelled).
if ($method === 'DELETE' && $action === 'emergency' && ($_GET['sub_action'] ?? '') === 'case') {
    $caseId = (int)($_GET['id'] ?? 0);
    if (!$caseId) error('Case ID required', 422);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $rs = $pdo->prepare("SELECT GROUP_CONCAT(r.slug) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?");
    $rs->execute([$uid]);
    $isAdmin = (bool)array_intersect(explode(',', (string)$rs->fetchColumn()), ['admin', 'administrator']) || !empty($_SESSION['user_data']['is_admin']);
    $pdo->beginTransaction();
    try {
        $c = $pdo->prepare("SELECT e.*, CONCAT(p.first_name, ' ', p.last_name) AS pname, p.patient_no FROM emergency_cases e LEFT JOIN patients p ON p.id = e.patient_id WHERE e.id = ? FOR UPDATE");
        $c->execute([$caseId]); $case = $c->fetch();
        if (!$case) throw new RuntimeException('This case no longer exists. Reload the page.');
        $tq = $pdo->prepare("SELECT t.*, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS by_name FROM emergency_treatments t LEFT JOIN users u ON u.id = t.administered_by WHERE t.case_id = ? FOR UPDATE");
        $tq->execute([$caseId]); $recs = $tq->fetchAll();
        if (!$isAdmin) {
            foreach ($recs as $t) if ((int)$t['administered_by'] !== $uid)
                throw new RuntimeException('"' . $t['description'] . '" on this case was recorded by ' . ($t['by_name'] ?: 'another user') . '. Only an administrator can delete this case.');
        }
        // nothing paid may be touched
        $invIds = array_values(array_unique(array_filter(array_map(fn($t) => (int)$t['invoice_id'], $recs))));
        foreach ($invIds as $iid) {
            $st = $pdo->prepare("SELECT invoice_no, status, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id = invoices.id AND pr.status IN ('completed','written_off')) AS pays FROM invoices WHERE id = ? FOR UPDATE");
            $st->execute([$iid]); $i = $st->fetch();
            if ($i && $i['status'] !== 'cancelled' && ($i['status'] === 'paid' || (float)$i['paid_amount'] > 0 || (int)$i['pays'] > 0))
                throw new RuntimeException("Invoice {$i['invoice_no']} of this case is already paid. A paid case cannot be deleted: refund or correct the bill at reception first.");
        }
        foreach ($recs as $t) {
            if ($t['invoice_id']) {
                $l = $pdo->prepare("SELECT ii.id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.invoice_id = ? AND i.status <> 'cancelled' AND ii.description = ? AND ii.category = 'emergency' ORDER BY ii.id LIMIT 1");
                $l->execute([(int)$t['invoice_id'], $t['description']]);
                if ($lineId = (int)$l->fetchColumn()) removeInvoiceItem($pdo, $lineId);
            }
        }
        $pdo->prepare("DELETE FROM emergency_treatments WHERE case_id = ?")->execute([$caseId]);
        $pdo->prepare("DELETE FROM emergency_care_team WHERE case_id = ?")->execute([$caseId]);
        if ($case['bed_id']) $pdo->prepare("UPDATE beds SET status = 'available' WHERE id = ? AND status = 'reserved'")->execute([(int)$case['bed_id']]);
        $pdo->prepare("DELETE FROM emergency_cases WHERE id = ?")->execute([$caseId]);
        $visitNote = '';
        if ($vid = (int)$case['visit_id']) { // a visit the Emergency opened, now empty, is cancelled; any other visit is left as it is
            $v = $pdo->prepare("SELECT visit_type, status FROM visits WHERE id = ?"); $v->execute([$vid]); $v = $v->fetch();
            $n = fn($sql) => (function () use ($pdo, $sql, $vid) { $q = $pdo->prepare($sql); $q->execute([$vid]); return (int)$q->fetchColumn(); })();
            if ($v && $v['visit_type'] === 'emergency' && in_array($v['status'], ['open', 'in_progress'], true)
                && !$n("SELECT COUNT(*) FROM invoices WHERE visit_id = ? AND status <> 'cancelled'")
                && !$n("SELECT COUNT(*) FROM emergency_cases WHERE visit_id = ?")
                && !$n("SELECT COUNT(*) FROM medical_orders WHERE visit_id = ?")
                && !$n("SELECT COUNT(*) FROM consultations WHERE visit_id = ?")) {
                $pdo->prepare("UPDATE visits SET status = 'cancelled' WHERE id = ?")->execute([$vid]);
                $visitNote = ' Its emergency visit was cancelled.';
            }
        }
        log_activity($pdo, 'DELETE', 'emergency', 'Emergency case #' . $caseId . ' deleted (' . ($case['pname'] ?: 'unknown patient') . ', ' . count($recs) . ' record(s), ' . count($invIds) . ' invoice(s) updated)', $caseId, $case['patient_no'] ?? null);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error($e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'Delete failed: ' . $e->getMessage(), 409);
    }
    success(null, 'Emergency case deleted.' . (count($invIds) ? ' Its unpaid invoice lines were removed.' : '') . $visitNote);
}

// DELETE — remove a record and its invoice line (the invoice is cancelled when it was the last line): its author only
if ($method === 'DELETE' && $action === 'emergency' && ($_GET['sub_action'] ?? '') === 'treatment') {
    $tid = (int)($_GET['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        [$t, $lineId] = er_record_for_change($pdo, $tid, true);
        $pdo->prepare("DELETE FROM emergency_treatments WHERE id=?")->execute([$tid]);
        if ($lineId) removeInvoiceItem($pdo, $lineId);
        cg_done($pdo, $t['_guard'], 'er_treatment', $tid, ['description' => $t['description'], 'quantity' => $t['quantity']], null);
        log_activity($pdo, 'DELETE', 'emergency', "ER record deleted: {$t['description']} (case #{$t['case_id']})", $tid);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Delete failed: ' . $e->getMessage(), 500); }
    success(null, 'Record deleted. Invoice updated.');
}

// PUT — change a record's quantity; its invoice line and totals follow
if ($method === 'PUT' && $action === 'emergency' && ($_GET['sub_action'] ?? '') === 'treatment') {
    $tid = (int)($_GET['id'] ?? 0);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $qty = round((float)($input['quantity'] ?? 0), 2);
    if ($qty <= 0) error('Quantity must be more than 0', 422);
    $pdo->beginTransaction();
    try {
        [$t, $lineId] = er_record_for_change($pdo, $tid);
        $pdo->prepare("UPDATE emergency_treatments SET quantity=? WHERE id=?")->execute([$qty, $tid]);
        if ($lineId) {
            $pdo->prepare("UPDATE invoice_items SET quantity=?, total=ROUND(?*unit_price, 2) WHERE id=?")->execute([$qty, $qty, $lineId]);
            recalcInvoice($pdo, (int)$t['invoice_id']);
        }
        cg_done($pdo, $t['_guard'], 'er_treatment', $tid, ['quantity' => $t['quantity']], ['quantity' => $qty]);
        log_activity($pdo, 'UPDATE', 'emergency', "ER record quantity {$t['quantity']} -> $qty: {$t['description']} (case #{$t['case_id']})", $tid);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Update failed: ' . $e->getMessage(), 500); }
    success(null, 'Quantity updated. Invoice updated.');
}

// PUT — update emergency case (discharge)
if ($method === 'PUT' && $action === 'emergency') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if (!$id) error('Case ID required', 422);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    // Link an unknown-identity case to a registered patient; its invoices follow the patient
    if (($_GET['sub_action'] ?? '') === 'link') {
        $pid = (int)($input['patient_id'] ?? 0);
        if (!$pid) error('patient_id required', 422);
        $pdo->beginTransaction();
        $vid = (int)($input['visit_id'] ?? 0) ?: null;
        $u = $pdo->prepare("UPDATE emergency_cases SET patient_id=?, visit_id=COALESCE(?, visit_id) WHERE id=? AND patient_id IS NULL");
        $u->execute([$pid, $vid, $id]);
        if (!$u->rowCount()) { $pdo->rollBack(); error('Case not found or already linked', 409); }
        $pdo->prepare("UPDATE invoices SET patient_id=?, visit_id=COALESCE(visit_id, ?) WHERE patient_id IS NULL AND notes=?")->execute([$pid, $vid, "Emergency treatments (ER case #$id)"]);
        $pdo->commit();
        try { // the observation charge recorded while the patient was unknown is billed now
            $pdo->beginTransaction();
            $ob = $pdo->prepare("SELECT t.id, t.service_id, t.description, t.quantity FROM emergency_treatments t JOIN service_catalog s ON s.id = t.service_id
                                 WHERE t.case_id = ? AND t.invoice_id IS NULL AND (s.rhic = 'RHIC-HOSP-008' OR s.procedure_name = 'Observation in emergency room') LIMIT 1");
            $ob->execute([$id]);
            if ($o = $ob->fetch()) {
                $c = $pdo->prepare("SELECT patient_id, visit_id FROM emergency_cases WHERE id=?"); $c->execute([$id]);
                er_bill_record($pdo, $id, $c->fetch(), (int)$o['id'], null, (int)$o['service_id'], $o['description'], (float)$o['quantity'], 0);
            } else {
                er_charge_observation($pdo, $id);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('ER observation charge on link, case ' . $id . ': ' . $e->getMessage()); }
        success(null, 'Case linked to patient');
    }
    $status = $input['status'] ?? 'discharged';
    
    // Admission / discharge date and time come from the close modal (default: the stored admission, now); never in the future, discharge not before admission
    $cur = $pdo->prepare("SELECT admitted_at FROM emergency_cases WHERE id=?"); $cur->execute([$id]);
    $curAdm = $cur->fetchColumn();
    $tsAdm = !empty($input['admitted_at']) ? strtotime($input['admitted_at']) : ($curAdm ? strtotime($curAdm) : time());
    $tsDis = !empty($input['discharged_at']) ? strtotime($input['discharged_at']) : time();
    if (!$tsAdm || !$tsDis) error('Invalid admission or discharge date', 422);
    if ($tsAdm > time() + 120 || $tsDis > time() + 120) error('Admission and discharge cannot be in the future', 422);
    if ($tsDis < $tsAdm) error('Discharge cannot be before admission', 422);
    $pdo->prepare("UPDATE emergency_cases SET status=?, admitted_at=?, discharged_at=?, doctor_id=COALESCE(?, doctor_id), nurse_id=COALESCE(?, nurse_id), treatment_notes=COALESCE(?, treatment_notes) WHERE id=?")
        ->execute([$status, date('Y-m-d H:i:s', $tsAdm), date('Y-m-d H:i:s', $tsDis), !empty($input['doctor_id']) ? (int)$input['doctor_id'] : null, !empty($input['nurse_id']) ? (int)$input['nurse_id'] : null, isset($input['notes']) && $input['notes'] !== '' ? $input['notes'] : null, $id]);
    $pdo->prepare("UPDATE beds SET status='available' WHERE status='reserved' AND id=(SELECT bed_id FROM emergency_cases WHERE id=?)")->execute([$id]); // ER bed hold ends; a ward admission assigns its own
    try { // stayed 4 h or more (admission -> discharge): observation fee, if not yet charged
        $pdo->beginTransaction(); er_charge_observation($pdo, $id); $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('ER observation on discharge, case ' . $id . ': ' . $e->getMessage()); }
    
    // Create invoice for all treatments
    if (($input['create_invoice']??false)) {
        $treatments = $pdo->prepare("SELECT * FROM emergency_treatments WHERE case_id=? AND unit_price > 0 AND invoice_id IS NULL"); $treatments->execute([$id]);
        $items = $treatments->fetchAll();
        if (!empty($items)) {
            $case = $pdo->prepare("SELECT * FROM emergency_cases WHERE id=?"); $case->execute([$id]); $caseData = $case->fetch();
            $total = 0;
            foreach ($items as $it) { $total += (float)$it['quantity'] * (float)$it['unit_price']; }
            
            $invoiceNo = next_invoice_no($pdo);
            
            // The case's own visit, else the patient's active visit (so billing shows it under the visit)
            $erVisit = er_case_visit($pdo, $id, $caseData['patient_id'] ? (int)$caseData['patient_id'] : null, $caseData['visit_id'] ? (int)$caseData['visit_id'] : null);
            $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,'issued',?, ?, NOW())")
                ->execute([$invoiceNo, $erVisit, $caseData['patient_id'], $total, $total, $total, "Emergency treatments (ER case #$id)", $_SESSION['user_id'] ?? null]);
            $invId = (int)$pdo->lastInsertId();
            
            foreach ($items as $it) {
                $lineTotal = (float)$it['quantity'] * (float)$it['unit_price'];
                consult_invoice_line($pdo, $invId, $it['service_id'] ?? null, $it['item_id'] ?? null, $it['description'], 'emergency', (float)$it['quantity'], (float)$it['unit_price'], $lineTotal);
                $pdo->prepare("UPDATE emergency_treatments SET invoice_id=? WHERE id=?")->execute([$invId, $it['id']]); // so the record can be edited / deleted with its line later
            }
            fin_post_invoice_safe($pdo, $invId);
        }
    }
    success(null, 'Case updated');
}

// POST — schedule surgery
if ($method === 'POST' && $action === 'surgery') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    if (empty($input['patient_id']) || empty($input['procedure_name'])) error('patient_id and procedure_name required', 422);
    consult_require_open($pdo, $input['visit_id'] ?? 0);
    $stmt = $pdo->prepare("INSERT INTO surgeries (patient_id, visit_id, procedure_name, service_id, total_cost, surgeon_name, anesthetist_name, theatre_room, scheduled_date, scheduled_time, priority, pre_op_notes, anesthesia_type, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'scheduled')");
    $stmt->execute([
        (int)$input['patient_id'], $input['visit_id']??null, $input['procedure_name'],
        $input['service_id']??null, (float)($input['total_cost']??0),
        $input['surgeon_name']??null, $input['anesthetist_name']??null, $input['theatre_room']??null,
        $input['scheduled_date']??date('Y-m-d'), $input['scheduled_time']??null,
        $input['priority']??'elective', $input['pre_op_notes']??null,
        in_array(strtolower((string)($input['anesthesia_type']??'')),['general','local','spinal','epidural','sedation'],true) ? strtolower($input['anesthesia_type']) : null // HMIS anesthesia table
    ]);
    $surgeryId = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE surgeries SET created_by = ? WHERE id = ?")->execute([cg_uid() ?: null, $surgeryId]); // author on record

    // Save additional items if any
    $items = $input['items'] ?? [];
    if (!empty($items)) {
        $itemTotal = 0;
        foreach ($items as $it) {
            $itemTotal += (float)($it['unit_price']??0) * (int)($it['quantity']??1);
        }
        // Store items as JSON in pre_op_notes (append)
        $itemsJson = json_encode($items);
        $pdo->prepare("UPDATE surgeries SET pre_op_notes = CONCAT(COALESCE(pre_op_notes,''), '\n[ITEMS]', ?) , total_cost = total_cost + ? WHERE id = ?")->execute([$itemsJson, $itemTotal, $surgeryId]);
    }
    
    success(['id'=>$surgeryId], 'Surgery scheduled');
}

// PUT — update surgery status
if ($method === 'PUT' && $action === 'surgery') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if (!$id) error('Surgery ID required', 422);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $sv = $pdo->prepare("SELECT visit_id FROM surgeries WHERE id = ?"); $sv->execute([$id]);
    cg_require_open($pdo, (int)$sv->fetchColumn(), 'change its surgery records'); // theatre workflow: open to the team until the visit closes
    $fields = []; $params = [];
    $allowed = ['status','actual_start','actual_end','post_op_notes','complications','duration_minutes','anesthesia_type'];
    foreach ($allowed as $f) { if (array_key_exists($f,$input)) { $fields[]="$f=?"; $params[]=$input[$f]; } }
    if ($fields) { $params[]=$id; $pdo->prepare("UPDATE surgeries SET ".implode(',',$fields)." WHERE id=?")->execute($params); }
    
    // Create invoice on completion (procedure + items)
    if (($input['status']??'') === 'completed' && ($input['create_invoice']??false)) {
        $sg = $pdo->prepare("SELECT * FROM surgeries WHERE id=?"); $sg->execute([$id]); $surgery = $sg->fetch();
        if ($surgery && $surgery['total_cost'] > 0) {
            $invoiceNo = next_invoice_no($pdo);
            $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,'issued',?, ?, NOW())")
                ->execute([$invoiceNo, $surgery['visit_id'], $surgery['patient_id'], $surgery['total_cost'], $surgery['total_cost'], $surgery['total_cost'], 'Surgery: '.$surgery['procedure_name'], $_SESSION['user_id'] ?? null]);
            $invId = (int)$pdo->lastInsertId();
            
            // Add procedure as first item
            $procCost = (float)($surgery['total_cost']);
            // Check if items were stored
            $itemsData = [];
            if (strpos($surgery['pre_op_notes']??'', '[ITEMS]') !== false) {
                $parts = explode('[ITEMS]', $surgery['pre_op_notes']);
                if (isset($parts[1])) { try { $itemsData = json_decode($parts[1], true) ?? []; } catch(Exception $e){} }
                $itemsTotal = 0;
                foreach ($itemsData as $it) { $itemsTotal += (float)($it['unit_price']??0) * (int)($it['quantity']??1); }
                $procCost = $surgery['total_cost'] - $itemsTotal;
            }
            
            // Procedure line item
            if ($procCost > 0) {
                $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, total) VALUES (?,?,?,?,1,?,?)")
                    ->execute([$invId, $surgery['service_id'], $surgery['procedure_name'], 'procedure', $procCost, $procCost]);
            }
            
            // Additional items
            foreach ($itemsData as $it) {
                $qty = (int)($it['quantity']??1);
                $price = (float)($it['unit_price']??0);
                consult_invoice_line($pdo, $invId, null, $it['item_id'] ?? null, $it['name']??'Item', 'pharmacy', $qty, $price, $qty*$price);
            }
            
            fin_post_invoice_safe($pdo, $invId);
            $pdo->prepare("UPDATE surgeries SET invoice_id=? WHERE id=?")->execute([$invId, $id]);
        }
    }
    success(null, 'Surgery updated');
}

// POST — save nursing record with invoice
if ($method === 'POST' && $action === 'prescribed_dosage') {
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $pid = (int)($in['patient_id'] ?? 0); $vid = (int)($in['visit_id'] ?? 0);
    $drug = trim($in['drug_name'] ?? ''); $dose = (float)($in['dose'] ?? 0);
    if (!$pid || !$drug || $dose <= 0) error('patient_id, drug_name and a dose above 0 are required', 422);
    consult_require_open($pdo, $vid);
    $itemId = !empty($in['item_id']) ? (int)$in['item_id'] : null;
    // A new dose for the same drug replaces the active one
    $pdo->prepare("UPDATE prescribed_dosage SET active = 0, stop_date = CURDATE() WHERE patient_id = ? AND active = 1 AND (drug_name = ? OR (? IS NOT NULL AND item_id = ?)) AND prescribed_by = ?")->execute([$pid, $drug, $itemId, $itemId, (int)($_SESSION['user_id'] ?? 0)]); // only the prescriber's own earlier dose
    $pdo->prepare("INSERT INTO prescribed_dosage (patient_id, visit_id, item_id, drug_code, drug_name, dose, unit, frequency, route, start_date, stop_date, prescribed_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$pid, $vid ?: null, $itemId, trim($in['drug_code'] ?? '') ?: null, $drug, $dose, trim($in['unit'] ?? '') ?: 'mg', trim($in['frequency'] ?? '') ?: null, trim($in['route'] ?? '') ?: null,
                   $in['start_date'] ?? date('Y-m-d'), ($in['stop_date'] ?? '') ?: null, $_SESSION['user_id'] ?? null]);
    $newId = (int)$pdo->lastInsertId();
    log_activity($pdo, 'CREATE', 'consultations', 'Prescribed dosage recorded: ' . $drug . ' ' . $dose . ' ' . ($in['unit'] ?? 'mg') . ' for visit #' . $vid, $newId);
    success(['id' => $newId], 'Dosage saved');
}
if ($method === 'POST' && $action === 'prescribed_dosage_stop') {
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $did = (int)($in['id'] ?? 0);
    $g = cg_guard($pdo, 'dosage', $did); // only the prescriber stops their dose
    $pdo->prepare("UPDATE prescribed_dosage SET active = 0, stop_date = CURDATE() WHERE id = ?")->execute([$did]);
    cg_done($pdo, $g, 'dosage', $did, ['active' => 1], ['active' => 0]);
    log_activity($pdo, 'UPDATE', 'consultations', 'Prescribed dosage stopped', (int)($in['id'] ?? 0));
    success(null, 'Dosage stopped');
}
if ($method === 'POST' && $action === 'dosage_alert_ack') {
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $pdo->prepare("UPDATE dosage_alerts SET acknowledged_by = ?, acknowledged_at = NOW() WHERE id = ? AND acknowledged_at IS NULL")->execute([$_SESSION['user_id'] ?? null, (int)($in['id'] ?? 0)]);
    log_activity($pdo, 'UPDATE', 'consultations', 'Dosage alert acknowledged', (int)($in['id'] ?? 0));
    success(null, 'Acknowledged');
}

/** Nursing record the caller may change: its author only (clinical_guard); its invoice must still be changeable. Returns the row (locked FOR UPDATE). */
function nr_record_for_change(PDO $pdo, int $rid, bool $delete = false): array {
    $q = $pdo->prepare("SELECT * FROM nursing_records WHERE id=? FOR UPDATE"); $q->execute([$rid]); $r = $q->fetch();
    if (!$r) error('Record not found', 404);
    // Only the person who recorded it; once the visit is closed, only with an approved correction (and never a delete)
    $r['_guard'] = cg_guard($pdo, 'nursing_record', $rid, $delete);
    if ($r['invoice_id']) {
        $st = $pdo->prepare("SELECT invoice_no, status, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id=invoices.id AND pr.status='completed') AS pays FROM invoices WHERE id=?");
        $st->execute([(int)$r['invoice_id']]); $i = $st->fetch();
        if ($i) {
            if ($i['status'] === 'paid' || $i['status'] === 'cancelled' || (float)$i['paid_amount'] > 0 || (int)$i['pays'] > 0)
                error("Invoice {$i['invoice_no']} is {$i['status']} or has payments: this record can no longer be changed here.", 409);
            record_require_unlocked($pdo, 'invoice', (int)$r['invoice_id']);
        }
    }
    return $r;
}

// PUT — nursing record: change the quantity (billed lines follow) or the text of a note
if ($method === 'PUT' && $action === 'nursing_record') {
    $rid = (int)($_GET['id'] ?? 0);
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $pdo->beginTransaction();
    try {
        $r = nr_record_for_change($pdo, $rid);
        if ($r['record_type'] === 'note') {
            $txt = trim((string)($input['description'] ?? ''));
            if ($txt === '') error('Write a note', 422);
            $pdo->prepare("UPDATE nursing_records SET description=? WHERE id=?")->execute([mb_substr($txt, 0, 255), $rid]);
            if (mb_strlen($txt) > 255) $pdo->prepare("UPDATE nursing_records SET notes=? WHERE id=?")->execute([$txt, $rid]);
        } elseif ($r['record_type'] === 'vitals') {
            error('Vitals cannot be edited; delete and add again.', 422);
        } else {
            $qty = (float)($input['quantity'] ?? 0);
            if ($qty <= 0) error('Quantity must be more than 0', 422);
            if ($r['invoice_id'] && $qty != floor($qty)) error('Quantity must be a whole number on a billed record', 422);
            $pdo->prepare("UPDATE nursing_records SET quantity=? WHERE id=?")->execute([$qty, $rid]);
            if ($r['invoice_id']) {
                $pdo->prepare("UPDATE invoice_items SET quantity=?, total=GREATEST(0, ?*unit_price - discount) WHERE invoice_id=?")->execute([(int)$qty, (int)$qty, (int)$r['invoice_id']]);
                recalcInvoice($pdo, (int)$r['invoice_id']);
            }
        }
        $na = $pdo->prepare("SELECT description, notes, quantity FROM nursing_records WHERE id=?"); $na->execute([$rid]);
        cg_done($pdo, $r['_guard'], 'nursing_record', $rid, ['description' => $r['description'], 'notes' => $r['notes'], 'quantity' => $r['quantity']], $na->fetch());
        log_activity($pdo, 'UPDATE', 'nursing', "Nursing record #$rid ({$r['record_type']}) edited: {$r['description']}", $rid);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 500); }
    success(null, 'Record updated. Invoice updated.');
}

// DELETE — nursing record and its invoice line (invoice cancelled when emptied)
if ($method === 'DELETE' && $action === 'nursing_record') {
    $rid = (int)($_GET['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        $r = nr_record_for_change($pdo, $rid, true);
        $pdo->prepare("DELETE FROM nursing_records WHERE id=?")->execute([$rid]);
        if ($r['invoice_id']) {
            $ids = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id=?"); $ids->execute([(int)$r['invoice_id']]);
            foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $lid) removeInvoiceItem($pdo, (int)$lid);
        }
        cg_done($pdo, $r['_guard'], 'nursing_record', $rid, ['record_type' => $r['record_type'], 'description' => $r['description'], 'quantity' => $r['quantity']], null);
        log_activity($pdo, 'DELETE', 'nursing', "Nursing record #$rid ({$r['record_type']}) deleted: {$r['description']}", $rid);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 500); }
    success(null, 'Record deleted. Invoice updated.');
}

if ($method === 'POST' && $action === 'nursing_record') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $patientId = (int)($input['patient_id'] ?? 0);
    $visitId = (int)($input['visit_id'] ?? 0);
    $assignId = (int)($input['bed_assignment_id'] ?? 0);
    $recordType = $input['record_type'] ?? 'note';
    $itemId = !empty($input['item_id']) ? (int)$input['item_id'] : null;
    $serviceId = !empty($input['service_id']) ? (int)$input['service_id'] : null;
    $description = trim($input['description'] ?? '');
    $dosage = $input['dosage'] ?? '';
    $qty = (float)($input['quantity'] ?? 1);
    $unitPrice = (float)($input['unit_price'] ?? 0);
    $notes = $input['notes'] ?? '';
    
    if (!$patientId) error('patient_id required', 422);
    if (!$description) error('Description required', 422);
    $guardVisit = $visitId;
    if (!$guardVisit && $assignId) { $av = $pdo->prepare("SELECT visit_id FROM bed_assignments WHERE id=?"); $av->execute([$assignId]); $guardVisit = (int)$av->fetchColumn(); }
    consult_require_open($pdo, $guardVisit);
    cg_require_vitals($pdo, (int)$guardVisit); // nursing patients: vital signs first

    // Dose check: a given dose that differs from the doctor's active prescription needs a reason and raises a dosage alert
    $doseAlert = null;
    if (in_array($recordType, ['medication', 'injection'], true) && preg_match('/\d+(?:\.\d+)?/', (string)$dosage, $dm)) {
        $rx = $pdo->prepare("SELECT * FROM prescribed_dosage WHERE patient_id = ? AND active = 1 AND start_date <= CURDATE() AND (stop_date IS NULL OR stop_date >= CURDATE())
                             AND ((? IS NOT NULL AND item_id = ?) OR drug_name = ?) ORDER BY id DESC LIMIT 1");
        $rx->execute([$patientId, $itemId, $itemId, $description]);
        $rxRow = $rx->fetch();
        if ($rxRow && abs((float)$dm[0] - (float)$rxRow['dose']) > 0.0005) {
            $reason = trim($input['dose_reason'] ?? '');
            $presc = (float)$rxRow['dose'] . ' ' . $rxRow['unit'];
            if ($reason === '') error('DOSE_MISMATCH: prescribed ' . $presc . ', given ' . $dosage . '. A reason is required.', 422);
            $doseAlert = [$rxRow['drug_name'], $presc, (string)$dosage, mb_substr($reason, 0, 500), $rxRow['prescribed_by']];
        }
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO nursing_records (patient_id, visit_id, bed_assignment_id, record_type, item_id, service_id, description, dosage, quantity, unit_price, notes, administered_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $adminBy = $_SESSION['user_id'] ?? ($input['administered_by'] ?? null);
        $stmt->execute([$patientId, $visitId, $assignId, $recordType, $itemId, $serviceId, $description, $dosage, $qty, $unitPrice, $notes, $adminBy]);
        $recordId = (int)$pdo->lastInsertId();
        if ($doseAlert) {
            $pdo->prepare("INSERT INTO dosage_alerts (patient_id, visit_id, drug, prescribed_dose, given_dose, reason, nurse_id, prescribed_by) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$patientId, $visitId ?: null, $doseAlert[0], $doseAlert[1], $doseAlert[2], $doseAlert[3], $adminBy, $doseAlert[4]]);
            log_activity($pdo, 'CREATE', 'consultations', 'Dosage alert: ' . $doseAlert[0] . ' prescribed ' . $doseAlert[1] . ', given ' . $doseAlert[2] . ' - ' . $doseAlert[3], (int)$pdo->lastInsertId());
        }

        $invoiceNo = null;
        $total = $qty * $unitPrice;
        if (!$visitId) $visitId = $guardVisit;
        // A medicine / service given is always billed, at the payer's price (insurer's price, else self-pay), even when the screen sent 0:
        // before, a drug without a self-pay price was recorded but never reached the invoice. Still 0 → billed at 0, shown in Invoicing as "Set price".
        if ($qty > 0 && ($total > 0 || $itemId || $serviceId) && $visitId) {
            $invoiceNo = next_invoice_no($pdo);
            
            $payType = 'self_pay'; $insId = null; $copayPct = 100; $companyId = null;
            if ($visitId) {
                $vs = $pdo->prepare("SELECT v.payment_type, v.insurance_id, pi.company_id, ip.copayment_percentage 
                    FROM visits v 
                    LEFT JOIN patient_insurance pi ON pi.id = (SELECT pi9.id FROM patient_insurance pi9 WHERE pi9.patient_id = v.patient_id ORDER BY (pi9.id = v.insurance_id) DESC, (pi9.company_id = v.insurance_id) DESC, pi9.is_primary DESC, pi9.id DESC LIMIT 1) 
                    LEFT JOIN insurance_packages ip ON ip.id = pi.package_id 
                    WHERE v.id=?");
                $vs->execute([$visitId]);
                $vd = $vs->fetch();
                if ($vd) {
                    $payType = $vd['payment_type'] ?? 'self_pay';
                    $insId = $vd['insurance_id'];
                    $companyId = $vd['company_id'] ?? null;
                    $copayPct = ($insId ? visitRate($pdo, (int)$visitId, (int)$insId) : null) ?? (float)($vd['copayment_percentage'] ?? 100);
                }
            }
            
            $insPriced = false;
            $isInsurance = $companyId && ($payType === 'insurance' || $payType === 'mixed');
            $consultTariff = visitTariff($pdo, $visitId, $patientId);

            // #41: one price rule for catalog services (insurer price, regional price, tariff group, facility column)
            if ($serviceId && !$itemId) {
                $rulePrice = servicePrice($pdo, $serviceId, $isInsurance ? (int)$companyId : null, $consultTariff);
                if ($rulePrice > 0) {
                    $unitPrice = $rulePrice;
                    $insPriced = true;
                    $total = $qty * $unitPrice;
                }
            } elseif ($isInsurance && $itemId) {
                // Drugs keep their insurer item price
                $insItemStmt = $pdo->prepare("SELECT price FROM item_insurance_prices WHERE insurance_id = ? AND item_id = ?");
                $insItemStmt->execute([$companyId, $itemId]);
                $insPrice = $insItemStmt->fetchColumn();
                if ($insPrice !== false && (float)$insPrice > 0) {
                    $unitPrice = (float)$insPrice;
                    $insPriced = true;
                    $total = $qty * $unitPrice;
                }
            }

            // Foreign patient without an insurer price: the server's regional price wins over the browser's
            if ($serviceId && !$itemId && !$insPriced) {
                $fp = foreignServicePrice($pdo, $serviceId, $consultTariff);
                if ($fp !== null) { $unitPrice = $fp; $total = $qty * $unitPrice; }
            }
            // Drug the insurer does not price, sent without a price: its self-pay selling price
            if ($itemId && !$insPriced && $unitPrice <= 0) {
                $sp = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?"); $sp->execute([$itemId]);
                $unitPrice = (float)$sp->fetchColumn(); $total = $qty * $unitPrice;
            }

            // Calculate patient balance based on copayment
            $patientBalance = $total;
            if ($isInsurance) {
                $patientBalance = fin_split($total, $copayPct)['patient'];
            }
            
            $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,'issued',?, ?, NOW())")
                ->execute([$invoiceNo, $visitId, $patientId, $isInsurance ? 'insurance' : 'self_pay', $isInsurance ? $companyId : null, $total, $total, $patientBalance, "Nursing: $description", $_SESSION['user_id'] ?? null]);
            $invoiceId = (int)$pdo->lastInsertId();
            consult_invoice_line($pdo, $invoiceId, $serviceId, $itemId, $description, $recordType==='service'?'nursing':'pharmacy', $qty, $unitPrice, $total);
            if ($beri = beri_split($pdo, $invoiceId)) $pdo->prepare("UPDATE invoices SET balance = ? WHERE id = ?")->execute([$beri['patient'], $invoiceId]);   // BERI employee: only the employee's part is due
            $pdo->prepare("UPDATE nursing_records SET invoice_id=? WHERE id=?")->execute([$invoiceId, $recordId]);
            fin_post_invoice_safe($pdo, $invoiceId);
        }
        $pdo->commit();
        success(['id' => $recordId, 'invoice_no' => $invoiceNo], 'Nursing record saved');
    } catch (Exception $e) { $pdo->rollBack(); error('Failed: ' . $e->getMessage()); }
}

// POST — second-person verification of a completed lab/imaging result
// Take-home prescription (list: GET take_home_rx above)
if ($method === 'POST' && $action === 'take_home_rx') {
    if (!cg_can_prescribe($pdo)) error('Only a doctor can write a prescription.', 403);
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($in['visit_id'] ?? 0);
    $vq = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?"); $vq->execute([$visitId]);
    $patientId = (int)$vq->fetchColumn(); // from the visit, never from the browser
    if (!$patientId) error('Visit not found', 404);
    consult_require_open($pdo, $visitId);
    $items = [];
    foreach ((array)($in['items'] ?? []) as $r) {
        if (!is_array($r)) continue;
        $t = fn($k, $n) => mb_substr(trim((string)($r[$k] ?? '')), 0, $n);
        $name = $t('medication', 255);
        if ($name === '') continue;
        $qty = (float)($r['quantity'] ?? 0);
        if ($qty <= 0) error("Enter the quantity of $name", 422);
        if ($t('dosage', 100) === '' || $t('frequency', 100) === '') error("Enter the dosage and frequency of $name", 422);
        $items[] = [$name, $t('dosage', 100), $t('frequency', 100), $t('duration', 100), $qty];
    }
    if (!$items) error('Add at least one medication', 422);
    allergy_gate($pdo, $patientId, array_column($items, 0), (string)($in['allergy_override_reason'] ?? ''), "Take-home prescription, visit #$visitId");
    $bq = $pdo->prepare("SELECT id FROM bed_assignments WHERE visit_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1"); $bq->execute([$visitId]);
    $bedId = $bq->fetchColumn() ?: null;
    $pdo->beginTransaction();
    try {
        $no = next_doc_no($pdo, 'external_prescriptions', 'prescription_no', 'ERX-' . date('Ymd') . '-');
        $pdo->prepare("INSERT INTO external_prescriptions (patient_id, visit_id, bed_assignment_id, prescription_no, prescription_date, notes, created_by) VALUES (?,?,?,?,CURDATE(),?,?)")
            ->execute([$patientId, $visitId, $bedId, $no, trim((string)($in['notes'] ?? '')) ?: null, cg_uid()]);
        $rxId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO external_prescription_items (prescription_id, medication_name, dosage, frequency, duration, quantity) VALUES (?,?,?,?,?,?)");
        foreach ($items as $it) $ins->execute(array_merge([$rxId], $it));
        log_activity($pdo, 'CREATE', 'nursing', "Take-home prescription $no: " . count($items) . " medicine(s) for visit #$visitId", $rxId);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 500); }
    success(['id' => $rxId, 'prescription_no' => $no], 'Prescription saved');
}
// Cancelled, not erased: the prescriber only, while the visit is open
if ($method === 'DELETE' && $action === 'take_home_rx') {
    $rxId = (int)($_GET['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        $g = cg_guard($pdo, 'external_rx', $rxId, true);
        $up = $pdo->prepare("UPDATE external_prescriptions SET status = 'cancelled' WHERE id = ? AND status = 'active'"); $up->execute([$rxId]);
        if (!$up->rowCount()) error('This prescription is already cancelled', 409);
        cg_done($pdo, $g, 'external_rx', $rxId, ['status' => 'active'], ['status' => 'cancelled']);
        log_activity($pdo, 'DELETE', 'nursing', $g['label'] . ' cancelled', $rxId);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 500); }
    success(null, 'Prescription cancelled');
}

if ($method === 'POST' && $action === 'order_verify') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    order_verify_result($pdo, (int)($input['order_id'] ?? 0), ['lab', 'radiology']);
}

// POST — lab: sample not taken. Test gets no result, leaves the invoice, and the doctor is told.
if ($method === 'POST' && $action === 'lab_no_sample') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $orderId = (int)($input['order_id'] ?? 0);
    if (!$orderId) error('order_id required', 422);
    $st = $pdo->prepare("SELECT mo.id, mo.status, mo.description, mo.visit_id, mo.patient_id, mo.ordered_by, CONCAT(p.first_name,' ',p.last_name) AS patient_name FROM medical_orders mo LEFT JOIN patients p ON p.id=mo.patient_id WHERE mo.id=? AND mo.order_type='lab'");
    $st->execute([$orderId]);
    $o = $st->fetch();
    if (!$o) error('Lab order not found', 404);
    if (in_array($o['status'], ['completed', 'cancelled', 'no_sample'], true)) error('A ' . $o['status'] . ' order cannot be marked as no sample.', 409);
    $visitId = (int)$o['visit_id'];
    if ($visitId) record_require_unlocked($pdo, 'visit', $visitId);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE medical_orders SET status='no_sample', result=NULL, completed_at=NOW(), completed_by=? WHERE id=?")->execute([$_SESSION['user_id'] ?? null, $orderId]);
        // Remove one matching invoice line (this order's) and re-total
        $li = $pdo->prepare("SELECT ii.id, ii.invoice_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.visit_id = ? AND i.status <> 'cancelled' AND ii.category IN ('lab','procedure') AND (ii.description = ? OR ii.description = ?) ORDER BY ii.id DESC LIMIT 1");
        $li->execute([$visitId, $o['description'], 'Lab Test — ' . $o['description']]);
        if ($line = $li->fetch()) {
            record_require_unlocked($pdo, 'invoice', (int)$line['invoice_id']);
            $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([$line['id']]);
            syncInvoiceAndJournal($pdo, (int)$line['invoice_id']);
        }
        $nq = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role, target_user_id) VALUES ('lab_no_sample', ?, ?, ?, ?, 'doctor', ?)");
        $nq->execute(['Lab sample not taken', 'Test "' . $o['description'] . '" for ' . $o['patient_name'] . ' was NOT done: sample not taken. It has been removed from billing.', $visitId ?: null, $o['patient_id'], $o['ordered_by'] ?: null]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Failed: ' . $e->getMessage(), 500); }

    if ($visitId) consult_event($pdo, $visitId, 'Lab sample not taken', $o['description']);
    log_activity($pdo, 'UPDATE', 'lab', 'Lab sample not taken: "' . $o['description'] . '" for ' . $o['patient_name'] . ' — removed from billing', $orderId, null);
    success(['order_id' => $orderId], 'Marked as no sample');
}

if ($method === 'POST' && $action === 'lab_result') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $orderId = (int)($input['order_id'] ?? 0);
    $result = trim($input['result'] ?? '');
    $status = $input['status'] ?? 'completed';
    
    if (!$orderId) error('order_id required', 422);
    if (!$result) error('Result text required', 422);
    lab_result_guard($pdo, $orderId, (string)$status, !empty($input['sample_collected']) || $status === 'in_progress');
    $cgR = cg_result_guard($pdo, $orderId); // closed visit: a result already entered changes only with an approved correction
    $labBefore = $pdo->prepare("SELECT result FROM medical_orders WHERE id = ?"); $labBefore->execute([$orderId]); $labBefore = (string)$labBefore->fetchColumn();
    
    // Collect Sample: consumables used for the sample are deducted from the Laboratory store together with the status change,
    // all or nothing (a store that holds too little refuses, nothing is saved).
    $consumables = is_array($input['consumables'] ?? null) ? $input['consumables'] : [];
    $consTx = false;
    if ($consumables) {
        $ord = $pdo->prepare("SELECT visit_id, patient_id, service_id FROM medical_orders WHERE id = ?");
        $ord->execute([$orderId]);
        $oRow = $ord->fetch();
        if (!$oRow) error('Order not found', 404);
        $done = $pdo->prepare("SELECT COUNT(*) FROM lab_item_consumption WHERE order_id = ? AND status = 'confirmed'");
        $done->execute([$orderId]);
        if ((int)$done->fetchColumn()) error('Consumables were already recorded for this order.', 422);
        $consStore = (int)($input['store_id'] ?? 0) ?: lab_store_id($pdo);
        $pdo->beginTransaction();
        $consTx = true;
        try {
            lab_consume_items($pdo, $consumables, $orderId, (int)$oRow['visit_id'] ?: null, (int)$oRow['patient_id'] ?: null, (int)$oRow['service_id'] ?: null,
                              $consStore, trim($input['notes'] ?? '') ?: 'Sample collection', $_SESSION['user_id'] ?? null, true);
        } catch (Throwable $e) {
            $pdo->rollBack();
            error($e->getMessage(), 422);
        }
    }

    $stmt = $pdo->prepare("UPDATE medical_orders SET result = ?, status = ?, completed_at = NOW(), completed_by = ? WHERE id = ?");
    $stmt->execute([$result, $status, $_SESSION['user_id'] ?? null, $orderId]);
    // No separate sample collection step any more (Test Requests dropdown): a result saved with the sample taken records the collection too
    if ($status === 'completed' && !empty($input['sample_collected']))
        $pdo->prepare("UPDATE medical_orders SET collected_at = COALESCE(NULLIF(collected_at,''), NOW()), collected_by = COALESCE(NULLIF(collected_by,''), ?) WHERE id = ?")
            ->execute([$_SESSION['user_id'] ?? null, $orderId]);
    cg_result_done($pdo, $cgR, $orderId, $result);
    lab_edit_done($pdo, $orderId, $labBefore, $result); // approved edit of a result already sent: logged, request used up
    if ($consTx) $pdo->commit();
    if ($status === 'completed' && !$pdo->inTransaction()) lab_remember_values($pdo, $orderId);   // words typed, suggested next time

    // Fetch test name for log
    $tstStmt = $pdo->prepare("SELECT mo.description, CONCAT(p.first_name,' ',p.last_name) AS patient_name FROM medical_orders mo LEFT JOIN patients p ON p.id=mo.patient_id WHERE mo.id=?");
    $tstStmt->execute([$orderId]);
    $tst = $tstStmt->fetch();
    $mvStmt = $pdo->prepare("SELECT visit_id FROM medical_orders WHERE id = ?");
    $mvStmt->execute([$orderId]);
    if ($mvId = (int)$mvStmt->fetchColumn()) consult_event($pdo, $mvId, 'Lab result entered', ($tst['description'] ?? 'Order #'.$orderId));
    log_activity($pdo, 'UPDATE', 'lab',
        'Lab result entered: "' . ($tst['description'] ?? 'Order #'.$orderId) . '" for ' . ($tst['patient_name'] ?? 'patient') .
        ' | Result: ' . substr($result, 0, 80) . ' | Status: ' . $status,
        $orderId, null
    );
    
    // If this result is marked as completed, check if ALL lab orders for this visit are done
    if ($status === 'completed') {
        // Get the visit_id and patient_id for this order
        $orderStmt = $pdo->prepare("SELECT visit_id, patient_id FROM medical_orders WHERE id = ?");
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch();
        
        if ($order && $order['visit_id']) {
            $visitId = (int)$order['visit_id'];
            $patientId = (int)$order['patient_id'];
            
            // Count total lab/radiology orders for this visit
            $totalStmt = $pdo->prepare("SELECT COUNT(*) FROM medical_orders WHERE visit_id = ? AND order_type IN ('lab','radiology')");
            $totalStmt->execute([$visitId]);
            $totalOrders = (int)$totalStmt->fetchColumn();
            
            // Count completed lab/radiology orders for this visit
            $completedStmt = $pdo->prepare("SELECT COUNT(*) FROM medical_orders WHERE visit_id = ? AND order_type IN ('lab','radiology') AND status = 'completed'");
            $completedStmt->execute([$visitId]);
            $completedOrders = (int)$completedStmt->fetchColumn();
            
            // If all orders are completed, create a notification
            if ($totalOrders > 0 && $completedOrders >= $totalOrders) {
                // Check if a notification already exists for this visit (avoid duplicates)
                $existsStmt = $pdo->prepare("SELECT id FROM notifications WHERE visit_id = ? AND type = 'lab_ready' AND is_read = 0");
                $existsStmt->execute([$visitId]);
                
                if (!$existsStmt->fetch()) {
                    // Get patient name
                    $ptStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS name FROM patients WHERE id = ?");
                    $ptStmt->execute([$patientId]);
                    $ptName = $ptStmt->fetchColumn() ?: 'Patient';
                    
                    $notifTitle = "Lab Results Ready";
                    $notifMessage = "All $totalOrders lab test(s) for $ptName are completed and ready for review.";
                    
                    $notifStmt = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role) VALUES ('lab_ready', ?, ?, ?, ?, 'nurse')");
                    $notifStmt->execute([$notifTitle, $notifMessage, $visitId, $patientId]);
                }
            }
        }
    }
    
    success(['order_id' => $orderId], 'Result saved');
}

// ---- "Add new": a doctor / nurse adds their own entry under a consultation field someone else wrote ----
// POST entry_add {visit_id, department_id, field, content} | entry_update {id, content} | entry_delete {id}
if ($method === 'POST' && in_array($action, ['entry_add', 'entry_update', 'entry_delete'], true)) {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $uid = cg_uid();
    if (!$uid) error('Not signed in', 401);
    $content = trim((string)($input['content'] ?? ''));
    if ($action === 'entry_add') {
        $field = (string)($input['field'] ?? '');
        $isField = isset(CG_CONSULT_FIELDS[$field]) || (str_starts_with($field, 'dental.') && isset(CG_DENTAL_FIELDS[substr($field, 7)]));
        if (!$isField) error('Unknown field', 422);
        if ($content === '') error('Write something first', 422);
        $c = $pdo->prepare("SELECT id, visit_id FROM consultations WHERE visit_id = ? AND department_id = ?");
        $c->execute([(int)($input['visit_id'] ?? 0), (int)($input['department_id'] ?? 0)]);
        $c = $c->fetch();
        if (!$c) error('Consultation not found', 404);
        cg_require_open($pdo, (int)$c['visit_id'], 'add entries to it');
        cg_require_first_doctor($pdo, (int)$c['id'], $field); // fields 1 to 7: no entries from another doctor
        $pdo->prepare("INSERT INTO consultation_field_entries (consultation_id, visit_id, field, content, author_id, author_name) VALUES (?,?,?,?,?,?)")
            ->execute([(int)$c['id'], (int)$c['visit_id'], $field, $content, $uid, cg_user_name($pdo, $uid)]);
        $eid = (int)$pdo->lastInsertId();
        consult_event($pdo, (int)$c['visit_id'], 'Entry added: ' . cg_field_label($field), mb_substr($content, 0, 200), (int)$c['id']);
        $row = $pdo->prepare("SELECT id, field, content, author_id, author_name, created_at, updated_at FROM consultation_field_entries WHERE id = ?");
        $row->execute([$eid]);
        success($row->fetch(), 'Entry added');
    }
    $eid = (int)($input['id'] ?? 0);
    $cur = $pdo->prepare("SELECT * FROM consultation_field_entries WHERE id = ?");
    $cur->execute([$eid]);
    $cur = $cur->fetch();
    if (!$cur) error('Entry not found', 404);
    $pdo->beginTransaction();
    $g = cg_guard($pdo, 'consult_entry', $eid, $action === 'entry_delete');
    if ($action === 'entry_delete') {
        $pdo->prepare("DELETE FROM consultation_field_entries WHERE id = ?")->execute([$eid]);
        cg_done($pdo, $g, 'consult_entry', $eid, ['content' => $cur['content']], null, 'Added entry: ' . cg_field_label($cur['field']));
        $pdo->commit();
        success(null, 'Entry deleted');
    }
    if ($content === '') { $pdo->rollBack(); error('An entry cannot be empty; delete it instead', 422); }
    if ($content === trim((string)$cur['content'])) { $pdo->rollBack(); success(null, 'No change'); }
    $pdo->prepare("UPDATE consultation_field_entries SET content = ?, updated_at = NOW() WHERE id = ?")->execute([$content, $eid]);
    cg_done($pdo, $g, 'consult_entry', $eid, ['content' => $cur['content']], ['content' => $content], 'Added entry: ' . cg_field_label($cur['field']));
    $pdo->commit();
    success(null, 'Entry saved');
}

// POST — reopen a completed consultation (never a closed visit: its records are locked)
if ($method === 'POST' && $action === 'reopen') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    if (!$visitId) error('visit_id required', 422);
    cg_require_open($pdo, $visitId, 'reopen it');
    // Only an approver (admin, or Approvals > Visit Requests in Roles & Access) reopens directly; others send a request
    // (handlers/workflow/workflow.php action=reopen, kind=consultation)
    if (!appr_can($pdo, APPR_VISIT_PAGE)) error('Reopening a completed consultation needs approval. Use "Request reopen": an approver in Approvals > Visit Requests decides.', 403);
    // department_id = the department asked: only that department's consultation (and its queue entry) is re-opened
    $reDept = (int)($input['department_id'] ?? 0);
    vr_reopen_consultation($pdo, $visitId, $reDept);
    // A request someone left waiting for this consultation is settled by this reopen
    $pdo->prepare("UPDATE visit_reopen_requests SET status='approved', reviewed_by=?, reviewed_at=NOW(), review_note='Reopened directly' WHERE visit_id=? AND kind='consultation' AND status='pending'" . ($reDept ? " AND department_id=?" : ""))
        ->execute($reDept ? [cg_uid() ?: null, $visitId, $reDept] : [cg_uid() ?: null, $visitId]);

    log_activity($pdo, 'UPDATE', 'consultations', 'Consultation re-opened for visit #' . $visitId, null, null);
    consult_event($pdo, $visitId, 'Consultation re-opened');
    success(null, 'Consultation re-opened');
}

// POST — pharmacy order (create prescription + items)
// A priced-at-0 item is being billed: the doctor types the price once and the catalogue keeps it (med = items.selling_price, service = facility-category column)
if ($method === 'POST' && $action === 'set_price') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($input['id'] ?? 0);
    $price = round((float)($input['price'] ?? 0), 2);
    if (!$id || $price <= 0) error('A price above 0 is required', 422);
    if (($input['kind'] ?? '') === 'med') {
        $pdo->prepare("UPDATE items SET selling_price = ? WHERE id = ?")->execute([$price, $id]);
    } else {
        $fc = 'primary';
        try { $fc = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key='facility_category' LIMIT 1")->fetchColumn() ?: 'primary'; } catch (Exception $e) {}
        $col = $fc === 'tertiary' ? 'tertiary_health_facility' : ($fc === 'secondary' ? 'secondary_health_facility' : 'primary_health_facility');
        $pdo->prepare("UPDATE service_catalog SET $col = ? WHERE id = ?")->execute([$price, $id]);
    }
    log_activity($pdo, 'UPDATE', 'pricing', 'Price set to ' . $price . ' (' . ($input['kind'] ?? 'svc') . ' #' . $id . ') from consultation billing', $id);
    success(null, 'Price saved');
}

if ($method === 'POST' && $action === 'pharmacy_order') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $deptId = (int)($input['department_id'] ?? 0);
    $items = $input['items'] ?? [];
    $notes = trim($input['notes'] ?? '');

    if (!$visitId || !$patientId) error('visit_id and patient_id required', 422);
    consult_require_open($pdo, $visitId); // no new orders on a closed visit
    vr_require_active($pdo, $visitId, $deptId); // nor from a completed consultation, until an approver reopens it
    cg_require_vitals($pdo, $visitId, true);
    if (empty($items)) error('At least one medication required', 422);

    // Allergy check: block unless the doctor gives a written reason (logged)
    allergy_gate($pdo, $patientId, allergy_drug_names($pdo, array_column($items, 'item_id'), array_column($items, 'medication')), (string)($input['allergy_override_reason'] ?? ''), "Prescribing, visit #$visitId");

    // Double click / resend: the same medicines for the same visit within 10 minutes is the same prescription
    $wantIds = array_map(fn($i) => (int)($i['item_id'] ?? 0), $items); sort($wantIds);
    $recent = $pdo->prepare("SELECT p.id, p.prescription_no, GROUP_CONCAT(i.item_id ORDER BY i.item_id) ids FROM pharmacy_prescriptions p JOIN pharmacy_prescription_items i ON i.prescription_id = p.id
        WHERE p.visit_id = ? AND p.status <> 'cancelled' AND p.created_at > NOW() - INTERVAL 10 MINUTE GROUP BY p.id");
    $recent->execute([$visitId]);
    foreach ($recent->fetchAll() as $r) {
        if ($r['ids'] === implode(',', $wantIds)) $dupWarning = 'same medicines were already prescribed on this visit (' . $r['prescription_no'] . ', within 10 minutes); added again';   // notify, never block: the doctor may give the same drug again on purpose
    }

    $pdo->beginTransaction();
    try {
        // Generate prescription number
        $lastRx = $pdo->query("SELECT prescription_no FROM pharmacy_prescriptions ORDER BY id DESC LIMIT 1")->fetchColumn();
        $seq = 1;
        if ($lastRx && preg_match('/(\d+)$/', $lastRx, $m)) $seq = (int)$m[1] + 1;
        $rxNo = 'RX-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);

        // Get consultation_id if exists
        $cStmt = $pdo->prepare("SELECT id FROM consultations WHERE visit_id=? ORDER BY (department_id = ?) DESC, id LIMIT 1");
        $cStmt->execute([$visitId, (int)($input['department_id'] ?? 0)]);
        $consultId = $cStmt->fetchColumn() ?: null;

        $pdo->prepare("INSERT INTO pharmacy_prescriptions (prescription_no, visit_id, patient_id, doctor_id, consultation_id, diagnosis, notes, status, prescription_date, created_by, created_at) VALUES (?,?,?,?,?,?,?,'active',CURDATE(),?,NOW())")
            ->execute([$rxNo, $visitId, $patientId, $input['doctor_id'] ?? 0, $consultId, '', $notes, $_SESSION['user_id'] ?? null]);
        $rxId = (int)$pdo->lastInsertId();
        log_activity($pdo, 'CREATE', 'consultations', 'Pharmacy prescription created: ' . $rxNo . ' for visit #' . $visitId . ' (' . count($items) . ' items)', $rxId, $rxNo);

        // Insert items. Stock is a warning only (client decision): the prescription is always saved.
        $stockWarnings = []; $rxItemIds = []; // same order as items: the screen links each invoice line to its prescription item
        $itemStmt = $pdo->prepare("INSERT INTO pharmacy_prescription_items (prescription_id, item_id, dosage, frequency, duration, quantity, instructions, status, destination) VALUES (?,?,?,?,?,?,?,'pending',?)");
        foreach ($items as $item) {
            if (($item['destination'] ?? 'hospital') !== 'external' && (int)($item['item_id'] ?? 0)) {
                $w = stock_warning($pdo, (int)$item['item_id'], (float)($item['quantity'] ?? 1), (string)($item['medication'] ?? ''));
                if ($w) $stockWarnings[] = $w;
            }
            $itemStmt->execute([
                $rxId,
                (int)($item['item_id'] ?? 0),
                $item['dosage'] ?? '',
                $item['frequency'] ?? '',
                $item['duration'] ?? '',
                (int)($item['quantity'] ?? 1),
                $item['medication'] ?? '',
                $item['destination'] ?? 'hospital'
            ]);
            $rxItemIds[] = (int)$pdo->lastInsertId();
        }

        $pdo->commit();
        success(['prescription_id' => $rxId, 'prescription_no' => $rxNo, 'item_ids' => $rxItemIds, 'warnings' => array_merge($stockWarnings, isset($dupWarning) ? [$dupWarning] : [])], 'Prescription created: ' . $rxNo);
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: ' . $e->getMessage());
    }
}

// POST — tag a bill with the department that raised it (billing.php does not store it); an already tagged bill is left alone
if ($method === 'POST' && $action === 'invoice_department') {
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $invId = (int)($in['invoice_id'] ?? 0); $dId = (int)($in['department_id'] ?? 0);
    if (!$invId || !$dId) error('invoice_id and department_id required', 422);
    $pdo->prepare("UPDATE invoices SET department_id = ? WHERE id = ? AND department_id IS NULL")->execute([$dId, $invId]);
    success(null, 'Tagged');
}

// POST — lab order (create medical_orders)
if ($method === 'POST' && $action === 'lab_order') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $deptId = (int)($input['department_id'] ?? 0);
    $tests = $input['tests'] ?? $input['items'] ?? [];
    $notes = trim($input['notes'] ?? '');

    if (!$visitId || !$patientId) error('visit_id and patient_id required', 422);
    consult_require_open($pdo, $visitId); // no new orders on a closed visit
    vr_require_active($pdo, $visitId, $deptId); // nor from a completed consultation, until an approver reopens it
    if (empty($tests)) error('At least one test required', 422);
    consult_ensure_order_dept($pdo);

    $labSpecialities = ['Bacteriology','BIOCHEMISTRY','Hematology','Immuno-Serology','SEROLOGY','Parasitology','Molecular','Anatomical Pathology','Blood Transfusion','Laboratory'];
    $chkStmt = $pdo->prepare("SELECT speciality, primary_health_facility, secondary_health_facility, tertiary_health_facility FROM service_catalog WHERE LOWER(TRIM(procedure_name)) = LOWER(TRIM(?)) LIMIT 1");
    foreach ($tests as $test) {
        $tName = trim($test['test_name'] ?? '');
        if ($tName) {
            $chkStmt->execute([$tName]);
            $catalog = $chkStmt->fetch();
            $spec = $catalog['speciality'] ?? null;
            if ($spec && !in_array($spec, $labSpecialities)) {
                error('"' . $tName . '" is listed under ' . $spec . ' and cannot be ordered as a laboratory test.', 422);
            }
        }
    }

    $pdo->beginTransaction();
    try {
        // Get consultation_id if exists
        $cStmt = $pdo->prepare("SELECT id FROM consultations WHERE visit_id=? ORDER BY (department_id = ?) DESC, id LIMIT 1");   // the ordering department's own consultation first
        $cStmt->execute([$visitId, $deptId]);
        $consultId = $cStmt->fetchColumn() ?: null;

        $orderStmt = $pdo->prepare("INSERT INTO medical_orders (consultation_id, visit_id, patient_id, order_type, description, details, status, ordered_at, ordered_by, department_id) VALUES (?,?,?,?,?,?,'ordered',NOW(),?,?)");
        $orderIds = []; // returned so the page can undo the orders if billing fails

        foreach ($tests as $test) {
            $orderStmt->execute([
                $consultId,
                $visitId,
                $patientId,
                'lab',
                $test['test_name'] ?? '',
                $notes . ($test['priority'] && $test['priority'] !== 'normal' ? ' [Priority: ' . $test['priority'] . ']' : ''),
                $_SESSION['user_id'] ?? null,
                $deptId ?: null
            ]);
            $orderIds[] = (int)$pdo->lastInsertId();
        }

        log_activity($pdo, 'CREATE', 'consultations', count($tests) . ' lab test(s) ordered for visit #' . $visitId . ': ' . implode(', ', array_column($tests, 'test_name')), $visitId, null);

        $pdo->commit();
        linkVisitOrders($pdo, $visitId);

        // Create notification for lab department
        try {
            $ptStmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS name FROM patients WHERE id = ?");
            $ptStmt->execute([$patientId]);
            $ptName = $ptStmt->fetchColumn() ?: 'Patient';

            $testCount = count($tests);
            $testNames = array_map(function($t){ return $t['test_name'] ?? ''; }, $tests);
            $testList = implode(', ', array_slice($testNames, 0, 3));
            if($testCount > 3) $testList .= '...';

            $notifTitle = "New Lab Request";
            $notifMessage = "$testCount test(s) ordered for $ptName: $testList";

            $notifStmt = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role) VALUES ('lab_request', ?, ?, ?, ?, 'lab')");
            $notifStmt->execute([$notifTitle, $notifMessage, $visitId, $patientId]);
        } catch (Exception $e) {
            // Non-critical — don't fail the order if notification fails
        }

        success(['order_ids' => $orderIds], count($tests) . ' lab test(s) ordered');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: ' . $e->getMessage());
    }
}

// POST — imaging order (create medical_orders)
if ($method === 'POST' && $action === 'imaging_order') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $deptId = (int)($input['department_id'] ?? 0);
    $items = $input['items'] ?? [];
    $notes = trim($input['notes'] ?? '');

    if (!$visitId || !$patientId) error('visit_id and patient_id required', 422);
    consult_require_open($pdo, $visitId); // no new orders on a closed visit
    vr_require_active($pdo, $visitId, $deptId); // nor from a completed consultation, until an approver reopens it
    if (empty($items)) error('At least one imaging item required', 422);
    consult_ensure_order_dept($pdo);

    $pdo->beginTransaction();
    try {
        $cStmt = $pdo->prepare("SELECT id FROM consultations WHERE visit_id=? ORDER BY (department_id = ?) DESC, id LIMIT 1");
        $cStmt->execute([$visitId, $deptId]);
        $consultId = $cStmt->fetchColumn() ?: null;

        $orderStmt = $pdo->prepare("INSERT INTO medical_orders (consultation_id, visit_id, patient_id, order_type, description, details, status, ordered_at, ordered_by, department_id) VALUES (?,?,?,?,?,?,'ordered',NOW(),?,?)");

        foreach ($items as $it) {
            $desc = trim($it['name'] ?? 'Imaging');
            $detailParts = [];
            if (!empty($it['body_part'])) $detailParts[] = 'Body Part: ' . trim($it['body_part']);
            if (!empty($it['priority']) && $it['priority'] !== 'normal') $detailParts[] = 'Priority: ' . trim($it['priority']);
            if (!empty($it['notes'])) $detailParts[] = trim($it['notes']);
            if (!empty($notes) && empty($it['notes'])) $detailParts[] = $notes;
            $details = implode(' | ', $detailParts);

            $orderStmt->execute([
                $consultId,
                $visitId,
                $patientId,
                'radiology',
                $desc,
                $details,
                $_SESSION['user_id'] ?? null,
                $deptId ?: null
            ]);
        }

        log_activity($pdo, 'CREATE', 'consultations', count($items) . ' imaging order(s) placed for visit #' . $visitId, $visitId, null);
        $pdo->commit();
        linkVisitOrders($pdo, $visitId);
        success(null, count($items) . ' imaging order(s) placed');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed: ' . $e->getMessage());
    }
}

if ($method === 'POST' && $action === 'dental_tooth_delete') {
    consult_ensure_schema($pdo);
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $vid = (int)($in['visit_id'] ?? 0); $pid = (int)($in['patient_id'] ?? 0); $rid = (int)($in['record_id'] ?? 0);
    if (!$vid || !$pid || !$rid) error('visit_id patient_id record_id required', 422);
    dental_require_visit($pdo, $vid);
    $g = cg_guard($pdo, 'dental_tooth', $rid, true); // only who charted it
    $pdo->prepare("DELETE FROM dental_tooth_records WHERE id=? AND patient_id=?")->execute([$rid, $pid]);
    cg_done($pdo, $g, 'dental_tooth', $rid, ['record' => $rid], null);
    log_activity($pdo, 'DELETE', 'consultations', "Dental chart: record #$rid removed", $vid, null);
    success(null, 'Removed');
}
if ($method === 'POST' && $action === 'dental_tooth_save') {
    consult_ensure_schema($pdo);
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $vid = (int)($in['visit_id'] ?? 0); $pid = (int)($in['patient_id'] ?? 0);
    $tooth = trim((string)($in['tooth'] ?? '')); $cond = (string)($in['cond'] ?? '');
    $surface = strtoupper(trim((string)($in['surface'] ?? '')));
    if (!$vid || !$pid) error('visit_id and patient_id required', 422);
    if (!preg_match('/^(1[1-8]|2[1-8]|3[1-8]|4[1-8]|5[1-5]|6[1-5]|7[1-5]|8[1-5])$/', $tooth)) error('Invalid tooth number', 422);
    if (!in_array($cond, $DENTAL_CONDS, true)) error('Invalid condition', 422);
    if (!preg_match('/^(|FULL|[MODBL]{1,5})$/', $surface)) error('Invalid surface', 422);
    dental_require_visit($pdo, $vid);
    $pdo->prepare("INSERT INTO dental_tooth_records (patient_id, visit_id, tooth, surface, cond, notes, recorded_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([$pid, $vid, $tooth, $surface, $cond, mb_substr(trim((string)($in['notes'] ?? '')), 0, 255) ?: null, $_SESSION['user_id'] ?? null]);
    log_activity($pdo, 'CREATE', 'consultations', "Dental chart: tooth $tooth $surface = $cond", $vid, null);
    success(null, 'Saved');
}
if ($method === 'POST' && $action === 'dental_plan_save') {
    consult_ensure_schema($pdo);
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $vid = (int)($in['visit_id'] ?? 0); $pid = (int)($in['patient_id'] ?? 0);
    $title = trim((string)($in['title'] ?? '')); $items = $in['items'] ?? [];
    if (!$vid || !$pid || $title === '') error('visit, patient and title required', 422);
    if (!is_array($items) || !$items) error('Add at least one item', 422);
    dental_require_visit($pdo, $vid);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO dental_treatment_plans (patient_id, visit_id, title, created_by) VALUES (?,?,?,?)")->execute([$pid, $vid, mb_substr($title, 0, 200), $_SESSION['user_id'] ?? null]);
        $planId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO dental_plan_items (plan_id, service_id, procedure_name, tooth, stage, est_price) VALUES (?,?,?,?,?,?)");
        $sv = $pdo->prepare("SELECT procedure_name FROM service_catalog WHERE id=? AND speciality LIKE 'Dentist%'");
        foreach ($items as $i) {
            $sid = (int)($i['service_id'] ?? 0);
            $sv->execute([$sid]); $name = $sv->fetchColumn();
            if (!$name) throw new Exception('Not a dental service');
            $ins->execute([$planId, $sid, $name, mb_substr(trim((string)($i['tooth'] ?? '')), 0, 40), max(1, (int)($i['stage'] ?? 1)), max(0, (float)($i['price'] ?? 0))]);
        }
        log_activity($pdo, 'CREATE', 'consultations', "Dental treatment plan \"$title\" (" . count($items) . ' items)', $vid, null);
        $pdo->commit();
        success(['id' => $planId], 'Plan saved');
    } catch (Exception $e) { $pdo->rollBack(); error($e->getMessage(), 422); }
}
if ($method === 'POST' && $action === 'dental_plan_update') {
    consult_ensure_schema($pdo);
    $in = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    dental_require_visit($pdo, (int)($in['visit_id'] ?? 0));
    $vid = (int)$in['visit_id'];
    if (!empty($in['item_id'])) {   // mark one item done / cancelled / planned
        $st = (string)($in['status'] ?? '');
        if (!in_array($st, ['planned','done','cancelled'], true)) error('Invalid status', 422);
        $q = $pdo->prepare("SELECT x.*, IF(x.invoice_item_id IS NULL, 'unbilled', IF(inv.status <> 'cancelled' AND inv.balance <= 0, 'paid', 'unpaid')) AS pay, sc.rhic
            FROM dental_plan_items x LEFT JOIN invoice_items ii ON ii.id = x.invoice_item_id LEFT JOIN invoices inv ON inv.id = ii.invoice_id LEFT JOIN service_catalog sc ON sc.id = x.service_id WHERE x.id=?");
        $q->execute([(int)$in['item_id']]);
        $it = $q->fetch(); if (!$it) error('Item not found', 404);
        $planId = (int)$it['plan_id'];
        if ($it['status'] === 'done') error('Already done', 422);
        $warn = [];
        if ($st === 'done') {
            // done = the treatment was given AND its invoice is paid
            if ($it['pay'] === 'unbilled') error('Bill this treatment first: Order now, Add to Billing List, Send to Billing.', 422);
            if ($it['pay'] !== 'paid') error('The invoice for this treatment is not paid yet.', 422);
            $pdo->beginTransaction();
            try {
                $cond = dental_chart_cond((string)$it['rhic']);
                if ($cond && preg_match('/^(1[1-8]|2[1-8]|3[1-8]|4[1-8]|5[1-5]|6[1-5]|7[1-5]|8[1-5])$/', trim((string)$it['tooth']))) {
                    $pdo->prepare("INSERT INTO dental_tooth_records (patient_id, visit_id, tooth, surface, cond, notes, recorded_by) VALUES ((SELECT patient_id FROM dental_treatment_plans WHERE id=?),?,?,'',?,?,?)")
                        ->execute([$planId, $vid, trim($it['tooth']), $cond, 'Auto: ' . $it['procedure_name'], $_SESSION['user_id'] ?? null]);
                }
                $warn = dental_consume_supplies($pdo, (int)$it['service_id'], $vid, (int)$it['id'], $it['procedure_name']);
                $pdo->prepare("UPDATE dental_plan_items SET status='done', done_visit_id=?, done_at=NOW() WHERE id=?")->execute([$vid, $it['id']]);
                $pdo->commit();
            } catch (Throwable $e) { $pdo->rollBack(); error('Could not complete: ' . $e->getMessage(), 500); }
        } else {
            $pdo->prepare("UPDATE dental_plan_items SET status=? WHERE id=?")->execute([$st, $it['id']]);
        }
        dental_sync_plan($pdo, $planId);
        success(['warnings' => $warn], 'Updated');
    }
    $st = (string)($in['status'] ?? '');   // plan status: approve / cancel
    if (!in_array($st, ['approved','cancelled'], true)) error('Invalid status', 422);
    $g = cg_guard($pdo, 'dental_plan', (int)($in['plan_id'] ?? 0)); // the plan's author approves / cancels it
    $pdo->prepare("UPDATE dental_treatment_plans SET status=? WHERE id=? AND status IN ('proposed','approved')")->execute([$st, (int)($in['plan_id'] ?? 0)]);
    cg_done($pdo, $g, 'dental_plan', (int)($in['plan_id'] ?? 0), ['status' => 'previous'], ['status' => $st]);
    success(null, 'Updated');
}

// POST — doctor's decision on a repeated diagnosis: refer, transfer, or continue with a written justification
if ($method === 'POST' && $action === 'diagnosis_recurrence_flag') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $diag = trim($input['diagnosis'] ?? '');
    $act = $input['action_taken'] ?? '';
    $just = trim($input['justification'] ?? '');
    if (!$visitId || !$patientId || $diag === '') error('visit_id, patient_id and diagnosis required', 422);
    if (!in_array($act, ['referred', 'transferred', 'justified'], true)) error('Choose refer, transfer or continue', 422);
    if ($act === 'justified' && $just === '') error('A justification is required to continue treatment', 422);
    consult_ensure_schema($pdo);
    $rc = recurrence_count($pdo, $patientId, $diag, $visitId);
    $pdo->prepare("DELETE FROM diagnosis_recurrence_flags WHERE visit_id=? AND diagnosis=?")->execute([$visitId, $diag]);
    $pdo->prepare("INSERT INTO diagnosis_recurrence_flags (patient_id, visit_id, diagnosis, occurrences, window_days, action, justification, user_id) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$patientId, $visitId, $diag, $rc['count'], $rc['window_days'], $act, $just !== '' ? $just : null, $_SESSION['user_id'] ?? null]);
    consult_event($pdo, $visitId, 'Repeated diagnosis: ' . $act, $diag . ' (' . $rc['count'] . ' in ' . $rc['window_days'] . ' days)' . ($just !== '' ? ' - ' . $just : ''));
    success(['occurrences' => $rc['count']], 'Decision saved');
}

// POST — save imaging result
if ($method === 'POST' && $action === 'imaging_result') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $orderId = (int)($input['order_id'] ?? 0);
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $imagingName = trim($input['imaging_name'] ?? '');
    $status = $input['status'] ?? 'completed';
    $resultData = $input['result'] ?? null;
    // Attachments may only point at files this handler stored
    if (is_array($resultData) && isset($resultData['attachments'])) {
        $resultData['attachments'] = array_values(array_filter((array)$resultData['attachments'], function ($a) {
            return is_array($a) && preg_match('#^uploads/imaging/[\w.\-]+$#', (string)($a['path'] ?? ''));
        }));
    }
    $resultJson = is_array($resultData) ? json_encode($resultData, JSON_UNESCAPED_UNICODE) : trim((string)$resultData);
    $completedBy = $_SESSION['user_id'] ?? null;

    if (!$resultJson) error('Result data required', 422);

    if ($status === 'completed' && is_array($resultData) && ($resultData['form_type'] ?? '') === 'general' && trim((string)($resultData['findings'] ?? '')) === '') {
        error('Findings (Detailed Narrative Report) is required', 422);
    }

    if (!$orderId && $visitId) {
        $chk = $pdo->prepare("SELECT id FROM medical_orders WHERE visit_id = ? AND order_type = 'radiology' AND description LIKE ? ORDER BY id DESC LIMIT 1");
        $chk->execute([$visitId, '%' . $imagingName . '%']);
        $orderId = (int)$chk->fetchColumn();
        if (!$orderId) {
            cg_require_open($pdo, $visitId, 'order imaging on it');
            $ins = $pdo->prepare("INSERT INTO medical_orders (visit_id, patient_id, order_type, description, details, status, ordered_at, ordered_by) VALUES (?, ?, 'radiology', ?, 'Imaging order', 'ordered', NOW(), ?)");
            $ins->execute([$visitId, $patientId, $imagingName ?: 'Ultrasound Examination', $completedBy]);
            $orderId = (int)$pdo->lastInsertId();
        }
    }

    if (!$orderId) error('order_id required', 422);

    // One transaction = one disk sync instead of one per write (the save felt laggy). Schema checks first: DDL would commit it.
    al_schema($pdo);
    $cgR = cg_result_guard($pdo, $orderId); // closed visit: a report already written changes only with an approved correction
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE medical_orders SET result = ?, status = ?, completed_at = NOW(), completed_by = ? WHERE id = ?");
    $stmt->execute([$resultJson, $status, $completedBy, $orderId]);
    cg_result_done($pdo, $cgR, $orderId, $resultJson);

    log_activity($pdo, 'UPDATE', 'consultations', 'Imaging result recorded for order #' . $orderId, $visitId, null);
    if ($visitId) consult_event($pdo, $visitId, 'Imaging result recorded', 'Order #' . $orderId);

    try {
        $notifStmt = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role) VALUES ('imaging_result', 'Imaging Result Ready', ?, ?, ?, 'doctor')");
        $notifStmt->execute(["Imaging report completed for order #$orderId", $visitId, $patientId]);
    } catch(Exception $e) {}
    $pdo->commit();

    success(['order_id' => $orderId, 'status' => $status], 'Imaging result saved successfully');
}

// POST — upload an imaging scan or diagnostic attachment.
// The returned metadata is stored inside the imaging result JSON when the
// radiology report is finalized, so no additional database table is required.
if ($method === 'POST' && $action === 'upload_imaging_attachment') {
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        error('File upload failed', 400);
    }

    $file = $_FILES['file'];
    if ((int)$file['size'] > 30 * 1024 * 1024) {
        error('File size exceeds the 30MB limit', 422);
    }

    $originalName = (string)$file['name'];
    // The stored extension comes from the detected content (includes/upload_safe.php), never from the client's file name.
    $extension = upload_ext_from_mime($file['tmp_name']);
    $isDicom = false;
    if ($extension === null) {
        // DICOM is not in the safe map: accept it only by its "DICM" marker at byte 128
        $fh = @fopen($file['tmp_name'], 'rb');
        $isDicom = $fh && fseek($fh, 128) === 0 && fread($fh, 4) === 'DICM';
        if ($fh) fclose($fh);
        if (!$isDicom) error('Unsupported file type. Allowed: images (JPG, PNG, GIF), PDF, Word, DICOM', 422);
        $extension = 'dcm';
    }
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $isDicom ? 'application/dicom' : (string)finfo_file($fi, $file['tmp_name']);

    $uploadDir = __DIR__ . '/../../uploads/imaging/';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
        error('Unable to create the imaging upload directory', 500);
    }
    if (!is_writable($uploadDir)) error('The imaging upload directory is not writable', 500);

    try {
        $uniqueName = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
    } catch (Throwable $e) {
        $uniqueName = 'img_' . date('Ymd_His') . '_' . uniqid('', true) . '.' . $extension;
    }
    $target = $uploadDir . $uniqueName;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        error('Failed to save the imaging attachment', 500);
    }

    success([
        'name' => $originalName,
        'path' => 'uploads/imaging/' . $uniqueName,
        'size' => (int)$file['size'],
        'type' => $mime,
        'uploaded_at' => date('Y-m-d H:i:s')
    ], 'Imaging attachment uploaded successfully');
}

// POST — create/update consultation
if ($method === 'POST' && (!$action || $action === 'complete')) {
    $input = consult_signed_input($pdo, $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? []);

    // If action is 'complete', require final_diagnosis, set status to completed and map fields
    if ($action === 'complete') {
        $finalDiag = trim($input['final_diagnosis'] ?? $input['diagnosis'] ?? '');
        if ($finalDiag === '') {
            error("Final Diagnosis is required to complete consultation", 422);
        }
        $input['status'] = 'completed';
        $input['diagnosis'] = $finalDiag;
    }
    // Prescription array (take-home) to JSON for storage, on autosave as well as complete
    if (isset($input['prescription']) && is_array($input['prescription'])) {
        $input['prescription'] = json_encode($input['prescription']);
    }
    $input = fillMissingDeptId($pdo, $input);
    foreach (['visit_id','patient_id','department_id'] as $f) {
        if (empty($input[$f])) error("Field '$f' required", 422);
    }

    // Family Planning department: the doctor must tick the family-planning visit type before completing (needed by the HMIS table)
    require_once __DIR__ . '/../../includes/fp_visit.php';
    $isFpDept = $action === 'complete' && fp_dept_id($pdo) > 0 && (int)$input['department_id'] === fp_dept_id($pdo);
    if ($isFpDept && ($fpErr = fp_validate($input))) error($fpErr, 422);
    if ($isFpDept && ($fpErr = fp_deny($pdo, (int)$input['visit_id'], (int)($_SESSION['user_id'] ?? 0)))) error($fpErr, 403);

    // Check existing
    $chk = $pdo->prepare("SELECT id FROM consultations WHERE visit_id=? AND department_id=?");
    $chk->execute([(int)$input['visit_id'], (int)$input['department_id']]);
    $existing = $chk->fetchColumn();
    // A completed consultation is locked: nothing is added or changed until an approver reopens it (Approvals > Visit Requests)
    if ($existing) vr_require_active($pdo, (int)$input['visit_id'], (int)$input['department_id']);
    $ox = $pdo->prepare("SELECT diagnosis, prescription FROM consultations WHERE visit_id=? AND department_id=?");
    $ox->execute([(int)$input['visit_id'], (int)$input['department_id']]);
    $old = $ox->fetch() ?: ['diagnosis' => '', 'prescription' => ''];
    consult_pay_lock($pdo, (int)$input['visit_id'], array_key_exists('diagnosis', $input) ? (string)$input['diagnosis'] : null,
        array_key_exists('prescription', $input) ? $input['prescription'] : null, (string)$old['diagnosis'], $old['prescription']);

    // Final diagnosis: picked from the list, or written by the doctor (a written one is coded UNCLASSIFIED below)

    // A signed (completed) consultation is a clinical record: it may be signed again; the overwrite is logged
    if ($action === 'complete' && $existing) {
        $stc = $pdo->prepare("SELECT status FROM consultations WHERE id=?");
        $stc->execute([$existing]);
        if ($stc->fetchColumn() === 'completed' && function_exists('log_activity')) log_activity($pdo, 'UPDATE', 'consultations', 'Signed consultation re-signed/overwritten', (int)$existing, null);
    }
    // A diagnosis typed freely (not in the diagnosis list, no code given) is kept but marked UNCLASSIFIED for reports
    if ($action === 'complete' && trim((string)($input['icd_code'] ?? '')) === '') {
        $dq = $pdo->prepare("SELECT code FROM diagnoses WHERE status='active' AND (LOWER(TRIM(name)) = LOWER(TRIM(?)) OR LOWER(TRIM(?)) LIKE CONCAT(LOWER(code), '%')) LIMIT 1");
        $dq->execute([$input['diagnosis'], $input['diagnosis']]);
        $input['icd_code'] = $dq->fetchColumn() ?: 'UNCLASSIFIED';
    }

    // Fields 1 to 7 (except Echographic) are mandatory to complete a general consultation
    if ($action === 'complete' && ($missing = cg_missing_required($pdo, $input, $existing ? (int)$existing : null))) {
        $first = $existing ? cg_first_doctor($pdo, (int)$existing) : null;
        $who = ($first && $first['id'] !== cg_uid()) ? ' Only the first doctor, ' . $first['name'] . ', can fill them.' : '';
        error('Fill these fields before completing the consultation: ' . implode(', ', $missing) . '.' . $who, 422);
    }

    [$input, $fieldPlan] = consult_guard_save($pdo, $input, $existing ? (int)$existing : null, $action === 'complete');

    $fields = [
        'visit_id','patient_id','department_id','doctor_id','doctor_name',
        'bp_systolic','bp_diastolic','pulse','temperature','weight','height','oxygen_sat','respiratory_rate',
        'chief_complaint','history','antecedents','complement_anamnese','examination','echographic','extra_oral','intra_oral','investigation','differential_diagnosis','diagnosis','icd_code','treatment_plan','prescription','prescription_note','notes',
        'outcome','referred_to_dept','admit_ward','follow_up_date','status','created_by',
        'step1_by','step1_at','step1_name',
        'step3_by','step3_at','step3_name',
        'completed_by','completed_at','completed_name'
    ];

    // Resolve audit user
    $auditUserId   = $_SESSION['user_id'] ?? null;
    $auditUserName = $input['doctor_name'] ?? null;
    if (!$auditUserName && $auditUserId) {
        $uStmt = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM users WHERE id=?");
        $uStmt->execute([$auditUserId]);
        $auditUserName = $uStmt->fetchColumn() ?: ('User #' . $auditUserId);
    }

    // Stamp audit fields based on action
    if ($action === 'complete') {
        $input['completed_by']   = $auditUserId;
        $input['completed_at']   = date('Y-m-d H:i:s');
        $input['completed_name'] = $auditUserName;
        if (empty($input['step3_by'])) {
            $input['step3_by']   = $auditUserId;
            $input['step3_at']   = date('Y-m-d H:i:s');
            $input['step3_name'] = $auditUserName;
        }
    }

    if ($existing) {
        // Update
        $sets = []; $params = [];
        foreach ($fields as $f) {
            if (array_key_exists($f,$input) && !in_array($f,['visit_id','patient_id','department_id','created_by'])) {
                $sets[] = $f === 'doctor_id' ? "$f=COALESCE($f,?)" : ($f === 'doctor_name' ? "$f=COALESCE(NULLIF($f,''),?)" : "$f=?"); $params[] = $input[$f] === '' ? null : $input[$f];
            }
        }
        if ($sets) { $params[] = $existing; $pdo->prepare("UPDATE consultations SET ".implode(',',$sets)." WHERE id=?")->execute($params); }
        $cid = $existing;
    } else {
        // Insert
        $cols = []; $vals = []; $params = [];
        foreach ($fields as $f) {
            if (array_key_exists($f,$input)) { $cols[] = $f; $vals[] = '?'; $params[] = $input[$f] === '' ? null : $input[$f]; }
        }
        $pdo->prepare("INSERT INTO consultations (".implode(',',$cols).") VALUES (".implode(',',$vals).")")->execute($params);
        $cid = (int)$pdo->lastInsertId();
    }
    // Dental notes (consultation-dental.php): only the keys sent are written
    if (!empty($input['dental_notes']) && is_array($input['dental_notes'])) {
        $dn = array_intersect_key($input['dental_notes'], array_flip(['history_present_illness', 'family_social', 'extra_oral', 'intra_oral', 'investigation', 'medical_notes']));
        if ($dn) {
            $dc = array_keys($dn);
            $pdo->prepare("INSERT INTO dental_consultations (visit_id, department_id, patient_id, " . implode(', ', $dc) . ") VALUES (?, ?, ?, " . implode(', ', array_fill(0, count($dc), '?')) . ")
                           ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $dc)))
                ->execute(array_merge([(int)$input['visit_id'], (int)$input['department_id'], (int)$input['patient_id']], array_map(fn($v) => (string)$v, array_values($dn))));
        }
    }
    cg_fields_written($pdo, (int)$cid, (int)$input['visit_id'], $fieldPlan); // claim new fields, audit changed ones
    cg_rx_finish($pdo); // approved prescription correction: logged and used up

    // Family Planning: save the ticked visit type (only the doctor who recorded it, or an admin, can change it later)
    if ($isFpDept && ($fpErr = fp_save($pdo, (int)$input['visit_id'], (int)$input['patient_id'], (int)$cid, $input, (int)($_SESSION['user_id'] ?? 0)))) error($fpErr, 403);

    consult_event($pdo, (int)$input['visit_id'], $action === 'complete' ? 'Consultation completed' : ($existing ? 'Consultation updated' : 'Consultation started'), '', (int)$cid);

    // If completed, update visit status
    if (($input['status'] ?? '') === 'completed') {
        $outcome = $input['outcome'] ?? null;
        $vStatus = match($outcome) {
            'admitted'  => 'in_progress',
            'referred'  => 'in_progress',
            'discharged','treated','follow_up' => 'completed',
            default     => 'in_progress'
        };
        // Treated / discharged / follow-up: completing the consultation closes the visit (its records are locked from now on),
        // unless another department of this visit is still waiting / consulting: then the visit stays open for it
        if ($vStatus === 'completed') {
            $op = $pdo->prepare("SELECT (SELECT COUNT(*) FROM visit_department_history WHERE visit_id = ? AND department_id <> ? AND status IN ('pending','in_progress'))
                                      + (SELECT COUNT(*) FROM consultations WHERE visit_id = ? AND department_id <> ? AND status <> 'completed')");
            $op->execute([(int)$input['visit_id'], (int)$input['department_id'], (int)$input['visit_id'], (int)$input['department_id']]);
            if ((int)$op->fetchColumn() > 0) $vStatus = 'in_progress';
        }
        if ($vStatus === 'completed' && visitDebt($pdo, (int)$input['visit_id']) > 0) $vStatus = 'in_progress'; // a visit with a debt stays open until it is paid
        if ($vStatus === 'completed') {
            $pdo->prepare("UPDATE visits SET status='completed', consultation_status='done', closed_at=COALESCE(closed_at, NOW()), completed_by=COALESCE(completed_by, ?), completed_at=COALESCE(completed_at, NOW()) WHERE id=?")
                ->execute([cg_uid() ?: null, (int)$input['visit_id']]);
            log_activity($pdo, 'UPDATE', 'visits', 'Visit closed by completing the consultation (outcome: ' . ($outcome ?: '-') . ')', (int)$input['visit_id'], null);
        } else
        $pdo->prepare("UPDATE visits SET status=?, consultation_status='done' WHERE id=?")->execute([$vStatus, (int)$input['visit_id']]);
        // Mark queue done
        $pdo->prepare("UPDATE patient_queue SET status='done', done_at=NOW() WHERE visit_id=? AND department_id=?")
            ->execute([(int)$input['visit_id'], (int)$input['department_id']]);
    }

    $fetchSt = $pdo->prepare("SELECT c.*, d.name AS dept_name FROM consultations c LEFT JOIN departments d ON d.id=c.department_id WHERE c.id=?");
    $fetchSt->execute([$cid]);
    $c = $fetchSt->fetch();
    $oStmt = $pdo->prepare("SELECT * FROM medical_orders WHERE consultation_id=? ORDER BY ordered_at");
    $oStmt->execute([$cid]);
    $c['orders'] = $oStmt->fetchAll();
    success($c, $existing ? 'Consultation updated' : 'Consultation created', 201);
}

// POST orders via ?action=order
if ($method === 'POST' && $action === 'order') {
    // handled below — unreachable, merged into POST
}

// PUT — add medical order
if ($method === 'PUT' && $action === 'order') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    foreach (['consultation_id','visit_id','patient_id','order_type','description'] as $f) {
        if (empty($input[$f])) error("Field '$f' required", 422);
    }
    consult_require_open($pdo, $input['visit_id']);
    $pdo->prepare("INSERT INTO medical_orders (consultation_id,visit_id,patient_id,order_type,description,details,ordered_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([(int)$input['consultation_id'],(int)$input['visit_id'],(int)$input['patient_id'],$input['order_type'],trim($input['description']),trim($input['details']??''),cg_uid() ?: ($input['ordered_by']??null)]);
    success(['id'=>(int)$pdo->lastInsertId()], 'Order added');
}

// DELETE order
if ($method === 'DELETE') {
    if (!$id) error('ID required', 422);
    $action2 = $_GET['action'] ?? '';
    if ($action2 === 'order') {
        $lockStmt = $pdo->prepare('SELECT visit_id FROM medical_orders WHERE id = ?');
        $lockStmt->execute([$id]);
        $orderVisit = (int)$lockStmt->fetchColumn();
        if ($orderVisit) record_require_unlocked($pdo, 'visit', $orderVisit);
        record_require_unlocked($pdo, 'lab_order', $id);
        $g = cg_guard($pdo, 'order', $id, true); // who ordered it, while the visit is open
        $pdo->prepare("DELETE FROM medical_orders WHERE id=?")->execute([$id]);
        cg_done($pdo, $g, 'order', $id, ['order' => $id], null);
    } else {
        $lockStmt = $pdo->prepare('SELECT visit_id FROM consultations WHERE id = ?');
        $lockStmt->execute([$id]);
        $consultVisit = (int)$lockStmt->fetchColumn();
        if ($consultVisit) record_require_unlocked($pdo, 'visit', $consultVisit);
        // A whole consultation: only while the visit is open and only when everything in it was written by the caller
        cg_require_open($pdo, $consultVisit, 'delete its consultation');
        $others = $pdo->prepare("SELECT (SELECT COUNT(*) FROM consultation_field_owners WHERE consultation_id = ? AND (user_id IS NULL OR user_id <> ?))
                                      + (SELECT COUNT(*) FROM consultation_field_entries WHERE consultation_id = ? AND author_id <> ?)");
        $others->execute([$id, cg_uid(), $id, cg_uid()]);
        if ((int)$others->fetchColumn() > 0) cg_fail($pdo, 'This consultation holds notes written by other people, so it cannot be deleted.', 403, ['code' => 'not_author']);
        $pdo->prepare("DELETE FROM consultation_field_entries WHERE consultation_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM consultation_field_owners WHERE consultation_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM consultations WHERE id=?")->execute([$id]);
    }
    success(null, 'Deleted');
}

// ===== SCHEDULE TIMETABLE =====
if ($method === 'GET' && $action === 'schedule') {
    $date = $_GET['date'] ?? date('Y-m-d');
    
    // Ensure table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS nursing_schedule (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        visit_id INT,
        schedule_type VARCHAR(50) DEFAULT 'medication',
        description VARCHAR(255) NOT NULL,
        frequency VARCHAR(50),
        scheduled_times JSON,
        administered_times JSON,
        start_date DATE NOT NULL,
        end_date DATE,
        notes TEXT,
        created_by INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $stmt = $pdo->prepare("
        SELECT ns.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name
        FROM nursing_schedule ns
        JOIN patients p ON p.id=ns.patient_id
        WHERE ns.start_date <= ? AND (ns.end_date IS NULL OR ns.end_date >= ?)
        ORDER BY ns.patient_id, ns.schedule_type, ns.description
    ");
    $stmt->execute([$date, $date]);
    $schedules = $stmt->fetchAll();
    
    // For each schedule, get today's administered times
    foreach ($schedules as &$s) {
        $admStmt = $pdo->prepare("SELECT administered_at FROM nursing_schedule_log WHERE schedule_id=? AND DATE(administered_at)=?");
        $admStmt->execute([$s['id'], $date]);
        $admTimes = $admStmt->fetchAll(PDO::FETCH_COLUMN);
        $s['administered_times'] = json_encode(array_map(function($t){return date('H:i',strtotime($t));}, $admTimes));
    }
    success($schedules);
}

if ($method === 'POST' && $action === 'schedule_save') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $patientId = (int)($input['patient_id'] ?? 0);
    $visitId = !empty($input['visit_id']) ? (int)$input['visit_id'] : null;
    $type = $input['schedule_type'] ?? 'medication';
    $desc = trim($input['description'] ?? '');
    $freq = $input['frequency'] ?? 'once';
    $times = $input['scheduled_times'] ?? '["08:00"]';
    $startDate = $input['start_date'] ?? date('Y-m-d');
    $endDate = !empty($input['end_date']) ? $input['end_date'] : null;
    $notes = $input['notes'] ?? '';
    
    if (!$patientId || !$desc) error('Patient and description required', 422);
    
    // Ensure table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS nursing_schedule (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        visit_id INT,
        schedule_type VARCHAR(50) DEFAULT 'medication',
        description VARCHAR(255) NOT NULL,
        frequency VARCHAR(50),
        scheduled_times JSON,
        administered_times JSON,
        start_date DATE NOT NULL,
        end_date DATE,
        notes TEXT,
        created_by INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $stmt = $pdo->prepare("INSERT INTO nursing_schedule (patient_id, visit_id, schedule_type, description, frequency, scheduled_times, start_date, end_date, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)");
    $stmt->execute([$patientId, $visitId, $type, $desc, $freq, $times, $startDate, $endDate, $notes, $_SESSION['user_id'] ?? null]);
    success(['id' => (int)$pdo->lastInsertId()], 'Schedule created');
}

if ($method === 'POST' && $action === 'schedule_administer') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $schedId = (int)($input['schedule_id'] ?? 0);
    $timeSlot = $input['time_slot'] ?? '';
    if (!$schedId) error('schedule_id required', 422);
    
    // Ensure log table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS nursing_schedule_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        schedule_id INT NOT NULL,
        administered_at DATETIME NOT NULL,
        administered_by INT,
        notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    // Record administration
    $adminTime = date('Y-m-d') . ' ' . ($timeSlot ?: date('H:i')) . ':00';
    $pdo->prepare("INSERT INTO nursing_schedule_log (schedule_id, administered_at, administered_by) VALUES (?,?,?)")
        ->execute([$schedId, $adminTime, $_SESSION['user_id'] ?? null]);
    success(null, 'Marked as administered');
}

// ============================================================
// EDIT CONSULTATION ORDER ITEM (When visit is not completed)
// ============================================================
if ($method === 'POST' && $action === 'edit_order_item') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $itemType = $input['item_type'] ?? '';
    $itemId = (int)($input['item_id'] ?? 0);
    $newQty = max(1, (float)($input['quantity'] ?? 1));
    $dosage = trim($input['dosage'] ?? '');
    $frequency = trim($input['frequency'] ?? '');
    $duration = trim($input['duration'] ?? '');
    $notes = trim($input['notes'] ?? '');

    if (!$visitId || !$itemId || !$itemType) error('visit_id, item_type, and item_id required', 422);

    $vStmt = $pdo->prepare("SELECT status FROM visits WHERE id = ?");
    $vStmt->execute([$visitId]);
    $visitStatus = $vStmt->fetchColumn();
    if (!$visitStatus) error('Visit not found', 404);
    if (!in_array($itemType, ['pharmacy', 'lab', 'procedure', 'imaging'], true)) error('Unknown item type', 422);
    if ($itemType === 'pharmacy') inv_link_cols($pdo); // before the transaction (may ALTER)
    $billOpen = cg_order_bill_open($pdo, $itemType, $itemId); // invoice not paid (pending / payment reverted): editable even on a finished visit
    if ($visitStatus === 'completed' && !$billOpen) error('Cannot edit item: this visit is already completed.', 403);

    $pdo->beginTransaction();
    $og = cg_guard($pdo, 'order_item_' . $itemType, $itemId, false, null, $billOpen); // only who ordered it
    try {
        if ($itemType === 'pharmacy') {
            $piStmt = $pdo->prepare("SELECT pi.*, p.visit_id, p.created_at AS rx_created_at, i.name AS item_name FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id WHERE pi.id = ? AND p.visit_id = ?");
            $piStmt->execute([$itemId, $visitId]);
            $pi = $piStmt->fetch();
            if (!$pi) error('Prescription item not found', 404);
            rx_block_lower_dispensed($pi, $newQty);
            $invItem = rx_item_invoice_line($pdo, $pi, $visitId); // found before the item changes (matching uses its old quantity)

            $updateFields = ["quantity = ?"];
            $params = [$newQty];
            if ($dosage) { $updateFields[] = "dosage = ?"; $params[] = $dosage; }
            if ($frequency) { $updateFields[] = "frequency = ?"; $params[] = $frequency; }
            if ($duration) { $updateFields[] = "duration = ?"; $params[] = $duration; }
            if ($notes) { $updateFields[] = "instructions = ?"; $params[] = $notes; }
            $params[] = $itemId;
            $pdo->prepare("UPDATE pharmacy_prescription_items SET " . implode(', ', $updateFields) . " WHERE id = ?")->execute($params);

            if ($invItem) {
                record_require_unlocked($pdo, 'invoice', (int)$invItem['invoice_id']);
                $unitPrice = (float)$invItem['unit_price'];
                $discount = (float)$invItem['discount'];
                $newTotal = max(0, ($newQty * $unitPrice) - $discount);
                order_confirm_raise($pdo, (int)$invItem['invoice_id'], (float)$invItem['total'], $newTotal, !empty($input['confirm_raise']));
                $pdo->prepare("UPDATE invoice_items SET quantity = ?, total = ? WHERE id = ?")
                    ->execute([(int)$newQty, $newTotal, (int)$invItem['id']]);
                if (inv_link_cols($pdo)) $pdo->prepare("UPDATE invoice_items SET source_type = 'rx_item', source_id = ? WHERE id = ?")->execute([$itemId, (int)$invItem['id']]); // matched once: linked from now on
                syncInvoiceAndJournal($pdo, (int)$invItem['invoice_id']); // refuses to reduce a paid invoice
            }
            log_activity($pdo, 'UPDATE', 'consultations', 'Edited prescription item #' . $itemId . ' quantity to ' . $newQty . ' for visit #' . $visitId, $visitId, null);
        } elseif ($itemType === 'lab') {
            $pdo->prepare("UPDATE medical_orders SET details = ? WHERE id = ? AND visit_id = ?")
                ->execute([$notes, $itemId, $visitId]);
            log_activity($pdo, 'UPDATE', 'consultations', 'Edited lab order #' . $itemId . ' for visit #' . $visitId, $visitId, null);
        } elseif ($itemType === 'procedure' || $itemType === 'imaging') {
            $iiStmt = $pdo->prepare("SELECT ii.*, i.id AS invoice_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ? AND i.visit_id = ?");
            $iiStmt->execute([$itemId, $visitId]);
            $invItem = $iiStmt->fetch();
            if (!$invItem) error('Invoice item not found', 404);

            $unitPrice = (float)$invItem['unit_price'];
            $discount = (float)$invItem['discount'];
            $newTotal = max(0, ($newQty * $unitPrice) - $discount);
            order_confirm_raise($pdo, (int)$invItem['invoice_id'], (float)$invItem['total'], $newTotal, !empty($input['confirm_raise']));
            $pdo->prepare("UPDATE invoice_items SET quantity = ?, total = ? WHERE id = ?")
                ->execute([(int)$newQty, $newTotal, $itemId]);
            syncInvoiceAndJournal($pdo, (int)$invItem['invoice_id']);
            log_activity($pdo, 'UPDATE', 'consultations', 'Edited ' . $itemType . ' item #' . $itemId . ' quantity to ' . $newQty . ' for visit #' . $visitId, $visitId, null);
        }

        cg_done($pdo, $og, 'order_item_' . $itemType, $itemId, ['item' => $itemId], ['quantity' => $newQty, 'dosage' => $dosage, 'frequency' => $frequency, 'duration' => $duration, 'notes' => $notes]);
        $pdo->commit();
        success(null, 'Item updated successfully');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to update item: ' . $e->getMessage());
    }
}

// ============================================================
// DELETE CONSULTATION ORDER ITEM (When visit is not completed)
// ============================================================
// POST — admin only: delete every pending (ordered / in progress) lab order of a visit. No visit/lock/billing restrictions; logged.
if ($method === 'POST' && $action === 'delete_order_item') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $itemType = $input['item_type'] ?? '';
    $itemId = (int)($input['item_id'] ?? 0);

    if (!$visitId || !$itemId || !$itemType) error('visit_id, item_type, and item_id required', 422);

    $vStmt = $pdo->prepare("SELECT status FROM visits WHERE id = ?");
    $vStmt->execute([$visitId]);
    $visitStatus = $vStmt->fetchColumn();
    if (!$visitStatus) error('Visit not found', 404);
    record_require_unlocked($pdo, 'visit', $visitId);
    if (!in_array($itemType, ['pharmacy', 'lab', 'procedure', 'imaging'], true)) error('Unknown item type', 422);
    if ($itemType === 'pharmacy') inv_link_cols($pdo); // before the transaction (may ALTER)
    $billOpen = cg_order_bill_open($pdo, $itemType, $itemId); // invoice not paid (pending / payment reverted): removable even on a finished visit
    if ($visitStatus === 'completed' && !$billOpen) error('Cannot delete items: this visit is already completed.', 403);
    if ($billOpen && empty($input['confirm_last'])) { // last item on its invoice: the whole invoice goes with it, so ask first
        $li = $pdo->prepare("SELECT i.invoice_no, (SELECT COUNT(*) FROM invoice_items x WHERE x.invoice_id = i.id) AS n,
            (SELECT COALESCE(SUM(pr.amount_paid), 0) FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status = 'reversed') AS reverted FROM invoices i WHERE i.id = ?");
        $li->execute([cg_order_invoice_id($pdo, $itemType, $itemId)]);
        $li = $li->fetch();
        if ($li && (int)$li['n'] === 1) jsonResponse(['success' => false, 'needs_confirm' => true, 'message' => 'This is the only item on invoice ' . $li['invoice_no'] . '. Deleting it removes the whole invoice'
            . ((float)$li['reverted'] > 0 ? ' and its record of ' . number_format((float)$li['reverted']) . ' RWF reverted payment' : '') . '.'
            . ($itemType === 'lab' ? '' : ' To change only the quantity, press Cancel and use Edit.')], 409);
    }

    $pdo->beginTransaction();
    $og = cg_guard($pdo, 'order_item_' . $itemType, $itemId, true, null, $billOpen); // only who ordered it, while the visit is open or its bill is unpaid
    cg_done($pdo, $og, 'order_item_' . $itemType, $itemId, ['item' => $itemId, 'label' => $og['label'] ?? ''], null);
    try {
        if ($itemType === 'pharmacy') {
            $piStmt = $pdo->prepare("SELECT pi.*, p.visit_id, p.created_at AS rx_created_at, i.name AS item_name FROM pharmacy_prescription_items pi JOIN pharmacy_prescriptions p ON p.id = pi.prescription_id LEFT JOIN items i ON i.id = pi.item_id WHERE pi.id = ? AND p.visit_id = ?");
            $piStmt->execute([$itemId, $visitId]);
            $pi = $piStmt->fetch();
            if (!$pi) error('Prescription item not found', 404);

            $rxId = (int)$pi['prescription_id'];
            $medName = $pi['item_name'] ?: $pi['instructions'];
            if (($pi['status'] ?? '') === 'dispensed') error('Dispensed medicines cannot be deleted; use a return or correction workflow', 409);
            $invItem = rx_item_invoice_line($pdo, $pi, $visitId); // the exact line this item was billed on

            $pdo->prepare("DELETE FROM pharmacy_prescription_items WHERE id = ?")->execute([$itemId]);

            $chkRx = $pdo->prepare("SELECT COUNT(*) FROM pharmacy_prescription_items WHERE prescription_id = ?");
            $chkRx->execute([$rxId]);
            if ((int)$chkRx->fetchColumn() === 0) {
                $pdo->prepare("DELETE FROM pharmacy_prescriptions WHERE id = ?")->execute([$rxId]);
            }

            if ($invItem) {
                $invId = (int)$invItem['invoice_id'];
                record_require_unlocked($pdo, 'invoice', $invId);
                $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([(int)$invItem['id']]);
                syncInvoiceAndJournal($pdo, $invId); // refuses (rolls back) if the invoice is paid; an emptied invoice is removed
            }
            log_activity($pdo, 'DELETE', 'consultations', 'Deleted prescription item: ' . $medName . ' for visit #' . $visitId
                . ($invItem ? ' (invoice line #' . (int)$invItem['id'] . ' removed)' : ' (no invoice line found)'), $visitId, null);
        } elseif ($itemType === 'lab') {
            $moStmt = $pdo->prepare("SELECT * FROM medical_orders WHERE id = ? AND visit_id = ?");
            $moStmt->execute([$itemId, $visitId]);
            $mo = $moStmt->fetch();
            if (!$mo) error('Lab order not found', 404);

            $testName = $mo['description'];
            $pdo->prepare("DELETE FROM medical_orders WHERE id = ?")->execute([$itemId]);

            // The order's own bill line (medical_orders.invoice_item_id, set by linkVisitOrders): exact even when the same test was ordered twice
            $invItem = null;
            if (!empty($mo['invoice_item_id'])) {
                $lk = $pdo->prepare("SELECT ii.id, ii.invoice_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ? AND i.visit_id = ?");
                $lk->execute([(int)$mo['invoice_item_id'], $visitId]);
                $invItem = $lk->fetch() ?: null;
            }
            if (!$invItem) { // older unlinked order: newest same-name line that no other order is linked to
                $invItemStmt = $pdo->prepare("
                    SELECT ii.id, ii.invoice_id
                    FROM invoice_items ii
                    JOIN invoices i ON i.id = ii.invoice_id
                    WHERE i.visit_id = ? AND ii.category IN ('lab','laboratory')
                      AND (ii.description LIKE ? OR ii.description LIKE ?)
                      " . (array_key_exists('invoice_item_id', $mo) ? "AND NOT EXISTS (SELECT 1 FROM medical_orders o2 WHERE o2.invoice_item_id = ii.id)" : '') . "
                    ORDER BY ii.id DESC LIMIT 1
                ");
                $invItemStmt->execute([$visitId, '%' . $testName . '%', $testName]);
                $invItem = $invItemStmt->fetch() ?: null;
            }
            if ($invItem) {
                $invId = (int)$invItem['invoice_id'];
                record_require_unlocked($pdo, 'invoice', $invId);
                $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([(int)$invItem['id']]);
                syncInvoiceAndJournal($pdo, $invId);
            }
            log_activity($pdo, 'DELETE', 'consultations', 'Deleted lab order: ' . $testName . ' for visit #' . $visitId, $visitId, null);
        } elseif ($itemType === 'procedure' || $itemType === 'imaging') {
            $iiStmt = $pdo->prepare("SELECT ii.*, i.id AS invoice_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ? AND i.visit_id = ?");
            $iiStmt->execute([$itemId, $visitId]);
            $invItem = $iiStmt->fetch();
            if (!$invItem) error('Invoice item not found', 404);

            $invId = (int)$invItem['invoice_id'];
            $desc = $invItem['description'];
            record_require_unlocked($pdo, 'invoice', $invId);
            $pdo->prepare("DELETE FROM invoice_items WHERE id = ?")->execute([$itemId]);

            if ($itemType === 'imaging') {
                $pdo->prepare("DELETE FROM medical_orders WHERE visit_id = ? AND order_type = 'radiology' AND description LIKE ? LIMIT 1")
                    ->execute([$visitId, '%' . $desc . '%']);
            }

            syncInvoiceAndJournal($pdo, $invId);
            log_activity($pdo, 'DELETE', 'consultations', 'Deleted ' . $itemType . ' item: ' . $desc . ' for visit #' . $visitId, $visitId, null);
        }

        $pdo->commit();
        success(null, 'Item deleted successfully');
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to delete item: ' . $e->getMessage());
    }
}

// POST — doctor fills vital signs the nurse left empty (insert only; existing values need an approved correction)
if ($method === 'POST' && $action === 'add_vitals') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $patientId = (int)($input['patient_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$visitId || !$patientId || empty($input['readings'])) error('visit_id, patient_id and readings required', 422);
    consult_require_open($pdo, $visitId);
    vital_check_readings($pdo, (array)$input['readings']);
    $exists = $pdo->prepare("SELECT 1 FROM vital_signs_records WHERE visit_id = ? AND vital_sign_id = ? LIMIT 1");
    $name = $pdo->prepare("SELECT name FROM vital_signs_settings WHERE id = ? AND status = 'active'");
    $ins = $pdo->prepare("INSERT INTO vital_signs_records (visit_id, patient_id, vital_sign_id, value, recorded_by) VALUES (?,?,?,?,?)");
    $added = [];
    foreach ((array)$input['readings'] as $r) {
        $sid = (int)($r['vital_sign_id'] ?? 0);
        $val = trim((string)($r['value'] ?? ''));
        if (!$sid || $val === '' || strlen($val) > 100) continue;
        $exists->execute([$visitId, $sid]);
        if ($exists->fetchColumn()) continue;
        $name->execute([$sid]);
        if (!($n = $name->fetchColumn())) continue;
        $ins->execute([$visitId, $patientId, $sid, $val, $uid ?: null]);
        $added[] = $n . ': ' . $val;
    }
    if (!$added) error('Nothing to save (values already recorded need an approved correction)', 422);
    log_activity($pdo, 'CREATE', 'consultations', 'Vital signs added by doctor for visit #' . $visitId . ' | ' . implode(', ', $added), $visitId, null);
    consult_event($pdo, $visitId, 'Vital signs added', implode(', ', $added));
    success(['added' => count($added)], 'Vital signs saved');
}

// POST — another doctor opens a file (e.g. to read results and finish it): record them once per visit
if ($method === 'POST' && $action === 'touch') {
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($input['visit_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$visitId || !$uid) error('visit_id required', 422);
    $seen = $pdo->prepare("SELECT 1 FROM consultation_events WHERE visit_id = ? AND user_id = ? LIMIT 1");
    $seen->execute([$visitId, $uid]);
    if (!$seen->fetchColumn()) consult_event($pdo, $visitId, 'Opened the file');
    success(null);
}

// POST — apply an admin-approved correction (diagnosis, lab/imaging order result, vital sign).
// The approved edit_request is consumed; before/after goes to edit_audit_log and activity_log.
if ($method === 'POST' && $action === 'edit_record') {
    require_once __DIR__ . '/../../includes/edit_audit_schema.php';
    edit_audit_boot($pdo);
    $input = $GLOBALS['_parsed_input'] ?? json_decode(file_get_contents('php://input'), true) ?? [];
    $type = $input['entity_type'] ?? '';
    $eid = (int)($input['entity_id'] ?? 0);
    $reqId = (int)($input['edit_request_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!in_array($type, ['consult_diagnosis', 'consult_order', 'consult_vital'], true) || !$eid || !$reqId) error('entity_type, entity_id and edit_request_id required', 422);

    $erStmt = $pdo->prepare("SELECT er.*, TRIM(CONCAT(u.first_name,' ',u.last_name)) AS reviewer FROM edit_requests er LEFT JOIN users u ON u.id = er.reviewed_by WHERE er.id = ? AND er.entity_type = ? AND er.entity_id = ? AND er.status = 'approved'");
    $erStmt->execute([$reqId, $type, $eid]);
    $er = $erStmt->fetch();
    if (!$er) error('Edit request is not approved', 403);
    if ($uid && (int)$er['requested_by'] !== $uid) error('Only the requester can apply this approved edit', 403);

    if ($type === 'consult_diagnosis') {
        $st = $pdo->prepare("SELECT id, visit_id, diagnosis, differential_diagnosis FROM consultations WHERE id = ?");
        $table = 'consultations'; $fields = ['diagnosis', 'differential_diagnosis'];
        $label = 'Diagnosis';
    } elseif ($type === 'consult_order') {
        $st = $pdo->prepare("SELECT id, visit_id, description, result, details FROM medical_orders WHERE id = ?");
        $table = 'medical_orders'; $fields = ['result', 'details'];
        $label = 'Order';
    } else {
        $st = $pdo->prepare("SELECT vr.id, vr.visit_id, vr.value, vs.name AS sign_name FROM vital_signs_records vr JOIN vital_signs_settings vs ON vs.id = vr.vital_sign_id WHERE vr.id = ?");
        $table = 'vital_signs_records'; $fields = ['value'];
        $label = 'Vital sign';
    }
    $st->execute([$eid]);
    $before = $st->fetch();
    if (!$before) error('Record not found', 404);

    $sets = []; $params = []; $changes = []; $after = $before;
    foreach ($fields as $f) {
        if (!array_key_exists($f, $input)) continue;
        $new = trim((string)$input[$f]);
        if ($new === trim((string)$before[$f])) continue;
        if ($type === 'consult_diagnosis' && $f === 'diagnosis' && $new === '') error('Diagnosis cannot be empty', 422);
        if ($type === 'consult_vital' && ($new === '' || strlen($new) > 100)) error('Invalid value', 422);
        $sets[] = "$f = ?"; $params[] = $new === '' ? null : $new;
        $changes[] = $f . ': "' . $before[$f] . '" → "' . $new . '"';
        $after[$f] = $new;
    }
    if (!$sets) error('No changes to save', 422);

    $visitId = (int)$before['visit_id'];
    $name = $label . ($type === 'consult_vital' ? ' ' . $before['sign_name'] : ($type === 'consult_order' ? ' ' . $before['description'] : '')) . ' — visit #' . $visitId;
    $pdo->beginTransaction();
    try {
        $params[] = $eid;
        $pdo->prepare("UPDATE $table SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        $pdo->prepare("INSERT INTO edit_audit_log (entity_type, entity_id, entity_name, edit_request_id, data_before, data_after, changed_fields, edited_by, reason) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$type, $eid, $name, $reqId, json_encode($before), json_encode($after), implode("\n", $changes), $uid ?: null,
                substr('Approved edit request #' . $reqId . ' (approved by ' . ($er['reviewer'] ?: 'admin') . '): ' . $er['reason'], 0, 255)]);
        $pdo->prepare("DELETE FROM edit_requests WHERE id = ?")->execute([$reqId]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        error('Failed to apply edit: ' . $e->getMessage());
    }
    log_activity($pdo, 'UPDATE', 'consultations', 'Approved correction (' . $name . ') | ' . implode(' | ', $changes), $visitId, null);
    consult_event($pdo, $visitId, 'Correction applied: ' . $name, implode(' | ', $changes));
    success(null, 'Correction saved and logged');
}

error('Method not allowed', 405);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error('DB error: '.$e->getMessage(), 500);
}
?>

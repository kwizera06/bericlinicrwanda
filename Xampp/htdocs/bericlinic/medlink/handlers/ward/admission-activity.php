<?php
// handlers/ward/admission-activity.php: included by ward-management.php for the View modal on ward.php?sub=admitted.
// Admins and doctors edit / delete what was done to an admitted patient (nursing records + billed invoice lines).
// Editing or deleting keeps the invoice in step (recalcInvoice / removeInvoiceItem), so Invoicing shows the change.
// Uses $pdo, $method, $action and success()/error() from ward-management.php. Every path ends in success()/error() (exit).

const ACT_NR_TYPES  = ['medication','injection','vitals','procedure','note','service'];                 // nursing_records.record_type
const ACT_INV_TYPES = ['consultation','lab','pharmacy','procedure','radiology','nursing','accommodation']; // invoice_items.category

foreach (['finance_posting','billing-calc','activity_log','tariff','record_lock','clinical_guard'] as $f) require_once __DIR__ . "/../../includes/$f.php";
cg_boot($pdo);
// Nursing records here belong to who recorded them (clinical_guard): only they change them, never once the visit is closed.
// Billed lines (kind inv): admins, doctors and whoever added the line; frozen too once the visit is closed.

/** Doctors may change any billed line; the admin only the lines they added themselves (no admin override). */
function actCanEdit(PDO $pdo): bool {
    if (isUserAdmin($pdo)) return false;
    $st = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?");
    $st->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return in_array('doctor', array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}
/** Insurer company id for a visit (visits.insurance_id is a patient_insurance id or a company id), null for self-pay. */
function actVisitCompany(PDO $pdo, int $visitId): ?int {
    $st = $pdo->prepare("SELECT patient_id, payment_type, insurance_id FROM visits WHERE id=?");
    $st->execute([$visitId]);
    $v = $st->fetch();
    if (!$v || $v['payment_type'] !== 'insurance' || !$v['insurance_id']) return null;
    $co = $pdo->prepare("SELECT company_id FROM patient_insurance WHERE id=? AND patient_id=?");
    $co->execute([(int)$v['insurance_id'], (int)$v['patient_id']]);
    return (int)($co->fetchColumn() ?: $v['insurance_id']);
}
/** Refuse changes to a line whose invoice is paid / cancelled / has payments or is locked. */
function actGuardInvoice(PDO $pdo, int $invoiceId): void {
    if (!$invoiceId) return;
    $st = $pdo->prepare("SELECT invoice_no, status, paid_amount, (SELECT COUNT(*) FROM payment_records pr WHERE pr.invoice_id=invoices.id AND pr.status='completed') AS pays FROM invoices WHERE id=?");
    $st->execute([$invoiceId]);
    $i = $st->fetch();
    if (!$i) return;
    if ($i['status'] === 'paid' || $i['status'] === 'cancelled' || (float)$i['paid_amount'] > 0 || (int)$i['pays'] > 0)
        throw new RuntimeException("Invoice {$i['invoice_no']} is {$i['status']} or has payments: it can no longer be changed here.");
    record_require_unlocked($pdo, 'invoice', $invoiceId);
}
function actDate($v): string {
    $ts = strtotime((string)$v);
    if (!$ts || $ts > time() + 60) error('Date must be valid and not in the future', 422);
    return date('Y-m-d H:i:s', $ts);
}
/** drug (items) / service (service_catalog) / none, by type */
function actFamily(string $type): string {
    return in_array($type, ['medication','injection','pharmacy'], true) ? 'drug' : (in_array($type, ['vitals','note'], true) ? 'none' : 'service');
}
/** [item_id, service_id]: a picked suggestion wins; unchanged text keeps the old link; otherwise free text (no link). */
function actLink(PDO $pdo, string $type, ?int $ref, bool $textChanged, ?int $oldItem, ?int $oldService): array {
    $fam = actFamily($type);
    if ($fam === 'none') return [null, null];
    if ($ref) {
        $q = $pdo->prepare($fam === 'drug' ? "SELECT COUNT(*) FROM items WHERE id=?" : "SELECT COUNT(*) FROM service_catalog WHERE id=?");
        $q->execute([$ref]);
        if (!$q->fetchColumn()) error('The selected suggestion no longer exists', 422);
        return $fam === 'drug' ? [$ref, null] : [null, $ref];
    }
    if (!$textChanged) return $fam === 'drug' ? [$oldItem, null] : [null, $oldService];
    return [null, null];
}

/** Who added a billed line: the one who ordered it, else who added it, else who made its invoice. */
function actLineAuthor(PDO $pdo, int $lineId): int {
    // a line billed by a nursing record is changed through that record (kind nr), never on its own
    $q = $pdo->prepare("SELECT IF(EXISTS (SELECT 1 FROM nursing_records nr WHERE nr.invoice_id = ii.invoice_id), 0,
                               COALESCE(ii.ordered_by, IF(ii.added_by REGEXP '^[0-9]+$', ii.added_by, NULL), inv.created_by))
                        FROM invoice_items ii JOIN invoices inv ON inv.id = ii.invoice_id WHERE ii.id = ?");
    $q->execute([$lineId]);
    return (int)$q->fetchColumn();
}

$actBody = $method === 'PUT' ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];
$actKind = (string)($method === 'PUT' ? ($actBody['kind'] ?? '') : ($_GET['kind'] ?? ''));
// Billed lines: doctors, or whoever added the line (the admin too: only their own lines) (a nurse removes the medicine she gave by mistake)
if ($method !== 'GET' && $actKind !== 'nr' && !actCanEdit($pdo)) {
    $lineId = (int)($method === 'PUT' ? ($actBody['id'] ?? 0) : ($_GET['id'] ?? 0));
    if (!$lineId || actLineAuthor($pdo, $lineId) !== cg_uid())
        error('Only a doctor or whoever added this line can edit or delete it.', 403);
}

// ---- GET: rows with ids for the View modal ----
if ($action === 'admission_activity') {
    $visitId = (int)($_GET['visit_id'] ?? 0);
    if (!$visitId) error('visit_id required', 422);
    $rows = [];
    $nrSt = $pdo->prepare("SELECT nr.id, nr.record_type, nr.description, nr.quantity, nr.unit_price, nr.invoice_id,
            COALESCE(nr.administered_at, nr.created_at) AS at, nr.administered_by AS by_id, TRIM(CONCAT(u.first_name,' ',u.last_name)) AS by_name,
            inv.invoice_no, inv.status AS inv_status, inv.paid_amount
        FROM nursing_records nr LEFT JOIN users u ON u.id=nr.administered_by LEFT JOIN invoices inv ON inv.id=nr.invoice_id
        WHERE nr.visit_id=?");
    $nrSt->execute([$visitId]);
    foreach ($nrSt->fetchAll() as $r) {
        $qty = (float)$r['quantity']; $unit = (float)$r['unit_price'];
        if ($r['invoice_id']) { // what was really billed (insurer price) wins over what the nurse typed
            $l = $pdo->prepare("SELECT quantity, unit_price FROM invoice_items WHERE invoice_id=? ORDER BY id LIMIT 1");
            $l->execute([$r['invoice_id']]);
            if ($line = $l->fetch()) { $qty = (float)$line['quantity']; $unit = (float)$line['unit_price']; }
        }
        $rows[] = ['kind'=>'nr','id'=>(int)$r['id'],'type'=>$r['record_type'],'at'=>$r['at'],'description'=>$r['description'],'quantity'=>$qty,'unit_price'=>$unit,
            'total'=>round($qty*$unit,2),'by_id'=>$r['by_id']?(int)$r['by_id']:null,'by_name'=>$r['by_name'],'invoice_no'=>$r['invoice_no'],'billed'=>(bool)$r['invoice_id'],
            'locked'=>$r['invoice_id'] && ($r['inv_status']==='paid' || $r['inv_status']==='cancelled' || (float)$r['paid_amount']>0)];
    }
    $iiSt = $pdo->prepare("SELECT ii.id, ii.category, ii.description, ii.quantity, ii.unit_price, ii.total, ii.added_at AS at,
            COALESCE(ii.ordered_by, IF(ii.added_by REGEXP '^[0-9]+$', ii.added_by, NULL), inv.created_by) AS by_id, TRIM(CONCAT(u.first_name,' ',u.last_name)) AS by_name,
            inv.invoice_no, inv.status AS inv_status, inv.paid_amount
        FROM invoice_items ii JOIN invoices inv ON inv.id=ii.invoice_id LEFT JOIN users u ON u.id=COALESCE(ii.ordered_by, IF(ii.added_by REGEXP '^[0-9]+$', ii.added_by, NULL), inv.created_by)
        WHERE inv.visit_id=? AND inv.status<>'cancelled'
          AND ii.invoice_id NOT IN (SELECT invoice_id FROM nursing_records WHERE visit_id=? AND invoice_id IS NOT NULL)");
    $iiSt->execute([$visitId, $visitId]);
    foreach ($iiSt->fetchAll() as $r) {
        $rows[] = ['kind'=>'inv','id'=>(int)$r['id'],'type'=>$r['category'],'at'=>$r['at'],'description'=>$r['description'],'quantity'=>(float)$r['quantity'],'unit_price'=>(float)$r['unit_price'],
            'total'=>(float)$r['total'],'by_id'=>$r['by_id']?(int)$r['by_id']:null,'by_name'=>$r['by_name'],'invoice_no'=>$r['invoice_no'],'billed'=>true,
            'locked'=>$r['inv_status']==='paid' || (float)$r['paid_amount']>0];
    }
    usort($rows, fn($a, $b) => strcmp((string)$a['at'], (string)$b['at']));
    // Per row: may the signed-in user change it? Own nursing records; billed lines for doctors or whoever added them (admin: own lines only); nothing on a closed visit
    $closed = cg_visit_closed($pdo, $visitId); $me = cg_uid(); $roleEdit = actCanEdit($pdo);
    foreach ($rows as &$r) $r['can_edit'] = !$closed && !$r['locked'] && ($r['kind'] === 'nr' ? $r['by_id'] === $me : ($roleEdit || $r['by_id'] === $me));
    unset($r);
    success(['rows'=>$rows, 'can_edit'=>!$closed, 'visit_closed'=>$closed, 'me'=>$me, 'types'=>['nr'=>ACT_NR_TYPES, 'inv'=>ACT_INV_TYPES]]);
}

// ---- GET: suggestions for the Details input (drugs from items, everything else from service_catalog) ----
if ($action === 'act_catalog') {
    $type = (string)($_GET['type'] ?? ''); $q = trim((string)($_GET['q'] ?? '')); $visitId = (int)($_GET['visit_id'] ?? 0);
    if (mb_strlen($q) < 2) success([]);
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $co = $visitId ? actVisitCompany($pdo, $visitId) : null;
    $out = [];
    if (actFamily($type) === 'drug') {
        $st = $pdo->prepare("SELECT id, name, item_code, selling_price FROM items WHERE is_active=1 AND " . itemPricedSql('items') . " AND (name LIKE ? OR generic_name LIKE ? OR item_code LIKE ?) ORDER BY name LIMIT 15");   // nothing without a price
        $st->execute([$like, $like, $like]);
        foreach ($st->fetchAll() as $r) {
            $price = (float)$r['selling_price'];
            if ($co) {
                $ip = $pdo->prepare("SELECT price FROM item_insurance_prices WHERE insurance_id=? AND item_id=?");
                $ip->execute([$co, $r['id']]);
                $x = $ip->fetchColumn();
                if ($x !== false && (float)$x > 0) $price = (float)$x;
            }
            $out[] = ['id'=>(int)$r['id'], 'name'=>$r['name'], 'sub'=>$r['item_code'], 'price'=>$price];
        }
    } else {
        $spec = ['lab'=>"AND speciality IN ('Laboratory','BIOCHEMISTRY','Hematology','Immuno-Serology','Bacteriology','Molecular','Anatomical Pathology')",
                 'radiology'=>"AND speciality LIKE 'Imaging%'", 'consultation'=>"AND speciality='Consultation'", 'accommodation'=>"AND speciality='Hospitalization'"][$type] ?? '';
        $st = $pdo->prepare("SELECT id, procedure_name, ichi_code, speciality FROM service_catalog WHERE is_active=1 AND " . catalogPricedSql('service_catalog') . " $spec AND (procedure_name LIKE ? OR ichi_code LIKE ?) ORDER BY procedure_name LIMIT 15");
        $st->execute([$like, $like]);
        $tariff = $visitId ? visitTariff($pdo, $visitId) : 'rwanda';
        foreach ($st->fetchAll() as $r)
            $out[] = ['id'=>(int)$r['id'], 'name'=>$r['procedure_name'], 'sub'=>trim($r['ichi_code'] . ' ' . $r['speciality']), 'price'=>servicePrice($pdo, (int)$r['id'], $co, $tariff)];
    }
    success($out);
}

// ---- GET: employees for the By input ----
if ($action === 'act_staff') {
    $like = '%' . addcslashes(trim((string)($_GET['q'] ?? '')), '%_\\') . '%';
    $st = $pdo->prepare("SELECT id, TRIM(CONCAT(first_name,' ',last_name)) AS name, role FROM users
        WHERE is_active=1 AND (CONCAT(first_name,' ',last_name) LIKE ? OR username LIKE ? OR employee_id LIKE ?) ORDER BY first_name, last_name LIMIT 15");
    $st->execute([$like, $like, $like]);
    success($st->fetchAll());
}

// ---- PUT: edit one row; the invoice is recalculated ----
if ($action === 'act_update' && $method === 'PUT') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $kind = $input['kind'] ?? ''; $rid = (int)($input['id'] ?? 0);
    $type = (string)($input['type'] ?? ''); $desc = trim((string)($input['description'] ?? ''));
    $qty = (float)($input['quantity'] ?? 0); $unit = round((float)($input['unit_price'] ?? -1), 2);
    $byId = (int)($input['by_id'] ?? 0) ?: null; $ref = (int)($input['ref_id'] ?? 0) ?: null;
    $at = actDate($input['date'] ?? '');
    if (!in_array($kind, ['nr','inv'], true) || !$rid) error('kind and id required', 422);
    if ($desc === '') error('Details are required', 422);
    if ($qty <= 0) error('Quantity must be above 0', 422);
    if ($unit < 0) error('Amount must be 0 or more', 422);
    if ($byId) { $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id=?"); $u->execute([$byId]); if (!$u->fetchColumn()) error('Unknown employee', 422); }
    $pdo->beginTransaction();
    try {
        if ($kind === 'nr') {
            if (!in_array($type, ACT_NR_TYPES, true)) error('Invalid type', 422);
            $cur = $pdo->prepare("SELECT * FROM nursing_records WHERE id=? FOR UPDATE"); $cur->execute([$rid]); $c = $cur->fetch();
            if (!$c) error('Record not found', 404);
            $g = cg_guard($pdo, 'nursing_record', $rid); // its author only
            $byId = $c['administered_by'] ? (int)$c['administered_by'] : null; // who did it never changes
            $invId = (int)$c['invoice_id'];
            actGuardInvoice($pdo, $invId);
            if ($invId && actFamily($type) === 'none') error('A billed record cannot become vitals or a note. Delete it instead.', 422);
            if ($invId && $qty != floor($qty)) error('Quantity must be a whole number on a billed record', 422);
            [$itemId, $svcId] = actLink($pdo, $type, $ref, $desc !== $c['description'] || actFamily($type) !== actFamily($c['record_type']),
                $c['item_id'] ? (int)$c['item_id'] : null, $c['service_id'] ? (int)$c['service_id'] : null);
            $pdo->prepare("UPDATE nursing_records SET record_type=?, description=?, item_id=?, service_id=?, quantity=?, unit_price=?, administered_at=?, administered_by=? WHERE id=?")
                ->execute([$type, $desc, $itemId, $svcId, $qty, $unit, $at, $byId, $rid]);
            if ($invId) {
                $cat = $type === 'service' ? 'nursing' : ($type === 'procedure' ? 'procedure' : 'pharmacy');
                $pdo->prepare("UPDATE invoice_items SET description=?, category=?, item_id=?, service_id=?, quantity=?, unit_price=?, insurance_price=IF(apply_insurance=1,?,0), patient_topup=0,
                        total=GREATEST(0, ?*? - discount), added_at=?, added_by=? WHERE invoice_id=?")
                    ->execute([$desc, $cat, $itemId, $svcId, (int)$qty, $unit, $unit, (int)$qty, $unit, $at, $byId, $invId]);
                recalcInvoice($pdo, $invId);
            }
            cg_done($pdo, $g, 'nursing_record', $rid, ['record_type' => $c['record_type'], 'description' => $c['description'], 'quantity' => $c['quantity'], 'unit_price' => $c['unit_price'], 'administered_at' => $c['administered_at']],
                ['record_type' => $type, 'description' => $desc, 'quantity' => $qty, 'unit_price' => $unit, 'administered_at' => $at]);
            log_activity($pdo, 'UPDATE', 'ward', "Admission activity edited: nursing record #$rid ($type) {$c['description']} -> $desc", $rid);
        } else {
            if (!in_array($type, ACT_INV_TYPES, true)) error('Invalid type', 422);
            if ($qty != floor($qty)) error('Quantity must be a whole number on a billed line', 422);
            $cur = $pdo->prepare("SELECT ii.*, inv.visit_id FROM invoice_items ii JOIN invoices inv ON inv.id=ii.invoice_id WHERE ii.id=? FOR UPDATE"); $cur->execute([$rid]); $c = $cur->fetch();
            if (!$c) error('Line not found', 404);
            cg_require_open($pdo, (int)$c['visit_id'], 'change its billed activity');
            actGuardInvoice($pdo, (int)$c['invoice_id']);
            [$itemId, $svcId] = actLink($pdo, $type, $ref, $desc !== $c['description'] || actFamily($type) !== actFamily($c['category']),
                $c['item_id'] ? (int)$c['item_id'] : null, $c['service_id'] ? (int)$c['service_id'] : null);
            $pdo->prepare("UPDATE invoice_items SET description=?, category=?, item_id=?, service_id=?, quantity=?, unit_price=?, insurance_price=IF(apply_insurance=1,?,0), patient_topup=0,
                    total=GREATEST(0, ?*? - discount), added_at=?, added_by=? WHERE id=?")
                ->execute([$desc, $type, $itemId, $svcId, (int)$qty, $unit, $unit, (int)$qty, $unit, $at, $byId, $rid]);
            recalcInvoice($pdo, (int)$c['invoice_id']);
            log_activity($pdo, 'UPDATE', 'ward', "Admission activity edited: invoice line #$rid ({$c['category']} -> $type) {$c['description']} -> $desc, " . (int)$qty . ' x ' . number_format($unit), $rid);
        }
        $pdo->commit();
    } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 409); }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Update failed: ' . $e->getMessage(), 500); }
    success(null, 'Saved. Invoice updated.');
}

// ---- DELETE: one row; its invoice line goes too and the invoice is recalculated (cancelled when emptied) ----
if ($action === 'act_delete' && $method === 'DELETE') {
    $kind = $_GET['kind'] ?? ''; $rid = (int)($_GET['id'] ?? 0);
    if (!in_array($kind, ['nr','inv'], true) || !$rid) error('kind and id required', 422);
    $pdo->beginTransaction();
    try {
        if ($kind === 'nr') {
            $cur = $pdo->prepare("SELECT * FROM nursing_records WHERE id=? FOR UPDATE"); $cur->execute([$rid]); $c = $cur->fetch();
            if (!$c) error('Record not found', 404);
            $g = cg_guard($pdo, 'nursing_record', $rid, true); // its author only, while the visit is open
            $invId = (int)$c['invoice_id'];
            actGuardInvoice($pdo, $invId);
            $pdo->prepare("DELETE FROM nursing_records WHERE id=?")->execute([$rid]);
            cg_done($pdo, $g, 'nursing_record', $rid, ['record_type' => $c['record_type'], 'description' => $c['description'], 'quantity' => $c['quantity']], null);
            if ($invId) {
                $ids = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id=?"); $ids->execute([$invId]);
                foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $lid) removeInvoiceItem($pdo, (int)$lid);
            }
            log_activity($pdo, 'DELETE', 'ward', "Admission activity deleted: nursing record #$rid ({$c['record_type']}) {$c['description']}", $rid);
        } else {
            $cur = $pdo->prepare("SELECT ii.*, inv.visit_id FROM invoice_items ii JOIN invoices inv ON inv.id=ii.invoice_id WHERE ii.id=? FOR UPDATE"); $cur->execute([$rid]); $c = $cur->fetch();
            if (!$c) error('Line not found', 404);
            cg_require_open($pdo, (int)$c['visit_id'], 'delete its billed activity');
            actGuardInvoice($pdo, (int)$c['invoice_id']);
            if (in_array($c['category'], ['lab','radiology'], true)) { // the order must not stay in the lab / imaging queue
                $pdo->prepare("UPDATE medical_orders SET status='cancelled' WHERE visit_id=? AND order_type=? AND status IN ('ordered','in_progress') AND (description=? OR description=?)")
                    ->execute([$c['visit_id'], $c['category'], $c['description'], preg_replace('/^Lab Test\s*[—-]\s*/u', '', $c['description'])]);
            }
            removeInvoiceItem($pdo, $rid);
            log_activity($pdo, 'DELETE', 'ward', "Admission activity deleted: invoice line #$rid ({$c['category']}) {$c['description']} " . number_format((float)$c['total']) . ' RWF', $rid);
        }
        $pdo->commit();
    } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error($e->getMessage(), 409); }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Delete failed: ' . $e->getMessage(), 500); }
    success(null, 'Deleted. Invoice updated.');
}

error('Unknown action', 404);

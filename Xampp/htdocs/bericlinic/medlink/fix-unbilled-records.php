<?php
// fix-unbilled-records.php — one-time repair (admin only).
// Medicines / services recorded by nurses (Hospitalisation / observation nursing records) or in the Emergency "Add Record"
// that never reached an invoice (before the fix, a drug without a self-pay price was recorded but not billed).
// Each one is billed now at the visit payer's price: insurer's price on an insured visit, else the self-pay price.
// Opens as a preview; nothing changes until "Apply" is pressed.
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/billing-calc.php';
require_once __DIR__ . '/includes/tariff.php';
require_once __DIR__ . '/includes/finance_schema.php';
require_once __DIR__ . '/includes/finance_posting.php';

if (!isUserAdmin($pdo)) { http_response_code(403); exit('Administrators only.'); }
$csrf = $_SESSION['csrf_token'] ?? '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// Unbilled records with a drug or a service, on a visit that is not cancelled
$rows = $pdo->query("
    SELECT 'nursing' AS src, nr.id, nr.visit_id, nr.patient_id, nr.record_type AS kind, nr.item_id, nr.service_id, nr.description, nr.quantity, nr.unit_price, nr.created_at AS at
      FROM nursing_records nr JOIN visits v ON v.id = nr.visit_id
     WHERE nr.invoice_id IS NULL AND (nr.item_id IS NOT NULL OR nr.service_id IS NOT NULL) AND nr.quantity > 0 AND v.status <> 'cancelled'
    UNION ALL
    SELECT 'emergency', t.id, e.visit_id, e.patient_id, t.treatment_type, t.item_id, t.service_id, t.description, t.quantity, t.unit_price, t.administered_at
      FROM emergency_treatments t JOIN emergency_cases e ON e.id = t.case_id JOIN visits v ON v.id = e.visit_id
     WHERE t.invoice_id IS NULL AND (t.item_id IS NOT NULL OR t.service_id IS NOT NULL) AND t.quantity > 0 AND v.status <> 'cancelled' AND e.patient_id IS NOT NULL
    ORDER BY at")->fetchAll(PDO::FETCH_ASSOC);

$vq = $pdo->prepare("SELECT v.visit_no, v.payment_type, v.insurance_id, CONCAT(p.first_name,' ',p.last_name) AS patient, ic.name AS insurer
                     FROM visits v JOIN patients p ON p.id = v.patient_id LEFT JOIN insurance_companies ic ON ic.id = v.insurance_id WHERE v.id = ?");
$sell = $pdo->prepare("SELECT selling_price FROM items WHERE id = ?");
// Price for the payer: [unit price, insurer company id or 0 when the line is self-pay]
$priceOf = function (array $r, array $v) use ($pdo, $sell): array {
    $ins = (!visitForeignTariff($pdo, (int)$r['visit_id']) && !empty($v['insurance_id']) && in_array($v['payment_type'], ['insurance','mixed'], true) && (int)$v['insurance_id'] !== 13) ? (int)$v['insurance_id'] : 0;
    if ($r['item_id']) {
        if ($ins && ($ip = insurerItemPrice($pdo, (int)$r['item_id'], $ins)) !== null) return [$ip, $ins];
        $sell->execute([(int)$r['item_id']]); $sp = (float)$sell->fetchColumn();
        return [$sp > 0 ? $sp : (float)$r['unit_price'], 0];
    }
    $p = servicePrice($pdo, (int)$r['service_id'], $ins ?: null, visitTariff($pdo, (int)$r['visit_id'], (int)$r['patient_id']));
    return [$p > 0 ? $p : (float)$r['unit_price'], $ins];
};
foreach ($rows as &$r) {
    $vq->execute([(int)$r['visit_id']]); $r['v'] = $vq->fetch(PDO::FETCH_ASSOC) ?: [];
    [$r['price'], $r['ins']] = $priceOf($r, $r['v']);
}
unset($r);

$done = null; $errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$csrf || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Session expired: reload the page.'); }
    $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $uname = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? '')) ?: 'Administrator';
    $done = [];
    foreach ($rows as $r) {
        try {
            $pdo->beginTransaction();
            // still unbilled? (the page may have been open a while)
            $tbl = $r['src'] === 'nursing' ? 'nursing_records' : 'emergency_treatments';
            $chk = $pdo->prepare("SELECT invoice_id FROM $tbl WHERE id = ? FOR UPDATE"); $chk->execute([(int)$r['id']]);
            if ($chk->fetchColumn()) { $pdo->rollBack(); continue; }
            $qty = (float)$r['quantity']; $price = (float)$r['price']; $total = $qty * $price; $ins = (int)$r['ins'];
            $invNo = generateInvoiceNo($pdo);
            $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,'issued',?,?,NOW())")
                ->execute([$invNo, (int)$r['visit_id'], (int)$r['patient_id'], $ins ? 'insurance' : 'self_pay', $ins ?: null, $total, $total, $total,
                    ($r['src'] === 'nursing' ? 'Nursing: ' : 'Emergency treatment: ') . $r['description'] . ' (billed later, recorded ' . substr($r['at'], 0, 16) . ')', $uid]);
            $invId = (int)$pdo->lastInsertId();
            $isDrug = (bool)$r['item_id'];
            $cat = $r['src'] === 'emergency' ? 'emergency' : ($isDrug ? 'pharmacy' : 'nursing');
            $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, item_id, description, category, quantity, unit_price, total) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$invId, $isDrug ? null : (int)$r['service_id'], $isDrug ? (int)$r['item_id'] : null, $r['description'], $cat, $qty, $price, $total]);
            $pdo->prepare("UPDATE $tbl SET invoice_id = ? WHERE id = ?")->execute([$invId, (int)$r['id']]);
            recalcInvoice($pdo, $invId);
            $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute([$invId, $uid, $uname, 'billed_late', 'Billed from a ' . ($r['src'] === 'nursing' ? 'nursing' : 'emergency') . ' record made on ' . substr($r['at'], 0, 16) . ': ' . $r['description'] . ' x' . (float)$qty,
                    'Recorded but not billed before the fix (2026-12-06)', $_SERVER['REMOTE_ADDR'] ?? null]);
            $pdo->commit();
            fin_post_invoice_safe($pdo, $invId);
            $done[] = $r + ['invoice_no' => $invNo];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = ($r['v']['patient'] ?? '') . ' — ' . $r['description'] . ': ' . $e->getMessage();
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><title>Bill unbilled records</title>
<style>body{font-family:system-ui,Segoe UI,sans-serif;margin:24px;color:#111}table{border-collapse:collapse;width:100%;font-size:13px;margin:12px 0}
th,td{border:1px solid #ddd;padding:6px 8px;text-align:left}th{background:#f3f4f6}td.n{text-align:right}.ok{color:#047857}.err{color:#b91c1c}.warn{color:#b45309}
.btn{background:#2563eb;color:#fff;border:0;padding:10px 18px;border-radius:6px;font-size:14px;cursor:pointer}.box{background:#f9fafb;border:1px solid #e5e7eb;padding:12px;border-radius:8px}</style></head><body>
<h2>Medicines / services recorded but not billed</h2>
<?php $list = $done ?? $rows; ?>
<?php if ($done !== null): ?>
  <p class="ok"><strong><?= count($done) ?></strong> record(s) billed.</p>
  <?php foreach ($errors as $e): ?><p class="err">Not billed: <?= $h($e) ?></p><?php endforeach; ?>
<?php elseif (!$rows): ?>
  <p class="ok">Nothing to bill: every medicine and service recorded by nurses or in Emergency is on an invoice.</p>
<?php else: ?>
  <p><strong><?= count($rows) ?></strong> record(s) are not on any invoice. Preview — nothing has been changed yet.</p>
<?php endif; ?>
<?php if ($list): ?>
<table><tr><th>Recorded</th><th>From</th><th>Visit</th><th>Patient</th><th>Payer</th><th>Medicine / service</th><th class="n">Qty</th><th class="n">Price</th><th class="n">Total</th><?php if ($done !== null): ?><th>Invoice</th><?php endif; ?></tr>
<?php foreach ($list as $r): ?>
  <tr><td><?= $h(substr($r['at'], 0, 16)) ?></td><td><?= $r['src'] === 'nursing' ? 'Nursing record' : 'Emergency' ?></td><td><?= $h($r['v']['visit_no'] ?? '') ?></td><td><?= $h($r['v']['patient'] ?? '') ?></td>
    <td><?= $r['ins'] ? $h($r['v']['insurer'] ?? 'Insurance') : 'Self-pay' ?></td><td><?= $h($r['description']) ?></td><td class="n"><?= (float)$r['quantity'] ?></td>
    <td class="n"><?= $r['price'] > 0 ? number_format($r['price']) : '<span class="warn">0 — set price</span>' ?></td><td class="n"><?= number_format($r['price'] * $r['quantity']) ?></td>
    <?php if ($done !== null): ?><td><?= $h($r['invoice_no']) ?></td><?php endif; ?></tr>
<?php endforeach; ?></table>
<?php endif; ?>
<?php if ($done === null && $rows): ?>
  <div class="box">
    <p>Apply creates one invoice per record at the payer's price, linked to the record (so it is never billed twice), and recalculates insurer / patient shares.
       Lines with no price anywhere are billed at 0 and show in Invoicing with a "Set price" button. Each invoice gets a "billed_late" entry in its Logs.</p>
    <form method="post" onsubmit="return confirm('Bill <?= count($rows) ?> record(s)?');"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><button class="btn" type="submit">Apply — bill them</button></form>
  </div>
<?php elseif ($done !== null): ?>
  <p><a href="fix-unbilled-records.php">Check again</a> (should show nothing left)</p>
<?php endif; ?>
</body></html>

<?php
// fix-insurance-prices.php — one-time repair (admin only).
// Service lines on insurance invoices billed at a price other than the insurer's agreed price (Insurance Prices)
// are re-priced to the insurer's price, then the invoice is recalculated (insurer share, patient share, balance, journal).
// Opens as a preview; nothing changes until "Apply" is pressed. Every corrected invoice gets an entry in its Logs.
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
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_REQUEST['from'] ?? '') ? $_REQUEST['from'] : '2026-01-01';

// Lines to correct. Left alone: drugs/consumables (own price list), consultation fees (priced by facility tier),
// the "Private" insurer (= self-pay), foreign-tariff visits, and lines the doctor marked "patient pays full"
// (apply_insurance = 0 on an invoice where other lines are explicitly insured).
$drugs = "'" . implode("','", DRUG_CATEGORIES) . "'";
$sql = "SELECT ii.id AS line_id, ii.invoice_id, ii.description, ii.category, ii.quantity, ii.unit_price, ii.discount, ii.total,
               ipp.price AS insurer_price, i.invoice_no, i.status, i.paid_amount, i.created_at, i.insurance_id,
               ic.name AS insurer, v.visit_no, CONCAT(p.first_name, ' ', p.last_name) AS patient
        FROM invoice_items ii
        JOIN invoices i ON i.id = ii.invoice_id
        JOIN visits v ON v.id = i.visit_id
        JOIN patients p ON p.id = i.patient_id
        JOIN insurance_companies ic ON ic.id = i.insurance_id
        JOIN insurance_procedure_prices ipp ON ipp.service_id = ii.service_id AND ipp.insurance_id = i.insurance_id
        WHERE i.payment_type IN ('insurance','mixed') AND i.status IN ('draft','issued') AND i.insurance_id <> 13
          -- paid bills are never re-priced (a new tariff must not change what was already paid)
          AND i.paid_amount = 0 AND NOT EXISTS (SELECT 1 FROM payment_records pr WHERE pr.invoice_id = i.id AND pr.status IN ('completed','written_off'))
          AND ii.service_id IS NOT NULL AND ipp.price > 0 AND ii.unit_price <> ipp.price
          AND LOWER(ii.category) NOT IN ($drugs) AND LOWER(ii.category) <> 'consultation'
          AND COALESCE(v.tariff_category, 'rwanda') = 'rwanda'
          AND NOT (COALESCE(ii.apply_insurance, 0) = 0 AND EXISTS (SELECT 1 FROM invoice_items x WHERE x.invoice_id = i.id AND (x.apply_insurance = 1 OR x.insurance_price > 0)))
          AND i.created_at >= ?
        ORDER BY i.created_at, ii.id";
$q = $pdo->prepare($sql);
$q->execute([$from . ' 00:00:00']);
$lines = $q->fetchAll(PDO::FETCH_ASSOC);

$byInv = [];
foreach ($lines as $l) $byInv[$l['invoice_id']][] = $l;

$done = null; $errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$csrf || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Session expired: reload the page.'); }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $uname = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? '')) ?: 'Administrator';
    $snap = $pdo->prepare("SELECT total, balance, paid_amount, status FROM invoices WHERE id = ?");
    $upd = $pdo->prepare("UPDATE invoice_items SET unit_price = ?, total = ? WHERE id = ? AND unit_price = ?");
    $log = $pdo->prepare("INSERT INTO invoice_edit_logs (invoice_id, user_id, user_name, action_type, edit_summary, old_values, new_values, edit_reason, ip_address, created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())");
    $done = [];
    foreach ($byInv as $invId => $ls) {
        try {
            $pdo->beginTransaction();
            $snap->execute([$invId]); $before = $snap->fetch(PDO::FETCH_ASSOC);
            $changes = [];
            foreach ($ls as $l) {
                $newTotal = max(0, (float)$l['quantity'] * (float)$l['insurer_price'] - (float)$l['discount']);
                $upd->execute([$l['insurer_price'], $newTotal, $l['line_id'], $l['unit_price']]);
                if ($upd->rowCount()) $changes[] = $l['description'] . ': ' . number_format((float)$l['unit_price']) . ' → ' . number_format((float)$l['insurer_price']);
            }
            recalcInvoice($pdo, (int)$invId);
            $snap->execute([$invId]); $after = $snap->fetch(PDO::FETCH_ASSOC);
            if ($changes) $log->execute([$invId, $uid ?: null, $uname, 'price_correction', 'Insurer price applied: ' . implode('; ', $changes),
                json_encode($before), json_encode($after), 'Billed at the wrong price before the insurer-price fix (2026-12-05)', $_SERVER['REMOTE_ADDR'] ?? null]);
            $pdo->commit();
            $done[] = ['inv' => $ls[0], 'before' => $before, 'after' => $after, 'n' => count($changes)];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $ls[0]['invoice_no'] . ': ' . $e->getMessage();
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><title>Fix insurance prices</title>
<style>body{font-family:system-ui,Segoe UI,sans-serif;margin:24px;color:#111}table{border-collapse:collapse;width:100%;font-size:13px;margin:12px 0}
th,td{border:1px solid #ddd;padding:6px 8px;text-align:left}th{background:#f3f4f6}td.n{text-align:right}.ok{color:#047857}.warn{color:#b45309}.err{color:#b91c1c}
.btn{background:#2563eb;color:#fff;border:0;padding:10px 18px;border-radius:6px;font-size:14px;cursor:pointer}.box{background:#f9fafb;border:1px solid #e5e7eb;padding:12px;border-radius:8px}</style></head><body>
<h2>Insurance price correction</h2>
<?php if ($done !== null): ?>
  <p class="ok"><strong><?= count($done) ?></strong> invoice(s) corrected.</p>
  <?php foreach ($errors as $e): ?><p class="err">Not corrected: <?= $h($e) ?></p><?php endforeach; ?>
  <table><tr><th>Invoice</th><th>Patient</th><th>Insurer</th><th class="n">Total before</th><th class="n">Total after</th><th class="n">Patient paid</th><th class="n">Still owes</th><th>Status</th><th>Note</th></tr>
  <?php foreach ($done as $d): $paid = (float)$d['after']['paid_amount']; ?>
    <tr><td><?= $h($d['inv']['invoice_no']) ?></td><td><?= $h($d['inv']['patient']) ?></td><td><?= $h($d['inv']['insurer']) ?></td>
      <td class="n"><?= number_format((float)$d['before']['total']) ?></td><td class="n"><?= number_format((float)$d['after']['total']) ?></td>
      <td class="n"><?= number_format($paid) ?></td><td class="n"><?= number_format((float)$d['after']['balance']) ?></td><td><?= $h($d['after']['status']) ?></td>
      <td><?= $paid > 0 && (float)$d['after']['total'] < (float)$d['before']['total'] ? '<span class="warn">Already paid: patient may have paid a little more than the new share</span>' : '' ?></td></tr>
  <?php endforeach; ?></table>
  <p><a href="fix-insurance-prices.php">Check again</a> (should show nothing left to correct)</p>
<?php else: ?>
  <form method="get" class="box">Invoices created from <input type="date" name="from" value="<?= $h($from) ?>"> <button type="submit">Show</button></form>
  <?php if (!$lines): ?>
    <p class="ok">Nothing to correct: every service line on insurance invoices already uses the insurer's price.</p>
  <?php else: ?>
    <p><strong><?= count($lines) ?></strong> line(s) on <strong><?= count($byInv) ?></strong> invoice(s) are billed at a price different from the insurer's price. Preview — nothing has been changed yet.</p>
    <table><tr><th>Date</th><th>Invoice</th><th>Status</th><th>Visit</th><th>Patient</th><th>Insurer</th><th>Service</th><th class="n">Qty</th><th class="n">Billed price</th><th class="n">Insurer price</th></tr>
    <?php foreach ($lines as $l): ?>
      <tr><td><?= $h(substr($l['created_at'], 0, 16)) ?></td><td><?= $h($l['invoice_no']) ?></td><td><?= $h($l['status']) ?></td><td><?= $h($l['visit_no']) ?></td>
        <td><?= $h($l['patient']) ?></td><td><?= $h($l['insurer']) ?></td><td><?= $h($l['description']) ?></td><td class="n"><?= (float)$l['quantity'] ?></td>
        <td class="n"><?= number_format((float)$l['unit_price']) ?></td><td class="n"><strong><?= number_format((float)$l['insurer_price']) ?></strong></td></tr>
    <?php endforeach; ?></table>
    <div class="box">
      <p>Apply sets each line to the insurer's price and recalculates the invoice: insurer share, patient share, balance and the accounting entry.
         Payments already received are kept. A paid invoice stays paid; if the new patient share is lower, the patient paid a little more (shown after applying).
         Each invoice gets a "price_correction" entry in its Logs.</p>
      <form method="post" onsubmit="return confirm('Correct <?= count($byInv) ?> invoice(s)?');">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="from" value="<?= $h($from) ?>">
        <button class="btn" type="submit">Apply corrections</button>
      </form>
    </div>
  <?php endif; ?>
<?php endif; ?>
</body></html>

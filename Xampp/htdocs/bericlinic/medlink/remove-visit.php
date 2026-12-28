<?php
// remove-visit.php — admin only. Removes a visit opened by mistake, with everything attached to it
// (its invoices and their accounting entries, queue, department history, records), as if it had never been opened.
// Refused when money was received on it. Opens as a preview; nothing changes until "Remove" is pressed.
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/activity_log.php';

if (!isUserAdmin($pdo)) { http_response_code(403); exit('Administrators only.'); }
$csrf = $_SESSION['csrf_token'] ?? '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$visitNo = trim((string)($_REQUEST['visit_no'] ?? ''));

$visit = null; $invIds = []; $counts = []; $blockers = []; $done = null; $error = null;
if ($visitNo !== '') {
    $q = $pdo->prepare("SELECT v.*, CONCAT(p.first_name,' ',p.last_name) AS patient, p.patient_no FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.visit_no = ?");
    $q->execute([$visitNo]);
    $visit = $q->fetch(PDO::FETCH_ASSOC);
}
if ($visit) {
    $vid = (int)$visit['id'];
    $iq = $pdo->prepare("SELECT id, invoice_no, status, total, paid_amount FROM invoices WHERE visit_id = ?"); $iq->execute([$vid]);
    $invoices = $iq->fetchAll(PDO::FETCH_ASSOC);
    $invIds = array_map(fn($i) => (int)$i['id'], $invoices);
    $inList = $invIds ? implode(',', $invIds) : '0';

    // Tables that exist on this server and point at the visit / its invoices
    $cols = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('visit_id','invoice_id','done_visit_id','resent_from_visit_id')")->fetchAll(PDO::FETCH_ASSOC);
    $visitTables = $invoiceTables = [];
    foreach ($cols as $c) {
        if ($c['COLUMN_NAME'] === 'visit_id' && $c['TABLE_NAME'] !== 'invoices') $visitTables[] = $c['TABLE_NAME'];
        if ($c['COLUMN_NAME'] === 'invoice_id') $invoiceTables[] = $c['TABLE_NAME'];
    }
    foreach (array_unique($visitTables) as $t) {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM `$t` WHERE visit_id = $vid")->fetchColumn();
        if ($n) $counts[$t] = $n;
    }
    foreach (array_unique($invoiceTables) as $t) {
        if (isset($counts[$t])) continue;
        $n = (int)$pdo->query("SELECT COUNT(*) FROM `$t` WHERE invoice_id IN ($inList)")->fetchColumn();
        if ($n) $counts[$t] = $n;
    }
    if ($invIds) $counts['invoices'] = count($invIds);
    $je = $invIds ? (int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE reference_type = 'invoice' AND reference_id IN ($inList)")->fetchColumn() : 0;
    if ($je) $counts['journal_entries (accounting)'] = $je;

    // Money received: never removed from here
    foreach ($invoices as $i) if ((float)$i['paid_amount'] > 0) $blockers[] = "Invoice {$i['invoice_no']} has " . number_format((float)$i['paid_amount']) . " RWF paid.";
    if ($invIds) {
        $pay = (int)$pdo->query("SELECT COUNT(*) FROM payment_records WHERE invoice_id IN ($inList) AND status <> 'cancelled'")->fetchColumn();
        if ($pay) $blockers[] = "$pay payment record(s) exist on its invoices.";
        if (in_array('insurance_settlement_lines', $invoiceTables, true) && (int)$pdo->query("SELECT COUNT(*) FROM insurance_settlement_lines WHERE invoice_id IN ($inList)")->fetchColumn())
            $blockers[] = 'Its invoices are in an insurance settlement.';
    }
    if ($visit['closed_at']) $blockers[] = 'The visit is closed (locked) in Visit Closure.';
    // Clinical work done on it: not a visit opened by mistake (and those records have records of their own)
    foreach (['consultations' => 'a consultation', 'emergency_cases' => 'an emergency case', 'admission_requests' => 'an admission request',
              'bed_assignments' => 'a bed assignment', 'surgeries' => 'a surgery', 'pharmacy_prescriptions' => 'a prescription'] as $t => $what)
        if (!empty($counts[$t])) $blockers[] = "It has $what: clinical work was done on this visit.";

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$blockers) {
        if (!$csrf || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Session expired: reload the page.'); }
        try {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
            $pdo->beginTransaction();
            if ($invIds) {
                $pdo->exec("DELETE l FROM journal_entry_lines l JOIN journal_entries j ON j.id = l.journal_entry_id WHERE j.reference_type = 'invoice' AND j.reference_id IN ($inList)");
                $pdo->exec("DELETE FROM journal_entries WHERE reference_type = 'invoice' AND reference_id IN ($inList)");
                foreach (array_unique($invoiceTables) as $t) {
                    if (in_array($t, $visitTables, true)) continue; // removed with the visit below
                    $pdo->exec("DELETE FROM `$t` WHERE invoice_id IN ($inList)");
                }
                $pdo->exec("DELETE FROM invoices WHERE id IN ($inList)");
            }
            foreach (array_unique($visitTables) as $t) $pdo->exec("DELETE FROM `$t` WHERE visit_id = $vid");
            foreach ($cols as $c) { // other rows only pointing at it keep existing, without the link
                if ($c['COLUMN_NAME'] === 'done_visit_id' || $c['COLUMN_NAME'] === 'resent_from_visit_id')
                    $pdo->exec("UPDATE `{$c['TABLE_NAME']}` SET `{$c['COLUMN_NAME']}` = NULL WHERE `{$c['COLUMN_NAME']}` = $vid");
            }
            $pdo->exec("DELETE FROM visits WHERE id = $vid");
            if (function_exists('log_activity')) log_activity($pdo, 'DELETE', 'visits', "Visit {$visit['visit_no']} of {$visit['patient']} removed (opened by mistake)", $vid, $visit['visit_no'], $counts);
            $pdo->commit();
            $done = $counts;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        } finally {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><title>Remove a visit</title>
<style>body{font-family:system-ui,Segoe UI,sans-serif;margin:24px;color:#111;max-width:900px}table{border-collapse:collapse;width:100%;font-size:13px;margin:12px 0}
th,td{border:1px solid #ddd;padding:6px 8px;text-align:left}th{background:#f3f4f6}.ok{color:#047857}.err{color:#b91c1c}
.btn{background:#dc2626;color:#fff;border:0;padding:10px 18px;border-radius:6px;font-size:14px;cursor:pointer}.box{background:#f9fafb;border:1px solid #e5e7eb;padding:12px;border-radius:8px;margin:12px 0}</style></head><body>
<h2>Remove a visit opened by mistake</h2>
<form method="get" class="box">Visit No. <input name="visit_no" value="<?= $h($visitNo) ?>" placeholder="VIS-20261207-0004" style="padding:6px;width:220px"> <button type="submit">Show</button></form>
<?php if ($done !== null): ?>
  <p class="ok"><strong>Visit <?= $h($visit['visit_no']) ?> of <?= $h($visit['patient']) ?> was removed.</strong> The patient has no visit from it any more: open a new visit for him in Open Visit.</p>
<?php elseif ($error): ?>
  <p class="err">Nothing was removed: <?= $h($error) ?></p>
<?php elseif ($visitNo !== '' && !$visit): ?>
  <p class="err">No visit <?= $h($visitNo) ?>.</p>
<?php elseif ($visit): ?>
  <div class="box">
    <strong><?= $h($visit['patient']) ?></strong> (<?= $h($visit['patient_no']) ?>) — visit <?= $h($visit['visit_no']) ?>, opened <?= $h($visit['created_at']) ?>,
    status <strong><?= $h($visit['status']) ?></strong>, <?= $h($visit['payment_type']) ?>
  </div>
  <p>Everything that will be removed with it:</p>
  <table><tr><th>Records</th><th>Rows</th></tr>
  <?php foreach ($counts as $t => $n): ?><tr><td><?= $h($t) ?></td><td><?= (int)$n ?></td></tr><?php endforeach; ?>
  <tr><td>visits (the visit itself)</td><td>1</td></tr></table>
  <?php if ($blockers): ?>
    <?php foreach ($blockers as $b): ?><p class="err">Cannot remove: <?= $h($b) ?></p><?php endforeach; ?>
    <p>Money was received or the visit is locked: cancel / refund it through Invoicing instead.</p>
  <?php else: ?>
    <form method="post" onsubmit="return confirm('Remove visit <?= $h($visit['visit_no']) ?> and everything above? This cannot be undone.');">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="visit_no" value="<?= $h($visit['visit_no']) ?>">
      <button class="btn" type="submit">Remove this visit</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
</body></html>

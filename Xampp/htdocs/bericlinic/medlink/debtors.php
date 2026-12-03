<?php
// debtors.php — debts carried over from the old system (old_creditor) and what debtors paid back (old_creditor_pay)
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/auth.php'; // canUsePage()
$subModule = 'debtors';
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;"><div><h2 style="font-size:24px;font-weight:600;">Reports</h2><p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Financial and operational reports</p></div></div>
<?php
if (!$isAdmin && !canUsePage($pdo, 'debtors.php')) {
    echo '<p style="color:#dc2626;">You do not have access to this page.</p>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}
$canDebtors = true;
require __DIR__ . '/includes/report_tabs.php';

$from = $_GET['date_from'] ?? '';
$to   = $_GET['date_to'] ?? '';
$q    = trim($_GET['q'] ?? '');

// old patient number -> patients.patient_no (PAT-L000706)
$pno = "CONCAT('PAT-L', LPAD(%s, 6, '0'))";
$build = function (string $dateCol, string $patCol, string $nameCol) use ($from, $to, $q, $pno) {
    $w = []; $p = [];
    if ($from !== '') { $w[] = "$dateCol >= ?"; $p[] = $from; }
    if ($to !== '')   { $w[] = "$dateCol <= ?"; $p[] = $to; }
    if ($q !== '') {
        $w[] = "(CONCAT(pt.first_name, ' ', pt.last_name) LIKE ? OR $nameCol LIKE ? OR pt.phone LIKE ? OR pt.patient_no LIKE ?)";
        array_push($p, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    return [$w, $p];
};

// Debtors: debt records that still carry an amount
[$w1, $p1] = $build('c.date_recorded', 'c.patid', "''");
$w1[] = 'c.amount > 0';
$st = $pdo->prepare("SELECT c.*, pt.first_name, pt.last_name, pt.patient_no, pt.phone
    FROM old_creditor c LEFT JOIN patients pt ON pt.patient_no = " . sprintf($pno, 'c.patid') . "
    WHERE " . implode(' AND ', $w1) . " ORDER BY c.date_recorded DESC, c.id DESC");
$st->execute($p1);
$debtors = $st->fetchAll();

// Received from debtors: payment entries above 0
[$w2, $p2] = $build('r.date', 'r.patid', 'r.fname');
$w2[] = 'r.amount_pay > 0';
$st = $pdo->prepare("SELECT r.*, pt.first_name, pt.last_name, pt.patient_no, pt.phone
    FROM old_creditor_pay r LEFT JOIN patients pt ON pt.patient_no = " . sprintf($pno, 'r.patid') . "
    WHERE " . implode(' AND ', $w2) . " ORDER BY r.date DESC, r.id DESC");
$st->execute($p2);
$received = $st->fetchAll();

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$money = fn($n) => number_format((float)$n, 0);
$inp = 'padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;';
$lbl = 'font-size:11px;font-weight:600;color:var(--gray-500);display:block;margin-bottom:2px;';
$th  = 'padding:10px 12px;text-align:left;';
$td  = 'padding:9px 12px;';
$name = fn($r, $fb = '') => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: $fb;
?>
<form method="get" style="background:white;border-radius:var(--radius);padding:16px 20px;box-shadow:var(--shadow);margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
  <div><label style="<?= $lbl ?>">From</label><input name="date_from" type="date" value="<?= $e($from) ?>" style="<?= $inp ?>"></div>
  <div><label style="<?= $lbl ?>">To</label><input name="date_to" type="date" value="<?= $e($to) ?>" style="<?= $inp ?>"></div>
  <div><label style="<?= $lbl ?>">Search</label><input name="q" value="<?= $e($q) ?>" placeholder="Name, phone, patient no." style="<?= $inp ?>width:220px;"></div>
  <button type="submit" style="padding:8px 18px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-weight:500;cursor:pointer;font-size:13px;"><i class="fas fa-search"></i> Filter</button>
  <a href="debtors.php" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-size:13px;color:inherit;text-decoration:none;"><i class="fas fa-undo"></i> Reset</a>
</form>

<h3 style="font-size:16px;font-weight:600;margin:0 0 8px;">Debtors <span style="color:var(--gray-500);font-weight:400;">(<?= count($debtors) ?> records)</span></h3>
<div style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;margin-bottom:28px;">
  <table id="debtors-table" style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead><tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
      <th style="<?= $th ?>">#</th><th style="<?= $th ?>">Date</th><th style="<?= $th ?>">Patient</th><th style="<?= $th ?>">Patient No.</th>
      <th style="<?= $th ?>">Phone</th><th style="<?= $th ?>text-align:right;">Amount owed</th><th style="<?= $th ?>">Reason</th>
      <th style="<?= $th ?>">Cashier</th><th style="<?= $th ?>">Visit No.</th>
    </tr></thead>
    <tbody>
    <?php $sum = 0; foreach ($debtors as $i => $r): $sum += $r['amount']; ?>
      <tr style="border-bottom:1px solid var(--gray-100);">
        <td style="<?= $td ?>color:var(--gray-500);"><?= $i + 1 ?></td>
        <td style="<?= $td ?>white-space:nowrap;"><?= $e($r['date_recorded']) ?></td>
        <td style="<?= $td ?>font-weight:600;"><?= $e($name($r, 'Patient #' . $r['patid'])) ?></td>
        <td style="<?= $td ?>font-family:monospace;font-size:12px;color:var(--primary-color);"><?= $e($r['patient_no']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['phone']) ?></td>
        <td style="<?= $td ?>text-align:right;font-weight:600;"><?= $money($r['amount']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['description']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['username']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['processid']) ?></td>
      </tr>
    <?php endforeach; if (!$debtors): ?>
      <tr><td colspan="9" style="padding:40px;text-align:center;color:var(--gray-400);">No debtors found.</td></tr>
    <?php endif; ?>
    </tbody>
    <tfoot><tr style="background:var(--gray-50);font-weight:700;"><td colspan="5" style="<?= $td ?>text-align:right;">Total owed</td><td style="<?= $td ?>text-align:right;"><?= $money($sum) ?></td><td colspan="3"></td></tr></tfoot>
  </table>
  <div class="dp-pager" data-for="debtors-table"></div>
</div>

<h3 style="font-size:16px;font-weight:600;margin:0 0 8px;">Received from Debtors <span style="color:var(--gray-500);font-weight:400;">(<?= count($received) ?> payments)</span></h3>
<div style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;margin-bottom:28px;">
  <table id="received-table" style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead><tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
      <th style="<?= $th ?>">#</th><th style="<?= $th ?>">Date</th><th style="<?= $th ?>">Patient</th><th style="<?= $th ?>">Patient No.</th>
      <th style="<?= $th ?>">Phone</th><th style="<?= $th ?>text-align:right;">Amount received</th><th style="<?= $th ?>">Cashier</th><th style="<?= $th ?>">Visit No.</th>
    </tr></thead>
    <tbody>
    <?php $sum = 0; foreach ($received as $i => $r): $sum += $r['amount_pay']; ?>
      <tr style="border-bottom:1px solid var(--gray-100);">
        <td style="<?= $td ?>color:var(--gray-500);"><?= $i + 1 ?></td>
        <td style="<?= $td ?>white-space:nowrap;"><?= $e($r['date']) ?></td>
        <td style="<?= $td ?>font-weight:600;"><?= $e($name($r, trim($r['fname']))) ?></td>
        <td style="<?= $td ?>font-family:monospace;font-size:12px;color:var(--primary-color);"><?= $e($r['patient_no']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['phone']) ?></td>
        <td style="<?= $td ?>text-align:right;font-weight:600;"><?= $money($r['amount_pay']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['username']) ?></td>
        <td style="<?= $td ?>"><?= $e($r['processid']) ?></td>
      </tr>
    <?php endforeach; if (!$received): ?>
      <tr><td colspan="8" style="padding:40px;text-align:center;color:var(--gray-400);">No payments found.</td></tr>
    <?php endif; ?>
    </tbody>
    <tfoot><tr style="background:var(--gray-50);font-weight:700;"><td colspan="5" style="<?= $td ?>text-align:right;">Total received</td><td style="<?= $td ?>text-align:right;"><?= $money($sum) ?></td><td colspan="2"></td></tr></tfoot>
  </table>
  <div class="dp-pager" data-for="received-table"></div>
</div>
<script>
// Client-side paging per table: 10 rows by default, user can pick more. Totals in the footer stay for all filtered rows.
document.querySelectorAll('.dp-pager').forEach(function (bar) {
  var rows = [].slice.call(document.querySelectorAll('#' + bar.dataset.for + ' tbody tr')).filter(function (r) { return r.children.length > 1 && !r.children[0].hasAttribute('colspan'); });
  if (!rows.length) return;
  var size = 10, page = 1;
  var btn = 'padding:5px 12px;border:1px solid var(--gray-200);background:white;border-radius:6px;cursor:pointer;';
  function draw() {
    var pages = size === 0 ? 1 : Math.ceil(rows.length / size);
    page = Math.min(page, pages);
    var a = size === 0 ? 0 : (page - 1) * size, b = size === 0 ? rows.length : a + size;
    rows.forEach(function (r, i) { r.style.display = i >= a && i < b ? '' : 'none'; });
    bar.innerHTML = '<span>Showing ' + (a + 1) + '-' + Math.min(b, rows.length) + ' of ' + rows.length + '</span>' +
      '<span>Rows <select style="padding:5px 8px;border:1px solid var(--gray-200);border-radius:6px;">' +
      [10, 25, 50, 100, 0].map(function (n) { return '<option value="' + n + '"' + (n === size ? ' selected' : '') + '>' + (n || 'All') + '</option>'; }).join('') + '</select> ' +
      '<button style="' + btn + '"' + (page <= 1 ? ' disabled' : '') + ' data-d="-1">Prev</button> Page ' + page + ' / ' + pages + ' ' +
      '<button style="' + btn + '"' + (page >= pages ? ' disabled' : '') + ' data-d="1">Next</button></span>';
    bar.querySelector('select').onchange = function () { size = +this.value; page = 1; draw(); };
    [].forEach.call(bar.querySelectorAll('button'), function (x) { x.onclick = function () { page += +x.dataset.d; draw(); }; });
  }
  bar.style.cssText = 'display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;padding:10px 14px;font-size:13px;color:var(--gray-600);';
  draw();
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

<?php
// includes/dash/cash_check.php — Daily cash check on the reception dashboard (same layout as the paper "Check Cash" sheet).
// Everything is filled from invoices / payments; the cashier types only: initial cash, deposit, withdrawal, MoMo balances, MoMo fees, cash counted.
//   cc_data($pdo, $date, $cashierUid)   numbers for one day (cashierUid 0 = all cashiers)
//   cc_render($pdo)                     the panel on the dashboard (reads ?cc_date= & ?cc_cashier=)
//   cc_handle_request($pdo)             save / sign / Excel export; called at the top of dashboard.php, before any HTML
if (!function_exists('cc_data')) {

/** Rows of the left table (insurance etc. + how it was paid). Key => label. */
function cc_desc_rows(): array {
    return ['ins' => 'Insurance Loan', 'beri' => 'BERI Loan', 'debt' => 'Cash Debt', 'pos' => 'PoS', 'momo' => 'MoMo', 'cash' => 'Cash', 'other' => 'Other (bank / cheque)'];
}
/** Service rows of the sheet. Key => label. Anything that fits none goes to 'other'. */
function cc_service_rows(): array {
    return ['cons' => 'Consultation', 'gyn' => 'Gynecology', 'intmed' => 'Internal Medicine', 'ped' => 'Pediatre', 'derm' => 'Dermatology',
        'consdent' => 'Consultation Dentist', 'dent' => 'Dental Procedures', 'labv' => 'Labo Volonte', 'labcovid' => 'Labo Covid-19', 'labp' => 'Labo Prescrit',
        'echo' => 'Echography', 'physio' => 'Physiotherapy', 'minor' => 'Minor Surgery', 'fp' => 'Family Planning', 'vacc' => 'Vaccination',
        'couns' => 'Counseling', 'circ' => 'Circumcision', 'hosp' => 'Hospitalization', 'cert' => 'Certificate medic', 'other' => 'Other services (not on the sheet)'];
}
/** Payer columns of the sheet. Key => [label, words found in the insurer name]. */
function cc_payers(): array {
    return ['rssb' => ['RSSB', ['rssb']], 'britam' => ['BRITAM', ['britam']], 'equity' => ['EQUITY', ['equity']], 'eden' => ['EDEN CARE', ['eden']],
        'oldm' => ['Old Mutual', ['mutual']], 'prime' => ['PRIME', ['prime']], 'private' => ['PRIVATE', []], 'radiant' => ['Radiant', ['radiant']],
        'bar' => ['BAR', ['bar association', ' bar']], 'sanlam' => ['SANLAM', ['sanlam']], 'landy' => ['LANDY', ['landy']], 'beri' => ['BERI CLINIC', ['beri clinic']],
        'otherins' => ['Other insurer', []]];
}
function cc_payer_key(?string $insName, bool $insured): string {
    if (!$insured) return 'private';
    $n = ' ' . strtolower((string)$insName);
    foreach (cc_payers() as $k => [$lbl, $words]) foreach ($words as $w) if (strpos($n, $w) !== false) return $k;
    return 'otherins';
}
/** Which service row an invoice line belongs to. */
function cc_service_key(array $r): string {
    $d = strtolower((string)$r['description']); $cat = strtolower((string)$r['category']); $sp = strtolower((string)($r['speciality'] ?? ''));
    $dep = strtolower((string)($r['dname'] ?? '')); $vdep = strtolower((string)($r['visit_dept'] ?? ''));
    $has = fn($s, ...$w) => (bool)array_filter($w, fn($x) => strpos($s, $x) !== false);
    if ($has($d, 'certificate')) return 'cert';
    if ($has($d, 'circumcis')) return 'circ';
    if ($has($d, 'vaccin')) return 'vacc';
    if ($has($d . ' ' . $sp, 'family planning', 'contracept', 'implant', 'iud', 'depo')) return 'fp';
    if ($has($d, 'counsel')) return 'couns';
    $isCons = $cat === 'consultation' || $sp === 'consultation' || $has($d, 'consultation');
    if ($isCons) {
        if ($has($dep . ' ' . $d . ' ' . $sp, 'dent')) return 'consdent';
        if ($has($dep . ' ' . $d, 'gyn', 'obstet')) return 'gyn';
        if ($has($dep . ' ' . $d, 'internal', 'intmed', 'medecine interne')) return 'intmed';
        if ($has($dep . ' ' . $d, 'pediat', 'paediat')) return 'ped';
        if ($has($dep . ' ' . $d . ' ' . $sp, 'dermat')) return 'derm';
        return 'cons';
    }
    if ($has($dep . ' ' . $sp, 'dent')) return 'dent';
    if ($cat === 'lab' || $has($sp, 'laborator', 'biochem', 'hematolog', 'serolog', 'bacteriolog', 'molecular', 'pathology')) {
        if ($has($d . ' ' . $dep, 'covid')) return 'labcovid';
        return $has($vdep, 'laborator') ? 'labv' : 'labp';      // walk-in (visit opened in Laboratory) = Volonte; ordered inside a visit = Prescrit
    }
    if ($has($d . ' ' . $sp, 'ultrasound', 'echograph', 'echo ')) return 'echo';
    if ($has($dep . ' ' . $sp . ' ' . $d, 'physio')) return 'physio';
    if ($has($dep . ' ' . $sp, 'minor surg')) return 'minor';
    if ($has($cat . ' ' . $sp . ' ' . $d, 'hospitali', 'bed', 'ward')) return 'hosp';
    return 'other';
}

function cc_cashiers(PDO $pdo): array {
    $out = [];
    foreach (dx_rows($pdo, "SELECT DISTINCT u.id, u.first_name, u.last_name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
            WHERE r.slug IN ('receptionist','cashier') AND u.is_active = 1 ORDER BY u.first_name, u.last_name") as $r)
        $out[(int)$r['id']] = trim($r['first_name'] . ' ' . $r['last_name']);
    return $out;
}

function cc_data(PDO $pdo, string $date, int $cashier = 0): array {
    $names = cc_cashiers($pdo);
    $users = []; foreach (dx_rows($pdo, "SELECT id, first_name, last_name, employee_id FROM users") as $u) $users[(int)$u['id']] = $u;
    $emps = [];  foreach (dx_rows($pdo, "SELECT id, employee_no FROM employees") as $e) $emps[(int)$e['id']] = $e['employee_no'];
    // payment_records.created_by is an EMPLOYEE id; billing treats employee id == user id when both exist, else it goes through employee_no.
    $userOfEmp = function (int $emp) use ($users, $emps): int {
        if ($emp <= 0) return 0;
        if (isset($users[$emp]) && isset($emps[$emp])) return $emp;
        if (isset($emps[$emp])) foreach ($users as $uid => $u) if ($u['employee_id'] !== null && $u['employee_id'] === $emps[$emp]) return $uid;
        return isset($users[$emp]) ? $emp : 0;
    };
    $mine = fn(int $uid) => $cashier === 0 || $uid === $cashier;
    $seen = [];   // cashier ids that appear in the data
    $desc = array_fill_keys(array_keys(cc_desc_rows()), []);
    $svc = array_fill_keys(array_keys(cc_service_rows()), []);
    $pay = array_fill_keys(array_keys(cc_service_rows()), []);

    // Money received (by payment date)
    foreach (dx_rows($pdo, "SELECT pr.amount_paid a, pr.payment_method m, pr.created_by cb, i.payment_received_by rb FROM payment_records pr JOIN invoices i ON i.id = pr.invoice_id
            WHERE pr.status = 'completed' AND pr.payment_date = ?", [$date]) as $r) {
        $uid = $userOfEmp((int)$r['cb']) ?: (int)$r['rb'];
        if (!$mine($uid)) continue;
        $k = ['cash' => 'cash', 'card' => 'pos', 'mobile_money' => 'momo'][$r['m']] ?? 'other';
        $desc[$k][$uid] = ($desc[$k][$uid] ?? 0) + (float)$r['a']; $seen[$uid] = 1;
    }
    // The cashier of an invoice = whoever received its (first) payment; an invoice nobody has paid yet stays with whoever created it.
    $receiver = [];
    foreach (dx_rows($pdo, "SELECT pr.invoice_id inv, pr.created_by cb, i.payment_received_by rb FROM payment_records pr JOIN invoices i ON i.id = pr.invoice_id
            WHERE pr.status = 'completed' AND DATE(i.created_at) = ? ORDER BY pr.id", [$date]) as $r)
        if (!isset($receiver[(int)$r['inv']])) $receiver[(int)$r['inv']] = $userOfEmp((int)$r['cb']) ?: (int)$r['rb'];
    // Credit and debt (by invoice date)
    foreach (dx_rows($pdo, "SELECT i.id inv, i.created_by cb, i.payment_type pt, i.insurance_id ins, i.total, i.paid_amount, i.balance, i.status FROM invoices i
            WHERE DATE(i.created_at) = ? AND i.status NOT IN ('cancelled','draft')", [$date]) as $r) {
        $uid = $receiver[(int)$r['inv']] ?? (int)$r['cb'];
        if (!$mine($uid)) continue;
        $total = (float)$r['total'];
        $insShare = ($r['pt'] !== 'self_pay' && (int)$r['ins'] > 0) ? max(0, $total - min($total, max(0, (float)$r['paid_amount'] + (float)$r['balance']))) : 0;
        $k = (int)$r['ins'] === 44 ? 'beri' : 'ins';
        if ($insShare > 0) { $desc[$k][$uid] = ($desc[$k][$uid] ?? 0) + $insShare; $seen[$uid] = 1; }
        if (in_array($r['status'], ['issued', 'partial'], true) && (float)$r['balance'] > 0) { $desc['debt'][$uid] = ($desc['debt'][$uid] ?? 0) + (float)$r['balance']; $seen[$uid] = 1; }
    }
    // Services given (by invoice date): count per cashier and per payer
    foreach (dx_rows($pdo, "SELECT ii.invoice_id inv, i.created_by cb, i.payment_type pt, i.insurance_id ins, ic.name insname, ii.category, ii.description, ii.quantity, sc.speciality,
                dp.name dname, vd.name visit_dept
            FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id LEFT JOIN visits v ON v.id = i.visit_id LEFT JOIN service_catalog sc ON sc.id = ii.service_id
            LEFT JOIN departments dp ON dp.id = COALESCE(ii.department_id, i.department_id, v.department_id) LEFT JOIN departments vd ON vd.id = v.department_id
            LEFT JOIN insurance_companies ic ON ic.id = i.insurance_id
            WHERE DATE(i.created_at) = ? AND i.status NOT IN ('cancelled','draft')", [$date]) as $r) {
        $uid = $receiver[(int)$r['inv']] ?? (int)$r['cb'];
        if (!$mine($uid)) continue;
        $key = cc_service_key($r);
        $n = $r['category'] === 'pharmacy' || $r['category'] === 'medication' ? 1 : max(1, (int)$r['quantity']);
        $svc[$key][$uid] = ($svc[$key][$uid] ?? 0) + $n; $seen[$uid] = 1;
        $pk = cc_payer_key($r['insname'], $r['pt'] !== 'self_pay' && (int)$r['ins'] > 0);
        $pay[$key][$pk] = ($pay[$key][$pk] ?? 0) + $n;
    }
    // Columns: every active cashier (or the one chosen) plus anyone else who has data that day
    $cols = [];
    foreach ($names as $id => $n) if ($mine($id)) $cols[$id] = $n;
    foreach (array_keys($seen) as $id) if (!isset($cols[$id])) $cols[$id] = $id && isset($users[$id]) ? trim($users[$id]['first_name'] . ' ' . $users[$id]['last_name']) : 'Not recorded';
    // Hand-typed part
    $manual = null;
    try { $q = $pdo->prepare("SELECT * FROM cash_checks WHERE check_date = ? AND cashier_id = ?"); $q->execute([$date, $cashier]); $manual = $q->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
    $prevCounted = null;   // yesterday's counted cash is the usual start of today
    try {
        $p = $pdo->prepare("SELECT cash_counted FROM cash_checks WHERE check_date < ? AND cashier_id = ? AND cash_counted IS NOT NULL ORDER BY check_date DESC LIMIT 1");
        $p->execute([$date, $cashier]); $v = $p->fetchColumn(); if ($v !== false) $prevCounted = (float)$v;
    } catch (Throwable $e) {}
    return ['date' => $date, 'cashier' => $cashier, 'cols' => $cols, 'desc' => $desc, 'svc' => $svc, 'pay' => $pay, 'manual' => $manual, 'prev' => $prevCounted,
            'table_ok' => cc_table_exists($pdo)];
}
function cc_table_exists(PDO $pdo): bool {
    try { $pdo->query("SELECT 1 FROM cash_checks LIMIT 1"); return true; } catch (Throwable $e) { return false; }
}

/** Sum of one row over the shown cashier columns. */
function cc_sum(array $row, array $cols): float { $s = 0; foreach ($cols as $id => $_) $s += $row[$id] ?? 0; return $s; }

/** The three tables. $edit true = the hand-typed cells are inputs (inside a form), false = plain values (print / Excel). */
function cc_tables(array $d, bool $edit, bool $locked): string {
    $cols = $d['cols']; $m = $d['manual'] ?? [];
    $f = fn($n) => number_format((float)$n);
    $cell = fn($n) => '<td class="r">' . ($n ? $f($n) : '') . '</td>';
    $th = ''; foreach ($cols as $n) $th .= '<th class="r">' . dx_h($n) . '</th>';
    $h = '<table class="cc"><thead><tr><th>No</th><th>Description</th>' . $th . '<th class="r">Total</th></tr></thead><tbody>';
    $no = 0; $tot = array_fill_keys(array_keys($cols), 0); $grand = 0;
    foreach (cc_desc_rows() as $k => $label) {
        if ($k === 'other' && !array_sum(array_map('array_sum', [$d['desc']['other']]))) continue;
        $no++; $h .= '<tr><td>' . $no . '</td><td>' . dx_h($label) . '</td>';
        foreach ($cols as $id => $_) { $v = $d['desc'][$k][$id] ?? 0; $tot[$id] += $v; $h .= $cell($v); }
        $rs = cc_sum($d['desc'][$k], $cols); $grand += $rs; $h .= '<td class="r b">' . ($rs ? $f($rs) : '') . '</td></tr>';
    }
    $h .= '<tr class="tt"><td></td><td>Total Invoice</td>'; foreach ($cols as $id => $_) $h .= '<td class="r">' . $f($tot[$id]) . '</td>'; $h .= '<td class="r">' . $f($grand) . '</td></tr></tbody></table>';

    // Cash reconciliation
    $cashIn = cc_sum($d['desc']['cash'], $cols); $posIn = cc_sum($d['desc']['pos'], $cols); $momoIn = cc_sum($d['desc']['momo'], $cols);
    $initial = (float)($m['initial_cash'] ?? ($d['prev'] ?? 0)); $dep = (float)($m['cash_deposit'] ?? 0); $wd = (float)($m['withdrawal'] ?? 0);
    $balance = $initial + $cashIn - $dep - $wd;
    $counted = isset($m['cash_counted']) && $m['cash_counted'] !== null ? (float)$m['cash_counted'] : null;
    $inp = fn($name, $val) => $edit && !$locked ? '<input type="number" step="1" name="' . $name . '" value="' . dx_h($val === null ? '' : round($val)) . '" class="cc-in">' : '<b>' . ($val === null ? '' : $f($val)) . '</b>';
    $r2 = fn($label, $val) => '<tr><td>' . $label . '</td><td class="r">' . $val . '</td></tr>';
    $h .= '<div class="cc-two"><div><table class="cc"><thead><tr><th colspan="2">Cash reconciliation (Frw)</th></tr></thead><tbody>'
        . $r2('Initial Cash Balance', $inp('initial_cash', $initial)) . $r2('Cash Received', $f($cashIn)) . $r2('Total Cash', '<b>' . $f($initial + $cashIn) . '</b>')
        . $r2('POS', $f($posIn)) . $r2('MoMo', $f($momoIn)) . $r2('Cash Deposit', $inp('cash_deposit', $dep)) . $r2('Withdrawal', $inp('withdrawal', $wd))
        . '<tr class="tt"><td>Balance Cash In Hand (should be)</td><td class="r">' . $f($balance) . '</td></tr>'
        . $r2('Cash counted by the cashier', $inp('cash_counted', $counted))
        . '<tr class="tt"><td>Difference (counted - should be)</td><td class="r" style="color:' . ($counted === null ? '#6b7280' : (abs($counted - $balance) < 1 ? '#15803d' : '#b91c1c')) . '">'
        . ($counted === null ? 'not counted yet' : ($counted - $balance > 0 ? '+' : '') . $f($counted - $balance) . (abs($counted - $balance) < 1 ? ' OK' : ($counted < $balance ? ' shortage' : ' excess'))) . '</td></tr>'
        . '</tbody></table></div><div><table class="cc"><thead><tr><th colspan="2">MoMo (Frw)</th></tr></thead><tbody>'
        . $r2('Momo Opening balance', $inp('momo_open', (float)($m['momo_open'] ?? 0))) . $r2('Momo Closing balance', $inp('momo_close', (float)($m['momo_close'] ?? 0)))
        . $r2('Momo Charges fees', $inp('momo_fees', (float)($m['momo_fees'] ?? 0))) . $r2('MoMo received (system)', $f($momoIn))
        . '</tbody></table><table class="cc" style="margin-top:12px"><thead><tr><th>Cash In Hand per cashier</th><th class="r">Frw</th></tr></thead><tbody>';
    foreach ($cols as $id => $n) $h .= $r2(dx_h($n), $f($d['desc']['cash'][$id] ?? 0));
    $h .= '<tr class="tt"><td>Total Cash in hands</td><td class="r">' . $f($cashIn) . '</td></tr></tbody></table></div></div>';

    // Services x cashier and x payer
    $payers = cc_payers();
    $h .= '<div class="cc-wide"><table class="cc"><thead><tr><th>Services</th>' . $th . '<th class="r"># Total</th>';
    foreach ($payers as $p) $h .= '<th class="r"># ' . dx_h($p[0]) . '</th>';
    $h .= '</tr></thead><tbody>'; $allT = 0; $payT = array_fill_keys(array_keys($payers), 0);
    foreach (cc_service_rows() as $k => $label) {
        $rs = cc_sum($d['svc'][$k], $cols); $allT += $rs;
        $h .= '<tr><td>' . dx_h($label) . '</td>';
        foreach ($cols as $id => $_) $h .= $cell($d['svc'][$k][$id] ?? 0);
        $h .= '<td class="r b">' . ($rs ? $f($rs) : '') . '</td>';
        foreach ($payers as $pk => $_) { $v = $d['pay'][$k][$pk] ?? 0; $payT[$pk] += $v; $h .= $cell($v); }
        $h .= '</tr>';
    }
    $h .= '<tr class="tt"><td>TOTAL</td>'; foreach ($cols as $id => $_) { $s = 0; foreach (cc_service_rows() as $k => $__) $s += $d['svc'][$k][$id] ?? 0; $h .= '<td class="r">' . $f($s) . '</td>'; }
    $h .= '<td class="r">' . $f($allT) . '</td>'; foreach ($payers as $pk => $_) $h .= '<td class="r">' . $f($payT[$pk]) . '</td>'; $h .= '</tr></tbody></table></div>';
    return $h;
}

function cc_can_sign(PDO $pdo): bool {
    return (int)dx_val($pdo, "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug IN ('admin','accountant','managing_director','clinical_director')", [(int)($_SESSION['user_id'] ?? 0)]) > 0;
}
function cc_valid_date($v): string { return is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v) ? $v : date('Y-m-d'); }

/** Save / sign / Excel. Must run before any output (dashboard.php calls it first). */
function cc_handle_request(PDO $pdo): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) return;
    if (($_GET['cc_export'] ?? '') === '1') {
        $d = cc_data($pdo, cc_valid_date($_GET['cc_date'] ?? ''), max(0, (int)($_GET['cc_cashier'] ?? 0)));
        $locked = !empty($d['manual']['signed_at']);
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="Check Cash ' . $d['date'] . '.xls"');
        echo "\xEF\xBB\xBF<html><head><meta charset=\"utf-8\"><style>td,th{border:1px solid #999;padding:3px 6px}th{background:#e5e7eb}.r{text-align:right}.tt td{font-weight:bold}</style></head><body><h3>BERI CLINIC - Check Cash " . dx_h($d['date']) . '</h3>' . cc_tables($d, false, $locked) . '</body></html>';
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['cc_action'])) return;
    $back = 'dashboard.php?cc_date=' . urlencode(cc_valid_date($_POST['cc_date'] ?? '')) . '&cc_cashier=' . max(0, (int)($_POST['cc_cashier'] ?? 0));
    $fail = function (string $msg) use ($back) { $_SESSION['cc_msg'] = $msg; header('Location: ' . $back . '#cash-check'); exit; };
    if (!hash_equals((string)($_SESSION['cc_csrf'] ?? ''), (string)($_POST['cc_csrf'] ?? ''))) $fail('Session expired, please try again.');
    if (!cc_table_exists($pdo)) $fail('The cash check table is missing. Run migrate.php first.');
    $date = cc_valid_date($_POST['cc_date'] ?? ''); $cashier = max(0, (int)($_POST['cc_cashier'] ?? 0));
    $row = $pdo->prepare("SELECT * FROM cash_checks WHERE check_date = ? AND cashier_id = ?"); $row->execute([$date, $cashier]); $row = $row->fetch(PDO::FETCH_ASSOC);
    if ($row && $row['signed_at']) $fail('This day is signed and locked. It can no longer be changed.');
    $num = fn($k) => round((float)($_POST[$k] ?? 0));
    $counted = ($_POST['cash_counted'] ?? '') === '' ? null : round((float)$_POST['cash_counted']);
    $pdo->prepare("INSERT INTO cash_checks (check_date, cashier_id, initial_cash, cash_deposit, withdrawal, momo_open, momo_close, momo_fees, cash_counted, updated_by)
        VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE initial_cash=VALUES(initial_cash), cash_deposit=VALUES(cash_deposit), withdrawal=VALUES(withdrawal),
        momo_open=VALUES(momo_open), momo_close=VALUES(momo_close), momo_fees=VALUES(momo_fees), cash_counted=VALUES(cash_counted), updated_by=VALUES(updated_by)")
        ->execute([$date, $cashier, $num('initial_cash'), $num('cash_deposit'), $num('withdrawal'), $num('momo_open'), $num('momo_close'), $num('momo_fees'), $counted, $uid]);
    if ($_POST['cc_action'] === 'sign') {
        if (!cc_can_sign($pdo)) $fail('Only a supervisor (admin or accountant) can sign the day.');
        if ($counted === null) $fail('Enter the cash counted before signing.');
        $pdo->prepare("UPDATE cash_checks SET signed_by = ?, signed_at = NOW() WHERE check_date = ? AND cashier_id = ? AND signed_at IS NULL")->execute([$uid, $date, $cashier]);
        $_SESSION['cc_msg'] = 'Signed and locked.';
    } else $_SESSION['cc_msg'] = 'Saved.';
    header('Location: ' . $back . '#cash-check'); exit;
}

function cc_render(PDO $pdo): string {
    $date = cc_valid_date($_GET['cc_date'] ?? ''); $cashier = max(0, (int)($_GET['cc_cashier'] ?? 0));
    if (empty($_SESSION['cc_csrf'])) $_SESSION['cc_csrf'] = bin2hex(random_bytes(16));
    $d = cc_data($pdo, $date, $cashier);
    $m = $d['manual']; $locked = !empty($m['signed_at']);
    $names = cc_cashiers($pdo);
    $msg = $_SESSION['cc_msg'] ?? ''; unset($_SESSION['cc_msg']);
    $who = $cashier ? ($names[$cashier] ?? 'Cashier') : 'All cashiers';
    $o = '<style>
.cc-box{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:16px;margin-top:18px}.cc-box h3{margin:0 0 4px;font-size:16px}
.cc-bar{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin:10px 0}.cc-bar label{display:flex;flex-direction:column;font-size:10px;font-weight:650;text-transform:uppercase;color:#6b7280;gap:3px}
.cc-bar input,.cc-bar select{padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px}
.cc-btn{padding:7px 14px;border:0;border-radius:6px;background:#2563eb;color:#fff;font-size:13px;cursor:pointer;text-decoration:none;display:inline-block}.cc-btn.g{background:#fff;color:#374151;border:1px solid #d1d5db}.cc-btn.ok{background:#15803d}
table.cc{border-collapse:collapse;width:100%;font-size:12.5px;margin-top:10px}table.cc th,table.cc td{border:1px solid #d1d5db;padding:5px 8px}table.cc th{background:#f3f4f6;text-align:left}
table.cc .r{text-align:right}table.cc .b{font-weight:650}table.cc tr.tt td{background:#f9fafb;font-weight:650}
.cc-two{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:14px}.cc-wide{overflow-x:auto;margin-top:14px}.cc-in{width:130px;text-align:right;padding:4px 6px;border:1px solid #9ca3af;border-radius:5px}
.cc-msg{padding:8px 12px;border-radius:6px;background:#ecfdf5;color:#065f46;margin:8px 0;font-size:13px}.cc-lock{padding:8px 12px;border-radius:6px;background:#fef3c7;color:#92400e;margin:8px 0;font-size:13px}
@media(max-width:800px){.cc-two{grid-template-columns:1fr}}</style>';
    $o .= '<div class="cc-box" id="cash-check"><h3>Daily cash check</h3><div style="font-size:12.5px;color:#6b7280">Filled automatically from today\'s invoices and payments. Only the yellow-free boxes below are typed by hand.</div>';
    $o .= '<form class="cc-bar" method="get" action="dashboard.php"><label>Date<input type="date" name="cc_date" value="' . dx_h($date) . '"></label><label>Cashier<select name="cc_cashier"><option value="0">All cashiers</option>';
    foreach ($names as $id => $n) $o .= '<option value="' . $id . '"' . ($id === $cashier ? ' selected' : '') . '>' . dx_h($n) . '</option>';
    $o .= '</select></label><button class="cc-btn" type="submit">Generate</button>'
        . '<a class="cc-btn g" href="dashboard.php?cc_export=1&cc_date=' . dx_h($date) . '&cc_cashier=' . $cashier . '">Excel</a>'
        . '<button class="cc-btn g" type="button" onclick="ccPrint()">Print</button></form>';
    if ($msg) $o .= '<div class="cc-msg">' . dx_h($msg) . '</div>';
    if (!$d['table_ok']) $o .= '<div class="cc-lock">The cash check table is missing. Run migrate.php once, then reload.</div>';
    if ($locked) $o .= '<div class="cc-lock">Signed and locked on ' . dx_h($m['signed_at']) . '. It can no longer be changed.</div>';
    $o .= '<form method="post" action="dashboard.php"><input type="hidden" name="cc_csrf" value="' . dx_h($_SESSION['cc_csrf']) . '"><input type="hidden" name="cc_date" value="' . dx_h($date) . '"><input type="hidden" name="cc_cashier" value="' . $cashier . '">';
    $o .= '<div id="cc-report"><div style="font-weight:650;margin-top:6px">' . dx_h($who) . ' - ' . dx_h(date('d/m/Y', strtotime($date))) . '</div>' . cc_tables($d, true, $locked) . '</div>';
    if (!$locked) {
        $o .= '<div style="margin-top:12px;display:flex;gap:8px"><button class="cc-btn" name="cc_action" value="save">Save</button>';
        if (cc_can_sign($pdo)) $o .= '<button class="cc-btn ok" name="cc_action" value="sign" onclick="return confirm(\'Sign and lock this day? It cannot be changed afterwards.\')">Sign and lock</button>';
        $o .= '</div>';
    }
    $o .= '</form><script>function ccPrint(){var r=document.getElementById("cc-report");var w=window.open("","_blank");if(!w)return;
var inputs=r.querySelectorAll("input");var html=r.innerHTML;
w.document.write("<html><head><title>Check Cash</title><style>body{font-family:Arial,sans-serif;font-size:12px;padding:16px}table{border-collapse:collapse;width:100%;margin-top:8px}th,td{border:1px solid #888;padding:3px 6px}th{background:#eee;text-align:left}.r{text-align:right}.tt td{font-weight:bold}.cc-two{display:grid;grid-template-columns:1fr 1fr;gap:12px}input{border:0;text-align:right;width:90px}</style></head><body>"+(window.letterhead?window.letterhead():"")+"<h3>Daily cash check</h3>"+html+"<p style=\"margin-top:30px\">Cashier: ____________ &nbsp;&nbsp; Supervisor: ____________</p></body></html>");
w.document.close();var go=function(){w.focus();w.print()};if(window.printWhenReady)window.printWhenReady(w);else setTimeout(go,400)}</script></div>';
    return $o;
}
}

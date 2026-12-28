<?php
// includes/dash/cash_check.php — Daily cash check on the reception dashboard (same layout as the paper "Check Cash" sheet).
// Filled from invoices / payments, laid out like the paper sheet; the cashier may correct any amount and types the MoMo balances and MoMo withdrawal.
//   cc_data($pdo, $date, $cashierUid)   numbers for one day (cashierUid 0 = all cashiers)
//   cc_render($pdo)                     the panel on the dashboard (reads ?cc_date= & ?cc_cashier=)
//   cc_handle_request($pdo)             save / sign / Excel export; called at the top of dashboard.php, before any HTML
require_once __DIR__ . '/../beri_employee.php';
if (!function_exists('cc_data')) {

/** Rows of the left table (insurance etc. + how it was paid). Key => label. */
function cc_desc_rows(): array {
    return ['ins' => 'Insurance Loan', 'beri' => 'BERI Loan', 'debt' => 'Cash Handover', 'pos' => 'PoS', 'momo' => 'MoMo', 'cash' => 'Cash', 'other' => 'Other (bank / cheque)'];
}
/** Service rows of the sheet. Key => label. Only these are counted: a line that fits none (medicines, other procedures...) is left out. */
function cc_service_rows(): array {
    return ['cons' => 'Consultation', 'gyn' => 'Gynecology', 'intmed' => 'Internal Medicine', 'ped' => 'Pediatre', 'derm' => 'Dermatology',
        'consdent' => 'Consultation Dentist', 'dent' => 'Dental Procedures', 'labv' => 'Labo Volonte', 'labcovid' => 'Labo Covid-19', 'labp' => 'Labo Prescrit',
        'echo' => 'Echography', 'physio' => 'Physiotherapy', 'minor' => 'Minor Surgery', 'fp' => 'Family Planning', 'vacc' => 'Vaccination',
        'couns' => 'Counseling', 'circ' => 'Circumcision', 'hosp' => 'Hospitalization', 'cert' => 'Certificate medic'];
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
        // Labo Volonte: the patient came straight to the nurse, who ordered the tests (an order with no consultation).
        // Labo Prescrit: the tests were requested through a consultation.
        if (isset($r['nurse_order']) && $r['nurse_order'] !== null && $r['nurse_order'] !== '') return (int)$r['nurse_order'] ? 'labv' : 'labp';
        // Line not linked to an order: nurses order only on Laboratory / Nursing visits, so those are Volonte
        return $has($vdep, 'laborator', 'nursing') ? 'labv' : 'labp';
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

function cc_data(PDO $pdo, string $date, int $cashier = 0, ?string $from = null, ?string $to = null, int $asUser = 0, string $asName = ''): array {
    $from = $from ?? "$date 00:00:00"; $to = $to ?? "$date 23:59:59";   // money counted between these two moments
    $names = cc_cashiers($pdo);
    $users = []; foreach (dx_rows($pdo, "SELECT id, first_name, last_name, employee_id FROM users") as $u) $users[(int)$u['id']] = $u;
    $emps = [];  foreach (dx_rows($pdo, "SELECT id, employee_no FROM employees") as $e) $emps[(int)$e['id']] = $e['employee_no'];
    // payment_records.created_by is an EMPLOYEE id; billing treats employee id == user id when both exist, else it goes through employee_no.
    // Users who can have produced employee id $emp: user $emp itself when employee $emp exists, or a user without an
    // employee of their own id whose employee_no points to it. When both fit, the invoice's payment_received_by decides.
    $userOfEmp = function (int $emp, int $rb = 0) use ($users, $emps): int {
        if ($emp <= 0 || !isset($emps[$emp])) return $rb;
        $cand = [];
        if (isset($users[$emp])) $cand[] = $emp;
        foreach ($users as $uid => $u) if ($u['employee_id'] !== null && $u['employee_id'] === $emps[$emp] && !isset($emps[$uid])) $cand[] = $uid;
        if (!$cand) return $rb;
        return in_array($rb, $cand, true) ? $rb : $cand[0];
    };
    $mine = fn(int $uid) => $cashier === 0 || $uid === $cashier;
    $seen = [];   // cashier ids that appear in the data
    $desc = array_fill_keys(array_keys(cc_desc_rows()), []);
    $svc = array_fill_keys(array_keys(cc_service_rows()), []);
    $pay = array_fill_keys(array_keys(cc_service_rows()), []);
    $svcAll = $visitRows = $visitPayer = [];
    $method = fn($m) => ['cash' => 'cash', 'card' => 'pos', 'pos' => 'pos', 'mobile_money' => 'momo', 'momo' => 'momo'][strtolower((string)$m)] ?? 'other';

    // Money received (by payment date): it belongs to whoever took it (received_by_user; older payments: the employee who recorded it).
    // A refund is a negative payment and comes off the money of whoever gave it back.
    $rbu = cc_ensure_receiver($pdo) ? 'pr.received_by_user' : 'NULL';
    foreach (dx_rows($pdo, "SELECT pr.amount_paid a, pr.payment_method m, pr.created_by cb, i.payment_received_by rb, $rbu rbu FROM payment_records pr JOIN invoices i ON i.id = pr.invoice_id
            WHERE pr.status = 'completed' AND TIMESTAMP(pr.payment_date, COALESCE(pr.payment_time, TIME(pr.created_at), '00:00:00')) BETWEEN ? AND ?", [$from, $to]) as $r) {
        $uid = (int)$r['rbu'] ?: $userOfEmp((int)$r['cb'], (int)$r['rb']);
        if (!$mine($uid)) continue;
        $k = $method($r['m']);
        $desc[$k][$uid] = ($desc[$k][$uid] ?? 0) + (float)$r['a']; $seen[$uid] = 1;
    }
    // Invoices paid without a payment record (older payment screens): their paid_amount counts on the invoice's day, for
    // whoever received it (else whoever made the invoice) — the Sales Report's rule.
    $legacy = [];
    foreach (dx_rows($pdo, "SELECT i.id inv, i.paid_amount a, i.payment_method m, COALESCE(i.payment_received_by, i.created_by) rb FROM invoices i
            WHERE i.created_at BETWEEN ? AND ? AND i.status NOT IN ('cancelled','draft') AND i.paid_amount > 0 AND COALESCE(i.payment_method,'') <> 'unpaid'
              AND NOT EXISTS (SELECT 1 FROM payment_records x WHERE x.invoice_id = i.id)", [$from, $to]) as $r) {
        $uid = (int)$r['rb']; $legacy[(int)$r['inv']] = $uid;
        if (!$mine($uid)) continue;
        $k = $method($r['m'] ?: 'cash');
        $desc[$k][$uid] = ($desc[$k][$uid] ?? 0) + (float)$r['a']; $seen[$uid] = 1;
    }
    // Credit and debt (by invoice date) belong to whoever opened the visit (registered the patient): an unpaid balance stays
    // on them as debt, even when someone else takes the money later (that money then counts for the one who took it).
    foreach (dx_rows($pdo, "SELECT i.id inv, i.created_by cb, v.opened_by ob, i.payment_type pt, i.insurance_id ins, i.total, i.paid_amount, i.balance, i.status, i.beri_share FROM invoices i
            LEFT JOIN visits v ON v.id = i.visit_id
            WHERE i.created_at BETWEEN ? AND ? AND i.status NOT IN ('cancelled','draft')", [$from, $to]) as $r) {
        $uid = (int)$r['ob'] ?: (int)$r['cb'];
        if (!$mine($uid)) continue;
        $total = (float)$r['total'];
        $insShare = ($r['pt'] !== 'self_pay' && (int)$r['ins'] > 0) ? max(0, $total - min($total, max(0, (float)$r['paid_amount'] + (float)$r['balance']))) : 0;
        $k = (int)$r['ins'] === 44 ? 'beri' : 'ins';
        // BERI employee with another insurer: the part BERI covers goes to BERI Loan, the rest to the insurer
        if ((float)$r['beri_share'] > 0 && ($b = beri_split($pdo, (int)$r['inv']))) { $insShare = $b['insurer']; $desc['beri'][$uid] = ($desc['beri'][$uid] ?? 0) + $b['beri']; $seen[$uid] = 1; }
        if ($insShare > 0) { $desc[$k][$uid] = ($desc[$k][$uid] ?? 0) + $insShare; $seen[$uid] = 1; }
        if (in_array($r['status'], ['issued', 'partial'], true) && (float)$r['balance'] > 0) { $desc['debt'][$uid] = ($desc['debt'][$uid] ?? 0) + (float)$r['balance']; $seen[$uid] = 1; }
    }
    // Doctor of each visit (and of each department of the visit), as the Turnover table: the consultation in that department, else the visit's latest
    $docVD = $docV = $consDep = $firstDep = [];   // + departments each visit was opened in (one consultation per service opened)
    foreach (dx_rows($pdo, "SELECT c.visit_id, c.department_id, c.doctor_id,
                COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), c.doctor_name, 'Unknown doctor') name
            FROM consultations c LEFT JOIN users u ON u.id = c.doctor_id
            WHERE c.visit_id IN (SELECT i.visit_id FROM invoices i WHERE i.created_at BETWEEN ? AND ? AND i.visit_id IS NOT NULL) ORDER BY c.id", [$from, $to]) as $c) {
        $doc = ['d' . (int)$c['doctor_id'] . '|' . $c['name'], $c['name']];
        $docVD[$c['visit_id'] . '|' . (int)$c['department_id']] = $doc; $docV[(int)$c['visit_id']] = $doc;
        $consDep[(int)$c['visit_id']][(int)$c['department_id']] = true; $firstDep[(int)$c['visit_id']] ??= (int)$c['department_id'];
    }
    $docs = [];   // doctor columns: key => name

    // Services given (by invoice date): PATIENTS per service, per doctor and per payer (one patient counts once per cell)
    // nurse_order: for a lab line linked to its order, 1 = ordered without a consultation (nurse), 0 = ordered through a consultation
    $hasLink = false;
    try { $hasLink = (bool)$pdo->query("SHOW COLUMNS FROM medical_orders LIKE 'invoice_item_id'")->fetch(); } catch (Throwable $e) {}
    $nurseOrder = $hasLink ? "(SELECT mo.consultation_id IS NULL FROM medical_orders mo WHERE mo.invoice_item_id = ii.id AND mo.status <> 'cancelled' ORDER BY mo.id LIMIT 1)" : 'NULL';
    foreach (dx_rows($pdo, "SELECT ii.invoice_id inv, i.patient_id pid, i.visit_id vid, COALESCE(NULLIF(ii.department_id,0), NULLIF(i.department_id,0), v.department_id) depid,
                i.created_by cb, v.opened_by ob, i.payment_type pt, i.insurance_id ins, ic.name insname, ii.category, ii.description, ii.quantity, sc.speciality,
                dp.name dname, vd.name visit_dept, $nurseOrder nurse_order
            FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id LEFT JOIN visits v ON v.id = i.visit_id LEFT JOIN service_catalog sc ON sc.id = ii.service_id
            LEFT JOIN departments dp ON dp.id = COALESCE(ii.department_id, i.department_id, v.department_id) LEFT JOIN departments vd ON vd.id = v.department_id
            LEFT JOIN insurance_companies ic ON ic.id = i.insurance_id
            WHERE i.created_at BETWEEN ? AND ? AND i.status NOT IN ('cancelled','draft')", [$from, $to]) as $r) {
        $uid = (int)$r['ob'] ?: (int)$r['cb'];   // patients count for whoever opened the visit
        if (!$mine($uid)) continue;
        $seen[$uid] = 1;
        $key = cc_service_key($r);
        if (!isset($svc[$key])) continue;   // not a service of the sheet (medicines, other procedures...): not counted
        // One "patient" = one opening x one way of payment: a visit opened in two services (two consultations) counts as two
        // patients, and so does a visit billed to two payers (insurer and private, or two insurers) - even under the same payer.
        $vid = (int)$r['vid']; $dep = (int)$r['depid'];
        $open = $vid ? (isset($consDep[$vid][$dep]) ? $dep : ($firstDep[$vid] ?? 0)) : 0;   // lab, pharmacy... belong to the main opening
        $pk = cc_payer_key($r['insname'], $r['pt'] !== 'self_pay' && (int)$r['ins'] > 0);
        $pid = ($vid ? 'v' . $vid : 'p' . (int)$r['pid']) . '|' . $open . '|' . $pk;
        [$dk, $dn] = $docVD[(int)$r['vid'] . '|' . (int)$r['depid']] ?? $docV[(int)$r['vid']] ?? ['none', 'No doctor'];
        // Visits without any consultation (no doctor) are left out of the services table, so the doctor columns,
        // # Total, the payers and General Total all count the same patients. The money tables still include them.
        if ($dk === 'none') continue;
        $docs[$dk] = $dn;
        $svc[$key][$dk][$pid] = true;
        $svcAll[$key][$pid] = true;
        $visitRows[$pid][$key] = true;
        $visitPayer[$pid] = $pk;
    }
    // Sets of patients -> counts
    foreach ($svc as $k => $byDoc) foreach ($byDoc as $dk => $set) $svc[$k][$dk] = count($set);
    $payTotal = array_count_values($visitPayer);   // each patient once, under their one payer
    $svcTotal = [];
    foreach (array_keys($svc) as $k) $svcTotal[$k] = count($svcAll[$k] ?? []);
    // General total: each patient once, on the service they came for = the first row of the sheet they went to.
    // Consultation rows come first, so a consulted patient counts on its consultation; a patient who came only to
    // the lab counts on Labo Volonte, and so on.
    $general = [];
    $order = array_keys(cc_service_rows());
    // Payer columns use the same rule: a patient is one person for the insurer / way of payment, so they show once,
    // on the service they came for, even when they also had other services the same visit.
    foreach ($visitRows as $p => $rowsOf) foreach ($order as $k) if (isset($rowsOf[$k])) { $general[$k] = ($general[$k] ?? 0) + 1; $pay[$k][$visitPayer[$p]] = ($pay[$k][$visitPayer[$p]] ?? 0) + 1; break; }
    uksort($docs, fn($a, $b) => ($a === 'none') <=> ($b === 'none') ?: strcasecmp($docs[$a], $docs[$b]));
    // Columns: every active cashier (or the one chosen) plus anyone else who has data that day
    $cols = [];
    foreach ($names as $id => $n) if ($mine($id)) $cols[$id] = $n;
    foreach (array_keys($seen) as $id) if (!isset($cols[$id])) $cols[$id] = $id && isset($users[$id]) ? trim($users[$id]['first_name'] . ' ' . $users[$id]['last_name']) : 'Not recorded';
    // Cashier / receptionist looking at the sheet: every transaction of the period is shown as theirs, in one column with their name
    if ($asUser > 0) {
        foreach ($desc as $k => $byUser) $desc[$k] = $byUser ? [$asUser => array_sum($byUser)] : [];
        $cols = [$asUser => $asName !== '' ? $asName : 'Me'];
    }
    // Hand-typed part
    $manual = null;
    try { $q = $pdo->prepare("SELECT * FROM cash_checks WHERE check_date = ? AND cashier_id = ?"); $q->execute([$date, $cashier]); $manual = $q->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
    $prevCounted = null;   // yesterday's counted cash is the usual start of today
    try {
        $p = $pdo->prepare("SELECT cash_counted FROM cash_checks WHERE check_date < ? AND cashier_id = ? AND cash_counted IS NOT NULL ORDER BY check_date DESC LIMIT 1");
        $p->execute([$date, $cashier]); $v = $p->fetchColumn(); if ($v !== false) $prevCounted = (float)$v;
    } catch (Throwable $e) {}
    return ['from' => $from, 'to' => $to, 'date' => $date, 'cashier' => $cashier, 'cols' => $cols, 'desc' => $desc, 'svc' => $svc, 'svc_total' => $svcTotal, 'general' => $general, 'pay_total' => $payTotal, 'docs' => $docs, 'pay' => $pay, 'manual' => $manual, 'prev' => $prevCounted,
            'table_ok' => cc_table_exists($pdo)];
}
function cc_table_exists(PDO $pdo): bool {
    try { $pdo->query("SELECT 1 FROM cash_checks LIMIT 1"); } catch (Throwable $e) { return false; }
    static $ov = false;   // hand-typed replacements of the money rows (JSON: row key => amount), added once
    if (!$ov) { $ov = true; try { if (!$pdo->query("SHOW COLUMNS FROM cash_checks LIKE 'overrides'")->fetch()) $pdo->exec("ALTER TABLE cash_checks ADD COLUMN overrides TEXT NULL"); } catch (Throwable $e) {} }
    return true;
}

/** Sum of one row over the shown cashier columns. */
function cc_sum(array $row, array $cols): float { $s = 0; foreach ($cols as $id => $_) $s += $row[$id] ?? 0; return $s; }

/** The three tables. $edit true = the hand-typed cells are inputs (inside a form), false = plain values (print / Excel). */
function cc_tables(array $d, bool $edit, bool $locked): string {
    $cols = $d['cols']; $m = $d['manual'] ?? [];
    $f = fn($n) => number_format((float)$n);
    $cell = fn($n) => '<td class="r">' . ($n ? $f($n) : '') . '</td>';
    // Laid out like the paper sheet: left = Description / Total, MoMo under it; right = the day's cash (date / Frw).
    $dash = fn($n) => round((float)$n) ? $f($n) : '-';
    $HD1 = ' style="background:#4d4d1f;color:#fff"'; $HD2 = ' style="background:#8e3b3b;color:#fff"';
    $GRN = 'background:#d6e9dc;'; $ORG = 'background:#f8cbad;';
    $h = '<div class="cc-sheet"><div><table class="cc"><thead><tr><th' . $HD1 . '>Description</th><th' . $HD1 . '></th><th class="r"' . $HD1 . '>Total</th></tr></thead><tbody>';
    $grand = 0;
    // Money rows: always the system figures (worked out from invoices and payments), never typed. Everything below follows them.
    $canType = $edit && !$locked;
    $val = [];
    foreach (cc_desc_rows() as $k => $_) $val[$k] = cc_sum($d['desc'][$k] ?? [], $cols);
    foreach (cc_desc_rows() as $k => $label) {
        if ($k === 'other' && !$val['other']) continue;
        $rs = $val[$k]; $grand += $rs;
        $h .= '<tr><td>' . dx_h($label) . '</td><td class="r">' . ($rs ? $f($rs) : '') . '</td>'
            . '<td class="r b" id="cc-t-' . $k . '" data-v="' . round($rs) . '" style="' . $GRN . '">' . $dash($rs) . '</td></tr>';
    }
    $h .= '<tr class="tt"><td>Total Invoice</td><td class="r" id="cc-total-a">' . $dash($grand) . '</td><td class="r" id="cc-total" style="' . $GRN . '">' . $dash($grand) . '</td></tr></tbody></table>';

    // Cash of the day: Total Cash = Initial + Received; Balance Cash = Total Cash - Versement POS - Versement MoMo - Versement Cash
    $cashIn = $val['cash']; $posIn = $val['pos']; $momoIn = $val['momo'];
    $dep = (float)($m['cash_deposit'] ?? 0); $wd = (float)($m['withdrawal'] ?? 0);
    $initial = $m ? (float)($m['initial_cash'] ?? 0) : (float)($d['prev'] ?? 0);   // a new day starts from yesterday's counted cash
    $received = $cashIn + $posIn + $momoIn;
    $totalCash = $initial + $received;
    $balance = $totalCash - $posIn - $momoIn - $dep;
    $counted = isset($m['cash_counted']) && $m['cash_counted'] !== null ? (float)$m['cash_counted'] : null;
    // MoMo fees are worked out, not typed: (Opening - Closing) - Withdrawal + MoMo received
    $mOpen = (float)($m['momo_open'] ?? 0); $mClose = (float)($m['momo_close'] ?? 0);
    $mFees = ($mOpen - $mClose) - $wd + $momoIn;
    $inp = fn($name, $v) => $canType ? '<input type="number" step="1" name="' . $name . '" value="' . dx_h($v === null ? '' : round($v)) . '" class="cc-in" oninput="ccRecalc()">' : '<b>' . ($v === null ? '' : $dash($v)) . '</b>';
    $r2 = fn($label, $v, $st = '') => '<tr><td>' . $label . '</td><td class="r"' . ($st ? ' style="' . $st . '"' : '') . '>' . $v . '</td></tr>';

    // MoMo, under the Description table
    $h .= '<table class="cc" style="margin-top:14px"><thead><tr><th' . $HD1 . '>Description</th><th class="r"' . $HD1 . '></th></tr></thead><tbody>'
        . $r2('MoMo Opening balance', $inp('momo_open', $mOpen))
        . $r2('MoMo Closing balance', $inp('momo_close', $mClose))
        . $r2('MoMo Withdrawal', $inp('withdrawal', $wd))
        . $r2('MoMo received', '<span id="cc-momo-sys" data-v="' . round($momoIn) . '">' . $dash($momoIn) . '</span>'
            // MoMo fees are no longer shown on the sheet, but still worked out and saved
            . ($canType ? '<input type="hidden" name="momo_fees" id="cc-momo-fees-in" value="' . round($mFees) . '">' : ''))
        . '</tbody></table></div>';

    // Right: the day's cash (only Cash Received = Cash + PoS + MoMo)
    $h .= '<div><table class="cc"><thead><tr><th class="r"' . $HD2 . '>' . dx_h(date('d/m/Y', strtotime($d['date']))) . '</th><th' . $HD2 . '>Frw</th></tr></thead><tbody>'
        . $r2('Cash Received', '<span id="cc-r-recv">' . $dash($received) . '</span>')
        . '</tbody></table></div></div>';

    // Services x doctor and x payer: number of patients (a patient counts once per cell, and in every service they went to)
    $payers = cc_payers(); unset($payers['otherins']); $docs = $d['docs'] ?? [];   // "Other insurer" gives its place to the General Total
    $h .= '<div class="cc-wide"><table class="cc"><thead><tr><th>Services (patients)</th>';
    foreach ($docs as $n) $h .= '<th class="r">' . dx_h($n) . '</th>';
    if (!$docs) $h .= '<th class="r">Doctors</th>';
    $h .= '<th class="r"># Total</th>';
    foreach ($payers as $p) $h .= '<th class="r"># ' . dx_h($p[0]) . '</th>';
    $h .= '<th class="r">General Total</th>';
    $h .= '</tr></thead><tbody>'; $allT = 0; $genT = 0; $payT = array_fill_keys(array_keys($payers), 0); $docT = array_fill_keys(array_keys($docs), 0);
    foreach (cc_service_rows() as $k => $label) {
        $rs = $d['svc_total'][$k] ?? 0; $allT += $rs;
        $h .= '<tr><td>' . dx_h($label) . '</td>';
        foreach ($docs as $dk => $_) { $v = $d['svc'][$k][$dk] ?? 0; $docT[$dk] += $v; $h .= $cell($v); }
        if (!$docs) $h .= '<td></td>';
        $h .= '<td class="r b">' . ($rs ? $f($rs) : '') . '</td>';
        foreach ($payers as $pk => $_) { $v = $d['pay'][$k][$pk] ?? 0; $payT[$pk] += $v; $h .= $cell($v); }
        $g = $d['general'][$k] ?? 0; $genT += $g; $h .= '<td class="r b">' . ($g ? $f($g) : '') . '</td>';
        $h .= '</tr>';
    }
    $h .= '<tr class="tt"><td>TOTAL</td>'; foreach ($docT as $s) $h .= '<td class="r">' . $f($s) . '</td>';
    if (!$docs) $h .= '<td></td>';
    $h .= '<td class="r">' . $f($allT) . '</td>'; foreach ($payers as $pk => $_) $h .= '<td class="r">' . $f($d['pay_total'][$pk] ?? 0) . '</td>';
    $h .= '<td class="r">' . $f($genT) . '</td></tr></tbody></table></div>';
    return $h;
}

function cc_can_sign(PDO $pdo): bool {
    return (int)dx_val($pdo, "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug IN ('admin','accountant','managing_director','clinical_director')", [(int)($_SESSION['user_id'] ?? 0)]) > 0;
}
/** From / to of the sheet: cc_date + cc_ft (start, default 00:00) and cc_td + cc_tt (end, default same day 23:59). Saved figures stay on the start date. */
function cc_range(array $src): array {
    $date = cc_valid_date($src['cc_date'] ?? '');
    $tm = fn($v, $def) => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $def;
    $ft = $tm($src['cc_ft'] ?? '', '00:00'); $tt = $tm($src['cc_tt'] ?? '', '23:59');
    $td = isset($src['cc_td']) && $src['cc_td'] !== '' ? cc_valid_date($src['cc_td']) : $date;
    $from = "$date $ft:00"; $to = "$td $tt:59";
    if ($to < $from) { $td = $date; $tt = '23:59'; $to = "$date 23:59:59"; }
    return ['date' => $date, 'ft' => $ft, 'td' => $td, 'tt' => $tt, 'from' => $from, 'to' => $to,
            'qs' => 'cc_date=' . urlencode($date) . '&cc_ft=' . urlencode($ft) . '&cc_td=' . urlencode($td) . '&cc_tt=' . urlencode($tt)];
}
function cc_valid_date($v): string { return is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v) ? $v : date('Y-m-d'); }
/** The logged-in account when it is not a supervisor (cashier / receptionist): [user id, name]; [0, ''] for supervisors. */
function cc_viewer(PDO $pdo): array {
    if (cc_can_sign($pdo)) return [0, ''];
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $n = trim((string)dx_val($pdo, "SELECT CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) FROM users WHERE id = ?", [$uid]));
    return [$uid, $n !== '' ? $n : 'Me'];
}
/** Whose money the sheet counts: a cashier / receptionist only ever their own (the money they took, the debts and insurance
 *  of the patients they registered); a supervisor sees everyone (0) or one cashier. */
function cc_cashier_for(PDO $pdo, $requested): int {
    return cc_can_sign($pdo) ? max(0, (int)($requested ?? 0)) : (int)($_SESSION['user_id'] ?? 0);
}
/** payment_records.received_by_user (who took the money), added once; same column as pr_ensure_receiver() in billing-calc.php. */
function cc_ensure_receiver(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM payment_records LIKE 'received_by_user'")->fetch())
            $pdo->exec("ALTER TABLE payment_records ADD COLUMN received_by_user INT NULL, ADD INDEX idx_pr_received_by_user (received_by_user)");
        $ok = true;
    } catch (Throwable $e) { $ok = false; }
    return $ok;
}

/** Page that shows the sheet (forms, Excel link and redirects go back to it): dashboard.php by default,
 *  report.php?module=reports&sub=personalised on the Reports "Personalised Detail" tab. */
function cc_page(?string $set = null): string { static $p = 'dashboard.php'; if ($set !== null) $p = $set; return $p; }
function cc_url(string $qs): string { $p = cc_page(); return $p . (strpos($p, '?') === false ? '?' : '&') . $qs; }
/** Hidden inputs carrying the page's own query (module / sub) through a GET form. */
function cc_keep_inputs(): string {
    $q = []; parse_str((string)parse_url(cc_page(), PHP_URL_QUERY), $q); $o = '';
    foreach ($q as $k => $v) if (is_string($v)) $o .= '<input type="hidden" name="' . dx_h($k) . '" value="' . dx_h($v) . '">';
    return $o;
}

/** Save / sign / Excel. Must run before any output (dashboard.php calls it first). */
function cc_handle_request(PDO $pdo): void {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) return;
    if (($_GET['cc_export'] ?? '') === '1') {
        $rg = cc_range($_GET);
        [$vu, $vn] = cc_viewer($pdo);
        $d = cc_data($pdo, $rg['date'], cc_cashier_for($pdo, $_GET['cc_cashier'] ?? null), $rg['from'], $rg['to'], $vu, $vn);
        $locked = !empty($d['manual']['signed_at']);
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="Check Cash ' . $d['date'] . '.xls"');
        echo "\xEF\xBB\xBF<html><head><meta charset=\"utf-8\"><style>td,th{border:1px solid #999;padding:3px 6px}th{background:#e5e7eb}.r{text-align:right}.tt td{font-weight:bold}</style></head><body><h3>BERI CLINIC - Check Cash " . dx_h($d['date']) . '</h3>' . cc_tables($d, false, $locked) . '</body></html>';
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['cc_action'])) return;
    $back = cc_url(cc_range($_POST)['qs'] . '&cc_cashier=' . cc_cashier_for($pdo, $_POST['cc_cashier'] ?? null));
    $fail = function (string $msg) use ($back) { $_SESSION['cc_msg'] = $msg; header('Location: ' . $back . '#cash-check'); exit; };
    if (!hash_equals((string)($_SESSION['cc_csrf'] ?? ''), (string)($_POST['cc_csrf'] ?? ''))) $fail('Session expired, please try again.');
    if (!cc_table_exists($pdo)) $fail('The cash check table is missing. Run migrate.php first.');
    $date = cc_valid_date($_POST['cc_date'] ?? ''); $cashier = cc_cashier_for($pdo, $_POST['cc_cashier'] ?? null);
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
        $pdo->prepare("UPDATE cash_checks SET signed_by = ?, signed_at = NOW() WHERE check_date = ? AND cashier_id = ? AND signed_at IS NULL")->execute([$uid, $date, $cashier]);
        $_SESSION['cc_msg'] = 'Signed and locked.';
    } else $_SESSION['cc_msg'] = 'Saved.';
    header('Location: ' . $back . '#cash-check'); exit;
}

function cc_render(PDO $pdo): string {
    $rg = cc_range($_GET); $date = $rg['date']; $cashier = cc_cashier_for($pdo, $_GET['cc_cashier'] ?? null);
    if (empty($_SESSION['cc_csrf'])) $_SESSION['cc_csrf'] = bin2hex(random_bytes(16));
    [$vu, $vn] = cc_viewer($pdo);
    $d = cc_data($pdo, $date, $cashier, $rg['from'], $rg['to'], $vu, $vn);
    $m = $d['manual']; $locked = !empty($m['signed_at']);
    $names = cc_cashiers($pdo);
    $msg = $_SESSION['cc_msg'] ?? ''; unset($_SESSION['cc_msg']);
    $who = $vu ? $vn : ($cashier ? ($names[$cashier] ?? trim((string)dx_val($pdo, "SELECT CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) FROM users WHERE id = ?", [$cashier])) ?: 'Cashier') : 'All cashiers');
    $o = '<style>
.cc-box{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:16px;margin-top:18px}.cc-box h3{margin:0 0 4px;font-size:16px}
.cc-bar{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin:10px 0}.cc-bar label{display:flex;flex-direction:column;font-size:10px;font-weight:650;text-transform:uppercase;color:#6b7280;gap:3px}
.cc-bar input,.cc-bar select{padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px}
.cc-btn{padding:7px 14px;border:0;border-radius:6px;background:#2563eb;color:#fff;font-size:13px;cursor:pointer;text-decoration:none;display:inline-block}.cc-btn.g{background:#fff;color:#374151;border:1px solid #d1d5db}.cc-btn.ok{background:#15803d}
table.cc{border-collapse:collapse;width:100%;font-size:12.5px;margin-top:10px}table.cc th,table.cc td{border:1px solid #d1d5db;padding:5px 8px}table.cc th{background:#f3f4f6;text-align:left}
table.cc .r{text-align:right}table.cc .b{font-weight:650}table.cc tr.tt td{background:#f9fafb;font-weight:650}
.cc-two{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:14px}.cc-sheet{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:24px;align-items:start;max-width:980px}.cc-wide{overflow-x:auto;margin-top:14px}.cc-in{width:100px;max-width:100%;text-align:right;padding:4px 6px;border:1px solid #9ca3af;border-radius:5px}
.cc-msg{padding:8px 12px;border-radius:6px;background:#ecfdf5;color:#065f46;margin:8px 0;font-size:13px}.cc-lock{padding:8px 12px;border-radius:6px;background:#fef3c7;color:#92400e;margin:8px 0;font-size:13px}
@media(max-width:1100px){.cc-sheet{grid-template-columns:1fr}}@media(max-width:800px){.cc-two{grid-template-columns:1fr}}</style>';
    $o .= '<div class="cc-box" id="cash-check"><h3>Daily cash check</h3><div style="font-size:12.5px;color:#6b7280">Calculated automatically from your invoices and payments of the period.</div>';
    $o .= '<form class="cc-bar" method="get" action="' . dx_h(strtok(cc_page(), '?')) . '">' . cc_keep_inputs() . '<label>From date<input type="date" name="cc_date" value="' . dx_h($date) . '"></label><label>From time<input type="time" name="cc_ft" value="' . dx_h($rg['ft']) . '"></label>'
        . '<label>To date<input type="date" name="cc_td" value="' . dx_h($rg['td']) . '"></label><label>To time<input type="time" name="cc_tt" value="' . dx_h($rg['tt']) . '"></label>';
    if (cc_can_sign($pdo)) {   // supervisors may look at any cashier; a cashier only ever sees their own day
        $o .= '<label>Cashier<select name="cc_cashier"><option value="0">All cashiers</option>';
        foreach ($names as $id => $n) $o .= '<option value="' . $id . '"' . ($id === $cashier ? ' selected' : '') . '>' . dx_h($n) . '</option>';
        $o .= '</select></label>';
    } else $o .= '<label>Cashier<span style="padding:7px 10px;border:1px solid #e5e7eb;border-radius:6px;background:#f9fafb;font-size:13px;text-transform:none;color:#111827">' . dx_h($who) . '</span></label>';
    $o .= '<button class="cc-btn" type="submit">Generate</button>'
        . '<a class="cc-btn g" href="' . dx_h(cc_url('cc_export=1&' . $rg['qs'] . '&cc_cashier=' . $cashier)) . '">Excel</a>'
        . '<button class="cc-btn g" type="button" onclick="ccPrint()">Print</button>'
        . '<button class="cc-btn g" type="button" onclick="ccPdf()" title="Download as PDF"><i class="fas fa-file-pdf" style="color:#dc2626"></i> PDF</button></form>';
    if ($msg) $o .= '<div class="cc-msg">' . dx_h($msg) . '</div>';
    if (!$d['table_ok']) $o .= '<div class="cc-lock">The cash check table is missing. Run migrate.php once, then reload.</div>';
    if ($locked) $o .= '<div class="cc-lock">Signed and locked on ' . dx_h($m['signed_at']) . '. It can no longer be changed.</div>';
    $o .= '<form method="post" action="' . dx_h(cc_page()) . '"><input type="hidden" name="cc_csrf" value="' . dx_h($_SESSION['cc_csrf']) . '"><input type="hidden" name="cc_date" value="' . dx_h($date) . '"><input type="hidden" name="cc_ft" value="' . dx_h($rg['ft']) . '"><input type="hidden" name="cc_td" value="' . dx_h($rg['td']) . '"><input type="hidden" name="cc_tt" value="' . dx_h($rg['tt']) . '"><input type="hidden" name="cc_cashier" value="' . $cashier . '">';
    $o .= '<div id="cc-report"><div style="font-weight:650;margin-top:6px">' . dx_h($who) . ' - ' . dx_h(date('d/m/Y H:i', strtotime($rg['from'])) . ' to ' . date('d/m/Y H:i', strtotime($rg['to']))) . '</div>' . cc_tables($d, true, $locked) . '</div>';
    if (!$locked) {
        $o .= '<div style="margin-top:12px;display:flex;gap:8px"><button class="cc-btn" name="cc_action" value="save">Save</button>';
        if (cc_can_sign($pdo)) $o .= '<button class="cc-btn ok" name="cc_action" value="sign" onclick="return confirm(\'Sign and lock this day? It cannot be changed afterwards.\')">Sign and lock</button>';
        $o .= '</div>';
    }
    $o .= '</form><script>
// Live, like the sheet: Total Invoice and Cash Received (Cash + POS + MoMo) follow the typed amounts;
// MoMo fees = (Opening - Closing) - Withdrawal + MoMo received. Updates while the cashier types.
function ccRecalc(){var el=function(i){return document.getElementById(i);},q=function(n){return document.querySelector("input[name="+n+"]");};

var fmt=function(n){return Math.round(n).toLocaleString("en-US");},dash=function(n){return Math.round(n)?fmt(n):"-";},num=function(e){return e?(parseFloat(e.value)||0):0;};
var set=function(i,v){var e=el(i);if(e)e.textContent=dash(v);};
var rv=function(e){return e.value===""?(parseFloat(e.dataset.sys)||0):(parseFloat(e.value)||0);};
var g=function(k){var e=q("ov_"+k);if(e)return rv(e);var s=el("cc-t-"+k);return s?(parseFloat(s.dataset.v)||0):0;};
var ov=document.querySelectorAll("input.cc-ov"),t=0;
ov.forEach(function(e){var v=rv(e);t+=v;var ch=e.value!==""&&Math.round(parseFloat(e.value)||0)!==Math.round(parseFloat(e.dataset.sys)||0);e.style.background=ch?"#fffbeb":"";e.style.borderColor=ch?"#f59e0b":"";
var tc=el("cc-t-"+e.name.slice(3));if(tc){tc.dataset.v=v;tc.textContent=dash(v);}});
if(ov.length){set("cc-total",t);set("cc-total-a",t);}
var c=g("cash"),p=g("pos"),mo=g("momo"),ini=num(q("initial_cash")),dep=num(q("cash_deposit"));
set("cc-r-recv",c+p+mo);set("cc-r-total",ini+c+p+mo);set("cc-r-pos",p);set("cc-r-momo",mo);
var ms=el("cc-momo-sys");if(ms){ms.dataset.v=mo;ms.textContent=dash(mo);}
var fee=(num(q("momo_open"))-num(q("momo_close")))-num(q("withdrawal"))+mo;set("cc-momo-fees",fee);var mi=el("cc-momo-fees-in");if(mi)mi.value=Math.round(fee);

}
// Download as PDF (A4 landscape). Page 1: letterhead, title / cashier / period, the three money tables, signatures. Page 2: services table.
function ccPdf(){if(typeof html2pdf==="undefined"){alert("PDF library not loaded. Reload the page and try again.");return;}
var r=document.getElementById("cc-report");if(!r)return;
var esc=function(t){return String(t==null?"":t).replace(/[&<>"]/g,function(ch){return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[ch];});};
var c=r.cloneNode(true),src=r.querySelectorAll("input"),dst=c.querySelectorAll("input");
dst.forEach(function(inp,i){if(inp.type==="hidden"||inp.type==="checkbox"){inp.remove();return;}var v=src[i]?src[i].value:"";var b=document.createElement("b");b.textContent=v===""?"":Math.round(parseFloat(v)||0).toLocaleString("en-US");inp.replaceWith(b);});
var head=c.firstElementChild,who=head?head.textContent.trim():"";if(head)head.remove();
var wide=c.querySelector(".cc-wide"),wideHtml="";if(wide){wideHtml=wide.outerHTML;wide.remove();}
var gen=esc(new Date().toLocaleString());
var css="*{box-sizing:border-box}.pdf{font-family:Arial,sans-serif;color:#111}.pdf .lh img{display:block;width:52%!important;margin:0 auto 6px!important}"
+".pdf .hd{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:2px solid #1e3a8a;padding-bottom:6px;margin-bottom:12px}.pdf .hd .t{font-size:18px;font-weight:700;color:#1e3a8a}.pdf .hd .w{font-size:12px;font-weight:600;margin-top:2px}.pdf .hd .g{font-size:9.5px;color:#64748b;text-align:right}"
+".pdf table.cc{width:100%;border-collapse:collapse;margin-top:0}.pdf table.cc th,.pdf table.cc td{border:1px solid #9ca3af}.pdf table.cc th{background:#e8eef8;text-align:left;font-weight:700}.pdf .r{text-align:right}.pdf .b{font-weight:700}.pdf table.cc tr.tt td{background:#f1f5f9;font-weight:700}"
+".pdf .p1 .cc-sheet{display:grid;grid-template-columns:1.15fr 1fr;gap:22px;align-items:start}.pdf .p1 .cc-sheet>div{overflow:visible!important}.pdf .p1 table.cc th,.pdf .p1 table.cc td{font-size:11.5px;padding:6px 8px}"
+".pdf .sig{display:flex;justify-content:space-between;margin-top:46px;font-size:11px}.pdf .sig div{width:38%}.pdf .sig .ln{border-bottom:1px solid #111;height:30px;margin-bottom:4px}"
+".pdf .p2 .hd2{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:2px solid #1e3a8a;padding-bottom:5px;margin-bottom:10px}.pdf .p2 .hd2 .t{font-size:15px;font-weight:700;color:#1e3a8a}.pdf .p2 .hd2 .w{font-size:11px;font-weight:600}.pdf .p2 .hd2 .g{font-size:9.5px;color:#64748b}"
+".pdf .p2 .cc-wide{margin-top:0;overflow:visible!important}.pdf .p2 table.cc{table-layout:auto}.pdf .p2 table.cc th,.pdf .p2 table.cc td{font-size:9px;padding:4px 4px;overflow-wrap:anywhere}.pdf .p2 table.cc th{font-size:8.5px;line-height:1.2;vertical-align:bottom;white-space:normal;overflow-wrap:normal}.pdf .p2 table.cc td:first-child{white-space:nowrap}";
var d=document.createElement("div");d.className="pdf";d.id="ccpdf-root";
d.innerHTML="<style>"+css+"</style><div class=\"p1\"><div class=\"lh\">"+(window.letterhead?window.letterhead():"")+"</div>"
+"<div class=\"hd\"><div><div class=\"t\">Daily Cash Check</div><div class=\"w\">"+esc(who)+"</div></div><div class=\"g\">Generated "+gen+"</div></div>"
+c.innerHTML
+"<div class=\"sig\"><div><div class=\"ln\"></div>Cashier: name and signature</div><div><div class=\"ln\"></div>Supervisor: name and signature</div></div></div>"
+(wideHtml?"<div class=\"p2\"><div class=\"hd2\"><div><div class=\"t\">Services given (number of patients)</div><div class=\"w\">"+esc(who)+"</div></div><div class=\"g\">Daily Cash Check - page 2</div></div>"+wideHtml+"</div>":"");
var W=281,H=194;   // inner A4 landscape page in mm (8 mm margins)
d.style.cssText="width:"+W+"mm;background:#fff;position:absolute;left:-10000px;top:0;";
document.body.appendChild(d);
var go=function(){
  var pageH=d.getBoundingClientRect().width*H/W,top0=function(){return d.getBoundingClientRect().top;};
  // page 2 always starts on a new page: fill the rest of page 1 with blank space
  var p2=d.querySelector(".p2");
  if(p2){var t=p2.getBoundingClientRect().top-top0(),rest=pageH-(t%pageH);if(rest>1&&rest<pageH){var sp=document.createElement("div");sp.style.height=(rest+1)+"px";p2.parentNode.insertBefore(sp,p2);}}
  // keep every table row whole: a row that would cross a page edge gets a blank spacer before it, pushing it to the next page
  var t0=top0(),shift=0,rows=Array.prototype.slice.call(d.querySelectorAll("table > tbody > tr")),pos=rows.map(function(tr){var q=tr.getBoundingClientRect();return [q.top-t0,q.height];});
  rows.forEach(function(tr,i){var h=pos[i][1];if(!h||h>=pageH)return;var t=pos[i][0]+shift,p=Math.floor(t/pageH);
    if(Math.floor((t+h-0.5)/pageH)>p){var gap=(p+1)*pageH-t+1,sp=document.createElement("tr");sp.innerHTML="<td colspan=\"99\" style=\"height:"+gap+"px;padding:0;border:0;background:#fff\"></td>";tr.parentNode.insertBefore(sp,tr);shift+=gap;}});
  var fullW=d.scrollWidth,fullH=d.scrollHeight;
  document.body.removeChild(d);d.style.position="";d.style.left="";d.style.top="";
  var name=("Cash_check_"+who).replace(/[^\w\-]+/g,"_").replace(/_+/g,"_").slice(0,90);
  html2pdf().set({margin:8,filename:name+".pdf",image:{type:"jpeg",quality:0.98},
    html2canvas:{scale:2,useCORS:true,x:0,y:0,scrollX:0,scrollY:0,width:fullW,height:fullH,windowWidth:fullW+40,windowHeight:fullH+200,onclone:function(doc){var e=doc.getElementById("ccpdf-root");if(!e)return;var k=e.parentNode;k.style.margin="0";k.style.left="0";k.style.right="auto";if(k.parentNode)k.parentNode.style.overflow="visible";}},
    jsPDF:{unit:"mm",format:"a4",orientation:"landscape"},pagebreak:{mode:["css","legacy"]}}).from(d).save();};
var img=d.querySelector("img");if(img&&!img.complete){img.onload=img.onerror=go;}else go();}
function ccPrint(){var r=document.getElementById("cc-report");var w=window.open("","_blank");if(!w)return;
var inputs=r.querySelectorAll("input");var html=r.innerHTML;
w.document.write("<html><head><title>Check Cash</title><style>body{font-family:Arial,sans-serif;font-size:12px;padding:16px}table{border-collapse:collapse;width:100%;margin-top:8px}th,td{border:1px solid #888;padding:3px 6px}th{background:#eee;text-align:left}.r{text-align:right}.tt td{font-weight:bold}.cc-two{display:grid;grid-template-columns:1fr 1fr;gap:12px}.cc-sheet{display:grid;grid-template-columns:1.15fr 1fr;gap:16px;align-items:start}input{border:0;text-align:right;width:90px}</style></head><body>"+(window.letterhead?window.letterhead():"")+"<h3>Daily cash check</h3>"+html+"<p style=\"margin-top:30px\">Cashier: ____________ &nbsp;&nbsp; Supervisor: ____________</p></body></html>");
w.document.close();var go=function(){w.focus();w.print()};if(window.printWhenReady)window.printWhenReady(w);else setTimeout(go,400)}</script></div>';
    return $o;
}
}

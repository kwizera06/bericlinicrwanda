<?php
// includes/data_extraction.php — "Data extraction tool" report (Reports & HMIS > Data Extraction): one row per invoice line,
// laid out like the old system's monthly Excel export (No, Date, Time, Dr names, Name, Age, PID, Receptionist, Insurance,
// TM %, Service, Item, Paid amount, Amount) with its footer (Main total, Unpaid total, Balance, Cash in hand).
//
// Rules (one place, so the numbers can be checked):
//  - Period: invoices created between From and To, cancelled invoices excluded (same as the Turnover and Sales reports).
//  - Amount: the line's share of the invoice total (by line value), so the lines of an invoice add up to its total.
//  - Paid amount: the settled part of the line. The patient's share is settled in proportion to what they paid
//    (completed payments, else invoices.paid_amount); a line with no patient share (insurer pays everything) counts as settled.
//  - Main total = sum of Amount; Unpaid total = sum of (Amount - Paid amount); Balance = Main total - Unpaid total;
//    Cash in hand = money the patients actually paid on those invoices, shared over the lines the same way.
//  - Dr names: the doctor of the consultation in the line's department on that visit, else the visit's latest consultation,
//    else the nurse who billed it, else blank. Receptionist: who opened the visit, else who created the invoice.
//  - TM % (ticket moderateur): the patient's copay percentage; 100 for private (self-pay) patients.
//  - Service: Consultation, Laboratory, Medicine, Consumable, Hospitalization, or Acts for everything else.
//  - The location lines of the header come from hospital_settings (de_province, de_district, de_sector), else the defaults below.
require_once __DIR__ . '/turnover.php';   // tv_kind(), billing-calc.php (getPatientCopayPercentage, itemsPatientShare)

/** From / To of the report (GET de_from / de_to), default this month up to today. */
function de_range(array $src): array {
    $ok = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);
    $from = $ok($src['de_from'] ?? null) ? $src['de_from'] : date('Y-m-01');
    $to = $ok($src['de_to'] ?? null) ? $src['de_to'] : date('Y-m-d');
    if ($to < $from) [$from, $to] = [$to, $from];
    return [$from, $to];
}

/** Time window (GET de_tfrom / de_tto, HH:MM), '' when not set. Joined to From / To: the report starts at From + From time
 *  and ends at To + To time, so a night shift (e.g. 09/12 20:00 to 10/12 08:00) can be pulled as one period. */
function de_times(array $src): array {
    $ok = fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    return [$ok($src['de_tfrom'] ?? null) ? $src['de_tfrom'] : '', $ok($src['de_tto'] ?? null) ? $src['de_tto'] : ''];
}

/** Age on a date, like the old sheet: "N month" under 5 years, else "N yrs". */
function de_age(?string $dob, string $on): string {
    if (!$dob || $dob === '0000-00-00') return '';
    try { $d = (new DateTime($dob))->diff(new DateTime(substr($on, 0, 10))); } catch (Throwable $e) { return ''; }
    if ($d->invert) return '';
    $months = $d->y * 12 + $d->m;
    return $months < 60 ? $months . ' month' : $d->y . ' yrs';
}

/** Item name without the billing prefixes ("Medication — ", "Lab Test — "...) and the "[Ins. agreed: ...]" note. */
function de_item(string $desc): string {
    $s = preg_replace('/\s*\[(Ins\.|Insurance)[^\]]*\]/u', '', $desc);
    $s = preg_replace('/^(Medication|Lab Test|Consultation Fee|Consumable|Procedure|Imaging|Radiology)\s*[—–-]\s*/u', '', $s);
    return trim($s);
}

/** Every line of the period, in date order. */
function de_rows(PDO $pdo, string $from, string $to): array {
    $q = $pdo->prepare("
        SELECT ii.id, ii.invoice_id, ii.category, ii.description, ii.quantity, ii.unit_price, ii.insurance_price, ii.patient_topup,
               ii.apply_insurance, ii.is_private, ii.discount, ii.total, ii.service_id, ii.item_id,
               COALESCE(ii.created_at, ii.added_at, i.created_at) AS line_at,
               sc.speciality, sc.procedure_name, it.is_medication,
               i.patient_id, i.visit_id, i.total AS inv_total, i.payment_type, i.insurance_id, i.paid_amount, i.payment_method,
               i.discount_spread, i.status AS inv_status, i.created_by, i.beri_share,
               COALESCE(NULLIF(ii.department_id,0), NULLIF(i.department_id,0), v.department_id) AS dep,
               v.opened_by, p.patient_no, p.first_name, p.last_name, p.date_of_birth, ic.name AS ins_name,
               (SELECT COUNT(*) FROM payment_records x WHERE x.invoice_id = i.id) AS n_rec,
               (SELECT COALESCE(SUM(x.amount_paid),0) FROM payment_records x WHERE x.invoice_id = i.id AND x.status = 'completed') AS rec_paid
        FROM invoice_items ii
        JOIN invoices i ON i.id = ii.invoice_id
        LEFT JOIN visits v ON v.id = i.visit_id
        LEFT JOIN patients p ON p.id = i.patient_id
        LEFT JOIN insurance_companies ic ON ic.id = i.insurance_id
        LEFT JOIN service_catalog sc ON sc.id = ii.service_id
        LEFT JOIN items it ON it.id = ii.item_id
        WHERE i.status <> 'cancelled' AND i.created_at >= ? AND i.created_at < DATE_ADD(?, INTERVAL 1 DAY)
        ORDER BY ii.invoice_id, ii.id");
    $q->execute([$from, $to]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$lines) return [];

    $inv = []; $visits = []; $feeVisit = []; $uids = [];
    foreach ($lines as $l) {
        $inv[$l['invoice_id']][] = $l;
        if ($l['visit_id']) $visits[(int)$l['visit_id']] = true;
        if (in_array(strtolower((string)$l['category']), ['consultation', 'consult'], true)) $feeVisit[(int)$l['visit_id']] = true;
        $uids[(int)$l['opened_by']] = true; $uids[(int)$l['created_by']] = true;
    }
    // Doctors (same rule as the Turnover table)
    $byVisitDep = $byVisit = [];
    if ($visits) {
        $in = implode(',', array_map('intval', array_keys($visits)));
        foreach ($pdo->query("SELECT c.visit_id, c.department_id, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), c.doctor_name, '') AS name
                              FROM consultations c LEFT JOIN users u ON u.id = c.doctor_id WHERE c.visit_id IN ($in) ORDER BY c.id") as $c) {
            $byVisitDep[$c['visit_id'] . '|' . (int)$c['department_id']] = $c['name'];
            $byVisit[(int)$c['visit_id']] = $c['name'];
        }
    }
    $nurseOf = [];
    $in = implode(',', array_map('intval', array_keys($inv)));
    try {
        foreach ($pdo->query("SELECT nr.invoice_id, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS name
                              FROM nursing_records nr LEFT JOIN users u ON u.id = nr.administered_by WHERE nr.invoice_id IN ($in) ORDER BY nr.id") as $n) {
            $nurseOf[$n['invoice_id']] ??= $n['name'];
        }
    } catch (Throwable $e) {}
    $users = [];
    unset($uids[0]);
    if ($uids) foreach ($pdo->query("SELECT id, TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) n FROM users WHERE id IN (" . implode(',', array_keys($uids)) . ")") as $u) $users[(int)$u['id']] = $u['n'];

    $svcLabel = ['consult' => 'Consultation', 'lab_pre' => 'Laboratory', 'lab_vol' => 'Laboratory', 'med' => 'Medicine',
                 'consum' => 'Consumable', 'hosp' => 'Hospitalization'];
    $copay = []; $out = [];
    foreach ($inv as $invId => $items) {
        $h = $items[0];
        $total = (float)$h['inv_total'];
        $insured = in_array($h['payment_type'], ['insurance', 'mixed'], true) && (int)$h['insurance_id'] > 0;
        $tm = 100.0;
        if ($insured) {
            $k = $h['patient_id'] . '|' . $h['insurance_id'] . '|' . $h['visit_id'];
            $tm = $copay[$k] ??= invoiceRate($pdo, (int)$invId) ?? getPatientCopayPercentage($pdo, (int)$h['patient_id'], (int)$h['insurance_id']);
        }
        $beri = (float)$h['beri_share'] > 0 ? beri_split($pdo, (int)$invId) : null;   // BERI employee with another insurer
        $patShare = $beri ? $beri['patient'] : itemsPatientShare($items, $tm, $total, (bool)$h['discount_spread']);
        $cash = (int)$h['n_rec'] > 0 ? (float)$h['rec_paid'] : ($h['payment_method'] === 'unpaid' ? 0.0 : (float)$h['paid_amount']);
        $settled = $patShare > 0 ? min(1.0, max(0.0, $cash / $patShare)) : ($h['inv_status'] === 'draft' ? 0.0 : 1.0);
        $lineSum = array_sum(array_map(fn($l) => max(0, (float)$l['total']), $items));
        $vid = (int)$h['visit_id'];
        $visitHasConsult = isset($byVisit[$vid]) || isset($feeVisit[$vid]);
        $rec = $users[(int)$h['opened_by']] ?? $users[(int)$h['created_by']] ?? '';
        foreach ($items as $l) {
            $w = $lineSum > 0 ? max(0, (float)$l['total']) / $lineSum : 1 / count($items);
            $amount = round($total * $w);
            $beriPart = min($amount, $beri['lines'][$l['id']] ?? 0.0);
            $amount -= $beriPart;
            $doc = $byVisitDep[$vid . '|' . (int)$l['dep']] ?? $byVisit[$vid] ?? $nurseOf[$invId] ?? '';
            $out[] = [
                'at' => $l['line_at'],
                'doctor' => $doc,
                'name' => trim($l['last_name'] . ' ' . $l['first_name']),
                'age' => de_age($l['date_of_birth'], (string)$l['line_at']),
                'pid' => (string)$l['patient_no'],
                'receptionist' => $rec,
                'insurance' => $insured && !(int)$l['is_private'] ? (string)($l['ins_name'] ?: 'Insurance') : 'PRIVATE',
                'tm' => (int)$l['is_private'] ? 100.0 : $tm,
                'service' => $svcLabel[tv_kind($l, $visitHasConsult)] ?? 'Acts',
                'item' => de_item((string)$l['description']) . ((int)$l['is_private'] ? ' (charged private, insured patient)' : ''),
                'paid' => round($amount * $settled),
                'amount' => $amount,
                'cash' => $cash * $w,
            ];
            // the BERI part is its own line under BERI insurance: the totals stay the same and the insurance filter finds it
            if ($beriPart > 0) $out[] = ['insurance' => beri_insurer_name($pdo), 'tm' => 0, 'item' => de_item((string)$l['description']) . ' (BERI share)', 'paid' => $beriPart, 'amount' => $beriPart, 'cash' => 0.0] + end($out);
        }
    }
    usort($out, fn($a, $b) => strcmp($a['at'], $b['at']));
    return $out;
}

/** Filters of the page (GET): insurance, service, doctor, receptionist and a free search. */
function de_filter(array $rows, array $src): array {
    $f = [];
    foreach (['insurance', 'service', 'doctor', 'receptionist'] as $k) if (isset($src['de_' . $k]) && is_string($src['de_' . $k]) && $src['de_' . $k] !== '') $f[$k] = $src['de_' . $k];
    $q = isset($src['de_q']) && is_string($src['de_q']) ? trim($src['de_q']) : '';
    [$tf, $tt] = de_times($src);
    [$from, $to] = de_range($src);
    $start = $tf !== '' ? $from . ' ' . $tf . ':00' : '';
    $end = $tt !== '' ? $to . ' ' . $tt . ':59' : '';
    if (!$f && $q === '' && $start === '' && $end === '') return $rows;
    return array_values(array_filter($rows, function ($r) use ($f, $q, $start, $end) {
        if ($start !== '' && $r['at'] < $start) return false;
        if ($end !== '' && $r['at'] > $end) return false;
        foreach ($f as $k => $v) if ($r[$k] !== $v) return false;
        return $q === '' || stripos($r['name'] . ' ' . $r['pid'] . ' ' . $r['item'], $q) !== false;
    }));
}

function de_totals(array $rows): array {
    $t = ['main' => 0.0, 'unpaid' => 0.0, 'cash' => 0.0];
    foreach ($rows as $r) { $t['main'] += $r['amount']; $t['unpaid'] += $r['amount'] - $r['paid']; $t['cash'] += $r['cash']; }
    $t['balance'] = $t['main'] - $t['unpaid'];
    return $t;
}

/** Header block of the sheet: [label, value] lines. */
function de_header(PDO $pdo): array {
    $s = [];
    try { foreach ($pdo->query("SELECT setting_key, setting_value FROM hospital_settings WHERE setting_key IN ('hospital_name','de_province','de_district','de_sector')") as $r) $s[$r['setting_key']] = trim((string)$r['setting_value']); } catch (Throwable $e) {}
    return [['PROVINCE', ($s['de_province'] ?? '') ?: 'KIGALI'], ['ADMINISTRATIVE DISTRICT', ($s['de_district'] ?? '') ?: 'GASABO'],
            ['ADMINISTRATIVE SECTOR', ($s['de_sector'] ?? '') ?: 'KIMIRONKO'], ['HEALTH FACILITY', ($s['hospital_name'] ?? '') ?: 'BERI CLINIC']];
}

/** The Excel download (XML Spreadsheet: opens in Excel and WPS), same layout as the old export. Sends and exits. */
function de_export(PDO $pdo, string $from, string $to, array $rows): void {
    $x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $str = fn($v, $st = '') => '<Cell' . ($st ? ' ss:StyleID="' . $st . '"' : '') . '><Data ss:Type="String">' . $x($v) . '</Data></Cell>';
    $num = fn($v, $st = 'n') => '<Cell ss:StyleID="' . $st . '"><Data ss:Type="Number">' . (0 + $v) . '</Data></Cell>';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="Data_extraction_' . $from . '_to_' . $to . '.xls"');
    echo '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>'
        . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'
        . '<Styles><Style ss:ID="Default"><Font ss:FontName="Calibri" ss:Size="10"/></Style>'
        . '<Style ss:ID="b"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1"/></Style>'
        . '<Style ss:ID="t"><Font ss:FontName="Calibri" ss:Size="14" ss:Bold="1"/></Style>'
        . '<Style ss:ID="h"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1"/><Interior ss:Color="#D9E1F2" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/></Borders></Style>'
        . '<Style ss:ID="n"><NumberFormat ss:Format="#,##0"/></Style>'
        . '<Style ss:ID="nb"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1"/><NumberFormat ss:Format="#,##0"/></Style>'
        . '<Style ss:ID="d"><NumberFormat ss:Format="dd/mm/yyyy"/></Style><Style ss:ID="tm"><NumberFormat ss:Format="hh:mm:ss"/></Style>'
        . '</Styles><Worksheet ss:Name="Report"><Table>';
    foreach ([40, 70, 60, 150, 170, 60, 60, 140, 110, 45, 95, 260, 80, 80] as $w) echo '<Column ss:Width="' . $w . '"/>';
    $hd = de_header($pdo);
    [$tf, $tt] = de_times($_GET);
    foreach ($hd as $i => [$k, $v]) echo '<Row><Cell ss:Index="2" ss:StyleID="b"><Data ss:Type="String">' . $x($k) . '</Data></Cell><Cell ss:Index="6" ss:StyleID="b"><Data ss:Type="String">' . $x($v) . '</Data></Cell>'
        . ($i === 1 ? '<Cell ss:Index="10" ss:StyleID="b"><Data ss:Type="String">Period</Data></Cell>' . $str($from . ($tf !== '' ? ' ' . $tf : '') . ' to ' . $to . ($tt !== '' ? ' ' . $tt : '')) : '') . '</Row>';
    echo '<Row>' . $str('Data extraction tool', 't') . '</Row><Row>';
    foreach (['No', 'Date', 'Time', 'Dr names', 'Name', 'Age', 'PID', 'Receptionist', 'Insurance', 'TM %', 'Service', 'Item', 'Paid amount', 'Amount'] as $c) echo $str($c, 'h');
    echo '</Row>';
    foreach ($rows as $i => $r) {
        $ts = strtotime($r['at']);
        echo '<Row>' . $num($i + 1, 'Default')
            . '<Cell ss:StyleID="d"><Data ss:Type="DateTime">' . date('Y-m-d\T00:00:00', $ts) . '</Data></Cell>'
            . '<Cell ss:StyleID="tm"><Data ss:Type="DateTime">1899-12-31T' . date('H:i:s', $ts) . '</Data></Cell>'
            . $str($r['doctor']) . $str($r['name']) . $str($r['age']) . $str($r['pid']) . $str($r['receptionist']) . $str($r['insurance'])
            . $num($r['tm'], 'Default') . $str($r['service']) . $str($r['item']) . $num($r['paid']) . $num($r['amount']) . '</Row>';
    }
    $t = de_totals($rows);
    foreach ([['Main total', $t['main']], ['Unpaid total', $t['unpaid']], ['Balance', $t['balance']], ['Cash in hand', round($t['cash'])]] as [$k, $v])
        echo '<Row>' . $str($k, 'b') . '<Cell ss:Index="14" ss:StyleID="nb"><Data ss:Type="Number">' . (0 + $v) . '</Data></Cell></Row>';
    echo '<Row/><Row><Cell ss:Index="2" ss:StyleID="b"><Data ss:Type="String">Prepared by</Data></Cell><Cell ss:Index="8" ss:StyleID="b"><Data ss:Type="String">Verified by</Data></Cell></Row>';
    echo '</Table></Worksheet></Workbook>';
    exit;
}

/** The page body (filters, totals, table). */
function de_render(PDO $pdo): string {
    [$from, $to] = de_range($_GET);
    [$tf, $tt] = de_times($_GET);
    $all = de_rows($pdo, $from, $to);
    $rows = de_filter($all, $_GET);
    $t = de_totals($rows);
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $n = fn($v) => number_format((float)$v, 0, '.', ',');
    $sel = function (string $key, string $label) use ($all, $e) {
        $vals = array_unique(array_filter(array_column($all, $key), fn($v) => $v !== ''));
        natcasesort($vals);
        $cur = (string)($_GET['de_' . $key] ?? '');
        $o = '<label>' . $label . '<select name="de_' . $key . '"><option value="">All</option>';
        foreach ($vals as $v) $o .= '<option' . ($v === $cur ? ' selected' : '') . '>' . $e($v) . '</option>';
        return $o . '</select></label>';
    };
    $qs = $_GET; unset($qs['de_all'], $qs['de_export']);
    $base = 'report.php?' . http_build_query(['module' => 'reports', 'sub' => 'data-extraction'] + $qs);
    $showAll = !empty($_GET['de_all']); $limit = 1000;

    $h = '<style>
.de{background:#fff;border-radius:10px;box-shadow:var(--shadow);padding:16px}
.de-bar{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:12px}
.de-bar label{display:flex;flex-direction:column;font-size:11px;font-weight:600;color:var(--gray-500);gap:3px}
.de-bar input,.de-bar select{padding:7px 9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:#fff;max-width:200px}
.de-btn{padding:8px 14px;border:1px solid var(--gray-200);border-radius:6px;background:#fff;cursor:pointer;font-size:13px;font-weight:600;text-decoration:none;color:#374151;display:inline-flex;gap:6px;align-items:center}
.de-btn.p{background:var(--primary-color);color:#fff;border-color:var(--primary-color)}
.de-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:12px}
.de-cards div{border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px}.de-cards b{display:block;font-size:18px}.de-cards span{font-size:11px;color:#6b7280}
.de-wrap{overflow:auto;max-height:70vh;border:1px solid #e5e7eb;border-radius:8px}
.de table{border-collapse:collapse;width:100%;font-size:12px}
.de th,.de td{padding:5px 8px;border-bottom:1px solid #eef0f3;white-space:nowrap;text-align:left}
.de th{position:sticky;top:0;background:#f9fafb;font-weight:600;z-index:1}
.de td.r,.de th.r{text-align:right}.de tr.un td{background:#fff7ed}
.de tfoot td{font-weight:700;background:#f3f4f6}
.de-note{font-size:11px;color:#6b7280;margin-top:8px}
</style>';
    $h .= '<div class="de"><form class="de-bar" method="get" action="report.php"><input type="hidden" name="module" value="reports"><input type="hidden" name="sub" value="data-extraction">'
        . '<label>From<input type="date" name="de_from" value="' . $e($from) . '"></label><label>From time<input type="time" name="de_tfrom" value="' . $e($tf) . '"></label>'
        . '<label>To<input type="date" name="de_to" value="' . $e($to) . '"></label><label>To time<input type="time" name="de_tto" value="' . $e($tt) . '"></label>'
        . $sel('insurance', 'Insurance') . $sel('service', 'Service') . $sel('doctor', 'Dr names') . $sel('receptionist', 'Receptionist')
        . '<label>Search<input type="text" name="de_q" value="' . $e($_GET['de_q'] ?? '') . '" placeholder="Patient, PID or item"></label>'
        . '<button class="de-btn p" type="submit"><i class="fas fa-search"></i> Generate</button></form>';
    $h .= '<div class="de-cards"><div><b>' . $n(count($rows)) . '</b><span>Lines</span></div><div><b>' . $n($t['main']) . '</b><span>Main total</span></div>'
        . '<div><b style="color:#dc2626">' . $n($t['unpaid']) . '</b><span>Unpaid total</span></div><div><b>' . $n($t['balance']) . '</b><span>Balance</span></div>'
        . '<div><b style="color:#059669">' . $n($t['cash']) . '</b><span>Cash in hand</span></div></div>';
    if (!$rows) return $h . '<div style="padding:30px;text-align:center;color:#9ca3af">No invoice lines in this period.</div></div>';

    $h .= '<div class="de-wrap"><table><thead><tr><th>No</th><th>Date</th><th>Time</th><th>Dr names</th><th>Name</th><th>Age</th><th>PID</th><th>Receptionist</th><th>Insurance</th><th class="r">TM %</th><th>Service</th><th>Item</th><th class="r">Paid amount</th><th class="r">Amount</th></tr></thead><tbody>';
    foreach ($rows as $i => $r) {
        if (!$showAll && $i >= $limit) break;
        $ts = strtotime($r['at']);
        $h .= '<tr' . ($r['paid'] < $r['amount'] ? ' class="un"' : '') . '><td>' . ($i + 1) . '</td><td>' . date('d/m/Y', $ts) . '</td><td>' . date('H:i', $ts) . '</td><td>' . $e($r['doctor']) . '</td><td>' . $e($r['name']) . '</td><td>' . $e($r['age']) . '</td><td>' . $e($r['pid']) . '</td><td>' . $e($r['receptionist']) . '</td><td>' . $e($r['insurance']) . '</td><td class="r">' . $e(rtrim(rtrim(number_format($r['tm'], 2, '.', ''), '0'), '.')) . '</td><td>' . $e($r['service']) . '</td><td>' . $e($r['item']) . '</td><td class="r">' . $n($r['paid']) . '</td><td class="r">' . $n($r['amount']) . '</td></tr>';
    }
    $h .= '</tbody><tfoot>';
    foreach ([['Main total', $t['main']], ['Unpaid total', $t['unpaid']], ['Balance', $t['balance']], ['Cash in hand', $t['cash']]] as [$k, $v]) $h .= '<tr><td colspan="13">' . $k . '</td><td class="r">' . $n($v) . '</td></tr>';
    $h .= '</tfoot></table></div>';
    if (!$showAll && count($rows) > $limit) $h .= '<div class="de-note">Showing the first ' . $n($limit) . ' of ' . $n(count($rows)) . ' lines (the totals count them all). <a href="' . $e($base . '&de_all=1') . '">Show all</a> or download for Excel.</div>';
    $h .= '<div class="de-note">Invoices created in the period, cancelled ones excluded. Amount = the line\'s share of the invoice total. Paid amount = the settled part of the line (orange rows are not fully paid). '
        . 'Cash in hand = what the patients actually paid. TM % = the patient\'s share (100 for private).</div></div>';
    return $h;
}

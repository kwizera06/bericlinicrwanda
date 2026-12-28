<?php
// Turnover summary table for the admin dashboard (rules in includes/turnover.php).
// $form: show its own From / To picker (GET tv_from / tv_to); the page reloads at #turnover.
require_once __DIR__ . '/../turnover.php';

function tv_render(PDO $pdo, string $from, string $to, bool $form = false): string {
    $rows = tv_compute($pdo, $from, $to);
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $n = fn($v) => $v === null ? '' : number_format((float)$v, 0, '.', ',');
    $d = fn($v) => $v === null ? '' : rtrim(rtrim(number_format((float)$v, 1, '.', ','), '0'), '.');
    $cols = [
        ['# Total Patients', fn($r) => $n($r['patients'])],
        ['# Patients Consult', fn($r) => $n($r['patients_consult'])],
        ['# Consul / Labo', fn($r) => $n($r['consult_lab']), 'k'],
        ['% Consul / Labo', fn($r) => $r['pct_consult_lab'] === null ? '' : $d($r['pct_consult_lab']) . '%', 'k'],
        ['# Moyen Test / Patient', fn($r) => $d($r['tests_per_patient']), 'k'],
        ['Moyen Frw / test', fn($r) => $n($r['rwf_per_test']), 'k'],
        ['Moyen Frw / Patient Labo', fn($r) => $n($r['rwf_per_lab_patient']), 'k'],
        ['Moyen Frw / Patient', fn($r) => $n($r['rwf_per_patient']), 'k'],
        ['# Labo Prescrit', fn($r) => $n($r['lab_pre_tests'])],
    ];
    foreach (TV_COLS as $k => $label) $cols[] = [$label, fn($r) => $r[$k] ? $n($r[$k]) : '', 'm'];
    $cols[] = ['Cash Paid', fn($r) => $n($r['cash']), 't'];
    $cols[] = ['Loan Insurance', fn($r) => $n($r['insurer']), 't'];
    $cols[] = ['Invoice', fn($r) => $n($r['invoice']), 't'];

    $period = $from === $to ? date('j M Y', strtotime($from)) : date('j M Y', strtotime($from)) . ' – ' . date('j M Y', strtotime($to));
    $h = '<style>
.tv{background:#fff;border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.08);padding:16px;margin:16px 0}
.tv-top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.tv-top h3{margin:0;font-size:16px;font-weight:700}.tv-top p{margin:2px 0 0;font-size:12px;color:#6b7280}
.tv-btn{padding:8px 14px;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;font-size:13px;font-weight:600}
.tv-btn:hover{background:#f3f4f6}
.tv-acts{display:flex;gap:8px;align-items:end;flex-wrap:wrap}.tv-acts form{display:flex;gap:6px;align-items:end;flex-wrap:wrap;margin:0}
.tv-acts label{display:flex;flex-direction:column;font-size:11px;color:#6b7280;gap:2px}.tv-acts input{padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px}
.tv-pre{display:flex;gap:4px}.tv-pre a{padding:7px 10px;border:1px solid #e5e7eb;border-radius:6px;font-size:12px;color:#374151;text-decoration:none}.tv-pre a:hover{background:#f3f4f6}
.tv-wrap{overflow:auto;max-height:70vh;border:1px solid #e5e7eb;border-radius:8px}
.tv table{border-collapse:separate;border-spacing:0;font-size:12px;min-width:100%}
.tv th,.tv td{padding:5px 8px;border-bottom:1px solid #eef0f3;border-right:1px solid #eef0f3;white-space:nowrap;text-align:right}
.tv th{position:sticky;top:0;z-index:2;background:#f9fafb;font-weight:600;white-space:normal;min-width:72px;vertical-align:bottom;text-align:left;font-size:11px}
.tv th.k{background:#fde8ec}.tv th.t{background:#eef6ff}
.tv td:nth-child(1),.tv td:nth-child(2),.tv th:nth-child(1),.tv th:nth-child(2){text-align:left;position:sticky;background:#fff;z-index:1}
.tv th:nth-child(1),.tv th:nth-child(2){z-index:3;background:#f9fafb}
.tv td:nth-child(1),.tv th:nth-child(1){left:0;min-width:120px}.tv td:nth-child(2),.tv th:nth-child(2){left:120px;min-width:150px;box-shadow:2px 0 0 #e5e7eb}
.tv tr.g td{font-weight:700;background:#f3f4f6}.tv tr.g td:nth-child(1),.tv tr.g td:nth-child(2){background:#f3f4f6}
.tv tr.tot td{font-weight:800;background:#e8f5ee;border-top:2px solid #059669}.tv tr.tot td:nth-child(1),.tv tr.tot td:nth-child(2){background:#e8f5ee}
.tv td.k{background:#fffafb}
.tv-empty{padding:30px;text-align:center;color:#9ca3af}
.tv-note{font-size:11px;color:#6b7280;margin-top:8px}
</style>';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    // Keep the page's own query (e.g. report.php?module=reports&sub=personalised) in the links and the form
    $keep = array_filter(array_diff_key($_GET, ['tv_from' => 1, 'tv_to' => 1]), 'is_string');
    $lnk = fn($a, $b) => $e($path . '?' . http_build_query($keep + ['tv_from' => $a, 'tv_to' => $b]) . '#turnover');
    $hidden = '';
    foreach ($keep as $k => $v) $hidden .= '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">';
    $today = date('Y-m-d');
    $picker = !$form ? '' : '<form method="get" action="#turnover">' . $hidden . '<label>From<input type="date" name="tv_from" value="' . $e($from) . '"></label><label>To<input type="date" name="tv_to" value="' . $e($to) . '"></label><button class="tv-btn" type="submit">Apply</button></form>'
        . '<div class="tv-pre"><a href="' . $lnk($today, $today) . '">Today</a><a href="' . $lnk(date('Y-m-d', strtotime('monday this week')), $today) . '">Week</a><a href="' . $lnk(date('Y-m-01'), $today) . '">Month</a></div>';
    $h .= '<div class="tv" id="turnover"><div class="tv-top"><div><h3><i class="fas fa-table"></i> Turnover by department and doctor</h3><p>' . $e($period) . ' · invoices created in the period, cancelled ones excluded</p></div>'
        . '<div class="tv-acts">' . $picker . '<button type="button" class="tv-btn" onclick="tvXls()"><i class="fas fa-file-excel" style="color:#059669"></i> Download for Excel</button></div></div>';
    if (count($rows) <= 1) return $h . '<div class="tv-empty">No invoices in this period.</div></div>';

    $h .= '<div class="tv-wrap"><table id="tv-table"><thead><tr><th>Depart</th><th>Dr names</th>';
    foreach ($cols as $c) $h .= '<th class="' . ($c[2] ?? '') . '">' . $e($c[0]) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $cls = ['group' => 'g', 'total' => 'tot', 'row' => ''][$r['type']];
        $h .= '<tr class="' . $cls . '"><td>' . ($r['type'] === 'row' ? '' : $e($r['name'])) . '</td><td>' . ($r['type'] === 'row' ? $e($r['name']) : '') . '</td>';
        foreach ($cols as $c) $h .= '<td class="' . (($c[2] ?? '') === 'k' ? 'k' : '') . '">' . $c[1]($r) . '</td>';
        $h .= '</tr>';
    }
    $h .= '</tbody></table></div><p class="tv-note">Each line counts for the doctor who did the consultation in its department; visits without a consultation count for the nurse who billed them; "Doctor not recorded yet" = consultation billed but not yet written by a doctor; "No doctor (direct)" = no consultation at all. '
        . 'Labo Volont = tests on visits without any consultation. Loan Insurance = the insurers\' share. The Rwf columns add up to Invoice.</p></div>';
    $file = 'Turnover_' . $from . ($from === $to ? '' : '_to_' . $to) . '.xls';
    $h .= '<script>function tvXls(){const a=document.createElement("a");a.href=URL.createObjectURL(new Blob([' . json_encode(tv_xls($rows, $from, $to), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '],{type:"application/vnd.ms-excel"}));a.download=' . json_encode($file) . ';document.body.appendChild(a);a.click();a.remove();}</script>';
    return $h;
}

/**
 * The table as an Excel workbook (XML Spreadsheet, opens in Excel and WPS) laid out like the "Turnover" sheet:
 * Calibri 8, wrapped header row, pink average columns, thin borders, bold departments and total, narrow separator
 * columns after "# Labo Prescrit" and "Rwf Medicine", panes frozen at the doctor names.
 */
function tv_xls(array $rows, string $from, string $to): string {
    $x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $cols = [
        ['# Total Patients', 'patients', 'i'], ['# Patients Consult', 'patients_consult', 'i'],
        ['# Consul / Labo', 'consult_lab', 'i', 1], ['% Consul / Labo', 'pct_consult_lab', 'p', 1], ['# Moyen Test / Patient', 'tests_per_patient', 'd', 1],
        ['Moyen Frw / test', 'rwf_per_test', 'i', 1], ['Moyen Frw / Patient Labo', 'rwf_per_lab_patient', 'i', 1], ['Moyen Frw / Patient', 'rwf_per_patient', 'i', 1],
        ['# Labo Prescrit', 'lab_pre_tests', 'i'], null,
    ];
    foreach (TV_COLS as $k => $label) $cols[] = [$label, $k, 'i'];
    $cols[] = null;
    $cols[] = ['Cash Paid', 'cash', 'i']; $cols[] = ['Loan Insurance', 'insurer', 'i']; $cols[] = ['Invoice', 'invoice', 'i'];

    $b = '<Borders><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/></Borders>';
    $bh = '<Borders><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Bottom" ss:LineStyle="Double" ss:Weight="3"/></Borders>';
    $bt = '<Borders><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Top" ss:LineStyle="Double" ss:Weight="3"/><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/></Borders>';
    $pink = '<Interior ss:Color="#F2DCDB" ss:Pattern="Solid"/>';
    $fmt = ['i' => '#,##0', 'd' => '0.0', 'p' => '0.0%', 't' => '@'];
    $st = '<Style ss:ID="Default" ss:Name="Normal"><Font ss:FontName="Calibri" ss:Size="8"/><Alignment ss:Vertical="Center"/></Style>'
        . '<Style ss:ID="h"><Font ss:FontName="Calibri" ss:Size="8"/><Alignment ss:Vertical="Top" ss:WrapText="1"/>' . $bh . '</Style>'
        . '<Style ss:ID="hk"><Font ss:FontName="Calibri" ss:Size="8"/><Alignment ss:Vertical="Top" ss:WrapText="1"/>' . $bh . $pink . '</Style>'
        . '<Style ss:ID="sep"><Borders><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="2"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="2"/></Borders></Style>';
    foreach (['r' => ['', $b], 'g' => ['<Font ss:FontName="Calibri" ss:Size="8" ss:Bold="1"/>', $b], 'tot' => ['<Font ss:FontName="Calibri" ss:Size="8" ss:Bold="1"/>', $bt]] as $row => [$font, $bord]) {
        foreach ($fmt as $k => $nf) {
            $st .= '<Style ss:ID="' . $row . $k . '">' . $font . $bord . '<NumberFormat ss:Format="' . $x($nf) . '"/></Style>';
            $st .= '<Style ss:ID="' . $row . $k . 'k">' . $font . $bord . $pink . '<NumberFormat ss:Format="' . $x($nf) . '"/></Style>';
        }
    }

    $widths = [64, 110];
    foreach ($cols as $c) $widths[] = $c === null ? 5 : (in_array($c[1], ['cash', 'insurer', 'invoice'], true) ? 58 : 44);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>'
        . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'
        . '<Styles>' . $st . '</Styles>';
    $sheet = 'Summary ' . ($from === $to ? date('d_m_Y', strtotime($from)) : date('d_m', strtotime($from)) . ' to ' . date('d_m_Y', strtotime($to)));
    $xml .= '<Worksheet ss:Name="' . $x($sheet) . '"><Table>';
    foreach ($widths as $w) $xml .= '<Column ss:Width="' . $w . '"/>';

    $xml .= '<Row ss:Height="48"><Cell ss:StyleID="h"><Data ss:Type="String">Depart</Data></Cell><Cell ss:StyleID="h"><Data ss:Type="String">Dr names</Data></Cell>';
    foreach ($cols as $c) $xml .= $c === null ? '<Cell ss:StyleID="sep"/>' : '<Cell ss:StyleID="' . (isset($c[3]) ? 'hk' : 'h') . '"><Data ss:Type="String">' . $x($c[0]) . '</Data></Cell>';
    $xml .= '</Row>';

    foreach ($rows as $r) {
        $rs = ['group' => 'g', 'total' => 'tot', 'row' => 'r'][$r['type']];
        $xml .= '<Row>';
        $xml .= '<Cell ss:StyleID="' . $rs . 't"><Data ss:Type="String">' . ($r['type'] === 'row' ? '' : $x($r['name'])) . '</Data></Cell>';
        $xml .= '<Cell ss:StyleID="' . $rs . 't"><Data ss:Type="String">' . ($r['type'] === 'row' ? $x($r['name']) : '') . '</Data></Cell>';
        foreach ($cols as $c) {
            if ($c === null) { $xml .= '<Cell ss:StyleID="sep"/>'; continue; }
            $v = $r[$c[1]] ?? null;
            if ($c[2] === 'p' && $v !== null) $v = $v / 100;
            $style = $rs . $c[2] . (isset($c[3]) ? 'k' : '');
            // money columns with nothing in them stay empty, as in the sheet
            $empty = $v === null || (isset(TV_COLS[$c[1]]) && abs((float)$v) < 0.5);
            $xml .= '<Cell ss:StyleID="' . $style . '">' . ($empty ? '' : '<Data ss:Type="Number">' . ($c[2] === 'i' ? round((float)$v) : round((float)$v, 4)) . '</Data>') . '</Cell>';
        }
        $xml .= '</Row>';
    }
    $xml .= '</Table><WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel"><FreezePanes/><FrozenNoSplit/><SplitHorizontal>1</SplitHorizontal><TopRowBottomPane>1</TopRowBottomPane>'
        . '<SplitVertical>2</SplitVertical><LeftColumnRightPane>2</LeftColumnRightPane><ActivePane>0</ActivePane><Zoom>90</Zoom></WorksheetOptions></Worksheet></Workbook>';
    return $xml;
}

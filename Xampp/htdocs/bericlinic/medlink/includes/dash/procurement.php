<?php
// includes/dash/procurement.php — Procurement Officer dashboard.
// Orders = final 'purchase-order' rows of procurement_documents (what procurement.php writes); bills = supplier_invoices; requests = purchase_requests.
[$from, $to] = dx_range('month');
$po = 'procurement.php?module=procurement&sub=purchase-order';
$inv = 'procurement.php?module=procurement&sub=invoice';
$inbox = 'approval-inbox.php';

// Open PO = final order with something still to receive: ordered quantities minus what its final GRNs accepted.
// A GRN reaches its order through data.src: GRN -> inspection -> delivery note -> purchase order.
$pdDocs = [];
foreach (dx_rows($pdo, "SELECT id, doc_type, doc_no, supplier_name, amount, data FROM procurement_documents WHERE status = 'final' AND doc_type IN ('purchase-order','delivery-note','delivery-evaluation','grn')") as $r) {
    $r['data'] = json_decode((string)$r['data'], true) ?: [];
    $pdDocs[(int)$r['id']] = $r;
}
$got = [];
foreach ($pdDocs as $d) {
    if ($d['doc_type'] !== 'grn') continue;
    $o = $d;
    for ($k = 0; $k < 3 && $o; $k++) $o = $pdDocs[(int)($o['data']['src'] ?? 0)] ?? null;
    if ($o && $o['doc_type'] === 'purchase-order') foreach ($d['data']['lines'] ?? [] as $l) $got[(int)$o['id']][(int)($l['item_id'] ?? 0)] = ($got[(int)$o['id']][(int)($l['item_id'] ?? 0)] ?? 0) + (float)($l['accepted'] ?? 0);
}
$openPo = [];
foreach ($pdDocs as $pid => $d) {
    if ($d['doc_type'] !== 'purchase-order') continue;
    $want = [];
    foreach ($d['data']['items'] ?? [] as $l) if (!empty($l['item_id'])) $want[(int)$l['item_id']] = ($want[(int)$l['item_id']] ?? 0) + (float)($l['qty'] ?? 0);
    foreach ($want as $item => $qty) if (($got[$pid][$item] ?? 0) + 0.001 < $qty) {
        $due = (string)($d['data']['delivery_date'] ?? '');
        $openPo[] = ['po_number' => $d['doc_no'], 'company_name' => $d['supplier_name'], 'total_amount' => $d['amount'], 'delivery_date' => $due !== '' ? $due : null,
                     'late' => $due !== '' ? (int)round((strtotime(date('Y-m-d')) - strtotime($due)) / 86400) : null];
        break;
    }
}
usort($openPo, fn($a, $b) => ($b['late'] ?? PHP_INT_MIN) <=> ($a['late'] ?? PHP_INT_MIN));   // most overdue first, orders without a date last

// Requests awaiting approval: purchase_requests.status = 'pending' (same rule as the approval inbox).
$prPending = (int)dx_val($pdo, "SELECT COUNT(*) FROM purchase_requests WHERE status = 'pending'");
$poOpen = count($openPo);
// Overdue delivery: open PO whose required delivery date is before today.
$overdue = count(array_filter($openPo, fn($r) => ($r['late'] ?? 0) > 0));
// Unpaid supplier invoices: posted or partially_paid; amount owed = amount - paid_amount.
$unpaid = dx_rows($pdo, "SELECT COUNT(*) n, COALESCE(SUM(amount - paid_amount), 0) owed FROM supplier_invoices WHERE status IN ('posted','partially_paid')")[0] ?? ['n' => 0, 'owed' => 0];
// Spend this period = value of the purchase orders finalized with an order date in the range.
$spendWhere = "po.doc_type = 'purchase-order' AND po.status = 'final' AND po.doc_date >= ? AND po.doc_date <= ?";
$spend = (float)dx_val($pdo, "SELECT SUM(po.amount) FROM procurement_documents po WHERE $spendWhere", [$from, $to]);
// Items below reorder: items whose active stock (all batches/stores) is at or under their reorder level (level > 0).
$low = (int)dx_val($pdo, "SELECT COUNT(*) FROM (SELECT item_id FROM stock_batches WHERE is_active = 1 GROUP BY item_id HAVING MAX(reorder_level) > 0 AND SUM(quantity) <= MAX(reorder_level)) x");

echo dx_head('Procurement', "$greeting, $firstName. Purchase requests, orders and supplier invoices.", [$from, $to]);

echo dx_attention([
    ['deliveries overdue', $po, $overdue],
    ['requests awaiting approval', $inbox, $prPending],
    ['supplier invoices unpaid', $inv, $unpaid['n']],
]);

echo dx_cards([
    ['Requests awaiting approval', dx_num($prPending), 'fa-file-signature', '#d97706', 'status pending', $inbox],
    ['Open purchase orders', dx_num($poOpen), 'fa-file-invoice', '#2563eb', 'issued, not fully received', $po],
    ['Deliveries overdue', dx_num($overdue), 'fa-truck', '#dc2626', 'expected date passed, not received', $po],
    ['Supplier invoices unpaid', dx_num($unpaid['n']), 'fa-money-bill-wave', '#7c3aed', dx_money($unpaid['owed']) . ' owed', $inv],
    ['Spend this period', dx_money($spend), 'fa-coins', '#059669', 'purchase orders finalized', $po],
    ['Items below reorder level', dx_num($low), 'fa-boxes-stacked', '#ea580c', 'stock at or under minimum', 'inventory.php?module=inventory'],
]);

// Table: open POs, most overdue first (POs without an expected date last).
$rows = [];
foreach (array_slice($openPo, 0, 10) as $r) {
    $late = $r['delivery_date'] === null ? null : (int)$r['late'];
    $rows[] = [$r['po_number'], $r['company_name'] ?? '-', dx_money($r['total_amount']), $r['delivery_date'] ?? '-',
        ['html' => $late !== null && $late > 0 ? dx_badge($late . ' days', '#dc2626') : dx_badge($late === null ? 'n/a' : 'On time', '#059669')]];
}
$t1 = dx_table('Open purchase orders', ['PO', 'Supplier', '>Total', 'Expected', 'Overdue'], $rows, 'No open purchase orders', $po);

// Table: requests awaiting action (status pending), oldest first.
$rows = [];
foreach (dx_rows($pdo, "SELECT pr.pr_number, d.name dept, CONCAT_WS(' ', u.first_name, u.last_name) who, pr.request_date, pr.total_estimated
        FROM purchase_requests pr LEFT JOIN departments d ON d.id = pr.department_id LEFT JOIN users u ON u.id = pr.requested_by
        WHERE pr.status = 'pending' ORDER BY pr.request_date, pr.id LIMIT 10") as $r)
    $rows[] = [$r['pr_number'], trim(($r['dept'] ?? '') . ' ' . ($r['who'] !== '' ? '(' . $r['who'] . ')' : '')) ?: '-', $r['request_date'], dx_money($r['total_estimated'])];
$t2 = dx_table('Requests awaiting action', ['Number', 'Department / requester', 'Date', '>Amount'], $rows, 'No requests waiting', $inbox);
echo dx_grid([$t1, $t2], 2);

// Graph: spend per supplier in the period, top 10 (same spend definition as the card).
$items = [];
foreach (dx_rows($pdo, "SELECT COALESCE(NULLIF(po.supplier_name, ''), 'Unknown') n, SUM(po.amount) v FROM procurement_documents po
        WHERE $spendWhere GROUP BY n ORDER BY v DESC LIMIT 10", [$from, $to]) as $r) $items[$r['n']] = (float)$r['v'];
// Graph: spend per month, last 6 months (same definition, ignores the date filter).
[$labels, $keys] = dx_months(6);
$by = [];
foreach (dx_rows($pdo, "SELECT DATE_FORMAT(po.doc_date, '%Y-%m') m, SUM(po.amount) v FROM procurement_documents po
        WHERE po.doc_type = 'purchase-order' AND po.status = 'final' AND po.doc_date >= ? GROUP BY m", [$keys[0] . '-01']) as $r) $by[$r['m']] = (float)$r['v'];
$vals = array_map(fn($k) => $by[$k] ?? 0, $keys);
echo dx_grid([dx_bars('Spend per supplier (top 10)', $items, 'dx_money', '#2563eb'), dx_cols('Monthly spend, last 6 months', $labels, ['Spend' => $vals], ['fmt' => 'dx_money'])], 2);

echo dx_end();

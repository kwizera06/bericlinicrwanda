<?php
// includes/turnover.php — Turnover summary per department and doctor (the "Turnover" Excel sheet), from the invoices.
//
// Rules (one place, so the numbers can be checked):
//  - Period: invoices created between $from and $to (cancelled invoices excluded), the same as the Sales Report.
//  - Each invoice line belongs to the department COALESCE(line, invoice, visit) and to the doctor who did the consultation
//    in that department on that visit (else the visit's latest consultation). A visit with no consultation goes to the nurse
//    who billed the service (Nursing Care), else to "Doctor not recorded yet" (consultation billed, not yet written) or
//    "No doctor (direct)" in its department.
//  - Columns: consultation, dental, lab voluntary (visit with no consultation, written or billed) / prescribed, ultrasound & imaging,
//    physiotherapy, circumcision, hospitalisation, consumables, medicine; anything else is "procedures". They add up to Invoice.
//  - Invoice = invoice total, Cash Paid = completed payments (else paid_amount), Loan Insurance = total minus the patient's share
//    (insured invoices only) — the Sales Report's rules. An invoice's amounts are shared over its lines by line value.

require_once __DIR__ . '/billing-calc.php';

const TV_COLS = [
    'consult' => 'Rwf Consultation', 'dental' => 'Rwf Dental Proced', 'lab_vol' => 'Rwf Labo Volont', 'lab_pre' => 'Rwf Labo Prescr',
    'imaging' => 'Rwf Ultrasound', 'physio' => 'Rwf Physiotherapy', 'circ' => 'Rwf Circumcision', 'hosp' => 'Rwf Hospit',
    'proc' => 'Rwf Procedures', 'consum' => 'Rwf Consumables', 'med' => 'Rwf Medicine',
];

/** Which column a line goes to. */
function tv_kind(array $l, bool $visitHasConsult): string {
    $cat = strtolower((string)$l['category']);
    $spec = strtolower((string)($l['speciality'] ?? ''));
    $name = strtolower((string)($l['procedure_name'] ?? '') . ' ' . (string)$l['description']);
    if ($cat === 'consultation' || $cat === 'consult' || $spec === 'consultation') return 'consult';
    if ($cat === 'lab') return $visitHasConsult ? 'lab_pre' : 'lab_vol';
    if (in_array($cat, DRUG_CATEGORIES, true) || ($cat === 'emergency' && empty($l['service_id']))) {
        if ((int)($l['is_medication'] ?? 0) === 1 || str_starts_with(strtolower((string)$l['description']), 'medication')) return 'med';
        return 'consum';
    }
    if ($spec === 'dentistry' || str_contains($spec, 'dental')) return 'dental';
    if ($cat === 'radiology' || $cat === 'imaging' || str_starts_with($spec, 'imaging')) return 'imaging';
    if ($spec === 'physiotherapy' || $spec === 'occupational therapy') return 'physio';
    if (str_contains($name, 'circumcis')) return 'circ';
    if ($spec === 'hospitalization') return 'hosp';
    return 'proc';
}

function tv_compute(PDO $pdo, string $from, string $to): array {
    $q = $pdo->prepare("
        SELECT ii.id, ii.invoice_id, ii.category, ii.description, ii.quantity, ii.unit_price, ii.insurance_price, ii.patient_topup,
               ii.apply_insurance, ii.discount, ii.total, ii.service_id, ii.item_id,
               sc.speciality, sc.procedure_name, it.is_medication,
               i.patient_id, i.visit_id, i.total AS inv_total, i.payment_type, i.insurance_id, i.paid_amount, i.payment_method, i.discount_spread, i.beri_share,
               COALESCE(NULLIF(ii.department_id,0), NULLIF(i.department_id,0), v.department_id) AS dep,
               (SELECT COUNT(*) FROM payment_records x WHERE x.invoice_id = i.id) AS n_rec,
               (SELECT COALESCE(SUM(x.amount_paid),0) FROM payment_records x WHERE x.invoice_id = i.id AND x.status = 'completed') AS rec_paid
        FROM invoice_items ii
        JOIN invoices i ON i.id = ii.invoice_id
        JOIN visits v ON v.id = i.visit_id
        LEFT JOIN service_catalog sc ON sc.id = ii.service_id
        LEFT JOIN items it ON it.id = ii.item_id
        WHERE i.status <> 'cancelled' AND i.created_at >= ? AND i.created_at < DATE_ADD(?, INTERVAL 1 DAY)
        ORDER BY ii.invoice_id, ii.id");
    $q->execute([$from, $to]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);

    $inv = []; $visits = []; $feeVisit = [];
    foreach ($lines as $l) {
        $inv[$l['invoice_id']][] = $l; $visits[(int)$l['visit_id']] = true;
        if (in_array(strtolower((string)$l['category']), ['consultation', 'consult'], true)) $feeVisit[(int)$l['visit_id']] = true; // a consultation was billed
    }

    // Consulting doctors per visit (and per department of the visit)
    $byVisitDep = $byVisit = [];
    if ($visits) {
        $in = implode(',', array_map('intval', array_keys($visits)));
        foreach ($pdo->query("SELECT c.visit_id, c.department_id, c.doctor_id, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), c.doctor_name, 'Unknown doctor') AS name
                              FROM consultations c LEFT JOIN users u ON u.id = c.doctor_id WHERE c.visit_id IN ($in) ORDER BY c.id") as $c) {
            $d = ['id' => (int)$c['doctor_id'], 'name' => $c['name']];
            $byVisitDep[$c['visit_id'] . '|' . (int)$c['department_id']] = $d;
            $byVisit[(int)$c['visit_id']] = $d;
        }
    }
    // Nurses who billed services on invoices of visits without a consultation
    $nurseOf = [];
    if ($inv) {
        $in = implode(',', array_map('intval', array_keys($inv)));
        foreach ($pdo->query("SELECT nr.invoice_id, nr.administered_by, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS name
                              FROM nursing_records nr LEFT JOIN users u ON u.id = nr.administered_by WHERE nr.invoice_id IN ($in) ORDER BY nr.id") as $n) {
            if (!isset($nurseOf[$n['invoice_id']])) $nurseOf[$n['invoice_id']] = ['id' => (int)$n['administered_by'], 'name' => $n['name'] ?: 'Nurse'];
        }
    }
    $depName = [];
    foreach ($pdo->query("SELECT id, name FROM departments") as $d) $depName[(int)$d['id']] = $d['name'];

    $copay = [];
    $blank = fn() => array_fill_keys(array_keys(TV_COLS), 0.0) + ['invoice' => 0.0, 'cash' => 0.0, 'insurer' => 0.0,
        '_pat' => [], '_patConsult' => [], '_patLab' => [], 'lab_tests' => 0, 'lab_rwf' => 0.0, 'lab_pre_tests' => 0];
    $rows = [];

    foreach ($inv as $invId => $items) {
        $h = $items[0];
        $total = (float)$h['inv_total'];
        $insured = in_array($h['payment_type'], ['insurance', 'mixed'], true);
        $insurer = 0.0;
        if ($insured) {
            $k = $h['patient_id'] . '|' . $h['insurance_id'] . '|' . $h['visit_id'];
            $copay[$k] ??= invoiceRate($pdo, (int)$invId) ?? getPatientCopayPercentage($pdo, (int)$h['patient_id'], $h['insurance_id'] ? (int)$h['insurance_id'] : null);
            $insurer = max(0, $total - itemsPatientShare($items, $copay[$k], $total, (bool)$h['discount_spread']));
        }
        if ((float)$h['beri_share'] > 0 && ($b = beri_split($pdo, (int)$invId))) $insurer = $total - $b['patient'];   // BERI employee: insurer + BERI insurance
        $cash = (int)$h['n_rec'] > 0 ? (float)$h['rec_paid'] : ($h['payment_method'] === 'unpaid' ? 0.0 : (float)$h['paid_amount']);
        $lineSum = array_sum(array_map(fn($l) => max(0, (float)$l['total']), $items));
        $vid = (int)$h['visit_id'];
        $visitHasConsult = isset($byVisit[$vid]) || isset($feeVisit[$vid]); // voluntary lab = no consultation at all on the visit

        foreach ($items as $l) {
            $w = $lineSum > 0 ? max(0, (float)$l['total']) / $lineSum : 1 / count($items);
            $dep = (int)$l['dep'];
            $doc = $byVisitDep[$vid . '|' . $dep] ?? $byVisit[$vid] ?? null;
            if ($doc) { $group = $depName[$dep] ?? 'Other'; $who = $doc; }
            elseif (isset($nurseOf[$invId])) { $group = 'Nursing Care'; $who = $nurseOf[$invId]; }
            else { $group = $depName[$dep] ?? 'Other'; $who = ['id' => 0, 'name' => isset($feeVisit[$vid]) ? 'Doctor not recorded yet' : 'No doctor (direct)']; }
            $key = $group . '|' . $who['id'] . '|' . $who['name'];
            $r = &$rows[$key];
            if (!$r) $r = ['group' => $group, 'name' => $who['name']] + $blank();
            $kind = tv_kind($l, $visitHasConsult);
            $value = $total * $w;
            $r[$kind] += $value;
            $r['invoice'] += $value;
            $r['cash'] += $cash * $w;
            $r['insurer'] += $insurer * $w;
            $pid = (int)$l['patient_id'];
            $r['_pat'][$pid] = true;
            if ($kind === 'consult') $r['_patConsult'][$pid] = true;
            if ($kind === 'lab_vol' || $kind === 'lab_pre') {
                $qty = max(1, (int)$l['quantity']);
                $r['_patLab'][$pid] = true; $r['lab_tests'] += $qty; $r['lab_rwf'] += $value;
                if ($kind === 'lab_pre') $r['lab_pre_tests'] += $qty;
            }
            unset($r);
        }
    }

    // Groups (departments) with their doctors, a subtotal per group and a grand total
    $groups = [];
    foreach ($rows as $r) $groups[$r['group']][] = $r;
    uksort($groups, fn($a, $b) => ($a === 'Nursing Care') <=> ($b === 'Nursing Care') ?: strcasecmp($a, $b));
    $out = []; $all = ['group' => '', 'name' => 'Total'] + $blank();
    foreach ($groups as $g => $list) {
        usort($list, fn($a, $b) => $b['invoice'] <=> $a['invoice']);
        $sub = ['group' => $g, 'name' => $g] + $blank();
        foreach ($list as $r) { tv_add($sub, $r); tv_add($all, $r); }
        $out[] = ['type' => 'group'] + tv_finish($sub);
        foreach ($list as $r) $out[] = ['type' => 'row'] + tv_finish($r);
    }
    $out[] = ['type' => 'total'] + tv_finish($all);
    return $out;
}

function tv_add(array &$a, array $r): void {
    foreach ($r as $k => $v) {
        if (in_array($k, ['group', 'name'], true)) continue;
        if (is_array($v)) $a[$k] = $a[$k] + $v; else $a[$k] += $v;
    }
}

/** Counts and averages of the sheet's first columns. */
function tv_finish(array $r): array {
    $pat = count($r['_pat']); $con = count($r['_patConsult']); $lab = count($r['_patLab']);
    $conLab = count(array_intersect_key($r['_patConsult'], $r['_patLab']));
    $r['patients'] = $pat;
    $r['patients_consult'] = $con;
    $r['consult_lab'] = $conLab;
    $r['pct_consult_lab'] = $con ? round($conLab * 100 / $con, 1) : null;
    $r['tests_per_patient'] = $lab ? round($r['lab_tests'] / $lab, 1) : null;
    $r['rwf_per_test'] = $r['lab_tests'] ? $r['lab_rwf'] / $r['lab_tests'] : null;
    $r['rwf_per_lab_patient'] = $lab ? $r['lab_rwf'] / $lab : null;
    $r['rwf_per_patient'] = $pat ? $r['invoice'] / $pat : null;
    foreach (['_pat', '_patConsult', '_patLab'] as $k) unset($r[$k]);
    return $r;
}

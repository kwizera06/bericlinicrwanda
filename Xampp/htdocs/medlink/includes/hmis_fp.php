<?php
// includes/hmis_fp.php — Family Planning table of the HMIS report (Part A: 14 methods x 5 counts, Part B: by age).
//
// fp_compute() is a pure function (no database) so tests/hmis_fp_test.php can check the rules.
// hmis_fp_load() reads the events from the database.
//
// What counts: a client is only counted for a method when the method was SUPPLIED (a dispensed family-planning drug, or an
// implant / IUD insertion billed on the visit) at a visit that has a family-planning visit record (table fp_visits, ticked by the
// doctor). The doctor's tick says whether the visit is a new acceptor / new method / continuing / stopping.

// key => [label (as printed on the form), months of protection per supply (null = no drug, not tracked), quantity = months]
const FP_METHODS = [
    'pill_prog'   => ['Oral Contraceptives, progestative / Contraceptifs oraux, progestatif', 1, true],
    'pill_comb'   => ['Oral Contraceptives, combined / Contraceptifs oraux, combiné', 1, true],
    'depo'        => ['Injectables (Depo-Provera) / Injectables (Depo-Provera)', 3, false],
    'dmpa_sc'     => ['Injectables_DMPA-SC / Injectables_DMPA SC', 3, false],
    'noristerat'  => ['Injectables (norristerat)', 2, false],
    'implanon'    => ['Implants / Implanon NXT', 36, false],
    'jadelle'     => ['Implants / Jadelle', 60, false],
    'iud_copper'  => ['IUD_Copper / DIU', 120, false],
    'iud_horm'    => ['IUD_Hormonal', 60, false],
    'condom_m'    => ['Male condoms / Préservatifs masculins', 1, false],
    'condom_f'    => ['Female condoms / Préservatifs féminins', 1, false],
    'cycle_beads' => ['Cycle beads / MJF (Collier)', null, false],
    'lam'         => ['Lactational amenorrhea (LAM) / MAMA', null, false],
    'auto_obs'    => ['Auto-observation', null, false],
];
// Not a row of Part A: counted only in Part B (emergency contraceptives)
const FP_EXTRA_METHODS = ['emergency' => 'Emergency contraceptives / Contraceptifs d\'urgence'];
const FP_VISIT_TYPES = [
    'new_acceptor' => 'New acceptor (first time in a family-planning program)',
    'new_method'   => 'New method (used family planning before, starts a method she has not used)',
    'continuing'   => 'Continuing (same method, next supply)',
    'stopping'     => 'Stopping the method',
];
const FP_AGE_BANDS = ['15–19 Yrs/Ans', '20–24 Yrs/Ans', '25 yrs and above'];

function fp_method_label(string $k): string { return FP_METHODS[$k][0] ?? (FP_EXTRA_METHODS[$k] ?? $k); }

// Months a supply protects. Pills: one month per pack dispensed (1..12).
function fp_months(string $method, float $qty = 1): ?int {
    $m = FP_METHODS[$method] ?? null;
    if (!$m || $m[1] === null) return null;
    return $m[2] ? max(1, min(12, (int)ceil($qty))) : $m[1];
}
// Condoms do not end another method; any other method ends the one before it
function fp_class(string $method): string { return in_array($method, ['condom_m', 'condom_f'], true) ? 'condom' : $method; }

// 0 = 15-19, 1 = 20-24, 2 = 25+ ; null = younger than 15 or unknown
function fp_age_band(?string $dob, string $to): ?int {
    if (!$dob || !strtotime($dob)) return null;
    $a = (new DateTime($dob))->diff(new DateTime($to))->y;
    return $a < 15 ? null : ($a < 20 ? 0 : ($a < 25 ? 1 : 2));
}

/**
 * $supplies: every supply up to $to: patient_id, method, date (Y-m-d), qty, visit_type, post_partum, post_abortion, dob, rk (ledger key), id
 * $stops:    patient_id, method, date, rk
 * Returns lists of ledger keys (one per client) per cell: methods[key][acceptors|ppfp|new_users|stopped|active], age[acceptors|emergency|post_abortion][band]
 */
function fp_compute(array $supplies, array $stops, string $from, string $to): array {
    $in = function ($d) use ($from, $to) { return $d >= $from && $d <= $to; };
    $res = ['methods' => [], 'age' => ['acceptors' => [[], [], []], 'emergency' => [[], [], []], 'post_abortion' => [[], [], []]]];
    foreach (array_keys(FP_METHODS) as $k) $res['methods'][$k] = ['acceptors' => [], 'ppfp' => [], 'new_users' => [], 'stopped' => [], 'active' => []];

    usort($supplies, function ($a, $b) { return [$a['date'], $a['id'] ?? 0] <=> [$b['date'], $b['id'] ?? 0]; });
    $last = []; // patient => method => latest supply up to month end
    foreach ($supplies as $s) {
        if ($s['date'] > $to) continue;
        $pid = (int)$s['patient_id']; $m = $s['method'];
        if ($m !== 'emergency') $last[$pid][$m] = $s;
        if (!$in($s['date'])) continue;
        $band = fp_age_band($s['dob'] ?? null, $to);
        if (!empty($s['post_abortion']) && $band !== null) $res['age']['post_abortion'][$band][$pid] = $s['rk'];
        if ($m === 'emergency') { if ($band !== null) $res['age']['emergency'][$band][$pid] = $s['rk']; continue; }
        if (!isset($res['methods'][$m])) continue;
        $r =& $res['methods'][$m];
        $type = $s['visit_type'] ?? '';
        if ($type === 'new_acceptor') { $r['acceptors'][$pid] = $s['rk']; if ($band !== null) $res['age']['acceptors'][$band][$pid] = $s['rk']; }
        if ($type === 'new_acceptor' || $type === 'new_method') $r['new_users'][$pid] = $s['rk'];
        if (!empty($s['post_partum'])) $r['ppfp'][$pid] = $s['rk'];
        unset($r);
    }
    foreach ($stops as $st) {
        if ($in($st['date']) && isset($res['methods'][$st['method']])) $res['methods'][$st['method']]['stopped'][(int)$st['patient_id']] = $st['rk'];
    }
    // Active at month end: the method still covers the month end, was not stopped, and was not replaced by another method
    foreach ($last as $pid => $byMethod) {
        foreach ($byMethod as $m => $s) {
            $months = fp_months($m, (float)($s['qty'] ?? 1));
            if ($months === null) continue;
            if (date('Y-m-d', strtotime($s['date'] . " +$months months")) < $to) continue;
            foreach ($stops as $st) {
                if ((int)$st['patient_id'] === $pid && $st['method'] === $m && $st['date'] >= $s['date'] && $st['date'] <= $to) continue 2;
            }
            foreach ($byMethod as $m2 => $s2) {
                if ($s2['date'] > $s['date'] && fp_class($m2) !== fp_class($m) && fp_class($m2) !== 'condom') continue 2;
            }
            $res['methods'][$m]['active'][$pid] = $s['rk'];
        }
    }
    foreach ($res['methods'] as $k => $cells) foreach ($cells as $c => $l) $res['methods'][$k][$c] = array_values($l);
    foreach ($res['age'] as $k => $bands) foreach ($bands as $b => $l) $res['age'][$k][$b] = array_values($l);
    return $res;
}

// ---- database side ----------------------------------------------------------------------------------------------------------

// Supplies and stops up to $to, plus drugs dispensed in $from..$to on visits that have no family-planning record.
// Needs hmis_ledger.php (recOther). Returns [supplies, stops, unrecorded(list of ledger keys)].
function hmis_fp_load(PDO $pdo, string $from, string $to): array {
    $supplies = []; $stops = []; $unrec = [];
    $tbl = (bool)$pdo->query("SHOW TABLES LIKE 'fp_visits'")->fetch();
    $col = (bool)$pdo->query("SHOW COLUMNS FROM items LIKE 'fp_method'")->fetch();
    if (!$tbl || !$col) return [$supplies, $stops, $unrec];

    $rx = $pdo->prepare("
        SELECT ppi.id AS id, pp.id AS rx_id, pp.patient_id, pp.visit_id, i.fp_method AS method, i.name AS item_name, ppi.quantity_dispensed AS qty,
               DATE(COALESCE((SELECT MIN(sm.created_at) FROM stock_movements sm WHERE sm.reference_type='prescription' AND sm.reference_id=pp.id
                              AND sm.item_id=ppi.item_id AND sm.movement_type='dispensing'), pp.prescription_date)) AS d,
               fv.visit_type, fv.post_partum, fv.post_abortion, p.date_of_birth AS dob,
               CONCAT_WS(' ',p.first_name,p.last_name) AS pname, p.patient_no, v.visit_no, NULLIF(v.doctor_name,'') AS doctor
        FROM pharmacy_prescription_items ppi
        JOIN pharmacy_prescriptions pp ON pp.id=ppi.prescription_id AND pp.status<>'cancelled'
        JOIN items i ON i.id=ppi.item_id AND i.fp_method IS NOT NULL AND i.fp_method<>''
        JOIN visits v ON v.id=pp.visit_id AND v.status<>'cancelled'
        JOIN patients p ON p.id=pp.patient_id
        LEFT JOIN fp_visits fv ON fv.visit_id=pp.visit_id
        WHERE ppi.status='dispensed'
        HAVING d <= ? ORDER BY d, ppi.id");
    $rx->execute([$to]);
    $seen = []; // patient|method|date: one supply a day (the same Depo can be prescribed twice)
    foreach ($rx->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rk = recOther('fpx' . $r['id'], 'Family planning', ['pid' => (int)$r['patient_id'], 'pn' => $r['pname'] ?? '', 'pno' => $r['patient_no'] ?? '',
            'dx' => lcut($r['item_name'] . ' x' . (float)$r['qty'] . ($r['visit_type'] ? ' · ' . (FP_VISIT_TYPES[$r['visit_type']] ?? $r['visit_type']) : '')),
            'dr' => $r['doctor'] ?? '', 'd' => $r['d'], 'vn' => $r['visit_no'] ?? '', 'src' => 'Pharmacy module › prescription #' . $r['rx_id']]);
        if ($r['visit_type'] === null) { if ($r['d'] >= $from) $unrec[] = $rk; continue; }
        $key = $r['patient_id'] . '|' . $r['method'] . '|' . $r['d'];
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $supplies[] = ['id' => (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'method' => $r['method'], 'date' => $r['d'], 'qty' => (float)$r['qty'],
            'visit_type' => $r['visit_type'], 'post_partum' => (int)$r['post_partum'], 'post_abortion' => (int)$r['post_abortion'], 'dob' => $r['dob'], 'rk' => $rk, 'visit_id' => (int)$r['visit_id']];
    }

    // Implant / IUD insertions are billed as procedures, not dispensed as drugs: count them when the visit has no such drug supply the same day.
    // ponytail: "implant" is read as Implanon NXT and "IUD" as copper IUD (the only ones stocked); tag Jadelle / hormonal IUD as drugs to count them.
    $pr = $pdo->prepare("
        SELECT ii.id, i.patient_id, i.visit_id, ii.description, DATE(i.created_at) AS d, fv.visit_type, fv.post_partum, fv.post_abortion, p.date_of_birth AS dob,
               CONCAT_WS(' ',p.first_name,p.last_name) AS pname, p.patient_no, v.visit_no, NULLIF(v.doctor_name,'') AS doctor, i.invoice_no
        FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id AND i.status<>'cancelled'
        JOIN fp_visits fv ON fv.visit_id=i.visit_id
        JOIN visits v ON v.id=i.visit_id JOIN patients p ON p.id=i.patient_id
        WHERE (LOWER(ii.description) LIKE 'insertion of subdermal contraceptive implant%' OR LOWER(ii.description) LIKE 'insertion of intrauterine contraceptive device%')
        HAVING d <= ? ORDER BY d, ii.id");
    $pr->execute([$to]);
    foreach ($pr->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = stripos($r['description'], 'implant') !== false ? 'implanon' : 'iud_copper';
        $key = $r['patient_id'] . '|' . $m . '|' . $r['d'];
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $rk = recOther('fpp' . $r['id'], 'Family planning', ['pid' => (int)$r['patient_id'], 'pn' => $r['pname'] ?? '', 'pno' => $r['patient_no'] ?? '',
            'dx' => lcut($r['description'] . ' · ' . (FP_VISIT_TYPES[$r['visit_type']] ?? $r['visit_type'])), 'dr' => $r['doctor'] ?? '', 'd' => $r['d'],
            'vn' => $r['visit_no'] ?? '', 'src' => 'Invoicing › ' . ($r['invoice_no'] ?? 'invoice') . ' line #' . $r['id']]);
        $supplies[] = ['id' => 1000000000 + (int)$r['id'], 'patient_id' => (int)$r['patient_id'], 'method' => $m, 'date' => $r['d'], 'qty' => 1,
            'visit_type' => $r['visit_type'], 'post_partum' => (int)$r['post_partum'], 'post_abortion' => (int)$r['post_abortion'], 'dob' => $r['dob'], 'rk' => $rk, 'visit_id' => (int)$r['visit_id']];
    }

    $st = $pdo->prepare("
        SELECT fv.id, fv.patient_id, fv.stop_method AS method, DATE(v.visit_date) AS d, CONCAT_WS(' ',p.first_name,p.last_name) AS pname, p.patient_no, v.visit_no, NULLIF(v.doctor_name,'') AS doctor
        FROM fp_visits fv JOIN visits v ON v.id=fv.visit_id AND v.status<>'cancelled' JOIN patients p ON p.id=fv.patient_id
        WHERE fv.visit_type='stopping' AND fv.stop_method IS NOT NULL AND fv.stop_method<>'' HAVING d <= ?");
    $st->execute([$to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rk = recOther('fps' . $r['id'], 'Family planning', ['pid' => (int)$r['patient_id'], 'pn' => $r['pname'] ?? '', 'pno' => $r['patient_no'] ?? '',
            'dx' => 'Stopped ' . fp_method_label($r['method']), 'dr' => $r['doctor'] ?? '', 'd' => $r['d'], 'vn' => $r['visit_no'] ?? '', 'src' => 'Consultation › family planning visit #' . $r['id']]);
        $stops[] = ['patient_id' => (int)$r['patient_id'], 'method' => $r['method'], 'date' => $r['d'], 'rk' => $rk];
    }
    return [$supplies, $stops, $unrec];
}

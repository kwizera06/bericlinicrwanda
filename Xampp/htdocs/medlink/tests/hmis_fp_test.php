<?php
// Run: php -d zend.assertions=1 -d assert.exception=1 tests/hmis_fp_test.php   (no database needed)
// Hand-counted scenario for October 2026.
require __DIR__ . '/../includes/hmis_fp.php';

function sup($id, $p, $dob, $m, $date, $type, $extra = []) {
    return array_merge(['id' => $id, 'patient_id' => $p, 'method' => $m, 'date' => $date, 'qty' => 1, 'visit_type' => $type,
        'post_partum' => 0, 'post_abortion' => 0, 'dob' => $dob, 'rk' => "P$p"], $extra);
}
$S = [
    sup(1,  1, '2009-03-01', 'depo',       '2026-10-05', 'new_acceptor', ['post_partum' => 1]), // 17 yrs, new acceptor after birth
    sup(2,  2, '2004-01-01', 'depo',       '2026-08-01', 'new_acceptor'),                       // acceptor in August ...
    sup(3,  2, '2004-01-01', 'depo',       '2026-10-10', 'continuing'),                         // ... continuing in October
    sup(4,  3, '1996-01-01', 'depo',       '2026-07-01', 'new_acceptor'),                       // depo ran out on 1 Oct
    sup(5,  3, '1996-01-01', 'pill_comb',  '2026-10-12', 'new_method', ['qty' => 2]),           // 2 packs = 2 months
    sup(6,  4, '2000-01-01', 'implanon',   '2026-05-10', 'new_acceptor'),                       // implant: 36 months
    sup(7,  4, '2000-01-01', 'condom_m',   '2026-10-20', 'continuing'),                         // condoms do not end the implant
    sup(8,  5, '2007-01-01', 'depo',       '2026-07-01', 'new_acceptor'),                       // expired, not active
    sup(9,  6, '1998-01-01', 'depo',       '2026-09-20', 'continuing'),                         // stopped on 15 Oct
    sup(10, 7, '2005-01-01', 'emergency',  '2026-10-08', 'new_acceptor', ['post_abortion' => 1]), // emergency pill, after abortion
    sup(11, 8, '2012-06-01', 'depo',       '2026-10-03', 'new_acceptor'),                       // 14 yrs: in table A, not in the 15+ age bands
    sup(12, 9, '1986-01-01', 'iud_copper', '2020-01-01', 'unknown'),                            // history from before go-live
    sup(13, 11, '1993-01-01', 'depo',      '2026-09-01', 'new_acceptor'),                       // depo until Dec ...
    sup(14, 11, '1993-01-01', 'pill_prog', '2026-10-20', 'new_method'),                         // ... but switched to the pill
    sup(15, 12, '1990-01-01', 'depo',      '2026-11-05', 'new_acceptor'),                       // November: not in the October report
];
$T = [['patient_id' => 6, 'method' => 'depo', 'date' => '2026-10-15', 'rk' => 'P6']];
$r = fp_compute($S, $T, '2026-10-01', '2026-10-31');
$n = function ($m, $c) use ($r) { return count($r['methods'][$m][$c]); };
$band = function ($k) use ($r) { return array_map('count', $r['age'][$k]); };

$exp = [
    ['depo', 'acceptors', 2], ['depo', 'ppfp', 1], ['depo', 'new_users', 2], ['depo', 'stopped', 1], ['depo', 'active', 3],
    ['pill_comb', 'new_users', 1], ['pill_comb', 'active', 1], ['pill_comb', 'acceptors', 0],
    ['pill_prog', 'new_users', 1], ['pill_prog', 'active', 1],
    ['implanon', 'active', 1], ['implanon', 'acceptors', 0],
    ['condom_m', 'active', 1], ['condom_m', 'new_users', 0],
    ['iud_copper', 'active', 1], ['iud_copper', 'new_users', 0],
    ['cycle_beads', 'active', 0],
];
foreach ($exp as [$m, $c, $v]) assert($n($m, $c) === $v, "$m $c expected $v got " . $n($m, $c));
assert($band('acceptors') === [1, 0, 0], 'acceptors by age ' . json_encode($band('acceptors')));       // only the 17-year-old
assert($band('emergency') === [0, 1, 0], 'emergency by age ' . json_encode($band('emergency')));
assert($band('post_abortion') === [0, 1, 0], 'post-abortion by age ' . json_encode($band('post_abortion')));
assert(!isset($r['methods']['emergency']), 'emergency must not be a row of table A');
assert(fp_months('depo') === 3 && fp_months('pill_comb', 3) === 3 && fp_months('lam') === null);
echo "hmis_fp: all checks passed\n";

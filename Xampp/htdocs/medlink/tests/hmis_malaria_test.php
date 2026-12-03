<?php
// Run: php tests/hmis_malaria_test.php   (no database needed)
require __DIR__ . '/../includes/hmis_malaria.php';
function row($cid,$pid,$date,$rx){ return ['consult_id'=>$cid,'visit_id'=>$cid*10,'patient_id'=>$pid,'visit_date'=>$date,'prescription'=>$rx,'treatment_plan'=>'']; }
$from='2026-10-01';
$win=[
  row(1,1,'2026-09-25 09:00:00','Coartem 80/480 x6'),     // p1: AL on 25 Sep ...
  row(2,1,'2026-10-03 10:00:00','Duo-Cotecxin 3 days'),    // ... back 8 days later on DHAP -> AL suspected failure, DHAP second-line
  row(3,2,'2026-08-01 09:00:00','Coartem'),                // p2: ACT 2 months before -> outside 30 days, no failure
  row(4,2,'2026-10-05 09:00:00','Coartem'),
  row(5,3,'2026-10-02 09:00:00','Paracetamol'),            // p3: no ACT first time -> no failure
  row(6,3,'2026-10-09 09:00:00','Coartem'),
  row(7,4,'2026-09-10 09:00:00','Pyramax'),                // p4: failure on ASPY, repeated twice in the month = counted once
  row(8,4,'2026-10-02 09:00:00','Coartem'),
  row(9,4,'2026-10-12 09:00:00','Coartem'),
];
[$sl,$sus,$con]=hmis_malaria_failures($win,[],[20=>true],$from); // visit 20 = consultation 2: positive smear
$n=fn($a)=>array_map('count',$a);
assert($n($sus)==['al'=>2,'dhap'=>0,'aspy'=>1], 'suspected: '.json_encode($n($sus)));   // AL: p1 and p4 (back after AL on 2 Oct); ASPY: p4
assert($n($con)==['al'=>1,'dhap'=>0,'aspy'=>0], 'confirmed: '.json_encode($n($con)));        // only p1's repeat visit is positive
assert($n($sl)==['al'=>2,'dhap'=>1,'aspy'=>0], 'second-line: '.json_encode($n($sl)));        // p1 DHAP; p4 AL on 2 Oct and 12 Oct
echo "hmis_malaria_failures: all checks passed\n";

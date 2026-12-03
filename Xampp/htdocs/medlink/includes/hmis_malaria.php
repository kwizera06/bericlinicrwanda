<?php
// includes/hmis_malaria.php — second-line treatment and treatment failure for the HMIS malaria tab (30-day rule).
// Ported from the St Michel system. Pure function (no database), so tests/hmis_malaria_test.php can check it.

// Which ACT a malaria consultation was treated with: 'aspy' | 'dhap' | 'al' | null.
// $malMeds = visit_id => pharmacy drug names ; the consultation's own prescription / plan text is read too.
function hmis_act_of(array $r, array $malMeds): ?string {
    $t=($malMeds[(int)$r['visit_id']]??'').' '.($r['prescription']??'').' '.($r['treatment_plan']??'');
    if(preg_match('/(artesunate.*pyronaridine|pyronaridine|aspy|pyramax)/i',$t)) return 'aspy';
    if(preg_match('/(dihydroartemisinin|piperaquine|dhap|duo-cotecxin|duocotecxin|eurartesim)/i',$t)) return 'dhap';
    if(preg_match('/(artemether|lumefantrine|coartem|\bal\b)/i',$t)) return 'al';
    return null;
}

// $malWin = malaria consultations from 30 days before $from to the end of the month (consult_id, visit_id, patient_id, visit_date, prescription, treatment_plan).
// A consultation inside the month is a SUSPECTED FAILURE when the same patient had an ACT at a malaria consultation in the 30 days
// before it (the first treatment did not hold). SECOND-LINE = the ACT given at the repeat consultation.
// CONFIRMED = the repeat visit has a positive smear / RDT ($malPosVisit = visit_id => true).
// Returns [secondLine, suspected, confirmed], each keyed al|dhap|aspy => list of consultation rows. One failure per patient and drug.
function hmis_malaria_failures(array $malWin, array $malMeds, array $malPosVisit, string $from): array {
    $sl=['al'=>[],'dhap'=>[],'aspy'=>[]]; $sus=$sl; $con=$sl;
    $byPatient=[]; foreach($malWin as $r) $byPatient[(int)$r['patient_id']][]=$r;
    foreach($byPatient as $list){
        usort($list,function($a,$b){ return [$a['visit_date'],$a['consult_id']]<=>[$b['visit_date'],$b['consult_id']]; });
        $seenFail=[];
        foreach($list as $i=>$cur){
            if(substr($cur['visit_date'],0,10)<$from) continue; // only repeat consultations that fall in the month
            $prev=null;
            for($j=$i-1;$j>=0;$j--){
                $gap=(strtotime(substr($cur['visit_date'],0,10))-strtotime(substr($list[$j]['visit_date'],0,10)))/86400;
                if($gap>30) break;
                if($list[$j]['consult_id']!==$cur['consult_id'] && hmis_act_of($list[$j],$malMeds)!==null){ $prev=$list[$j]; break; }
            }
            if(!$prev) continue;
            $failed=hmis_act_of($prev,$malMeds);
            if(isset($seenFail[$failed])) continue;
            $seenFail[$failed]=true;
            $sus[$failed][]=$cur;
            if(!empty($malPosVisit[(int)$cur['visit_id']])) $con[$failed][]=$cur;
            $now=hmis_act_of($cur,$malMeds);
            if($now!==null) $sl[$now][]=$cur;
        }
    }
    return [$sl,$sus,$con];
}

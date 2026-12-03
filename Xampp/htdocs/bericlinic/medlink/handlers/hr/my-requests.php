<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/hr/my-requests.php: Request Management. One list over leave, permission and "other" HR requests.
//   GET  ?view=mine            own requests (everyone)
//   GET  ?view=queue&status=   all staff requests (HR only); status = pending (default) | approved | rejected | all
//   POST {type,reason}         file an "other" request (leave/permission are filed through hr/leave, hr/permissions)
//   PUT  ?kind=leave|permission|other&id= {action: approve|reject|cancel, notes}
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/leave_workflow.php';
function jr($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function ok($d=null,$m='Success',$s=200){jr(['success'=>true,'message'=>$m,'data'=>$d],$s);}
function err($m,$s=400){jr(['success'=>false,'message'=>$m],$s);}

const HRQ_TYPES=['salary_letter'=>'Salary / employment letter','shift_change'=>'Shift change','equipment'=>'Equipment','training'=>'Training','general'=>'General request'];

$method=$_SERVER['REQUEST_METHOD'];
$input=json_decode(file_get_contents('php://input'),true)??[];
$me=lw_me($pdo);

// Same column shape for the three sources so one UNION can list them
$SQL="FROM (
  SELECT 'leave' kind,lr.id,lr.employee_id,lt.name title,CONCAT(lr.start_date,' to ',lr.end_date,' (',lr.days_requested,' day(s))') detail,lr.reason,lr.status,COALESCE(lr.review_notes,lr.hr_notes) hr_notes,lr.reviewed_at,lr.created_at
    FROM leave_requests lr JOIN leave_types lt ON lt.id=lr.leave_type_id
  UNION ALL
  SELECT 'permission',p.id,p.employee_id,'Permission',CONCAT(p.request_date,' ',LEFT(p.start_time,5),'-',LEFT(p.end_time,5)),p.reason,p.status,COALESCE(p.review_notes,p.hr_notes),p.reviewed_at,p.created_at FROM permission_requests p
  UNION ALL
  SELECT 'other',h.id,h.employee_id,h.type,NULL,h.reason,h.status,h.review_notes,h.reviewed_at,h.created_at FROM hr_requests h
) x JOIN employees e ON e.id=x.employee_id LEFT JOIN departments d ON d.id=e.department_id";

if($method==='GET'){
    $view=$_GET['view']??'mine';
    $w=[];$p=[];
    if($view==='queue'){
        if(!$me['is_hr']) err('Only HR can see the approval queue',403);
        $st=$_GET['status']??'pending';
        if($st==='pending') $w[]="x.status IN ('pending','hr_reviewed')";
        elseif($st!=='all'){ $w[]="x.status=?"; $p[]=$st; }
    } else {
        if(!$me['emp_id']) err('Your user account is not linked to an employee record. Ask HR to link it.',422);
        $w[]="x.employee_id=?"; $p[]=$me['emp_id'];
    }
    // ponytail: capped at 300 rows, add paging when one list outgrows that
    $s=$pdo->prepare("SELECT x.*,CONCAT(e.first_name,' ',e.last_name) employee_name,e.employee_no,d.name dept_name $SQL ".($w?'WHERE '.implode(' AND ',$w):'')." ORDER BY FIELD(x.status,'pending','hr_reviewed') DESC,x.created_at DESC LIMIT 300");
    $s->execute($p); $rows=$s->fetchAll();
    foreach($rows as &$r){
        if($r['kind']==='other') $r['title']=HRQ_TYPES[$r['title']]??$r['title'];
        if($r['status']==='hr_reviewed') $r['status']='pending'; // old two-step rows read as waiting for HR
    } unset($r);
    $out=['requests'=>$rows];
    if($view==='queue') $out['pending_count']=(int)$pdo->query("SELECT COUNT(*) $SQL WHERE x.status IN ('pending','hr_reviewed')")->fetchColumn();
    ok($out);
}

if($method==='POST'){
    if(!$me['emp_id']) err('Your user account is not linked to an employee record. Ask HR to link it.',422);
    $type=(string)($input['type']??''); $reason=trim((string)($input['reason']??''));
    if(!isset(HRQ_TYPES[$type])) err('Choose a request type',422);
    if($reason==='') err('Give a reason for your request',422);
    $pdo->prepare("INSERT INTO hr_requests (employee_id,type,reason,created_by) VALUES (?,?,?,?)")->execute([$me['emp_id'],$type,$reason,$me['uid']]);
    $emp=$pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM employees WHERE id=?"); $emp->execute([$me['emp_id']]);
    lw_notify($pdo,lw_hr_users($pdo),'New request to review',$emp->fetchColumn().' — '.HRQ_TYPES[$type].': '.$reason);
    ok(null,'Request sent to HR',201);
}

if($method==='PUT'){
    $id=(int)($_GET['id']??0); $kind=$_GET['kind']??''; $action=(string)($input['action']??''); $notes=trim((string)($input['notes']??''));
    if(!$id) err('ID required',422);
    try{
        if($kind==='leave'||$kind==='permission') ok(null,lw_act($pdo,$kind,$id,$action,$notes,$me));
        if($kind!=='other') err('Unknown request kind',422);
        $pdo->beginTransaction();
        $st=$pdo->prepare("SELECT * FROM hr_requests WHERE id=? FOR UPDATE"); $st->execute([$id]); $r=$st->fetch();
        if(!$r) throw new RuntimeException('Request not found',404);
        if($r['status']!=='pending') throw new RuntimeException('This request was already decided or cancelled',409);
        if($action==='cancel'){
            if((int)$r['employee_id']!==$me['emp_id']&&!$me['is_hr']) throw new RuntimeException('You can only cancel your own request',403);
            $pdo->prepare("UPDATE hr_requests SET status='cancelled' WHERE id=?")->execute([$id]); $msg='Request cancelled';
        } elseif($action==='approve'||$action==='reject'){
            if(!$me['is_hr']) throw new RuntimeException('Only HR can decide this request',403);
            if($action==='reject'&&$notes==='') throw new RuntimeException('Give the reason for rejecting',422);
            $new=$action==='approve'?'approved':'rejected';
            $pdo->prepare("UPDATE hr_requests SET status=?,review_notes=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([$new,$notes,$me['uid'],$id]);
            lw_notify($pdo,[lw_employee_user($pdo,(int)$r['employee_id'])],"Your request was $new",(HRQ_TYPES[$r['type']]??$r['type']).'.'.($notes!==''?" Note: $notes":''));
            $msg="Request $new";
        } else throw new RuntimeException('Unknown action',422);
        $pdo->commit(); ok(null,$msg);
    } catch(RuntimeException $e){
        if($pdo->inTransaction())$pdo->rollBack();
        err($e->getMessage(),(int)$e->getCode()?:400);
    }
}
err('Method not allowed',405);

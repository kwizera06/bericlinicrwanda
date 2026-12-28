<?php
// handlers/requisitions/requisitions.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/controls.php';
require_once __DIR__ . '/../../includes/request_schema.php'; // dept_store_id()
require_once __DIR__ . '/../../includes/finance_posting.php'; // fin_post_stock(), fin_store_acct()
if(session_status() === PHP_SESSION_NONE && !isset($_SESSION)) session_start();
function jr($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function ok($d=null,$m='Success',$s=200){jr(['success'=>true,'message'=>$m,'data'=>$d],$s);}
function err($m,$s=400){jr(['success'=>false,'message'=>$m],$s);}
// Approving or rejecting a requisition is limited to these roles (as in Michel's system; storekeper = medlink's spelling of the storekeeper role)
// Approving, rejecting or issuing a requisition: administrators and storekeepers only, whatever the department (isStockOfficer() in includes/auth.php)
require_once __DIR__ . '/../../includes/auth.php';
function req_can_review():bool{return isStockOfficer();}
// Main Store quantities are shown only to the stock staff (canSeeStoreStock() in includes/auth.php); others see "Available" / "Out of stock"
function req_see_stock():bool{global $pdo;return canSeeStoreStock($pdo);}

$method=$_SERVER['REQUEST_METHOD'];
$input=json_decode(file_get_contents('php://input'),true)??[];
$id=isset($_GET['id'])?(int)$_GET['id']:null;
$action=$_GET['action']??'';
$userId=$_SESSION['user_id']??null;

// Fallback: if no session, use first active user (dev mode)
if(!$userId){
    $fallback=$pdo->query("SELECT id FROM users WHERE is_active=1 LIMIT 1")->fetch();
    $userId=$fallback?$fallback['id']:0;
}

function fetchReq(PDO $pdo, int $id):?array{
    $s=$pdo->prepare("SELECT r.*, u.first_name AS requester_first, u.last_name AS requester_last, 
           s.name AS store_name, d.name AS dept_name,
           rv.first_name AS reviewer_first, rv.last_name AS reviewer_last,
           iss.first_name AS issuer_first, iss.last_name AS issuer_last,
           (SELECT je.reference FROM journal_entries je WHERE je.reference_type='requisition' AND je.reference_id=CAST(r.id AS CHAR) ORDER BY je.id DESC LIMIT 1) AS journal_reference,
           (SELECT je.id FROM journal_entries je WHERE je.reference_type='requisition' AND je.reference_id=CAST(r.id AS CHAR) ORDER BY je.id DESC LIMIT 1) AS journal_entry_id
    FROM requisitions r
    JOIN users u ON u.id=r.requested_by
    JOIN stores s ON s.id=r.store_id
    LEFT JOIN departments d ON d.id=r.department_id
    LEFT JOIN users rv ON rv.id=r.reviewed_by
    LEFT JOIN users iss ON iss.id=r.issued_by
    WHERE r.id=?");
    $s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
    if(!$r) return null;

    // Department staff see their own department's requisitions only; the stock staff see every department
    if(!req_can_review()){
        $me=(int)($_SESSION['user_id']??0);$md=req_my_dept($pdo,$me);
        if((int)$r['requested_by']!==$me && (!$md || (int)$r['department_id']!==$md)) return null;
    }

    // Get items with category & current stock in store
    $storeId = (int)$r['store_id'];
    $items=$pdo->prepare("
        SELECT ri.*, it.name AS item_name, it.item_code, it.category_id, ic.name AS category_name, u2.name AS uom_name,
               COALESCE(
                   NULLIF(ri.unit_price, 0),
                   (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ri.item_id AND sb.store_id = ? AND sb.quantity > 0 AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.expiry_date IS NULL), sb.expiry_date ASC, sb.id ASC LIMIT 1),
                   (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ri.item_id AND sb.store_id = ? AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                   (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ri.item_id AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                   NULLIF(it.unit_price, 0),
                   0
               ) AS unit_price,
               COALESCE((SELECT SUM(sb.quantity) FROM stock_batches sb WHERE sb.item_id=ri.item_id AND sb.store_id=? AND sb.is_active=1), 0) AS current_stock,
               COALESCE((SELECT SUM(sb.quantity) FROM stock_batches sb WHERE sb.item_id=ri.item_id AND sb.store_id=? AND sb.is_active=1), 0) AS dept_stock
        FROM requisition_items ri
        JOIN items it ON it.id=ri.item_id
        LEFT JOIN item_categories ic ON ic.id=it.category_id
        LEFT JOIN item_uoms u2 ON u2.id=it.uom_id
        WHERE ri.requisition_id=?
    ");
    // What the requesting department's own store holds now, so the storekeeper can judge the request before issuing
    $deptStore = !empty($r['department_id']) ? patient_stock_store_id($pdo, (int)$r['department_id']) : 0;
    $items->execute([$storeId, $storeId, $storeId, $deptStore, $id]);
    $r['items']=$items->fetchAll(PDO::FETCH_ASSOC);
    $r['dept_store_id'] = $deptStore ?: null;
    if (!req_see_stock()) foreach ($r['items'] as &$it) { $it['in_stock'] = (float)$it['current_stock'] > 0 ? 1 : 0; $it['current_stock'] = null; $it['dept_stock'] = null; }
    unset($it);
    return $r;
}

function reqCheckStock(PDO $pdo, int $storeId, array $items):void{
    $st=$pdo->prepare("SELECT name FROM stores WHERE id = ?");$st->execute([$storeId]);
    $storeName=$st->fetchColumn() ?: "Store #{$storeId}";
    foreach($items as $item){
        $itmId=(int)($item['item_id']??0);
        $qty=max(1,(int)($item['quantity']??$item['quantity_requested']??1));
        if($itmId<=0) continue;
        $n=$pdo->prepare("SELECT name FROM items WHERE id = ?");$n->execute([$itmId]);
        $itemName=$n->fetchColumn() ?: "Item #{$itmId}";
        $k=$pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM stock_batches WHERE item_id = ? AND store_id = ? AND is_active = 1 AND quantity > 0");
        $k->execute([$itmId,$storeId]);$avail=(float)$k->fetchColumn();
        if($avail<=0) err("Warning: Cannot request '{$itemName}'. Item is out of stock in {$storeName}.",422);
        if($qty>$avail) err(req_see_stock()
            ? "Warning: Cannot request '{$itemName}'. Requested quantity ({$qty}) exceeds available stock in {$storeName} ({$avail} available)."
            : "Warning: {$storeName} does not have {$qty} of '{$itemName}'. Request a smaller quantity or ask the storekeeper.",422);
    }
}

function reqInsertItems(PDO $pdo, int $reqId, int $storeId, array $items):void{
    $ins=$pdo->prepare("INSERT INTO requisition_items (requisition_id,item_id,quantity_requested,unit_price,notes) VALUES (?,?,?,?,?)");
    foreach($items as $item){
        $itmId=(int)$item['item_id'];
        $qty=max(1,(int)($item['quantity']??$item['quantity_requested']??1));
        $uPrice=isset($item['unit_price'])?(float)$item['unit_price']:0.00;
        if($uPrice<=0){
            $c=$pdo->prepare("
                SELECT COALESCE(
                    (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ? AND sb.store_id = ? AND sb.quantity > 0 AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.expiry_date IS NULL), sb.expiry_date ASC, sb.id ASC LIMIT 1),
                    (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ? AND sb.store_id = ? AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                    (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = ? AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                    NULLIF((SELECT unit_price FROM items WHERE id = ?), 0),
                    NULLIF((SELECT selling_price FROM items WHERE id = ?), 0),
                    0
                )
            ");
            $c->execute([$itmId,$storeId,$itmId,$storeId,$itmId,$itmId,$itmId]);
            $uPrice=(float)$c->fetchColumn();
        }
        $ins->execute([$reqId,$itmId,$qty,$uPrice,trim($item['notes']??'')]);
    }
}

// Edit/delete allowed for the requester (or reviewers) until the requisition is approved
function reqCanModify(array $r):bool{
    return (int)$r['requested_by']===(int)($_SESSION['user_id']??0) || req_can_review();
}

// Department staff are tied to their own department; reviewers (store / admin roles) work for every department. 0 = not tied.
function req_my_dept(PDO $pdo,int $uid):int{
    if(req_can_review()||$uid<=0) return 0;
    $q=$pdo->prepare('SELECT department_id FROM users WHERE id=?');$q->execute([$uid]);
    return (int)$q->fetchColumn();
}

// Source store and requesting department for a new / edited requisition. Department stores are never a source:
// departments are supplied from the shared (Main) store, and staff can only request for their own department.
function req_resolve(PDO $pdo,array $input,int $uid):array{
    $storeId=(int)($input['store_id']??0);
    $st=$pdo->prepare("SELECT type FROM stores WHERE id=? AND is_active=1");$st->execute([$storeId]);
    $type=$st->fetchColumn();
    if($type===false) err('Source store not found',422);
    if($type==='department') err('Items are requested from the Main Store, not from a department store',422);
    $mine=req_my_dept($pdo,$uid);
    $dept=$mine ?: (!empty($input['department_id'])?(int)$input['department_id']:null);
    return [$storeId,$dept];
}

// Move one approved quantity from a source batch into the department's own store: same batch number / expiry / cost.
function req_to_dept_store(PDO $pdo,int $destStore,int $itemId,int $srcBatchId,float $qty,int $srcStore,int $reqId,string $reqNo,int $uid):void{
    $bi=$pdo->prepare('SELECT batch_number,expiry_date,unit_cost,selling_price,received_date FROM stock_batches WHERE id=?');$bi->execute([$srcBatchId]);$src=$bi->fetch(PDO::FETCH_ASSOC);
    $mv=$pdo->prepare("INSERT INTO stock_movements(item_id,batch_id,from_store_id,to_store_id,movement_type,reference_type,reference_id,quantity,unit_cost,notes,created_by,created_at) VALUES(?,?,?,?,?,'requisition',?,?,?,?,?,NOW())");
    // Owed stock first: the department gave this item before it arrived, so its store is negative. Fill those negative batches
    // before anything new is added; the arriving batch's cost replaces the placeholder's (usually 0) on what is settled.
    $neg=$pdo->prepare('SELECT id,quantity FROM stock_batches WHERE item_id=? AND store_id=? AND is_active=1 AND quantity<0 ORDER BY id FOR UPDATE');
    $neg->execute([$itemId,$destStore]);
    foreach($neg->fetchAll(PDO::FETCH_ASSOC) as $n){
        if($qty<=0.0001) break;
        $settle=min($qty,-(float)$n['quantity']);
        $pdo->prepare('UPDATE stock_batches SET quantity=quantity+?, unit_cost=IF(unit_cost>0,unit_cost,?), updated_at=NOW() WHERE id=?')->execute([$settle,(float)$src['unit_cost'],$n['id']]);
        $mv->execute([$itemId,$srcBatchId,$srcStore,$destStore,'transfer_out',$reqId,$settle,(float)$src['unit_cost'],"Transferred to department on requisition $reqNo (settles owed stock)",$uid?:null]);
        $mv->execute([$itemId,(int)$n['id'],$srcStore,$destStore,'transfer_in',$reqId,$settle,(float)$src['unit_cost'],"Owed stock settled by requisition $reqNo",$uid?:null]);
        $qty-=$settle;
    }
    if($qty<=0.0001) return;
    $f=$pdo->prepare('SELECT id FROM stock_batches WHERE item_id=? AND store_id=? AND batch_number <=> ? AND expiry_date <=> ? AND unit_cost=? AND is_active=1 LIMIT 1 FOR UPDATE');
    $f->execute([$itemId,$destStore,$src['batch_number'],$src['expiry_date'],$src['unit_cost']]);
    if($did=(int)$f->fetchColumn()) $pdo->prepare('UPDATE stock_batches SET quantity=quantity+?, updated_at=NOW() WHERE id=?')->execute([$qty,$did]);
    else{
        $pdo->prepare('INSERT INTO stock_batches(item_id,store_id,batch_number,quantity,unit_cost,selling_price,expiry_date,received_date,created_by) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$itemId,$destStore,$src['batch_number'],$qty,$src['unit_cost'],$src['selling_price'],$src['expiry_date'],$src['received_date'],$uid?:null]);
        $did=(int)$pdo->lastInsertId();
    }
    $mv->execute([$itemId,$srcBatchId,$srcStore,$destStore,'transfer_out',$reqId,$qty,(float)$src['unit_cost'],"Transferred to department on requisition $reqNo",$uid?:null]);
    $mv->execute([$itemId,$did,$srcStore,$destStore,'transfer_in',$reqId,$qty,(float)$src['unit_cost'],"Received from requisition $reqNo",$uid?:null]);
}

try {

// ===== GET =====
if($method==='GET'){
    // Single
    if($id){
        $r=fetchReq($pdo,$id);
        if(!$r) err('Not found',404);
        ok($r);
    }

    // Helper: Consumable Items (category_id != 1)
    if($action==='consumable_items' || $action==='items'){
        $storeId = isset($_GET['store_id']) ? (int)$_GET['store_id'] : 0;
        $search = trim($_GET['search'] ?? '');
        $params = [];
        $where = ["i.is_active = 1"];
        if ($search !== '') {
            $where[] = "(i.name LIKE ? OR i.item_code LIKE ? OR i.generic_name LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }
        // Request picker: every item the source store carries (medical and non-medical), in stock or not; in-stock ones are listed first
        if (!empty($_GET['in_stock']) && $storeId > 0) {
            $where[] = "EXISTS (SELECT 1 FROM stock_batches sb WHERE sb.item_id = i.id AND sb.store_id = $storeId AND sb.is_active = 1)";
        }
        $whereSQL = 'WHERE ' . implode(' AND ', $where);
        $storeStockSelect = $storeId > 0 
            ? "COALESCE((SELECT SUM(sb.quantity) FROM stock_batches sb WHERE sb.item_id = i.id AND sb.store_id = $storeId AND sb.is_active = 1), 0)"
            : "COALESCE((SELECT SUM(sb.quantity) FROM stock_batches sb WHERE sb.item_id = i.id AND sb.is_active = 1), 0)";

        $unitCostSelect = $storeId > 0
            ? "COALESCE(
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.store_id = $storeId AND sb.quantity > 0 AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.expiry_date IS NULL), sb.expiry_date ASC, sb.id ASC LIMIT 1),
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.store_id = $storeId AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.quantity > 0 AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.expiry_date IS NULL), sb.expiry_date ASC, sb.id ASC LIMIT 1),
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                NULLIF(i.unit_price, 0),
                NULLIF(i.selling_price, 0),
                0
            )"
            : "COALESCE(
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.quantity > 0 AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.expiry_date IS NULL), sb.expiry_date ASC, sb.id ASC LIMIT 1),
                (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = i.id AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                NULLIF(i.unit_price, 0),
                NULLIF(i.selling_price, 0),
                0
            )";

        $stmt = $pdo->prepare("
            SELECT i.id, i.item_code, i.name, i.category_id, ic.name AS category_name, i.uom_id, u.name AS uom_name,
                   $unitCostSelect AS unit_cost,
                   $unitCostSelect AS unit_price,
                   COALESCE(i.selling_price, 0) AS selling_price,
                   CASE WHEN i.is_medication = 1 OR ic.name IN ('Medications','Medical','Laboratory','Nursing') THEN 'medical' ELSE 'non_medical' END AS kind,
                   $storeStockSelect AS stock
            FROM items i
            LEFT JOIN item_categories ic ON ic.id = i.category_id
            LEFT JOIN item_uoms u ON u.id = i.uom_id
            $whereSQL
            ORDER BY (stock > 0) DESC, i.name ASC
            LIMIT 1000
        ");
        $stmt->execute($params);
        $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!req_see_stock()) foreach ($list as &$it) { $it['in_stock'] = (float)$it['stock'] > 0 ? 1 : 0; $it['stock'] = null; }
        unset($it);
        ok(['items' => $list, 'see_stock' => req_see_stock()]);
    }

    // Helper: Stores (sources only: department stores receive, they are not requested from). Main Store first.
    if($action==='stores'){
        $stmt = $pdo->query("SELECT id, name, code FROM stores WHERE is_active = 1 AND type <> 'department' ORDER BY (UPPER(code)='MAIN') DESC, name");
        ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // Helper: Departments (department staff only see their own)
    if($action==='departments'){
        $mine = req_my_dept($pdo, (int)$userId);
        if ($mine) { $stmt = $pdo->prepare("SELECT id, name FROM departments WHERE id = ?"); $stmt->execute([$mine]); }
        else $stmt = $pdo->query("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name");
        ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // A department's own store: what it currently holds. Staff see their own department; reviewers can pick any.
    if($action==='my_store'){
        $mine = req_my_dept($pdo, (int)$userId);
        $deptId = $mine ?: (int)($_GET['department_id'] ?? 0);
        if (!$deptId && !req_can_review()) err('Your account is not assigned to a department. Ask the administrator to set it.', 422);
        $depts = $mine ? [] : $pdo->query("SELECT d.id, d.name FROM departments d JOIN stores s ON s.code = CONCAT('DEPT-', d.id) AND s.is_active = 1 WHERE d.is_active = 1 ORDER BY d.name")->fetchAll(PDO::FETCH_ASSOC);
        if (!$deptId) ok(['department' => null, 'departments' => $depts, 'rows' => []]);
        $d = $pdo->prepare("SELECT id, name FROM departments WHERE id = ?");
        $d->execute([$deptId]); $dept = $d->fetch(PDO::FETCH_ASSOC);
        if (!$dept) err('Department not found', 404);
        // Its own store, or the Nursing store it works from when it has none
        $dept['store_id'] = patient_stock_store_id($pdo, $deptId) ?: null;
        $sn = $pdo->prepare("SELECT name FROM stores WHERE id = ?"); $sn->execute([(int)$dept['store_id']]);
        $own = $pdo->prepare("SELECT 1 FROM stores WHERE code = ? AND is_active = 1"); $own->execute(['DEPT-' . $deptId]);
        $dept['store_name'] = $dept['store_id'] ? $sn->fetchColumn() . ($own->fetchColumn() ? '' : ' (shared: ' . $dept['name'] . ' has no store of its own)') : null;
        $rows = [];
        if ($dept['store_id']) {
            $q = trim($_GET['search'] ?? '');
            $sql = "SELECT i.id AS item_id, i.item_code, i.name AS item_name, ic.name AS category_name, u.name AS uom_name,
                       SUM(b.quantity) AS quantity, SUM(b.quantity * b.unit_cost) AS value,
                       MIN(CASE WHEN b.expiry_date IS NOT NULL AND b.quantity > 0 THEN b.expiry_date END) AS next_expiry, COUNT(*) AS batches
                    FROM stock_batches b JOIN items i ON i.id = b.item_id
                    LEFT JOIN item_categories ic ON ic.id = i.category_id LEFT JOIN item_uoms u ON u.id = i.uom_id
                    WHERE b.store_id = ? AND b.is_active = 1 AND b.quantity <> 0"   // negative = given to patients before the stock arrived ("owed")
                 . ($q !== '' ? " AND (i.name LIKE ? OR i.item_code LIKE ? OR i.generic_name LIKE ?)" : '')
                 . " GROUP BY i.id HAVING ABS(SUM(b.quantity)) > 0.0001 ORDER BY (SUM(b.quantity) < 0) DESC, i.name";
            $st = $pdo->prepare($sql);
            $st->execute($q !== '' ? [$dept['store_id'], "%$q%", "%$q%", "%$q%"] : [$dept['store_id']]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        ok(['department' => $dept, 'departments' => $depts, 'rows' => $rows]);
    }

    // List
    $page=max(1,(int)($_GET['page']??1));$limit=min(100,max(1,(int)($_GET['limit']??20)));$offset=($page-1)*$limit;
    $w=[];$p=[];

    // Filter by view/action
    if(($action==='my-requests' || $action==='internal-requisition') && $userId){
        $w[]="r.requested_by=?";$p[]=$userId;
    }
    if($action==='verification'){
        $w[]="r.status='submitted'";
    }
    if($action==='approved'){
        $w[]="r.status IN ('approved','issued','partial')";
    }
    if(!empty($_GET['status'])){$w[]="r.status=?";$p[]=$_GET['status'];}
    if(!empty($_GET['store_id'])){$w[]="r.store_id=?";$p[]=(int)$_GET['store_id'];}
    if(!empty($_GET['department_id'])){$w[]="r.department_id=?";$p[]=(int)$_GET['department_id'];}
    if(!empty($_GET['search'])){
        $sTerm = '%'.trim($_GET['search']).'%';
        $w[]="(
            r.requisition_no LIKE ? 
            OR r.purpose LIKE ? 
            OR u.first_name LIKE ? 
            OR u.last_name LIKE ?
            OR d.name LIKE ?
            OR s.name LIKE ?
            OR EXISTS (
                SELECT 1 FROM requisition_items ri_s 
                JOIN items it_s ON it_s.id = ri_s.item_id 
                WHERE ri_s.requisition_id = r.id 
                AND (it_s.name LIKE ? OR it_s.item_code LIKE ? OR it_s.generic_name LIKE ?)
            )
        )";
        $p[] = $sTerm; $p[] = $sTerm; $p[] = $sTerm; $p[] = $sTerm;
        $p[] = $sTerm; $p[] = $sTerm; $p[] = $sTerm; $p[] = $sTerm; $p[] = $sTerm;
    }

    // Department staff: their own requests and those of their department, never other departments'
    $scopeW='';$scopeP=[];
    if(!req_can_review()){
        $md=req_my_dept($pdo,(int)$userId);
        $scopeW=$md?'(r.requested_by=? OR r.department_id=?)':'r.requested_by=?';
        $scopeP=$md?[(int)$userId,$md]:[(int)$userId];
        $w[]=$scopeW;$p=array_merge($p,$scopeP);
    }
    $ws=$w?'WHERE '.implode(' AND ',$w):'';
    $cnt=$pdo->prepare("
        SELECT COUNT(DISTINCT r.id) 
        FROM requisitions r 
        JOIN users u ON u.id=r.requested_by 
        JOIN stores s ON s.id=r.store_id 
        LEFT JOIN departments d ON d.id=r.department_id 
        $ws
    ");
    $cnt->execute($p);
    $total=(int)$cnt->fetchColumn();

    $s=$pdo->prepare("
        SELECT r.*, u.first_name AS requester_first, u.last_name AS requester_last,
               s.name AS store_name, d.name AS dept_name,
               (SELECT COUNT(*) FROM requisition_items WHERE requisition_id=r.id) AS item_count,
               COALESCE((SELECT SUM(quantity_requested) FROM requisition_items WHERE requisition_id=r.id), 0) AS total_qty,
               COALESCE((SELECT SUM(quantity_approved) FROM requisition_items WHERE requisition_id=r.id), 0) AS approved_qty,
               COALESCE((SELECT SUM(quantity_requested * COALESCE(
                   NULLIF(unit_price, 0),
                   (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = requisition_items.item_id AND sb.store_id = r.store_id AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY (sb.quantity > 0) DESC, sb.id DESC LIMIT 1),
                   (SELECT sb.unit_cost FROM stock_batches sb WHERE sb.item_id = requisition_items.item_id AND sb.is_active = 1 AND sb.unit_cost > 0 ORDER BY sb.id DESC LIMIT 1),
                   (SELECT it2.unit_price FROM items it2 WHERE it2.id = requisition_items.item_id),
                   0
               )) FROM requisition_items WHERE requisition_id=r.id), 0) AS total_estimated_cost,
               (SELECT je.reference FROM journal_entries je WHERE je.reference_type='requisition' AND je.reference_id=CAST(r.id AS CHAR) ORDER BY je.id DESC LIMIT 1) AS journal_reference
        FROM requisitions r
        JOIN users u ON u.id=r.requested_by
        JOIN stores s ON s.id=r.store_id
        LEFT JOIN departments d ON d.id=r.department_id
        $ws 
        ORDER BY r.created_at DESC 
        LIMIT $limit OFFSET $offset
    ");
    $s->execute($p);

    // Stats
    $stats=$pdo->prepare("SELECT COUNT(*) AS total,
        SUM(CASE WHEN status='submitted' THEN 1 ELSE 0 END) AS pending_approval,
        SUM(CASE WHEN status='approved' THEN 1 ELSE 0 END) AS approved,
        SUM(CASE WHEN status='rejected' THEN 1 ELSE 0 END) AS rejected,
        SUM(CASE WHEN status IN ('issued','partial') THEN 1 ELSE 0 END) AS issued
    FROM requisitions r".($scopeW?" WHERE $scopeW":''));
    $stats->execute($scopeP);$stats=$stats->fetch(PDO::FETCH_ASSOC);

    ok(['requisitions'=>$s->fetchAll(PDO::FETCH_ASSOC),'stats'=>$stats,'pagination'=>['total'=>$total,'page'=>$page,'limit'=>$limit,'total_pages'=>(int)ceil($total/max($limit,1))]]);
}

// ===== POST =====
if($method==='POST'){

    // Submit for approval
    if($action==='submit'&&$id){
        $chk=$pdo->prepare("SELECT id,status,requested_by FROM requisitions WHERE id=?");$chk->execute([$id]);$r=$chk->fetch(PDO::FETCH_ASSOC);
        if(!$r) err('Not found',404);
        if(!reqCanModify($r)) err('You can only submit your own requisitions',403);
        if($r['status']!=='draft') err('Only draft requisitions can be submitted',422);
        $pdo->prepare("UPDATE requisitions SET status='submitted', submitted_at=NOW() WHERE id=?")->execute([$id]);
        ok(fetchReq($pdo,$id),'Submitted for approval');
    }

    // Approve Requisition (Reduce Stock from Batches, Log Stock Movement, Create Journal Entry for Expense)
    if($action==='approve'&&$id){
        if(!req_can_review()) err('You are not authorized to approve requisitions',403);
        $chk=$pdo->prepare("SELECT r.*, d.name AS dept_name, s.name AS store_name FROM requisitions r LEFT JOIN departments d ON d.id=r.department_id LEFT JOIN stores s ON s.id=r.store_id WHERE r.id=?");
        $chk->execute([$id]);
        $r=$chk->fetch(PDO::FETCH_ASSOC);
        if(!$r) err('Requisition not found',404);
        if($m=ctl_conflict($pdo,'approve',['requested'=>$r['requested_by']])) err($m,403);
        if($r['status']!=='submitted' && $r['status']!=='draft') err('Only submitted or draft requisitions can be approved',422);

        $storeId = (int)$r['store_id'];
        $remarks = trim($input['remarks']??'');

        // Approved stock goes into the requesting department's own store (DEPT-<id>), so the department sees and gives it from there.
        // A department without a store works from the Nursing store, so its stock goes there. No department: consumed straight from the source.
        $destStore = !empty($r['department_id']) ? patient_stock_store_id($pdo, (int)$r['department_id']) : 0;
        if ($destStore === $storeId) $destStore = 0;

        // Fetch requisition items with details
        $itemsStmt = $pdo->prepare("
            SELECT ri.*, it.name AS item_name, it.category_id, COALESCE(it.unit_price, 0) AS item_unit_price 
            FROM requisition_items ri 
            JOIN items it ON it.id = ri.item_id 
            WHERE ri.requisition_id = ?
        ");
        $itemsStmt->execute([$id]);
        $reqItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($reqItems)) err('No items found in this requisition', 422);

        $approvedMap = [];
        if (!empty($input['items']) && is_array($input['items'])) {
            foreach ($input['items'] as $it) {
                $approvedMap[(int)$it['id']] = max(0, (int)($it['quantity_approved'] ?? $it['quantity'] ?? 0));
            }
        }

        // Validate stock availability before approval
        foreach ($reqItems as $item) {
            $riId = (int)$item['id'];
            $approvedQty = isset($approvedMap[$riId]) ? $approvedMap[$riId] : (int)$item['quantity_requested'];
            if ($approvedQty <= 0) continue;

            $stkStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM stock_batches WHERE item_id = ? AND store_id = ? AND is_active = 1 AND quantity > 0");
            $stkStmt->execute([(int)$item['item_id'], $storeId]);
            $availStock = (float)$stkStmt->fetchColumn();

            if ($availStock <= 0) {
                err("Warning: Cannot approve '{$item['item_name']}'. Item is completely out of stock in {$r['store_name']} (0 available).", 422);
            }
            if ($approvedQty > $availStock) {
                err("Warning: Cannot approve '{$item['item_name']}'. Approved quantity ({$approvedQty}) exceeds available stock in {$r['store_name']} ({$availStock} available).", 422);
            }
        }

        $pdo->beginTransaction();
        try {
            $totalRequisitionCost = 0.00;

            foreach ($reqItems as $item) {
                $itemId = (int)$item['item_id'];
                $riId = (int)$item['id'];
                $approvedQty = isset($approvedMap[$riId]) ? $approvedMap[$riId] : (int)$item['quantity_requested'];

                if ($approvedQty <= 0) {
                    $pdo->prepare("UPDATE requisition_items SET quantity_approved = 0, quantity_issued = 0 WHERE id = ?")
                        ->execute([$riId]);
                    continue;
                }

                // Deduct from stock_batches (FIFO)
                $batchStmt = $pdo->prepare("
                    SELECT id, quantity, unit_cost, batch_number, expiry_date
                    FROM stock_batches
                    WHERE item_id = ? AND store_id = ? AND quantity > 0 AND is_active = 1
                    ORDER BY (expiry_date IS NULL), expiry_date ASC, id ASC
                ");
                $batchStmt->execute([$itemId, $storeId]);
                $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

                $qtyToDeduct = $approvedQty;
                $itemTotalCost = 0.00;

                if (!empty($batches)) {
                    foreach ($batches as $batch) {
                        if ($qtyToDeduct <= 0) break;
                        $batchId = (int)$batch['id'];
                        $batchQty = (float)$batch['quantity'];
                        $unitCost = (float)$batch['unit_cost'] > 0 ? (float)$batch['unit_cost'] : (float)$item['item_unit_price'];
                        $deduct = min($qtyToDeduct, $batchQty);

                        // Reduce stock in batch
                        $pdo->prepare("UPDATE stock_batches SET quantity = quantity - ?, updated_at = NOW() WHERE id = ?")
                            ->execute([$deduct, $batchId]);

                        if ($destStore) {
                            req_to_dept_store($pdo, $destStore, $itemId, $batchId, $deduct, $storeId, $id, $r['requisition_no'], (int)$userId);
                        } else
                        // Record movement in stock_movements (positive quantity with from_store_id)
                        $pdo->prepare("
                            INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, reference_type, reference_id, quantity, unit_cost, notes, created_by, created_at)
                            VALUES (?, ?, ?, NULL, 'consumption', 'requisition', ?, ?, ?, ?, ?, NOW())
                        ")->execute([
                            $itemId,
                            $batchId,
                            $storeId,
                            $id,
                            $deduct,
                            $unitCost,
                            "Consumption Requisition {$r['requisition_no']} - {$item['item_name']}",
                            $userId
                        ]);

                        $itemTotalCost += ($deduct * $unitCost);
                        $qtyToDeduct -= $deduct;
                    }
                }

                // If remaining quantity needed, stock was insufficient
                if ($qtyToDeduct > 0) {
                    throw new Exception("Insufficient stock in {$r['store_name']} for item '{$item['item_name']}'.");
                }

                $unitPriceForRecord = $approvedQty > 0 ? round($itemTotalCost / $approvedQty, 2) : (float)$item['item_unit_price'];
                $pdo->prepare("UPDATE requisition_items SET quantity_approved = ?, quantity_issued = ?, unit_price = ? WHERE id = ?")
                    ->execute([$approvedQty, $approvedQty, $unitPriceForRecord, $riId]);

                $totalRequisitionCost += $itemTotalCost;
            }

            $jeReference = null;
            if ($destStore && $totalRequisitionCost > 0) {
                // To a department store: a stock MOVEMENT only, never an expense. The cost is charged when the medicine is given to the patient.
                // The value just moves between inventory accounts (Dr the department stores' account / Cr the source store's account);
                // nothing is posted when both stores share one account.
                $jeId = fin_post_stock($pdo, 'requisition', (string)$id, $destStore, $totalRequisitionCost, fin_store_acct($pdo, $storeId),
                    "Requisition {$r['requisition_no']}: stock moved from {$r['store_name']} to " . ($r['dept_name'] ?: 'department') . " store (no expense)",
                    null, !empty($r['department_id']) ? (int)$r['department_id'] : null);
                if ($jeId) { $q = $pdo->prepare("SELECT reference FROM journal_entries WHERE id = ?"); $q->execute([$jeId]); $jeReference = $q->fetchColumn() ?: null; }
            } elseif ($totalRequisitionCost > 0) {
                // No department to receive it: consumed straight from the source store, so it is an expense (Debit Expense, Credit Inventory)
                // Find Expense Account (Default 1266 / 5010 or 5200 / 5340)
                $expAcc = $pdo->query("
                    SELECT id FROM chart_of_accounts 
                    WHERE account_type = 'expense' AND (account_code IN ('5010', '5200', '5340', '5000') OR account_name LIKE '%Consumable%' OR account_name LIKE '%Operating%') AND status = 'active'
                    ORDER BY (account_code = '5010') DESC, (account_code = '5200') DESC LIMIT 1
                ")->fetch(PDO::FETCH_ASSOC);
                $expenseAccountId = $expAcc ? (int)$expAcc['id'] : 1266;

                // Find Inventory Asset Account (Default 9 / 1130)
                $invAcc = $pdo->query("
                    SELECT id FROM chart_of_accounts 
                    WHERE account_type = 'asset' AND (account_code = '1130' OR account_name LIKE '%Inventory%') AND status = 'active'
                    LIMIT 1
                ")->fetch(PDO::FETCH_ASSOC);
                $inventoryAccountId = $invAcc ? (int)$invAcc['id'] : 9;

                $lastJe = $pdo->query("SELECT id FROM journal_entries ORDER BY id DESC LIMIT 1")->fetchColumn();
                $nextJeNum = ((int)$lastJe) + 1;
                $jeReference = 'JE-REQ-' . date('Ymd') . '-' . str_pad($nextJeNum, 4, '0', STR_PAD_LEFT);

                $deptName = !empty($r['dept_name']) ? $r['dept_name'] : 'Internal Consumption';
                $jeDesc = "Internal Requisition {$r['requisition_no']} - {$deptName} Consumables Expense";

                $pdo->prepare("
                    INSERT INTO journal_entries (entry_date, reference, description, reference_type, reference_id, posted, posted_by, posted_at, created_by, created_at)
                    VALUES (CURDATE(), ?, ?, 'requisition', ?, 1, ?, NOW(), ?, NOW())
                ")->execute([$jeReference, $jeDesc, (string)$id, $userId, $userId]);
                $jeId = (int)$pdo->lastInsertId();

                // Debit Expense
                $pdo->prepare("
                    INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit, created_at)
                    VALUES (?, ?, ?, ?, 0.00, NOW())
                ")->execute([$jeId, $expenseAccountId, "Consumables Expense for {$r['requisition_no']} ({$deptName})", $totalRequisitionCost]);

                // Credit Inventory
                $pdo->prepare("
                    INSERT INTO journal_entry_lines (journal_entry_id, account_id, line_description, debit, credit, created_at)
                    VALUES (?, ?, ?, 0.00, ?, NOW())
                ")->execute([$jeId, $inventoryAccountId, "Inventory stock reduction for {$r['requisition_no']}", $totalRequisitionCost]);
            }

            $pdo->prepare("
                UPDATE requisitions 
                SET status = 'approved', 
                    reviewed_by = ?, reviewed_at = NOW(), review_remarks = ?,
                    issued_by = ?, issued_at = NOW(), issue_remarks = ?
                WHERE id = ?
            ")->execute([$userId, $remarks, $userId, $remarks, $id]);

            $pdo->commit();
            ok(['requisition' => fetchReq($pdo, $id), 'journal_reference' => $jeReference, 'total_cost' => $totalRequisitionCost],
                $destStore ? 'Requisition approved: stock moved to the department store (no expense; it is charged when given to the patient)'
                           : 'Requisition approved, stock reduced and expense recorded');
        } catch (Exception $e) {
            $pdo->rollBack();
            err('Failed to approve requisition: ' . $e->getMessage(), 500);
        }
    }

    // Reject
    if($action==='reject'&&$id){
        if(!req_can_review()) err('You are not authorized to reject requisitions',403);
        $chk=$pdo->prepare("SELECT id,status FROM requisitions WHERE id=?");$chk->execute([$id]);$r=$chk->fetch(PDO::FETCH_ASSOC);
        if(!$r) err('Not found',404);
        if($r['status']!=='submitted') err('Only submitted requisitions can be rejected',422);
        $remarks=trim($input['remarks']??'');
        if(!$remarks) err('Rejection remarks required',422);
        $pdo->prepare("UPDATE requisitions SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_remarks=? WHERE id=?")->execute([$userId,$remarks,$id]);
        ok(fetchReq($pdo,$id),'Requisition rejected');
    }

    // Issue (if already approved and need secondary issue stamp)
    if($action==='issue'&&$id){
        if(!req_can_review()) err('Only the storekeeper or an administrator can issue stock',403);
        $chk=$pdo->prepare("SELECT id,status,requested_by FROM requisitions WHERE id=?");$chk->execute([$id]);$r=$chk->fetch(PDO::FETCH_ASSOC);
        if(!$r) err('Not found',404);
        if(!in_array($r['status'],['approved','partial'])) err('Only approved requisitions can be marked as issued',422);
        if($m=ctl_conflict($pdo,'issue stock for',['requested'=>$r['requested_by']])) err($m,403);
        $remarks=trim($input['remarks']??'');
        if(!empty($input['items'])&&is_array($input['items'])){
            foreach($input['items'] as $item){
                $pdo->prepare("UPDATE requisition_items SET quantity_issued=? WHERE id=? AND requisition_id=?")
                    ->execute([(int)$item['quantity_issued'],(int)$item['id'],$id]);
            }
        }
        $pdo->prepare("UPDATE requisitions SET status='issued', issued_by=?, issued_at=NOW(), issue_remarks=? WHERE id=?")->execute([$userId,$remarks,$id]);
        ok(fetchReq($pdo,$id),'Items marked as issued');
    }

    // Edit requisition (header + items) before approval; a rejected one goes back to draft
    if($action==='update'&&$id){
        $chk=$pdo->prepare("SELECT id,status,requested_by FROM requisitions WHERE id=?");$chk->execute([$id]);$r=$chk->fetch(PDO::FETCH_ASSOC);
        if(!$r) err('Not found',404);
        if(!reqCanModify($r)) err('You can only edit your own requisitions',403);
        if(!in_array($r['status'],['draft','submitted','rejected'])) err('Only draft, submitted or rejected requisitions can be edited',422);
        foreach(['store_id','items'] as $f){if(empty($input[$f])) err("$f required",422);}
        if(!is_array($input['items'])) err('At least one item required',422);
        [$storeId,$deptId]=req_resolve($pdo,$input,(int)$userId);
        reqCheckStock($pdo,$storeId,$input['items']);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE requisitions SET store_id=?, department_id=?, purpose=?, priority=?, status=IF(status='rejected','draft',status) WHERE id=?")
            ->execute([$storeId,$deptId,trim($input['purpose']??''),$input['priority']??'normal',$id]);
        $pdo->prepare("DELETE FROM requisition_items WHERE requisition_id=?")->execute([$id]);
        reqInsertItems($pdo,$id,$storeId,$input['items']);
        $pdo->commit();
        ok(fetchReq($pdo,$id),'Requisition updated');
    }

    // Create new requisition
    if(empty($action)){
        if(!$userId) err('Not authenticated',401);
        foreach(['store_id','items'] as $f){if(empty($input[$f])) err("$f required",422);}
        if(!is_array($input['items'])||count($input['items'])===0) err('At least one item required',422);

        [$targetStoreId, $deptId] = req_resolve($pdo, $input, (int)$userId);
        reqCheckStock($pdo, $targetStoreId, $input['items']);

        // Requisition number: highest number of today + 1 (never a count: deleted drafts made it repeat a number still in use).
        // A named lock keeps two departments saving at once from taking the same number; a clash left anyway takes the next one.
        $prefix='REQ-'.date('Ymd').'-';
        $pdo->query("SELECT GET_LOCK('docno_requisitions', 5)")->fetchColumn();
        $last=$pdo->prepare("SELECT MAX(CAST(SUBSTRING(requisition_no, ?) AS UNSIGNED)) FROM requisitions WHERE requisition_no LIKE ?");
        $last->execute([strlen($prefix)+1, $prefix.'%']);
        $seq=(int)$last->fetchColumn();
        for($try=0;;$try++){
            $reqNo=$prefix.str_pad($seq+1+$try,4,'0',STR_PAD_LEFT);
            try{
                $pdo->prepare("INSERT INTO requisitions (requisition_no,requested_by,department_id,store_id,purpose,priority,status) VALUES (?,?,?,?,?,?,'draft')")
                    ->execute([$reqNo,$userId,$deptId,$targetStoreId,trim($input['purpose']??''),$input['priority']??'normal']);
                break;
            }catch(PDOException $e){
                if(($e->errorInfo[1]??0)!=1062 || $try>=20){ $pdo->query("SELECT RELEASE_LOCK('docno_requisitions')"); throw $e; }
            }
        }
        $reqId=(int)$pdo->lastInsertId();
        $pdo->query("SELECT RELEASE_LOCK('docno_requisitions')");

        reqInsertItems($pdo, $reqId, $targetStoreId, $input['items']);

        // Auto-submit if requested
        if(!empty($input['auto_submit'])){
            $pdo->prepare("UPDATE requisitions SET status='submitted', submitted_at=NOW() WHERE id=?")->execute([$reqId]);
        }

        ok(fetchReq($pdo,$reqId),'Requisition created successfully',201);
    }
}

// ===== DELETE =====
if($method==='DELETE'){
    if(!$id) err('ID required',422);
    $chk=$pdo->prepare("SELECT id,status,requested_by FROM requisitions WHERE id=?");$chk->execute([$id]);$r=$chk->fetch(PDO::FETCH_ASSOC);
    if(!$r) err('Not found',404);
    if(!reqCanModify($r)) err('You can only delete your own requisitions',403);
    if(!in_array($r['status'],['draft','submitted','rejected'])) err('Only draft, submitted or rejected requisitions can be deleted',422);
    $pdo->prepare("DELETE FROM requisition_items WHERE requisition_id=?")->execute([$id]);
    $pdo->prepare("DELETE FROM requisitions WHERE id=?")->execute([$id]);
    ok(null,'Requisition deleted');
}

err('Method not allowed',405);
} catch(PDOException $e){err('DB: '.$e->getMessage(),500);}
  catch(Exception $e){err('Server: '.$e->getMessage(),500);}
?>

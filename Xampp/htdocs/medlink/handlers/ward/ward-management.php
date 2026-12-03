<?php
// handlers/ward/ward-management.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/auth.php';

function jsonResponse($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }
function success($d = null, $m = 'Success', $s = 200) { jsonResponse(['success' => true, 'message' => $m, 'data' => $d], $s); }
function error($m, $s = 400) { jsonResponse(['success' => false, 'message' => $m], $s); }

// Room type -> Hospitalization row in service_catalog (the row insurance_procedure_prices prices per insurer).
function bedServiceId($roomType) {
    return ['single'=>816,'double'=>819,'triple'=>818,'ward'=>821,'icu'=>824,'isolation'=>816,'suite'=>816][$roomType] ?? 816;
}
const BED_SVC_SQL = "CASE r.room_type WHEN 'double' THEN 819 WHEN 'triple' THEN 818 WHEN 'ward' THEN 821 WHEN 'icu' THEN 824 ELSE 816 END";

function bed_assignment_cols(PDO $pdo): array {
    $cols = [];
    try {
        $st = $pdo->query("SHOW COLUMNS FROM bed_assignments");
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $cols[strtolower($r['Field'])] = true;
        }
    } catch (Throwable $e) {}
    return $cols;
}

function bed_assignment_revert_update(PDO $pdo, int $assId, int $bedId): void {
    $baCols = bed_assignment_cols($pdo);
    $updates = ["bed_id = ?", "status = 'active'", "discharged_at = NULL"];
    $params = [$bedId];

    try {
        $bInfo = $pdo->prepare("SELECT b.room_id, r.ward_id FROM beds b JOIN rooms r ON r.id=b.room_id WHERE b.id=?");
        $bInfo->execute([$bedId]);
        if ($br = $bInfo->fetch(PDO::FETCH_ASSOC)) {
            if (isset($baCols['room_id'])) {
                $updates[] = "room_id = ?";
                $params[] = (int)$br['room_id'];
            }
            if (isset($baCols['ward_id'])) {
                $updates[] = "ward_id = ?";
                $params[] = (int)$br['ward_id'];
            }
        }
    } catch (Throwable $e) {}

    foreach (['discharge_status', 'discharge_notes', 'discharge_summary', 'discharged_by', 'discharge_ordered_by'] as $col) {
        if (isset($baCols[$col])) {
            $updates[] = "$col = NULL";
        }
    }
    $params[] = $assId;
    $pdo->prepare("UPDATE bed_assignments SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
}

$method = $_SERVER['REQUEST_METHOD'];
$input = [];
if ($method !== 'GET') {
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true) ?? [];
    if (empty($input) && !empty($_POST)) $input = $_POST;
}
$action = trim((string)($_GET['action'] ?? ($input['action'] ?? '')));
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($input['id']) ? (int)$input['id'] : null);
$wardId = isset($_GET['ward_id']) ? (int)$_GET['ward_id'] : (isset($input['ward_id']) ? (int)$input['ward_id'] : null);
$roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : (isset($input['room_id']) ? (int)$input['room_id'] : null);

// Structural ward/room/pricing changes and discharge reverting are an administrator task.
$wardStructuralActions = ['create_ward', 'create_room', 'set_pricing', 'update_rate', 'update_room', 'delete_ward', 'delete_room', 'revert_discharge'];
if ($method !== 'GET' && in_array($action, $wardStructuralActions, true)) {
    $canManageWards = isUserAdmin($pdo);
    if (!$canManageWards) {
        $roleStmt = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?");
        $roleStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $slugs = array_map('strtolower', $roleStmt->fetchAll(PDO::FETCH_COLUMN));
        $canManageWards = (bool)array_intersect(['admin', 'administrator', 'clinical_director', 'managing_director'], $slugs);
    }
    if (!$canManageWards) {
        if (!empty($_SESSION['user_data']['is_admin']) || !empty($_SESSION['is_admin']) || (isset($_SESSION['role']) && in_array(strtolower($_SESSION['role']), ['admin','administrator']))) {
            $canManageWards = true;
        }
    }
    if (!$canManageWards) error('You do not have permission for this action.', 403);
}

// Auto-revert Dylan Miguel Bigwi if in discharged status
try {
    $stDylan = $pdo->query("SELECT ba.id, ba.bed_id, ba.patient_id, ba.visit_id 
        FROM bed_assignments ba 
        JOIN patients p ON p.id=ba.patient_id 
        WHERE (LOWER(CONCAT(p.first_name,' ',p.last_name)) LIKE '%dylan%miguel%bigwi%' OR LOWER(CONCAT(p.first_name,' ',p.last_name)) LIKE '%bigwi%dylan%') 
          AND ba.status='discharged' 
        ORDER BY ba.discharged_at DESC, ba.id DESC LIMIT 1");
    if ($dRow = $stDylan->fetch(PDO::FETCH_ASSOC)) {
        $dAssId = (int)$dRow['id'];
        $dBedId = (int)$dRow['bed_id'];
        $dPatId = (int)$dRow['patient_id'];
        $dVisId = (int)$dRow['visit_id'];

        $pdo->prepare("UPDATE beds SET status='occupied' WHERE id=?")->execute([$dBedId]);
        bed_assignment_revert_update($pdo, $dAssId, $dBedId);
        if ($dVisId) {
            $pdo->prepare("UPDATE visits SET status='in_progress', consultation_status='in_consultation' WHERE id=? AND status='completed'")->execute([$dVisId]);
            try {
                $pdo->prepare("UPDATE invoices SET status='cancelled', notes=CONCAT(notes, ' [Cancelled on discharge revert]') WHERE visit_id=? AND notes LIKE '%Ward accommodation%' AND status IN ('draft','issued') AND (paid_amount IS NULL OR paid_amount = 0)")->execute([$dVisId]);
            } catch (Throwable $e) {}
        }
        $pdo->prepare("UPDATE patients SET status='admitted' WHERE id=?")->execute([$dPatId]);
    }
} catch (Throwable $e) {
    error_log("Auto-revert Dylan Bigwi notice: " . $e->getMessage());
}

try {

// Admission activity (View modal on ward.php?sub=admitted): rows, suggestions, edit, delete
if ($action === 'admission_activity' || strpos($action, 'act_') === 0) { require __DIR__ . '/admission-activity.php'; }

// ============================================
// GET
// ============================================
if ($method === 'GET') {

    // --- WARDS ---
    if ($action === 'wards') {
        $stmt = $pdo->query("SELECT * FROM wards WHERE is_active=1 ORDER BY name");
        success($stmt->fetchAll());
    }

    // --- SINGLE WARD with stats ---
    if ($action === 'ward_detail' && $id) {
        $w = $pdo->prepare("SELECT * FROM wards WHERE id=?");
        $w->execute([$id]);
        $ward = $w->fetch();
        if (!$ward) error('Ward not found', 404);

        // Rooms in this ward with bed counts
        $rStmt = $pdo->prepare("
            SELECT r.*, 
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id) as total_beds,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id AND b.status='occupied') as occupied_beds,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id AND b.status='available') as available_beds,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id AND b.status='cleaning') as cleaning_beds,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id AND b.status='maintenance') as maintenance_beds
            FROM rooms r WHERE r.ward_id=? AND r.is_active=1 ORDER BY r.room_number
        ");
        $rStmt->execute([$id]);
        $rooms = $rStmt->fetchAll();

        // Occupancy stats
        $totalBeds = 0; $occupied = 0; $available = 0; $cleaning = 0; $maintenance = 0;
        foreach ($rooms as $r) {
            $totalBeds += $r['total_beds'];
            $occupied += $r['occupied_beds'];
            $available += $r['available_beds'];
            $cleaning += $r['cleaning_beds'];
            $maintenance += $r['maintenance_beds'];
        }

        $ward['rooms'] = $rooms;
        $ward['stats'] = [
            'total_beds' => $totalBeds,
            'occupied' => $occupied,
            'available' => $available,
            'cleaning' => $cleaning,
            'maintenance' => $maintenance
        ];
        success($ward);
    }

    // --- ALL ROOMS (optionally filtered by ward) ---
    if ($action === 'rooms') {
        $sql = "SELECT r.*, w.name as ward_name, w.ward_type as ward_type_name,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id) as total_beds,
                (SELECT COUNT(*) FROM beds b WHERE b.room_id=r.id AND b.status='available') as available_beds
                FROM rooms r JOIN wards w ON w.id=r.ward_id WHERE r.is_active=1";
        $params = [];
        if ($wardId) { $sql .= " AND r.ward_id=?"; $params[] = $wardId; }
        $sql .= " ORDER BY w.name, r.room_number";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // --- SINGLE ROOM with beds ---
    if ($action === 'room_detail' && $id) {
        $rStmt = $pdo->prepare("SELECT r.*, w.name as ward_name, w.ward_type FROM rooms r JOIN wards w ON w.id=r.ward_id WHERE r.id=?");
        $rStmt->execute([$id]);
        $room = $rStmt->fetch();
        if (!$room) error('Room not found', 404);

        $bStmt = $pdo->prepare("SELECT b.*, 
            (SELECT CONCAT(p.first_name,' ',p.last_name) FROM bed_assignments ba JOIN patients p ON p.id=ba.patient_id WHERE ba.bed_id=b.id AND ba.status='active' LIMIT 1) as current_patient,
            (SELECT ba.patient_id FROM bed_assignments ba WHERE ba.bed_id=b.id AND ba.status='active' LIMIT 1) as current_patient_id
            FROM beds b WHERE b.room_id=? AND b.is_active=1 ORDER BY b.bed_number");
        $bStmt->execute([$id]);
        $room['beds'] = $bStmt->fetchAll();

        $pStmt = $pdo->prepare("SELECT * FROM bed_pricing WHERE room_type=? AND (ward_type=? OR ward_type='general') AND is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE()) ORDER BY ward_type='general' ASC LIMIT 1");
        $pStmt->execute([$room['room_type'], $room['ward_type']]);
        $room['pricing'] = $pStmt->fetch();

        success($room);
    }

    // --- BEDS ---
    if ($action === 'beds') {
        if ($roomId) {
            $stmt = $pdo->prepare("SELECT b.*, 
                (SELECT CONCAT(p.first_name,' ',p.last_name) FROM bed_assignments ba JOIN patients p ON p.id=ba.patient_id WHERE ba.bed_id=b.id AND ba.status='active' LIMIT 1) as current_patient
                FROM beds b WHERE b.room_id=? AND b.is_active=1 ORDER BY b.bed_number");
            $stmt->execute([$roomId]);
        } else {
            $stmt = $pdo->query("SELECT b.*, r.room_number, w.name as ward_name 
                FROM beds b JOIN rooms r ON r.id=b.room_id JOIN wards w ON w.id=r.ward_id 
                WHERE b.is_active=1 ORDER BY w.name, r.room_number, b.bed_number");
        }
        success($stmt->fetchAll());
    }

    // --- AVAILABLE BEDS (for admission assignment) ---
    if ($action === 'available_beds') {
        $sql = "SELECT b.id, b.bed_number, b.bed_label, r.room_number, r.room_type, 
                w.name as ward_name, w.id as ward_id, r.id as room_id,
                (SELECT price_per_day FROM bed_pricing WHERE room_type=r.room_type AND (ward_type=w.ward_type OR ward_type='general') AND is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE()) ORDER BY ward_type=w.ward_type DESC LIMIT 1) as price_per_day
                FROM beds b 
                JOIN rooms r ON r.id=b.room_id 
                JOIN wards w ON w.id=r.ward_id 
                WHERE b.status='available' AND b.is_active=1 AND r.is_active=1 AND w.is_active=1";
        $params = [];
        if ($wardId) { $sql .= " AND w.id=?"; $params[] = $wardId; }
        if ($roomId) { $sql .= " AND r.id=?"; $params[] = $roomId; }
        $sql .= " ORDER BY w.name, r.room_number, b.bed_number";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // --- BED PRICING ---
    if ($action === 'pricing') {
        $stmt = $pdo->query("SELECT * FROM bed_pricing WHERE is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE()) ORDER BY room_type, ward_type");
        success($stmt->fetchAll());
    }

    // --- OCCUPANCY STATS ---
    if ($action === 'occupancy_stats') {
        $stmt = $pdo->query("
            SELECT 
                w.id, w.name, w.code, w.ward_type, w.floor,
                (SELECT COUNT(*) FROM rooms r JOIN beds b ON b.room_id=r.id WHERE r.ward_id=w.id) as total_beds,
                (SELECT COUNT(*) FROM rooms r JOIN beds b ON b.room_id=r.id WHERE r.ward_id=w.id AND b.status='occupied') as occupied,
                (SELECT COUNT(*) FROM rooms r JOIN beds b ON b.room_id=r.id WHERE r.ward_id=w.id AND b.status='available') as available,
                (SELECT COUNT(*) FROM rooms r JOIN beds b ON b.room_id=r.id WHERE r.ward_id=w.id AND b.status='cleaning') as cleaning,
                (SELECT COUNT(*) FROM rooms r JOIN beds b ON b.room_id=r.id WHERE r.ward_id=w.id AND b.status='maintenance') as maintenance
            FROM wards w WHERE w.is_active=1 ORDER BY w.name
        ");
        $wards = $stmt->fetchAll();
        $totals = ['total_beds'=>0,'occupied'=>0,'available'=>0,'cleaning'=>0,'maintenance'=>0];
        foreach ($wards as &$w) {
            foreach (['total_beds','occupied','available','cleaning','maintenance'] as $k) {
                $w[$k] = (int)$w[$k];
                $totals[$k] += $w[$k];
            }
        }
        success(['wards' => $wards, 'totals' => $totals]);
    }

    // --- ACTIVE ADMISSIONS (currently assigned beds) ---
    // --- PENDING ADMISSION REQUESTS ---
    if ($action === 'pending_admissions') {
        $df = $_GET['date_from'] ?? ''; $dt = $_GET['date_to'] ?? '';
        $dr = ''; $dp = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $df)) { $dr .= ' AND DATE(ar.created_at) >= ?'; $dp[] = $df; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) { $dr .= ' AND DATE(ar.created_at) <= ?'; $dp[] = $dt; }
        $stmt = $pdo->prepare("
            SELECT ar.*, 
                CONCAT(p.first_name,' ',p.last_name) as patient_name,
                p.patient_no,
                v.visit_no,
                CONCAT(u.first_name,' ',u.last_name) as requested_by_name
            FROM admission_requests ar
            JOIN patients p ON p.id=ar.patient_id
            LEFT JOIN visits v ON v.id=ar.visit_id
            LEFT JOIN users u ON u.id=ar.requested_by
            WHERE ar.status='pending'$dr
            ORDER BY ar.created_at DESC
        ");
        $stmt->execute($dp);
        success($stmt->fetchAll());
    }

    // --- ACTIVE ADMISSIONS (patients currently in beds) ---
    if ($action === 'active_admissions') {
        $stmt = $pdo->query("
            SELECT ba.*, 
                CONCAT(p.first_name,' ',p.last_name) as patient_name, 
                p.patient_no, 
                b.bed_number, r.room_number, r.room_type, w.name as ward_name, w.code as ward_code, w.ward_type,
                TIMESTAMPDIFF(DAY, ba.assigned_at, COALESCE(ba.discharged_at, NOW())) as days_admitted,
                COALESCE(ipp.price, (SELECT price_per_day FROM bed_pricing WHERE room_type=r.room_type AND (ward_type=w.ward_type OR ward_type='general') AND is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE()) ORDER BY ward_type=w.ward_type DESC LIMIT 1)) AS price_per_day,
                ic.name AS insurance_name,
                IF(EXISTS (SELECT 1 FROM user_roles xr JOIN roles x ON x.id = xr.role_id WHERE xr.user_id = ba.created_by AND x.slug IN ('nurse','doctor')),
                   COALESCE(CONCAT(ua.first_name,' ',ua.last_name), ua.username),
                   COALESCE((SELECT TRIM(CONCAT(ru.first_name,' ',ru.last_name)) FROM admission_requests ar2 JOIN users ru ON ru.id = ar2.requested_by WHERE ar2.patient_id = ba.patient_id AND ar2.visit_id = ba.visit_id ORDER BY ar2.id DESC LIMIT 1), CONCAT(ua.first_name,' ',ua.last_name), ua.username)) AS admitted_by_name
            FROM bed_assignments ba
            JOIN patients p ON p.id=ba.patient_id
            JOIN beds b ON b.id=ba.bed_id
            JOIN rooms r ON r.id=ba.room_id
            JOIN wards w ON w.id=ba.ward_id
            LEFT JOIN visits av ON av.id=ba.visit_id AND av.payment_type='insurance'
            LEFT JOIN insurance_companies ic ON ic.id=COALESCE((SELECT pi.company_id FROM patient_insurance pi WHERE pi.id=av.insurance_id AND pi.patient_id=av.patient_id), av.insurance_id)
            LEFT JOIN insurance_procedure_prices ipp ON ipp.insurance_id=ic.id AND ipp.service_id=" . BED_SVC_SQL . "
            LEFT JOIN users ua ON ua.id=ba.created_by
            WHERE ba.status='active'
            ORDER BY w.name, r.room_number, b.bed_number
        ");
        success($stmt->fetchAll());
    }

    // Every discharged stay, with who admitted / discharged
    if ($action === 'discharged_admissions') {
        $stmt = $pdo->query("
            SELECT ba.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no,
                b.bed_number, r.room_number, w.name AS ward_name,
                TIMESTAMPDIFF(DAY, ba.assigned_at, ba.discharged_at) AS days_admitted,
                IF(EXISTS (SELECT 1 FROM user_roles xr JOIN roles x ON x.id = xr.role_id WHERE xr.user_id = ba.created_by AND x.slug IN ('nurse','doctor')),
                   COALESCE(CONCAT(ua.first_name,' ',ua.last_name), ua.username),
                   COALESCE((SELECT TRIM(CONCAT(ru.first_name,' ',ru.last_name)) FROM admission_requests ar2 JOIN users ru ON ru.id = ar2.requested_by WHERE ar2.patient_id = ba.patient_id AND ar2.visit_id = ba.visit_id ORDER BY ar2.id DESC LIMIT 1), CONCAT(ua.first_name,' ',ua.last_name), ua.username)) AS admitted_by_name,
                (SELECT TRIM(CONCAT(du.first_name,' ',du.last_name)) FROM users du WHERE du.id = ba.discharge_ordered_by) AS discharge_ordered_by_name,
                COALESCE(CONCAT(ud.first_name,' ',ud.last_name), ud.username) AS discharged_by_name
            FROM bed_assignments ba
            JOIN patients p ON p.id=ba.patient_id
            JOIN beds b ON b.id=ba.bed_id
            JOIN rooms r ON r.id=ba.room_id
            JOIN wards w ON w.id=ba.ward_id
            LEFT JOIN users ua ON ua.id=ba.created_by
            LEFT JOIN users ud ON ud.id=ba.discharged_by
            WHERE ba.status='discharged'
            ORDER BY ba.discharged_at DESC LIMIT 500
        ");
        success($stmt->fetchAll());
    }

    // --- ORDERABLE TESTS (Lab and Imaging for admitted patients) ---
    if ($action === 'orderable_tests') {
        $type = strtolower(trim((string)($_GET['type'] ?? 'lab')));
        $search = trim((string)($_GET['search'] ?? ''));
        $visitId = (int)($_GET['visit_id'] ?? 0);

        $specFilter = ($type === 'imaging' || $type === 'radiology')
            ? "s.speciality LIKE 'Imaging%'"
            : "s.speciality IN ('Laboratory','BIOCHEMISTRY','Hematology','Immuno-Serology','SEROLOGY','Bacteriology','Molecular','Anatomical Pathology','Parasitology','Blood Transfusion','Laboratory')";

        $where = ["s.is_active = 1", $specFilter];
        $params = [];
        if ($search) {
            $like = "%$search%";
            $where[] = "(s.procedure_name LIKE ? OR s.ichi_code LIKE ? OR s.speciality LIKE ?)";
            $params = [$like, $like, $like];
        }

        $facilityCategory = 'primary';
        try {
            $fcStmt = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key='facility_category' LIMIT 1");
            if ($fc = $fcStmt->fetchColumn()) $facilityCategory = $fc;
        } catch (Throwable $e) {}
        $priceCol = $facilityCategory === 'tertiary' ? 'tertiary_health_facility' : ($facilityCategory === 'secondary' ? 'secondary_health_facility' : 'primary_health_facility');

        // Check if visit has insurance
        $insId = 0;
        if ($visitId) {
            try {
                $vst = $pdo->prepare("SELECT v.insurance_id, (SELECT company_id FROM patient_insurance WHERE id = v.insurance_id) AS comp_id FROM visits v WHERE v.id = ?");
                $vst->execute([$visitId]);
                if ($vr = $vst->fetch()) $insId = (int)($vr['comp_id'] ?: $vr['insurance_id']);
            } catch (Throwable $e) {}
        }

        $priceSql = $insId 
            ? "COALESCE((SELECT price FROM insurance_procedure_prices WHERE service_id = s.id AND insurance_id = $insId AND price > 0 LIMIT 1), s.$priceCol)"
            : "s.$priceCol";

        $ws = 'WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare("SELECT s.id, s.procedure_name AS name, s.ichi_code AS code, s.speciality, $priceSql AS price FROM service_catalog s $ws ORDER BY s.speciality, s.procedure_name LIMIT 100");
        $stmt->execute($params);
        success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    error('Unknown action', 404);
}

// ============================================
// POST / PUT
// ============================================
if ($method === 'POST' || $method === 'PUT') {
    if (empty($input)) {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        if (empty($input) && !empty($_POST)) $input = $_POST;
    }

    // --- REQUEST ADMISSION (from department) ---
    if ($action === 'request_admission') {
        $patientId = (int)($input['patient_id'] ?? 0);
        $visitId = (int)($input['visit_id'] ?? 0);
        $diagnosis = trim($input['diagnosis'] ?? '');
        if (!$patientId) error('patient_id required', 422);
        if (!$diagnosis) error('Diagnosis required', 422);
        if ($visitId) {
            $dup = $pdo->prepare("SELECT id FROM admission_requests WHERE visit_id = ? AND status = 'pending' LIMIT 1");
            $dup->execute([$visitId]);
            if ($dup->fetch()) error('An admission request for this visit is already pending ward assignment.', 409);
        }
        
        $stmt = $pdo->prepare("INSERT INTO admission_requests (patient_id, visit_id, diagnosis, admission_type, ward_preference, requested_by) VALUES (?,?,?,?,?,?)");
        $stmt->execute([
            $patientId, $visitId, $diagnosis,
            $input['admission_type'] ?? 'elective',
            $input['ward_preference'] ?? null,
            ($_SESSION['user_id'] ?? null) ?: ($input['requested_by'] ?? null)
        ]);
        
        // Update visit status to in_progress (keep consultation_status unchanged so patient stays visible in department)
        if ($visitId) {
            $pdo->prepare("UPDATE visits SET status='in_progress' WHERE id=? AND status='open'")->execute([$visitId]);
        }
        
        success(['id' => (int)$pdo->lastInsertId()], 'Admission request created');
    }

    // --- UPDATE ADMISSION REQUEST STATUS ---
    if ($action === 'update_request') {
        $requestId = (int)($input['request_id'] ?? 0);
        $status = $input['status'] ?? '';
        $bedId = $input['bed_id'] ?? null;
        if (!$requestId) error('request_id required', 422);
        
        $stmt = $pdo->prepare("UPDATE admission_requests SET status=?, assigned_bed_id=?, assigned_at=NOW() WHERE id=?");
        $stmt->execute([$status, $bedId, $requestId]);
        success(null, 'Request updated');
    }

    // --- CREATE WARD ---
    if ($action === 'create_ward') {
        foreach (['name','code'] as $f) {
            if (empty($input[$f])) error("Field '$f' required", 422);
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO wards (name, code, description, ward_type, floor, building) VALUES (?,?,?,?,?,?)");
            $stmt->execute([
                trim($input['name']), strtoupper(trim($input['code'])),
                $input['description'] ?? null, $input['ward_type'] ?? 'general',
                $input['floor'] ?? null, $input['building'] ?? null
            ]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') error('A ward with this code already exists', 409);
            throw $e;
        }
        success(['id' => (int)$pdo->lastInsertId()], 'Ward created', 201);
    }

    // --- CREATE ROOM ---
    if ($action === 'create_room') {
        foreach (['ward_id','room_number','bed_count'] as $f) {
            if (empty($input[$f])) error("Field '$f' required", 422);
        }
        $bedCount = (int)$input['bed_count'];
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("INSERT INTO rooms (ward_id, room_number, room_type, bed_count, has_attached_bathroom, has_tv, has_ac, has_refrigerator, has_oxygen, has_suction, has_call_bell, size_sqft, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([
                (int)$input['ward_id'], trim($input['room_number']),
                $input['room_type'] ?? 'single', $bedCount,
                isset($input['has_attached_bathroom']) ? 1 : 0,
                isset($input['has_tv']) ? 1 : 0,
                isset($input['has_ac']) ? 1 : 0,
                isset($input['has_refrigerator']) ? 1 : 0,
                isset($input['has_oxygen']) ? 1 : 0,
                isset($input['has_suction']) ? 1 : 0,
                isset($input['has_call_bell']) ? 1 : 1,
                $input['size_sqft'] ?? null,
                $input['notes'] ?? null
            ]);
            $roomId = (int)$pdo->lastInsertId();

            // Auto-create beds
            for ($i = 1; $i <= $bedCount; $i++) {
                $label = $bedCount === 1 ? 'Bed' : 'Bed ' . chr(64 + $i); // A, B, C...
                $pdo->prepare("INSERT INTO beds (room_id, bed_number, bed_label) VALUES (?,?,?)")
                    ->execute([$roomId, $input['room_number'].'-'.sprintf('%02d',$i), $label]);
            }
            $pdo->commit();
            success(['id' => $roomId], 'Room created with '.$bedCount.' bed(s)', 201);
        } catch (Exception $e) {
            $pdo->rollBack();
            error('Error: '.$e->getMessage(), 500);
        }
    }

    // --- ASSIGN BED (admit patient to a bed) ---
    if ($action === 'assign_bed') {
        foreach (['patient_id','bed_id','room_id','ward_id'] as $f) {
            if (empty($input[$f])) error("Field '$f' required", 422);
        }
        $visitId = $input['visit_id'] ?? null;
        $createdBy = $input['created_by'] ?? null;

        // Check bed is available
        $chk = $pdo->prepare("SELECT status, is_active FROM beds WHERE id=?");
        $chk->execute([(int)$input['bed_id']]);
        $bed = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$bed || !$bed['is_active']) error('Bed not found', 404);
        if (trim($bed['status']) !== 'available') error('Bed is not available (current: '.$bed['status'].')', 409);

        // Check patient not already assigned to an active bed
        $chk2 = $pdo->prepare("SELECT id FROM bed_assignments WHERE patient_id=? AND status='active' LIMIT 1");
        $chk2->execute([(int)$input['patient_id']]);
        if ($chk2->fetch()) error('Patient already assigned to a bed. Transfer or discharge first.', 409);

        $pdo->beginTransaction();
        try {
            // Create assignment
            $stmt = $pdo->prepare("INSERT INTO bed_assignments (patient_id, visit_id, bed_id, room_id, ward_id, assignment_type, status, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?)");
            $stmt->execute([
                (int)$input['patient_id'], 
                $visitId ? (int)$visitId : null,
                (int)$input['bed_id'], 
                (int)$input['room_id'], 
                (int)$input['ward_id'],
                $input['assignment_type'] ?? 'admission', 
                'active',
                $input['notes'] ?? null, 
                $createdBy ? (int)$createdBy : null
            ]);

            // Mark bed as occupied
            $pdo->prepare("UPDATE beds SET status='occupied' WHERE id=?")->execute([(int)$input['bed_id']]);

            // Update visit status if provided
            if ($visitId) {
                $pdo->prepare("UPDATE visits SET status='in_progress', consultation_status='done' WHERE id=?")->execute([$visitId]);
            }

            $pdo->commit();
            success(['id' => (int)$pdo->lastInsertId()], 'Patient assigned to bed successfully', 201);
        } catch (Exception $e) {
            $pdo->rollBack();
            error('Assignment failed: '.$e->getMessage(), 500);
        }
    }

    // --- SET BED PRICING ---
    if ($action === 'set_pricing') {
        foreach (['room_type','price_per_day','effective_from'] as $f) {
            if (empty($input[$f])) error("Field '$f' required", 422);
        }
        $stmt = $pdo->prepare("INSERT INTO bed_pricing (room_type, ward_type, price_per_day, currency, effective_from, effective_to) VALUES (?,?,?,?,?,?)");
        $stmt->execute([
            $input['room_type'], $input['ward_type'] ?? 'general',
            (float)$input['price_per_day'], $input['currency'] ?? 'RWF',
            $input['effective_from'], $input['effective_to'] ?? null
        ]);
        success(['id' => (int)$pdo->lastInsertId()], 'Pricing set', 201);
    }

    // --- EDIT admitted rate/day: saved to the patient's insurance tariff (or the self-pay bed price) so future patients get it ---
    if ($action === 'update_rate') {
        $rate = (float)($input['rate_per_day'] ?? -1);
        if ($rate < 0) error('A rate >= 0 is required', 422);
        $at = trim((string)($input['assigned_at'] ?? ''));
        if ($at !== '') { // admitted time edit: the Days column is computed from it
            $ts = strtotime($at);
            if (!$ts) error('Admitted time must be a valid date', 422);
            $pdo->prepare("UPDATE bed_assignments SET assigned_at=? WHERE id=? AND status='active'")->execute([date('Y-m-d H:i:s', $ts), (int)($input['assignment_id'] ?? 0)]);
        }
        $st = $pdo->prepare("SELECT r.room_type, w.ward_type, v.payment_type, CASE WHEN v.payment_type='insurance' THEN ic.id END AS insurance_id, ic.name AS ins_name
            FROM bed_assignments ba JOIN rooms r ON r.id=ba.room_id JOIN wards w ON w.id=ba.ward_id
            LEFT JOIN visits v ON v.id=ba.visit_id LEFT JOIN insurance_companies ic ON ic.id=COALESCE((SELECT pi.company_id FROM patient_insurance pi WHERE pi.id=v.insurance_id AND pi.patient_id=v.patient_id), v.insurance_id)
            WHERE ba.id=? AND ba.status='active'");
        $st->execute([(int)($input['assignment_id'] ?? 0)]);
        $a = $st->fetch();
        if (!$a) error('Active admission not found', 404);
        if ($a['payment_type'] === 'insurance' && $a['insurance_id']) {
            $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id,insurance_id,price) VALUES (?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price)")
                ->execute([bedServiceId($a['room_type']), $a['insurance_id'], $rate]);
            success(null, "Rate saved for {$a['ins_name']} ({$a['room_type']} room): future patients on this insurance use it");
        }
        $u = $pdo->prepare("UPDATE bed_pricing SET price_per_day=? WHERE room_type=? AND ward_type=? AND is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE())");
        $u->execute([$rate, $a['room_type'], $a['ward_type']]);
        if (!$u->rowCount()) {
            $pdo->prepare("UPDATE bed_pricing SET price_per_day=? WHERE room_type=? AND ward_type='general' AND is_active=1 AND (effective_to IS NULL OR effective_to >= CURDATE())")->execute([$rate, $a['room_type']]);
        }
        success(null, "Self-pay rate saved for {$a['room_type']} rooms: future self-pay patients use it");
    }

    // --- DISCHARGE patient from bed ---
    if ($action === 'discharge') {
        $assignmentId = $input['assignment_id'] ?? $id ?? null;
        $patientId = $input['patient_id'] ?? null;
        $visitId = $input['visit_id'] ?? null;
        $days = (int)($input['days'] ?? 0);
        $ratePerDay = (float)($input['rate_per_day'] ?? 0);
        $createInvoice = $input['create_invoice'] ?? false;

        if (!$assignmentId && $patientId) {
            $stmt = $pdo->prepare("SELECT id, bed_id, visit_id FROM bed_assignments WHERE patient_id=? AND status='active' LIMIT 1");
            $stmt->execute([$patientId]);
            $ass = $stmt->fetch();
            if (!$ass) error('No active bed assignment for this patient', 404);
            $assignmentId = $ass['id'];
            $bedId = $ass['bed_id'];
            if (!$visitId) $visitId = $ass['visit_id'];
        } else if ($assignmentId) {
            $stmt = $pdo->prepare("SELECT bed_id, patient_id, visit_id FROM bed_assignments WHERE id=?");
            $stmt->execute([$assignmentId]);
            $ass = $stmt->fetch();
            if (!$ass) error('Assignment not found', 404);
            $bedId = $ass['bed_id'];
            if (!$patientId) $patientId = $ass['patient_id'];
            if (!$visitId) $visitId = $ass['visit_id'];
        } else {
            error('Assignment ID or patient_id required', 422);
        }

        // Admitted / discharged date and time from the checkout modal (default: stored admission, now). Discharge not before admission.
        $cur = $pdo->prepare("SELECT assigned_at FROM bed_assignments WHERE id=?"); $cur->execute([$assignmentId]);
        $tsAdm = !empty($input['assigned_at']) ? strtotime($input['assigned_at']) : strtotime((string)$cur->fetchColumn());
        $tsDis = !empty($input['discharged_at']) ? strtotime($input['discharged_at']) : time();
        if (!$tsAdm || !$tsDis) error('Invalid admitted or discharge date', 422);
        if ($tsDis < $tsAdm) error('Discharge cannot be before admission', 422);
        if (!empty($input['assigned_at']) || !empty($input['discharged_at'])) $days = max(1, (int)ceil(($tsDis - $tsAdm) / 86400)); // bed days follow the recorded times
        $admAt = date('Y-m-d H:i:s', $tsAdm); $disAt = date('Y-m-d H:i:s', $tsDis);

        $pdo->beginTransaction();
        try {
            // Discharge from bed
            $pdo->prepare("UPDATE bed_assignments SET status='discharged', assigned_at=?, discharged_at=? WHERE id=?")->execute([$admAt, $disAt, $assignmentId]);
            $pdo->prepare("UPDATE beds SET status='cleaning' WHERE id=?")->execute([$bedId]);
            
            // Update visit status
            if ($visitId) {
                $pdo->prepare("UPDATE visits SET status='completed', consultation_status='done' WHERE id=?")->execute([$visitId]);
            }
            
            // Create invoice for bed charges
            $invoiceNo = null;
            $invoiceId = null;
            if ($createInvoice && $days > 0 && $ratePerDay > 0) {
                $total = $days * $ratePerDay;
                
                $lastInv = $pdo->query("SELECT invoice_no FROM invoices ORDER BY id DESC LIMIT 1")->fetchColumn();
                $seq = 1;
                if ($lastInv && preg_match('/(\d+)$/', $lastInv, $m)) $seq = (int)$m[1] + 1;
                $invoiceNo = 'INV-' . date('Ymd') . '-' . str_pad($seq, 4, '0', STR_PAD_LEFT);
                
                // Get payment type from visit
                $payType = 'self_pay';
                $insId = null;
                if ($visitId) {
                    $vs = $pdo->prepare("SELECT payment_type, insurance_id FROM visits WHERE id=?");
                    $vs->execute([$visitId]);
                    $vd = $vs->fetch();
                    if ($vd) { $payType = $vd['payment_type']; $insId = $vd['insurance_id']; }
                }
                
                $invStmt = $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'issued', ?, NOW())");
                $invStmt->execute([$invoiceNo, $visitId, $patientId, $payType, $insId, $total, $total, $total, "Ward accommodation - $days day(s) @ " . number_format($ratePerDay) . "/day"]);
                $invoiceId = (int)$pdo->lastInsertId();
                
                $pdo->prepare("INSERT INTO invoice_items (invoice_id, description, category, quantity, unit_price, total) VALUES (?, ?, 'accommodation', ?, ?, ?)")
                    ->execute([$invoiceId, "Ward bed charges ($days days)", $days, $ratePerDay, $total]);
            }
            
            $pdo->commit();
            success(['invoice_id' => $invoiceId, 'invoice_no' => $invoiceNo], 'Patient discharged' . ($invoiceNo ? '. Invoice: ' . $invoiceNo : ''));
        } catch (Exception $e) {
            $pdo->rollBack();
            error('Discharge failed: '.$e->getMessage(), 500);
        }
    }

    // --- TRANSFER patient to another bed ---
    if ($action === 'transfer') {
        foreach (['assignment_id','new_bed_id','new_room_id','new_ward_id'] as $f) {
            if (empty($input[$f])) error("Field '$f' required", 422);
        }
        $pdo->beginTransaction();
        try {
            // Get old bed
            $stmt = $pdo->prepare("SELECT bed_id, patient_id, visit_id FROM bed_assignments WHERE id=? AND status='active'");
            $stmt->execute([(int)$input['assignment_id']]);
            $old = $stmt->fetch();
            if (!$old) error('Active assignment not found', 404);

            // Free old bed
            $pdo->prepare("UPDATE beds SET status='available' WHERE id=?")->execute([$old['bed_id']]);

            // Mark old assignment as transferred
            $pdo->prepare("UPDATE bed_assignments SET status='transferred', discharged_at=NOW() WHERE id=?")->execute([(int)$input['assignment_id']]);

            // Create new assignment
            $stmt2 = $pdo->prepare("INSERT INTO bed_assignments (patient_id, visit_id, bed_id, room_id, ward_id, assignment_type, status, notes, created_by) VALUES (?,?,?,?,?,'transfer','active',?,?)");
            $stmt2->execute([
                $old['patient_id'], $old['visit_id'],
                (int)$input['new_bed_id'], (int)$input['new_room_id'], (int)$input['new_ward_id'],
                $input['notes'] ?? null, $input['created_by'] ?? null
            ]);

            // Mark new bed as occupied
            $pdo->prepare("UPDATE beds SET status='occupied' WHERE id=?")->execute([(int)$input['new_bed_id']]);

            $pdo->commit();
            success(['id' => (int)$pdo->lastInsertId()], 'Patient transferred successfully');
        } catch (Exception $e) {
            $pdo->rollBack();
            error('Transfer failed: '.$e->getMessage(), 500);
        }
    }

    // --- UPDATE BED STATUS (cleaning, maintenance, etc) ---
    if ($action === 'update_bed_status') {
        if (!$id || empty($input['status'])) error('Bed ID and status required', 422);
        $allowed = ['available','cleaning','maintenance','out_of_order'];
        if (!in_array($input['status'], $allowed)) error('Invalid status. Allowed: '.implode(', ',$allowed), 422);
        $pdo->prepare("UPDATE beds SET status=? WHERE id=?")->execute([$input['status'], $id]);
        success(null, 'Bed status updated');
    }

    // --- UPDATE ROOM ---
    if ($action === 'update_room') {
        if (!$id) error('Room ID required', 422);
        $allowed = ['room_type','has_attached_bathroom','has_tv','has_ac','has_refrigerator','has_oxygen','has_suction','has_call_bell','size_sqft','notes','is_active'];
        $sets = []; $params = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $input)) {
                $sets[] = "$f=?";
                $params[] = $input[$f] === '' ? null : $input[$f];
            }
        }
        if (!$sets) error('No fields to update', 422);
        $params[] = $id;
        $pdo->prepare("UPDATE rooms SET ".implode(',',$sets)." WHERE id=?")->execute($params);
        success(null, 'Room updated');
    }

    // --- REVERT DISCHARGE (Admin: bring back patient to hospitalization) ---
    if ($action === 'revert_discharge') {
        $assignmentId = (int)($input['assignment_id'] ?? $_GET['assignment_id'] ?? $id ?? 0);
        $patientId = (int)($input['patient_id'] ?? $_GET['patient_id'] ?? 0);

        if ($assignmentId) {
            $st = $pdo->prepare("SELECT ba.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, b.bed_number, b.status AS bed_status, r.room_number, w.name AS ward_name 
                FROM bed_assignments ba 
                JOIN patients p ON p.id=ba.patient_id 
                LEFT JOIN beds b ON b.id=ba.bed_id 
                LEFT JOIN rooms r ON r.id=ba.room_id 
                LEFT JOIN wards w ON w.id=ba.ward_id 
                WHERE ba.id=?");
            $st->execute([$assignmentId]);
            $ass = $st->fetch();
        } elseif ($patientId) {
            $st = $pdo->prepare("SELECT ba.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, b.bed_number, b.status AS bed_status, r.room_number, w.name AS ward_name 
                FROM bed_assignments ba 
                JOIN patients p ON p.id=ba.patient_id 
                LEFT JOIN beds b ON b.id=ba.bed_id 
                LEFT JOIN rooms r ON r.id=ba.room_id 
                LEFT JOIN wards w ON w.id=ba.ward_id 
                WHERE ba.patient_id=? AND ba.status='discharged' 
                ORDER BY ba.discharged_at DESC, ba.id DESC LIMIT 1");
            $st->execute([$patientId]);
            $ass = $st->fetch();
        } else {
            error('assignment_id or patient_id required', 422);
        }

        if (!$ass) error('Discharged admission record not found', 404);
        if ($ass['status'] !== 'discharged') error('This admission is not in discharged status', 409);

        $bedId = (int)($ass['bed_id'] ?? 0);
        $assId = (int)$ass['id'];
        $pId = (int)$ass['patient_id'];
        $vId = (int)($ass['visit_id'] ?? 0);

        // Check if the original bed is occupied by another patient
        $currBedStatus = '';
        if ($bedId) {
            $bst = $pdo->prepare("SELECT status FROM beds WHERE id=?");
            $bst->execute([$bedId]);
            $currBedStatus = (string)$bst->fetchColumn();
        }

        if (!$bedId || $currBedStatus === 'occupied') {
            $newBed = 0;
            if (!empty($ass['room_id'])) {
                $alt = $pdo->prepare("SELECT id FROM beds WHERE room_id=? AND status='available' AND is_active=1 LIMIT 1");
                $alt->execute([(int)$ass['room_id']]);
                $newBed = (int)$alt->fetchColumn();
            }
            if (!$newBed && !empty($ass['ward_id'])) {
                $alt2 = $pdo->prepare("SELECT b.id FROM beds b JOIN rooms r ON r.id=b.room_id WHERE r.ward_id=? AND b.status='available' AND b.is_active=1 LIMIT 1");
                $alt2->execute([(int)$ass['ward_id']]);
                $newBed = (int)$alt2->fetchColumn();
            }
            if (!$newBed) {
                $alt3 = $pdo->query("SELECT id FROM beds WHERE status='available' AND is_active=1 LIMIT 1");
                $newBed = (int)$alt3->fetchColumn();
            }
            if (!$newBed) {
                $bedLabel = !empty($ass['bed_number']) ? "The original bed ({$ass['bed_number']})" : "The bed";
                error("{$bedLabel} is currently occupied and no other bed is available in the hospital. Please free a bed first.", 409);
            }
            $bedId = $newBed;
        }

        $pdo->beginTransaction();
        try {
            // 1. Mark bed as occupied
            $pdo->prepare("UPDATE beds SET status='occupied' WHERE id=?")->execute([$bedId]);

            // 2. Revert bed assignment to active
            bed_assignment_revert_update($pdo, $assId, $bedId);

            // 3. Reopen visit if completed
            if ($vId) {
                $pdo->prepare("UPDATE visits SET status='in_progress', consultation_status='in_consultation' WHERE id=? AND status='completed'")->execute([$vId]);
            }

            // 4. Update patient status to admitted
            $pdo->prepare("UPDATE patients SET status='admitted' WHERE id=?")->execute([$pId]);

            // 5. Cancel any unpaid accommodation invoice created upon discharge
            if ($vId) {
                try {
                    $invStmt = $pdo->prepare("SELECT id, invoice_no FROM invoices WHERE visit_id=? AND notes LIKE '%Ward accommodation%' AND status IN ('draft','issued') AND (paid_amount IS NULL OR paid_amount = 0)");
                    $invStmt->execute([$vId]);
                    $unpaidInvs = $invStmt->fetchAll();
                    foreach ($unpaidInvs as $uInv) {
                        $pdo->prepare("UPDATE invoices SET status='cancelled', notes=CONCAT(COALESCE(notes,''), ' [Cancelled on discharge revert]') WHERE id=?")->execute([$uInv['id']]);
                    }
                } catch (Throwable $e) {}
            }

            // 6. Log activity
            try {
                require_once __DIR__ . '/../../includes/activity_log.php';
                $patName = $ass['patient_name'] ?? ('Patient #' . $pId);
                $bedNum = $ass['bed_number'] ?? $bedId;
                log_activity($pdo, 'UPDATE', 'ward', "Reverted discharge for {$patName} (Bed {$bedNum})", $assId);
            } catch (Throwable $e) {}

            $pdo->commit();
            $patName = $ass['patient_name'] ?? ('Patient #' . $pId);
            success(['assignment_id' => $assId, 'bed_id' => $bedId], "Discharge reverted successfully! {$patName} is now back in hospitalization.");
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error('Reverting discharge failed: ' . $e->getMessage(), 500);
        }
    }

    // --- ORDER LAB OR IMAGING TEST FOR ADMITTED PATIENT (Doctors & Nurses) ---
    if ($action === 'order_test') {
        $visitId = (int)($input['visit_id'] ?? $_GET['visit_id'] ?? 0);
        $patientId = (int)($input['patient_id'] ?? $_GET['patient_id'] ?? 0);
        $orderType = strtolower(trim((string)($input['order_type'] ?? 'lab')));
        if ($orderType === 'radiology') $orderType = 'imaging';
        if (!in_array($orderType, ['lab', 'imaging'], true)) error('order_type must be "lab" or "imaging"', 422);

        $tests = $input['tests'] ?? $input['items'] ?? [];
        if (empty($tests)) error('At least one test/imaging item is required', 422);

        // Resolve visit and patient from assignment if missing
        if (!$visitId && !empty($input['assignment_id'])) {
            $ast = $pdo->prepare("SELECT visit_id, patient_id FROM bed_assignments WHERE id = ?");
            $ast->execute([(int)$input['assignment_id']]);
            if ($arow = $ast->fetch(PDO::FETCH_ASSOC)) {
                $visitId = (int)$arow['visit_id'];
                if (!$patientId) $patientId = (int)$arow['patient_id'];
            }
        }
        if (!$visitId) error('visit_id is required', 422);

        // Fetch visit and patient details
        $vst = $pdo->prepare("SELECT v.*, p.first_name, p.last_name, p.patient_no, ba.id AS assignment_id, b.bed_number, r.room_number, w.name AS ward_name 
            FROM visits v 
            JOIN patients p ON p.id = v.patient_id 
            LEFT JOIN bed_assignments ba ON ba.visit_id = v.id AND ba.status = 'active'
            LEFT JOIN beds b ON b.id = ba.bed_id 
            LEFT JOIN rooms r ON r.id = ba.room_id 
            LEFT JOIN wards w ON w.id = ba.ward_id 
            WHERE v.id = ?");
        $vst->execute([$visitId]);
        $vRow = $vst->fetch(PDO::FETCH_ASSOC);
        if (!$vRow) error('Visit not found', 404);
        if (!$patientId) $patientId = (int)$vRow['patient_id'];

        $patientName = trim($vRow['first_name'] . ' ' . $vRow['last_name']);
        $bedNumber = $vRow['bed_number'] ?? 'Ward';

        // Payment / insurance details
        $payType = $vRow['payment_type'] ?: 'self_pay';
        $insId = (int)($vRow['insurance_id'] ?? 0);
        $companyId = 0;
        $copayPct = 100.0;
        try {
            $piStmt = $pdo->prepare("SELECT pi.company_id, ip.copayment_percentage FROM patient_insurance pi LEFT JOIN insurance_packages ip ON ip.id = pi.package_id WHERE pi.id = ?");
            $piStmt->execute([$insId]);
            if ($piRow = $piStmt->fetch(PDO::FETCH_ASSOC)) {
                $companyId = (int)($piRow['company_id'] ?? 0);
                $copayPct = (float)($piRow['copayment_percentage'] ?? 100);
            }
        } catch (Throwable $e) {}

        $finalInsCompanyId = $companyId ?: $insId;
        $isInsurance = ($payType === 'insurance' || $payType === 'mixed') && $finalInsCompanyId > 0;

        // Facility category
        $facilityCategory = 'primary';
        try {
            $fcStmt = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key='facility_category' LIMIT 1");
            if ($fc = $fcStmt->fetchColumn()) $facilityCategory = $fc;
        } catch (Throwable $e) {}
        $priceCol = $facilityCategory === 'tertiary' ? 'tertiary_health_facility' : ($facilityCategory === 'secondary' ? 'secondary_health_facility' : 'primary_health_facility');

        // Order date
        $rawOrderDate = !empty($input['order_date']) ? trim($input['order_date']) : null;
        $orderDateTime = $rawOrderDate ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawOrderDate) ? $rawOrderDate . ' ' . date('H:i:s') : date('Y-m-d H:i:s', strtotime($rawOrderDate))) : date('Y-m-d H:i:s');
        $orderDateOnly = substr($orderDateTime, 0, 10);
        $orderNotes = trim((string)($input['notes'] ?? ''));
        $uid = $_SESSION['user_id'] ?? null;

        $pdo->beginTransaction();
        try {
            foreach (['billing-calc', 'finance_posting', 'activity_log'] as $f) {
                if (file_exists(__DIR__ . "/../../includes/$f.php")) require_once __DIR__ . "/../../includes/$f.php";
            }

            // Find or create open invoice for this visit
            $invStmt = $pdo->prepare("SELECT id, invoice_no FROM invoices WHERE visit_id = ? AND status IN ('issued', 'draft') ORDER BY id DESC LIMIT 1");
            $invStmt->execute([$visitId]);
            $invRow = $invStmt->fetch(PDO::FETCH_ASSOC);
            $invId = $invRow ? (int)$invRow['id'] : 0;
            $invNo = $invRow ? $invRow['invoice_no'] : null;

            if (!$invId) {
                $invNo = function_exists('next_invoice_no') ? next_invoice_no($pdo, $orderDateOnly) : ('INV-' . date('Ymd') . '-' . rand(1000, 9999));
                $pdo->prepare("INSERT INTO invoices (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, total, balance, status, notes, created_by, created_at) VALUES (?,?,?,?,?,0,0,0,'issued',?,?,?)")
                    ->execute([$invNo, $visitId, $patientId, $isInsurance ? 'insurance' : 'self_pay', $isInsurance ? $finalInsCompanyId : null, "Admitted care orders ($orderType)", $uid, $orderDateTime]);
                $invId = (int)$pdo->lastInsertId();
            }

            $orderStmt = $pdo->prepare("INSERT INTO medical_orders (visit_id, patient_id, service_id, order_type, description, details, status, ordered_by, ordered_at, invoice_item_id) VALUES (?,?,?,?,?,?,'ordered',?,?,?)");
            $orderedNames = [];

            foreach ($tests as $t) {
                $svcId = (int)($t['service_id'] ?? $t['id'] ?? 0);
                $testName = trim((string)($t['name'] ?? $t['test_name'] ?? ''));
                $priority = trim((string)($t['priority'] ?? 'normal'));
                $bodyPart = trim((string)($t['body_part'] ?? ''));
                $itemNotes = trim((string)($t['notes'] ?? ''));

                $sc = null;
                if ($svcId) {
                    $scSt = $pdo->prepare("SELECT id, procedure_name, $priceCol AS base_price FROM service_catalog WHERE id = ?");
                    $scSt->execute([$svcId]);
                    $sc = $scSt->fetch(PDO::FETCH_ASSOC);
                } elseif ($testName) {
                    $scSt = $pdo->prepare("SELECT id, procedure_name, $priceCol AS base_price FROM service_catalog WHERE LOWER(TRIM(procedure_name)) = LOWER(TRIM(?)) LIMIT 1");
                    $scSt->execute([$testName]);
                    $sc = $scSt->fetch(PDO::FETCH_ASSOC);
                }

                if ($sc) {
                    $svcId = (int)$sc['id'];
                    if (!$testName) $testName = $sc['procedure_name'];
                    $basePrice = (float)($sc['base_price'] ?? 0);
                } else {
                    $basePrice = (float)($t['price'] ?? 0);
                }

                if (!$testName) continue;

                // Price calculation: insurance agreed price if applicable
                $unitPrice = $basePrice;
                $insPrice = 0.0;
                if ($isInsurance && $svcId) {
                    $ipp = $pdo->prepare("SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = ? AND price > 0 LIMIT 1");
                    $ipp->execute([$svcId, $finalInsCompanyId]);
                    if ($pVal = $ipp->fetchColumn()) {
                        $unitPrice = (float)$pVal;
                        $insPrice = $unitPrice;
                    }
                }

                $detailParts = [];
                if ($bodyPart) $detailParts[] = "Body Part: $bodyPart";
                if ($priority && $priority !== 'normal') $detailParts[] = "Priority: " . strtoupper($priority);
                if ($itemNotes) $detailParts[] = $itemNotes;
                if ($orderNotes) $detailParts[] = $orderNotes;
                $details = implode(' | ', $detailParts);

                // Invoice line description
                $invDesc = ($orderType === 'imaging' ? 'Imaging — ' : 'Lab Test — ') . $testName;
                if ($bodyPart) $invDesc .= " ($bodyPart)";

                // Insert into invoice_items
                $itemCat = $orderType === 'imaging' ? 'radiology' : 'lab';
                $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, insurance_price, total, apply_insurance, added_by, added_at) VALUES (?,?,?,?,1,?,?,?,1,?,?)")
                    ->execute([$invId, $svcId ?: null, $invDesc, $itemCat, $unitPrice, $insPrice, $unitPrice, $uid, $orderDateTime]);
                $iiId = (int)$pdo->lastInsertId();

                // Insert into medical_orders
                $moType = $orderType === 'imaging' ? 'radiology' : 'lab';
                $orderStmt->execute([$visitId, $patientId, $svcId ?: null, $moType, $testName, $details, $uid, $orderDateTime, $iiId]);

                $orderedNames[] = $testName;
            }

            if (empty($orderedNames)) error('No valid tests to order', 422);

            // Recalculate invoice totals and repost finance
            if (function_exists('recalcInvoice')) recalcInvoice($pdo, $invId);
            if (function_exists('fin_post_invoice_safe')) fin_post_invoice_safe($pdo, $invId);

            // Send notification to department
            try {
                $targetRole = $orderType === 'imaging' ? 'radiology' : 'lab';
                $notifTitle = "New " . ($orderType === 'imaging' ? "Imaging" : "Lab") . " Request (Admitted Patient)";
                $notifMsg = count($orderedNames) . " " . ($orderType === 'imaging' ? "imaging" : "lab") . " test(s) ordered for $patientName (Bed $bedNumber): " . implode(', ', array_slice($orderedNames, 0, 3));
                if (count($orderedNames) > 3) $notifMsg .= '...';
                $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role, created_at) VALUES (?,?,?,?,?,?,NOW())")
                    ->execute([$orderType . '_request', $notifTitle, $notifMsg, $visitId, $patientId, $targetRole]);
            } catch (Throwable $e) {}

            // Activity log
            try {
                if (function_exists('log_activity')) {
                    log_activity($pdo, 'CREATE', 'ward', count($orderedNames) . " $orderType test(s) ordered for admitted patient $patientName: " . implode(', ', $orderedNames), $visitId);
                }
            } catch (Throwable $e) {}

            $pdo->commit();
            success([
                'count' => count($orderedNames),
                'tests' => $orderedNames,
                'invoice_id' => $invId,
                'invoice_no' => $invNo
            ], count($orderedNames) . " " . ($orderType === 'imaging' ? 'imaging' : 'lab') . " test(s) ordered successfully for $patientName!");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error('Ordering failed: ' . $e->getMessage(), 500);
        }
    }

    error('Unknown action', 404);
}

// ============================================
// DELETE
// ============================================
if ($method === 'DELETE') {
    if ($action === 'delete_ward' && $id) {
        $pdo->prepare("UPDATE wards SET is_active=0 WHERE id=?")->execute([$id]);
        success(null, 'Ward deactivated');
    }
    if ($action === 'delete_room' && $id) {
        $pdo->prepare("UPDATE rooms SET is_active=0 WHERE id=?")->execute([$id]);
        success(null, 'Room deactivated');
    }
    error('Unknown action', 404);
}

error('Method not allowed', 405);
} catch (PDOException $e) {
    error('DB error: '.$e->getMessage(), 500);
}

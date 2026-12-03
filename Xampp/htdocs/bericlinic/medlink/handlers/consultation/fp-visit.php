<?php
// handlers/consultation/fp-visit.php — the doctor's family-planning visit record.
//   GET  ?visit_id=&patient_id=   -> {dept_id, record, suggestion, can_edit, types, methods}
//   POST {visit_id, patient_id, fp_visit_type, fp_stop_method, fp_post_partum, fp_post_abortion}  (change a saved record: doctor who wrote it, or admin)
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/fp_visit.php';

header('Content-Type: application/json');
function fpj($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }

$uid = (int)($_SESSION['user_id'] ?? 0);
if (!$uid) fpj(['success' => false, 'message' => 'Not logged in'], 401);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $visitId = (int)($_GET['visit_id'] ?? 0); $patientId = (int)($_GET['patient_id'] ?? 0);
    if (!$visitId) fpj(['success' => false, 'message' => 'visit_id required'], 422);
    $rec = fp_get($pdo, $visitId);
    $labels = []; foreach (FP_METHODS as $k => $m) $labels[$k] = $m[0];
    fpj(['success' => true, 'data' => [
        'dept_id' => fp_dept_id($pdo), 'ready' => fp_ready($pdo), 'record' => $rec,
        'suggestion' => $rec ? $rec['visit_type'] : fp_suggest($pdo, $patientId, $visitId),
        'can_edit' => !$rec || isUserAdmin($pdo, $uid) || (int)$rec['recorded_by'] === $uid,
        'types' => FP_VISIT_TYPES, 'methods' => $labels]]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $visitId = (int)($in['visit_id'] ?? 0); $patientId = (int)($in['patient_id'] ?? 0);
    if (!$visitId || !$patientId) fpj(['success' => false, 'message' => 'visit_id and patient_id required'], 422);
    $err = fp_save($pdo, $visitId, $patientId, null, $in, $uid);
    if ($err) fpj(['success' => false, 'message' => $err], 403);
    fpj(['success' => true, 'message' => 'Family planning visit saved']);
}
fpj(['success' => false, 'message' => 'Method not allowed'], 405);

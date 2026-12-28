<?php
// handlers/patients/doctor-switch.php — administrators only. GET visit_id: the visit, its doctors, who can take over, past switches. POST: switch.
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/activity_log.php';
require_once __DIR__ . '/../../includes/consult_events.php';
require_once __DIR__ . '/../../includes/doctor_switch.php';

function dsw_out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d); exit(); }
if (!isUserAdmin($pdo)) dsw_out(['success' => false, 'message' => 'Only an administrator can change the doctor of a patient.'], 403);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$visitId = (int)($_GET['visit_id'] ?? $in['visit_id'] ?? 0);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        dsw_boot($pdo);
        $q = $pdo->prepare("SELECT v.id, v.visit_no, v.visit_date, v.patient_id, TRIM(CONCAT(COALESCE(p.first_name,''),' ',COALESCE(p.last_name,''))) AS patient, p.patient_no
            FROM visits v JOIN patients p ON p.id = v.patient_id WHERE v.id = ?");
        $q->execute([$visitId]);
        if (!$v = $q->fetch(PDO::FETCH_ASSOC)) throw new DswRefused('Visit not found.');
        $h = $pdo->prepare("SELECT from_name, to_name, reason, switched_at FROM visit_doctor_switches WHERE visit_id = ? ORDER BY id DESC LIMIT 10");
        $h->execute([$visitId]);
        dsw_out(['success' => true, 'data' => ['visit' => $v, 'doctors' => dsw_doctors($pdo, $visitId), 'candidates' => dsw_candidates($pdo), 'history' => $h->fetchAll(PDO::FETCH_ASSOC)]]);
    }
    dsw_out(['success' => true, 'message' => dsw_switch($pdo, $visitId, (int)($in['from'] ?? 0), (int)($in['to'] ?? 0), trim((string)($in['reason'] ?? '')), !empty($in['all_visits']), (int)$_SESSION['user_id'])]);
} catch (DswRefused $e) {
    dsw_out(['success' => false, 'message' => $e->getMessage()], 409);
} catch (Throwable $e) {
    error_log('doctor-switch: ' . $e->getMessage());
    dsw_out(['success' => false, 'message' => 'Nothing was changed: the switch could not be completed.'], 500);
}

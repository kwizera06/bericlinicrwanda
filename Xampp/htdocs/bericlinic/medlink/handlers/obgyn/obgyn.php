<?php
// handlers/obgyn/obgyn.php: Obstetrics & Gynecology API.
//   GET action=worklist&unit=obs|gyn : today's open visits of the Obstetrics & Gynecology department + the patients still in care
//   GET action=context&patient_id=   : ids and earlier answers a form pre-fills once the patient is picked
// Forms themselves are saved through documents/medical-documents (rules in workflow.php).
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/workflow.php';
obg_schema($pdo);

function og_out($d, $m = 'Success', $s = 200) { http_response_code($s); echo json_encode(['success' => $s < 400, 'message' => $m, 'data' => $d]); exit(); }

if ($_SERVER['REQUEST_METHOD'] !== 'GET') og_out(null, 'Method not allowed', 405);
$action = $_GET['action'] ?? '';

if ($action === 'context') {
    $pid = (int)($_GET['patient_id'] ?? 0);
    if (!$pid) og_out(null, 'patient_id required', 422);
    og_out(['prefill' => obg_prefill($pdo, $pid)]);
}

if ($action === 'worklist') {
    $unit = ($_GET['unit'] ?? 'obs') === 'gyn' ? 'gyn' : 'obs';
    $codes = $unit === 'obs' ? "'OBGYN','OBS'" : "'OBGYN','GYN'";
    // open visits (also a department the visit was referred to) from the last 3 days, emergencies first
    $q = $pdo->query("SELECT v.id visit_id, v.visit_no, v.visit_type, v.status, v.patient_id, p.patient_no, CONCAT(p.first_name, ' ', p.last_name) name
        FROM visits v JOIN patients p ON p.id = v.patient_id
        WHERE v.status IN ('open','in_progress') AND v.visit_date >= CURDATE() - INTERVAL 3 DAY
          AND (v.department_id IN (SELECT id FROM departments WHERE code IN ($codes))
            OR v.id IN (SELECT h.visit_id FROM visit_department_history h WHERE h.status IN ('pending','in_progress') AND h.department_id IN (SELECT id FROM departments WHERE code IN ($codes))))
        ORDER BY v.visit_type = 'emergency' DESC, v.id DESC LIMIT 100");
    $visits = $q->fetchAll();
    $gynLast = function (int $pid) use ($pdo): ?string {   // type of the last gynecology form this patient has submitted
        $q = $pdo->prepare("SELECT document_type FROM medical_documents WHERE document_type BETWEEN 'nmc_obg_07' AND 'nmc_obg_12'
            AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._pid')) = ? AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._status')) = 'submitted' ORDER BY id DESC LIMIT 1");
        $q->execute([(string)$pid]); return $q->fetchColumn() ?: null;
    };
    foreach ($visits as &$v) {
        if ($unit === 'obs') { $p = obg_open_preg($pdo, (int)$v['patient_id']); $v += ['preg_status' => $p['status'] ?? null, 'risk' => $p['risk'] ?? '', 'alert' => $p['alert'] ?? '']; }
        else $v['gyn_last'] = $gynLast((int)$v['patient_id']);
    }
    unset($v);

    $cases = [];
    if ($unit === 'obs') {
        $cases = $pdo->query("SELECT p.patient_id, p.patient_no, p.patient_name name, p.pregnancy_no, p.status, p.risk, p.alert, p.admission_no, p.edd
            FROM obgyn_pregnancies p WHERE p.status <> 'closed' ORDER BY p.id DESC LIMIT 100")->fetchAll();
    } else {   // patients whose latest gynecology form is not the discharge (Form 12)
        $seen = [];
        $rows = $pdo->query("SELECT d.document_type t, d.patient_name, d.created_at, JSON_UNQUOTE(JSON_EXTRACT(d.document_data, '$._pid')) pid, JSON_UNQUOTE(JSON_EXTRACT(d.document_data, '$.hf')) hf
            FROM medical_documents d WHERE d.document_type BETWEEN 'nmc_obg_07' AND 'nmc_obg_12' AND JSON_UNQUOTE(JSON_EXTRACT(d.document_data, '$._status')) = 'submitted'
            ORDER BY d.id DESC LIMIT 600")->fetchAll();
        $labels = ['nmc_obg_07' => '07 Consultation', 'nmc_obg_08' => '08 Investigations', 'nmc_obg_09' => '09 Diagnosis & treatment', 'nmc_obg_10' => '10 Procedure & surgery', 'nmc_obg_11' => '11 Post-op monitoring', 'nmc_obg_12' => '12 Discharge'];
        foreach ($rows as $r) {
            if (!$r['pid'] || isset($seen[$r['pid']])) continue; $seen[$r['pid']] = 1;
            if ($r['t'] === 'nmc_obg_12') continue;
            $cases[] = ['patient_id' => (int)$r['pid'], 'patient_no' => $r['hf'], 'name' => $r['patient_name'], 'gyn_last' => $r['t'], 'last_label' => $labels[$r['t']] . ' · ' . substr($r['created_at'], 0, 10), 'status' => '', 'risk' => '', 'alert' => ''];
            if (count($cases) >= 100) break;
        }
    }
    og_out(['visits' => $visits, 'cases' => $cases]);
}

og_out(null, 'Unknown action', 400);

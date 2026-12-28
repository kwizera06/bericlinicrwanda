<?php
// handlers/documents/medical-documents.php
require_once __DIR__ . '/../../includes/database.php';

function jsonResponse($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
require_once __DIR__ . '/../../includes/patient_age.php';
function success($d=null,$m='Success',$s=200){jsonResponse(['success'=>true,'message'=>$m,'data'=>$d],$s);}
function error($m,$s=400){jsonResponse(['success'=>false,'message'=>$m],$s);}

$method = $_SERVER['REQUEST_METHOD'];

// Reference prefix per document type
$prefixes = [
    'care_sick_child' => 'CSC',
    'leave_certificate' => 'MLC',
    'test_certificate' => 'TST',
    'dietary_restriction' => 'DRC',
    'fitness_certificate' => 'MFC',
    'biological_certificate' => 'BIO',
    'hospitalization_certificate' => 'CHO',
    'referral_form' => 'RTF',
    'echography_report' => 'ECH',
    'followup_sheet' => 'FSH',
    'dental_lab' => 'DLA',
    'attestation_service' => 'ATS',
    'attestation_service_rendu' => 'ASR',
    'mission_order' => 'MSO',
    'external_transfer' => 'ETF'
];

// Surgery & Anaesthesia forms (nmc_sur_01 .. nmc_ana_05, nmc_pacu_01 ..) -> SUR01, ANA01, PACU01 ...
// Obstetrics & Gynecology forms (nmc_obg_01 .. 12) -> OBG01 ...
foreach (['sur' => 16, 'ana' => 5, 'pacu' => 3, 'obg' => 12] as $grp => $n) {
    for ($i = 1; $i <= $n; $i++) $prefixes[sprintf('nmc_%s_%02d', $grp, $i)] = strtoupper($grp) . sprintf('%02d', $i);
}

// Atomically reserve the next reference for a prefix/day. A plain MAX+1 preview
// returned the same number to two concurrent callers, so callers now consume a
// counter row (the document table's UNIQUE key remains the final guard).
function documentNextReference(PDO $pdo, string $prefix, string $today): string {
    $pdo->exec("CREATE TABLE IF NOT EXISTS document_ref_counters (
        prefix VARCHAR(10) NOT NULL,
        day CHAR(8) NOT NULL,
        last_seq INT NOT NULL DEFAULT 0,
        PRIMARY KEY (prefix, day)
    ) ENGINE=InnoDB");

    $max = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(reference_no, '-', -1) AS UNSIGNED)), 0)
                          FROM medical_documents WHERE reference_no LIKE ?");
    $max->execute([$prefix . '-' . $today . '-%']);
    $docMax = (int)$max->fetchColumn();

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO document_ref_counters (prefix, day, last_seq) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE last_seq = GREATEST(last_seq, ?) + 1")
            ->execute([$prefix, $today, $docMax + 1, $docMax]);
        $q = $pdo->prepare("SELECT last_seq FROM document_ref_counters WHERE prefix = ? AND day = ?");
        $q->execute([$prefix, $today]);
        $seq = (int)$q->fetchColumn();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return $prefix . '-' . $today . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
}

try {
    // Ensure table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS medical_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        reference_no VARCHAR(50) NOT NULL UNIQUE,
        document_type VARCHAR(50) NOT NULL,
        patient_name VARCHAR(200) NOT NULL,
        physician_name VARCHAR(200),
        document_data JSON,
        created_by INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // GET - List/Search documents
    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'list';
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

        // Patient name, ID, age, sex and the latest recorded vitals, read from the system (leave certificate auto-fill)
        if ($action === 'patient_clinical') {
            $pid = (int)($_GET['patient_id'] ?? 0);
            $ps = $pdo->prepare("SELECT first_name, last_name, patient_no, national_id, gender, date_of_birth FROM patients WHERE id = ?");
            $ps->execute([$pid]);
            $p = $ps->fetch();
            if (!$p) error('Patient not found', 404);
            $vs = $pdo->prepare("SELECT vs.slug, vr.value FROM vital_signs_records vr JOIN vital_signs_settings vs ON vs.id = vr.vital_sign_id
                WHERE vr.patient_id = ? AND vr.id = (SELECT MAX(x.id) FROM vital_signs_records x WHERE x.patient_id = vr.patient_id AND x.vital_sign_id = vr.vital_sign_id)");
            $vs->execute([$pid]);
            $v = $vs->fetchAll(PDO::FETCH_KEY_PAIR);
            success([
                'name' => trim($p['first_name'] . ' ' . $p['last_name']), 'patient_no' => $p['patient_no'], 'national_id' => $p['national_id'],
                'sex' => $p['gender'], 'age' => $p['date_of_birth'] ? patient_age($p['date_of_birth']) : null,
                'vitals' => ['bp' => $v['bp'] ?? '', 'hr' => $v['hr'] ?? '', 'rr' => $v['resp'] ?? '', 'temp' => $v['temp'] ?? '', 'spo2' => $v['spo2'] ?? '',
                             'weight' => $v['weight'] ?? '', 'height' => $v['size'] ?? '', 'bmi' => $v['bmi'] ?? ''],
            ]);
        }

        // Get single document by ID
        if ($id) {
            $stmt = $pdo->prepare("SELECT * FROM medical_documents WHERE id = ?");
            $stmt->execute([$id]);
            $doc = $stmt->fetch();
            if (!$doc) error('Document not found', 404);
            $doc['document_data'] = json_decode($doc['document_data'], true);
            success($doc);
        }
        
        // Verify document by reference_no
        if ($action === 'verify') {
            $ref = trim($_GET['ref'] ?? '');
            if (!$ref) error('Reference number required', 422);
            $stmt = $pdo->prepare("SELECT * FROM medical_documents WHERE reference_no = ?");
            $stmt->execute([$ref]);
            $doc = $stmt->fetch();
            if (!$doc) error('Document not found or invalid reference', 404);
            $doc['document_data'] = json_decode($doc['document_data'], true);
            success($doc, 'Document verified successfully');
        }

        // Get next reference number
        if ($action === 'next_ref') {
            $type = $_GET['type'] ?? 'DOC';
            $prefix = $prefixes[$type] ?? strtoupper(substr($type, 0, 3));
            $today = date('Ymd');
            $ref = documentNextReference($pdo, $prefix, $today);
            success(['reference_no' => $ref], 'Next reference reserved');
        }

        // List with search
        $search = trim($_GET['search'] ?? '');
        $type = $_GET['type'] ?? '';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $where = [];
        $params = [];
        if ($search !== '') {
            $like = "%{$search}%";
            $where[] = "(reference_no LIKE ? OR patient_name LIKE ? OR physician_name LIKE ?)";
            $params = array_merge($params, [$like, $like, $like]);
        }
        if ($type !== '') {
            $where[] = "document_type = ?";
            $params[] = $type;
        }
        // Surgery & Anaesthesia forms (nmc_*) only appear in their own page's list
        $types = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['types'] ?? ''))), fn($t) => preg_match('/^nmc_(sur|ana|pacu|obg)_\d{2}$/', $t)));
        if ($type === '' && $types) { $where[] = 'document_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; $params = array_merge($params, $types); }
        elseif ($type === '') $where[] = (($_GET['scope'] ?? '') === 'surgery' ? "document_type LIKE 'nmc\\_%'" : "document_type NOT LIKE 'nmc\\_%'");

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // Count
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM medical_documents $whereSQL");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        // Rows
        $stmt = $pdo->prepare("SELECT id, reference_no, document_type, patient_name, physician_name, created_at FROM medical_documents $whereSQL ORDER BY created_at DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $documents = $stmt->fetchAll();

        success([
            'documents' => $documents,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'total_pages' => ceil($total / $limit)
            ]
        ]);
    }

    // POST - Save document
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        
        $docType = $input['document_type'] ?? '';
        $patientName = trim($input['patient_name'] ?? '');
        $physicianName = trim($input['physician_name'] ?? '');
        $docData = $input['document_data'] ?? [];

        if (!$docType) error('document_type required', 422);
        if (!$patientName) error('patient_name required', 422);
        $isObg = strpos($docType, 'nmc_obg_') === 0;   // Obstetrics & Gynecology: draft until submitted, rules in obgyn/workflow.php
        if ($isObg) {
            require_once __DIR__ . '/../obgyn/workflow.php'; obg_schema($pdo);
            $docData['_status'] = ($docData['_status'] ?? '') === 'submitted' ? 'submitted' : 'draft';
            $pt = obg_patient($pdo, $docData);
            if ($pt) $docData['_pid'] = (int)$pt['id'];
            if ($docData['_status'] === 'submitted' && ($err = obg_gate($pdo, $docType, $docData, $pt))) error($err, 409);
        }
        if (strpos($docType, 'nmc_') === 0 && !$isObg) {   // Surgery & Anaesthesia: gated forms (F9, F12) wait for the steps before them
            require_once __DIR__ . '/../surgery/workflow.php'; sxw_schema($pdo);
            $docData['case_ref'] = sxw_case($pdo, (string)($docData['case_ref'] ?? ''), $patientName);
            if ($err = sxw_check_save($pdo, $docType, $docData['case_ref'], $patientName)) error($err, 409);
        }

        // Generate or validate reference
        $prefix = $prefixes[$docType] ?? 'DOC';
        $today = date('Ymd');

        $refNo = trim($input['reference_no'] ?? '');
        if ($refNo) {
            $chk = $pdo->prepare("SELECT id FROM medical_documents WHERE reference_no = ?");
            $chk->execute([$refNo]);
            if ($chk->fetch()) {
                $refNo = ''; // Taken, generate next in sequence
            }
        }

        if (!$refNo) {
            $refNo = documentNextReference($pdo, $prefix, $today);
        }

        $stmt = $pdo->prepare("INSERT INTO medical_documents (reference_no, document_type, patient_name, physician_name, document_data, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$refNo, $docType, $patientName, $physicianName, json_encode($docData)]);

        $newId = (int)$pdo->lastInsertId();
        $links = null;
        if ($isObg && $docData['_status'] === 'submitted') {
            $docData['reference_no'] = $refNo; $docData['_submitted_by'] = sxw_user($pdo)[1]; $docData['_submitted_at'] = date('c');
            $links = obg_apply($pdo, $docType, $refNo, $docData, $pt);
            $pdo->prepare("UPDATE medical_documents SET document_data = ? WHERE id = ?")->execute([json_encode($docData), $newId]);
        }
        if ($docType === 'nmc_sur_04') sxw_refusal_saved($pdo, (string)($docData['case_ref'] ?? ''), $patientName);
        success([
            'id' => $newId,
            'reference_no' => $refNo,
            'links' => $links
        ], 'Document saved. Reference: ' . $refNo);
    }

    // PUT / DELETE: Surgery & Anaesthesia forms only (other documents stay save-only). A copy that was signed is locked.
    if ($method === 'PUT' || $method === 'DELETE') {
        require_once __DIR__ . '/../surgery/workflow.php'; sxw_schema($pdo);
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int)($_GET['id'] ?? $input['id'] ?? 0);
        $q = $pdo->prepare("SELECT id, document_type, document_data FROM medical_documents WHERE id = ?"); $q->execute([$id]);
        $row = $q->fetch();
        if (!$row) error('Document not found', 404);
        if (strpos($row['document_type'], 'nmc_') !== 0) error('Only Surgery & Anaesthesia forms can be edited or deleted', 405);
        $old = json_decode((string)$row['document_data'], true) ?: [];
        if (strpos($row['document_type'], 'nmc_obg_') === 0) {   // Obstetrics & Gynecology: a submitted form is locked; a correction keeps the original in _amendments
            require_once __DIR__ . '/../obgyn/workflow.php'; obg_schema($pdo);
            $wasSubmitted = ($old['_status'] ?? '') === 'submitted';
            if ($method === 'DELETE') {
                if ($wasSubmitted) error('A submitted form cannot be deleted. Amend it instead (the original is kept).', 423);
                $pdo->prepare("DELETE FROM medical_documents WHERE id = ?")->execute([$id]); success(null, 'Deleted');
            }
            $data = is_array($input['document_data'] ?? null) ? $input['document_data'] : [];
            $name = trim((string)($input['patient_name'] ?? '')); if ($name === '') error('patient_name required', 422);
            $reason = trim((string)($input['amend_reason'] ?? ''));
            if ($wasSubmitted && $reason === '') error('Signed and locked. Use Amend and give a reason; the original entry is kept.', 423);
            $data['reference_no'] = $old['reference_no'] ?? $row['reference_no'] ?? '';
            $data['_amendments'] = $old['_amendments'] ?? [];
            $links = null;
            if ($wasSubmitted) {
                $snap = $old; unset($snap['_amendments']);
                $data['_status'] = 'submitted';
                $data['_amendments'][] = ['at' => date('c'), 'by' => sxw_user($pdo)[1], 'reason' => $reason, 'snapshot' => $snap];
                foreach (['_submitted_by', '_submitted_at'] as $k) if (isset($old[$k])) $data[$k] = $old[$k];
            } else {
                $data['_status'] = ($data['_status'] ?? '') === 'submitted' ? 'submitted' : 'draft';
                $pt = obg_patient($pdo, $data); if ($pt) $data['_pid'] = (int)$pt['id'];
                if ($data['_status'] === 'submitted') {
                    if ($err = obg_gate($pdo, $row['document_type'], $data, $pt)) error($err, 409);
                    $data['_submitted_by'] = sxw_user($pdo)[1]; $data['_submitted_at'] = date('c');
                    $links = obg_apply($pdo, $row['document_type'], $data['reference_no'], $data, $pt);
                }
            }
            $pdo->prepare("UPDATE medical_documents SET patient_name = ?, physician_name = ?, document_data = ? WHERE id = ?")->execute([$name, trim((string)($input['physician_name'] ?? '')), json_encode($data), $id]);
            success(['id' => $id, 'links' => $links], 'Updated');
        }
        if (sxw_locked($pdo, $row['document_type'], (string)($old['case_ref'] ?? ''), $id)) error('Signed and locked. Use Amend on the Case Flow page (with a reason) to correct it.', 423);
        if ($method === 'DELETE') { $pdo->prepare("DELETE FROM medical_documents WHERE id = ?")->execute([$id]); success(null, 'Deleted'); }
        $data = is_array($input['document_data'] ?? null) ? $input['document_data'] : [];
        $name = trim((string)($input['patient_name'] ?? '')); if ($name === '') error('patient_name required', 422);
        $data['case_ref'] = (string)($data['case_ref'] ?? ($old['case_ref'] ?? ''));
        $data['reference_no'] = $old['reference_no'] ?? ($data['reference_no'] ?? '');
        $pdo->prepare("UPDATE medical_documents SET patient_name = ?, physician_name = ?, document_data = ? WHERE id = ?")->execute([$name, trim((string)($input['physician_name'] ?? '')), json_encode($data), $id]);
        success(['id' => $id], 'Updated');
    }

    error('Method not allowed', 405);
} catch (PDOException $e) {
    error('Database error: ' . $e->getMessage(), 500);
}
?>

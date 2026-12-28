<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/patients/patient-file.php — GET ?patient_id=X: one read-only bundle of everything on file for a patient.
// Reads only. Old records come from the legacy_* tables created by migrate.php (a section is empty if a table is missing).
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/dept_scope.php';
// A doctor gets only what belongs to their own department. Old records carry no department: only a dentist sees the old dental notes.
$limited = ds_dept($pdo) !== null;
$own = fn(string $col): string => ' AND ' . ds_sql($pdo, $col);
$ownInv = $limited ? ' AND (COALESCE(i.department_id, (SELECT v9.department_id FROM visits v9 WHERE v9.id = i.visit_id)) = ' . ds_dept($pdo) . ' OR i.visit_id IN (' . ds_given($pdo) . '))' : '';
$dn = $pdo->prepare('SELECT name FROM departments WHERE id = ?');
$dn->execute([(int)ds_dept($pdo)]);
$ownDental = $limited && preg_match('/dental|dentist/i', (string)$dn->fetchColumn()) ? '' : $own('visit_id');

$pid = (int)($_GET['patient_id'] ?? 0);
if (!$pid) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'patient_id required']); exit(); }

$rows = function (string $sql, array $args = []) use ($pdo): array {
    try { $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchAll(); }
    catch (Throwable $e) { return []; }   // missing legacy table: show nothing, not an error
};

require_once __DIR__ . '/../../includes/consult_schema.php';
consult_ensure_anamnesis_columns($pdo);   // consultations.echographic is read below
$patient = $rows("SELECT id, patient_no, first_name, last_name, date_of_birth, gender, phone, address, blood_group, allergies,
                         chronic_diseases, current_medications, medical_alerts, status, notes, next_of_kin, emergency_contact
                  FROM patients WHERE id = ?", [$pid]);
if (!$patient) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'Patient not found']); exit(); }

echo json_encode(['success' => true, 'data' => [
    'patient' => $patient[0],
    'visits' => $rows("SELECT v.id, v.visit_no, v.visit_date, v.visit_type, v.status, d.name AS department, v.doctor_name,
                              COALESCE(NULLIF(c.chief_complaint,''), v.chief_complaint) AS complaint, c.history, c.examination, c.echographic,
                              c.diagnosis, c.treatment_plan, c.notes, c.prescription
                       FROM visits v LEFT JOIN departments d ON d.id = v.department_id
                       LEFT JOIN consultations c ON c.visit_id = v.id" . ds_own_consult($pdo, 'c') . "
                       WHERE v.patient_id = ?" . $own('v.id') . " ORDER BY v.visit_date DESC, v.id DESC", [$pid]),
    'invoices' => $rows("SELECT i.id, i.invoice_no, i.visit_id, i.total, i.paid_amount, i.balance, i.status, i.created_at
                         FROM invoices i WHERE i.patient_id = ?$ownInv ORDER BY i.id DESC", [$pid]),
    'lab'      => $rows("SELECT visit_id, test, result, comment, category, result_time FROM legacy_lab_results
                         WHERE patient_id = ?" . $own('visit_id') . " ORDER BY result_time DESC, id DESC", [$pid]),
    'blood_counts' => $rows("SELECT * FROM legacy_haematology WHERE patient_id = ?" . $own('visit_id') . " ORDER BY result_time DESC", [$pid]),
    'dental'   => $rows("SELECT * FROM legacy_dental_notes WHERE patient_id = ?$ownDental ORDER BY note_date DESC", [$pid]),
    'stays'    => $rows("SELECT * FROM legacy_hospital_stays WHERE patient_id = ?" . $own('visit_id') . " ORDER BY admitted_on DESC", [$pid]),
    'ward_notes' => $rows("SELECT * FROM legacy_ward_notes WHERE patient_id = ?" . $own('visit_id') . " ORDER BY noted_on DESC", [$pid]),
    'appointments' => $limited ? [] : $rows("SELECT * FROM legacy_appointments WHERE patient_id = ? ORDER BY app_date DESC", [$pid]),
    'documents' => array_merge(
        $rows("SELECT file_name AS name, stored_path AS path, doc_date AS date, visit_id, 'old system' AS source, file_found AS found
               FROM legacy_documents WHERE patient_id = ?" . $own('visit_id') . " ORDER BY doc_date DESC", [$pid]),
        $rows("SELECT original_name AS name, file_path AS path, created_at AS date, visit_id, type AS source, 1 AS found
               FROM patient_attachments WHERE patient_id = ?" . $own('visit_id') . " ORDER BY id DESC", [$pid]),
        $rows("SELECT file_name AS name, file_path AS path, created_at AS date, visit_id, category AS source, 1 AS found
               FROM documents WHERE patient_id = ? AND status <> 'deleted'" . $own('visit_id') . " ORDER BY id DESC", [$pid])
    ),
]]);

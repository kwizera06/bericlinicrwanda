<?php
// portal-api.php — Patient Portal & Public Online Booking / Virtual Consultation API
@ini_set('pcre.jit', 0);
ini_set('display_errors', 0);
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

require_once __DIR__ . '/includes/session.php';
app_session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/portal_booking.php';
portal_ensure_schema($pdo);

function pa_json($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
function pa_ok($data = null, string $msg = 'OK', int $code = 200): void {
    pa_json(['success' => true, 'message' => $msg, 'data' => $data], $code);
}
function pa_err(string $msg, int $code = 400): void {
    pa_json(['success' => false, 'message' => $msg], $code);
}
function pa_require_patient(): int {
    $pid = (int)($_SESSION['portal_patient_id'] ?? 0);
    if (!$pid) pa_err('Please sign in to the Patient Portal first.', 401);
    return $pid;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;

try {
    if ($method === 'GET') {
        if ($action === 'departments') {
            pa_ok(pb_departments($pdo));
        }
        if ($action === 'doctors') {
            $deptId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
            pa_ok(pb_doctors($pdo, $deptId));
        }
        if ($action === 'slots') {
            $docId = (int)($_GET['doctor_id'] ?? 0);
            $date = (string)($_GET['date'] ?? '');
            $dur = (int)($_GET['duration'] ?? 30) ?: 30;
            if (!$docId || !$date) pa_err('doctor_id and date are required', 422);
            pa_ok(pb_available_slots($pdo, $docId, $date, $dur));
        }
        if ($action === 'insurances') {
            pa_ok(pb_insurance_companies($pdo));
        }
        if ($action === 'countries') {
            pa_ok(pb_countries());
        }

        // Patient-authenticated endpoints below
        $pid = pa_require_patient();

        if ($action === 'my_appointments') {
            $st = $pdo->prepare("SELECT a.*, CONCAT(u.first_name,' ',u.last_name) AS doctor_name,
                    d.name AS department_name, vc.id AS virtual_consultation_id, vc.room_code, vc.channel, vc.status AS vc_status,
                    ic.name AS insurance_name
                FROM appointments a
                LEFT JOIN users u ON u.id = a.doctor_id
                LEFT JOIN departments d ON d.id = a.department_id
                LEFT JOIN virtual_consultations vc ON vc.appointment_id = a.id
                LEFT JOIN insurance_companies ic ON ic.id = a.insurance_company_id
                WHERE a.patient_id = ?
                ORDER BY a.appointment_date DESC, a.appointment_time DESC
                LIMIT 50");
            $st->execute([$pid]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['google_calendar_url'] = pb_google_calendar_url($r);
            }
            pa_ok($rows);
        }

        if ($action === 'my_prescriptions') {
            $st = $pdo->prepare("SELECT pr.*, CONCAT(u.first_name,' ',u.last_name) AS doctor_name,
                    CONCAT(su.first_name,' ',su.last_name) AS signed_by_name
                FROM pharmacy_prescriptions pr
                LEFT JOIN users u ON u.id = pr.doctor_id
                LEFT JOIN users su ON su.id = pr.signed_by
                WHERE pr.patient_id = ?
                ORDER BY pr.id DESC LIMIT 30");
            $st->execute([$pid]);
            $rxs = $st->fetchAll(PDO::FETCH_ASSOC);
            $itSt = $pdo->prepare("SELECT pi.*, COALESCE(i.name, 'Medication') AS medicine_name
                FROM pharmacy_prescription_items pi
                LEFT JOIN items i ON i.id = pi.item_id
                WHERE pi.prescription_id = ?");
            foreach ($rxs as &$rx) {
                $itSt->execute([$rx['id']]);
                $rx['items'] = $itSt->fetchAll(PDO::FETCH_ASSOC);
            }
            pa_ok($rxs);
        }

        if ($action === 'my_notifications') {
            $st = $pdo->prepare("SELECT * FROM portal_notifications WHERE patient_id = ? ORDER BY id DESC LIMIT 30");
            $st->execute([$pid]);
            pa_ok($st->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($action === 'get_preferences') {
            $st = $pdo->prepare("SELECT reminder_appointment, reminder_results, reminder_prescription, reminder_payments FROM patient_notification_preferences WHERE patient_id = ?");
            $st->execute([$pid]);
            $prefs = $st->fetch(PDO::FETCH_ASSOC);
            if (!$prefs) {
                $prefs = ['reminder_appointment' => 1, 'reminder_results' => 1, 'reminder_prescription' => 1, 'reminder_payments' => 1];
            }
            pa_ok($prefs);
        }

        if ($action === 'virtual_room') {
            $vcId = (int)($_GET['id'] ?? 0);
            $st = $pdo->prepare("SELECT vc.*, a.booking_ref, a.appointment_date, a.appointment_time, a.meeting_url, a.workflow_status,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name, d.name AS department_name
                FROM virtual_consultations vc
                JOIN appointments a ON a.id = vc.appointment_id
                LEFT JOIN users u ON u.id = vc.doctor_id
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE vc.id = ? AND vc.patient_id = ?");
            $st->execute([$vcId, $pid]);
            $vc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vc) pa_err('Virtual consultation not found.', 404);
            $ms = $pdo->prepare("SELECT * FROM virtual_consultation_messages WHERE virtual_consultation_id = ? ORDER BY id ASC");
            $ms->execute([$vcId]);
            $vc['messages'] = $ms->fetchAll(PDO::FETCH_ASSOC);
            pa_ok($vc);
        }

        pa_err('Unknown GET action', 404);
    }

    if ($method === 'POST') {
        if ($action === 'book') {
            $res = pb_create_booking($pdo, $input);
            $_SESSION['portal_patient_id'] = (int)$res['patient_id'];
            pa_ok($res, 'Booking created successfully', 201);
        }

        $pid = pa_require_patient();

        if ($action === 'cancel_appointment') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $reason = trim((string)($input['reason'] ?? 'Cancelled by patient via portal'));
            $st = $pdo->prepare("SELECT * FROM appointments WHERE id = ? AND patient_id = ?");
            $st->execute([$apptId, $pid]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) pa_err('Appointment not found', 404);
            if ($a['status'] !== 'scheduled') pa_err('Only upcoming scheduled appointments can be cancelled.', 409);

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE appointments SET status = 'cancelled', workflow_status = 'cancelled', cancel_reason = ? WHERE id = ?")
                ->execute([$reason, $apptId]);
            $pdo->prepare("UPDATE virtual_consultations SET status = 'cancelled' WHERE appointment_id = ?")->execute([$apptId]);
            ap_log($pdo, $apptId, 'cancelled', null, null, $reason, 0);
            $pdo->commit();

            pb_notify_staff($pdo, "Booking Cancelled ({$a['booking_ref']})", "Patient cancelled appointment on {$a['appointment_date']} at {$a['appointment_time']}. Reason: $reason", $pid, (int)$a['doctor_id']);
            pb_notify_patient($pdo, $pid, $apptId, "Appointment Cancelled ({$a['booking_ref']})", "Your appointment on {$a['appointment_date']} at {$a['appointment_time']} has been cancelled.");
            pa_ok(null, 'Appointment cancelled.');
        }

        if ($action === 'reschedule_appointment') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $newDate = trim((string)($input['appointment_date'] ?? ''));
            $newTime = substr(trim((string)($input['appointment_time'] ?? '')), 0, 5);
            $st = $pdo->prepare("SELECT * FROM appointments WHERE id = ? AND patient_id = ?");
            $st->execute([$apptId, $pid]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) pa_err('Appointment not found', 404);
            if ($a['status'] !== 'scheduled') pa_err('Only upcoming scheduled appointments can be rescheduled.', 409);

            $avail = pb_available_slots($pdo, (int)$a['doctor_id'], $newDate, (int)$a['duration_min']);
            if (!in_array($newTime, $avail['slots'], true)) {
                pa_err($avail['reason'] ?: 'Selected slot is not available.', 409);
            }

            $pdo->beginTransaction();
            $pdo->query("SELECT id FROM users WHERE id = " . (int)$a['doctor_id'] . " FOR UPDATE");
            ap_check_slot($pdo, (int)$a['doctor_id'], $pid, $newDate, $newTime, (int)$a['duration_min'], $apptId);
            $pdo->prepare("UPDATE appointments SET appointment_date = ?, appointment_time = ?, workflow_status = 'rescheduled', reminded_before = 0, reminded_day = 0, reminder_24h_sent = 0, reminder_2h_sent = 0 WHERE id = ?")
                ->execute([$newDate, $newTime, $apptId]);
            ap_log($pdo, $apptId, 'rescheduled', $a, ['appointment_date' => $newDate, 'appointment_time' => $newTime], 'Rescheduled by patient via portal', 0);
            $pdo->commit();

            pb_notify_staff($pdo, "Booking Rescheduled ({$a['booking_ref']})", "Patient rescheduled to $newDate at $newTime.", $pid, (int)$a['doctor_id']);
            pb_notify_patient($pdo, $pid, $apptId, "Appointment Rescheduled ({$a['booking_ref']})", "Your appointment has been moved to $newDate at $newTime.");
            pa_ok(null, 'Appointment rescheduled.');
        }

        if ($action === 'pay_virtual') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $methodPay = in_array($input['payment_method'] ?? '', ['mobile_money','bank_transfer','card','insurance'], true) ? $input['payment_method'] : 'mobile_money';
            $st = $pdo->prepare("SELECT * FROM appointments WHERE id = ? AND patient_id = ?");
            $st->execute([$apptId, $pid]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) pa_err('Appointment not found', 404);
            $ref = 'PAY-' . strtoupper(bin2hex(random_bytes(4)));
            $pdo->prepare("UPDATE appointments SET payment_status = 'paid', payment_method = ?, payment_ref = ? WHERE id = ?")
                ->execute([$methodPay, $ref, $apptId]);
            $pdo->prepare("UPDATE virtual_consultations SET payment_status = 'paid', payment_method = ?, payment_ref = ? WHERE appointment_id = ?")
                ->execute([$methodPay, $ref, $apptId]);
            pb_notify_patient($pdo, $pid, $apptId, "Payment Receipt ($ref)", "Payment of " . number_format((float)$a['consultation_fee']) . " RWF via $methodPay confirmed for {$a['booking_ref']}.");
            pa_ok(['payment_ref' => $ref], 'Payment recorded successfully.');
        }

        if ($action === 'send_chat') {
            $vcId = (int)($_POST['virtual_consultation_id'] ?? $input['virtual_consultation_id'] ?? 0);
            $msg = trim((string)($_POST['message'] ?? $input['message'] ?? ''));
            $st = $pdo->prepare("SELECT vc.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name
                FROM virtual_consultations vc JOIN patients p ON p.id = vc.patient_id
                WHERE vc.id = ? AND vc.patient_id = ?");
            $st->execute([$vcId, $pid]);
            $vc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vc) pa_err('Virtual consultation not found.', 404);

            $attPath = null; $attName = null; $attMime = null;
            if (!empty($_FILES['attachment']['name']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
                $allowed = ['image/jpeg','image/png','image/webp','application/pdf'];
                $mime = mime_content_type($_FILES['attachment']['tmp_name']);
                if (!in_array($mime, $allowed, true)) pa_err('Only JPG, PNG, WEBP, or PDF files are allowed.', 422);
                if ($_FILES['attachment']['size'] > 5 * 1024 * 1024) pa_err('File must be under 5 MB.', 422);
                $dir = __DIR__ . '/uploads/virtual_consultations';
                if (!is_dir($dir)) mkdir($dir, 0775, true);
                $ext = pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION);
                $safeName = 'vc_' . $vcId . '_' . bin2hex(random_bytes(6)) . '.' . preg_replace('/[^a-zA-Z0-9]/', '', $ext);
                move_uploaded_file($_FILES['attachment']['tmp_name'], "$dir/$safeName");
                $attPath = "uploads/virtual_consultations/$safeName";
                $attName = basename($_FILES['attachment']['name']);
                $attMime = $mime;
            }
            if ($msg === '' && !$attPath) pa_err('Enter a message or attach a file.', 422);

            $pdo->prepare("INSERT INTO virtual_consultation_messages (virtual_consultation_id, sender_type, sender_id, sender_name, message, attachment_path, attachment_name, attachment_mime)
                VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$vcId, 'patient', $pid, $vc['patient_name'], $msg ?: null, $attPath, $attName, $attMime]);
            pa_ok(['id' => (int)$pdo->lastInsertId()], 'Message sent');
        }

        if ($action === 'share_prescription') {
            $rxId = (int)($input['prescription_id'] ?? 0);
            $pharmacy = trim((string)($input['pharmacy_name'] ?? ''));
            if ($pharmacy === '') pa_err('Enter the pharmacy name.', 422);
            $st = $pdo->prepare("SELECT id, prescription_no FROM pharmacy_prescriptions WHERE id = ? AND patient_id = ?");
            $st->execute([$rxId, $pid]);
            $rx = $st->fetch(PDO::FETCH_ASSOC);
            if (!$rx) pa_err('Prescription not found.', 404);
            $pdo->prepare("UPDATE pharmacy_prescriptions SET shared_with_pharmacy = ?, shared_at = NOW() WHERE id = ?")
                ->execute([$pharmacy, $rxId]);
            pb_notify_patient($pdo, $pid, null, "E-Prescription Shared ({$rx['prescription_no']})", "Your prescription {$rx['prescription_no']} was shared with $pharmacy.");
            pa_ok(null, "Prescription shared with $pharmacy.");
        }

        if ($action === 'save_preferences') {
            $app = !empty($input['reminder_appointment']) ? 1 : 0;
            $res = !empty($input['reminder_results']) ? 1 : 0;
            $rx  = !empty($input['reminder_prescription']) ? 1 : 0;
            $pay = !empty($input['reminder_payments']) ? 1 : 0;
            $pdo->prepare("INSERT INTO patient_notification_preferences (patient_id, reminder_appointment, reminder_results, reminder_prescription, reminder_payments)
                VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                reminder_appointment = VALUES(reminder_appointment),
                reminder_results = VALUES(reminder_results),
                reminder_prescription = VALUES(reminder_prescription),
                reminder_payments = VALUES(reminder_payments)")
                ->execute([$pid, $app, $res, $rx, $pay]);
            pa_ok(null, 'Notification preferences updated.');
        }

        pa_err('Unknown POST action', 404);
    }

    pa_err('Method not allowed', 405);
} catch (RuntimeException $e) {
    $c = (int)$e->getCode();
    pa_err($e->getMessage(), ($c >= 400 && $c < 600) ? $c : 400);
} catch (Throwable $e) {
    pa_err('Server error: ' . $e->getMessage(), 500);
}

<?php
// handlers/appointments/portal_staff.php — Staff management for Online Bookings, Reminders, Virtual Consultations & E-Prescriptions
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/portal_booking.php';
require_once __DIR__ . '/../../includes/allergy_check.php';

portal_ensure_schema($pdo);

function ps_json($d, int $s = 200): void { http_response_code($s); echo json_encode($d); exit; }
function ps_ok($d = null, string $m = 'Success', int $s = 200): void { ps_json(['success' => true, 'message' => $m, 'data' => $d], $s); }
function ps_err(string $m, int $s = 400): void { ps_json(['success' => false, 'message' => $m], $s); }

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
$uid = (int)($_SESSION['user_id'] ?? 0);
$me = ap_me($pdo);

try {
    if ($method === 'GET') {
        if ($action === 'online_bookings') {
            $w = ["(a.source IN ('portal','website') OR a.mode = 'virtual' OR a.booking_ref IS NOT NULL)"];
            $p = [];
            if (!empty($_GET['status'])) { $w[] = 'a.workflow_status = ?'; $p[] = $_GET['status']; }
            if (!empty($_GET['mode']))   { $w[] = 'a.mode = ?'; $p[] = $_GET['mode']; }
            if (!empty($_GET['date']))   { $w[] = 'a.appointment_date = ?'; $p[] = $_GET['date']; }
            if (!empty($_GET['doctor_id'])) { $w[] = 'a.doctor_id = ?'; $p[] = (int)$_GET['doctor_id']; }
            if ($q = trim((string)($_GET['search'] ?? ''))) {
                $w[] = "(a.booking_ref LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? OR p.phone LIKE ? OR p.patient_no LIKE ?)";
                array_push($p, "%$q%", "%$q%", "%$q%", "%$q%");
            }
            $ws = 'WHERE ' . implode(' AND ', $w);
            $rows = $pdo->prepare("SELECT a.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no, p.phone, p.email,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name, d.name AS department_name,
                    ic.name AS insurance_name, vc.id AS virtual_consultation_id
                FROM appointments a
                JOIN patients p ON p.id = a.patient_id
                LEFT JOIN users u ON u.id = a.doctor_id
                LEFT JOIN departments d ON d.id = a.department_id
                LEFT JOIN insurance_companies ic ON ic.id = a.insurance_company_id
                LEFT JOIN virtual_consultations vc ON vc.appointment_id = a.id
                $ws
                ORDER BY a.appointment_date DESC, a.appointment_time DESC LIMIT 300");
            $rows->execute($p);
            $list = $rows->fetchAll(PDO::FETCH_ASSOC);

            $stats = $pdo->query("SELECT
                COUNT(*) AS total,
                SUM(appointment_date = CURDATE()) AS today,
                SUM(workflow_status IN ('requested','pending_confirmation')) AS pending,
                SUM(appointment_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY) AS this_week,
                SUM(workflow_status = 'confirmed') AS confirmed,
                SUM(workflow_status = 'cancelled') AS cancelled,
                SUM(workflow_status = 'no_show') AS no_show,
                SUM(workflow_status = 'completed') AS completed
                FROM appointments
                WHERE (source IN ('portal','website') OR mode = 'virtual' OR booking_ref IS NOT NULL)")->fetch(PDO::FETCH_ASSOC);

            ps_ok(['rows' => $list, 'stats' => $stats]);
        }

        if ($action === 'reminders_queue') {
            // Auto-check and dispatch any reminders currently due (doctor 24h/10h/5h and patient 24h/2h)
            $dispatchStats = pb_dispatch_all_reminders($pdo);

            $upcoming = $pdo->query("SELECT a.id, a.booking_ref, a.appointment_date, a.appointment_time, a.mode, a.workflow_status, a.visit_id,
                    a.reminder_24h_sent, a.reminder_2h_sent,
                    a.reminder_doc_24h_sent, a.reminder_doc_10h_sent, a.reminder_doc_5h_sent,
                    TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(a.appointment_date, ' ', IFNULL(NULLIF(a.appointment_time,''), '09:00:00'))) AS diff_minutes,
                    CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.phone, p.email,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name, u.email AS doctor_email
                FROM appointments a
                JOIN patients p ON p.id = a.patient_id
                LEFT JOIN users u ON u.id = a.doctor_id
                WHERE a.status IN ('scheduled','confirmed') AND a.appointment_date >= CURDATE()
                ORDER BY a.appointment_date ASC, a.appointment_time ASC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);

            $logs = $pdo->query("SELECT pn.*,
                    CONCAT(p.first_name,' ',p.last_name) AS patient_name,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name
                FROM portal_notifications pn
                LEFT JOIN patients p ON p.id = pn.patient_id
                LEFT JOIN users u ON u.id = pn.user_id
                ORDER BY pn.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);

            ps_ok(['upcoming' => $upcoming, 'logs' => $logs, 'dispatched' => $dispatchStats]);
        }

        if ($action === 'virtual_list') {
            $w = []; $p = [];
            if ($me['scoped']) { $w[] = 'vc.doctor_id = ?'; $p[] = $uid; }
            $ws = $w ? ('WHERE ' . implode(' AND ', $w)) : '';
            $st = $pdo->prepare("SELECT vc.*, a.booking_ref, a.appointment_date, a.appointment_time, a.meeting_url, a.workflow_status,
                    CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.patient_no, p.phone,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name, d.name AS department_name
                FROM virtual_consultations vc
                JOIN appointments a ON a.id = vc.appointment_id
                JOIN patients p ON p.id = vc.patient_id
                LEFT JOIN users u ON u.id = vc.doctor_id
                LEFT JOIN departments d ON d.id = u.department_id
                $ws
                ORDER BY a.appointment_date DESC, a.appointment_time DESC LIMIT 200");
            $st->execute($p);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            $stats = $pdo->query("SELECT
                COUNT(*) AS total,
                SUM(DATE(created_at) = CURDATE()) AS today,
                SUM(status = 'waiting') AS waiting,
                SUM(status = 'completed') AS completed
                FROM virtual_consultations")->fetch(PDO::FETCH_ASSOC);

            ps_ok(['rows' => $rows, 'stats' => $stats]);
        }

        if ($action === 'virtual_room') {
            $vcId = (int)($_GET['id'] ?? 0);
            $st = $pdo->prepare("SELECT vc.*, a.booking_ref, a.appointment_date, a.appointment_time, a.meeting_url, a.workflow_status,
                    p.id AS pid, p.patient_no, p.first_name, p.last_name, p.phone, p.email, p.gender, p.date_of_birth, p.allergies, p.blood_group,
                    CONCAT(u.first_name,' ',u.last_name) AS doctor_name
                FROM virtual_consultations vc
                JOIN appointments a ON a.id = vc.appointment_id
                JOIN patients p ON p.id = vc.patient_id
                LEFT JOIN users u ON u.id = vc.doctor_id
                WHERE vc.id = ?");
            $st->execute([$vcId]);
            $vc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vc) ps_err('Virtual consultation not found', 404);

            // Auto-ensure linked visit record
            if (empty($vc['visit_id'])) {
                $yr = date('Ymd');
                $vMax = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM visits")->fetchColumn()) + 1;
                $vNo = sprintf('VIS-%s-%04d', $yr, $vMax % 10000);
                $deptId = (int)($vc['department_id'] ?: 85);
                $pdo->prepare("INSERT INTO visits 
                    (visit_no, patient_id, visit_date, visit_time, payment_type, department_id, doctor_id, chief_complaint, visit_type, status, consultation_status, opened_by, created_at)
                    VALUES (?,?,?,?,'self_pay',?,?,?,'outpatient','open','in_consultation',?,NOW())")
                    ->execute([$vNo, $vc['patient_id'], $vc['appointment_date'], $vc['appointment_time'], $deptId, $vc['doctor_id'], $vc['chief_complaint'] ?: 'Virtual consultation', $uid ?: 1]);
                $vid = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE virtual_consultations SET visit_id = ? WHERE id = ?")->execute([$vid, $vcId]);
                $pdo->prepare("UPDATE appointments SET visit_id = ? WHERE id = ?")->execute([$vid, $vc['appointment_id']]);
                $vc['visit_id'] = $vid;
            }

            $pid = (int)$vc['patient_id'];
            $visits = $pdo->prepare("SELECT id, visit_no, visit_date, chief_complaint, status FROM visits WHERE patient_id = ? ORDER BY visit_date DESC LIMIT 5");
            $visits->execute([$pid]);

            $prevConsults = $pdo->prepare("SELECT id, diagnosis, treatment_plan, created_at FROM consultations WHERE patient_id = ? ORDER BY id DESC LIMIT 5");
            $prevConsults->execute([$pid]);

            $prevRx = $pdo->prepare("SELECT id, prescription_no, prescription_date, status, diagnosis FROM pharmacy_prescriptions WHERE patient_id = ? ORDER BY id DESC LIMIT 5");
            $prevRx->execute([$pid]);

            $msgs = $pdo->prepare("SELECT * FROM virtual_consultation_messages WHERE virtual_consultation_id = ? ORDER BY id ASC");
            $msgs->execute([$vcId]);

            ps_ok([
                'consultation' => $vc,
                'visits' => $visits->fetchAll(PDO::FETCH_ASSOC),
                'previous_consultations' => $prevConsults->fetchAll(PDO::FETCH_ASSOC),
                'previous_prescriptions' => $prevRx->fetchAll(PDO::FETCH_ASSOC),
                'messages' => $msgs->fetchAll(PDO::FETCH_ASSOC),
            ]);
        }

        if ($action === 'medicines') {
            $q = trim((string)($_GET['q'] ?? ''));
            $st = $pdo->prepare("SELECT i.id, i.name, i.generic_name, i.selling_price,
                    COALESCE((SELECT SUM(sb.quantity_remaining) FROM stock_batches sb WHERE sb.item_id = i.id AND sb.quantity_remaining > 0), 0) AS stock_qty
                FROM items i
                WHERE i.is_active = 1 AND (i.is_medication = 1 OR i.name LIKE ?)
                ORDER BY i.name ASC LIMIT 100");
            $st->execute(["%$q%"]);
            ps_ok($st->fetchAll(PDO::FETCH_ASSOC));
        }

        // Doctor's own upcoming schedule: virtual + physical appointments
        if ($action === 'doctor_schedule') {
            $docId = (int)($_GET['doctor_id'] ?? 0) ?: $uid;
            $days  = max(1, min(90, (int)($_GET['days'] ?? 14)));

            $upcoming = $pdo->prepare("
                SELECT a.id, a.booking_ref, a.appointment_date, a.appointment_time, a.mode,
                       a.workflow_status, a.status, a.reason, a.visit_id, a.doctor_id,
                       a.payment_status AS appt_payment_status,
                       TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(a.appointment_date,' ',IFNULL(NULLIF(a.appointment_time,''),'09:00:00'))) AS diff_minutes,
                       CONCAT(p.first_name,' ',p.last_name) AS patient_name,
                       p.patient_no, p.phone, p.gender,
                       TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) AS patient_age,
                       ic.name AS insurance_name,
                       vc.id AS vc_id, vc.channel AS vc_channel, vc.status AS vc_status,
                       d.name AS department_name
                FROM appointments a
                JOIN patients p ON p.id = a.patient_id
                LEFT JOIN virtual_consultations vc ON vc.appointment_id = a.id
                LEFT JOIN insurance_companies ic ON ic.id = a.insurance_company_id
                LEFT JOIN departments d ON d.id = a.department_id
                WHERE a.doctor_id = ?
                  AND a.appointment_date BETWEEN CURDATE() AND CURDATE() + INTERVAL ? DAY
                  AND a.workflow_status NOT IN ('cancelled','completed','no_show')
                ORDER BY a.appointment_date ASC, a.appointment_time ASC
                LIMIT 100
            ");
            $upcoming->execute([$docId, $days]);
            $schedule = $upcoming->fetchAll(PDO::FETCH_ASSOC);

            $past = $pdo->prepare("
                SELECT a.id, a.booking_ref, a.appointment_date, a.appointment_time, a.mode,
                       a.workflow_status, a.status, a.reason, a.visit_id, a.cancel_reason,
                       CONCAT(p.first_name,' ',p.last_name) AS patient_name,
                       p.patient_no, p.phone,
                       vc.id AS vc_id, vc.channel AS vc_channel
                FROM appointments a
                JOIN patients p ON p.id = a.patient_id
                LEFT JOIN virtual_consultations vc ON vc.appointment_id = a.id
                WHERE a.doctor_id = ?
                  AND a.appointment_date >= CURDATE() - INTERVAL 7 DAY
                  AND (a.appointment_date < CURDATE() OR a.workflow_status IN ('cancelled','completed','no_show'))
                ORDER BY a.appointment_date DESC, a.appointment_time DESC
                LIMIT 30
            ");
            $past->execute([$docId]);
            $pastRows = $past->fetchAll(PDO::FETCH_ASSOC);

            // Today's stats for this doctor
            $todayStats = [
                'total'   => (int)$pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND appointment_date = CURDATE()")->execute([$docId]) ? (int)$pdo->query("SELECT FOUND_ROWS()")->fetchColumn() : 0,
                'virtual' => (int)$pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND appointment_date = CURDATE() AND mode = 'virtual'")->execute([$docId]) ? 0 : 0,
            ];
            // Simpler direct counts
            $cnt = $pdo->prepare("SELECT
                SUM(1) AS total,
                SUM(IF(mode='virtual',1,0)) AS virtual_count,
                SUM(IF(mode='in_person',1,0)) AS physical_count,
                SUM(IF(workflow_status IN ('completed'),1,0)) AS completed_count,
                SUM(IF(workflow_status IN ('cancelled','no_show'),1,0)) AS cancelled_count
                FROM appointments WHERE doctor_id = ? AND appointment_date = CURDATE()");
            $cnt->execute([$docId]);
            $todayStats = $cnt->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'virtual_count'=>0,'physical_count'=>0,'completed_count'=>0,'cancelled_count'=>0];

            ps_ok(['schedule' => $schedule, 'past' => $pastRows, 'today_stats' => $todayStats]);
        }

        ps_err('Unknown GET action', 404);
    }

    if ($method === 'POST') {
        // Doctor cancels one of their own appointments
        if ($action === 'cancel_appointment') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $reason = trim((string)($input['reason'] ?? ''));
            if (!$apptId) ps_err('appointment_id required', 422);
            if ($reason === '') ps_err('Please provide a cancellation reason', 422);

            $st = $pdo->prepare("SELECT a.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name, p.email AS patient_email, p.phone AS patient_phone FROM appointments a JOIN patients p ON p.id = a.patient_id WHERE a.id = ?");
            $st->execute([$apptId]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) ps_err('Appointment not found', 404);

            // Doctor can only cancel their own appointments (or admin can cancel any)
            $isDocOwner = (int)$a['doctor_id'] === $uid;
            $isAdmin = !($me['scoped'] ?? true);
            if (!$isDocOwner && !$isAdmin) ps_err('You can only cancel your own appointments', 403);

            // Cannot cancel already-cancelled or completed appointments
            if (in_array((string)($a['workflow_status'] ?? ''), ['cancelled','completed','no_show'], true)) {
                ps_err("This appointment is already {$a['workflow_status']}", 409);
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE appointments SET status = 'cancelled', workflow_status = 'cancelled', cancel_reason = ? WHERE id = ?")->execute([$reason, $apptId]);
            $pdo->prepare("UPDATE virtual_consultations SET status = 'cancelled' WHERE appointment_id = ?")->execute([$apptId]);
            ap_log($pdo, $apptId, 'cancelled', null, null, "Doctor cancelled: $reason", $uid);
            $pdo->commit();

            // Notify patient
            $ref = (string)($a['booking_ref'] ?? ('#' . $apptId));
            $docSt = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) AS name FROM users WHERE id = ?");
            $docSt->execute([$uid]);
            $docName = 'Dr. ' . (string)($docSt->fetchColumn() ?: 'Your Doctor');
            $patientId = (int)$a['patient_id'];
            pb_notify_patient($pdo, $patientId, $apptId,
                "Appointment Cancelled ({$ref})",
                "Dear {$a['patient_name']}, your appointment scheduled on {$a['appointment_date']} at " . substr((string)$a['appointment_time'],0,5) . " with $docName has been cancelled. Reason: $reason. Please contact the clinic to reschedule.",
                'email'
            );

            // In-app doctor notification log
            try {
                $pdo->prepare("INSERT INTO notifications (type, title, message, patient_id, target_user_id) VALUES ('appointment',?,?,?,?)")
                    ->execute(["Appointment Cancelled ($ref)", "You cancelled appointment with {$a['patient_name']} on {$a['appointment_date']}. Reason: $reason", $patientId, $uid]);
            } catch (Throwable $e) {}

            ps_ok(['appointment_id' => $apptId], "Appointment cancelled and patient notified.");
        }

        // Doctor reschedules one of their own appointments
        if ($action === 'reschedule_appointment') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $newDate = trim((string)($input['appointment_date'] ?? ''));
            $newTime = trim((string)($input['appointment_time'] ?? ''));
            $reason  = trim((string)($input['reason'] ?? 'Rescheduled by doctor'));
            if (!$apptId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate) || !preg_match('/^\d{2}:\d{2}/', $newTime)) {
                ps_err('Valid appointment_id, appointment_date (YYYY-MM-DD), and appointment_time (HH:MM) required', 422);
            }
            if (strlen($newTime) === 5) $newTime .= ':00';

            $st = $pdo->prepare("SELECT a.*, CONCAT(p.first_name,' ',p.last_name) AS patient_name FROM appointments a JOIN patients p ON p.id = a.patient_id WHERE a.id = ?");
            $st->execute([$apptId]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) ps_err('Appointment not found', 404);

            $isDocOwner = (int)$a['doctor_id'] === $uid;
            $isAdmin = !($me['scoped'] ?? true);
            if (!$isDocOwner && !$isAdmin) ps_err('You can only reschedule your own appointments', 403);
            if (in_array((string)($a['workflow_status'] ?? ''), ['cancelled','completed','no_show'], true)) {
                ps_err("Cannot reschedule an appointment that is {$a['workflow_status']}", 409);
            }

            $oldDT = "{$a['appointment_date']} " . substr((string)$a['appointment_time'], 0, 5);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE appointments SET appointment_date = ?, appointment_time = ?, status = 'scheduled', workflow_status = 'rescheduled', reminder_24h_sent = 0, reminder_2h_sent = 0, reminder_doc_24h_sent = 0, reminder_doc_10h_sent = 0, reminder_doc_5h_sent = 0 WHERE id = ?")
                ->execute([$newDate, $newTime, $apptId]);
            ap_log($pdo, $apptId, 'rescheduled', $oldDT, "$newDate " . substr($newTime, 0, 5), $reason, $uid);
            $pdo->commit();

            $ref = (string)($a['booking_ref'] ?? ('#' . $apptId));
            pb_notify_patient($pdo, (int)$a['patient_id'], $apptId,
                "Appointment Rescheduled ({$ref})",
                "Dear {$a['patient_name']}, your appointment has been rescheduled from $oldDT to $newDate at " . substr($newTime, 0, 5) . ". Note: $reason",
                'email'
            );
            ps_ok(['appointment_id' => $apptId], "Appointment rescheduled to $newDate " . substr($newTime, 0, 5) . " and patient notified.");
        }
        if ($action === 'set_status') {
            $apptId = (int)($input['appointment_id'] ?? 0);
            $wf = (string)($input['workflow_status'] ?? '');
            $notes = trim((string)($input['notes'] ?? ''));
            $valid = ['requested','pending_confirmation','confirmed','rescheduled','cancelled','checked_in','completed','no_show'];
            if (!in_array($wf, $valid, true)) ps_err('Invalid workflow status', 422);

            $st = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
            $st->execute([$apptId]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) ps_err('Appointment not found', 404);

            $status = pb_sync_status($wf);
            $pdo->beginTransaction();
            $visitId = $a['visit_id'];
            if ($wf === 'checked_in' && !$visitId) {
                $yr = date('Y');
                $vMax = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM visits")->fetchColumn()) + 1;
                $vNo = sprintf('VIS-%s-%05d', $yr, $vMax);
                $payType = !empty($a['insurance_company_id']) ? 'insurance' : 'self_pay';
                $pdo->prepare("INSERT INTO visits (visit_no, patient_id, visit_date, visit_time, payment_type, department_id, doctor_id, chief_complaint, visit_type, status, opened_by)
                    VALUES (?,?,CURDATE(),CURTIME(),?,?,?,?,'outpatient','open',?)")
                    ->execute([$vNo, $a['patient_id'], $payType, $a['department_id'], $a['doctor_id'], $a['reason'], $uid ?: null]);
                $visitId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("UPDATE appointments SET status = ?, workflow_status = ?, visit_id = ?, arrived_at = IF(?='checked_in', NOW(), arrived_at), arrived_by = IF(?='checked_in', ?, arrived_by), cancel_reason = IF(?='cancelled', ?, cancel_reason) WHERE id = ?")
                ->execute([$status, $wf, $visitId, $wf, $wf, $uid ?: null, $wf, $notes ?: 'Cancelled by staff', $apptId]);

            if ($wf === 'cancelled') {
                $pdo->prepare("UPDATE virtual_consultations SET status = 'cancelled' WHERE appointment_id = ?")->execute([$apptId]);
            } elseif ($wf === 'completed') {
                $pdo->prepare("UPDATE virtual_consultations SET status = 'completed', ended_at = COALESCE(ended_at, NOW()) WHERE appointment_id = ?")->execute([$apptId]);
            } elseif ($wf === 'no_show') {
                $pdo->prepare("UPDATE virtual_consultations SET status = 'missed' WHERE appointment_id = ?")->execute([$apptId]);
            }
            ap_log($pdo, $apptId, $wf, null, null, $notes ?: "Status changed to $wf", $uid);
            $pdo->commit();

            $label = ucwords(str_replace('_', ' ', $wf));
            pb_notify_patient($pdo, (int)$a['patient_id'], $apptId, "Appointment $label ({$a['booking_ref']})", "Your appointment on {$a['appointment_date']} at {$a['appointment_time']} is now: $label.");
            ps_ok(['visit_id' => $visitId], "Appointment marked as $label");
        }

        if ($action === 'send_reminders') {
            $res = pb_dispatch_all_reminders($pdo);
            $msg = "Dispatched {$res['total']} reminder(s): Doctor Email Alerts ({$res['doctor_24h']} 1-day, {$res['doctor_10h']} 10h, {$res['doctor_5h']} 5h) & Patient Alerts ({$res['patient_24h']} 24h, {$res['patient_2h']} 2h).";
            ps_ok($res, $msg);
        }

        if ($action === 'virtual_save_clinical') {
            $vcId = (int)($input['virtual_consultation_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM virtual_consultations WHERE id = ?");
            $st->execute([$vcId]);
            $vc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vc) ps_err('Virtual consultation not found', 404);

            // Auto-ensure linked visit record
            if (empty($vc['visit_id'])) {
                $yr = date('Ymd');
                $vMax = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM visits")->fetchColumn()) + 1;
                $vNo = sprintf('VIS-%s-%04d', $yr, $vMax % 10000);
                $deptId = (int)($vc['department_id'] ?: 85);
                $pdo->prepare("INSERT INTO visits 
                    (visit_no, patient_id, visit_date, visit_time, payment_type, department_id, doctor_id, chief_complaint, visit_type, status, consultation_status, opened_by, created_at)
                    VALUES (?,?,?,?,'self_pay',?,?,?,'outpatient','open','in_consultation',?,NOW())")
                    ->execute([$vNo, $vc['patient_id'], $vc['appointment_date'], $vc['appointment_time'], $deptId, $vc['doctor_id'], $vc['chief_complaint'] ?: 'Virtual consultation', $uid ?: 1]);
                $vid = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE virtual_consultations SET visit_id = ? WHERE id = ?")->execute([$vid, $vcId]);
                $pdo->prepare("UPDATE appointments SET visit_id = ? WHERE id = ?")->execute([$vid, $vc['appointment_id']]);
                $vc['visit_id'] = $vid;
            }

            $newStatus = in_array($input['status'] ?? '', ['waiting','in_progress','completed'], true) ? $input['status'] : 'in_progress';
            $rec = in_array($input['recommendation'] ?? '', ['none','lab','imaging','in_person','emergency','referral'], true) ? $input['recommendation'] : 'none';
            $fuDate = !empty($input['follow_up_date']) ? $input['follow_up_date'] : null;

            $pdo->prepare("UPDATE virtual_consultations
                SET status = ?, chief_complaint = ?, clinical_notes = ?, assessment = ?, diagnosis = ?, icd_code = ?,
                    treatment_plan = ?, follow_up_instructions = ?, recommendation = ?, follow_up_date = ?,
                    started_at = COALESCE(started_at, NOW()), ended_at = IF(?='completed', NOW(), ended_at)
                WHERE id = ?")
                ->execute([
                    $newStatus,
                    trim((string)($input['chief_complaint'] ?? $vc['chief_complaint'])),
                    trim((string)($input['clinical_notes'] ?? '')),
                    trim((string)($input['assessment'] ?? '')),
                    trim((string)($input['diagnosis'] ?? '')),
                    trim((string)($input['icd_code'] ?? '')),
                    trim((string)($input['treatment_plan'] ?? '')),
                    trim((string)($input['follow_up_instructions'] ?? '')),
                    $rec,
                    $fuDate,
                    $newStatus,
                    $vcId
                ]);

            // Sync to electronic medical record (consultations table)
            if (!empty($vc['visit_id'])) {
                $vid = (int)$vc['visit_id'];
                $deptId = (int)($vc['department_id'] ?: 85);
                $docId = (int)($uid ?: $vc['doctor_id']);
                $docName = $uName ?: ($vc['doctor_name'] ?? '');
                
                $chkC = $pdo->prepare("SELECT id FROM consultations WHERE visit_id = ? ORDER BY id DESC LIMIT 1");
                $chkC->execute([$vid]);
                $cId = (int)$chkC->fetchColumn();
                $cDiag = trim((string)($input['diagnosis'] ?? ''));
                $cNotes = trim((string)($input['clinical_notes'] ?? ''));
                $cPlan = trim((string)($input['treatment_plan'] ?? ''));
                $cCc = trim((string)($input['chief_complaint'] ?? $vc['chief_complaint']));
                $cHist = trim((string)($input['history'] ?? ''));
                $cExam = trim((string)($input['examination'] ?? ''));
                $cDiff = trim((string)($input['differential_diagnosis'] ?? ''));
                $cIcd = trim((string)($input['icd_code'] ?? ''));
                
                if ($cId) {
                    $pdo->prepare("UPDATE consultations SET 
                        chief_complaint = ?, history = COALESCE(NULLIF(?,''), history), examination = COALESCE(NULLIF(?,''), examination),
                        differential_diagnosis = COALESCE(NULLIF(?,''), differential_diagnosis), diagnosis = ?, icd_code = ?,
                        treatment_plan = ?, notes = ?, outcome = ?, follow_up_date = ?, status = ? WHERE id = ?")
                        ->execute([$cCc, $cHist, $cExam, $cDiff, $cDiag, $cIcd, $cPlan, $cNotes, $rec, $fuDate, $newStatus === 'completed' ? 'completed' : 'draft', $cId]);
                } else {
                    $pdo->prepare("INSERT INTO consultations 
                        (visit_id, patient_id, department_id, doctor_id, doctor_name, chief_complaint, history, examination, differential_diagnosis, diagnosis, icd_code, treatment_plan, notes, outcome, follow_up_date, status, created_by, created_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'draft',?,NOW())")
                        ->execute([$vid, $vc['patient_id'], $deptId, $docId, $docName, $cCc, $cHist, $cExam, $cDiff, $cDiag, $cIcd, $cPlan, $cNotes, $rec, $fuDate, $uid ?: 1]);
                }
            }

            if ($newStatus === 'completed') {
                $pdo->prepare("UPDATE appointments SET status = 'arrived', workflow_status = 'completed' WHERE id = ?")->execute([$vc['appointment_id']]);
                if (!empty($vc['visit_id'])) {
                    $pdo->prepare("UPDATE visits SET status = 'completed', consultation_status = 'done', closed_at = NOW(), consultation_completed_at = NOW() WHERE id = ?")->execute([$vc['visit_id']]);
                }
                pb_notify_patient($pdo, (int)$vc['patient_id'], (int)$vc['appointment_id'], "Virtual Consultation Completed", "Your doctor has completed your virtual consultation and saved your treatment instructions in your portal.");
            }
            ps_ok(null, 'Consultation clinical record saved in patient electronic medical record.');
        }

        if ($action === 'virtual_chat') {
            $vcId = (int)($input['virtual_consultation_id'] ?? 0);
            $msg = trim((string)($input['message'] ?? ''));
            if (!$vcId || $msg === '') ps_err('Message is required', 422);
            $uSt = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM users WHERE id = ?");
            $uSt->execute([$uid]);
            $name = 'Dr. ' . ($uSt->fetchColumn() ?: 'Clinician');
            $pdo->prepare("INSERT INTO virtual_consultation_messages (virtual_consultation_id, sender_type, sender_id, sender_name, message)
                VALUES (?,?,?,?,?)")->execute([$vcId, 'doctor', $uid, $name, $msg]);
            ps_ok(null, 'Sent');
        }

        if ($action === 'virtual_prescribe') {
            $vcId = (int)($input['virtual_consultation_id'] ?? 0);
            $items = $input['items'] ?? [];
            $diagnosis = trim((string)($input['diagnosis'] ?? ''));
            $notes = trim((string)($input['notes'] ?? ''));
            $override = trim((string)($input['allergy_override_reason'] ?? ''));
            if (!$vcId || !is_array($items) || !count($items)) ps_err('Select at least one medication.', 422);

            $vcSt = $pdo->prepare("SELECT * FROM virtual_consultations WHERE id = ?");
            $vcSt->execute([$vcId]);
            $vc = $vcSt->fetch(PDO::FETCH_ASSOC);
            if (!$vc) ps_err('Virtual consultation not found', 404);

            $itemIds = array_filter(array_map(fn($x) => (int)($x['item_id'] ?? 0), $items));
            $drugNames = allergy_drug_names($pdo, $itemIds);
            allergy_gate($pdo, (int)$vc['patient_id'], $drugNames, $override, "Virtual Consultation #$vcId");

            $pdo->beginTransaction();
            $yr = date('Y');
            $maxRx = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM pharmacy_prescriptions")->fetchColumn()) + 1;
            $rxNo = sprintf('RX-%s-%05d', $yr, $maxRx);
            $qrToken = bin2hex(random_bytes(16));

            $pdo->prepare("INSERT INTO pharmacy_prescriptions
                (prescription_no, qr_token, patient_id, visit_id, doctor_id, prescription_date, diagnosis, notes, status, destination, created_by, signed_by, signed_at)
                VALUES (?,?,?,?,?,CURDATE(),?,?,'active','hospital',?,?,NOW())")
                ->execute([$rxNo, $qrToken, $vc['patient_id'], $vc['visit_id'], $uid ?: $vc['doctor_id'], $diagnosis ?: $vc['diagnosis'], $notes, $uid, $uid]);
            $rxId = (int)$pdo->lastInsertId();

            $itIns = $pdo->prepare("INSERT INTO pharmacy_prescription_items
                (prescription_id, item_id, dosage, frequency, duration, quantity, unit, route, instructions, status)
                VALUES (?,?,?,?,?,?,?,?,?,'pending')");
            foreach ($items as $it) {
                $itIns->execute([
                    $rxId,
                    (int)$it['item_id'],
                    trim((string)($it['dosage'] ?? '1 tab')),
                    trim((string)($it['frequency'] ?? 'Twice daily')),
                    trim((string)($it['duration'] ?? '5 days')),
                    (float)($it['quantity'] ?? 10),
                    trim((string)($it['unit'] ?? 'tablet(s)')),
                    trim((string)($it['route'] ?? 'oral')),
                    trim((string)($it['instructions'] ?? '')) ?: null,
                ]);
            }
            $pdo->commit();

            pb_notify_patient($pdo, (int)$vc['patient_id'], (int)$vc['appointment_id'], "New E-Prescription Issued ($rxNo)", "Dr. issued electronic prescription $rxNo. You can view the QR code and share it with an authorized pharmacy in your Patient Portal.");
            ps_ok(['id' => $rxId, 'prescription_no' => $rxNo, 'qr_token' => $qrToken], "E-Prescription $rxNo signed and issued.", 201);
        }

        ps_err('Unknown POST action', 404);
    }
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $c = (int)$e->getCode();
    ps_err($e->getMessage(), ($c >= 400 && $c < 600) ? $c : 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    ps_err('Server error: ' . $e->getMessage(), 500);
}

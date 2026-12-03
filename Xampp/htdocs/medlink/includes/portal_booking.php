<?php
// includes/portal_booking.php — Core business logic for Module 5 (Online Booking) & Module 6 (Virtual Consultation)

require_once __DIR__ . '/portal_schema.php';
require_once __DIR__ . '/appointments.php';
if (is_file(__DIR__ . '/emailjs.php')) require_once __DIR__ . '/emailjs.php';

function pb_sync_status(string $wf): string {
    if (in_array($wf, ['requested', 'pending_confirmation', 'confirmed', 'rescheduled'], true)) return 'scheduled';
    if (in_array($wf, ['checked_in', 'completed'], true)) return 'arrived';
    if ($wf === 'cancelled') return 'cancelled';
    if ($wf === 'no_show')   return 'missed';
    return 'scheduled';
}

function pb_departments(PDO $pdo): array {
    return $pdo->query("SELECT DISTINCT d.id, d.name
        FROM departments d
        LEFT JOIN users u ON u.department_id = d.id AND u.is_active = 1 AND (u.role = 'doctor' OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = 'doctor'))
        WHERE (d.is_active = 1 OR u.id IS NOT NULL)
          AND LOWER(d.name) NOT IN (
            'administration', 'ambulance', 'billing&recovery', 'billing & cashier', 
            'cleaning', 'housekeeping', 'laundry', 'maintenance', 'procurement', 
            'central store', 'security', 'reception&registration', 'human resources', 
            'finance & accounts', 'information technology', 'biomedical engineering', 
            'legal affairs', 'executive office', 'mortuary', 'quality assurance', 
            'central sterile services department', 'medical education & training', 
            'medical records', 'research department', 'social work', 'infection prevention & control',
            'hospitalisation (ipd)', 'observation', 'nursing'
          )
          AND LOWER(d.name) NOT LIKE '%admin%'
          AND LOWER(d.name) NOT LIKE '%billing%'
          AND LOWER(d.name) NOT LIKE '%cleaning%'
          AND LOWER(d.name) NOT LIKE '%ambulance%'
          AND LOWER(d.name) NOT LIKE '%reception%'
          AND LOWER(d.name) NOT LIKE '%finance%'
          AND LOWER(d.name) NOT LIKE '%procurement%'
          AND LOWER(d.name) NOT LIKE '%store%'
          AND LOWER(d.name) NOT LIKE '%security%'
          AND LOWER(d.name) NOT LIKE '%maintenance%'
          AND LOWER(d.name) NOT LIKE '%laundry%'
          AND LOWER(d.name) NOT LIKE '%housekeeping%'
          AND LOWER(d.name) NOT LIKE '%mortuary%'
          AND LOWER(d.name) NOT LIKE '%legal%'
          AND LOWER(d.name) NOT LIKE '%human resource%'
          AND LOWER(d.name) NOT LIKE '%information tech%'
        ORDER BY d.name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function pb_insurance_companies(PDO $pdo): array {
    return $pdo->query("SELECT id, name, code FROM insurance_companies WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function pb_consultation_fee(PDO $pdo, int $deptId, ?int $insuranceId = null): float {
    // 1. Map department to service_id in service_catalog
    $st = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
    $st->execute([$deptId]);
    $rawDept = strtoupper((string)($st->fetchColumn() ?: ''));

    if (str_contains($rawDept, 'PEDIATRIC') || str_contains($rawDept, 'INTERNAL') || str_contains($rawDept, 'GYNECOL') || str_contains($rawDept, 'OBSTETR') || str_contains($rawDept, 'HOSPITAL')) {
        $svcId = 512; // Specialist Consultation
    } elseif (str_contains($rawDept, 'DENTAL THERAPIST') || str_contains($rawDept, 'PHYSIO')) {
        $svcId = 507; // Paramedical A0
    } elseif (str_contains($rawDept, 'DENTAL') || str_contains($rawDept, 'SURGEON')) {
        $svcId = 3325; // Consultation by Dental Surgeon
    } else {
        $svcId = 513; // Consultation by a general practioner
    }

    // 2. If insurance selected, look up agreed tariff in insurance_procedure_prices
    if ($insuranceId && $insuranceId > 0) {
        $q = $pdo->prepare("SELECT COALESCE(NULLIF(price, 0), NULLIF(primary_price, 0), NULLIF(secondary_price, 0)) 
                            FROM insurance_procedure_prices 
                            WHERE service_id = ? AND insurance_id = ? LIMIT 1");
        $q->execute([$svcId, $insuranceId]);
        $val = $q->fetchColumn();
        if ($val !== false && (float)$val > 0) {
            return round((float)$val);
        }
        // Fallback to consultation_fees.insurance_fee if set
        $cf = $pdo->prepare("SELECT insurance_fee FROM consultation_fees WHERE department_id = ? AND is_active = 1 LIMIT 1");
        $cf->execute([$deptId]);
        $cfVal = $cf->fetchColumn();
        if ($cfVal !== false && (float)$cfVal > 0) return round((float)$cfVal);
    }

    // 3. Default: Private Patient rate from database
    $q = $pdo->prepare("SELECT COALESCE(
        (SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = 35 LIMIT 1),
        (SELECT cf.base_fee FROM consultation_fees cf WHERE cf.department_id = ? AND cf.is_active = 1 LIMIT 1),
        (SELECT price_private FROM service_catalog WHERE id = ? LIMIT 1),
        (SELECT primary_health_facility FROM service_catalog WHERE id = ? LIMIT 1),
        6855.00
    )");
    $q->execute([$svcId, $deptId, $svcId, $svcId]);
    return round((float)$q->fetchColumn());
}

function pb_doctors(PDO $pdo, ?int $deptId = null, ?int $insuranceId = null): array {
    $w = "u.is_active = 1 AND (u.role = 'doctor' OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = 'doctor'))";
    $p = [];
    if ($deptId) {
        $w .= " AND u.department_id = ?";
        $p[] = $deptId;
    }
    $sql = "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name, u.department_id,
                   COALESCE(d.name, 'General Practice') AS department_name
            FROM users u
            LEFT JOIN departments d ON d.id = u.department_id
            WHERE $w
            ORDER BY name";
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) {
        $did = (int)($r['department_id'] ?: 85);
        $r['consultation_fee'] = pb_consultation_fee($pdo, $did, $insuranceId);
        $r['insurance_fee'] = pb_consultation_fee($pdo, $did, $insuranceId ?: 7); // sample insurance rate
    }
    unset($r);
    return $rows;
}

function pb_doctor_employee_id(PDO $pdo, int $doctorUserId): ?int {
    $st = $pdo->prepare("SELECT employee_id FROM users WHERE id = ?");
    $st->execute([$doctorUserId]);
    $eid = $st->fetchColumn();
    if (!$eid) return null;
    if (is_numeric($eid)) return (int)$eid;
    return null;
}

function pb_available_slots(PDO $pdo, int $doctorId, string $date, int $durationMin = 30): array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['slots' => [], 'reason' => 'Invalid date'];
    if (strtotime($date) < strtotime(date('Y-m-d'))) return ['slots' => [], 'reason' => 'Past date'];

    $empId = pb_doctor_employee_id($pdo, $doctorId);
    if ($empId) {
        $lv = $pdo->prepare("SELECT id FROM leave_requests WHERE employee_id = ? AND status = 'approved' AND ? BETWEEN start_date AND end_date LIMIT 1");
        $lv->execute([$empId, $date]);
        if ($lv->fetchColumn()) {
            return ['slots' => [], 'reason' => 'Doctor is on approved leave on this date'];
        }
    }

    // Check published/scheduled roster shift for this doctor on this date
    $windows = [];
    if ($empId) {
        $sh = $pdo->prepare("SELECT COALESCE(rsa.start_time, st.start_time) AS st_time, COALESCE(rsa.end_time, st.end_time) AS en_time
            FROM roster_shift_assignments rsa
            LEFT JOIN shift_types st ON st.id = rsa.shift_type_id
            WHERE rsa.employee_id = ? AND rsa.shift_date = ? AND rsa.status IN ('scheduled','confirmed')");
        $sh->execute([$empId, $date]);
        foreach ($sh->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['st_time'] && $r['en_time']) {
                $windows[] = [$r['st_time'], $r['en_time']];
            }
        }
    }
    if (!$windows) {
        // Default outpatient clinic hours: 08:00-12:00 and 13:00-17:00
        $windows = [['08:00:00', '12:00:00'], ['13:00:00', '17:00:00']];
    }

    // Fetch existing active bookings for that doctor on that date
    $bk = $pdo->prepare("SELECT appointment_time, duration_min FROM appointments
        WHERE doctor_id = ? AND appointment_date = ? AND status IN ('scheduled','arrived')");
    $bk->execute([$doctorId, $date]);
    $booked = [];
    foreach ($bk->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $bStart = strtotime("$date {$b['appointment_time']}");
        $bEnd = $bStart + ((int)$b['duration_min'] * 60);
        $booked[] = [$bStart, $bEnd];
    }

    $now = time();
    $slots = [];
    foreach ($windows as [$wStart, $wEnd]) {
        $cur = strtotime("$date $wStart");
        $end = strtotime("$date $wEnd");
        if ($end <= $cur) continue; // skip overnight wrap for outpatient slots
        while ($cur + ($durationMin * 60) <= $end) {
            $slotEnd = $cur + ($durationMin * 60);
            if ($cur > $now + 300) {
                $conflict = false;
                foreach ($booked as [$bStart, $bEnd]) {
                    if ($cur < $bEnd && $slotEnd > $bStart) {
                        $conflict = true;
                        break;
                    }
                }
                if (!$conflict) {
                    $slots[] = date('H:i', $cur);
                }
            }
            $cur += ($durationMin * 60);
        }
    }
    $slots = array_values(array_unique($slots));
    sort($slots);
    return ['slots' => $slots, 'reason' => $slots ? '' : 'No available slots on this date'];
}

function pb_countries(): array {
    return [
        'Rwanda', 'Burundi', 'Democratic Republic of the Congo', 'Kenya', 'Tanzania', 'Uganda', 'South Sudan', 'Somalia',
        'Afghanistan', 'Albania', 'Algeria', 'Andorra', 'Angola', 'Antigua and Barbuda', 'Argentina', 'Armenia',
        'Australia', 'Austria', 'Azerbaijan', 'Bahamas', 'Bahrain', 'Bangladesh', 'Barbados', 'Belarus', 'Belgium',
        'Belize', 'Benin', 'Bhutan', 'Bolivia', 'Bosnia and Herzegovina', 'Botswana', 'Brazil', 'Brunei', 'Bulgaria',
        'Burkina Faso', 'Cabo Verde', 'Cambodia', 'Cameroon', 'Canada', 'Central African Republic', 'Chad', 'Chile',
        'China', 'Colombia', 'Comoros', 'Congo', 'Costa Rica', "Côte d'Ivoire", 'Croatia', 'Cuba', 'Cyprus', 'Czechia',
        'Denmark', 'Djibouti', 'Dominica', 'Dominican Republic', 'Ecuador', 'Egypt', 'El Salvador', 'Equatorial Guinea',
        'Eritrea', 'Estonia', 'Eswatini', 'Ethiopia', 'Fiji', 'Finland', 'France', 'Gabon', 'Gambia', 'Georgia',
        'Germany', 'Ghana', 'Greece', 'Grenada', 'Guatemala', 'Guinea', 'Guinea-Bissau', 'Guyana', 'Haiti', 'Honduras',
        'Hungary', 'Iceland', 'India', 'Indonesia', 'Iran', 'Iraq', 'Ireland', 'Israel', 'Italy', 'Jamaica', 'Japan',
        'Jordan', 'Kazakhstan', 'Kiribati', 'Kuwait', 'Kyrgyzstan', 'Laos', 'Latvia', 'Lebanon', 'Lesotho', 'Liberia',
        'Libya', 'Liechtenstein', 'Lithuania', 'Luxembourg', 'Madagascar', 'Malawi', 'Malaysia', 'Maldives', 'Mali',
        'Malta', 'Marshall Islands', 'Mauritania', 'Mauritius', 'Mexico', 'Micronesia', 'Moldova', 'Monaco', 'Mongolia',
        'Montenegro', 'Morocco', 'Mozambique', 'Myanmar', 'Namibia', 'Nauru', 'Nepal', 'Netherlands', 'New Zealand',
        'Nicaragua', 'Niger', 'Nigeria', 'North Korea', 'North Macedonia', 'Norway', 'Oman', 'Pakistan', 'Palau',
        'Palestine', 'Panama', 'Papua New Guinea', 'Paraguay', 'Peru', 'Philippines', 'Poland', 'Portugal', 'Qatar',
        'Romania', 'Russia', 'Saint Kitts and Nevis', 'Saint Lucia', 'Saint Vincent and the Grenadines', 'Samoa',
        'San Marino', 'São Tomé and Príncipe', 'Saudi Arabia', 'Senegal', 'Serbia', 'Seychelles', 'Sierra Leone',
        'Singapore', 'Slovakia', 'Slovenia', 'Solomon Islands', 'South Africa', 'South Korea', 'Spain', 'Sri Lanka',
        'Sudan', 'Suriname', 'Sweden', 'Switzerland', 'Syria', 'Taiwan', 'Tajikistan', 'Thailand', 'Timor-Leste',
        'Togo', 'Tonga', 'Trinidad and Tobago', 'Tunisia', 'Türkiye', 'Turkmenistan', 'Tuvalu', 'Ukraine',
        'United Arab Emirates', 'United Kingdom', 'United States', 'Uruguay', 'Uzbekistan', 'Vanuatu', 'Vatican City',
        'Venezuela', 'Vietnam', 'Yemen', 'Zambia', 'Zimbabwe'
    ];
}

function pb_next_booking_ref(PDO $pdo): string {
    $yr = date('Y');
    $st = $pdo->query("SELECT MAX(id) FROM appointments");
    $n = ((int)$st->fetchColumn()) + 1;
    return sprintf('APT-%s-%06d', $yr, $n);
}

function pb_resolve_or_create_patient(PDO $pdo, array $data): int {
    $country = trim((string)($data['country'] ?? 'Rwanda')) ?: 'Rwanda';
    $nationalId = trim((string)($data['national_id'] ?? '')) ?: null;
    $dob = !empty($data['date_of_birth']) ? $data['date_of_birth'] : '1990-01-01';
    $gender = in_array($data['gender'] ?? '', ['male','female','other'], true) ? $data['gender'] : 'other';

    $tariffCat = 'world';
    if (strcasecmp($country, 'Rwanda') === 0) {
        $tariffCat = 'rwanda';
    } elseif (in_array($country, ['Burundi','Democratic Republic of the Congo','Kenya','Somalia','South Sudan','Tanzania','Uganda'], true)) {
        $tariffCat = 'east_africa';
    }

    if (!empty($_SESSION['portal_patient_id'])) {
        $pid = (int)$_SESSION['portal_patient_id'];
        $pdo->prepare("UPDATE patients SET 
            national_id = COALESCE(NULLIF(national_id,''), ?),
            country = COALESCE(NULLIF(country,''), ?),
            date_of_birth = IF(date_of_birth IS NULL OR date_of_birth='1990-01-01', ?, date_of_birth),
            gender = IF(gender IS NULL OR gender='other', ?, gender)
            WHERE id = ?")
            ->execute([$nationalId, $country, $dob, $gender, $pid]);
        return $pid;
    }
    $pno = strtoupper(trim((string)($data['patient_no'] ?? '')));
    if ($pno !== '') {
        $st = $pdo->prepare("SELECT id FROM patients WHERE UPPER(patient_no) = ? LIMIT 1");
        $st->execute([$pno]);
        $pid = (int)$st->fetchColumn();
        if ($pid) {
            $pdo->prepare("UPDATE patients SET 
                national_id = COALESCE(NULLIF(national_id,''), ?),
                country = COALESCE(NULLIF(country,''), ?),
                date_of_birth = IF(date_of_birth IS NULL OR date_of_birth='1990-01-01', ?, date_of_birth),
                gender = IF(gender IS NULL OR gender='other', ?, gender)
                WHERE id = ?")
                ->execute([$nationalId, $country, $dob, $gender, $pid]);
            return $pid;
        }
    }
    $phone = preg_replace('/\D+/', '', (string)($data['phone'] ?? ''));
    if ($phone !== '') {
        $st = $pdo->prepare("SELECT id, phone FROM patients WHERE REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+','') LIKE ? LIMIT 1");
        $st->execute(['%' . substr($phone, -8)]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $pid = (int)$r['id'];
            $pdo->prepare("UPDATE patients SET 
                national_id = COALESCE(NULLIF(national_id,''), ?),
                country = COALESCE(NULLIF(country,''), ?),
                date_of_birth = IF(date_of_birth IS NULL OR date_of_birth='1990-01-01', ?, date_of_birth),
                gender = IF(gender IS NULL OR gender='other', ?, gender)
                WHERE id = ?")
                ->execute([$nationalId, $country, $dob, $gender, $pid]);
            return $pid;
        }
    }
    $first = trim((string)($data['first_name'] ?? ''));
    $last  = trim((string)($data['last_name'] ?? ''));
    if ($first === '' || $last === '' || trim((string)($data['phone'] ?? '')) === '') {
        throw new RuntimeException('First name, last name, and phone number are required.', 422);
    }
    $yr = date('Y');
    $maxId = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM patients")->fetchColumn()) + 1;
    $newNo = sprintf('PAT-%s-%04d', $yr, $maxId);
    $pdo->prepare("INSERT INTO patients (patient_no, first_name, last_name, phone, email, gender, date_of_birth, national_id, country, nationality, tariff_category)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([
            $newNo,
            $first,
            $last,
            trim((string)$data['phone']),
            trim((string)($data['email'] ?? '')) ?: null,
            $gender,
            $dob,
            $nationalId,
            $country,
            $country === 'Rwanda' ? 'Rwandan' : ($country . ' Citizen'),
            $tariffCat
        ]);
    return (int)$pdo->lastInsertId();
}

function pb_notify_patient(PDO $pdo, int $patientId, ?int $apptId, string $subject, string $body, string $channel = 'portal'): void {
    try {
        $pdo->prepare("INSERT INTO portal_notifications (patient_id, appointment_id, channel, subject, body, status) VALUES (?,?,?,?,?,'sent')")
            ->execute([$patientId, $apptId, $channel, substr($subject, 0, 180), $body]);
    } catch (Throwable $e) { /* ignore */ }

    try {
        if (function_exists('emailjs_send')) {
            $st = $pdo->prepare("SELECT email, CONCAT(first_name,' ',last_name) AS name FROM patients WHERE id = ?");
            $st->execute([$patientId]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if ($p && !empty($p['email'])) {
                emailjs_send([
                    'to_email' => $p['email'],
                    'to_name'  => $p['name'],
                    'subject'  => $subject,
                    'message'  => $body,
                ]);
            }
        }
    } catch (Throwable $e) { /* notification must never block booking */ }
}

function pb_notify_staff(PDO $pdo, string $title, string $message, int $patientId, ?int $doctorId = null): void {
    try {
        if ($doctorId) {
            $pdo->prepare("INSERT INTO notifications (type, title, message, patient_id, target_user_id) VALUES ('appointment',?,?,?,?)")
                ->execute([$title, $message, $patientId, $doctorId]);
        }
        $rec = $pdo->query("SELECT DISTINCT u.id FROM users u
            LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id
            WHERE u.is_active = 1 AND (u.role IN ('receptionist','admin') OR r.slug IN ('receptionist','admin')) LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rec as $uid) {
            if ((int)$uid === (int)$doctorId) continue;
            $pdo->prepare("INSERT INTO notifications (type, title, message, patient_id, target_user_id) VALUES ('appointment',?,?,?,?)")
                ->execute([$title, $message, $patientId, (int)$uid]);
        }
    } catch (Throwable $e) { /* notification must never block booking */ }
}

function pb_notify_doctor(PDO $pdo, int $doctorId, int $apptId, string $intervalLabel, array $appt): bool {
    try {
        $st = $pdo->prepare("SELECT id, first_name, last_name, email, phone FROM users WHERE id = ? LIMIT 1");
        $st->execute([$doctorId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) return false;

        $docName = 'Dr. ' . trim(($doc['first_name'] ?? '') . ' ' . ($doc['last_name'] ?? ''));
        $docEmail = trim((string)($doc['email'] ?? ''));

        $patName = trim((string)($appt['patient_name'] ?? 'Patient'));
        $patPhone = trim((string)($appt['phone'] ?? 'N/A'));
        $bookingRef = trim((string)($appt['booking_ref'] ?? ('#' . $apptId)));
        $apptDate = trim((string)($appt['appointment_date'] ?? ''));
        $apptTime = substr(trim((string)($appt['appointment_time'] ?? '')), 0, 5);
        $mode = ($appt['mode'] ?? 'in_person') === 'virtual' ? 'Virtual Teleconsultation' : 'In-Person Consultation';
        $reason = trim((string)($appt['reason'] ?? 'Consultation'));
        $visitId = (int)($appt['visit_id'] ?? 0);
        $patientId = (int)($appt['patient_id'] ?? 0);

        // Host and links
        $host = (!empty($_SERVER['HTTP_HOST'])) ? $_SERVER['HTTP_HOST'] : 'localhost';
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        $baseUrl = $protocol . $host . '/medlink';

        $consultLink = $baseUrl . "/consultation.php?visit_id=" . $visitId . "&patient_id=" . $patientId;
        $telemedicineLink = $baseUrl . "/appointments.php?module=appointment&sub=telemedicine";

        $subject = "Clinical Alert: Consultation in {$intervalLabel} - {$patName} ({$apptDate} {$apptTime})";

        $bodyText = "Dear {$docName},\n\n"
            . "This is an automated alert reminding you of your upcoming {$mode} scheduled in {$intervalLabel}.\n\n"
            . "Appointment Details:\n"
            . "• Patient: {$patName}\n"
            . "• Contact: {$patPhone}\n"
            . "• Schedule: {$apptDate} at {$apptTime}\n"
            . "• Mode: {$mode}\n"
            . "• Booking Reference: {$bookingRef}\n"
            . "• Clinical Reason: {$reason}\n\n"
            . "Quick Actions:\n"
            . "• Open Consultation Form: {$consultLink}\n"
            . "• Telemedicine Dashboard: {$telemedicineLink}\n\n"
            . "Medlink Clinical Operations";

        $bodyHtml = "<div style=\"font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; background: #ffffff;\">"
            . "<div style=\"background: #0284c7; padding: 18px 24px; color: #ffffff;\">"
            . "<h2 style=\"margin: 0; font-size: 20px; font-weight: 600;\">🩺 Medlink Clinical Alert</h2>"
            . "<p style=\"margin: 4px 0 0; font-size: 14px; opacity: 0.95;\">Upcoming Consultation in <strong>{$intervalLabel}</strong></p>"
            . "</div>"
            . "<div style=\"padding: 24px; color: #334155; line-height: 1.6;\">"
            . "<p style=\"font-size: 15px; margin-top: 0;\">Dear <strong>{$docName}</strong>,</p>"
            . "<p style=\"font-size: 14px;\">You have a scheduled patient consultation coming up in <strong style=\"color: #0284c7;\">{$intervalLabel}</strong>. Please find the clinical appointment details below:</p>"
            . "<table style=\"width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; background: #f8fafc; border-radius: 6px;\">"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b; width: 35%; border-bottom: 1px solid #e2e8f0;\">Patient</td><td style=\"padding: 10px 14px; font-weight: 600; color: #0f172a; border-bottom: 1px solid #e2e8f0;\">{$patName}</td></tr>"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b; border-bottom: 1px solid #e2e8f0;\">Schedule</td><td style=\"padding: 10px 14px; color: #0f172a; border-bottom: 1px solid #e2e8f0;\">📅 <strong>{$apptDate}</strong> at 🕒 <strong>{$apptTime}</strong></td></tr>"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b; border-bottom: 1px solid #e2e8f0;\">Consultation Type</td><td style=\"padding: 10px 14px; color: #0f172a; border-bottom: 1px solid #e2e8f0;\"><span style=\"display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 12px; font-weight: 600; background: " . (($appt['mode'] ?? '') === 'virtual' ? '#dbeafe; color: #1e40af;' : '#e0e7ff; color: #3730a3;') . "\">{$mode}</span></td></tr>"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b; border-bottom: 1px solid #e2e8f0;\">Booking Ref</td><td style=\"padding: 10px 14px; color: #0f172a; border-bottom: 1px solid #e2e8f0;\"><code>{$bookingRef}</code></td></tr>"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b; border-bottom: 1px solid #e2e8f0;\">Patient Contact</td><td style=\"padding: 10px 14px; color: #0f172a; border-bottom: 1px solid #e2e8f0;\">{$patPhone}</td></tr>"
            . "<tr><td style=\"padding: 10px 14px; font-weight: 600; color: #64748b;\">Clinical Reason</td><td style=\"padding: 10px 14px; color: #0f172a;\">" . htmlspecialchars($reason ?: 'General consultation') . "</td></tr>"
            . "</table>"
            . "<div style=\"margin: 24px 0;\">"
            . "<a href=\"{$consultLink}\" style=\"display: inline-block; padding: 10px 18px; background: #0284c7; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 13px; margin-right: 10px;\">📋 Open Clinical Form</a>"
            . "<a href=\"{$telemedicineLink}\" style=\"display: inline-block; padding: 10px 18px; background: #475569; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 13px;\">🖥 Telemedicine Queue</a>"
            . "</div>"
            . "<p style=\"margin-top: 24px; font-size: 12px; color: #94a3b8; border-top: 1px solid #e2e8f0; padding-top: 12px;\">Medlink Automated Clinical Notification System · Please do not reply directly to this email.</p>"
            . "</div></div>";

        // Dispatch Email
        $emailSent = false;
        if (!empty($docEmail)) {
            if (function_exists('emailjs_send')) {
                try {
                    $emailSent = emailjs_send([
                        'to_email' => $docEmail,
                        'to_name'  => $docName,
                        'subject'  => $subject,
                        'message'  => $bodyText,
                    ]);
                } catch (Throwable $e) { /* ignore */ }
            }
            if (!$emailSent && function_exists('mail')) {
                try {
                    $headers  = "MIME-Version: 1.0\r\n";
                    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
                    $headers .= "From: Medlink Clinic <notifications@medlink.clinic>\r\n";
                    $headers .= "Reply-To: no-reply@medlink.clinic\r\n";
                    @mail($docEmail, $subject, $bodyHtml, $headers);
                } catch (Throwable $e) { /* ignore */ }
            }
        }

        // Record in portal_notifications
        try {
            $pdo->prepare("INSERT INTO portal_notifications (user_id, patient_id, appointment_id, channel, subject, body, status) VALUES (?,?,?,?,?,?,?)")
                ->execute([$doctorId, $patientId, $apptId, 'email', substr($subject, 0, 180), $bodyText, 'sent']);
        } catch (Throwable $e) { /* ignore */ }

        // In-App doctor alert notification
        try {
            $notifTitle = "Upcoming Consultation in {$intervalLabel}";
            $notifMsg = "Reminder: Consultation with {$patName} ({$bookingRef}) on {$apptDate} at {$apptTime} ({$mode}).";
            $pdo->prepare("INSERT INTO notifications (type, title, message, patient_id, visit_id, target_user_id) VALUES ('appointment',?,?,?,?,?)")
                ->execute([$notifTitle, $notifMsg, $patientId, $visitId ?: null, $doctorId]);
        } catch (Throwable $e) { /* ignore */ }

        return true;
    } catch (Throwable $e) {
        error_log("pb_notify_doctor failed: " . $e->getMessage());
        return false;
    }
}

function pb_dispatch_all_reminders(PDO $pdo): array {
    $results = [
        'doctor_24h'  => 0,
        'doctor_10h'  => 0,
        'doctor_5h'   => 0,
        'patient_24h' => 0,
        'patient_2h'  => 0,
        'total'       => 0,
    ];

    try {
        // 1. DOCTOR REMINDERS (1 Day / 24h, 10h, and 5h)
        $docAppts = $pdo->query("SELECT a.id, a.doctor_id, a.patient_id, a.visit_id, a.booking_ref,
                a.appointment_date, a.appointment_time, a.mode, a.reason,
                a.reminder_doc_24h_sent, a.reminder_doc_10h_sent, a.reminder_doc_5h_sent,
                TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(a.appointment_date, ' ', IFNULL(NULLIF(a.appointment_time,''), '09:00:00'))) AS diff_minutes,
                CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.phone, p.email AS patient_email
            FROM appointments a
            JOIN patients p ON p.id = a.patient_id
            WHERE a.doctor_id IS NOT NULL AND a.doctor_id > 0
              AND a.status IN ('scheduled', 'confirmed')
              AND a.workflow_status NOT IN ('cancelled', 'completed', 'no_show')
              AND CONCAT(a.appointment_date, ' ', IFNULL(NULLIF(a.appointment_time,''), '09:00:00')) >= NOW()
            ORDER BY a.appointment_date ASC, a.appointment_time ASC")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($docAppts as $a) {
            $mins = (int)$a['diff_minutes'];
            $apptId = (int)$a['id'];
            $docId = (int)$a['doctor_id'];

            // 5 Hours Alert (<= 300 minutes, i.e. 5h)
            if ($mins <= 300 && (int)$a['reminder_doc_5h_sent'] === 0) {
                pb_notify_doctor($pdo, $docId, $apptId, '5 Hours', $a);
                $pdo->prepare("UPDATE appointments SET reminder_doc_5h_sent = 1, reminder_doc_10h_sent = 1, reminder_doc_24h_sent = 1 WHERE id = ?")->execute([$apptId]);
                $results['doctor_5h']++;
                $results['total']++;
            }
            // 10 Hours Alert (<= 600 minutes, i.e. 10h)
            elseif ($mins <= 600 && (int)$a['reminder_doc_10h_sent'] === 0) {
                pb_notify_doctor($pdo, $docId, $apptId, '10 Hours', $a);
                $pdo->prepare("UPDATE appointments SET reminder_doc_10h_sent = 1, reminder_doc_24h_sent = 1 WHERE id = ?")->execute([$apptId]);
                $results['doctor_10h']++;
                $results['total']++;
            }
            // 24 Hours Alert (1 Day Before: <= 1440 minutes, i.e. 24h)
            elseif ($mins <= 1440 && (int)$a['reminder_doc_24h_sent'] === 0) {
                pb_notify_doctor($pdo, $docId, $apptId, '1 Day (24 Hours)', $a);
                $pdo->prepare("UPDATE appointments SET reminder_doc_24h_sent = 1 WHERE id = ?")->execute([$apptId]);
                $results['doctor_24h']++;
                $results['total']++;
            }
        }

        // 2. PATIENT REMINDERS (24h SMS/Email & 2h WhatsApp/Email)
        $pat24 = $pdo->query("SELECT a.id, a.patient_id, a.booking_ref, a.appointment_date, a.appointment_time,
                CONCAT(u.first_name, ' ', u.last_name) AS doctor_name
            FROM appointments a
            LEFT JOIN users u ON u.id = a.doctor_id
            WHERE a.status IN ('scheduled', 'confirmed')
              AND a.reminder_24h_sent = 0
              AND a.workflow_status NOT IN ('cancelled', 'completed', 'no_show')
              AND a.appointment_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 1 DAY")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($pat24 as $a) {
            pb_notify_patient($pdo, (int)$a['patient_id'], (int)$a['id'],
                "Reminder: Appointment Tomorrow ({$a['booking_ref']})",
                "Reminder: You have an appointment with Dr. {$a['doctor_name']} on {$a['appointment_date']} at {$a['appointment_time']}.",
                'sms');
            $pdo->prepare("UPDATE appointments SET reminder_24h_sent = 1, reminded_before = 1 WHERE id = ?")->execute([$a['id']]);
            $results['patient_24h']++;
            $results['total']++;
        }

        $pat2 = $pdo->query("SELECT a.id, a.patient_id, a.booking_ref, a.appointment_date, a.appointment_time,
                CONCAT(u.first_name, ' ', u.last_name) AS doctor_name
            FROM appointments a
            LEFT JOIN users u ON u.id = a.doctor_id
            WHERE a.status IN ('scheduled', 'confirmed')
              AND a.reminder_2h_sent = 0
              AND a.workflow_status NOT IN ('cancelled', 'completed', 'no_show')
              AND a.appointment_date = CURDATE()")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($pat2 as $a) {
            pb_notify_patient($pdo, (int)$a['patient_id'], (int)$a['id'],
                "Reminder: Appointment Today ({$a['booking_ref']})",
                "Reminder: Your appointment with Dr. {$a['doctor_name']} is today at {$a['appointment_time']}.",
                'whatsapp');
            $pdo->prepare("UPDATE appointments SET reminder_2h_sent = 1, reminded_day = 1 WHERE id = ?")->execute([$a['id']]);
            $results['patient_2h']++;
            $results['total']++;
        }
    } catch (Throwable $e) {
        error_log("pb_dispatch_all_reminders error: " . $e->getMessage());
    }

    return $results;
}

function pb_create_booking(PDO $pdo, array $data): array {
    portal_ensure_schema($pdo);
    $mode = ($data['mode'] ?? 'in_person') === 'virtual' ? 'virtual' : 'in_person';
    $doctorId = (int)($data['doctor_id'] ?? 0);
    $date = trim((string)($data['appointment_date'] ?? ''));
    $time = substr(trim((string)($data['appointment_time'] ?? '')), 0, 5);
    $reason = trim((string)($data['reason'] ?? ''));
    $duration = in_array((int)($data['duration_min'] ?? 30), [15, 20, 30, 45, 60], true) ? (int)$data['duration_min'] : 30;
    $channel = in_array($data['channel'] ?? '', ['text','audio','video'], true) ? $data['channel'] : 'video';

    if (!$doctorId) throw new RuntimeException('Please select a doctor.', 422);
    if ($reason === '') throw new RuntimeException('Please provide the reason for consultation.', 422);

    $docSt = $pdo->prepare("SELECT u.id, CONCAT(u.first_name,' ',u.last_name) AS name, u.department_id,
        COALESCE((SELECT cf.base_fee FROM consultation_fees cf WHERE cf.department_id = u.department_id AND cf.is_active = 1 ORDER BY cf.id DESC LIMIT 1), 10000) AS base_fee,
        COALESCE((SELECT cf.insurance_fee FROM consultation_fees cf WHERE cf.department_id = u.department_id AND cf.is_active = 1 ORDER BY cf.id DESC LIMIT 1), 2000) AS insurance_fee
        FROM users u WHERE u.id = ? AND u.is_active = 1");
    $docSt->execute([$doctorId]);
    $doc = $docSt->fetch(PDO::FETCH_ASSOC);
    if (!$doc) throw new RuntimeException('Selected doctor was not found.', 404);

    $avail = pb_available_slots($pdo, $doctorId, $date, $duration);
    if (!in_array($time, $avail['slots'], true)) {
        throw new RuntimeException($avail['reason'] ?: 'Selected time slot is no longer available. Please pick another slot.', 409);
    }

    $insCoId = !empty($data['insurance_company_id']) ? (int)$data['insurance_company_id'] : null;
    $insPolicy = trim((string)($data['insurance_policy_no'] ?? '')) ?: null;
    $deptId = !empty($data['department_id']) ? (int)$data['department_id'] : ($doc['department_id'] ? (int)$doc['department_id'] : 85);
    $fee = pb_consultation_fee($pdo, $deptId, $insCoId);
    $payMethod = trim((string)($data['payment_method'] ?? '')) ?: null;
    $payStatus = (!empty($data['pay_now']) && $mode === 'virtual') ? 'paid' : 'unpaid';
    $payRef = $payStatus === 'paid' ? ('PAY-' . strtoupper(bin2hex(random_bytes(4)))) : null;

    $pdo->beginTransaction();
    try {
        $patientId = pb_resolve_or_create_patient($pdo, $data);
        $pdo->query("SELECT id FROM users WHERE id = $doctorId FOR UPDATE");
        ap_check_slot($pdo, $doctorId, $patientId, $date, $time, $duration);

        $ref = pb_next_booking_ref($pdo);
        $wfStatus = ($data['source'] ?? 'portal') === 'staff' ? 'confirmed' : 'requested';
        $status = pb_sync_status($wfStatus);
        $deptId = !empty($data['department_id']) ? (int)$data['department_id'] : ($doc['department_id'] ? (int)$doc['department_id'] : null);
        $roomCode = $mode === 'virtual' ? ('medlink-' . strtolower(bin2hex(random_bytes(5)))) : null;
        $meetingUrl = $roomCode ? ('https://meet.jit.si/' . $roomCode) : null;

        $pdo->prepare("INSERT INTO appointments
            (booking_ref, patient_id, doctor_id, department_id, insurance_company_id, insurance_policy_no,
             appointment_date, appointment_time, duration_min, reason, instructions, consultation_fee,
             payment_status, payment_method, payment_ref, status, workflow_status, mode, meeting_url, source, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([
                $ref, $patientId, $doctorId, $deptId, $insCoId, $insPolicy,
                $date, $time, $duration, $reason, trim((string)($data['instructions'] ?? '')) ?: null, $fee,
                $payStatus, $payMethod, $payRef, $status, $wfStatus, $mode, $meetingUrl,
                in_array($data['source'] ?? '', ['staff','portal','website'], true) ? $data['source'] : 'portal',
                !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            ]);
        $apptId = (int)$pdo->lastInsertId();

        // 6.1 Link every consultation to the correct patient record and visit
        $yr = date('Ymd');
        $vMax = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM visits")->fetchColumn()) + 1;
        $vNo = sprintf('VIS-%s-%04d', $yr, $vMax % 10000);
        $payType = !empty($insCoId) ? 'insurance' : 'self_pay';
        $vConsultStatus = 'waiting';

        $pdo->prepare("INSERT INTO visits 
            (visit_no, patient_id, visit_date, visit_time, payment_type, insurance_id, department_id, doctor_id, chief_complaint, visit_type, status, consultation_status, opened_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,'outpatient','open',?,?,NOW())")
            ->execute([$vNo, $patientId, $date, $time, $payType, $insCoId, $deptId, $doctorId, $reason, $vConsultStatus, !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 1]);
        $visitId = (int)$pdo->lastInsertId();

        $pdo->prepare("UPDATE appointments SET visit_id = ? WHERE id = ?")->execute([$visitId, $apptId]);

        // 6.4 Generate invoice for consultation fee
        if ($fee > 0) {
            $invMax = ((int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM invoices")->fetchColumn()) + 1;
            $invNo = sprintf('INV-%s-%04d', $yr, $invMax % 10000);
            $invPaid = $payStatus === 'paid' ? $fee : 0;
            $invBal = $payStatus === 'paid' ? 0 : $fee;
            $invStatus = $payStatus === 'paid' ? 'paid' : 'pending';
            $pdo->prepare("INSERT INTO invoices 
                (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, discount, tax, total, paid_amount, balance, status, payment_method, notes, consultation_fee_included, consultation_fee_amount, department_id, created_at)
                VALUES (?,?,?,?,?,?,0,0,?,?,?,?,?,?,1,?,?,NOW())")
                ->execute([$invNo, $visitId, $patientId, $payType, $insCoId, $fee, $fee, $invPaid, $invBal, $invStatus, $payMethod, "Consultation fee ($ref)", $fee, $deptId]);
            $invId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO invoice_items 
                (invoice_id, description, category, quantity, unit_price, total, created_at)
                VALUES (?,?,'consultation',1,?,?,NOW())")
                ->execute([$invId, ($mode === 'virtual' ? 'Virtual Consultation Fee' : 'Clinic Consultation Fee'), $fee, $fee]);
        }

        $vcId = null;
        if ($mode === 'virtual') {
            $pdo->prepare("INSERT INTO virtual_consultations
                (appointment_id, patient_id, doctor_id, visit_id, channel, room_code, status, chief_complaint, fee_amount, payment_status, payment_method, payment_ref)
                VALUES (?,?,?,?,?,?,'waiting',?,?,?,?,?)")
                ->execute([$apptId, $patientId, $doctorId, $visitId, $channel, $roomCode, $reason, $fee, $payStatus, $payMethod, $payRef]);
            $vcId = (int)$pdo->lastInsertId();
        }

        ap_log($pdo, $apptId, 'created', null, ['appointment_date' => $date, 'appointment_time' => $time], "Online $mode booking ($ref)", 0);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    pb_notify_patient(
        $pdo,
        $patientId,
        $apptId,
        "Booking Received ($ref)",
        "Your " . ($mode === 'virtual' ? 'virtual consultation' : 'appointment') . " with Dr. {$doc['name']} on $date at $time has been recorded (Ref: $ref). Status: Requested.",
        'portal'
    );
    pb_notify_staff(
        $pdo,
        "New Online Booking ($ref)",
        ($mode === 'virtual' ? 'Virtual' : 'In-person') . " booking on $date at $time with Dr. {$doc['name']} — $reason",
        $patientId,
        $doctorId
    );

    $pRow = $pdo->prepare("SELECT patient_no, phone, first_name, last_name FROM patients WHERE id = ?");
    $pRow->execute([$patientId]);
    $patientInfo = $pRow->fetch(PDO::FETCH_ASSOC) ?: [];
    $patientNo = $patientInfo['patient_no'] ?? '';
    $patientPhone = $patientInfo['phone'] ?? '';

    return [
        'id' => $apptId,
        'virtual_consultation_id' => $vcId,
        'booking_ref' => $ref,
        'patient_id' => $patientId,
        'patient_no' => $patientNo,
        'patient_phone' => $patientPhone,
        'patient_name' => trim(($patientInfo['first_name'] ?? '') . ' ' . ($patientInfo['last_name'] ?? '')),
        'doctor_name' => $doc['name'],
        'appointment_date' => $date,
        'appointment_time' => $time,
        'mode' => $mode,
        'workflow_status' => $wfStatus,
        'consultation_fee' => $fee,
        'payment_status' => $payStatus,
        'meeting_url' => $meetingUrl,
    ];
}

function pb_google_calendar_url(array $a): string {
    $start = date('Ymd\THis', strtotime($a['appointment_date'] . ' ' . $a['appointment_time']));
    $end = date('Ymd\THis', strtotime($a['appointment_date'] . ' ' . $a['appointment_time']) + ((int)($a['duration_min'] ?? 30) * 60));
    $title = ($a['mode'] === 'virtual' ? 'Medlink Virtual Consultation' : 'Medlink Appointment') . ' — ' . ($a['booking_ref'] ?? '');
    $details = "Reason: " . ($a['reason'] ?? '') . (!empty($a['meeting_url']) ? "\nJoin Link: " . $a['meeting_url'] : '');
    return 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' . urlencode($title)
        . '&dates=' . $start . '/' . $end
        . '&details=' . urlencode($details);
}

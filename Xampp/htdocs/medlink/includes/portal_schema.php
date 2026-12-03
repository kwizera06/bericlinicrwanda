<?php
// includes/portal_schema.php — Idempotent schema extensions for Module 5 (Online Booking) & Module 6 (Virtual Consultation & E-Prescription)

function portal_col_exists(PDO $pdo, string $table, string $col): bool {
    $st = $pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $col]);
    return (bool)$st->fetchColumn();
}

function portal_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // 1. Extend appointments table
    $apCols = [
        'booking_ref'          => "ALTER TABLE appointments ADD COLUMN booking_ref VARCHAR(32) NULL AFTER id, ADD UNIQUE KEY uniq_booking_ref (booking_ref)",
        'source'               => "ALTER TABLE appointments ADD COLUMN source ENUM('staff','portal','website') NOT NULL DEFAULT 'staff' AFTER created_by",
        'workflow_status'      => "ALTER TABLE appointments ADD COLUMN workflow_status ENUM('requested','pending_confirmation','confirmed','rescheduled','cancelled','checked_in','completed','no_show') NOT NULL DEFAULT 'confirmed' AFTER status",
        'insurance_company_id' => "ALTER TABLE appointments ADD COLUMN insurance_company_id INT NULL AFTER department_id",
        'insurance_policy_no'  => "ALTER TABLE appointments ADD COLUMN insurance_policy_no VARCHAR(80) NULL AFTER insurance_company_id",
        'consultation_fee'     => "ALTER TABLE appointments ADD COLUMN consultation_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER instructions",
        'payment_status'       => "ALTER TABLE appointments ADD COLUMN payment_status ENUM('unpaid','pending','partial','paid','waived') NOT NULL DEFAULT 'unpaid' AFTER consultation_fee",
        'payment_method'       => "ALTER TABLE appointments ADD COLUMN payment_method VARCHAR(40) NULL AFTER payment_status",
        'payment_ref'          => "ALTER TABLE appointments ADD COLUMN payment_ref VARCHAR(80) NULL AFTER payment_method",
        'google_event_id'      => "ALTER TABLE appointments ADD COLUMN google_event_id VARCHAR(150) NULL AFTER meeting_url",
        'reminder_24h_sent'     => "ALTER TABLE appointments ADD COLUMN reminder_24h_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminded_day",
        'reminder_2h_sent'      => "ALTER TABLE appointments ADD COLUMN reminder_2h_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_24h_sent",
        'reminder_doc_24h_sent' => "ALTER TABLE appointments ADD COLUMN reminder_doc_24h_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_2h_sent",
        'reminder_doc_10h_sent' => "ALTER TABLE appointments ADD COLUMN reminder_doc_10h_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_doc_24h_sent",
        'reminder_doc_5h_sent'  => "ALTER TABLE appointments ADD COLUMN reminder_doc_5h_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_doc_10h_sent",
    ];
    foreach ($apCols as $col => $sql) {
        if (!portal_col_exists($pdo, 'appointments', $col)) {
            $pdo->exec($sql);
        }
    }

    // 2. Virtual consultations table
    $pdo->exec("CREATE TABLE IF NOT EXISTS virtual_consultations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        appointment_id INT NOT NULL,
        patient_id INT NOT NULL,
        doctor_id INT NOT NULL,
        visit_id INT NULL,
        channel ENUM('text','audio','video') NOT NULL DEFAULT 'video',
        room_code VARCHAR(64) NOT NULL,
        status ENUM('waiting','in_progress','completed','cancelled','missed') NOT NULL DEFAULT 'waiting',
        chief_complaint TEXT NULL,
        clinical_notes TEXT NULL,
        assessment TEXT NULL,
        diagnosis VARCHAR(255) NULL,
        icd_code VARCHAR(30) NULL,
        treatment_plan TEXT NULL,
        follow_up_instructions TEXT NULL,
        recommendation ENUM('none','lab','imaging','in_person','emergency','referral') NOT NULL DEFAULT 'none',
        follow_up_date DATE NULL,
        fee_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        payment_status ENUM('unpaid','pending','partial','paid','waived') NOT NULL DEFAULT 'unpaid',
        payment_method VARCHAR(40) NULL,
        payment_ref VARCHAR(80) NULL,
        started_at DATETIME NULL,
        ended_at DATETIME NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_room (room_code),
        KEY idx_vc_appt (appointment_id),
        KEY idx_vc_patient (patient_id),
        KEY idx_vc_doctor (doctor_id)
    ) DEFAULT CHARSET=utf8mb4");

    // 3. Virtual consultation messages & secure file exchange
    $pdo->exec("CREATE TABLE IF NOT EXISTS virtual_consultation_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        virtual_consultation_id INT NOT NULL,
        sender_type ENUM('patient','doctor','staff') NOT NULL,
        sender_id INT NULL,
        sender_name VARCHAR(120) NOT NULL,
        message TEXT NULL,
        attachment_path VARCHAR(255) NULL,
        attachment_name VARCHAR(200) NULL,
        attachment_mime VARCHAR(100) NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_vcm_vc (virtual_consultation_id)
    ) DEFAULT CHARSET=utf8mb4");

    // 4. Extend pharmacy_prescriptions for digital signature, QR code, and pharmacy sharing
    $rxCols = [
        'qr_token'             => "ALTER TABLE pharmacy_prescriptions ADD COLUMN qr_token VARCHAR(64) NULL AFTER prescription_no",
        'signed_by'            => "ALTER TABLE pharmacy_prescriptions ADD COLUMN signed_by INT NULL AFTER created_by",
        'signed_at'            => "ALTER TABLE pharmacy_prescriptions ADD COLUMN signed_at DATETIME NULL AFTER signed_by",
        'shared_with_pharmacy' => "ALTER TABLE pharmacy_prescriptions ADD COLUMN shared_with_pharmacy VARCHAR(180) NULL AFTER destination",
        'shared_at'            => "ALTER TABLE pharmacy_prescriptions ADD COLUMN shared_at DATETIME NULL AFTER shared_with_pharmacy",
        'rejection_reason'     => "ALTER TABLE pharmacy_prescriptions ADD COLUMN rejection_reason VARCHAR(255) NULL AFTER status",
    ];
    foreach ($rxCols as $col => $sql) {
        if (!portal_col_exists($pdo, 'pharmacy_prescriptions', $col)) {
            $pdo->exec($sql);
        }
    }

    // 5. Patient/Portal notification log (SMS / Email / WhatsApp / Portal)
    $pdo->exec("CREATE TABLE IF NOT EXISTS portal_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NULL,
        user_id INT NULL,
        appointment_id INT NULL,
        channel ENUM('portal','sms','email','whatsapp') NOT NULL DEFAULT 'portal',
        subject VARCHAR(180) NOT NULL,
        body TEXT NOT NULL,
        status ENUM('queued','sent','failed','read') NOT NULL DEFAULT 'sent',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pn_patient (patient_id),
        KEY idx_pn_appt (appointment_id)
    ) DEFAULT CHARSET=utf8mb4");
}

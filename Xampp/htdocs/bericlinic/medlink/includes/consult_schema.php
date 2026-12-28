<?php
// includes/consult_schema.php — consultation extras: repeated-illness alert (same diagnosis treated N times in D days) and emergency_treatments.administered_by.
// Settings (hospital_settings): diag_recurrence_threshold (default 4), diag_recurrence_window_days (default 30).
// Idempotent; call outside a transaction (DDL commits).

// Dental notes: ONE row per visit + department. The table had no unique key, so every autosaved field was inserted as a
// new row and the page reloaded the first (oldest) one: fields seemed lost. Once: merge the rows of each visit (latest
// non-empty value of every field wins), add the unique key, and give the short columns room for long notes.
function consult_fix_dental_notes(PDO $pdo): void {
    if ($pdo->inTransaction()) return;
    schema_once('dental_notes_unique', function () use ($pdo) {
        if (!$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dental_consultations'")->fetchColumn()) return;
        $cols = ['history_present_illness', 'family_social', 'extra_oral', 'intra_oral', 'investigation', 'medical_notes'];
        $groups = $pdo->query("SELECT visit_id, department_id FROM dental_consultations GROUP BY visit_id, department_id HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_ASSOC);
        $rows = $pdo->prepare("SELECT * FROM dental_consultations WHERE visit_id <=> ? AND department_id <=> ? ORDER BY id");
        foreach ($groups as $g) {
            $rows->execute([$g['visit_id'], $g['department_id']]);
            $all = $rows->fetchAll(PDO::FETCH_ASSOC);
            if (count($all) < 2) continue;
            $keep = $all[0]; $merged = [];
            foreach ($all as $r) foreach ($cols as $c) if (array_key_exists($c, $r) && trim((string)$r[$c]) !== '') $merged[$c] = $r[$c];
            $pdo->beginTransaction();
            if ($merged) $pdo->prepare("UPDATE dental_consultations SET " . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($merged))) . " WHERE id = ?")
                ->execute(array_merge(array_values($merged), [(int)$keep['id']]));
            $pdo->prepare("DELETE FROM dental_consultations WHERE visit_id <=> ? AND department_id <=> ? AND id <> ?")->execute([$g['visit_id'], $g['department_id'], (int)$keep['id']]);
            $pdo->commit();
        }
        $have = $pdo->query("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dental_consultations'")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['extra_oral', 'intra_oral', 'investigation'] as $c) if (isset($have[$c]) && strtolower($have[$c]) === 'varchar') $pdo->exec("ALTER TABLE dental_consultations MODIFY `$c` TEXT NULL");
        $uq = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='dental_consultations' AND INDEX_NAME='uq_dental_visit_dept'")->fetchColumn();
        if (!$uq) $pdo->exec("ALTER TABLE dental_consultations ADD UNIQUE KEY uq_dental_visit_dept (visit_id, department_id)");
    });
}
// Consultation notes: Antecedents and Complement d'anamnese (after Past medical history). Added once.
function consult_ensure_anamnesis_columns(PDO $pdo): void {
    if ($pdo->inTransaction()) return;
    schema_once('consult_anamnesis_cols', function () use ($pdo) {
        foreach (['antecedents', 'complement_anamnese'] as $col) {
            $has = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='consultations' AND COLUMN_NAME=?");
            $has->execute([$col]);
            if (!$has->fetchColumn()) $pdo->exec("ALTER TABLE consultations ADD COLUMN `$col` TEXT NULL AFTER `history`");
        }
    });
    // Echographic (after Physical examination): its own marker, the one above is already done on installed systems
    schema_once('consult_echographic_col', function () use ($pdo) {
        if (!$pdo->query("SHOW COLUMNS FROM consultations LIKE 'echographic'")->fetch()) $pdo->exec("ALTER TABLE consultations ADD COLUMN echographic TEXT NULL AFTER examination");
    });
}

function consult_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    schema_once('consult_schema', function () use ($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS diagnosis_recurrence_flags (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        visit_id INT NOT NULL,
        diagnosis VARCHAR(255) NOT NULL,
        occurrences INT NOT NULL DEFAULT 0,
        window_days INT NOT NULL DEFAULT 30,
        action ENUM('referred','transferred','justified') NOT NULL,
        justification TEXT NULL,
        user_id INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_drf_patient (patient_id), KEY idx_drf_visit (visit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // who gave the treatment (nurse performance report)
    $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='emergency_treatments' AND COLUMN_NAME='administered_by'")->fetchColumn();
    $tbl = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='emergency_treatments'")->fetchColumn();
    if ($tbl && !$has) $pdo->exec("ALTER TABLE emergency_treatments ADD COLUMN administered_by INT NULL");
    });
    // Dental chart + treatment plans (simple tables). Created once.
    schema_once('dental_schema', function () use ($pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS dental_tooth_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id INT NOT NULL, visit_id INT NULL,
            tooth VARCHAR(4) NOT NULL, surface VARCHAR(10) NOT NULL DEFAULT '',
            cond VARCHAR(24) NOT NULL, notes VARCHAR(255) NULL,
            recorded_by INT NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_dtr_patient (patient_id, tooth)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS dental_treatment_plans (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id INT NOT NULL, visit_id INT NULL, title VARCHAR(200) NOT NULL,
            status ENUM('proposed','approved','in_progress','completed','cancelled') NOT NULL DEFAULT 'proposed',
            created_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_dtp_patient (patient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS dental_plan_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            plan_id INT NOT NULL, service_id INT NULL, procedure_name VARCHAR(255) NOT NULL,
            tooth VARCHAR(40) NOT NULL DEFAULT '', stage INT NOT NULL DEFAULT 1, est_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            status ENUM('planned','done','cancelled') NOT NULL DEFAULT 'planned',
            done_visit_id INT NULL, done_at DATETIME NULL,
            KEY idx_dpi_plan (plan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    });
    // Dental plan item <-> the invoice line that bills it (done only once that invoice is paid)
    schema_once('dental_schema2', function () use ($pdo) {
        if (!$pdo->query("SHOW COLUMNS FROM dental_plan_items LIKE 'invoice_item_id'")->fetch())
            $pdo->exec("ALTER TABLE dental_plan_items ADD COLUMN invoice_item_id INT NULL, ADD KEY idx_dpi_inv (invoice_item_id)");
    });
    // Dental tariff repair (Final Tariff Tables FEB2026): DENT-031/033 were loaded without group prices and with one flat facility price; DENT-050 is "per arch".
    $dfix = $pdo->prepare("UPDATE service_catalog SET secondary_health_facility=?, tertiary_health_facility=?, price_public=?, price_private=?, price_non_insured=? WHERE rhic=? AND price_public IS NULL");
    $dfix->execute([34951, 36597, 33377, 36513, 18257, 'RHIC-DENT-031']);
    $dfix->execute([33748, 35829, 32173, 35205, 17602, 'RHIC-DENT-033']);
    $pdo->exec("UPDATE service_catalog SET procedure_name='Wire splinting per arch' WHERE rhic='RHIC-DENT-050' AND procedure_name LIKE '%per quadrant'");
    // The two dental X-ray services go through Imaging (so they can carry an image). Only these two names, only while still under Dentistry.
    $pdo->exec("UPDATE service_catalog SET speciality='Imaging - Dental X-ray'
        WHERE speciality LIKE 'Dentist%' AND (LOWER(TRIM(procedure_name)) LIKE 'panoramic dental radiograph%' OR LOWER(TRIM(procedure_name)) LIKE 'intra%oral%peri%apical%x-ray%')");
}

/** medical_orders.department_id: which department of the visit placed the order (NULL = the visit's main department). */
function consult_ensure_order_dept(PDO $pdo): void {
    schema_once('order_dept', function () use ($pdo) {
        if (!$pdo->query("SHOW COLUMNS FROM medical_orders LIKE 'department_id'")->fetch())
            $pdo->exec("ALTER TABLE medical_orders ADD COLUMN department_id INT NULL");
    });
}

function recurrence_setting(PDO $pdo, string $key, int $default): int {
    try {
        $s = $pdo->prepare("SELECT setting_value FROM hospital_settings WHERE setting_key=? LIMIT 1");
        $s->execute([$key]);
        $v = (int)$s->fetchColumn();
        return $v > 0 ? $v : $default;
    } catch (Throwable $e) { return $default; }
}

/** Completed consultations (and admission requests) of this patient with the same diagnosis tag inside the window, excluding the current visit. */
function recurrence_count(PDO $pdo, int $patientId, string $tag, int $excludeVisitId = 0): array {
    $threshold = recurrence_setting($pdo, 'diag_recurrence_threshold', 4);
    $window = recurrence_setting($pdo, 'diag_recurrence_window_days', 30);
    $tag = trim($tag);
    $count = 0;
    if ($patientId && $tag !== '') {
        $s = $pdo->prepare("SELECT COUNT(*) FROM consultations
            WHERE patient_id=? AND status='completed' AND visit_id<>? AND completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
              AND FIND_IN_SET(LOWER(?), LOWER(REPLACE(diagnosis, ', ', ','))) > 0");
        $s->execute([$patientId, $excludeVisitId, $window, $tag]);
        $count = (int)$s->fetchColumn();
        try {
            $col = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admission_requests' AND COLUMN_NAME IN ('created_at','requested_at') LIMIT 1")->fetchColumn();
            if ($col) {
                $a = $pdo->prepare("SELECT COUNT(*) FROM admission_requests
                    WHERE patient_id=? AND visit_id<>? AND `$col` >= DATE_SUB(NOW(), INTERVAL ? DAY) AND LOWER(diagnosis) LIKE LOWER(?)");
                $a->execute([$patientId, $excludeVisitId, $window, '%' . $tag . '%']);
                $count += (int)$a->fetchColumn();
            }
        } catch (Throwable $e) {}
    }
    // +1 for the visit being treated now
    return ['count' => $count + 1, 'threshold' => $threshold, 'window_days' => $window, 'triggered' => ($count + 1) >= $threshold];
}

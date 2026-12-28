<?php
// handlers/surgery/workflow.php: the Surgery <-> Anaesthesia patient flow (F1..F12), shared by
// registry.php (registers), documents/medical-documents.php (printable forms) and flow.php (case page).
// Only F1 is a register entry (surgery_registry); every other step is a printable form saved in medical_documents.
// A case is the case_ref made when F1 is saved. A step is "signed" when someone presses Sign on the case page.
// Rules: gates (sxw_gate), refusal stops the case, a signed register entry is locked, a correction (amend) keeps the old copy.

// step => [label, form kind, store (reg = surgery_registry, doc = medical_documents), steps that must be signed first, page file, sub, "part done" field]
const SXW_STEPS = [
    'F1'  => ['Surgical appointment',                 'nmc_sur_01',  'reg', [],                     'surgery-before.php',     'registration',          ''],
    'F2'  => ['Admission',                            'nmc_sur_16',  'doc', [],                     'surgery-before.php',     'admission',             ''],
    'F3'  => ['Consent for surgery',                  'nmc_sur_03',  'doc', [],                     'surgery-before.php',     'surgical-consent',      ''],
    'F4'  => ['Pre-anesthesia visit',                 'nmc_ana_02',  'doc', [],                     'surgery-anaesthesia.php', 'pre-anaesthesia',       ''],
    'F5'  => ['Consent for anesthesia',               'nmc_ana_01',  'doc', [],                     'surgery-anaesthesia.php', 'anaesthesia-consent',   ''],
    'F6A' => ['WHO checklist: sign in',               'nmc_sur_05',  'doc', ['F3', 'F4', 'F5'],     'surgery-before.php',     'who-checklist',         'in_time'],
    'F7'  => ['Intraoperative anesthesia follow-up',  'nmc_ana_03',  'doc', [],                     'surgery-anaesthesia.php', 'anaesthesia-record',    ''],
    'F6B' => ['WHO checklist: time out',              'nmc_sur_05',  'doc', ['F6A'],                'surgery-before.php',     'who-checklist',         'to_time'],
    'F6C' => ['WHO checklist: sign out',              'nmc_sur_05',  'doc', ['F6B'],                'surgery-before.php',     'who-checklist',         'out_time'],
    'F8'  => ['Surgical protocol note',               'nmc_sur_06',  'doc', [],                     'surgery-during.php',     'operation-note',        ''],
    'F9'  => ['Handover: operating room to PACU',     'nmc_ana_05',  'doc', ['F6C'],                'surgery-during.php',     'theatre-pacu-handover', ''],
    'F10' => ['PACU follow-up',                       'nmc_pacu_01', 'doc', ['F6C'],                'surgery-pacu.php',       'pacu-observations',     ''],
    'F11' => ['Handover: PACU to hospitalization',    'nmc_pacu_03', 'doc', ['F10'],                'surgery-pacu.php',       'pacu-ward-handover',    ''],
    'F12' => ['Discharge',                            'nmc_sur_11',  'doc', ['F10', 'F11'],         'surgery-postop.php',     'discharge-summary',     ''],
];

function sxw_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS surgery_case_steps (
        id INT AUTO_INCREMENT PRIMARY KEY,
        case_ref VARCHAR(30) NOT NULL,
        step VARCHAR(10) NOT NULL,            -- F1..F12, or STOP (patient refused) / OVERRIDE (emergency gate override)
        form_id INT NULL, reason TEXT NULL,
        user_id INT NULL, user_name VARCHAR(150) NOT NULL DEFAULT '',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_case_step (case_ref, step)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS surgery_step_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        case_ref VARCHAR(30) NOT NULL, step VARCHAR(10) NOT NULL,
        action VARCHAR(20) NOT NULL,          -- sign / amend / refuse / resume / override / ack
        reason TEXT NULL, snapshot LONGTEXT NULL,   -- amend: the form as it was when it was signed
        user_id INT NULL, user_name VARCHAR(150) NOT NULL DEFAULT '',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_case (case_ref)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS surgery_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        case_ref VARCHAR(30) NOT NULL, to_dept VARCHAR(20) NOT NULL,   -- anesthesia / surgery
        message VARCHAR(255) NOT NULL, patient_name VARCHAR(150) NOT NULL DEFAULT '',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        ack_by VARCHAR(150) NULL, ack_at TIMESTAMP NULL DEFAULT NULL,
        KEY idx_open (to_dept, ack_at), KEY idx_case (case_ref)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function sxw_user(PDO $pdo): array {
    $id = (int)($_SESSION['user_id'] ?? 0); $name = '';
    if ($id) { $q = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE id = ?"); $q->execute([$id]); $name = trim((string)$q->fetchColumn()); }
    return [$id, $name ?: (string)($_SESSION['user_name'] ?? $_SESSION['username'] ?? 'unknown')];
}

function sxw_log(PDO $pdo, string $case, string $step, string $action, ?string $reason = null, ?string $snapshot = null): void {
    [$uid, $un] = sxw_user($pdo);
    $pdo->prepare("INSERT INTO surgery_step_log (case_ref, step, action, reason, snapshot, user_id, user_name) VALUES (?,?,?,?,?,?,?)")->execute([$case, $step, $action, $reason, $snapshot, $uid ?: null, $un]);
}

// the latest saved copy of a step's form for a case: ['id', 'data', 'at'] or null
function sxw_form(PDO $pdo, string $step, string $case): ?array {
    [, $kind, $store] = SXW_STEPS[$step];
    if ($store === 'reg') $q = $pdo->prepare("SELECT id, data, COALESCE(updated_at, created_at) at FROM surgery_registry WHERE kind = ? AND case_ref = ? ORDER BY id DESC LIMIT 1");
    else $q = $pdo->prepare("SELECT id, document_data data, created_at at FROM medical_documents WHERE document_type = ? AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$.case_ref')) = ? ORDER BY id DESC LIMIT 1");
    $q->execute([$kind, $case]); $r = $q->fetch();
    if (!$r) return null;
    $r['data'] = json_decode((string)$r['data'], true) ?: [];
    return $r;
}

// case_ref for a save: the one sent, else the patient's latest F1 (the form carries it by autofill; this covers a blank one)
function sxw_case(PDO $pdo, string $case, string $patient): string {
    $case = trim($case); if ($case !== '' || trim($patient) === '') return $case;
    $q = $pdo->prepare("SELECT case_ref FROM surgery_registry WHERE kind = 'nmc_sur_01' AND patient_name = ? AND case_ref <> '' ORDER BY id DESC LIMIT 1");
    $q->execute([trim($patient)]); return (string)$q->fetchColumn();
}

function sxw_signed(PDO $pdo, string $case): array {   // step => row, includes STOP / OVERRIDE
    $q = $pdo->prepare("SELECT * FROM surgery_case_steps WHERE case_ref = ?"); $q->execute([$case]);
    $o = []; foreach ($q->fetchAll() as $r) $o[$r['step']] = $r; return $o;
}

function sxw_emergency(PDO $pdo, string $case): bool {
    $r = $pdo->prepare("SELECT data FROM surgery_registry WHERE kind = 'nmc_sur_01' AND case_ref = ? ORDER BY id LIMIT 1"); $r->execute([$case]);
    $d = json_decode((string)$r->fetchColumn(), true) ?: [];
    return strcasecmp(trim((string)($d['priority'] ?? '')), 'Emergency') === 0;
}

// null when step may go ahead, else the reason it is blocked
function sxw_gate(PDO $pdo, string $case, string $step): ?string {
    $s = sxw_signed($pdo, $case);
    if (isset($s['STOP'])) return 'Case stopped: ' . ($s['STOP']['reason'] ?: 'patient refused') . '. Resume the case on the Case Flow page first.';
    if (isset($s['OVERRIDE'])) return null;
    $need = array_values(array_filter(SXW_STEPS[$step][3], fn($p) => !isset($s[$p])));
    if (!$need) return null;
    return 'Not allowed yet: ' . implode(', ', array_map(fn($p) => "$p " . SXW_STEPS[$p][0], $need)) . ' must be signed first on the Case Flow page.'
        . (sxw_emergency($pdo, $case) ? ' This is an emergency case: an override with a reason is possible there.' : '');
}

// called by both save paths before a gated form is saved. Returns an error message or null.
function sxw_check_save(PDO $pdo, string $kind, string $case, string $patient): ?string {
    $first = null; foreach (SXW_STEPS as $c => $d) if ($d[1] === $kind) { $first = $c; break; }
    if ($first === null || !SXW_STEPS[$first][3]) return null;           // not a gated form
    $case = sxw_case($pdo, $case, $patient);
    if ($case === '') return 'This form needs a case: save the Surgical Appointment (F1) for this patient first, then pick the patient so the case reference fills in.';
    return sxw_gate($pdo, $case, $first);
}

// a saved copy is locked once a step of its form was signed on that copy (or on a newer one): edit and delete are refused, Amend unlocks
function sxw_locked(PDO $pdo, string $kind, string $case, int $id = 0): bool {
    if ($case === '') return false;
    $codes = array_keys(array_filter(SXW_STEPS, fn($d) => $d[1] === $kind));
    if (!$codes) return false;
    $q = $pdo->prepare("SELECT 1 FROM surgery_case_steps WHERE case_ref = ? AND step IN (" . implode(',', array_fill(0, count($codes), '?')) . ") AND form_id >= ? LIMIT 1");
    $q->execute(array_merge([$case], $codes, [$id])); return (bool)$q->fetchColumn();
}

function sxw_alert(PDO $pdo, string $case, string $dept, string $msg, string $patient): void {
    $pdo->prepare("INSERT INTO surgery_alerts (case_ref, to_dept, message, patient_name) VALUES (?,?,?,?)")->execute([$case, $dept, mb_substr($msg, 0, 255), mb_substr($patient, 0, 150)]);
}

// a saved refusal / withdrawal of consent form (NMC-SUR-04) stops the case and alerts the surgeon
function sxw_refusal_saved(PDO $pdo, string $case, string $patient): void {
    if ($case === '' || isset(sxw_signed($pdo, $case)['STOP'])) return;
    [$uid, $un] = sxw_user($pdo);
    $pdo->prepare("INSERT INTO surgery_case_steps (case_ref, step, reason, user_id, user_name) VALUES (?,?,?,?,?)")->execute([$case, 'STOP', 'Refusal / withdrawal of consent recorded', $uid ?: null, $un]);
    sxw_alert($pdo, $case, 'surgery', 'Patient refused / withdrew consent. Case stopped.', $patient);
}

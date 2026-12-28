<?php
// handlers/obgyn/workflow.php: Obstetrics & Gynecology rules, shared by documents/medical-documents.php (form save) and obgyn.php (worklist, context).
// The 12 forms are saved in medical_documents as nmc_obg_01 .. nmc_obg_12. Obstetrics follows one pregnancy (obgyn_pregnancies):
// booked (Form 01) -> admitted (03) -> delivered (04) -> closed (06). Gynecology is a patient episode (07 .. 12) with no extra table.
// Rules run only when a form is SUBMITTED (drafts are free), and every one is idempotent: saving or printing twice never makes a second
// pregnancy, admission, newborn or surgery case. An emergency never waits for routine forms (gates are skipped).
require_once __DIR__ . '/../surgery/workflow.php';

function obg_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS obgyn_pregnancies (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pregnancy_no VARCHAR(20) NOT NULL DEFAULT '',
        patient_id INT NOT NULL, patient_name VARCHAR(150) NOT NULL DEFAULT '', patient_no VARCHAR(50) NOT NULL DEFAULT '',
        lmp DATE NULL, edd DATE NULL,
        risk VARCHAR(20) NOT NULL DEFAULT '', alert VARCHAR(120) NOT NULL DEFAULT '',
        status ENUM('active','unbooked','admitted','delivered','closed') NOT NULL DEFAULT 'active',
        admission_no VARCHAR(30) NOT NULL DEFAULT '', delivery_id VARCHAR(30) NOT NULL DEFAULT '',
        newborn_patient_id INT NULL, newborn_no VARCHAR(50) NOT NULL DEFAULT '', surgery_case_ref VARCHAR(30) NOT NULL DEFAULT '',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id), KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS obgyn_links (
        link_key VARCHAR(120) NOT NULL PRIMARY KEY, case_ref VARCHAR(30) NOT NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function obg_num(string $type): int { return preg_match('/^nmc_obg_(\d{2})$/', $type, $m) ? (int)$m[1] : 0; }

// the patient a form belongs to: the picked id, else the MRN, else the exact name
function obg_patient(PDO $pdo, array $d): ?array {
    $try = [];
    if ((int)($d['_pid'] ?? 0)) $try[] = ["SELECT * FROM patients WHERE id = ?", (int)$d['_pid']];
    if (trim((string)($d['hf'] ?? '')) !== '') $try[] = ["SELECT * FROM patients WHERE patient_no = ?", trim((string)$d['hf'])];
    if (trim((string)($d['name'] ?? '')) !== '') $try[] = ["SELECT * FROM patients WHERE CONCAT(first_name, ' ', last_name) = ? ORDER BY id LIMIT 1", trim((string)$d['name'])];
    foreach ($try as [$sql, $v]) { $q = $pdo->prepare($sql); $q->execute([$v]); if ($r = $q->fetch()) return $r; }
    return null;
}

function obg_open_preg(PDO $pdo, int $pid): ?array {
    $q = $pdo->prepare("SELECT * FROM obgyn_pregnancies WHERE patient_id = ? AND status <> 'closed' ORDER BY id DESC LIMIT 1");
    $q->execute([$pid]); return $q->fetch() ?: null;
}

function obg_emergency(PDO $pdo, array $d): bool {
    if (strcasecmp(trim((string)($d['emergency'] ?? '')), 'Yes') === 0) return true;
    if ((int)($d['visit_id'] ?? 0)) { $q = $pdo->prepare("SELECT visit_type FROM visits WHERE id = ?"); $q->execute([(int)$d['visit_id']]); return $q->fetchColumn() === 'emergency'; }
    return false;
}

// latest SUBMITTED copy of a form for a patient: ['id', 'reference_no', 'data'] or null
function obg_last_doc(PDO $pdo, string $type, int $pid): ?array {
    $q = $pdo->prepare("SELECT id, reference_no, document_data FROM medical_documents WHERE document_type = ?
        AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._pid')) = ? AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._status')) = 'submitted' ORDER BY id DESC LIMIT 1");
    $q->execute([$type, (string)$pid]); $r = $q->fetch();
    if (!$r) return null;
    return ['id' => (int)$r['id'], 'reference_no' => $r['reference_no'], 'data' => json_decode((string)$r['document_data'], true) ?: []];
}

// null when the form may be submitted, else why not
function obg_gate(PDO $pdo, string $type, array $d, ?array $pt): ?string {
    $n = obg_num($type); if (!$n) return null;
    if (!$pt) return 'Pick the patient from the list so this form is linked to the patient file.';
    if (obg_emergency($pdo, $d)) return null;
    $p = obg_open_preg($pdo, (int)$pt['id']);
    if ($n === 2 && !$p) return 'No pregnancy is registered for this patient: submit Form 01 (Pregnancy Registration) first.';
    if ($n === 4 && (!$p || $p['admission_no'] === '')) return 'Form 03 (Maternity Admission) must be submitted before the delivery. In an emergency set "Emergency case" to Yes.';
    if (($n === 5 || $n === 6) && (!$p || $p['delivery_id'] === '')) return 'Form 04 (Delivery) must be submitted before this form. In an emergency set "Emergency case" to Yes.';
    if ($n === 11 && !obg_last_doc($pdo, 'nmc_obg_10', (int)$pt['id'])) return 'Form 10 (Procedure & Surgery Record) must be submitted before post-procedure monitoring. In an emergency set "Emergency case" to Yes.';
    return null;
}

function obg_ensure_preg(PDO $pdo, array $pt, string $status = 'unbooked'): array {
    if ($p = obg_open_preg($pdo, (int)$pt['id'])) return $p;
    $pdo->prepare("INSERT INTO obgyn_pregnancies (patient_id, patient_name, patient_no, status) VALUES (?,?,?,?)")
        ->execute([$pt['id'], trim($pt['first_name'] . ' ' . $pt['last_name']), $pt['patient_no'], $status]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE obgyn_pregnancies SET pregnancy_no = ? WHERE id = ?")->execute([sprintf('PRG-%04d', $id), $id]);
    return obg_open_preg($pdo, (int)$pt['id']);
}

function obg_date($v): ?string { $v = substr(trim((string)$v), 0, 10); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null; }

// the baby is a patient of its own, linked to the mother's pregnancy / delivery (same number format as Add Patient)
function obg_newborn(PDO $pdo, array $mother, array $d): array {
    $gender = ['Male' => 'male', 'Female' => 'female'][trim((string)($d['nb_sex'] ?? ''))] ?? 'other';
    $dob = obg_date($d['nb_birth_at'] ?? '') ?: obg_date($d['deliv_date'] ?? '') ?: date('Y-m-d');
    if ($dob > date('Y-m-d')) $dob = date('Y-m-d');
    for ($try = 0; $try < 5; $try++) {
        $prefix = 'PAT-' . date('Ymd') . '-';
        $q = $pdo->prepare("SELECT patient_no FROM patients WHERE patient_no LIKE ? ORDER BY patient_no DESC LIMIT 1"); $q->execute([$prefix . '%']);
        $no = $prefix . str_pad(((int)substr((string)$q->fetchColumn(), -4)) + 1, 4, '0', STR_PAD_LEFT);
        try {
            $pdo->prepare("INSERT INTO patients (patient_no, first_name, last_name, date_of_birth, gender, nationality, tariff_category, phone, address, next_of_kin, kin_relationship,
                    status, registered_by, province_id, district_id, sector_id, cell_id, village_id, country, residence_zone, notes)
                VALUES (?,?,?,?,?,?,?,?,?,?,?, 'active', ?,?,?,?,?,?,?,?,?)")
                ->execute([$no, trim((string)($d['nb_name'] ?? '')) ?: 'Baby', $mother['last_name'], $dob, $gender, $mother['nationality'], $mother['tariff_category'], (string)$mother['phone'], $mother['address'],
                    trim($mother['first_name'] . ' ' . $mother['last_name']), 'Mother', $_SESSION['user_id'] ?? null,
                    $mother['province_id'], $mother['district_id'], $mother['sector_id'], $mother['cell_id'], $mother['village_id'], $mother['country'], $mother['residence_zone'],
                    'Newborn of ' . $mother['patient_no'] . ' (Obstetrics delivery record)']);
            return ['id' => (int)$pdo->lastInsertId(), 'no' => $no];
        } catch (PDOException $e) { if ($e->getCode() !== '23000') throw $e; }   // number taken by someone else a moment ago: next one
    }
    throw new RuntimeException('Could not number the newborn');
}

// open a case in the existing Surgery & Anaesthesia flow (same entry as a saved Surgical Appointment); once per link key
function obg_open_surgery(PDO $pdo, string $key, array $pt, array $data): string {
    $q = $pdo->prepare("SELECT case_ref FROM obgyn_links WHERE link_key = ?"); $q->execute([$key]);
    if ($c = $q->fetchColumn()) return (string)$c;
    sxw_schema($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS surgery_registry (
        id INT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(30) NOT NULL, case_ref VARCHAR(30) NOT NULL DEFAULT '', patient_name VARCHAR(150) NOT NULL, patient_no VARCHAR(50) NOT NULL DEFAULT '',
        data LONGTEXT NOT NULL, created_by INT NULL, created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NULL DEFAULT NULL,
        KEY idx_kind (kind), KEY idx_case (case_ref), KEY idx_patient (patient_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $name = trim($pt['first_name'] . ' ' . $pt['last_name']);
    $data += ['name' => $name, 'hf' => $pt['patient_no'], 'sex' => $pt['gender'] === 'male' ? 'M' : 'F', 'allergies' => (string)$pt['allergies']];
    $pdo->prepare("INSERT INTO surgery_registry (kind, case_ref, patient_name, patient_no, data, created_by) VALUES ('nmc_sur_01','',?,?,?,?)")
        ->execute([$name, $pt['patient_no'], json_encode($data, JSON_UNESCAPED_UNICODE), $_SESSION['user_id'] ?? null]);
    $id = (int)$pdo->lastInsertId();
    $case = sprintf('CASE-%s-%04d', date('Ymd'), $id); $data['case_ref'] = $case;
    $pdo->prepare("UPDATE surgery_registry SET case_ref = ?, data = ? WHERE id = ?")->execute([$case, json_encode($data, JSON_UNESCAPED_UNICODE), $id]);
    sxw_alert($pdo, $case, 'anesthesia', 'Surgery booked from Obstetrics & Gynecology: ' . trim((string)($data['procedure'] ?? '')) . ' (' . trim((string)($data['priority'] ?? '')) . '). Please confirm receipt.', $name);
    $pdo->prepare("INSERT INTO obgyn_links (link_key, case_ref) VALUES (?,?)")->execute([$key, $case]);
    return $case;
}

// side effects of a SUBMITTED form. Fills the ids into $d and returns them so the screen can show them.
function obg_apply(PDO $pdo, string $type, string $ref, array &$d, array $pt): array {
    $n = obg_num($type); $pid = (int)$pt['id'];
    $d['_pid'] = $pid; if (trim((string)($d['hf'] ?? '')) === '') $d['hf'] = $pt['patient_no'];
    if ($n <= 6) {
        $p = ($n === 1 || $n === 2 || $n === 3 || $n === 4) ? obg_ensure_preg($pdo, $pt, $n === 1 ? 'active' : 'unbooked') : obg_open_preg($pdo, $pid);
        if ($p) {
            $set = []; $par = [];
            $upd = function (string $col, $v) use (&$set, &$par, &$p) { $set[] = "$col = ?"; $par[] = $v; $p[$col] = $v; };
            if ($n === 1) {
                $lmp = obg_date($d['lmp'] ?? '');
                if ($lmp) { $upd('lmp', $lmp); $upd('edd', obg_date($d['edd'] ?? '') ?: date('Y-m-d', strtotime($lmp . ' +280 days'))); }
                if (in_array($p['status'], ['unbooked'], true)) $upd('status', 'active');
                $risk = trim((string)($d['risk'] ?? '')); if ($risk !== '') $upd('risk', $risk);
                $upd('alert', $risk === 'High' ? 'High-risk pregnancy' : '');
            }
            if ($n === 2) {
                if (trim((string)($d['anc_no'] ?? '')) === '') {
                    $q = $pdo->prepare("SELECT COUNT(*) FROM medical_documents WHERE document_type = 'nmc_obg_02' AND reference_no <> ?
                        AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$.pregnancy_id')) = ? AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._status')) = 'submitted'");
                    $q->execute([$ref, $p['pregnancy_no']]); $d['anc_no'] = (string)((int)$q->fetchColumn() + 1);
                }
            }
            if ($n === 3) {
                if ($p['admission_no'] === '') $upd('admission_no', documentNextReference($pdo, 'ADM', date('Ymd')));
                if (in_array($p['status'], ['active', 'unbooked'], true)) $upd('status', 'admitted');
                foreach ((array)($d['labour'] ?? []) as $r) if (!empty($r['concern'])) { $upd('alert', 'Clinical concern in labour'); break; }
            }
            if ($n === 4) {
                if ($p['delivery_id'] === '') $upd('delivery_id', documentNextReference($pdo, 'DEL', date('Ymd')));
                if (in_array($p['status'], ['active', 'unbooked', 'admitted'], true)) $upd('status', 'delivered');
                if (!$p['newborn_patient_id'] && (trim((string)($d['nb_sex'] ?? '')) !== '' || trim((string)($d['nb_weight'] ?? '')) !== '')) {
                    $nb = obg_newborn($pdo, $pt, $d); $upd('newborn_patient_id', $nb['id']); $upd('newborn_no', $nb['no']);
                }
                if (trim((string)($d['apgar5'] ?? '')) !== '' && (float)$d['apgar5'] < 7) $upd('alert', 'Newborn APGAR below 7');
                if (($d['deliv_type'] ?? '') === 'C-section') {
                    $case = obg_open_surgery($pdo, 'surg:preg:' . $p['pregnancy_no'], $pt, [
                        'procedure' => 'Caesarean section', 'diagnosis' => trim((string)($d['deliv_indication'] ?? '')) ?: 'Obstetric delivery', 'priority' => ($d['emergency'] ?? '') === 'Yes' ? 'Emergency' : 'Urgent',
                        'proc_date' => obg_date($d['deliv_date'] ?? '') ?: date('Y-m-d'), 'visit_no' => (string)($d['visit_no'] ?? ''), 'source' => "Obstetrics Form 04 $ref"]);
                    $upd('surgery_case_ref', $case);
                }
            }
            if ($n === 6) $upd('status', 'closed');
            if ($set) $pdo->prepare("UPDATE obgyn_pregnancies SET " . implode(', ', $set) . " WHERE id = ?")->execute(array_merge($par, [$p['id']]));
            $d['pregnancy_id'] = $p['pregnancy_no'];
            if ($p['admission_no'] !== '') $d['admission_no'] = $p['admission_no'];
            if ($p['delivery_id'] !== '') $d['delivery_id'] = $p['delivery_id'];
            if ($p['newborn_no'] !== '') $d['newborn_id'] = $p['newborn_no'];
            if ($p['surgery_case_ref'] !== '') $d['surgery_case_ref'] = $p['surgery_case_ref'];
        }
    }
    if ($n === 7 && trim((string)($d['consult_id'] ?? '')) === '') $d['consult_id'] = $ref;
    if ($n === 10) {
        if (trim((string)($d['procedure_id'] ?? '')) === '') $d['procedure_id'] = $ref;
        $proc = trim((string)($d['procedure'] ?? ''));
        if (($d['surgery_status'] ?? '') === 'Approved' && $proc !== '')
            $d['surgery_case_ref'] = obg_open_surgery($pdo, 'surg:gyn:' . $pid . ':' . md5(mb_strtolower($proc) . '|' . ($d['sched_date'] ?? '')), $pt, [
                'procedure' => $proc, 'diagnosis' => trim((string)($d['diagnosis'] ?? '')), 'priority' => ($d['priority'] ?? '') ?: 'Elective', 'surgeon' => (string)($d['surgeon'] ?? ''),
                'asst' => (string)($d['assistant'] ?? ''), 'anaesthetist' => (string)($d['anaesthetist'] ?? ''), 'proc_date' => obg_date($d['sched_date'] ?? '') ?: '', 'visit_no' => (string)($d['visit_no'] ?? ''),
                'ward' => 'Gynecology', 'source' => "Gynecology Form 10 $ref"]);
    }
    $out = [];
    foreach (['_pid', 'hf', 'pregnancy_id', 'anc_no', 'admission_no', 'delivery_id', 'newborn_id', 'surgery_case_ref', 'consult_id', 'procedure_id'] as $k) if (isset($d[$k]) && $d[$k] !== '') $out[$k] = $d[$k];
    return $out;
}

// what a form can fill in by itself once the patient is picked (empty fields only; the screen never overwrites typing)
function obg_prefill(PDO $pdo, int $pid): array {
    $q = $pdo->prepare("SELECT * FROM patients WHERE id = ?"); $q->execute([$pid]); $pt = $q->fetch();
    if (!$pt) return [];
    $o = ['hf' => $pt['patient_no'], 'mother_id' => $pt['patient_no'], 'blood_group' => (string)$pt['blood_group'], 'phone' => (string)$pt['phone']];
    if ($p = obg_open_preg($pdo, $pid)) {
        $o += ['pregnancy_id' => $p['pregnancy_no'], 'lmp' => (string)$p['lmp'], 'edd' => (string)$p['edd'], 'admission_no' => $p['admission_no'], 'delivery_id' => $p['delivery_id'], 'newborn_id' => $p['newborn_no']];
        $c = $pdo->prepare("SELECT COUNT(*) FROM medical_documents WHERE document_type = 'nmc_obg_02' AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$.pregnancy_id')) = ? AND JSON_UNQUOTE(JSON_EXTRACT(document_data, '$._status')) = 'submitted'");
        $c->execute([$p['pregnancy_no']]); $o['anc_no'] = (string)((int)$c->fetchColumn() + 1);
        if ($a = obg_last_doc($pdo, 'nmc_obg_03', $pid)) $o['adm_date'] = substr((string)($a['data']['admit_at'] ?? ''), 0, 10);
        if ($dl = obg_last_doc($pdo, 'nmc_obg_04', $pid)) {
            $x = $dl['data'];
            $o += ['deliv_date' => (string)($x['deliv_date'] ?? ''), 'outcome' => trim((string)($x['deliv_type'] ?? '') . ' delivery'), 'birth_wt' => (string)($x['nb_weight'] ?? ''), 'complications' => (string)($x['complications'] ?? '')];
        }
    }
    if ($c7 = obg_last_doc($pdo, 'nmc_obg_07', $pid)) $o['consult_id'] = $c7['reference_no'];
    if ($d9 = obg_last_doc($pdo, 'nmc_obg_09', $pid)) $o += ['diagnosis' => (string)($d9['data']['diagnosis'] ?? ''), 'final_dx' => (string)($d9['data']['diagnosis'] ?? '')];
    if ($d10 = obg_last_doc($pdo, 'nmc_obg_10', $pid)) {
        $x = $d10['data'];
        $o += ['procedure_id' => $d10['reference_no'], 'procedure' => (string)($x['actual'] ?? '') ?: (string)($x['procedure'] ?? ''), 'proc_date' => (string)($x['sched_date'] ?? '') ?: (string)($x['date'] ?? '')];
        if (!empty($x['admission_no'])) $o['admission_no'] = $o['admission_no'] ?? (string)$x['admission_no'];
    }
    return array_filter($o, fn($v) => $v !== '' && $v !== null);
}

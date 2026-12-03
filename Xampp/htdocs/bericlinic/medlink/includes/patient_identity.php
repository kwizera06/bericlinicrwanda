<?php
// includes/patient_identity.php — ID type rules (National ID / Passport / No ID). Same rules as patient_identity_ui.php.

const PATIENT_NO_ID_REASONS = ['', 'Child under 16', 'Forgot / lost ID', 'Emergency / unconscious patient', 'Other'];

/**
 * Validates the identity part of a registration ($before = null) or an edit, and normalises $input['national_id'].
 * Returns the id_type / no_id_reason to save, or null to leave those columns as they are.
 * Callers that send no id_type (e.g. emergency unknown patient) keep the old behaviour.
 * An ID saved before these rules is only re-checked when it (or, for a National ID, gender / birth date) changes.
 */
function patient_identity_check(PDO $pdo, array &$input, ?array $before): ?array {
    $oldNum = trim((string)($before['national_id'] ?? ''));
    $oldMissing = $oldNum === '' || isMissingNationalId($oldNum);
    $type = (string)($input['id_type'] ?? '');

    if ($type === '') {
        if ($before && isset($input['national_id']) && trim((string)$input['national_id']) !== $oldNum) return ['id_type' => null, 'no_id_reason' => null];
        return null;
    }
    if (!in_array($type, ['national_id', 'passport', 'none'], true)) error('Invalid ID type', 422);

    // type of the saved record (inferred for patients saved before id_type existed)
    $oldType = ($before['id_type'] ?? '') ?: ($oldMissing ? 'none' : (preg_match('/^\d{16}$/', $oldNum) ? 'national_id' : 'passport'));
    $num = trim((string)($input['national_id'] ?? ''));

    if ($type === 'none') {
        $reason = (string)($input['no_id_reason'] ?? '');
        if (!in_array($reason, PATIENT_NO_ID_REASONS, true)) error('Invalid reason for having no ID', 422);
        $input['national_id'] = ($before && $oldMissing) ? $oldNum : '0000'; // 0000 = the system's "no National ID" value
        return ['id_type' => 'none', 'no_id_reason' => $reason ?: null];
    }

    $changed = $type !== $oldType || $num !== $oldNum
        || ($type === 'national_id' && (($input['gender'] ?? '') !== ($before['gender'] ?? '') || ($input['date_of_birth'] ?? '') !== ($before['date_of_birth'] ?? '')));
    if (!$changed) return null;

    if ($type === 'national_id') {
        if (!preg_match('/^\d{16}$/', $num)) error('National ID must be exactly 16 digits', 422);
        if ($num[0] !== '1' && $num[0] !== '2') error('National ID must start with 1 or 2', 422);
        if (substr($num, 1, 4) !== substr((string)($input['date_of_birth'] ?? ''), 0, 4)) error('National ID does not match the birth year (digits 2-5)', 422);
        $digit = ['male' => '8', 'female' => '7'][$input['gender'] ?? ''] ?? null; // 'other': no gender check
        if ($digit !== null && $num[5] !== $digit) error("National ID does not match the gender (6th digit must be $digit for {$input['gender']})", 422);
    } else {
        $num = strtoupper($num);
        if (!preg_match('/^[A-Z0-9]{6,9}$/', $num)) error('Passport number must be 6 to 9 letters or digits', 422);
    }
    $input['national_id'] = $num;

    if ($before) { // registration has its own duplicate check
        $q = $pdo->prepare("SELECT patient_no FROM patients WHERE national_id = ? AND id <> ? LIMIT 1");
        $q->execute([$num, $before['id']]);
        if ($no = $q->fetchColumn()) error("A patient with National ID / Passport '{$num}' already exists (Patient No: {$no}).", 409);
    }
    return ['id_type' => $type, 'no_id_reason' => null];
}

function patient_identity_save(PDO $pdo, int $patientId, ?array $identity): void {
    if ($identity === null) return;
    $pdo->prepare("UPDATE patients SET id_type = ?, no_id_reason = ? WHERE id = ?")->execute([$identity['id_type'], $identity['no_id_reason'], $patientId]);
}

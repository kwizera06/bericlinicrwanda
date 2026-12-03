<?php
// includes/fp_visit.php — the doctor's family-planning visit record (table fp_visits, created by migrate.php step 11).
require_once __DIR__ . '/hmis_fp.php';
require_once __DIR__ . '/auth.php';

function fp_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) $ok = (bool)$pdo->query("SHOW TABLES LIKE 'fp_visits'")->fetch();
    return $ok;
}
// id of the Family Planning department (0 = none yet)
function fp_dept_id(PDO $pdo): int {
    static $id = null;
    if ($id === null) $id = (int)$pdo->query("SELECT id FROM departments WHERE code='FP' OR LOWER(name) LIKE '%family planning%' ORDER BY (code='FP') DESC, id LIMIT 1")->fetchColumn();
    return $id;
}
function fp_get(PDO $pdo, int $visitId): ?array {
    if (!fp_ready($pdo)) return null;
    $st = $pdo->prepare("SELECT * FROM fp_visits WHERE visit_id=?"); $st->execute([$visitId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
// What to pre-tick: a client with no earlier family-planning visit is a new acceptor, otherwise continuing.
function fp_suggest(PDO $pdo, int $patientId, int $visitId): string {
    if (!fp_ready($pdo)) return 'new_acceptor';
    $st = $pdo->prepare("SELECT COUNT(*) FROM fp_visits WHERE patient_id=? AND visit_id<>?"); $st->execute([$patientId, $visitId]);
    return (int)$st->fetchColumn() ? 'continuing' : 'new_acceptor';
}
// Error text, or null when the tick is valid
function fp_validate(array $in): ?string {
    $t = $in['fp_visit_type'] ?? '';
    if (!isset(FP_VISIT_TYPES[$t])) return 'Family planning: tick the visit type (new acceptor, new method, continuing or stopping) before completing';
    if ($t === 'stopping' && !isset(FP_METHODS[$in['fp_stop_method'] ?? ''])) return 'Family planning: choose which method she is stopping';
    return null;
}
// Error text when this user may not change the saved record of the visit (only the doctor who recorded it, or an admin)
function fp_deny(PDO $pdo, int $visitId, int $userId): ?string {
    $old = fp_get($pdo, $visitId);
    return $old && !isUserAdmin($pdo, $userId) && (int)$old['recorded_by'] !== $userId
        ? 'Only the doctor who recorded the family-planning visit, or an admin, can change it' : null;
}
// Create or change the record. Only the doctor who recorded it, or an admin, may change an existing one. Returns an error text or null.
function fp_save(PDO $pdo, int $visitId, int $patientId, ?int $consultId, array $in, int $userId): ?string {
    if ($e = fp_validate($in)) return $e;
    if (!fp_ready($pdo)) return 'Family planning tables are missing: run migrate.php';
    if ($e = fp_deny($pdo, $visitId, $userId)) return $e;
    $old = fp_get($pdo, $visitId);
    $type = $in['fp_visit_type'];
    $new = ['visit_type' => $type, 'stop_method' => $type === 'stopping' ? $in['fp_stop_method'] : null,
            'post_partum' => empty($in['fp_post_partum']) ? 0 : 1, 'post_abortion' => empty($in['fp_post_abortion']) ? 0 : 1];
    if ($old) {
        $pdo->prepare("UPDATE fp_visits SET visit_type=?, stop_method=?, post_partum=?, post_abortion=?, updated_by=?, consultation_id=COALESCE(?,consultation_id) WHERE id=?")
            ->execute([$new['visit_type'], $new['stop_method'], $new['post_partum'], $new['post_abortion'], $userId ?: null, $consultId, $old['id']]);
        $was = ['visit_type' => $old['visit_type'], 'stop_method' => $old['stop_method'], 'post_partum' => (int)$old['post_partum'], 'post_abortion' => (int)$old['post_abortion']];
        if ($was !== $new) { // every change is logged: who, when, from what to what
            $pdo->prepare("INSERT INTO fp_visit_log (fp_visit_id, changed_by, old_json, new_json) VALUES (?,?,?,?)")
                ->execute([$old['id'], $userId ?: null, json_encode($was), json_encode($new)]);
        }
    } else {
        $pdo->prepare("INSERT INTO fp_visits (visit_id, patient_id, consultation_id, visit_type, stop_method, post_partum, post_abortion, recorded_by) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$visitId, $patientId, $consultId, $new['visit_type'], $new['stop_method'], $new['post_partum'], $new['post_abortion'], $userId ?: null]);
    }
    return null;
}

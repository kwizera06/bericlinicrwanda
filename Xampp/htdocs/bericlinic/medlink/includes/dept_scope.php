<?php
// includes/dept_scope.php — a doctor sees only the patients of their own department (users.department_id).
// Administrators, the clinical director and every other role are not limited here.
// A visit is the department's when it is its main department, was sent to it, or was consulted there: a referred patient is shared by both.

/** null = not limited; 0 = a doctor without a department (no patients); else the doctor's department id. */
function ds_dept(PDO $pdo): ?int {
    static $memo = [];
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) return null;
    if (array_key_exists($uid, $memo)) return $memo[$uid];
    require_once __DIR__ . '/auth.php';
    if (isUserAdmin($pdo)) return $memo[$uid] = null;
    $q = $pdo->prepare("SELECT LOWER(r.slug) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? UNION SELECT LOWER(role) FROM users WHERE id = ?");
    $q->execute([$uid, $uid]);
    $roles = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!array_intersect($roles, ['doctor', 'dentist']) || array_intersect($roles, ['admin', 'administrator', 'clinical_director'])) return $memo[$uid] = null;
    $q = $pdo->prepare('SELECT department_id FROM users WHERE id = ?');
    $q->execute([$uid]);
    return $memo[$uid] = (int)$q->fetchColumn();
}

/** Visits an administrator gave to this doctor (Change doctor), whatever their department. "0" when none: ready for IN (...). */
function ds_given(PDO $pdo): string {
    static $memo = [];
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (isset($memo[$uid])) return $memo[$uid];
    try {
        $ids = $pdo->query("SELECT s.visit_id FROM visit_doctor_switches s WHERE s.to_user_id = $uid
            AND NOT EXISTS (SELECT 1 FROM visit_doctor_switches x WHERE x.visit_id = s.visit_id AND x.id > s.id AND x.from_user_id = $uid)")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $ids = [];   // no switch was ever made on this database
    }
    return $memo[$uid] = implode(',', array_map('intval', $ids)) ?: '0';
}

/** SQL condition: the visit whose id is in column $col may be listed to this user ("1=1" when not limited). $visitId = the visit open now. */
function ds_sql(PDO $pdo, string $col, int $visitId = 0): string {
    $d = ds_dept($pdo);
    if ($d === null) return '1=1';
    return "($col IN (" . ds_given($pdo) . ",$visitId)" . ($d ? "
        OR $col IN (SELECT dsv.id FROM visits dsv WHERE dsv.department_id = $d)
        OR $col IN (SELECT dsh.visit_id FROM visit_department_history dsh WHERE dsh.department_id = $d AND dsh.status <> 'cancelled')
        OR $col IN (SELECT dsc.visit_id FROM consultations dsc WHERE dsc.department_id = $d)" : '') . ')';
}

/** SQL to add to a query on past consultations: only those of the doctor's own department, also inside a visit shared with another one ('' when not limited). */
function ds_own_consult(PDO $pdo, string $c = 'c'): string {
    $d = ds_dept($pdo);
    return $d === null ? '' : " AND ($c.department_id = $d OR $c.visit_id IN (" . ds_given($pdo) . '))';
}

/** May this user open the visit? $shared: also a patient now in Emergency, in a bed or on the theatre list (these services work across departments). */
function ds_can_open(PDO $pdo, int $visitId, bool $shared = false): bool {
    if (ds_dept($pdo) === null) return true;
    $q = $pdo->prepare('SELECT ' . ds_sql($pdo, 'v.id') . " OR v.department_id IS NULL"
        . ($shared ? " OR EXISTS (SELECT 1 FROM emergency_cases e WHERE e.visit_id = v.id AND e.status IN ('triage','treatment','observation','admitted'))
            OR EXISTS (SELECT 1 FROM bed_assignments b WHERE b.visit_id = v.id AND b.status = 'active')
            OR EXISTS (SELECT 1 FROM surgeries s WHERE s.visit_id = v.id AND s.status IN ('scheduled','in_progress'))" : '')
        . ' FROM visits v WHERE v.id = ?');
    $q->execute([$visitId]);
    $r = $q->fetchColumn();
    return $r === false || (bool)$r;   // unknown visit: the caller answers "not found"
}

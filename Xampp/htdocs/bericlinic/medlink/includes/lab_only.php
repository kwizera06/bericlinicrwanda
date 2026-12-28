<?php
// includes/lab_only.php — on its own because page_guard.php (through expense_schema.php) cannot be loaded together with finance_posting.php.

// Lab technicians work on lab tests only: imaging (ultrasound / X-ray) requests are not theirs to see.
// True for a lab technician who holds no role that does imaging (doctor, radiographer...). Admins are never lab-only.
function pg_is_lab_only(PDO $pdo, int $uid): bool {
    static $cache = [];
    if ($uid <= 0) return false;
    if (array_key_exists($uid, $cache)) return $cache[$uid];
    $q = $pdo->prepare("SELECT
            SUM(r.slug IN ('lab_tech','lab_technician')) AS lab,
            SUM(r.slug IN ('admin','administrator','doctor','dentist','radiographer','sonographer','radiologist','clinical_director')) AS img
        FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?");
    $q->execute([$uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    $lab = (int)($r['lab'] ?? 0); $img = (int)($r['img'] ?? 0);
    if (!$lab && !$img) {   // no user_roles rows: fall back to users.role
        $u = $pdo->prepare("SELECT role FROM users WHERE id = ?"); $u->execute([$uid]);
        $lab = in_array((string)$u->fetchColumn(), ['lab_tech', 'lab_technician'], true) ? 1 : 0;
    }
    return $cache[$uid] = ($lab > 0 && $img === 0);
}

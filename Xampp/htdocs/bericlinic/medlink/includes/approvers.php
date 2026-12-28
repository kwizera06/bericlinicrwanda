<?php
// includes/approvers.php — who approves what, for the approval tabs given in Roles & Access.
//   Approvals > Visit Requests     (visit-requests.php):     reopen a closed visit, or a completed consultation
//   Approvals > Lab Edit Requests  (lab-edit-requests.php):  change a lab result already sent to the doctor
// Admins always approve. Anyone else needs the tab, given to their role or to them personally in Roles & Access.
require_once __DIR__ . '/auth.php';

const APPR_VISIT_PAGE = 'visit-requests.php';
const APPR_LAB_PAGE   = 'lab-edit-requests.php';

/** The signed-in user may decide requests of this tab. */
function appr_can(PDO $pdo, string $page): bool { return isUserAdmin($pdo) || canUsePage($pdo, $page); }

/** Active users who may decide requests of this tab: admins, and the role / personal grants of its menu item. */
function appr_users(PDO $pdo, string $page): array {
    $ids = [];
    try {
        $q = $pdo->prepare("
            SELECT ur.user_id FROM nav_menu_items i JOIN role_menu_access rma ON rma.menu_item_id = i.id JOIN user_roles ur ON ur.role_id = rma.role_id
             WHERE i.url = ? AND i.is_active = 1
            UNION SELECT uma.user_id FROM nav_menu_items i JOIN user_menu_access uma ON uma.menu_item_id = i.id WHERE i.url = ? AND i.is_active = 1
            UNION SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE LOWER(r.slug) IN ('admin','administrator','isadmin') OR LOWER(r.name) IN ('admin','administrator','isadmin')
            UNION SELECT u.id FROM users u WHERE LOWER(TRIM(u.role)) IN ('admin','administrator','isadmin')");
        $q->execute([$page, $page]);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { error_log('appr_users: ' . $e->getMessage()); }
    if (!$ids) return [];
    try { // drop inactive accounts when users.status exists
        $act = $pdo->query("SELECT id FROM users WHERE id IN (" . implode(',', $ids) . ") AND COALESCE(status, 'active') = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        $ids = array_map('intval', $act);
    } catch (Throwable $e) {}
    return array_values(array_unique($ids));
}

/** Bell notice to every approver of the tab (except the requester). */
function appr_notify(PDO $pdo, string $page, string $type, string $title, string $message, ?int $visitId, ?int $patientId, int $exceptUid): void {
    try {
        $n = $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role, target_user_id) VALUES (?,?,?,?,?,'approver',?)");
        foreach (appr_users($pdo, $page) as $id) {
            if ($id === $exceptUid) continue;
            $n->execute([$type, $title, mb_substr($message, 0, 500), $visitId ?: null, $patientId ?: null, $id]);
        }
    } catch (Throwable $e) { error_log('appr_notify: ' . $e->getMessage()); }
}

/** Bell notice to one user (the requester, once their request is decided). */
function appr_tell(PDO $pdo, int $userId, string $type, string $title, string $message, ?int $visitId = null, ?int $patientId = null): void {
    if (!$userId) return;
    try {
        $pdo->prepare("INSERT INTO notifications (type, title, message, visit_id, patient_id, target_role, target_user_id) VALUES (?,?,?,?,?,NULL,?)")
            ->execute([$type, $title, mb_substr($message, 0, 500), $visitId ?: null, $patientId ?: null, $userId]);
    } catch (Throwable $e) { error_log('appr_tell: ' . $e->getMessage()); }
}

/** Mark the approvers' notices of one request as read once somebody decided it. */
function appr_settle(PDO $pdo, string $type, ?int $visitId, int $byUid): void {
    try {
        $pdo->prepare("UPDATE notifications SET is_read = 1, read_by = ?, read_at = NOW() WHERE type = ? AND is_read = 0 AND visit_id <=> ?")
            ->execute([$byUid ?: null, $type, $visitId ?: null]);
    } catch (Throwable $e) {
        try { $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE type = ? AND is_read = 0 AND visit_id <=> ?")->execute([$type, $visitId ?: null]); } catch (Throwable $e2) {}
    }
}

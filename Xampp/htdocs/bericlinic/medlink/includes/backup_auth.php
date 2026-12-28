<?php
// includes/backup_auth.php - admin check for db_backup.php / db_backup_zip.php (same rule as header.php: role slug 'admin').
if (!function_exists('isUserAdmin')) {
function isUserAdmin(PDO $pdo): bool {
    if (empty($_SESSION['user_id'])) return false;
    $s = $pdo->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = 'admin' LIMIT 1");
    $s->execute([(int)$_SESSION['user_id']]);
    return (bool)$s->fetchColumn();
}
}

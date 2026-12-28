<?php
// includes/record_rights.php — who may edit / delete lab tests, medicines, imaging and invoices everywhere (the work itself: record_manage.php).
// Loaded by the header of every page, so it stays small.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lab_only.php';   // not page_guard.php: it cannot be loaded together with finance_posting.php
require_once __DIR__ . '/page_perms.php';

const RM_TYPES = [
    'lab'      => ['Lab tests', 'fas fa-flask'],
    'medicine' => ['Medicines', 'fas fa-pills'],
    'imaging'  => ['Imaging', 'fas fa-x-ray'],
    'invoice'  => ['Invoices', 'fas fa-file-invoice-dollar'],
];
function rm_url(string $type): string { return 'manage-records.php?module=records&sub=' . $type; }

/** Sidebar / Roles & Access items. Created once, admins only at first. */
function rm_menu_boot(PDO $pdo): void {
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM nav_menu_items WHERE url LIKE 'manage-records.php?%'")->fetchColumn() >= count(RM_TYPES)) return;
        $menuId = (int)$pdo->query("SELECT id FROM nav_menus WHERE title = 'Edit & Delete Records' ORDER BY id LIMIT 1")->fetchColumn();
        if (!$menuId) {
            $pdo->exec("INSERT INTO nav_menus (title, icon, section_label, menu_order, is_active) VALUES ('Edit & Delete Records', 'fas fa-pen-to-square', NULL, 13, 1)");
            $menuId = (int)$pdo->lastInsertId();
        }
        $has = $pdo->prepare("SELECT 1 FROM nav_menu_items WHERE url = ? LIMIT 1");
        $add = $pdo->prepare("INSERT INTO nav_menu_items (menu_id, title, url, icon, item_order, is_active) VALUES (?,?,?,?,?,1)");
        $adm = $pdo->prepare("INSERT IGNORE INTO role_menu_access (role_id, menu_item_id) SELECT id, ? FROM roles WHERE slug IN ('admin','administrator')");
        $n = 0;
        foreach (RM_TYPES as $type => [$title, $icon]) {
            $n++;
            $has->execute([rm_url($type)]);
            if ($has->fetchColumn()) continue;
            $add->execute([$menuId, 'Edit & Delete ' . $title, rm_url($type), $icon, $n]);
            $adm->execute([(int)$pdo->lastInsertId()]);
        }
    } catch (Throwable $e) { error_log('rm_menu_boot: ' . $e->getMessage()); }
}

/** May the signed-in user edit / delete this type? $op: edit | delete */
function rm_can(PDO $pdo, string $type, string $op): bool {
    static $memo = [];
    if (!isset(RM_TYPES[$type]) || !in_array($op, ['edit', 'delete'], true)) return false;
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) return false;
    return $memo["$uid/$type/$op"] ??= (function () use ($pdo, $type, $op, $uid) {
        if (isUserAdmin($pdo)) return true;
        if ($type === 'imaging' && pg_is_lab_only($pdo, $uid)) return false;   // imaging stays closed to lab technicians
        if (!canUsePage($pdo, rm_url($type))) return false;
        pp_boot($pdo);
        $q = $pdo->prepare("SELECT MIN(p.can_$op) FROM user_page_permissions p JOIN nav_menu_items i ON i.id = p.menu_item_id WHERE p.user_id = ? AND i.url = ?");
        $q->execute([$uid, rm_url($type)]);
        $v = $q->fetchColumn();
        return $v === null || $v === false || (int)$v === 1;   // no row = no personal limit
    })();
}

function rm_rights(PDO $pdo): array {
    $r = [];
    foreach (array_keys(RM_TYPES) as $t) $r[$t] = ['edit' => rm_can($pdo, $t, 'edit'), 'delete' => rm_can($pdo, $t, 'delete')];
    return $r;
}

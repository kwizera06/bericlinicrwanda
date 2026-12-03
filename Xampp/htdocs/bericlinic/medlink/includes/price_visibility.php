<?php
// includes/price_visibility.php — who sees prices and invoices on screen. Billing is done by reception.

function ui_role_slugs(PDO $pdo): array {
    $q = $pdo->prepare("SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?
                        UNION SELECT role FROM users WHERE id = ?");
    $id = (int)($_SESSION['user_id'] ?? 0);
    $q->execute([$id, $id]);
    return array_map('strtolower', array_filter($q->fetchAll(PDO::FETCH_COLUMN)));
}

/** Prices and amounts: billing roles only (a user with one of these roles sees them). */
function can_see_prices(PDO $pdo): bool {
    return (bool)array_intersect(ui_role_slugs($pdo), ['admin', 'administrator', 'receptionist', 'accountant', 'cashier', 'finance', 'pharmacist']);
}

/** Invoice sections on clinical screens: hidden from doctors and nurses, unless they are also admin or reception. */
function can_see_invoices(PDO $pdo): bool {
    $roles = ui_role_slugs($pdo);
    return !array_intersect($roles, ['doctor', 'nurse']) || (bool)array_intersect($roles, ['admin', 'administrator', 'receptionist']);
}

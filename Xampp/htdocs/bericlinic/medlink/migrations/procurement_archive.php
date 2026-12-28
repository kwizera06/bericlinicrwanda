<?php
/**
 * Procurement and Purchasing + Digital Archive (modules ported from MedLink).
 * Creates the tables/columns the two modules need and replaces the old "Procurement and Supplier" and "Archives" sidebar menus.
 * Nothing is deleted: columns are only added or widened, and the old sidebar items are switched off (is_active = 0).
 * Safe to run any number of times.   CLI: php migrations/procurement_archive.php   Browser: /medlink/migrations/procurement_archive.php (administrators only)
 */
require_once __DIR__ . '/../includes/database.php';
if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/../includes/session.php'; app_session_start();
    require_once __DIR__ . '/../includes/auth.php';
    header('Content-Type: text/plain; charset=utf-8');
    if (empty($_SESSION['user_id']) || !isUserAdmin($pdo)) { http_response_code(403); exit("Log in as an administrator first.\n"); }
}
echo 'database: ' . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n";

$hasCol = function (string $t, string $c) use ($pdo): bool {
    $q = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $q->execute([$t, $c]); return (bool)$q->fetchColumn();
};
$addCols = function (string $t, array $cols) use ($pdo, $hasCol): void {
    foreach ($cols as $c => $def) if (!$hasCol($t, $c)) { $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def"); echo "+ $t.$c\n"; }
};

// ---- 1. document tables: some imports lost the primary key / auto-increment on id, so a second upload could not be saved ----
foreach (['documents', 'document_versions', 'document_folders'] as $t) {
    $extra = $pdo->query("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND COLUMN_NAME = 'id'")->fetchColumn();
    if ($extra === false || stripos((string)$extra, 'auto_increment') !== false) continue;
    if ($pdo->query("SELECT COUNT(*) - COUNT(DISTINCT NULLIF(id, 0)) FROM `$t`")->fetchColumn() > 0) exit("STOP: $t has rows with a duplicate or zero id. Fix them, then run this file again.\n");
    $pk = $pdo->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'")->fetch();
    $pdo->exec("ALTER TABLE `$t` MODIFY id INT NOT NULL AUTO_INCREMENT" . ($pk ? '' : ', ADD PRIMARY KEY (id)'));
    echo "~ $t.id is now an auto-increment primary key\n";
}

// ---- 2. Digital Archive -------------------------------------------------------------------------------------------------
// direction is NULL for files that belong to the older documents.php page; a registered archive document always has one.
$addCols('documents', [
    'document_no' => 'VARCHAR(40) NULL', 'direction' => 'VARCHAR(20) NULL', 'case_id' => 'INT NULL', 'reference_no' => 'VARCHAR(100) NULL', 'subject' => 'VARCHAR(255) NULL',
    'origin_type' => 'VARCHAR(20) NULL', 'origin_organization_id' => 'INT NULL', 'origin_department_id' => 'INT NULL', 'sender_name' => 'VARCHAR(150) NULL',
    'recipient_organization_id' => 'INT NULL', 'recipient_department_id' => 'INT NULL', 'recipient_name' => 'VARCHAR(150) NULL', 'responsible_department_id' => 'INT NULL',
    'document_date' => 'DATE NULL', 'received_date' => 'DATE NULL', 'dispatched_date' => 'DATE NULL', 'effective_date' => 'DATE NULL', 'expiry_date' => 'DATE NULL',
    'registered_by' => 'INT NULL', 'registration_department_id' => 'INT NULL', 'purpose' => 'TEXT NULL', 'action_required' => 'TEXT NULL',
    'assigned_department_id' => 'INT NULL', 'assigned_officer_id' => 'INT NULL', 'priority' => "VARCHAR(20) NOT NULL DEFAULT 'normal'",
    'response_required' => 'TINYINT(1) NOT NULL DEFAULT 0', 'response_deadline' => 'DATE NULL', 'workflow_status' => "VARCHAR(30) NOT NULL DEFAULT 'registered'", 'remarks' => 'TEXT NULL',
    'confidentiality' => "VARCHAR(30) NOT NULL DEFAULT 'internal'", 'archive_class' => 'VARCHAR(60) NULL', 'retention_category' => 'VARCHAR(20) NULL', 'retention_until' => 'DATE NULL',
    'archived_at' => 'DATETIME NULL', 'archived_by' => 'INT NULL', 'legal_hold' => 'TINYINT(1) NOT NULL DEFAULT 0', 'checksum' => 'CHAR(64) NULL',
    'start_date' => 'DATE NULL', 'task_description' => 'TEXT NULL', 'task_type' => 'VARCHAR(20) NULL', 'progress_completed' => 'TEXT NULL', 'progress_pending' => 'TEXT NULL',
    'progress_challenges' => 'TEXT NULL', 'progress_support' => 'TEXT NULL', 'progress_status' => 'VARCHAR(20) NULL', 'reject_reason' => 'TEXT NULL',
]);
$pdo->exec("ALTER TABLE documents MODIFY document_type VARCHAR(40) NOT NULL DEFAULT 'other',
    ADD UNIQUE INDEX IF NOT EXISTS uq_documents_no (document_no), ADD INDEX IF NOT EXISTS idx_documents_dir (direction, status), ADD INDEX IF NOT EXISTS idx_documents_case (case_id),
    ADD INDEX IF NOT EXISTS idx_documents_officer (assigned_officer_id), ADD INDEX IF NOT EXISTS idx_documents_ref (reference_no)");
$addCols('document_versions', ['checksum' => 'CHAR(64) NULL']);
$pdo->exec("ALTER TABLE document_versions ADD INDEX IF NOT EXISTS idx_dv_doc (document_id)");
$addCols('document_access_log', ['detail' => 'TEXT NULL']);
$pdo->exec("ALTER TABLE document_access_log MODIFY action VARCHAR(30) NOT NULL");

$T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
foreach ([
    'external_organizations' => "id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, org_type VARCHAR(40) NOT NULL DEFAULT 'other', contact_person VARCHAR(120) NULL, phone VARCHAR(40) NULL,
        email VARCHAR(150) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_org_name (name)",
    'correspondence_cases' => "id INT AUTO_INCREMENT PRIMARY KEY, case_no VARCHAR(40) NOT NULL, title VARCHAR(255) NOT NULL, organization_id INT NULL, status ENUM('open','closed') NOT NULL DEFAULT 'open',
        opened_by INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, closed_at DATETIME NULL, UNIQUE KEY uq_case_no (case_no), KEY idx_case_org (organization_id)",
    'document_links' => "id INT AUTO_INCREMENT PRIMARY KEY, document_id INT NOT NULL, related_document_id INT NOT NULL, relation VARCHAR(30) NOT NULL DEFAULT 'related', created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_doc_link (document_id, related_document_id, relation), KEY idx_dl_related (related_document_id)",
    'document_forwards' => "id INT AUTO_INCREMENT PRIMARY KEY, document_id INT NOT NULL, to_department_id INT NULL, to_user_id INT NULL, instruction TEXT NULL, forwarded_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_df_doc (document_id)",
    'document_attachments' => "id INT AUTO_INCREMENT PRIMARY KEY, document_id INT NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'attachment', file_path VARCHAR(500) NOT NULL, file_name VARCHAR(255) NOT NULL,
        file_size INT NULL, mime_type VARCHAR(100) NULL, checksum CHAR(64) NULL, confidentiality VARCHAR(30) NOT NULL DEFAULT 'internal', uploaded_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_da_doc (document_id)",
    'document_task_users' => "document_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (document_id, user_id), KEY idx_dtu_user (user_id)",
    'document_advice' => "id INT AUTO_INCREMENT PRIMARY KEY, document_id INT NOT NULL, advice TEXT NOT NULL, user_id INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_dadv_doc (document_id)",
    // ---- 3. Procurement: every form is one row, its fields in `data` (JSON) ----
    'procurement_documents' => "id INT AUTO_INCREMENT PRIMARY KEY, doc_type VARCHAR(40) NOT NULL, doc_no VARCHAR(40) NOT NULL, proc_ref VARCHAR(40) NOT NULL DEFAULT '', supplier_id INT NULL,
        supplier_name VARCHAR(200) NOT NULL DEFAULT '', title VARCHAR(255) NOT NULL DEFAULT '', amount DECIMAL(15,2) NOT NULL DEFAULT 0, status ENUM('draft','final','cancelled') NOT NULL DEFAULT 'draft',
        doc_date DATE NOT NULL, data LONGTEXT NULL, created_by INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pd_no (doc_no), KEY idx_pd_type (doc_type, status), KEY idx_pd_ref (proc_ref), KEY idx_pd_supplier (supplier_id)",
] as $t => $def) {
    $new = !$pdo->query("SHOW TABLES LIKE '$t'")->fetchColumn();
    $pdo->exec("CREATE TABLE IF NOT EXISTS $t ($def) $T");
    if ($new) echo "+ table $t\n";
}
$addCols('suppliers', ['supplier_type' => 'VARCHAR(40) NULL', 'registration_no' => 'VARCHAR(50) NULL', 'products_services' => 'TEXT NULL', 'bank_name' => 'VARCHAR(100) NULL',
    'bank_account' => 'VARCHAR(60) NULL', 'documents' => 'TEXT NULL']);
$pdo->exec("ALTER TABLE suppliers MODIFY status ENUM('active','inactive','suspended','blacklisted') DEFAULT 'active'");
$pdo->exec("ALTER TABLE supplier_invoices MODIFY status ENUM('posted','partially_paid','paid','voided') NOT NULL DEFAULT 'posted'");
$pdo->exec("ALTER TABLE goods_receiving_notes MODIFY po_id INT NULL");   // a GRN of the new module comes from an inspection, not from purchase_orders

// ---- 4. sidebar -----------------------------------------------------------------------------------------------------------
$pdo->exec("ALTER TABLE nav_menu_items ADD COLUMN IF NOT EXISTS group_label VARCHAR(150) NULL");
$buyers = ['admin', 'accountant', 'managing_director', 'pharmacist', 'storekeeper', 'procurement', 'procurement_officer'];   // same roles as the old procurement pages
$staff = ['admin', 'accountant', 'clinical_director', 'doctor', 'hr_manager', 'lab_tech', 'managing_director', 'nurse', 'pharmacist', 'procurement', 'procurement_officer', 'receptionist', 'storekeeper'];
$heads = ['admin', 'accountant', 'clinical_director', 'hr_manager', 'managing_director'];
$P = 'procurement.php?module=procurement&sub='; $D = 'digital-archive.php?module=digital-archive&sub=';
// [title, old titles to reuse, icon, menu_order when new, items]; item = [group, title, url, icon, roles]
$menus = [
    ['Procurement and Purchasing', ['Procurement and Supplier', 'Procurements'], 'fas fa-shopping-cart', 8, [
        [null, 'Supplier Identification', $P . 'supplier-identification', 'fas fa-truck', $buyers],
        ['Bid Methods', 'Proforma Invoice', $P . 'proforma', 'fas fa-file-invoice-dollar', $buyers],
        ['Bid Methods', 'Request for Quotations', $P . 'rfq', 'fas fa-file-alt', $buyers],
        ['Bid Evaluation', 'Single Supplier Evaluation', $P . 'eval-single', 'fas fa-clipboard-check', $buyers],
        ['Bid Evaluation', 'Multiple Bidder Evaluation', $P . 'eval-three', 'fas fa-balance-scale', $buyers],
        ['Notifications', 'Provisional Notification', $P . 'notice-provisional', 'fas fa-bell', $buyers],
        ['Notifications', 'Final Notification', $P . 'notice-final', 'fas fa-award', $buyers],
        ['Appeals', 'Appeal Submission', $P . 'appeal-submission', 'fas fa-gavel', $buyers],
        ['Appeals', 'Appeal Decision', $P . 'appeal-decision', 'fas fa-balance-scale-right', $buyers],
        [null, 'Contract Management', $P . 'contract', 'fas fa-file-signature', $buyers],
        [null, 'Purchase Orders', $P . 'purchase-order', 'fas fa-file-invoice', $buyers],
        ['Goods Reception', 'Goods Delivery Note', $P . 'delivery-note', 'fas fa-truck-loading', $buyers],
        ['Goods Reception', 'Delivery Evaluation', $P . 'delivery-evaluation', 'fas fa-clipboard-list', $buyers],
        ['Goods Reception', 'Goods Received Note (GRN)', $P . 'grn', 'fas fa-dolly', $buyers],
        ['Payment', 'Supplier Invoice', $P . 'invoice', 'fas fa-receipt', $buyers],
        ['Payment', 'Payment Request & Voucher', $P . 'payment', 'fas fa-hand-holding-usd', $buyers]]],
    ['Digital Archive', ['Archives'], 'fas fa-archive', 5, [
        ['Document Registration', 'Internal', $D . 'internal', 'fas fa-building', $staff],
        ['Document Registration', 'Internal Outgoing', $D . 'outgoing', 'fas fa-paper-plane', $staff],
        ['Document Registration', 'External Incoming', $D . 'external', 'fas fa-inbox', $staff],
        ['Assignment & Transfer', 'View and Assign', $D . 'processing', 'fas fa-tasks', $staff],
        ['Assignment & Transfer', 'Progress and Approval', $D . 'progress', 'fas fa-stream', $staff],
        [null, 'Document Management', $D . 'reports', 'fas fa-chart-bar', $heads]]],
];
$pdo->beginTransaction();
foreach ($menus as [$title, $old, $icon, $order, $items]) {
    $menuId = 0;
    foreach (array_merge([$title], $old) as $t) {
        $q = $pdo->prepare("SELECT id FROM nav_menus WHERE title = ? ORDER BY is_active DESC, id LIMIT 1"); $q->execute([$t]);
        if ($menuId = (int)$q->fetchColumn()) break;
    }
    if ($menuId) $pdo->prepare("UPDATE nav_menus SET title = ?, icon = ?, is_active = 1 WHERE id = ?")->execute([$title, $icon, $menuId]);   // keeps its place in the sidebar
    else { $pdo->prepare("INSERT INTO nav_menus (title, icon, menu_order, is_active) VALUES (?,?,?,1)")->execute([$title, $icon, $order]); $menuId = (int)$pdo->lastInsertId(); }
    $keep = [];
    foreach ($items as $n => [$group, $name, $url, $ic, $roles]) {
        $q = $pdo->prepare("SELECT id FROM nav_menu_items WHERE url = ? ORDER BY id LIMIT 1"); $q->execute([$url]);
        if ($id = (int)$q->fetchColumn()) {
            $pdo->prepare("UPDATE nav_menu_items SET menu_id = ?, title = ?, icon = ?, item_order = ?, group_label = ?, is_active = 1 WHERE id = ?")->execute([$menuId, $name, $ic, $n + 1, $group, $id]);
        } else {
            $pdo->prepare("INSERT INTO nav_menu_items (menu_id, title, url, icon, item_order, is_active, group_label) VALUES (?,?,?,?,?,1,?)")->execute([$menuId, $name, $url, $ic, $n + 1, $group]);
            $id = (int)$pdo->lastInsertId();
            // roles are given once, when the page is first added: later changes made in Roles & Access are respected
            $pdo->prepare("INSERT IGNORE INTO role_menu_access (role_id, menu_item_id) SELECT id, ? FROM roles WHERE slug IN (" . implode(',', array_fill(0, count($roles), '?')) . ")")->execute(array_merge([$id], $roles));
            echo "+ $title > $name\n";
        }
        $keep[] = $id;
    }
    // Purchase Requests is an inventory page that still works: it moves to Requests & Requisitions instead of disappearing
    $req = (int)$pdo->query("SELECT id FROM nav_menus WHERE title = 'Requests & Requisitions' ORDER BY id LIMIT 1")->fetchColumn();
    if ($req) {
        $mv = $pdo->prepare("UPDATE nav_menu_items SET menu_id = ?, group_label = NULL, item_order = 3 WHERE menu_id = ? AND url = 'inventory.php?module=inventory&sub=purchase-request'");
        $mv->execute([$req, $menuId]); if ($mv->rowCount()) echo "~ Purchase Requests moved to Requests & Requisitions\n";
    }
    $off = $pdo->exec("UPDATE nav_menu_items SET is_active = 0 WHERE menu_id = $menuId AND is_active = 1 AND id NOT IN (" . implode(',', $keep) . ")");
    if ($off) echo "~ $title: $off old item(s) switched off\n";
}
$pdo->commit();
echo "Done\n";

<?php
// Sidebar: Medical Operations > Departments, holding Surgery & Anesthesia (Surgery, Anesthesia) and Obstetrics & Gynecology
// (Obstetrics, Gynecology). Ported from MedLink. Adds only these pages; nothing else in the sidebar is touched.
// Safe to run any number of times: an existing link (same url) is updated, not duplicated, and keeps its role access.
// Open http://localhost/<path>/medlink/migrate_departments.php (or `php migrate_departments.php`). Delete or block before a live deploy.
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/includes/database.php';
echo "database: " . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n";

$med = (int)$pdo->query("SELECT id FROM nav_menus WHERE title = 'Medical Operations' ORDER BY is_active DESC, id LIMIT 1")->fetchColumn();
if (!$med) { echo "STOP: Medical Operations menu not found\n"; exit; }
$pdo->exec("ALTER TABLE nav_menu_items ADD COLUMN IF NOT EXISTS group_label VARCHAR(255) NULL");

$S = 'Departments > Surgery & Anesthesia > Surgery';
$A = 'Departments > Surgery & Anesthesia > Anesthesia';
$O = 'Departments > Obstetrics & Gynecology > Obstetrics';
$G = 'Departments > Obstetrics & Gynecology > Gynecology';
$items = [
    [$S, 'Case Flow & Alerts', 'surgery-before.php?module=surgery&sub=case-flow', 'fas fa-route'],
    [$S, 'Surgical Appointment', 'surgery-before.php?module=surgery&sub=registration', 'fas fa-calendar-plus'],
    [$S, 'Surgery Patient List', 'surgery-before.php?module=surgery&sub=case-cover', 'fas fa-users'],
    [$S, 'Admission', 'surgery-before.php?module=surgery&sub=admission', 'fas fa-bed'],
    [$S, 'Pre-op Assessment', 'surgery-before.php?module=surgery&sub=preop-assessment', 'fas fa-notes-medical'],
    [$S, 'Consent', 'surgery-before.php?module=surgery&sub=surgical-consent', 'fas fa-file-signature'],
    [$S, 'Refusal of Consent', 'surgery-before.php?module=surgery&sub=consent-refusal', 'fas fa-ban'],
    [$S, 'Theatre Readiness', 'surgery-postop.php?module=surgery&sub=theatre-readiness', 'fas fa-broom'],
    [$S, 'WHO Surgical Safety Checklist', 'surgery-before.php?module=surgery&sub=who-checklist', 'fas fa-list-check'],
    [$S, 'Surgical Protocol Note', 'surgery-during.php?module=surgery&sub=operation-note', 'fas fa-file-medical'],
    [$S, 'Nursing Record', 'surgery-during.php?module=surgery&sub=surgical-nursing', 'fas fa-user-nurse'],
    [$S, 'Instrument & Sponge Counts', 'surgery-during.php?module=surgery&sub=counts', 'fas fa-calculator'],
    [$S, 'Specimen Request', 'surgery-during.php?module=surgery&sub=specimen', 'fas fa-vial'],
    [$S, 'Handover: Operating Room to PACU', 'surgery-during.php?module=surgery&sub=theatre-pacu-handover', 'fas fa-people-arrows'],
    [$S, 'Transfusion Record', 'surgery-postop.php?module=surgery&sub=transfusion', 'fas fa-tint'],
    [$S, 'Incident Report', 'surgery-postop.php?module=surgery&sub=incident', 'fas fa-exclamation-triangle'],
    [$S, 'Review / Progress Note', 'surgery-postop.php?module=surgery&sub=postop-review', 'fas fa-clipboard-check'],
    [$S, 'Discharge Summary', 'surgery-postop.php?module=surgery&sub=discharge-summary', 'fas fa-door-open'],
    [$S, 'Follow-up Appointment', 'surgery-postop.php?module=surgery&sub=followup', 'fas fa-calendar-check'],
    [$A, 'Case Flow & Alerts', 'surgery-anaesthesia.php?module=surgery&sub=case-flow', 'fas fa-route'],
    [$A, 'Pre-anesthesia Visit', 'surgery-anaesthesia.php?module=surgery&sub=pre-anaesthesia', 'fas fa-stethoscope'],
    [$A, 'Consent for Anesthesia', 'surgery-anaesthesia.php?module=surgery&sub=anaesthesia-consent', 'fas fa-file-signature'],
    [$A, 'Intraoperative Anesthesia Follow-up', 'surgery-anaesthesia.php?module=surgery&sub=anaesthesia-record', 'fas fa-heartbeat'],
    [$A, 'Medication & Fluids', 'surgery-anaesthesia.php?module=surgery&sub=anaesthesia-drugs', 'fas fa-tint'],
    [$A, 'PACU Follow-up (Post-anesthesia)', 'surgery-pacu.php?module=surgery&sub=pacu-observations', 'fas fa-notes-medical'],
    [$A, 'Pain, Nausea & Recovery', 'surgery-pacu.php?module=surgery&sub=pacu-recovery', 'fas fa-smile'],
    [$A, 'Handover: PACU to Hospitalization (IPD)', 'surgery-pacu.php?module=surgery&sub=pacu-ward-handover', 'fas fa-people-arrows'],
    [$O, 'Worklist', 'obgyn-obstetrics.php?module=obgyn&sub=worklist', 'fas fa-list-check'],
    [$O, '01 Pregnancy Registration & ANC', 'obgyn-obstetrics.php?module=obgyn&sub=pregnancy-registration', 'fas fa-baby'],
    [$O, '02 ANC Follow-up & Care Plan', 'obgyn-obstetrics.php?module=obgyn&sub=anc-followup', 'fas fa-calendar-check'],
    [$O, '03 Maternity Admission & Labour', 'obgyn-obstetrics.php?module=obgyn&sub=maternity-admission', 'fas fa-bed'],
    [$O, '04 Delivery & Newborn', 'obgyn-obstetrics.php?module=obgyn&sub=delivery', 'fas fa-baby-carriage'],
    [$O, '05 Postnatal Monitoring', 'obgyn-obstetrics.php?module=obgyn&sub=postnatal', 'fas fa-heartbeat'],
    [$O, '06 Discharge & Follow-up', 'obgyn-obstetrics.php?module=obgyn&sub=obs-discharge', 'fas fa-door-open'],
    [$O, 'Saved Forms', 'obgyn-obstetrics.php?module=obgyn&sub=generated', 'fas fa-folder-open'],
    [$G, 'Worklist', 'obgyn-gynecology.php?module=obgyn&sub=worklist', 'fas fa-list-check'],
    [$G, '07 Consultation & Examination', 'obgyn-gynecology.php?module=obgyn&sub=gyn-consultation', 'fas fa-stethoscope'],
    [$G, '08 Investigations', 'obgyn-gynecology.php?module=obgyn&sub=gyn-investigations', 'fas fa-vial'],
    [$G, '09 Diagnosis, Treatment & Family Planning', 'obgyn-gynecology.php?module=obgyn&sub=gyn-treatment', 'fas fa-file-prescription'],
    [$G, '10 Procedure & Surgery', 'obgyn-gynecology.php?module=obgyn&sub=gyn-procedure', 'fas fa-procedures'],
    [$G, '11 Post-procedure Monitoring', 'obgyn-gynecology.php?module=obgyn&sub=gyn-postop', 'fas fa-notes-medical'],
    [$G, '12 Discharge & Follow-up', 'obgyn-gynecology.php?module=obgyn&sub=gyn-discharge', 'fas fa-door-open'],
    [$G, 'Saved Forms', 'obgyn-gynecology.php?module=obgyn&sub=generated', 'fas fa-folder-open'],
];

// placed last in Medical Operations, in the order above
$order = (int)$pdo->query("SELECT COALESCE(MAX(item_order), 0) FROM nav_menu_items WHERE menu_id = $med AND (group_label IS NULL OR group_label NOT LIKE 'Departments > %')")->fetchColumn();
$find = $pdo->prepare("SELECT id FROM nav_menu_items WHERE url = ? ORDER BY is_active DESC, id LIMIT 1");
$upd = $pdo->prepare("UPDATE nav_menu_items SET menu_id = ?, title = ?, icon = ?, item_order = ?, group_label = ?, is_active = 1 WHERE id = ?");
$ins = $pdo->prepare("INSERT INTO nav_menu_items (menu_id, title, url, icon, item_order, is_active, group_label) VALUES (?, ?, ?, ?, ?, 1, ?)");
$grant = $pdo->prepare("INSERT IGNORE INTO role_menu_access (role_id, menu_item_id) SELECT r.id, ? FROM roles r WHERE r.slug IN ('admin','administrator','clinical_director','doctor','nurse')");
$added = $updated = 0;
foreach ($items as [$group, $title, $url, $icon]) {
    $find->execute([$url]);
    if ($id = (int)$find->fetchColumn()) { $upd->execute([$med, $title, $icon, ++$order, $group, $id]); $updated++; }
    else { $ins->execute([$med, $title, $url, $icon, ++$order, $group]); $id = (int)$pdo->lastInsertId(); $added++; $grant->execute([$id]); }
}
echo "Departments folder: $added page link(s) added, $updated updated (placed last in Medical Operations)\n";
echo "New links are open to admin, clinical director, doctor and nurse; give other roles access in Roles & Access.\n";
echo "Done\n";

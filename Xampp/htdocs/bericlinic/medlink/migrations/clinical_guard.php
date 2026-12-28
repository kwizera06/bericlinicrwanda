<?php
// Clinical record rules (only the author edits a record; nothing changes once the visit is closed). Run through migrate.php.
// Safe to re-run: every step checks whether it is already done.
//  1. edit_requests: give it a primary key / AUTO_INCREMENT if missing (rows stored with id 0 get real ids)
//  2. edit_requests / edit_audit_log: created if missing (correction requests and the audit trail)
//  3. consultation_field_owners: who wrote each consultation field; filled from existing consultations
//     (step 1 fields -> who saved step 1, step 3 fields -> who completed it; dental notes the same way)
//  4. visits already completed are marked closed (closed_at = completed_at)
//  5. consultation_field_entries: the "Add new" entries written under someone else's field. Created last: its
//     existence means steps 3-4 are done, so they never run twice.
// The same code also runs by itself the first time the app is used (includes/clinical_guard.php, cg_boot).

require_once __DIR__ . '/../includes/clinical_guard.php';

return function (PDO $pdo): void {
    $hasPk = fn() => (bool)$pdo->query("SHOW KEYS FROM edit_requests WHERE Key_name = 'PRIMARY'")->fetch();
    $hasTable = fn(string $t) => (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn();

    $before = $hasTable('edit_requests') && $hasPk();
    cg_repair_edit_requests($pdo);
    echo '  edit_requests primary key: ' . ($before ? 'already there' : ($hasTable('edit_requests') && $hasPk() ? 'ADDED' : 'table created below')) . "\n";

    $closedBefore = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE closed_at IS NOT NULL")->fetchColumn();
    if (!cg_install($pdo)) { echo "  field ownership tables: already there, nothing to change\n"; return; }
    $owners = (int)$pdo->query("SELECT COUNT(*) FROM consultation_field_owners")->fetchColumn();
    $closed = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE closed_at IS NOT NULL")->fetchColumn() - $closedBefore;
    echo "  edit_requests, edit_audit_log: ready\n";
    echo "  consultation_field_owners: ADDED ($owners field owner(s) filled from existing consultations)\n";
    echo "  completed visits marked closed: $closed\n";
    echo "  consultation_field_entries: ADDED\n";
};

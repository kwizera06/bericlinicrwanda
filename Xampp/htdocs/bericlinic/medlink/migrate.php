<?php
// Apply database changes (columns, then data) and report what changed. Safe to re-run. Local computer (or command line) only.
// To add a change: put a re-runnable .sql file in migrations/ and list it below with the columns it adds.
if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit("migrate.php runs only from this computer (localhost).\n"); }
}
require_once __DIR__ . '/includes/database.php';

$migrations = [
    'visits_cancel_columns.sql'    => ['visits' => ['cancelled_by', 'cancelled_at']],
    'invoice_items_ordered_by.sql' => ['invoice_items' => ['ordered_by']],
    'patients_id_type.sql'         => ['patients' => ['id_type', 'no_id_reason']],
    'cash_check.sql'               => ['cash_checks' => ['id', 'check_date', 'cashier_id', 'initial_cash', 'cash_counted', 'signed_by']],
];

$has = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
$exists = function (string $table, string $column) use ($has): bool {
    $has->execute([$table, $column]);
    return (bool)$has->fetchColumn();
};

echo "Database: $dbname\n";
$added = $failed = 0;
foreach ($migrations as $file => $tables) {
    echo "\n$file\n";
    $before = [];
    foreach ($tables as $t => $cols) foreach ($cols as $c) $before["$t.$c"] = $exists($t, $c);
    $error = '';
    try {
        $sql = @file_get_contents(__DIR__ . "/migrations/$file");
        if ($sql === false) throw new RuntimeException('file not found');
        $pdo->exec(trim(preg_replace('/^\s*--.*$/m', '', $sql))); // each file holds one statement
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    foreach ($tables as $t => $cols) foreach ($cols as $c) {
        if ($before["$t.$c"]) $state = 'already there';
        elseif ($exists($t, $c)) { $state = 'ADDED'; $added++; }
        else { $state = 'MISSING'; $failed++; }
        echo "  $t.$c: $state\n";
    }
    if ($error !== '') { echo "  error: $error\n"; $failed++; }
}
// Data changes: each file holds one re-runnable statement; 0 rows = already applied
foreach (['menu_hospitalisation.sql', 'clear_old_contact_name.sql'] as $file) {
    echo "\n$file\n";
    try {
        $sql = @file_get_contents(__DIR__ . "/migrations/$file");
        if ($sql === false) throw new RuntimeException('file not found');
        $rows = $pdo->exec(trim(preg_replace('/^\s*--.*$/m', '', $sql)));
        echo $rows ? "  UPDATED $rows row(s)\n" : "  nothing to change\n";
    } catch (Throwable $e) {
        echo "  error: " . $e->getMessage() . "\n"; $failed++;
    }
}
// Larger data changes written in PHP: each file returns a function that applies itself once
foreach (['tariff_feb2026_final.php', 'clinical_guard.php', 'cmv_combined.php'] as $file) {
    echo "\n$file\n";
    try {
        if ($failed) throw new RuntimeException('skipped because an earlier step failed');
        if (!is_file(__DIR__ . "/migrations/$file")) throw new RuntimeException('file not found');
        set_time_limit(0);
        ignore_user_abort(true);
        (require __DIR__ . "/migrations/$file")($pdo);
    } catch (Throwable $e) {
        echo "  error: " . $e->getMessage() . "\n"; $failed++;
    }
}
echo "\nPhysiotherapy packages (includes/physio_packages.php)\n";
require_once __DIR__ . '/includes/physio_packages.php';
try { physio_schema($pdo); $pdo->query("SELECT 1 FROM physio_package_sessions LIMIT 0"); echo "  ready\n"; } catch (Throwable $e) { echo '  error: ' . $e->getMessage() . "\n"; $failed++; }
echo "\nStock history: department adjustments that lowered stock (they were written as additions)\n";
try {
    // Same repair runs by itself the first time the stock history is opened (handlers/inventory/inventory-management.php)
    require_once __DIR__ . '/includes/stock.php';
    echo '  ' . stock_fix_adjust_direction($pdo) . " movement(s) corrected\n";
} catch (Throwable $e) { echo '  error: ' . $e->getMessage() . "\n"; $failed++; }
echo "\nBERI employees (includes/beri_employee.php)\n";
require_once __DIR__ . '/includes/beri_employee.php';
try { beri_schema($pdo); $pdo->query("SELECT beri_share, beri_paid FROM invoices LIMIT 0"); echo "  ready\n"; } catch (Throwable $e) { echo '  error: ' . $e->getMessage() . "\n"; $failed++; }
echo "\n" . ($failed ? "Finished with errors." : "Done. $added column(s) added.") . "\n";

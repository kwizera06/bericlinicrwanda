<?php
// Replace the hospital document logo (used by all invoices/proformas/documents) with BERI CLINIC/logo.png.
// Stored as a data URI, same as the Hospital Settings upload does. Idempotent: re-running writes the same value.
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/includes/database.php';

$file = dirname(__DIR__) . '/logo.png';
if (!is_file($file)) { echo "logo.png not found at $file\n"; exit(1); }
$uri = 'data:image/png;base64,' . base64_encode(file_get_contents($file));

$st = $pdo->prepare("UPDATE hospital_settings SET setting_value = ? WHERE setting_key = ?");
foreach (['doc_logo', 'logo'] as $k) {
    $has = $pdo->prepare("SELECT COUNT(*) FROM hospital_settings WHERE setting_key = ?");
    $has->execute([$k]);
    if ($has->fetchColumn()) {
        $st->execute([$uri, $k]);
        echo "updated $k\n";
    } elseif ($k === 'doc_logo') {
        $pdo->prepare("INSERT INTO hospital_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $uri]);
        echo "inserted $k\n";
    } else {
        echo "$k not set (skipped)\n";
    }
}
echo "Done\n";

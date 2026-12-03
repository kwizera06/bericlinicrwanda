<?php
// cron/doctor_reminders.php — Automated Cron Job for Doctor & Patient Appointment Reminders
// Can be run via CLI: php cron/doctor_reminders.php
// Or triggered via HTTP / scheduled task.

if (php_sapi_name() !== 'cli') {
    // Basic protection if called via web
    header('Content-Type: application/json');
}

require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/portal_booking.php';

portal_ensure_schema($pdo);

$results = pb_dispatch_all_reminders($pdo);

$response = [
    'timestamp' => date('Y-m-d H:i:s'),
    'success'   => true,
    'message'   => "Dispatched {$results['total']} reminder(s)",
    'data'      => $results,
];

if (php_sapi_name() === 'cli') {
    echo "[Medlink Reminder Cron] " . $response['timestamp'] . "\n";
    echo "Dispatched: {$results['total']} total\n";
    echo "  - Doctor 24h Alerts: {$results['doctor_24h']}\n";
    echo "  - Doctor 10h Alerts: {$results['doctor_10h']}\n";
    echo "  - Doctor 5h Alerts:  {$results['doctor_5h']}\n";
    echo "  - Patient 24h SMS:   {$results['patient_24h']}\n";
    echo "  - Patient 2h Alerts: {$results['patient_2h']}\n";
} else {
    echo json_encode($response, JSON_PRETTY_PRINT);
}

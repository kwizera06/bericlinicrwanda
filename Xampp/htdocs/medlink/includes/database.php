<?php
// includes/database.php

@ini_set('pcre.jit', 0);

if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        return $needle === '' || (strlen($needle) <= strlen($haystack) && substr_compare($haystack, $needle, -strlen($needle)) === 0);
    }
}

/** Run one-time schema DDL once per database, not once per request. Marker lives in var/; delete var/schema_*.done after restoring/importing a DB. */
function schema_once(string $key, callable $fn): void {
    static $memDone = [];
    $f = __DIR__ . '/../var/schema_' . preg_replace('/\W/', '', $key) . '.done';
    if (isset($memDone[$key]) || is_file($f)) return;
    $memDone[$key] = true;
    $fn();
    @file_put_contents($f, date('c')); // silenced — if var/ is unwritable, still runs DDL per-request (safe; DDL is idempotent)
}

date_default_timezone_set('Africa/Khartoum'); // single app timezone; PDO session below is synced to it

// --- Production config override ---
// Create config.production.php on your server with correct DB credentials (see example below).
// Local XAMPP: file is absent → defaults below are used.
$_prodCfg = dirname(__DIR__) . '/config.production.php';
if (is_file($_prodCfg)) require_once $_prodCfg;

$host     = defined('DB_HOST')     ? DB_HOST     : 'localhost';
$dbname   = defined('DB_NAME')     ? DB_NAME     : 'medlink_final';
$username = defined('DB_USER')     ? DB_USER     : 'root';
$password = defined('DB_PASSWORD') ? DB_PASSWORD : '';

// Ensure var/ directory exists (needed for schema_once() marker files)
$_varDir = dirname(__DIR__) . '/var';
if (!is_dir($_varDir)) @mkdir($_varDir, 0755, true);

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $GLOBALS['pdo'] = $pdo;
    $pdo->exec("SET time_zone = '" . date('P') . "'");
} catch(PDOException $e) {
    http_response_code(500);
    // Show a user-friendly error (never expose credentials)
    if (php_sapi_name() === 'cli') {
        echo 'Database connection failed: ' . $e->getMessage() . "\n";
    } elseif (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Database connection failed. Please contact support.']);
    } else {
        echo '<!DOCTYPE html><html><head><title>Service Unavailable</title></head><body style="font-family:sans-serif;text-align:center;padding:60px;">
              <h2>⚠️ Service temporarily unavailable</h2>
              <p>We are having trouble connecting to the database. Please try again in a moment.</p>
              <p style="color:#999;font-size:12px;">If this persists, please contact support.</p>
              </body></html>';
    }
    error_log('MedLink DB error: ' . $e->getMessage());
    exit();
}

schema_once('catalog_facility_price_fallback_and_v564', function() use ($pdo) {
    try {
        $pdo->exec("UPDATE service_catalog SET secondary_health_facility = primary_health_facility WHERE primary_health_facility > 0 AND (secondary_health_facility = 0 OR secondary_health_facility IS NULL)");
        $pdo->exec("UPDATE service_catalog SET tertiary_health_facility = primary_health_facility WHERE primary_health_facility > 0 AND (tertiary_health_facility = 0 OR tertiary_health_facility IS NULL)");

        $stV = $pdo->prepare("SELECT id, patient_id FROM visits WHERE id = 564");
        $stV->execute();
        if ($stV->fetch()) {
            $stI = $pdo->prepare("SELECT id FROM invoices WHERE visit_id = 564 AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
            $stI->execute();
            $invId = (int)$stI->fetchColumn();
            if ($invId > 0) {
                $stO = $pdo->prepare("SELECT id, service_id, description FROM medical_orders WHERE visit_id = 564 AND order_type = 'lab' AND (description LIKE '%POTASSIUM%' OR description LIKE '%SODIUM%')");
                $stO->execute();
                $orders = $stO->fetchAll();
                $added = false;
                foreach ($orders as $ord) {
                    $stChk = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id = ? AND description LIKE ?");
                    $stChk->execute([$invId, '%' . $ord['description'] . '%']);
                    if (!$stChk->fetchColumn()) {
                        $svcId = (int)$ord['service_id'];
                        $price = 6995.0;
                        if ($svcId > 0) {
                            $stP = $pdo->prepare("SELECT COALESCE(NULLIF(secondary_health_facility,0), NULLIF(primary_health_facility,0), 6995) FROM service_catalog WHERE id = ?");
                            $stP->execute([$svcId]);
                            $pVal = (float)$stP->fetchColumn();
                            if ($pVal > 0) $price = $pVal;
                        }
                        $stIns = $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, description, category, quantity, unit_price, insurance_price, patient_topup, apply_insurance, discount, total, added_at) VALUES (?, ?, ?, 'lab', 1, ?, 0, 0, 0, 0, ?, NOW())");
                        $stIns->execute([$invId, $svcId ?: null, 'Lab Test — ' . $ord['description'], $price, $price]);
                        $newIiId = (int)$pdo->lastInsertId();
                        $pdo->prepare("UPDATE medical_orders SET invoice_item_id = ? WHERE id = ?")->execute([$newIiId, $ord['id']]);
                        $added = true;
                    }
                }
                if ($added && file_exists(__DIR__ . '/billing-calc.php')) {
                    require_once __DIR__ . '/billing-calc.php';
                    if (function_exists('recalcInvoice')) {
                        recalcInvoice($pdo, $invId);
                    }
                }
            }
        }
    } catch (Throwable $t) {
        error_log('catalog_facility_price_fallback_and_v564: ' . $t->getMessage());
    }
});
?>

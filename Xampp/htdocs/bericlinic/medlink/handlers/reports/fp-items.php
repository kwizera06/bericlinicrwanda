<?php
// handlers/reports/fp-items.php — tag drugs with their family-planning method (items.fp_method). Admin only.
//   GET  ?search=&only=tagged|all  -> drugs (max 200) with their method
//   POST {items:[{id, fp_method}]}  fp_method "" removes the tag
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/fp_visit.php';

header('Content-Type: application/json');
function fpi($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }

$uid = (int)($_SESSION['user_id'] ?? 0);
if (!$uid || !isUserAdmin($pdo, $uid)) fpi(['success' => false, 'message' => 'Only an admin can tag drugs'], 403);
if (!$pdo->query("SHOW COLUMNS FROM items LIKE 'fp_method'")->fetch()) fpi(['success' => false, 'message' => 'Run migrate.php first (items.fp_method is missing)'], 409);

$methods = []; foreach (FP_METHODS as $k => $m) $methods[$k] = $m[0]; $methods += FP_EXTRA_METHODS;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $search = '%' . mb_strtolower(trim((string)($_GET['search'] ?? ''))) . '%';
    $only = ($_GET['only'] ?? 'tagged') === 'all' ? 'all' : 'tagged';
    $st = $pdo->prepare("SELECT id, item_code, name, generic_name, fp_method FROM items WHERE is_active=1
        AND (LOWER(name) LIKE ? OR LOWER(COALESCE(generic_name,'')) LIKE ? OR LOWER(item_code) LIKE ?)" . ($only === 'tagged' ? " AND fp_method IS NOT NULL AND fp_method<>''" : '') . " ORDER BY (fp_method IS NULL), name LIMIT 200");
    $st->execute([$search, $search, $search]);
    fpi(['success' => true, 'data' => ['items' => $st->fetchAll(PDO::FETCH_ASSOC), 'methods' => $methods]]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $up = $pdo->prepare("UPDATE items SET fp_method=? WHERE id=?"); $n = 0;
    foreach (($in['items'] ?? []) as $it) {
        $m = (string)($it['fp_method'] ?? '');
        if ($m !== '' && !isset($methods[$m])) fpi(['success' => false, 'message' => "Unknown method: $m"], 422);
        $up->execute([$m === '' ? null : $m, (int)($it['id'] ?? 0)]); $n++;
    }
    fpi(['success' => true, 'message' => "$n drug(s) updated"]);
}
fpi(['success' => false, 'message' => 'Method not allowed'], 405);

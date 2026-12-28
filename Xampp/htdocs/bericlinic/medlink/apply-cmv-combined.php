<?php
// apply-cmv-combined.php — one-time update (admin only): CMV IgM + CMV IgG become one exam at 4,000 RWF.
// Runs only migrations/cmv_combined.php, nothing else. Nothing changes until "Apply" is pressed. Can be deleted afterwards.
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';

if (!isUserAdmin($pdo)) { http_response_code(403); exit('Administrators only.'); }
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_token'];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Session expired: open the page again.'); }
    ob_start();
    try { (require __DIR__ . '/migrations/cmv_combined.php')($pdo); $msg = ob_get_clean(); }
    catch (Throwable $e) { ob_end_clean(); $msg = 'Error, nothing was changed: ' . $e->getMessage(); }
}
$rows = $pdo->query("SELECT id, procedure_name, is_active, price_public, price_private, price_non_insured FROM service_catalog
                     WHERE procedure_name IN ('CMV IgM', 'CMV IgG', 'CMV IgM/IgG') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>CMV IgM/IgG</title></head>
<body style="font-family:sans-serif;max-width:760px;margin:30px auto;">
<h2>CMV IgM + CMV IgG as one exam (4,000 RWF)</h2>
<?php if ($msg !== '') echo '<p style="padding:10px;background:#eef6ff;"><strong>' . $h($msg) . '</strong></p>'; ?>
<table border="1" cellpadding="6" style="border-collapse:collapse;">
<tr><th>Exam</th><th>Shown</th><th>Public insurance</th><th>Private insurance</th><th>Self pay</th></tr>
<?php foreach ($rows as $r): ?>
<tr><td><?= $h($r['procedure_name']) ?></td><td><?= $r['is_active'] ? 'Yes' : 'Hidden' ?></td><td><?= $h($r['price_public']) ?></td><td><?= $h($r['price_private']) ?></td><td><?= $h($r['price_non_insured']) ?></td></tr>
<?php endforeach; ?>
</table>
<form method="post" style="margin-top:16px;"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><button type="submit">Apply</button></form>
</body></html>

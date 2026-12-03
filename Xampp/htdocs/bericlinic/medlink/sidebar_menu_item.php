<?php
// sidebar_menu_item.php — admin ticks/unticks sidebar items; Save sets nav_menu_items.is_active and reloads.
ob_start();
require_once __DIR__ . '/includes/header.php';

$isAdminUser = isUserAdmin();
if ($isAdminUser && $_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals(app_csrf_token(), (string)($_POST['csrf'] ?? ''))) {
    $on = array_map('intval', (array)($_POST['items'] ?? []));
    $pdo->exec("UPDATE nav_menu_items SET is_active = 0");
    if ($on) {
        $pdo->exec("UPDATE nav_menu_items SET is_active = 1 WHERE id IN (" . implode(',', $on) . ")");
    }
    ob_end_clean();
    header('Location: sidebar_menu_item.php?saved=1');
    exit;
}

$rows = $pdo->query("
    SELECT m.id AS mid, m.title AS mtitle, i.id, i.title, i.url, i.is_active
    FROM nav_menus m JOIN nav_menu_items i ON i.menu_id = m.id
    WHERE m.is_active = 1
    ORDER BY m.menu_order, i.item_order
")->fetchAll();
$menus = [];
foreach ($rows as $r) {
    $menus[$r['mid']]['title'] = $r['mtitle'];
    $menus[$r['mid']]['items'][] = $r;
}
?>
<style>
.smi{max-width:900px;margin:24px auto;padding:0 16px}
.smi-menu{background:#fff;border:1px solid #e5e7eb;border-radius:8px;margin-bottom:12px;padding:12px 16px}
.smi-menu h3{margin:0 0 8px;font-size:15px}
.smi-item{display:block;padding:4px 0 4px 20px;font-size:14px}
.smi-item small{color:#6b7280;margin-left:6px}
.smi-save{position:sticky;bottom:0;background:#fff;padding:12px 0}
</style>
<div class="smi">
  <h2>Sidebar menu items</h2>
  <?php if (!$isAdminUser): ?>
    <p>Admins only.</p>
  <?php else: ?>
    <?php if (isset($_GET['saved'])): ?><p style="color:#065f46">Saved. Sidebar updated.</p><?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars(app_csrf_token()) ?>">
      <?php foreach ($menus as $m): ?>
        <div class="smi-menu">
          <h3><label><input type="checkbox" class="smi-all"> <?= htmlspecialchars($m['title']) ?></label></h3>
          <?php foreach ($m['items'] as $it): ?>
            <label class="smi-item">
              <input type="checkbox" name="items[]" value="<?= (int)$it['id'] ?>" <?= $it['is_active'] ? 'checked' : '' ?>>
              <?= htmlspecialchars($it['title']) ?><small><?= htmlspecialchars($it['url']) ?></small>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <div class="smi-save"><button type="submit" class="btn btn-primary">Save</button></div>
    </form>
    <script>
    document.querySelectorAll('.smi-menu').forEach(function (box) {
      var all = box.querySelector('.smi-all'), items = box.querySelectorAll('input[name="items[]"]');
      function sync() { all.checked = [].every.call(items, function (c) { return c.checked; }); }
      all.addEventListener('change', function () { items.forEach(function (c) { c.checked = all.checked; }); });
      items.forEach(function (c) { c.addEventListener('change', sync); });
      sync();
    });
    </script>
  <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

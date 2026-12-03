<?php
// Imports the old system's service list + prices (migrations/old_services.json, from the MED 12 dump) into service_catalog / insurance_procedure_prices.
// Default = DRY RUN (nothing written, prints the match report). Add ?apply=1 (or `php migrate.php apply`) to write.
// Idempotent: matches by name, so a second run only re-sets the same prices. Clinic tier = primary (hospital_settings.facility_category).
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
if (!isset($pdo)) require_once __DIR__ . '/includes/database.php';
$apply = isset($_GET['apply']) || (PHP_SAPI === 'cli' && in_array('apply', $argv ?? [], true));
$norm = fn(string $s): string => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));

$old = json_decode(file_get_contents(__DIR__ . '/migrations/old_services.json'), true);
if (!$old) { echo "ERROR: migrations/old_services.json missing or invalid\n"; exit; }
echo ($apply ? "APPLY" : "DRY RUN (add ?apply=1 to write)") . ": " . count($old) . " old services\n";

// ---- insurers: old price column -> insurance_companies ----
$co = $pdo->query("SELECT id, code, tariff_group FROM insurance_companies WHERE status='active'")->fetchAll(PDO::FETCH_ASSOC);
$byCode = array_column($co, 'id', 'code');
$map = ['mmi' => [$byCode['MMI'] ?? 0], 'urwego' => [$byCode['URWEGO'] ?? 0], 'rw_bar' => [$byCode['RWANDABAR'] ?? 0],
        'sanlam' => [$byCode['SANLAM'] ?? 0], 'prime' => [$byCode['PRIME'] ?? 0],
        'rssb' => array_map('intval', array_column(array_filter($co, fn($c) => $c['tariff_group'] === 'public'), 'id'))];
foreach ($map as $col => $ids) echo "  old $col -> insurer ids " . (implode(',', $ids) ?: 'NONE') . "\n";
$mapped = [];
foreach ($map as $col => $ids) foreach ($ids as $i) if ($i) $mapped[(int)$i] = $col;
$others = array_values(array_unique(array_merge(array_diff(array_map("intval", array_column($co, "id")), array_keys($mapped)), [14])));   // 14 = PRIVE self-pay list (not in insurance_companies)
echo "  other insurers (get the standard price): " . count($others) . "\n";

// ---- match by name ----
$idx = [];
foreach ($pdo->query("SELECT id, procedure_name, is_active FROM service_catalog ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $c) $idx[$norm((string)$c['procedure_name'])] ??= $c;
$matched = $new = $skipped = $reactivated = 0; $plan = [];
foreach ($old as $o) {
    if ($o['cost'] <= 0) { $skipped++; echo "  skip (standard price 0): {$o['name']}\n"; continue; }
    $c = $idx[$norm($o['name'])] ?? null;
    if ($c) { $matched++; if (!$c['is_active']) $reactivated++; } else { $new++; echo "  new service: [{$o['spec']}] {$o['name']} = {$o['cost']}\n"; }
    $plan[] = [$o, $c];
}
echo "matched $matched | new $new | skipped $skipped | reactivated $reactivated\n";
if (!$apply) { echo "Done (dry run, nothing changed).\n"; exit; }

// ---- backups (created once, never overwritten) ----
$pdo->exec("CREATE TABLE IF NOT EXISTS service_catalog_bak_oldimport AS SELECT * FROM service_catalog");
$pdo->exec("CREATE TABLE IF NOT EXISTS insurance_procedure_prices_bak_oldimport AS SELECT * FROM insurance_procedure_prices");
echo "backups ready: service_catalog_bak_oldimport, insurance_procedure_prices_bak_oldimport\n";

// ---- write ----
$upd = $pdo->prepare("UPDATE service_catalog SET primary_health_facility=?, secondary_health_facility=?, price_non_insured=?, is_active=1 WHERE id=?");
$ins = $pdo->prepare("INSERT INTO service_catalog (speciality, ichi_code, procedure_name, primary_health_facility, secondary_health_facility, price_non_insured, is_active) VALUES (?,?,?,?,?,?,1)");
$del = $pdo->prepare("DELETE FROM insurance_procedure_prices WHERE service_id=?");
$ip  = $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price, primary_price, secondary_price) VALUES (?,?,?,?,?)");
$pdo->beginTransaction();
try {
    $rows = 0;
    foreach ($plan as [$o, $c]) {
        $cost = (float)$o['cost'];
        if ($c) { $sid = (int)$c['id']; $upd->execute([$cost, $cost, $cost, $sid]); }
        else { $ins->execute([$o['spec'] ?: 'Medical Procedures', 'OLD' . str_pad((string)$o['oid'], 4, '0', STR_PAD_LEFT), $o['name'], $cost, $cost, $cost]); $sid = (int)$pdo->lastInsertId(); }
        $del->execute([$sid]);
        foreach ($mapped as $iid => $col) { $p = (float)$o[$col] > 0 ? (float)$o[$col] : $cost; $ip->execute([$sid, $iid, $p, $p, $p]); $rows++; }
        foreach ($others as $iid) { $ip->execute([$sid, $iid, $cost, $cost, $cost]); $rows++; }
    }
    $pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); echo "ERROR, rolled back: " . $e->getMessage() . "\n"; exit; }
echo "services priced: " . count($plan) . ", insurer price rows written: $rows\n";
echo "Done.\n";

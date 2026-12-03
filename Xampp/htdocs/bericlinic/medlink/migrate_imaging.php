<?php
// Imaging worklist: link pictures that are already in uploads/imaging/ (RER.../DSDS... prefixed copies) to their patient's legacy imaging order,
// and copy old/IMAGING&ULTRASOUND files that are not in uploads/imaging yet. Idempotent. Deletes nothing.
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/includes/database.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$dir = __DIR__ . '/uploads/imaging/';
$oldDir = __DIR__ . '/../old/IMAGING&ULTRASOUND/';
if (!is_dir($dir)) mkdir($dir, 0755, true);

// 1. copy old-folder files that have no identical copy in uploads/imaging
$have = [];
foreach (scandir($dir) as $f) if ($f[0] !== '.' && is_file($dir . $f)) $have[md5_file($dir . $f)] = $f;
$copied = 0; $same = 0;
if (is_dir($oldDir)) foreach (scandir($oldDir) as $f) {
    if ($f[0] === '.' || !is_file($oldDir . $f)) continue;
    if (isset($have[md5_file($oldDir . $f)])) { $same++; continue; }
    $name = preg_replace('/[^\w.\-]/', '_', $f);
    if (is_file($dir . $name)) $name = 'legacy_old_' . $name;
    copy($oldDir . $f, $dir . $name);
    $have[md5_file($dir . $name)] = $name;
    echo "copied from old folder: $f -> $name\n";
    $copied++;
}
echo "old folder: copied $copied, already in uploads/imaging $same\n";

// 2. index uploads/imaging by lower-case name
$files = [];
foreach (scandir($dir) as $f) if ($f[0] !== '.' && is_file($dir . $f)) $files[mb_strtolower($f)] = $f;

// 3. legacy documents with no linked file: find their file in uploads/imaging (exact name, or with RER / DSDS prefix)
$rows = $pdo->query("SELECT id, visit_id, patient_id, file_name FROM legacy_documents WHERE file_found = 0 AND visit_id IS NOT NULL ORDER BY visit_id, doc_date, id")->fetchAll(PDO::FETCH_ASSOC);
$byVisit = []; $docIds = []; $none = 0;
foreach ($rows as $r) {
    $k = mb_strtolower($r['file_name']);
    $hit = $files[$k] ?? $files['rer' . $k] ?? $files['dsds' . $k] ?? null;
    if (!$hit) { $none++; continue; }
    $path = $dir . $hit;
    $byVisit[$r['visit_id']][] = ['patient_id' => $r['patient_id'], 'att' => [
        'name' => $r['file_name'], 'path' => 'uploads/imaging/' . $hit, 'size' => filesize($path),
        'type' => function_exists('mime_content_type') ? mime_content_type($path) : '']];
    $docIds[$r['id']] = 'uploads/imaging/' . $hit;
}
echo "documents with a file in uploads/imaging: " . count($docIds) . ", still without any file: $none\n";

// 4. attach to the first legacy radiology order of each visit (create one if the visit has none)
$ins = $pdo->prepare("INSERT INTO medical_orders (visit_id, patient_id, order_type, description, details, status, ordered_at, completed_at)
    SELECT ?, ?, 'radiology', 'IMAGING (legacy upload)', '[LEGACY] images', 'completed', MIN(doc_date), MIN(doc_date) FROM legacy_documents WHERE visit_id = ?");
$sel = $pdo->prepare("SELECT id, result FROM medical_orders WHERE visit_id = ? AND order_type = 'radiology' AND details LIKE '[LEGACY]%' ORDER BY id LIMIT 1");
$upd = $pdo->prepare("UPDATE medical_orders SET result = ? WHERE id = ?");
$linked = 0; $made = 0;
foreach ($byVisit as $visitId => $list) {
    $sel->execute([$visitId]); $o = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$o) { $ins->execute([$visitId, $list[0]['patient_id'], $visitId]); $made++; $sel->execute([$visitId]); $o = $sel->fetch(PDO::FETCH_ASSOC); }
    $res = $o['result'] ? json_decode($o['result'], true) : null;
    if (!is_array($res)) $res = ['form_type' => 'general', 'findings' => 'Legacy record imported from the previous system. No report text was kept.'];
    $att = is_array($res['attachments'] ?? null) ? $res['attachments'] : [];
    $paths = array_column($att, 'path');
    foreach ($list as $x) if (!in_array($x['att']['path'], $paths, true)) { $att[] = $x['att']; $paths[] = $x['att']['path']; $linked++; }
    $res['attachments'] = $att;
    $upd->execute([json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $o['id']]);
}
echo "orders created: $made, pictures attached: $linked\n";

// 5. mark the documents as found
$mark = $pdo->prepare("UPDATE legacy_documents SET stored_path = ?, file_found = 1 WHERE id = ?");
foreach ($docIds as $id => $p) $mark->execute([$p, $id]);
echo "legacy_documents marked found: " . count($docIds) . "\n";

// 6. rebuild the "File missing" note on orders from the documents that are still without a file
$pdo->exec("SET SESSION group_concat_max_len = 60000");
$n = $pdo->exec("UPDATE medical_orders mo
    JOIN (SELECT visit_id, MIN(id) AS first_id FROM medical_orders WHERE order_type = 'radiology' AND details LIKE '[LEGACY]%' GROUP BY visit_id) f ON f.first_id = mo.id
    LEFT JOIN (SELECT visit_id, GROUP_CONCAT(CONCAT(LEFT(doc_date,16), ' ', IF(COALESCE(test_name,'')<>'', CONCAT(test_name, ': '), ''), file_name, ' (', COALESCE(uploaded_by,'?'), ')') ORDER BY doc_date SEPARATOR '; ') AS miss
        FROM legacy_documents WHERE file_found = 0 AND visit_id IS NOT NULL AND doc_date >= '2024-01-01' GROUP BY visit_id) m ON m.visit_id = mo.visit_id
    SET mo.details = IF(m.miss IS NULL, '[LEGACY] images', CONCAT('[LEGACY] File missing: ', m.miss))
    WHERE mo.details LIKE '[LEGACY] File missing:%'");
echo "orders with missing-file note refreshed: $n\n";

// 7. old-folder pictures that have no legacy_documents row (patient unknown): list for manual linking
$known = array_flip(array_map('mb_strtolower', $pdo->query("SELECT file_name FROM legacy_documents")->fetchAll(PDO::FETCH_COLUMN)));
if (is_dir($oldDir)) foreach (scandir($oldDir) as $f) {
    if ($f[0] === '.') continue;
    $k = mb_strtolower(preg_replace('/^(DSDS|RER)/i', '', $f));
    if (!isset($known[$k]) && !isset($known[mb_strtolower($f)])) echo "no patient link (not in legacy_documents): $f\n";
}
echo "Done\n";

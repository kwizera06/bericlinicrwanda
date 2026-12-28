<?php
// db_backup.php — admin-only DB backup (.sql download) and gap-filling restore.
// Restore never overwrites: INSERT IGNORE adds only rows whose key is missing, and
// reports every table's already-existing rows as duplicates. Missing tables are created.
// Flow: chunk (upload, 4MB each) -> begin (safety backup + state) -> step (repeat, time-sliced) -> result.
require_once __DIR__ . '/includes/session.php';
app_session_start();
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';

$action = $_GET['action'] ?? '';
$allowed = !empty($_SESSION['user_id']) && isUserAdmin($pdo);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // do not block other requests
if (!$allowed) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['success' => false, 'message' => 'Admin only']); exit; }

@set_time_limit(0);
@ini_set('memory_limit', '512M');
// working folders: var/ next to this file; if the web server cannot write there (common on a live server), use the system temp folder
$base = null;
foreach ([__DIR__ . '/var', rtrim(sys_get_temp_dir(), '/\\') . '/medlink_var'] as $b) {
    foreach (['restore', 'backups'] as $sub) if (!is_dir("$b/$sub")) @mkdir("$b/$sub", 0775, true);
    if (is_dir("$b/restore") && is_writable("$b/restore") && is_dir("$b/backups") && is_writable("$b/backups")) { $base = $b; break; }
}
if ($base === null) { http_response_code(500); header('Content-Type: application/json'); echo json_encode(['success' => false, 'message' => 'Server cannot write to ' . __DIR__ . '/var/restore (web user: ' . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user()) . '). Give the web user write access to that folder, e.g. chown -R www-data var && chmod -R 775 var']); exit; }
$dir = "$base/restore";
$bakDir = "$base/backups";
$upload = "$dir/upload.bin"; // raw upload: .sql or the full-backup .zip
$sqlFile = "$dir/dump.sql";
$stateFile = "$dir/state.json";

function out($d, $s = 200) { http_response_code($s); header('Content-Type: application/json'); echo json_encode($d); exit; }

/** Write a full dump through $w(string). Format: one row per line so restore can count rows. */
function db_dump(PDO $pdo, callable $w): void {
    $pdo->exec("SET time_zone='+00:00'");
    $w("-- MedHub backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET TIME_ZONE='+00:00';\n\n");
    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        $q = '`' . str_replace('`', '``', $t) . '`';
        $create = $pdo->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM)[1];
        $w("CREATE TABLE IF NOT EXISTS " . substr($create, strlen('CREATE TABLE ')) . ";\n");
        $sel = [];
        $bin = [];
        foreach ($pdo->query("SHOW COLUMNS FROM $q")->fetchAll() as $c) {
            $cq = '`' . str_replace('`', '``', $c['Field']) . '`';
            $isBin = (bool)preg_match('/blob|binary/i', $c['Type']);
            $sel[] = $isBin ? "HEX($cq) AS $cq" : $cq;
            $bin[] = $isBin;
        }
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $st = $pdo->query("SELECT " . implode(',', $sel) . " FROM $q");
        $buf = '';
        $n = 0;
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            $vals = [];
            foreach ($r as $i => $v) {
                $vals[] = $v === null ? 'NULL' : ($bin[$i] ? ($v === '' ? "''" : '0x' . $v) : $pdo->quote($v));
            }
            $buf .= ($n++ ? ",\n" : '') . '(' . implode(',', $vals) . ')';
            if (strlen($buf) > 900000) { $w("INSERT INTO $q VALUES\n$buf;\n"); $buf = ''; $n = 0; }
        }
        $st->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        if ($n) $w("INSERT INTO $q VALUES\n$buf;\n");
        $w("\n");
    }
    $w("-- Done\n");
}

/** Entries of a zip (central directory): name => [csize, usize, method, localOffset]. No ZIP64. */
function zip_entries(string $f): array {
    $h = fopen($f, 'rb');
    $size = filesize($f);
    $n = min($size, 65557);
    fseek($h, $size - $n);
    $tail = fread($h, $n);
    $p = strrpos($tail, "PK\x05\x06");
    if ($p === false) throw new Exception('Not a valid zip');
    $e = unpack('vcount/Vsize/Voff', substr($tail, $p + 10, 10));
    fseek($h, $e['off']);
    $cd = fread($h, $e['size']);
    fclose($h);
    $out = [];
    for ($i = 0, $o = 0; $i < $e['count']; $i++) {
        $x = unpack('vmethod/x4/Vcrc/Vcs/Vus/vnl/vel/vcl', substr($cd, $o + 10, 24));
        $r = unpack('Voff', substr($cd, $o + 42, 4));
        $out[substr($cd, $o + 46, $x['nl'])] = [$x['cs'], $x['us'], $x['method'], $r['off']];
        $o += 46 + $x['nl'] + $x['el'] + $x['cl'];
    }
    return $out;
}

/** Stream one zip entry to $dest. */
function zip_extract(string $zip, array $en, string $dest): void {
    [$cs, , $method, $off] = $en;
    $h = fopen($zip, 'rb');
    fseek($h, $off + 26);
    $l = unpack('vnl/vel', fread($h, 4));
    fseek($h, $off + 30 + $l['nl'] + $l['el']);
    $o = fopen($dest, 'wb');
    $z = $method === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
    while ($cs > 0) {
        $c = fread($h, min(1 << 20, $cs));
        if ($c === false || $c === '') break;
        $cs -= strlen($c);
        fwrite($o, $z ? inflate_add($z, $c) : $c);
    }
    if ($z) fwrite($o, inflate_add($z, '', ZLIB_FINISH));
    fclose($o);
    fclose($h);
}

try {
    if ($action === 'chunk') { // raw body = chunk; i=0 starts a new upload
        $i = (int)($_GET['i'] ?? 0);
        $data = file_get_contents('php://input');
        if ($data === false || $data === '') out(['success' => false, 'message' => 'Empty chunk'], 400);
        if (file_put_contents($upload, $data, $i === 0 ? 0 : FILE_APPEND) === false) out(['success' => false, 'message' => 'Cannot write upload to ' . $upload . ' (disk full or no permission; free space: ' . round((float)@disk_free_space($dir) / 1048576) . ' MB)'], 500);
        out(['success' => true]);
    }

    if ($action === 'analyze') { // read-only: current-month days with no data in the live DB, and how many rows the uploaded file has for them
        if (!is_file($upload)) out(['success' => false, 'message' => 'No uploaded file'], 400);
        $src = $upload;
        if (file_get_contents($upload, false, null, 0, 4) === "PK\x03\x04") {
            $en = zip_entries($upload);
            if (!isset($en['database.sql'])) out(['success' => false, 'message' => 'Zip has no database.sql'], 400);
            zip_extract($upload, $en['database.sql'], $sqlFile);
            $src = $sqlFile;
        }
        if (!preg_match('/CREATE TABLE|INSERT INTO/i', file_get_contents($src, false, null, 0, 65536))) out(['success' => false, 'message' => 'Not a valid MySQL dump (.sql or full backup .zip)'], 400);
        $ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m'); // month picked in the modal, default this month
        $endTs = min(time(), strtotime("$ym-01 +1 month") - 1); // later hours cannot be gaps
        // date column per table: created_at, else the first datetime/timestamp column. ponytail: file column order assumed = live order
        $dc = [];
        foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $q = '`' . str_replace('`', '``', $t) . '`';
            foreach ($pdo->query("SHOW COLUMNS FROM $q")->fetchAll() as $i => $c) {
                if ($c['Field'] === 'created_at' || (!isset($dc[$t]) && preg_match('/^(datetime|timestamp)/i', $c['Type']))) $dc[$t] = [$i, $c['Field'], stripos($c['Type'], 'timestamp') === 0];
                if ($c['Field'] === 'created_at') break;
            }
        }
        $live = []; // "Y-m-d H" => true: hours that have at least one row
        foreach ($dc as $t => [, $col]) {
            $q = '`' . str_replace('`', '``', $t) . '`';
            $cq = '`' . str_replace('`', '``', $col) . '`';
            $s = $pdo->prepare("SELECT DISTINCT DATE_FORMAT($cq, '%Y-%m-%d %H') FROM $q WHERE $cq >= ? AND $cq < DATE_ADD(?, INTERVAL 1 MONTH)");
            $s->execute(["$ym-01", "$ym-01"]);
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $h) $live[$h] = true;
        }
        $dumpUtc = (bool)preg_match("/TIME_ZONE\s*=\s*'\+00:00'/i", (string)file_get_contents($src, false, null, 0, 262144)); // only dumps that set UTC hold timestamps in UTC
        $file = []; // "Y-m-d H" => rows in the uploaded file
        $cur = null;
        $fh = fopen($src, 'rb');
        while (($line = fgets($fh)) !== false) {
            if ($line[0] === 'I') { // our dump: multi-row INSERT, rows on following lines; mysqldump/phpMyAdmin: one "INSERT INTO t VALUES(..);" per row
                $cur = preg_match('/^INSERT INTO `?([^`\s(]+)`?(?: VALUES)?\s*(\(.*)?/s', $line, $m) && isset($dc[$m[1]]) ? $m[1] : null;
                $line = $m[2] ?? '';
            }
            if ($cur === null || strpos($line, "'$ym-") === false) continue;
            preg_match_all("/'(?:[^'\\\\]|\\\\.|'')*'|[^,()\s]+/", $line, $m);
            if (preg_match("/^'(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)/", $m[0][$dc[$cur][0]] ?? '', $d)) {
                $k = date('Y-m-d H', strtotime($d[1] . ($dc[$cur][2] && $dumpUtc ? ' UTC' : ''))); // timestamp column: UTC epoch, date() prints it in the app timezone (= live DB timezone)
                $file[$k] = ($file[$k] ?? 0) + 1;
            }
        }
        fclose($fh);
        // gaps = runs of >= $minHours empty hours (shorter ones are just quiet nights)
        $minHours = 12;
        $gaps = [];
        $run = [];
        $flush = function () use (&$run, &$gaps, $minHours, $file, $dc, $pdo, $ym) {
            if (count($run) >= $minHours) {
                $gs = $run[0] . ':00:00';
                $ge = date('Y-m-d H:i:s', strtotime(end($run) . ':00:00') + 3600); // first instant after the gap hours
                $from = null; $to = null;
                foreach ($dc as $t => [, $col]) { // exact edge times: last row before, first row after
                    $q = '`' . str_replace('`', '``', $t) . '`';
                    $cq = '`' . str_replace('`', '``', $col) . '`';
                    $a = $pdo->prepare("SELECT MAX($cq) FROM $q WHERE $cq >= ? AND $cq < ?"); $a->execute(["$ym-01", $gs]); $v = $a->fetchColumn();
                    if ($v && $v > $from) $from = $v;
                    $b = $pdo->prepare("SELECT MIN($cq) FROM $q WHERE $cq >= ?"); $b->execute([$ge]); $v = $b->fetchColumn();
                    if ($v && ($to === null || $v < $to)) $to = $v;
                }
                $secs = strtotime($ge) - strtotime($gs);
                $gaps[] = [
                    'from' => $from ?: $gs, 'to' => $to ?: date('Y-m-d H:i:s', min(time(), strtotime($ge))),
                    'duration' => floor($secs / 86400) . 'd ' . floor($secs % 86400 / 3600) . 'h',
                    'file_rows' => array_sum(array_intersect_key($file, array_flip($run))),
                ];
            }
            $run = [];
        };
        for ($ts = strtotime("$ym-01 00:00:00"); $ts <= $endTs; $ts += 3600) {
            $h = date('Y-m-d H', $ts);
            if (isset($live[$h])) $flush(); else $run[] = $h;
        }
        $flush();
        out(['success' => true, 'month' => date('F Y', strtotime("$ym-01")), 'gaps' => $gaps]);
    }

    if ($action === 'remap') { // body JSON {gaps:[{from,to}], dry:bool}: add the gap rows with new ids where ids clash (dry = preview, rolled back)
        require_once __DIR__ . '/db_remap_lib.php';
        if (!is_file($upload)) out(['success' => false, 'message' => 'No uploaded file'], 400);
        $in = json_decode(file_get_contents('php://input'), true);
        $gaps = array_values(array_filter($in['gaps'] ?? [], fn($g) => isset($g['from'], $g['to']) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $g['from']) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $g['to'])));
        if (!$gaps) out(['success' => false, 'message' => 'No gap to restore'], 400);
        $dry = !empty($in['dry']);
        $src = $upload;
        if (file_get_contents($upload, false, null, 0, 4) === "PK\x03\x04") {
            $en = zip_entries($upload);
            if (!isset($en['database.sql'])) out(['success' => false, 'message' => 'Zip has no database.sql'], 400);
            zip_extract($upload, $en['database.sql'], $sqlFile);
            $src = $sqlFile;
        }
        $safe = null;
        if (!$dry) { // safety backup of the current DB first; keep only the 2 newest
            $safe = "$bakDir/pre_restore_" . date('Ymd_His') . '.sql';
            $fh = fopen($safe, 'wb');
            db_dump($pdo, function ($s) use ($fh) { fwrite($fh, $s); });
            fclose($fh);
            $old = glob("$bakDir/pre_restore_*.sql") ?: [];
            rsort($old);
            foreach (array_slice($old, 2) as $f) @unlink($f);
        }
        $res = remap_run($pdo, $src, $gaps, $dry, $bakDir);
        if (!$dry) { @unlink($upload); @unlink($sqlFile); }
        out(['success' => true, 'dry' => $dry, 'safety' => $safe ? basename($safe) : null] + $res);
    }

    if ($action === 'begin') {
        if (!is_file($upload)) out(['success' => false, 'message' => 'No uploaded file'], 400);
        $isZip = file_get_contents($upload, false, null, 0, 4) === "PK\x03\x04";
        if ($isZip) {
            $en = zip_entries($upload);
            if (!isset($en['database.sql'])) { @unlink($upload); out(['success' => false, 'message' => 'Zip has no database.sql'], 400); }
            zip_extract($upload, $en['database.sql'], $sqlFile);
        } else {
            rename($upload, $sqlFile);
        }
        $head = file_get_contents($sqlFile, false, null, 0, 65536);
        if (!preg_match('/CREATE TABLE|INSERT INTO/i', $head)) { @unlink($upload); @unlink($sqlFile); out(['success' => false, 'message' => 'Not a valid MySQL dump (.sql or full backup .zip)'], 400); }
        // safety backup of the current DB first; keep only the 2 newest
        $safe = "$bakDir/pre_restore_" . date('Ymd_His') . '.sql';
        $fh = fopen($safe, 'wb');
        db_dump($pdo, function ($s) use ($fh) { fwrite($fh, $s); });
        fclose($fh);
        $old = glob("$bakDir/pre_restore_*.sql") ?: [];
        rsort($old);
        foreach (array_slice($old, 2) as $f) @unlink($f);
        file_put_contents($stateFile, json_encode(['offset' => 0, 'size' => filesize($sqlFile), 'zip' => $isZip, 'phase' => 'sql', 'fi' => 0, 'fadded' => 0, 'fexist' => 0, 'tables' => [], 'created' => [], 'nokey' => [], 'errors' => [], 'delim' => false, 'safety' => basename($safe)]));
        out(['success' => true, 'size' => filesize($sqlFile), 'safety' => basename($safe)]);
    }

    if ($action === 'step') {
        $S = json_decode(@file_get_contents($stateFile), true);
        if (!$S || !is_file($sqlFile)) out(['success' => false, 'message' => 'No restore in progress'], 400);
        $pdo->exec("SET NAMES utf8mb4");
        $pdo->exec("SET FOREIGN_KEY_CHECKS=0, SQL_MODE='NO_AUTO_VALUE_ON_ZERO', time_zone='+00:00'");
        $exists = function ($t) use ($pdo) {
            $s = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
            $s->execute([$t]);
            return (bool)$s->fetchColumn();
        };
        $hasKey = function ($t) use ($pdo) { // PRIMARY or a unique index = duplicates detectable
            $s = $pdo->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 LIMIT 1");
            $s->execute([$t]);
            return (bool)$s->fetchColumn();
        };
        $t0 = microtime(true);
        if ($S['phase'] === 'files') {
            $en = zip_entries($upload);
            $names = array_values(array_filter(array_keys($en), fn($n) => strpos($n, 'files/') === 0 && substr($n, -1) !== '/'));
            for (; $S['fi'] < count($names); $S['fi']++) {
                $rel = substr($names[$S['fi']], 6);
                if (!preg_match('#^(uploads|assets)/#', $rel) || strpos($rel, '..') !== false) continue;
                $dest = __DIR__ . '/' . $rel;
                if (file_exists($dest)) { $S['fexist']++; continue; }
                if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0775, true);
                zip_extract($upload, $en[$names[$S['fi']]], $dest);
                $S['fadded']++;
                if (microtime(true) - $t0 > 20) { $S['fi']++; break; }
            }
            if ($S['fi'] < count($names)) { file_put_contents($stateFile, json_encode($S)); out(['success' => true, 'done' => false, 'pct' => round(100 * $S['fi'] / count($names), 1), 'what' => 'files']); }
        } else {
        $fh = fopen($sqlFile, 'rb');
        fseek($fh, $S['offset']);
        $buf = '';
        while (($line = fgets($fh)) !== false) {
            $tl = rtrim($line);
            if ($S['delim']) { if (strpos($tl, 'DELIMITER ;') === 0 && strpos($tl, ';;') === false) $S['delim'] = false; $S['offset'] = ftell($fh); continue; }
            if ($buf === '' && ($tl === '' || strpos($tl, '--') === 0 || strpos($tl, '/*') === 0 && substr($tl, -1) === ';')) { $S['offset'] = ftell($fh); continue; }
            if ($buf === '' && strpos($tl, 'DELIMITER ') === 0) { $S['delim'] = true; $S['offset'] = ftell($fh); continue; }
            $buf .= $line;
            if (substr($tl, -1) !== ';') continue;
            $sql = $buf;
            $buf = '';
            $S['offset'] = ftell($fh);
            $t = null;
            try {
                if (preg_match('/^INSERT INTO `([^`]+)`/', $sql, $m)) {
                    $t = $m[1];
                    $rows = max(substr_count($sql, "\n("), substr_count($sql, '),(') + 1);
                    $S['tables'][$t] ??= ['file' => 0, 'added' => 0];
                    $S['tables'][$t]['file'] += $rows;
                    if (!in_array($t, $S['created'], true) && !$hasKey($t)) { // no key: cannot tell duplicates, never double rows
                        if (!$exists($t)) throw new Exception('table missing in database');
                        $S['nokey'][$t] = true;
                    } else {
                        $S['tables'][$t]['added'] += (int)$pdo->exec('INSERT IGNORE INTO' . substr($sql, strlen('INSERT INTO')));
                    }
                } elseif (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/', $sql, $m)) {
                    $t = $m[1];
                    if (!$exists($m[1])) {
                        $pdo->exec(preg_replace('/^CREATE TABLE (IF NOT EXISTS )?/', 'CREATE TABLE ', $sql));
                        $S['created'][] = $m[1];
                    }
                }
            } catch (Throwable $e) {
                $S['errors'][$t ?? ($m[1] ?? '?')] = substr($e->getMessage(), 0, 200);
            }
            if (microtime(true) - $t0 > 20) break;
        }
        $done = feof($fh) && $buf === '';
        fclose($fh);
        if ($done && $S['zip']) { $S['phase'] = 'files'; $done = false; }
        file_put_contents($stateFile, json_encode($S));
        if (!$done) out(['success' => true, 'done' => false, 'pct' => round(100 * $S['offset'] / max(1, $S['size']), 1), 'what' => 'database']);
        }
        @unlink($upload);
        @unlink($sqlFile);
        @unlink($stateFile);
        $rows = [];
        foreach ($S['tables'] as $t => $v) {
            $rows[] = ['table' => $t, 'file' => $v['file'], 'added' => $v['added'], 'duplicates' => isset($S['nokey'][$t]) ? 0 : $v['file'] - $v['added'], 'note' => isset($S['nokey'][$t]) ? 'no primary/unique key, skipped' : ($S['errors'][$t] ?? '')];
        }
        out(['success' => true, 'done' => true, 'tables' => $rows, 'created' => $S['created'], 'errors' => $S['errors'], 'files' => $S['zip'] ? ['added' => $S['fadded'], 'existing' => $S['fexist']] : null, 'safety' => $S['safety']]);
    }

    out(['success' => false, 'message' => 'Unknown action'], 400);
} catch (Throwable $e) {
    out(['success' => false, 'message' => $e->getMessage()], 500);
}

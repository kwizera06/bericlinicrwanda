<?php
// db_backup_zip.php (from lifecare handlers/settings/backup.php) - streams ONE zip download (admin only): database.sql + uploads/ + assets/.
// Pure PHP (needs only the zlib ext, no ZipArchive/mysqldump/exec) so it runs on any host; streamed, so
// memory stays flat however big the DB or uploads grow.
// ponytail: no ZIP64, so a single file or the whole archive over 4 GB won't open. Use mysqldump + rsync past that.
require_once __DIR__ . '/includes/session.php';
app_session_start();
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/auth.php';

if (empty($_SESSION['user_id']) || !isUserAdmin($pdo)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Admin only']);
    exit();
}

@set_time_limit(0);
@ini_set('memory_limit', '512M');
@ini_set('display_errors', '0');           // a PHP notice must never land inside the zip bytes
ignore_user_abort(false);
while (ob_get_level()) ob_end_clean();

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$root = __DIR__;
$file = $dbname . '_full_backup_' . date('Y-m-d_His') . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');           // nginx: don't buffer the stream

// ---- minimal streaming zip writer -------------------------------------------------------------
$pos = 0; $central = [];
$out = function (string $b) use (&$pos) { echo $b; $pos += strlen($b); };
$dosT = (int)((date('H') << 11) | (date('i') << 5) | (date('s') >> 1));
$dosD = (int)(((date('Y') - 1980) << 9) | (date('n') << 5) | date('j'));

/** $produce(callable $write) pushes the entry's bytes through $write(chunk). */
$zipEntry = function (string $name, callable $produce) use (&$out, &$pos, &$central, $dosT, $dosD) {
    $off = $pos;
    $out(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0808, 8, $dosT, $dosD, 0, 0, 0, strlen($name), 0) . $name);
    $z = deflate_init(ZLIB_ENCODING_RAW);
    $h = hash_init('crc32b'); $usize = 0; $csize = 0;
    $write = function (string $c) use ($z, $h, &$usize, &$csize, $out) {
        if ($c === '') return;
        hash_update($h, $c); $usize += strlen($c);
        $d = deflate_add($z, $c, ZLIB_NO_FLUSH);
        $csize += strlen($d); $out($d);
    };
    $produce($write);
    $d = deflate_add($z, '', ZLIB_FINISH); $csize += strlen($d); $out($d);
    $crc = hexdec(hash_final($h));
    $out(pack('VVVV', 0x08074b50, $crc, $csize, $usize));
    $central[] = [$name, $crc, $csize, $usize, $off];
    flush();
};

// ---- database.sql -----------------------------------------------------------------------------
$zipEntry('database.sql', function (callable $w) use ($pdo, $dbname) {
    $w("-- Backup of `$dbname` on " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

    // binary columns are written as 0x.. hex so they survive the utf8 text file
    $bin = [];
    $st = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND DATA_TYPE IN ('tinyblob','blob','mediumblob','longblob','binary','varbinary','geometry') ORDER BY ORDINAL_POSITION");
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $c]) $bin[$t][$c] = true;

    $views = [];
    foreach ($pdo->query("SHOW FULL TABLES")->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
        if ($type === 'VIEW') { $views[] = $name; continue; }
        $q = '`' . str_replace('`', '``', $name) . '`';
        $w("DROP TABLE IF EXISTS $q;\n" . $pdo->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM)[1] . ";\n\n");

        $isBin = [];
        foreach ($pdo->query("SHOW COLUMNS FROM $q")->fetchAll(PDO::FETCH_NUM) as $i => $col) $isBin[$i] = isset($bin[$name][$col[0]]);

        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);   // stream rows, never load a whole table
        $rows = $pdo->query("SELECT * FROM $q");
        $batch = [];
        while ($r = $rows->fetch(PDO::FETCH_NUM)) {
            foreach ($r as $i => $v) $r[$i] = $v === null ? 'NULL' : (!empty($isBin[$i]) ? ($v === '' ? "''" : '0x' . bin2hex($v)) : $pdo->quote((string)$v));
            $batch[] = '(' . implode(',', $r) . ')';
            if (count($batch) >= 200) { $w("INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; }
        }
        if ($batch) $w("INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
        $rows->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $w("\n");
    }
    foreach ($views as $v) {
        $q = '`' . str_replace('`', '``', $v) . '`';
        $w("DROP VIEW IF EXISTS $q;\n" . $pdo->query("SHOW CREATE VIEW $q")->fetch(PDO::FETCH_NUM)[1] . ";\n\n");
    }
    $w("SET FOREIGN_KEY_CHECKS=1;\n-- Done\n");
});

// ---- uploaded files + site assets -------------------------------------------------------------
$manifest = 0;
foreach (['uploads', 'assets'] as $dir) {
    if (!is_dir("$root/$dir")) continue;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !$f->isReadable()) continue;
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($root) + 1));
        $zipEntry('files/' . $rel, function (callable $w) use ($f) {
            $h = fopen($f->getPathname(), 'rb');
            if (!$h) return;
            while (!feof($h)) $w((string)fread($h, 1 << 20));
            fclose($h);
        });
        $manifest++;
    }
}

// ---- central directory (a failure before here leaves an unopenable zip, never a silently partial one) ----
$cdStart = $pos;
foreach ($central as [$name, $crc, $cs, $us, $off]) {
    $out(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0808, 8, $dosT, $dosD, $crc, $cs, $us, strlen($name), 0, 0, 0, 0, 0, $off) . $name);
}
$cdSize = $pos - $cdStart;
$out(pack('VvvvvVVv', 0x06054b50, 0, 0, count($central), count($central), $cdSize, $cdStart, 0));

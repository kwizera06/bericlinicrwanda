<?php
// db_remap_lib.php - gap restore with new ids. Used by db_backup.php (action=remap).
// Copies rows dated inside the given windows from a dump into the live DB, keeping every original date.
// A row whose id is taken by a different row gets a new id; every link to it (declared FKs, known soft links,
// polymorphic refs) is rewritten. Business numbers that collide get a "-R" suffix. All in ONE transaction.

/** Decode one SQL literal token from a dump. */
function remap_val(string $t) {
    if ($t === 'NULL') return null;
    if ($t[0] === "'") {
        return preg_replace_callback("/\\\\(.)|''/s", function ($m) {
            if ($m[0] === "''") return "'";
            return ['0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a"][$m[1]] ?? $m[1];
        }, substr($t, 1, -1));
    }
    if (strncasecmp($t, '0x', 2) === 0 && ctype_xdigit(substr($t, 2)) && strlen($t) % 2 === 0) return hex2bin(substr($t, 2));
    return $t;
}

function remap_q(string $n): string { return '`' . str_replace('`', '``', $n) . '`'; }

/**
 * @param array $gaps  [['from'=>'Y-m-d H:i:s','to'=>...]] exclusive windows (live-local time)
 * @return array {tables: [...], errors: [...], map_file: string|null}
 */
function remap_run(PDO $pdo, string $src, array $gaps, bool $dry, string $logDir, bool $dedupe = false): array {
    @ini_set('pcre.jit', '0'); @ini_set('pcre.backtrack_limit', '1000000000'); // one INSERT line can hold a whole table; the default limit silently cut rows off
    $pdo->exec("SET NAMES utf8mb4");
    $off = (int)$pdo->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetchColumn(); // live tz vs UTC
    $sessTz = sprintf('%s%02d:%02d', $off < 0 ? '-' : '+', intdiv(abs($off), 3600), intdiv(abs($off) % 3600, 60));
    // a dump from the app or mysqldump sets TIME_ZONE='+00:00' (timestamp values are UTC); any other dump holds the times as written in the live timezone
    $dumpUtc = (bool)preg_match("/TIME_ZONE\s*=\s*'\+00:00'/i", (string)file_get_contents($src, false, null, 0, 262144));
    $dz = $dumpUtc ? 'UTC' : $sessTz; // zone of the dump's timestamp literals
    $sessUse = $dumpUtc ? '+00:00' : $sessTz; $sessOffSec = $dumpUtc ? 0 : $off; // zone the import session reads/writes literals in

    // ---- live schema
    $live = [];
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $cols = []; $pk = []; $date = null; $ts = false; $auto = false; $dtc = [];
        foreach ($pdo->query('SHOW COLUMNS FROM ' . remap_q($t))->fetchAll() as $c) {
            $cols[] = $c['Field'];
            if (preg_match('/^(datetime|timestamp|date|time)/i', $c['Type'])) $dtc[] = $c['Field'];
            if ($c['Key'] === 'PRI') { $pk[] = $c['Field']; $auto = stripos($c['Extra'], 'auto_increment') !== false; }
            if ($c['Field'] === 'created_at') { $date = 'created_at'; $ts = stripos($c['Type'], 'timestamp') === 0; }
            elseif ($date !== 'created_at' && $date === null && preg_match('/^(datetime|timestamp)/i', $c['Type'])) { $date = $c['Field']; $ts = stripos($c['Type'], 'timestamp') === 0; }
        }
        $live[$t] = ['cols' => $cols, 'pk' => count($pk) === 1 ? $pk[0] : null, 'auto' => $auto, 'date' => $date, 'ts' => $ts, 'uniq' => [], 'dt' => $dtc];
    }
    foreach ($pdo->query("SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND NON_UNIQUE=0 AND INDEX_NAME<>'PRIMARY' GROUP BY TABLE_NAME, INDEX_NAME")->fetchAll(PDO::FETCH_NUM) as [$t, , $c]) {
        if (isset($live[$t])) $live[$t]['uniq'][] = explode(',', $c);
    }

    // ---- link rules: column => parent table
    $rules = [];
    foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_NUM) as [$t, $c, $p]) $rules[$t][$c] = $p;
    $fk = $rules; // declared foreign keys only: a missing parent makes the insert fail, so parents are pulled from the dump too
    $soft = ['patient_id' => 'patients', 'visit_id' => 'visits', 'invoice_id' => 'invoices', 'consultation_id' => 'consultations', 'department_id' => 'departments',
             'invoice_item_id' => 'invoice_items', 'journal_entry_id' => 'journal_entries'];
    foreach (['created_by', 'updated_by', 'doctor_id', 'nurse_id', 'user_id', 'recorded_by', 'prepared_by', 'approved_by', 'ordered_by', 'assigned_by', 'target_user_id', 'payment_received_by'] as $c) $soft[$c] = 'users';
    foreach ($live as $t => $m) foreach ($m['cols'] as $c) if (isset($soft[$c]) && !isset($rules[$t][$c]) && isset($live[$soft[$c]]) && $soft[$c] !== $t) $rules[$t][$c] = $soft[$c];
    // polymorphic: table.col => [type column, type value => parent table]
    $poly = [
        'journal_entries' => ['reference_id', 'reference_type', ['invoice' => 'invoices', 'payment' => 'payment_records', 'invoice_reversal' => 'invoices']],
        'stock_movements' => ['reference_id', 'reference_type', ['prescription' => 'pharmacy_prescriptions']],
        'activity_log'    => ['record_id', 'module', ['patients' => 'patients', 'visits' => 'visits', 'invoices' => 'invoices', 'consultation' => 'consultations', 'consultations' => 'consultations', 'appointments' => 'appointments', 'documents' => 'medical_documents']],
    ];

    // ---- pass 1: collect in-window rows from the dump, then the parent rows they need
    $months = [];
    foreach ($gaps as $g) { $months[substr($g['from'], 0, 7)] = 1; $months[substr($g['to'], 0, 7)] = 1; }
    $months = array_map(fn($m) => "'$m-", array_keys($months));
    $fileCols = []; $rows = []; $seen = [];
    $inWindow = function (string $t, ?string $d) use ($live, $gaps, $off, $dz) {
        if ($d === null || $d === '') return false;
        if ($live[$t]['ts']) $d = gmdate('Y-m-d H:i:s', strtotime($d . ' ' . $dz) + $off); // shown in the live timezone
        foreach ($gaps as $g) if ($d > $g['from'] && $d < $g['to']) return true;
        return false;
    };
    /** One pass over the dump. $want = null: rows dated inside the gaps. $want = [table => [id => 1]]: rows with those ids, any date. */
    $scan = function (?array $want) use ($src, &$rows, &$fileCols, &$seen, $live, $months, $inWindow) {
        $h = fopen($src, 'rb');
        $inCreate = null; $cur = null; $curCols = null;
        while (($l = fgets($h)) !== false) {
            if ($inCreate !== null) {
                if ($l[0] === ')') $inCreate = null;
                elseif (preg_match('/^\s+`([^`]+)`/', $l, $m)) $fileCols[$inCreate][] = $m[1];
                continue;
            }
            if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/', $l, $m)) { $inCreate = $m[1]; $fileCols[$inCreate] = []; continue; }
            if ($l[0] === 'I') {
                $cur = null; $curCols = null;
                if (!preg_match('/^INSERT (?:IGNORE )?INTO `?([^`\s(]+)`?\s*(?:\(([^)]*)\))?\s*VALUES\s*(.*)$/s', $l, $m) || !isset($live[$m[1]])) continue;
                if ($want === null ? !$live[$m[1]]['date'] : !isset($want[$m[1]])) continue;
                $cur = $m[1];
                $curCols = $m[2] !== '' ? array_map(fn($c) => trim($c, " `"), explode(',', $m[2])) : null;
                $l = $m[3];
                if ($l === '') continue;
            }
            if ($cur === null || ($l[0] ?? '') !== '(') continue;
            if ($want === null) {
                $hit = false;
                foreach ($months as $mo) if (strpos($l, $mo) !== false) { $hit = true; break; }
                if (!$hit) continue;
            }
            $cols = $curCols ?? ($fileCols[$cur] ?? $live[$cur]['cols']);
            preg_match_all("/'(?:[^'\\\\]|\\\\.|'')*'|[^,()\s]+/", $l, $m);
            if (preg_last_error() !== PREG_NO_ERROR) throw new Exception('Cannot read a row of ' . $cur . ' from the dump (' . preg_last_error_msg() . ')');
            $di = $want === null ? array_search($live[$cur]['date'], $cols, true) : array_search($live[$cur]['pk'], $cols, true);
            if ($di === false) continue;
            foreach (array_chunk($m[0], count($cols)) as $tok) {
                if (count($tok) !== count($cols)) continue;
                $v = remap_val($tok[$di]);
                if ($want === null ? !$inWindow($cur, $v) : !isset($want[$cur][$v])) continue;
                $pi = $live[$cur]['pk'] !== null ? array_search($live[$cur]['pk'], $cols, true) : false;
                if ($pi !== false) { $k = remap_val($tok[$pi]); if (isset($seen[$cur][$k])) continue; $seen[$cur][$k] = 1; }
                $rows[$cur][] = array_map('remap_val', $tok);
            }
            $fileCols[$cur . '#use'] = $cols;
        }
        fclose($h);
    };
    $scan(null);
    // parents: a declared FK whose parent id is neither live nor already collected -> fetch that parent row (repeat: parents have parents)
    $pkOf = array_map(fn($m) => $m['pk'], $live);
    $exists = function (string $t, $id) use ($pdo, $pkOf) {
        $s = $pdo->prepare('SELECT 1 FROM ' . remap_q($t) . ' WHERE ' . remap_q($pkOf[$t]) . '=? LIMIT 1');
        $s->execute([$id]);
        return (bool)$s->fetchColumn();
    };
    for ($round = 0; $round < 6; $round++) {
        $want = [];
        foreach ($rows as $t => $list) {
            if (!isset($fk[$t])) continue;
            $use = $fileCols[$t . '#use'] ?? null;
            if (!$use) continue;
            foreach ($fk[$t] as $c => $p) {
                if (!isset($live[$p]) || $live[$p]['pk'] === null || $p === $t) continue;
                $ci = array_search($c, $use, true);
                if ($ci === false) continue;
                foreach ($list as $tk) {
                    $v = $tk[$ci];
                    if ($v === null || $v === '' || isset($seen[$p][$v]) || isset($want[$p][$v])) continue;
                    if (!$exists($p, $v)) $want[$p][$v] = 1;
                }
            }
        }
        if (!$want) break;
        $scan($want);
    }
    $useCols = function (string $t) use ($fileCols) { return $fileCols[$t . '#use']; };

    // ---- order: parents first
    $deps = [];
    foreach ($rows as $t => $_) {
        $deps[$t] = array_values(array_unique(array_filter(array_values($rules[$t] ?? []), fn($p) => $p !== $t && isset($rows[$p]))));
        if (isset($poly[$t])) foreach ($poly[$t][2] as $p) if (isset($rows[$p]) && $p !== $t) $deps[$t][] = $p;
    }
    $order = []; $left = array_keys($rows);
    while ($left) {
        $progress = false;
        foreach ($left as $i => $t) {
            if (!array_diff($deps[$t], $order)) { $order[] = $t; unset($left[$i]); $progress = true; }
        }
        if (!$progress) { // cycle (departments<->users): release the table with the fewest unmet parents, keep ordering the rest
            usort($left, fn($a, $b) => count(array_diff($deps[$a], $order)) <=> count(array_diff($deps[$b], $order)));
            $order[] = array_shift($left);
        } // cycle (departments<->users): break it at one table, keep ordering the rest
        $left = array_values($left);
    }

    // ---- pass 2: import
    $map = []; $stat = []; $errors = []; $late = []; $pos = array_flip($order);
    $one = function (string $sql, array $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetch(PDO::FETCH_NUM); };
    $pdo->exec("SET time_zone='$sessUse'"); // literals in the dump are read in the dump's own zone
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0"); // parents are pulled in above; this only lets cycles (departments<->employees) in any order
    $pdo->beginTransaction();
    try {
        foreach ($order as $t) {
            $L = $live[$t]; $q = remap_q($t); $pk = $L['pk'];
            $st = ['window' => 0, 'present' => 0, 'matched' => 0, 'inserted' => 0, 'new_id' => 0, 'renumbered' => 0, 'failed' => 0, 'error' => ''];
            $fc = $useCols($t);
            $next = null; // next free id for rows whose id is taken: above live max and above every id in the file, so free ids are never stolen
            if ($pk !== null && $L['auto']) {
                $next = (int)$pdo->query('SELECT COALESCE(MAX(' . remap_q($pk) . '),0) FROM ' . $q)->fetchColumn();
                $pi = array_search($pk, $fc, true);
                if ($pi !== false) foreach ($rows[$t] as $tk) $next = max($next, (int)$tk[$pi]);
                $next++;
            }
            // map file column -> live column (positional alias for renamed columns)
            $cm = [];
            foreach ($fc as $i => $name) {
                if (in_array($name, $L['cols'], true)) $cm[$i] = $name;
                elseif (isset($L['cols'][$i]) && !in_array($L['cols'][$i], $fc, true)) $cm[$i] = $L['cols'][$i];
            }
            // $dedupe: rows dated in the window that already exist here (same content, any id) are not copied again
            $fpCols = array_values(array_diff($L['cols'], [$pk], [], isset($poly[$t]) ? [$poly[$t][0]] : [], $L['dt']));
            $fpCols = array_values(array_filter($fpCols, fn($c) => !preg_match('/status|updated|completed|closed|reviewed|approved|discharg|remaining/i', $c))); // columns that change after the row is created
            $fp = function (array $row) use ($fpCols) {
                $o = '';
                foreach ($fpCols as $c) { $v = $row[$c] ?? null; $o .= ($v === null ? "\0N" : preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9.,:;\/@_ -]/', '', preg_replace('/-R\d*$/', '', (string)$v)))) . "\x1f"; } // letters and digits only: accents and '?' (a copy that lost its encoding) must not make a copy look different
                return md5($o);
            };
            $bucket = [];
            if ($dedupe && $L['date']) {
                $mn = min(array_column($gaps, 'from')); $mx = max(array_column($gaps, 'to'));
                $lo = gmdate('Y-m-d H:i:s', strtotime($mn . ' ' . $sessTz) + $sessOffSec - 86400); $hi = gmdate('Y-m-d H:i:s', strtotime($mx . ' ' . $sessTz) + $sessOffSec + 86400);
                $s0 = $pdo->prepare('SELECT * FROM ' . $q . ' WHERE ' . remap_q($L['date']) . ' >= ? AND ' . remap_q($L['date']) . ' <= ?');
                $s0->execute([$lo, $hi]);
                foreach ($s0->fetchAll(PDO::FETCH_ASSOC) as $e) $bucket[$fp($e)][] = [$pk !== null ? $e[$pk] : 1, strtotime($e[$L['date']] . ' ' . $sessUse)]; // [id, time]
            }
            foreach ($rows[$t] as $tok) {
                $st['window']++;
                $r = [];
                foreach ($cm as $i => $name) $r[$name] = $tok[$i];
                $oldId = $pk !== null ? ($r[$pk] ?? null) : null;
                try {
                    // 1. already there (same id, same date)?
                    if ($oldId !== null && $L['date'] === null) {
                        if ($one("SELECT 1 FROM $q WHERE " . remap_q($pk) . "=?", [$oldId])) { $st['present']++; $map[$t][$oldId] = $oldId; continue; }
                    } elseif ($oldId !== null) {
                        $f = $one("SELECT UNIX_TIMESTAMP(" . remap_q($L['date']) . ") FROM $q WHERE " . remap_q($pk) . "=?", [$oldId]);
                        if ($f) {
                            $same = $L['ts'] ? (int)$f[0] === strtotime($r[$L['date']] . ' ' . $dz) : (string)$one("SELECT " . remap_q($L['date']) . " FROM $q WHERE " . remap_q($pk) . "=?", [$oldId])[0] === (string)$r[$L['date']];
                            if ($same) { $st['present']++; $map[$t][$oldId] = $oldId; continue; }
                        }
                    }
                    // 2. rewrite links
                    $pend = [];
                    foreach ($rules[$t] ?? [] as $c => $p) if (isset($r[$c])) {
                        if (isset($map[$p][$r[$c]])) $r[$c] = $map[$p][$r[$c]];
                        elseif (isset($pos[$p]) && $pos[$p] > $pos[$t]) $pend[$c] = [$p, $r[$c]]; // parent comes later in the order (cycle): fix the link after it is imported
                    }
                    if (isset($poly[$t])) {
                        [$rc, $tc, $types] = $poly[$t];
                        $p = $types[$r[$tc] ?? ''] ?? null;
                        if ($p && isset($r[$rc]) && isset($map[$p][$r[$rc]])) $r[$rc] = $map[$p][$r[$rc]];
                    }
                    // already here with the same content (links compared after mapping to the ids used here)
                    if ($dedupe && $L['date'] && inWindowRow($r, $L, $gaps, $off, $dz)) {
                        $k = $fp($r);
                        $u = strtotime($r[$L['date']] . ' ' . $dz); // same content, same moment (or the 2h shift an earlier restore of a UTC-read file added)
                        foreach ($bucket[$k] ?? [] as $bi => [$eid, $bt]) {
                            if (abs($bt - $u) <= 2 || abs(abs($bt - $u) - 7200) <= 2) {
                                array_splice($bucket[$k], $bi, 1);
                                $st['present']++; if ($oldId !== null) $map[$t][$oldId] = $eid; continue 2;
                            }
                        }
                    }
                    // 3. same real-world record already live? (then link to it, do not insert)
                    $match = null; $renum = false;
                    $has = fn($col, $val) => $val !== null && $val !== '' ? $one("SELECT " . ($pk ? remap_q($pk) : '1') . " FROM $q WHERE " . remap_q($col) . "=? LIMIT 1", [$val]) : null;
                    // same number is the same record only if it was created at (about) the same moment; sequential numbers issued separately on two systems collide for different records
                    $near = function ($id) use ($one, $q, $pk, $L, &$r, $dz) {
                        $f = $one('SELECT UNIX_TIMESTAMP(' . remap_q($L['date']) . ') FROM ' . $q . ' WHERE ' . remap_q($pk) . '=?', [$id]);
                        return $f && !empty($r[$L['date']]) && (($dd = abs((int)$f[0] - strtotime($r[$L['date']] . ' ' . $dz))) <= 120 || abs($dd - 7200) <= 120);
                    };
                    $suffix = function ($col) use (&$r, $pdo, $q, &$renum, $one) {
                        $base = $r[$col]; $n = 1; $v = $base . '-R';
                        while ($one("SELECT 1 FROM $q WHERE " . remap_q($col) . "=? LIMIT 1", [$v])) $v = $base . '-R' . (++$n);
                        $r[$col] = $v; $renum = true;
                    };
                    switch ($t) {
                        case 'patients': // same person = same national id OR same patient number, AND same name (placeholder ids like 0000 and clashing numbers are common)
                            $nm = strtolower(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
                            foreach (['national_id', 'patient_no'] as $k) {
                                if (!isset($r[$k]) || $r[$k] === '') continue;
                                $s2 = $pdo->prepare("SELECT id, LOWER(TRIM(CONCAT(first_name,' ',last_name))) FROM $q WHERE " . remap_q($k) . "=?");
                                $s2->execute([$r[$k]]);
                                foreach ($s2->fetchAll(PDO::FETCH_NUM) as $c2) if ($c2[1] === $nm) { $match = $c2[0]; break 2; }
                            }
                            if ($match === null && isset($r['patient_no']) && $has('patient_no', $r['patient_no'])) $suffix('patient_no');
                            break;
                        case 'users': if (($x = $has('email', $r['email'] ?? null))) $match = $x[0]; break;
                        case 'employees': if (($x = $has('email', $r['email'] ?? null)) || ($x = $has('employee_no', $r['employee_no'] ?? null))) $match = $x[0]; break;
                        case 'departments': case 'insurance_packages': if (($x = $has('code', $r['code'] ?? null))) $match = $x[0]; break;
                        case 'visits':
                            if (($x = $has('visit_no', $r['visit_no'] ?? null))) {
                                $n = $one("SELECT patient_id FROM $q WHERE id=?", [$x[0]]);
                                if ((string)$n[0] === (string)($r['patient_id'] ?? '') && $near($x[0])) $match = $x[0]; else $suffix('visit_no');
                            }
                            break;
                        case 'invoices':
                            if (($x = $has('invoice_no', $r['invoice_no'] ?? null))) {
                                $n = $one("SELECT visit_id FROM $q WHERE id=?", [$x[0]]);
                                if ((string)$n[0] === (string)($r['visit_id'] ?? '') && $near($x[0])) $match = $x[0]; else $suffix('invoice_no');
                            }
                            break;
                        case 'payment_records':
                            if (($x = $has('receipt_number', $r['receipt_number'] ?? null))) {
                                $n = $one("SELECT invoice_id FROM $q WHERE id=?", [$x[0]]);
                                if ((string)$n[0] === (string)($r['invoice_id'] ?? '') && $near($x[0])) $match = $x[0]; else $suffix('receipt_number');
                            }
                            break;
                        case 'pharmacy_prescriptions':
                            if (($x = $has('prescription_no', $r['prescription_no'] ?? null))) {
                                $n = $one("SELECT visit_id FROM $q WHERE id=?", [$x[0]]);
                                if ((string)$n[0] === (string)($r['visit_id'] ?? '') && $near($x[0])) $match = $x[0]; else $suffix('prescription_no');
                            }
                            break;
                        case 'medical_documents': if ($has('reference_no', $r['reference_no'] ?? null)) $suffix('reference_no'); break;
                    }
                    // composite unique (user_roles, menu access...): same combination live = already there
                    if ($match === null) foreach ($L['uniq'] as $u) {
                        if (count($u) < 2) continue;
                        $w = []; $p = [];
                        foreach ($u as $c) { if (!array_key_exists($c, $r)) continue 2; $w[] = remap_q($c) . '<=>?'; $p[] = $r[$c]; }
                        if (($x = $one("SELECT " . ($pk ? remap_q($pk) : '1') . " FROM $q WHERE " . implode(' AND ', $w) . " LIMIT 1", $p))) { $match = $x[0]; break; }
                    }
                    if ($match === null) foreach ($L['uniq'] as $u) { // any other unique value already live (settings keys, account codes...): live wins
                        if (count($u) !== 1 || !isset($r[$u[0]]) || $r[$u[0]] === '') continue;
                        if (($x = $one("SELECT " . ($pk ? remap_q($pk) : '1') . " FROM $q WHERE " . remap_q($u[0]) . "=? LIMIT 1", [$r[$u[0]]]))) { $match = $x[0]; break; }
                    }
                    if ($match !== null) { $st['matched']++; if ($oldId !== null) $map[$t][$oldId] = $match; continue; }
                    // 4. insert: keep the id when free, else let the DB give a new one
                    $newPk = false;
                    if ($pk !== null && $oldId !== null && $one("SELECT 1 FROM $q WHERE " . remap_q($pk) . "=?", [$oldId])) {
                        if ($next === null) throw new Exception('id taken and table has no auto id');
                        $r[$pk] = $next++; $newPk = true;
                    }
                    $names = array_keys($r);
                    $s = $pdo->prepare("INSERT INTO $q (" . implode(',', array_map('remap_q', $names)) . ") VALUES (" . implode(',', array_fill(0, count($names), '?')) . ")");
                    $s->execute(array_values($r));
                    $st['inserted']++;
                    if ($newPk) $st['new_id']++;
                    if ($pend && $pk !== null) foreach ($pend as $c => [$p, $ov]) $late[] = [$t, $pk, $r[$pk] ?? $pdo->lastInsertId(), $c, $p, $ov];
                    if ($renum) $st['renumbered']++;
                    if ($oldId !== null) $map[$t][$oldId] = $newPk ? $r[$pk] : $oldId;
                } catch (Throwable $e) {
                    $st['failed']++;
                    $st['error'] = $st['error'] ?: substr($e->getMessage(), 0, 400);
                    if (count($errors) < 40) $errors[] = "$t #" . ($oldId ?? '?') . ': ' . substr($e->getMessage(), 0, 400);
                }
            }
            $stat[$t] = $st;
        }
        foreach ($late as [$t, $pk, $id, $c, $p, $ov]) if (isset($map[$p][$ov]) && (string)$map[$p][$ov] !== (string)$ov) {
            $s = $pdo->prepare('UPDATE ' . remap_q($t) . ' SET ' . remap_q($c) . '=? WHERE ' . remap_q($pk) . '=?');
            $s->execute([$map[$p][$ov], $id]);
        }
        if ($dry) $pdo->rollBack(); else $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
    $pdo->exec("SET time_zone=@@global.time_zone");
    if ($dry) { // rolled-back inserts still burn auto-increment values: put the counters back
        foreach ($stat as $t => $s) if ($s['new_id'] + $s['inserted'] > 0 && $live[$t]['pk'] && $live[$t]['auto']) {
            $mx = (int)$pdo->query('SELECT COALESCE(MAX(' . remap_q($live[$t]['pk']) . '),0) FROM ' . remap_q($t))->fetchColumn();
            $pdo->exec('ALTER TABLE ' . remap_q($t) . ' AUTO_INCREMENT=' . ($mx + 1));
        }
    }
    $mapFile = null;
    if (!$dry) { // audit trail: every id that changed
        $chg = [];
        foreach ($map as $t => $m) foreach ($m as $o => $n) if ((string)$o !== (string)$n) $chg[$t][$o] = $n;
        $mapFile = 'remap_' . date('Ymd_His') . '.json';
        file_put_contents("$logDir/$mapFile", json_encode($chg));
    }
    $out = [];
    foreach ($stat as $t => $s) $out[] = ['table' => $t] + $s;
    return ['tables' => $out, 'errors' => $errors, 'map_file' => $mapFile];
}

/** True when the row's own date (UTC for timestamp columns) falls inside one of the windows: only those rows are compared for duplicates. */
function inWindowRow(array $r, array $L, array $gaps, int $off, string $dz): bool {
    $d = $r[$L['date']] ?? null;
    if ($d === null || $d === '') return false;
    if ($L['ts']) $d = gmdate('Y-m-d H:i:s', strtotime($d . ' ' . $dz) + $off);
    foreach ($gaps as $g) if ($d > $g['from'] && $d < $g['to']) return true;
    return false;
}

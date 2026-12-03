<?php
// duplication.php — potential duplicate patients (same name / phone / national ID / DOB+gender+name part)
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';

$DUP_RULES = [
    'name'  => 'Same name',
    'phone' => 'Same phone',
    'nid'   => 'Same national ID',
    'dob'   => 'Same birth date + gender + first or last name',
    'similar' => 'Similar name (any order, extra words, initials, spelling like Eddy/Eddie)',
];

// Normalised grouping keys for one patient: rule => key ('' = not applicable)
function dup_keys(array $p): array {
    $tok = preg_split('/[^a-z0-9]+/', strtolower(trim($p['first_name'] . ' ' . $p['last_name'])), -1, PREG_SPLIT_NO_EMPTY);
    sort($tok); // "John Doe" == "Doe John"
    $phone = preg_replace('/\D+/', '', (string)$p['phone']);
    $phone = strlen($phone) >= 9 ? substr($phone, -9) : ''; // ignore +250 / 0 prefix
    $nid = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string)$p['national_id']));
    $out = ['name' => count($tok) >= 2 ? implode(' ', $tok) : '', 'phone' => $phone, 'nid' => strlen($nid) >= 5 ? $nid : ''];
    $dob = ($p['date_of_birth'] && $p['date_of_birth'] !== '0000-00-00') ? $p['date_of_birth'] . '|' . $p['gender'] : '';
    $out['dob'] = $dob; // combined with a name part below
    return $out;
}

// Two name-word lists look alike if every word of the shorter one has a counterpart in the longer one
// (equal, 1-2 letters off but sounding the same, or a one-letter initial) and at least 2 are real words.
function dup_tok_eq(string $a, string $b): bool {
    static $memo = [];
    if ($a === $b) return true;
    if (min(strlen($a), strlen($b)) < 4) return false;
    $k = $a < $b ? "$a|$b" : "$b|$a";
    if (isset($memo[$k])) return $memo[$k];
    $d = levenshtein($a, $b); $same = $d <= 2 && metaphone($a) === metaphone($b);
    return $memo[$k] = ($d <= 1 && (min(strlen($a), strlen($b)) >= 6 || $same)) || ($same && max(strlen($a), strlen($b)) >= 5);
}
// every word of $a must pair with a different word of $b; >= 2 pairs must be real words (not initials)
function dup_covers(array $a, array $b): bool {
    $used = []; $real = 0;
    foreach ($a as $t) {
        $hit = null;
        foreach ($b as $i => $u) {
            if (isset($used[$i])) continue;
            if (strlen($t) === 1 ? $u[0] === $t : (strlen($u) > 1 && dup_tok_eq($t, $u))) { $hit = $i; break; }
        }
        if ($hit === null) return false;
        $used[$hit] = true;
        if (strlen($t) > 1) $real++;
    }
    return $real >= 2;
}
function dup_similar(array $a, array $b): bool {
    $na = count($a); $nb = count($b);
    return $na < $nb ? dup_covers($a, $b) : ($na > $nb ? dup_covers($b, $a) : dup_covers($a, $b) || dup_covers($b, $a));
}

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $rule = $_GET['rule'] ?? '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = 25;

    // ponytail: loads all patients into PHP (fine to ~100k rows); move grouping to SQL if it grows past that
    $rows = $pdo->query("SELECT p.id, p.patient_no, p.first_name, p.last_name, p.date_of_birth, p.gender, p.phone, p.national_id, p.created_at,
        TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS registered_by
        FROM patients p LEFT JOIN users u ON u.id = COALESCE(p.registered_by, p.created_by)")->fetchAll(PDO::FETCH_ASSOC);
    $byId = []; $buckets = [];
    foreach ($rows as $p) {
        $byId[$p['id']] = $p;
        $k = dup_keys($p);
        foreach (['name', 'phone', 'nid'] as $r) if ($k[$r] !== '') $buckets[$r][$k[$r]][] = $p['id'];
        if ($k['dob'] !== '') {
            foreach (['first_name' => 'f', 'last_name' => 'l'] as $col => $t) {
                $n = strtolower(trim($p[$col]));
                if ($n !== '') $buckets['dob'][$k['dob'] . '|' . $t . '|' . $n][] = $p['id'];
            }
        }
    }
    // Similar names: block patients by the first 3 letters of each real word, compare inside blocks, merge matches.
    // ponytail: blocks over 300 are skipped (very common words like "jean"); a pair is still found through its rarer word. Chains (A~B, B~C) merge into one group.
    $toks = []; $blocks = [];
    foreach ($rows as $p) {
        $t = array_values(array_unique(preg_split('/[^a-z0-9]+/', strtolower($p['first_name'] . ' ' . $p['last_name']), -1, PREG_SPLIT_NO_EMPTY)));
        if (count(array_filter($t, fn($w) => strlen($w) > 1)) < 2) continue;
        $toks[$p['id']] = $t;
        foreach ($t as $w) if (strlen($w) >= 3) $blocks[substr($w, 0, 3)][$p['id']] = true;
    }
    // Cached for an hour: the comparison takes several seconds on ~20k patients.
    $cf = sys_get_temp_dir() . '/dup_similar_v2_' . md5($pdo->query("SELECT CONCAT(COUNT(*), MAX(updated_at), MAX(id)) FROM patients")->fetchColumn()) . '.json';
    if (is_file($cf) && time() - filemtime($cf) < 3600) {
        $buckets['similar'] = json_decode(file_get_contents($cf), true);
    } else {
        $adj = [];
        foreach ($blocks as $b) {
            $ids = array_keys($b); $n = count($ids);
            if ($n < 2 || $n > 300) continue;
            for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
                if (dup_similar($toks[$ids[$i]], $toks[$ids[$j]])) { $adj[$ids[$i]][$ids[$j]] = true; $adj[$ids[$j]][$ids[$i]] = true; }
            }
        }
        // Group = a patient plus everyone who matches that patient directly (no A~B~C chains)
        uasort($adj, fn($x, $y) => count($y) <=> count($x));
        $done = []; $out = [];
        foreach ($adj as $id => $nb) {
            if (isset($done[$id])) continue;
            $g = [$id]; $done[$id] = true;
            foreach ($nb as $o => $_) if (!isset($done[$o])) { $g[] = $o; $done[$o] = true; }
            if (count($g) > 1) $out[$id] = $g;
        }
        $buckets['similar'] = $out;
        file_put_contents($cf, json_encode($out));
    }

    $groups = []; $counts = array_fill_keys(array_keys($DUP_RULES), 0);
    foreach ($buckets as $r => $bs) {
        foreach ($bs as $key => $ids) {
            if (count($ids) < 2) continue;
            $counts[$r]++;
            if ($rule === '' || $rule === $r) $groups[] = ['rule' => $r, 'label' => $DUP_RULES[$r], 'key' => $key, 'ids' => $ids];
        }
    }
    usort($groups, fn($a, $b) => count($b['ids']) <=> count($a['ids']));
    $total = count($groups);
    $groups = array_slice($groups, ($page - 1) * $limit, $limit);

    // visit counts for the patients on this page only
    $need = array_values(array_unique(array_merge(...array_column($groups, 'ids') ?: [[]])));
    $visits = [];
    if ($need) {
        $q = $pdo->prepare("SELECT patient_id, COUNT(*) c FROM visits WHERE patient_id IN (" . implode(',', array_fill(0, count($need), '?')) . ") GROUP BY patient_id");
        $q->execute($need);
        $visits = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach ($groups as &$g) {
        $g['patients'] = array_map(function ($id) use ($byId, $visits) {
            $p = $byId[$id]; $p['visits'] = (int)($visits[$id] ?? 0); return $p;
        }, $g['ids']);
        $f = $g['patients'][0];
        if ($g['rule'] === 'name') $g['value'] = strtoupper($f['first_name'] . ' ' . $f['last_name']);
        elseif ($g['rule'] === 'phone') $g['value'] = $f['phone'];
        elseif ($g['rule'] === 'similar') $g['value'] = implode(' ≈ ', array_slice(array_unique(array_map(fn($q) => strtoupper($q['first_name'] . ' ' . $q['last_name']), $g['patients'])), 0, 3));
        elseif ($g['rule'] === 'nid') $g['value'] = $f['national_id'];
        else { [$d, $sx, , $nm] = explode('|', $g['key']) + [null, null, null, '']; $g['value'] = strtoupper($nm) . ' · ' . $d . ' · ' . $sx; }
        unset($g['ids'], $g['key']);
    }
    echo json_encode(['success' => true, 'groups' => $groups, 'counts' => $counts, 'total' => $total, 'page' => $page, 'pages' => (int)ceil($total / $limit)]);
    exit;
}

require_once __DIR__ . '/includes/header.php';
$subModule = 'duplication';
$inp = 'padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;';
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;"><div><h2 style="font-size:24px;font-weight:600;">Reports</h2><p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Financial and operational reports</p></div></div>
<?php require __DIR__ . '/includes/report_tabs.php'; ?>
<p style="color:var(--gray-500);font-size:14px;margin-bottom:12px;">Potential duplicate patients. These are matches to review, not confirmed duplicates.</p>

<div style="background:white;border-radius:var(--radius);padding:16px 20px;box-shadow:var(--shadow);margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
  <div>
    <label style="font-size:11px;font-weight:600;color:var(--gray-500);display:block;margin-bottom:2px;">Match on</label>
    <select id="dup-rule" style="<?php echo $inp; ?>" onchange="dupPage=1;dupLoad()">
      <option value="">All rules</option>
      <?php foreach ($DUP_RULES as $k => $l) echo '<option value="' . $k . '">' . htmlspecialchars($l) . '</option>'; ?>
    </select>
  </div>
  <div id="dup-chips" style="display:flex;gap:8px;flex-wrap:wrap;"></div>
  <div id="dup-toolbar" style="margin-left:auto;"></div>
</div>

<div id="dup-printarea" style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;">
  <table style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead><tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
      <th style="padding:9px 10px;text-align:left;">Group</th><th style="padding:9px 10px;text-align:left;">Patient No</th><th style="padding:9px 10px;text-align:left;">First name</th><th style="padding:9px 10px;text-align:left;">Last name</th>
      <th style="padding:9px 10px;text-align:left;">Sex</th><th style="padding:9px 10px;text-align:left;">Birth date</th><th style="padding:9px 10px;text-align:left;">Phone</th>
      <th style="padding:9px 10px;text-align:left;">National ID</th><th style="padding:9px 10px;text-align:center;">Visits</th><th style="padding:9px 10px;text-align:left;">Registered</th><th style="padding:9px 10px;text-align:left;">Registered by</th>
    </tr></thead>
    <tbody id="dup-body"></tbody>
  </table>
</div>
<div id="dup-pager" style="display:flex;gap:8px;align-items:center;justify-content:center;margin:14px 0;font-size:13px;"></div>

<script>
var dupPage = 1;
function dupEsc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
if (typeof rptToolbar === 'function') rptToolbar('dup-toolbar', {elementId:'dup-printarea', tableId:'dup-printarea', title:'Potential duplicate patients', filename:'Duplicate_Patients'});
function dupLoad(){
  var body = document.getElementById('dup-body');
  body.innerHTML = '<tr><td colspan="11" style="padding:40px;text-align:center;"><i class="fas fa-spinner fa-spin"></i></td></tr>';
  var p = new URLSearchParams({ajax:1, rule:document.getElementById('dup-rule').value, page:dupPage});
  fetch('duplication.php?' + p, {credentials:'same-origin'}).then(function(r){ return r.json(); }).then(function(j){
    var labels = <?php echo json_encode($DUP_RULES); ?>;
    document.getElementById('dup-chips').innerHTML = Object.keys(j.counts).map(function(k){
      return '<span style="padding:4px 12px;background:var(--gray-100);border-radius:20px;font-size:12px;font-weight:600;">' + dupEsc(labels[k]) + ': ' + j.counts[k] + '</span>';
    }).join('');
    var TD = 'padding:8px 10px;border-bottom:1px solid var(--gray-100);';
    body.innerHTML = j.groups.length ? j.groups.map(function(g, gi){
      var n = (j.page - 1) * 25 + gi + 1;
      return '<tr style="background:var(--gray-50);"><td colspan="11" style="padding:8px 10px;font-weight:600;">#' + n + ' · ' + dupEsc(g.label) + ': <span style="color:var(--primary-color);font-size:14px;">' + dupEsc(g.value) + '</span> · ' + g.patients.length + ' records</td></tr>' +
        g.patients.map(function(p){
          return '<tr><td style="' + TD + '"></td><td style="' + TD + '">' + dupEsc(p.patient_no) + '</td><td style="' + TD + 'font-weight:600;">' + dupEsc(p.first_name) + '</td><td style="' + TD + 'font-weight:600;">' + dupEsc(p.last_name) + '</td><td style="' + TD + '">' + dupEsc(p.gender) +
            '</td><td style="' + TD + '">' + dupEsc(p.date_of_birth) + '</td><td style="' + TD + '">' + dupEsc(p.phone) + '</td><td style="' + TD + '">' + dupEsc(p.national_id) +
            '</td><td style="' + TD + 'text-align:center;">' + p.visits + '</td><td style="' + TD + '">' + dupEsc(String(p.created_at).slice(0, 10)) + '</td><td style="' + TD + '">' + dupEsc(p.registered_by || '—') + '</td></tr>';
        }).join('');
    }).join('') : '<tr><td colspan="11" style="padding:40px;text-align:center;color:var(--gray-400);">No potential duplicates found.</td></tr>';
    var btn = 'padding:6px 14px;border:1px solid var(--gray-200);border-radius:6px;background:white;cursor:pointer;';
    document.getElementById('dup-pager').innerHTML = j.pages > 1 ?
      '<button style="' + btn + '" ' + (j.page <= 1 ? 'disabled' : '') + ' onclick="dupPage--;dupLoad()">Prev</button><span>Page ' + j.page + ' / ' + j.pages + ' (' + j.total + ' groups)</span><button style="' + btn + '" ' + (j.page >= j.pages ? 'disabled' : '') + ' onclick="dupPage++;dupLoad()">Next</button>' :
      '<span>' + j.total + ' groups</span>';
  });
}
dupLoad();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

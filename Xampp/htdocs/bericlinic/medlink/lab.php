<?php
// public/lab.php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/lab_rules.php';
// WIDAL: two answers, TO and TH (titres such as 1/80). Replaces only the empty placeholder parameter (named WIDAL, unit 00, range 0-0);
// parameters set by hand in Test Settings are left alone.
try {
    $wq = $pdo->query("SELECT s.id, COUNT(p.id) AS n, MAX(p.test_name) AS nm, MAX(COALESCE(p.normal_max, 0)) AS mx FROM service_catalog s LEFT JOIN lab_test_parameters p ON p.service_id = s.id
        WHERE UPPER(TRIM(s.procedure_name)) = 'WIDAL' GROUP BY s.id");
    foreach ($wq->fetchAll(PDO::FETCH_ASSOC) as $w) {
        if (!((int)$w['n'] === 0 || ((int)$w['n'] === 1 && strtoupper(trim((string)$w['nm'])) === 'WIDAL' && (float)$w['mx'] == 0))) continue;
        $pdo->prepare("DELETE FROM lab_test_parameters WHERE service_id = ?")->execute([$w['id']]);
        $ins = $pdo->prepare("INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, normal_min, normal_max, options, normal_value, sort_order) VALUES (?, ?, 'numeric_text', '', NULL, NULL, NULL, '< 1/80', ?)");
        $ins->execute([$w['id'], 'TO', 1]);
        $ins->execute([$w['id'], 'TH', 2]);
    }
} catch (Throwable $e) { error_log('widal params: ' . $e->getMessage()); }
// Normal range / unit for every exam on the Test Requests lines (once; marker lab_ranges_v1). Only fills what is EMPTY:
// values typed in Test Settings are never changed, and every value here can be edited there.
try {
    if (!$pdo->query("SELECT 1 FROM hospital_settings WHERE setting_key = 'lab_ranges_v1' LIMIT 1")->fetchColumn()) {
        // expected answer of the word results, by parameter name
        $expected = [
            'GRAM STAIN' => 'No organisms seen', 'stool direct exam' => 'No parasites seen', 'ECBU' => 'Nothing abnormal',
            'VAGINAL SUAB(FV)' => 'Normal flora', 'URETHRAL SUAB ( FU)' => 'Normal flora', 'STAINING' => 'Normal flora',
            'RHEUMATOID FACTOR (RF)' => 'Negative', 'H.PYLOR IN STOOL' => 'Negative', 'H.PYLOR IN BLOOD' => 'Negative',
            'RUBELLA' => 'Negative', 'TOXO' => 'Negative', 'AGHBS ( HBV)' => 'Negative', 'GLUCOSIRIA' => 'Negative',
            'ALBUMINURIA/ PROTEINURIA' => 'Negative', 'Blood Smears' => 'Negative', 'Rapid Diagnostic Tests for Malaria' => 'Negative',
            'Stools Samples TOTAL' => 'RAS',
        ];
        $u = $pdo->prepare("UPDATE lab_test_parameters SET normal_value = ? WHERE test_name = ? AND COALESCE(normal_value, '') = ''");
        foreach ($expected as $param => $val) $u->execute([$val, $param]);
        $pdo->exec("UPDATE lab_test_parameters SET normal_value = '< 200', unit = 'IU/mL' WHERE test_name = 'ASLO' AND COALESCE(normal_value, '') = '' AND COALESCE(unit, '') = ''");
        $pdo->exec("UPDATE lab_test_parameters p JOIN service_catalog s ON s.id = p.service_id SET p.unit = 'titre' WHERE UPPER(TRIM(s.procedure_name)) = 'WIDAL' AND COALESCE(p.unit, '') = ''");
        // exams that are ordered but had nothing set up: one line each (only if the exam still has no parameter)
        $new = [
            ['GLUCOSE GEN 3', 'Glucose', 'numeric', 'mg/dl', 70, 110, null],
            ['AMYLASE-SERUM/URINE', 'Amylase', 'numeric', 'U/L', 28, 100, null],
            ['CRÉATININE', 'CREATININE', 'numeric', 'mg/dl', 0.6, 1.4, null],
            ['Urine glucose concentration', 'Urine glucose', 'pos_neg', '', null, null, 'Negative'],
        ];
        $ins = $pdo->prepare("INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, normal_min, normal_max, options, normal_value, sort_order)
            SELECT s.id, ?, ?, ?, ?, ?, ?, ?, 1 FROM service_catalog s WHERE s.procedure_name = ? AND NOT EXISTS (SELECT 1 FROM lab_test_parameters p WHERE p.service_id = s.id)");
        foreach ($new as [$svc, $name, $type, $unit, $min, $max, $nv]) $ins->execute([$name, $type, $unit, $min, $max, $type === 'pos_neg' ? 'Negative,Positive' : null, $nv, $svc]);
        $pdo->exec("INSERT IGNORE INTO hospital_settings (setting_key, setting_value) VALUES ('lab_ranges_v1', '1')");
    }
} catch (Throwable $e) { error_log('lab ranges: ' . $e->getMessage()); }

// Get sub-module parameter and action
$subModule = isset($_GET['sub']) ? $_GET['sub'] : 'test-requests';
// Sample Collection and Results Entry are done from Test Requests now (patient dropdown): their old links open Test Requests
if (in_array($subModule, ['sample-collection', 'results'], true)) $subModule = 'test-requests';
$action = isset($_GET['action']) ? $_GET['action'] : 'list';

// Page title mapping
$subModuleTitles = [
    'test-requests' => 'Test Requests',
    'sample-collection' => 'Sample Collection',
    'results' => 'Results Entry',
    'consumption' => 'Confirm Item Consumption & Deduct Stock',
    'pathology' => 'Pathology',
    'microbiology' => 'Microbiology',
    'blood-bank' => 'Blood Bank',
    'statistics' => 'Laboratory Statistics',
    'test-settings' => 'Laboratory Test Settings'
];

$currentTitle = isset($subModuleTitles[$subModule]) ? $subModuleTitles[$subModule] : 'Laboratory';
?>

<!-- Page Header -->
<style>
.notif-bell-wrap{position:relative;display:inline-block;}
.notif-bell-btn{position:relative;padding:10px 14px;background:white;border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:16px;color:var(--gray-600);transition:all .2s;}
.notif-bell-btn:hover{background:var(--gray-50);color:var(--primary-color);}
.notif-bell-btn .notif-count{position:absolute;top:-4px;right:-4px;background:#dc2626;color:white;font-size:10px;font-weight:700;min-width:18px;height:18px;border-radius:9px;display:flex;align-items:center;justify-content:center;padding:0 4px;}
.notif-dropdown{display:none;position:absolute;top:calc(100% + 8px);right:0;width:380px;max-height:420px;background:white;border:1px solid var(--gray-200);border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,0.15);z-index:9999;overflow:hidden;}
.notif-dropdown.show{display:block;}
.notif-dropdown-header{padding:14px 16px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;}
.notif-dropdown-header h4{font-size:14px;font-weight:700;margin:0;}
.notif-dropdown-body{max-height:340px;overflow-y:auto;}
.notif-item{padding:12px 16px;border-bottom:1px solid var(--gray-100);cursor:pointer;transition:background .15s;}
.notif-item:hover{background:var(--gray-50);}
.notif-item.unread{background:#eff6ff;border-left:3px solid #2563eb;}
.notif-item .notif-title{font-size:13px;font-weight:600;color:var(--gray-900);}
.notif-item .notif-msg{font-size:12px;color:var(--gray-600);margin-top:2px;}
.notif-item .notif-time{font-size:10px;color:var(--gray-400);margin-top:4px;}
.notif-item .notif-mark-btn{margin-top:6px;padding:4px 10px;background:#d1fae5;color:#065f46;border:none;border-radius:4px;font-size:11px;font-weight:600;cursor:pointer;}
.notif-item .notif-mark-btn:hover{background:#a7f3d0;}
.notif-empty{padding:40px;text-align:center;color:var(--gray-400);font-size:13px;}
.notif-mute-btn{position:relative;padding:10px 14px;background:white;border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:16px;color:var(--gray-600);transition:all .2s;}
.notif-mute-btn:hover{background:var(--gray-50);color:var(--primary-color);}
.notif-mute-btn.muted{color:#dc2626;border-color:#fecaca;background:#fef2f2;}
</style>

<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 16px;">
    <div>
        <h2 style="font-size: 24px; font-weight: 600; color: var(--gray-900);"><?php echo $currentTitle; ?></h2>
        <p style="color: var(--gray-500); font-size: 14px; margin-top: 4px;">
            <?php 
            $descriptions = [
                'test-requests' => 'Manage laboratory test requests from doctors',
                'sample-collection' => 'Collect and label patient samples',
                'results' => 'Enter and manage test results',
                'consumption' => 'Confirm consumable inventory items used for tests and deduct quantities from laboratory stock',
                'pathology' => 'Pathology testing and analysis',
                'microbiology' => 'Microbiology testing and culture',
                'blood-bank' => 'Manage blood donation and inventory',
                'test-settings' => 'Configure laboratory tests and settings'
            ];
            echo isset($descriptions[$subModule]) ? $descriptions[$subModule] : 'Laboratory Management';
            ?>
        </p>
    </div>
    <div style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center;">
        <!-- Notification Bell -->
        <div class="notif-bell-wrap" id="notif-bell-wrap">
          <button class="notif-bell-btn" onclick="notifToggleDropdown()" title="Notifications">
            <i class="fas fa-bell"></i>
            <span class="notif-count" id="notif-count" style="display:none;">0</span>
          </button>
          <div class="notif-dropdown" id="notif-dropdown">
            <div class="notif-dropdown-header">
              <h4><i class="fas fa-bell" style="color:var(--primary-color);margin-right:6px;"></i> Notifications</h4>
              <button onclick="notifMarkAllRead()" style="padding:4px 10px;background:var(--gray-100);border:1px solid var(--gray-200);border-radius:4px;font-size:11px;cursor:pointer;font-weight:500;">Mark all read</button>
            </div>
            <div class="notif-dropdown-body" id="notif-list">
              <div class="notif-empty"><i class="fas fa-check-circle" style="font-size:24px;display:block;margin-bottom:8px;color:var(--gray-300);"></i>No notifications</div>
            </div>
          </div>
        </div>
        <!-- Sound Mute Toggle -->
        <button class="notif-mute-btn" id="notif-mute-btn" onclick="notifToggleMute()" title="Mute/Unmute notification sounds">
          <i class="fas fa-volume-up"></i>
        </button>
        <?php if ($action == 'list' && in_array($subModule, ['test-requests', 'sample-collection', 'results', 'pathology', 'microbiology', 'blood-bank'])): ?>
        <button onclick="window.location.href='lab.php?module=lab&sub=<?php echo $subModule; ?>&action=add'" style="padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-plus"></i> Add New
        </button>
        <?php endif; ?>
        <?php if ($action != 'list'): ?>
        <button onclick="window.location.href='lab.php?module=lab&sub=<?php echo $subModule; ?>'" style="padding: 10px 20px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-arrow-left"></i> Back
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Laboratory Sub-Module Navigation Tabs -->
<div style="display: flex; gap: 6px; margin-bottom: 22px; background: white; padding: 6px; border-radius: 10px; box-shadow: var(--shadow); overflow-x: auto; width: fit-content; max-width: 100%; flex-wrap: wrap;">
    <button onclick="location.href='lab.php?module=lab&sub=test-requests'" style="padding: 8px 16px; border: none; border-radius: 8px; font-size: 13px; font-weight: 500; cursor: pointer; white-space: nowrap; <?php echo $subModule=='test-requests'?'background:var(--primary-color);color:white;font-weight:600;':'background:transparent;color:var(--gray-600);';?>"><i class="fas fa-list"></i> Test Requests</button>
    <!-- Sample Collection and Results Entry: done from the Test Requests patient dropdown (tabs hidden) -->
    <button onclick="location.href='lab.php?module=lab&sub=statistics'" style="padding: 8px 16px; border: none; border-radius: 8px; font-size: 13px; font-weight: 500; cursor: pointer; white-space: nowrap; <?php echo $subModule=='statistics'?'background:var(--primary-color);color:white;font-weight:600;':'background:transparent;color:var(--gray-600);';?>"><i class="fas fa-chart-bar"></i> Statistics</button>
    <button onclick="location.href='lab.php?module=lab&sub=test-settings'" style="padding: 8px 16px; border: none; border-radius: 8px; font-size: 13px; font-weight: 500; cursor: pointer; white-space: nowrap; <?php echo $subModule=='test-settings'?'background:var(--primary-color);color:white;font-weight:600;':'background:transparent;color:var(--gray-600);';?>"><i class="fas fa-cogs"></i> Settings</button>
</div>

<script>
window.labBasePath = (typeof _apiBase !== 'undefined' ? _apiBase.replace(/\/api\.php.*$/, '') : '<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>');
var labBasePath = window.labBasePath;
if(typeof esc !== 'function'){
  function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');}
}

// Universal Excel / CSV export helper for Laboratory
function labDownloadExcel(filename, sheetName, headers, rows) {
  if (!rows || !rows.length) { alert('No data to export in ' + (sheetName || 'sheet') + '.'); return; }
  if (typeof XLSX !== 'undefined') {
    const wb = XLSX.utils.book_new();
    const ws = XLSX.utils.aoa_to_sheet([headers, ...rows]);
    ws['!cols'] = headers.map(h => ({ wch: Math.max(14, Math.min(42, String(h || '').length + 6)) }));
    XLSX.utils.book_append_sheet(wb, ws, sheetName || 'Data');
    XLSX.writeFile(wb, filename + '.xlsx');
  } else {
    const q = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
    const csv = '﻿' + [headers, ...rows].map(r => r.map(q).join(',')).join('\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([csv], {type:'text/csv;charset=utf-8;'}));
    a.download = filename + '.csv';
    document.body.appendChild(a); a.click(); a.remove();
  }
}

// Escape for HTML text and attributes (pages redefine esc() without quote escaping)
function labEsc(s){return String(s??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');}

// Saved lab result: structured results are a JSON array of {test_name, value, unit, normal_min, normal_max}
function labParseResult(result){
  if(!result || String(result).trim()[0] !== '[') return null;
  try { const r = JSON.parse(result); return Array.isArray(r) ? r : null; } catch(e){ return null; }
}

// Saved result → HTML: table with Low/High flags for structured results, plain text otherwise
function labResultHtml(result){
  const rows = (labParseResult(result) || null) && labParseResult(result).filter(r => r.test_name !== 'Overall result');   // the old "Overall result" line is no longer shown
  if(!rows) return `<div style="font-size:12px;white-space:pre-wrap;font-family:monospace;color:var(--gray-800);">${labEsc(result||'')}</div>`;
  return `<table style="width:100%;border-collapse:collapse;font-size:12px;">
    <thead><tr style="border-bottom:1px solid var(--gray-200);">
      <th style="padding:4px 8px;text-align:left;">Parameter</th>
      <th style="padding:4px 8px;text-align:center;">Result</th>
      <th style="padding:4px 8px;text-align:center;">Unit</th>
      <th style="padding:4px 8px;text-align:center;">Normal Range</th>
      <th style="padding:4px 8px;text-align:center;">Status</th>
    </tr></thead><tbody>
    ${rows.map(r=>{
      if(r.param_type === 'note') return `<tr><td colspan="5" style="padding:6px 8px;font-size:12px;color:var(--gray-700);"><strong>Note:</strong> ${labEsc(r.value)}</td></tr>`;
      const val=parseFloat(r.value);
      const min=r.normal_min!=null&&r.normal_min!==''?parseFloat(r.normal_min):null;
      const max=r.normal_max!=null&&r.normal_max!==''?parseFloat(r.normal_max):null;
      let flag='';
      const choice = r.param_type === 'pos_neg' || (r.normal_value && r.param_type !== 'numeric');
      if(choice){
        flag = r.value ? (String(r.value).trim().toLowerCase() === String(r.normal_value||'Negative').trim().toLowerCase()
          ? '<span style="color:#059669;font-weight:600;">Normal</span>'
          : '<span style="color:#dc2626;font-weight:700;">Abnormal</span>') : '';
      } else if(r.param_type === 'numeric_text' && isNaN(val)){
        const w = String(r.value||'').trim().toLowerCase();   // words on a "number or words" parameter: only Negative / Positive carry a flag
        flag = w === 'negative' ? '<span style="color:#059669;font-weight:600;">Normal</span>' : (w === 'positive' ? '<span style="color:#dc2626;font-weight:700;">Abnormal</span>' : '');
      } else if(!isNaN(val)&&min!=null&&max!=null){
        if(val<min) flag='<span style="color:#dc2626;font-weight:700;">↓ Low</span>';
        else if(val>max) flag='<span style="color:#dc2626;font-weight:700;">↑ High</span>';
        else flag='<span style="color:#059669;font-weight:600;">Normal</span>';
      }
      return `<tr style="border-bottom:1px solid var(--gray-100);">
        <td style="padding:4px 8px;font-weight:500;">${labEsc(r.test_name)}</td>
        <td style="padding:4px 8px;text-align:center;font-weight:700;">${labEsc(r.value||'—')}</td>
        <td style="padding:4px 8px;text-align:center;color:var(--gray-500);">${labEsc(r.unit||'')}</td>
        <td style="padding:4px 8px;text-align:center;color:var(--gray-500);">${choice?labEsc(r.normal_value||'Negative'):(min!=null&&max!=null?min+' - '+max:'—')}</td>
        <td style="padding:4px 8px;text-align:center;">${flag}</td>
      </tr>`;
    }).join('')}
  </tbody></table>`;
}

// Multi-select result chip: toggles the option in the hidden input (comma-separated)
function labToggleMultiOption(btn, orderId){
  const wrap = btn.closest('.lab-multiselect-wrap-'+orderId);
  const hidden = wrap && wrap.querySelector('.lab-param-input-'+orderId);
  if(!hidden) return;
  const opt = btn.dataset.opt;
  const cur = hidden.value ? hidden.value.split(',').map(x=>x.trim()).filter(Boolean) : [];
  const i = cur.indexOf(opt);
  if(i > -1) cur.splice(i, 1); else cur.push(opt);
  hidden.value = cur.join(', ');
  const on = i === -1;
  btn.style.background = on ? '#eff6ff' : 'white';
  btn.style.borderColor = on ? 'var(--primary-color)' : 'var(--gray-300)';
  btn.style.color = on ? 'var(--primary-color)' : 'var(--gray-700)';
  btn.textContent = (on ? '✓ ' : '+ ') + opt;
}

// Optional free-text note stored as a trailing {param_type:'note'} entry of the structured result ([] when empty)
function labNoteEntry(orderId){
  const el = document.getElementById('lab-note-'+orderId);
  const v = el ? el.value.trim() : '';
  return v ? [{test_name:'Note', value:v, param_type:'note', unit:'', normal_min:null, normal_max:null, normal_value:''}] : [];
}

// Structured result from an order's parameter inputs (null when the test has no parameters)
function labCollectParams(orderId){
  const inputs = document.querySelectorAll('.lab-param-input-'+orderId);
  if(!inputs.length) return null;
  return [...inputs].map(inp => ({
    test_name: inp.dataset.name,
    value: inp.value.trim(),
    param_type: inp.dataset.type || 'numeric',
    unit: inp.dataset.unit || '',
    normal_min: inp.dataset.min || null,
    normal_max: inp.dataset.max || null,
    normal_value: inp.dataset.normal || ''
  }));
}

// Parameters of a test by its name, asked once per page (several patients often have the same test)
const labParamCache = {};
// Exams with only free-text findings (swabs, gram stain, stool direct, ...) also get a Positive / Negative choice, so statistics can count them
const LAB_OVERALL = <?php echo json_encode(LAB_OVERALL); ?>, LAB_POSNEG = new RegExp(<?php echo json_encode(LAB_POSNEG_EXAMS); ?>, 'i');
// No separate "Overall result" line any more: an exam has only the parameters set in Test Settings (one free line when none)
function labWithOverall(testName, params){ return (params || []).filter(p => p.test_name !== LAB_OVERALL); }
function labParamsFor(testName){
  const k = String(testName).toLowerCase();
  return labParamCache[k] = labParamCache[k] || (async()=>{
    const j = await (await fetch(labBasePath+'/api.php?endpoint=service-catalog&search='+encodeURIComponent(testName))).json();
    if(!j.success||!j.data||!j.data.length) return labWithOverall(testName, []);
    const match = j.data.find(s=>(s.procedure_name||'').toLowerCase()===k) || j.data[0];
    const pj = await (await fetch(labBasePath+'/api.php?endpoint=patients/billing&action=lab_params&service_id='+match.id)).json();
    return labWithOverall(testName, pj.success&&pj.data ? pj.data : []);
  })().catch(e=>{ delete labParamCache[k]; throw e; });
}
// What "Collect Sample" writes in the result field is not a result: never offered as one
const labRealResult = r => /^\s*Sample collected\b/i.test(r||'') ? '' : (r||'');

// Load parameters for a specific test order and replace textarea with param fields (values from a saved draft are kept)
async function labLoadParamsForOrder(orderId, testName, savedResult){
  try{
    const params=await labParamsFor(testName);
    if(!params.length) return; // No parameters, keep textarea
    const area=document.getElementById('lab-result-area-'+orderId);
    if(!area) return;
    const textarea=document.getElementById('lab-result-'+orderId);
    const saved={};
    const savedRaw = savedResult ?? (textarea ? textarea.value : '');
    const savedRows = labParseResult(savedRaw) || [];
    savedRows.forEach(x=>{ if(x.param_type !== 'note') saved[x.test_name]=x.value; });
    if(!savedRows.length) saved['Findings'] = labRealResult(savedRaw).trim().replace(/\s*\n\s*/g, '; ');   // saved as plain text before the exam had fields
    const savedNote = (savedRows.find(x=>x.param_type === 'note') || {}).value || '';

    // Replace textarea with parameter input fields
    area.innerHTML=`
      <label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin-bottom:6px;">Test Parameters</label>
      <table style="width:100%;border-collapse:collapse;font-size:12px;">
        <thead><tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
          <th style="padding:6px 8px;text-align:left;">Parameter</th>
          <th style="padding:6px 8px;text-align:center;">Result</th>
          <th style="padding:6px 8px;text-align:center;">Unit</th>
          <th style="padding:6px 8px;text-align:center;">Normal Range</th>
        </tr></thead><tbody>
        ${params.map(p=>{
          const prev = saved[p.test_name] ?? '';
          const base = `class="lab-param-input-${orderId}" data-name="${labEsc(p.test_name||'')}"`;
          const opts = (p.options||'').split(',').map(x=>x.trim()).filter(Boolean);
          let input, ref;
          if(p.param_type === 'pos_neg'){
            input = `<select ${base} data-type="pos_neg" data-unit="" data-min="" data-max="" data-normal="Negative" style="padding:4px 6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;background:white;width:100%;font-weight:600;"><option value="">Select result</option><option value="Negative" ${prev==='Negative'?'selected':''}>Negative</option><option value="Positive" ${prev==='Positive'?'selected':''}>Positive</option></select>`;
            ref = 'Negative';
          } else if(p.param_type === 'select'){
            input = `<select ${base} data-type="select" data-unit="" data-min="" data-max="" data-normal="${labEsc(p.normal_value||'')}" style="padding:4px 6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;background:white;width:100%;"><option value="">Select result</option>${opts.map(o=>`<option value="${labEsc(o)}" ${prev===o?'selected':''}>${labEsc(o)}</option>`).join('')}</select>`;
            ref = p.normal_value || '—';
          } else if(p.param_type === 'multi_select'){
            const sel = prev ? String(prev).split(',').map(x=>x.trim()) : [];
            input = `<div class="lab-multiselect-wrap-${orderId}"><input type="hidden" ${base} data-type="multi_select" data-unit="" data-min="" data-max="" data-normal="${labEsc(p.normal_value||'')}" value="${labEsc(prev)}"><div style="display:flex;flex-wrap:wrap;gap:4px;max-width:320px;">${opts.map(o=>{
              const on = sel.includes(o);
              return `<button type="button" data-opt="${labEsc(o)}" onclick="labToggleMultiOption(this, ${orderId})" style="padding:3px 8px;border-radius:12px;font-size:11px;cursor:pointer;border:1px solid ${on?'var(--primary-color)':'var(--gray-300)'};background:${on?'#eff6ff':'white'};color:${on?'var(--primary-color)':'var(--gray-700)'};">${on?'✓ ':'+ '}${labEsc(o)}</button>`;
            }).join('')}</div></div>`;
            ref = p.normal_value || 'Multi-select';
          } else if(p.param_type === 'text'){
            input = `<input type="text" ${base} data-type="text" data-unit="" data-min="" data-max="" data-normal="" value="${labEsc(prev)}" placeholder="Findings / observation..." style="width:100%;padding:4px 6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;">`;
            ref = 'Observation';
          } else {
            input = `<input type="text" ${base} data-type="${p.param_type==='numeric_text'?'numeric_text':'numeric'}" data-unit="${labEsc(p.unit||'')}" data-min="${p.normal_min!=null?p.normal_min:''}" data-max="${p.normal_max!=null?p.normal_max:''}" data-normal="" value="${labEsc(prev)}" style="width:80px;padding:4px 6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;text-align:center;" placeholder="—">`;
            ref = p.normal_min!=null&&p.normal_max!=null ? p.normal_min+' - '+p.normal_max : '—';
          }
          return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:6px 8px;font-weight:500;">${labEsc(p.test_name)}</td>
          <td style="padding:6px 8px;text-align:center;">${input}</td>
          <td style="padding:6px 8px;text-align:center;color:var(--gray-500);">${labEsc(p.unit||'')}</td>
          <td style="padding:6px 8px;text-align:center;color:var(--gray-500);">${labEsc(ref)}</td>
        </tr>`;
        }).join('')}
      </tbody></table>
      <label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin:10px 0 4px;">Additional Note (optional)</label>
      <textarea id="lab-note-${orderId}" rows="2" placeholder="Additional note..." style="width:100%;padding:6px 8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;resize:vertical;">${labEsc(savedNote)}</textarea>`;
  }catch(e){ /* Keep textarea as fallback */ }
}
</script>

<!-- ============================================
TEST REQUESTS
============================================ -->
<?php if ($subModule == 'test-requests'): ?>

<?php if ($action == 'add'): ?>
<!-- NEW TEST REQUEST FORM -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900); margin-bottom: 20px;">
        <i class="fas fa-vial" style="color: var(--primary-color);"></i> New Test Request
    </h3>
    <form>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Request ID <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="text" placeholder="e.g., LAB-2024-001" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Patient <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Patient</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Test Type <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Test</option>
                    <option value="blood-count">Complete Blood Count</option>
                    <option value="urine-analysis">Urine Analysis</option>
                    <option value="liver-function">Liver Function Test</option>
                    <option value="kidney-function">Kidney Function Test</option>
                    <option value="thyroid">Thyroid Profile</option>
                    <option value="lipid-profile">Lipid Profile</option>
                    <option value="blood-culture">Blood Culture</option>
                    <option value="urine-culture">Urine Culture</option>
                    <option value="biopsy">Biopsy</option>
                    <option value="hiv">HIV Test</option>
                    <option value="covid">COVID-19 Test</option>
                    <option value="malaria">Malaria Test</option>
                    <option value="pregnancy">Pregnancy Test</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Requesting Doctor <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Doctor</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Department <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Department</option>
                    <option value="opd">General OPD</option>
                    <option value="emergency">Emergency</option>
                    <option value="icu">ICU</option>
                    <option value="pediatrics">Pediatrics</option>
                    <option value="cardiology">Cardiology</option>
                    <option value="neurology">Neurology</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Priority <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="routine">Routine</option>
                    <option value="urgent">Urgent</option>
                    <option value="stat">STAT (Immediate)</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Request Date <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="date" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Status <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="pending">Pending</option>
                    <option value="sample-collected">Sample Collected</option>
                    <option value="processing">Processing</option>
                    <option value="completed">Completed</option>
                    <option value="cancelled">Cancelled</option>
                </select>
            </div>
            <div style="grid-column: 1 / -1;">
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Clinical Information
                </label>
                <textarea rows="2" placeholder="Enter clinical notes and relevant information" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--gray-200);">
            <button type="submit" style="flex: 1; padding: 12px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
                <i class="fas fa-save"></i> Submit Request
            </button>
            <button type="reset" style="padding: 12px 24px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-undo"></i> Reset
            </button>
        </div>
    </form>
</div>
<?php else: ?>
<!-- LAB WORKFLOW: Patient List → Click → Full Page Orders -->

<!-- Patient List View -->
<div id="lab-list-view" style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;">
  <div style="padding:14px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
    <h3 style="font-size:15px;font-weight:600;color:var(--gray-900);"><i class="fas fa-users" style="color:var(--primary-color);"></i> Patients with Lab Orders</h3>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
      <input type="date" id="lab-date-from" onchange="labLoadPatients()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;" title="From date">
      <span style="font-size:12px;color:var(--gray-400);">to</span>
      <input type="date" id="lab-date-to" onchange="labLoadPatients()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;" title="To date">
      <select onchange="labSetDatePreset(this.value);this.value='';" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;" title="Date presets"><option value="">Quick range</option><option value="today">Today</option><option value="yesterday">Yesterday</option><option value="week">Last 7 days</option><option value="month">This month</option><option value="all">All dates</option></select>
      <input type="text" id="lab-patient-search" placeholder="Search patient (all dates)..." oninput="clearTimeout(window._labQT);window._labQT=setTimeout(labLoadPatients,400)" style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:200px;">
      <button onclick="labLoadPatients()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
      <button onclick="labBulkOpen()" style="padding:8px 14px;background:var(--primary-color);color:white;border:none;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600;"><i class="fas fa-tasks"></i> Enter several results</button>
      <button onclick="labExportPatientsList()" style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:6px;cursor:pointer;font-size:12px;" title="Export to Excel"><i class="fas fa-file-excel"></i> Excel</button>
    </div>
  </div>
  <div style="overflow-x:auto;">
    <table style="width:100%;border-collapse:collapse;font-size:13px;">
      <thead><tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
        <th style="padding:12px 16px;text-align:left;font-weight:600;">#</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Patient</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Patient No.</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Age / Gender</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Insurance</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Requested by</th>
        <th style="padding:12px 16px;text-align:left;font-weight:600;">Requested at</th>
        <th style="padding:12px 16px;text-align:center;font-weight:600;">Pending</th>
        <th style="padding:12px 16px;text-align:center;font-weight:600;">Completed</th>
        <th style="padding:12px 16px;text-align:center;font-weight:600;">Total</th>
      </tr></thead>
      <tbody id="lab-patient-tbody">
        <tr><td colspan="10" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:20px;"></i></td></tr>
      </tbody>
    </table>
  </div>
  <div id="lab-pagination" style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--gray-200);">
    <span id="lab-page-info" style="font-size:12px;color:var(--gray-500);"></span>
    <div id="lab-page-btns" style="display:flex;gap:4px;"></div>
  </div>
</div>

<!-- Full Page: results of several patients, submitted together -->
<div id="lab-bulk-view" style="display:none;">
  <div style="margin-bottom:16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
    <button onclick="labBulkClose()" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-arrow-left"></i> Back to Patient List</button>
    <h3 style="font-size:16px;font-weight:600;">Enter several results</h3>
    <select id="lab-bulk-test" onchange="labBulkFilter()" title="Show one test only" style="margin-left:auto;padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;max-width:280px;"></select>
  </div>
  <div id="lab-bulk-body"></div>
  <div style="position:sticky;bottom:0;z-index:20;background:white;border:1px solid var(--gray-200);border-radius:var(--radius);box-shadow:var(--shadow);padding:12px 16px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
    <label style="font-size:13px;font-weight:600;cursor:pointer;"><input type="checkbox" id="lab-bulk-all" onchange="labBulkAll(this.checked)"> Select all filled in</label>
    <button id="lab-bulk-btn" onclick="labBulkSubmit()" disabled style="margin-left:auto;padding:9px 18px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;opacity:.5;">Submit selected (0)</button>
  </div>
</div>

<!-- Full Page: Patient Orders View -->
<div id="lab-orders-view" style="display:none;">
  <div style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;">
    <button onclick="labBackToList()" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-arrow-left"></i> Back to Patient List</button>
    <button onclick="vcOpen()" style="padding:8px 16px;background:#6d28d9;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;margin-left:auto;margin-right:8px;"><i class="fas fa-boxes-stacked"></i> Deduct Consumables</button>
    <button onclick="labExportSelectedPatient()" style="padding:8px 16px;background:#16a34a;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;margin-right:8px;"><i class="fas fa-file-excel"></i> Excel</button>
    <button onclick="labPrintOrders()" style="padding:8px 16px;background:var(--primary-color);color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-print"></i> Print</button>
  </div>
  <!-- Patient Header -->
  <div style="background:linear-gradient(135deg,#2563eb,#0ea5e9);border-radius:10px;padding:18px 24px;color:white;margin-bottom:20px;display:flex;align-items:center;gap:16px;">
    <div style="width:46px;height:46px;background:rgba(255,255,255,0.2);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;" id="lab-pt-avatar">?</div>
    <div style="flex:1;">
      <div style="font-size:17px;font-weight:700;" id="lab-pt-name">—</div>
      <div style="font-size:12px;opacity:0.9;" id="lab-pt-no">—</div>
    </div>
    <div style="text-align:right;">
      <div style="font-size:11px;opacity:0.8;">Orders</div>
      <div style="font-size:22px;font-weight:700;" id="lab-pt-count">0</div>
    </div>
  </div>
  <!-- Orders -->
  <div id="lab-orders-panel" style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);padding:20px;">
    <div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></div>
  </div>
</div>

<script>
var labBasePath = window.labBasePath || '<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>';
const labAPI = labBasePath+'/api.php?endpoint=consultation/consult&action=lab_orders';
let labPatients = [];
let labCurrentPage = 1;
const labPageSize = 15;

function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

async function labLoadPatients(){
  try{
    const from = document.getElementById('lab-date-from').value;
    const to   = document.getElementById('lab-date-to').value;
    let url = labAPI+'&type=all';
    const lq = (document.getElementById('lab-patient-search')?.value||'').trim();
    if(lq) url += '&search='+encodeURIComponent(lq); // a search looks through every date
    else {
      if(from) url += '&date_from='+encodeURIComponent(from);
      if(to)   url += '&date_to='+encodeURIComponent(to);
    }
    const r = await fetch(url);
    const j = await r.json();
    if(lq !== (document.getElementById('lab-patient-search')?.value||'').trim()) return; // typed on meanwhile: a newer load follows
    if(j.success && j.data){
      const visits = {};
      j.data.forEach(o => {
        const key = o.visit_id;
        if(!visits[key]){
          visits[key] = { visit_id:o.visit_id, patient_id:o.patient_id, patient_name:o.patient_name, patient_no:o.patient_no, gender:o.gender, date_of_birth:o.date_of_birth, insurance_company:o.insurance_company, visit_status:o.visit_status||'open', visit_date:o.visit_date||'', orders:[], pending:0, completed:0 };
        }
        visits[key].orders.push(o);
        // Who requested (each name once, in order) and when (the latest request of the visit)
        const by=(o.ordered_by_name||'').trim();
        if(by){ visits[key].requesters=visits[key].requesters||[]; if(!visits[key].requesters.includes(by)) visits[key].requesters.push(by); }
        if(o.ordered_at && (!visits[key].latest_order_date || String(o.ordered_at)>String(visits[key].latest_order_date))) visits[key].latest_order_date=o.ordered_at;
        // earliest test of the visit still waiting: gives the "1st, 2nd…" order of service
        if(o.status!=='completed' && o.status!=='cancelled' && o.ordered_at && (!visits[key].first_wait || String(o.ordered_at)<String(visits[key].first_wait))) visits[key].first_wait=o.ordered_at;
        // Visit badge: the least-paid lab bill (never blocks the test)
        const rank={unpaid:4,partial:3,approved:2,covered:1,paid:1};
        if((rank[o.pay_status]||0) > (rank[visits[key].pay_status]||0)) visits[key].pay_status=o.pay_status;
        if(o.status==='ordered'||o.status==='in_progress') visits[key].pending++;
        else visits[key].completed++;
      });
      labPatients = Object.values(visits);
      labExLoadParams();   // parameters of all exams fetched now, so a patient opens at once
      // Newest request first; the badge tells who has waited longest (1st = requested earliest, still waiting)
      labPatients.sort((a, b) => String(b.latest_order_date||'').localeCompare(String(a.latest_order_date||'')));
      labPatients.filter(v => v.first_wait).sort((a, b) => String(a.first_wait).localeCompare(String(b.first_wait))).forEach((v, i) => { v.turn = i + 1; });
      // Apply search filter only (dates already filtered by API)
      labFilterPatients();
    }
  }catch(e){
    document.getElementById('lab-patient-tbody').innerHTML='<tr><td colspan="10" style="padding:30px;text-align:center;color:#dc2626;">Error loading</td></tr>';
  }
}

// Small "1st, 2nd…" badge: order of service (the test requested earliest and still waiting = 1st)
function labOrdinal(n){ const s=['th','st','nd','rd'], m=n%100; return n+(s[(m-20)%10]||s[m]||s[0]); }
function labTurnBadge(n){ return `<span title="Order of service: ${labOrdinal(n)} to be served (requested earliest come first)" style="display:inline-block;min-width:30px;margin-right:6px;padding:1px 6px;border-radius:10px;font-size:11px;font-weight:700;text-align:center;background:${n===1?'#dc2626':n<=3?'#ea580c':'#1d4ed8'};color:#fff;vertical-align:middle;">${labOrdinal(n)}</span>`; }
// Request time as dd/mm/yyyy hh:mm, with "today" for today's requests
function labReqTime(t){
  if(!t) return '<span style="color:var(--gray-400);">—</span>';
  const d=new Date(String(t).replace(' ','T')); if(isNaN(d)) return esc(String(t));
  const p=n=>String(n).padStart(2,'0'), hm=p(d.getHours())+':'+p(d.getMinutes()), now=new Date();
  const today=d.toDateString()===now.toDateString();
  return '<div style="font-weight:600;">'+hm+'</div><div style="color:var(--gray-500);font-size:11px;">'+(today?'Today':p(d.getDate())+'/'+p(d.getMonth()+1)+'/'+d.getFullYear())+'</div>';
}

// Patient name = dropdown: the exams requested for this visit, under the row, without opening the patient
const labExOpen = new Set();
const labExKey = v => String(v.visit_id || ('p' + v.patient_id));
async function labToggleExams(key){
  labExOpen.has(key) ? labExOpen.delete(key) : labExOpen.add(key);
  labRenderPatients(labGetCurrentFilteredList());   // opens at once (spinners), then the lines get their fields
}
// Exam clicked in the dropdown: its result form opens under it (same fields and save rules as the patient page)
const labExForm = new Set();
const labExEditable = o => !['completed','cancelled','no_sample'].includes(o.status);   // unpaid: can be typed, not sent
function labExToggleForm(id){
  id = +id;
  if(labExForm.has(id)) labExForm.delete(id);
  else {
    labExForm.add(id);
    // the patient page / several-results page use the same field ids: empty them so only this form holds them
    ['lab-orders-panel','lab-bulk-body'].forEach(x => { const el = document.getElementById(x); if(el) el.innerHTML = ''; });
  }
  labRenderPatients(labGetCurrentFilteredList());
}
const labExEdit = new Set();        // completed exams whose edit was approved and opened
function labExFormRow(o){
  const wrap = h => `<tr><td colspan="5" style="padding:4px 10px 14px 28px;background:#f8fafc;"><div style="background:white;border:1px solid #bfdbfe;border-left:4px solid var(--primary-color);border-radius:8px;padding:12px 14px;">${h}</div></td></tr>`;
  const id = o.id, dq = esc(o.description).replace(/'/g,"\\'");
  const resultForm = (label, val) => `<div id="lab-result-area-${id}"><label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin-bottom:4px;">${label}</label>
      <textarea id="lab-result-${id}" rows="3" placeholder="Enter result for ${esc(o.description)}..." style="width:100%;box-sizing:border-box;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-family:monospace;resize:vertical;">${esc(val)}</textarea></div>`;
  const saveBtn = txt => `<button type="button" id="lab-ex-save-${id}" onclick="labExSave(${id})" style="padding:8px 16px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-check"></i> ${txt}</button>`;
  const closeBtn = `<button type="button" onclick="labExToggleForm(${id})" style="padding:8px 14px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;">Close</button>`;
  if(o.status === 'completed'){
    if(labExEdit.has(+id)) return wrap(`<div style="font-size:11px;font-weight:700;color:#92400e;margin-bottom:6px;"><i class="fas fa-pen"></i> EDIT APPROVED: you can change this result one time</div>
      ${resultForm('Result', o.result)}<div style="display:flex;gap:8px;margin-top:10px;">${saveBtn('Save changes')}${closeBtn}</div>`);
    return wrap(`<div style="font-size:11px;font-weight:700;color:#065f46;margin-bottom:6px;">RESULT (sent to the doctor)</div>${labResultHtml(o.result)}
      <div style="display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap;">
        <button type="button" onclick="labExRequestEdit(${id},'${dq}')" style="padding:6px 12px;background:#f59e0b;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-lock"></i> Request edit / Edit</button>
        <span style="font-size:11px;color:var(--gray-500);">A sent result is locked: an approver must accept the edit first.</span></div>`);
  }
  if(o.status === 'cancelled' || o.status === 'no_sample') return wrap(`<div style="font-size:12px;color:var(--gray-500);">This test was ${o.status === 'cancelled' ? 'cancelled' : 'marked as no sample'}: it cannot receive a result.</div>`);
  // no separate sample collection step: saving the result records the sample as collected
  return wrap(`<div style="font-size:11px;font-weight:700;color:var(--primary-color);margin-bottom:8px;"><i class="fas fa-flask"></i> ENTER THE RESULT${/^Sample collected/i.test(o.result||'') ? ` <span style="font-weight:500;color:var(--gray-500);text-transform:none;">· ${esc(o.result)}</span>` : ''}</div>
    <input type="hidden" id="lab-sample-${id}" value="yes">
    ${resultForm('Test result', labRealResult(o.result))}
    <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;align-items:center;">
      <button type="button" onclick="labExKeep(${id})" style="padding:8px 16px;background:#2563eb;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-save"></i> Keep values</button>${closeBtn}
      <span style="font-size:11px;color:var(--gray-500);">Sent to the doctor with the other exams (Save &amp; send all).</span></div>`);
}
async function labExPost(body){
  return (await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)})).json();
}
async function labExRequestEdit(id, name){
  if(!(await labEditGate(id, name))) return;   // asks for the edit, or says it is waiting; true once approved
  labExEdit.add(+id); labExForm.add(+id);
  labRenderPatients(labGetCurrentFilteredList());
}
// after each render: the open forms get their test's parameter fields (draft values kept)
function labExFormsLoad(){
  labExLoadParams();
  labPatients.flatMap(v => v.orders).filter(o => labExForm.has(+o.id) && (labExEditable(o) || labExEdit.has(+o.id) && o.status === 'completed'))
    .forEach(o => labLoadParamsForOrder(o.id, o.description, o.status !== 'completed' && labExFormDraft[o.id] ? labExFormDraft[o.id] : o.result));
}
function labExKeep(id){
  const r = labCollectResult(id);
  if(!r) return alert('Enter at least one value first.');
  labExFormDraft[id] = r; if(!(labExOrder(id) || {}).pay_block) labExSel.add(+id); labExPersist();
  labExForm.delete(+id);
  labRenderPatients(labGetCurrentFilteredList());
}
async function labExSave(id){
  const sample = document.getElementById('lab-sample-'+id), result = labCollectResult(id);
  if(sample && sample.value !== 'yes') return alert('Collect the sample first.');
  if(!result) return alert('Please enter the test result.');
  const btn = document.getElementById('lab-ex-save-'+id); if(btn){ btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...'; }
  try{
    const j = await (await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({order_id:id, result, status:'completed', sample_collected:true})})).json();
    if(!j.success){ alert('Error: '+(j.message||'Not saved')); if(btn){ btn.disabled = false; btn.innerHTML = '<i class="fas fa-check"></i> Save result'; } return; }
    labExForm.delete(+id); labExEdit.delete(+id);
    await labLoadPatients();
    alert('✓ Result saved and sent to the doctor.');
  }catch(e){ alert('Failed: '+e.message); if(btn){ btn.disabled = false; btn.innerHTML = '<i class="fas fa-check"></i> Save result'; } }
}
// One-line exams: every exam is answered on its own line (a box per parameter, with unit and normal range),
// except Full Blood Count / NFS, which keeps the form that opens under the line (Widal: two lines, TO and TH).
const LAB_EX_FORM_ONLY = /full\s*blood\s*count|\bnfs\b/i;
// Nothing goes to the doctor until "Save & send all": what is typed is a draft kept on this computer (survives a reload)
const LAB_EX_STORE = 'lab_ex_drafts_v1';
const labExStored = (() => { try { return JSON.parse(localStorage.getItem(LAB_EX_STORE)) || {}; } catch(e){ return {}; } })();
const labExVals = labExStored.vals || {};        // one-line exams: order id -> {parameter index: value}
const labExFormDraft = labExStored.forms || {};  // form exams (Full Blood Count): order id -> result kept with "Keep values"
const labExSel = new Set((labExStored.sel || []).map(Number));   // exams ticked to be sent now (the others wait)
const labExPersist = () => { try { localStorage.setItem(LAB_EX_STORE, JSON.stringify({vals: labExVals, forms: labExFormDraft, sel: [...labExSel]})); } catch(e){} };
// Tick / untick an exam to send; typing a value ticks it (it can be unticked to send it later)
const labExOrder = id => labPatients.flatMap(v => v.orders).find(o => +o.id === +id);
function labExPick(id, on){ id = +id; if(on && (labExOrder(id) || {}).pay_block){ on = false; alert('This exam is not paid yet: its result can be typed and is kept, but it can only be sent to the doctor after payment.'); } on ? labExSel.add(id) : labExSel.delete(id); const c = document.getElementById('lab-ex-pick-' + id); if(c) c.checked = on; labExPersist(); labExSendInfo(); }
// Words typed before, per exam + parameter (server: lab_value_memory), offered as suggestions
let labExMem = {};
async function labExLoadMemory(){
  try{
    const j = await (await fetch(labBasePath + '/api.php?endpoint=lab/lab&action=value_memory')).json();
    const m = {}; (j.data || []).forEach(r => { const k = r.test_key + '|' + r.param_key; (m[k] = m[k] || []).push(r.value); });
    labExMem = m;
  }catch(e){}
}
labExLoadMemory();
function labExSuggest(o, q){
  const k = labExPk(o) + '|' + String(q.test_name || '').toLowerCase();
  const base = q.param_type === 'pos_neg' ? ['Negative', 'Positive'] : String(q.options || '').split(',').map(x => x.trim()).filter(Boolean);
  return [...new Set([...(labExMem[k] || []), ...base])].slice(0, 40);
}
const labExParams = {};   // test name (lower case) -> parameters, once loaded
const labExPk = o => String(o.description || '').toLowerCase();
const labExIsInline = o => !LAB_EX_FORM_ONLY.test(o.description || '') && (labExPk(o) in labExParams);
const labExTyped = () => Object.values(labExVals).some(m => Object.values(m).some(v => String(v).trim()));
function labExSet(id, i, v){ (labExVals[id] = labExVals[id] || {})[i] = v; if(String(v).trim() && !labExSel.has(+id) && !(labExOrder(id) || {}).pay_block) labExPick(id, true); labExPersist(); labExSendInfo(); }
function labExRowClick(id){
  const o = labPatients.flatMap(v => v.orders).find(x => +x.id === +id);
  if(o && labExIsInline(o)) return;   // answered / shown on the line itself (a sent result is changed with its Edit button)
  labExToggleForm(id);
}
const labExList = o => { const p = labExParams[labExPk(o)] || []; return p.length ? p : [{test_name: '', param_type: 'free'}]; };
// Every line shows a normal range and a unit; '—' when the exam has none (descriptive reports, blood group)
const labExRef = q => { const t = q.param_type; return t === 'pos_neg' ? (q.normal_value || 'Negative') : t === 'select' || t === 'multi_select' || t === 'text' || t === 'free' ? (q.normal_value || '—') : (q.normal_min != null && q.normal_max != null ? (+q.normal_min) + ' - ' + (+q.normal_max) : (q.normal_value || '—')); };
const labExUnit = q => q.unit || '—';
// One exam -> its table rows: one row per parameter (Parameter | Result | Unit | Normal range), exam name / status / save spanning them
function labExRows(o, stCell, open){
  const C = 'padding:6px 10px;vertical-align:middle;', css = 'width:100%;box-sizing:border-box;padding:6px 8px;border:1px solid var(--gray-300);border-radius:6px;font-size:12px;background:white;';
  const inline = labExIsInline(o), loading = !inline && !LAB_EX_FORM_ONLY.test(o.description || '') && !(labExPk(o) in labExParams);
  const line = inline;   // every exam but Full Blood Count looks the same, sent or not
  const pick = o.status === 'ordered' || o.status === 'in_progress' ? `<input type="checkbox" id="lab-ex-pick-${o.id}" ${labExSel.has(+o.id) && !o.pay_block ? 'checked' : ''} ${o.pay_block ? 'disabled' : ''} onclick="event.stopPropagation()" onchange="labExPick(${o.id}, this.checked)" title="${o.pay_block ? 'Not paid: can be sent after payment' : 'Tick to send this result now'}" style="width:16px;height:16px;margin-right:8px;vertical-align:middle;cursor:pointer;accent-color:#16a34a;">` : '';
  const name = `<td rowspan="{R}" style="${C}font-weight:600;color:${line ? 'var(--gray-900)' : 'var(--primary-color)'};">${pick}${line ? '' : `<i class="fas fa-chevron-${open?'up':'right'}" style="font-size:10px;margin-right:6px;"></i>`}${esc(o.description)}</td>`;
  const editBtn = inline && o.status === 'completed' ? `<button type="button" onclick="event.stopPropagation();labExToggleForm(${o.id})" title="Change this result (needs approval)" style="margin-left:6px;padding:2px 7px;border:1px solid var(--gray-300);background:white;border-radius:5px;font-size:10px;color:var(--gray-600);cursor:pointer;"><i class="fas fa-pen"></i></button>` : '';
  const unpaid = o.pay_block && (o.status === 'ordered' || o.status === 'in_progress') ? `<div style="margin-top:4px;color:#b91c1c;font-weight:600;font-size:10px;"><i class="fas fa-lock"></i> Not paid: cannot be sent yet</div>` : '';
  const status = `<td rowspan="{R}" style="${C}white-space:nowrap;">${stCell}${editBtn}${window.RM ? RM.btns('lab', o.id, 'labLoadPatients') : ''}${unpaid}</td>`;
  const head = (R, cls) => `<tr data-exrow="${o.id}" onclick="labExRowClick(${o.id})" title="${line ? '' : o.status==='completed' ? 'See the result' : 'Open the result form'}" style="border-top:1px solid var(--gray-200);cursor:${line ? 'default' : 'pointer'};${open?'background:#eff6ff;':''}">` + name.replace('{R}', R);
  if(loading) return head(1) + `<td colspan="3" style="${C}color:var(--gray-300);"><i class="fas fa-spinner fa-spin"></i></td>` + status.replace('{R}', 1) + `</tr>`;
  if(!inline) return head(1) + `<td colspan="3" style="${C}color:var(--gray-500);font-size:11px;">${o.status === 'completed' ? 'Click to see the result' : labExFormDraft[o.id] ? '<span style="color:#047857;font-weight:600;"><i class="fas fa-check-circle"></i> Values kept (not sent yet). Click to review</span>' : '<i class="fas fa-list"></i> Click to open the form (several parameters)'}</td>` + status.replace('{R}', 1) + `</tr>`;
  const P = labExList(o), R = P.length, id = o.id;
  const saved = labParseResult(o.result), savedOf = (q, i) => saved ? ((saved.find(r => r.param_type !== 'note' && r.test_name === q.test_name) || (R === 1 && saved.find(r => r.param_type !== 'note' && r.test_name !== LAB_OVERALL)) || {}).value || '') : (i === 0 ? labRealResult(o.result) : '');
  const blocked = o.status === 'cancelled' || o.status === 'no_sample' ? '<span style="color:var(--gray-400);">—</span>' : '';
  const result = (q, i) => {
    if(o.status === 'completed') return `<b style="color:var(--gray-900);">${esc(savedOf(q, i) || '—')}</b>`;
    if(blocked) return i === 0 ? blocked : '';
    const val = (labExVals[id] || {})[i] ?? savedOf(q, i), t = q.param_type, num = t === 'numeric' || !t;
    const ev = `onclick="event.stopPropagation()" oninput="labExSet(${id},${i},this.value)" onchange="labExSet(${id},${i},this.value)"`;
    const sug = num ? [] : labExSuggest(o, q), dl = sug.length ? `lab-ex-dl-${id}-${i}` : '';
    return `<input type="text" value="${esc(val)}" ${ev} ${dl ? `list="${dl}"` : ''} autocomplete="off" placeholder="${num ? 'Value' : 'Type or pick…'}" style="${css}">`
      + (dl ? `<datalist id="${dl}">${sug.map(x => `<option value="${esc(x)}">`).join('')}</datalist>` : '');
  };
  const label = q => R > 1 && q.test_name ? `<span style="display:inline-block;min-width:70px;max-width:40%;margin-right:8px;color:var(--gray-600);font-size:11px;vertical-align:middle;">${esc(q.test_name)}</span>` : '';
  const cells = (q, i) => `<td style="${C}"><div style="display:flex;align-items:center;">${label(q)}<div style="flex:1;min-width:0;">${result(q, i)}</div></div></td>`
    + `<td style="${C}color:var(--gray-500);text-align:center;">${esc(labExUnit(q))}</td><td style="${C}color:var(--gray-500);text-align:center;">${esc(labExRef(q))}</td>`;
  return P.map((q, i) => i === 0
      ? head(R) + cells(q, 0) + status.replace('{R}', R) + `</tr>`
      : `<tr data-exrow="${id}" style="border-top:1px dashed var(--gray-100);${open?'background:#eff6ff;':''}">${cells(q, i)}</tr>`).join('');
}const labParamsLoaded = o => labExParams[labExPk(o)] || [];// Parameters of the exams in the open dropdowns: loaded once per test name, then the lines are drawn again
let labExParamBusy = false, labExParamAgain = false;
// Parameters of every exam on the page, in ONE request (was 2 requests per exam); asked again only for names not seen yet
async function labExLoadParams(){
  if(labExParamBusy){ labExParamAgain = true; return; }
  const need = [...new Set(labPatients.flatMap(v => v.orders).map(o => o.description).filter(d => d && !LAB_EX_FORM_ONLY.test(d) && !(String(d).toLowerCase() in labExParams)))];
  if(!need.length) return;
  labExParamBusy = true;
  try{
    const j = await (await fetch(labBasePath + '/api.php?endpoint=lab/lab&action=params_bulk&names=' + encodeURIComponent(JSON.stringify(need)))).json();
    const data = (j && j.data) || {};
    need.forEach(d => { const k = String(d).toLowerCase(), p = labWithOverall(d, data[k] || []); labExParams[k] = p; labParamCache[k] = labParamCache[k] || Promise.resolve(p); });
  }catch(e){ need.forEach(d => { labExParams[String(d).toLowerCase()] = labWithOverall(d, []); }); }
  labExParamBusy = false;
  if(labExParamAgain){ labExParamAgain = false; return labExLoadParams(); }
  if(labPatients.some(v => labExOpen.has(labExKey(v)))) labExRedrawLines();
}
// Redraw the lines of the open patients; an open Full Blood Count form keeps what is typed in it
function labExRedrawLines(){
  const keep = {};
  labExForm.forEach(id => { const r = labCollectResult(id); if(r) keep[id] = r; });
  labRenderPatients(labGetCurrentFilteredList());
  Object.keys(keep).forEach(id => { labExFormDraft[id] = keep[id]; });
  if(labExForm.size) labExFormsLoad();
}
function labExamsRow(v){
  const st = o => ({completed:['#d1fae5','#065f46','Completed'], in_progress:['#dbeafe','#1e40af','Sample collected'], ordered:['#fef3c7','#92400e','Awaiting result'],
                    cancelled:['#f3f4f6','#6b7280','Cancelled'], no_sample:['#fee2e2','#991b1b','No sample']}[o.status] || ['#f3f4f6','#6b7280', o.status || '—']);
  const orders = [...v.orders].sort((a, b) => String(b.ordered_at || '').localeCompare(String(a.ordered_at || '')));
  const rows = orders.map(o => { const s = st(o), open = labExForm.has(+o.id);
    const pill = `<span style="padding:2px 9px;border-radius:12px;font-size:11px;font-weight:600;background:${s[0]};color:${s[1]};white-space:nowrap;">${s[2]}</span>`;
    return labExRows(o, pill, open) + (open ? labExFormRow(o) : ''); }).join('');
  const th = (t, a = 'left') => `<th style="padding:8px 10px;text-align:${a};font-weight:600;">${t}</th>`;
  return `<tr style="background:#f8fafc;border-bottom:2px solid #cbd5e1;"><td></td><td colspan="9" style="padding:4px 16px 14px;">
    <div style="border:1px solid var(--gray-200);border-radius:8px;background:white;overflow-x:auto;">
      <table style="width:100%;min-width:860px;border-collapse:collapse;font-size:12px;table-layout:fixed;">
        <colgroup><col style="width:28%"><col style="width:36%"><col style="width:9%"><col style="width:13%"><col style="width:14%"></colgroup>
        <thead><tr style="background:var(--gray-50);color:var(--gray-600);">${th('Exam (' + orders.length + ')')}${th('Result')}${th('Unit', 'center')}${th('Normal range', 'center')}${th('Status')}</tr></thead>
        <tbody>${rows || '<tr><td colspan="5" style="padding:10px;color:var(--gray-400);">No exam.</td></tr>'}</tbody>
      </table>
      ${labExSendBar(v, orders)}
    </div></td></tr>`;
}
// Pending exams of the patient (paid or not: an unpaid one can be typed but blocks the sending)
const labExPending = orders => orders.filter(o => o.status === 'ordered' || o.status === 'in_progress');
const labExUnpaid = orders => labExPending(orders).filter(o => o.pay_block);
// Result of a pending exam from what is typed (line) or kept (form), in the format the form saves; '' when nothing yet
function labExResultOf(o){
  if(!labExIsInline(o)) return labExForm.has(+o.id) ? (labCollectResult(o.id) || labExFormDraft[o.id] || '') : (labExFormDraft[o.id] || '');
  const P = labParamsLoaded(o), typed = labExVals[o.id] || {}, saved = labParseResult(o.result);
  const valOf = (q, i) => String(typed[i] ?? (saved ? ((saved.find(r => r.test_name === q.test_name) || {}).value || '') : (i === 0 ? labRealResult(o.result) : ''))).trim();
  if(!P.length) return valOf({}, 0);
  const rows = P.map((q, i) => ({test_name: q.test_name, value: valOf(q, i), param_type: q.param_type || 'numeric', unit: q.unit || '',
    normal_min: q.normal_min ?? null, normal_max: q.normal_max ?? null, normal_value: q.param_type === 'pos_neg' ? 'Negative' : (q.normal_value || '')}));
  return rows.some(r => r.value) ? JSON.stringify(rows) : '';
}
// Ticked exams of the patient; how many are ticked / filled
const labExChosen = orders => labExPending(orders).filter(o => labExSel.has(+o.id) && !o.pay_block);
const labExBarText = orders => { const pend = labExPending(orders), ch = labExChosen(orders), filled = pend.filter(o => labExResultOf(o)).length;
  return [ch.length + ' selected to send · ' + filled + ' of ' + pend.length + ' exam(s) filled', ch.length > 0]; };
const labExBtnHtml = n => `<i class="fas fa-paper-plane"></i> Send selected to the doctor (${n})`;
function labExSendBar(v, orders){
  const pend = labExPending(orders), key = labExKey(v);
  if(!pend.length) return '';
  const [txt, any] = labExBarText(orders), n = labExChosen(orders).length;
  return `<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 14px;border-top:1px solid var(--gray-200);background:#f8fafc;">
    <span id="lab-ex-info-${key}" style="font-size:12px;color:${any ? '#047857' : 'var(--gray-600)'};font-weight:600;">${txt}</span>
    <span style="font-size:11px;color:${labExUnpaid(orders).length ? '#b91c1c' : 'var(--gray-500)'};">${labExUnpaid(orders).length ? '<i class="fas fa-lock"></i> ' + labExUnpaid(orders).length + ' exam(s) not paid: they can be typed, and sent once the patient has paid. ' : ''}Tick the exams to send now; the others stay here to finish later.</span>
    <button type="button" id="lab-ex-send-${key}" onclick="labExSendAll('${key}')" style="margin-left:auto;padding:9px 18px;background:${n ? '#16a34a' : '#9ca3af'};color:white;border:none;border-radius:8px;font-size:13px;font-weight:700;cursor:pointer;">${labExBtnHtml(n)}</button>
  </div>`;
}
// live counter while typing / ticking (no redraw)
function labExSendInfo(){
  labPatients.filter(v => labExOpen.has(labExKey(v))).forEach(v => {
    const key = labExKey(v), el = document.getElementById('lab-ex-info-' + key); if(!el) return;
    const [txt, any] = labExBarText(v.orders), n = labExChosen(v.orders).length, btn = document.getElementById('lab-ex-send-' + key);
    el.textContent = txt; el.style.color = any ? '#047857' : 'var(--gray-600)';
    if(btn && !btn.disabled){ btn.innerHTML = labExBtnHtml(n); btn.style.background = n ? '#16a34a' : '#9ca3af'; }
  });
}
// The ticked exams of the patient are saved and sent to the doctor together (Submit All on the server); the others stay as drafts
async function labExSendAll(key){
  labExForm.forEach(id => { const r = labCollectResult(id); if(r){ labExFormDraft[id] = r; } }); labExPersist();
  await labLoadPatients();   // fresh status (paid, already sent elsewhere)
  const v = labPatients.find(x => labExKey(x) === key); if(!v) return alert('This patient has no pending exam any more.');
  const pend = labExChosen(v.orders), stillUnpaid = labExUnpaid(v.orders).filter(o => labExSel.has(+o.id));
  stillUnpaid.forEach(o => labExSel.delete(+o.id)); labExPersist();   // checked again now: not paid = not sent
  if(!pend.length) return alert(stillUnpaid.length ? 'Not paid yet, so not sent:\n- ' + stillUnpaid.map(o => o.description).join('\n- ') : 'Tick the exam(s) you want to send to the doctor first.');
  const missing = pend.filter(o => !labExResultOf(o)).map(o => o.description);
  if(missing.length) return alert('These ticked exams have no result yet. Fill them, or untick them to send later:\n\n- ' + missing.join('\n- '));
  const left = labExPending(v.orders).length - pend.length;
  if(!confirm('Send ' + pend.length + ' result(s) of ' + v.patient_name + ' to the doctor?\n\n- ' + pend.map(o => o.description).join('\n- ') + (left ? '\n\n' + left + ' other exam(s) stay here for later.' : ''))) return;
  const btn = document.getElementById('lab-ex-send-' + key), reset = () => { if(btn){ btn.disabled = false; btn.innerHTML = labExBtnHtml(pend.length); } };
  if(btn){ btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...'; }
  try{
    const j = await (await fetch(labBasePath + '/api.php?endpoint=lab/lab&action=submit_all', {method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({orders: pend.map(o => ({order_id: o.id, result: labExResultOf(o), sample_collected: true}))})})).json();
    if(!j.success){ alert('Error: ' + (j.message || 'Not sent')); reset(); return; }
    const failed = (j.data || []).filter(x => !x.success);
    (j.data || []).filter(x => x.success).forEach(x => { delete labExVals[x.order_id]; delete labExFormDraft[x.order_id]; labExForm.delete(+x.order_id); labExSel.delete(+x.order_id); });
    labExPersist();
    await labExLoadMemory();
    await labLoadPatients();
    const name = id => (v.orders.find(o => +o.id === +id) || {}).description || ('#' + id);
    alert(failed.length ? ('Sent ' + (pend.length - failed.length) + ' of ' + pend.length + '. Not sent:\n' + failed.map(x => '- ' + name(x.order_id) + ': ' + x.message).join('\n'))
                        : '✓ ' + pend.length + ' result(s) sent to the doctor.' + (left ? ' ' + left + ' exam(s) left for later.' : ''));
  }catch(e){ alert('Failed: ' + e.message); reset(); }
}function labRenderPatients(list){
  const tbody=document.getElementById('lab-patient-tbody');
  const pageInfo=document.getElementById('lab-page-info');
  const pageBtns=document.getElementById('lab-page-btns');
  if(!list||!list.length){
    tbody.innerHTML='<tr><td colspan="10" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-flask" style="font-size:24px;display:block;margin-bottom:8px;"></i>No pending lab orders.</td></tr>';
    pageInfo.textContent='';
    pageBtns.innerHTML='';
    return;
  }
  // Pagination
  const totalPages = Math.ceil(list.length / labPageSize);
  if(labCurrentPage > totalPages) labCurrentPage = totalPages;
  if(labCurrentPage < 1) labCurrentPage = 1;
  const start = (labCurrentPage - 1) * labPageSize;
  const end = start + labPageSize;
  const pageItems = list.slice(start, end);

  tbody.innerHTML=pageItems.map((v,idx)=>{
    const hasPending = v.pending > 0;
    const rowBg = hasPending ? 'background:#fff7ed;' : '';
    const age = patAge(v.date_of_birth);
    const gender = v.gender ? v.gender.charAt(0).toUpperCase()+v.gender.slice(1) : '—';
    return `
    <tr style="border-bottom:${labExOpen.has(labExKey(v))?'none':'2px solid #cbd5e1'};cursor:pointer;${rowBg}" onclick="labToggleExams('${labExKey(v)}')" title="Show / hide the exams requested" onmouseover="this.style.background='${hasPending?'#fed7aa':'#f8fafc'}'" onmouseout="this.style.background='${hasPending?'#fff7ed':''}'">
      <td style="padding:12px 16px;font-size:12px;color:var(--gray-500);font-weight:500;">${start+idx+1}</td>
      <td style="padding:12px 16px;font-weight:600;color:var(--gray-900);">${v.turn?labTurnBadge(v.turn):''}<span style="border-bottom:1px dashed var(--gray-400);">${esc(v.patient_name)} <i class="fas fa-chevron-${labExOpen.has(labExKey(v))?'up':'down'}" style="font-size:10px;color:var(--primary-color);margin-left:3px;"></i></span><div style="margin-top:3px;font-weight:400;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">${payBadge(v.pay_status, 0)}<button type="button" onclick="event.stopPropagation();labPrintPatient('${labExKey(v)}')" title="Print all results of this patient (small A5 page; choose Save as PDF to keep a file)" style="padding:2px 8px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;border-radius:5px;font-size:11px;font-weight:600;cursor:pointer;"><i class="fas fa-file-pdf"></i> Print PDF</button></div></td>
      <td style="padding:12px 16px;font-family:monospace;font-size:12px;color:var(--primary-color);">${esc(v.patient_no||'')}</td>
      <td style="padding:12px 16px;font-size:12px;">${age} / ${gender}</td>
      <td style="padding:12px 16px;font-size:12px;">${v.insurance_company?'<span style="color:var(--success-color);font-weight:600;"><i class="fas fa-shield-alt"></i> '+esc(v.insurance_company)+'</span>':'<span style="color:var(--gray-400);">None</span>'}</td>
      <td style="padding:12px 16px;font-size:12px;">${(v.requesters||[]).length?(v.requesters.map(n=>'<div><i class="fas fa-user-md" style="color:var(--primary-color);margin-right:4px;"></i>'+esc(n)+'</div>').join('')):'<span style="color:var(--gray-400);">—</span>'}</td>
      <td style="padding:12px 16px;font-size:12px;white-space:nowrap;">${labReqTime(v.latest_order_date)}</td>
      <td style="padding:12px 16px;text-align:center;"><span style="background:#fef3c7;color:#92400e;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;">${v.pending}</span></td>
      <td style="padding:12px 16px;text-align:center;"><span style="background:#d1fae5;color:#065f46;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;">${v.completed}</span></td>
      <td style="padding:12px 16px;text-align:center;">${v.orders.length}</td>
    </tr>${labExOpen.has(labExKey(v)) ? labExamsRow(v) : ''}`;
  }).join('');
  labExFormsLoad();

  // Page info
  pageInfo.textContent = `Showing ${start+1}–${Math.min(end, list.length)} of ${list.length} patients`;

  // Page buttons
  if(totalPages <= 1){
    pageBtns.innerHTML='';
  } else {
    let btns = '';
    btns += `<button onclick="labGoPage(${labCurrentPage-1})" ${labCurrentPage===1?'disabled':''} style="padding:6px 10px;border:1px solid var(--gray-200);background:white;border-radius:4px;cursor:pointer;font-size:12px;${labCurrentPage===1?'opacity:0.4;cursor:default;':''}"><i class="fas fa-chevron-left"></i></button>`;
    // Show max 7 page buttons
    let startPage = Math.max(1, labCurrentPage - 3);
    let endPage = Math.min(totalPages, startPage + 6);
    if(endPage - startPage < 6) startPage = Math.max(1, endPage - 6);
    for(let i=startPage; i<=endPage; i++){
      const isActive = i === labCurrentPage;
      btns += `<button onclick="labGoPage(${i})" style="padding:6px 10px;border:1px solid ${isActive?'var(--primary-color)':'var(--gray-200)'};background:${isActive?'var(--primary-color)':'white'};color:${isActive?'white':'var(--gray-700)'};border-radius:4px;cursor:pointer;font-size:12px;font-weight:${isActive?'600':'400'};">${i}</button>`;
    }
    btns += `<button onclick="labGoPage(${labCurrentPage+1})" ${labCurrentPage===totalPages?'disabled':''} style="padding:6px 10px;border:1px solid var(--gray-200);background:white;border-radius:4px;cursor:pointer;font-size:12px;${labCurrentPage===totalPages?'opacity:0.4;cursor:default;':''}"><i class="fas fa-chevron-right"></i></button>`;
    pageBtns.innerHTML = btns;
  }
}

function labGoPage(page){
  const list = labGetCurrentFilteredList();
  const totalPages = Math.ceil(list.length / labPageSize);
  if(page < 1 || page > totalPages) return;
  labCurrentPage = page;
  labRenderPatients(list);
}

function labGetCurrentFilteredList(){
  const q=document.getElementById('lab-patient-search').value.toLowerCase();
  let filtered = labGetDateFiltered();
  if(q){
    filtered = filtered.filter(v=>(v.patient_name||'').toLowerCase().includes(q)||(v.patient_no||'').toLowerCase().includes(q));
  }
  return filtered;
}

function labFilterPatients(){
  labCurrentPage = 1;
  const q=document.getElementById('lab-patient-search').value.toLowerCase();
  if(!q){labRenderPatients(labPatients);return;}
  labRenderPatients(labPatients.filter(v=>(v.patient_name||'').toLowerCase().includes(q)||(v.patient_no||'').toLowerCase().includes(q)));
}

function labGetCurrentFilteredList(){
  const q=document.getElementById('lab-patient-search').value.toLowerCase();
  if(!q) return labPatients;
  return labPatients.filter(v=>(v.patient_name||'').toLowerCase().includes(q)||(v.patient_no||'').toLowerCase().includes(q));
}

function labFilterByDate(){
  // Now handled server-side — just reload
  labLoadPatients();
}

// Print functionality using hospital paper settings
let labPaperSettings = null;
async function labLoadPaperSettings(){
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=settings/hospital');
    const j = await r.json();
    if(j.success) labPaperSettings = j.data || {};
  }catch(e){ labPaperSettings = {}; }
}
labLoadPaperSettings();

// All results of one patient on a small A5 page (print, or "Save as PDF" in the print window)
function labPrintPatient(key){
  const v = labPatients.find(x => labExKey(x) === key); if(!v) return;
  const e = x => String(x ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  const age = (() => { if(!v.date_of_birth) return ''; const d = new Date(v.date_of_birth), n = new Date(); if(isNaN(d)) return '';
    let y = n.getFullYear() - d.getFullYear(); if(n < new Date(n.getFullYear(), d.getMonth(), d.getDate())) y--;
    if(y >= 1) return y + ' yrs'; const days = Math.floor((n - d) / 864e5); return days < 31 ? days + ' days' : Math.floor(days / 30.4) + ' months'; })();
  const gender = v.gender ? v.gender.charAt(0).toUpperCase() + v.gender.slice(1) : '';
  const done = v.orders.filter(o => o.status === 'completed' && o.result).sort((a, b) => String(a.ordered_at || '').localeCompare(String(b.ordered_at || '')));
  const waiting = v.orders.filter(o => o.status === 'ordered' || o.status === 'in_progress');
  if(!done.length) return alert('No result has been sent for ' + v.patient_name + ' yet: nothing to print.');
  const range = r => r.normal_min != null && r.normal_max != null && r.normal_min !== '' ? (+r.normal_min) + ' - ' + (+r.normal_max) : (r.normal_value || '');
  const flag = r => { const x = parseFloat(r.value), lo = parseFloat(r.normal_min), hi = parseFloat(r.normal_max);
    if(isNaN(x) || isNaN(lo) || isNaN(hi) || !/^\s*[\d.]+\s*$/.test(String(r.value))) return '';
    return x < lo ? '<b class="lo">L</b>' : x > hi ? '<b class="hi">H</b>' : ''; };
  let rows = '';
  done.forEach(o => {
    const P = (labParseResult(o.result) || []).filter(r => r.param_type !== 'note' && r.test_name !== LAB_OVERALL && String(r.value ?? '').trim() !== '');
    const note = ((labParseResult(o.result) || []).find(r => r.param_type === 'note') || {}).value || '';
    if(!P.length){ rows += `<tr class="ex"><td>${e(o.description)}</td><td colspan="3">${e(labRealResult(o.result)).replace(/\n/g, '<br>')}</td></tr>`; return; }
    P.forEach((r, i) => {
      rows += `<tr class="${i ? '' : 'ex'}"><td>${i ? '' : e(o.description)}</td>`
        + `<td class="v">${P.length > 1 ? `<span class="pm" style="font-weight:400;">${e(r.test_name)}: </span>` : ''}${e(r.value)} ${flag(r)}</td><td>${e(r.unit || '')}</td><td>${e(range(r))}</td></tr>`;
    });
    if(note) rows += `<tr><td></td><td colspan="3" class="pm">Note: ${e(note)}</td></tr>`;
  });
  const last = done.map(o => o.completed_at || '').sort().pop();
  const w = window.open('', '_blank', 'width=700,height=800');
  if(!w) return alert('The browser blocked the print window. Allow pop-ups for this site.');
  w.document.write(`<!DOCTYPE html><html><head><title>Lab results - ${e(v.patient_name)}</title><style>
    @page { size: A5; margin: 7mm; }
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; font-size: 9px; color: #111827; margin: 0; }
    h1 { font-size: 11px; text-align: center; margin: 4px 0 5px; letter-spacing: .5px; }
    .pt { display: grid; grid-template-columns: 1fr 1fr; gap: 1px 10px; border: 1px solid #d1d5db; border-radius: 4px; padding: 4px 6px; margin-bottom: 5px; }
    .pt b { color: #374151; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; font-size: 8px; color: #4b5563; border-bottom: 1px solid #9ca3af; padding: 2px 3px; }
    td { padding: 1.5px 3px; vertical-align: top; border-bottom: 1px solid #f3f4f6; }
    tr.ex td { border-top: 1px solid #d1d5db; }
    tr.ex td:first-child { font-weight: 700; }
    .pm { color: #4b5563; } .v { font-weight: 700; } .hi { color: #b91c1c; } .lo { color: #1d4ed8; }
    .wait { margin-top: 5px; color: #6b7280; font-size: 8px; }
    .sign { display: flex; justify-content: space-between; margin-top: 16px; font-size: 8px; color: #374151; }
    .sign div { border-top: 1px solid #9ca3af; padding-top: 2px; width: 42%; }
    @media print { button { display: none; } }
  </style></head><body>
    ${typeof window.letterhead === 'function' ? window.letterhead() : ''}
    <h1>LABORATORY RESULTS</h1>
    <div class="pt">
      <div><b>Patient:</b> ${e(v.patient_name)}</div><div><b>Patient No:</b> ${e(v.patient_no || '')}</div>
      <div><b>Age / Sex:</b> ${e([age, gender].filter(Boolean).join(' / ') || '—')}</div><div><b>Insurance:</b> ${e(v.insurance_company || 'None')}</div>
      <div><b>Requested by:</b> ${e((v.requesters || []).join(', ') || '—')}</div><div><b>Result date:</b> ${e(last ? new Date(String(last).replace(' ', 'T')).toLocaleString() : '—')}</div>
    </div>
    <table><thead><tr><th style="width:36%">Exam</th><th style="width:32%">Result</th><th style="width:12%">Unit</th><th style="width:20%">Normal range</th></tr></thead>
      <tbody>${rows}</tbody></table>
    ${waiting.length ? `<div class="wait">Not yet available: ${waiting.map(o => e(o.description)).join(', ')}</div>` : ''}
    <div class="sign"><div>Laboratory technician</div><div>Printed ${e(new Date().toLocaleString())}</div></div>
  </body></html>`);
  w.document.close(); w.focus();
  if(window.printWhenReady) window.printWhenReady(w); else setTimeout(() => w.print(), 400);
}

function labPrintOrders(){
  const ptName = document.getElementById('lab-pt-name').textContent;
  const ptNo = document.getElementById('lab-pt-no').textContent;
  const ordersPanel = document.getElementById('lab-orders-panel');
  const s = labPaperSettings || {};

  // Paper settings
  const headerLeft = s.header_left || s.hospital_name || 'Hospital';
  const headerRight = s.header_right || ('Date: ' + new Date().toISOString().split('T')[0]);
  const headerLineColor = s.header_line_color || '#059669';
  const headerLineSize = s.header_line_size || 2;
  const headerTextColor = s.header_text_color || '#1f2937';
  const headerFontSize = s.header_font_size || 12;
  const footerLeft = s.footer_left || '';
  const footerRight = s.footer_right || '';
  const footerLineColor = s.footer_line_color || '#059669';
  const footerLineSize = s.footer_line_size || 2;
  const footerTextColor = s.footer_text_color || '#1f2937';
  const footerFontSize = s.footer_font_size || 10;
  const wmEnabled = s.watermark_enabled === '1' || s.watermark_enabled === 1;
  const wmText = s.watermark_text || '';
  const wmColor = s.watermark_color || '#d1d5db';
  const wmSize = s.watermark_size || 60;
  const wmOpacity = (parseInt(s.watermark_opacity)||15) / 100;
  const wmRotation = s.watermark_rotation || -30;
  const docLogo = s.doc_logo || s.logo || '';

  const printWin = window.open('', '_blank', 'width=900,height=700');
  printWin.document.write(`<!DOCTYPE html><html><head><title>Lab Orders - ${ptName}</title>
    <style>
      * { margin:0; padding:0; box-sizing:border-box; }
      body { font-family: Arial, sans-serif; padding:12px; position:relative; font-size:11px; }
      @page { size:A4; margin:8mm; }
      .watermark { position:fixed; top:50%; left:50%; transform:translate(-50%,-50%) rotate(${wmRotation}deg); font-size:${wmSize}px; color:${wmColor}; opacity:${wmOpacity}; font-weight:700; white-space:nowrap; pointer-events:none; z-index:0; }
      .header { display:flex; justify-content:flex-end; margin:2px 0 6px; }
      .header-left { display:flex; align-items:center; gap:10px; font-size:${headerFontSize}px; font-weight:600; color:${headerTextColor}; }
      .header-right { font-size:${headerFontSize}px; color:${headerTextColor}; }
      .header-logo { height:40px; width:auto; }
      .footer { display:flex; justify-content:space-between; align-items:center; padding-top:8px; border-top:${footerLineSize}px solid ${footerLineColor}; margin-top:10px; }
      .footer-left { font-size:${footerFontSize}px; color:${footerTextColor}; }
      .footer-right { font-size:${footerFontSize}px; color:${footerTextColor}; }
      .patient-info { background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:6px 10px; margin-bottom:8px; }
      .patient-info h2 { font-size:13px; color:#1e293b; margin-bottom:1px; }
      .patient-info p { font-size:10px; color:#64748b; }
      .order-card { border:1px solid #e2e8f0; border-radius:5px; padding:5px 8px; margin-bottom:5px; page-break-inside:avoid; }
      .order-card.pending { border-left:4px solid #d97706; }
      .order-card.completed { border-left:4px solid #16a34a; }
      .order-card.in-progress { border-left:4px solid #2563eb; }
      .order-title { font-size:12px; font-weight:700; color:#1e293b; }
      .order-status { display:inline-block; padding:1px 6px; border-radius:10px; font-size:9px; font-weight:600; }
      .status-pending { background:#fef3c7; color:#92400e; }
      .status-completed { background:#d1fae5; color:#065f46; }
      .status-in-progress { background:#dbeafe; color:#1e40af; }
      .order-meta { font-size:9px; color:#6b7280; margin-top:1px; }
      .result-box { background:#f0fdf4; border:1px solid #bbf7d0; border-radius:4px; padding:3px 6px; margin-top:3px; }
      .result-box h4 { display:none; }
      .result-table { width:100%; border-collapse:collapse; font-size:11px; }
      .result-table th { padding:1px 6px; text-align:left; border-bottom:1px solid #e2e8f0; font-weight:600; font-size:9px; color:#475569; }
      .result-table td { padding:1px 6px; border-bottom:1px solid #f1f5f9; }
      .print-title { text-align:center; font-size:13px; font-weight:700; color:#374151; margin-bottom:6px; }
      @media print {
        body { padding:0; }
        .watermark { position:fixed; }
        button { display:none !important; }
      }
    </style>
  </head><body>
    ${wmEnabled && wmText ? '<div class="watermark">'+wmText+'</div>' : ''}
    ${letterhead()}
    <div class="header">
      <div class="header-right">${headerRight.replace('{date}', new Date().toISOString().split('T')[0]).replace('{ref}', 'LAB-'+Date.now().toString(36).toUpperCase())}</div>
    </div>
    <div class="print-title">Laboratory Test Orders</div>
    <div class="patient-info">
      <h2>${ptName}</h2>
      <p>Patient No: ${ptNo} &nbsp; | &nbsp; Print Date: ${new Date().toLocaleString()}</p>
    </div>
    <div id="print-orders"></div>
    <div class="footer">
      <div class="footer-left">${footerLeft}</div>
      <div class="footer-right">${footerRight}</div>
    </div>
  </body></html>`);

  // Now render orders content
  const currentVisitId = labPatients.find(v => v.patient_name === ptName || v.patient_no === ptNo);
  if(currentVisitId){
    let ordersHtml = '';
    currentVisitId.orders.forEach(o => {
      const statusClass = o.status === 'completed' ? 'completed' : o.status === 'in_progress' ? 'in-progress' : 'pending';
      const statusLabel = o.status === 'completed' ? 'Completed' : o.status === 'in_progress' ? 'In Progress' : 'Pending';
      const statusBadgeClass = o.status === 'completed' ? 'status-completed' : o.status === 'in_progress' ? 'status-in-progress' : 'status-pending';

      ordersHtml += '<div class="order-card '+statusClass+'">';
      ordersHtml += '<div style="display:flex;justify-content:space-between;align-items:center;">';
      ordersHtml += '<span class="order-title">'+(o.description||'—')+'</span>';
      ordersHtml += '<span class="order-status '+statusBadgeClass+'">'+statusLabel+'</span>';
      ordersHtml += '</div>';
      ordersHtml += '<div class="order-meta">Ordered: '+(o.ordered_at ? new Date(o.ordered_at).toLocaleString() : '—')+'</div>';

      if(o.status === 'completed' && o.result){
        let structured = null;
        try { structured = JSON.parse(o.result); } catch(e){}
        if(structured && Array.isArray(structured)){
          ordersHtml += '<div class="result-box"><h4>RESULTS:</h4>';
          ordersHtml += '<table class="result-table"><thead><tr><th>Parameter</th><th>Result</th><th>Unit</th><th>Normal Range</th><th>Status</th></tr></thead><tbody>';
          structured.forEach(r => {
            const val=parseFloat(r.value);
            const min=r.normal_min!=null?parseFloat(r.normal_min):null;
            const max=r.normal_max!=null?parseFloat(r.normal_max):null;
            let flag='';
            if(!isNaN(val)&&min!=null&&max!=null){
              if(val<min) flag='↓ Low';
              else if(val>max) flag='↑ High';
              else flag='Normal';
            }
            ordersHtml += '<tr><td>'+r.test_name+'</td><td><strong>'+(r.value||'—')+'</strong></td><td>'+(r.unit||'')+'</td><td>'+(min!=null&&max!=null?min+' - '+max:'—')+'</td><td>'+flag+'</td></tr>';
          });
          ordersHtml += '</tbody></table>';
          ordersHtml += '<div style="font-size:9px;color:#6b7280;margin-top:1px;">Completed: '+(o.completed_at||'—')+'</div></div>';
        } else {
          ordersHtml += '<div class="result-box"><h4>RESULT:</h4><div style="font-size:11px;white-space:pre-wrap;font-family:monospace;">'+(o.result||'')+'</div>';
          ordersHtml += '<div style="font-size:9px;color:#6b7280;margin-top:1px;">Completed: '+(o.completed_at||'—')+'</div></div>';
        }
      }
      ordersHtml += '</div>';
    });
    printWin.document.getElementById('print-orders').innerHTML = ordersHtml;
  }
  printWin.document.close();
  if(window.printWhenReady) window.printWhenReady(printWin); else setTimeout(function(){ printWin.print(); }, 500); // after the letterhead has loaded
}

let labCurrentSelectedVisitId = null;

function labSetDatePreset(preset){
  const fmt = d => d.toISOString().split('T')[0];
  const from = new Date(), to = new Date();
  if(preset === 'all'){
    document.getElementById('lab-date-from').value = '';
    document.getElementById('lab-date-to').value = '';
  } else {
    if(preset === 'yesterday'){ from.setDate(from.getDate()-1); to.setDate(to.getDate()-1); }
    else if(preset === 'week'){ from.setDate(from.getDate()-6); }
    else if(preset === 'month'){ from.setDate(1); }
    else if(preset !== 'today') return;
    document.getElementById('lab-date-from').value = fmt(from);
    document.getElementById('lab-date-to').value = fmt(to);
  }
  labCurrentPage = 1;
  labLoadPatients();
}

function labExportPatientsList(){
  const list = labGetCurrentFilteredList();
  if(!list || !list.length){ alert('No patients to export with the current filters.'); return; }
  const headers = ['#','Patient Name','Patient No','Visit No','Age','Gender','Insurance','Requested By','Pending Tests','Completed Tests','Total Tests','Requested At','Tests Ordered'];
  const rows = list.map((v, i) => [
    i + 1, v.patient_name || '', v.patient_no || '', v.visit_no || '',
    patAge(v.date_of_birth),
    v.gender ? v.gender.charAt(0).toUpperCase()+v.gender.slice(1) : '—',
    v.insurance_company || 'Self-Pay', (v.requesters || []).join(', '), v.pending || 0, v.completed || 0, (v.orders || []).length,
    v.latest_order_date || v.visit_date || '',
    (v.orders||[]).map(o => o.description).filter(Boolean).join(', ')
  ]);
  labDownloadExcel('Lab_Test_Requests_' + new Date().toISOString().substring(0, 10), 'Test Requests', headers, rows);
}

function labExportSelectedPatient(){
  const visit = labPatients.find(v => v.visit_id === labCurrentSelectedVisitId);
  if(!visit){ alert('Please select a patient to export.'); return; }
  const orders = (visit.orders || []).filter(o => !o.order_type || o.order_type === 'lab');
  if(!orders.length){ alert('No lab orders found for this patient.'); return; }
  const headers = ['#','Patient Name','Patient No','Visit No','Test / Examination','Order Type','Status','Ordered At','Ordered By','Parameter / Exam','Result Value','Unit','Reference Range','Flag','Completed At','Completed By'];
  const rows = [];
  orders.forEach(o => {
    const done = o.status === 'completed';
    let params = null;
    if(done && o.result){ try { params = JSON.parse(o.result); } catch(e){} }
    const head = () => [rows.length + 1, visit.patient_name || '', visit.patient_no || '', visit.visit_no || '', o.description || '', o.order_type || 'lab', o.status || '', o.ordered_at || '', o.ordered_by_name || ''];
    const tail = [o.completed_at || '', o.completed_by_name || ''];
    if(Array.isArray(params) && params.length){
      params.forEach(p => {
        let flag = 'Normal', ref = '—';
        const valStr = String(p.value || '').trim();
        if(p.param_type === 'pos_neg' || p.normal_value){
          ref = p.normal_value || 'Negative';
          flag = valStr ? (valStr.toLowerCase() === ref.trim().toLowerCase() ? 'Normal' : 'Abnormal') : '—';
        } else if(p.param_type === 'numeric_text' && isNaN(parseFloat(p.value))){
          const w = valStr.toLowerCase();
          flag = w === 'negative' ? 'Normal' : (w === 'positive' ? 'Abnormal' : '—');
        } else if(p.param_type === 'text'){
          flag = '—';
        } else {
          const val = parseFloat(p.value);
          const min = p.normal_min != null && p.normal_min !== '' ? parseFloat(p.normal_min) : null;
          const max = p.normal_max != null && p.normal_max !== '' ? parseFloat(p.normal_max) : null;
          if(min != null && max != null) ref = min + ' - ' + max;
          else if(min != null) ref = '≥ ' + min;
          else if(max != null) ref = '≤ ' + max;
          if(!isNaN(val)){
            if(min != null && val < min) flag = 'Low';
            else if(max != null && val > max) flag = 'High';
          }
        }
        rows.push([...head(), p.test_name || '', p.value || '', p.unit || '', ref, flag, ...tail]);
      });
    } else {
      rows.push([...head(), 'Result', o.result || (done ? 'Completed' : 'Pending'), '', '', done ? 'Completed' : 'Pending', ...tail]);
    }
  });
  const safeName = (visit.patient_name || 'Patient').replace(/[^a-zA-Z0-9_-]/g, '_');
  labDownloadExcel(`Lab_Orders_${safeName}_${visit.patient_no || ''}_${new Date().toISOString().substring(0, 10)}`, 'Lab Orders', headers, rows);
}

function labBackToList(){
  document.getElementById('lab-orders-view').style.display='none';
  document.getElementById('lab-list-view').style.display='block';
}

function labSelectVisit(visitId){
  const visit = labPatients.find(v => v.visit_id === visitId);
  if(!visit) return;

  labCurrentSelectedVisitId = visitId;
  const visitCompleted = visit.visit_status === 'completed';

  // Show full page
  document.getElementById('lab-list-view').style.display='none';
  document.getElementById('lab-orders-view').style.display='block';
  document.getElementById('lab-pt-avatar').textContent=(visit.patient_name||'?').charAt(0).toUpperCase();
  document.getElementById('lab-pt-name').textContent=visit.patient_name||'—';
  document.getElementById('lab-pt-no').textContent=visit.patient_no||'—';
  document.getElementById('lab-pt-count').textContent=visit.orders.length;

  const panel = document.getElementById('lab-orders-panel');
  // Show orders
  let html = '';

  visit.orders.forEach(o => {
    const isCompleted = o.status === 'completed';
    const isInProgress = o.status === 'in_progress';
    const statusBadge = isCompleted
      ? '<span style="padding:3px 10px;border-radius:12px;font-size:11px;font-weight:600;background:#d1fae5;color:#065f46;">Completed</span>'
      : isInProgress
        ? '<span style="padding:3px 10px;border-radius:12px;font-size:11px;font-weight:600;background:#dbeafe;color:#1e40af;">In Progress</span>'
        : '<span style="padding:3px 10px;border-radius:12px;font-size:11px;font-weight:600;background:#fef3c7;color:#92400e;">Pending</span>';

    html += `<div style="border:1px solid var(--gray-200);border-radius:10px;padding:16px;margin-bottom:12px;${isCompleted?'border-left:4px solid #16a34a;':'border-left:4px solid #d97706;'}">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <div style="font-size:14px;font-weight:600;color:var(--gray-900);">${isCompleted||o.pay_block?'':`<input type="checkbox" class="lab-sel" data-id="${o.id}" onchange="labSelCount()" style="margin-right:8px;">`}${esc(o.description)} ${payBadge(o.pay_status, o.pay_balance)}</div>
        ${statusBadge}
      </div>
      <div style="font-size:11px;color:var(--gray-500);margin-bottom:10px;display:flex;flex-wrap:wrap;gap:12px;">
        <span><i class="fas fa-user-md" style="color:var(--primary-color);"></i> Ordered by: <strong>${esc(o.ordered_by_name||'Doctor')}</strong> (${o.ordered_at ? new Date(o.ordered_at).toLocaleString() : '—'})</span>
        ${isCompleted ? `<span><i class="fas fa-microscope" style="color:#16a34a;"></i> Tested by: <strong>${esc(o.completed_by_name||o.performed_by_name||'Lab Technician')}</strong></span>` : ''}
      </div>`;

    if(isCompleted && o.result){
      html += `<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:10px;margin-bottom:8px;">
          <div style="font-size:11px;font-weight:600;color:#065f46;margin-bottom:6px;">RESULTS:</div>
          ${labResultHtml(o.result)}
          <div style="display:flex;justify-content:space-between;align-items:center;font-size:10px;color:var(--gray-500);margin-top:6px;">
            <span>Completed: ${o.completed_at||'—'}</span>
            <button onclick="labShowAuditModal(${o.id},'${esc(o.description).replace(/'/g,"\\'")}')" style="padding:2px 8px;background:#f3f4f6;border:1px solid #d1d5db;border-radius:4px;font-size:10px;cursor:pointer;color:#4b5563;"><i class="fas fa-history"></i> Audit Logs</button>
          </div>
        </div>`;

      // Sent result: locked; "Request edit" asks an approver (Approvals > Lab Edit Requests), then one edit is allowed (labEditGate)
      {
        html += `<div id="lab-edit-area-${o.id}" style="display:none;margin-top:8px;">
          <div id="lab-result-area-${o.id}" style="margin-top:8px;">
            <label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin-bottom:4px;">Edit Result</label>
            <textarea id="lab-result-${o.id}" rows="3" placeholder="Edit result for ${esc(o.description)}..." style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-family:monospace;resize:vertical;">${esc(o.result||'')}</textarea>
          </div>
          <div style="display:flex;gap:8px;margin-top:8px;">
            <button onclick="labSaveResult(${o.id})" style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">
              <i class="fas fa-check"></i> Save Changes
            </button>
            <button onclick="document.getElementById('lab-edit-area-${o.id}').style.display='none'" style="padding:8px 14px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;">
              Cancel
            </button>
          </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap;">
          <button onclick="labShowEditArea(${o.id},'${esc(o.description).replace(/'/g,"\\'")}')" style="padding:6px 12px;background:#f59e0b;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">
            <i class="fas fa-lock"></i> Request edit / Edit
          </button>
        </div>`;
      }
    }

    if(!isCompleted && o.pay_block){
      html += labPayLock(o);
    } else if(!isCompleted){
      html += `<div style="display:flex;gap:8px;margin-bottom:8px;">
        <div style="flex:1;">
          <label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin-bottom:4px;">Sample Collected</label>
          <select id="lab-sample-${o.id}" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;">
            <option value="yes" ${isInProgress?'selected':''}>Yes - Sample Received</option>
            <option value="no" ${!isInProgress?'selected':''}>No - Awaiting Sample</option>
          </select>
        </div>
      </div>
      <div id="lab-result-area-${o.id}" style="margin-top:8px;">
        <label style="font-size:11px;font-weight:600;color:var(--gray-600);display:block;margin-bottom:4px;">Test Result</label>
        <textarea id="lab-result-${o.id}" rows="3" placeholder="Enter result for ${esc(o.description)}..." style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-family:monospace;resize:vertical;">${esc(labRealResult(o.result))}</textarea>
      </div>
      <div style="display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap;">
        <button onclick="labSaveResult(${o.id})" style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">
          <i class="fas fa-check"></i> Save Result
        </button>
      </div>`;
    }

    html += `</div>`;
  });

  if(visit.orders.some(o=>o.status!=='completed')){
    html = `<div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;">
      <label style="font-size:12px;font-weight:600;cursor:pointer;"><input type="checkbox" id="lab-sel-all" onchange="labSelAll(this.checked)"> Select all</label>
      <button id="lab-submit-all" onclick="labSubmitAll()" disabled style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;opacity:.5;">Submit selected (0)</button>
    </div>` + html;
  }
  panel.innerHTML = html;

  // After rendering, load parameters for incomplete orders
  visit.orders.filter(o=>o.status!=='completed').forEach(o=>{
    setTimeout(function(){ labLoadParamsForOrder(o.id, o.description); }, 150);
  });
}

// A result already sent to the doctor is locked (includes/lab_rules.php): the lab asks for an edit, an approver (Approvals > Lab Edit Requests)
// approves it, then the result can be changed one time. Returns true when the edit may start now.
async function labEditGate(orderId, description){
  const er = labBasePath+'/api.php?endpoint=edit-requests';
  try{
    const c = await (await fetch(er+'&action=check&entity_type=lab_result&entity_id='+orderId)).json();
    const st = c.data ? c.data.status : null;
    if(st==='approved') return true;
    if(st==='pending'){ alert('An edit request for this result is waiting for approval (Approvals > Lab Edit Requests).'); return false; }
    const reason = prompt('This result was already sent to the doctor and is locked.\n\nWhy must "'+description+'" be edited? (at least 10 characters)\nThe approvers are notified; once one approves, you can edit it one time.');
    if(reason===null) return false;
    if(reason.trim().length<10){ alert('The reason must be at least 10 characters. Nothing was sent.'); return false; }
    const j = await (await fetch(er+'&action=create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({entity_type:'lab_result',entity_id:orderId,reason:reason.trim()})})).json();
    alert(j.success ? '✓ '+j.message : 'Error: '+(j.message||'The request could not be sent.'));
  }catch(e){ alert('Failed: '+e.message); }
  return false;
}

async function labShowEditArea(orderId, description){
  if(!(await labEditGate(orderId, description))) return;
  const area = document.getElementById('lab-edit-area-'+orderId);
  if(!area) return;
  area.style.display = 'block';
  // Load parameters for this order (replaces textarea with structured inputs)
  await labLoadParamsForOrder(orderId, description);
}

// Filling in a result selects its test for "Submit selected"; emptying it unselects it
function labAutoTick(e){
  const a = e.target.closest?.('[id^="lab-result-area-"]');
  if(!a || (e.type==='click' && !e.target.closest('[data-opt]'))) return;
  const id = a.id.replace('lab-result-area-','');
  setTimeout(()=>{   // after a multi-select chip has updated its value
    const box = document.querySelector(`.lab-sel[data-id="${id}"],.lab-bulk-sel[data-id="${id}"]`);
    if(box){ box.checked = !!labCollectResult(id); labSelCount(); labBulkCount(); }
  },0);
}
['input','change','click'].forEach(t=>document.addEventListener(t,labAutoTick));

// ---- Results of several patients at once: every waiting test of the listed patients on one page ----
const labBulkCards = () => [...document.querySelectorAll('.lab-bulk-card')];
const labBulkBox = c => c.querySelector('.lab-bulk-sel');
async function labBulkOpen(){
  await labLoadPatients();   // fresh list: a colleague may have saved some results meanwhile
  const orders = labGetCurrentFilteredList().flatMap(v=>v.orders.filter(o=>o.status==='ordered'||o.status==='in_progress').map(o=>({...o, pt:v})));
  if(!orders.length) return alert('No test is waiting for a result in this list. Check the dates.');
  document.getElementById('lab-orders-panel').innerHTML='';   // its fields have the same ids
  const names=[...new Set(orders.map(o=>o.description))].sort();
  document.getElementById('lab-bulk-test').innerHTML=`<option value="">All tests (${orders.length})</option>`+names.map(n=>`<option value="${labEsc(n)}">${labEsc(n)} (${orders.filter(o=>o.description===n).length})</option>`).join('');
  document.getElementById('lab-bulk-all').checked=false;
  document.getElementById('lab-bulk-body').innerHTML=orders.map(o=>`<div class="lab-bulk-card" data-id="${o.id}" data-test="${labEsc(o.description)}" style="background:white;border:1px solid var(--gray-200);border-left:4px solid #d97706;border-radius:10px;padding:14px 16px;margin-bottom:10px;">
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
      <label style="display:flex;align-items:center;gap:10px;cursor:pointer;flex-wrap:wrap;"><input type="checkbox" class="lab-bulk-sel" data-id="${o.id}" onchange="labBulkCount()">
        <span style="font-size:14px;font-weight:600;">${labEsc(o.pt.patient_name)}</span><span style="font-size:12px;color:var(--gray-500);">${labEsc(o.pt.patient_no||'')} · ${patAgeText(o.pt.date_of_birth)||'—'} / ${labEsc(o.pt.gender||'—')}</span></label>
      ${o.status==='ordered'?'<label style="font-size:12px;color:#92400e;cursor:pointer;"><input type="checkbox" class="lab-bulk-sample"> Sample collected</label>':''}
      <span style="margin-left:auto;font-size:13px;font-weight:600;color:var(--primary-color);">${labEsc(o.description)}</span></div>
    <div id="lab-result-area-${o.id}" style="margin-top:8px;"><textarea id="lab-result-${o.id}" rows="2" placeholder="Loading..." disabled style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">${labEsc(labRealResult(o.result))}</textarea></div>
    <div class="lab-bulk-err" style="color:#b91c1c;font-size:12px;font-weight:600;"></div></div>`).join('');
  document.getElementById('lab-list-view').style.display='none';
  document.getElementById('lab-bulk-view').style.display='block';
  labBulkCount();
  // Typing starts once the test's parameters are there (they replace the free-text field)
  orders.forEach(o=>labLoadParamsForOrder(o.id, o.description).then(()=>{ const t=document.getElementById('lab-result-'+o.id); if(t){ t.disabled=false; t.placeholder='Enter result...'; } }));
}
function labBulkCount(){
  const n=labBulkCards().filter(c=>labBulkBox(c).checked).length, b=document.getElementById('lab-bulk-btn');
  b.textContent='Submit selected ('+n+')'; b.disabled=!n; b.style.opacity=n?1:.5;
}
function labBulkAll(on){ labBulkCards().forEach(c=>labBulkBox(c).checked=on&&c.style.display!=='none'&&!!labCollectResult(c.dataset.id)); labBulkCount(); }
// Filtering unselects what it hides, so nothing is submitted unseen
function labBulkFilter(){
  const t=document.getElementById('lab-bulk-test').value;
  labBulkCards().forEach(c=>c.style.display=!t||c.dataset.test===t?'':'none');
  labBulkAll(true);
}
function labBulkClose(){
  if(labBulkCards().some(c=>labCollectResult(c.dataset.id)) && !confirm('Some results are filled in but not submitted. Leave and lose them?')) return;
  document.getElementById('lab-bulk-body').innerHTML='';
  document.getElementById('lab-bulk-view').style.display='none';
  document.getElementById('lab-list-view').style.display='block';
  labLoadPatients();
}
async function labBulkSubmit(){
  const cards=labBulkCards().filter(c=>labBulkBox(c).checked), btn=document.getElementById('lab-bulk-btn');
  const partial=cards.filter(c=>{ const v=[...document.querySelectorAll('.lab-param-input-'+c.dataset.id)].map(x=>x.value.trim()); return v.some(x=>!x)&&v.some(x=>x); }).length;
  if(!confirm('Submit the results of '+cards.length+' test(s)?'+(partial?'\n\nNote: '+partial+' of them still have empty parameters.':''))) return;
  btn.disabled=true; btn.textContent='Submitting...';
  try{
    const j=await (await fetch(labBasePath+'/api.php?endpoint=lab/lab&action=submit_all',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({orders:cards.map(c=>{ const s=c.querySelector('.lab-bulk-sample'); return {order_id:+c.dataset.id,result:labCollectResult(c.dataset.id),sample_collected:!s||s.checked}; })})})).json();
    if(!j.success) throw new Error(j.message);
    j.data.forEach(r=>{ const c=cards.find(x=>+x.dataset.id===r.order_id); if(!c) return; if(r.success) c.remove(); else c.querySelector('.lab-bulk-err').textContent='Not submitted: '+r.message; });
    const bad=j.data.filter(r=>!r.success).length;
    alert(j.message+(bad?'\n\n'+bad+' test(s) stay on the page with the reason in red.':''));
    if(!labBulkCards().length) labBulkClose();
  }catch(e){ alert('Failed: '+e.message); }
  labBulkCount();
}

function labSelAll(on){ document.querySelectorAll('.lab-sel').forEach(c=>c.checked=on); labSelCount(); }
function labSelCount(){
  const n = document.querySelectorAll('.lab-sel:checked').length, btn = document.getElementById('lab-submit-all');
  if(!btn) return;
  btn.textContent = 'Submit selected ('+n+')'; btn.disabled = !n; btn.style.opacity = n ? 1 : .5;
}
// Same result building as labSaveResult; '' = nothing filled in (the server then reports that order as failed)
function labCollectResult(orderId){
  const inputs = document.querySelectorAll('.lab-param-input-'+orderId);
  if(inputs.length){
    const p = [...inputs].map(inp=>({test_name:inp.dataset.name, value:inp.value.trim(), param_type:inp.dataset.type||'numeric', unit:inp.dataset.unit||'', normal_min:inp.dataset.min||null, normal_max:inp.dataset.max||null, normal_value:inp.dataset.normal||''}));
    return p.some(x=>x.value) ? JSON.stringify(p.concat(labNoteEntry(orderId))) : '';
  }
  const el = document.getElementById('lab-result-'+orderId);
  return el ? labRealResult(el.value.trim()) : '';
}
async function labSubmitAll(){
  const ids = [...document.querySelectorAll('.lab-sel:checked')].map(c=>parseInt(c.dataset.id));
  if(!ids.length) return;
  if(!confirm('Submit results for '+ids.length+' test(s)?')) return;
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=lab/lab&action=submit_all', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({orders: ids.map(id=>({order_id:id, result:labCollectResult(id), sample_collected:document.getElementById('lab-sample-'+id)?.value==='yes'}))})});
    const j = await r.json();
    if(!j.success) return alert('Error: '+j.message);
    const failed = (j.data||[]).filter(x=>!x.success);
    const names = id => { const o = labPatients.flatMap(v=>v.orders).find(o=>o.id===id); return o ? o.description : '#'+id; };
    alert(j.message + (failed.length ? '\n\nNot submitted (left for correction):\n' + failed.map(x=>'- '+names(x.order_id)+': '+x.message).join('\n') : ''));
    const visitId = labCurrentSelectedVisitId;
    await labLoadPatients();
    if(visitId) labSelectVisit(visitId);
  }catch(e){ alert('Failed: '+e.message); }
}

async function labSaveResult(orderId){
  const resultEl = document.getElementById('lab-result-'+orderId);
  const sampleEl = document.getElementById('lab-sample-'+orderId);
  
  // Check if we have parameter inputs
  const paramInputs = document.querySelectorAll('.lab-param-input-'+orderId);
  let result = '';
  
  if(paramInputs.length > 0){
    // Structured result from parameters
    const paramResults = [];
    paramInputs.forEach(inp => {
      paramResults.push({
        test_name: inp.dataset.name,
        value: inp.value.trim(),
        param_type: inp.dataset.type || 'numeric',
        unit: inp.dataset.unit || '',
        normal_min: inp.dataset.min || null,
        normal_max: inp.dataset.max || null,
        normal_value: inp.dataset.normal || ''
      });
    });
    // Check at least one has a value
    if(!paramResults.some(p=>p.value)){
      return alert('Please enter at least one result value.');
    }
    result = JSON.stringify(paramResults.concat(labNoteEntry(orderId)));
  } else {
    result = resultEl ? resultEl.value.trim() : '';
  }
  
  const sampleCollected = sampleEl ? sampleEl.value : 'yes';
  
  if(!result && sampleCollected === 'yes') return alert('Please enter the test result.');
  
  const status = result ? 'completed' : 'in_progress';
  
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({order_id: orderId, result: result || 'Sample collected - awaiting processing', status: status, sample_collected: sampleCollected === 'yes'})
    });
    const j = await r.json();
    if(j.success){
      alert('✓ ' + (status === 'completed' ? 'Result saved!' : 'Sample status updated!'));
      await labLoadPatients();
      const visitId = labPatients.find(v => v.orders.some(o => o.id === orderId))?.visit_id;
      if(visitId) labSelectVisit(visitId);
    } else {
      alert('Error: '+j.message);
    }
  } catch(e){ alert('Failed: '+e.message); }
}

// ---- Consumables for the patient's test request: many samples, each with its own consumables, deducted from the Laboratory store ----
let vcSamples = [], vcStore = {id: 0, name: 'the Laboratory store'}, vcTimer, vcSaving = false;
// Standard consumables per sample type (item ids from Inventory), editable
const VC_PRESETS = {
  blood: [75, 143, 111, 199, 201, 113],   // gloves, alcohol pad, vacutainer, needle G21 (adult), needle G23 (children), EDTA tube
  urine: [116, 112],                      // urine container, envelope
  swab:  [124, 112],                      // vaginal swab, envelope
  stool: [115, 112]                       // stool container, envelope
};
async function vcOpen(){
  const visit = labPatients.find(v => v.visit_id === labCurrentSelectedVisitId);
  if(!visit) return;
  const orders = (visit.orders || []).filter(o => !o.order_type || o.order_type === 'lab');
  vcSamples = [{type: '', cons: []}];
  const old = document.getElementById('vc-modal'); if(old) old.remove();
  const modal = document.createElement('div');
  modal.id = 'vc-modal';
  modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;z-index:1000;';
  modal.innerHTML = `<div style="background:white;border-radius:12px;width:560px;max-width:94vw;max-height:92vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-boxes-stacked" style="color:#6d28d9;"></i> Deduct Consumables</h3>
      <button onclick="document.getElementById('vc-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px;margin-bottom:16px;">
        <div style="font-size:14px;font-weight:700;color:var(--gray-900);">${esc(visit.patient_name||'')}</div>
        <div style="font-size:12px;color:#1e40af;margin-top:2px;">${orders.length} test(s). Add each sample taken, with the consumables it used. Deducted from <strong id="vc-store">the Laboratory store</strong>.</div>
      </div>
      <div id="vc-samples"></div>
      <button type="button" onclick="vcSamples.push({type:'',cons:[]});vcRender()" style="width:100%;padding:8px;margin-bottom:14px;background:#ede9fe;color:#6d28d9;border:1px dashed #c4b5fd;border-radius:8px;font-weight:600;cursor:pointer;font-size:12px;"><i class="fas fa-plus"></i> Add another sample</button>
      <button id="vc-save" onclick="vcSave()" style="width:100%;padding:10px;background:#6d28d9;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;">
        <i class="fas fa-check-circle"></i> Confirm Deduction
      </button>
    </div>
  </div>`;
  document.body.appendChild(modal);
  vcRender();
  try{
    const sj = await (await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_stores')).json();
    if(sj.success && sj.data && sj.data.length) vcStore = {id: +sj.data[0].id, name: sj.data[0].name};
    document.getElementById('vc-store').textContent = vcStore.name;
    // consumables linked to each test in the Service Catalog pre-fill sample 1 (summed, editable)
    const res = await Promise.all(orders.map(o => fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_order_consumables&order_id='+o.id+'&store_id='+vcStore.id).then(r => r.json()).catch(() => null)));
    res.forEach(j => { if(j && j.success && j.data && !j.data.is_consumed)
      (j.data.linked_items || []).forEach(li => vcAdd(0, {id: li.item_id, name: li.item_name, item_code: li.item_code, uom_abbr: li.uom_abbr, store_stock: li.store_stock}, parseFloat(li.default_quantity) || 1)); });
  }catch(e){}
}
async function vcPreset(s, type){
  const sm = vcSamples[s];
  sm.type = type;
  sm.cons = sm.cons.filter(c => !c.auto);
  const ids = VC_PRESETS[type] || [];
  if(ids.length) try{
    const j = await (await fetch(labBasePath+'/api.php?endpoint=service-catalog&action=inventory_items&ids='+ids+'&store_id='+vcStore.id)).json();
    const byId = {}; (j.data || []).forEach(it => byId[it.id] = it);
    ids.forEach(id => { const it = byId[id];
      if(it && !sm.cons.some(c => c.item_id == id)){ vcAdd(s, it, 1); sm.cons[sm.cons.length-1].auto = true; } });
  }catch(e){}
  vcRender();
}
function vcAdd(s, it, qty){
  const cons = vcSamples[s].cons, ex = cons.find(c => c.item_id == it.id);
  if(ex){ ex.quantity += (qty || 1); }
  else cons.push({item_id: +it.id, name: it.name, code: it.item_code || '', uom: it.uom_abbr || '', stock: parseFloat(it.store_stock || 0), quantity: qty || 1});
  vcRender();
}
// total of one item across ALL samples, so two samples can't both claim the last tube
function vcNeed(id){ return vcSamples.reduce((n, sm) => n + sm.cons.filter(c => c.item_id == id).reduce((a, c) => a + c.quantity, 0), 0); }
function vcRender(){
  const box = document.getElementById('vc-samples'); if(!box) return;
  box.innerHTML = vcSamples.map((sm, s) => `<div style="margin-bottom:12px;background:#f8fafc;border:1px solid var(--gray-200);border-radius:8px;padding:12px;">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
      <strong style="font-size:13px;white-space:nowrap;">Sample ${s+1}</strong>
      <select onchange="vcPreset(${s}, this.value)" style="flex:1;padding:6px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        ${[['','Type — add standard items'],['blood','Blood'],['urine','Urine'],['stool','Stool'],['swab','Swab']].map(t => `<option value="${t[0]}" ${sm.type===t[0]?'selected':''}>${t[1]}</option>`).join('')}
      </select>
      ${vcSamples.length > 1 ? `<button type="button" onclick="vcSamples.splice(${s},1);vcRender()" style="border:none;background:none;color:#dc2626;cursor:pointer;font-size:12px;" title="Remove sample"><i class="fas fa-trash"></i></button>` : ''}
    </div>
    <div style="margin-bottom:8px;">${sm.cons.length ? sm.cons.map((c, i) => { const need = vcNeed(c.item_id);
      return `<div style="display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--gray-100);font-size:12px;">
      <div style="flex:1;min-width:0;"><div style="font-weight:600;color:var(--gray-900);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${esc(c.name)}</div>
      <div style="font-size:10px;color:${need > c.stock ? '#dc2626' : 'var(--gray-500)'};">${esc(c.code)} · in store: ${c.stock}${need > c.stock ? ' — not enough' : ''}</div></div>
      <input type="number" min="0.01" step="any" value="${c.quantity}" onchange="vcSamples[${s}].cons[${i}].quantity=parseFloat(this.value)||0;vcRender()" style="width:70px;padding:5px;border:1px solid var(--gray-300);border-radius:5px;font-size:12px;">
      <span style="font-size:11px;color:var(--gray-500);width:28px;">${esc(c.uom)}</span>
      <button type="button" onclick="vcSamples[${s}].cons.splice(${i},1);vcRender()" style="border:none;background:none;color:#dc2626;cursor:pointer;font-size:16px;" title="Remove">&times;</button></div>`; }).join('')
      : '<div style="font-size:11px;color:var(--gray-400);padding:2px 0;">None added. Search below.</div>'}</div>
    <div style="position:relative;">
      <input type="text" id="vc-search-${s}" placeholder="Search consumable (tube, syringe, swab...)" oninput="vcSearchDebounce(${s})" autocomplete="off" style="width:100%;padding:8px 10px;border:1px solid var(--gray-300);border-radius:6px;font-size:12px;box-sizing:border-box;">
      <div id="vc-dd-${s}" style="display:none;position:absolute;top:100%;left:0;right:0;max-height:190px;overflow-y:auto;background:white;border:1px solid var(--gray-300);border-radius:6px;box-shadow:0 8px 20px rgba(0,0,0,.12);z-index:5;"></div>
    </div></div>`).join('');
}
function vcSearchDebounce(s){ clearTimeout(vcTimer); vcTimer = setTimeout(() => vcSearch(s), 250); }
async function vcSearch(s){
  const q = document.getElementById('vc-search-'+s).value.trim(), dd = document.getElementById('vc-dd-'+s);
  if(!q){ dd.style.display = 'none'; return; }
  dd.style.display = 'block'; dd.innerHTML = '<div style="padding:8px;color:var(--gray-400);font-size:11px;">Searching...</div>';
  try{
    const j = await (await fetch(labBasePath+'/api.php?endpoint=service-catalog&action=inventory_items&q='+encodeURIComponent(q)+'&store_id='+vcStore.id)).json();
    const items = (j.success && j.data) ? j.data : [];
    window.vcResults = items;
    dd.innerHTML = items.length ? items.map((it, i) => { const st = parseFloat(it.store_stock || 0);
      return `<div onclick="vcPick(${s},${i})" style="padding:6px 10px;border-bottom:1px solid var(--gray-100);cursor:pointer;font-size:11px;display:flex;justify-content:space-between;gap:8px;">
        <div><div style="font-weight:600;color:var(--gray-900);">${esc(it.name)}</div><div style="font-size:9px;color:var(--gray-500);font-family:monospace;">${esc(it.item_code||'')}</div></div>
        <div style="font-weight:600;white-space:nowrap;color:${st>0?'#059669':'#dc2626'};">In store: ${st}</div></div>`; }).join('')
      : '<div style="padding:8px;color:var(--gray-400);font-size:11px;">No matching items.</div>';
  }catch(e){ dd.innerHTML = '<div style="padding:8px;color:#dc2626;font-size:11px;">Search error</div>'; }
}
function vcPick(s, i){ vcAdd(s, window.vcResults[i], 1); }
async function vcSave(){
  if(vcSaving) return;
  const visit = labPatients.find(v => v.visit_id === labCurrentSelectedVisitId);
  const samples = vcSamples.map((sm, s) => ({s, type: sm.type, items: sm.cons.filter(c => c.quantity > 0).map(c => ({item_id: c.item_id, quantity: c.quantity}))})).filter(x => x.items.length);
  if(!samples.length) return alert('Add at least one consumable to deduct.');
  const short = vcSamples.flatMap(sm => sm.cons).find(c => vcNeed(c.item_id) > c.stock);
  if(short) return alert('Not enough ' + short.name + ' in ' + vcStore.name + ' (in store: ' + short.stock + ', needed across samples: ' + vcNeed(short.item_id) + '). Lower the quantity or remove it.');
  vcSaving = true; document.getElementById('vc-save').disabled = true;
  const done = [];
  try{
    for(const x of samples){
      const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=confirm_lab_consumption', {
        method:'POST', headers:{'Content-Type':'application/json'},
        body:JSON.stringify({visit_id: visit.visit_id, patient_id: visit.patient_id, store_id: vcStore.id || undefined, items: x.items, notes: 'Lab test request - sample ' + (x.s+1) + (x.type ? ' (' + x.type + ')' : '')})
      });
      const j = await r.json();
      if(!j.success) throw new Error('Sample ' + (x.s+1) + ': ' + j.message);
      done.push(x.s);
    }
    alert('✓ Consumables deducted for ' + done.length + ' sample(s).'); document.getElementById('vc-modal').remove();
  }catch(e){
    // keep only the samples not yet deducted so a retry can't double-deduct
    vcSamples = vcSamples.filter((_, s) => !done.includes(s));
    if(!vcSamples.length) vcSamples = [{type:'', cons:[]}];
    vcRender();
    alert((done.length ? done.length + ' sample(s) deducted. ' : '') + 'Failed: ' + e.message);
  }
  vcSaving = false; const b = document.getElementById('vc-save'); if(b) b.disabled = false;
}

// Initialize date filters to today
(function(){
  const today = new Date().toISOString().split('T')[0];
  document.getElementById('lab-date-from').value = today;
  document.getElementById('lab-date-to').value = today;
})();

labLoadPatients();
setInterval(() => { if(!labExForm.size && !labExTyped()) labLoadPatients(); }, 30000); // not while a result form is open in the list
</script>
<?php endif; ?>

<!-- ============================================
SAMPLE COLLECTION
============================================ -->
<?php elseif ($subModule == 'sample-collection'): ?>

<!-- Samples awaiting collection (status = ordered means sample not yet collected) -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">Sample Collection</h3>
            <p style="font-size: 13px; color: var(--gray-500);">Tests awaiting sample collection from patients</p>
        </div>
        <button onclick="scLoad()" style="padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-sync-alt"></i> Refresh
        </button>
        <button id="sc-collect-sel" disabled onclick="scCollectSelected()" style="padding: 10px 20px; background: #16a34a; opacity:.5; color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;"><i class="fas fa-syringe"></i> Collect Selected (0)</button>
        <button onclick="scExportList()" style="padding: 10px 20px; background: #16a34a; color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;"><i class="fas fa-file-excel"></i> Excel</button>
    </div>

    <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
      <table style="width:100%;border-collapse:collapse;font-size:13px;">
        <thead>
          <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
            <th style="padding:10px 12px;width:32px;"><input type="checkbox" id="sc-all" onchange="scToggleAll(this.checked)" title="Select all"></th>
            <th style="padding:10px 12px;text-align:left;font-weight:600;">Test</th>
            <th style="padding:10px 12px;text-align:left;font-weight:600;">Ordered</th>
            <th style="padding:10px 12px;text-align:left;font-weight:600;">Status</th>
            <th style="padding:10px 12px;text-align:center;font-weight:600;">Action</th>
          </tr>
        </thead>
        <tbody id="sc-tbody">
          <tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</td></tr>
        </tbody>
      </table>
    </div>
</div>

<script>
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

let scData = [];
function scExportList(){
  const headers = ['#','Patient Name','Patient No','Test','Ordered By','Ordered At','Status'];
  const rows = scData.map((o, i) => [i + 1, o.patient_name || '', o.patient_no || '', o.description || '', o.ordered_by_name || '', o.ordered_at || '', 'Awaiting Sample']);
  labDownloadExcel('Lab_Sample_Collection_' + new Date().toISOString().substring(0, 10), 'Sample Collection', headers, rows);
}

const scSel = new Set();
async function scLoad(){
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_orders&status=ordered&type=all');
    const j = await r.json();
    scData = (j.success && j.data) || [];
    scRender();
  } catch(e){
    document.getElementById('sc-tbody').innerHTML = '<tr><td colspan="5" style="padding:40px;text-align:center;color:var(--danger-color);">Error: '+e.message+'</td></tr>';
  }
}
function scKey(o){ return o.patient_no || o.patient_name || ''; }
if(typeof labTurnBadge!=='function'){ // same small "1st, 2nd…" badge as the lab list
  window.labOrdinal = n => { const s=['th','st','nd','rd'], m=n%100; return n+(s[(m-20)%10]||s[m]||s[0]); };
  window.labTurnBadge = n => `<span title="Order of service: ${labOrdinal(n)} to be served (requested earliest come first)" style="display:inline-block;min-width:30px;margin-right:6px;padding:1px 6px;border-radius:10px;font-size:11px;font-weight:700;text-align:center;background:${n===1?'#dc2626':n<=3?'#ea580c':'#1d4ed8'};color:#fff;vertical-align:middle;">${labOrdinal(n)}</span>`;
}
function scRender(){
  const tbody = document.getElementById('sc-tbody');
  const ids = new Set(scData.map(o => +o.id));
  [...scSel].forEach(id => { if(!ids.has(id)) scSel.delete(id); });
  if(!scData.length){
    tbody.innerHTML = '<tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:24px;display:block;margin-bottom:8px;color:var(--success-color);"></i>All samples collected! No pending collections.</td></tr>';
    scBar(); return;
  }
  const groups = {};
  scData.forEach(o => (groups[scKey(o)] = groups[scKey(o)] || []).push(o));
  // newest first (as the server sends them); badge = who has waited longest for the sample
  const scFirst = k => groups[k].reduce((m, o) => (!m || String(o.ordered_at||'') < m) ? String(o.ordered_at||'') : m, '');
  const scTurn = {}; Object.keys(groups).sort((a, b) => scFirst(a).localeCompare(scFirst(b))).forEach((k, i) => { scTurn[k] = i + 1; });
  tbody.innerHTML = Object.keys(groups).map(k => {
    const list = groups[k], p = list[0], gids = list.map(o => +o.id);
    const allSel = gids.every(id => scSel.has(id));
    return `<tr style="background:var(--gray-50);border-top:2px solid var(--gray-200);">
        <td style="padding:10px 12px;width:32px;"><input type="checkbox" ${allSel?'checked':''} onchange="scTogglePatient([${gids}], this.checked)" title="Select all tests for this patient"></td>
        <td colspan="3" style="padding:10px 12px;">
          ${labTurnBadge(scTurn[k])}<span style="font-weight:700;">${esc(p.patient_name||'—')}</span>
          <span style="font-size:11px;color:var(--gray-500);margin-left:6px;">${esc(p.patient_no||'')}</span>
          <span style="font-size:10px;color:var(--gray-500);margin-left:10px;"><i class="fas fa-user-md" style="color:var(--primary-color);"></i> ${esc(p.ordered_by_name||'Doctor')}</span>
        </td>
        <td style="padding:10px 12px;text-align:center;"><button onclick="scCollectIds([${gids}])" style="padding:5px 12px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;"><i class="fas fa-syringe"></i> Collect all (${list.length})</button></td>
      </tr>` + list.map(o => `<tr style="border-bottom:1px solid var(--gray-100);">
        <td style="padding:10px 12px;"><input type="checkbox" ${scSel.has(+o.id)?'checked':''} onchange="scToggle(${o.id}, this.checked)"></td>
        <td style="padding:10px 12px;font-weight:500;">${esc(o.description)}<div style="margin-top:3px;font-weight:400;">${payBadge(o.pay_status, o.pay_balance)}</div></td>
        <td style="padding:10px 12px;font-size:12px;">${o.ordered_at ? new Date(o.ordered_at).toLocaleString() : '—'}</td>
        <td style="padding:10px 12px;"><span style="padding:2px 8px;border-radius:12px;font-size:11px;background:#fef3c7;color:#92400e;">Awaiting Sample</span></td>
        <td style="padding:10px 12px;text-align:center;">
          <button onclick="scCollectIds([${o.id}])" style="padding:6px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;"><i class="fas fa-syringe"></i> Collect</button>
        </td>
      </tr>`).join('');
  }).join('');
  scBar();
}
function scBar(){
  const all = document.getElementById('sc-all'), btn = document.getElementById('sc-collect-sel');
  if(all) all.checked = scData.length > 0 && scSel.size === scData.length;
  if(btn){ btn.disabled = !scSel.size; btn.style.opacity = scSel.size ? 1 : .5; btn.innerHTML = '<i class="fas fa-syringe"></i> Collect Selected (' + scSel.size + ')'; }
}
function scToggle(id, on){ on ? scSel.add(+id) : scSel.delete(+id); scRender(); }
function scTogglePatient(ids, on){ ids.forEach(id => on ? scSel.add(id) : scSel.delete(id)); scRender(); }
function scToggleAll(on){ scData.forEach(o => on ? scSel.add(+o.id) : scSel.delete(+o.id)); scRender(); }
function scCollectSelected(){ scCollectIds([...scSel]); }
function scCollectIds(ids){
  const os = ids.map(id => scData.find(o => +o.id === +id)).filter(Boolean);
  if(!os.length) return;
  const names = [...new Set(os.map(o => o.patient_name || ''))].join(', ');
  scCollect(ids, os.map(o => o.description).join(' \u2022 '), names);
}

function scCollect(orderIds, testName, patientName){
  const orderId = orderIds[0];
  const modal = document.createElement('div');
  modal.id = 'sc-modal';
  modal.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  modal.innerHTML = `<div style="background:white;border-radius:12px;width:520px;max-width:92vw;max-height:92vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-syringe" style="color:#16a34a;"></i> Collect Sample</h3>
      <button onclick="document.getElementById('sc-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px;margin-bottom:16px;">
        <div style="font-size:14px;font-weight:700;color:var(--gray-900);">${esc(testName)}</div>
        <div style="font-size:12px;color:#1e40af;margin-top:2px;">Patient: ${esc(patientName)}</div>
      </div>
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Sample Type</label>
        <select id="sc-sample-type" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
          <option value="blood">Blood</option>
          <option value="urine">Urine</option>
          <option value="stool">Stool</option>
          <option value="swab">Swab</option>
        </select>
      </div>
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Collection Notes</label>
        <input type="text" id="sc-notes" placeholder="e.g. EDTA tube, fasting sample" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
      </div>
      <button onclick="scSave([${orderIds}])" style="width:100%;padding:10px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;">
        <i class="fas fa-check-circle"></i> Confirm Collection
      </button>
    </div>
  </div>`;
  document.body.appendChild(modal);
}

async function scSave(orderIds){
  const sampleType = document.getElementById('sc-sample-type').value;
  const notes = document.getElementById('sc-notes').value;

  const failed = [];
  for(let i = 0; i < orderIds.length; i++){
    try{
      const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {
        method:'POST',
        headers:{'Content-Type':'application/json'},
        body:JSON.stringify({
          order_id: orderIds[i],
          result: 'Sample collected: ' + sampleType + (notes ? ' | ' + notes : ''),
          status: 'in_progress'
        })
      });
      const j = await r.json();
      if(j.success) scSel.delete(+orderIds[i]); else failed.push(j.message || 'error');
    } catch(e){ failed.push(e.message); }
  }
  const ok = orderIds.length - failed.length;
  alert(failed.length ? ('Collected ' + ok + ' of ' + orderIds.length + '. Error: ' + failed[0]) : ('\u2713 ' + ok + ' sample(s) collected! Moved to processing.'));
  if(!failed.length) document.getElementById('sc-modal').remove();
  scLoad();
}

scLoad();
setInterval(scLoad, 30000);
</script>

<!-- ============================================
RESULTS ENTRY
============================================ -->
<?php elseif ($subModule == 'results'): ?>

<!-- Tests with samples collected, ready for results entry -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">Results Entry</h3>
            <p style="font-size: 13px; color: var(--gray-500);">Tests with samples collected — enter results below</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <input type="text" id="res-search" oninput="resRender();clearTimeout(window._resQT);window._resQT=setTimeout(resLoad,400)" placeholder="Search patient, no, test (all dates)..." style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
          <label style="font-size:12px;color:var(--gray-500);">From <input type="date" id="res-from" onchange="resRender()" style="padding:7px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;"></label>
          <label style="font-size:12px;color:var(--gray-500);">To <input type="date" id="res-to" onchange="resRender()" style="padding:7px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;"></label>
          <select id="res-filter" onchange="resLoad()" style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
            <option value="in_progress">Awaiting Results</option>
            <option value="completed">Completed</option>
            <option value="">All</option>
          </select>
          <button onclick="resLoad()" style="padding: 8px 16px; background: var(--primary-color); color: white; border: none; border-radius: 6px; font-weight: 500; cursor: pointer;font-size:12px;">
              <i class="fas fa-sync-alt"></i>
          </button>
          <button onclick="resExportList()" style="padding: 8px 16px; background: #16a34a; color: white; border: none; border-radius: 6px; font-weight: 500; cursor: pointer;font-size:12px;"><i class="fas fa-file-excel"></i> Excel</button>
        </div>
    </div>

    <div id="res-list" style="display:flex;flex-direction:column;gap:12px;">
      <div style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</div>
    </div>
</div>

<div id="res-modal" onclick="if(event.target===this)resClose()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;padding:20px;">
  <div style="background:white;border-radius:12px;width:min(900px,100%);max-height:90vh;display:flex;flex-direction:column;">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--gray-200);">
      <h3 id="res-modal-title" style="font-size:16px;font-weight:700;"></h3>
      <button onclick="resClose()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div id="res-modal-body" style="padding:16px 20px;overflow:auto;display:flex;flex-direction:column;gap:12px;"></div>
  </div>
</div>

<script>
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

let resData = [];
function resExportList(){
  const headers = ['#','Patient Name','Patient No','Test','Status','Ordered At','Result','Completed At','Completed By'];
  const flat = r => { try { const p = JSON.parse(r); if(Array.isArray(p)) return p.map(x => (x.test_name||'') + ': ' + (x.value||'') + (x.unit ? ' ' + x.unit : '')).join('; '); } catch(e){} return r || ''; };
  const rows = resFiltered().map((o, i) => [i + 1, o.patient_name || '', o.patient_no || '', o.description || '', o.status || '', o.ordered_at || '', o.status === 'completed' ? flat(o.result) : '', o.completed_at || '', o.completed_by_name || '']);
  labDownloadExcel('Lab_Results_' + new Date().toISOString().substring(0, 10), 'Results', headers, rows);
}

async function resLoad(){
  const status = document.getElementById('res-filter').value;
  const rq = (document.getElementById('res-search')?.value||'').trim(); // a search asks the server: every date, not only the newest 500 tests
  const url = labBasePath+'/api.php?endpoint=consultation/consult&action=lab_orders&type=all' + (status ? '&status='+status : '') + (rq ? '&search='+encodeURIComponent(rq)+'&limit=1000' : '');
  try{
    const r = await fetch(url);
    const j = await r.json();
    if(rq !== (document.getElementById('res-search')?.value||'').trim()) return; // typed on meanwhile: a newer load follows
    resData = (j.success && j.data) || [];
    resRender();
    if(resOpenKey !== null) resShow();
  } catch(e){
    document.getElementById('res-list').innerHTML = '<div style="padding:20px;text-align:center;color:var(--danger-color);">Error: '+e.message+'</div>';
  }
}

// Unpaid test (server flag pay_block, includes/lab_rules.php): no result can be entered until the cashier is paid
function labPayLock(o){
  const owed = +o.pay_balance > 0 ? ' Still owed: <strong>' + Math.round(+o.pay_balance).toLocaleString() + ' RWF</strong>.' : '';
  return `<div style="margin-top:10px;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;font-size:12px;color:#991b1b;"><i class="fas fa-lock"></i> <strong>Not paid.</strong> The result can be entered once the patient has paid at the cashier.${owed}</div>`;
}
// One lab order card (used inside the patient modal)
function resCard(o){
        const isCompleted = o.status === 'completed';
        const borderColor = isCompleted ? '#bbf7d0' : '#bfdbfe';
        const bgColor = isCompleted ? '#f0fdf4' : 'white';
        
        let resultHtml = '';
        if(isCompleted){
          resultHtml = `<div style="background:#d1fae5;border:1px solid #bbf7d0;border-radius:6px;padding:10px 12px;margin-top:10px;">
            <div style="font-size:11px;font-weight:600;color:#065f46;margin-bottom:4px;">RESULT:</div>
            ${labResultHtml(o.result)}
            <div style="font-size:10px;color:var(--gray-400);margin-top:6px;">Completed: ${o.completed_at||'—'}</div>
            <div id="res-edit-${o.id}"></div>
            <button id="res-edit-btn-${o.id}" onclick="resEdit(${o.id})" style="margin-top:8px;padding:6px 12px;background:#f59e0b;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-lock"></i> Request edit / Edit</button>
          </div>`;
        } else if(o.pay_block){
          resultHtml = labPayLock(o);
        } else {
          resultHtml = `<div style="margin-top:10px;">
            ${/^Sample collected/i.test(o.result||'') ? `<div style="font-size:11px;color:var(--gray-500);margin-bottom:6px;"><i class="fas fa-vial"></i> ${esc(o.result)}</div>` : ''}
            <div id="lab-result-area-${o.id}">
              <textarea id="lab-result-${o.id}" rows="3" placeholder="Enter result for ${esc(o.description)}..." style="width:100%;padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-family:monospace;resize:vertical;">${/^Sample collected/i.test(o.result||'') ? '' : esc(o.result||'')}</textarea>
            </div>
            <div style="display:flex;gap:8px;margin-top:8px;">
              <button onclick="resSave(${o.id},'completed')" style="padding:7px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">
                <i class="fas fa-check"></i> Save as Completed
              </button>
              <button onclick="resSave(${o.id},'in_progress')" style="padding:7px 14px;background:#d97706;color:white;border:none;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;">
                <i class="fas fa-clock"></i> Save Draft
              </button>
              <button onclick="resCancel(${o.id},'${esc(o.description).replace(/'/g,"\\'")}')" style="padding:7px 14px;background:white;color:#dc2626;border:1px solid #fecaca;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;margin-left:auto;">
                <i class="fas fa-undo"></i> Cancel &amp; Back to Sample Collection
              </button>
            </div>
          </div>`;
        }
        
        return `<div style="border:1px solid ${borderColor};border-radius:8px;padding:14px 16px;background:${bgColor};">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <div>
              <span style="font-size:15px;font-weight:700;color:var(--gray-900);">${esc(o.description)}</span>
              <span style="font-size:12px;color:var(--gray-500);margin-left:8px;">${o.order_type||'lab'}</span>
              ${payBadge(o.pay_status, o.pay_balance)}
            </div>
            <span style="padding:3px 8px;border-radius:12px;font-size:10px;font-weight:600;background:${isCompleted?'#d1fae5':'#dbeafe'};color:${isCompleted?'#065f46':'#1e40af'};">${isCompleted?'Completed':'Awaiting Result'}</span>
          </div>
          <div style="display:flex;flex-wrap:wrap;gap:16px;font-size:12px;color:var(--gray-500);margin-top:6px;">
            <span><i class="fas fa-user"></i> ${esc(o.patient_name||'—')}</span>
            <span><i class="fas fa-id-card"></i> ${esc(o.patient_no||'')}</span>
            <span><i class="fas fa-clock"></i> ${o.ordered_at ? new Date(o.ordered_at).toLocaleString() : '—'}</span>
            <span><i class="fas fa-user-md" style="color:var(--primary-color);"></i> Ordered by: <strong>${esc(o.ordered_by_name||'Doctor')}</strong></span>
            ${isCompleted ? `<span><i class="fas fa-microscope" style="color:#16a34a;"></i> Tested by: <strong>${esc(o.completed_by_name||o.performed_by_name||'Lab Technician')}</strong></span>` : ''}
          </div>
          ${resultHtml}
        </div>`;
}

const resKey = o => String(o.patient_id || o.patient_no || o.patient_name || '');
let resOpenKey = null;

// Orders after date (from/to on ordered_at) + search (patient name/no/test) filters
function resFiltered(){
  const from = document.getElementById('res-from').value, to = document.getElementById('res-to').value;
  const q = document.getElementById('res-search').value.trim().toLowerCase();
  return resData.filter(o => {
    const d = (o.ordered_at || '').substring(0, 10);
    if(!q && from && d < from) return false; // a search ignores the dates
    if(!q && to && d > to) return false;
    return !q || [o.patient_name, o.patient_no, o.description].some(v => String(v||'').toLowerCase().includes(q));
  });
}

// One row per patient
function resRender(){
  const groups = {};
  resFiltered().forEach(o => (groups[resKey(o)] = groups[resKey(o)] || []).push(o));
  const keys = Object.keys(groups);
  const el = document.getElementById('res-list');
  if(!keys.length){
    el.innerHTML = '<div style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:32px;display:block;margin-bottom:8px;color:var(--success-color);"></i>No tests matching this filter.</div>';
    return;
  }
  el.innerHTML = '<table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="text-align:left;color:var(--gray-500);border-bottom:1px solid var(--gray-200);"><th style="padding:8px">Patient</th><th style="padding:8px">Patient No</th><th style="padding:8px">Tests</th><th style="padding:8px">Awaiting</th><th style="padding:8px">Completed</th><th style="padding:8px">Last Ordered</th><th style="padding:8px"></th></tr></thead><tbody>' +
    keys.map(k => {
      const g = groups[k], done = g.filter(o => o.status === 'completed').length;
      const last = g.map(o => o.ordered_at || '').sort().pop();
      return `<tr style="border-bottom:1px solid var(--gray-100);"><td style="padding:8px;font-weight:600;">${esc(g[0].patient_name||'—')}</td><td style="padding:8px">${esc(g[0].patient_no||'')}</td><td style="padding:8px">${g.length}</td><td style="padding:8px;color:#1e40af;">${g.length-done}</td><td style="padding:8px;color:#065f46;">${done}</td><td style="padding:8px">${last ? new Date(last).toLocaleString() : '—'}</td><td style="padding:8px;text-align:right;"><button data-k="${esc(k)}" onclick="resView(this.dataset.k)" style="padding:6px 14px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-eye"></i> View</button></td></tr>`;
    }).join('') + '</tbody></table>';
}

function resView(k){ resOpenKey = k; resShow(); }
function resClose(){ resOpenKey = null; document.getElementById('res-modal').style.display = 'none'; }

// Modal: every test of the patient (same filters as the list)
function resShow(){
  const g = resFiltered().filter(o => resKey(o) === resOpenKey);
  if(!g.length) return resClose();
  document.getElementById('res-modal-title').textContent = (g[0].patient_name||'—') + (g[0].patient_no ? ' — ' + g[0].patient_no : '');
  document.getElementById('res-modal-body').innerHTML = g.map(resCard).join('');
  document.getElementById('res-modal').style.display = 'flex';
  // Tests with parameters get one input per parameter (draft values kept) instead of the text box
  g.filter(o => o.status !== 'completed').forEach(o => labLoadParamsForOrder(o.id, o.description, o.result));
}

// Re-open a completed result for correction (same inputs as entry; Save Changes overwrites it until verified)
async function resEdit(orderId){
  const o = resData.find(x => x.id === orderId);
  if(!o) return;
  if(!(await labEditGate(orderId, o.description))) return;
  document.getElementById('res-edit-btn-'+orderId).style.display = 'none';
  document.getElementById('res-edit-'+orderId).innerHTML = `<div id="lab-result-area-${orderId}" style="margin-top:8px;"><textarea id="lab-result-${orderId}" rows="3" style="width:100%;padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;font-family:monospace;resize:vertical;">${esc(o.result||'')}</textarea></div>
    <div style="display:flex;gap:8px;margin-top:8px;">
      <button onclick="resSave(${orderId},'completed')" style="padding:7px 14px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-check"></i> Save Changes</button>
      <button onclick="resLoad()" style="padding:7px 14px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;">Cancel</button>
    </div>`;
  await labLoadParamsForOrder(orderId, o.description, o.result);
}

async function resSave(orderId, status){
  const params = labCollectParams(orderId);
  const textEl = document.getElementById('lab-result-'+orderId);
  let result;
  if(params){
    if(!params.some(p => p.value)) return alert('Please enter at least one result value.');
    result = JSON.stringify(params.concat(labNoteEntry(orderId)));
  } else {
    result = textEl ? textEl.value.trim() : '';
  }
  if(!result) return alert('Please enter the result.');
  
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({order_id: orderId, result: result, status: status})
    });
    const j = await r.json();
    if(j.success){
      alert('✓ Result saved!');
      resLoad();
    } else { alert('Error: '+j.message); }
  } catch(e){ alert('Failed: '+e.message); }
}

// Undo the sample collection: the test returns to Sample Collection to be collected again (another sample type / notes)
async function resCancel(orderId, testName){
  if(!confirm('Cancel "'+testName+'" here and send it back to Sample Collection?\n\nAny result typed or saved as draft will be cleared.')) return;
  try{
    const r = await fetch(labBasePath+'/api.php?endpoint=consultation/consult&action=lab_result', {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({order_id: orderId, status: 'ordered'})
    });
    const j = await r.json();
    if(!j.success) return alert('Error: '+j.message);
    if(confirm('✓ Sent back to Sample Collection.\n\nOpen Sample Collection now?')) location.href = 'lab.php?module=lab&sub=sample-collection';
    else resLoad();
  } catch(e){ alert('Failed: '+e.message); }
}

resLoad();
</script>

<!-- ============================================
CONFIRM ITEM CONSUMPTION & DEDUCT STOCK
============================================ -->
<?php elseif ($subModule == 'consumption' || $subModule == 'item-consumption'): ?>

<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
  <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
    <div>
      <h3 style="font-size: 18px; font-weight: 700; color: var(--gray-900); display: flex; align-items: center; gap: 8px;">
        <i class="fas fa-boxes-stacked" style="color: #059669;"></i> Confirm Laboratory Item Consumption & Deduct Stock
      </h3>
      <p style="font-size: 13px; color: var(--gray-500); margin-top: 3px;">
        Review lab test orders, confirm reagents & consumables used, and deduct quantities from laboratory stock batches (FIFO).
      </p>
    </div>
    <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
      <a href="service-catalog.php?module=admin&sub=inventory-items" target="_blank" style="padding: 8px 14px; background: var(--gray-50); border: 1px solid var(--gray-200); border-radius: 8px; color: var(--gray-700); text-decoration: none; font-size: 12px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;">
        <i class="fas fa-external-link-alt"></i> Catalog Mappings
      </a>
      <button onclick="licLoad()" style="padding: 8px 14px; background: #059669; color: white; border: none; border-radius: 8px; font-size: 12px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
        <i class="fas fa-sync-alt"></i> Refresh
      </button>
    </div>
  </div>

  <!-- KPI Cards -->
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 20px;">
    <div style="background: var(--gray-50); border-radius: 10px; padding: 14px; text-align: center; border: 1px solid var(--gray-200);">
      <div style="font-size: 22px; font-weight: 800; color: var(--gray-900);" id="lic-stat-total">0</div>
      <div style="font-size: 12px; color: var(--gray-500); font-weight: 500; margin-top: 2px;">Total Lab Orders</div>
    </div>
    <div style="background: #fffbeb; border-radius: 10px; padding: 14px; text-align: center; border: 1px solid #fef3c7;">
      <div style="font-size: 22px; font-weight: 800; color: #d97706;" id="lic-stat-pending">0</div>
      <div style="font-size: 12px; color: #92400e; font-weight: 600; margin-top: 2px;">Pending Stock Deduction</div>
    </div>
    <div style="background: #f0fdf4; border-radius: 10px; padding: 14px; text-align: center; border: 1px solid #bbf7d0;">
      <div style="font-size: 22px; font-weight: 800; color: #059669;" id="lic-stat-consumed">0</div>
      <div style="font-size: 12px; color: #065f46; font-weight: 600; margin-top: 2px;">Stock Deducted & Confirmed</div>
    </div>
    <div style="background: #eff6ff; border-radius: 10px; padding: 14px; text-align: center; border: 1px solid #bfdbfe;">
      <div style="font-size: 22px; font-weight: 800; color: #2563eb;" id="lic-stat-items-consumed">0</div>
      <div style="font-size: 12px; color: #1e40af; font-weight: 500; margin-top: 2px;">Consumables Deducted</div>
    </div>
  </div>

  <!-- Filter Controls -->
  <div style="display: flex; gap: 10px; align-items: center; margin-bottom: 16px; flex-wrap: wrap; background: var(--gray-50); padding: 12px 16px; border-radius: 10px; border: 1px solid var(--gray-200);">
    <div style="flex: 1; min-width: 220px; position: relative;">
      <input id="lic-search" type="text" placeholder="Search patient, patient no, test name, order ID (all dates)..." oninput="licDebounce()" style="width: 100%; padding: 9px 12px 9px 34px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 13px; background: white;">
      <i class="fas fa-search" style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--gray-400); font-size: 13px;"></i>
    </div>
    <div style="min-width: 160px;">
      <select id="lic-status-filter" onchange="licFilterLocal()" style="width: 100%; padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 13px; background: white;">
        <option value="pending">Pending Deduction Only</option>
        <option value="all">All Orders</option>
        <option value="consumed">Stock Deducted Only</option>
      </select>
    </div>
    <div style="min-width: 170px;">
      <select id="lic-store-filter" onchange="licLoad()" style="width: 100%; padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 13px; background: white;" title="Deduct Store">
        <option value="">Laboratory Store</option>
      </select>
    </div>
    <div style="display: flex; gap: 6px; align-items: center;">
      <input type="date" id="lic-date-from" onchange="licLoad()" style="padding: 8px 10px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 12px; background: white;" title="From date">
      <span style="font-size: 12px; color: var(--gray-400);">to</span>
      <input type="date" id="lic-date-to" onchange="licLoad()" style="padding: 8px 10px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 12px; background: white;" title="To date">
    </div>
    <div style="font-size: 12px; color: var(--gray-500); white-space: nowrap;" id="lic-count-info"></div>
  </div>

  <!-- Orders Table -->
  <div style="border: 1px solid var(--gray-200); border-radius: 10px; overflow-x: auto; margin-bottom: 24px;">
    <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 1000px;">
      <thead><tr style="background: var(--gray-50); border-bottom: 2px solid var(--gray-200);">
        <th style="padding: 12px 14px; text-align: left; width: 110px; font-weight: 600;">Order ID / Date</th>
        <th style="padding: 12px 14px; text-align: left; width: 220px; font-weight: 600;">Patient</th>
        <th style="padding: 12px 14px; text-align: left; width: 220px; font-weight: 600;">Test / Procedure</th>
        <th style="padding: 12px 14px; text-align: left; font-weight: 600;">Connected Consumables (from Catalog)</th>
        <th style="padding: 12px 14px; text-align: center; width: 150px; font-weight: 600;">Stock Deduction</th>
        <th style="padding: 12px 14px; text-align: center; width: 170px; font-weight: 600;">Action</th>
      </tr></thead>
      <tbody id="lic-tbody"><tr><td colspan="6" style="padding: 40px; text-align: center; color: var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size: 22px;"></i></td></tr></tbody>
    </table>
  </div>
  <div id="lic-pagination" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; font-size: 12px; color: var(--gray-500);"></div>

  <!-- Recent Consumption Log Section -->
  <div style="border-top: 2px solid var(--gray-200); padding-top: 20px;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
      <h4 style="font-size: 14px; font-weight: 700; color: var(--gray-800); display: flex; align-items: center; gap: 8px;">
        <i class="fas fa-history" style="color: var(--primary-color);"></i> Recent Consumable Stock Deductions Audit Log
      </h4>
      <button onclick="licLoadHistory()" style="padding: 4px 10px; background: var(--gray-100); border: 1px solid var(--gray-200); border-radius: 6px; font-size: 11px; cursor: pointer; font-weight: 600;">
        <i class="fas fa-sync-alt"></i> Refresh Log
      </button>
    </div>
    <div style="border: 1px solid var(--gray-200); border-radius: 8px; overflow-x: auto; background: white;">
      <table style="width: 100%; border-collapse: collapse; font-size: 12px;">
        <thead><tr style="background: var(--gray-50); border-bottom: 1px solid var(--gray-200);">
          <th style="padding: 8px 10px; text-align: left; width: 130px; font-weight: 600;">Date & Time</th>
          <th style="padding: 8px 10px; text-align: left; width: 180px; font-weight: 600;">Patient</th>
          <th style="padding: 8px 10px; text-align: left; font-weight: 600;">Test / Order</th>
          <th style="padding: 8px 10px; text-align: left; font-weight: 600;">Item Deducted</th>
          <th style="padding: 8px 10px; text-align: center; width: 90px; font-weight: 600;">Quantity</th>
          <th style="padding: 8px 10px; text-align: left; width: 130px; font-weight: 600;">Store</th>
          <th style="padding: 8px 10px; text-align: left; width: 130px; font-weight: 600;">Deducted By</th>
          <th style="padding: 8px 10px; text-align: center; width: 90px; font-weight: 600;">Status</th>
        </tr></thead>
        <tbody id="lic-history-tbody">
          <tr><td colspan="8" style="padding: 20px; text-align: center; color: var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading recent activity...</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Modal: Confirm Item Consumption & Deduct Stock -->
<div id="lic-confirm-modal" style="display: none; position: fixed; inset: 0; z-index: 9999; background: rgba(0,0,0,0.5); align-items: center; justify-content: center;">
  <div style="background: white; border-radius: 14px; width: 800px; max-width: 95vw; padding: 24px; max-height: 90vh; overflow-y: auto; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.3);">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px; border-bottom: 1px solid var(--gray-200); padding-bottom: 14px;">
      <div>
        <h3 style="font-size: 17px; font-weight: 700; color: var(--gray-900); display: flex; align-items: center; gap: 8px;">
          <i class="fas fa-boxes-stacked" style="color: #059669;"></i> Confirm Consumable Deduction for Lab Order
        </h3>
        <div style="font-size: 12px; color: var(--gray-600); margin-top: 3px;" id="lic-modal-subheading"></div>
      </div>
      <button onclick="licCloseConfirmModal()" style="border: none; background: none; font-size: 24px; line-height: 1; cursor: pointer; color: var(--gray-400);">&times;</button>
    </div>

    <!-- Patient & Order Details Card -->
    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 18px; margin-bottom: 18px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; font-size: 12px;">
      <div>
        <div style="color: var(--gray-500); font-size: 11px;">Patient</div>
        <div style="font-weight: 700; color: var(--gray-900); font-size: 13px;" id="lic-mdl-patient">—</div>
        <div style="color: var(--primary-color); font-family: monospace; font-size: 11px;" id="lic-mdl-patient-no">—</div>
      </div>
      <div>
        <div style="color: var(--gray-500); font-size: 11px;">Test Order</div>
        <div style="font-weight: 700; color: var(--gray-900); font-size: 13px;" id="lic-mdl-test">—</div>
        <div style="color: var(--gray-500); font-size: 11px;" id="lic-mdl-order-id">—</div>
      </div>
      <div>
        <div style="color: var(--gray-500); font-size: 11px;">Visit & Ordered By</div>
        <div style="font-weight: 600; color: var(--gray-800);" id="lic-mdl-doctor">—</div>
        <div style="color: var(--gray-500); font-size: 11px;" id="lic-mdl-visit">—</div>
      </div>
      <div>
        <div style="color: var(--gray-500); font-size: 11px;">Deduct from Store</div>
        <select id="lic-mdl-store" onchange="licMdlStoreChanged()" style="width: 100%; padding: 6px 8px; border: 1px solid var(--gray-300); border-radius: 6px; font-size: 12px; background: white; font-weight: 600; margin-top: 3px;">
        </select>
      </div>
    </div>

    <input type="hidden" id="lic-mdl-order-id-input">
    <input type="hidden" id="lic-mdl-service-id-input">
    <input type="hidden" id="lic-mdl-visit-id-input">
    <input type="hidden" id="lic-mdl-patient-id-input">

    <!-- Consumables List To Deduct -->
    <div style="margin-bottom: 20px;">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
        <h4 style="font-size: 13px; font-weight: 700; color: var(--gray-800); display: flex; align-items: center; gap: 6px;">
          <i class="fas fa-vials" style="color: #059669;"></i> Items To Deduct From Stock
        </h4>
        <span style="font-size: 11px; color: var(--gray-500);">Pre-populated from Service Catalog mapping</span>
      </div>

      <div id="lic-mdl-alert-wrap"></div>

      <div style="border: 1px solid var(--gray-200); border-radius: 8px; overflow-x: auto; background: white;">
        <table style="width: 100%; border-collapse: collapse; font-size: 12px;">
          <thead><tr style="background: var(--gray-50); border-bottom: 1px solid var(--gray-200);">
            <th style="padding: 8px 12px; text-align: left; font-weight: 600;">Inventory Item</th>
            <th style="padding: 8px 12px; text-align: center; width: 120px; font-weight: 600;">Available Stock</th>
            <th style="padding: 8px 12px; text-align: center; width: 110px; font-weight: 600;">Qty to Deduct</th>
            <th style="padding: 8px 12px; text-align: left; font-weight: 600;">Notes / Remarks</th>
            <th style="padding: 8px 12px; text-align: center; width: 50px; font-weight: 600;"></th>
          </tr></thead>
          <tbody id="lic-mdl-items-tbody">
            <tr><td colspan="5" style="padding: 24px; text-align: center; color: var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading mapped items...</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Add Additional Consumable Item Box -->
    <div style="background: #f8fafc; border: 1px dashed var(--gray-300); border-radius: 8px; padding: 12px 16px; margin-bottom: 18px;">
      <div style="font-size: 12px; font-weight: 600; color: var(--gray-700); margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
        <i class="fas fa-plus-circle" style="color: var(--primary-color);"></i> Add Extra Consumable Item (Optional)
      </div>
      <div style="display: grid; grid-template-columns: 2fr 1fr auto; gap: 10px; align-items: center; position: relative;">
        <div style="position: relative;">
          <input type="text" id="lic-extra-search" placeholder="Search item (e.g. gloves, extra syringe, swab)..." oninput="licExtraSearchDebounce()" autocomplete="off" style="width: 100%; padding: 7px 10px; border: 1px solid var(--gray-300); border-radius: 6px; font-size: 12px; background: white;">
          <input type="hidden" id="lic-extra-selected-item-id">
          <input type="hidden" id="lic-extra-selected-item-name">
          <input type="hidden" id="lic-extra-selected-item-code">
          <input type="hidden" id="lic-extra-selected-item-uom">
          <input type="hidden" id="lic-extra-selected-item-stock">
          <div id="lic-extra-dropdown" style="display: none; position: absolute; top: 100%; left: 0; right: 0; max-height: 180px; overflow-y: auto; background: white; border: 1px solid var(--gray-300); border-radius: 6px; box-shadow: 0 10px 20px rgba(0,0,0,0.15); z-index: 1000; margin-top: 2px;"></div>
        </div>
        <div>
          <input type="number" id="lic-extra-qty" value="1.0" min="0.0001" step="any" placeholder="Qty" style="width: 100%; padding: 7px 10px; border: 1px solid var(--gray-300); border-radius: 6px; font-size: 12px; background: white;">
        </div>
        <button type="button" onclick="licAddExtraRow()" style="padding: 7px 14px; background: var(--gray-100); color: var(--gray-800); border: 1px solid var(--gray-300); border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; white-space: nowrap;">
          + Add
        </button>
      </div>
    </div>

    <!-- General Notes -->
    <div style="margin-bottom: 20px;">
      <label style="display: block; font-size: 11px; font-weight: 600; color: var(--gray-700); margin-bottom: 4px;">General Consumption Notes (Optional)</label>
      <input type="text" id="lic-mdl-notes" placeholder="e.g. Standard test execution, control verified" style="width: 100%; padding: 8px 12px; border: 1px solid var(--gray-200); border-radius: 6px; font-size: 12px;">
    </div>

    <div style="display: flex; justify-content: flex-end; gap: 10px;">
      <button onclick="licCloseConfirmModal()" style="padding: 10px 20px; background: var(--gray-100); color: var(--gray-700); border: 1px solid var(--gray-300); border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer;">
        Cancel
      </button>
      <button onclick="licSubmitConfirm()" id="lic-submit-btn" style="padding: 10px 24px; background: #059669; color: white; border: none; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 8px;">
        <i class="fas fa-check-double"></i> Confirm & Deduct from Stock
      </button>
    </div>
  </div>
</div>

<!-- Modal: View Consumption Details -->
<div id="lic-view-modal" style="display: none; position: fixed; inset: 0; z-index: 9999; background: rgba(0,0,0,0.5); align-items: center; justify-content: center;">
  <div style="background: white; border-radius: 12px; width: 680px; max-width: 95vw; padding: 24px; max-height: 90vh; overflow-y: auto;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; border-bottom: 1px solid var(--gray-200); padding-bottom: 12px;">
      <h3 style="font-size: 16px; font-weight: 700; color: var(--gray-900); display: flex; align-items: center; gap: 8px;">
        <i class="fas fa-check-circle" style="color: #059669;"></i> Consumption & Stock Deduction Record
      </h3>
      <button onclick="document.getElementById('lic-view-modal').style.display='none'" style="border: none; background: none; font-size: 22px; cursor: pointer; color: var(--gray-400);">&times;</button>
    </div>
    <div id="lic-view-modal-content"></div>
    <div style="margin-top: 18px; text-align: right;">
      <button onclick="document.getElementById('lic-view-modal').style.display='none'" style="padding: 8px 20px; background: var(--gray-100); border: 1px solid var(--gray-300); border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;">Close</button>
    </div>
  </div>
</div>

<script>
const licAPI = labBasePath + '/api.php?endpoint=consultation/consult';
const licScAPI = labBasePath + '/api.php?endpoint=service-catalog';
let licAllOrders = [];
let licStores = [];
let licDebounceTimer;
let licExtraSearchTimer;
let licCurrentPage = 1;
const licPageSize = 25;
let licCurrentMdlItems = [];

function licDebounce(){ clearTimeout(licDebounceTimer); licDebounceTimer = setTimeout(licLoad, 300); }

async function licInit(){
  // Load stores list
  try{
    const r = await fetch(licAPI + '&action=lab_stores');
    const j = await r.json();
    if(j.success && j.data){
      licStores = j.data;
      const storeFilter = document.getElementById('lic-store-filter');
      const mdlStore = document.getElementById('lic-mdl-store');
      let opts = licStores.map(s => `<option value="${s.id}">${esc(s.name)} (${esc(s.code||s.type||'')})</option>`).join('');
      storeFilter.innerHTML = opts;
      mdlStore.innerHTML = opts;
    }
  }catch(e){}

  licLoad();
  licLoadHistory();
}

async function licLoad(){
  const status = document.getElementById('lic-status-filter').value;
  const storeId = document.getElementById('lic-store-filter').value || (licStores[0] ? licStores[0].id : 0);
  const from = document.getElementById('lic-date-from').value;
  const to = document.getElementById('lic-date-to').value;
  const tbody = document.getElementById('lic-tbody');

  tbody.innerHTML = '<tr><td colspan="6" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:22px;"></i></td></tr>';

  try{
    let url = licAPI + '&action=lab_consumption_orders&store_id=' + encodeURIComponent(storeId);
    const licQ = (document.getElementById('lic-search')?.value||'').trim();
    if(licQ) url += '&search=' + encodeURIComponent(licQ); // a search looks through every date
    else {
      if(from) url += '&date_from=' + encodeURIComponent(from);
      if(to) url += '&date_to=' + encodeURIComponent(to);
    }

    const r = await fetch(url);
    const j = await r.json();
    if(!j.success){
      tbody.innerHTML = '<tr><td colspan="6" style="padding:20px;text-align:center;color:#dc2626;">'+esc(j.message)+'</td></tr>';
      return;
    }

    licAllOrders = j.data || [];

    // Calculate Stats
    const total = licAllOrders.length;
    const consumed = licAllOrders.filter(o => o.is_consumed == 1).length;
    const pending = total - consumed;
    let itemsDeducted = 0;
    licAllOrders.forEach(o => { itemsDeducted += (o.consumed_items_count || 0); });

    document.getElementById('lic-stat-total').textContent = total.toLocaleString();
    document.getElementById('lic-stat-pending').textContent = pending.toLocaleString();
    document.getElementById('lic-stat-consumed').textContent = consumed.toLocaleString();
    document.getElementById('lic-stat-items-consumed').textContent = itemsDeducted.toLocaleString();

    licFilterLocal();
  }catch(e){
    tbody.innerHTML = '<tr><td colspan="6" style="padding:20px;text-align:center;color:#dc2626;">Error: '+esc(e.message)+'</td></tr>';
  }
}

function licFilterLocal(){
  const search = (document.getElementById('lic-search').value||'').toLowerCase().trim();
  const status = document.getElementById('lic-status-filter').value;

  let list = licAllOrders;

  if(status === 'pending'){
    list = list.filter(o => o.is_consumed != 1);
  } else if(status === 'consumed'){
    list = list.filter(o => o.is_consumed == 1);
  }

  if(search){
    list = list.filter(o => {
      const pt = (o.patient_name||'').toLowerCase();
      const ptNo = (o.patient_no||'').toLowerCase();
      const desc = (o.description||'').toLowerCase();
      const oid = String(o.id);
      return pt.includes(search) || ptNo.includes(search) || desc.includes(search) || oid.includes(search);
    });
  }

  licCurrentPage = 1;
  licRenderList(list);
}

function licRenderList(list){
  const tbody = document.getElementById('lic-tbody');
  const countInfo = document.getElementById('lic-count-info');
  const pag = document.getElementById('lic-pagination');

  countInfo.textContent = `Showing ${list.length} of ${licAllOrders.length} orders`;

  if(!list.length){
    tbody.innerHTML = '<tr><td colspan="6" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-boxes-stacked" style="font-size:24px;display:block;margin-bottom:8px;"></i>No matching lab orders found.</td></tr>';
    pag.innerHTML = '';
    return;
  }

  const totalPages = Math.ceil(list.length / licPageSize);
  if(licCurrentPage > totalPages) licCurrentPage = totalPages;
  if(licCurrentPage < 1) licCurrentPage = 1;

  const start = (licCurrentPage - 1) * licPageSize;
  const end = start + licPageSize;
  const pageItems = list.slice(start, end);

  tbody.innerHTML = pageItems.map(o => {
    const isConsumed = o.is_consumed == 1;
    const dateStr = o.ordered_at ? new Date(o.ordered_at).toLocaleDateString() : (o.visit_date||'—');
    const timeStr = o.ordered_at ? new Date(o.ordered_at).toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}) : '';
    const consumables = o.linked_consumables || [];

    let consumablesHtml = '';
    if(!consumables.length){
      consumablesHtml = `<span style="font-size:11px;color:#92400e;background:#fef3c7;padding:2px 8px;border-radius:6px;display:inline-flex;align-items:center;gap:4px;">
        <i class="fas fa-info-circle"></i> No catalog consumables mapped
      </span>`;
    } else {
      consumablesHtml = `<div style="display:flex;flex-wrap:wrap;gap:4px;">` + consumables.map(c => {
        const stock = parseFloat(c.store_stock || 0);
        const inStock = stock > 0;
        const stockColor = inStock ? '#059669' : '#dc2626';
        return `<span style="background:#f1f5f9;border:1px solid #e2e8f0;border-radius:4px;padding:2px 6px;font-size:11px;display:inline-flex;align-items:center;gap:4px;">
          <span style="font-weight:600;color:var(--gray-800);">${esc(c.item_name)}</span>
          <span style="background:#dbeafe;color:#1e40af;padding:1px 4px;border-radius:3px;font-size:10px;font-weight:700;">${parseFloat(c.default_quantity)} ${esc(c.uom_abbr||'pcs')}</span>
          <span style="color:${stockColor};font-size:10px;font-weight:600;">(${stock} in store)</span>
        </span>`;
      }).join('') + `</div>`;
    }

    const statusBadge = isConsumed
      ? `<div>
          <span style="background:#d1fae5;color:#065f46;padding:4px 10px;border-radius:12px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;">
            <i class="fas fa-check-circle"></i> Stock Deducted
          </span>
          <div style="font-size:10px;color:var(--gray-500);margin-top:2px;">${o.consumed_at ? o.consumed_at.substring(0,16) : ''}</div>
         </div>`
      : `<span style="background:#fef3c7;color:#92400e;padding:4px 10px;border-radius:12px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;">
          <i class="fas fa-clock"></i> Pending Deduction
        </span>`;

    const actionBtn = isConsumed
      ? `<div style="display:flex;gap:6px;justify-content:center;">
          <button onclick="licOpenViewModal(${o.id})" style="padding:6px 12px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-300);border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;"><i class="fas fa-eye"></i> View</button>
          <button onclick="licReverseModal(${o.id})" style="padding:6px 10px;background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;" title="Reverse Deduction"><i class="fas fa-undo"></i> Reverse</button>
        </div>`
      : `<button onclick="licOpenConfirmModal(${o.id})" style="padding:7px 14px;background:#059669;color:white;border:none;border-radius:6px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px;box-shadow:0 1px 2px rgba(0,0,0,0.05);">
          <i class="fas fa-check-double"></i> Confirm & Deduct
        </button>`;

    return `<tr style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:10px 14px;">
        <div style="font-family:monospace;font-weight:700;color:var(--primary-color);">#${o.id}</div>
        <div style="font-size:11px;color:var(--gray-500);">${dateStr} ${timeStr}</div>
      </td>
      <td style="padding:10px 14px;">
        <div style="font-weight:700;color:var(--gray-900);">${esc(o.patient_name)}</div>
        <div style="font-size:11px;color:var(--gray-500);">${esc(o.patient_no||'')} &bull; ${esc(o.insurance_company||'Self Pay')}</div>
      </td>
      <td style="padding:10px 14px;">
        <div style="font-weight:600;color:var(--gray-900);">${esc(o.description)}</div>
        <div style="font-size:11px;color:var(--gray-500);">Ordered by: ${esc(o.ordered_by_name||'Doctor')}</div>
      </td>
      <td style="padding:10px 14px;">${consumablesHtml}</td>
      <td style="padding:10px 14px;text-align:center;">${statusBadge}</td>
      <td style="padding:10px 14px;text-align:center;">${actionBtn}</td>
    </tr>`;
  }).join('');

  // Pagination controls
  if(totalPages > 1){
    let btns = '';
    btns += `<button onclick="licGoPage(${licCurrentPage-1})" ${licCurrentPage===1?'disabled':''} style="padding:5px 10px;border:1px solid var(--gray-200);background:white;border-radius:4px;cursor:pointer;${licCurrentPage===1?'opacity:0.4;':''}"><i class="fas fa-chevron-left"></i></button>`;
    btns += ` <span style="padding:0 8px;font-weight:500;">Page ${licCurrentPage} of ${totalPages}</span> `;
    btns += `<button onclick="licGoPage(${licCurrentPage+1})" ${licCurrentPage===totalPages?'disabled':''} style="padding:5px 10px;border:1px solid var(--gray-200);background:white;border-radius:4px;cursor:pointer;${licCurrentPage===totalPages?'opacity:0.4;':''}"><i class="fas fa-chevron-right"></i></button>`;
    pag.innerHTML = `<div>Showing ${start+1}–${Math.min(end, list.length)} of ${list.length}</div><div style="display:flex;align-items:center;gap:4px;">${btns}</div>`;
  } else {
    pag.innerHTML = `<div>Showing ${list.length} orders</div><div></div>`;
  }
}

function licGoPage(p){
  licCurrentPage = p;
  licFilterLocal();
}

// Open modal to confirm consumption
async function licOpenConfirmModal(orderId){
  const storeId = document.getElementById('lic-store-filter').value || (licStores[0] ? licStores[0].id : 0);
  const modal = document.getElementById('lic-confirm-modal');
  const alertWrap = document.getElementById('lic-mdl-alert-wrap');
  const tbody = document.getElementById('lic-mdl-items-tbody');

  alertWrap.innerHTML = '';
  tbody.innerHTML = '<tr><td colspan="5" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading test order details...</td></tr>';
  modal.style.display = 'flex';

  try{
    const r = await fetch(licAPI + '&action=lab_order_consumables&order_id=' + orderId + '&store_id=' + storeId);
    const j = await r.json();
    if(!j.success){ alert('Error: ' + j.message); licCloseConfirmModal(); return; }

    const data = j.data;
    const order = data.order || {};
    const service = data.service || {};
    const linkedItems = data.linked_items || [];

    document.getElementById('lic-mdl-order-id-input').value = order.id || '';
    document.getElementById('lic-mdl-service-id-input').value = service.id || '';
    document.getElementById('lic-mdl-visit-id-input').value = order.visit_id || '';
    document.getElementById('lic-mdl-patient-id-input').value = order.patient_id || '';

    document.getElementById('lic-mdl-patient').textContent = order.patient_name || 'Patient';
    document.getElementById('lic-mdl-patient-no').textContent = order.patient_no || '—';
    document.getElementById('lic-mdl-test').textContent = order.description || 'Lab Test';
    document.getElementById('lic-mdl-order-id').textContent = 'Order #' + order.id + ' (' + (order.ordered_at||'') + ')';
    document.getElementById('lic-mdl-doctor').textContent = order.ordered_by_name || 'Doctor';
    document.getElementById('lic-mdl-visit').textContent = 'Visit: ' + (order.visit_no||'—');
    document.getElementById('lic-mdl-store').value = storeId;
    document.getElementById('lic-mdl-notes').value = '';

    document.getElementById('lic-modal-subheading').textContent = `Order #${order.id} &bull; ${order.patient_name} &bull; ${order.description}`;

    // Store items in state
    licCurrentMdlItems = linkedItems.map(it => ({
      item_id: it.item_id,
      item_name: it.item_name,
      item_code: it.item_code,
      quantity: parseFloat(it.default_quantity || 1.0),
      uom_abbr: it.uom_abbr || 'pcs',
      store_stock: parseFloat(it.store_stock || 0),
      notes: it.notes || ''
    }));

    if(!licCurrentMdlItems.length){
      alertWrap.innerHTML = `<div style="background:#fffbeb;border:1px solid #fef3c7;padding:12px 14px;border-radius:8px;font-size:12px;color:#92400e;margin-bottom:12px;display:flex;align-items:center;gap:10px;">
        <i class="fas fa-exclamation-triangle" style="font-size:18px;"></i>
        <div>
          No default consumables are linked to <strong>${esc(order.description)}</strong> in Service Catalog yet. You can add items below or map them in <a href="service-catalog.php?module=admin&sub=inventory-items&search=${encodeURIComponent(order.description)}" target="_blank" style="color:#b45309;font-weight:700;text-decoration:underline;">Service Catalog &gt; Connect Inventory Items</a>.
        </div>
      </div>`;
    }

    licRenderMdlItems();
  }catch(e){
    alert('Failed to load order consumables: ' + e.message);
    licCloseConfirmModal();
  }
}

function licCloseConfirmModal(){
  document.getElementById('lic-confirm-modal').style.display = 'none';
  licCurrentMdlItems = [];
}

function licRenderMdlItems(){
  const tbody = document.getElementById('lic-mdl-items-tbody');
  if(!licCurrentMdlItems.length){
    tbody.innerHTML = '<tr><td colspan="5" style="padding:24px;text-align:center;color:var(--gray-400);"><i class="fas fa-box-open" style="font-size:20px;display:block;margin-bottom:6px;"></i>No items added yet. Search and add items below.</td></tr>';
    return;
  }

  tbody.innerHTML = licCurrentMdlItems.map((it, idx) => {
    const inStock = it.store_stock > 0;
    const exceeds = it.quantity > it.store_stock;
    const stockBadge = inStock
      ? `<span style="background:#d1fae5;color:#065f46;padding:2px 8px;border-radius:12px;font-weight:700;font-size:11px;">${it.store_stock} in stock</span>`
      : `<span style="background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:12px;font-weight:700;font-size:11px;">Out of stock (0)</span>`;

    const warnHtml = exceeds
      ? `<div style="font-size:10px;color:#dc2626;font-weight:600;margin-top:2px;"><i class="fas fa-exclamation-triangle"></i> Exceeds store stock (${it.store_stock})</div>`
      : '';

    return `<tr style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:8px 12px;">
        <div style="font-weight:600;color:var(--gray-900);">${esc(it.item_name)}</div>
        <div style="font-family:monospace;font-size:10px;color:var(--gray-500);">${esc(it.item_code||'')}</div>
      </td>
      <td style="padding:8px 12px;text-align:center;">${stockBadge}</td>
      <td style="padding:8px 12px;text-align:center;">
        <input type="number" value="${it.quantity}" min="0.0001" step="any" onchange="licCurrentMdlItems[${idx}].quantity = parseFloat(this.value)||1; licRenderMdlItems();" style="width:75px;padding:5px 6px;border:1px solid var(--gray-300);border-radius:4px;font-size:12px;text-align:center;font-weight:600;">
        <span style="font-size:10px;color:var(--gray-500);display:block;margin-top:2px;">${esc(it.uom_abbr||'pcs')}</span>
        ${warnHtml}
      </td>
      <td style="padding:8px 12px;">
        <input type="text" value="${esc(it.notes||'')}" onchange="licCurrentMdlItems[${idx}].notes = this.value.trim()" placeholder="Remarks..." style="width:100%;padding:5px 8px;border:1px solid var(--gray-300);border-radius:4px;font-size:11px;">
      </td>
      <td style="padding:8px 12px;text-align:center;">
        <button type="button" onclick="licRemoveMdlItem(${idx})" style="background:none;border:none;color:#dc2626;cursor:pointer;font-size:14px;" title="Remove row"><i class="fas fa-trash"></i></button>
      </td>
    </tr>`;
  }).join('');
}

function licRemoveMdlItem(idx){
  licCurrentMdlItems.splice(idx, 1);
  licRenderMdlItems();
}

async function licMdlStoreChanged(){
  const storeId = document.getElementById('lic-mdl-store').value;
  if(!licCurrentMdlItems.length) return;

  // Refresh stock levels for current items
  for(let it of licCurrentMdlItems){
    try{
      const r = await fetch(licScAPI + '&action=inventory_items&q=' + encodeURIComponent(it.item_code || it.item_name) + '&store_id=' + storeId);
      const j = await r.json();
      if(j.success && j.data && j.data.length){
        const match = j.data.find(x => x.id == it.item_id);
        if(match) it.store_stock = parseFloat(match.store_stock || 0);
      }
    }catch(e){}
  }
  licRenderMdlItems();
}

// Extra item search autocomplete in modal
function licExtraSearchDebounce(){
  clearTimeout(licExtraSearchTimer);
  licExtraSearchTimer = setTimeout(licRunExtraSearch, 250);
}

async function licRunExtraSearch(){
  const q = document.getElementById('lic-extra-search').value.trim();
  const dropdown = document.getElementById('lic-extra-dropdown');
  const storeId = document.getElementById('lic-mdl-store').value || (licStores[0] ? licStores[0].id : 0);

  if(q.length < 1){
    dropdown.style.display = 'none';
    dropdown.innerHTML = '';
    return;
  }

  dropdown.style.display = 'block';
  dropdown.innerHTML = '<div style="padding:8px;text-align:center;color:var(--gray-400);font-size:11px;"><i class="fas fa-spinner fa-spin"></i> Searching items...</div>';

  try{
    const r = await fetch(licScAPI + '&action=inventory_items&q=' + encodeURIComponent(q) + '&store_id=' + storeId);
    const j = await r.json();
    const items = (j.success && j.data) ? j.data : [];

    if(!items.length){
      dropdown.innerHTML = '<div style="padding:8px;text-align:center;color:var(--gray-400);font-size:11px;">No matching items found.</div>';
      return;
    }

    dropdown.innerHTML = items.map(it => {
      const stock = parseFloat(it.store_stock || 0);
      return `<div onclick='licSelectExtraItem(${JSON.stringify(it).replace(/'/g,"&#39;")})' style="padding:6px 10px;border-bottom:1px solid var(--gray-100);cursor:pointer;font-size:11px;display:flex;justify-content:space-between;align-items:center;" onmouseover="this.style.background='var(--gray-50)'" onmouseout="this.style.background=''">
        <div>
          <div style="font-weight:600;color:var(--gray-900);">${esc(it.name)}</div>
          <div style="font-size:9px;color:var(--gray-500);font-family:monospace;">${esc(it.item_code||'')}</div>
        </div>
        <div style="font-weight:600;color:${stock>0?'#059669':'#dc2626'};">Stock: ${stock}</div>
      </div>`;
    }).join('');
  }catch(e){
    dropdown.innerHTML = '<div style="padding:8px;text-align:center;color:#dc2626;font-size:11px;">Search error</div>';
  }
}

function licSelectExtraItem(it){
  document.getElementById('lic-extra-selected-item-id').value = it.id;
  document.getElementById('lic-extra-selected-item-name').value = it.name;
  document.getElementById('lic-extra-selected-item-code').value = it.item_code || '';
  document.getElementById('lic-extra-selected-item-uom').value = it.uom_abbr || 'pcs';
  document.getElementById('lic-extra-selected-item-stock').value = it.store_stock || 0;
  document.getElementById('lic-extra-search').value = it.name;
  document.getElementById('lic-extra-dropdown').style.display = 'none';
}

function licAddExtraRow(){
  const itemId = document.getElementById('lic-extra-selected-item-id').value;
  const name = document.getElementById('lic-extra-selected-item-name').value;
  const code = document.getElementById('lic-extra-selected-item-code').value;
  const uom = document.getElementById('lic-extra-selected-item-uom').value;
  const stock = parseFloat(document.getElementById('lic-extra-selected-item-stock').value) || 0;
  const qty = parseFloat(document.getElementById('lic-extra-qty').value) || 1.0;

  if(!itemId){ alert('Please search and select an inventory item first.'); return; }
  if(qty <= 0){ alert('Quantity must be greater than 0.'); return; }

  // Check if item already in table
  const existing = licCurrentMdlItems.find(x => x.item_id == itemId);
  if(existing){
    existing.quantity += qty;
  } else {
    licCurrentMdlItems.push({
      item_id: parseInt(itemId),
      item_name: name,
      item_code: code,
      quantity: qty,
      uom_abbr: uom,
      store_stock: stock,
      notes: ''
    });
  }

  // Clear inputs
  document.getElementById('lic-extra-search').value = '';
  document.getElementById('lic-extra-selected-item-id').value = '';
  document.getElementById('lic-extra-qty').value = '1.0';

  licRenderMdlItems();
}

// Close extra dropdown when clicked outside
document.addEventListener('click', function(e){
  const dd = document.getElementById('lic-extra-dropdown');
  const inp = document.getElementById('lic-extra-search');
  if(dd && inp && !dd.contains(e.target) && e.target !== inp){
    dd.style.display = 'none';
  }
});

// Submit consumption confirmation
async function licSubmitConfirm(){
  const orderId = document.getElementById('lic-mdl-order-id-input').value;
  const serviceId = document.getElementById('lic-mdl-service-id-input').value || null;
  const visitId = document.getElementById('lic-mdl-visit-id-input').value || null;
  const patientId = document.getElementById('lic-mdl-patient-id-input').value || null;
  const storeId = document.getElementById('lic-mdl-store').value || (licStores[0] ? licStores[0].id : 0);
  const generalNotes = document.getElementById('lic-mdl-notes').value.trim();
  const btn = document.getElementById('lic-submit-btn');

  if(!licCurrentMdlItems.length){
    alert('Please add at least one consumable item to deduct from stock.');
    return;
  }

  // Validate quantities
  for(let it of licCurrentMdlItems){
    if(it.quantity <= 0){
      alert(`Invalid quantity for ${it.item_name}. Must be greater than 0.`);
      return;
    }
  }

  if(!confirm('Confirm consumption and deduct stock quantities now? This will create inventory stock movements.')){
    return;
  }

  btn.disabled = true;
  btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Deducting Stock...';

  try{
    const payload = {
      action: 'confirm_lab_consumption',
      order_id: parseInt(orderId),
      service_id: serviceId ? parseInt(serviceId) : null,
      visit_id: visitId ? parseInt(visitId) : null,
      patient_id: patientId ? parseInt(patientId) : null,
      store_id: parseInt(storeId),
      items: licCurrentMdlItems.map(it => ({
        item_id: it.item_id,
        quantity: it.quantity,
        notes: it.notes || ''
      })),
      notes: generalNotes
    };

    const r = await fetch(licAPI, {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify(payload)
    });
    const j = await r.json();

    if(j.success){
      alert('✓ Consumable stock quantity deducted and confirmed successfully!');
      licCloseConfirmModal();
      licLoad();
      licLoadHistory();
    } else {
      alert('Error deducting stock: ' + j.message);
    }
  }catch(e){
    alert('Failed: ' + e.message);
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-check-double"></i> Confirm & Deduct from Stock';
  }
}

// View confirmed consumption modal
async function licOpenViewModal(orderId){
  const modal = document.getElementById('lic-view-modal');
  const content = document.getElementById('lic-view-modal-content');
  content.innerHTML = '<div style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading details...</div>';
  modal.style.display = 'flex';

  try{
    const r = await fetch(licAPI + '&action=lab_order_consumables&order_id=' + orderId);
    const j = await r.json();
    if(!j.success){ content.innerHTML = '<div style="color:#dc2626;padding:20px;">' + esc(j.message) + '</div>'; return; }

    const order = j.data.order || {};
    const records = j.data.consumed_records || [];

    let html = `
      <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;margin-bottom:16px;font-size:12px;">
        <div style="font-weight:700;font-size:14px;color:var(--gray-900);">${esc(order.description)}</div>
        <div style="color:var(--gray-600);margin-top:2px;">Patient: <strong>${esc(order.patient_name)}</strong> (${esc(order.patient_no||'')}) &bull; Order #${order.id}</div>
      </div>
      <h4 style="font-size:13px;font-weight:700;color:var(--gray-800);margin-bottom:8px;">Deducted Consumables:</h4>
      <table style="width:100%;border-collapse:collapse;font-size:12px;border:1px solid var(--gray-200);border-radius:6px;">
        <thead><tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
          <th style="padding:8px 10px;text-align:left;">Item</th>
          <th style="padding:8px 10px;text-align:center;">Qty Deducted</th>
          <th style="padding:8px 10px;text-align:left;">Store</th>
          <th style="padding:8px 10px;text-align:left;">Deducted By</th>
          <th style="padding:8px 10px;text-align:left;">Date & Time</th>
        </tr></thead><tbody>`;

    if(!records.length){
      html += '<tr><td colspan="5" style="padding:20px;text-align:center;color:var(--gray-400);">No confirmed records.</td></tr>';
    } else {
      records.forEach(rc => {
        html += `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 10px;"><strong>${esc(rc.item_name)}</strong> <span style="font-family:monospace;font-size:10px;color:var(--gray-500);">${esc(rc.item_code||'')}</span></td>
          <td style="padding:8px 10px;text-align:center;font-weight:700;color:#059669;">${parseFloat(rc.quantity)} ${esc(rc.uom_abbr||'pcs')}</td>
          <td style="padding:8px 10px;">${esc(rc.store_name||'Store #'+rc.store_id)}</td>
          <td style="padding:8px 10px;">${esc(rc.consumed_by_name||'Technician')}</td>
          <td style="padding:8px 10px;color:var(--gray-500);">${esc(rc.consumed_at||'')}</td>
        </tr>`;
      });
    }

    html += '</tbody></table>';
    content.innerHTML = html;
  }catch(e){
    content.innerHTML = '<div style="color:#dc2626;padding:20px;">Error: ' + esc(e.message) + '</div>';
  }
}

// Reverse consumption modal/action
async function licReverseModal(orderId){
  // Fetch consumption records for this order first
  try{
    const r = await fetch(licAPI + '&action=lab_order_consumables&order_id=' + orderId);
    const j = await r.json();
    if(!j.success || !j.data.consumed_records || !j.data.consumed_records.length){
      alert('No active consumption records found for this order.');
      return;
    }

    const records = j.data.consumed_records;
    const itemsSummary = records.map(rc => `${rc.item_name} (${rc.quantity})`).join(', ');

    const reason = prompt(`Reverse stock deduction for Order #${orderId}?\n\nItems to restore: ${itemsSummary}\n\nPlease enter reason for reversal:`, 'Test cancelled / duplicate deduction');
    if(!reason) return;

    for(let rc of records){
      const revResp = await fetch(licAPI, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
          action: 'reverse_lab_consumption',
          consumption_id: rc.id,
          reason: reason
        })
      });
      const revJson = await revResp.json();
      if(!revJson.success){
        alert('Failed to reverse item ' + rc.item_name + ': ' + revJson.message);
        return;
      }
    }

    alert('✓ Consumption reversed and stock restored successfully!');
    licLoad();
    licLoadHistory();
  }catch(e){
    alert('Failed to reverse consumption: ' + e.message);
  }
}

// Load recent stock deduction history audit log
async function licLoadHistory(){
  const tbody = document.getElementById('lic-history-tbody');
  try{
    const r = await fetch(licAPI + '&action=lab_consumption_history&limit=25');
    const j = await r.json();
    const list = (j.success && j.data) ? j.data : [];

    if(!list.length){
      tbody.innerHTML = '<tr><td colspan="8" style="padding:24px;text-align:center;color:var(--gray-400);">No stock deductions recorded yet.</td></tr>';
      return;
    }

    tbody.innerHTML = list.map(rc => {
      const isReversed = rc.status === 'reversed';
      const statusBadge = isReversed
        ? '<span style="background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:700;">Reversed</span>'
        : '<span style="background:#d1fae5;color:#065f46;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:700;">Deducted</span>';

      return `<tr style="border-bottom:1px solid var(--gray-100);${isReversed?'opacity:0.6;background:#fef2f2;':''}">
        <td style="padding:8px 10px;color:var(--gray-600);">${esc(rc.consumed_at ? rc.consumed_at.substring(0,16) : '—')}</td>
        <td style="padding:8px 10px;font-weight:600;">${esc(rc.patient_name||'—')} <span style="font-size:10px;color:var(--gray-500);">${esc(rc.patient_no||'')}</span></td>
        <td style="padding:8px 10px;">${esc(rc.test_name||'Order #'+rc.order_id)}</td>
        <td style="padding:8px 10px;"><strong>${esc(rc.item_name)}</strong> <span style="font-family:monospace;font-size:10px;color:var(--gray-500);">${esc(rc.item_code||'')}</span></td>
        <td style="padding:8px 10px;text-align:center;font-weight:700;color:#059669;">${parseFloat(rc.quantity)} ${esc(rc.uom_abbr||'pcs')}</td>
        <td style="padding:8px 10px;font-size:11px;color:var(--gray-600);">${esc(rc.store_name||'Store #'+rc.store_id)}</td>
        <td style="padding:8px 10px;font-size:11px;color:var(--gray-600);">${esc(rc.consumed_by_name||'Technician')}</td>
        <td style="padding:8px 10px;text-align:center;">${statusBadge}</td>
      </tr>`;
    }).join('');
  }catch(e){
    tbody.innerHTML = '<tr><td colspan="8" style="padding:20px;text-align:center;color:#dc2626;">Failed to load audit history</td></tr>';
  }
}

const _initLicSearch = new URLSearchParams(window.location.search).get('search');
if(_initLicSearch && document.getElementById('lic-search')){
  document.getElementById('lic-search').value = _initLicSearch;
}
licInit();
</script>

<!-- ============================================
PATHOLOGY
============================================ -->
<?php elseif ($subModule == 'pathology'): ?>

<?php if ($action == 'add'): ?>
<!-- PATHOLOGY FORM -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900); margin-bottom: 20px;">
        <i class="fas fa-microscope" style="color: var(--primary-color);"></i> Pathology Report
    </h3>
    <form>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Patient <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Patient</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Specimen Type <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="text" placeholder="e.g., Tissue, Biopsy" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Gross Description
                </label>
                <textarea rows="2" placeholder="Enter gross description" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Microscopic Description <span style="color: var(--danger-color);">*</span>
                </label>
                <textarea rows="3" placeholder="Enter microscopic description" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Diagnosis <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="text" placeholder="Enter diagnosis" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Pathologist <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Pathologist</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Report Date <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="date" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div style="grid-column: 1 / -1;">
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Comments / Recommendations
                </label>
                <textarea rows="2" placeholder="Additional comments" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--gray-200);">
            <button type="submit" style="flex: 1; padding: 12px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
                <i class="fas fa-save"></i> Save Report
            </button>
            <button type="reset" style="padding: 12px 24px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-undo"></i> Reset
            </button>
        </div>
    </form>
</div>
<?php else: ?>
<!-- PATHOLOGY LIST -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">Pathology Reports</h3>
            <p style="font-size: 13px; color: var(--gray-500);">No pathology reports found. Create a report to get started.</p>
        </div>
        <button onclick="window.location.href='lab.php?module=lab&sub=pathology&action=add'" style="padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> New Report
        </button>
    </div>

    <!-- Empty State -->
    <div style="text-align: center; padding: 60px 20px;">
        <div style="font-size: 64px; color: var(--gray-300); margin-bottom: 16px;">
            <i class="fas fa-microscope"></i>
        </div>
        <h3 style="font-size: 20px; font-weight: 600; color: var(--gray-600); margin-bottom: 8px;">No Pathology Reports</h3>
        <p style="color: var(--gray-400); margin-bottom: 20px;">Create pathology reports for tissue and biopsy analysis.</p>
        <button onclick="window.location.href='lab.php?module=lab&sub=pathology&action=add'" style="padding: 12px 24px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> First Report
        </button>
    </div>
</div>
<?php endif; ?>

<!-- ============================================
MICROBIOLOGY
============================================ -->
<?php elseif ($subModule == 'microbiology'): ?>

<?php if ($action == 'add'): ?>
<!-- MICROBIOLOGY FORM -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900); margin-bottom: 20px;">
        <i class="fas fa-bacteria" style="color: var(--warning-color);"></i> Microbiology Report
    </h3>
    <form>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Patient <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Patient</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Specimen Type <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="text" placeholder="e.g., Blood, Urine, Sputum" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Organism Isolated <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="text" placeholder="e.g., E. coli, S. aureus" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Culture Method
                </label>
                <input type="text" placeholder="e.g., Blood Agar, MacConkey" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Sensitivity Results
                </label>
                <textarea rows="2" placeholder="Enter antibiotic sensitivity results" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Report Date <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="date" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Status <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="negative">Negative</option>
                    <option value="positive">Positive</option>
                    <option value="pending">Pending</option>
                    <option value="contaminated">Contaminated</option>
                </select>
            </div>
            <div style="grid-column: 1 / -1;">
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Clinical Interpretation
                </label>
                <textarea rows="2" placeholder="Enter clinical interpretation" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--gray-200);">
            <button type="submit" style="flex: 1; padding: 12px; background: var(--warning-color); color: white; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
                <i class="fas fa-save"></i> Save Report
            </button>
            <button type="reset" style="padding: 12px 24px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-undo"></i> Reset
            </button>
        </div>
    </form>
</div>
<?php else: ?>
<!-- MICROBIOLOGY LIST -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">Microbiology Reports</h3>
            <p style="font-size: 13px; color: var(--gray-500);">No microbiology reports found. Create a report to get started.</p>
        </div>
        <button onclick="window.location.href='lab.php?module=lab&sub=microbiology&action=add'" style="padding: 10px 20px; background: var(--warning-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> New Report
        </button>
    </div>

    <!-- Empty State -->
    <div style="text-align: center; padding: 60px 20px;">
        <div style="font-size: 64px; color: var(--gray-300); margin-bottom: 16px;">
            <i class="fas fa-bacteria"></i>
        </div>
        <h3 style="font-size: 20px; font-weight: 600; color: var(--gray-600); margin-bottom: 8px;">No Microbiology Reports</h3>
        <p style="color: var(--gray-400); margin-bottom: 20px;">Create microbiology reports for culture and sensitivity testing.</p>
        <button onclick="window.location.href='lab.php?module=lab&sub=microbiology&action=add'" style="padding: 12px 24px; background: var(--warning-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> First Report
        </button>
    </div>
</div>
<?php endif; ?>

<!-- ============================================
BLOOD BANK
============================================ -->
<?php elseif ($subModule == 'blood-bank'): ?>

<?php if ($action == 'add'): ?>
<!-- BLOOD BANK FORM -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900); margin-bottom: 20px;">
        <i class="fas fa-hand-holding-heart" style="color: var(--danger-color);"></i> Blood Bank Record
    </h3>
    <form>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Donor / Patient <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Donor/Patient</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Blood Type <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="">Select Blood Type</option>
                    <option value="A+">A+</option>
                    <option value="A-">A-</option>
                    <option value="B+">B+</option>
                    <option value="B-">B-</option>
                    <option value="AB+">AB+</option>
                    <option value="AB-">AB-</option>
                    <option value="O+">O+</option>
                    <option value="O-">O-</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Rh Factor <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="positive">Positive (+)</option>
                    <option value="negative">Negative (-)</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Units <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="number" placeholder="Enter number of units" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Date <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="date" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Expiry Date <span style="color: var(--danger-color);">*</span>
                </label>
                <input type="date" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Status <span style="color: var(--danger-color);">*</span>
                </label>
                <select style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                    <option value="available">Available</option>
                    <option value="issued">Issued</option>
                    <option value="expired">Expired</option>
                    <option value="quarantined">Quarantined</option>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Storage Location
                </label>
                <input type="text" placeholder="e.g., Fridge A1" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
            </div>
            <div style="grid-column: 1 / -1;">
                <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                    Notes
                </label>
                <textarea rows="2" placeholder="Additional notes" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--gray-200);">
            <button type="submit" style="flex: 1; padding: 12px; background: var(--danger-color); color: white; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
                <i class="fas fa-save"></i> Save Record
            </button>
            <button type="reset" style="padding: 12px 24px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-undo"></i> Reset
            </button>
        </div>
    </form>
</div>
<?php else: ?>
<!-- BLOOD BANK LIST -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <!-- Blood Bank Stats -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 24px; font-weight: 700; color: var(--danger-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Total Units</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 24px; font-weight: 700; color: var(--success-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Available</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 24px; font-weight: 700; color: var(--warning-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">A+</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 24px; font-weight: 700; color: var(--warning-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">O- (Universal)</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 24px; font-weight: 700; color: var(--danger-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Expiring Soon</div>
        </div>
    </div>

    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">Blood Bank Inventory</h3>
            <p style="font-size: 13px; color: var(--gray-500);">No blood bank records found. Add a record to get started.</p>
        </div>
        <button onclick="window.location.href='lab.php?module=lab&sub=blood-bank&action=add'" style="padding: 10px 20px; background: var(--danger-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> Add Record
        </button>
    </div>

    <!-- Empty State -->
    <div style="text-align: center; padding: 60px 20px;">
        <div style="font-size: 64px; color: var(--gray-300); margin-bottom: 16px;">
            <i class="fas fa-hand-holding-heart"></i>
        </div>
        <h3 style="font-size: 20px; font-weight: 600; color: var(--gray-600); margin-bottom: 8px;">No Blood Bank Records</h3>
        <p style="color: var(--gray-400); margin-bottom: 20px;">Add blood units to start managing the blood bank inventory.</p>
        <button onclick="window.location.href='lab.php?module=lab&sub=blood-bank&action=add'" style="padding: 12px 24px; background: var(--danger-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> First Record
        </button>
    </div>

    <!-- Blood Bank Alert -->
    <div style="margin-top: 24px; padding: 16px; background: #fef3c7; border-radius: 8px; border-left: 4px solid var(--warning-color);">
        <div style="display: flex; align-items: center; gap: 12px;">
            <i class="fas fa-exclamation-triangle" style="color: var(--warning-color); font-size: 20px;"></i>
            <div>
                <div style="font-weight: 600; color: var(--gray-900);">Blood Bank Status</div>
                <div style="font-size: 13px; color: var(--gray-600);">No blood units expiring soon. All units are within valid date range.</div>
            </div>
            <button style="margin-left: auto; padding: 6px 16px; background: var(--warning-color); color: white; border: none; border-radius: 6px; cursor: pointer;">
                View Details
            </button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php elseif ($subModule == 'statistics'): ?>
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:16px;">
    <label style="font-size:12px;font-weight:600;color:var(--gray-600);">From<br><input type="date" id="st-from" onchange="stLoad()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;"></label>
    <label style="font-size:12px;font-weight:600;color:var(--gray-600);">To<br><input type="date" id="st-to" onchange="stLoad()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;"></label>
    <label style="font-size:12px;font-weight:600;color:var(--gray-600);">Month<br><input type="month" id="st-month" onchange="stMonth()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;"></label>
    <label style="font-size:12px;font-weight:600;color:var(--gray-600);">Report<br><select id="st-view" onchange="stLoad()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;background:white;"><option value="summary">Summary</option><option value="results">Detailed results</option></select></label>
    <label id="st-group-box" style="font-size:12px;font-weight:600;color:var(--gray-600);">Group by<br><select id="st-group" onchange="stLoad()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;background:white;"><option value="test">Test</option><option value="day">Day</option><option value="month">Month</option></select></label>
    <label style="font-size:12px;font-weight:600;color:var(--gray-600);">Test<br><select id="st-test" onchange="stDetail()?stLoad():stUsage()" style="padding:8px;border:1px solid var(--gray-200);border-radius:6px;background:white;max-width:260px;"><option value="">All tests</option></select></label>
    <button onclick="stExport()" style="padding:9px 16px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;"><i class="fas fa-file-excel"></i> Export Excel</button>
    <button id="st-print" onclick="stPrint()" style="display:none;padding:9px 16px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;"><i class="fas fa-print"></i> Print</button>
  </div>
  <div id="st-body" style="overflow-x:auto;"></div>
  <div id="st-usage" style="margin-top:16px;"></div>
</div>
<script>
let stRows = [];
const stIso = d => { const z = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return z.toISOString().substring(0,10); };
(function(){ const n = new Date(); document.getElementById('st-from').value = stIso(new Date(n.getFullYear(), n.getMonth(), 1)); document.getElementById('st-to').value = stIso(n); })();
// A month pick sets the date range to that whole month
function stMonth(){
  const m = document.getElementById('st-month').value; if(!m) return;
  const [y, mo] = m.split('-').map(Number);
  document.getElementById('st-from').value = m + '-01';
  document.getElementById('st-to').value = m + '-' + String(new Date(y, mo, 0).getDate()).padStart(2, '0');
  stLoad();
}
// Selected test: how many times used in the period + date/time of each use
async function stUsage(){
  const sel = document.getElementById('st-test'), box = document.getElementById('st-usage'), cur = sel.value;
  const q = new URLSearchParams({endpoint:'lab/lab', action:'test_usage', date_from:document.getElementById('st-from').value, date_to:document.getElementById('st-to').value, test:cur});
  try{
    const j = await (await fetch(labBasePath + '/api.php?' + q)).json();
    if(!j.success) throw new Error(j.message);
    sel.innerHTML = '<option value="">All tests</option>' + j.data.tests.map(t => `<option value="${labEsc(t)}"${t===cur?' selected':''}>${labEsc(t)}</option>`).join('');
    const rows = j.data.rows;
    box.innerHTML = !cur || stDetail() ? '' : `<div style="font-weight:600;margin-bottom:8px;">${labEsc(cur)}: used ${rows.length} time(s) in this period</div>`
      + (rows.length ? `<table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="background:var(--gray-50);"><th style="padding:8px 10px;text-align:left;">#</th><th style="padding:8px 10px;text-align:left;">Date</th><th style="padding:8px 10px;text-align:left;">Time</th><th style="padding:8px 10px;text-align:left;">Status</th></tr></thead><tbody>`
        + rows.map((r,i) => `<tr><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${i+1}</td><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${labEsc(r.ordered_at.substring(0,10))}</td><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${labEsc(r.ordered_at.substring(11,19))}</td><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${labEsc(r.status)}</td></tr>`).join('') + '</tbody></table>' : '');
  }catch(e){ box.innerHTML = '<div style="color:var(--danger-color);">Error: ' + labEsc(e.message) + '</div>'; }
}
// ---- Detailed results: each completed examination with all its parameters ----
let stRes = [], stPage = 1, stReq = 0;
const ST_PAGE = 25, stV = id => document.getElementById(id), stDetail = () => stV('st-view').value === 'results';
const stColor = f => ({Positive:'#dc2626',Abnormal:'#dc2626',Low:'#dc2626',High:'#dc2626',Negative:'#059669',Normal:'#059669'})[f] || 'inherit';
async function stLoadResults(req){
  const body = stV('st-body');
  stRes = [];
  body.innerHTML = '<div style="padding:30px;text-align:center;color:var(--gray-400);">Loading...</div>';
  try{
    const j = await (await fetch(labBasePath + '/api.php?' + new URLSearchParams({endpoint:'lab/lab', action:'results_report', date_from:stV('st-from').value, date_to:stV('st-to').value, test:stV('st-test').value}))).json();
    if(req !== stReq) return;   // dates or report changed meanwhile
    if(!j.success) throw new Error(j.message);
    stRes = j.data; stPage = 1; stShowResults();
  }catch(e){ if(req === stReq) body.innerHTML = '<div style="padding:20px;color:var(--danger-color);">Error: ' + labEsc(e.message) + '</div>'; }
}
function stResultsTable(list){
  const td = 'padding:7px 10px;border-bottom:1px solid #e5e7eb;vertical-align:top;';
  return `<table style="width:100%;border-collapse:collapse;font-size:12.5px;"><thead><tr style="background:#f9fafb;">${['Date','Patient','Test','Parameter','Result','Unit','Normal','Conclusion'].map(h=>`<th style="padding:8px 10px;text-align:left;border-bottom:1px solid #e5e7eb;font-size:12px;">${h}</th>`).join('')}</tr></thead>` + list.map(r=>{
    const rows = r.results.length ? r.results : [{name:'',value:'',unit:'',range:'',flag:''}], n = rows.length;
    return '<tbody>' + rows.map((x,i)=>'<tr>' + (i ? '' : `<td rowspan="${n}" style="${td}white-space:nowrap;">${labEsc((r.ordered_at||'').substring(0,16))}</td>
      <td rowspan="${n}" style="${td}"><b>${labEsc(r.patient_name)}</b><div style="font-size:11px;color:#6b7280;">${labEsc(r.patient_no||'')} · ${patAgeText(r.date_of_birth)||'—'} / ${labEsc(r.gender||'—')}</div></td>
      <td rowspan="${n}" style="${td}"><b>${labEsc(r.test)}</b><div style="font-size:11px;color:#6b7280;">Requested by ${labEsc(r.ordered_by_name||'—')}<br>Tested by ${labEsc(r.completed_by_name||'—')}</div></td>`)
      + (x.note ? `<td colspan="5" style="${td}"><b>Note:</b> ${labEsc(x.value)}</td>` : `<td style="${td}">${labEsc(x.name)}</td><td style="${td}font-weight:700;white-space:pre-wrap;">${labEsc(x.value||'—')}</td><td style="${td}">${labEsc(x.unit)}</td><td style="${td}">${labEsc(x.range)}</td><td style="${td}font-weight:700;color:${stColor(x.flag)};">${labEsc(x.flag)}</td>`) + '</tr>').join('') + '</tbody>';
  }).join('') + '</table>';
}
function stShowResults(){
  const pages = Math.max(1, Math.ceil(stRes.length / ST_PAGE)); stPage = Math.min(Math.max(1, stPage), pages);
  const btn = 'padding:6px 12px;border:1px solid var(--gray-200);background:white;border-radius:6px;cursor:pointer;font-size:12px;';
  stV('st-body').innerHTML = stRes.length ? `<div style="font-size:13px;color:var(--gray-600);margin-bottom:8px;">${stRes.length} examination(s) with results</div>` + stResultsTable(stRes.slice((stPage-1)*ST_PAGE, stPage*ST_PAGE))
    + (pages > 1 ? `<div style="display:flex;gap:10px;align-items:center;justify-content:flex-end;margin-top:12px;font-size:12px;"><button ${stPage===1?'disabled':''} onclick="stPage--;stShowResults()" style="${btn}">Previous</button>Page ${stPage} of ${pages}<button ${stPage===pages?'disabled':''} onclick="stPage++;stShowResults()" style="${btn}">Next</button></div>` : '')
    : '<div style="padding:30px;text-align:center;color:var(--gray-400);">No completed results in this period.</div>';
}
function stPrint(){
  if(!stRes.length) return alert('Nothing to print.');
  const w = window.open('', '_blank'); if(!w) return alert('The browser blocked the print window. Allow pop-ups for this site.');
  w.document.write(`<html><head><title>Laboratory results</title><style>body{font-family:Arial,sans-serif;margin:20px;}@page{size:A4 landscape;margin:10mm;}thead{display:table-header-group;}tr{break-inside:avoid;}</style></head><body><h2 style="margin:0 0 4px;font-size:18px;">Laboratory results${stV('st-test').value ? ': ' + labEsc(stV('st-test').value) : ''}</h2><p style="margin:0 0 12px;font-size:13px;">${labEsc(stV('st-from').value)} to ${labEsc(stV('st-to').value)} · ${stRes.length} examination(s)</p>${stResultsTable(stRes)}</body></html>`);
  w.document.close(); w.focus(); w.print();
}
// ---- Summary: patients by age on the day of the exam and sex ----
const ST_BANDS = [['a1','0-4 years'],['a2','5-15 years'],['a3','16+ years']], ST_PAT = ST_BANDS.flatMap(([b]) => [b+'m', b+'f']);
const stUnknown = () => stRows.some(r => r.patients.unknown);   // column shown only when a patient has no usable age or sex
const stCellOf = r => { const a = r.age_at_order == null ? -1 : +r.age_at_order, s = {male:'m',female:'f'}[r.gender]; return a < 0 || !s ? 'unknown' : (a <= 4 ? 'a1' : a <= 15 ? 'a2' : 'a3') + s; };

// Click on an exam: everything about it opens under its row, a second click closes it
async function stToggle(i){
  const row = stV('st-row-' + i), btn = stV('st-btn-' + i), open = stV('st-more-' + i);
  if(open){ open.remove(); btn.setAttribute('aria-expanded', 'false'); btn.firstElementChild.className = 'fas fa-chevron-right'; return; }
  btn.setAttribute('aria-expanded', 'true'); btn.firstElementChild.className = 'fas fa-chevron-down';
  const tr = document.createElement('tr'); tr.id = 'st-more-' + i;
  tr.innerHTML = '<td colspan="' + row.cells.length + '" style="padding:14px 16px;background:var(--gray-50);border-bottom:1px solid var(--gray-200);">Loading...</td>';
  row.after(tr);
  try{
    const j = await (await fetch(labBasePath + '/api.php?' + new URLSearchParams({endpoint:'lab/lab', action:'results_report', date_from:stV('st-from').value, date_to:stV('st-to').value, test:stRows[i].label}))).json();
    if(!tr.isConnected) return;   // closed, or the table was reloaded meanwhile
    if(!j.success) throw new Error(j.message);
    tr.cells[0].innerHTML = stMoreHtml(stRows[i], j.data, i);
  }catch(e){ if(tr.isConnected) tr.cells[0].innerHTML = '<span style="color:var(--danger-color);">Error: ' + labEsc(e.message) + '</span>'; }
}
function stMoreHtml(row, list, i){
  const td = 'padding:6px 10px;border-bottom:1px solid var(--gray-100);', c = td + 'text-align:center;', h = 'margin:0 0 6px;font-size:13px;font-weight:700;';
  const table = (heads, body) => '<table style="width:100%;border-collapse:collapse;font-size:12.5px;background:white;"><thead><tr>' + heads.map((t, n) => '<th style="' + td + 'font-size:12px;text-align:' + (n && !['Patient','Result','Answer and number of times'].includes(t) ? 'center' : 'left') + ';">' + t + '</th>').join('') + '</tr></thead><tbody>' + body + '</tbody></table>';
  // 1. Patients requested, and completed examinations by outcome, per age group and sex
  const outs = ['Positive','Negative','Not stated'].filter(o => o !== 'Not stated' || list.some(r => r.outcome === o));
  const posneg = list.some(r => r.outcome), cnt = {};
  list.forEach(r => { const k = stCellOf(r); cnt[k] = cnt[k] || {done:0}; cnt[k].done++; if(r.outcome) cnt[k][r.outcome] = (cnt[k][r.outcome] || 0) + 1; });
  const keys = ST_BANDS.flatMap(([b, t]) => [[b+'m', t, 'Male'], [b+'f', t, 'Female']]);
  if(row.patients.unknown || cnt.unknown) keys.push(['unknown', 'Age or sex not recorded', '']);
  const line = (a, b, vals, st) => '<tr style="' + (st||'') + '"><td style="' + td + '">' + a + '</td><td style="' + c + '">' + b + '</td>' + vals.map(v => '<td style="' + c + '">' + v + '</td>').join('') + '</tr>';
  const vals = k => [row.patients[k] || 0, (cnt[k]||{}).done || 0, ...(posneg ? outs.map(o => (cnt[k]||{})[o] || 0) : [])];
  const tot = keys.map(([k]) => vals(k)).reduce((a, v) => a.map((x, n) => x + v[n]));
  const ages = table(['Age', 'Sex', 'Patients', 'Completed exams', ...(posneg ? outs : [])], keys.map(([k, t, s]) => line(t, s, vals(k))).join('') + line('Total', '', tot, 'font-weight:700;'));
  // 2. What was found: each parameter with how often each answer was given (measured values as Low / Normal / High)
  const par = new Map();
  list.forEach(r => r.results.forEach(x => {
    if(x.note || !x.value) return;
    const v = ['Low','Normal','High'].includes(x.flag) && x.type !== 'text' && !isNaN(String(x.value).replace(',', '.')) ? x.flag : x.value, k = v.toLowerCase().replace(/\s+/g, ' ');
    if(!par.has(x.name)) par.set(x.name, new Map());
    const m = par.get(x.name); if(!m.has(k)) m.set(k, {v, n:0, flag:x.flag}); m.get(k).n++;
  }));
  const found = [...par].map(([name, m]) => {
    const all = [...m.values()].sort((a, b) => b.n - a.n), more = all.slice(12).reduce((a, x) => a + x.n, 0);
    return '<tr><td style="' + td + 'vertical-align:top;font-weight:600;">' + labEsc(name) + '</td><td style="' + td + '">' + all.slice(0, 12).map(x => '<div style="display:flex;justify-content:space-between;gap:16px;"><span style="color:' + stColor(x.flag) + ';overflow-wrap:anywhere;">' + labEsc(x.v) + '</span><b>' + x.n + '</b></div>').join('') + (more ? '<div style="display:flex;justify-content:space-between;"><span>Other answers</span><b>' + more + '</b></div>' : '') + '</td></tr>';
  }).join('');
  // 3. The latest examinations one by one
  const last = list.slice(0, 20);
  const exams = last.map(r => '<tr><td style="' + td + 'white-space:nowrap;">' + labEsc((r.ordered_at||'').substring(0,16)) + '</td><td style="' + td + '"><b>' + labEsc(r.patient_name||'—') + '</b> <span style="color:var(--gray-500);">' + labEsc(r.patient_no||'') + '</span></td><td style="' + c + '">' + (r.age_at_order == null ? '—' : r.age_at_order < 1 ? 'under 1' : labEsc(r.age_at_order)) + '</td><td style="' + c + '">' + labEsc(r.gender||'—') + '</td><td style="' + td + 'overflow-wrap:anywhere;">'
    + r.results.filter(x => x.value).map(x => (x.note ? 'Note' : labEsc(x.name)) + ': <b style="color:' + stColor(x.flag) + ';">' + labEsc(x.value) + '</b> ' + labEsc(x.unit)).join('<br>') + '</td><td style="' + c + 'font-weight:700;color:' + stColor(r.outcome) + ';">' + labEsc(r.outcome||'—') + '</td></tr>').join('');
  return '<div style="display:flex;flex-wrap:wrap;gap:18px;"><div style="flex:1 1 380px;min-width:0;"><h4 style="' + h + '">Patients by age and sex</h4>' + ages + '</div>'
    + '<div style="flex:1 1 320px;min-width:0;"><h4 style="' + h + '">What was found</h4>' + (found ? table(['Parameter', 'Answer and number of times'], found) : '<div style="color:var(--gray-500);">No completed result in this period.</div>') + '</div></div>'
    + (list.length ? '<h4 style="' + h + 'margin-top:16px;">' + (list.length > last.length ? 'Latest ' + last.length + ' of ' + list.length + ' completed examinations' : 'Completed examinations (' + list.length + ')') + '</h4>'
      + table(['Date', 'Patient', 'Age (years)', 'Sex', 'Result', 'Conclusion'], exams)
      + '<button type="button" onclick="stAllResults(' + i + ')" style="margin-top:10px;padding:7px 14px;border:1px solid var(--gray-300);background:white;border-radius:6px;cursor:pointer;font-size:12.5px;font-weight:600;">Open all results of this exam</button>' : '');
}
// The "Detailed results" report of one exam, where it can be printed and exported
function stAllResults(i){
  const t = stRows[i].label, sel = stV('st-test');
  if(![...sel.options].some(o => o.value === t)) sel.add(new Option(t, t));
  sel.value = t; stV('st-view').value = 'results'; stLoad();
}
async function stLoad(){
  const req = ++stReq;
  stV('st-group-box').style.display = stDetail() ? 'none' : ''; stV('st-print').style.display = stDetail() ? '' : 'none';
  stUsage();
  if(stDetail()) return stLoadResults(req);
  const q =new URLSearchParams({endpoint:'lab/lab', action:'statistics', date_from:document.getElementById('st-from').value, date_to:document.getElementById('st-to').value, group:document.getElementById('st-group').value});
  const body = document.getElementById('st-body');
  try{
    const j = await (await fetch(labBasePath + '/api.php?' + q)).json();
    if(req !== stReq) return;
    if(!j.success) throw new Error(j.message);
    stRows = j.data || [];
    const byTest = stV('st-group').value === 'test';
    const cols = ['total','completed','in_progress','pending','cancelled'];
    const sum = k => stRows.reduce((a, r) => a + (+r[k] || 0), 0), pats = stUnknown() ? [...ST_PAT, 'unknown'] : ST_PAT;
    const num = 'padding:7px 10px;text-align:center;border-bottom:1px solid var(--gray-100);';
    const th = 'padding:8px 10px;text-align:center;border-bottom:1px solid var(--gray-200);font-size:12px;';
    const first = {test:'Test',day:'Date',month:'Month'}[document.getElementById('st-group').value];
    body.innerHTML = stRows.length ? `<div style="font-size:12.5px;color:var(--gray-600);margin-bottom:8px;">${byTest ? 'Click an exam to see more about it. ' : ''}Age groups count patients (M = male, F = female), by age on the day of the exam, without cancelled exams. A patient counts once per row, so the Total row can count one patient several times.</div><table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="background:var(--gray-50);"><th rowspan="2" style="${th}text-align:left;">${first}</th>${['Total','Completed','In Progress','Pending','Cancelled'].map(t => `<th rowspan="2" style="${th}">${t}</th>`).join('')}${ST_BANDS.map(b => `<th colspan="2" style="${th}white-space:nowrap;border-left:1px solid var(--gray-200);">${b[1]}</th>`).join('')}${stUnknown() ? `<th rowspan="2" style="${th}">Age or sex not recorded</th>` : ''}${byTest ? `<th rowspan="2" style="${th}text-align:left;">Results</th>` : ''}</tr><tr style="background:var(--gray-50);">${ST_BANDS.map(() => `<th style="${th}border-left:1px solid var(--gray-200);">M</th><th style="${th}">F</th>`).join('')}</tr></thead><tbody>`
      + stRows.map((r, i) => (byTest ? `<tr id="st-row-${i}" onclick="stToggle(${i})" style="cursor:pointer;"><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);"><button type="button" id="st-btn-${i}" aria-expanded="false" style="background:none;border:none;padding:0;font:inherit;color:var(--primary-color);font-weight:600;text-align:left;cursor:pointer;"><i class="fas fa-chevron-right" style="font-size:10px;width:14px;"></i>${labEsc(r.label)}</button></td>` : `<tr><td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${labEsc(r.label)}</td>`) + cols.map(k => `<td style="${num}">${r[k]}</td>`).join('') + pats.map(k => `<td style="${num}">${r.patients[k]}</td>`).join('') + (byTest ? `<td style="padding:7px 10px;border-bottom:1px solid var(--gray-100);">${labEsc(r.outcome||'')}</td>` : '') + '</tr>').join('')
      + `<tr style="font-weight:700;background:var(--gray-50);"><td style="padding:8px 10px;">Total</td>` + cols.map(k => `<td style="padding:8px 10px;text-align:center;">${sum(k)}</td>`).join('') + pats.map(k => `<td style="padding:8px 10px;text-align:center;">${stRows.reduce((a, r) => a + r.patients[k], 0)}</td>`).join('') + (byTest ? '<td></td>' : '') + '</tr></tbody></table>'
      : '<div style="padding:30px;text-align:center;color:var(--gray-400);">No lab tests in this period.</div>';
  }catch(e){ body.innerHTML = '<div style="padding:20px;color:var(--danger-color);">Error: ' + labEsc(e.message) + '</div>'; }
}
function stExport(){
  if(stDetail()) return labDownloadExcel('Lab_Results_' + stV('st-from').value + '_to_' + stV('st-to').value, 'Results',
    ['Date', 'Patient', 'Patient No.', 'Age', 'Gender', 'Visit No.', 'Test', 'Parameter', 'Result', 'Unit', 'Normal', 'Conclusion', 'Requested by', 'Tested by'],
    stRes.flatMap(r => r.results.map(x => [(r.ordered_at||'').substring(0,16), r.patient_name, r.patient_no, patAgeText(r.date_of_birth), r.gender, r.visit_no, r.test, x.name, x.value, x.unit, x.range, x.flag, r.ordered_by_name, r.completed_by_name])));
  const byTest = stV('st-group').value === 'test';
  const first = {test:'Test',day:'Date',month:'Month'}[document.getElementById('st-group').value];
  labDownloadExcel('Lab_Statistics_' + document.getElementById('st-from').value + '_to_' + document.getElementById('st-to').value, 'Statistics',
    [first, 'Total', 'Completed', 'In Progress', 'Pending', 'Cancelled', ...ST_BANDS.flatMap(b => [b[1] + ' male', b[1] + ' female']), ...(stUnknown() ? ['Age or sex not recorded'] : []), ...(byTest ? ['Results'] : [])],
    stRows.map(r => [r.label, +r.total, +r.completed, +r.in_progress, +r.pending, +r.cancelled, ...ST_PAT.map(k => r.patients[k]), ...(stUnknown() ? [r.patients.unknown] : []), ...(byTest ? [r.outcome||''] : [])]));
}
stLoad();
</script>

<?php elseif ($subModule == 'test-settings'): ?>
<!-- ============================================
     LABORATORY TEST SETTINGS
============================================ -->
<div style="display:grid;grid-template-columns:280px 1fr;gap:20px;align-items:flex-start;">

  <!-- Left: Speciality List -->
  <div style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;">
    <div style="padding:14px 16px;border-bottom:1px solid var(--gray-200);font-size:14px;font-weight:600;color:var(--gray-800);">
      <i class="fas fa-folder" style="color:var(--primary-color);"></i> Test Categories
    </div>
    <div id="lts-specialities" style="max-height:600px;overflow-y:auto;">
      <div style="padding:20px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></div>
    </div>
  </div>

  <!-- Right: Tests list / Parameters -->
  <div>
    <!-- Tests in selected speciality -->
    <div id="lts-tests-panel" style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:14px 16px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
        <h3 style="font-size:14px;font-weight:600;color:var(--gray-800);" id="lts-tests-title"><i class="fas fa-flask" style="color:var(--primary-color);"></i> Select a category</h3>
        <input type="text" id="lts-test-search" placeholder="Search tests..." oninput="ltsFilterTests()" style="padding:6px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;width:180px;display:none;">
      </div>
      <div id="lts-tests-list" style="max-height:300px;overflow-y:auto;padding:8px;">
        <div style="padding:30px;text-align:center;color:var(--gray-400);font-size:13px;">Select a category from the left to see tests</div>
      </div>
    </div>

    <!-- Parameters for selected test -->
    <div id="lts-params-panel" style="display:none;background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;margin-top:16px;">
      <div style="padding:14px 16px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
        <h3 style="font-size:14px;font-weight:600;color:var(--gray-800);" id="lts-params-title"><i class="fas fa-sliders-h" style="color:#7c3aed;"></i> Parameters</h3>
        <button onclick="ltsOpenParamModal()" style="padding:6px 14px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;font-weight:500;"><i class="fas fa-plus"></i> Add Parameter</button>
      </div>
      <div id="lts-params-list" style="padding:12px;">
        <div style="text-align:center;color:var(--gray-400);padding:20px;font-size:13px;">No parameters configured</div>
      </div>
    </div>
  </div>
</div>

<!-- Parameter Add/Edit Modal -->
<div id="lts-param-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:9999;align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:450px;max-width:90vw;padding:24px;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
      <h3 style="font-size:16px;font-weight:600;" id="lts-modal-title"><i class="fas fa-sliders-h" style="color:#7c3aed;margin-right:8px;"></i>Add Parameter</h3>
      <button onclick="ltsCloseParamModal()" style="border:none;background:none;font-size:20px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <input type="hidden" id="lts-param-edit-id" value="">
    <div style="margin-bottom:14px;">
      <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Parameter Name <span style="color:var(--danger-color);">*</span></label>
      <input type="text" id="lts-param-name" placeholder="e.g. Hemoglobin, WBC, RBC, Glucose..." style="width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;">
    </div>
    <div style="margin-bottom:14px;">
      <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Result Input Type</label>
      <select id="lts-param-type" onchange="ltsOnTypeChange()" style="width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;background:white;">
        <option value="numeric">Numeric (unit &amp; normal range)</option>
        <option value="numeric_text">Number or Words (e.g. CRP: 12 or Positive)</option>
        <option value="pos_neg">Positive / Negative</option>
        <option value="select">Dropdown (single choice)</option>
        <option value="multi_select">Dropdown (multiple choice)</option>
        <option value="text">Free text / observation</option>
      </select>
    </div>
    <div id="lts-section-numeric">
    <div style="margin-bottom:14px;">
      <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Unit</label>
      <input type="text" id="lts-param-unit" placeholder="e.g. g/dL, cells/μL, mmol/L, %" style="width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;">
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px;">
      <div>
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Normal Range MIN</label>
        <input type="number" step="any" id="lts-param-min" placeholder="e.g. 12.0" style="width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;">
      </div>
      <div>
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Normal Range MAX</label>
        <input type="number" step="any" id="lts-param-max" placeholder="e.g. 17.5" style="width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;">
      </div>
    </div>
    </div>
    <div id="lts-section-select" style="display:none;background:#f5f3ff;border:1px solid #ddd6fe;border-radius:8px;padding:14px;margin-bottom:16px;">
      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px;">
        <button type="button" onclick="ltsApplyPreset('blood_groups')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Blood Groups</button>
        <button type="button" onclick="ltsApplyPreset('reactive_non')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Non-Reactive / Reactive</button>
        <button type="button" onclick="ltsApplyPreset('dipstick_grades')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Dipstick (Neg, Trace, 1+...)</button>
        <button type="button" onclick="ltsApplyPreset('clarity')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Clarity</button>
        <button type="button" onclick="ltsApplyPreset('color')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Color</button>
        <button type="button" onclick="ltsApplyPreset('quantity')" style="padding:4px 8px;background:white;border:1px solid #c4b5fd;border-radius:4px;font-size:11px;cursor:pointer;color:#5b21b6;">Quantity (Few, Mod, Many...)</button>
      </div>
      <label style="display:block;font-size:12px;font-weight:600;color:#5b21b6;margin-bottom:4px;">Options (comma-separated) *</label>
      <textarea id="lts-param-options" rows="3" placeholder="e.g. A+, A-, B+, B-, AB+, AB-, O+, O-" style="width:100%;padding:8px 12px;border:1px solid #c4b5fd;border-radius:6px;font-size:13px;margin-bottom:8px;"></textarea>
      <label style="display:block;font-size:12px;font-weight:600;color:#5b21b6;margin-bottom:4px;">Normal value (optional)</label>
      <input type="text" id="lts-param-select-normal" placeholder="e.g. Negative" style="width:100%;padding:8px 12px;border:1px solid #c4b5fd;border-radius:6px;font-size:13px;">
    </div>
    <div style="display:flex;gap:10px;">
      <button onclick="ltsSaveParamFromModal()" style="flex:1;padding:11px;background:var(--primary-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px;">
        <i class="fas fa-save"></i> Save Parameter
      </button>
      <button onclick="ltsCloseParamModal()" style="padding:11px 20px;background:var(--gray-100);color:var(--gray-700);border:none;border-radius:8px;font-weight:500;cursor:pointer;font-size:14px;">Cancel</button>
    </div>
  </div>
</div>

<!-- Lab Order Audit Log Modal -->
<div id="lab-audit-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:9999;align-items:center;justify-content:center;padding:16px;">
  <div style="background:white;border-radius:12px;padding:24px;width:100%;max-width:750px;max-height:85vh;overflow-y:auto;position:relative;">
    <button onclick="document.getElementById('lab-audit-modal').style.display='none'" style="position:absolute;top:16px;right:16px;background:none;border:none;font-size:20px;cursor:pointer;color:var(--gray-400);">&times;</button>
    <h3 style="font-size:16px;font-weight:600;margin-bottom:14px;color:var(--gray-900);display:flex;align-items:center;gap:8px;">
      <i class="fas fa-history" style="color:var(--primary-color);"></i>
      <span>Lab Order Audit Logs: <span id="lab-audit-title" style="color:var(--primary-color);"></span></span>
    </h3>
    <div id="lab-audit-modal-body" style="font-size:13px;">
      <div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading audit trail...</div>
    </div>
  </div>
</div>

<script>
async function labShowAuditModal(orderId, orderTitle){
  document.getElementById('lab-audit-title').textContent = orderTitle || ('#'+orderId);
  const body = document.getElementById('lab-audit-modal-body');
  body.innerHTML = '<div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading audit trail...</div>';
  document.getElementById('lab-audit-modal').style.display = 'flex';
  try {
    const r = await fetch(labBasePath + '/api.php?endpoint=edit-requests&action=audit_log&entity_type=lab_result&entity_id=' + orderId);
    const j = await r.json();
    if(!j.success || !j.data || !j.data.length){
      body.innerHTML = '<div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-info-circle" style="font-size:24px;display:block;margin-bottom:8px;"></i>No audit log entries recorded for this test yet.</div>';
      return;
    }
    body.innerHTML = `<div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
      <table style="width:100%;border-collapse:collapse;font-size:12px;">
        <thead>
          <tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
            <th style="padding:8px 12px;text-align:left;">Date / Time</th>
            <th style="padding:8px 12px;text-align:left;">Action / Reason</th>
            <th style="padding:8px 12px;text-align:left;">Details</th>
            <th style="padding:8px 12px;text-align:left;">Recorded / Edited By</th>
          </tr>
        </thead>
        <tbody>
          ${j.data.map(log => `
            <tr style="border-bottom:1px solid var(--gray-100);">
              <td style="padding:8px 12px;white-space:nowrap;color:var(--gray-600);font-size:11px;">${log.edited_at || '—'}</td>
              <td style="padding:8px 12px;font-weight:500;">${esc(log.reason || 'Lab Result Entry')}</td>
              <td style="padding:8px 12px;font-family:monospace;font-size:11px;color:#166534;white-space:pre-wrap;">${esc(log.changed_fields || '—')}</td>
              <td style="padding:8px 12px;font-weight:600;color:var(--primary-color);">${esc(log.edited_by_name || 'Staff')}</td>
            </tr>
          `).join('')}
        </tbody>
      </table>
    </div>`;
  } catch(e){
    body.innerHTML = '<div style="text-align:center;padding:20px;color:#dc2626;">Failed to load audit trail: ' + esc(e.message) + '</div>';
  }
}

const ltsAPI=labBasePath+'/api.php?endpoint=service-catalog';
const ltsParamAPI=labBasePath+'/api.php?endpoint=patients/billing&action=lab_params';
let ltsAllTests=[], ltsCurrentSpeciality='', ltsCurrentServiceId=null;

// Load specialities from service catalog (lab-related)
async function ltsLoadSpecialities(){
  try{
    const r=await fetch(labBasePath+'/api.php?endpoint=patients/billing&action=services&category=lab');
    const j=await r.json();
    if(!j.success) return;
    ltsAllTests=j.data||[];
    // Group by category (speciality)
    const groups={};
    ltsAllTests.forEach(t=>{const cat=t.category||'Other';if(!groups[cat])groups[cat]=[];groups[cat].push(t);});
    const container=document.getElementById('lts-specialities');
    container.innerHTML=Object.keys(groups).sort().map(cat=>`
      <div onclick="ltsSelectSpeciality('${cat.replace(/'/g,"\\'")}')" style="padding:10px 16px;cursor:pointer;border-bottom:1px solid var(--gray-100);font-size:13px;display:flex;justify-content:space-between;align-items:center;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''">
        <span>${cat}</span>
        <span style="background:var(--gray-100);padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;color:var(--gray-600);">${groups[cat].length}</span>
      </div>
    `).join('');
  }catch(e){document.getElementById('lts-specialities').innerHTML='<div style="padding:20px;color:#dc2626;">Error loading</div>';}
}

function ltsSelectSpeciality(cat){
  ltsCurrentSpeciality=cat;
  document.getElementById('lts-tests-title').innerHTML='<i class="fas fa-flask" style="color:var(--primary-color);"></i> '+cat;
  document.getElementById('lts-test-search').style.display='inline-block';
  document.getElementById('lts-test-search').value='';
  document.getElementById('lts-params-panel').style.display='none';
  ltsRenderTests(cat);
}

function ltsRenderTests(cat){
  const tests=ltsAllTests.filter(t=>(t.category||'')==cat);
  const container=document.getElementById('lts-tests-list');
  if(!tests.length){container.innerHTML='<div style="padding:20px;text-align:center;color:var(--gray-400);">No tests in this category</div>';return;}
  container.innerHTML=tests.map(t=>`
    <div onclick="ltsSelectTest(${t.id},'${(t.name||'').replace(/'/g,"\\'")}')" style="padding:8px 12px;cursor:pointer;border-radius:6px;margin-bottom:4px;font-size:13px;border:1px solid var(--gray-100);" onmouseover="this.style.background='#eff6ff';this.style.borderColor='var(--primary-color)'" onmouseout="this.style.background='';this.style.borderColor='var(--gray-100)'">
      <div style="font-weight:500;color:var(--gray-900);">${t.name||'—'}</div>
      <div style="font-size:11px;color:var(--gray-500);">${t.code||''} <span class="px">| ${parseFloat(t.unit_price||0).toLocaleString()} RWF</span></div>
    </div>
  `).join('');
}

function ltsFilterTests(){
  const q=document.getElementById('lts-test-search').value.toLowerCase();
  const tests=ltsAllTests.filter(t=>(t.category||'')==ltsCurrentSpeciality && (t.name||'').toLowerCase().includes(q));
  const container=document.getElementById('lts-tests-list');
  container.innerHTML=tests.map(t=>`
    <div onclick="ltsSelectTest(${t.id},'${(t.name||'').replace(/'/g,"\\'")}')" style="padding:8px 12px;cursor:pointer;border-radius:6px;margin-bottom:4px;font-size:13px;border:1px solid var(--gray-100);" onmouseover="this.style.background='#eff6ff';this.style.borderColor='var(--primary-color)'" onmouseout="this.style.background='';this.style.borderColor='var(--gray-100)'">
      <div style="font-weight:500;color:var(--gray-900);">${t.name||'—'}</div>
      <div style="font-size:11px;color:var(--gray-500);">${t.code||''}</div>
    </div>
  `).join('');
}

async function ltsSelectTest(serviceId, testName){
  ltsCurrentServiceId=serviceId;
  document.getElementById('lts-params-panel').style.display='block';
  document.getElementById('lts-params-title').innerHTML='<i class="fas fa-sliders-h" style="color:#7c3aed;"></i> '+testName+' — Parameters';
  await ltsLoadParams(serviceId);
}

async function ltsLoadParams(serviceId){
  const container=document.getElementById('lts-params-list');
  container.innerHTML='<div style="text-align:center;padding:15px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></div>';
  try{
    const r=await fetch(ltsParamAPI+'&service_id='+serviceId);
    const j=await r.json();
    if(!j.success){container.innerHTML='<div style="padding:15px;color:#dc2626;">Error: '+j.message+'</div>';return;}
    const params=j.data||[];
    window._ltsParams=params;
    if(!params.length){
      container.innerHTML='<div style="text-align:center;color:var(--gray-400);padding:20px;font-size:13px;"><i class="fas fa-info-circle"></i> No parameters configured. Click "Add Parameter" to create one.</div>';
      return;
    }
    container.innerHTML=`<table style="width:100%;border-collapse:collapse;font-size:13px;">
      <thead><tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
        <th style="padding:8px 10px;text-align:left;">Test Name</th>
        <th style="padding:8px 10px;text-align:left;">Type</th>
        <th style="padding:8px 10px;text-align:left;">Unit</th>
        <th style="padding:8px 10px;text-align:center;">Normal Min</th>
        <th style="padding:8px 10px;text-align:center;">Normal Max</th>
        <th style="padding:8px 10px;text-align:center;">Actions</th>
      </tr></thead><tbody>
      ${params.map(p=>`<tr style="border-bottom:1px solid var(--gray-100);">
        <td style="padding:8px 10px;font-weight:500;">${p.test_name}</td>
        <td style="padding:8px 10px;color:var(--gray-500);font-size:12px;">${({numeric:'Numeric',numeric_text:'Number or Words',pos_neg:'Pos/Neg',select:'Dropdown',multi_select:'Multi-select',text:'Text'})[p.param_type]||'Numeric'}</td>
        <td style="padding:8px 10px;color:var(--gray-600);">${p.unit||'—'}</td>
        <td style="padding:8px 10px;text-align:center;">${p.normal_min!=null?p.normal_min:'—'}</td>
        <td style="padding:8px 10px;text-align:center;">${p.normal_max!=null?p.normal_max:'—'}</td>
        <td style="padding:8px 10px;text-align:center;">
          <button onclick="ltsEditParam(${p.id})" style="background:none;border:none;color:var(--warning-color);cursor:pointer;font-size:14px;padding:2px 4px;"><i class="fas fa-edit"></i></button>
          <button onclick="ltsDeleteParam(${p.id})" style="background:none;border:none;color:var(--danger-color);cursor:pointer;font-size:14px;padding:2px 4px;"><i class="fas fa-trash"></i></button>
        </td>
      </tr>`).join('')}
      </tbody></table>`;
  }catch(e){container.innerHTML='<div style="padding:15px;color:#dc2626;">Error</div>';}
}

function ltsOpenParamModal(editId){
  if(!ltsCurrentServiceId){alert('Select a test first');return;}
  document.getElementById('lts-param-edit-id').value='';
  document.getElementById('lts-param-name').value='';
  document.getElementById('lts-param-unit').value='';
  document.getElementById('lts-param-min').value='';
  document.getElementById('lts-param-max').value='';
  document.getElementById('lts-param-type').value='numeric';
  document.getElementById('lts-param-options').value='';
  document.getElementById('lts-param-select-normal').value='';
  ltsOnTypeChange();
  document.getElementById('lts-modal-title').innerHTML='<i class="fas fa-sliders-h" style="color:#7c3aed;margin-right:8px;"></i>Add Parameter';
  document.getElementById('lts-param-modal').style.display='flex';
}

function ltsEditParam(id){
  const param = window._ltsParams ? window._ltsParams.find(p=>p.id===id) : null;
  if(!param){alert('Parameter not found');return;}
  document.getElementById('lts-param-edit-id').value=id;
  document.getElementById('lts-param-name').value=param.test_name||'';
  document.getElementById('lts-param-unit').value=param.unit||'';
  document.getElementById('lts-param-min').value=param.normal_min!=null?param.normal_min:'';
  document.getElementById('lts-param-max').value=param.normal_max!=null?param.normal_max:'';
  document.getElementById('lts-param-type').value=param.param_type||'numeric';
  document.getElementById('lts-param-options').value=param.options||'';
  document.getElementById('lts-param-select-normal').value=param.normal_value||'';
  ltsOnTypeChange();
  document.getElementById('lts-modal-title').innerHTML='<i class="fas fa-edit" style="color:#d97706;margin-right:8px;"></i>Edit Parameter';
  document.getElementById('lts-param-modal').style.display='flex';
}

function ltsOnTypeChange(){
  const type = document.getElementById('lts-param-type').value;
  document.getElementById('lts-section-numeric').style.display = (type === 'numeric' || type === 'numeric_text') ? 'block' : 'none';
  document.getElementById('lts-section-select').style.display = (type === 'select' || type === 'multi_select') ? 'block' : 'none';
}

function ltsApplyPreset(key){
  const presets = {
    blood_groups: { options: 'A+, A-, B+, B-, AB+, AB-, O+, O-', normal: '' },
    reactive_non: { options: 'Non-Reactive, Reactive, Indeterminate', normal: 'Non-Reactive' },
    dipstick_grades: { options: 'Negative, Trace, 1+, 2+, 3+, 4+', normal: 'Negative' },
    clarity: { options: 'Clear, Slightly Turbid, Turbid, Cloudy', normal: 'Clear' },
    color: { options: 'Straw, Light Yellow, Dark Yellow, Amber, Red, Brown', normal: 'Light Yellow' },
    quantity: { options: 'Absent, Rare, Few, Moderate, Many, Abundant', normal: 'Absent' }
  };
  if(!presets[key]) return;
  document.getElementById('lts-param-options').value = presets[key].options;
  if(presets[key].normal) document.getElementById('lts-param-select-normal').value = presets[key].normal;
}

function ltsCloseParamModal(){
  document.getElementById('lts-param-modal').style.display='none';
}

async function ltsSaveParamFromModal(){
  const name=document.getElementById('lts-param-name').value.trim();
  if(!name){alert('Please enter parameter name');return;}
  const editId=document.getElementById('lts-param-edit-id').value;
  const paramType=document.getElementById('lts-param-type').value;
  const isNum=paramType==='numeric'||paramType==='numeric_text', isSel=paramType==='select'||paramType==='multi_select';
  const options=paramType==='pos_neg'?'Negative,Positive':(isSel?document.getElementById('lts-param-options').value.trim():'');
  if(isSel&&!options){alert('Please enter dropdown options separated by commas');return;}
  const data={
    service_id:ltsCurrentServiceId,
    test_name:name,
    param_type:paramType,
    unit:isNum?document.getElementById('lts-param-unit').value.trim():'',
    normal_min:isNum?(document.getElementById('lts-param-min').value||null):null,
    normal_max:isNum?(document.getElementById('lts-param-max').value||null):null,
    options:options,
    normal_value:paramType==='pos_neg'?'Negative':(isSel?document.getElementById('lts-param-select-normal').value.trim():'')
  };
  if(editId) data.id=parseInt(editId);
  try{
    const r=await fetch(ltsParamAPI,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)});
    const j=await r.json();
    if(j.success){ltsCloseParamModal();ltsLoadParams(ltsCurrentServiceId);}
    else alert('Failed: '+j.message);
  }catch(e){alert('Error: '+e.message);}
}


async function ltsDeleteParam(id){
  if(!confirm('Delete this parameter?')) return;
  try{
    const r=await fetch(ltsParamAPI,{method:'DELETE',headers:{'Content-Type':'application/json'},body:JSON.stringify({id})});
    const j=await r.json();
    if(j.success) ltsLoadParams(ltsCurrentServiceId);
    else alert('Failed: '+j.message);
  }catch(e){alert('Error: '+e.message);}
}

ltsLoadSpecialities();
</script>

<?php endif; ?>

<!-- Notification System Script -->
<script>
(function(){
const notifAPI = labBasePath+'/api.php?endpoint=notifications';
let notifDropdownOpen = false;
let notifLastUnread = 0;
let notifSoundPlayed = false;
let notifReminderInterval = null;

// --- Sound Mute Toggle (persisted in localStorage) ---
function notifIsMuted(){ return localStorage.getItem('medlink_notif_muted') === '1'; }
function notifUpdateMuteBtn(){
  const btn = document.getElementById('notif-mute-btn');
  if(!btn) return;
  const muted = notifIsMuted();
  btn.classList.toggle('muted', muted);
  btn.querySelector('i').className = muted ? 'fas fa-volume-mute' : 'fas fa-volume-up';
  btn.title = muted ? 'Unmute notification sounds' : 'Mute notification sounds';
}
window.notifToggleMute = function(){
  const muted = notifIsMuted();
  localStorage.setItem('medlink_notif_muted', muted ? '0' : '1');
  notifUpdateMuteBtn();
  if(!muted) notifStopReminder();
};
document.addEventListener('DOMContentLoaded', notifUpdateMuteBtn);

const notifAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
// browsers keep sound blocked until a click/key: unlock on the first one and replay a waiting alert
['click','keydown','touchstart'].forEach(e=>document.addEventListener(e,()=>notifAudioCtx.resume().then(()=>{ if(notifLastUnread>0) notifPlayReminderShort(); }),{once:true}));

function notifPlayTone(duration, frequency, type='sine', volume=0.4){
  if(notifIsMuted()) return;
  if(notifAudioCtx.state === 'suspended') notifAudioCtx.resume();
  const osc = notifAudioCtx.createOscillator();
  const gain = notifAudioCtx.createGain();
  osc.type = type;
  osc.frequency.value = frequency;
  gain.gain.value = volume;
  osc.connect(gain);
  gain.connect(notifAudioCtx.destination);
  osc.start();
  gain.gain.setValueAtTime(volume, notifAudioCtx.currentTime + duration - 0.1);
  gain.gain.linearRampToValueAtTime(0, notifAudioCtx.currentTime + duration);
  osc.stop(notifAudioCtx.currentTime + duration);
}

function notifPlayAlertLong(){
  const notes = [880, 1100, 880, 1100, 880, 1100, 880, 1100, 880, 1100];
  notes.forEach((freq, i) => { setTimeout(() => notifPlayTone(0.3, freq, 'sine', 0.35), i * 500); });
}

function notifPlayReminderShort(){
  notifPlayTone(0.15, 900, 'sine', 0.3);
  setTimeout(() => notifPlayTone(0.15, 1100, 'sine', 0.3), 200);
}

function notifStartReminder(){
  notifStopReminder();
  notifReminderInterval = setInterval(() => {
    if(notifLastUnread > 0) notifPlayReminderShort();
    else notifStopReminder();
  }, 60000);
}

function notifStopReminder(){
  if(notifReminderInterval){ clearInterval(notifReminderInterval); notifReminderInterval = null; }
}

window.notifToggleDropdown = function(){
  const dd = document.getElementById('notif-dropdown');
  notifDropdownOpen = !notifDropdownOpen;
  dd.classList.toggle('show', notifDropdownOpen);
  if(notifDropdownOpen) notifLoadList();
};

document.addEventListener('click', function(e){
  const wrap = document.getElementById('notif-bell-wrap');
  if(wrap && !wrap.contains(e.target)){
    document.getElementById('notif-dropdown').classList.remove('show');
    notifDropdownOpen = false;
  }
});

function notifTimeAgo(dateStr){
  const now = new Date();
  const d = new Date(dateStr);
  const diff = Math.floor((now - d) / 1000);
  if(diff < 60) return 'Just now';
  if(diff < 3600) return Math.floor(diff/60) + 'm ago';
  if(diff < 86400) return Math.floor(diff/3600) + 'h ago';
  return Math.floor(diff/86400) + 'd ago';
}

async function notifLoadList(){
  try{
    const r = await fetch(notifAPI + '&target_role=lab&limit=30');
    const j = await r.json();
    if(!j.success) return;
    const notifs = j.data.notifications || [];
    const unread = j.data.unread_count || 0;
    const badge = document.getElementById('notif-count');
    if(unread > 0){ badge.textContent = unread > 99 ? '99+' : unread; badge.style.display = 'flex'; }
    else { badge.style.display = 'none'; }
    notifLastUnread = unread;
    const container = document.getElementById('notif-list');
    if(!notifs.length){
      container.innerHTML = '<div class="notif-empty"><i class="fas fa-check-circle" style="font-size:24px;display:block;margin-bottom:8px;color:var(--gray-300);"></i>No notifications</div>';
      return;
    }
    container.innerHTML = notifs.map(n => {
      const isUnread = !n.is_read;
      const icon = n.type === 'lab_request' ? 'fa-vial' : 'fa-flask';
      return `<div class="notif-item ${isUnread ? 'unread' : ''}" id="notif-item-${n.id}">
        <div class="notif-title"><i class="fas ${icon}" style="color:#2563eb;margin-right:6px;"></i>${n.title || 'Notification'}</div>
        <div class="notif-msg">${n.message || ''}</div>
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span class="notif-time">${notifTimeAgo(n.created_at)}</span>
          ${isUnread ? `<button class="notif-mark-btn" onclick="event.stopPropagation();notifMarkRead(${n.id})"><i class="fas fa-check"></i> Mark as read</button>` : '<span style="font-size:10px;color:#059669;"><i class="fas fa-check-double"></i> Read</span>'}
        </div>
        ${n.patient_name ? `<div style="font-size:11px;color:var(--gray-500);margin-top:4px;"><i class="fas fa-user"></i> ${n.patient_name} ${n.visit_no ? '('+n.visit_no+')' : ''}</div>` : ''}
      </div>`;
    }).join('');
  }catch(e){}
}

window.notifMarkRead = async function(id){
  try{
    await fetch(notifAPI, { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'mark_read', id:id}) });
    const item = document.getElementById('notif-item-' + id);
    if(item) item.classList.remove('unread');
    notifLoadList();
  }catch(e){}
};

window.notifMarkAllRead = async function(){
  try{
    await fetch(notifAPI, { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'mark_all_read', target_role:'lab'}) });
    notifLastUnread = 0; notifSoundPlayed = false; notifStopReminder();
    notifLoadList();
  }catch(e){}
};

async function notifToastNew(){
  try{
    const j = await (await fetch(notifAPI + '&target_role=lab&is_read=0&type=lab_request&limit=5')).json();
    ((j.data && j.data.notifications) || []).forEach(n => mlToast({key:'labreq'+n.id, title:n.title || 'New lab request', msg:(n.message || '') + (n.patient_name ? ' — ' + n.patient_name : ''), icon:'fa-vial'}));
  }catch(e){}
}

async function notifPoll(){
  try{
    const r = await fetch(notifAPI + '&target_role=lab&is_read=0&limit=1');
    const j = await r.json();
    if(j.success){
      const unread = j.data.unread_count || 0;
      const badge = document.getElementById('notif-count');
      if(unread > 0){
        badge.textContent = unread > 99 ? '99+' : unread;
        badge.style.display = 'flex';
        if(unread > notifLastUnread || (!notifSoundPlayed && unread > 0)){
          notifPlayAlertLong();
          notifToastNew();
          notifSoundPlayed = true;
          notifStartReminder();
        }
      } else {
        badge.style.display = 'none';
        notifSoundPlayed = false;
        notifStopReminder();
      }
      notifLastUnread = unread;
    }
  }catch(e){}
}

notifPoll();
setInterval(notifPoll, 15000);
})();
</script>
<script src="vendor/js/xlsx.full.min.js"></script>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
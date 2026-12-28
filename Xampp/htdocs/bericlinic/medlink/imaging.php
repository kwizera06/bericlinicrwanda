<?php
// Imaging worklist: ultrasound / X-ray orders from the consultation. "Write report" opens the same report modal as the consultation.
// Lab technicians do lab tests only: imaging requests are closed to them (page, sidebar and API).
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/page_guard.php';
if (pg_is_lab_only($pdo, (int)($_SESSION['user_id'] ?? 0))) {
    http_response_code(403);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>403 Forbidden</title></head>'
       . '<body style="font-family:system-ui,Segoe UI,sans-serif;padding:40px;max-width:640px;margin:auto">'
       . '<h1 style="font-size:24px">403 — Access denied</h1>'
       . '<p>Imaging requests are not open to laboratory technicians.</p>'
       . '<p><a href="lab.php?module=lab&amp;sub=test-requests">Back to Test Orders</a></p></body></html>';
    exit;
}
require_once __DIR__ . '/includes/header.php';
?>
<style>
.im-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:18px}
.im-stat{background:#fff;border:1px solid var(--gray-200);border-radius:12px;padding:16px;text-align:center;box-shadow:var(--shadow)}
.im-stat b{display:block;font-size:30px;line-height:1.2}
.im-stat span{font-size:13px;color:var(--gray-500)}
.im-filter{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;background:#fff;border:1px solid var(--gray-200);border-radius:12px;padding:14px;margin-bottom:18px}
.im-filter label{display:block;font-size:11px;font-weight:600;color:var(--gray-500);text-transform:uppercase;margin-bottom:4px}
.im-filter input,.im-filter select{padding:8px 10px;border:1px solid var(--gray-300);border-radius:8px;font-size:13px;background:#fff}
.im-btn{padding:9px 16px;border:0;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;color:#fff;background:var(--primary-color)}
.im-btn.green{background:#16a34a}
.im-tbl{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--gray-200);border-radius:12px;overflow:hidden;font-size:13px}
.im-tbl th{background:var(--gray-50);text-align:left;padding:10px 12px;font-size:11px;text-transform:uppercase;color:var(--gray-500)}
.im-tbl td{padding:10px 12px;border-top:1px solid var(--gray-100);vertical-align:top}
.im-pill{padding:3px 10px;border-radius:12px;font-size:11px;font-weight:600}
.im-wait{background:#fff7ed;color:#9a3412}.im-done{background:#dcfce7;color:#166534}
.im-th{width:44px;height:44px;padding:0;margin:2px 4px 2px 0;border:1px solid var(--gray-300);border-radius:6px;background:#fff;cursor:pointer;overflow:hidden;display:inline-flex;align-items:center;justify-content:center;color:#dc2626;font-size:18px}
.im-th img{width:100%;height:100%;object-fit:cover}
#im-view{display:none;position:fixed;inset:0;z-index:100000;background:rgba(15,23,42,.8);align-items:center;justify-content:center;flex-direction:column;gap:10px;padding:20px}
#im-view .im-box{background:#fff;border-radius:12px;padding:14px;max-width:92vw;position:relative}
#im-view img{max-width:84vw;max-height:76vh;display:block;margin:0 auto}
#im-view .im-nav{position:absolute;top:50%;transform:translateY(-50%);width:38px;height:38px;border:0;border-radius:50%;background:var(--primary-color);color:#fff;font-size:16px;cursor:pointer}
.im-sub{font-size:11px;color:var(--gray-500)}
@media(max-width:700px){.im-stats{grid-template-columns:1fr}}
</style>

<div style="margin-bottom:20px">
  <h2 style="font-size:24px;font-weight:600;color:var(--gray-900)">Imaging</h2>
  <p style="color:var(--gray-500);font-size:14px;margin-top:4px">Ultrasound and X-ray requests from the consultation. Write the report here; the doctor sees it in the consultation straight away.</p>
</div>

<div class="im-stats">
  <div class="im-stat"><b id="im-n-wait" style="color:#d97706">0</b><span>Waiting for report</span></div>
  <div class="im-stat"><b id="im-n-done" style="color:#16a34a">0</b><span>Reported</span></div>
  <div class="im-stat"><b id="im-n-all" style="color:var(--primary-color)">0</b><span>In this list</span></div>
</div>

<div class="im-filter">
  <div><label>Status</label><select id="im-status"><option value="waiting">Waiting for report</option><option value="reported">Reported</option><option value="all">All</option></select></div>
  <div><label>From</label><input type="date" id="im-from"></div>
  <div><label>To</label><input type="date" id="im-to"></div>
  <div style="flex:1;min-width:180px"><label>Search</label><input id="im-q" placeholder="Patient, number or exam" style="width:100%"></div>
  <button class="im-btn" onclick="imLoad()"><i class="fas fa-search"></i> Filter</button>
  <button class="im-btn green" onclick="imExcel()"><i class="fas fa-file-excel"></i> Excel</button>
</div>

<div style="overflow-x:auto">
<table class="im-tbl">
  <thead><tr><th>Ordered</th><th>Patient</th><th>Exam</th><th>Ordered by</th><th>Picture</th><th>Status</th><th></th></tr></thead>
  <tbody id="im-body"><tr><td colspan="7" style="text-align:center;color:var(--gray-400);padding:24px">Loading...</td></tr></tbody>
</table>
</div>

<div id="im-view" onclick="if(event.target===this)imClose()">
  <div class="im-box">
    <div style="display:flex;justify-content:space-between;gap:12px;margin-bottom:8px;font-size:13px;font-weight:600"><span id="im-view-name"></span><span><span id="im-view-count" style="color:var(--gray-500);font-weight:500"></span> <button type="button" onclick="imClose()" style="border:0;background:none;font-size:20px;cursor:pointer">&times;</button></span></div>
    <div id="im-view-body" style="min-width:260px;text-align:center"></div>
    <button class="im-nav" id="im-prev" style="left:-14px" onclick="imStep(-1)"><i class="fas fa-chevron-left"></i></button>
    <button class="im-nav" id="im-next" style="right:-14px" onclick="imStep(1)"><i class="fas fa-chevron-right"></i></button>
  </div>
</div>

<?php require_once __DIR__ . '/includes/components/imaging_report_modal.php'; ?>

<script src="vendor/js/xlsx.full.min.js"></script>
<script>
const _imBase = (typeof window.appBasePath !== 'undefined' && window.appBasePath !== null) ? window.appBasePath : (location.pathname.substring(0, location.pathname.lastIndexOf('/')) || '');
const consultAPI = location.origin + _imBase + '/api.php?endpoint=consultation/consult';
let _imRows = [];
const imEsc = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');

async function imLoad() {
  const p = new URLSearchParams({action: 'imaging_worklist', status: 'all', from: imv('im-from'), to: imv('im-to'), q: imv('im-q')});
  const body = document.getElementById('im-body');
  try {
    const j = await (await fetch(consultAPI + '&' + p)).json();
    _imRows = j.success ? j.data : [];
    window._currentImagingResults = _imRows;   // the modal finds the order here
  } catch (e) { _imRows = []; }
  const done = r => r.is_reported == 1;
  const nDone = _imRows.filter(done).length;
  document.getElementById('im-n-done').textContent = nDone;
  document.getElementById('im-n-wait').textContent = _imRows.length - nDone;
  const st = imv('im-status');
  const list = _imRows.filter(r => st === 'all' || (st === 'reported') === done(r));
  document.getElementById('im-n-all').textContent = list.length;
  body.innerHTML = list.length ? list.map(r => {
    const i = _imRows.indexOf(r), d = done(r);
    return `<tr>
      <td>${imEsc(String(r.ordered_at || '').substring(0, 16))}</td>
      <td><b>${imEsc((r.first_name || '') + ' ' + (r.last_name || ''))}</b><div class="im-sub">${imEsc(r.patient_no)} · ${imEsc(r.visit_no)}</div></td>
      <td>${imEsc(r.imaging_name)}<div class="im-sub">${imEsc(r.details)}</div></td>
      <td>${imEsc(r.ordered_by_name)}</td>
      <td>${imThumbs(i)}</td>
      <td><span class="im-pill ${d ? 'im-done' : 'im-wait'}">${d ? 'Reported' : 'Waiting'}</span></td>
      <td><button class="im-btn" onclick="imOpen(${i})"><i class="fas fa-file-medical"></i> ${d ? 'Edit report' : 'Write report'}</button>${window.RM ? RM.btns('imaging', r.id, 'imLoad') : ''}</td>
    </tr>`;
  }).join('') : '<tr><td colspan="7" style="text-align:center;color:var(--gray-400);padding:24px">No imaging requests.</td></tr>';
}
// Pictures uploaded with the report (result JSON -> attachments); only paths the upload handler stored
function imAtts(r) {
  let a = []; try { a = (JSON.parse(r.result) || {}).attachments || []; } catch (e) {}
  return a.filter(x => /^uploads\/imaging\/[\w.\-]+$/.test(x.path || ''));
}
const imIsImg = a => String(a.type || '').toLowerCase().indexOf('image/') === 0 || /\.(jpg|jpeg|png|webp|gif|bmp)$/i.test(a.name || '');
function imThumbs(i) {
  const a = imAtts(_imRows[i]);
  return a.length ? a.map((x, k) => `<button type="button" class="im-th" title="${imEsc(x.name)}" onclick="imView(${i},${k})">${imIsImg(x) ? `<img src="${imEsc(x.path)}" alt="">` : '<i class="fas fa-file-pdf"></i>'}</button>`).join('') : '';
}
let _imV = {a: [], k: 0};
function imView(i, k) { _imV = {a: imAtts(_imRows[i]), k}; document.getElementById('im-view').style.display = 'flex'; imShow(); }
function imStep(d) { _imV.k = (_imV.k + d + _imV.a.length) % _imV.a.length; imShow(); }
function imShow() {
  const a = _imV.a[_imV.k], n = _imV.a.length;
  document.getElementById('im-view-name').textContent = a.name || '';
  document.getElementById('im-view-count').textContent = (_imV.k + 1) + ' / ' + n;
  document.getElementById('im-view-body').innerHTML = imIsImg(a) ? `<img src="${imEsc(a.path)}" alt="">` : `<p style="padding:30px"><i class="fas fa-file" style="font-size:40px;color:#64748b"></i></p><a href="${imEsc(a.path)}" target="_blank" download class="im-btn" style="text-decoration:none;display:inline-block">Open / download file</a>`;
  document.getElementById('im-prev').style.display = document.getElementById('im-next').style.display = n > 1 ? '' : 'none';
}
function imClose() { document.getElementById('im-view').style.display = 'none'; }
document.addEventListener('keydown', e => {
  if (document.getElementById('im-view').style.display !== 'flex') return;
  if (e.key === 'Escape') imClose(); else if (e.key === 'ArrowLeft' && _imV.a.length > 1) imStep(-1); else if (e.key === 'ArrowRight' && _imV.a.length > 1) imStep(1);
});
function imv(id) { return document.getElementById(id).value; }

// The modal reads the patient / visit from these globals (the consultation page sets them itself)
function imOpen(i) {
  const r = _imRows[i];
  window._currentPatient = {id: r.patient_id, first_name: r.first_name, last_name: r.last_name, patient_no: r.patient_no, date_of_birth: r.date_of_birth, gender: r.gender, phone: r.phone};
  window._currentVisit = {id: r.visit_id, doctor_name: r.doctor_name, department_name: r.department_name};
  cOpenImagingResultModalFromList(r.id);
}
// the modal's own save already calls this afterwards: refresh the worklist instead of the consultation panel
window.loadImagingResults = imLoad;

function imExcel() {
  const rows = _imRows.map(r => ({Ordered: r.ordered_at, Patient: (r.first_name || '') + ' ' + (r.last_name || ''), 'Patient No': r.patient_no, Visit: r.visit_no, Exam: r.imaging_name, 'Ordered by': r.ordered_by_name, Status: r.is_reported == 1 ? 'Reported' : 'Waiting'}));
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(rows), 'Imaging');
  XLSX.writeFile(wb, 'imaging-worklist.xlsx');
}
document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('im-status').onchange = imLoad;
  document.getElementById('im-q').addEventListener('keydown', e => { if (e.key === 'Enter') imLoad(); });
  imLoad();
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

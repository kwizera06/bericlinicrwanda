<?php
// request-management.php: every employee files HR requests (leave, permission, other) and sees the status;
// HR approves or rejects them from the Approval Queue tab.
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/ui_prompt.php';
require_once __DIR__ . '/includes/leave_workflow.php';
$rqMe = lw_me($pdo);
$rqTab = $_GET['tab'] ?? 'new';
if (!in_array($rqTab, ['new', 'mine', 'queue'], true) || ($rqTab === 'queue' && !$rqMe['is_hr'])) $rqTab = 'new';
?>
<style>
.rq-page{max-width:1200px;color:var(--gray-800,#1e293b)}
.rq-page h2{font-size:24px;margin:0 0 4px}.rq-sub{color:#64748b;font-size:13px;margin:0 0 18px}
.rq-tabs{display:flex;gap:4px;border-bottom:1px solid var(--gray-200);margin-bottom:18px}
.rq-tabs button{background:none;border:0;border-bottom:2px solid transparent;padding:10px 14px;font-weight:600;font-size:13px;color:#64748b;cursor:pointer;transition:color .15s ease-out,border-color .15s ease-out}
.rq-tabs button.on{color:var(--primary-color);border-color:var(--primary-color)}
.rq-badge{display:inline-block;min-width:18px;padding:1px 6px;margin-left:6px;border-radius:10px;background:#ef4444;color:#fff;font-size:11px;text-align:center}
.rq-card{background:#fff;border:1px solid var(--gray-200);border-radius:10px;padding:20px;box-shadow:var(--shadow-sm)}
.rq-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.rq-grid .full{grid-column:1/-1}
.rq-label{display:block;font-size:12px;font-weight:600;color:#64748b;margin-bottom:5px}
.rq-in{width:100%;box-sizing:border-box;border:1px solid #cbd5e1;border-radius:6px;padding:9px 10px;font-size:14px;background:#fff}
.rq-btn{border:0;border-radius:7px;padding:9px 16px;font-weight:600;font-size:13px;cursor:pointer;background:var(--primary-color);color:#fff;transition:transform .15s ease-out,opacity .15s ease-out}
.rq-btn:active{transform:scale(.97)}.rq-btn:disabled{opacity:.5;cursor:default}
.rq-btn.ok{background:#16a34a}.rq-btn.no{background:#dc2626}.rq-btn.ghost{background:#fff;color:#475569;border:1px solid #cbd5e1}.rq-btn.sm{padding:5px 10px;font-size:12px}
.rq-table{width:100%;border-collapse:collapse;font-size:13px}.rq-table th{background:#f8fafc;color:#64748b;font-size:11px;text-transform:uppercase;text-align:left;padding:9px 10px}
.rq-table td{padding:11px 10px;border-top:1px solid #eef2f6;vertical-align:top}
.rq-pill{padding:3px 9px;border-radius:12px;font-size:11px;font-weight:700}
.rq-kind{font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase}
.rq-note{font-size:12px;color:#64748b;margin-top:3px}.rq-empty{text-align:center;color:#94a3b8;padding:34px}
.rq-hint{font-size:12px;color:#64748b;margin-top:5px}
.rq-filter{display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap}
@media(max-width:700px){.rq-grid{grid-template-columns:1fr}.rq-table{display:block;overflow-x:auto}}
@media(prefers-reduced-motion:reduce){.rq-btn,.rq-tabs button{transition:none}.rq-btn:active{transform:none}}
</style>
<div class="rq-page">
  <h2>Request Management</h2>
  <p class="rq-sub">Ask HR for leave, permission or anything else. Track the status here.</p>
  <div class="rq-tabs">
    <button id="rq-tab-new" onclick="rqTab('new')">New Request</button>
    <button id="rq-tab-mine" onclick="rqTab('mine')">My Requests</button>
    <?php if ($rqMe['is_hr']): ?><button id="rq-tab-queue" onclick="rqTab('queue')">Approval Queue<span id="rq-count" class="rq-badge" style="display:none"></span></button><?php endif; ?>
  </div>

  <section id="rq-new" class="rq-card" style="display:none">
    <div class="rq-grid">
      <div class="full"><label class="rq-label">What do you need?</label><select id="rq-type" class="rq-in" onchange="rqType()"></select></div>
      <div id="rq-f-leave" class="full rq-grid" style="display:none;padding:0">
        <div class="full"><label class="rq-label">Leave type</label><select id="rq-lt" class="rq-in" onchange="rqBal()"></select><div id="rq-bal" class="rq-hint"></div></div>
        <div><label class="rq-label">From</label><input id="rq-start" type="date" class="rq-in"></div>
        <div><label class="rq-label">To</label><input id="rq-end" type="date" class="rq-in"></div>
      </div>
      <div id="rq-f-perm" class="full rq-grid" style="display:none;padding:0">
        <div class="full"><label class="rq-label">Date</label><input id="rq-pdate" type="date" class="rq-in"></div>
        <div><label class="rq-label">From</label><input id="rq-pfrom" type="time" class="rq-in"></div>
        <div><label class="rq-label">To</label><input id="rq-pto" type="time" class="rq-in"></div>
      </div>
      <div class="full"><label class="rq-label">Reason</label><textarea id="rq-reason" class="rq-in" rows="3" placeholder="Explain why you are asking"></textarea></div>
      <div id="rq-f-proof" class="full" style="display:none"><label class="rq-label">Supporting document (optional)</label><input id="rq-proof" type="file" class="rq-in"></div>
    </div>
    <div style="margin-top:16px;display:flex;gap:10px;align-items:center"><button id="rq-submit" class="rq-btn" onclick="rqSubmit()">Send to HR</button><span id="rq-msg" class="rq-hint"></span></div>
  </section>

  <section id="rq-mine" class="rq-card" style="display:none"><div style="overflow:auto"><table class="rq-table"><thead><tr><th>Request</th><th>Reason</th><th>Status</th><th>HR comment</th><th>Sent</th><th></th></tr></thead><tbody id="rq-mine-body"></tbody></table></div></section>

  <?php if ($rqMe['is_hr']): ?>
  <section id="rq-queue" class="rq-card" style="display:none">
    <div class="rq-filter">
      <select id="rq-qstatus" class="rq-in" style="width:auto" onchange="rqLoadQueue()"><option value="pending">Waiting for me</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="all">All</option></select>
      <input id="rq-qsearch" class="rq-in" style="max-width:300px" placeholder="Search employee or request" oninput="rqRenderQueue()">
    </div>
    <div style="overflow:auto"><table class="rq-table"><thead><tr><th>Employee</th><th>Request</th><th>Reason</th><th>Status</th><th>Sent</th><th></th></tr></thead><tbody id="rq-queue-body"></tbody></table></div>
  </section>
  <?php endif; ?>
</div>

<script>
const RQ_IS_HR = <?php echo json_encode((bool)$rqMe['is_hr']); ?>;
const RQ_START = <?php echo json_encode($rqTab); ?>;
const _rqBase = (typeof window.appBasePath !== 'undefined' && window.appBasePath !== null) ? window.appBasePath : (window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/')) || '');
const rqApi = e => _rqBase + '/api.php?endpoint=' + e;
const OTHER_TYPES = {salary_letter:'Salary / employment letter', shift_change:'Shift change', equipment:'Equipment', training:'Training', general:'General request'};
const RQ_ST = {pending:['Waiting for HR','#b45309','#fef3c7'], approved:['Approved','#047857','#d1fae5'], rejected:['Rejected','#b91c1c','#fee2e2'], cancelled:['Cancelled','#4b5563','#f3f4f6']};
let rqQueue = [], rqLeaveTypes = [];

const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
const pill = s => { const x = RQ_ST[s] || [s,'#555','#eee']; return `<span class="rq-pill" style="background:${x[2]};color:${x[1]}">${x[0]}</span>`; };
const when = d => d ? new Date(d.replace(' ','T')).toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}) : '';
async function rqJson(url, opt) { const r = await fetch(url, opt); const j = await r.json().catch(() => ({success:false, message:'Server error'})); return j; }
const rqPut = (kind, id, action, notes) => rqJson(rqApi('hr/my-requests') + `&kind=${kind}&id=${id}`, {method:'PUT', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action, notes})});

function rqTab(t) {
  ['new','mine','queue'].forEach(x => {
    const p = document.getElementById('rq-' + x); if (!p) return;
    p.style.display = x === t ? 'block' : 'none';
    document.getElementById('rq-tab-' + x).classList.toggle('on', x === t);
  });
  if (t === 'mine') rqLoadMine();
  if (t === 'queue') rqLoadQueue();
}

// ---- New request ----
async function rqInit() {
  const j = await rqJson(rqApi('hr/leave') + '&type=types');
  rqLeaveTypes = (j.data || []).filter(t => +t.is_active);
  document.getElementById('rq-lt').innerHTML = rqLeaveTypes.map(t => `<option value="${t.id}">${esc(t.name)}</option>`).join('');
  document.getElementById('rq-type').innerHTML = '<option value="leave">Leave</option><option value="permission">Permission (hours off)</option>'
    + Object.entries(OTHER_TYPES).map(([k,v]) => `<option value="${k}">${v}</option>`).join('');
  rqType();
  if (RQ_IS_HR) rqCount();
  rqTab(RQ_START);
}
function rqType() {
  const t = document.getElementById('rq-type').value;
  document.getElementById('rq-f-leave').style.display = t === 'leave' ? 'grid' : 'none';
  document.getElementById('rq-f-perm').style.display = t === 'permission' ? 'grid' : 'none';
  document.getElementById('rq-f-proof').style.display = (t === 'leave' || t === 'permission') ? 'block' : 'none';
  if (t === 'leave') rqBal();
}
async function rqBal() {
  const el = document.getElementById('rq-bal'), id = document.getElementById('rq-lt').value;
  el.textContent = '';
  const j = await rqJson(rqApi('hr/leave') + '&type=balance');
  const b = (j.data || []).find(x => x.id == id);
  if (b) el.textContent = b.remaining === null ? 'No day limit' : `${b.remaining - b.pending} of ${b.days_allowed} day(s) left this year`;
}
async function rqSubmit() {
  const t = document.getElementById('rq-type').value, reason = document.getElementById('rq-reason').value.trim();
  const msg = document.getElementById('rq-msg'), btn = document.getElementById('rq-submit');
  const fail = m => { msg.style.color = '#b91c1c'; msg.textContent = m; };
  if (!reason) return fail('Give a reason for your request.');
  let url, opt;
  if (t === 'leave' || t === 'permission') {
    const fd = new FormData();
    fd.append('reason', reason);
    if (t === 'leave') {
      fd.append('leave_type_id', document.getElementById('rq-lt').value);
      fd.append('start_date', document.getElementById('rq-start').value);
      fd.append('end_date', document.getElementById('rq-end').value);
    } else {
      fd.append('request_date', document.getElementById('rq-pdate').value);
      fd.append('start_time', document.getElementById('rq-pfrom').value);
      fd.append('end_time', document.getElementById('rq-pto').value);
    }
    const f = document.getElementById('rq-proof').files[0]; if (f) fd.append('proof_document', f);
    url = rqApi(t === 'leave' ? 'hr/leave' : 'hr/permissions'); opt = {method:'POST', body:fd};
  } else {
    url = rqApi('hr/my-requests'); opt = {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({type:t, reason})};
  }
  btn.disabled = true; msg.style.color = '#64748b'; msg.textContent = 'Sending…';
  const j = await rqJson(url, opt);
  btn.disabled = false;
  if (!j.success) return fail(j.message || 'Could not send the request.');
  ['rq-reason','rq-start','rq-end','rq-pdate','rq-pfrom','rq-pto','rq-proof'].forEach(i => document.getElementById(i).value = '');
  msg.textContent = '';
  rqTab('mine');
}

// ---- My requests ----
async function rqLoadMine() {
  const body = document.getElementById('rq-mine-body');
  const j = await rqJson(rqApi('hr/my-requests') + '&view=mine');
  if (!j.success) { body.innerHTML = `<tr><td colspan="6" class="rq-empty">${esc(j.message)}</td></tr>`; return; }
  const rows = j.data.requests;
  body.innerHTML = rows.length ? rows.map(r => `<tr>
    <td><span class="rq-kind">${r.kind === 'other' ? 'Request' : r.kind}</span><div><b>${esc(r.title)}</b></div>${r.detail ? `<div class="rq-note">${esc(r.detail)}</div>` : ''}</td>
    <td>${esc(r.reason)}</td><td>${pill(r.status)}</td><td>${esc(r.hr_notes || '—')}</td><td>${when(r.created_at)}</td>
    <td>${r.status === 'pending' ? `<button class="rq-btn ghost sm" onclick="rqCancel('${r.kind}',${r.id})">Cancel</button>` : ''}</td></tr>`).join('')
    : '<tr><td colspan="6" class="rq-empty">You have not sent any request yet.</td></tr>';
}
async function rqCancel(kind, id) {
  if (!confirm('Cancel this request?')) return;
  const j = await rqPut(kind, id, 'cancel', '');
  if (!j.success) alert(j.message);
  rqLoadMine();
}

// ---- HR approval queue ----
async function rqCount() {
  const j = await rqJson(rqApi('hr/my-requests') + '&view=queue&status=pending');
  const n = j.data ? j.data.requests.length : 0, el = document.getElementById('rq-count');
  el.textContent = n; el.style.display = n ? 'inline-block' : 'none';
}
async function rqLoadQueue() {
  const j = await rqJson(rqApi('hr/my-requests') + '&view=queue&status=' + document.getElementById('rq-qstatus').value);
  rqQueue = j.success ? j.data.requests : [];
  if (!j.success) document.getElementById('rq-queue-body').innerHTML = `<tr><td colspan="6" class="rq-empty">${esc(j.message)}</td></tr>`;
  else { rqRenderQueue(); rqCount(); }
}
function rqRenderQueue() {
  const q = document.getElementById('rq-qsearch').value.toLowerCase();
  const rows = rqQueue.filter(r => !q || JSON.stringify(r).toLowerCase().includes(q));
  document.getElementById('rq-queue-body').innerHTML = rows.length ? rows.map(r => `<tr>
    <td><b>${esc(r.employee_name)}</b><div class="rq-note">${esc(r.employee_no || '')}${r.dept_name ? ' · ' + esc(r.dept_name) : ''}</div></td>
    <td><span class="rq-kind">${r.kind === 'other' ? 'Request' : r.kind}</span><div><b>${esc(r.title)}</b></div>${r.detail ? `<div class="rq-note">${esc(r.detail)}</div>` : ''}</td>
    <td>${esc(r.reason)}</td>
    <td>${pill(r.status)}${r.hr_notes ? `<div class="rq-note">${esc(r.hr_notes)}</div>` : ''}</td><td>${when(r.created_at)}</td>
    <td style="white-space:nowrap">${r.status === 'pending' ? `<button class="rq-btn ok sm" onclick="rqDecide('${r.kind}',${r.id},'approve')">Approve</button> <button class="rq-btn no sm" onclick="rqDecide('${r.kind}',${r.id},'reject')">Reject</button>` : ''}</td></tr>`).join('')
    : '<tr><td colspan="6" class="rq-empty">Nothing here.</td></tr>';
}
async function rqDecide(kind, id, action) {
  let notes = '';
  if (action === 'reject') {
    notes = await uiPrompt('The employee will see this reason.', '', {title:'Reject request', required:true, requiredMessage:'Reason required.', placeholder:'Reason (required)', okLabel:'Reject'});
    if (notes === null) return;
  } else if (!confirm('Approve this request?')) return;
  const j = await rqPut(kind, id, action, notes);
  if (!j.success) alert(j.message);
  rqLoadQueue();
}
rqInit();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

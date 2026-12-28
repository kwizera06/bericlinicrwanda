// assets/js/digital-archive.js — Digital Archive screens: Documents, Correspondence, Reports.
// Globals from digital-archive.php: DA_SUB, DA_API. Hosts: #da-actions, #da-cards, #da-root, #da-modal-host (drawer / big modal), #da-dialog-host (small dialogs), #da-toasts.
// Styles: assets/css/digital-archive.css (everything scoped under .da).
const Q = s => document.querySelector(s);   // not `$`: the app loads jQuery
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
const fmtD = s => { s = String(s || '').slice(0, 10); const [y, m, d] = s.split('-'); return d ? `${d} ${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m - 1]} ${y}` : ''; };
const fmtDT = s => s ? fmtD(s) + (String(s).length > 10 ? ', ' + String(s).slice(11, 16) : '') : '';
const today = () => { const d = new Date(); return new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const lbl = s => String(s || '').replace(/_/g, ' ').replace(/^./, c => c.toUpperCase());
const bytes = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';

const CONF = {public: 'Public', internal: 'Internal', confidential: 'Confidential', highly_confidential: 'Highly confidential'};
const CONF_TONE = {public: 'green', internal: 'blue', confidential: 'amber', highly_confidential: 'red'};
const PRIO_TONE = {important: 'blue', urgent: 'amber', critical: 'red'};
const STATUS_TONE = {registered: 'blue', forwarded: 'violet', under_review: 'amber', action_required: 'red', responded: 'teal', closed: 'slate', draft: 'slate', approved: 'blue', dispatched: 'green'};
const TYPES = {financial: 'Financial', letter: 'Letter', invoice: 'Invoice', contract: 'Contract', policy: 'Policy', report: 'Report', minutes: 'Minutes', procurement: 'Procurement',
  hr_record: 'HR record', clinical_protocol: 'Clinical protocol', insurance: 'Insurance', license: 'License', memo: 'Memo', other: 'Other'};
const STEPS_IN = ['registered', 'forwarded', 'under_review', 'action_required', 'responded', 'closed'];
const STEPS_OUT = ['draft', 'under_review', 'approved', 'dispatched', 'closed'];
const DIR = {internal: ['Internal', 'building', 'green'], incoming: ['External incoming', 'inbox', 'violet'], outgoing: ['Internal outgoing', 'paper-plane', 'teal']};
const FILE_ICON = {pdf: ['file-pdf', 'red'], doc: ['file-word', 'blue'], docx: ['file-word', 'blue'], xls: ['file-excel', 'green'], xlsx: ['file-excel', 'green'], csv: ['file-csv', 'green'],
  ppt: ['file-powerpoint', 'amber'], pptx: ['file-powerpoint', 'amber'], jpg: ['file-image', 'violet'], png: ['file-image', 'violet'], gif: ['file-image', 'violet'], txt: ['file-lines', 'slate']};

let LK = {departments: [], organizations: [], users: [], cases: [], me: {}};
let S = {tab: 'all', flt: '', page: 1, q: '', archived: 0, view: 'incoming', stats: {}};
let DT = 'overview';   // active tab inside the document drawer

// ---------- api / feedback ----------
async function daApi(action, params = {}, body = null) {
  const qs = Object.entries(params).filter(([, v]) => v !== '' && v != null).map(([k, v]) => '&' + k + '=' + encodeURIComponent(v)).join('');
  const opt = {credentials: 'same-origin'};
  if (body instanceof FormData) Object.assign(opt, {method: 'POST', body});
  else if (body) Object.assign(opt, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)});
  const r = await fetch(DA_API + '&action=' + action + qs, opt);
  const j = await r.json().catch(() => ({success: false, message: 'Server error'}));
  if (!j.success) throw new Error(j.message || 'Request failed');
  return j;
}
function toast(m, bad) {
  const t = document.createElement('div'); t.className = 'da-toast' + (bad ? ' bad' : '');
  t.innerHTML = `<i class="fas fa-${bad ? 'circle-exclamation' : 'circle-check'}"></i><span></span>`; t.lastChild.textContent = m;
  Q('#da-toasts').appendChild(t); requestAnimationFrame(() => requestAnimationFrame(() => t.classList.add('in')));
  setTimeout(() => { t.classList.remove('in'); setTimeout(() => t.remove(), 240); }, bad ? 6000 : 3800);
}
const fail = e => toast(e.message || String(e), true);

// ---------- small renderers ----------
const pill = (text, tone, icon) => `<span class="pill t-${tone}">${icon ? `<i class="fas fa-${icon}"></i>` : '<span class="dot"></span>'}${esc(text)}</span>`;
const statusPill = r => pill(lbl(r.workflow_status), STATUS_TONE[r.workflow_status] || 'blue');
const confPill = c => pill(CONF[c], CONF_TONE[c], c === 'confidential' || c === 'highly_confidential' ? 'lock' : null);
const dirPill = d => pill(DIR[d][0], DIR[d][2], DIR[d][1]);
function ftype(ext) { const [ic, tone] = FILE_ICON[(ext || '').toLowerCase()] || ['file', 'slate']; return `<div class="ftype t-${tone}"><i class="fas fa-${ic}"></i><small>${esc((ext || '').slice(0, 4))}</small></div>`; }
const opts = (arr, sel, blank) => (blank != null ? `<option value="">${esc(blank)}</option>` : '') + arr.map(([v, t]) => `<option value="${esc(v)}"${String(v) === String(sel ?? '') ? ' selected' : ''}>${esc(t)}</option>`).join('');
const deptOpts = (sel, blank = '— none —') => opts(LK.departments.map(d => [d.id, d.name]), sel, blank);
const orgOpts = (sel, blank = '— none —') => opts(LK.organizations.map(o => [o.id, o.name]), sel, blank);
const userOpts = (sel, dept, blank = '— none —') => opts(LK.users.filter(u => !dept || String(u.department_id) === String(dept)).map(u => [u.id, u.name]), sel, blank);
const PRIOS = ['normal', 'important', 'urgent', 'critical'].map(x => [x, lbl(x)]);
const empty = (icon, title, text, cta = '') => `<div class="da-empty"><div class="big"><i class="fas fa-${icon}"></i></div><h4>${esc(title)}</h4><p>${esc(text)}</p>${cta}</div>`;

// ---------- overlays ----------
let closeTimer;
function openLayer(hostSel, cls, inner, onClose) {
  const host = Q(hostSel); host.innerHTML = '';
  const ov = document.createElement('div'); ov.className = 'da-ov ' + cls; ov.innerHTML = inner;
  ov.addEventListener('mousedown', e => { if (e.target === ov) closeLayer(hostSel); });
  host.appendChild(ov); requestAnimationFrame(() => requestAnimationFrame(() => ov.classList.add('in')));
  return ov;
}
function closeLayer(hostSel) {
  const ov = Q(hostSel).firstElementChild; if (!ov) return;
  ov.classList.remove('in'); setTimeout(() => ov.remove(), 230);
}
const closeModal = () => closeLayer('#da-modal-host');
const closeDialog = () => closeLayer('#da-dialog-host');
document.addEventListener('keydown', e => { if (e.key !== 'Escape') return; if (Q('#da-dialog-host').firstElementChild) closeDialog(); else closeModal(); });
document.addEventListener('click', e => { document.querySelectorAll('details.more[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; }); });

// small dialog: fields = [[name, label, type, extra]]
function ask(title, fields, onOk, okLabel = 'Save', hint = '') {
  const body = fields.map(([n, l, t, x]) => `<div style="margin-bottom:12px;"><label class="lbl">${esc(l)}</label>${
    t === 'textarea' ? `<textarea class="field" name="${n}" rows="3">${esc(x || '')}</textarea>` : t === 'select' ? `<select class="field" name="${n}">${x}</select>`
    : `<input class="field" name="${n}" type="${t}" value="${t === 'file' ? '' : esc(x || '')}">`}</div>`).join('');
  const ov = openLayer('#da-dialog-host', 'dlg', `<form class="da-modal sm" id="da-ask"><div class="da-mh"><div><h3>${esc(title)}</h3>${hint ? `<p>${esc(hint)}</p>` : ''}</div><button type="button" class="x" onclick="closeDialog()" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
    <div class="da-mb" style="padding-bottom:6px;">${body}</div><div class="da-mf"><button type="button" class="btn" onclick="closeDialog()">Cancel</button><button type="submit" class="btn primary">${esc(okLabel)}</button></div></form>`);
  ov.querySelector('form').onsubmit = async e => { e.preventDefault(); const b = e.target.querySelector('[type=submit]'); b.disabled = true; try { await onOk(new FormData(e.target)); } catch (er) { fail(er); b.disabled = false; } };
}
const post = (action, fd) => { fd.append('action', action); return daApi(action, {}, fd); };

// ---------- KPI cards ----------
// def: [key, label, icon, tone, hint, flt, tab]
function drawCards(defs) {
  Q('#da-cards').style.setProperty('--cols', defs.length === 8 ? 4 : defs.length === 6 ? 3 : defs.length);
  Q('#da-cards').innerHTML = defs.map(([key, label, icon, tone, hint, flt, tab]) => {
    const click = flt != null;
    return `<div class="card t-${tone}${click ? ' click' : ''}" data-card="${key}" ${click ? `role="button" tabindex="0" onclick="cardClick('${flt}','${tab || ''}')" onkeydown="if(event.key==='Enter')this.click()"` : ''}>
      <div class="ico"><i class="fas fa-${icon}"></i></div><div><div class="num" id="da-stat-${key}">&mdash;</div><div class="lab">${esc(label)}</div><div class="hint" data-hint="${key}">${esc(hint)}</div></div></div>`;
  }).join('');
}
async function loadStats() {
  try {
    const s = (await daApi('stats')).data; S.stats = s;
    document.querySelectorAll('[id^=da-stat-]').forEach(el => { const k = el.id.slice(8); if (k in s) el.textContent = Number(s[k]).toLocaleString(); });
    const pct = k => s.total ? Math.round(s[k] / s.total * 100) + '% of all documents' : 'No documents yet';
    [['internal'], ['external'], ['outgoing']].forEach(([k]) => { const h = document.querySelector(`[data-hint=${k}]`); if (h && DA_SUB === 'documents') h.textContent = pct(k); });
    document.querySelectorAll('[data-n]').forEach(el => { if (el.dataset.n in s) el.textContent = s[el.dataset.n]; });
    markCards();
  } catch (e) { fail(e); }
}
function markCards() {
  document.querySelectorAll('#da-cards .card').forEach(c => c.classList.remove('on'));
  if (DA_SUB === 'reports') return markRep();
  const key = DA_SUB === 'documents' ? (S.flt || (S.tab !== 'all' ? S.tab : 'total')) : S.flt === 'overdue' ? 'overdue' : S.flt === 'awaiting' ? 'awaiting' : S.flt === 'month' ? 'outgoing_month' : S.view === 'cases' ? 'cases_closed' : S.flt === 'open' ? 'incoming_open' : '';
  const el = key && document.querySelector(`[data-card=${key}]`); if (el && DA_SUB !== 'reports') el.classList.add('on');
}
function cardClick(flt, tab) {
  if (DA_SUB === 'reports') { Q('#r-st').value = Q('#r-st').value === flt ? '' : flt; markRep(); runReport(); return; }
  if (DA_SUB === 'documents') { S.flt = flt; S.tab = tab || 'all'; S.page = 1; drawDocTabs(); }
  else { S.flt = flt; S.page = 1; if (tab) S.view = tab; drawCorrTabs(); }
  markCards(); loadList();
}

// ---------- boot ----------
async function daBoot() {
  // overlays live on <body> (inside their own .da scope): the page's stacking context would otherwise keep them under the sidebar
  const layers = document.createElement('div'); layers.className = 'da';
  ['#da-modal-host', '#da-dialog-host', '#da-toasts'].forEach(id => layers.appendChild(Q(id))); document.body.appendChild(layers);
  try { LK = (await daApi('lookups')).data; } catch (e) { fail(e); }
  if (DA_SUB === 'documents') bootDocuments(); else if (DA_SUB === 'correspondence') bootCorrespondence(); else bootReports();
  loadStats();
}

// ---------- list toolbar ----------
const advGrid = () => {
  const f = (id, label, inner) => `<div><label class="lbl" for="${id}">${label}</label>${inner}</div>`;
  const sel = (id, blank, o) => `<select class="field" id="${id}"><option value="">${blank}</option>${o}</select>`;
  return f('f-type', 'Document type', sel('f-type', 'All types', opts(Object.entries(TYPES))))
    + f('f-dept', 'Department', sel('f-dept', 'All departments', LK.departments.map(d => `<option value="${d.id}">${esc(d.name)}</option>`).join('')))
    + f('f-org', 'Organization', sel('f-org', 'All organizations', LK.organizations.map(o => `<option value="${o.id}">${esc(o.name)}</option>`).join('')))
    + f('f-wf', 'Status', sel('f-wf', 'Any status', [...new Set([...STEPS_IN, ...STEPS_OUT])].map(s => `<option value="${s}">${lbl(s)}</option>`).join('')))
    + f('f-conf', 'Confidentiality', sel('f-conf', 'Any level', opts(Object.entries(CONF))))
    + f('f-prio', 'Priority', sel('f-prio', 'Any priority', opts(PRIOS)))
    + f('f-by', 'Registered by', sel('f-by', 'Anyone', LK.users.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')))
    + f('f-df', 'Date to filter on', `<select class="field" id="f-df"><option value="">Document date</option><option value="received_date">Date received</option><option value="registered">Date registered</option></select>`)
    + f('f-from', 'From', '<input class="field" id="f-from" type="date">') + f('f-to', 'To', '<input class="field" id="f-to" type="date">')
    + `<div style="display:flex;align-items:flex-end;"><button class="btn" onclick="resetAdv()"><i class="fas fa-rotate-left"></i> Reset filters</button></div>`;
};
function readAdv() {
  const g = id => (Q('#' + id) || {}).value || '';
  return {document_type: g('f-type'), department_id: g('f-dept'), organization_id: g('f-org'), workflow_status: g('f-wf'), confidentiality: g('f-conf'), priority: g('f-prio'),
    registered_by: g('f-by'), date_field: g('f-df'), date_from: g('f-from'), date_to: g('f-to')};
}
function resetAdv() { Q('#da-adv').querySelectorAll('select,input').forEach(e => e.value = ''); S.page = 1; loadList(); }
const listParams = () => ({q: S.q, flt: S.flt, archived: S.archived || '', ...readAdv(), ...(DA_SUB === 'documents' ? {tab: S.tab === 'all' ? '' : S.tab} : {direction: S.view === 'cases' ? '' : S.view})});
let daTimer;
const searchSoon = () => { clearTimeout(daTimer); daTimer = setTimeout(() => { S.q = Q('#da-q').value.trim(); S.page = 1; loadList(); }, 280); };
function toolbar() {
  return `<div class="panel"><div class="da-bar"><div class="tabs" id="da-tabs" role="tablist"></div></div>
    <div class="da-tools">
      <div class="search"><i class="fas fa-magnifying-glass"></i><input id="da-q" class="field" type="search" placeholder="Search by ID, reference, title, subject, sender, organization or keyword…" oninput="searchSoon()" aria-label="Search documents"></div>
      <button class="btn" id="da-advbtn" onclick="Q('#da-adv').classList.toggle('open');this.classList.toggle('on')"><i class="fas fa-sliders"></i> Filters</button>
      <button class="btn" id="da-arcbtn" onclick="S.archived=S.archived?0:1;this.classList.toggle('on',!!S.archived);S.page=1;loadList()"><i class="fas fa-box-archive"></i> Archived</button>
      <button class="btn" onclick="exportCsv()"><i class="fas fa-file-export"></i> Export</button>
    </div>
    <div class="da-adv" id="da-adv" onchange="S.page=1;loadList()"><div class="grid">${advGrid()}</div></div>
    <div class="da-chips" id="da-flt"></div>
    <div class="da-table-wrap"><table><thead id="da-thead"></thead><tbody id="da-tbody"></tbody></table></div>
    <div class="da-foot" id="da-pager"></div></div>`;
}
function exportCsv() { window.open(DA_API + '&action=export&' + new URLSearchParams(Object.entries(listParams()).filter(([, v]) => v !== '' && v != null)).toString(), '_blank'); }
const FLT_NAME = {tasks: 'Tasks allocated', task_on_track: 'On track', task_delayed: 'Delayed', task_approved: 'Approved', task_rejected: 'Rejected', pending: 'Pending action', overdue: 'Overdue', closed: 'Closed', month: 'This month', awaiting: 'Awaiting response', open: 'Open', hold: 'Legal hold'};
function skeleton(cols, rows = 6) { return Array.from({length: rows}, () => `<tr class="skel">${Array.from({length: cols}, (_, i) => `<td><div style="width:${i === 0 ? 220 : 70 + (i * 13) % 50}px;"></div></td>`).join('')}</tr>`).join(''); }

async function loadList() {
  if (DA_SUB === 'correspondence' && S.view === 'cases') return loadCases();
  Q('#da-flt').innerHTML = (S.flt ? `<button class="chip" onclick="S.flt='';S.page=1;markCards();loadList()">${esc(FLT_NAME[S.flt] || lbl(S.flt))} <i class="fas fa-xmark"></i></button>` : '')
    + (S.archived ? `<button class="chip" onclick="Q('#da-arcbtn').click()">Archived documents <i class="fas fa-xmark"></i></button>` : '');
  Q('#da-thead').innerHTML = DA_PAGE === 'progress' ? `<tr><th>Task allocated</th><th>Completed task</th><th>Pending task</th><th>Challenges</th><th>Needed support</th><th>Status</th><th>Action</th></tr>` : DA_PAGE === 'processing' ? `<tr><th>Document</th><th>Category</th><th>Start date</th><th>Task description</th><th>Deadline</th><th>Assigned to</th><th>Status</th></tr>` : `<tr><th>Document</th><th>From → To</th><th>Date</th><th>Assigned to</th><th>Status</th><th>Access</th><th></th></tr>`;
  const tb = Q('#da-tbody'); if (!tb.children.length) tb.innerHTML = skeleton(7);
  try {
    const d = (await daApi('list', {...listParams(), page: S.page})).data, p = d.pagination;
    tb.innerHTML = d.documents.length ? (ROWS = d.documents).map(DA_PAGE === 'progress' ? progRow : DA_PAGE === 'processing' ? procRow : rowHtml).join('')
      : `<tr><td colspan="7">${empty('folder-open', 'No documents found', S.q || S.flt || S.archived ? 'Nothing matches the current search and filters.' : 'Nothing has been registered here yet.',
          S.q || S.flt ? '<button class="btn" onclick="S.q=\'\';S.flt=\'\';Q(\'#da-q\').value=\'\';resetAdv()">Clear search and filters</button>' : '<button class="btn primary" onclick="openRegister(\'internal\')"><i class="fas fa-plus"></i> Register the first document</button>')}</td></tr>`;
    const from = p.total ? (p.page - 1) * p.limit + 1 : 0;
    Q('#da-pager').innerHTML = `<span>Showing <b>${from}–${Math.min(p.total, p.page * p.limit)}</b> of <b>${p.total}</b> document${p.total === 1 ? '' : 's'}</span>
      <span class="pg">Page ${p.page} of ${p.total_pages} <button class="btn sm" ${p.page <= 1 ? 'disabled' : ''} onclick="S.page--;loadList()" aria-label="Previous page"><i class="fas fa-chevron-left"></i></button><button class="btn sm" ${p.page >= p.total_pages ? 'disabled' : ''} onclick="S.page++;loadList()" aria-label="Next page"><i class="fas fa-chevron-right"></i></button></span>`;
  } catch (e) { tb.innerHTML = ''; fail(e); }
}
let ROWS = [];
const PSTAT = {on_track: ['On track', 'green'], delayed: ['Delayed', 'red'], approved: ['Approved', 'blue'], rejected: ['Rejected', 'slate']};
const cellTxt = v => v ? `<div style="max-width:220px;white-space:pre-wrap;">${esc(v)}</div>` : '<span class="sub">—</span>';
function progRow(r) {
  const st = r.progress_status || (r.overdue == 1 ? 'delayed' : ''), ps = PSTAT[st], team = r.task_team || (r.assigned_officer && r.assigned_officer.trim()) || r.assigned_department || 'Unassigned';
  const b = (t, tone, fn) => `<button class="btn sm ${tone}" onclick="event.stopPropagation();${fn}(${r.id})">${t}</button>`;
  return `<tr class="row" onclick="progressDoc(${r.id})">
    <td><div class="mono doc-id">${esc(r.document_no)}</div><div class="doc-title" title="${esc(r.title)}">${esc(r.title)}</div>
      <div class="sub" style="white-space:pre-wrap;max-width:260px;">${esc(r.task_description || 'No task description')}</div>
      <div class="sub">${esc(team)}${r.response_deadline ? ' · due ' + fmtD(r.response_deadline) : ''}</div>
      ${r.last_advice ? `<div class="sub" style="margin-top:4px;"><i class="fas fa-lightbulb"></i> <b>Advice:</b> ${esc(r.last_advice)}</div>` : ''}</td>
    <td>${cellTxt(r.progress_completed)}</td><td>${cellTxt(r.progress_pending)}</td><td>${cellTxt(r.progress_challenges)}</td><td>${cellTxt(r.progress_support)}</td>
    <td>${ps ? pill(ps[0], ps[1]) : '<span class="sub">Not reported</span>'}${st === 'rejected' && r.reject_reason ? `<div class="sub" style="max-width:200px;white-space:pre-wrap;">Reason: ${esc(r.reject_reason)}</div>` : ''}</td>
    <td style="white-space:nowrap;">${b('Approve', 'teal', 'decideDoc.bind(null,\'approved\')')} ${b('Reject', '', 'decideDoc.bind(null,\'rejected\')')} ${b('Advise', 'primary', 'adviseDoc')}</td></tr>`;
}
async function decideDoc(decision, id) {
  const send = async reason => { const j = await daApi('decide', {}, {action: 'decide', id, decision, reason}); toast(j.message); loadList(); loadStats(); };
  if (decision === 'approved') { try { await send(''); } catch (e) { fail(e); } return; }
  const r = ROWS.find(x => x.id == id);
  ask('Reject task', [['reason', 'Reason for rejection', 'textarea']], async fd => { await send(fd.get('reason')); closeDialog(); }, 'Reject', r ? r.document_no + ' — ' + (r.task_description || r.title) : '');
}
function adviseDoc(id) {
  const r = ROWS.find(x => x.id == id);
  ask('Advise', [['advice', 'Advice', 'textarea']], async fd => { await daApi('advise', {}, {action: 'advise', id, advice: fd.get('advice')}); closeDialog(); toast('Advice saved'); loadList(); }, 'Save advice', r ? r.document_no + ' — ' + (r.task_description || r.title) : '');
}
function progressDoc(id) {
  const r = ROWS.find(x => x.id == id); if (!r) return;
  ask('Task progress', [['progress_completed', 'Completed task', 'textarea', r.progress_completed], ['progress_pending', 'Pending task', 'textarea', r.progress_pending], ['progress_challenges', 'Challenges', 'textarea', r.progress_challenges],
    ['progress_support', 'Needed support', 'textarea', r.progress_support], ['progress_status', 'Status', 'select', `<option value="on_track"${r.progress_status !== 'delayed' ? ' selected' : ''}>On track</option><option value="delayed"${r.progress_status === 'delayed' ? ' selected' : ''}>Delayed</option>`]],
    async fd => { const b = Object.fromEntries(fd); b.action = 'progress'; b.id = id; await daApi('progress', {}, b); closeDialog(); toast('Progress saved'); loadList(); }, 'Save', r.document_no + ' — ' + (r.task_description || r.title));
}
function procRow(r) {
  const asg = r.task_team || (r.assigned_officer && r.assigned_officer.trim() ? r.assigned_officer : '');
  return `<tr class="row" onclick="processDoc(${r.id})">
    <td><div class="doc">${ftype(r.file_extension)}<div style="min-width:0;"><div class="mono doc-id">${esc(r.document_no)}</div><div class="doc-title" title="${esc(r.title)}">${esc(r.title)}</div></div></div></td>
    <td>${esc(DIR[r.direction][0])}</td>
    <td style="white-space:nowrap;">${r.start_date ? fmtD(r.start_date) : '<span class="sub">—</span>'}</td>
    <td style="max-width:280px;">${r.task_description ? `<div class="doc-title" title="${esc(r.task_description)}">${esc(r.task_description)}</div>` : '<span class="sub">Not set</span>'}</td>
    <td style="white-space:nowrap;">${r.response_deadline ? `<div class="${r.overdue == 1 ? 'due late' : 'strong'}">${fmtD(r.response_deadline)}</div>` : '<span class="sub">—</span>'}</td>
    <td>${asg ? `<div class="strong">${esc(asg)}</div>` : ''}<div class="sub">${esc(r.assigned_department || (asg ? '' : 'Unassigned'))}</div></td>
    <td>${statusPill(r)}</td></tr>`;
}
async function processDoc(id) {
  try {
    const r = (await daApi('list', {...listParams(), page: S.page})).data.documents.find(x => x.id == id);
    const type = r.task_type || 'individual', ids = new Set(String(r.task_user_ids || r.assigned_officer_id || '').split(',').filter(Boolean));
    const f = (l, i) => `<div style="margin-bottom:12px;"><label class="lbl">${l}</label>${i}</div>`;
    const users = LK.users.map(u => `<label style="display:flex;gap:8px;align-items:center;padding:3px 0;"><input type="checkbox" name="user_ids" value="${u.id}" ${ids.has(String(u.id)) ? 'checked' : ''}> ${esc(u.name)}</label>`).join('');
    const ov = openLayer('#da-dialog-host', 'dlg', `<form class="da-modal sm" id="da-ask"><div class="da-mh"><div><h3>Task allocation</h3><p>${esc(r.document_no + ' — ' + r.title)}</p></div><button type="button" class="x" onclick="closeDialog()" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
      <div class="da-mb" style="padding-bottom:6px;">
        ${f('Task allocation', `<select class="field" name="task_type" id="ta-type"><option value="team">Team (select more than one employee)</option><option value="individual">Individual (select one employee)</option><option value="department">Department (select a department)</option></select>`)}
        <div id="ta-users">${f('Employees', `<div style="max-height:170px;overflow:auto;border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px;">${users}</div>`)}</div>
        <div id="ta-dept">${f('Department', `<select class="field" name="department_id">${deptOpts(r.assigned_department_id, '— choose —')}</select>`)}</div>
        ${f('Starting date', `<input class="field" type="date" name="start_date" value="${esc(r.start_date || '')}">`)}${f('Deadline date', `<input class="field" type="date" name="response_deadline" value="${esc(r.response_deadline || '')}">`)}
        ${f('Task description', `<textarea class="field" name="task_description" rows="3">${esc(r.task_description || '')}</textarea>`)}</div>
      <div class="da-mf"><button type="button" class="btn" onclick="closeDialog()">Cancel</button><button type="submit" class="btn primary">Allocate</button></div></form>`);
    const form = ov.querySelector('form'), boxes = () => [...form.querySelectorAll('[name=user_ids]')], sync = () => {
      const t = form.task_type.value; Q('#ta-users').style.display = t === 'department' ? 'none' : ''; Q('#ta-dept').style.display = t === 'department' ? '' : 'none';
      if (t === 'individual') boxes().filter(c => c.checked).slice(1).forEach(c => c.checked = false);
    };
    form.task_type.value = type; sync(); form.task_type.onchange = sync;
    boxes().forEach(c => c.onchange = () => { if (form.task_type.value === 'individual' && c.checked) boxes().forEach(o => { if (o !== c) o.checked = false; }); });
    form.onsubmit = async e => { e.preventDefault(); const b = form.querySelector('[type=submit]'); b.disabled = true;
      try { const fd = new FormData(form), body = Object.fromEntries(fd); body.user_ids = fd.getAll('user_ids'); body.action = 'allocate'; body.id = id; await daApi('allocate', {}, body); closeDialog(); toast('Task allocated'); loadList(); loadStats(); }
      catch (er) { fail(er); b.disabled = false; } };
  } catch (e) { fail(e); }
}
function rowHtml(r) {
  const steps = r.direction === 'outgoing' ? STEPS_OUT : STEPS_IN, idx = steps.indexOf(r.workflow_status);
  const date = r.received_date || r.dispatched_date || r.document_date || r.created_at;
  const due = r.overdue == 1 ? `<div class="due late"><i class="fas fa-clock"></i> Overdue since ${fmtD(r.response_deadline)}</div>` : r.response_required == 1 && r.response_deadline ? `<div class="due ok"><i class="fas fa-reply"></i> Reply by ${fmtD(r.response_deadline)}</div>` : '';
  return `<tr class="row" onclick="openDoc(${r.id})">
    <td><div class="doc">${ftype(r.file_extension)}<div style="min-width:0;"><div class="mono doc-id">${esc(r.document_no)}${r.legal_hold == 1 ? ' <i class="fas fa-lock" title="Legal hold" style="color:#b91c1c;"></i>' : ''}</div>
      <div class="doc-title" title="${esc(r.title)}">${esc(r.title)}</div>
      <div class="meta"><span>${esc(TYPES[r.document_type] || r.document_type)}</span><i class="sep"></i><span>${esc(DIR[r.direction][0])}</span>${r.reference_no ? `<i class="sep"></i><span class="mono">${esc(r.reference_no)}</span>` : ''}${r.case_no ? `<i class="sep"></i><span><i class="fas fa-folder-tree"></i> ${esc(r.case_no)}</span>` : ''}${r.current_version > 1 ? `<i class="sep"></i><span>v${r.current_version}</span>` : ''}</div></div></div></td>
    <td class="parties">${r.from_name || r.to_name ? `<div class="${r.from_name ? 'strong' : 'none2'}">${esc(r.from_name || 'Sender not set')}</div><div class="arrow"><i class="fas fa-arrow-down"></i></div><div class="${r.to_name ? 'strong' : 'none2'}">${esc(r.to_name || 'Recipient not set')}</div>` : '<span class="sub">Not specified</span>'}</td>
    <td style="white-space:nowrap;"><div class="strong">${fmtD(date)}</div><div class="sub">${r.received_date ? 'Received' : r.dispatched_date ? 'Dispatched' : r.document_date ? 'Document date' : 'Registered'}</div>${due}</td>
    <td>${r.assigned_officer && r.assigned_officer.trim() ? `<div class="strong">${esc(r.assigned_officer)}</div>` : ''}<div class="sub">${esc(r.assigned_department || (r.assigned_officer && r.assigned_officer.trim() ? '' : 'Unassigned'))}</div></td>
    <td>${statusPill(r)}<div class="track">${steps.map((s, i) => `<span class="${i <= idx ? 'on' : ''}" title="${lbl(s)}"></span>`).join('')}</div></td>
    <td><div class="pills">${confPill(r.confidentiality)}${r.priority !== 'normal' ? pill(lbl(r.priority), PRIO_TONE[r.priority], 'flag') : ''}</div></td>
    <td><i class="fas fa-chevron-right go"></i></td></tr>`;
}

// ---------- Documents page ----------
function drawDocTabs() {
  Q('#da-tabs').innerHTML = (DA_PAGE === 'processing' ? [['all', 'Documents', 'total'], ['internal', 'Internal', 'internal'], ['external', 'Incoming', 'external'], ['outgoing', 'Outgoing', 'outgoing']] : [['all', 'All documents', 'total'], ['internal', 'Internal', 'internal'], ['external', 'External incoming', 'external'], ['outgoing', 'Internal outgoing', 'outgoing']]).map(([k, t, n]) =>
    `<button class="tab${S.tab === k ? ' on' : ''}" role="tab" onclick="S.tab='${k}';S.flt='';S.page=1;drawDocTabs();markCards();loadList()">${t}<span class="n" data-n="${n}">${S.stats[n] ?? ''}</span></button>`).join('');
}
function bootDocuments() {
  Q('#da-actions').innerHTML = `<button class="btn primary" onclick="openRegister('internal')"><i class="fas fa-plus"></i> Register document</button>`;
  if (DA_PAGE === 'progress') drawCards([['tasks', 'Tasks allocated', 'list-check', 'blue', 'With a task description', 'tasks', 'all'], ['task_on_track', 'On track', 'circle-check', 'green', 'Reported on track', 'task_on_track', 'all'],
    ['task_delayed', 'Delayed', 'triangle-exclamation', 'red', 'Reported or past deadline', 'task_delayed', 'all'], ['task_approved', 'Approved', 'thumbs-up', 'teal', 'Approved tasks', 'task_approved', 'all'], ['task_rejected', 'Rejected', 'circle-xmark', 'slate', 'Rejected with a reason', 'task_rejected', 'all']]);
  else drawCards([['total', 'Total documents', 'layer-group', 'blue', 'In the active archive', '', 'all'], ['internal', 'Internal', 'building', 'green', '', '', 'internal'], ['external', 'External incoming', 'inbox', 'violet', '', '', 'external'],
    ['outgoing', 'Internal outgoing', 'paper-plane', 'teal', '', '', 'outgoing'], ['pending', 'Pending action', 'hourglass-half', 'amber', 'Waiting for someone to act', 'pending', 'all'],
    ['overdue', 'Overdue', 'triangle-exclamation', 'red', 'Response deadline passed', 'overdue', 'all'], ['closed', 'Closed', 'circle-check', 'slate', 'Finished correspondence', 'closed', 'all'],
    ['month', 'Registered this month', 'calendar-plus', 'teal', 'New in ' + new Date().toLocaleString('en', {month: 'long'}), 'month', 'all']]);
  S.tab = DA_TAB; S.flt = DA_FLT;
  Q('#da-root').innerHTML = toolbar(); drawDocTabs(); markCards(); loadList();
}

// ---------- Correspondence page ----------
function drawCorrTabs() {
  Q('#da-tabs').innerHTML = [['incoming', 'Incoming letters', 'inbox'], ['outgoing', 'Outgoing letters', 'paper-plane'], ['cases', 'Cases', 'folder-tree']].map(([k, t, i]) =>
    `<button class="tab${S.view === k ? ' on' : ''}" role="tab" onclick="S.view='${k}';S.flt='';S.page=1;drawCorrTabs();markCards();loadList()"><i class="fas fa-${i}"></i>${t}</button>`).join('');
}
function bootCorrespondence() {
  S.view = 'incoming';
  Q('#da-actions').innerHTML = `<button class="btn primary" onclick="openRegister('incoming')"><i class="fas fa-inbox"></i> Receive letter</button><button class="btn teal" onclick="openRegister('outgoing')"><i class="fas fa-paper-plane"></i> New outgoing letter</button>`;
  drawCards([['incoming_open', 'Incoming open', 'inbox', 'violet', 'Received, not yet answered', 'open', 'incoming'], ['outgoing_month', 'Outgoing this month', 'paper-plane', 'teal', 'Letters prepared since the 1st', 'month', 'outgoing'],
    ['awaiting', 'Awaiting response', 'hourglass-half', 'amber', 'We owe a reply', 'awaiting', 'incoming'], ['overdue', 'Overdue', 'triangle-exclamation', 'red', 'Reply deadline passed', 'overdue', 'incoming'],
    ['cases_closed', 'Closed cases', 'folder-closed', 'slate', 'Whole conversation finished', '', 'cases']]);
  Q('#da-root').innerHTML = toolbar(); drawCorrTabs(); loadList();
}
async function loadCases() {
  Q('#da-flt').innerHTML = '';
  Q('#da-thead').innerHTML = `<tr><th>Case</th><th>Organization</th><th>Documents</th><th>Opened</th><th>Status</th><th></th></tr>`;
  Q('#da-pager').innerHTML = ''; const tb = Q('#da-tbody'); if (!tb.children.length) tb.innerHTML = skeleton(6, 4);
  try {
    const rows = (await daApi('cases', {q: S.q, status: S.flt === 'open' ? 'open' : ''})).data;
    tb.innerHTML = rows.length ? rows.map(c => `<tr class="row" onclick="openCase(${c.id})"><td><div class="mono doc-id">${esc(c.case_no)}</div><div class="doc-title">${esc(c.title)}</div></td>
      <td class="strong">${esc(c.organization || '—')}</td><td><b>${c.doc_count}</b> <span class="sub">document${c.doc_count == 1 ? '' : 's'}</span></td><td>${fmtD(c.opened_at)}${c.closed_at ? `<div class="sub">Closed ${fmtD(c.closed_at)}</div>` : ''}</td>
      <td>${pill(lbl(c.status), c.status === 'open' ? 'amber' : 'slate')}</td><td><i class="fas fa-chevron-right go"></i></td></tr>`).join('')
      : `<tr><td colspan="6">${empty('folder-tree', 'No cases yet', 'A case opens automatically when you receive or send a letter. It keeps the letter, the internal assignment, the response and the acknowledgement together.')}</td></tr>`;
  } catch (e) { tb.innerHTML = ''; fail(e); }
}
async function openCase(id) {
  try {
    const c = (await daApi('case', {id})).data, tone = d => STATUS_TONE[d.workflow_status] || 'blue';
    openLayer('#da-modal-host', 'mdl', `<div class="da-modal md"><div class="da-mh"><div><div class="mono doc-id">${esc(c.case_no)}</div><h3>${esc(c.title)}</h3>
      <p>${esc(c.organization || 'No organization')} · opened ${fmtD(c.opened_at)} · ${pill(lbl(c.status), c.status === 'open' ? 'amber' : 'slate')}</p></div><button class="x" onclick="closeModal()" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
      <div class="da-mb"><ul class="tl">${c.documents.map(d => `<li class="t-${tone(d)}" style="cursor:pointer;" onclick="openDoc(${d.id})"><div class="when">${fmtDT(d.received_date || d.dispatched_date || d.created_at)} · ${esc(DIR[d.direction][0])}</div>
        <div class="what"><b>${esc(d.title)}</b> <span class="mono doc-id">${esc(d.document_no)}</span></div><div style="margin-top:4px;">${statusPill(d)}</div></li>`).join('') || '<div class="none">No documents you are allowed to see.</div>'}</ul></div>
      <div class="da-mf"><button class="btn" onclick="caseStatus(${c.id},'${c.status === 'open' ? 'closed' : 'open'}')">${c.status === 'open' ? 'Close case' : 'Reopen case'}</button><button class="btn primary" onclick="closeModal()">Done</button></div></div>`);
  } catch (e) { fail(e); }
}
async function caseStatus(id, status) { try { await daApi('case_status', {}, {action: 'case_status', case_id: id, status}); closeModal(); toast('Case ' + status); loadList(); loadStats(); } catch (e) { fail(e); } }

// ---------- Reports page ----------
const REPORTS = [['Registers', [['incoming', 'Incoming correspondence register'], ['outgoing', 'Outgoing correspondence register'], ['internal', 'Internal document register']]],
  ['Summaries', [['by_department', 'Documents by department'], ['by_organization', 'Documents by organization'], ['by_type', 'Documents by type and year'], ['by_employee', 'Documents by registered employee'], ['performance', 'Archive performance (monthly / annual)']]],
  ['Follow-up', [['pending', 'Pending correspondence'], ['overdue', 'Overdue correspondence'], ['closed', 'Closed correspondence']]],
  ['Governance', [['access', 'Document access and modification history'], ['retention', 'Retention and disposal']]]];
const REP_DESC = {incoming: 'Every letter received, with sender, date and who handles it.', outgoing: 'Every letter sent, with reference number and recipient.', internal: 'Documents produced inside the facility.',
  by_department: 'How many documents each department registered, split by direction.', by_organization: 'Traffic with each external organization.', by_type: 'Document types per year.', by_employee: 'Who registered how many documents.',
  performance: 'Registered, closed and overdue per month (choose Annual for yearly totals).', pending: 'Correspondence still waiting for action.', overdue: 'Responses whose deadline has passed.', closed: 'Finished correspondence.',
  access: 'Who viewed, downloaded, printed, edited or deleted what. Administrators and directors only.', retention: 'Retention dates, legal holds and what may be disposed of.'};
let REP = {cols: [], rows: [], name: ''};
function bootReports() {
  drawCards([['st_pending', 'Pending', 'hourglass-half', 'amber', 'Waiting for action', 'pending'], ['st_in_progress', 'In progress', 'spinner', 'violet', 'Being worked on', 'in_progress'], ['st_approved', 'Approved', 'thumbs-up', 'blue', 'Approved, not yet sent', 'approved'],
    ['st_treated', 'Treated', 'circle-check', 'teal', 'Responded, sent or closed', 'treated'], ['st_filed', 'Filed', 'box-archive', 'slate', 'Moved to the archive', 'filed'], ['st_overdue', 'Overdue', 'triangle-exclamation', 'red', 'Deadline passed', 'overdue']]);
  const g = (id, l, i) => `<div><label class="lbl" for="${id}">${l}</label>${i}</div>`;
  Q('#da-root').innerHTML = `<div class="panel"><div class="da-rep">
    ${g('r-dir', 'Document category', '<select id="r-dir" class="field"><option value="">All categories</option><option value="internal">Internal</option><option value="outgoing">Internal outgoing</option><option value="incoming">External incoming</option></select>')}
    ${g('r-org', 'Organization', `<select id="r-org" class="field">${orgOpts('', 'All organizations')}</select>`)}
    ${g('r-dept', 'Department', `<select id="r-dept" class="field">${deptOpts('', 'All departments')}</select>`)}
    ${g('r-st', 'Status', '<select id="r-st" class="field" onchange="markRep()"><option value="">Any status</option><option value="pending">Pending</option><option value="treated">Treated</option><option value="filed">Filed</option><option value="approved">Approved</option><option value="in_progress">In progress</option><option value="overdue">Overdue</option></select>')}
    ${g('r-from', 'From date', '<input id="r-from" class="field" type="date">')}${g('r-to', 'To date', '<input id="r-to" class="field" type="date">')}
    <div style="display:flex;gap:8px;"><button class="btn primary" onclick="runReport()"><i class="fas fa-filter"></i> Filter</button></div></div>
    <div class="da-rhead"><div><h4 id="r-title">&nbsp;</h4><p id="r-desc"></p></div><div style="display:flex;gap:8px;"><button class="btn sm" onclick="printReport()"><i class="fas fa-print"></i> Print</button><button class="btn sm" onclick="csvReport()"><i class="fas fa-file-csv"></i> CSV</button></div></div>
    <div class="da-table-wrap" id="r-out" style="border-top:0;"></div><div class="da-foot" id="r-foot"></div></div>`;
  runReport();
}
function markRep() { const v = Q('#r-st') ? Q('#r-st').value : ''; document.querySelectorAll('#da-cards .card').forEach(c => c.classList.toggle('on', c.dataset.card === 'st_' + v)); }
const BAR_REPORTS = ['by_department', 'by_organization', 'by_type', 'by_employee'];
async function runReport() {
  const g = id => Q('#' + id).value, out = Q('#r-out'), key = 'all';
  out.innerHTML = `<table><tbody>${skeleton(5, 5)}</tbody></table>`;
  try {
    const d = (await daApi('report', {r: key, date_from: g('r-from'), date_to: g('r-to'), department_id: g('r-dept'), organization_id: g('r-org'), direction: g('r-dir'), rstatus: g('r-st'), period: Q('#r-period') ? g('r-period') : ''})).data;
    const name = 'Documents'; REP = {cols: d.columns, rows: d.rows, name};
    Q('#r-title').textContent = name; Q('#r-desc').textContent = 'Filter by type, organization, department, status and date.';
    const last = d.columns.length - 1, bars = BAR_REPORTS.includes(key) && key !== 'by_type', max = Math.max(1, ...d.rows.map(r => +r[last] || 0));
    const cell = (v, i) => {
      if (bars && i === last) return `<td class="num"><div class="barcell"><div class="bar"><i style="width:${(+v / max) * 100}%"></i></div><b>${esc(v)}</b></div></td>`;
      if (v !== '' && v != null && !isNaN(v) && i > 0 && d.columns[i] !== 'Year' && d.columns[i] !== 'Period') return `<td class="num">${esc(v)}</td>`;
      if (/^[a-z_]+$/.test(String(v))) return `<td>${pill(lbl(v), STATUS_TONE[v] || (PRIO_TONE[v] || 'slate'))}</td>`;
      if (/^\d{4}-\d\d-\d\d/.test(String(v))) return `<td style="white-space:nowrap;">${fmtD(v)}</td>`;
      return `<td>${esc(v ?? '')}</td>`;
    };
    out.innerHTML = `<table><thead><tr>${d.columns.map((c, i) => `<th class="${i > 0 && d.rows[0] && !isNaN(d.rows[0][i]) && d.rows[0][i] !== '' ? 'num' : ''}">${esc(c)}</th>`).join('')}</tr></thead>
      <tbody>${d.rows.map(r => `<tr>${r.map(cell).join('')}</tr>`).join('') || `<tr><td colspan="${d.columns.length}">${empty('chart-simple', 'No data for these filters', 'Try a wider date range or clear the department and organization filters.')}</td></tr>`}</tbody></table>`;
    Q('#r-foot').innerHTML = `<span><b>${d.rows.length}</b> row${d.rows.length === 1 ? '' : 's'}</span><span class="sub">Generated ${new Date().toLocaleString()}</span>`;
  } catch (e) { out.innerHTML = ''; fail(e); }
}
function csvReport() {
  const q = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + [REP.cols, ...REP.rows].map(r => r.map(q).join(',')).join('\n')], {type: 'text/csv'})); a.download = 'archive-report-' + today() + '.csv'; a.click();
}
function printReport() {
  const w = window.open('', '_blank'); w.document.write(`<html><head><title>${esc(REP.name)}</title><style>body{font-family:Arial;font-size:12px;color:#111;margin:24px}h2{margin:0 0 2px}p{margin:0 0 14px;color:#555}table{border-collapse:collapse;width:100%}td,th{border:1px solid #bbb;padding:5px 8px;text-align:left}th{background:#f1f3f6}</style></head>
    <body><h2>${esc(REP.name)}</h2><p>Printed ${fmtD(today())} · ${REP.rows.length} row(s)</p><table><tr>${REP.cols.map(c => `<th>${esc(c)}</th>`).join('')}</tr>${REP.rows.map(r => `<tr>${r.map(v => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</table></body></html>`); w.document.close(); w.print();
}

// ---------- register ----------
function openRegister(dir, reply) {
  const rep = reply || null, v = (n, x = '') => `<input class="field" name="${n}" value="${esc(x)}">`;
  const f = (label, inner, cls = '', req = false) => `<div class="${cls}"><label class="lbl">${label}${req ? ' <span class="req">*</span>' : ''}</label>${inner}</div>`;
  const orgPick = (n, sel) => `<div style="display:flex;gap:6px;"><select class="field" name="${n}">${orgOpts(sel)}</select><button type="button" class="btn" onclick="newOrg('${n}')" title="Add a new organization" aria-label="Add organization"><i class="fas fa-plus"></i></button></div>`;
  const cat = ([k, [t]]) => { const sub = {internal: 'Created inside the facility', incoming: 'Letter or document received', outgoing: 'Letter or document we send'}[k];
    return `<label><input type="radio" name="direction" value="${k}" ${k === dir ? 'checked' : ''} onchange="regAdapt()"><div class="opt"><div class="ico t-${DIR[k][2]}"><i class="fas fa-${DIR[k][1]}"></i></div><div><b>${t}</b><span>${sub}</span></div></div></label>`; };
  openLayer('#da-modal-host', 'mdl', `<form class="da-modal da-form" id="da-reg"><div class="da-mh"><div><h3>${rep ? (dir === 'outgoing' ? 'Prepare response' : 'Register acknowledgement') : 'Register document'}</h3>
      <p>The Document ID and registration date are created automatically.${rep ? ` Linked to <b>${esc(rep.document_no)}</b> and added to its case.` : ''}</p></div><button type="button" class="x" onclick="closeModal()" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
    <div class="da-mb">
      <div class="seg">${Object.entries(DIR).map(cat).join('')}</div>
      <div class="sec"><h5><span>1</span>Identification</h5><div class="grid">
        ${f('Document title', v('title', rep ? 'Re: ' + rep.title : '').replace('class="field"', 'class="field" required'), 's2', true)}${f('Document category', `<select class="field" name="document_type">${opts(Object.entries(TYPES), dir === 'internal' ? 'other' : 'letter')}</select>`, '', true)}
        ${f('Reference number', v('reference_no') + '<div class="note" id="rg-refhint" style="margin-top:3px;"></div>')}${f('Subject', v('subject'), 's2')}
        ${f('Description', '<textarea class="field" name="description" rows="2"></textarea>', 's3')}${f('Keywords (comma separated)', v('tags'), 's3')}</div></div>
      <div class="sec"><h5><span>2</span>Origin and destination</h5><div class="grid">
        <div id="rg-from" style="display:contents;">${f('Origin organization', orgPick('origin_organization_id', rep ? rep.recipient_organization_id : ''))}${f('Sender name', v('sender_name'))}</div>
        <div id="rg-fromdept" style="display:contents;">${f('Origin department', `<select class="field" name="origin_department_id">${deptOpts(LK.me.department_id)}</select>`)}</div>
        <div id="rg-to" style="display:contents;">${f('Recipient organization', orgPick('recipient_organization_id', rep ? rep.origin_organization_id : ''))}${f('Recipient department', `<select class="field" name="recipient_department_id">${deptOpts('')}</select>`)}${f('Recipient name', v('recipient_name', rep ? rep.sender_name || '' : ''))}</div>
        ${f('Destination department', `<select class="field" name="responsible_department_id">${deptOpts(LK.me.department_id)}</select>`)}</div></div>
      <div class="sec"><h5><span>3</span>Dates</h5><div class="grid">${f('Document date', `<input class="field" type="date" name="document_date" value="${today()}">`)}
        <div id="rg-recv">${f('Date received', `<input class="field" type="date" name="received_date" value="${today()}">`)}</div>
        ${f('Effective date', '<input class="field" type="date" name="effective_date">')}${f('Expiry date', '<input class="field" type="date" name="expiry_date">')}</div></div>
      <div class="sec"><h5><span>4</span>Purpose and action</h5><div class="grid">
        ${f('Purpose of the document', '<textarea class="field" name="purpose" rows="2"></textarea>', 's3')}${f('Required action / follow-up', '<select class="field" name="action_required"><option value="">Select…</option><option>Treatment</option><option>Communication</option></select>', 's3')}
        ${f('Assigned department', `<select class="field" name="assigned_department_id" onchange="Q('#rg-aoff').innerHTML=userOpts('',this.value)">${deptOpts('')}</select>`)}${f('Responsible officer', `<select class="field" name="assigned_officer_id" id="rg-aoff">${userOpts('', '')}</select>`)}
        ${f('Priority', `<select class="field" name="priority">${opts(PRIOS)}</select>`)}${f('Response required', '<select class="field" name="response_required"><option value="0">No</option><option value="1">Yes</option></select>')}
        ${f('Response deadline', '<input class="field" type="date" name="response_deadline">')}<div></div>${f('Remarks and instructions', '<textarea class="field" name="remarks" rows="2"></textarea>', 's3')}</div></div>
      <div class="sec"><h5><span>5</span>Storage and protection</h5><div class="grid">
        <div class="s3"><label class="drop" id="rg-drop"><input type="file" name="file" required onchange="regFile(this)"><div class="big"><i class="fas fa-cloud-arrow-up"></i></div><div><div class="tt" id="rg-fn">Choose the original document <span class="req">*</span></div><div class="ss">PDF, Word, Excel, PowerPoint or image · up to 20 MB · the file's SHA-256 checksum is stored</div></div></label></div>
        ${f('More attachments (optional)', '<input class="field" type="file" name="attachments[]" multiple>', 's3')}
        ${f('Confidentiality level', `<select class="field" name="confidentiality">${opts(Object.entries(CONF), 'internal')}</select>`)}${f('Archive classification', v('archive_class').replace('class="field"', 'class="field" placeholder="e.g. HR / Contracts"'))}
        ${f('Retention category', `<select class="field" name="retention_category">${opts([['', 'Not set'], ['5y', '5 years'], ['10y', '10 years'], ['20y', '20 years'], ['permanent', 'Permanent']])}</select>`)}
        <div id="rg-case" class="s3">${f('Add to an existing case', `<select class="field" name="case_id">${opts(LK.cases.map(c => [c.id, c.case_no + ' — ' + c.title]), rep && rep.case_id, 'New case / none')}</select>`)}</div></div></div>
      <input type="hidden" name="reply_to" value="${rep ? rep.id : ''}"></div>
    <div class="da-mf"><button type="button" class="btn" onclick="closeModal()">Cancel</button><button type="submit" class="btn primary"><i class="fas fa-check"></i> Register</button></div></form>`);
  regAdapt();
  Q('#da-reg').onsubmit = async e => {
    e.preventDefault(); const btn = e.target.querySelector('[type=submit]'); btn.disabled = true;
    try {
      const fd = new FormData(e.target); fd.append('action', 'register');
      const j = await daApi('register', {}, fd);
      closeModal(); toast(j.message + ' — ' + j.data.document_no); loadStats(); loadList();
    } catch (er) { fail(er); btn.disabled = false; }
  };
}
function regFile(inp) { const f = inp.files[0]; Q('#rg-drop').classList.toggle('has', !!f); Q('#rg-fn').textContent = f ? f.name + ' · ' + bytes(f.size) : 'Choose the original document *'; }
// only the fields that make sense for the chosen category
function regAdapt() {
  const dir = (Q('#da-reg input[name=direction]:checked') || {}).value || 'internal', show = (id, on, d = 'block') => { const el = Q('#' + id); if (el) el.style.display = on ? d : 'none'; };
  show('rg-from', dir === 'incoming', 'contents'); show('rg-fromdept', dir !== 'incoming', 'contents'); show('rg-to', dir === 'outgoing', 'contents'); show('rg-recv', dir === 'incoming');
  Q('#rg-refhint').textContent = dir === 'outgoing' ? 'Created automatically when the letter is approved.' : dir === 'incoming' ? "Sender's reference. Left blank, one is generated." : 'Left blank, one is generated.';
}
async function newOrg(field) {
  const name = (prompt('Name of the new organization') || '').trim(); if (!name) return;
  try {
    const o = (await daApi('org_save', {}, {action: 'org_save', name})).data;
    if (!LK.organizations.some(x => x.id == o.id)) LK.organizations.push(o);
    document.querySelectorAll('#da-reg select[name$=organization_id]').forEach(sel => sel.add(new Option(o.name, o.id)));
    Q('#da-reg [name=' + field + ']').value = o.id; toast('Organization saved');
  } catch (e) { fail(e); }
}

// ---------- document drawer ----------
const kv = (l, v, full) => `<div${full ? ' class="full"' : ''}><dt>${l}</dt><dd${v ? '' : ' class="nil"'}>${v ? esc(v) : '—'}</dd></div>`;
const sec = (icon, title, inner, right = '') => `<div class="da-sec"><h4><i class="fas fa-${icon}"></i>${title}<span style="margin-left:auto;">${right}</span></h4><div class="in">${inner}</div></div>`;
const menuBtn = (icon, text, fn, cls = '') => `<button class="${cls}" onclick="this.closest('details').open=false;${fn}"><i class="fas fa-${icon}"></i>${text}</button>`;

function drawerHtml(d) {
  const previewable = /\.(pdf|jpe?g|png|gif)$/i.test(d.file_name), steps = d.direction === 'outgoing' ? STEPS_OUT : STEPS_IN, idx = steps.indexOf(d.workflow_status);
  const integ = {ok: ['Checksum verified', 'green', 'shield-halved'], mismatch: ['FILE CHANGED — checksum mismatch', 'red', 'triangle-exclamation'], missing: ['File missing on server', 'red', 'triangle-exclamation'], none: ['No checksum (older record)', 'slate', 'shield']}[d.integrity];
  const tabs = [['overview', 'Overview', 'circle-info'], ['files', `Files <span class="n">${1 + d.attachments.length}</span>`, 'paperclip'], ['related', `Related <span class="n">${d.links.length + (d.case_documents ? d.case_documents.length - 1 : 0)}</span>`, 'link'], ['activity', 'Activity', 'clock-rotate-left']];
  const stOpts = steps.filter(s => s !== 'dispatched').map(s => `<option value="${s}"${s === d.workflow_status ? ' selected' : ''}>${lbl(s)}</option>`).join('');
  const banners = (d.overdue == 1 ? `<div class="banner t-red"><i class="fas fa-triangle-exclamation"></i><div><b>Overdue.</b> A response was required by ${fmtD(d.response_deadline)}.</div></div>` : '')
    + (d.legal_hold == 1 ? `<div class="banner t-red"><i class="fas fa-lock"></i><div><b>Legal hold.</b> This document cannot be deleted or disposed of until the hold is released.</div></div>` : '')
    + (d.integrity === 'mismatch' || d.integrity === 'missing' ? `<div class="banner t-red"><i class="fas fa-shield-halved"></i><div><b>Integrity warning.</b> ${integ[0]}. Restore the file from backup and tell the archive manager.</div></div>` : '')
    + (d.status === 'archived' ? `<div class="banner t-slate"><i class="fas fa-box-archive"></i><div><b>Archived.</b> Moved out of the working list on ${fmtD(d.archived_at)}. Restore it to edit.</div></div>` : '');
  const overview = `${sec('diagram-project', 'Workflow', `<div class="da-flow">${steps.map((s, i) => `<div class="st ${i < idx ? 'done' : i === idx ? 'now' : ''}"><div class="d">${i < idx ? '<i class="fas fa-check"></i>' : ''}</div>${lbl(s)}</div>`).join('')}</div>
      <div class="da-wf"><span class="lbl" style="margin:0;">Move to</span><select id="dd-status" class="field">${stOpts}</select><button class="btn sm primary" onclick="setStatus(${d.id})">Update status</button>
      ${d.direction === 'outgoing' && d.workflow_status === 'approved' ? `<button class="btn sm teal" onclick="dispatchDoc(${d.id})"><i class="fas fa-paper-plane"></i> Record dispatch</button>` : ''}
      ${d.direction === 'outgoing' && !d.can_approve ? '<span class="note">Approval needs the assigned officer or a director.</span>' : ''}</div>`)}
    ${sec('id-card', 'Registration', `<dl class="da-kv">${kv('Document ID', d.document_no)}${kv('Reference number', d.reference_no)}${kv('Type', TYPES[d.document_type])}${kv('Category', DIR[d.direction][0])}${kv('Subject', d.subject, 1)}
      ${kv('Description', d.description, 1)}${kv('Keywords', d.tags, 1)}${kv('Registered by', d.registered_by_name)}${kv('Registration department', d.registration_dept)}${kv('Date registered', fmtDT(d.created_at))}${kv('Case', d.case_no)}</dl>`)}
    ${sec('right-left', 'Origin and destination', `<dl class="da-kv">${kv('From', d.from_name)}${kv('To', d.to_name)}${kv('Origin department', d.origin_dept)}${kv('Recipient department', d.recipient_dept)}${kv('Sender', d.sender_name)}${kv('Recipient', d.recipient_name)}${kv('Destination department', d.responsible_dept)}</dl>`)}
    ${sec('calendar-days', 'Dates', `<dl class="da-kv">${kv('Document date', fmtD(d.document_date))}${kv('Date received', fmtD(d.received_date))}${kv('Date dispatched', fmtD(d.dispatched_date))}${kv('Effective date', fmtD(d.effective_date))}${kv('Expiry date', fmtD(d.expiry_date))}${kv('Response deadline', d.response_required == 1 ? fmtD(d.response_deadline) : 'Not required')}</dl>`)}
    ${sec('list-check', 'Purpose and action', `<dl class="da-kv">${kv('Purpose', d.purpose, 1)}${kv('Required action', d.action_required, 1)}${kv('Assigned department', d.assigned_department)}${kv('Responsible officer', d.assigned_officer)}${kv('Priority', lbl(d.priority))}${kv('Remarks', d.remarks, 1)}</dl>`)}
    ${sec('box-archive', 'Classification and retention', `<dl class="da-kv">${kv('Archive classification', d.archive_class)}${kv('Retention', d.retention_category ? lbl(d.retention_category) : '')}${kv('Retain until', d.retention_until ? fmtD(d.retention_until) : (d.retention_category === 'permanent' ? 'Permanent' : ''))}${kv('Legal hold', d.legal_hold == 1 ? 'Yes' : 'No')}</dl>`)}`;
  const files = `${sec('file', 'Current version', `<div class="li">${ftype(d.file_extension)}<div class="main"><div class="t">${esc(d.file_name)}</div><div class="sub">v${d.current_version} · ${bytes(d.file_size)} · SHA-256 <span class="mono">${esc((d.checksum || '').slice(0, 12))}${d.checksum ? '…' : ''}</span></div></div><a href="${DA_API}&action=download&id=${d.id}">Download</a></div>`)}
    ${sec('code-branch', 'Version history', d.versions.map(x => `<div class="li"><div class="ico t-blue">v${x.version_number}</div><div class="main"><div class="t">${esc(x.file_name)}</div><div class="sub">${fmtDT(x.created_at)} · ${esc(x.by_name || '')}${x.change_notes ? ' · ' + esc(x.change_notes) : ''}</div></div><a href="${DA_API}&action=download&id=${d.id}&v=${x.version_number}">Download</a></div>`).join(''),
      `<button class="btn sm" onclick="newVersion(${d.id})"><i class="fas fa-upload"></i> New version</button>`)}
    ${sec('paperclip', 'Attachments', d.attachments.map(a => `<div class="li">${ftype(a.file_name.split('.').pop())}<div class="main"><div class="t">${esc(a.file_name)}</div><div class="sub">${bytes(a.file_size)} · ${fmtD(a.created_at)}</div></div>${a.kind === 'proof' ? pill('Proof of dispatch', 'teal') : ''}${confPill(a.confidentiality)}<a href="${DA_API}&action=download&id=${d.id}&att=${a.id}">Download</a></div>`).join('') || '<div class="none">No attachments.</div>',
      `<button class="btn sm" onclick="addAttachment(${d.id})"><i class="fas fa-plus"></i> Attach file</button>`)}`;
  const related = `${sec('link', 'Linked documents', d.links.map(l => `<div class="li link" onclick="openDoc(${l.id})"><div class="ico t-${DIR[l.direction][2]}"><i class="fas fa-${DIR[l.direction][1]}"></i></div><div class="main"><div class="t">${esc(l.title)}</div><div class="sub"><span class="mono">${esc(l.document_no)}</span> · ${esc(lbl(l.relation))}</div></div><i class="fas fa-chevron-right go"></i></div>`).join('') || '<div class="none">No linked documents.</div>',
      `<button class="btn sm" onclick="linkDoc(${d.id})"><i class="fas fa-plus"></i> Link</button>`)}
    ${d.case_documents ? sec('folder-tree', 'Case ' + esc(d.case_no), `<ul class="tl">${d.case_documents.map(c => `<li class="t-${STATUS_TONE[c.workflow_status] || 'blue'}" style="cursor:pointer;" onclick="openDoc(${c.id})"><div class="when">${fmtDT(c.created_at)} · ${esc(DIR[c.direction][0])}</div><div class="what"><b>${esc(c.title)}</b>${c.id == d.id ? ' <span class="note">(this document)</span>' : ''}</div></li>`).join('')}</ul>`) : ''}`;
  const activity = `${sec('share', 'Forwarding', d.forwards.map(f => `<div class="li"><div class="ico t-violet"><i class="fas fa-share"></i></div><div class="main"><div class="t">${esc(f.to_user || f.to_department || '')}</div><div class="sub">${fmtDT(f.created_at)} · by ${esc(f.by_name || '')}${f.instruction ? ' — ' + esc(f.instruction) : ''}</div></div></div>`).join('') || '<div class="none">Not forwarded yet.</div>',
      `<button class="btn sm" onclick="forwardDoc(${d.id})"><i class="fas fa-share"></i> Forward</button>`)}
    ${sec('clock-rotate-left', 'Audit trail', `<ul class="tl hist">${d.history.map(h => `<li class="t-${{register: 'green', download: 'blue', print: 'blue', delete: 'red', hold: 'red', status: 'violet', forward: 'violet'}[h.action] || 'slate'}"><div class="when">${fmtDT(h.created_at)}</div><div class="what"><b>${esc(lbl(h.action))}</b> · ${esc(h.user_name || 'system')}${h.detail ? ` <span class="note">${esc(h.detail)}</span>` : ''}</div></li>`).join('')}</ul>`)}`;
  const panes = {overview, files, related, activity};
  return `<div class="da-dh"><div class="top"><div style="min-width:0;"><div class="mono doc-id">${esc(d.document_no)}${d.reference_no ? ` <span class="sub">· Ref ${esc(d.reference_no)}</span>` : ''}</div><h3>${esc(d.title)}</h3>
      <div class="pills">${statusPill(d)}${dirPill(d.direction)}${confPill(d.confidentiality)}${d.priority !== 'normal' ? pill(lbl(d.priority), PRIO_TONE[d.priority], 'flag') : ''}${d.legal_hold == 1 ? pill('Legal hold', 'red', 'lock') : ''}${d.status === 'archived' ? pill('Archived', 'slate', 'box-archive') : ''}${pill(integ[0], integ[1], integ[2])}</div></div>
      <button class="x" onclick="closeModal()" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
    <div class="da-tools2"><a class="btn primary" href="${DA_API}&action=download&id=${d.id}"><i class="fas fa-download"></i> Download</a>
      <a class="btn" target="_blank" href="${DA_API}&action=view&print=1&id=${d.id}"><i class="fas fa-print"></i> Print</a>
      <button class="btn" onclick="editDoc(${d.id})"><i class="fas fa-pen"></i> Edit details</button><button class="btn" onclick="forwardDoc(${d.id})"><i class="fas fa-share"></i> Forward</button>
      ${d.direction === 'incoming' ? `<button class="btn" onclick="replyTo(${d.id},'outgoing')"><i class="fas fa-reply"></i> Prepare response</button>` : ''}${d.direction === 'outgoing' ? `<button class="btn" onclick="replyTo(${d.id},'incoming')"><i class="fas fa-reply-all"></i> Register acknowledgement</button>` : ''}
      <details class="more"><summary class="btn"><i class="fas fa-ellipsis"></i> More</summary><div class="menu">${menuBtn('code-branch', 'Upload new version', `newVersion(${d.id})`)}${menuBtn('paperclip', 'Attach a file', `addAttachment(${d.id})`)}${menuBtn('link', 'Link a related document', `linkDoc(${d.id})`)}
        <hr>${d.can_hold ? menuBtn('lock', d.legal_hold == 1 ? 'Release legal hold' : 'Place legal hold', `holdDoc(${d.id},${d.legal_hold == 1 ? 0 : 1})`) : ''}${menuBtn('box-archive', d.status === 'archived' ? 'Restore from archive' : 'Move to archive', `docState(${d.id},'${d.status === 'archived' ? 'restore' : 'archive'}')`)}
        ${menuBtn('trash', d.can_delete ? 'Delete document' : 'Request deletion', `delDoc(${d.id},${d.can_delete ? 1 : 0})`, 'danger')}</div></details></div>
    <div class="tabs" id="dd-tabs" style="border-bottom:0;margin-bottom:-1px;">${tabs.map(([k, t, i]) => `<button class="tab${DT === k ? ' on' : ''}" data-t="${k}" onclick="drawerTab('${k}')"><i class="fas fa-${i}"></i>${t}</button>`).join('')}</div></div>
  <div class="da-db"><div id="dd-banners">${banners}</div><div class="da-grid${previewable ? '' : ' one'}">
    ${previewable ? `<div class="da-preview"><div class="da-sec" style="overflow:hidden;"><h4><i class="fas fa-eye"></i>Preview</h4><iframe title="Document preview" src="${DA_API}&action=view&preview=1&id=${d.id}"></iframe></div></div>` : ''}
    <div>${Object.entries(panes).map(([k, h]) => `<div class="dd-pane" data-p="${k}" style="display:${DT === k ? 'block' : 'none'};">${h}</div>`).join('')}</div></div></div>`;
}
function drawerTab(k) {
  DT = k; document.querySelectorAll('#dd-tabs .tab').forEach(t => t.classList.toggle('on', t.dataset.t === k));
  document.querySelectorAll('.dd-pane').forEach(p => p.style.display = p.dataset.p === k ? 'block' : 'none');
}
async function openDoc(id) {
  let d;
  try { d = (await daApi('get', {id})).data; } catch (e) { return fail(e); }
  loadStats();
  const drawer = Q('#da-modal-host .da-drawer');
  if (drawer && drawer.dataset.id == id) {   // refresh in place: keep scroll position and tab
    const sc = drawer.querySelector('.da-db'), top = sc ? sc.scrollTop : 0; drawer.innerHTML = drawerHtml(d); drawer.querySelector('.da-db').scrollTop = top; return;
  }
  DT = 'overview';
  const ov = openLayer('#da-modal-host', '', `<aside class="da-drawer" data-id="${id}" role="dialog" aria-label="Document details">${drawerHtml(d)}</aside>`);
}
const reopen = id => { toast('Saved'); loadStats(); loadList(); openDoc(id); };
async function setStatus(id) {
  try { const j = await daApi('status', {}, {action: 'status', id, status: Q('#dd-status').value}); toast(j.message); loadList(); openDoc(id); } catch (e) { fail(e); }
}
function dispatchDoc(id) {
  ask('Record dispatch', [['dispatched_date', 'Date dispatched', 'date', today()], ['recipient_name', 'Received by / recipient name', 'text'], ['proof', 'Proof of dispatch or acknowledgement (optional)', 'file']],
    async fd => { fd.append('id', id); await post('dispatch', fd); closeDialog(); reopen(id); }, 'Record dispatch', 'The letter is marked as sent and the date is stored.');
}
function editDoc(id) {
  daApi('get', {id}).then(({data: d}) => ask('Edit details', [['title', 'Title', 'text', d.title], ['reference_no', 'Reference number', 'text', d.reference_no], ['subject', 'Subject', 'text', d.subject], ['description', 'Description', 'textarea', d.description],
    ['tags', 'Keywords', 'text', d.tags], ['document_type', 'Type', 'select', opts(Object.entries(TYPES), d.document_type)], ['confidentiality', 'Confidentiality', 'select', opts(Object.entries(CONF), d.confidentiality)],
    ['priority', 'Priority', 'select', opts(PRIOS, d.priority)], ['response_deadline', 'Response deadline', 'date', (d.response_deadline || '').slice(0, 10)], ['remarks', 'Remarks', 'textarea', d.remarks]],
    async fd => { const b = Object.fromEntries(fd); b.id = id; b.action = 'update'; await daApi('update', {}, b); closeDialog(); reopen(id); }, 'Save changes', 'Every change is written to the audit trail.')).catch(fail);
}
function newVersion(id) { ask('Upload new version', [['file', 'New file', 'file'], ['notes', 'What changed?', 'text']], async fd => { fd.append('id', id); await post('new_version', fd); closeDialog(); reopen(id); }, 'Upload', 'The previous version is kept and stays downloadable.'); }
function addAttachment(id) { ask('Attach a file', [['file', 'File', 'file'], ['confidentiality', 'Confidentiality', 'select', opts(Object.entries(CONF), 'internal')]], async fd => { fd.append('id', id); await post('attach', fd); closeDialog(); reopen(id); }, 'Attach'); }
function forwardDoc(id) {
  ask('Forward document', [['department_id', 'Department', 'select', deptOpts('', '— choose —')], ['user_id', 'Responsible officer (optional)', 'select', userOpts('', '', '— none —')], ['instruction', 'Instruction', 'textarea']],
    async fd => { const b = Object.fromEntries(fd); b.id = id; b.action = 'forward'; await daApi('forward', {}, b); closeDialog(); reopen(id); }, 'Forward', 'The officer is notified.');
}
function linkDoc(id) {
  daApi('list', {limit: 100}).then(({data}) => ask('Link a related document', [['related_id', 'Document', 'select', opts(data.documents.filter(x => x.id != id).map(x => [x.id, x.document_no + ' — ' + x.title]), '', '— choose —')],
    ['relation', 'Relationship', 'select', opts([['related', 'Related'], ['response', 'Response'], ['acknowledgement', 'Acknowledgement'], ['attachment_of', 'Annex'], ['supersedes', 'Supersedes']])]],
    async fd => { const b = Object.fromEntries(fd); b.id = id; b.action = 'link'; await daApi('link', {}, b); closeDialog(); reopen(id); }, 'Link')).catch(fail);
}
async function replyTo(id, dir) { try { const d = (await daApi('get', {id})).data; closeModal(); setTimeout(() => openRegister(dir, d), 60); } catch (e) { fail(e); } }
function holdDoc(id, on) { daApi('hold', {}, {action: 'hold', id, on}).then(j => { toast(j.message); loadList(); openDoc(id); }).catch(fail); }
function docState(id, act) { daApi(act, {}, {action: act, id}).then(j => { toast(j.message); closeModal(); loadStats(); loadList(); }).catch(fail); }
function delDoc(id, isAdmin) {
  ask(isAdmin ? 'Delete document' : 'Request deletion', [['reason', 'Reason', 'textarea']], async fd => { const b = Object.fromEntries(fd); b.id = id; b.action = 'delete'; const j = await daApi('delete', {}, b); closeDialog(); closeModal(); toast(j.message); loadStats(); loadList(); },
    isAdmin ? 'Delete' : 'Send request', 'Documents under retention or legal hold cannot be deleted.');
}

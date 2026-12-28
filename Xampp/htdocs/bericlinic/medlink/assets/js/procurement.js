// assets/js/procurement.js — engine for every Procurement & Supplier form: list, editor (form + live A4 preview), save, print.
// Form definitions live in procurement-forms.js (PR_FORMS[sub]). Globals set by procurement.php: PR_SUB, PR_API, PR_USER.
const prEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const prFmtDate = s => { s = String(s || '').slice(0, 10); const [y, m, d] = s.split('-'); return d ? `${d}/${m}/${y}` : s; };
const prMoney = n => (Math.round((Number(n) || 0) * 100) / 100).toLocaleString('en-US', {maximumFractionDigits: 2});
const prToday = () => { const d = new Date(); return new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const prAddDays = (s, n) => { const d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + n); return new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const prDots = n => '<span style="color:#444;">' + '.'.repeat(n) + '</span>';
const PR_INPUT = 'width:100%;padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;box-sizing:border-box;';

async function prApi(action, params = {}, body = null) {
  const qs = Object.entries(params).map(([k, v]) => '&' + k + '=' + encodeURIComponent(v)).join('');
  const r = await fetch(PR_API + '&action=' + action + qs, body === null ? {credentials: 'same-origin'}
    : {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)});
  const j = await r.json().catch(() => ({success: false, message: 'Server error'}));
  if (!j.success) throw new Error(j.message || 'Request failed');
  return j.data;
}

// ---------- state ----------
let F = null;            // active form definition
let V = {};              // field values
let cur = {id: 0, doc_no: '', status: 'draft', proc_ref: ''};
let hs = {};             // hospital settings (letterhead)
let altMode = false;     // preview shows F.alt (e.g. notification letter) instead of the main document
let prLocked = false;    // final documents open read-only

// ---------- list ----------
const prIsSup = () => F && F.store === 'supplier';
function prSupTable(rows) {
  const st = {active: '#d1fae5', inactive: '#e5e7eb', suspended: '#fef3c7', blacklisted: '#fee2e2'};
  return rows.length ? rows.map(s => { const d = prDocStatus(s.documents); return `<tr style="border-top:1px solid var(--gray-100);">
    <td style="padding:10px 14px;font-weight:600;">${prEsc(s.supplier_code)}</td><td style="padding:10px 14px;">${prEsc(s.company_name)}</td><td style="padding:10px 14px;">${prEsc(s.supplier_type || '')}</td>
    <td style="padding:10px 14px;">${prEsc(s.tax_id || '')}</td><td style="padding:10px 14px;">${prEsc(s.category || '')}</td><td style="padding:10px 14px;">${prEsc(s.contact_person || '')}</td>
    <td style="padding:10px 14px;">${prEsc(s.phone || '')}</td><td style="padding:10px 14px;">${prEsc(s.email || '')}</td>
    <td style="padding:10px 14px;font-size:11px;color:${d.color};">${prEsc(d.text)}</td>
    <td style="padding:10px 14px;"><span style="padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;background:${st[s.status] || '#e5e7eb'};">${prEsc(s.status)}</span></td>
    <td style="padding:10px 14px;white-space:nowrap;"><button onclick="prOpen(${s.id})" style="padding:4px 10px;border:1px solid var(--gray-200);background:white;border-radius:5px;cursor:pointer;font-size:12px;">Edit</button>
      <button onclick="prSupDelete(${s.id})" style="padding:4px 10px;border:1px solid #fecaca;color:#dc2626;background:white;border-radius:5px;cursor:pointer;font-size:12px;">Delete</button></td></tr>`; }).join('')
    : '<tr><td colspan="11" style="padding:40px;text-align:center;color:var(--gray-400);">No suppliers yet. Click “Add supplier”.</td></tr>';
}
async function prLoad() {
  const tb = document.getElementById('pr-tbody');
  const q = document.getElementById('pr-search').value.trim();
  try {
    if (prIsSup()) { tb.innerHTML = prSupTable(await prApi('suppliers', {q, limit: 500})); return; }
    const rows = await prApi('list', {type: PR_SUB, q});
    tb.innerHTML = rows.length ? rows.map(d => `<tr style="border-top:1px solid var(--gray-100);">
      <td style="padding:10px 14px;font-weight:600;">${prEsc(d.doc_no)}</td><td style="padding:10px 14px;">${prEsc(d.proc_ref)}</td>
      <td style="padding:10px 14px;">${prEsc(d.supplier_name)}${d.docs ? ` <span style="font-size:11px;color:${d.docs.color};">${prEsc(d.docs.text)}</span>` : ''}</td>
      <td style="padding:10px 14px;">${prEsc(d.title)}</td>
      <td style="padding:10px 14px;text-align:right;">${d.amount === '' ? '' : prMoney(d.amount)}</td>
      <td style="padding:10px 14px;">${prFmtDate(d.doc_date)}</td>
      <td style="padding:10px 14px;"><span style="padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;background:${d.status === 'final' || d.status === 'active' ? '#d1fae5' : d.status === 'draft' ? '#fef3c7' : '#fee2e2'};">${prEsc(d.status)}</span></td>
      <td style="padding:10px 14px;white-space:nowrap;">
        <button onclick="prOpen(${d.id})" style="padding:4px 10px;border:1px solid var(--gray-200);background:white;border-radius:5px;cursor:pointer;font-size:12px;">${d.status === 'draft' || d._sup ? 'Edit' : 'View'}</button>
        ${d.status === 'draft' ? `<button onclick="prDelete(${d.id})" style="padding:4px 10px;border:1px solid #fecaca;color:#dc2626;background:white;border-radius:5px;cursor:pointer;font-size:12px;">Delete</button>` : ''}
      </td></tr>`).join('')
      : '<tr><td colspan="8" style="padding:40px;text-align:center;color:var(--gray-400);">Nothing here yet. Click “New”.</td></tr>';
  } catch (e) {
    tb.innerHTML = `<tr><td colspan="8" style="padding:40px;text-align:center;color:var(--danger-color);">${prEsc(e.message)}</td></tr>`;
  }
}

async function prSupDelete(id) {
  if (!confirm('Delete this supplier and its uploaded documents?')) return;
  try { await prApi('supplier_delete', {id}, {}); prLoad(); } catch (e) { alert(e.message); }
}
async function prDelete(id) {
  if (!confirm('Delete this draft?')) return;
  try { await prApi('delete', {id}, {}); prLoad(); } catch (e) { alert(e.message); }
}

// ---------- supplier documents ----------
const PR_SUP_DOCS = [['registration', 'Business Registration Certificate'], ['rssb', 'RSSB Certificate'], ['tax_clearance', 'Tax Clearance Certificate'], ['bank', 'Bank account confirmation']];
function prDocList(raw) { try { return typeof raw === 'string' ? JSON.parse(raw || '{}') : (raw || {}); } catch (e) { return {}; } }
function prDocState(d) {   // -> Missing | Valid | Expiring | Expired
  if (!d || !d.ok) return 'Missing';
  if (!d.expiry) return 'Valid';
  const t = prToday();
  return d.expiry < t ? 'Expired' : d.expiry <= prAddDays(t, 30) ? 'Expiring' : 'Valid';
}
function prDocStatus(raw) {   // short summary for lists / pickers
  const docs = prDocList(raw), st = PR_SUP_DOCS.map(([k]) => prDocState(docs[k]));
  const bad = st.filter(s => s === 'Expired').length, miss = st.filter(s => s === 'Missing').length, soon = st.filter(s => s === 'Expiring').length;
  if (bad) return {text: bad + ' document(s) expired', color: '#dc2626'};
  if (miss) return {text: miss + ' document(s) missing', color: '#d97706'};
  if (soon) return {text: soon + ' expiring soon', color: '#d97706'};
  return {text: 'documents OK', color: '#059669'};
}

// ---------- autocomplete (suppliers, items) ----------
function prSearchBox(input, fetcher, label, onPick, onBlur) {
  let dd = input.parentElement.querySelector('.pr-dd');
  if (!dd) {
    input.parentElement.style.position = 'relative';
    dd = document.createElement('div'); dd.className = 'pr-dd';
    dd.style.cssText = 'display:none;position:absolute;top:100%;left:0;right:0;background:white;border:1px solid var(--gray-200);border-radius:6px;max-height:200px;overflow-y:auto;z-index:100;box-shadow:0 4px 12px rgba(0,0,0,.1);margin-top:2px;';
    input.parentElement.appendChild(dd);
  }
  let t;
  const run = () => {
    clearTimeout(t);
    t = setTimeout(async () => {
      const q = input.value.trim();
      try {
        const rows = await fetcher(q);
        dd.innerHTML = rows.length ? rows.map((r, i) => `<div data-i="${i}" style="padding:8px 10px;cursor:pointer;font-size:12px;border-bottom:1px solid var(--gray-100);">${label(r)}</div>`).join('')
          : '<div style="padding:8px 10px;font-size:12px;color:var(--gray-400);">No match</div>';
        dd.style.display = 'block';
        dd.querySelectorAll('[data-i]').forEach(el => el.onmousedown = ev => { ev.preventDefault(); dd.style.display = 'none'; onPick(rows[+el.dataset.i]); });
      } catch (e) { dd.style.display = 'none'; }
    }, 200);
  };
  input.addEventListener('input', run);
  input.addEventListener('focus', run);   // opens the list straight away: the user picks, not types
  input.addEventListener('blur', () => setTimeout(() => { dd.style.display = 'none'; onBlur && onBlur(); }, 180));
}
const prSupLabel = s => `<strong>${prEsc(s.company_name)}</strong> <span style="color:var(--gray-500);">${prEsc(s.supplier_code)}${s.tax_id ? ' · TIN ' + prEsc(s.tax_id) : ''}</span>${s.status !== 'active' ? ` <span style="color:#dc2626;">(${prEsc(s.status)})</span>` : ''}`;
const prFindSup = q => prApi('suppliers', {q});
const prFindItem = q => prApi('items', {q});

/** Validates a picked supplier: blocks suspended/blacklisted ones, warns about expired papers. Returns false when blocked. */
function prCheckSupplier(s) {
  if (s.status !== 'active') { alert(`${s.company_name} is ${s.status} and cannot be used for procurement.`); return false; }
  const ds = prDocStatus(s.documents);
  if (ds.color === '#dc2626') alert(`Warning: ${s.company_name} has ${ds.text}. Update the supplier record before awarding.`);
  return true;
}

// ---------- supplier PDF documents ----------
let prPending = {};   // doc key -> File chosen but not uploaded yet (uploaded right after the supplier is saved)
function prDocPick(k, el) {
  const f = el.files[0]; delete prPending[k]; if (!f) return;
  if (!/\.pdf$/i.test(f.name) || (f.type && f.type !== 'application/pdf')) { alert('Only PDF files are accepted.'); el.value = ''; return; }
  if (f.size > 10 * 1024 * 1024) { alert('The PDF is larger than 10 MB.'); el.value = ''; return; }
  prPending[k] = f;
}
async function prUploadDoc(id, k, file, expiry) {
  const fd = new FormData(); fd.append('supplier_id', id); fd.append('doc', k); fd.append('file', file); fd.append('expiry', expiry || '');
  const j = await (await fetch(PR_API + '&action=supplier_doc_upload', {method: 'POST', credentials: 'same-origin', body: fd})).json().catch(() => ({success: false, message: 'Upload failed'}));
  if (!j.success) throw new Error(j.message);
  return j.data;
}
async function prDocRemove(k) {
  if (!confirm('Remove this document?')) return;
  const fd = new FormData(); fd.append('supplier_id', cur.id); fd.append('doc', k);
  const j = await (await fetch(PR_API + '&action=supplier_doc_remove', {method: 'POST', credentials: 'same-origin', body: fd})).json();
  if (!j.success) { alert(j.message); return; }
  V['doc_' + k] = 0; V['doc_' + k + '_name'] = ''; prRenderForm();
}

// ---------- editor ----------
async function prOpen(id) {
  prLocked = false; altMode = false; prPending = {};
  if (!hs.hospital_name) { try { hs = await (await fetch(PR_API.replace('procurement/procurement', 'settings/hospital'), {credentials: 'same-origin'})).json().then(j => j.data || {}); } catch (e) {} }
  V = {}; cur = {id: 0, doc_no: '', status: 'draft', proc_ref: '', next: null};
  F.fields.forEach(f => { if (f.def !== undefined) V[f.key] = typeof f.def === 'function' ? f.def() : f.def; });
  if (id) {
    try {
      if (F.store === 'supplier') {
        const s = await prApi('supplier_get', {id});
        Object.assign(V, s); V.documents = prDocList(s.documents); PR_SUP_DOCS.forEach(([k]) => { V['doc_' + k] = V.documents[k]?.ok ? 1 : 0; V['doc_' + k + '_name'] = V.documents[k]?.name || ''; V['doc_' + k + '_exp'] = V.documents[k]?.expiry || ''; }); cur = {id: s.id, doc_no: s.supplier_code, status: s.status, proc_ref: ''};
      } else {
        const d = await prApi('get', {id});
        Object.assign(V, d.data); cur = {id: d.id, doc_no: d.doc_no, status: d.status, proc_ref: d.proc_ref};
        V.doc_date = d.doc_date || V.doc_date; V.proc_ref = d.proc_ref;
        prLocked = d.status !== 'draft';
      }
    } catch (e) { alert(e.message); return; }
  } else {
    try { cur.next = await prApi('next_no', {type: F.store === 'supplier' ? 'supplier' : F.type}); } catch (e) {}
    if (F.store === 'supplier') V.supplier_code = cur.next?.doc_no || '';
    if (F.init) { try { await F.init(V); } catch (e) {} }
  }
  prLayout();
  document.getElementById('pr-editor').style.display = 'flex';
  prRenderForm(); F.calc && F.calc(V); prPreview();
}

function prLayout() {
  const sup = prIsSup(), ed = document.getElementById('pr-editor');
  ed.style.background = sup ? 'rgba(15,23,42,.55)' : '#f1f5f9';
  // document forms: form on the left, A4 preview on the right; supplier form: one centered card
  document.getElementById('pr-grid').style.cssText = sup ? 'flex:1;min-height:0;display:flex;justify-content:center;align-items:flex-start;padding:24px;overflow:auto;'
    : 'flex:1;min-height:0;display:grid;grid-template-columns:minmax(340px,440px) 1fr;grid-template-rows:minmax(0,1fr);gap:16px;padding:16px;overflow:hidden;';
  document.getElementById('pr-formcard').style.cssText = sup ? 'background:white;border-radius:12px;padding:22px;width:760px;max-width:100%;' : 'background:white;border-radius:10px;padding:16px;overflow-y:auto;';
  document.getElementById('pr-previewwrap').style.display = sup ? 'none' : '';
  document.getElementById('pr-title').textContent = sup ? (cur.id ? 'Edit supplier' : 'Add supplier') : F.title;
  ['pr-btn-print'].forEach(i => document.getElementById(i).style.display = sup ? 'none' : '');
}
function prClose() { document.getElementById('pr-editor').style.display = 'none'; prLoad(); }

function prFieldHtml(f) {
  if (f.type === 'section') return `<div style="grid-column:1/-1;font-size:12px;font-weight:700;color:var(--primary-color);text-transform:uppercase;border-bottom:1px solid var(--gray-200);padding-bottom:4px;margin-top:6px;">${prEsc(f.label)}</div>`;
  const id = 'prf-' + f.key, val = prEsc(V[f.key] ?? ''), dis = prLocked || f.readonly ? 'disabled' : '';
  let input;
  switch (f.type) {
    case 'select': {
      const opts = typeof f.options === 'function' ? f.options(V) : f.options;
      input = `<select id="${id}" ${dis} onchange="prSet('${f.key}',this.value)" style="${PR_INPUT}"><option value="">—</option>${opts.map(o => `<option ${V[f.key] === o ? 'selected' : ''}>${prEsc(o)}</option>`).join('')}</select>`; break;
    }
    case 'ref':   // pick the earlier document of the procurement file; everything known is autofilled
      input = `<select id="${id}" ${dis || (cur.id ? 'disabled' : '')} onchange="prPickRef('${f.key}',this.value)" style="${PR_INPUT}"><option value="">Loading…</option></select>`; break;
    case 'apiselect': input = `<select id="${id}" ${dis} onchange="prApiSel('${f.key}',this)" style="${PR_INPUT}"><option value="">Loading…</option></select>`; break;
    case 'textarea':
      input = `<textarea id="${id}" rows="${f.rows || 3}" ${dis} oninput="prSet('${f.key}',this.value)" style="${PR_INPUT}resize:vertical;">${val}</textarea>`; break;
    case 'check':
      input = `<label style="display:flex;align-items:center;gap:6px;font-size:13px;"><input id="${id}" type="checkbox" ${dis} ${V[f.key] ? 'checked' : ''} onchange="prSet('${f.key}',this.checked?1:0)"> ${prEsc(f.text || 'Yes')}</label>`; break;
    case 'rows': case 'scorecards': input = `<div id="${id}"></div>`; break;
    case 'docfile': {   // required supplier document: upload a PDF (stored in uploads/suppliers/<id>/)
      const k = f.key.slice(4), name = V[f.key + '_name'], has = V[f.key];
      input = `<div style="font-size:12px;">${has ? `<div style="margin-bottom:4px;color:#059669;"><i class="fas fa-file-pdf"></i> ${prEsc(name || 'PDF uploaded')}
          ${cur.id ? ` · <a href="${PR_API}&action=supplier_doc_file&supplier_id=${cur.id}&doc=${k}" target="_blank">View</a> · <a href="#" onclick="prDocRemove('${k}');return false;" style="color:#dc2626;">Remove</a>` : ''}</div>`
          : '<div style="margin-bottom:4px;color:#d97706;">Not uploaded</div>'}
        <input id="${id}" type="file" accept="application/pdf,.pdf" onchange="prDocPick('${k}',this)" style="font-size:12px;"></div>`; break;
    }
    case 'supplier':
      input = `<div><input id="${id}" value="${val}" ${dis} autocomplete="off" placeholder="Type to search suppliers…" style="${PR_INPUT}"></div>`; break;
    default:
      input = `<input id="${id}" type="${f.type || 'text'}" value="${val}" ${dis || (f.calc ? 'disabled' : '')} ${f.type === 'number' ? 'step="any" min="0"' : ''} oninput="prSet('${f.key}',this.value)" style="${PR_INPUT}${f.calc || f.readonly ? 'background:var(--gray-50);' : ''}">`;
  }
  const wide = f.full || ['textarea', 'rows', 'scorecards'].includes(f.type);
  return `<div${wide ? ' style="grid-column:1/-1;"' : ''}><label style="display:block;font-size:12px;font-weight:600;margin-bottom:3px;">${prEsc(f.label)}</label>${input}${f.hint ? `<div id="${id}-hint" style="font-size:11px;color:var(--gray-500);margin-top:2px;">${f.hint}</div>` : ''}</div>`;
}

function prRenderForm() {
  document.getElementById('pr-form').innerHTML = (F.banner ? '<div id="pr-banner" style="grid-column:1/-1;"></div>' : '') + F.fields.map(prFieldHtml).join('');
  F.fields.forEach(f => {
    if (f.type === 'rows') prRenderRows(f);
    if (f.type === 'scorecards') prRenderScorecards(f);
    if (f.type === 'ref') prFillRefOptions(f);
    if (f.type === 'apiselect') prFillApiSelect(f);
    if (f.type === 'supplier') document.getElementById('prf-' + f.key).addEventListener('input', e => { V[f.key] = e.target.value; V.supplier_id = null; prPreview(); });
    if (f.type === 'supplier') prSearchBox(document.getElementById('prf-' + f.key), prFindSup, prSupLabel, s => { if (prCheckSupplier(s)) { f.onPick ? f.onPick(V, s) : null; V[f.key] = s.company_name; prRenderForm(); prPreview(); } });
  });
  const lock = document.getElementById('pr-lockmsg');
  lock.style.display = prLocked ? 'block' : 'none';
  ['pr-btn-save', 'pr-btn-final'].forEach(i => document.getElementById(i).style.display = prLocked ? 'none' : '');
  if (F.store === 'supplier') { document.getElementById('pr-btn-final').style.display = 'none'; document.getElementById('pr-btn-save').innerHTML = '<i class="fas fa-save"></i> Save'; }
  document.getElementById('pr-btn-alt').style.display = F.alt ? '' : 'none';
  if (F.store === 'supplier') document.getElementById('pr-btn-save').innerHTML = '<i class="fas fa-save"></i> Save';
  if (F.alt) document.getElementById('pr-btn-alt').innerHTML = `<i class="fas fa-envelope"></i> ${altMode ? 'Back to evaluation' : prEsc(F.alt.label)}`;
  if (F.banner) F.banner(V, cur).then(h => { const b = document.getElementById('pr-banner'); if (b) b.innerHTML = h; }).catch(() => {});
}

function prSet(k, val) {
  V[k] = val;
  F.calc && F.calc(V);
  F.fields.filter(f => f.calc).forEach(f => { const el = document.getElementById('prf-' + f.key); if (el) el.value = V[f.key] ?? ''; });
  prRows.forEach(f => prRefreshRowTotals(f));
  prUpdateScorecards();
  prPreview();
}

// rows (item lists, score tables)
let prRows = [];
function prRenderRows(f) {
  if (!prRows.includes(f)) prRows.push(f);
  const rows = V[f.key] = V[f.key] || (f.fixed ? f.fixed.map(x => ({...x})) : [f.newRow ? f.newRow() : {}]);
  const el = document.getElementById('prf-' + f.key);
  const dis = prLocked ? 'disabled' : '';
  el.innerHTML = `<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:var(--gray-50);">${f.cols.map(c => `<th style="padding:5px 6px;text-align:left;${c.w ? 'width:' + c.w + ';' : ''}">${prEsc(c.label)}</th>`).join('')}<th></th></tr></thead><tbody>
    ${rows.map((r, i) => `<tr>${f.cols.map(c => {
      const ro = c.calc || c.live || c.ro, v = c.calc ? c.calc(r, V) : c.live ? c.live(r, V, i) : (r[c.k] ?? '');
      if (c.type === 'select') return `<td style="padding:3px;"><select ${dis} onchange="prRowSet('${f.key}',${i},'${c.k}',this.value)" style="${PR_INPUT}padding:5px 6px;">${c.opts.map(o => `<option ${r[c.k] === o ? 'selected' : ''}>${prEsc(o)}</option>`).join('')}</select></td>`;
      if (c.type === 'check') return `<td style="padding:3px;text-align:center;"><input type="checkbox" ${dis} ${r[c.k] ? 'checked' : ''} onchange="prRowSet('${f.key}',${i},'${c.k}',this.checked?1:0)"></td>`;
      return `<td style="padding:3px;${c.type === 'item' || c.type === 'supplier' ? 'position:relative;' : ''}"><input data-rk="${f.key}-${i}-${c.k}" ${c.type === 'number' || c.calc ? 'type="number" step="any" min="0"' : c.type === 'date' ? 'type="date"' : ''} value="${prEsc(c.calc ? Math.round(v * 100) / 100 : v)}" ${ro || prLocked ? 'disabled' : ''} oninput="prRowSet('${f.key}',${i},'${c.k}',this.value)" style="${PR_INPUT}padding:5px 6px;${ro ? 'background:var(--gray-50);' : ''}"></td>`;
    }).join('')}<td style="padding:3px;">${f.fixed || prLocked ? '' : `<button onclick="prRowDel('${f.key}',${i})" style="border:none;background:none;color:#dc2626;cursor:pointer;">&times;</button>`}</td></tr>`).join('')}
    </tbody></table></div>${f.fixed || prLocked ? '' : `<button onclick="prRowAdd('${f.key}')" style="margin-top:6px;padding:5px 10px;border:1px dashed var(--gray-300);background:white;border-radius:5px;cursor:pointer;font-size:12px;">+ Add row</button>`}`;
  f.cols.forEach(c => {
    if (c.type !== 'item' && c.type !== 'supplier') return;
    rows.forEach((r, i) => {
      const inp = el.querySelector(`[data-rk="${f.key}-${i}-${c.k}"]`);
      if (!inp) return;
      if (c.type === 'item') prSearchBox(inp, prFindItem, it => `<strong>${prEsc(it.name)}</strong> <span style="color:var(--gray-500);">${prEsc(it.item_code)} · ${prEsc(it.uom || '')}</span>`,
        it => { r[c.k] = it.name; r.item_id = it.id; if (c.onPick) c.onPick(r, it); prRenderRows(f); prSet(f.key, V[f.key]); },
        () => { if (r[c.k] && !r.item_id) { r[c.k] = ''; inp.value = ''; prSet(f.key, V[f.key]); } });   // a typed name that was not picked is dropped
      else prSearchBox(inp, prFindSup, prSupLabel, s => { if (!prCheckSupplier(s)) return; r[c.k] = s.company_name; r.supplier_id = s.id; if (c.onPick) c.onPick(r, s); prRenderRows(f); prSet(f.key, V[f.key]); });
    });
  });
}
function prRefreshRowTotals(f) {   // update calculated cells without re-rendering (keeps focus)
  const el = document.getElementById('prf-' + f.key); if (!el) return;
  (V[f.key] || []).forEach((r, i) => f.cols.filter(c => c.calc || c.live).forEach(c => { const inp = el.querySelector(`[data-rk="${f.key}-${i}-${c.k}"]`); if (inp) inp.value = c.calc ? Math.round(c.calc(r, V) * 100) / 100 : c.live(r, V, i); }));
}
const prRowField = k => F.fields.find(f => f.key === k);
function prRowSet(k, i, c, val) {
  const f = prRowField(k), col = f.cols.find(x => x.k === c);
  const mx = col && (col.maxOf ? col.maxOf(V[k][i]) : col.max);
  if (mx !== undefined && val !== '') val = Math.max(0, Math.min(mx, Number(val)));
  if (col && col.type === 'item') delete V[k][i].item_id;   // a hand-typed name is no longer linked to an inventory item
  V[k][i][c] = val; prSet(k, V[k]);
}
function prRowAdd(k) { const f = prRowField(k); V[k].push(f.newRow()); F.calc && F.calc(V); prRenderForm(); prPreview(); }
function prRowDel(k, i) { const f = prRowField(k); V[k].splice(i, 1); if (!V[k].length) V[k].push(f.newRow()); if (k === 'bidders' && V.scoring) V.scoring.splice(i, 1); F.calc && F.calc(V); prRenderForm(); prPreview(); }

// scorecards: one card per bidder, one labelled input per criterion (readable in the narrow form pane)
function prRenderScorecards(f) {
  const el = document.getElementById('prf-' + f.key), rows = V[f.key] = V[f.key] || [], dis = prLocked ? 'disabled' : '';
  el._f = f;
  el.innerHTML = rows.map((r, i) => `<div style="border:1px solid var(--gray-200);border-radius:8px;padding:8px 10px;margin-bottom:8px;">
    <div style="display:flex;justify-content:space-between;font-weight:700;font-size:12px;margin-bottom:6px;"><span data-sc-name="${i}"></span><span>Total <span data-sc-total="${i}">0</span>/100</span></div>
    ${f.criteria.map(([label, max], c) => `<div style="display:flex;align-items:center;gap:8px;margin:3px 0;font-size:12px;">
      <span style="flex:1;">${prEsc(label)} <span style="color:var(--gray-500);">(max ${max})</span></span>
      <input data-rk="${f.key}-${i}-c${c + 1}" type="number" min="0" max="${max}" step="any" value="${prEsc(r['c' + (c + 1)] ?? '')}" ${dis} oninput="prScoreSet(${i},${c},this.value)" style="${PR_INPUT}width:70px;padding:4px 6px;text-align:right;"></div>`).join('')}</div>`).join('');
  prUpdateScorecards();
}
function prScoreSet(i, c, val) {
  const f = F.fields.find(x => x.type === 'scorecards'), max = f.criteria[c][1];
  if (val !== '') val = Math.max(0, Math.min(max, Number(val)));
  V[f.key][i]['c' + (c + 1)] = val;
  prSet(f.key, V[f.key]);
}
function prUpdateScorecards() {
  const f = F && F.fields.find(x => x.type === 'scorecards'); if (!f) return;
  (V[f.key] || []).forEach((r, i) => {
    const n = document.querySelector(`[data-sc-name="${i}"]`), t = document.querySelector(`[data-sc-total="${i}"]`);
    if (n) n.textContent = ((V.bidders || [])[i] || {}).name || 'Bidder ' + (i + 1);
    if (t) t.textContent = f.criteria.reduce((a, [, m], c) => a + Math.min(m, Number(r['c' + (c + 1)]) || 0), 0);
  });
}

// lists loaded from the server (stores, cash accounts): value = id, the shown text is kept next to it as <key>_name
async function prFillApiSelect(f) {
  const sel = document.getElementById('prf-' + f.key);
  try {
    const rows = await prApi(f.action);
    sel.innerHTML = '<option value="">— choose —</option>' + rows.map(r => `<option value="${prEsc(r.id)}" ${String(V[f.key]) === String(r.id) ? 'selected' : ''}>${prEsc(f.text(r))}</option>`).join('');
    sel._rows = rows;
  } catch (e) { sel.innerHTML = '<option value="">Could not load</option>'; }
}
function prApiSel(k, el) { V[k] = el.value; V[k + '_name'] = el.selectedOptions[0]?.textContent || ''; prSet(k, el.value); }

// source-document picker (ref fields)
let prRefCache = {};
async function prFillRefOptions(f) {
  const sel = document.getElementById('prf-' + f.key);
  try {
    const docs = (await prApi('list', {type: f.from.join(','), status: 'final', full: 1})).filter(d => !f.filter || f.filter(d));
    prRefCache[f.key] = docs;
    sel.innerHTML = '<option value="">— choose —</option>' + docs.map(d => `<option value="${prEsc(d.id)}" ${String(V[f.key]) === String(d.id) || (!V[f.key] && cur.proc_ref && d.proc_ref === cur.proc_ref) ? 'selected' : ''}>${prEsc(d.proc_ref)} · ${prEsc(d.title || d.supplier_name)} (${prEsc(d.doc_no)})</option>`).join('');
    if (!docs.length) sel.innerHTML = `<option value="">No finalized ${prEsc(f.fromLabel)} yet</option>`;
  } catch (e) { sel.innerHTML = '<option value="">Could not load</option>'; }
}
async function prPickRef(k, id) {
  const f = prRowField(k), d = (prRefCache[k] || []).find(x => String(x.id) === String(id));
  if (!d) return;
  V.proc_ref = d.proc_ref; V[k] = d.id;
  await f.onPick(V, d);
  prRenderForm(); prSet(k, d.id);
}

// ---------- preview ----------
function prHelpers() {
  const raw = k => String(V[k] ?? '').trim();
  return {
    V, raw, has: k => raw(k) !== '',
    v: (k, dots = 24) => raw(k) ? '<strong>' + prEsc(raw(k)).replace(/\n/g, '<br>') + '</strong>' : prDots(dots),
    d: (k, dots = 14) => raw(k) ? '<strong>' + prFmtDate(raw(k)) + '</strong>' : prDots(dots),
    money: n => '<strong>' + prMoney(n) + '</strong>',
    hosp: prEsc(hs.hospital_name || 'Healthcare Facility'),
    docNo: cur.doc_no || cur.next?.doc_no || '', procRef: V.proc_ref || cur.proc_ref || cur.next?.proc_ref || '',
    p: html => `<p style="text-align:justify;margin:0 0 9px;">${html}</p>`,
    line: (label, html) => `<div style="margin:3px 0;"><span>${label}</span> ${html}</div>`,
    table(cols, rows, foot = '') {
      const th = 'border:1px solid #333;padding:4px 6px;font-size:12px;';
      return `<table style="width:100%;border-collapse:collapse;margin:8px 0;"><thead><tr style="background:#f1f5f9;">${cols.map(c => `<th style="${th}text-align:${c.right ? 'right' : 'left'};${c.w ? 'width:' + c.w + ';' : ''}">${prEsc(c.label)}</th>`).join('')}</tr></thead>
        <tbody>${rows.map(r => `<tr>${cols.map(c => `<td style="${th}text-align:${c.right ? 'right' : 'left'};">${c.html ? c.html(r) : prEsc(r[c.k] ?? '')}</td>`).join('')}</tr>`).join('')}${foot}</tbody></table>`;
    },
    sign: (label, name) => `<div style="min-width:170px;"><div style="height:28px;border-bottom:1px solid #333;font-size:12px;padding-top:6px;">${name ? prEsc(name) : ''}</div><div style="font-size:11px;margin-top:2px;">${label}</div></div>`,
  };
}

function prFrame(title, body, sign) {
  const hospName = hs.hospital_name || 'BERI CLINIC';
  const date = prFmtDate(V.doc_date || prToday());
  const hRight = (hs.header_right || 'Date: {date}').replace('{date}', date).replace('{ref}', cur.doc_no || '');
  const fLeft = hs.footer_left || hs.address || 'Kigali, Rwanda';
  const fRight = hs.footer_right || ((hs.phone ? 'Tel: ' + hs.phone + ' | ' : '') + 'Email: ' + (hs.email || ''));
  const fStyle = `font-size:${hs.footer_font_size || 9}px;color:${hs.footer_text_color || '#1f2937'};`;
  let wm = '';
  if (hs.watermark_enabled === '1') {
    const pos = `position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(${hs.watermark_rotation || -30}deg);opacity:${(parseInt(hs.watermark_opacity) || 15) / 100};pointer-events:none;z-index:0;`;
    wm = hs.watermark_type === 'image' && hs.watermark_image ? `<div style="${pos}"><img src="${prEsc(hs.watermark_image)}" style="width:150px;"></div>`
      : `<div style="${pos}font-size:${hs.watermark_size || 40}px;color:${hs.watermark_color || '#d1d5db'};font-weight:700;white-space:nowrap;">${prEsc(hs.watermark_text || hospName)}</div>`;
  }
  const ref = cur.doc_no || cur.next?.doc_no, qr = !!cur.doc_no;   // the QR code exists only for a saved document
  return `${wm}<div style="position:relative;z-index:1;">
    ${window.letterhead ? letterhead() : ''}
    <div style="display:flex;align-items:center;justify-content:flex-end;gap:12px;padding-bottom:8px;margin-bottom:12px;">
      <span style="font-size:${hs.header_font_size || 11}px;color:${hs.header_text_color || '#1f2937'};">${prEsc(hRight)}</span>
    </div>
    <div style="text-align:center;margin-bottom:12px;"><h2 style="font-size:15px;font-weight:700;text-decoration:underline;margin:0;">${title}</h2>
      ${ref ? `<div style="font-size:11px;color:#64748b;margin-top:4px;">Ref: <strong>${prEsc(ref)}</strong>${(V.proc_ref || cur.next?.proc_ref) ? ' · Procurement: <strong>' + prEsc(V.proc_ref || cur.next.proc_ref) + '</strong>' : ''}</div>` : ''}</div>
    ${body}
    <div style="margin-top:18px;display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:12px;">
      <div style="display:flex;gap:18px;flex-wrap:wrap;">${sign || ''}</div>
      ${qr ? `<div style="display:flex;align-items:center;gap:8px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:6px 10px;">
        <div id="pr-qr" style="width:68px;height:68px;background:white;padding:2px;border:1px solid #e2e8f0;"></div>
        <div><div style="font-size:9px;font-weight:700;color:#059669;text-transform:uppercase;">✓ Verified Document</div><div style="font-size:11px;font-weight:700;">${prEsc(ref)}</div><div style="font-size:9px;color:#64748b;">Scan to verify</div></div></div>` : ''}
    </div>
    <div style="display:flex;justify-content:space-between;padding-top:6px;border-top:${hs.footer_line_size || 2}px solid ${hs.footer_line_color || '#059669'};margin-top:16px;"><span style="${fStyle}">${prEsc(fLeft)}</span><span style="${fStyle}">${prEsc(fRight)}</span></div>
  </div>`;
}

function prPreview() {
  if (prIsSup()) return;
  const h = prHelpers(), view = altMode && F.alt ? F.alt : F;
  document.getElementById('pr-preview').innerHTML = prFrame(view.title, view.body(h), (view.sign || F.sign) ? (view.sign || F.sign)(h) : '');
  const q = document.getElementById('pr-qr');
  if (q && typeof QRCode !== 'undefined') {
    const base = (hs.website_url || (location.origin + location.pathname.replace(/[^/]*$/, ''))).replace(/\/$/, '');
    try { new QRCode(q, {text: base + '/verify-document.php?ref=' + encodeURIComponent(cur.doc_no), width: 64, height: 64, correctLevel: QRCode.CorrectLevel.M}); } catch (e) {}
  }
}

function prToggleAlt() { altMode = !altMode; prRenderForm(); prPreview(); }

// ---------- save / print ----------
async function prSave(final) {
  if (F.validate) { const m = F.validate(V, final); if (m) { alert(m); return false; } }
  if (final && !confirm('Finalize this document? A finalized document can no longer be edited.')) return false;
  try {
    if (F.store === 'supplier') {
      V.documents = Object.fromEntries(PR_SUP_DOCS.map(([k]) => [k, {expiry: V['doc_' + k + '_exp'] || ''}]));
      const r = await prApi('supplier_save', {}, {...V, id: cur.id});
      cur.id = r.id;   // a failed upload below must not make the next Save create the supplier again
      for (const [k, file] of Object.entries(prPending)) await prUploadDoc(r.id, k, file, V['doc_' + k + '_exp']);   // the folder uploads/suppliers/<id>/ is created by the server
      prPending = {};
      cur.id = r.id; if (r.supplier_code) { cur.doc_no = V.supplier_code = r.supplier_code; }
    } else {
      F.calc && F.calc(V);
      const head = F.head(V);
      const r = await prApi('save', {}, {id: cur.id, doc_type: F.type, proc_ref: V.proc_ref || '', doc_date: V.doc_date, status: final ? 'final' : 'draft', ...head, data: V});
      cur.id = r.id; if (r.doc_no) { cur.doc_no = r.doc_no; cur.next = null; } if (r.proc_ref) { cur.proc_ref = V.proc_ref = r.proc_ref; }
      if (r.data) Object.assign(V, r.data);   // server-computed totals / decision win over the browser's
      if (final) { cur.status = 'final'; prLocked = true; }
    }
    if (prIsSup()) { prClose(); return true; }
    prRenderForm(); prPreview();
    return true;
  } catch (e) { alert(e.message); return false; }
}

async function prPrint() {
  if (!cur.id && !await prSave(false)) return;
  const content = document.getElementById('pr-preview').innerHTML;
  const win = window.open('', '_blank', 'width=850,height=700');
  win.document.write(`<html><head><title>${prEsc(F.title)}</title><style>@page{size:A4;margin:10mm;}body{font-family:'Times New Roman',serif;padding:10px;color:#000;line-height:1.5;font-size:13px;}img{max-width:100%;}</style></head><body><div style="position:relative;overflow:hidden;">${content}</div></body></html>`);
  win.document.close(); win.focus(); window.printWhenReady ? printWhenReady(win) : setTimeout(() => win.print(), 500);
}

// ---------- boot ----------
function prNew() { prOpen(0); }
function prBoot() {
  F = PR_FORMS[PR_SUB] || null;
  const btn = document.getElementById('pr-new');
  if (!F) { btn.style.display = 'none'; document.getElementById('pr-soon').style.display = 'block'; }
  if (prIsSup()) {
    btn.innerHTML = '<i class="fas fa-plus"></i> Add supplier';
    document.getElementById('pr-thead').innerHTML = '<tr style="background:var(--gray-50);text-align:left;">' + ['Code', 'Supplier', 'Type', 'TIN', 'Category', 'Contact person', 'Phone', 'Email', 'Documents', 'Status', ''].map(h => `<th style="padding:10px 14px;">${h}</th>`).join('') + '</tr>';
  }
  document.getElementById('pr-search').addEventListener('input', (() => { let t; return () => { clearTimeout(t); t = setTimeout(prLoad, 300); }; })());
  prLoad();
}

// js/surgery-registry.js
// Register pages for the Surgery & Anaesthesia entries that are filed, not printed: a table of entries with search,
// Add / Edit / Delete. The entry form is built from the same field specs as the printable forms (DT_TEMPLATES),
// through the engine's dtFieldHtml / dtSet / dtPick, so patient search and autofill work the same way.
// Depends on: doc-templates.js, surgery-templates.js, globals _mdBase and stripDr from medical-documents.php.

const SR_API = () => _mdBase + '/api.php?endpoint=surgery/registry';
let srKind = '', srRows = [], srEditId = 0, srOpenAdd = false, srPage = 1, srTimer;

// the first few filled fields after the patient block, shown as a summary in the list
function srSummary(r){
  const skip = new Set(['name', 'hf', 'dob', 'age', 'sex', 'visit_no', 'ward', 'proc_date', 'allergies', 'case_ref', 'physician']);
  const out = [];
  for(const f of dtT.fields){
    if(skip.has(f.key) || ['section', 'rows', 'checks', 'textarea'].includes(f.type)) continue;
    const v = String(r.data?.[f.key] ?? '').trim();
    if(v) out.push(dtEsc(f.label.replace(/\s*\(.*\)$/, '')) + ': <strong>' + dtEsc(v.length > 40 ? v.slice(0, 40) + '…' : v) + '</strong>');
    if(out.length === 3) break;
  }
  return out.join('<br>') || '<span style="color:var(--gray-400);">—</span>';
}

function srFresh(){
  dtV = {};
  dtT.fields.forEach(f => {
    if(f.type === 'rows') dtV[f.key] = [f.newRow()];
    else if(f.type === 'checks' || f.type === 'teeth') dtV[f.key] = [];
    else if(f.def != null) dtV[f.key] = typeof f.def === 'function' ? f.def() : f.def;
  });
  dtT.init?.(dtV, {});
}

async function srMount(sub){
  const key = sxKey(sub);
  if(!key) return;
  dtTypeKey = key; dtT = DT_TEMPLATES[key]; srKind = key; srOpenAdd = sub === 'registration';
  const btn = (fn, bg, icon, text) => `<button onclick="${fn}" style="padding:8px 16px;background:${bg};color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;font-weight:600;"><i class="fas ${icon}"></i> ${text}</button>`;
  document.getElementById('dt-root').innerHTML = `
    <div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:8px;">
        <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-clipboard-list" style="color:var(--primary-color);"></i> ${dtEsc(SX_PAGE.tabs.find(t => t[0] === sub)[1])}</h3>
        ${btn('srAdd()', 'var(--primary-color)', 'fa-plus', 'Add')}
      </div>
      <input id="sr-search" placeholder="Search by patient, ID or case reference..." oninput="clearTimeout(srTimer);srTimer=setTimeout(()=>{srPage=1;srLoad()},350)" style="${DT_INPUT}margin-bottom:14px;">
      <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
          <thead><tr style="background:var(--gray-50);"><th style="padding:10px;text-align:left;">Case ref</th><th style="padding:10px;text-align:left;">Patient</th><th style="padding:10px;text-align:left;">ID</th><th style="padding:10px;text-align:left;">Details</th><th style="padding:10px;text-align:left;">Date</th><th style="padding:10px;text-align:center;">Action</th></tr></thead>
          <tbody id="sr-tbody"></tbody>
        </table>
      </div>
      <div id="sr-pages" style="display:flex;justify-content:flex-end;gap:6px;padding:12px 0;"></div>
    </div>
    <div id="sr-modal" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
      <div style="background:white;border-radius:12px;width:760px;max-width:95vw;padding:24px;max-height:92vh;overflow-y:auto;">
        <div style="display:flex;justify-content:space-between;margin-bottom:16px;">
          <h3 id="sr-modal-title" style="font-size:16px;font-weight:600;"></h3>
          <button onclick="srClose()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button>
        </div>
        <div id="dt-form" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;"></div>
        <div style="display:flex;gap:10px;margin-top:16px;">
          <button onclick="srClose()" style="flex:1;padding:12px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:14px;">Cancel</button>
          <button onclick="srSave()" style="flex:2;padding:12px;background:var(--primary-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px;"><i class="fas fa-save"></i> Save</button>
        </div>
      </div>
    </div>`;
  await srLoad();
  if(srOpenAdd) srAdd();
}

async function srLoad(){
  const tb = document.getElementById('sr-tbody');
  tb.innerHTML = '<tr><td colspan="6" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr>';
  const q = new URLSearchParams({kind: srKind, page: srPage, limit: 20, search: document.getElementById('sr-search').value.trim()});
  try{
    const j = await (await fetch(SR_API() + '&' + q)).json();
    srRows = j.data?.rows || [];
    tb.innerHTML = srRows.length ? srRows.map((r, i) => `<tr style="border-bottom:1px solid var(--gray-100);">
        <td style="padding:8px 10px;font-family:monospace;font-weight:600;color:var(--primary-color);">${dtEsc(r.case_ref || '—')}</td>
        <td style="padding:8px 10px;font-weight:500;">${dtEsc(r.patient_name)}</td>
        <td style="padding:8px 10px;">${dtEsc(r.patient_no || '—')}</td>
        <td style="padding:8px 10px;font-size:12px;">${srSummary(r)}</td>
        <td style="padding:8px 10px;font-size:12px;">${dtEsc(String(r.created_at || '').slice(0, 10))}</td>
        <td style="padding:8px 10px;text-align:center;white-space:nowrap;">
          <button onclick="srEdit(${i})" style="padding:4px 10px;background:#1e40af;color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-edit"></i> Edit</button>
          <button onclick="srDelete(${i})" style="padding:4px 10px;background:#dc2626;color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-trash"></i> Delete</button>
        </td></tr>`).join('')
      : '<tr><td colspan="6" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-clipboard-list" style="font-size:24px;display:block;margin-bottom:8px;"></i>No entries yet. Click Add.</td></tr>';
    const pg = j.data?.pagination || {total_pages: 1, page: 1};
    document.getElementById('sr-pages').innerHTML = pg.total_pages > 1 ? Array.from({length: pg.total_pages}, (_, i) =>
      `<button onclick="srPage=${i + 1};srLoad()" style="padding:4px 10px;border:1px solid ${i + 1 === pg.page ? 'var(--primary-color)' : 'var(--gray-200)'};background:${i + 1 === pg.page ? 'var(--primary-color)' : 'white'};color:${i + 1 === pg.page ? 'white' : 'inherit'};border-radius:4px;cursor:pointer;">${i + 1}</button>`).join('') : '';
  }catch(e){ tb.innerHTML = '<tr><td colspan="6" style="padding:30px;text-align:center;color:#dc2626;">Error: ' + dtEsc(e.message) + '</td></tr>'; }
}

function srShow(title){
  document.getElementById('sr-modal-title').textContent = title;
  dtRenderForm();
  document.getElementById('sr-modal').style.display = 'flex';
}
function srClose(){ document.getElementById('sr-modal').style.display = 'none'; }
function srAdd(){ srEditId = 0; srFresh(); srShow('Add — ' + dtT.label); }
function srEdit(i){ srEditId = srRows[i].id; srFresh(); Object.assign(dtV, srRows[i].data || {}); srShow('Edit — ' + srRows[i].patient_name); }

async function srSave(){
  if(!String(dtV.name || '').trim()){ alert('Please choose or type the patient name.'); return; }
  const body = {kind: srKind, data: dtV}; if(srEditId) body.id = srEditId;
  const j = await (await fetch(SR_API(), {method: srEditId ? 'PUT' : 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)})).json();
  if(!j.success){ alert(j.message || 'Could not save'); return; }
  srClose();
  if(srOpenAdd){ location.href = SX_PAGE.file + '?module=surgery&sub=case-cover'; return; }   // Registration → Patient List
  srLoad();
}

async function srDelete(i){
  const r = srRows[i];
  if(!confirm('Delete this entry for ' + r.patient_name + '?')) return;
  const j = await (await fetch(SR_API() + '&id=' + r.id, {method: 'DELETE'})).json();
  if(!j.success){ alert(j.message || 'Could not delete'); return; }
  srLoad();
}

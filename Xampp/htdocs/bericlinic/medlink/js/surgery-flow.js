// js/surgery-flow.js
// Case Flow page (Surgery and Anesthesia): booking alerts, the 14 steps of one case in order, Sign / Amend / Refuse / Resume / Override.
// All rules are enforced by handlers/surgery/flow.php and workflow.php; this page only shows them.
// Depends on: surgery-templates.js (SX_PAGE), globals _mdBase and dtEsc from medical-documents.php / doc-templates.js.

const SF_API = () => _mdBase + '/api.php?endpoint=surgery/flow';
let sfCase = '', sfTimer;

async function sfCall(action, body){
  const j = await (await fetch(SF_API() + (body ? '' : '&action=' + action), body ? {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action, ...body})} : {})).json();
  return j;
}
async function sfPost(action, body, done){
  const j = await sfCall(action, body);
  if(!j.success){ alert(j.message || 'Not done'); return; }
  done ? done() : sfRefresh();
}
function sfAsk(msg){ const r = prompt(msg); return r && r.trim() ? r.trim() : null; }

function sfMount(){
  document.getElementById('dt-root').innerHTML = `
    <div id="sf-alerts"></div>
    <div id="sf-list-box" style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);margin-bottom:16px;">
      <h3 style="font-size:16px;font-weight:600;margin-bottom:12px;"><i class="fas fa-route" style="color:var(--primary-color);"></i> Surgical cases</h3>
      <input id="sf-search" placeholder="Search by patient, ID or case reference..." oninput="clearTimeout(sfTimer);sfTimer=setTimeout(sfList,350)" style="${DT_INPUT}margin-bottom:14px;">
      <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;"><table style="width:100%;border-collapse:collapse;font-size:13px;">
        <thead><tr style="background:var(--gray-50);"><th style="padding:10px;text-align:left;">Case</th><th style="padding:10px;text-align:left;">Patient</th><th style="padding:10px;text-align:left;">Procedure</th><th style="padding:10px;text-align:left;">Priority</th><th style="padding:10px;text-align:left;">Signed</th><th style="padding:10px;"></th></tr></thead>
        <tbody id="sf-tbody"></tbody></table></div>
    </div>
    <div id="sf-case"></div>`;
  sfAlerts(); sfList();
  const c = new URLSearchParams(location.search).get('case_ref'); if(c) sfOpen(c);
}

async function sfAlerts(){
  const j = await sfCall('alerts'); const box = document.getElementById('sf-alerts'); if(!box) return;
  const rows = j.data || [];
  box.innerHTML = rows.length ? `<div id="sf-alert-list" style="background:#fff7ed;border:1px solid #fdba74;border-radius:var(--radius);padding:16px 20px;margin-bottom:16px;">
    <div style="font-weight:600;margin-bottom:8px;color:#9a3412;"><i class="fas fa-bell"></i> ${rows.length} alert${rows.length > 1 ? 's' : ''} waiting</div>` +
    rows.map(a => `<div class="sf-alert" style="display:flex;gap:10px;align-items:center;padding:6px 0;border-top:1px solid #fed7aa;font-size:13px;">
      <span style="flex:1;"><strong>${dtEsc(a.to_dept === 'anesthesia' ? 'To Anesthesia' : 'To Surgeon')}</strong> · ${dtEsc(a.patient_name)} · <a href="#" onclick="sfOpen('${dtEsc(a.case_ref)}');return false;">${dtEsc(a.case_ref)}</a><br>${dtEsc(a.message)}</span>
      <button onclick="sfPost('ack',{id:${a.id}},sfAlerts)" style="padding:5px 12px;background:#c2410c;color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;"><i class="fas fa-check"></i> Confirm received</button></div>`).join('') + '</div>' : '';
}

async function sfList(){
  const j = await sfCall('cases&search=' + encodeURIComponent(document.getElementById('sf-search').value.trim()));
  const tb = document.getElementById('sf-tbody'); const rows = j.data || [];
  tb.innerHTML = rows.length ? rows.map(r => `<tr style="border-bottom:1px solid var(--gray-100);">
    <td style="padding:8px 10px;font-family:monospace;font-weight:600;color:var(--primary-color);">${dtEsc(r.case_ref)}</td><td style="padding:8px 10px;">${dtEsc(r.patient_name)}</td>
    <td style="padding:8px 10px;">${dtEsc(r.procedure || '—')}</td><td style="padding:8px 10px;">${dtEsc(r.priority || '—')}</td>
    <td style="padding:8px 10px;">${r.signed} / 14 ${r.stopped ? '<span style="color:#dc2626;font-weight:600;">STOPPED</span>' : ''}</td>
    <td style="padding:8px 10px;text-align:right;"><button onclick="sfOpen('${dtEsc(r.case_ref)}')" style="padding:4px 12px;background:var(--primary-color);color:white;border:none;border-radius:4px;font-size:12px;cursor:pointer;">Open flow</button></td></tr>`).join('')
    : '<tr><td colspan="6" style="padding:30px;text-align:center;color:var(--gray-400);">No cases yet. Save a Surgical Appointment first.</td></tr>';
}

function sfOpen(c){ sfCase = c; sfRefresh(); document.getElementById('sf-case').scrollIntoView({behavior: 'smooth'}); }

const SF_BADGE = {todo: ['Not started', '#6b7280', '#f3f4f6'], filled: ['Filled, not signed', '#92400e', '#fef3c7'], signed: ['Signed', '#166534', '#dcfce7']};
async function sfRefresh(){
  const j = await sfCall('case&case_ref=' + encodeURIComponent(sfCase)); const box = document.getElementById('sf-case');
  if(!j.success){ box.innerHTML = '<div style="color:#dc2626;padding:16px;">' + dtEsc(j.message) + '</div>'; return; }
  const {case: c, stopped, override, steps, alerts, log} = j.data;
  const btn = (fn, bg, text, extra = '') => `<button ${extra} onclick="${fn}" style="padding:5px 11px;background:${bg};color:white;border:none;border-radius:5px;font-size:12px;cursor:pointer;margin-left:4px;">${text}</button>`;
  const anyBlocked = steps.some(s => s.blocked && s.status !== 'signed');
  box.innerHTML = `<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
      <div><h3 style="font-size:16px;font-weight:600;">${dtEsc(c.patient_name)} <span style="font-family:monospace;color:var(--primary-color);">${dtEsc(c.case_ref)}</span></h3>
        <div style="font-size:13px;color:var(--gray-500);">${dtEsc(c.procedure || '')} · ${dtEsc(c.priority || '')}</div></div>
      <div>${stopped ? btn(`sfResume()`, '#166534', 'Resume case') : ''}${c.emergency && !override && !stopped && anyBlocked ? btn('sfOverride()', '#b45309', 'Emergency override') : ''}</div></div>
    ${stopped ? `<div id="sf-stopped" style="background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;padding:10px 14px;margin-bottom:12px;color:#991b1b;font-size:13px;"><strong>Case stopped.</strong> ${dtEsc(stopped.reason)} (${dtEsc(stopped.by)}, ${dtEsc(stopped.at)})</div>` : ''}
    ${override ? `<div style="background:#fef3c7;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;margin-bottom:12px;color:#92400e;font-size:13px;"><strong>Emergency override:</strong> ${dtEsc(override.reason)} (${dtEsc(override.by)})</div>` : ''}
    ${alerts.map(a => `<div style="font-size:12px;margin-bottom:6px;color:${a.ack_at ? '#166534' : '#c2410c'};"><i class="fas fa-${a.ack_at ? 'check-circle' : 'hourglass-half'}"></i> ${dtEsc(a.to_dept === 'anesthesia' ? 'Anesthesia' : 'Surgeon')}: ${dtEsc(a.message)} ${a.ack_at ? '· received by ' + dtEsc(a.ack_by) + ' ' + dtEsc(a.ack_at) : '· waiting for confirmation'}</div>`).join('')}
    <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:8px;"><tbody>
    ${steps.map((s, i) => { const b = SF_BADGE[s.status];
      return `<tr class="sf-step" data-step="${s.step}" data-status="${s.status}" style="border-top:1px solid var(--gray-100);">
        <td style="padding:8px 6px;width:30px;color:var(--gray-400);">${i + 1}</td>
        <td style="padding:8px 6px;"><strong>${s.step}</strong> ${dtEsc(s.label)}${s.blocked && s.status !== 'signed' ? `<div class="sf-gate" style="font-size:11px;color:#b45309;">${dtEsc(s.blocked)}</div>` : ''}${s.signed_by ? `<div style="font-size:11px;color:var(--gray-500);">by ${dtEsc(s.signed_by)}, ${dtEsc(s.signed_at)}</div>` : ''}</td>
        <td style="padding:8px 6px;"><span style="padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;color:${b[1]};background:${b[2]};">${b[0]}</span></td>
        <td style="padding:8px 6px;text-align:right;white-space:nowrap;">
          <a href="${s.file}?module=surgery&sub=${s.sub}" style="padding:5px 11px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:5px;font-size:12px;color:inherit;text-decoration:none;">Open form</a>
          ${s.status === 'filled' && !s.blocked ? btn(`sfSign('${s.step}')`, '#166534', 'Sign') : ''}
          ${s.status === 'signed' ? btn(`sfAmend('${s.step}')`, '#b45309', 'Amend') : ''}
          ${(s.step === 'F3' || s.step === 'F5') && s.status !== 'signed' && !stopped ? btn(`sfRefuse('${s.step}')`, '#dc2626', 'Patient refused') : ''}</td></tr>`; }).join('')}
    </tbody></table>
    ${log.length ? `<details style="margin-top:14px;font-size:12px;color:var(--gray-500);"><summary style="cursor:pointer;">History (${log.length})</summary>${log.map(l => `<div>${dtEsc(l.created_at)} · ${dtEsc(l.user_name)} · ${dtEsc(l.step)} ${dtEsc(l.action)}${l.reason ? ': ' + dtEsc(l.reason) : ''}</div>`).join('')}</details>` : ''}
  </div>`;
}

function sfSign(step){ if(confirm('Sign ' + step + '? The form will be locked until amended.')) sfPost('sign', {case_ref: sfCase, step}); }
function sfAmend(step){ const r = sfAsk('Reason for the correction (the signed copy is kept in the history):'); if(r) sfPost('amend', {case_ref: sfCase, step, reason: r}); }
function sfRefuse(step){ const r = sfAsk('Patient refused. Reason / what was said:'); if(r) sfPost('refuse', {case_ref: sfCase, step, reason: r}, () => { sfRefresh(); sfAlerts(); }); }
function sfResume(){ const r = sfAsk('Reason for resuming the case:'); if(r) sfPost('resume', {case_ref: sfCase, reason: r}); }
function sfOverride(){ const r = sfAsk('Emergency: reason for skipping the gates:'); if(r) sfPost('override', {case_ref: sfCase, reason: r}); }

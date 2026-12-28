// doctor-switch.js — administrator: give a patient's visit to another doctor (includes/doctor_switch.php). Loaded by header.php for administrators only.
window.DSW = (() => {
  const api = window.IDLE_CFG.api + '?endpoint=patients/doctor-switch';
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const call = async (q, body) => {
    try { return await (await fetch(api + q, body ? {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)} : {})).json(); }
    catch (e) { return {success:false, message:'Network error. Refresh the page to see whether the doctor was changed.'}; }
  };
  const IN = 'width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;background:#fff;margin-top:4px;font-weight:400;';
  const lab = (t, h) => `<label style="display:block;margin-bottom:12px;font-size:12px;font-weight:600;color:#374151;">${t}${h}</label>`;
  let box = null;
  const close = () => { if (box) box.remove(); box = null; };
  async function open(visitId, cb) {
    const j = await call('&visit_id=' + (+visitId)); if (!j.success) return alert(j.message);
    const d = j.data, v = d.visit;
    if (!d.doctors.length) return alert('No doctor has this patient yet.');
    close(); box = document.createElement('div'); box.id = 'dsw-box';
    box.style.cssText = 'position:fixed;inset:0;z-index:100001;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;';
    box.innerHTML = `<div role="dialog" aria-modal="true" style="background:#fff;border-radius:12px;padding:22px;width:480px;max-width:100%;max-height:90vh;overflow-y:auto;">
      <h3 style="font-size:17px;font-weight:600;margin:0 0 2px;">Change the doctor</h3>
      <p style="font-size:13px;color:#6b7280;margin:0 0 14px;">${esc(v.patient)} · ${esc(v.patient_no)} · ${esc(v.visit_no)}</p>
      ${lab('Present doctor', `<select id="dsw-from" style="${IN}">${d.doctors.map(x => `<option value="${+x.id}">${esc(x.name)}</option>`).join('')}</select>`)}
      ${lab('New doctor *', `<select id="dsw-to" style="${IN}"></select>`)}
      ${lab('Reason *', `<textarea id="dsw-reason" rows="2" maxlength="250" style="${IN}resize:vertical;"></textarea>`)}
      <label style="display:flex;gap:8px;align-items:center;font-size:13px;margin-bottom:12px;"><input type="checkbox" id="dsw-all" checked> All this patient's visits with the present doctor</label>
      <p style="font-size:12px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:10px 12px;margin:0 0 12px;">The new doctor becomes the owner of the consultation, orders, prescriptions and results. The present doctor can no longer work on them.</p>
      <div id="dsw-err" role="alert" style="display:none;margin-bottom:12px;padding:10px 12px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;"></div>
      <div style="display:flex;gap:10px;"><button type="button" id="dsw-go" style="flex:1;padding:10px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-weight:600;cursor:pointer;">Change the doctor</button>
      <button type="button" id="dsw-no" style="padding:10px 18px;border:1px solid #d1d5db;border-radius:8px;background:#fff;cursor:pointer;">Cancel</button></div>
      ${d.history.length ? `<div style="margin-top:14px;font-size:12px;color:#6b7280;"><b>Earlier changes</b>${d.history.map(h => `<div>${esc(h.switched_at.slice(0,16))}: ${esc(h.from_name)} → ${esc(h.to_name)} (${esc(h.reason)})</div>`).join('')}</div>` : ''}</div>`;
    document.body.appendChild(box);
    const $ = i => box.querySelector('#dsw-' + i), fail = m => { $('err').textContent = m; $('err').style.display = 'block'; };
    const fill = () => { $('to').innerHTML = '<option value="">Choose...</option>' + d.candidates.filter(x => +x.id !== +$('from').value).map(x => `<option value="${+x.id}">${esc(x.name)}${x.department ? ' (' + esc(x.department) + ')' : ''}</option>`).join(''); };
    fill(); $('from').onchange = fill; $('no').onclick = close;
    $('go').onclick = async () => {
      const body = {visit_id: +visitId, from: +$('from').value, to: +$('to').value, reason: $('reason').value.trim(), all_visits: $('all').checked};
      if (!body.to) return fail('Choose the new doctor.');
      if (body.reason.length < 3) return fail('Write the reason: it is kept in the history.');
      $('go').disabled = true; $('go').style.opacity = .6;
      const r = await call('', body);
      if (!r.success) { $('go').disabled = false; $('go').style.opacity = 1; return fail(r.message || 'Failed'); }
      close(); alert('✓ ' + r.message); cb ? cb() : location.reload();
    };
  }
  document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
  // Small button for a list row; cb = name of a global function that reloads the list
  const btn = (visitId, cb) => +visitId ? `<button type="button" title="Change the doctor" aria-label="Change the doctor" onclick="event.stopPropagation();DSW.open(${+visitId}${cb ? ',window.' + cb : ''})" style="margin-left:4px;padding:5px 9px;border:1px solid #bfdbfe;border-radius:6px;background:#eff6ff;color:#1d4ed8;font-size:12px;cursor:pointer;"><i class="fas fa-user-doctor"></i></button>` : '';
  return {open, btn};
})();

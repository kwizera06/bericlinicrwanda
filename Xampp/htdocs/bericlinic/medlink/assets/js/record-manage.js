// record-manage.js — edit / delete window for a lab test, medicine, imaging exam or invoice line (includes/record_manage.php).
// window.RM_RIGHTS is printed by includes/header.php for the users who have at least one of these rights; the server checks again.
const RM = (() => {
  const api = (window.RM_API || 'api.php') + '?endpoint=records/manage';
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const can = (t, op) => !!((window.RM_RIGHTS || {})[t] || {})[op];
  const call = async (q, body) => {
    try { return await (await fetch(api + q, body ? {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)} : {})).json(); }
    catch (e) { return {success:false, message:'Network error. Nothing was changed.'}; }
  };
  const IN = 'width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--gray-300,#d1d5db);border-radius:6px;font-size:13px;background:#fff;';
  const field = (l, h) => `<label style="display:block;margin-bottom:10px;font-size:12px;font-weight:600;color:#374151;">${l}<div style="margin-top:4px;font-weight:400;">${h}</div></label>`;
  const input = (k, v, extra) => `<input data-k="${k}" value="${esc(v)}" ${extra || ''} style="${IN}">`;
  let box = null, done = null;

  function close() { if (box) box.remove(); box = null; }
  function open(title, html, btn, color) {
    close();
    box = document.createElement('div');
    box.id = 'rm-box';
    box.style.cssText = 'position:fixed;inset:0;z-index:100001;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;';
    box.innerHTML = `<div role="dialog" aria-modal="true" style="background:#fff;border-radius:12px;padding:22px;width:500px;max-width:100%;max-height:90vh;overflow-y:auto;">
      <h3 style="font-size:17px;font-weight:600;margin:0 0 14px;">${title}</h3>${html}
      ${field('Reason *', '<textarea id="rm-reason" rows="2" maxlength="250" style="' + IN + 'resize:vertical;"></textarea>')}
      <div id="rm-err" role="alert" style="display:none;margin-bottom:12px;padding:10px 12px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;"></div>
      <div style="display:flex;gap:10px;"><button type="button" id="rm-go" style="flex:1;padding:10px;border:0;border-radius:8px;background:${color};color:#fff;font-weight:600;cursor:pointer;">${btn}</button>
      <button type="button" id="rm-no" style="padding:10px 18px;border:1px solid #d1d5db;border-radius:8px;background:#fff;cursor:pointer;">Cancel</button></div></div>`;
    document.body.appendChild(box);
    box.querySelector('#rm-no').onclick = close;
  }
  const fail = m => { const e = box && box.querySelector('#rm-err'); if (!e) return alert(m); e.textContent = m; e.style.display = 'block'; };
  async function send(action, body) {
    const reason = box.querySelector('#rm-reason').value.trim();
    if (reason.length < 3) return fail('Write the reason: it is kept in the history.');
    const go = box.querySelector('#rm-go'); go.disabled = true; go.style.opacity = .6;
    const j = await call('&action=' + action, {...body, reason});
    if (!j.success) { go.disabled = false; go.style.opacity = 1; return fail(j.message || 'Failed'); }
    close(); alert('✓ ' + j.message); if (done) done();
  }
  const listHtml = c => c.length ? `<div style="margin-bottom:12px;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;font-size:13px;color:#7f1d1d;"><b>This will be deleted or changed:</b><ul style="margin:6px 0 0 18px;padding:0;">${c.map(x => `<li>${esc(x)}</li>`).join('')}</ul></div>` : '';

  async function del(type, id, cb) {
    const j = await call(`&action=get&type=${type}&id=${id}`); if (!j.success) return alert(j.message);
    done = cb;
    open(`Delete "${esc(j.data.name)}"?`, listHtml(j.data.connected), 'Delete everywhere', '#dc2626');
    box.querySelector('#rm-go').onclick = () => send('delete', {type, id});
  }
  async function delInvoice(id, cb) {
    const j = await call(`&action=get_invoice&id=${id}`); if (!j.success) return alert(j.message);
    done = cb;
    open(`Delete ${esc(j.data.name)}?`, listHtml(j.data.connected) + '<p style="font-size:12px;color:#6b7280;margin:0 0 12px;">The invoice is kept as cancelled and its journal entries are reversed.</p>', 'Delete everywhere', '#dc2626');
    box.querySelector('#rm-go').onclick = () => send('delete_invoice', {id});
  }
  async function edit(type, id, cb) {
    const j = await call(`&action=get&type=${type}&id=${id}`); if (!j.success) return alert(j.message);
    done = cb;
    const d = j.data, med = d.kind === 'medicine', order = d.kind === 'lab' || d.kind === 'radiology';
    const swap = (order && !d.has_result) || (med && !d.given), what = med ? 'medicine' : d.kind === 'lab' ? 'lab test' : 'imaging exam';
    let h = '';
    if (swap) h += field('Replace by another ' + what, `<input id="rm-find" placeholder="Leave empty to keep: ${esc(d.name)}" autocomplete="off" style="${IN}"><div id="rm-opts" style="max-height:170px;overflow-y:auto;"></div>`);
    else if (order) h += '<p style="font-size:12px;color:#92400e;margin:0 0 10px;">This one already has a result, so it cannot be replaced by another test.</p>';
    if (med) h += `<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;">${field('Dosage', input('dosage', d.dosage))}${field('Frequency', input('frequency', d.frequency))}${field('Duration', input('duration', d.duration))}</div>`;
    h += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">';
    if (!order && !d.nurse_line) h += field('Quantity' + (d.given ? ` (${d.given} already given)` : ''), input('quantity', d.quantity, 'type="number" min="1" step="1"'));
    if (d.price !== null) h += field('Unit price on this invoice (RWF)', input('price', d.price, 'type="number" min="0" step="any"'));
    h += '</div>';
    if (order) h += field('Notes', `<textarea data-k="details" rows="2" style="${IN}resize:vertical;">${esc(d.details)}</textarea>`);
    h += `<p style="font-size:12px;color:#6b7280;margin:0 0 12px;">${d.invoice_no ? 'Invoice ' + esc(d.invoice_no) + ' is updated too' + (d.paid > 0 ? ' (' + Number(d.paid).toLocaleString() + ' RWF already paid on it)' : '') + '.' : 'Not on an invoice.'}</p>`;
    open(`Edit "${esc(d.name)}"`, h, 'Save everywhere', '#2563eb');
    let picked = 0; const start = {};
    box.querySelectorAll('[data-k]').forEach(e => start[e.dataset.k] = e.value);
    const find = box.querySelector('#rm-find'), opts = box.querySelector('#rm-opts');
    if (find) {
      let t, seq = 0;
      find.oninput = () => {
        picked = 0; clearTimeout(t); opts.innerHTML = '';
        if (find.value.trim().length < 2) return;
        t = setTimeout(async () => {
          const n = ++seq, r = await call(`&action=options&type=${type}&kind=${d.kind}&q=${encodeURIComponent(find.value.trim())}`);
          if (n !== seq || !box) return;
          opts.innerHTML = (r.data || []).map(o => `<button type="button" data-id="${+o.id}" style="display:block;width:100%;text-align:left;padding:7px 10px;border:0;border-bottom:1px solid #f3f4f6;background:#fff;font-size:13px;cursor:pointer;">${esc(o.name)}</button>`).join('') || '<div style="padding:8px;font-size:12px;color:#6b7280;">Nothing found</div>';
        }, 250);
      };
      opts.onclick = e => { const b = e.target.closest('button[data-id]'); if (!b) return; e.preventDefault(); picked = +b.dataset.id; find.value = b.textContent; opts.innerHTML = '<div style="padding:6px 2px;font-size:12px;color:#166534;">Its own price is used unless you type another one.</div>'; };
    }
    box.querySelector('#rm-go').onclick = () => {
      if (find && find.value.trim() && !picked) return fail('Choose the ' + what + ' from the list, or empty the box.');
      const body = {type, id};
      box.querySelectorAll('[data-k]').forEach(e => { if (e.value !== start[e.dataset.k]) body[e.dataset.k] = e.value; });
      if (picked) body[med ? 'item_id' : 'service_id'] = picked;
      if (Object.keys(body).length === 2) return fail('Nothing was changed.');
      send('edit', body);
    };
  }
  // Pen + bin for one record; cb = name of a global function that reloads the screen
  function btns(type, id, cb) {
    const s = 'margin-left:4px;padding:2px 7px;border-radius:6px;font-size:11px;cursor:pointer;border:1px solid ', c = cb ? `,window.${cb}` : '';
    return (can(type, 'edit') ? `<button type="button" title="Edit everywhere" onclick="event.stopPropagation();RM.edit('${type}',${+id}${c})" style="${s}#fcd34d;background:#fffbeb;color:#92400e;"><i class="fas fa-pen"></i></button>` : '')
         + (can(type, 'delete') ? `<button type="button" title="Delete everywhere" onclick="event.stopPropagation();RM.del('${type}',${+id}${c})" style="${s}#fecaca;background:#fef2f2;color:#dc2626;"><i class="fas fa-trash"></i></button>` : '');
  }
  document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
  return {can, edit, del, delInvoice, btns, call, esc};
})();
window.RM = RM;

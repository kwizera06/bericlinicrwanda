// Consultation fields owned field by field (includes/clinical_guard.php), for consultation.php and consultation-dental.php.
//  - A field someone else wrote is read-only, with their name; under it an "Add new" button opens an entry of your own.
//  - Entries are listed under the field with their author; only the author can change or delete theirs.
//  - Fields 1 to 7 of consultation.php (opts.firstDoctorOnly) belong to the first doctor: anyone else reads them, without "Add new".
//  - Once the visit is closed everything is read-only; the author can ask for a correction (admin approval, then one change).
// The page calls CFO.setup({...}) once and CFO.apply(consultation) after loading it.
(function () {
  const esc = s => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const fmt = v => v ? new Date(String(v).replace(' ', 'T')).toLocaleString([], { dateStyle: 'short', timeStyle: 'short' }) : '';
  const base = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/'));
  const erAPI = window.location.origin + base + '/api.php?endpoint=edit-requests';
  const S = { c: null, me: 0, closed: false, api: '', fields: {}, firstDoctorOnly: [], body: () => ({}), onChange: null };
  const BTN = 'padding:4px 10px;font-size:12px;border-radius:6px;cursor:pointer;';
  const post = (body) => fetch(S.api, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
  const entries = key => ((S.c && S.c.field_entries) || []).filter(e => e.field === key);
  const owner = key => (S.c && S.c.field_owners && S.c.field_owners[key]) || null;

  // Field reserved to the first doctor, and the user is someone else
  const reserved = key => !!(S.c && S.c.first_doctor && +S.c.first_doctor.id !== S.me && S.firstDoctorOnly.includes(key));

  // Correction of the user's own record on a closed visit: request -> wait -> (approved) one change
  async function correctionState(type, id) {
    const j = await (await fetch(erAPI + '&action=check&entity_type=' + type + '&entity_id=' + id)).json();
    return j.data ? j.data.status : null;
  }
  async function startCorrection(type, id, name, onApproved) {
    const st = await correctionState(type, id);
    if (st === 'pending') return alert('Your correction request is waiting for administrator approval.');
    if (st === 'approved') return onApproved();
    const msg = await window.cgRequestCorrection(type, id, name, 'This visit is closed.');
    if (msg) alert(msg);
  }

  function anchorOf(el) { return el.parentElement && el.parentElement.children.length === 1 ? el.parentElement : el; }

  function decorate(elId, key) {
    const el = document.getElementById(elId);
    if (!el) return;
    let box = document.getElementById('cfo-' + elId);
    if (!box) {
      box = document.createElement('div');
      box.id = 'cfo-' + elId;
      box.style.cssText = 'margin-top:6px;';
      anchorOf(el).insertAdjacentElement('afterend', box);
    }
    const o = owner(key), mine = o && +o.user_id === S.me;
    const held = reserved(key) && !mine; // text the user wrote themselves stays theirs
    const ro = (o && !mine) || held || S.closed;
    el.readOnly = !!ro;
    el.style.background = ro ? '#f9fafb' : '';
    el.title = held ? 'Only the first doctor, ' + S.c.first_doctor.name + ', can write in this field.' : o && !mine ? 'Written by ' + o.user_name + '. Only they can change it; use "Add new" for yours.' : (S.closed ? 'This visit is closed.' : '');
    const label = key.startsWith('dental.') ? key.slice(7) : key;
    let h = '';
    if (o) h += `<div style="font-size:11px;color:#6b7280;display:flex;gap:8px;align-items:center;"><i class="fas fa-user-pen"></i> ${mine ? 'You' : esc(o.user_name)} · ${fmt(o.saved_at)}`
      + (mine && S.closed ? ` <button type="button" data-act="correct-field" style="${BTN}border:1px solid #2563eb;color:#2563eb;background:white;"><i class="fas fa-pen"></i> Request correction</button>` : '')
      + `</div>`;
    if (held && !S.closed) h += `<div style="font-size:11px;color:#6b7280;margin-top:2px;"><i class="fas fa-lock"></i> Only the first doctor, ${esc(S.c.first_doctor.name)}, can write in this field.</div>`;
    entries(key).forEach(e => {
      const me = +e.author_id === S.me;
      h += `<div data-eid="${e.id}" style="margin-top:8px;border-left:3px solid ${me ? '#2563eb' : '#d1d5db'};padding:6px 10px;background:${me ? '#eff6ff' : '#f9fafb'};border-radius:6px;">
        <div style="font-size:11px;color:#6b7280;margin-bottom:4px;display:flex;gap:8px;align-items:center;"><i class="fas fa-plus-circle"></i> ${me ? 'You' : esc(e.author_name)} · ${fmt(e.created_at)}${e.updated_at ? ' · edited ' + fmt(e.updated_at) : ''}
          <span data-st style="margin-left:auto;"></span>
          ${me && !S.closed ? `<button type="button" data-act="del" title="Delete your entry" style="${BTN}border:none;color:#dc2626;background:none;"><i class="fas fa-trash"></i></button>` : ''}
          ${me && S.closed ? `<button type="button" data-act="correct-entry" style="${BTN}border:1px solid #2563eb;color:#2563eb;background:white;"><i class="fas fa-pen"></i> Request correction</button>` : ''}</div>
        ${me && !S.closed ? `<textarea rows="2" data-act="edit" style="width:100%;padding:8px 10px;border:1px solid #bfdbfe;border-radius:6px;font-size:13px;resize:vertical;">${esc(e.content)}</textarea>`
          : `<div data-text style="font-size:13px;white-space:pre-wrap;color:#374151;">${esc(e.content)}</div>`}
      </div>`;
    });
    if (!S.closed && o && !mine && !held) h += `<button type="button" data-act="add" style="${BTN}margin-top:8px;border:1px dashed #2563eb;color:#2563eb;background:white;"><i class="fas fa-plus"></i> Add new</button>`;
    box.innerHTML = h;

    // Wire the controls
    const fc = box.querySelector('[data-act=correct-field]');
    if (fc) fc.onclick = () => startCorrection('consult_field', o.id, label, () => openFieldCorrection(el, key));
    box.querySelectorAll('[data-eid]').forEach(row => {
      const id = +row.dataset.eid, e = entries(key).find(x => +x.id === id), st = row.querySelector('[data-st]');
      const ta = row.querySelector('textarea[data-act=edit]');
      if (ta) {
        let t, saved = ta.value.trim();
        const save = async () => {
          clearTimeout(t);
          const v = ta.value.trim();
          if (v === saved || !v) return;
          const j = await post({ action: 'entry_update', id, content: v });
          st.style.color = j.success ? '#059669' : '#dc2626'; st.textContent = j.success ? '✓ Saved' : (j.message || 'Save failed');
          if (j.success) { saved = v; e.content = v; setTimeout(() => { st.textContent = ''; }, 2500); }
        };
        ta.addEventListener('input', () => { clearTimeout(t); t = setTimeout(save, 1000); });
        ta.addEventListener('blur', save);
      }
      const del = row.querySelector('[data-act=del]');
      if (del) del.onclick = async () => {
        if (!confirm('Delete your entry?')) return;
        const j = await post({ action: 'entry_delete', id });
        if (!j.success) return alert(j.message || 'Delete failed');
        S.c.field_entries = S.c.field_entries.filter(x => +x.id !== id);
        decorate(elId, key); if (S.onChange) S.onChange(key);
      };
      const ce = row.querySelector('[data-act=correct-entry]');
      if (ce) ce.onclick = () => startCorrection('consult_entry', id, 'Added entry: ' + label, () => openEntryCorrection(row, e, elId, key));
    });
    const add = box.querySelector('[data-act=add]');
    if (add) add.onclick = () => openNewEntry(box, add, elId, key);
  }

  function openNewEntry(box, btn, elId, key) {
    btn.style.display = 'none';
    const d = document.createElement('div');
    d.style.cssText = 'margin-top:8px;border-left:3px solid #2563eb;padding:6px 10px;background:#eff6ff;border-radius:6px;';
    d.innerHTML = `<div style="font-size:11px;color:#6b7280;margin-bottom:4px;"><i class="fas fa-plus-circle"></i> Your new entry <span data-st></span></div>
      <textarea rows="2" placeholder="Write your own note for this field..." style="width:100%;padding:8px 10px;border:1px solid #bfdbfe;border-radius:6px;font-size:13px;resize:vertical;"></textarea>
      <div style="display:flex;gap:6px;justify-content:flex-end;margin-top:4px;"><button type="button" data-x style="${BTN}border:1px solid #e5e7eb;background:white;">Cancel</button>
      <button type="button" data-s style="${BTN}border:none;background:#2563eb;color:white;font-weight:600;">Save</button></div>`;
    btn.insertAdjacentElement('beforebegin', d);
    const ta = d.querySelector('textarea'); ta.focus();
    d.querySelector('[data-x]').onclick = () => { d.remove(); btn.style.display = ''; };
    d.querySelector('[data-s]').onclick = async (ev) => {
      const v = ta.value.trim();
      if (!v) return ta.focus();
      ev.target.disabled = true;
      const j = await post(Object.assign(S.body(), { action: 'entry_add', field: key, content: v }));
      if (!j.success) { ev.target.disabled = false; return alert(j.message || 'Save failed'); }
      S.c.field_entries = (S.c.field_entries || []).concat([j.data]);
      decorate(elId, key); if (S.onChange) S.onChange(key);
    };
  }

  // Approved correction of the user's own field: edit, then one save
  function openFieldCorrection(el, key) {
    el.readOnly = false; el.style.background = '#fffbeb'; el.focus();
    const box = document.getElementById('cfo-' + el.id);
    const b = document.createElement('button');
    b.type = 'button'; b.style.cssText = BTN + 'margin-top:6px;border:none;background:#d97706;color:white;font-weight:600;';
    b.innerHTML = '<i class="fas fa-check"></i> Save correction';
    box.appendChild(b);
    b.onclick = async () => {
      b.disabled = true;
      const body = S.body();
      if (key.startsWith('dental.')) body.dental_notes = { [key.slice(7)]: el.value.trim() }; else body[key] = el.value.trim();
      const j = await post(body);
      alert(j.success ? 'Correction saved and logged.' : (j.message || 'Save failed'));
      if (!j.success) { b.disabled = false; return; }
      b.remove(); el.readOnly = true; el.style.background = '#f9fafb';
    };
  }
  function openEntryCorrection(row, e, elId, key) {
    const txt = row.querySelector('[data-text]');
    const ta = document.createElement('textarea');
    ta.rows = 3; ta.value = e.content; ta.style.cssText = 'width:100%;padding:8px 10px;border:1px solid #fcd34d;background:#fffbeb;border-radius:6px;font-size:13px;';
    txt.replaceWith(ta);
    const b = document.createElement('button');
    b.type = 'button'; b.style.cssText = BTN + 'margin-top:6px;border:none;background:#d97706;color:white;font-weight:600;';
    b.innerHTML = '<i class="fas fa-check"></i> Save correction';
    row.appendChild(b);
    b.onclick = async () => {
      b.disabled = true;
      const j = await post({ action: 'entry_update', id: e.id, content: ta.value.trim() });
      alert(j.success ? 'Correction saved and logged.' : (j.message || 'Save failed'));
      if (!j.success) { b.disabled = false; return; }
      e.content = ta.value.trim(); decorate(elId, key);
    };
  }

  // Final diagnosis: chips of the owner stay theirs; diagnoses picked by someone else become their own "additional diagnoses"
  function decorateDiagnosis() {
    const sec = document.getElementById('sec-final-dx');
    if (!sec) return;
    let box = document.getElementById('cfo-diag');
    if (!box) {
      box = document.createElement('div'); box.id = 'cfo-diag'; box.style.cssText = 'margin-top:8px;';
      const ref = document.getElementById('f-recurrence-alerts');
      ref ? ref.insertAdjacentElement('beforebegin', box) : sec.appendChild(box);
    }
    const o = owner('diagnosis'), mine = o && +o.user_id === S.me, list = entries('diagnosis');
    let h = '';
    if (o) h += `<div style="font-size:11px;color:#6b7280;"><i class="fas fa-user-pen"></i> Final diagnosis by ${mine ? 'you' : esc(o.user_name)} · ${fmt(o.saved_at)}`
      + (mine && S.closed ? ` <button type="button" data-act="correct-dx" style="${BTN}border:1px solid #2563eb;color:#2563eb;background:white;"><i class="fas fa-pen"></i> Request correction</button>` : '') + `</div>`;
    if (o && !mine && !S.closed) h += `<div style="font-size:12px;color:#1e40af;margin-top:4px;"><i class="fas fa-info-circle"></i> Diagnoses you pick now are saved as your additional diagnoses.</div>`;
    if (list.length) h += `<div style="font-size:12px;font-weight:600;color:#374151;margin-top:8px;">Additional diagnoses</div><div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:4px;">`
      + list.map(e => { const me = +e.author_id === S.me;
        return `<span data-eid="${e.id}" title="${esc(e.author_name)} · ${fmt(e.created_at)}" style="display:inline-flex;align-items:center;gap:6px;padding:3px 9px;background:${me ? '#eff6ff' : '#f3f4f6'};border:1px solid ${me ? '#bfdbfe' : '#d1d5db'};border-radius:5px;font-size:13px;font-weight:600;color:#374151;">${esc(e.content)} <span style="font-weight:400;font-size:11px;color:#6b7280;">${me ? 'you' : esc(e.author_name)}</span>${me && !S.closed ? `<i class="fas fa-times" data-act="del" style="cursor:pointer;color:#9ca3af;font-size:11px;" title="Remove your diagnosis"></i>` : ''}</span>`; }).join('') + `</div>`;
    box.innerHTML = h;
    const cd = box.querySelector('[data-act=correct-dx]');
    if (cd) cd.onclick = () => startCorrection('consult_field', o.id, 'Final diagnosis', async () => {
      const v = prompt('Approved correction. Final diagnosis (separate several with commas):', (S.c.diagnosis || ''));
      if (v === null || !v.trim()) return;
      const j = await post(Object.assign(S.body(), { diagnosis: v.trim() }));
      alert(j.success ? 'Correction saved and logged. Reload the page to see it.' : (j.message || 'Save failed'));
    });
    box.querySelectorAll('[data-act=del]').forEach(x => x.onclick = async () => {
      const id = +x.closest('[data-eid]').dataset.eid;
      const j = await post({ action: 'entry_delete', id });
      if (!j.success) return alert(j.message || 'Delete failed');
      S.c.field_entries = S.c.field_entries.filter(e => +e.id !== id); decorateDiagnosis();
    });
  }

  // Take-home prescription on a closed visit: every line read-only; the prescriber of lines asks for a correction,
  // and once an administrator approves it, edits their own lines and saves once.
  function decorateRx() {
    const r = S.rx; if (!r) return;
    const sec = document.getElementById(r.section); if (!sec) return;
    const old = document.getElementById('cfo-rx'); if (old) old.remove();
    if (!S.closed) return;
    const lines = sec.querySelectorAll('.final-rx-row input, .final-rx-row select, .final-rx-row button, button[onclick^="addFinalRx"]');
    lines.forEach(el => { el.disabled = true; });
    let rows = []; try { rows = JSON.parse(S.c.prescription || '[]') || []; } catch (e) {}
    if (!rows.some(x => +x.by === S.me)) return;
    const bar = document.createElement('div');
    bar.id = 'cfo-rx'; bar.style.cssText = 'margin:8px 0;font-size:12px;color:#6b7280;display:flex;gap:8px;align-items:center;flex-wrap:wrap;';
    bar.innerHTML = `<span><i class="fas fa-lock"></i> This visit is closed.</span><button type="button" style="${BTN}border:1px solid #2563eb;color:#2563eb;background:white;"><i class="fas fa-pen"></i> Request correction of my lines</button>`;
    sec.querySelector('#final-rx-items').before(bar);
    bar.querySelector('button').onclick = () => startCorrection('consult_rx', S.c.id, 'Take-home prescription', () => {
      sec.querySelectorAll('.final-rx-row').forEach(row => {
        if (+row.dataset.by !== S.me) return;
        row.querySelectorAll('input,select').forEach(el => { el.disabled = false; el.style.background = '#fffbeb'; });
      });
      const b = document.createElement('button');
      b.type = 'button'; b.style.cssText = BTN + 'border:none;background:#d97706;color:white;font-weight:600;';
      b.innerHTML = '<i class="fas fa-check"></i> Save correction';
      bar.querySelector('button').replaceWith(b);
      b.onclick = async () => {
        b.disabled = true;
        const j = await post(Object.assign(S.body(), { prescription: r.collect() }));
        alert(j.success ? 'Correction saved and logged.' : (j.message || 'Save failed'));
        if (!j.success) { b.disabled = false; return; }
        b.remove(); lines.forEach(el => { el.disabled = true; el.style.background = ''; });
      };
    });
  }

  window.CFO = {
    // opts: api (consult endpoint), fields {elementId: field}, body() -> {visit_id, patient_id, department_id}, onChange(field),
    //       firstDoctorOnly [fields only the first doctor may write],
    //       rx {section: element id of the take-home prescription, collect() -> its lines}
    setup(opts) { Object.assign(S, opts); },
    apply(c) {
      if (!c) return;
      S.c = c; S.me = +c.me || 0; S.closed = !!c.visit_closed;
      Object.entries(S.fields).forEach(([id, key]) => decorate(id, key));
      decorateDiagnosis();
      decorateRx();
    },
    foreign(key) { const o = owner(key); return !!(o && +o.user_id !== S.me); },
    closed() { return S.closed; },
    // Input the user cannot fill because it is the first doctor's
    heldByFirst(elId) { const k = S.fields[elId], o = owner(k); return reserved(k) && !(o && +o.user_id === S.me); },
    me() { return S.me; },
    // Diagnosis owned by someone else: what this user picks becomes an additional diagnosis of theirs. Returns true when handled.
    async pickDiagnosis(name) {
      if (S.closed || !this.foreign('diagnosis')) return false;
      if (entries('diagnosis').some(e => e.content.toLowerCase() === String(name).toLowerCase())) return true;
      const j = await post(Object.assign(S.body(), { action: 'entry_add', field: 'diagnosis', content: name }));
      if (!j.success) { alert(j.message || 'Could not add the diagnosis'); return true; }
      S.c.field_entries = (S.c.field_entries || []).concat([j.data]);
      decorateDiagnosis();
      return true;
    }
  };
})();

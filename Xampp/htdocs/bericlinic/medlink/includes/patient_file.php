<?php // includes/patient_file.php — read-only "Patient File" modal. Include once per page, then call openPatientFile(patientId). ?>
<style>
#pf-overlay{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:10000;display:none;align-items:center;justify-content:center;padding:20px;opacity:0;transition:opacity .15s ease-out}
#pf-overlay.on{opacity:1}
#pf-box{background:#fff;border-radius:12px;width:100%;max-width:980px;max-height:92vh;display:flex;flex-direction:column;overflow:hidden}
#pf-tabs{display:flex;gap:4px;padding:0 16px;border-bottom:1px solid #e5e7eb;overflow-x:auto}
#pf-tabs button{padding:10px 12px;border:0;background:none;font-size:13px;font-weight:600;color:#6b7280;cursor:pointer;border-bottom:2px solid transparent;white-space:nowrap}
#pf-tabs button.on{color:var(--primary-color,#2563eb);border-bottom-color:var(--primary-color,#2563eb)}
#pf-body{padding:16px 20px;overflow:auto;font-size:13px;color:#1f2937}
#pf-body table{width:100%;border-collapse:collapse}
#pf-body th{text-align:left;font-size:11px;text-transform:uppercase;color:#6b7280;padding:6px 8px;border-bottom:1px solid #e5e7eb}
#pf-body td{padding:6px 8px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.pf-old{font-size:10px;background:#fef3c7;color:#92400e;border-radius:4px;padding:1px 6px;font-weight:600;margin-left:6px}
.pf-card{border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;margin-bottom:10px}
.pf-card b{display:block;margin-bottom:4px}
.pf-empty{color:#9ca3af;font-style:italic;padding:20px;text-align:center}
.pf-thumb{width:120px;height:90px;object-fit:cover;border-radius:6px;border:1px solid #e5e7eb}
</style>
<div id="pf-overlay" onclick="if(event.target===this)closePatientFile()">
  <div id="pf-box">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:14px 20px;border-bottom:1px solid #e5e7eb">
      <h3 id="pf-title" style="font-size:16px;font-weight:700"><i class="fas fa-folder-open"></i> Patient File</h3>
      <button onclick="closePatientFile()" style="border:0;background:none;font-size:20px;cursor:pointer;color:#6b7280" aria-label="Close">&times;</button>
    </div>
    <div id="pf-tabs"></div>
    <div id="pf-body"></div>
  </div>
</div>
<script>
(function(){
  const base = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/'));
  const esc = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\n/g,'<br>');
  const old = '<span class="pf-old">old system</span>';
  const empty = '<div class="pf-empty">Nothing on file</div>';
  const table = (heads, rows) => rows.length ? '<table><tr>' + heads.map(h => '<th>' + h + '</th>').join('') + '</tr>' +
      rows.map(r => '<tr>' + r.map(c => '<td>' + c + '</td>').join('') + '</tr>').join('') + '</table>' : empty;
  let D = null;

  const tabs = {
    Summary: d => { const p = d.patient, f = (l, v) => v ? '<div><b style="display:inline">' + l + ':</b> ' + esc(v) + '</div>' : '';
      return '<div class="pf-card">' + f('Patient no', p.patient_no) + f('Born', p.date_of_birth) + f('Gender', p.gender) + f('Phone', p.phone) +
        f('Address', p.address) + f('Blood group', p.blood_group) + f('Status', p.status) + f('Next of kin', p.next_of_kin) + '</div>' +
        '<div class="pf-card">' + (f('Allergies', p.allergies) + f('Chronic diseases', p.chronic_diseases) + f('Current medications', p.current_medications) +
        f('Medical alerts', p.medical_alerts) + f('Notes', p.notes) || empty) + '</div>' +
        '<div style="color:#6b7280">' + d.visits.length + ' visits · ' + d.lab.length + ' lab results · ' + d.documents.length + ' documents · ' + d.invoices.length + ' invoices</div>'; },
    Visits: d => !d.visits.length ? empty : d.visits.map(v => '<div class="pf-card"><b>' + esc(v.visit_date) + ' · ' + esc(v.visit_no) + ' · ' + esc(v.department || v.visit_type) +
        (v.doctor_name ? ' · Dr ' + esc(v.doctor_name) : '') + (v.visit_no.indexOf('VIS-L') === 0 ? old : '') + '</b>' +
        [['Complaint', v.complaint], ['History', v.history], ['Examination', v.examination], ['Echographic', v.echographic], ['Diagnosis', v.diagnosis], ['Treatment', v.treatment_plan], ['Notes', v.notes]]
          .filter(x => x[1] && x[1] !== '0').map(x => '<div><span style="color:#6b7280">' + x[0] + ':</span> ' + esc(x[1]) + '</div>').join('') + '</div>').join(''),
    Lab: d => table(['Date', 'Test', 'Result', 'Comment'], d.lab.map(l => [esc(l.result_time), esc(l.test) + old, esc(l.result), esc(l.comment)])) +
      (d.blood_counts.length ? '<h4 style="margin:14px 0 6px">Blood counts' + old + '</h4>' + table(['Date', 'WBC', 'RBC', 'HGB', 'HCT', 'MCV', 'MCH', 'MCHC', 'PLT'],
        d.blood_counts.map(b => [b.result_time, b.wbc, b.rbc, b.hgb, b.hct, b.mcv, b.mch, b.mchc, b.plt].map(esc))) : ''),
    Dental: d => d.dental.length ? d.dental.map(x => '<div class="pf-card"><b>' + esc(x.note_date) + old + '</b>' +
        [['Complaint', x.chief_complaint], ['History', x.history_of_illness], ['Medical notes', x.medical_notes], ['Extra-oral', x.extra_oral_exam], ['Intra-oral', x.intra_oral_exam],
         ['Investigation', x.investigation], ['Differential', x.differential], ['Impression', x.impression], ['Caries', x.dental_caries], ['Missing tooth', x.missing_tooth]]
          .filter(r => r[1] && r[1] !== '0').map(r => '<div><span style="color:#6b7280">' + r[0] + ':</span> ' + esc(r[1]) + '</div>').join('') + '</div>').join('') : empty,
    Hospital: d => table(['Admitted', 'By'], d.stays.map(s => [esc(s.admitted_on) + old, esc(s.admitted_by)])) +
      (d.ward_notes.length ? '<h4 style="margin:14px 0 6px">Ward notes' + old + '</h4>' + table(['Date', 'Doctor', 'Note'], d.ward_notes.map(w => [esc(w.noted_on), esc(w.doctor), esc(w.note)])) : '') +
      (d.appointments.length ? '<h4 style="margin:14px 0 6px">Appointments' + old + '</h4>' + table(['Date', 'Doctor', 'Status'], d.appointments.map(a => [esc(a.app_date), esc(a.doctor_name), esc({1:'Done',2:'Cancelled',3:'Waiting'}[a.status] || a.status)])) : ''),
    Documents: d => !d.documents.length ? empty : '<div style="display:flex;flex-wrap:wrap;gap:12px">' + d.documents.map(f => {
        const url = f.path ? base + '/' + f.path : '', img = /\.(jpe?g|png|gif)$/i.test(f.name || '');
        return '<div style="width:140px;font-size:11px">' + (f.found == 1 && url
          ? '<a href="' + esc(url) + '" target="_blank" rel="noopener">' + (img ? '<img class="pf-thumb" loading="lazy" src="' + esc(url) + '">' : '<div class="pf-thumb" style="display:flex;align-items:center;justify-content:center;background:#f3f4f6"><i class="fas fa-file fa-2x"></i></div>') + '</a>'
          : '<div class="pf-thumb" style="display:flex;align-items:center;justify-content:center;background:#f3f4f6;color:#9ca3af;text-align:center">file not recovered</div>') +
          '<div style="margin-top:4px;word-break:break-word">' + esc(f.name) + '</div><div style="color:#9ca3af">' + esc(String(f.date || '').substr(0, 10)) + (f.source === 'old system' ? old : '') + '</div></div>';
      }).join('') + '</div>',
    Invoices: d => table(['Date', 'Invoice', 'Total', 'Paid', 'Balance', 'Status'], d.invoices.map(i => [esc(String(i.created_at).substr(0, 10)), esc(i.invoice_no), esc(i.total), esc(i.paid_amount), esc(i.balance), esc(i.status)]))
  };

  function show(name) {
    document.querySelectorAll('#pf-tabs button').forEach(b => b.classList.toggle('on', b.dataset.t === name));
    document.getElementById('pf-body').innerHTML = tabs[name](D);
  }
  window.closePatientFile = () => { const o = document.getElementById('pf-overlay'); o.classList.remove('on'); setTimeout(() => o.style.display = 'none', 150); };
  window.openPatientFile = async function (pid) {
    if (!pid) return;
    const o = document.getElementById('pf-overlay'), body = document.getElementById('pf-body');
    o.style.display = 'flex'; requestAnimationFrame(() => o.classList.add('on'));
    body.innerHTML = '<div class="pf-empty">Loading…</div>'; document.getElementById('pf-tabs').innerHTML = '';
    try {
      const j = await (await fetch(window.location.origin + base + '/api.php?endpoint=patients/patient-file&patient_id=' + pid)).json();
      if (!j.success) { body.innerHTML = '<div class="pf-empty">' + esc(j.message) + '</div>'; return; }
      D = j.data;
      document.getElementById('pf-title').innerHTML = '<i class="fas fa-folder-open"></i> ' + esc(D.patient.first_name + ' ' + D.patient.last_name) + ' · ' + esc(D.patient.patient_no);
      document.getElementById('pf-tabs').innerHTML = Object.keys(tabs).map(t => '<button data-t="' + t + '" onclick="pfShow(\'' + t + '\')">' + t + '</button>').join('');
      show('Summary');
    } catch (e) { body.innerHTML = '<div class="pf-empty">Could not load the patient file.</div>'; }
  };
  window.pfShow = show;
})();
</script>

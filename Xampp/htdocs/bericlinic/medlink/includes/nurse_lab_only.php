<?php
// includes/nurse_lab_only.php: "Lab-only patients" panel on the Nurse Portal.
// Reception opens the visit in the Laboratory department; any nurse orders the tests (no prices shown),
// reception bills them, the lab does them, and the nurse reads and prints the results.
?>
<script src="js/lab-report.js?v=1"></script>
<div style="background:white;border-radius:12px;box-shadow:var(--shadow);margin-bottom:24px;overflow:hidden;">
  <div style="padding:14px 18px;border-bottom:1px solid var(--gray-100);display:flex;align-items:center;gap:8px;">
    <h3 style="font-size:15px;font-weight:600;color:var(--gray-900);margin:0;"><i class="fas fa-flask" style="color:#2563eb;margin-right:6px;"></i> Lab-only patients
      <span id="lo-count" style="background:#2563eb;color:white;padding:2px 10px;border-radius:20px;font-size:12px;font-weight:700;margin-left:6px;">0</span></h3>
    <span style="font-size:12px;color:var(--gray-500);margin-left:auto;">Patients who came only for lab tests (last 7 days)</span>
  </div>
  <table style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead><tr style="background:var(--gray-50);text-align:left;font-size:12px;color:var(--gray-600);text-transform:uppercase;">
      <th style="padding:10px 16px;">Patient</th><th style="padding:10px 16px;">Arrived</th><th style="padding:10px 16px;">Tests</th><th style="padding:10px 16px;">Payment</th><th style="padding:10px 16px;">Lab</th><th style="padding:10px 16px;text-align:center;">Actions</th></tr></thead>
    <tbody id="lo-tbody"><tr><td colspan="6" style="padding:24px;text-align:center;color:var(--gray-400);">Loading…</td></tr></tbody>
  </table>
</div>

<!-- Order lab tests -->
<div id="lo-order-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9000;align-items:flex-start;justify-content:center;overflow-y:auto;padding:16px;">
  <div style="background:white;border-radius:14px;width:100%;max-width:640px;margin:30px auto;overflow:hidden;box-shadow:0 25px 60px rgba(0,0,0,.25);">
    <div style="background:#2563eb;color:white;padding:16px 20px;display:flex;justify-content:space-between;align-items:center;">
      <div><div style="font-size:16px;font-weight:700;"><i class="fas fa-flask"></i> Order lab tests</div><div id="lo-order-sub" style="font-size:12px;opacity:.85;"></div></div>
      <button onclick="loCloseOrder()" style="background:none;border:none;color:white;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div style="padding:18px 20px;">
      <input id="lo-search" type="text" placeholder="Search a test…" oninput="loRenderTests()" autocomplete="off" style="width:100%;padding:9px 12px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;">
      <div id="lo-tests" style="max-height:230px;overflow-y:auto;border:1px solid var(--gray-100);border-radius:8px;margin-top:8px;"></div>
      <div style="font-size:12px;font-weight:700;margin:12px 0 4px;">Selected tests</div>
      <div id="lo-picked" style="display:flex;flex-wrap:wrap;gap:6px;min-height:28px;"></div>
      <textarea id="lo-notes" rows="2" placeholder="Notes for the lab (optional)" style="width:100%;margin-top:10px;padding:9px 12px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;"></textarea>
      <div id="lo-order-msg" style="display:none;margin-top:8px;padding:8px 10px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;"></div>
      <button id="lo-order-btn" onclick="loSubmitOrder()" style="margin-top:12px;width:100%;padding:11px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;"><i class="fas fa-paper-plane"></i> Send to reception for payment</button>
    </div>
  </div>
</div>

<!-- Results -->
<div id="lo-result-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9000;align-items:flex-start;justify-content:center;overflow-y:auto;padding:16px;">
  <div style="background:white;border-radius:14px;width:100%;max-width:760px;margin:30px auto;overflow:hidden;box-shadow:0 25px 60px rgba(0,0,0,.25);">
    <div style="background:#0f766e;color:white;padding:16px 20px;display:flex;justify-content:space-between;align-items:center;">
      <div><div style="font-size:16px;font-weight:700;"><i class="fas fa-file-medical"></i> Lab results</div><div id="lo-result-sub" style="font-size:12px;opacity:.85;"></div></div>
      <button onclick="document.getElementById('lo-result-modal').style.display='none'" style="background:none;border:none;color:white;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div style="padding:18px 20px;">
      <div id="lo-result-body"></div>
      <button id="lo-print-btn" onclick="loPrint()" style="margin-top:12px;padding:10px 22px;background:#0f766e;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;"><i class="fas fa-print"></i> Print results</button>
    </div>
  </div>
</div>

<script>
(function () {
  const api = ep => window._apiBase + '?endpoint=' + ep;
  const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const get = async u => (await fetch(u)).json();
  let rows = [], cur = null, services = [], picked = [], ins = {id: null, copay: 100}, results = [];

  const payText = s => ({unpaid: ['Not paid', '#fee2e2', '#991b1b'], partial: ['Part paid', '#fef3c7', '#92400e'], paid: ['Paid', '#d1fae5', '#065f46'], covered: ['Paid', '#d1fae5', '#065f46'], approved: ['Paid', '#d1fae5', '#065f46']}[s]);
  const pill = (t, bg, fg) => '<span style="padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600;background:' + bg + ';color:' + fg + ';">' + esc(t) + '</span>';

  async function load() {
    try {
      const j = await get(api('patients/visits&action=lab_only_visits'));
      if (!j.success) return;
      rows = j.data || [];
      document.getElementById('lo-count').textContent = rows.length;
      document.getElementById('lo-tbody').innerHTML = rows.length ? rows.map((v, i) => {
        const tests = +v.tests, done = +v.done, p = payText(v.pay_status);
        const lab = !tests ? pill('No tests yet', '#f3f4f6', '#6b7280') : done >= tests ? pill('Results ready', '#d1fae5', '#065f46') : pill(done + ' of ' + tests + ' done', '#dbeafe', '#1e40af');
        return '<tr style="border-bottom:1px solid var(--gray-100);"><td style="padding:10px 16px;"><div style="font-weight:600;">' + esc(v.patient_name) + '</div><div style="font-size:11px;color:var(--gray-500);">' + esc(v.patient_no) + ' · ' + esc(v.visit_no) + '</div></td>'
          + '<td style="padding:10px 16px;color:var(--gray-600);">' + esc(String(v.created_at || v.visit_date).replace('T', ' ').substring(0, 16)) + '</td>'
          + '<td style="padding:10px 16px;">' + tests + '</td>'
          + '<td style="padding:10px 16px;">' + (p ? pill(p[0], p[1], p[2]) : '<span style="color:var(--gray-400);">—</span>') + '</td>'
          + '<td style="padding:10px 16px;">' + lab + '</td>'
          + '<td style="padding:10px 16px;text-align:center;white-space:nowrap;"><button onclick="loOpenOrder(' + i + ')" style="padding:6px 12px;background:#2563eb;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-vial"></i> Order tests</button> '
          + '<button onclick="loOpenResults(' + i + ')" ' + (tests ? '' : 'disabled ') + 'style="padding:6px 12px;background:#0f766e;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;' + (tests ? '' : 'opacity:.4;cursor:not-allowed;') + '"><i class="fas fa-file-medical"></i> Results</button></td></tr>';
      }).join('') : '<tr><td colspan="6" style="padding:24px;text-align:center;color:var(--gray-400);">No lab-only patients. Reception opens a visit in the Laboratory department.</td></tr>';
    } catch (e) {}
  }

  // ---- order ----
  window.loOpenOrder = async function (i) {
    cur = rows[i]; picked = []; services = [];
    document.getElementById('lo-order-sub').textContent = cur.patient_name + ' · ' + cur.visit_no;
    document.getElementById('lo-search').value = ''; document.getElementById('lo-notes').value = '';
    document.getElementById('lo-order-msg').style.display = 'none';
    document.getElementById('lo-tests').innerHTML = '<div style="padding:12px;color:var(--gray-400);">Loading tests…</div>';
    loRenderPicked();
    document.getElementById('lo-order-modal').style.display = 'flex';
    ins = {id: null, copay: 100};
    try {
      const v = (await get(api('patients/visits&id=' + cur.id))).data || {};
      if ((v.company_id || v.insurance_id) && (v.payment_type === 'insurance' || v.payment_type === 'mixed') && (parseFloat(v.copayment_percentage) || 100) < 100) ins = {id: v.company_id || v.insurance_id, copay: parseFloat(v.copayment_percentage) || 100};
      const j = await get(api('patients/billing&action=services&priced=1&category=lab&visit_id=' + cur.id + (ins.id ? '&insurance_id=' + ins.id : '')));
      services = j.success ? (j.data || []) : [];
    } catch (e) {}
    loRenderTests();
  };
  window.loCloseOrder = () => { document.getElementById('lo-order-modal').style.display = 'none'; };
  window.loRenderTests = function () {
    const q = document.getElementById('lo-search').value.trim().toLowerCase();
    const list = services.filter(s => !picked.some(x => x.id === s.id) && (!q || String(s.name || '').toLowerCase().includes(q) || String(s.code || '').toLowerCase().includes(q))).slice(0, 60);
    document.getElementById('lo-tests').innerHTML = list.length ? list.map(s => '<div onclick="loPick(' + (+s.id) + ')" style="padding:8px 12px;cursor:pointer;border-bottom:1px solid var(--gray-100);font-size:13px;" onmouseover="this.style.background=\'var(--gray-50)\'" onmouseout="this.style.background=\'\'">' + esc(s.name) + '</div>').join('')
      : '<div style="padding:12px;color:var(--gray-400);">' + (services.length ? 'No test found' : 'No tests available') + '</div>';
  };
  window.loPick = function (id) { const s = services.find(x => +x.id === id); if (s) { picked.push(s); loRenderPicked(); loRenderTests(); } };
  window.loUnpick = function (id) { picked = picked.filter(x => +x.id !== id); loRenderPicked(); loRenderTests(); };
  function loRenderPicked() {
    document.getElementById('lo-picked').innerHTML = picked.length ? picked.map(s => '<span style="background:#dbeafe;color:#1e40af;border-radius:14px;padding:4px 10px;font-size:12px;">' + esc(s.name) + ' <a onclick="loUnpick(' + (+s.id) + ')" style="cursor:pointer;margin-left:4px;">&times;</a></span>').join('') : '<span style="font-size:12px;color:var(--gray-400);">None yet</span>';
  }
  window.loSubmitOrder = async function () {
    const msg = document.getElementById('lo-order-msg'), btn = document.getElementById('lo-order-btn');
    if (!picked.length) { msg.textContent = 'Select at least one test.'; msg.style.display = 'block'; return; }
    btn.disabled = true;
    try {
      const j = await (await fetch(api('patients/billing&action=lab_order'), {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({
        visit_id: cur.id, patient_id: cur.patient_id, order_type: 'lab', notes: document.getElementById('lo-notes').value.trim(),
        tests: picked.map(s => ({service_id: +s.id, name: s.name, price: parseFloat(s.unit_price) || 0})),
        insurance_id: ins.id, copayment_percentage: ins.copay})})).json();
      if (!j.success) throw new Error(j.message || 'Could not send the order');
      loCloseOrder(); alert('✓ Tests ordered. The patient can now go to reception to pay.'); load();
    } catch (e) { msg.textContent = e.message; msg.style.display = 'block'; }
    btn.disabled = false;
  };

  // ---- results ----
  window.loOpenResults = async function (i) {
    cur = rows[i];
    document.getElementById('lo-result-sub').textContent = cur.patient_name + ' · ' + cur.visit_no;
    document.getElementById('lo-result-body').innerHTML = '<div style="color:var(--gray-400);">Loading…</div>';
    document.getElementById('lo-result-modal').style.display = 'flex';
    try {
      const j = await get(api('consultation/consult&action=lab_results&visit_id=' + cur.id));
      results = (j.data || []).filter(o => !['cancelled', 'no_sample'].includes(o.status));
    } catch (e) { results = []; }
    document.getElementById('lo-print-btn').disabled = !results.some(o => o.status === 'completed');
    document.getElementById('lo-result-body').innerHTML = results.length ? results.map(o => '<div style="border:1px solid var(--gray-200);border-radius:8px;padding:10px 12px;margin-bottom:10px;"><div style="font-weight:700;margin-bottom:6px;">' + esc(o.test_name) + '</div>' + window.labReport.orderHTML(o) + '</div>').join('') : '<div style="color:var(--gray-400);">No tests ordered.</div>';
  };
  window.loPrint = function () {
    window.labReport.print({patient: {name: cur.patient_name, no: cur.patient_no, gender: cur.gender, dob: cur.date_of_birth}, visitNo: cur.visit_no, orders: results, nurse: (results[0] || {}).ordered_by_name});
  };

  load(); setInterval(() => { if (!document.hidden) load(); }, 20000);
})();
</script>

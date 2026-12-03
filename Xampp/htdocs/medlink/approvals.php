<?php
// approvals.php — Reception approves services that are not paid yet (pay later). Paid bills need no approval.
// Every portal's payment badge shows the result: Paid / Approved, pay later / Awaiting approval.
// Admin also approves storekeeper-verified internal requisitions from the Requisitions tab.
require_once __DIR__ . '/includes/header.php';
$apRoles = $_SESSION['user_data']['role_slugs'] ?? [];
$apIsAdmin = (bool)array_intersect($apRoles, ['admin', 'managing_director']);
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px;">
  <div>
    <h2 style="font-size:24px;font-weight:700;color:var(--gray-900);margin:0;"><i class="fas fa-user-check" style="color:var(--primary-color);margin-right:8px;"></i>Approvals</h2>
    <p id="ap-subtitle" style="color:var(--gray-500);font-size:13px;margin:3px 0 0 0;">Services waiting for payment. Collect the payment, or approve the service so the patient pays later.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <button id="ap-tab-pending" onclick="apShow('pending')" style="padding:9px 16px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;">Awaiting approval <span id="ap-count"></span></button>
    <button id="ap-tab-approved" onclick="apShow('approved')" style="padding:9px 16px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;">Approved today</button>
    <?php if ($apIsAdmin): ?>
    <button id="ap-tab-requisitions" onclick="apShow('requisitions')" style="padding:9px 16px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;"><i class="fas fa-boxes" style="margin-right:5px;"></i>Requisitions <span id="ap-req-count"></span></button>
    <?php endif; ?>
  </div>
</div>

<div style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;">
  <table style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead id="ap-thead">
      <tr style="background:var(--gray-50);text-align:left;color:var(--gray-600);font-size:12px;">
        <th style="padding:12px 16px;">Patient</th>
        <th style="padding:12px 16px;">Service</th>
        <th style="padding:12px 16px;">Bill</th>
        <th style="padding:12px 16px;text-align:right;">To pay</th>
        <th style="padding:12px 16px;" id="ap-col-action">Action</th>
      </tr>
    </thead>
    <tbody id="ap-tbody"><tr><td colspan="5" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading…</td></tr></tbody>
  </table>
</div>

<script>
const apAPI = window._apiBase + '?endpoint=patients/billing';
const apReqAPI = window._apiBase + '?endpoint=requisitions';
const AP_IS_ADMIN = <?php echo $apIsAdmin ? 'true' : 'false'; ?>;
const AP_PHASES = {consultation:'Consultation', lab:'Lab', laboratory:'Lab', radiology:'Imaging', imaging:'Imaging', procedure:'Procedure',
  pharmacy:'Pharmacy', medication:'Pharmacy', drug:'Pharmacy', emergency:'Emergency', nursing:'Nursing', accommodation:'Ward', tariff_adjustment:'Tariff change'};
const AP_TARIFFS = {east_africa:'Foreigner - East Africa', africa:'Foreigner - Africa', world:'Foreigner - Rest of the World'};
let apMode = 'pending', apRows = {};
const apEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const apMoney = n => Math.round(+n || 0).toLocaleString() + ' RWF';

function apShow(mode) {
  apMode = mode;
  ['pending', 'approved', 'requisitions'].forEach(m => {
    const b = document.getElementById('ap-tab-' + m);
    if (!b) return;
    b.style.background = m === mode ? 'var(--primary-color)' : 'white';
    b.style.color = m === mode ? 'white' : 'var(--gray-700)';
  });
  const sub = document.getElementById('ap-subtitle');
  const thead = document.getElementById('ap-thead');
  if (mode === 'requisitions') {
    sub.textContent = 'Storekeeper-verified requisitions awaiting admin approval. Approving deducts stock from store batches and posts the accounting Journal Entry.';
    thead.innerHTML = `<tr style="background:var(--gray-50);text-align:left;color:var(--gray-600);font-size:12px;">
      <th style="padding:12px 16px;">Requisition #</th>
      <th style="padding:12px 16px;">Requested By / Dept</th>
      <th style="padding:12px 16px;">Store &amp; Verified By</th>
      <th style="padding:12px 16px;text-align:center;">Items / Verified Qty</th>
      <th style="padding:12px 16px;text-align:right;">Est. Cost</th>
      <th style="padding:12px 16px;">Action</th>
    </tr>`;
  } else {
    sub.textContent = 'Services waiting for payment. Collect the payment, or approve the service so the patient pays later.';
    thead.innerHTML = `<tr style="background:var(--gray-50);text-align:left;color:var(--gray-600);font-size:12px;">
      <th style="padding:12px 16px;">Patient</th>
      <th style="padding:12px 16px;">Service</th>
      <th style="padding:12px 16px;">Bill</th>
      <th style="padding:12px 16px;text-align:right;">To pay</th>
      <th style="padding:12px 16px;" id="ap-col-action">${mode === 'pending' ? 'Action' : 'Status'}</th>
    </tr>`;
  }
  apLoad();
}

async function apLoadReqCount() {
  if (!AP_IS_ADMIN) return;
  try {
    const j = await (await fetch(apReqAPI + '&action=pending_approval&limit=1')).json();
    const el = document.getElementById('ap-req-count');
    if (el && j.success) {
      const cnt = j.data?.pagination?.total ?? (j.data?.requisitions?.length || 0);
      el.textContent = cnt ? '(' + cnt + ')' : '';
    }
  } catch (e) {}
}

async function apLoad() {
  if (apMode === 'requisitions') {
    await apLoadRequisitions();
    return;
  }
  apLoadReqCount();
  const tbody = document.getElementById('ap-tbody');
  try {
    const j = await (await fetch(apAPI + '&action=approvals&show=' + apMode)).json();
    if (!j.success) { tbody.innerHTML = `<tr><td colspan="5" style="padding:30px;text-align:center;color:#dc2626;">${apEsc(j.message)}</td></tr>`; return; }
    const rows = j.data || [];
    apRows = Object.fromEntries(rows.map(r => [r.id, r]));
    if (apMode === 'pending') document.getElementById('ap-count').textContent = rows.length ? '(' + rows.length + ')' : '';
    if (!rows.length) { tbody.innerHTML = `<tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:22px;display:block;margin-bottom:6px;"></i>${apMode === 'pending' ? 'Nothing waiting — every service is paid or approved.' : 'No approvals today.'}</td></tr>`; return; }
    tbody.innerHTML = rows.map(r => {
      const phases = [...new Set((r.categories || '').split(',').filter(Boolean).map(c => AP_PHASES[c] || c))].join(', ');
      const foreign = AP_TARIFFS[r.tariff_category] ? `<span style="padding:1px 6px;border-radius:8px;font-size:10px;font-weight:600;background:#fef3c7;color:#92400e;">${AP_TARIFFS[r.tariff_category]}</span>` : '';
      const btn = 'padding:6px 10px;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;';
      const approvedInfo = r.approved_at ? `<div style="font-size:11px;color:#1e40af;margin-top:4px;"><i class="fas fa-user-check"></i> Approved, pay later — ${apEsc(r.approved_by_name || 'Staff')}, ${apEsc(r.approved_at)}<br>${apEsc(r.approval_note)}</div>` : '';
      const action = apMode === 'pending'
        ? (r.approved_at
            // approved to pay later: stays here until the patient pays
            ? `<button onclick="apPayOpen(${r.id})" style="${btn}background:var(--success-color);"><i class="fas fa-check"></i> Paid</button>${approvedInfo}`
            : `<div style="display:flex;gap:6px;flex-wrap:wrap;">
                 <button onclick="apPayOpen(${r.id})" style="${btn}background:var(--success-color);"><i class="fas fa-money-bill-wave"></i> Collect payment</button>
                 <button onclick="apApprove(${r.id})" style="${btn}background:#1e40af;"><i class="fas fa-user-check"></i> Approve, pay later</button>
               </div>`)
        : `<div style="font-weight:600;color:#059669;"><i class="fas fa-check-circle"></i> Paid ${apMoney(r.paid_amount)}</div>${approvedInfo}`;
      return `<tr style="border-top:1px solid var(--gray-100);vertical-align:top;">
        <td style="padding:12px 16px;"><div style="font-weight:600;color:var(--gray-900);">${apEsc(r.patient_name)}</div>
          <div style="font-size:11px;color:var(--gray-500);">${apEsc(r.patient_no)} · <span style="font-family:monospace;">${apEsc(r.visit_no)}</span> ${foreign}</div></td>
        <td style="padding:12px 16px;"><div style="font-weight:600;">${apEsc(phases)}</div><div style="font-size:11px;color:var(--gray-500);max-width:340px;">${apEsc(r.items)}</div></td>
        <td style="padding:12px 16px;font-size:12px;"><div style="font-family:monospace;">${apEsc(r.invoice_no)}</div><div style="color:var(--gray-500);">${apEsc(r.created_at)}</div></td>
        <td style="padding:12px 16px;text-align:right;font-weight:700;color:${apMode === 'pending' ? '#dc2626' : '#059669'};">${apMoney(apMode === 'pending' ? r.balance : r.total)}${apMode === 'pending' && +r.paid_amount > 0 ? `<div style="font-size:11px;font-weight:400;color:#059669;">paid ${apMoney(r.paid_amount)}</div>` : ''}</td>
        <td style="padding:12px 16px;">${action}</td>
      </tr>`;
    }).join('');
  } catch (e) {
    tbody.innerHTML = `<tr><td colspan="5" style="padding:30px;text-align:center;color:#dc2626;">Error: ${apEsc(e.message)}</td></tr>`;
  }
}

async function apApprove(invoiceId) {
  const r = apRows[invoiceId];
  const note = prompt(`Approve ${r.patient_name} to receive this service and pay ${apMoney(r.balance)} later?\n\nReason (required):`);
  if (note === null) return;
  if (note.trim().length < 3) { alert('Write the reason (at least 3 characters).'); return; }
  try {
    const j = await (await fetch(apAPI + '&action=approve', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({invoice_ids: [invoiceId], note: note.trim()})})).json();
    alert(j.message);
    apLoad();
  } catch (e) { alert('Request failed: ' + e.message); }
}

// Collect payment here (same API as Invoicing): Dr cash/bank account, Cr patient receivable
let apCashOpts = null;
async function apPayOpen(invoiceId) {
  const r = apRows[invoiceId];
  if (apCashOpts === null) {
    try {
      const j = await (await fetch(window._apiBase + '?endpoint=finance/chart-of-accounts&action=cash_balances')).json();
      apCashOpts = ((j.data && j.data.accounts) || []).filter(a => a.account_group === 'cash').map(a => `<option value="${a.id}">${apEsc(a.account_name)}</option>`).join('');
    } catch (e) { apCashOpts = ''; }
  }
  const due = Math.round(r.balance);
  const m = document.createElement('div');
  m.id = 'ap-pay-modal';
  m.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  const field = 'width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;';
  m.innerHTML = `<div style="background:white;border-radius:12px;width:440px;max-width:95vw;padding:22px;">
    <div style="display:flex;justify-content:space-between;margin-bottom:14px;"><h3 style="font-size:16px;font-weight:600;margin:0;"><i class="fas fa-money-bill-wave" style="color:#16a34a;"></i> Collect payment</h3>
      <button onclick="document.getElementById('ap-pay-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
    <div style="background:var(--gray-50);border-radius:8px;padding:10px 12px;margin-bottom:14px;font-size:13px;">
      <div><strong>${apEsc(r.patient_name)}</strong> · ${apEsc(r.visit_no)} · ${apEsc(r.invoice_no)}</div>
      <div style="font-size:12px;color:var(--gray-500);margin-top:3px;">${apEsc(r.items)}</div>
      <div style="margin-top:6px;font-size:15px;font-weight:700;color:#dc2626;">To pay: ${apMoney(due)}</div></div>
    <label style="font-size:12px;font-weight:600;">Amount</label>
    <input id="ap-pay-amount" type="number" min="1" max="${due}" value="${due}" style="${field}margin:4px 0 10px;">
    <label style="font-size:12px;font-weight:600;">Payment method</label>
    <select id="ap-pay-method" style="${field}margin:4px 0 10px;"><option value="cash">Cash</option><option value="mobile_money">Mobile Money</option><option value="mtn_momo">MTN MoMo</option><option value="bank">Bank Transfer</option></select>
    <label style="font-size:12px;font-weight:600;">Receive into</label>
    <select id="ap-pay-account" style="${field}margin:4px 0 10px;">${apCashOpts || '<option value="1003">Petty Cash</option>'}</select>
    <label style="font-size:12px;font-weight:600;">Reference (optional)</label>
    <input id="ap-pay-ref" placeholder="Receipt / MoMo ref" style="${field}margin:4px 0 14px;">
    <button id="ap-pay-btn" onclick="apPayConfirm(${r.id})" style="width:100%;padding:11px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;"><i class="fas fa-check"></i> Confirm payment</button>
  </div>`;
  document.body.appendChild(m);
  const petty = [...document.getElementById('ap-pay-account').options].find(o => /petty/i.test(o.text));
  if (petty) petty.selected = true; // cash goes to the till by default
}

async function apPayConfirm(invoiceId) {
  const r = apRows[invoiceId];
  const amount = Math.round(+document.getElementById('ap-pay-amount').value || 0);
  if (amount <= 0 || amount > Math.round(r.balance)) { alert('Enter an amount between 1 and ' + apMoney(r.balance) + '.'); return; }
  const btn = document.getElementById('ap-pay-btn');
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving…';
  try {
    const j = await (await fetch(apAPI + '&action=record_payment_full', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({
      invoice_id: r.id, patient_amount: amount, insurance_amount: 0, insurance_id: r.insurance_id || 0,
      bank_account_id: parseInt(document.getElementById('ap-pay-account').value), payment_method: document.getElementById('ap-pay-method').value,
      reference: document.getElementById('ap-pay-ref').value.trim()})})).json();
    if (!j.success) { alert(j.message || 'Payment failed'); btn.disabled = false; btn.innerHTML = '<i class="fas fa-check"></i> Confirm payment'; return; }
    document.getElementById('ap-pay-modal').remove();
    alert('✓ Payment of ' + apMoney(amount) + ' recorded' + (amount < Math.round(r.balance) ? ' — still to pay: ' + apMoney(r.balance - amount) : ''));
    apLoad();
  } catch (e) { alert('Request failed: ' + e.message); btn.disabled = false; }
}

async function apLoadRequisitions() {
  const tbody = document.getElementById('ap-tbody');
  tbody.innerHTML = '<tr><td colspan="6" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading store requisitions…</td></tr>';
  try {
    const j = await (await fetch(apReqAPI + '&action=pending_approval&limit=100')).json();
    if (!j.success) {
      tbody.innerHTML = `<tr><td colspan="6" style="padding:30px;text-align:center;color:#dc2626;">${apEsc(j.message || 'Failed to load requisitions')}</td></tr>`;
      return;
    }
    const rows = j.data?.requisitions || [];
    const cntEl = document.getElementById('ap-req-count');
    if (cntEl) cntEl.textContent = rows.length ? '(' + rows.length + ')' : '';
    if (!rows.length) {
      tbody.innerHTML = '<tr><td colspan="6" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:22px;display:block;margin-bottom:6px;"></i>No verified requisitions awaiting admin approval.</td></tr>';
      return;
    }
    const prColors = {low:'#6b7280', normal:'#2563eb', high:'#f59e0b', urgent:'#dc2626'};
    tbody.innerHTML = rows.map(r => {
      const verifier = r.verifier_first ? `${r.verifier_first} ${r.verifier_last || ''}`.trim() : 'Storekeeper';
      const verifiedQty = parseInt(r.approved_qty || 0);
      const reqQty = parseInt(r.total_qty || 0);
      const btn = 'padding:6px 10px;color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;';
      return `<tr style="border-top:1px solid var(--gray-100);vertical-align:top;">
        <td style="padding:12px 16px;">
          <div style="font-family:monospace;font-weight:700;color:var(--primary-color);">${apEsc(r.requisition_no)}</div>
          <div style="font-size:11px;color:var(--gray-500);margin-top:2px;">${apEsc((r.created_at || '').slice(0, 10))} · <span style="padding:1px 6px;border-radius:6px;font-size:10px;font-weight:700;text-transform:uppercase;background:${prColors[r.priority]||'#6b7280'}15;color:${prColors[r.priority]||'#6b7280'};">${apEsc(r.priority)}</span></div>
        </td>
        <td style="padding:12px 16px;">
          <div style="font-weight:600;color:var(--gray-900);">${apEsc(r.requester_first)} ${apEsc(r.requester_last)}</div>
          <div style="font-size:11px;color:var(--gray-500);"><i class="fas fa-building" style="margin-right:3px;"></i>${apEsc(r.dept_name || 'General')}</div>
          ${r.purpose ? `<div style="font-size:11px;color:var(--gray-500);margin-top:2px;max-width:260px;">${apEsc(r.purpose)}</div>` : ''}
        </td>
        <td style="padding:12px 16px;">
          <div style="font-weight:600;"><i class="fas fa-warehouse" style="color:var(--gray-400);margin-right:4px;"></i>${apEsc(r.store_name)}</div>
          <div style="font-size:11px;color:#059669;margin-top:2px;"><i class="fas fa-clipboard-check"></i> Verified by ${apEsc(verifier)}</div>
          ${r.verification_remarks ? `<div style="font-size:11px;color:var(--gray-500);margin-top:2px;">"${apEsc(r.verification_remarks)}"</div>` : ''}
        </td>
        <td style="padding:12px 16px;text-align:center;">
          <div style="font-weight:700;">${r.item_count} item(s)</div>
          <div style="font-size:11px;color:var(--gray-600);">${verifiedQty} / ${reqQty} units</div>
        </td>
        <td style="padding:12px 16px;text-align:right;font-weight:700;color:var(--gray-900);">${apMoney(r.total_estimated_cost)}</td>
        <td style="padding:12px 16px;">
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button onclick="apReqApproveModal(${r.id})" style="${btn}background:var(--success-color);"><i class="fas fa-check-circle"></i> Review &amp; Approve</button>
            <button onclick="apReqReject(${r.id}, '${apEsc(r.requisition_no)}')" style="${btn}background:#dc2626;"><i class="fas fa-times-circle"></i> Reject</button>
          </div>
        </td>
      </tr>`;
    }).join('');
  } catch (e) {
    tbody.innerHTML = `<tr><td colspan="6" style="padding:30px;text-align:center;color:#dc2626;">Error: ${apEsc(e.message)}</td></tr>`;
  }
}

async function apReqApproveModal(id) {
  try {
    const j = await (await fetch(apReqAPI + '&id=' + id)).json();
    if (!j.success) { alert(j.message || 'Failed to load requisition'); return; }
    const d = j.data;
    let totalCost = 0;
    const itemRows = (d.items || []).map(i => {
      const reqQty = parseInt(i.quantity_requested || 0);
      const verQty = i.quantity_approved !== null ? parseInt(i.quantity_approved || 0) : reqQty;
      const price = parseFloat(i.unit_price || 0);
      const sub = verQty * price;
      totalCost += sub;
      return `<tr style="border-top:1px solid var(--gray-100);">
        <td style="padding:9px 12px;"><div style="font-weight:600;">${apEsc(i.item_code ? i.item_code + ' — ' : '')}${apEsc(i.item_name)}</div><div style="font-size:11px;color:var(--gray-500);">Stock in store: ${apEsc(i.current_stock)}</div></td>
        <td style="padding:9px 12px;text-align:right;">${apMoney(price)}</td>
        <td style="padding:9px 12px;text-align:center;">${reqQty}</td>
        <td style="padding:9px 12px;text-align:center;font-weight:700;color:#059669;">${verQty}</td>
        <td style="padding:9px 12px;text-align:right;font-weight:700;">${apMoney(sub)}</td>
      </tr>`;
    }).join('');
    const verifier = d.verifier_first ? `${d.verifier_first} ${d.verifier_last || ''}`.trim() : 'Storekeeper';
    const m = document.createElement('div');
    m.id = 'ap-req-modal';
    m.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.55);display:flex;align-items:flex-start;justify-content:center;padding:16px;overflow-y:auto;';
    m.innerHTML = `<div style="background:white;border-radius:14px;width:740px;max-width:95vw;margin:24px auto;padding:24px;position:relative;box-shadow:0 20px 40px rgba(0,0,0,0.2);">
      <button onclick="document.getElementById('ap-req-modal').remove()" style="position:absolute;top:14px;right:16px;border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
      <h3 style="font-size:18px;font-weight:700;margin:0 0 4px 0;"><i class="fas fa-boxes" style="color:#059669;margin-right:8px;"></i>Approve Requisition: ${apEsc(d.requisition_no)}</h3>
      <p style="font-size:12px;color:var(--gray-500);margin:0 0 14px 0;">Approving deducts verified quantities from <strong>${apEsc(d.store_name)}</strong> and posts the accounting Journal Entry.</p>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;background:var(--gray-50);padding:12px;border-radius:8px;border:1px solid var(--gray-200);font-size:12px;margin-bottom:14px;">
        <div><span style="color:var(--gray-500);display:block;font-size:11px;">Requested By</span><strong>${apEsc(d.requester_first)} ${apEsc(d.requester_last)}</strong></div>
        <div><span style="color:var(--gray-500);display:block;font-size:11px;">Department</span><strong>${apEsc(d.dept_name || 'General')}</strong></div>
        <div><span style="color:var(--gray-500);display:block;font-size:11px;">Source Store</span><strong>${apEsc(d.store_name)}</strong></div>
        <div><span style="color:var(--gray-500);display:block;font-size:11px;">Verified By</span><strong>${apEsc(verifier)}</strong></div>
        ${d.verification_remarks ? `<div style="grid-column:1/-1;"><span style="color:var(--gray-500);display:block;font-size:11px;">Storekeeper Remarks</span>${apEsc(d.verification_remarks)}</div>` : ''}
      </div>
      <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;margin-bottom:14px;">
        <table style="width:100%;border-collapse:collapse;font-size:12px;">
          <thead><tr style="background:var(--gray-100);"><th style="padding:8px 12px;text-align:left;">Item</th><th style="padding:8px 12px;text-align:right;">Unit Cost</th><th style="padding:8px 12px;text-align:center;">Requested</th><th style="padding:8px 12px;text-align:center;">Verified</th><th style="padding:8px 12px;text-align:right;">Value</th></tr></thead>
          <tbody>${itemRows}</tbody>
          <tfoot><tr style="background:var(--gray-50);border-top:2px solid var(--gray-200);font-weight:700;"><td colspan="4" style="padding:9px 12px;text-align:right;">Total to Post &amp; Deduct:</td><td style="padding:9px 12px;text-align:right;color:#059669;font-size:14px;">${apMoney(totalCost)}</td></tr></tfoot>
        </table>
      </div>
      <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Approval Remarks (optional)</label>
      <textarea id="ap-req-remarks" rows="2" placeholder="Optional approval remarks..." style="width:100%;padding:8px 10px;border:1px solid var(--gray-300);border-radius:6px;font-size:13px;margin-bottom:14px;"></textarea>
      <div style="display:flex;gap:10px;">
        <button id="ap-req-confirm-btn" onclick="apReqApproveConfirm(${d.id})" style="flex:2;padding:11px;background:var(--success-color);color:white;border:none;border-radius:8px;font-weight:700;cursor:pointer;"><i class="fas fa-check-circle"></i> Approve, Reduce Stock &amp; Post Expense</button>
        <button onclick="document.getElementById('ap-req-modal').remove()" style="padding:11px 18px;background:white;color:var(--gray-700);border:1px solid var(--gray-300);border-radius:8px;cursor:pointer;">Cancel</button>
      </div>
    </div>`;
    document.body.appendChild(m);
  } catch (e) { alert('Error: ' + e.message); }
}

async function apReqApproveConfirm(id) {
  const btn = document.getElementById('ap-req-confirm-btn');
  const remarks = (document.getElementById('ap-req-remarks')?.value || '').trim();
  if (!confirm('Approve this requisition? This will deduct stock from store batches and create a Journal Entry.')) return;
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Approving…';
  try {
    const j = await (await fetch(apReqAPI + '&action=approve&id=' + id, {
      method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({remarks})
    })).json();
    if (!j.success) { alert(j.message || 'Approval failed'); btn.disabled = false; btn.innerHTML = '<i class="fas fa-check-circle"></i> Approve, Reduce Stock &amp; Post Expense'; return; }
    document.getElementById('ap-req-modal').remove();
    alert('✓ Requisition approved!' + (j.data?.journal_reference ? '\nJournal Entry: ' + j.data.journal_reference : ''));
    apLoadRequisitions();
  } catch (e) { alert('Request failed: ' + e.message); btn.disabled = false; }
}

async function apReqReject(id, reqNo) {
  const remarks = prompt(`Reject requisition ${reqNo}?\n\nReason (required):`);
  if (remarks === null) return;
  if (remarks.trim().length < 2) { alert('Rejection remarks required.'); return; }
  try {
    const j = await (await fetch(apReqAPI + '&action=reject&id=' + id, {
      method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({remarks: remarks.trim()})
    })).json();
    alert(j.message || (j.success ? 'Rejected' : 'Failed'));
    apLoadRequisitions();
  } catch (e) { alert('Request failed: ' + e.message); }
}

const apInitTab = new URLSearchParams(window.location.search).get('tab');
apShow((apInitTab === 'requisitions' && AP_IS_ADMIN) ? 'requisitions' : 'pending');
setInterval(() => { if (!document.hidden) apLoad(); }, 30000); // new orders from the doctors appear by themselves
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

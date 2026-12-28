// BERI CLINIC patient invoice layout, shared by the proforma, paid and final invoices (invoicing.php).
// Uses letterhead() (header.php), iEsc() and calcInvoiceItemShares() / invMergeLines() (invoicing.php).

const INVDOC_GROUPS = { lab: 'Exam', laboratory: 'Exam', radiology: 'Imaging', imaging: 'Imaging', procedure: 'Procedure',
  pharmacy: 'Drug', medication: 'Drug', drug: 'Drug', consumable: 'Consumable', hospitalization: 'Hospitalisation', other: 'Other' };

// Tag each line with its own invoice's payer, so lines of different invoices keep their own split
function invDocTag(items, inv) {
  const isIns = ['insurance', 'mixed'].includes(String(inv.payment_type || '').toLowerCase()) || +inv.beri_share > 0; // BERI employee's Self Pay bill: BERI pays 85%
  const copay = parseFloat(inv.copayment_percentage ?? (isIns ? 15 : 100));
  return (items || []).map(it => ({ ...it, _isIns: isIns, _copay: isIns ? copay : 100 }));
}

// Watermark from Hospital Settings; fallbackText when it is switched off
function invDocWatermark(hs, fallbackText) {
  const on = hs.watermark_enabled === '1';
  const pos = `position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(${hs.watermark_rotation || -30}deg);opacity:${on ? (parseInt(hs.watermark_opacity) || 15) / 100 : 0.07};pointer-events:none;z-index:0;`;
  if (on && hs.watermark_type === 'image' && hs.watermark_image) return `<div style="${pos}"><img src="${hs.watermark_image}" style="width:220px;height:auto;"></div>`;
  return `<div style="${pos}font-size:${on ? (hs.watermark_size || 40) : 60}px;color:${(on && hs.watermark_color) || '#94a3b8'};font-weight:700;white-space:nowrap;">${iEsc((on && hs.watermark_text) || fallbackText || hs.hospital_name || '')}</div>`;
}

// Patient box data of a visit (patient, visit type, insurance member number)
async function invDocVisitInfo(visitId) {
  try {
    const j = await (await fetch(billAPI + '&action=final_invoice&visit_id=' + visitId)).json();
    return j.success ? j.data : null;
  } catch (e) { return null; }
}

// "Received By / on" from the completed payments of the given invoices
function invDocReceived(invoices) {
  const names = new Set(); let on = '';
  (invoices || []).forEach(inv => {
    const recs = (inv.payment_records || inv.receipts || []).filter(r => !r.status || r.status === 'completed');
    recs.forEach(r => { if (r.received_by_name) names.add(r.received_by_name); const d = String(r.payment_date || '').substring(0, 10); if (d > on) on = d; });
    const n = (inv.payment_received_by_name || inv.received_by_name || '').trim(); if (n && recs.length) names.add(n);
  });
  return { by: [...names].join(', '), on };
}

// d: {fi, hs, patient:{name,gender,dob,phone,patient_no,visit_type}, insurer, invoiceNos, items (tagged), total, patient_share, insurance_share, paid, receivedBy, receivedOn, wmText}
function invDocumentHTML(d) {
  const fv = (d.fi && d.fi.visit) || {}, ins = (d.fi && d.fi.insurance) || null, p = d.patient || {};
  const name = (fv.first_name ? fv.first_name + ' ' + (fv.last_name || '') : p.name) || '—';
  const cap = s => String(s || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
  const whole = n => Math.round(parseFloat(n) || 0).toLocaleString('en-US') + 'Rwf';
  const money = n => (Math.round(parseFloat(n) || 0)).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + 'Rwf';
  const type = String(fv.visit_type || p.visit_type || '').toLowerCase();
  const status = type === 'inpatient' ? 'Inpatient' : type === 'emergency' ? 'Emergency' : 'Outpatient';

  const items = invMergeLines(d.items);
  const insured = items.some(it => it._isIns) || (d.insurance_share || 0) > 0;
  const explicit = items.some(it => parseInt(it.apply_insurance || 0) > 0 || parseFloat(it.insurance_price || 0) > 0);
  const lines = items.map(it => {
    const s = calcInvoiceItemShares(it, !!it._isIns, it._copay ?? 100, explicit);
    const pct = s.lineTotal > 0 ? Math.round(s.patShare / s.lineTotal * 100) : (it._copay ?? 100);
    return { ...s, pct, // BERI employee: the "[Ins. pays .. | Pt. pays ..]" note written at ordering no longer applies
      description: String(it.description || '').replace(/^Consultation Fee\s*[—–-]\s*/i, 'Consultation - ').replace(it.beri_patient_pct != null ? /\s*\[[^\]]*Pt\. pays[^\]]*\]/ : /$^/, ''), category: String(it.category || 'other').toLowerCase(), priv: +it.is_private };
  });
  const insurerName = insured ? (d.insurer || (ins && ins.company) || 'Insurance') : 'PRIVATE';
  const headPct = insured ? ((d.items.find(it => it._isIns) || {})._copay ?? (ins && ins.copayment_percentage) ?? 100) : 100;

  const cell = (v, align, bold) => `<td style="border:none;padding:4px 8px;text-align:${align || 'left'};${bold ? 'font-weight:700;' : ''}vertical-align:top;">${v}</td>`;
  const head = (v, align) => `<th style="border:none;border-bottom:1px solid #222;padding:4px 8px;text-align:${align || 'left'};font-weight:700;background:none;">${v}</th>`;
  const box = (headRow, rows) => `<table style="width:100%;border-collapse:collapse;border:1px solid #222;margin-bottom:6px;"><thead><tr style="background:none;">${headRow}</tr></thead><tbody>${rows}</tbody></table>`;

  let tables = '';
  const consults = lines.filter(l => l.category === 'consultation');
  if (consults.length) tables += box(
    head('Type of Consultation', 'center') + head('%', 'right') + head('Balance', 'right') + head('Patient', 'right') + head('Insurance', 'right'),
    consults.map(l => `<tr style="page-break-inside:avoid;">${cell(iEsc(l.description) + (l.priv ? ' <strong>(PRIVATE)</strong>' : ''))}${cell(l.pct + '%', 'right')}${cell(whole(l.lineTotal), 'right')}${cell(whole(l.patShare), 'right')}${cell(whole(l.insShare), 'right')}</tr>`).join(''));
  const groups = {};
  lines.filter(l => l.category !== 'consultation').forEach(l => { const g = INVDOC_GROUPS[l.category] || cap(l.category); (groups[g] = groups[g] || []).push(l); });
  Object.keys(groups).forEach(g => {
    const sum = k => groups[g].reduce((s, l) => s + l[k], 0);
    tables += box(
      head(iEsc(g), 'center') + head('%', 'right') + head('Qty', 'center') + head('P/U', 'right') + head('T/P', 'right') + head('Patient', 'right') + head('Insurance', 'right'),
      groups[g].map(l => `<tr style="page-break-inside:avoid;">${cell(iEsc(l.description) + (l.priv ? ' <strong>(PRIVATE)</strong>' : ''))}${cell(l.pct + '%', 'right')}${cell(l.qty, 'center')}${cell(whole(l.unitPrice), 'right')}${cell(whole(l.lineTotal), 'right')}${cell(money(l.patShare), 'right')}${cell(money(l.insShare), 'right')}</tr>`).join('')
      + `<tr>${cell('Total', 'center', true)}${cell('')}${cell('')}${cell('')}${cell(money(sum('lineTotal')), 'right', true)}${cell(money(sum('patShare')), 'right', true)}${cell(money(sum('insShare')), 'right', true)}</tr>`);
  });
  if (!tables) tables = box(head('Exam', 'center'), `<tr>${cell('No billable items found.', 'center')}</tr>`);

  let due = Math.max(0, Math.round(d.patient_share) - Math.round(d.paid || 0));
  if (due <= 1.05) due = 0;
  const now = new Date(), two = n => String(n).padStart(2, '0');
  const printed = `${now.toLocaleDateString('en-US', { weekday: 'short' })} ${now.getDate()}, ${now.toLocaleDateString('en-US', { month: 'short' })} ${now.getFullYear()} ${two(now.getHours())}:${two(now.getMinutes())}:${two(now.getSeconds())}`;
  const info = (label, value) => `<div style="margin-bottom:3px;">${label}: <strong>${iEsc(value || '—')}</strong></div>`;
  const dob = String(fv.date_of_birth || p.dob || '').substring(0, 10).replace(/-/g, '/');

  return `<div style="font-family:Verdana,Arial,sans-serif;font-size:11px;line-height:1.45;padding:20px;color:#111;background:white;position:relative;overflow:hidden;box-sizing:border-box;">
    ${invDocWatermark(d.hs || {}, d.wmText)}
    <div style="position:relative;z-index:1;">
      ${letterhead()}
      <div style="display:grid;grid-template-columns:1.2fr 1.1fr 1fr;gap:10px;margin:8px 0 14px;">
        <div>${info('Name', name)}${info('Gender', cap(fv.gender || p.gender))}${info('Patient No', fv.patient_no || p.patient_no)}</div>
        <div>${info('Insurance', insurerName + (d.items.some(it => it.beri_patient_pct != null) ? '' : ' - ' + Math.round(headPct) + '%'))}${insured ? info('Member No', ins && ins.member_number) : ''}</div>
        <div style="text-align:right;">${info('Date of birth', dob)}${info('Phone', fv.phone || p.phone)}${info('Status', status)}</div>
      </div>
      <div style="text-align:center;margin-bottom:6px;font-size:12px;">Invoice n<sup>o</sup> <strong>${iEsc(d.invoiceNos || '—')}</strong></div>
      ${tables}
      <div style="display:flex;gap:0;margin-top:10px;page-break-inside:avoid;">
        <table style="flex:3;border-collapse:collapse;border:1px solid #222;"><thead><tr style="background:none;">${head('')}${head('Total Amount', 'right')}${head('Patient', 'right')}${head('Insurance', 'right')}</tr></thead>
          <tbody><tr>${cell('Final Balance', 'left', true)}${cell(money(d.total), 'right', true)}${cell(money(d.patient_share), 'right', true)}${cell(money(d.insurance_share), 'right', true)}</tr></tbody></table>
        <table style="flex:2;border-collapse:collapse;border:1px solid #222;"><thead><tr style="background:none;">${head('Paid', 'center')}${head('Remaining', 'center')}</tr></thead>
          <tbody><tr>${cell(money(d.paid), 'center')}${cell(money(due), 'center', true)}</tr></tbody></table>
      </div>
      <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-top:28px;page-break-inside:avoid;">
        <strong>Cashier signature</strong>
        <div style="text-align:right;">
          <div>Received By: <strong>${iEsc(d.receivedBy || '—')}</strong></div>
          <div>Received on: <strong>${iEsc(d.receivedOn || '—')}</strong></div>
          <div>print time: <strong>${printed}</strong></div>
        </div>
      </div>
    </div>
  </div>`;
}

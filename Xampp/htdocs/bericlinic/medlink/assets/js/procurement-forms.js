// assets/js/procurement-forms.js — one block per procurement form: fields, autofill, calculations, document wording.
// Engine: procurement.js. A form = {type, title, fields[], head(V), calc?, validate?, init?, body(h), sign?(h), alt?, banner?}.
// Autofill rule: a form that follows another picks that document in a `ref` field and copies what is already known.

const PR_APPEAL_DAYS = 7;
const PR_PASS_MARK = 70;
const PR_CRIT_SINGLE = [['Supplier legal registration and eligibility', 10], ['Compliance with technical specifications', 25], ['Quality and suitability of products/services', 15],
  ['Price competitiveness and value for money', 20], ['Delivery period and availability', 10], ['Warranty and after-sales services', 10], ['Supplier experience and reliability', 5], ['Completeness of submitted documents', 5]];
const PR_CRIT_THREE = [['Legal eligibility and document compliance', 10], ['Technical specifications compliance', 25], ['Product quality and suitability', 15],
  ['Price competitiveness and value for money', 25], ['Delivery schedule and availability', 10], ['Warranty and after-sales services', 5], ['Experience and supplier reliability', 5], ['Payment terms and commercial conditions', 5]];

const prNum = x => Number(x) || 0;
const prSum = rows => rows.reduce((a, r) => a + prNum(r.score), 0);
const prNoRows = rows => rows.map((r, i) => ({...r, _n: i + 1}));

// shared pieces ------------------------------------------------------------
const prItemCol = {k: 'item', label: 'Item', type: 'item', w: '28%', onPick: (r, it) => { r.item_id = it.id; r.unit = it.uom || ''; if (prNum(it.unit_price) > 0 && !r.price) r.price = it.unit_price; }};
const prRequestItems = {key: 'items', label: 'Goods / services requested', type: 'rows', cols: [
  prItemCol, {k: 'spec', label: 'Description / Specifications'}, {k: 'qty', label: 'Quantity', type: 'number', w: '12%'}], newRow: () => ({item: '', spec: '', qty: ''})};
const prItemsTable = h => h.table([
  {label: 'No.', w: '6%', html: r => r._n}, {label: 'Item', html: r => prEsc(r.item)}, {label: 'Description / Specifications', html: r => prEsc(r.spec)},
  {label: 'Quantity', right: 1, html: r => r.qty ? prEsc(r.qty) : ''}, {label: h.priceLabel || 'Unit price', right: 1, html: () => '&nbsp;'}, {label: 'Total amount', right: 1, html: () => '&nbsp;'}],
  prNoRows((h.V.items || []).length ? h.V.items : [{}]));
const prItemsValid = V => {
  const rows = (V.items || []).filter(r => String(r.item || '').trim());
  if (!rows.length) return 'Add at least one item.';
  if (rows.some(r => !(prNum(r.qty) > 0))) return 'Every item needs a quantity.';
  return '';
};
const prAuthSign = (h, label) => h.sign(label, h.V.authorized_by) + h.sign('Signature', '') + h.sign('Stamp', '');
const prSigRow = (h, pairs) => pairs.map(([label, k]) => h.sign(label, h.V[k])).join('');

const PR_FORMS = {};

// =====================================================================================
// 1. SUPPLIER IDENTIFICATION (stored in `suppliers`)
// =====================================================================================
PR_FORMS['supplier-identification'] = {
  store: 'supplier', title: 'Supplier',
  fields: [
    {key: 'supplier_code', label: 'Supplier code (automatic)', readonly: 1},
    {type: 'section', label: 'A. Supplier identification'},
    {key: 'supplier_type', label: 'Supplier type', type: 'select', options: ['Individual', 'Company', 'NGO', 'Cooperative', 'Other']},
    {key: 'category', label: 'Supplier category', type: 'select', options: ['Manufacturer', 'Distributor', 'Wholesaler', 'Retailer', 'Service Provider', 'Other']},
    {key: 'company_name', label: 'Full name / Registered business name *', full: 1},
    {key: 'tax_id', label: 'TIN'}, {key: 'registration_no', label: 'Registration number'},
    {key: 'address', label: 'Business address', full: 1},
    {key: 'contact_person', label: 'Contact person'}, {key: 'phone', label: 'Telephone'},
    {key: 'email', label: 'Email', type: 'email'}, {key: 'website', label: 'Website'},
    {key: 'products_services', label: 'Products and services offered', type: 'textarea'},
    {key: 'payment_terms', label: 'Payment terms (e.g. 30 days)'},
    {type: 'section', label: 'Bank'},
    {key: 'bank_name', label: 'Bank name'}, {key: 'bank_account', label: 'Bank account number'},
    {type: 'section', label: 'Required documents (upload the PDF, enter its expiry date)'},
    ...PR_SUP_DOCS.flatMap(([k, label]) => [{key: 'doc_' + k, label, type: 'docfile'}, {key: 'doc_' + k + '_exp', label: 'Expiry date', type: 'date'}]),
    {type: 'section', label: 'Status'},
    {key: 'status', label: 'Status', type: 'select', options: ['active', 'inactive', 'suspended', 'blacklisted'], def: 'active'},
    {key: 'status_reason', label: 'Reason (for suspension / blacklisting)'},
  ],
  validate: V => String(V.company_name || '').trim() ? '' : 'Supplier name is required.',
};

// =====================================================================================
// 2. REQUEST FOR PROFORMA INVOICE
// =====================================================================================
const prPickSupplier = (V, s) => {   // shared by proforma / rfq: copy everything known about the supplier
  V.supplier_id = s.id; V.supplier_code = s.supplier_code; V.supplier_email = s.email || ''; V.supplier_phone = s.phone || ''; V.supplier_tin = s.tax_id || '';
};
PR_FORMS['proforma'] = {
  type: 'proforma', title: 'REQUEST FOR PROFORMA INVOICE',
  fields: [
    {key: 'supplier', label: 'Supplier *', type: 'supplier', full: 1, onPick: prPickSupplier},
    {key: 'supplier_email', label: 'Email'}, {key: 'supplier_phone', label: 'Phone number'},
    {key: 'title', label: 'Procurement title *', full: 1},
    {key: 'doc_date', label: 'Request date', type: 'date', def: prToday},
    {key: 'deadline', label: 'Submission deadline', type: 'date', def: () => prAddDays(prToday(), 7)},
    prRequestItems,
    {key: 'authorized_by', label: 'Authorized by (management)', def: () => PR_USER},
  ],
  head: V => ({supplier_id: V.supplier_id || null, supplier_name: V.supplier || '', title: V.title || '', amount: 0}),
  validate(V, final) {
    if (!String(V.supplier || '').trim()) return 'Choose the supplier.';
    if (!String(V.title || '').trim()) return 'Enter the procurement title.';
    if (V.deadline && V.doc_date && V.deadline < V.doc_date) return 'The deadline cannot be before the request date.';
    return final ? prItemsValid(V) : '';
  },
  body(h) {
    const V = h.V; h.priceLabel = 'Unit price';
    return `<div style="font-size:13px;">${h.line('Supplier Name:', h.v('supplier'))}${h.line('Email:', h.v('supplier_email'))}${h.line('Phone number:', h.v('supplier_phone'))}
      ${h.line('Bid Reference:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Request date:', h.d('doc_date'))}${h.line('Submission Deadline:', h.d('deadline'))}
      <p style="margin-top:12px;">Dear Supplier,</p>
      ${h.p(`${h.hosp} invites you to submit a proforma invoice for the supply of the following goods/services${V.title ? ': <strong>' + prEsc(V.title) + '</strong>' : ''}:`)}
      ${prItemsTable(h)}</div>`;
  },
  sign: h => prAuthSign(h, 'Authorized by management of ' + h.hosp),
};

// =====================================================================================
// 3. REQUEST FOR QUOTATIONS
// =====================================================================================
PR_FORMS['rfq'] = {
  type: 'rfq', title: 'REQUEST FOR QUOTATIONS (RFQ)',
  fields: [
    {key: 'title', label: 'Bid title *', full: 1},
    {key: 'doc_date', label: 'Issue date', type: 'date', def: prToday},
    {key: 'deadline', label: 'Submission deadline', type: 'date', def: () => prAddDays(prToday(), 7)},
    {key: 'invited', label: 'Suppliers invited (at least 2 for a multiple-bidder evaluation)', type: 'rows', cols: [
      {k: 'name', label: 'Supplier', type: 'supplier', onPick: (r, s) => { r.email = s.email || ''; r.code = s.supplier_code; }},
      {k: 'email', label: 'Email', w: '30%'}], newRow: () => ({name: '', email: ''})},
    prRequestItems,
    {key: 'authorized_by', label: 'Authorized by', def: () => PR_USER},
  ],
  head(V) {
    const n = (V.invited || []).filter(r => r.name);
    return {supplier_id: null, supplier_name: n.length ? n[0].name + (n.length > 1 ? ` +${n.length - 1} more` : '') : '', title: V.title || '', amount: 0};
  },
  validate(V, final) {
    if (!String(V.title || '').trim()) return 'Enter the bid title.';
    if (V.deadline && V.doc_date && V.deadline < V.doc_date) return 'The deadline cannot be before the issue date.';
    const names = (V.invited || []).map(r => String(r.name || '').trim().toLowerCase()).filter(Boolean);
    if (new Set(names).size !== names.length) return 'A supplier is listed twice.';
    if (!final) return '';
    if (!names.length) return 'Add the suppliers to invite.';
    return prItemsValid(V);
  },
  body(h) {
    const V = h.V, inv = (V.invited || []).filter(r => r.name).map(r => prEsc(r.name)).join(', ');
    h.priceLabel = 'Unit prices';
    return `<div style="font-size:13px;">${h.line('Healthcare Facility:', `<strong>${h.hosp}</strong>`)}${h.line('RFQ Reference:', `<strong>${prEsc(h.docNo)}</strong>`)}
      ${h.line('Bid Title:', h.v('title'))}${h.line('Issue Date:', h.d('doc_date'))}${h.line('Submission Deadline:', h.d('deadline'))}
      ${h.line('To:', inv ? `<strong>${inv}</strong>` : h.v('_none', 30))}
      <p style="margin-top:12px;">Dear Supplier,</p>
      ${h.p('You are invited to submit a competitive quotation for the supply of the following goods/services:')}${prItemsTable(h)}</div>`;
  },
  sign: h => prAuthSign(h, 'Authorized by ' + h.hosp),
};

// =====================================================================================
// 4a. SINGLE SUPPLIER EVALUATION (+ notification letter)
// =====================================================================================
const prEvalSigs = [{key: 'chairperson', label: 'Chairperson'}, {key: 'member', label: 'Member'}, {key: 'secretary', label: 'Secretary'},
  {key: 'procurement_manager', label: 'Procurement Manager'}, {key: 'approver', label: 'Facility Director / Authorized Approving Authority'}];
const prCommittee = async V => { try { const l = await prApi('last', {type: PR_SUB}); ['committee', 'chairperson', 'member', 'secretary', 'procurement_manager', 'approver'].forEach(k => { if (l[k]) V[k] = l[k]; }); } catch (e) {} };

PR_FORMS['eval-single'] = {
  type: 'eval-single', title: 'SINGLE SUPPLIER EVALUATION',
  alt: {label: 'Notification letter', title: 'SUPPLIER EVALUATION OUTCOME NOTIFICATION', body(h) {
    const V = h.V, ok = V.decision === 'Successful', pct = prNum(V.total);
    return `<div style="font-size:13px;">${h.line('Date:', h.d('doc_date'))}${h.line('To:', h.v('supplier'))}${h.line('Email:', h.v('supplier_email'))}
      ${h.line('Subject:', '<strong>Notification of Procurement Evaluation Outcome</strong>')}<p style="margin-top:10px;">Dear ${V.supplier ? prEsc(V.supplier) : prDots(20)},</p>
      ${h.p(`Following the evaluation of your proforma invoice submitted under procurement reference <strong>${prEsc(h.procRef)}</strong>, we hereby communicate the outcome of the evaluation.`)}
      ${ok ? h.p(`We are pleased to inform you that your submission obtained a total evaluation score of <strong>${pct}%</strong> out of 100%, meeting the minimum qualification threshold of ${PR_PASS_MARK}%.`) +
             h.p(`You have therefore been selected as the successful supplier for the procurement of <strong>${prEsc(V.title || '')}</strong>.`) + h.p('You will be contacted regarding the contract signing and subsequent purchase order.') + h.p('Congratulations, and we look forward to working with you.')
           : h.p(`We regret to inform you that your submission obtained a total evaluation score of <strong>${pct}%</strong> out of 100%, which is below the minimum qualification threshold of ${PR_PASS_MARK}%.`) +
             h.p('Consequently, your submission has not qualified for the procurement award.') + h.p(`The main reasons for this decision are:<br>${V.remarks ? prEsc(V.remarks) : prDots(60)}`) + h.p('Thank you for your interest and participation.')}</div>`;
  }, sign: h => h.sign('Authorized by: Procurement Manager / Authorized Representative, ' + h.hosp, h.V.procurement_manager)},
  fields: [
    {key: 'src', label: 'Procurement (finalized proforma request) *', type: 'ref', from: ['proforma'], fromLabel: 'proforma request', full: 1,
      onPick(V, d) { V.title = d.title; V.supplier = d.supplier_name; V.supplier_id = d.supplier_id; V.supplier_code = d.data.supplier_code || ''; V.supplier_email = d.data.supplier_email || ''; V.src_no = d.doc_no; }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'supplier_code', label: 'Supplier code', readonly: 1},
    {key: 'title', label: 'Procurement title', readonly: 1, full: 1},
    {key: 'proforma_no', label: 'Supplier’s proforma invoice number'}, {key: 'quoted_amount', label: 'Quoted amount (RWF)', type: 'number'},
    {key: 'doc_date', label: 'Evaluation date', type: 'date', def: prToday},
    {key: 'committee', label: 'Evaluation committee (names)', type: 'textarea', rows: 2},
    {type: 'section', label: 'B. Evaluation criteria (score each criterion up to its maximum)'},
    {key: 'crit', label: '', type: 'rows', fixed: PR_CRIT_SINGLE.map(([c, m]) => ({criterion: c, max: m, score: ''})), cols: [
      {k: 'criterion', label: 'Criterion', ro: 1}, {k: 'max', label: 'Max', ro: 1, w: '9%'}, {k: 'score', label: 'Score', type: 'number', w: '14%', maxOf: r => r.max}]},
    {key: 'total', label: 'Total score / 100', calc: 1}, {key: 'decision', label: `Decision (${PR_PASS_MARK}% to qualify)`, calc: 1},
    {key: 'recommendation', label: 'Committee recommendation', type: 'select', options: ['Recommended for award', 'Rejected', 'Additional clarification required']},
    {key: 'remarks', label: 'Remarks / reasons', type: 'textarea'},
    {type: 'section', label: 'Signatures and approval'}, ...prEvalSigs,
  ],
  async init(V) { await prCommittee(V); },
  calc(V) {
    V.scores = (V.crit || []).map(r => Math.min(prNum(r.max), prNum(r.score)));
    V.total = V.scores.reduce((a, b) => a + b, 0);
    V.decision = V.total >= PR_PASS_MARK ? 'Successful' : 'Unsuccessful';
  },
  head: V => ({supplier_id: V.supplier_id || null, supplier_name: V.supplier || '', title: V.title || '', amount: prNum(V.quoted_amount)}),
  validate: (V, final) => !V.proc_ref ? 'Choose the procurement first.' : final && !String(V.committee || '').trim() ? 'Enter the evaluation committee.' : '',
  body(h) {
    const V = h.V, ok = V.decision === 'Successful';
    return `<div style="font-size:13px;"><div style="font-weight:700;">A. PROCUREMENT INFORMATION</div>
      ${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Procurement Title:', h.v('title'))}${h.line('Supplier Name:', h.v('supplier'))}${h.line('Supplier Code:', h.v('supplier_code'))}
      ${h.line('Proforma Invoice Number:', h.v('proforma_no'))}${h.line('Quoted amount (RWF):', V.quoted_amount ? h.money(V.quoted_amount) : prDots(14))}${h.line('Evaluation Date:', h.d('doc_date'))}${h.line('Evaluation Committee:', h.v('committee'))}
      <div style="font-weight:700;margin-top:10px;">B. EVALUATION CRITERIA</div>
      ${h.table([{label: 'No.', w: '6%', html: r => r._n}, {label: 'Evaluation Criteria', html: r => prEsc(r.criterion)}, {label: 'Maximum Score', right: 1, html: r => r.max}, {label: 'Score Obtained', right: 1, html: r => r.score === '' ? '' : prEsc(r.score)}],
        prNoRows(V.crit || []), `<tr><td></td><td style="border:1px solid #333;padding:4px 6px;"><strong>TOTAL</strong></td><td style="border:1px solid #333;padding:4px 6px;text-align:right;"><strong>100</strong></td><td style="border:1px solid #333;padding:4px 6px;text-align:right;"><strong>${prNum(V.total)}</strong></td></tr>`)}
      <div style="font-weight:700;">C. EVALUATION RESULT</div>${h.line('Total Score:', `<strong>${prNum(V.total)} / 100</strong>`)}${h.line('Qualification Threshold:', `<strong>${PR_PASS_MARK}%</strong>`)}
      ${h.line('Decision:', `<strong style="color:${ok ? '#059669' : '#dc2626'};">${ok ? 'Successful' : 'Unsuccessful'}</strong>`)}
      <div style="font-weight:700;margin-top:8px;">D. COMMITTEE RECOMMENDATION</div>${h.line('', h.v('recommendation', 30))}${V.remarks ? h.line('Remarks:', h.v('remarks')) : ''}
      <div style="font-weight:700;margin-top:8px;">E. EVALUATION COMMITTEE SIGNATURES</div></div>`;
  },
  sign: h => prSigRow(h, [['Chairperson', 'chairperson'], ['Member', 'member'], ['Secretary', 'secretary']]) +
    '<div style="width:100%;font-weight:700;font-size:13px;margin-top:6px;">F. APPROVAL</div>' + prSigRow(h, [['Procurement Manager', 'procurement_manager'], ['Facility Director / Approving Authority', 'approver']]),
};

// =====================================================================================
// 4b. MULTIPLE BIDDER EVALUATION (2 to 10 bidders; doc type key stays 'eval-three')
// =====================================================================================
const PR_MAX_BIDDERS = 10;
const prThree = V => {   // client mirror of the server rule: highest total among eligible bidders; a tie has no winner
  const t = (V.scoring || []).map(r => PR_CRIT_THREE.reduce((a, [, m], c) => a + Math.min(m, prNum(r['c' + (c + 1)])), 0));
  let best = null, tie = false;
  t.forEach((x, b) => {
    const r = (V.bidders || [])[b] || {};
    if (!r.eligible || !String(r.name || '').trim()) return;
    if (best === null || x > t[best]) { best = b; tie = false; } else if (x === t[best]) tie = true;
  });
  return {t, winner: best !== null && !tie ? best : null, tie};
};
PR_FORMS['eval-three'] = {
  type: 'eval-three', title: 'COMPARATIVE EVALUATION OF SUPPLIERS',
  fields: [
    {key: 'src', label: 'Procurement (finalized request for quotations) *', type: 'ref', from: ['rfq'], fromLabel: 'request for quotations', full: 1,
      onPick(V, d) {
        V.title = d.title; V.src_no = d.doc_no;
        const inv = (d.data.invited || []).filter(r => r.name).slice(0, PR_MAX_BIDDERS);
        V.bidders = inv.map(r => ({name: r.name, supplier_id: r.supplier_id || null, quotation_no: '', amount: '', eligible: 1}));
        while (V.bidders.length < 2) V.bidders.push({name: '', quotation_no: '', amount: '', eligible: 0});
        V.scoring = V.bidders.map(() => ({}));
      }},
    {key: 'title', label: 'Procurement title', readonly: 1, full: 1},
    {key: 'doc_date', label: 'Evaluation date', type: 'date', def: prToday},
    {key: 'committee', label: 'Evaluation committee (names)', type: 'textarea', rows: 2},
    {type: 'section', label: 'B. Bidders (add a row per quotation received, 2 to 10). Untick “Eligible” when mandatory documents are missing.'},
    {key: 'bidders', label: '', type: 'rows', newRow: () => ({name: '', quotation_no: '', amount: '', eligible: 1}), cols: [
      {k: 'name', label: 'Bidder name', type: 'supplier', onPick: (r, s) => { r.supplier_id = s.id; }}, {k: 'quotation_no', label: 'Quotation no.', w: '20%'},
      {k: 'amount', label: 'Quoted amount (RWF)', type: 'number', w: '22%'}, {k: 'eligible', label: 'Eligible', type: 'check', w: '9%'}]},
    {type: 'section', label: 'C. Evaluation scores (one card per bidder, each criterion up to its maximum)'},
    {key: 'scoring', label: '', type: 'scorecards', criteria: PR_CRIT_THREE},
    {key: 'reason', label: 'Reason for recommendation', type: 'textarea'}, {key: 'observations', label: 'Other observations', type: 'textarea'},
    {type: 'section', label: 'Signatures and approval'}, {key: 'chairperson', label: 'Chairperson'}, {key: 'member', label: 'Member'}, {key: 'secretary', label: 'Secretary'},
    {key: 'procurement_manager', label: 'Procurement Manager'}, {key: 'approver', label: 'Authorized Approving Authority'},
  ],
  async init(V) { await prCommittee(V); V.bidders = [0, 1].map(() => ({name: '', quotation_no: '', amount: '', eligible: 1})); V.scoring = [{}, {}]; },
  calc(V) {
    V.bidders = V.bidders || []; const old = V.scoring || [];
    V.scoring = V.bidders.map((b, i) => old[i] || {});                      // one score row per bidder, kept in step as bidders are added or removed
    V.scores = V.scoring.map(r => PR_CRIT_THREE.map(([, m], c) => Math.min(m, prNum(r['c' + (c + 1)]))));   // [bidder][criterion]
    const r = prThree(V);
    V.totals = r.t; V.winner = r.winner; V.tie = r.tie;
    const w = r.winner === null ? null : V.bidders[r.winner];
    V.winner_name = w ? w.name : ''; V.winner_amount = w ? prNum(w.amount) : 0; V.winner_score = w ? r.t[r.winner] : 0;
  },
  head: V => ({supplier_id: V.winner !== null && V.winner !== undefined ? (V.bidders[V.winner].supplier_id || null) : null, supplier_name: V.winner_name || '', title: V.title || '', amount: prNum(V.winner_amount)}),
  validate(V, final) {
    if (!V.proc_ref) return 'Choose the procurement first.';
    if (!final) return '';
    const names = V.bidders.map(b => String(b.name || '').trim().toLowerCase());
    if (names.length < 2 || names.some(n => !n)) return 'Enter at least two bidders, each with a name.';
    if (new Set(names).size !== names.length) return 'The same bidder is listed twice.';
    if (!String(V.committee || '').trim()) return 'Enter the evaluation committee.';
    return V.winner === null ? (V.tie ? 'The top eligible bidders have the same score: break the tie before finalizing.' : 'No eligible bidder.') : '';
  },
  body(h) {
    const V = h.V, r = prThree(V), B = V.bidders || [];
    const dec = b => { const x = B[b]; return !String(x.name || '').trim() ? '' : !x.eligible ? 'Not eligible' : r.winner === b ? '<strong style="color:#059669;">Recommended</strong>' : r.tie && r.t[b] === Math.max(...r.t) ? 'Tie' : 'Not recommended'; };
    const crit = PR_CRIT_THREE.map(([c, m], i) => ({_n: i + 1, criterion: c, max: m, i}));
    const cell = 'border:1px solid #333;padding:4px 6px;text-align:right;';
    return `<div style="font-size:13px;"><div style="font-weight:700;">A. PROCUREMENT INFORMATION</div>
      ${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Procurement Title:', h.v('title'))}${h.line('Evaluation Date:', h.d('doc_date'))}${h.line('Evaluation Committee:', h.v('committee'))}
      <div style="font-weight:700;margin-top:8px;">B. BIDDER IDENTIFICATION</div>
      ${h.table([{label: 'No.', w: '6%', html: r => r._n}, {label: 'Bidder Name', html: r => prEsc(r.name)}, {label: 'Quotation Number', html: r => prEsc(r.quotation_no)}, {label: 'Quoted Amount (RWF)', right: 1, html: r => r.amount ? prMoney(r.amount) : ''}], prNoRows(B))}
      <div style="font-weight:700;">C. EVALUATION CRITERIA</div>
      ${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Evaluation Criteria', html: r => prEsc(r.criterion)}, {label: 'Max', right: 1, html: r => r.max}, ...B.map((b, i) => ({label: b.name || 'Bidder ' + (i + 1), right: 1, html: r => { const v = (V.scoring[i] || {})['c' + (r.i + 1)]; return v === undefined || v === '' ? '' : prEsc(v); }}))],
        crit, `<tr><td></td><td style="${cell}text-align:left;"><strong>TOTAL</strong></td><td style="${cell}"><strong>100</strong></td>${r.t.map(x => `<td style="${cell}"><strong>${x}</strong></td>`).join('')}</tr>`)}
      <div style="font-weight:700;">D. COMPARATIVE RESULTS</div>
      ${h.table([{label: 'Bidder', html: r => prEsc(r.name)}, {label: 'Total Score', right: 1, html: r => r.t}, {label: 'Evaluation Decision', html: r => r.dec}], B.map((b, i) => ({name: b.name || 'Bidder ' + (i + 1), t: r.t[i], dec: dec(i)})))}
      <div style="font-weight:700;">E. EVALUATION RECOMMENDATION</div>
      ${h.line('Highest-scoring bidder:', V.winner_name ? `<strong>${prEsc(V.winner_name)}</strong>` : prDots(30))}${h.line('Total score:', r.winner !== null ? `<strong>${r.t[r.winner]}</strong>` : prDots(8))}
      ${h.line('Recommended contract amount:', V.winner_amount ? h.money(V.winner_amount) : prDots(14))}${h.line('Reason for recommendation:', h.v('reason'))}${h.line('Other observations:', h.v('observations'))}
      ${h.p('<em>The bidder obtaining the highest overall score will be recommended for the procurement award, subject to compliance with mandatory eligibility requirements and approval by the authorized authority.</em>')}
      <div style="font-weight:700;">F. COMMITTEE SIGNATURES</div></div>`;
  },
  sign: h => prSigRow(h, [['Chairperson', 'chairperson'], ['Member', 'member'], ['Secretary', 'secretary']]) +
    '<div style="width:100%;font-weight:700;font-size:13px;margin-top:6px;">G. APPROVAL</div>' + prSigRow(h, [['Procurement Manager', 'procurement_manager'], ['Authorized Approving Authority', 'approver']]),
};

// =====================================================================================
// 5a. PROVISIONAL NOTIFICATION (one letter per bidder: successful or unsuccessful)
// =====================================================================================
const prEvalBidders = d => {   // -> [{name, score, pos, amount, ok, supplier_id}] from a finalized evaluation document
  const e = d.data;
  if (d.doc_type === 'eval-single') return [{name: d.supplier_name, score: prNum(e.total), pos: 1, amount: prNum(e.quoted_amount), ok: e.decision === 'Successful', supplier_id: d.supplier_id, highest: prNum(e.total)}];
  const rows = (e.bidders || []).map((b, i) => ({name: b.name, score: prNum((e.totals || [])[i]), amount: prNum(b.amount), ok: e.winner === i, supplier_id: b.supplier_id || null})).filter(b => b.name);
  const sorted = [...rows].sort((a, b) => b.score - a.score);
  rows.forEach(b => { b.pos = sorted.findIndex(x => x.name === b.name) + 1; b.highest = sorted[0].score; });
  return rows;
};
PR_FORMS['notice-provisional'] = {
  type: 'notice-provisional', title: 'PROVISIONAL PROCUREMENT NOTIFICATION',
  fields: [
    {key: 'src', label: 'Evaluation (finalized) *', type: 'ref', from: ['eval-single', 'eval-three'], fromLabel: 'evaluation', full: 1,
      onPick(V, d) { V.title = d.title; V.src_no = d.doc_no; V.eval_bidders = prEvalBidders(d); V.recipient = ''; }},
    {key: 'recipient', label: 'Send to (bidder) *', type: 'select', options: V => (V.eval_bidders || []).map(b => b.name)},
    {key: 'title', label: 'Procurement title', readonly: 1, full: 1},
    {key: 'doc_date', label: 'Notification date', type: 'date', def: prToday},
    {key: 'contract_period', label: 'Proposed contract period'},
    {key: 'appeal_deadline', label: `Appeal deadline (${PR_APPEAL_DAYS} days)`, calc: 1},
    {key: 'remarks', label: 'Main evaluation remarks (unsuccessful bidders)', type: 'textarea'},
    {key: 'authorized_by', label: 'Authorized by (Procurement Manager / Authority)', def: () => PR_USER},
  ],
  calc(V) {
    const b = (V.eval_bidders || []).find(x => x.name === V.recipient);
    Object.assign(V, {outcome: b ? (b.ok ? 'successful' : 'unsuccessful') : '', score: b ? b.score : '', position: b ? b.pos : '', highest: b ? b.highest : '', award_amount: b ? b.amount : 0, supplier_id: b ? b.supplier_id : null});
    V.appeal_deadline = V.doc_date ? prAddDays(V.doc_date, PR_APPEAL_DAYS) : '';
  },
  head: V => ({supplier_id: V.supplier_id || null, supplier_name: V.recipient || '', title: V.title || '', amount: prNum(V.award_amount)}),
  validate: V => !V.proc_ref ? 'Choose the evaluation first.' : !V.recipient ? 'Choose the bidder to notify.' : '',
  body(h) {
    const V = h.V, ok = V.outcome === 'successful', who = V.recipient ? prEsc(V.recipient) : prDots(20);
    const head = `${h.line('Reference Number:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date:', h.d('doc_date'))}${h.line('To:', h.v('recipient'))}`;
    if (ok) return `<div style="font-size:13px;">${head}${h.line('Subject:', '<strong>Provisional Notification of Successful Bid</strong>')}<p style="margin-top:10px;">Dear ${who},</p>
      ${h.p(`We are pleased to inform you that, following the evaluation of quotations under procurement reference <strong>${prEsc(h.procRef)}</strong>, your company obtained the highest evaluation score of <strong>${V.score}%</strong> out of 100%.`)}
      ${h.p(`You have therefore been provisionally selected as the successful bidder for the supply of <strong>${prEsc(V.title || '')}</strong>.`)}
      <div style="font-weight:700;">Procurement Details</div>${h.line('Procurement Title:', h.v('title'))}${h.line('Reference Number:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Evaluated Bid Amount:', V.award_amount ? h.money(V.award_amount) + ' RWF' : prDots(14))}${h.line('Evaluation Score:', `<strong>${V.score}%</strong>`)}${h.line('Proposed Contract Period:', h.v('contract_period'))}
      ${h.p('This notification is provisional and subject to the completion of the appeal period and final approval.')}
      ${h.p(`Other participating bidders are entitled to submit appeals within seven (${PR_APPEAL_DAYS}) days from the date of notification, in accordance with the healthcare facility's procurement procedures.`)}
      ${h.p('If no appeal is received within the prescribed period, the final award notification will be issued.')}${h.p('Congratulations on your successful evaluation.')}</div>`;
    return `<div style="font-size:13px;">${head}${h.line('Subject:', '<strong>Provisional Notification of Unsuccessful Bid</strong>')}<p style="margin-top:10px;">Dear ${who},</p>
      ${h.p(`We regret to inform you that following the evaluation of quotations for procurement reference <strong>${prEsc(h.procRef)}</strong>, your submission obtained a total score of <strong>${V.score === '' ? prDots(4) : V.score}%</strong> out of 100%.`)}
      ${h.p('Another bidder obtained the highest evaluation score and has been provisionally selected for the procurement award.')}
      <div style="font-weight:700;">Evaluation Summary</div>${h.line('Your Evaluation Score:', V.score === '' ? prDots(6) : `<strong>${V.score}%</strong>`)}${h.line('Your Position:', V.position ? `<strong>${V.position}</strong>` : prDots(6))}
      ${h.line('Highest Evaluation Score:', V.highest ? `<strong>${V.highest}%</strong>` : prDots(6))}${h.line('Main Evaluation Remarks:', h.v('remarks', 40))}
      ${h.p(`You are entitled to submit an appeal if you are dissatisfied with the evaluation outcome. Appeals must be submitted within seven (${PR_APPEAL_DAYS}) days from the date of this notification${V.appeal_deadline ? ' (<strong>by ' + prFmtDate(V.appeal_deadline) + '</strong>)' : ''} through the Supplier Appeal Form or the designated official submission channel.`)}
      ${h.p('Thank you for your participation and interest in working with our healthcare facility.')}</div>`;
  },
  sign: h => h.sign('Authorized by: Procurement Manager / Authorized Authority, ' + h.hosp, h.V.authorized_by),
};

// =====================================================================================
// 5b. FINAL AWARD NOTIFICATION (locked until the appeal period is over and appeals are decided)
// =====================================================================================
PR_FORMS['notice-final'] = {
  type: 'notice-final', title: 'FINAL PROCUREMENT AWARD NOTIFICATION',
  fields: [
    {key: 'src', label: 'Provisional notification of the successful bidder *', type: 'ref', from: ['notice-provisional'], fromLabel: 'successful provisional notification', full: 1,
      filter: d => d.data.outcome === 'successful',
      onPick(V, d) { V.title = d.title; V.supplier = d.supplier_name; V.supplier_id = d.supplier_id; V.score = d.data.score; V.award_amount = d.amount; V.contract_duration = d.data.contract_period || ''; V.src_no = d.doc_no; }},
    {key: 'supplier', label: 'Successful supplier', readonly: 1}, {key: 'title', label: 'Procurement title', readonly: 1},
    {key: 'award_amount', label: 'Final award amount (RWF)', type: 'number'}, {key: 'score', label: 'Evaluation score (%)', readonly: 1},
    {key: 'contract_duration', label: 'Contract duration'}, {key: 'signing_date', label: 'Expected contract signing date', type: 'date'},
    {key: 'doc_date', label: 'Notification date', type: 'date', def: prToday},
    {key: 'authorized_by', label: 'Authorized by (Facility Director / Authority)', def: () => PR_USER},
  ],
  async banner(V, cur) {
    if (!V.proc_ref) return '';
    const c = await prApi('award_check', {proc_ref: V.proc_ref});
    const bad = !c.can_issue && !cur.status.match(/final/);
    return `<div style="padding:10px 12px;border-radius:8px;font-size:12px;${bad ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b;' : 'background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;'}">
      <i class="fas ${bad ? 'fa-lock' : 'fa-check-circle'}"></i> ${c.can_issue ? 'Appeal period is over and no appeal is open: the final notification can be issued.' : 'Final notification is locked. ' + prEsc(c.message)}</div>`;
  },
  head: V => ({supplier_id: V.supplier_id || null, supplier_name: V.supplier || '', title: V.title || '', amount: prNum(V.award_amount)}),
  validate: V => !V.proc_ref ? 'Choose the provisional notification first.' : '',
  body(h) {
    const V = h.V;
    return `<div style="font-size:13px;">${h.line('Reference Number:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date:', h.d('doc_date'))}${h.line('To:', h.v('supplier'))}
      ${h.line('Subject:', '<strong>Final Notification of Procurement Award</strong>')}<p style="margin-top:10px;">Dear ${V.supplier ? prEsc(V.supplier) : prDots(20)},</p>
      ${h.p(`Following the completion of the procurement evaluation and the expiry of the seven-day appeal period / resolution of all submitted appeals, we are pleased to officially confirm your selection as the successful supplier for procurement reference <strong>${prEsc(h.procRef)}</strong>.`)}
      <div style="font-weight:700;">Award Details</div>${h.line('Procurement Title:', h.v('title'))}${h.line('Supplier Name:', h.v('supplier'))}
      ${h.line('Final Award Amount:', V.award_amount ? h.money(V.award_amount) + ' RWF' : prDots(14))}${h.line('Evaluation Score:', V.score !== undefined && V.score !== '' ? `<strong>${V.score}%</strong>` : prDots(6))}
      ${h.line('Contract Duration:', h.v('contract_duration'))}${h.line('Expected Contract Signing Date:', h.d('signing_date'))}
      ${h.p('You are requested to proceed with the contract signing process as communicated by the procurement department.')}${h.p('We congratulate you and look forward to a successful working relationship.')}</div>`;
  },
  sign: h => h.sign('Authorized by: Facility Director / Authorized Approving Authority, ' + h.hosp, h.V.authorized_by),
};

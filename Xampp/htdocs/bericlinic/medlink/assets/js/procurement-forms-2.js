// assets/js/procurement-forms-2.js — forms for steps 6-11: appeals, contract, purchase order, delivery, inspection, GRN, invoice, payment.
// Loaded after procurement-forms.js (uses its helpers and PR_FORMS). Same rule: pick the earlier document, everything known is autofilled.

const prRefs = ['award_no', 'contract_no', 'po_no', 'dn_no', 'insp_no', 'grn_no'];
const prCarry = (V, d) => { V.src_no = d.doc_no; V.title = d.title; V.supplier = d.supplier_name; V.supplier_id = d.supplier_id; prRefs.forEach(k => { if (d.data[k]) V[k] = d.data[k]; }); };
const prSupplierInfo = async V => {   // supplier details always come from the supplier record
  if (!V.supplier_id) return;
  const s = await prApi('supplier_get', {id: V.supplier_id});
  Object.assign(V, {supplier_tin: s.tax_id || '', supplier_address: s.address || '', supplier_contact: s.contact_person || '', supplier_phone: s.phone || '', supplier_email: s.email || '',
    supplier_bank: s.bank_name || '', supplier_account: s.bank_account || '', supplier_terms: s.payment_terms || '', supplier_reg: s.registration_no || s.tax_id || ''});
};
const prProcItems = async ref => {   // items requested in the proforma / RFQ of this procurement
  const d = (await prApi('list', {type: 'proforma,rfq', proc_ref: ref, status: 'final', full: 1}))[0];
  return d ? (d.data.items || []).filter(r => r.item).map(r => ({item_id: r.item_id, item: r.item, spec: r.spec || '', unit: r.unit || '', qty: r.qty, price: r.price || ''})) : [];
};
const prLast = async (V, keys) => { try { const l = await prApi('last', {type: PR_SUB}); keys.forEach(k => { if (l[k] && !V[k]) V[k] = l[k]; }); } catch (e) {} };
const prTotal = rows => (rows || []).reduce((a, r) => a + prNum(r.qty) * prNum(r.price), 0);
const prPriced = {key: 'items', label: 'Goods / services', type: 'rows', cols: [prItemCol, {k: 'spec', label: 'Specifications'}, {k: 'qty', label: 'Qty', type: 'number', w: '10%'},
  {k: 'price', label: 'Unit price', type: 'number', w: '14%'}, {k: 'total', label: 'Total', w: '14%', calc: r => prNum(r.qty) * prNum(r.price)}], newRow: () => ({item: '', spec: '', qty: '', price: ''})};
const prPricedTable = (h, rows) => h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Description', html: r => prEsc(r.item)}, {label: 'Specifications', html: r => prEsc(r.spec)},
  {label: 'Quantity', right: 1, html: r => prEsc(r.qty ?? '')}, {label: 'Unit Price', right: 1, html: r => r.price ? prMoney(r.price) : ''}, {label: 'Total Price', right: 1, html: r => r.qty && r.price ? prMoney(prNum(r.qty) * prNum(r.price)) : ''}], prNoRows(rows.length ? rows : [{}]));
const prRefLines = h => ['award_no', 'contract_no', 'po_no', 'dn_no', 'insp_no', 'grn_no'].filter(k => h.V[k]).map(k => ({award_no: 'Award', contract_no: 'Contract', po_no: 'Purchase Order', dn_no: 'Delivery Note', insp_no: 'Inspection', grn_no: 'GRN'}[k] + ': <strong>' + prEsc(h.V[k]) + '</strong>')).join(' · ');
const prSupBlock = (h, label) => `${h.line(label + ' Name:', h.v('supplier'))}${h.line('TIN:', h.v('supplier_tin'))}${h.line('Address:', h.v('supplier_address'))}${h.line('Contact Person:', h.v('supplier_contact'))}${h.line('Telephone:', h.v('supplier_phone'))}${h.line('Email:', h.v('supplier_email'))}`;
const prFacility = [{key: 'fac_tin', label: 'Facility TIN'}, {key: 'fac_contact', label: 'Facility contact person'}, {key: 'fac_email', label: 'Facility email', type: 'email'}];
const prSupHead = V => ({supplier_id: V.supplier_id || null, supplier_name: V.supplier || '', title: V.title || ''});

// ---------- 6a. Appeal submission ----------
const PR_APPEAL_GROUNDS = ['Incorrect evaluation of technical specifications.', 'Incorrect calculation of evaluation scores.', 'Unfair evaluation or treatment.', 'Incorrect interpretation of submitted documents.', 'Failure to follow procurement procedures.', 'Conflict of interest.', 'Other (specify).'];
PR_FORMS['appeal-submission'] = {
  type: 'appeal-submission', title: 'PROCUREMENT APPEAL FORM',
  fields: [
    {key: 'src', label: 'Provisional notification received (unsuccessful bidder) *', type: 'ref', from: ['notice-provisional'], fromLabel: 'unsuccessful provisional notification', full: 1, filter: d => d.data.outcome === 'unsuccessful',
      async onPick(V, d) { prCarry(V, d); V.notice_date = d.doc_date; await prSupplierInfo(V); V.representative = V.supplier_contact; }},
    {type: 'section', label: 'A. Supplier information'},
    {key: 'supplier', label: 'Supplier name', readonly: 1}, {key: 'supplier_reg', label: 'Registration / TIN', readonly: 1}, {key: 'supplier_contact', label: 'Contact person'},
    {key: 'supplier_email', label: 'Email'}, {key: 'supplier_phone', label: 'Telephone'},
    {type: 'section', label: 'B. Procurement information'},
    {key: 'title', label: 'Procurement title', readonly: 1}, {key: 'notice_date', label: 'Date of provisional notification', type: 'date', readonly: 1},
    {key: 'doc_date', label: 'Date of appeal submission', type: 'date', def: prToday},
    {type: 'section', label: 'C. Grounds and description'},
    {key: 'ground', label: 'Reason for appeal', type: 'select', options: PR_APPEAL_GROUNDS, full: 1},
    {key: 'description', label: 'Detailed explanation of the complaint', type: 'textarea'}, {key: 'challenged', label: 'Specific evaluation decision being challenged', type: 'textarea', rows: 2},
    {key: 'corrective', label: 'Requested corrective action', type: 'textarea', rows: 2},
    {key: 'evidence', label: 'E. Supporting evidence', type: 'rows', cols: [{k: 'doc', label: 'Supporting document'}, {k: 'attachment', label: 'Attachment (reference)', w: '35%'}], newRow: () => ({doc: '', attachment: ''})},
    {key: 'representative', label: 'Supplier representative (declaration)'},
  ],
  banner: async V => { if (!V.proc_ref) return ''; const c = await prApi('award_check', {proc_ref: V.proc_ref}); const late = c.deadline && (V.doc_date || prToday()) > c.deadline;
    return `<div style="padding:10px 12px;border-radius:8px;font-size:12px;${late ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b;' : 'background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;'}">Appeal period ends <strong>${prFmtDate(c.deadline)}</strong>${late ? ': too late to appeal.' : '.'}</div>`; },
  head: V => ({...prSupHead(V), amount: 0}),
  validate: (V, f) => !V.proc_ref ? 'Choose the provisional notification first.' : f && (!V.ground || !String(V.description || '').trim()) ? 'Select the reason and describe the complaint.' : '',
  body(h) {
    const V = h.V;
    return `<div style="font-size:13px;"><div style="font-weight:700;">A. SUPPLIER INFORMATION</div>${h.line('Appeal Reference Number:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Supplier Name:', h.v('supplier'))}${h.line('Supplier Registration Number:', h.v('supplier_reg'))}${h.line('Contact Person:', h.v('supplier_contact'))}${h.line('Email:', h.v('supplier_email'))}${h.line('Telephone:', h.v('supplier_phone'))}
      <div style="font-weight:700;margin-top:8px;">B. PROCUREMENT INFORMATION</div>${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Procurement Title:', h.v('title'))}${h.line('Date of Provisional Notification:', h.d('notice_date'))}${h.line('Date of Appeal Submission:', h.d('doc_date'))}
      <div style="font-weight:700;margin-top:8px;">C. GROUNDS FOR APPEAL</div>${PR_APPEAL_GROUNDS.map(g => `<div>${V.ground === g ? '☒' : '☐'} ${g}</div>`).join('')}
      <div style="font-weight:700;margin-top:8px;">D. APPEAL DESCRIPTION</div>${h.line('Detailed explanation of the complaint:', h.v('description', 60))}${h.line('Specific evaluation decision being challenged:', h.v('challenged', 40))}${h.line('Requested corrective action:', h.v('corrective', 40))}
      <div style="font-weight:700;margin-top:8px;">E. SUPPORTING EVIDENCE</div>${h.table([{label: 'No.', w: '6%', html: r => r._n}, {label: 'Supporting Document', html: r => prEsc(r.doc)}, {label: 'Attachment', html: r => prEsc(r.attachment)}], prNoRows((V.evidence || []).length ? V.evidence : [{}]))}
      <div style="font-weight:700;">F. DECLARATION</div>${h.p('I certify that the information provided in this appeal is accurate and that the appeal is submitted in good faith.')}</div>`;
  },
  sign: h => h.sign('Supplier Representative', h.V.representative) + h.sign('Signature', '') + h.sign('Date', prFmtDate(h.V.doc_date)),
};

// ---------- 6b. Appeal decision ----------
const PR_PRELIM = ['Appeal submitted within the prescribed period', 'Supplier participated in the procurement', 'Appeal concerns the procurement evaluation', 'Grounds for appeal are clearly stated', 'Supporting evidence attached'];
const PR_SUBST = ['Validity of appeal grounds', 'Accuracy of original evaluation', 'Compliance with procurement procedures', 'Evidence supporting the complaint', 'Potential impact on procurement outcome'];
const PR_DEC = ['Appeal Accepted / Upheld.', 'Appeal Rejected.', 'Partial Acceptance.', 'Additional Investigation Required.'];
const PR_REC = ['Maintain the original procurement decision.', 'Correct the evaluation results.', 'Repeat part or all of the evaluation.', 'Recommend cancellation of the procurement.', 'Other corrective action.'];
PR_FORMS['appeal-decision'] = {
  type: 'appeal-decision', title: 'PROCUREMENT APPEAL COMMITTEE ASSESSMENT',
  fields: [
    {key: 'src', label: 'Appeal to assess (submitted) *', type: 'ref', from: ['appeal-submission'], fromLabel: 'submitted appeal', full: 1,
      async onPick(V, d) { prCarry(V, d); V.appeal_ref = d.doc_no; V.received = d.doc_date;
        const c = await prApi('award_check', {proc_ref: d.proc_ref});
        V.prelim = PR_PRELIM.map((t, i) => ({item: t, yn: i === 0 && d.doc_date > c.deadline ? 'No' : 'Yes', remarks: ''}));
        V.subst = PR_SUBST.map(t => ({item: t, findings: '', remarks: ''})); }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'received', label: 'Date received', type: 'date', readonly: 1},
    {key: 'doc_date', label: 'Date of assessment', type: 'date', def: prToday},
    {key: 'committee', label: 'Appeal committee members', type: 'textarea', rows: 2},
    {type: 'section', label: 'B. Preliminary examination'},
    {key: 'prelim', label: '', type: 'rows', fixed: PR_PRELIM.map(t => ({item: t, yn: 'Yes', remarks: ''})), cols: [{k: 'item', label: 'Assessment item', ro: 1}, {k: 'yn', label: 'Yes/No', type: 'select', opts: ['Yes', 'No'], w: '14%'}, {k: 'remarks', label: 'Remarks', w: '30%'}]},
    {type: 'section', label: 'C. Substantive assessment'},
    {key: 'subst', label: '', type: 'rows', fixed: PR_SUBST.map(t => ({item: t, findings: '', remarks: ''})), cols: [{k: 'item', label: 'Criteria', ro: 1}, {k: 'findings', label: 'Findings', w: '28%'}, {k: 'remarks', label: 'Remarks', w: '28%'}]},
    {key: 'decision', label: 'D. Committee decision *', type: 'select', options: PR_DEC, full: 1},
    {key: 'recommendation', label: 'E. Committee recommendation', type: 'select', options: PR_REC, full: 1},
    {key: 'explanation', label: 'F. Decision explanation', type: 'textarea'},
    {key: 'chairperson', label: 'Chairperson'}, {key: 'member', label: 'Member'}, {key: 'secretary', label: 'Secretary'}, {key: 'approver', label: 'Authorized approving authority'},
    {key: 'communicated', label: 'Date communicated to supplier', type: 'date'},
  ],
  async init(V) { await prLast(V, ['committee', 'chairperson', 'member', 'secretary', 'approver']); },
  head: V => ({...prSupHead(V), amount: 0}),
  validate: (V, f) => !V.proc_ref ? 'Choose the appeal first.' : f && !V.decision ? 'Select the committee decision.' : '',
  body(h) {
    const V = h.V, box = (opts, sel) => opts.map(o => `<div>${sel === o ? '☒' : '☐'} ${o}</div>`).join('');
    return `<div style="font-size:13px;"><div style="font-weight:700;">A. APPEAL INFORMATION</div>${h.line('Appeal Reference:', `<strong>${prEsc(V.appeal_ref || '')}</strong>`)}${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Supplier Name:', h.v('supplier'))}${h.line('Date Received:', h.d('received'))}${h.line('Date of Assessment:', h.d('doc_date'))}${h.line('Appeal Committee Members:', h.v('committee'))}
      <div style="font-weight:700;margin-top:8px;">B. PRELIMINARY EXAMINATION</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Assessment Item', html: r => prEsc(r.item)}, {label: 'Yes/No', w: '10%', html: r => r.yn}, {label: 'Remarks', html: r => prEsc(r.remarks)}], prNoRows(V.prelim || []))}
      <div style="font-weight:700;">C. SUBSTANTIVE ASSESSMENT</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Assessment Criteria', html: r => prEsc(r.item)}, {label: 'Findings', html: r => prEsc(r.findings)}, {label: 'Remarks', html: r => prEsc(r.remarks)}], prNoRows(V.subst || []))}
      <div style="font-weight:700;">D. APPEAL COMMITTEE DECISION</div>${box(PR_DEC, V.decision)}
      <div style="font-weight:700;margin-top:8px;">E. COMMITTEE RECOMMENDATIONS</div>${box(PR_REC, V.recommendation)}
      <div style="font-weight:700;margin-top:8px;">F. DECISION EXPLANATION</div>${h.p(h.v('explanation', 80))}
      <div style="font-weight:700;">G. COMMITTEE SIGNATURES</div></div>`;
  },
  sign: h => prSigRow(h, [['Chairperson', 'chairperson'], ['Member', 'member'], ['Secretary', 'secretary']]) + '<div style="width:100%;font-weight:700;font-size:13px;margin-top:6px;">H. FINAL APPROVAL</div>' + prSigRow(h, [['Authorized Approving Authority', 'approver']]) + h.sign('Decision date', prFmtDate(h.V.doc_date)),
};

// ---------- 7. Contract ----------
PR_FORMS['contract'] = {
  type: 'contract', title: 'PROCUREMENT AND SUPPLY CONTRACT',
  fields: [
    {key: 'src', label: 'Final award notification *', type: 'ref', from: ['notice-final'], fromLabel: 'final award notification', full: 1,
      async onPick(V, d) { prCarry(V, d); V.award_no = d.doc_no; V.items = await prProcItems(d.proc_ref); if (!V.items.length) V.items = [{item: '', spec: '', qty: '', price: ''}];
        V.award_amount = d.amount; V.commencement = prToday(); await prSupplierInfo(V); V.rep_b_name = V.supplier_contact; V.pay_method = V.pay_method || 'Bank Transfer'; }},
    {key: 'supplier', label: 'Supplier (Party B)', readonly: 1}, {key: 'award_amount', label: 'Final award amount', readonly: 1},
    {key: 'doc_date', label: 'Contract date', type: 'date', def: prToday},
    {type: 'section', label: 'Party A: healthcare facility'}, ...prFacility, {key: 'rep_a_name', label: 'Authorized representative'}, {key: 'rep_a_pos', label: 'Position'},
    {type: 'section', label: 'Party B: supplier'}, {key: 'rep_b_name', label: 'Authorized representative'}, {key: 'rep_b_pos', label: 'Position'},
    {type: 'section', label: 'Article 2: subject and value'}, prPriced,
    {key: 'vat', label: 'of which VAT', type: 'number'}, {key: 'other_tax', label: 'of which other taxes', type: 'number'},
    {key: 'total', label: 'Total contract value (RWF)', calc: 1, hint: 'Unit prices include all taxes; the total cannot exceed the award amount.'},
    {type: 'section', label: 'Article 3: delivery'}, {key: 'del_location', label: 'Delivery location'}, {key: 'del_period', label: 'Delivery period'}, {key: 'del_schedule', label: 'Delivery schedule'}, {key: 'del_contact', label: 'Responsible contact person'},
    {type: 'section', label: 'Articles 6-8: payment, warranty, duration'}, {key: 'pay_method', label: 'Payment method', type: 'select', options: ['Bank Transfer', 'Other approved method']},
    {key: 'warranty', label: 'Warranty period'}, {key: 'maintenance', label: 'Maintenance conditions'}, {key: 'replacement', label: 'Replacement conditions'}, {key: 'support', label: 'Technical support'},
    {key: 'commencement', label: 'Commencement date', type: 'date'}, {key: 'expiry', label: 'Expiry date', type: 'date'}, {key: 'renewal', label: 'Renewal conditions'},
    {key: 'witness1', label: 'Witness 1'}, {key: 'witness2', label: 'Witness 2'},
  ],
  async init(V) { await prLast(V, ['fac_tin', 'fac_contact', 'fac_email', 'rep_a_name', 'rep_a_pos']); },
  calc(V) { V.total = Math.round(prTotal(V.items) * 100) / 100; },
  head: V => ({...prSupHead(V), amount: prNum(V.total)}),
  validate: (V, f) => !V.proc_ref ? 'Choose the final award first.' : f && !(V.items || []).some(r => r.item && prNum(r.qty) > 0 && prNum(r.price) > 0) ? 'Enter quantities and unit prices.' : f && V.expiry && V.commencement && V.expiry < V.commencement ? 'The expiry date is before the commencement date.' : '',
  body(h) {
    const V = h.V, art = (n, t, body) => `<div style="font-weight:700;margin-top:8px;">ARTICLE ${n}: ${t}</div>${body}`;
    return `<div style="font-size:12.5px;">${h.line('Contract Reference:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date:', h.d('doc_date'))}${h.line('Award:', `<strong>${prEsc(V.award_no || '')}</strong>`)}
      <p>This contract is entered into between:</p><div style="font-weight:700;">PARTY A: HEALTHCARE FACILITY</div>${h.line('Name:', `<strong>${h.hosp}</strong>`)}${h.line('Address:', `<strong>${prEsc(hs.address || '')}</strong>`)}${h.line('TIN:', h.v('fac_tin'))}${h.line('Authorized Representative:', h.v('rep_a_name'))}${h.line('Position:', h.v('rep_a_pos'))}
      <p><strong>AND</strong></p><div style="font-weight:700;">PARTY B: SUPPLIER</div>${h.line('Registered Name:', h.v('supplier'))}${h.line('Address:', h.v('supplier_address'))}${h.line('TIN:', h.v('supplier_tin'))}${h.line('Authorized Representative:', h.v('rep_b_name'))}${h.line('Position:', h.v('rep_b_pos'))}
      ${art(1, 'PURPOSE OF THE CONTRACT', h.p('The purpose of this contract is the supply of the goods or provision of services described in the approved procurement award' + (V.title ? ': <strong>' + prEsc(V.title) + '</strong>' : '') + '.'))}
      ${art(2, 'CONTRACT SUBJECT AND VALUE', prPricedTable(h, V.items || []) + h.line('Subtotal:', h.money(V.total || 0)) + h.line('VAT (included):', V.vat ? h.money(V.vat) : prDots(10)) + h.line('Other applicable taxes (included):', V.other_tax ? h.money(V.other_tax) : prDots(10)) + h.line('Total Contract Value (RWF):', h.money(V.total || 0)))}
      ${art(3, 'DELIVERY OBLIGATIONS', h.p('The supplier agrees to deliver the goods/services:') + h.line('Delivery Location:', h.v('del_location')) + h.line('Delivery Period:', h.v('del_period')) + h.line('Delivery Schedule:', h.v('del_schedule')) + h.line('Responsible Contact Person:', h.v('del_contact')))}
      ${art(4, 'QUALITY AND COMPLIANCE', h.p('The supplier shall ensure that all goods meet the agreed specifications, quality standards and applicable regulatory requirements.') + h.p('For medical products, the supplier shall provide relevant batch numbers, manufacturing and expiry dates, storage requirements, certificates and regulatory approvals where applicable.'))}
      ${art(5, 'INSPECTION AND ACCEPTANCE', h.p('The healthcare facility shall inspect all delivered goods before acceptance. Goods that do not comply with the contract, purchase order or approved specifications may be rejected or returned.'))}
      ${art(6, 'PAYMENT CONDITIONS', h.p('Payment shall be made after: delivery of goods/services; inspection and acceptance; submission of a valid supplier invoice; submission of a request for payment letter; verification and approval of supporting documents.') + h.line('Payment Method:', h.v('pay_method', 20)))}
      ${art(7, 'WARRANTY AND AFTER-SALES SERVICES', h.line('Warranty Period:', h.v('warranty')) + h.line('Maintenance Conditions:', h.v('maintenance')) + h.line('Replacement Conditions:', h.v('replacement')) + h.line('Technical Support:', h.v('support')))}
      ${art(8, 'CONTRACT DURATION', h.line('Contract Commencement Date:', h.d('commencement')) + h.line('Contract Expiry Date:', h.d('expiry')) + h.line('Renewal Conditions:', h.v('renewal')))}
      ${art(9, 'BREACH AND TERMINATION', h.p('The contract may be terminated in accordance with its terms and applicable law where either party fails to meet its contractual obligations.'))}
      ${art(10, 'DISPUTE RESOLUTION', h.p('Disputes shall first be addressed through mutual consultation. Where unresolved, the parties shall follow the applicable dispute resolution procedures and laws of Rwanda.'))}
      ${art(11, 'FORCE MAJEURE', h.p('Neither party shall be held responsible for failure to perform obligations caused by circumstances recognized as force majeure under applicable law.'))}
      ${art(12, 'GENERAL PROVISIONS', h.p('Any amendments to this contract must be made in writing and approved by both parties.'))}${art(13, 'SIGNATURES', '')}</div>`;
  },
  sign: h => `<div style="width:100%;font-weight:700;font-size:12px;">FOR THE HEALTHCARE FACILITY (with official stamp)</div>${h.sign('Name / Signature', h.V.rep_a_name)}${h.sign('Position', h.V.rep_a_pos)}
    <div style="width:100%;font-weight:700;font-size:12px;">FOR THE SUPPLIER (with official stamp)</div>${h.sign('Name / Signature', h.V.rep_b_name)}${h.sign('Position', h.V.rep_b_pos)}
    <div style="width:100%;font-weight:700;font-size:12px;">CONTRACT WITNESSES (IF REQUIRED)</div>${h.sign('Name / Signature', h.V.witness1)}${h.sign('Name / Signature', h.V.witness2)}`,
};

// ---------- 8. Purchase order ----------
PR_FORMS['purchase-order'] = {
  type: 'purchase-order', title: 'OFFICIAL PURCHASE ORDER',
  fields: [
    {key: 'src', label: 'Contract (or final award when there is no contract) *', type: 'ref', from: ['contract', 'notice-final'], fromLabel: 'contract or award', full: 1,
      async onPick(V, d) { prCarry(V, d);
        if (d.doc_type === 'contract') { V.contract_no = d.doc_no; V.items = (d.data.items || []).map(r => ({...r})); V.del_location = d.data.del_location || ''; }
        else { V.award_no = d.doc_no; V.contract_no = ''; V.items = await prProcItems(d.proc_ref); }
        if (!V.items.length) V.items = [{item: '', spec: '', qty: '', price: ''}]; await prSupplierInfo(V); V.pay_terms = V.supplier_terms; }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'doc_date', label: 'Date of issue', type: 'date', def: prToday},
    {type: 'section', label: 'A. Buyer'}, ...prFacility,
    {type: 'section', label: 'C. Order details'}, prPriced,
    {key: 'total', label: 'Order total (RWF)', calc: 1, hint: 'The sum of orders cannot exceed the contract / award value.'},
    {key: 'delivery_date', label: 'Required delivery date', type: 'date'}, {key: 'del_location', label: 'Delivery location'}, {key: 'pay_terms', label: 'Payment terms'},
    {key: 'authorized_by', label: 'Management of healthcare facility (name)', def: () => PR_USER},
  ],
  async init(V) { await prLast(V, ['fac_tin', 'fac_contact', 'fac_email']); },
  calc(V) { V.total = Math.round(prTotal(V.items) * 100) / 100; },
  head: V => ({...prSupHead(V), amount: prNum(V.total)}),
  validate: (V, f) => !V.proc_ref ? 'Choose the contract or award first.' : f && !(V.items || []).some(r => r.item && prNum(r.qty) > 0 && prNum(r.price) > 0) ? 'Every order needs quantities and unit prices.' : '',
  body(h) {
    const V = h.V;
    return `<div style="font-size:13px;">${h.line('Purchase Order Number:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date of Issue:', h.d('doc_date'))}${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Contract Reference:', V.contract_no ? `<strong>${prEsc(V.contract_no)}</strong>` : prDots(14))}
      <div style="font-weight:700;margin-top:8px;">A. BUYER INFORMATION</div>${h.line('Healthcare Facility:', `<strong>${h.hosp}</strong>`)}${h.line('Address:', `<strong>${prEsc(hs.address || '')}</strong>`)}${h.line('TIN:', h.v('fac_tin'))}${h.line('Contact Person:', h.v('fac_contact'))}${h.line('Email:', h.v('fac_email'))}
      <div style="font-weight:700;margin-top:8px;">B. SUPPLIER INFORMATION</div>${prSupBlock(h, 'Supplier')}
      <div style="font-weight:700;margin-top:8px;">C. ORDER DETAILS</div>${prPricedTable(h, V.items || [])}${h.line('Total (RWF):', h.money(V.total || 0))}
      ${h.line('Required delivery date:', h.d('delivery_date'))}${h.line('Delivery location:', h.v('del_location'))}${h.line('Payment terms:', h.v('pay_terms'))}</div>`;
  },
  sign: h => h.sign('Management of ' + h.hosp + ' (Name)', h.V.authorized_by) + h.sign('Signature', '') + h.sign('Date', prFmtDate(h.V.doc_date)),
};

// ---------- 9. Goods delivery note ----------
PR_FORMS['delivery-note'] = {
  type: 'delivery-note', title: 'SUPPLIER GOODS DELIVERY NOTE',
  fields: [
    {key: 'src', label: 'Purchase order *', type: 'ref', from: ['purchase-order'], fromLabel: 'purchase order', full: 1,
      async onPick(V, d) { prCarry(V, d); V.po_no = d.doc_no; V.expected = d.data.delivery_date || ''; V.del_location = d.data.del_location || '';
        V.lines = (d.data.items || []).filter(r => r.item).map(r => ({item_id: r.item_id, item: r.item, unit: r.unit || '', batch: '', expiry: '', ordered: r.qty, delivered: r.qty, price: r.price})); await prSupplierInfo(V); V.representative = V.supplier_contact; }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'dn_number', label: 'Supplier’s delivery note number *'},
    {key: 'expected', label: 'Expected delivery date', type: 'date', readonly: 1}, {key: 'doc_date', label: 'Actual delivery date', type: 'date', def: prToday},
    {key: 'del_location', label: 'Delivery location', full: 1},
    {key: 'lines', label: 'Goods delivered (change the quantity when it differs; add batch and expiry)', type: 'rows', fixed: [{item: '', unit: '', batch: '', expiry: '', ordered: '', delivered: ''}], cols: [
      {k: 'item', label: 'Item', type: 'item', onPick: (r, it) => { r.item_id = it.id; r.unit = r.unit || it.uom || ''; }}, {k: 'unit', label: 'Unit', w: '8%'}, {k: 'batch', label: 'Batch/Lot', w: '13%'}, {k: 'expiry', label: 'Expiry', type: 'date', w: '15%'},
      {k: 'ordered', label: 'Ordered', type: 'number', w: '9%', ro: 1}, {k: 'delivered', label: 'Delivered', type: 'number', w: '10%'}]},
    {key: 'representative', label: 'Supplier representative'},
  ],
  head: V => ({...prSupHead(V), amount: prNum((V.lines || []).reduce((a, l) => a + prNum(l.delivered) * prNum(l.price), 0))}),
  validate: (V, f) => !V.proc_ref ? 'Choose the purchase order first.' : f && !String(V.dn_number || '').trim() ? 'Enter the supplier’s delivery note number.' : '',
  calc(V) { V.delivery_note_no = V.dn_number; },
  body(h) {
    const V = h.V;
    return `<div style="font-size:13px;">${h.line('Delivery Note Number:', h.v('dn_number'))}${h.line('Date:', h.d('doc_date'))}<div style="font-weight:700;margin-top:8px;">A. SUPPLIER INFORMATION</div>${prSupBlock(h, 'Supplier')}
      <div style="font-weight:700;margin-top:8px;">B. DELIVERY REFERENCE</div>${h.line('Purchase Order Number:', `<strong>${prEsc(V.po_no || '')}</strong>`)}${h.line('Contract Reference:', V.contract_no ? `<strong>${prEsc(V.contract_no)}</strong>` : prDots(12))}${h.line('Procurement Reference:', `<strong>${prEsc(h.procRef)}</strong>`)}${h.line('Expected Delivery Date:', h.d('expected'))}${h.line('Actual Delivery Date:', h.d('doc_date'))}${h.line('Delivery Location:', h.v('del_location'))}
      <div style="font-weight:700;margin-top:8px;">C. GOODS TO BE DELIVERED</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Item Description', html: r => prEsc(r.item)}, {label: 'Batch/Lot Number', html: r => prEsc(r.batch)}, {label: 'Expiry Date', html: r => prFmtDate(r.expiry)}, {label: 'Ordered Quantity', right: 1, html: r => prEsc(r.ordered)}, {label: 'Delivered Quantity', right: 1, html: r => prEsc(r.delivered)}, {label: 'Unit', html: r => prEsc(r.unit)}], prNoRows(V.lines || []))}
      <div style="font-weight:700;">E. SUPPLIER DECLARATION</div>${h.p('I certify that the goods listed above are being delivered in accordance with the relevant purchase order and contract.')}</div>`;
  },
  sign: h => h.sign('Supplier Representative', h.V.representative) + h.sign('Signature', '') + h.sign('Date', prFmtDate(h.V.doc_date)),
};

// ---------- 10a. Delivery evaluation (inspection) ----------
const PR_INSPECT = ['Quantity conforms to purchase order', 'Product specifications conform to contract', 'Product quality is satisfactory', 'Packaging is intact and appropriate', 'Batch/lot numbers are properly indicated', 'Expiry dates meet facility requirements', 'Products are properly labelled', 'Storage and transportation conditions are satisfactory', 'Required certificates are provided', 'Delivery conforms to the agreed schedule'];
const PR_INSPECT_DECISIONS = ['Accept the goods.', 'Reject the goods.', 'Partially accept the goods.', 'Request additional explanations.', 'Request replacement of goods.'];
PR_FORMS['delivery-evaluation'] = {
  type: 'delivery-evaluation', title: 'GOODS INSPECTION AND EVALUATION FORM',
  fields: [
    {key: 'src', label: 'Delivery note *', type: 'ref', from: ['delivery-note'], fromLabel: 'delivery note', full: 1,
      async onPick(V, d) { prCarry(V, d); V.dn_no = d.doc_no; V.dn_number = d.data.dn_number; V.delivery_date = d.doc_date; V.delivery_note_no = d.data.dn_number;
        V.lines = (d.data.lines || []).map(l => ({...l, accepted: l.delivered, rejected: 0})); V.location = d.data.del_location || ''; }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'doc_date', label: 'Inspection date', type: 'date', def: prToday}, {key: 'location', label: 'Inspection location'},
    {type: 'section', label: 'B. Goods reception committee'},
    {key: 'committee', label: '', type: 'rows', fixed: ['Chairperson', 'Vice Chairperson', 'Secretary'].map(p => ({position: p, name: '', department: ''})), cols: [{k: 'position', label: 'Position', ro: 1, w: '24%'}, {k: 'name', label: 'Staff name'}, {k: 'department', label: 'Department', w: '28%'}]},
    {type: 'section', label: 'C. Goods inspection (untick what is non-compliant)'},
    {key: 'checks', label: '', type: 'rows', fixed: PR_INSPECT.map(t => ({criterion: t, ok: 1, remarks: ''})), cols: [{k: 'criterion', label: 'Inspection criteria', ro: 1}, {k: 'ok', label: 'Compliant', type: 'check', w: '10%'}, {k: 'remarks', label: 'Remarks', w: '28%'}]},
    {type: 'section', label: 'D. Quantity verification (link each item to inventory so accepted goods enter stock)'},
    {key: 'lines', label: '', type: 'rows', fixed: [{item: '', ordered: '', delivered: '', accepted: '', rejected: 0}], cols: [
      {k: 'item', label: 'Item', type: 'item', onPick: (r, it) => { r.item_id = it.id; r.unit = r.unit || it.uom || ''; }}, {k: 'ordered', label: 'Ordered', ro: 1, w: '12%'}, {k: 'delivered', label: 'Delivered', ro: 1, w: '12%'},
      {k: 'accepted', label: 'Accepted', type: 'number', w: '13%', maxOf: r => prNum(r.delivered)}, {k: 'rejected', label: 'Rejected', w: '12%', calc: r => Math.max(0, prNum(r.delivered) - prNum(r.accepted))}]},
    {key: 'defects', label: 'Defects or discrepancies identified', type: 'textarea', rows: 2}, {key: 'explanations', label: 'Additional explanations required', type: 'textarea', rows: 2},
    {key: 'decision', label: 'F. Committee decision (suggested from the checks)', type: 'select', options: PR_INSPECT_DECISIONS, full: 1}, {key: 'remarks', label: 'G. Recommendations and remarks', type: 'textarea'},
    {key: 'chairperson', label: 'Chairperson'}, {key: 'vice', label: 'Vice Chairperson'}, {key: 'secretary', label: 'Secretary'}, {key: 'procurement_manager', label: 'Procurement Manager'}, {key: 'approver', label: 'Authorized facility representative'},
  ],
  async init(V) { await prLast(V, ['procurement_manager', 'approver']); },
  calc(V) {
    (V.lines || []).forEach(l => { l.accepted = l.accepted === '' ? '' : Math.min(prNum(l.accepted), prNum(l.delivered)); l.rejected = Math.max(0, prNum(l.delivered) - prNum(l.accepted)); });
    const ls = V.lines || [], allOk = (V.checks || []).every(c => c.ok), acc = ls.reduce((a, l) => a + prNum(l.accepted), 0), del = ls.reduce((a, l) => a + prNum(l.delivered), 0);
    const sug = !del || acc <= 0 ? PR_INSPECT_DECISIONS[1] : acc >= del && allOk ? PR_INSPECT_DECISIONS[0] : PR_INSPECT_DECISIONS[2];
    if (!V.decision || V.decision === V._sug) V.decision = sug;
    V._sug = sug;
    const d = document.getElementById('prf-decision'); if (d) d.value = V.decision;
  },
  head: V => ({...prSupHead(V), amount: prNum((V.lines || []).reduce((a, l) => a + prNum(l.accepted) * prNum(l.price), 0))}),
  validate(V, f) {
    if (!V.proc_ref) return 'Choose the delivery note first.';
    const bad = f && (V.lines || []).find(l => prNum(l.accepted) > 0 && !l.item_id);
    return bad ? `Pick “${bad.item || 'the item'}” from the inventory list so the accepted goods can enter stock.` : '';
  },
  body(h) {
    const V = h.V;
    return `<div style="font-size:12.5px;"><div style="font-weight:700;">A. DELIVERY INFORMATION</div>${h.line('Inspection Reference:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Supplier Name:', h.v('supplier'))}${h.line('Delivery Note Number:', h.v('dn_number'))}${h.line('Purchase Order Number:', `<strong>${prEsc(V.po_no || '')}</strong>`)}${h.line('Contract Reference:', V.contract_no ? `<strong>${prEsc(V.contract_no)}</strong>` : prDots(12))}${h.line('Delivery Date:', h.d('delivery_date'))}${h.line('Inspection Date:', h.d('doc_date'))}${h.line('Inspection Location:', h.v('location'))}
      <div style="font-weight:700;margin-top:6px;">B. GOODS RECEPTION COMMITTEE</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Committee Position', html: r => r.position}, {label: 'Staff Name', html: r => prEsc(r.name)}, {label: 'Department', html: r => prEsc(r.department)}, {label: 'Signature', html: () => '&nbsp;'}], prNoRows(V.committee || []))}
      <div style="font-weight:700;">C. GOODS INSPECTION</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Inspection Criteria', html: r => prEsc(r.criterion)}, {label: 'Compliant', w: '10%', html: r => r.ok ? '☒' : '☐'}, {label: 'Non-Compliant', w: '12%', html: r => r.ok ? '☐' : '☒'}, {label: 'Remarks', html: r => prEsc(r.remarks)}], prNoRows(V.checks || []))}
      <div style="font-weight:700;">D. QUANTITY VERIFICATION</div>${h.table([{label: 'Item', html: r => prEsc(r.item)}, {label: 'Ordered', right: 1, html: r => prEsc(r.ordered)}, {label: 'Delivered', right: 1, html: r => prEsc(r.delivered)}, {label: 'Accepted', right: 1, html: r => prEsc(r.accepted)}, {label: 'Rejected', right: 1, html: r => prEsc(r.rejected)}], V.lines || [])}
      <div style="font-weight:700;">E. COMMITTEE FINDINGS</div>${h.line('Conformity with contract / purchase order / delivery note:', (V.checks || []).every(c => c.ok) ? '<strong>Yes</strong>' : '<strong>See remarks</strong>')}${h.line('Defects or discrepancies identified:', h.v('defects', 40))}${h.line('Additional explanations required:', h.v('explanations', 30))}
      <div style="font-weight:700;">F. COMMITTEE DECISION</div>${PR_INSPECT_DECISIONS.map(o => `<div>${V.decision === o ? '☒' : '☐'} ${o}</div>`).join('')}
      <div style="font-weight:700;margin-top:6px;">G. RECOMMENDATIONS AND REMARKS</div>${h.p(h.v('remarks', 60))}<div style="font-weight:700;">H. COMMITTEE SIGNATURES</div></div>`;
  },
  sign: h => prSigRow(h, [['Chairperson', 'chairperson'], ['Vice Chairperson', 'vice'], ['Secretary', 'secretary']]) + '<div style="width:100%;font-weight:700;font-size:13px;margin-top:6px;">I. APPROVAL</div>' + prSigRow(h, [['Procurement Manager', 'procurement_manager'], ['Authorized Facility Representative', 'approver']]) + h.sign('Date', prFmtDate(h.V.doc_date)),
};

// ---------- 10b. Goods received note (posts to stock + ledger) ----------
PR_FORMS['grn'] = {
  type: 'grn', title: 'OFFICIAL GOODS RECEIVED NOTE',
  fields: [
    {key: 'src', label: 'Inspection (finalized) *', type: 'ref', from: ['delivery-evaluation'], fromLabel: 'inspection', full: 1,
      async onPick(V, d) { prCarry(V, d); V.insp_no = d.doc_no; V.dn_no = d.data.dn_no; V.lines = d.data.lines || []; V.delivery_note_no = d.data.delivery_note_no; await prSupplierInfo(V); }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'doc_date', label: 'Date', type: 'date', def: prToday},
    {key: 'store_id', label: 'Receiving store *', type: 'apiselect', action: 'stores', text: r => r.name},
    {key: 'outcome', label: 'Reception outcome', calc: 1}, {key: 'observations', label: 'E. Observations (defects, shortages, excess)', type: 'textarea'},
    {key: 'received_by', label: 'Received by (name)', def: () => PR_USER},
  ],
  banner: async V => V.src ? `<div style="padding:10px 12px;border-radius:8px;font-size:12px;background:#eff6ff;border:1px solid #bfdbfe;">Finalizing adds the accepted quantities to the chosen store (batch and expiry kept) and posts <strong>Dr Inventory / Cr Goods Received Not Invoiced</strong> in Finance.</div>` : '',
  calc(V) {
    const ls = V.lines || [], acc = ls.reduce((a, l) => a + prNum(l.accepted), 0), del = ls.reduce((a, l) => a + prNum(l.delivered), 0), ord = ls.reduce((a, l) => a + prNum(l.ordered), 0);
    V.outcome = !ls.length ? '' : acc <= 0 ? 'Rejected' : acc >= del && acc >= ord ? 'Fully Accepted' : 'Partially Accepted';
    V.total = ls.reduce((a, l) => a + prNum(l.accepted) * prNum(l.price), 0);
  },
  head: V => ({...prSupHead(V), amount: prNum(V.total)}),
  validate: (V, f) => !V.proc_ref ? 'Choose the inspection first.' : f && prNum(V.total) > 0 && !V.store_id ? 'Choose the receiving store.' : '',
  body(h) {
    const V = h.V, outs = ['Fully Accepted', 'Partially Accepted', 'Rejected', 'Pending Additional Clarification'];
    return `<div style="font-size:13px;">${h.line('GRN Number:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date:', h.d('doc_date'))}
      <div style="font-weight:700;margin-top:8px;">A. SUPPLIER INFORMATION</div>${h.line('Supplier Name:', h.v('supplier'))}${h.line('Contact Details:', `<strong>${prEsc([V.supplier_phone, V.supplier_email].filter(Boolean).join(' / '))}</strong>`)}
      <div style="font-weight:700;margin-top:8px;">B. PROCUREMENT REFERENCES</div>${h.line('Contract Number:', V.contract_no ? `<strong>${prEsc(V.contract_no)}</strong>` : prDots(12))}${h.line('Purchase Order Number:', `<strong>${prEsc(V.po_no || '')}</strong>`)}${h.line('Delivery Note Number:', `<strong>${prEsc(V.delivery_note_no || V.dn_no || '')}</strong>`)}${h.line('Inspection Reference:', `<strong>${prEsc(V.insp_no || '')}</strong>`)}
      <div style="font-weight:700;margin-top:8px;">C. GOODS RECEIVED AND ACCEPTED</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Item Description', html: r => prEsc(r.item)}, {label: 'Ordered', right: 1, html: r => prEsc(r.ordered)}, {label: 'Delivered', right: 1, html: r => prEsc(r.delivered)}, {label: 'Accepted', right: 1, html: r => prEsc(r.accepted)}, {label: 'Rejected', right: 1, html: r => prEsc(r.rejected)}, {label: 'Unit', html: r => prEsc(r.unit)}], prNoRows(V.lines || []))}
      <div style="font-weight:700;">D. RECEPTION OUTCOME</div>${outs.map(o => `<div>${V.outcome === o ? '☒' : '☐'} ${o}</div>`).join('')}
      <div style="font-weight:700;margin-top:8px;">E. OBSERVATIONS</div>${h.p(h.v('observations', 60))}
      <div style="font-weight:700;">F. SUPPLIER NOTIFICATION</div>${h.p(`Dear ${V.supplier ? prEsc(V.supplier) : prDots(20)},`)}${h.p('Following inspection by the Goods Reception Committee, we hereby communicate the reception outcome indicated in this Goods Received Note.')}${h.p('Please take the necessary action regarding any rejected or outstanding goods.')}</div>`;
  },
  sign: h => h.sign('Position / Name', h.V.received_by) + h.sign('Signature', ''),
};

// ---------- 11a. Supplier invoice (three-way match against the GRN) ----------
PR_FORMS['invoice'] = {
  type: 'invoice', title: 'SUPPLIER INVOICE',
  fields: [
    {key: 'src', label: 'Goods received note *', type: 'ref', from: ['grn'], fromLabel: 'GRN', full: 1,
      async onPick(V, d) { prCarry(V, d); V.grn_no = d.doc_no; V.lines = (d.data.lines || []).filter(l => prNum(l.accepted) > 0); V.grn_total = d.amount; V.amount = d.amount;
        await prSupplierInfo(V); V.due_date = prAddDays(prToday(), parseInt(V.supplier_terms) || 30); V.rep = V.supplier_contact; }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'invoice_number', label: 'Supplier’s invoice number *'},
    {key: 'doc_date', label: 'Invoice date', type: 'date', def: prToday}, {key: 'due_date', label: 'Due date', type: 'date'},
    {key: 'vat_reg', label: 'VAT registration number'}, {key: 'amount', label: 'Invoice total (RWF) *', type: 'number'},
    {key: 'match', label: 'Match with goods received', calc: 1},
    {key: 'rep', label: 'Authorized representative'}, prFacility[0],
  ],
  calc(V) { const diff = Math.round((prNum(V.amount) - prNum(V.grn_total)) * 100) / 100; V.match = !V.src ? '' : Math.abs(diff) <= 1 ? 'Matches the GRN' : 'Difference ' + prMoney(diff) + ' RWF: will be refused'; },
  async init(V) { await prLast(V, ['fac_tin']); },
  head: V => ({...prSupHead(V), amount: prNum(V.amount)}),
  validate: (V, f) => !V.proc_ref ? 'Choose the goods received note first.' : f && !String(V.invoice_number || '').trim() ? 'Enter the supplier’s invoice number.' : f && Math.abs(prNum(V.amount) - prNum(V.grn_total)) > 1 ? 'The invoice total must match the accepted value on the GRN (' + prMoney(V.grn_total) + ').' : '',
  body(h) {
    const V = h.V;
    return `<div style="font-size:13px;"><div style="font-weight:700;">A. INVOICE INFORMATION</div>${h.line('Invoice Number:', h.v('invoice_number'))}${h.line('Invoice Date:', h.d('doc_date'))}${h.line('Due Date:', h.d('due_date'))}${h.line('Currency:', '<strong>RWF</strong>')}
      <div style="font-weight:700;margin-top:6px;">B. SUPPLIER INFORMATION</div>${h.line('Supplier Name:', h.v('supplier'))}${h.line('Supplier TIN:', h.v('supplier_tin'))}${h.line('VAT Registration Number:', h.v('vat_reg'))}${h.line('Address:', h.v('supplier_address'))}${h.line('Telephone:', h.v('supplier_phone'))}${h.line('Email:', h.v('supplier_email'))}${h.line('Bank Name:', h.v('supplier_bank'))}${h.line('Bank Account Number:', h.v('supplier_account'))}
      <div style="font-weight:700;margin-top:6px;">C. BUYER INFORMATION</div>${h.line('Healthcare Facility:', `<strong>${h.hosp}</strong>`)}${h.line('Facility TIN:', h.v('fac_tin'))}${h.line('Address:', `<strong>${prEsc(hs.address || '')}</strong>`)}
      <div style="font-weight:700;margin-top:6px;">D. PROCUREMENT REFERENCES</div>${h.line('', prRefLines(h) || prDots(30))}
      <div style="font-weight:700;margin-top:6px;">E. INVOICE DETAILS</div>${h.table([{label: 'No.', w: '5%', html: r => r._n}, {label: 'Description', html: r => prEsc(r.item)}, {label: 'Quantity', right: 1, html: r => prEsc(r.accepted)}, {label: 'Unit Price', right: 1, html: r => prMoney(r.price)}, {label: 'Subtotal', right: 1, html: r => prMoney(prNum(r.accepted) * prNum(r.price))}], prNoRows(V.lines || []), `<tr><td colspan="4" style="border:1px solid #333;padding:4px 6px;text-align:right;"><strong>Total Amount</strong></td><td style="border:1px solid #333;padding:4px 6px;text-align:right;"><strong>${prMoney(V.amount)}</strong></td></tr>`)}</div>`;
  },
  sign: h => h.sign('Authorized Representative', h.V.rep) + h.sign('Signature', '') + h.sign('Date', prFmtDate(h.V.doc_date)) + h.sign('Official Stamp', ''),
};

// ---------- 11b. Payment (request letter + voucher; posts to Finance) ----------
PR_FORMS['payment'] = {
  type: 'payment', title: 'REQUEST FOR PAYMENT AND PAYMENT VOUCHER',
  fields: [
    {key: 'src', label: 'Supplier invoice *', type: 'ref', from: ['invoice'], fromLabel: 'supplier invoice', full: 1,
      async onPick(V, d) { prCarry(V, d); V.invoice_no = d.doc_no; V.supplier_invoice_no = d.data.invoice_number; V.invoice_total = d.amount;
        const paid = (await prApi('list', {type: 'payment', proc_ref: d.proc_ref, status: 'final', full: 1})).filter(p => String(p.data.src) === String(d.id)).reduce((a, p) => a + prNum(p.amount), 0);
        V.balance = Math.round((d.amount - paid) * 100) / 100; V.amount = V.balance; await prSupplierInfo(V); }},
    {key: 'supplier', label: 'Supplier', readonly: 1}, {key: 'balance', label: 'Invoice balance (RWF)', readonly: 1},
    {key: 'amount', label: 'Amount to pay (RWF) *', type: 'number'}, {key: 'wht_amount', label: 'Tax withheld (RWF)', type: 'number'},
    {key: 'pay_account_id', label: 'Pay from (cash / bank / mobile money) *', type: 'apiselect', action: 'cash_accounts', text: r => `${r.account_name} (balance ${prMoney(r.balance)})`},
    {key: 'method', label: 'Payment method', type: 'select', options: ['Bank Transfer', 'Other approved method']}, {key: 'reference', label: 'Payment / transfer reference'},
    {key: 'doc_date', label: 'Payment date', type: 'date', def: prToday},
    {type: 'section', label: 'Verification of supporting documents'},
    {key: 'v_delivery', label: 'Delivery', type: 'check', text: 'Delivered and accepted (GRN)'}, {key: 'v_invoice', label: 'Invoice', type: 'check', text: 'Valid supplier invoice'},
    {key: 'v_letter', label: 'Request', type: 'check', text: 'Request for payment letter'}, {key: 'v_docs', label: 'Documents', type: 'check', text: 'Supporting documents verified'},
    {key: 'requested_by', label: 'Requested by', def: () => PR_USER}, {key: 'approved_by', label: 'Approved by (authority)'},
  ],
  banner: async V => V.src ? `<div style="padding:10px 12px;border-radius:8px;font-size:12px;background:#fffbeb;border:1px solid #fde68a;">Only an administrator or accountant can finalize a payment. Finalizing posts <strong>Dr Supplier payable / Cr Bank</strong> in Finance and refuses an overdraft or an overpayment.</div>` : '',
  async init(V) { await prLast(V, ['approved_by']); },
  head: V => ({...prSupHead(V), amount: prNum(V.amount)}),
  validate(V, f) {
    if (!V.proc_ref) return 'Choose the supplier invoice first.';
    if (!f) return '';
    if (prNum(V.amount) <= 0) return 'Enter the amount to pay.';
    if (prNum(V.amount) > prNum(V.balance) + 0.005) return 'The payment cannot exceed the invoice balance (' + prMoney(V.balance) + ').';
    return !V.pay_account_id ? 'Choose the account to pay from.' : '';
  },
  body(h) {
    const V = h.V, net = prNum(V.amount) - prNum(V.wht_amount);
    return `<div style="font-size:13px;">${h.line('Payment No.:', `<strong>${prEsc(h.docNo)}</strong>`)}${h.line('Date:', h.d('doc_date'))}${h.line('To:', `<strong>${h.hosp}</strong> — Management / Accounts`)}${h.line('Subject:', '<strong>Request for payment</strong>')}
      ${h.p('Dear Sir/Madam,')}${h.p(`We request payment of <strong>${prMoney(V.amount)} RWF</strong> to <strong>${prEsc(V.supplier || '')}</strong> for invoice <strong>${prEsc(V.supplier_invoice_no || '')}</strong> (${prEsc(V.invoice_no || '')}), procurement <strong>${prEsc(h.procRef)}</strong>${V.title ? ' — ' + prEsc(V.title) : ''}.`)}
      <div style="font-weight:700;">Supporting documents verified</div>${[['v_delivery', 'Delivery of goods/services and acceptance (GRN ' + (V.grn_no || '') + ')'], ['v_invoice', 'Valid supplier invoice'], ['v_letter', 'Request for payment letter'], ['v_docs', 'Verification and approval of supporting documents']].map(([k, t]) => `<div>${V[k] ? '☒' : '☐'} ${t}</div>`).join('')}
      <div style="font-weight:700;margin-top:8px;">Payment details</div>${h.line('Supplier bank / account:', `<strong>${prEsc([V.supplier_bank, V.supplier_account].filter(Boolean).join(' / '))}</strong>`)}${h.line('Invoice amount:', h.money(V.invoice_total || 0))}${h.line('Amount paid:', h.money(V.amount || 0))}${h.line('Tax withheld:', h.money(V.wht_amount || 0))}${h.line('Net paid to supplier:', h.money(net))}
      ${h.line('Paid from:', V.pay_account_id_name ? `<strong>${prEsc(V.pay_account_id_name.replace(/ \(balance.*$/, ''))}</strong>` : prDots(20))}${h.line('Payment method:', h.v('method', 16))}${h.line('Reference:', h.v('reference', 16))}</div>`;
  },
  sign: h => h.sign('Requested by', h.V.requested_by) + h.sign('Approved by', h.V.approved_by) + h.sign('Signature', '') + h.sign('Stamp', ''),
};

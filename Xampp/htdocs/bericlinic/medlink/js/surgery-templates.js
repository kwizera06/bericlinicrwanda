// js/surgery-templates.js
// Surgery & Anaesthesia forms (Nyarutarama_Medlink_Surgery_Anaesthesia_Forms_Pack.docx, 24 forms).
// Each form is a compact spec; sxForm() turns it into fields + printable body and merges it into DT_TEMPLATES,
// so the engine in doc-templates.js renders form, live preview, print, PDF, save and QR for all of them.
// Spec items:
//   ['S',title] section      ['P',key,label] patient picker   ['t',key,label] text      ['T',key,label] long text
//   ['d',key,label] date+time ['D',key,label] date             ['m',key,label] time      ['s',key,label,[opts]] select
//   ['c',key,label,[opts]] tick list   ['calc',key,label] read-only computed   ['note',text] print-only note
//   ['r',key,label,[[col,label]..],n | [presets]] table (n blank rows, or one row per preset in the first column)
//   ['sig',[roles]] signature block
// Forms linked by a case: the case reference is the NMC-SUR-01 reference. Picking a patient on any other form
// pulls the shared case keys (SX_SHARED) from that patient's latest NMC-SUR-01.

const SX_ASA = ['I – Healthy', 'II – Mild systemic disease', 'III – Severe systemic disease', 'IV – Severe disease, constant threat to life', 'V – Moribund, not expected to survive without surgery', 'VI – Brain-dead organ donor'];
const SX_SHARED = ['procedure', 'diagnosis', 'site', 'surgeon', 'anaesthetist', 'theatre', 'asa', 'priority', 'blood_group', 'allergies', 'proc_date', 'ward', 'visit_no'];
let sxN = 0;

const SX_ID = [
  ['S', 'PATIENT IDENTIFICATION'],
  ['P', 'name', 'Patient full name *'], ['t', 'hf', 'Hospital / Patient ID'], ['D', 'dob', 'Date of birth'], ['t', 'age', 'Age'],
  ['s', 'sex', 'Sex', ['M', 'F']], ['t', 'visit_no', 'File / Visit number'], ['t', 'ward', 'Ward / Unit'], ['D', 'proc_date', 'Procedure date'],
  ['t', 'allergies', 'Allergies / Alert'],
];

function sxFields(it){
  const [k, key, label, a] = it;
  switch(k){
    case 'S': return [{key: '_s' + (sxN++), label: key, type: 'section'}];
    case 'P': return [{key, label, type: 'patient'}];
    case 't': return [{key, label}];
    case 'T': return [{key, label, type: 'textarea', rows: 3}];
    case 'd': return [{key, label, type: 'datetime-local', ...(a === 'now' ? {def: dtNow} : {})}];
    case 'D': return [{key, label, type: 'date', ...(a === 'now' ? {def: () => dtNow().slice(0, 10)} : {})}];
    case 'm': return [{key, label, type: 'time'}];
    case 's': return [{key, label, type: 'select', options: a}];
    case 'c': return [{key, label, type: 'checks', options: a}];
    case 'calc': return [{key, label, calc: true}];
    case 'r': return [{key, label, type: 'rows', cols: a.map(([ck, cl, ct]) => ({key: ck, label: cl, type: ct === 'now' ? 'time' : ct})), newRow: () => Object.fromEntries(a.map(([ck, , ct]) => [ck, ct === 'now' ? dtNow().slice(11) : '']))}];
    case 'sig': return key.map((role, i) => ({key: 'sig' + (i + 1), label: role + (label === 'e' ? ' (electronic signature)' : ' (name)'), ...(label === 'e' ? {type: 'esign'} : {})}));
    default: return [];
  }
}

function sxBody(code, spec, opt = {}){
  const CELL = 'border:1px solid #333;padding:4px 6px;vertical-align:top;';
  const SEC = 'background:#e5e7eb;font-weight:700;font-size:11px;padding:3px 6px;margin:10px 0 4px;letter-spacing:.4px;';
  return h => {
    const V = h.V;
    const own = h.raw('reference_no') || (typeof dtRef !== 'undefined' && dtRef) || '';
    const caseRef = opt.ref ? h.raw(opt.ref[1]) : code === 'NMC-SUR-01' ? own : h.raw('case_ref');
    let out = `<div style="text-align:center;font-weight:700;font-size:11px;letter-spacing:.6px;margin-bottom:6px;">${opt.dept || 'SURGERY &amp; ANAESTHESIA DEPARTMENT'}</div>
      <table style="width:100%;border-collapse:collapse;margin-bottom:6px;"><tr>
        <td style="${CELL}">Form: <strong>${code}</strong></td><td style="${CELL}">Version: 1.0</td><td style="${CELL}">Effective date: ____/____/______</td><td style="${CELL}">Page: ____</td>
        <td style="${CELL}">${opt.ref ? opt.ref[0] : 'Case ref'}: ${caseRef ? '<strong>' + dtEsc(caseRef) + '</strong>' : dtDots(14)}</td></tr></table>`;
    let cells = [], sigN = 0;
    const flush = () => {
      if(!cells.length) return;
      let t = '<table style="width:100%;border-collapse:collapse;">';
      for(let i = 0; i < cells.length; i += 2) t += '<tr>' + cells[i] + (cells[i + 1] || '<td style="' + CELL + '"></td>') + '</tr>';
      out += t + '</table>'; cells = [];
    };
    const cell = (label, val) => `<td style="${CELL}width:50%;"><span style="font-size:10px;color:#444;">${dtEsc(label)}:</span> ${val}</td>`;
    for(const it of spec){
      const [k, key, label, a] = it;
      if(opt.boxes && k === 's' && a.length <= 4){ cells.push(cell(label, a.map(o => (V[key] === o ? '&#9745; ' : '&#9744; ') + dtEsc(o)).join(' &nbsp; '))); continue; }
      if(['P', 't', 'd', 'D', 'm', 's', 'calc'].includes(k)){ cells.push(cell(label.replace(/\s*\*$/, ''), h.v(key, 22))); continue; }
      flush();
      if(k === 'S') out += `<div style="${SEC}">${dtEsc(key)}</div>`;
      else if(k === 'note') out += `<p style="font-size:10px;font-style:italic;margin:4px 0;">${dtEsc(key)}</p>`;
      else if(k === 'T') out += `<div style="margin:6px 0 2px;font-weight:700;font-size:11px;">${dtEsc(label)}</div><div style="border:1px solid #333;min-height:${opt.tall || 46}px;padding:4px 6px;white-space:pre-wrap;">${dtEsc(V[key] || '')}</div>`;
      else if(k === 'c'){
        const on = V[key] || [];
        const box = o => `<td style="padding:1px 6px;width:50%;">${on.includes(o) ? '&#9745;' : '&#9744;'} ${dtEsc(o)}</td>`;
        out += (label ? `<div style="font-weight:700;font-size:11px;margin:6px 0 2px;">${dtEsc(label)}</div>` : '') + '<table style="width:100%;border-collapse:collapse;">';
        for(let i = 0; i < a.length; i += 2) out += '<tr>' + box(a[i]) + (a[i + 1] ? box(a[i + 1]) : '<td></td>') + '</tr>';
        out += '</table>';
      }
      else if(k === 'r'){
        const rows = (V[key] || []).length ? V[key] : [{}];
        out += (label ? `<div style="font-weight:700;font-size:11px;margin:6px 0 2px;">${dtEsc(label)}</div>` : '')
          + `<table style="width:100%;border-collapse:collapse;font-size:11px;"><tr>${a.map(([, cl]) => `<th style="${CELL}background:#f3f4f6;text-align:left;">${dtEsc(cl)}</th>`).join('')}</tr>`
          + rows.map(r => '<tr>' + a.map(([ck, , ct]) => `<td style="${CELL}height:${opt.tall ? 26 : 20}px;">${ct === 'checkbox' ? (r[ck] ? '&#9745;' : '&#9744;') : dtEsc(r[ck] || '')}</td>`).join('') + '</tr>').join('') + '</table>';
      }
      else if(k === 'sig'){
        out += `<div style="${SEC}">${opt.sigTitle || 'AUTHENTICATION'}</div><table style="width:100%;border-collapse:collapse;">`
          + key.map(role => { const n = ++sigN, by = V['sig' + n]; return `<tr><td style="${CELL}width:34%;">${dtEsc(role)}: ${h.v('sig' + n, 18)}${V['sig' + n + '_role'] ? ' <span style="font-size:10px;">(' + dtEsc(V['sig' + n + '_role']) + ')</span>' : ''}</td><td style="${CELL}height:${opt.tall ? 38 : 30}px;">Signature:${V['sig' + n + '_at'] ? ' <em style="font-size:11px;">&#10003; e-signed</em>' : ''}</td><td style="${CELL}width:26%;">Date / time:${V['sig' + n + '_at'] ? ' ' + dtEsc(dtDate(V['sig' + n + '_at'])) : ''}</td></tr>`; }).join('') + '</table>';
      }
    }
    flush();
    return out;
  };
}

// Forms filled in phases (WHO checklist: sign in, time out, sign out) start from the latest saved copy for the case,
// so each phase adds to the one before instead of starting blank.
async function sxResume(V){
  const base = _mdBase + '/api.php?endpoint=documents/medical-documents';
  const l = await (await fetch(base + '&type=' + dtTypeKey + '&limit=50&search=' + encodeURIComponent(V.name))).json();
  const hit = (l.data?.documents || []).find(d => d.patient_name === V.name);   // newest first
  if(!hit) return;
  const d = (await (await fetch(base + '&id=' + hit.id)).json()).data?.document_data || {};
  if(d.case_ref && d.case_ref !== V.case_ref) return;
  dtT.fields.forEach(f => { if(d[f.key] != null && (V[f.key] == null || V[f.key] === '' || (Array.isArray(V[f.key]) && !V[f.key].length))) V[f.key] = d[f.key]; });
}

// Pull case details from the patient's registration (NMC-SUR-01 register entry) into the empty shared fields of this form.
async function sxCarry(V){
  if(dtTypeKey === 'nmc_sur_01' || !V.name) return false;
  try{
    const j = await (await fetch(_mdBase + '/api.php?endpoint=surgery/registry&kind=nmc_sur_01&limit=10&search=' + encodeURIComponent(V.name))).json();
    const rows = j.data?.rows || [];
    const hit = rows.find(r => r.patient_name === V.name) || rows[0];
    if(!hit) return false;
    V.case_ref = hit.case_ref;
    SX_SHARED.forEach(k => { if(hit.data?.[k] && !V[k]) V[k] = hit.data[k]; });
    if(dtT.resume) await sxResume(V);
    return true;
  }catch(e){ return false; }
}

function sxForm(code, sub, label, title, spec, extra = {}){
  sxBuild(code, sub, label, title, [...SX_ID, ...(code === 'NMC-SUR-01' ? [] : [['t', 'case_ref', 'Case reference (NMC-SUR-01 ref)']]), ...spec], {afterPick: sxCarry, ...extra});
}

// all = the complete spec (identification part included). extra.body = options for sxBody; the rest is merged into the template.
function sxBuild(code, sub, label, title, all, extra = {}){
  const {body: bodyOpt, ...tplExtra} = extra;
  const fields = all.flatMap(sxFields);
  const tables = fields.filter(f => f.type === 'rows');
  DT_TEMPLATES[code.toLowerCase().replace(/-/g, '_')] = {
    sub, label, title, size: 12, fields, ...tplExtra,
    body: sxBody(code, all, bodyOpt),
    init: V => {
      all.filter(i => i[0] === 'r' && Array.isArray(i[4])).forEach(i => { V[i[1]] = i[4].map(p => ({...tables.find(f => f.key === i[1]).newRow(), [i[3][0][0]]: p})); });
      all.filter(i => i[0] === 'r' && typeof i[4] === 'number').forEach(i => { V[i[1]] = Array.from({length: i[4]}, () => tables.find(f => f.key === i[1]).newRow()); });
    },
  };
}

// ============================ SURGERY — BEFORE ============================
sxForm('NMC-SUR-01', 'case-cover', 'Surgical patient file / case cover', 'SURGICAL PATIENT FILE / PERIOPERATIVE CASE COVER', [
  ['S', 'CASE DETAILS'],
  ['d', 'admit_at', 'Date / time of admission'], ['t', 'referrer', 'Referring clinician'], ['t', 'surgeon', 'Operating surgeon'], ['t', 'asst', 'Assistant surgeon'],
  ['t', 'anaesthetist', 'Anaesthesia provider'], ['t', 'scrub', 'Scrub nurse'], ['t', 'circulating', 'Circulating nurse'], ['t', 'theatre', 'Theatre / room'],
  ['s', 'priority', 'Priority (elective/urgent/emergency)', ['Elective', 'Urgent', 'Emergency']], ['t', 'procedure', 'Planned procedure'], ['t', 'diagnosis', 'Diagnosis / indication'],
  ['t', 'site', 'Planned surgical site / side'], ['s', 'asa', 'ASA classification (by anaesthesia team)', SX_ASA],
  ['t', 'blood_group', 'Blood group / blood availability'], ['t', 'destination', 'Planned destination after surgery'],
  ['c', 'ready', 'Readiness checks', ['Identity verified using two identifiers', 'Patient file and investigations available', 'Allergy status reviewed', 'Procedure and site match booking',
    'Preoperative assessment completed', 'Surgical consent signed and valid', 'Anaesthesia consent signed and valid', 'Blood availability assessed if indicated', 'Implants / special equipment arranged if indicated']],
  ['S', 'KEY CLINICAL ALERTS'],
  ['t', 'alert_allergy', 'Known allergies and reaction'], ['t', 'anticoag', 'Anticoagulants / antiplatelets (drug and last dose)'], ['t', 'comorbid', 'Relevant comorbidities'],
  ['t', 'infection', 'Infection / isolation status'], ['t', 'implants', 'Implants / devices'], ['t', 'directive', 'Advance directive / special communication needs'],
  ['T', 'plan', 'Preoperative plan / special instructions'],
  ['c', 'complete', 'Document completeness', ['Surgical assessment', 'Surgical consent', 'Anaesthesia assessment', 'Anaesthesia consent', 'WHO checklist', 'Operation note', 'Anaesthesia record',
    'Count record', 'Specimen record (if applicable)', 'PACU record', 'Handover records', 'Discharge / follow-up']],
  ['sig', ['Admission nurse', 'Responsible surgeon']],
]);

sxForm('NMC-SUR-02', 'preop-assessment', 'Pre-operative surgical assessment', 'PREOPERATIVE SURGICAL ASSESSMENT & READINESS', [
  ['S', 'HISTORY AND EXAMINATION'],
  ['t', 'indication', 'Presenting problem / indication'], ['t', 'history', 'Relevant medical history'], ['t', 'prev_surgery', 'Previous surgery / anaesthesia (and any problems)'],
  ['t', 'meds', 'Current medication'], ['t', 'anticoag', 'Anticoagulants / antiplatelets / insulin / SGLT2 inhibitors — last dose'], ['t', 'allergy_detail', 'Drug / latex / antiseptic allergies'],
  ['t', 'social', 'Family / social history relevant to care'], ['t', 'fasting', 'Fasting status and last oral intake'], ['t', 'vitals', 'Baseline vital signs (BP, HR, RR, SpO2, Temp)'],
  ['t', 'wt_ht', 'Weight / height (if relevant)'], ['t', 'pregnancy', 'Pregnancy possibility / status (if relevant)'],
  ['T', 'exam', 'Focused examination and relevant findings'],
  ['T', 'investigations', 'Investigations reviewed (laboratory, imaging, ECG and other)'],
  ['S', 'RISK & PLANNING'],
  ['s', 'asa', 'ASA class (add E if emergency)', SX_ASA], ['t', 'vte_score', 'VTE risk tool / score and prophylaxis plan'], ['t', 'abx_plan', 'Antibiotic prophylaxis plan (agent, timing)'],
  ['c', 'risk', 'Risk checks', ['Surgical site and side verified; site marked by operating surgeon where applicable', 'Risk of bleeding assessed', 'VTE risk assessed and prophylaxis plan documented',
    'Infection risk assessed / prophylaxis plan documented', 'Pressure injury risk assessed', 'Diabetes / glucose plan documented if relevant', 'Implant / prosthesis plan documented if relevant',
    'Postoperative destination and level of care planned', 'Need for interpreter / chaperone / support identified']],
  ['t', 'procedure', 'Proposed procedure'], ['t', 'benefits', 'Expected benefits'], ['t', 'risks', 'Material risks discussed'], ['t', 'alternatives', 'Alternatives discussed'],
  ['t', 'postop_care', 'Expected postoperative care'], ['t', 'optimisation', 'Required consultations / optimisation'],
  ['T', 'decision', 'Clinical decision, outstanding issues and plan (including reasons to defer)'],
  ['sig', ['Assessing clinician', 'Patient / representative acknowledgement']],
]);

sxForm('NMC-SUR-03', 'surgical-consent', 'Informed consent for surgery', 'INFORMED CONSENT FOR SURGERY / PROCEDURE', [
  ['S', 'PROCEDURE INFORMATION'],
  ['t', 'diagnosis', 'Diagnosis / condition'], ['t', 'procedure', 'Proposed operation / procedure (written in full, no abbreviations)'], ['t', 'site', 'Anatomical site and side'],
  ['t', 'surgeon', 'Name of surgeon / operator'], ['t', 'timing', 'Date and expected timing'], ['t', 'interpreter', 'Interpreter name / language (if used)'],
  ['S', 'CONSENT DISCUSSION — INDIVIDUALISED DETAILS'],
  ['T', 'benefits', 'Purpose and expected benefits explained'], ['T', 'risks', 'Material risks and possible complications discussed (specific to this patient / procedure)'],
  ['T', 'alternatives', 'Reasonable alternatives, including no procedure, and their risks explained'], ['T', 'recovery', 'Expected recovery, postoperative restrictions and possible further treatment explained'],
  ['c', 'checks', '', ['Patient had opportunity to ask questions', 'Patient confirms information was understood', 'Need for blood / blood products discussed where relevant',
    'Possibility of additional / unforeseen procedure explained, with limits of authorisation clearly documented', 'Consent is voluntary and may be withdrawn before the procedure',
    'Consent obtained before sedation / premedication, with the patient able to decide', 'Consent form completed in full, without blank fields']],
  ['S', 'DECLARATION'],
  ['note', 'I confirm that the nature, purpose, expected benefits, material risks, reasonable alternatives and expected recovery of the proposed procedure have been explained to me in a language I understand. I have had an opportunity to ask questions. I understand that I may refuse or withdraw consent, subject to the clinical circumstances and applicable law.'],
  ['t', 'signed_by', 'Patient full name'], ['t', 'signature', 'Patient signature / thumbprint'], ['d', 'signed_at', 'Date and time'],
  ['t', 'rep', 'Representative name and relationship (if applicable)'], ['t', 'rep_basis', 'Legal basis / reason representative signs'], ['t', 'interp_sign', 'Interpreter name and signature'],
  ['sig', ['Surgeon obtaining consent', 'Witness (if required)']],
  ['note', 'Consent must be obtained by an appropriately qualified professional with adequate knowledge of the proposed procedure. A signature alone does not replace a meaningful discussion. Record any limits, conditions or refusal.'],
]);

sxForm('NMC-SUR-04', 'consent-refusal', 'Refusal / withdrawal of consent', 'REFUSAL OR WITHDRAWAL OF CONSENT', [
  ['S', 'DETAILS'],
  ['t', 'procedure', 'Procedure / treatment declined or withdrawn'], ['d', 'declined_at', 'Date and time'], ['t', 'decided_by', 'Decision made by (patient / representative)'],
  ['t', 'capacity', 'Capacity / authority assessment'], ['t', 'interpreter', 'Interpreter / support person'],
  ['T', 'info', 'Information provided about proposed treatment and expected benefits'], ['T', 'risks', 'Risks of refusal / delay and possible consequences explained'],
  ['T', 'alternatives', 'Alternatives offered and patient questions / concerns'],
  ['t', 'decision', 'Patient decision'], ['t', 'reason', 'Reason stated (optional)'], ['t', 'safety_plan', 'Immediate safety plan'], ['t', 'notified', 'Clinician notified'],
  ['sig', ['Patient / representative', 'Clinician', 'Witness / interpreter']],
]);

sxForm('NMC-SUR-05', 'who-checklist', 'WHO Surgical Safety Checklist', 'WHO SURGICAL SAFETY CHECKLIST', [
  ['note', 'Use as a team pause. Complete each phase at the correct time. Record N/A only where genuinely not applicable. This locally formatted template is based on the WHO checklist; it does not reproduce the WHO logo.'],
  ['S', '1. SIGN IN — BEFORE INDUCTION OF ANAESTHESIA'],
  ['t', 'in_coordinator', 'Checklist coordinator'], ['m', 'in_time', 'Time completed'], ['t', 'in_anaes', 'Anaesthesia professional'], ['t', 'in_nurse', 'Nurse present'],
  ['c', 'sign_in', '', ['Patient confirms identity, procedure, site and consent', 'Site marked / not applicable and visible after positioning', 'Anaesthesia machine and medication safety check complete',
    'Pulse oximeter attached and functioning', 'Known allergy checked and communicated', 'Difficult airway / aspiration risk assessed; equipment and help available if needed',
    'Risk of major blood loss assessed; access, fluids and blood plan ready if indicated', 'Relevant patient-specific concerns communicated']],
  ['t', 'in_allergy', 'Allergy details'], ['t', 'in_airway', 'Airway / aspiration plan'], ['t', 'in_blood', 'Blood loss / access plan'], ['t', 'in_concern', 'Outstanding concern / action'],
  ['S', '2. TIME OUT — BEFORE SKIN INCISION'],
  ['m', 'to_time', 'Time completed'], ['t', 'surgeon', 'Surgeon'], ['t', 'anaesthetist', 'Anaesthesia professional'], ['t', 'to_nurse', 'Scrub / circulating nurse'],
  ['c', 'time_out', '', ['All team members introduce themselves by name and role', 'Team verbally confirms patient identity, procedure, site and side', 'Site marking and positioning reconfirmed',
    'Antibiotic prophylaxis given within indicated time window or not applicable; agent/time recorded', 'Essential imaging displayed and correct',
    'Sterility and instrument indicators confirmed', 'Equipment concerns identified and resolved / plan agreed', 'Surgeon reviews critical steps, duration and anticipated blood loss',
    'Anaesthesia team reviews patient-specific concerns', 'Nursing team confirms sterility, equipment and count plan', 'VTE prophylaxis plan confirmed where indicated']],
  ['t', 'to_abx', 'Antibiotic / dose / time'], ['t', 'to_blood', 'Anticipated blood loss'], ['t', 'to_critical', 'Critical steps / special equipment'], ['t', 'to_concern', 'Unresolved concern and decision'],
  ['S', '3. SIGN OUT — BEFORE PATIENT LEAVES OPERATING ROOM'],
  ['m', 'out_time', 'Time completed'], ['t', 'out_coordinator', 'Checklist coordinator'], ['t', 'destination', 'Destination (PACU / ICU / ward / other)'],
  ['c', 'sign_out', '', ['Procedure name recorded and verbally confirmed', 'Instrument count correct / discrepancy escalated', 'Sponge count correct / discrepancy escalated',
    'Needle count correct / discrepancy escalated', 'Specimens labelled aloud with patient identifiers and destination', 'Equipment problems identified and reported',
    'Wound classification / dressing / drain details communicated', 'Key surgical concerns and postoperative plan reviewed', 'Anaesthesia concerns and airway / analgesia plan reviewed',
    'Recovery destination and monitoring needs agreed']],
  ['t', 'out_count', 'Count status / action'], ['t', 'out_specimen', 'Specimen details'], ['t', 'out_equipment', 'Equipment issue / incident reference'], ['t', 'out_plan', 'Postoperative concerns / plan'],
  ['sig', ['Surgeon', 'Anaesthesia professional', 'Scrub / circulating nurse', 'Checklist coordinator']],
  ['note', 'Based on WHO Surgical Safety Checklist, © World Health Organization 2009. All rights reserved. This adapted form should not display the WHO emblem. See WHO Safe Surgery: Tool and Resources for reproduction and adaptation guidance.'],
], {resume: true});

// ============================ SURGERY — DURING ============================
sxForm('NMC-SUR-06', 'operation-note', 'Operation note', 'SURGICAL OPERATION NOTE / PROCEDURE PROTOCOL', [
  ['D', 'op_date', 'Date'], ['m', 'knife', 'Knife-to-skin time'], ['m', 'op_start', 'Procedure start time'], ['m', 'op_end', 'Procedure end time'],
  ['t', 'surgeon', 'Surgeon'], ['t', 'assistants', 'Assistant(s)'], ['t', 'anaesthetist', 'Anaesthesia provider'],
  ['s', 'anaes_type', 'Anaesthesia type', ['General', 'Spinal', 'Epidural', 'Regional block', 'Local', 'Sedation']],
  ['t', 'pre_dx', 'Preoperative diagnosis'], ['t', 'post_dx', 'Postoperative diagnosis'], ['t', 'procedure', 'Procedure performed'], ['t', 'site', 'Site / side'],
  ['s', 'wound_class', 'Wound classification', ['I – Clean', 'II – Clean-contaminated', 'III – Contaminated', 'IV – Dirty / infected']],
  ['t', 'position', 'Patient position'], ['t', 'skin_prep', 'Skin preparation / antibiotic prophylaxis (agent, time)'],
  ['T', 'indication', 'Indication for surgery and relevant findings'], ['T', 'findings', 'Operative findings (including normal and abnormal findings)'],
  ['T', 'description', 'Procedure description — step by step, including approach and key techniques'],
  ['t', 'ebl', 'Estimated blood loss'], ['t', 'fluids', 'Fluids / blood products (refer to anaesthesia record)'], ['t', 'specimens', 'Specimens taken and destination'],
  ['t', 'implants', 'Implants / prostheses (type, size, lot / serial no.)'], ['t', 'drains', 'Drains / packing'], ['t', 'complications', 'Complications (or none)'],
  ['t', 'counts', 'Counts confirmed / exception reference'],
  ['T', 'closure', 'Closure details, dressing, drain instructions and immediate postoperative condition'],
  ['T', 'orders', 'Postoperative orders: observations, analgesia, antibiotics if indicated, diet, mobilisation, wound care, VTE plan, investigations and review'],
  ['sig', ['Operating surgeon', 'Assistant / recorder']],
]);

const sxTqMin = V => {
  const m = t => { const [h, n] = String(t || '').split(':').map(Number); return isNaN(h) || isNaN(n) ? null : h * 60 + n; };
  const a = m(V.tq_on), b = m(V.tq_off);
  V.tq_min = a != null && b != null && b >= a ? (b - a) + ' min' : '';
};
sxForm('NMC-SUR-07', 'surgical-nursing', 'Surgical nursing record', 'SURGICAL NURSING RECORD — PREOPERATIVE, INTRAOPERATIVE & POSTOPERATIVE', [
  ['S', 'PREOPERATIVE NURSING CHECK'],
  ['c', 'pre', '', ['Patient received and identified with two identifiers', 'Procedure, site and side checked against consent and booking', 'Consent present; questions / concerns escalated',
    'Allergy band / alerts checked', 'Fasting status documented', 'Baseline observations recorded', 'Jewellery, dentures, prostheses and valuables managed per policy',
    'Skin preparation and hair removal per policy (clippers, not razors)', 'VTE / pressure injury prevention plan checked', 'Preoperative checklist and investigations reviewed']],
  ['t', 'received_from', 'Received from / time'], ['t', 'pre_vitals', 'Baseline BP / HR / RR / SpO2 / Temp'], ['t', 'skin', 'Skin condition'],
  ['t', 'valuables', 'Valuables / belongings disposition'], ['t', 'pre_med', 'Preoperative medication and time'],
  ['S', 'INTRAOPERATIVE NURSING RECORD'],
  ['t', 'in_theatre', 'Patient in theatre / time'], ['t', 'position', 'Position and supports (pressure points padded)'], ['t', 'skin_prep', 'Skin preparation / agent'],
  ['t', 'abx', 'Antibiotic prophylaxis / time'], ['t', 'diathermy', 'Diathermy plate site / skin check before and after'], ['t', 'warming', 'Warming measures / temperature'],
  ['t', 'tq_limb', 'Tourniquet: limb / site'], ['t', 'tq_pressure', 'Tourniquet pressure'], ['m', 'tq_on', 'Tourniquet inflated at'], ['m', 'tq_off', 'Tourniquet deflated at'],
  ['calc', 'tq_min', 'Tourniquet time (auto)'], ['t', 'implants', 'Implant details / traceability'],
  ['t', 'counts_ref', 'Counts: see NMC-SUR-08'], ['t', 'specimen_ref', 'Specimen: see NMC-SUR-09'],
  ['T', 'events', 'Intraoperative events, nursing interventions and communication'],
  ['S', 'POSTOPERATIVE NURSING RECORD'],
  ['t', 'out_theatre', 'Patient out of theatre / time'], ['t', 'destination', 'Destination'], ['t', 'airway', 'Airway / oxygen support on transfer'], ['t', 'dressing', 'Dressing / wound status'],
  ['t', 'drains', 'Drains / tubes / lines'], ['t', 'pain_nausea', 'Pain / nausea status'], ['t', 'last_obs', 'Last observations'], ['t', 'receiver', 'Handover receiver'],
  ['T', 'post_obs', 'Postoperative nursing observations and interventions'],
  ['sig', ['Pre-op nurse', 'Scrub nurse', 'Circulating nurse', 'Receiving nurse']],
], {calc: sxTqMin});

sxForm('NMC-SUR-08', 'counts', 'Instrument, sponge and needle count', 'INSTRUMENT, SPONGE AND NEEDLE COUNT RECORD', [
  ['t', 'procedure', 'Procedure'], ['t', 'count_policy', 'Count policy / applicable count'], ['t', 'scrub', 'Scrub nurse'], ['t', 'circulating', 'Circulating nurse'], ['m', 'count_start', 'Count started at'],
  ['r', 'counts', 'Counts', [['cat', 'Item category'], ['initial', 'Initial count'], ['additional', 'Additional items'], ['cavity', 'Cavity / deep-wound closure count'], ['final', 'Final count performed before closure / completion'], ['notes', 'Reconciliation / notes']],
    ['Sponges / swabs', 'Needles', 'Instruments', 'Sharps (blades etc.)', 'Other countable items']],
  ['c', 'checks', '', ['Initial count performed and verbally confirmed', 'Additional items recorded when added', 'Count before closure of a cavity / deep wound performed',
    'Final count performed before skin closure / completion', 'Relief count performed at every change of scrub or circulating nurse', 'Counts verbally confirmed to surgeon',
    'Count discrepancy escalated immediately', 'Required search / imaging / escalation completed and documented', 'Final status communicated at sign-out']],
  ['t', 'relief', 'Relief count: who handed over / took over, time'],
  ['T', 'discrepancy', 'If discrepancy: item, actions, people notified, imaging / search, outcome and incident reference'],
  ['sig', ['Scrub nurse', 'Circulating nurse', 'Surgeon acknowledgement']],
]);

sxForm('NMC-SUR-09', 'specimen', 'Specimen / pathology request', 'SURGICAL SPECIMEN / PATHOLOGY REQUEST AND TRACKING', [
  ['d', 'specimen_at', 'Specimen date and time'], ['t', 'procedure', 'Procedure'], ['t', 'surgeon', 'Surgeon'], ['t', 'collector', 'Specimen collector'], ['t', 'lab', 'Receiving laboratory'],
  ['t', 'clinical_info', 'Clinical details / suspected diagnosis'],
  ['r', 'specimens', 'Specimens', [['no', 'Specimen no.'], ['name', 'Exact specimen name / site'], ['side', 'Laterality / orientation'], ['container', 'Container / fixative'], ['tests', 'Tests requested']], 4],
  ['c', 'checks', '', ['Specimen label checked against patient identifiers', 'Specimen identity read aloud and confirmed', 'Orientation / margins / special handling documented',
    'Container and fixative appropriate per laboratory protocol (e.g. 10% neutral buffered formalin, adequate volume)', 'Fresh specimen (frozen section / culture) sent immediately without fixative where required',
    'Request form complete', 'Specimen handed to authorised person and receipt documented']],
  ['t', 'special', 'Special handling / urgent result required'], ['t', 'receiver', 'Person receiving specimen'], ['d', 'received_at', 'Date / time received'],
  ['t', 'accession', 'Laboratory accession number'], ['t', 'followup', 'Result follow-up responsible clinician'],
  ['sig', ['Person labelling', 'Person dispatching', 'Person receiving']],
]);

// ============================ ANAESTHESIA ============================
sxForm('NMC-ANA-01', 'anaesthesia-consent', 'Consent for anaesthesia', 'CONSENT FOR ANAESTHESIA', [
  ['t', 'procedure', 'Planned procedure'], ['t', 'technique', 'Proposed anaesthesia technique'], ['t', 'anaesthetist', 'Anaesthesia provider'],
  ['d', 'discussed_at', 'Date / time of discussion'], ['t', 'interpreter', 'Interpreter / language'],
  ['T', 'explanation', 'Explanation of proposed anaesthesia, purpose and expected benefits'],
  ['c', 'risks_discussed', 'Risks discussed (tick those discussed)', ['Sore throat / hoarseness', 'Dental or lip injury', 'Nausea and vomiting', 'Aspiration of stomach contents', 'Awareness under general anaesthesia',
    'Allergic reaction / anaphylaxis', 'Nerve injury', 'Heart and lung complications', 'Post-spinal headache / failed or patchy block', 'Local anaesthetic toxicity', 'Need for postoperative ventilation / ICU', 'Rare risk of death']],
  ['T', 'risks', 'Individualised material risks discussed (including relevant airway, respiratory, cardiovascular, neurological, dental, allergic, nausea/vomiting, awareness and other risks as applicable)'],
  ['T', 'alternatives', 'Alternatives, including regional / local / sedation / general techniques where appropriate, and risks explained'],
  ['T', 'blood_icu', 'Blood products / invasive monitoring / postoperative ventilation or higher-level care discussed if relevant'],
  ['c', 'checks', '', ['Patient had opportunity to ask questions', 'Patient understands and voluntarily agrees', 'Patient informed that plan may change for safety and clinical reasons',
    'Patient understands right to refuse / withdraw before anaesthesia, subject to applicable circumstances']],
  ['t', 'signed_by', 'Patient name'], ['t', 'signature', 'Patient signature / thumbprint'], ['d', 'signed_at', 'Date and time'],
  ['t', 'rep', 'Representative / legal basis if applicable'], ['t', 'interp_sign', 'Interpreter name and signature'],
  ['sig', ['Anaesthesia provider obtaining consent', 'Witness']],
]);

sxForm('NMC-ANA-02', 'pre-anaesthesia', 'Pre-anaesthesia assessment', 'PRE-ANAESTHESIA ASSESSMENT / PREOPERATIVE VISIT', [
  ['d', 'assessed_at', 'Assessment date / time'], ['t', 'anaesthetist', 'Anaesthesia provider'], ['t', 'procedure', 'Planned procedure'],
  ['s', 'priority', 'Urgency', ['Elective', 'Urgent', 'Emergency']], ['s', 'asa', 'ASA physical status (add E if emergency)', SX_ASA], ['t', 'wt_ht', 'Height / weight'],
  ['note', 'Fasting reference (ASA / ESA): clear fluids 2 h; breast milk 4 h; formula or light meal 6 h; fatty / heavy meal 8 h. Facility policy prevails.'],
  ['t', 'fasting_solids', 'Fasting: solids / light meal — last intake time'], ['t', 'fasting_fluids', 'Fasting: clear fluids — last intake time'],
  ['t', 'prev_anaes', 'Previous anaesthesia problems'], ['t', 'family_anaes', 'Family history of anaesthesia complications (malignant hyperthermia, pseudocholinesterase)'],
  ['S', 'SYSTEM REVIEW & EXAMINATION'],
  ['t', 'cvs', 'Cardiovascular (incl. functional capacity ≥ 4 METs)'], ['t', 'resp', 'Respiratory (incl. smoking, asthma / COPD, OSA)'],
  ['s', 'mallampati', 'Mallampati class', ['I', 'II', 'III', 'IV']], ['t', 'mouth', 'Mouth opening / thyromental distance'], ['t', 'neck', 'Neck extension / dentition'],
  ['s', 'difficult_airway', 'Anticipated difficult airway', ['No', 'Possible', 'Yes']], ['t', 'neuro', 'Neurological'], ['t', 'renal_hepatic', 'Renal / hepatic'],
  ['t', 'endocrine', 'Endocrine / diabetes'], ['t', 'pregnancy', 'Pregnancy status / LMP if relevant'], ['t', 'meds', 'Current medications / last doses'],
  ['t', 'anticoag', 'Anticoagulant / antiplatelet — drug and time of last dose'], ['t', 'allergy_detail', 'Allergies and reactions'], ['t', 'investigations', 'Relevant investigations'],
  ['T', 'airway_plan', 'Airway plan and anticipated difficulty / backup plan'], ['T', 'plan', 'Anaesthetic plan, alternatives and risk discussion'],
  ['t', 'access', 'Vascular access plan'], ['t', 'monitoring', 'Monitoring plan'], ['t', 'analgesia', 'Analgesia plan'],
  ['c', 'apfel', 'PONV risk (Apfel score — tick those present)', ['Female sex', 'Non-smoker', 'History of PONV or motion sickness', 'Postoperative opioids expected']],
  ['calc', 'apfel_score', 'Apfel score (0–4, auto)'], ['calc', 'apfel_risk', 'Approx. PONV risk (auto)'], ['t', 'ponv_plan', 'PONV prophylaxis plan'],
  ['t', 'blood_plan', 'Blood / fluid plan'], ['t', 'destination', 'Postoperative destination'],
  ['c', 'checks', '', ['Anaesthesia consent completed', 'Surgical consent checked', 'Fasting status reviewed', 'Medication instructions reviewed',
    'Equipment / blood / postoperative bed arranged as indicated', 'Patient questions answered and optimisation plan documented']],
  ['sig', ['Anaesthesia provider', 'Patient acknowledgement']],
], {calc: V => {
  const n = (V.apfel || []).length;
  V.apfel_score = String(n);
  V.apfel_risk = ['≈10%', '≈20%', '≈40%', '≈60%', '≈80%'][n];
}});

sxForm('NMC-ANA-03', 'anaesthesia-record', 'Intra-operative anaesthesia record', 'INTRAOPERATIVE ANAESTHESIA RECORD', [
  ['t', 'anaesthetist', 'Anaesthesia provider'], ['t', 'procedure', 'Procedure'], ['s', 'asa', 'ASA class', SX_ASA], ['t', 'technique', 'Anaesthesia technique'],
  ['m', 'an_start', 'Anaesthesia start time'], ['m', 'op_start', 'Procedure start time'], ['m', 'op_end', 'Procedure end time'], ['m', 'an_end', 'Anaesthesia end time'],
  ['c', 'prep', 'Pre-induction', ['Machine and emergency equipment checked', 'Standard monitoring applied (ECG, NIBP, SpO2, EtCO2 for GA)', 'Fasting and consent confirmed', 'Pressure points padded; eyes protected', 'Patient warming applied']],
  ['t', 'airway_device', 'Airway device / size / depth at teeth'], ['t', 'airway_attempts', 'Airway attempts / laryngoscopy grade (Cormack–Lehane) / difficulty'], ['t', 'access', 'Vascular access'], ['t', 'position', 'Patient position'],
  ['S', 'MONITORING OBSERVATIONS'],
  ['note', 'Record at the facility-approved interval (at least every 5 minutes) and whenever clinically indicated. Include units and identify any intervention.'],
  ['r', 'obs', 'Observations', [['time', 'Time'], ['bp', 'BP'], ['hr', 'HR'], ['spo2', 'SpO₂'], ['etco2', 'EtCO₂'], ['temp', 'Temp'], ['rr', 'RR / airway'], ['events', 'Events / action']], 6],
  ['S', 'ANAESTHESIA EVENTS'],
  ['t', 'induction', 'Induction agents / time'], ['t', 'airway_mgmt', 'Airway management'], ['t', 'maintenance', 'Maintenance technique'], ['t', 'regional', 'Regional block / local anaesthetic details'],
  ['t', 'ventilation', 'Ventilation / oxygen'], ['t', 'fluids', 'Fluids / blood products'], ['t', 'urine', 'Urine output'], ['t', 'ebl', 'Estimated blood loss'], ['t', 'analgesia', 'Analgesia'],
  ['t', 'antiemetics', 'Antiemetics'], ['t', 'abx', 'Antibiotics if administered (agent / time)'], ['t', 'reversal', 'Neuromuscular blockade reversal / TOF ratio before extubation'],
  ['t', 'complications', 'Complications / interventions'], ['T', 'narrative', 'Narrative record, response to interventions and significant events'],
  ['t', 'end_condition', 'Condition at end of case'], ['t', 'airway_transfer', 'Airway status on transfer'], ['t', 'oxygen', 'Oxygen / support required'], ['t', 'destination', 'Destination'],
  ['sig', ['Anaesthesia provider', 'Anaesthesia assistant / recorder']],
]);

sxForm('NMC-ANA-04', 'anaesthesia-drugs', 'Anaesthesia medication and fluid record', 'ANAESTHESIA MEDICATION AND FLUID RECORD', [
  ['r', 'drugs', 'Medications and fluids', [['time', 'Time'], ['drug', 'Medication / fluid'], ['dose', 'Dose / concentration'], ['route', 'Route'], ['site', 'Administration site / rate'], ['by', 'Given by'], ['remarks', 'Response / remarks']], 8],
  ['S', 'FLUID BALANCE'],
  ['t', 'crystalloid', 'Crystalloid / colloid type and total'], ['t', 'blood', 'Blood products and units'], ['t', 'ebl', 'Estimated blood loss'], ['t', 'urine', 'Urine output'],
  ['t', 'other_loss', 'Other losses'], ['t', 'balance', 'Net balance / calculation'],
  ['note', 'Record allergies, high-alert medications, dose calculations, concentrations, infusion rates, start / stop times and independent checks according to facility medication policy. Label every syringe.'],
  ['sig', ['Administering clinician', 'Independent checker (if required)']],
], {size: 11});

sxForm('NMC-ANA-05', 'theatre-pacu-handover', 'Theatre → PACU handover', 'OPERATING THEATRE TO PACU HANDOVER', [
  ['t', 'procedure', 'Procedure'], ['d', 'handover_at', 'Date / time'], ['t', 'surgeon', 'Sending surgeon'], ['t', 'anaesthetist', 'Anaesthesia provider'], ['t', 'pacu_nurse', 'Receiving PACU nurse'],
  ['c', 'checks', '', ['Patient identity and procedure confirmed', 'Surgical findings and procedure summary communicated', 'Anaesthesia technique and airway details communicated',
    'Allergies and relevant history communicated', 'Intraoperative events / complications communicated', 'Estimated blood loss and fluids / blood products communicated',
    'Medication administered and next due times communicated', 'Analgesia / antiemetic plan communicated', 'Wound, drains, catheters and lines checked', 'Observations and oxygen / airway support communicated',
    'Investigations / pending results communicated', 'Postoperative orders and escalation criteria communicated']],
  ['T', 'concerns', 'Outstanding concerns, actions and contingency plan'],
  ['t', 'vitals', 'Latest vital signs and time'], ['t', 'pain', 'Pain score / treatment'], ['t', 'consciousness', 'Consciousness / airway status'], ['t', 'readback', 'Receiving PACU nurse read-back / acceptance time'],
  ['sig', ['Anaesthesia provider handing over', 'Surgeon (if required)', 'PACU receiving nurse']],
]);

// ============================ PACU ============================
sxForm('NMC-PACU-01', 'pacu-observations', 'PACU observation chart', 'POST-ANAESTHESIA CARE UNIT (PACU) OBSERVATION CHART', [
  ['d', 'arrival', 'Arrival date / time'], ['t', 'anaesthetist', 'Anaesthesia provider'], ['t', 'pacu_nurse', 'PACU nurse'], ['t', 'procedure', 'Procedure'], ['t', 'technique', 'Anaesthesia technique'],
  ['t', 'airway', 'Airway on arrival'], ['t', 'oxygen', 'Oxygen / device / flow'], ['t', 'iv', 'IV access / fluids'], ['t', 'wound', 'Wound / drains'],
  ['r', 'obs', 'Observations (15-minute intervals, or per facility policy)', [['time', 'Time'], ['bp', 'BP'], ['hr', 'HR'], ['rr', 'RR'], ['spo2', 'SpO₂'], ['temp', 'Temp'], ['avpu', 'Consciousness (AVPU / sedation)'], ['pain', 'Pain 0–10'], ['notes', 'Intervention / notes']], 6],
  ['c', 'assessment', 'Focused PACU assessment', ['Airway patent / intervention documented', 'Breathing and oxygenation assessed', 'Circulation / bleeding assessed', 'Consciousness / orientation assessed',
    'Pain assessed and treated', 'Nausea / vomiting assessed and treated', 'Temperature / shivering assessed', 'Wound / drains / output assessed', 'Neuromuscular recovery assessed if relevant',
    'Urine output / fluid balance assessed if relevant', 'Complications escalated and documented']],
  ['T', 'events', 'Events, treatments, response and clinician notifications'],
  ['sig', ['PACU nurse', 'Anaesthesia provider review']],
], {size: 11});

const sxAldrete = {
  ald_act: ['Activity', ['2 – Moves all four limbs on command', '1 – Moves two limbs', '0 – Cannot move']],
  ald_resp: ['Respiration', ['2 – Breathes deeply and coughs freely', '1 – Dyspnoea / limited breathing', '0 – Apnoeic']],
  ald_circ: ['Circulation (BP vs pre-anaesthetic)', ['2 – Within 20%', '1 – 20–49% different', '0 – 50% or more different']],
  ald_cons: ['Consciousness', ['2 – Fully awake', '1 – Rousable on calling', '0 – Not responding']],
  ald_spo2: ['Oxygen saturation', ['2 – > 92% on room air', '1 – Needs oxygen to keep > 90%', '0 – < 90% even with oxygen']],
};
sxForm('NMC-PACU-02', 'pacu-recovery', 'PACU pain, nausea and recovery', 'PACU PAIN, NAUSEA AND RECOVERY ASSESSMENT', [
  ['d', 'assessed_at', 'Date / time'], ['t', 'pain_scale', 'Pain scale used (0–10 / other)'], ['t', 'pain_rest', 'Pain at rest'], ['t', 'pain_move', 'Pain on movement'],
  ['t', 'nausea', 'Nausea score / vomiting'], ['t', 'sedation', 'Sedation / consciousness score used'],
  ['S', 'RECOVERY SCORE — MODIFIED ALDRETE'],
  ...Object.entries(sxAldrete).map(([k, [l, o]]) => ['s', k, l, o]),
  ['calc', 'ald_total', 'Total score (auto, max 10)'],
  ['note', 'A total of 9 or more (with no single item at 0) is the usual threshold for discharge from PACU; the approved facility threshold prevails.'],
  ['S', 'ASSESSMENT & INTERVENTION'],
  ['t', 'pain_loc', 'Pain location / character'], ['t', 'analgesic', 'Analgesic administered / dose / route / time'], ['t', 'antiemetic', 'Antiemetic administered / dose / route / time'],
  ['t', 'other', 'Other intervention'], ['m', 'reassess', 'Reassessment time'], ['T', 'response', 'Response to treatment / adverse effects'],
  ['c', 'checks', 'Discharge readiness', ['Pain acceptable to patient or escalation plan documented', 'Nausea / vomiting controlled or escalation plan documented', 'Recovery score meets approved discharge threshold',
    'Airway and breathing stable', 'Circulation stable', 'Bleeding controlled', 'Temperature acceptable / plan documented', 'Responsible anaesthesia professional has reviewed discharge readiness']],
  ['t', 'decision', 'PACU discharge decision'], ['m', 'decision_time', 'Time'], ['t', 'destination', 'Destination'],
  ['sig', ['PACU nurse', 'Authorising anaesthesia provider']],
], {calc: V => {
  const keys = Object.keys(sxAldrete), got = keys.filter(k => V[k]);
  V.ald_total = got.length ? String(got.reduce((s, k) => s + parseInt(V[k], 10), 0)) + (got.length < keys.length ? ' (incomplete)' : '') : '';
}});

sxForm('NMC-PACU-03', 'pacu-ward-handover', 'PACU → ward handover', 'PACU TO WARD / INPATIENT HANDOVER', [
  ['t', 'procedure', 'Procedure'], ['d', 'transfer_at', 'Transfer date / time'], ['t', 'sender', 'Sending PACU nurse'], ['t', 'receiving_ward', 'Receiving ward / unit'], ['t', 'receiver', 'Receiving nurse'],
  ['c', 'checks', '', ['Identity and procedure confirmed', 'Post-anaesthesia recovery status communicated', 'Latest observations and trends communicated', 'Airway / oxygen needs communicated',
    'Pain score and analgesia plan communicated', 'Nausea / vomiting and treatment communicated', 'Wound / dressing / drains / catheter communicated', 'IV fluids / lines / medication communicated',
    'Blood loss / transfusion communicated', 'Mobility / falls / pressure injury precautions communicated', 'Diet / oral intake instructions communicated', 'Pending investigations / results communicated',
    'Postoperative orders and next observation schedule communicated', 'Red flags and escalation / contact instructions communicated']],
  ['t', 'vitals', 'Latest vital signs / time'], ['t', 'analgesia', 'Last analgesia / next due'], ['t', 'oxygen', 'Oxygen order / target if prescribed'], ['t', 'tasks', 'Outstanding tasks'],
  ['t', 'escalation', 'Escalation criteria'], ['d', 'accepted_at', 'Date / time accepted'],
  ['sig', ['PACU nurse handing over', 'Ward nurse receiving']],
]);

// ============================ POST-OP ============================
sxForm('NMC-SUR-10', 'postop-review', 'Post-operative review / progress note', 'POSTOPERATIVE REVIEW / PROGRESS NOTE', [
  ['d', 'reviewed_at', 'Review date / time'], ['t', 'postop_day', 'Postoperative day / hours'], ['t', 'reviewer', 'Reviewing clinician'], ['t', 'procedure', 'Procedure'], ['t', 'location', 'Current location'],
  ['S', 'CLINICAL REVIEW'],
  ['t', 'vitals', 'Vital signs'], ['t', 'ews', 'Early warning score (NEWS2 / local tool)'], ['t', 'pain', 'Pain score'], ['t', 'resp', 'Consciousness / respiratory status'], ['t', 'wound', 'Wound / dressing'],
  ['t', 'drain', 'Drain / catheter / output'], ['t', 'intake', 'Oral intake / nausea'], ['t', 'urine_bowel', 'Urine output / bowel status'], ['t', 'mobility', 'Mobility / VTE prevention'], ['t', 'fluids', 'Fluid balance'],
  ['T', 'subjective', 'Subjective symptoms and patient concerns'], ['T', 'objective', 'Objective findings / examination'], ['T', 'assessment', 'Assessment and clinical impression'],
  ['T', 'plan', 'Plan: medication, investigations, wound care, mobilisation, diet, review timing and escalation criteria'],
  ['sig', ['Reviewing clinician']],
]);

sxForm('NMC-SUR-11', 'discharge-summary', 'Post-operative discharge summary', 'POSTOPERATIVE DISCHARGE SUMMARY AND INSTRUCTIONS', [
  ['d', 'admitted_at', 'Admission date'], ['d', 'discharged_at', 'Discharge date / time'], ['t', 'surgeon', 'Responsible surgeon'], ['t', 'procedure', 'Procedure / date'],
  ['t', 'final_dx', 'Final diagnosis'], ['t', 'destination', 'Discharge destination'], ['t', 'condition', 'Condition at discharge'],
  ['c', 'readiness', 'Discharge readiness', ['Discharge authorised by responsible clinician', 'Vital signs and clinical condition acceptable under facility criteria', 'Pain controlled on planned regimen',
    'Oral intake / hydration plan adequate as appropriate', 'Mobility and support arrangements assessed', 'Wound / drain / catheter plan explained', 'Medication reconciliation completed',
    'Patient / caregiver understands instructions', 'Follow-up appointment arranged or referral documented', 'Emergency contact and return precautions provided']],
  ['r', 'meds', 'Medications on discharge', [['drug', 'Medicine'], ['dose', 'Dose'], ['route', 'Route / frequency'], ['duration', 'Duration'], ['instructions', 'Instructions']], 4],
  ['T', 'instructions', 'Wound care, bathing, activity, lifting, driving, work and dietary instructions'],
  ['T', 'warnings', 'Warning signs (fever, wound discharge / redness, bleeding, worsening pain, vomiting, breathlessness, leg swelling) and where / how to seek urgent help'],
  ['t', 'followup', 'Follow-up date / clinic'], ['t', 'pending', 'Pending results and responsible clinician'], ['t', 'contact', 'Discharge contact / phone'],
  ['sig', ['Discharging clinician', 'Patient / caregiver receiving instructions', 'Discharge nurse']],
]);

sxForm('NMC-SUR-12', 'transfusion', 'Blood transfusion record', 'BLOOD / BLOOD PRODUCT TRANSFUSION RECORD', [
  ['t', 'blood_group', 'Patient blood group'], ['t', 'indication', 'Indication'], ['t', 'product', 'Product requested'], ['t', 'prescriber', 'Prescriber'], ['d', 'prescribed_at', 'Date / time'],
  ['c', 'pre', 'Pre-transfusion checks', ['Consent / applicable authorisation documented', 'Patient identity checked using two identifiers, at the bedside by two staff',
    'Compatibility and product details checked per policy', 'Baseline observations recorded', 'Patent IV access confirmed',
    'Monitoring and emergency response arrangements available', 'Transfusion started within 30 min of unit leaving controlled storage; each unit completed within 4 h']],
  ['r', 'units', 'Units transfused (observe at baseline, 15 minutes, then per policy, and at the end)', [['time', 'Start / stop time'], ['unit', 'Product / unit ID'], ['volume', 'Volume'], ['vitals', 'Vitals / time'], ['checker', 'Staff checker'], ['reaction', 'Reaction / symptoms'], ['outcome', 'Action / outcome']], 3],
  ['T', 'reaction_detail', 'Suspected transfusion reaction: signs, time, actions (stop transfusion, keep line, notify doctor and blood bank), notifications and outcome'],
  ['sig', ['Administering clinician', 'Independent checker']],
]);

sxForm('NMC-SUR-13', 'incident', 'Perioperative complication / incident report', 'PERIOPERATIVE COMPLICATION / INCIDENT REPORT', [
  ['d', 'event_at', 'Date / time of event'], ['t', 'location', 'Location'], ['t', 'encounter', 'Patient / encounter ID'], ['t', 'reporter', 'Reporter / role'],
  ['s', 'category', 'Event category', ['Wrong patient / site / procedure', 'Retained surgical item', 'Airway / anaesthesia event', 'Unplanned return to theatre', 'Haemorrhage', 'Medication / transfusion error',
    'Equipment / sterilisation failure', 'Surgical site infection', 'Burn / pressure injury', 'Fall', 'Specimen error', 'Communication / consent issue', 'Other']],
  ['s', 'severity', 'Severity / harm classification per policy', ['No harm / near miss', 'Minor harm', 'Moderate harm', 'Severe harm', 'Death']],
  ['T', 'description', 'Factual description of event (what happened, when and who was present)'], ['T', 'actions', 'Immediate patient assessment and actions taken'],
  ['t', 'clinician_notified', 'Clinician notified / time'], ['t', 'patient_informed', 'Patient / representative informed by / time'], ['t', 'incident_ref', 'Incident reference'],
  ['T', 'factors', 'Contributing factors / equipment / communication / process issues'], ['T', 'followup', 'Follow-up, investigation and corrective actions (quality team section)'],
  ['sig', ['Reporter', 'Responsible clinician', 'Quality / safety reviewer']],
]);

sxForm('NMC-SUR-14', 'theatre-readiness', 'Equipment, sterilisation and theatre readiness', 'SURGICAL EQUIPMENT, STERILISATION AND THEATRE READINESS RECORD', [
  ['D', 'check_date', 'Date'], ['t', 'theatre', 'Theatre / room'], ['t', 'procedure', 'Procedure / case'], ['t', 'staff', 'Responsible staff'],
  ['c', 'checks', '', ['Room cleaning completed and documented', 'Environmental / equipment checks completed', 'Anaesthesia machine and emergency equipment checked', 'Suction and oxygen availability checked',
    'Sterile packs intact and within expiry', 'Chemical / biological indicators reviewed per policy', 'Implant / device traceability available', 'Required instruments and backup equipment available',
    'Sharps and waste containers available', 'Emergency trolley / defibrillator readiness checked']],
  ['r', 'packs', 'Sterile packs and instruments', [['pack', 'Pack / instrument ID'], ['batch', 'Sterilisation batch / load'], ['indicator', 'Indicator result'], ['expiry', 'Expiry / integrity'], ['verified', 'Verified by / time']], 5],
  ['T', 'defects', 'Defect, missing equipment, failed indicator or corrective action'],
  ['sig', ['Theatre nurse', 'Sterile services / responsible verifier']],
]);

sxForm('NMC-SUR-15', 'followup', 'Post-operative follow-up appointment', 'POSTOPERATIVE FOLLOW-UP APPOINTMENT RECORD', [
  ['t', 'procedure', 'Procedure'], ['D', 'discharge_date', 'Discharge date'], ['d', 'followup_at', 'Follow-up date / time'], ['t', 'clinic', 'Clinic / clinician'], ['t', 'contact', 'Contact details'],
  ['S', 'FOLLOW-UP REVIEW'],
  ['t', 'symptoms', 'Symptoms / concerns'], ['t', 'vitals', 'Vital signs if indicated'], ['t', 'wound', 'Wound / healing status'], ['t', 'pain_meds', 'Pain / medication review'],
  ['t', 'drain', 'Drain / catheter status'], ['t', 'mobility', 'Mobility / function'], ['t', 'results', 'Investigation / pathology result'],
  ['T', 'assessment', 'Clinical assessment and progress'], ['T', 'plan', 'Plan: treatment changes, further investigations, referrals and next review'],
  ['c', 'checks', '', ['Warning signs reviewed', 'Medication instructions updated', 'Patient questions answered', 'Next appointment / contact plan provided']],
  ['sig', ['Reviewing clinician', 'Patient acknowledgement']],
]);

sxForm('NMC-SUR-16', 'admission', 'Admission form', 'ADMISSION FORM', [
  ['S', 'ADMISSION'],
  ['d', 'admit_at', 'Date / time of admission'], ['t', 'reason', 'Reason for admission'], ['t', 'next_kin', 'Next of kin'], ['t', 'kin_rel', 'Relationship'], ['t', 'kin_phone', 'Next of kin phone'],
  ['t', 'vitals', 'Vital signs (BP, pulse, temp, resp. rate, SpO2)'], ['t', 'wt_ht', 'Weight / height'], ['t', 'meds', 'Current medicines'],
  ['t', 'last_food', 'Last food (time)'], ['t', 'last_drink', 'Last drink (time)'],
  ['c', 'tests', 'Tests available', ['Lab', 'Imaging', 'ECG', 'Other']],
  ['sig', ['Admitting nurse', 'Admitting doctor']],
]);

// Edit from the Saved Forms list: ?edit=<id> reopens that saved form, and Save updates it in place
async function dtLoadEdit(id){
  const j = await (await fetch(_mdBase + '/api.php?endpoint=documents/medical-documents&id=' + id)).json();
  if(!j.success || j.data.document_type !== dtTypeKey){ alert(j.message || 'That saved form belongs to another page'); return; }
  dtEditId = +id; dtRef = j.data.reference_no;
  dtV = {...dtV, ...j.data.document_data};
  dtRenderForm(); dtPreview(); dtOpenForm();
}

// ---- pages. kind: 'reg' = filed in a register (list + add / edit / delete), 'form' = printable form, 'gen' = saved forms list ----
const SX_PAGES = {
  before: {file: 'surgery-before.php', title: 'Surgery · Before', desc: 'Surgical appointment, admission, pre-operative records, consent and WHO checklist',
    tabs: [['case-flow', 'Case Flow & Alerts', 'flow'], ['registration', 'Surgical Appointment', 'reg'], ['case-cover', 'Patient List', 'reg'], ['admission', 'Admission', 'form'], ['preop-assessment', 'Pre-op Assessment', 'form'],
           ['surgical-consent', 'Consent', 'form'], ['consent-refusal', 'Refusal of Consent', 'form'], ['who-checklist', 'WHO Checklist', 'form'], ['generated', 'Saved Forms', 'gen']]},
  during: {file: 'surgery-during.php', title: 'Surgery · During', desc: 'Surgical protocol note, handover to PACU, specimen forms; nursing and count registers',
    tabs: [['operation-note', 'Surgical Protocol Note', 'form'], ['theatre-pacu-handover', 'Handover: OR → PACU', 'form'], ['specimen', 'Specimen Request', 'form'],
           ['surgical-nursing', 'Nursing Record', 'form'], ['counts', 'Instrument & Sponge Counts', 'form'], ['generated', 'Saved Forms', 'gen']]},
  anaesthesia: {file: 'surgery-anaesthesia.php', title: 'Anesthesia', desc: 'Pre-anesthesia visit, consent and intra-operative records',
    tabs: [['case-flow', 'Case Flow & Alerts', 'flow'], ['pre-anaesthesia', 'Pre-anesthesia Visit', 'form'], ['anaesthesia-consent', 'Consent for Anesthesia', 'form'], ['anaesthesia-record', 'Intra-operative Follow-up', 'form'],
           ['anaesthesia-drugs', 'Medication & Fluids', 'form'], ['generated', 'Saved Forms', 'gen']]},
  pacu: {file: 'surgery-pacu.php', title: 'Anesthesia · PACU', desc: 'PACU follow-up and handover to hospitalization',
    tabs: [['pacu-observations', 'PACU Follow-up', 'form'], ['pacu-recovery', 'Pain, Nausea & Recovery', 'form'], ['pacu-ward-handover', 'Handover: PACU → IPD', 'form'], ['generated', 'Saved Forms', 'gen']]},
  postop: {file: 'surgery-postop.php', title: 'Post-operative', desc: 'Post-operative review, discharge, transfusion, incidents and follow-up',
    tabs: [['postop-review', 'Review / Progress Note', 'form'], ['discharge-summary', 'Discharge Summary', 'form'], ['transfusion', 'Transfusion Record', 'form'], ['incident', 'Incident Report', 'form'],
           ['theatre-readiness', 'Theatre Readiness', 'form'], ['followup', 'Follow-up Appointment', 'form'], ['generated', 'Saved Forms', 'gen']]},
};
let SX_PAGE = null;
const sxKey = sub => Object.keys(DT_TEMPLATES).find(k => DT_TEMPLATES[k].sub === sub || (sub === 'registration' && k === 'nmc_sur_01'));
const sxKind = sub => (SX_PAGE.tabs.find(t => t[0] === sub) || [])[2];

function sxRenderTabs(page, active){
  SX_PAGE = SX_PAGES[page];
  const tab = ([sub, label]) => `<button class="doc-tab ${active === sub ? 'active' : ''}" onclick="location.href='${SX_PAGE.file}?module=${SX_PAGE.module || 'surgery'}&sub=${sub}'">${dtEsc(label)}</button>`;
  document.getElementById('sx-tabs').innerHTML = `<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">${SX_PAGE.tabs.map(tab).join('')}</div>`;
  // the saved-forms list only offers (and returns) this page's own forms
  window.SX_FORMS = SX_PAGE.tabs.filter(t => t[2] === 'form').map(t => sxKey(t[0]));
}

async function sxMount(sub){
  const kind = sxKind(sub);
  if(kind === 'flow') return sfMount();
  if(kind === 'reg') return srMount(sub);
  if(kind === 'work') return ogWorkMount();                                  // Obstetrics & Gynecology worklist (obgyn-templates.js)
  if(kind === 'form'){ await dtMount(sub); if(typeof ogPrefill === 'function') await ogPrefill(); }
}

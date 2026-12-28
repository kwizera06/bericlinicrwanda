// js/obgyn-templates.js
// Obstetrics & Gynecology: 12 fillable clinical forms (6 Obstetrics, 6 Gynecology) on the same engine as Surgery & Anaesthesia
// (doc-templates.js renders form, live preview, print, PDF, save; surgery-templates.js turns a compact spec into a template).
// Each form can be completed on screen or printed blank. Spec items are the ones documented in surgery-templates.js, plus:
//   ['sig',[roles],'e']  electronic signature rows (Sign button records name, role, date and time)
//   ['D',key,label,'now'] / ['d',...,'now']  date / date-time that starts as "now"
//   ['r',key,label,[[col,label,type]..], n|[presets]]  type 'checkbox' = tick box, 'now' = time that starts as "now"
// Server rules (pregnancy, admission, delivery, newborn, surgery link, locking) live in handlers/obgyn/workflow.php.
// Depends on surgery-templates.js (sxBuild, SX_PAGES) and doc-templates.js.

const OGO = {dept: 'OBSTETRICS AND GYNECOLOGY DEPARTMENT &ndash; OBSTETRICS', boxes: true, tall: 58, ref: ['Pregnancy ID', 'pregnancy_id'], sigTitle: 'SIGNATURES'};
const OGG = {dept: 'OBSTETRICS AND GYNECOLOGY DEPARTMENT &ndash; GYNECOLOGY', boxes: true, tall: 58, ref: ['Visit no', 'visit_no'], sigTitle: 'SIGNATURES'};
const OG_YN = ['Yes', 'No'];

// EDD (LMP + 280 days) and gestational age, both from the LMP
function ogCalc(V){
  if(!V.lmp) return;
  const l = new Date(V.lmp + 'T00:00:00'); if(isNaN(l)) return;
  const e = new Date(l.getTime() + 280 * 864e5), ymd = d => new Date(d - d.getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
  V.edd = ymd(e);
  const at = new Date(((V.visit_date || V.reg_date || V.deliv_date || dtNow()).slice(0, 10)) + 'T00:00:00'), days = Math.floor((at - l) / 864e5);
  V.ga = days >= 0 && days <= 320 ? Math.floor(days / 7) + ' weeks ' + (days % 7) + ' days' : '';
}

// Patient picked: pull pregnancy / admission / delivery / newborn ids and earlier answers from the server so nothing is typed twice
async function ogAfterPick(V){
  if(!V._pid) return false;
  try{
    const j = await (await fetch(_mdBase + '/api.php?endpoint=obgyn/obgyn&action=context&patient_id=' + V._pid)).json();
    if(!j.success) return false;
    Object.entries(j.data.prefill || {}).forEach(([k, v]) => { if(v != null && v !== '' && (V[k] == null || V[k] === '')) V[k] = v; });
    ogCalc(V);
    return true;
  }catch(e){ return false; }
}

function ogForm(code, sub, label, title, unit, spec){
  sxBuild(code, sub, label, title, spec, {body: unit === 'obs' ? OGO : OGG, afterPick: ogAfterPick, calc: ogCalc, buttons: ogButtons, hasLinks: true});
}

// ============================ OBSTETRICS ============================
ogForm('NMC-OBG-01', 'pregnancy-registration', 'Pregnancy registration & initial ANC', 'FORM 01: PREGNANCY REGISTRATION AND INITIAL ANC ASSESSMENT', 'obs', [
  ['S', '1. PATIENT AND PREGNANCY INFORMATION'],
  ['P', 'name', 'Patient full name *'], ['t', 'hf', 'Patient ID / MRN'], ['t', 'pregnancy_id', 'Pregnancy ID (automatic)'], ['t', 'age', 'Date of birth / Age'],
  ['t', 'phone', 'Telephone'], ['t', 'address', 'Address'], ['D', 'reg_date', 'Registration date', 'now'], ['D', 'lmp', 'LMP'],
  ['calc', 'edd', 'Expected delivery date (EDD)'], ['calc', 'ga', 'Gestational age'], ['t', 'gravida', 'Gravida'], ['t', 'para', 'Para'],
  ['t', 'abortions', 'Previous abortions'], ['t', 'living', 'Living children'], ['s', 'prev_cs', 'Previous C-section', OG_YN],
  ['S', '2. MEDICAL AND OBSTETRIC HISTORY'],
  ['t', 'prev_comp', 'Previous pregnancy complications'], ['t', 'chronic', 'Chronic diseases'], ['t', 'prev_surg', 'Previous surgeries'], ['t', 'allergies', 'Allergies'],
  ['t', 'meds', 'Current medication'], ['t', 'blood_group', 'Blood group / Rh'],
  ['S', '3. INITIAL CLINICAL ASSESSMENT'],
  ['t', 'bp', 'Blood pressure (mmHg)'], ['t', 'weight', 'Weight (kg)'], ['t', 'height', 'Height (cm)'], ['t', 'temp', 'Temperature (°C)'], ['t', 'pulse', 'Pulse (bpm)'],
  ['t', 'fundal', 'Fundal height (cm)'], ['t', 'fhr', 'Fetal heart rate (bpm)'], ['t', 'general', 'General examination'], ['t', 'risk_factors', 'Pregnancy risk factors'],
  ['r', 'inv', '4. INVESTIGATIONS', [['test', 'Investigation'], ['req', 'Requested', 'checkbox'], ['result', 'Result / Findings']],
    ['CBC', 'Blood group / Rh', 'HIV', 'Syphilis', 'Hepatitis B', 'Urinalysis', 'Blood glucose', 'Ultrasound', 'Other']],
  ['S', '5. CLINICAL CONCLUSION'],
  ['T', 'diagnosis', 'Diagnosis / findings'], ['s', 'risk', 'Risk classification', ['Low', 'Moderate', 'High']], ['T', 'treatment', 'Treatment / Medication'],
  ['T', 'counselling', 'Counselling provided'], ['D', 'next_appt', 'Next appointment'],
  ['sig', ['Registered / Assessed by', 'Reviewed by', 'Approved by (if required)'], 'e'],
]);

ogForm('NMC-OBG-02', 'anc-followup', 'ANC follow-up & care plan', 'FORM 02: ANC FOLLOW-UP AND PREGNANCY CARE PLAN', 'obs', [
  ['S', '1. VISIT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'pregnancy_id', 'Pregnancy ID (automatic)'], ['t', 'anc_no', 'Visit number'],
  ['D', 'visit_date', 'Visit date', 'now'], ['calc', 'ga', 'Gestational age'],
  ['S', '2. MATERNAL ASSESSMENT'],
  ['t', 'bp', 'Blood pressure'], ['t', 'weight', 'Weight'], ['t', 'temp', 'Temperature'], ['t', 'pulse', 'Pulse'], ['t', 'complaints', 'Complaints'], ['t', 'general', 'General condition'],
  ['S', '3. FETAL ASSESSMENT'],
  ['t', 'fhr', 'Fetal heart rate'], ['t', 'fundal', 'Fundal height'], ['s', 'fetal_move', 'Fetal movement', ['Normal', 'Reduced', 'Not felt']], ['t', 'presentation', 'Fetal presentation (if assessed)'],
  ['r', 'inv', '4. INVESTIGATIONS AND RESULTS', [['test', 'Test'], ['result', 'Result / Findings'], ['action', 'Action required']], 3],
  ['S', '5. PREGNANCY CARE PLAN'],
  ['T', 'risks', 'Identified risks / problems'], ['T', 'supplements', 'Medication / Supplements'], ['T', 'counselling', 'Counselling / Advice'],
  ['s', 'referral', 'Referral required', OG_YN], ['t', 'referral_to', 'If yes, destination / reason'], ['D', 'next_appt', 'Next appointment'], ['T', 'instructions', 'Additional instructions'],
  ['sig', ['Recorded by', 'Reviewed by', 'Approved by (if required)'], 'e'],
]);

ogForm('NMC-OBG-03', 'maternity-admission', 'Maternity admission & labour monitoring', 'FORM 03: MATERNITY ADMISSION AND LABOUR MONITORING', 'obs', [
  ['S', '1. ADMISSION INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'pregnancy_id', 'Pregnancy ID (automatic)'], ['t', 'admission_no', 'Admission number (automatic)'],
  ['d', 'admit_at', 'Admission date / time', 'now'], ['t', 'referring', 'Referring facility'], ['calc', 'ga', 'Gestational age'], ['t', 'reason', 'Admission reason'],
  ['s', 'emergency', 'Emergency case (never blocked)', ['No', 'Yes']],
  ['S', '2. INITIAL MATERNITY ASSESSMENT'],
  ['s', 'contractions', 'Contractions', OG_YN], ['s', 'membranes', 'Membranes', ['Intact', 'Ruptured']], ['t', 'rupture_at', 'Rupture date / time'], ['s', 'bleeding', 'Vaginal bleeding', OG_YN],
  ['s', 'fetal_move', 'Fetal movement', ['Normal', 'Reduced']], ['t', 'fhr', 'Fetal heart rate'], ['t', 'bp', 'Blood pressure'], ['t', 'pulse', 'Pulse'], ['t', 'temp', 'Temperature'],
  ['t', 'pain', 'Pain score'], ['T', 'findings', 'Clinical findings'], ['t', 'adm_dx', 'Admission diagnosis'], ['s', 'decision', 'Admission decision', ['Admit', 'Refer', 'Other']], ['t', 'decision_other', 'Other (specify)'],
  ['r', 'labour', '3. LABOUR MONITORING RECORD (every new observation is a separate time-stamped row)',
    [['time', 'Time', 'now'], ['dilation', 'Cervical dilation'], ['fhr', 'FHR'], ['contractions', 'Contractions'], ['descent', 'Descent'], ['fluid', 'Amniotic fluid'], ['bp', 'BP / Pulse'], ['action', 'Action / Remarks'], ['concern', 'Clinical concern', 'checkbox']], 1],
  ['T', 'extra_obs', 'Additional maternal observations, medication and interventions'], ['T', 'escalation', 'Clinical decisions / escalations'],
  ['sig', ['Admission assessed by', 'Admission authorized by', 'Labour monitoring recorded by', 'Reviewed / Decision by'], 'e'],
]);

ogForm('NMC-OBG-04', 'delivery', 'Delivery & newborn assessment', 'FORM 04: DELIVERY AND NEWBORN ASSESSMENT', 'obs', [
  ['S', '1. MATERNAL AND DELIVERY INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'pregnancy_id', 'Pregnancy ID (automatic)'], ['t', 'admission_no', 'Admission number (automatic)'], ['t', 'delivery_id', 'Delivery ID (automatic)'],
  ['D', 'deliv_date', 'Delivery date', 'now'], ['m', 'deliv_time', 'Delivery time'], ['s', 'onset', 'Labour onset', ['Spontaneous', 'Induced']], ['s', 'deliv_type', 'Delivery type', ['Vaginal', 'Assisted', 'C-section']],
  ['t', 'presentation', 'Presentation'], ['t', 'deliv_indication', 'Delivery indication (if applicable)'], ['s', 'emergency', 'Emergency case (never blocked)', ['No', 'Yes']],
  ['t', 'surgery_case_ref', 'Surgery case for C-section (automatic)'],
  ['S', '2. DELIVERY OUTCOME'],
  ['s', 'placenta', 'Placenta delivered', OG_YN], ['t', 'placenta_cond', 'Placenta condition'], ['t', 'blood_loss', 'Estimated blood loss (ml)'], ['t', 'perineum', 'Perineal condition'],
  ['t', 'deliv_meds', 'Medication administered'], ['t', 'procedures', 'Procedures performed'], ['t', 'complications', 'Complications'], ['t', 'mat_condition', 'Maternal condition'], ['t', 'mat_transfer', 'Transfer destination'],
  ['S', '3. NEWBORN ASSESSMENT (saving creates the newborn as a separate patient linked to the mother)'],
  ['t', 'newborn_id', 'Newborn ID (automatic)'], ['t', 'nb_name', 'Newborn name (if assigned)'], ['s', 'nb_sex', 'Sex', ['Male', 'Female']], ['d', 'nb_birth_at', 'Birth date / time', 'now'],
  ['t', 'nb_weight', 'Birth weight (kg)'], ['t', 'nb_length', 'Length (cm)'], ['t', 'nb_head', 'Head circumference (cm)'], ['t', 'nb_ga', 'Gestational age'],
  ['t', 'apgar1', 'APGAR at 1 minute'], ['t', 'apgar5', 'APGAR at 5 minutes'], ['s', 'breathing', 'Breathing', ['Normal', 'Assisted', 'Other']], ['s', 'resus', 'Resuscitation', OG_YN],
  ['s', 'skin', 'Skin-to-skin', OG_YN], ['s', 'bf', 'Breastfeeding initiated', OG_YN], ['s', 'vitk', 'Vitamin K', ['Given', 'Not given']], ['t', 'nb_immun', 'Immunization'],
  ['t', 'congenital', 'Congenital findings'], ['t', 'nb_condition', 'Newborn condition'], ['t', 'nb_transfer', 'Transfer destination'],
  ['T', 'remarks', 'Additional remarks'],
  ['sig', ['Delivery conducted by', 'Newborn assessed by', 'Reviewed by Obstetrician', 'Reviewed by Pediatrician (if applicable)', 'Additional attendant'], 'e'],
]);

ogForm('NMC-OBG-05', 'postnatal', 'Maternal & newborn postnatal monitoring', 'FORM 05: MATERNAL AND NEWBORN POSTNATAL MONITORING', 'obs', [
  ['S', '1. IDENTIFICATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Maternal ID'], ['t', 'newborn_id', 'Newborn ID (automatic)'], ['t', 'delivery_id', 'Delivery ID (automatic)'], ['d', 'obs_at', 'Date / time', 'now'],
  ['s', 'emergency', 'Emergency case (never blocked)', ['No', 'Yes']],
  ['S', '2. MATERNAL MONITORING'],
  ['t', 'bp', 'Blood pressure'], ['t', 'pulse', 'Pulse'], ['t', 'temp', 'Temperature'], ['t', 'rr', 'Respiratory rate'], ['t', 'uterus', 'Uterine condition'], ['t', 'bleeding', 'Vaginal bleeding'],
  ['t', 'perineum', 'Perineum / Wound'], ['t', 'pain', 'Pain score'], ['t', 'urination', 'Urination'], ['s', 'breastfeeding', 'Breastfeeding', ['Good', 'Difficulty']], ['t', 'mat_comp', 'Complications'],
  ['S', '3. NEWBORN MONITORING'],
  ['t', 'nb_temp', 'Temperature'], ['t', 'nb_rr', 'Respiratory rate'], ['t', 'nb_hr', 'Heart rate'], ['t', 'nb_wt', 'Weight'], ['t', 'feeding', 'Feeding'], ['s', 'jaundice', 'Jaundice', OG_YN],
  ['t', 'cord', 'Cord condition'], ['s', 'nb_urine', 'Urination', OG_YN], ['s', 'nb_stool', 'Stool', OG_YN], ['t', 'nb_immun', 'Immunization'], ['t', 'nb_comp', 'Complications'],
  ['r', 'obs', '4. MONITORING OBSERVATIONS (one row per check)', [['time', 'Time', 'now'], ['mat', 'Maternal condition / Findings'], ['nb', 'Newborn condition / Findings'], ['action', 'Intervention / Action'], ['init', 'Staff initials']], 1],
  ['c', 'decision', '5. CLINICAL DECISION', ['Continue monitoring', 'Refer to doctor', 'Transfer to another department', 'Prepare for discharge', 'Other']],
  ['t', 'decision_other', 'Other (specify)'], ['T', 'remarks', 'Remarks'],
  ['sig', ['Monitoring recorded by', 'Reviewed by', 'Clinical decision by'], 'e'],
]);

ogForm('NMC-OBG-06', 'obs-discharge', 'Maternal & newborn discharge and follow-up', 'FORM 06: MATERNAL AND NEWBORN DISCHARGE AND FOLLOW-UP', 'obs', [
  ['S', '1. MATERNAL DISCHARGE SUMMARY'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'admission_no', 'Admission number (automatic)'], ['D', 'adm_date', 'Admission date'], ['D', 'deliv_date', 'Delivery date'],
  ['D', 'disch_date', 'Discharge date', 'now'], ['t', 'final_dx', 'Final diagnosis'], ['t', 'outcome', 'Delivery outcome'], ['t', 'complications', 'Complications'], ['t', 'condition', 'Condition at discharge'],
  ['s', 'emergency', 'Emergency case (never blocked)', ['No', 'Yes']],
  ['T', 'meds', 'Medication prescribed'], ['T', 'wound', 'Wound care / Instructions'], ['s', 'mat_warn', 'Maternal warning signs explained', OG_YN],
  ['S', '2. NEWBORN DISCHARGE SUMMARY'],
  ['t', 'newborn_id', 'Newborn ID (automatic)'], ['t', 'mother_id', "Mother's ID"], ['t', 'birth_wt', 'Birth weight (kg)'], ['t', 'disch_wt', 'Discharge weight (kg)'], ['D', 'nb_disch_date', 'Discharge date'],
  ['t', 'nb_dx', 'Newborn diagnosis'], ['t', 'feeding', 'Feeding status'], ['t', 'nb_immun', 'Immunization / Screening'], ['t', 'nb_meds', 'Medication'], ['t', 'nb_condition', 'Condition at discharge'],
  ['s', 'nb_warn', 'Newborn warning signs explained', OG_YN],
  ['r', 'follow', '3. FOLLOW-UP PLAN', [['who', 'Follow-up'], ['date', 'Date', 'date'], ['where', 'Facility / Provider']], ['Maternal follow-up', 'Newborn follow-up', 'Other']],
  ['T', 'instructions', 'Additional instructions'],
  ['sig', ['Summary prepared by', 'Maternal discharge authorized by', 'Newborn discharge authorized by', 'Patient / Parent / Guardian', 'Witness (if required)'], 'e'],
]);

// ============================ GYNECOLOGY ============================
ogForm('NMC-OBG-07', 'gyn-consultation', 'Consultation & clinical examination', 'FORM 07: GYNECOLOGY CONSULTATION AND CLINICAL EXAMINATION', 'gyn', [
  ['S', '1. PATIENT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'age', 'Age'], ['t', 'visit_no', 'Visit number'], ['D', 'visit_date', 'Visit date', 'now'], ['t', 'phone', 'Telephone'], ['t', 'consult_id', 'Consultation ID (automatic)'],
  ['S', '2. PRESENTING COMPLAINT'],
  ['T', 'complaint', 'Main complaint'], ['t', 'duration', 'Duration'], ['t', 'other_sx', 'Other symptoms'],
  ['S', '3. GYNECOLOGICAL AND MEDICAL HISTORY'],
  ['D', 'lmp', 'LMP'], ['t', 'cycle', 'Menstrual cycle'], ['t', 'flow', 'Menstrual flow'], ['t', 'gravida_para', 'Gravida / Para'], ['t', 'abortions', 'Previous abortions'], ['t', 'contraception', 'Previous contraception'],
  ['t', 'prev_surg', 'Previous surgery'], ['t', 'chronic', 'Chronic diseases'], ['t', 'allergies', 'Allergies'], ['t', 'meds', 'Current medication'],
  ['S', '4. CLINICAL EXAMINATION'],
  ['t', 'bp', 'Blood pressure'], ['t', 'weight', 'Weight'], ['t', 'temp', 'Temperature'], ['t', 'general', 'General examination'], ['t', 'abdominal', 'Abdominal examination'],
  ['t', 'external', 'External examination'], ['t', 'speculum', 'Speculum examination'], ['t', 'pelvic', 'Pelvic examination'], ['t', 'other_findings', 'Other findings'],
  ['s', 'consent', 'Examination consent', ['Obtained', 'Declined', 'Not applicable']], ['s', 'chaperone', 'Chaperone', ['Offered', 'Present', 'Declined']], ['t', 'chaperone_name', 'Name of chaperone (if present)'],
  ['S', '5. CLINICAL CONCLUSION'],
  ['T', 'diagnosis', 'Diagnosis'], ['T', 'investigations', 'Investigations requested'], ['T', 'plan', 'Treatment / Plan'], ['s', 'referral', 'Referral required', OG_YN], ['T', 'remarks', 'Additional remarks'],
  ['sig', ['Examined by', 'Chaperone (if present)', 'Reviewed by (if required)'], 'e'],
]);

ogForm('NMC-OBG-08', 'gyn-investigations', 'Investigation request & results', 'FORM 08: GYNECOLOGY INVESTIGATION REQUEST AND RESULTS', 'gyn', [
  ['S', '1. PATIENT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'visit_no', 'Visit number'], ['D', 'req_date', 'Date', 'now'], ['t', 'req_dept', 'Requesting department'], ['t', 'consult_id', 'Consultation ID (automatic)'],
  ['r', 'req', '2. INVESTIGATION REQUEST', [['test', 'Investigation'], ['req', 'Requested', 'checkbox'], ['priority', 'Priority (Routine / Urgent)'], ['indication', 'Clinical indication']],
    ['Pregnancy test', 'CBC', 'Hormonal profile', 'Pap smear', 'HPV test', 'Pelvic ultrasound', 'Transvaginal ultrasound', 'Biopsy', 'Other']],
  ['r', 'results', '3. RESULTS AND INTERPRETATION', [['test', 'Test'], ['result', 'Result / Findings'], ['date', 'Date', 'date'], ['status', 'Status']], 4],
  ['T', 'interpretation', 'Clinical interpretation'], ['T', 'action', 'Recommended action'],
  ['sig', ['Requested by', 'Performed by', 'Results reviewed by'], 'e'],
]);

ogForm('NMC-OBG-09', 'gyn-treatment', 'Diagnosis, treatment & family planning', 'FORM 09: GYNECOLOGY DIAGNOSIS, TREATMENT AND FAMILY PLANNING', 'gyn', [
  ['S', '1. PATIENT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'consult_id', 'Consultation ID (automatic)'], ['D', 'date', 'Date', 'now'],
  ['S', '2. DIAGNOSIS'],
  ['t', 'diagnosis', 'Primary diagnosis'], ['t', 'icd', 'ICD-11 code'], ['t', 'diagnosis2', 'Secondary diagnosis'],
  ['c', 'treatment_type', '3. TREATMENT PLAN', ['Medical treatment', 'Procedure', 'Surgery', 'Referral', 'Observation / Follow-up']],
  ['r', 'meds', 'Medication', [['drug', 'Drug'], ['dose', 'Dosage'], ['freq', 'Frequency'], ['duration', 'Duration']], 3],
  ['S', '4. FAMILY PLANNING ASSESSMENT AND COUNSELLING'],
  ['s', 'fp_intent', 'Reproductive intention', ['Wants pregnancy', 'Delaying pregnancy', 'Does not want pregnancy']], ['t', 'prev_contraception', 'Previous contraception'],
  ['T', 'counselling', 'Counselling provided'], ['t', 'method', 'Selected method'], ['T', 'eligibility', 'Eligibility assessment / Clinical findings'],
  ['s', 'fp_consent', 'Consent', ['Obtained', 'Declined', 'Not applicable']], ['D', 'fp_follow', 'Follow-up date'],
  ['T', 'instructions', '5. ADDITIONAL INSTRUCTIONS'],
  ['sig', ['Prepared by', 'Counselling provided by', 'Patient consent', 'Clinical authorization (if required)'], 'e'],
]);

ogForm('NMC-OBG-10', 'gyn-procedure', 'Procedure & surgery record', 'FORM 10: GYNECOLOGY PROCEDURE AND SURGERY RECORD', 'gyn', [
  ['S', '1. PATIENT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'admission_no', 'Admission number'], ['D', 'date', 'Date', 'now'], ['t', 'diagnosis', 'Diagnosis'], ['t', 'procedure_id', 'Procedure ID (automatic)'],
  ['S', '2. PROCEDURE / SURGERY REQUEST'],
  ['t', 'procedure', 'Proposed procedure'], ['t', 'indication', 'Indication'], ['s', 'priority', 'Priority', ['Elective', 'Emergency']], ['D', 'sched_date', 'Scheduled date'],
  ['t', 'surgeon', 'Surgeon'], ['t', 'assistant', 'Assistant'], ['t', 'anaesthetist', 'Anesthetist'],
  ['s', 'surgery_status', 'Surgery approval (responsible surgeon)', ['Not for surgery', 'Pending', 'Approved', 'Rejected']], ['t', 'surgery_case_ref', 'Surgery case (automatic when approved)'],
  ['S', '3. PRE-OPERATIVE READINESS'],
  ['s', 'inv_done', 'Investigations completed', OG_YN], ['s', 'blood', 'Blood availability checked', ['Yes', 'No', 'N/A']], ['s', 'preop', 'Pre-operative assessment', ['Completed', 'Pending']],
  ['s', 'consent_s', 'Surgical consent', ['Signed', 'Pending']], ['s', 'consent_a', 'Anesthesia consent', ['Signed', 'Pending']], ['s', 'checklist', 'Safety checklist', ['Completed', 'Pending']],
  ['S', '4. OPERATIVE RECORD'],
  ['t', 'actual', 'Actual procedure performed'], ['d', 'started_at', 'Date / time started'], ['d', 'completed_at', 'Date / time completed'], ['t', 'approach', 'Surgical approach'],
  ['t', 'preop_dx', 'Pre-operative diagnosis'], ['t', 'postop_dx', 'Post-operative diagnosis'], ['T', 'findings', 'Operative findings'], ['t', 'specimens', 'Specimens collected'],
  ['t', 'blood_loss', 'Estimated blood loss (ml)'], ['t', 'complications', 'Complications'], ['T', 'postop_instr', 'Post-operative instructions'], ['t', 'recovery', 'Recovery destination'], ['T', 'notes', 'Additional notes'],
  ['sig', ['Procedure requested by', 'Pre-operative review by', 'Surgeon', 'Assistant', 'Anesthetist (Anesthesia module)'], 'e'],
]);

ogForm('NMC-OBG-11', 'gyn-postop', 'Post-procedure & postoperative monitoring', 'FORM 11: GYNECOLOGY POST-PROCEDURE AND POSTOPERATIVE MONITORING', 'gyn', [
  ['S', '1. PATIENT INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'admission_no', 'Admission number'], ['t', 'procedure_id', 'Procedure ID (automatic)'], ['D', 'proc_date', 'Procedure date'],
  ['s', 'emergency', 'Emergency case (never blocked)', ['No', 'Yes']],
  ['S', '2. RECOVERY OBSERVATIONS'],
  ['t', 'bp', 'Blood pressure'], ['t', 'pulse', 'Pulse'], ['t', 'temp', 'Temperature'], ['t', 'rr', 'Respiratory rate'], ['t', 'spo2', 'Oxygen saturation'], ['t', 'consciousness', 'Consciousness'],
  ['t', 'pain', 'Pain score'], ['t', 'wound', 'Wound condition'], ['t', 'bleeding', 'Bleeding'], ['t', 'urination', 'Urination'], ['t', 'general', 'General condition'],
  ['r', 'obs', '3. REPEATED MONITORING (one row per check)', [['time', 'Time', 'now'], ['bp', 'BP / Pulse'], ['temp', 'Temperature'], ['pain', 'Pain score'], ['wound', 'Wound / Bleeding'], ['action', 'Medication / Action'], ['init', 'Staff initials']], 1],
  ['T', 'complications', 'Complications / Remarks'],
  ['c', 'decision', 'Clinical decision', ['Continue monitoring', 'Transfer to ward', 'Refer to doctor', 'Prepare for discharge', 'Other']], ['t', 'decision_other', 'Other (specify)'],
  ['sig', ['Monitoring recorded by', 'Reviewed by Surgeon / Doctor', 'Transfer / Recovery authorized by'], 'e'],
]);

ogForm('NMC-OBG-12', 'gyn-discharge', 'Discharge & follow-up', 'FORM 12: GYNECOLOGY DISCHARGE AND FOLLOW-UP', 'gyn', [
  ['S', '1. PATIENT AND ADMISSION INFORMATION'],
  ['P', 'name', 'Patient name *'], ['t', 'hf', 'Patient ID'], ['t', 'admission_no', 'Admission number'], ['D', 'adm_date', 'Admission date'], ['D', 'disch_date', 'Discharge date', 'now'],
  ['t', 'final_dx', 'Final diagnosis'], ['t', 'procedure', 'Procedure performed'], ['t', 'condition', 'Condition at discharge'],
  ['r', 'meds', '2. DISCHARGE TREATMENT', [['drug', 'Medication'], ['dose', 'Dosage'], ['freq', 'Frequency'], ['duration', 'Duration']], 3],
  ['T', 'wound', 'Wound care / Instructions'], ['T', 'activity', 'Activity and hygiene advice'], ['s', 'warn', 'Warning signs explained', OG_YN],
  ['S', '3. FOLLOW-UP INFORMATION'],
  ['D', 'follow_date', 'Follow-up date'], ['t', 'follow_doctor', 'Responsible doctor'], ['t', 'follow_dept', 'Facility / Department'], ['t', 'follow_inv', 'Investigations required'],
  ['S', '4. FOLLOW-UP ASSESSMENT'],
  ['t', 'symptoms', 'Symptoms'], ['t', 'findings', 'Clinical findings'], ['t', 'response', 'Treatment response'], ['t', 'complications', 'Complications'], ['t', 'further', 'Further treatment / Referral'], ['D', 'next_appt', 'Next appointment'],
  ['sig', ['Discharge summary prepared by', 'Discharge authorized by', 'Follow-up conducted by', 'Patient acknowledgment'], 'e'],
]);

// ============================ pages (sidebar items point at these) ============================
const OG_FORMS = {
  obs: [['pregnancy-registration', '01 Registration & ANC', 'form'], ['anc-followup', '02 ANC Follow-up', 'form'], ['maternity-admission', '03 Admission & Labour', 'form'],
        ['delivery', '04 Delivery & Newborn', 'form'], ['postnatal', '05 Postnatal Monitoring', 'form'], ['obs-discharge', '06 Discharge & Follow-up', 'form']],
  gyn: [['gyn-consultation', '07 Consultation & Exam', 'form'], ['gyn-investigations', '08 Investigations', 'form'], ['gyn-treatment', '09 Diagnosis, Treatment & FP', 'form'],
        ['gyn-procedure', '10 Procedure & Surgery', 'form'], ['gyn-postop', '11 Post-op Monitoring', 'form'], ['gyn-discharge', '12 Discharge & Follow-up', 'form']],
};
SX_PAGES.obs = {file: 'obgyn-obstetrics.php', module: 'obgyn', unit: 'obs', title: 'Obstetrics', desc: '', tabs: [['worklist', 'Worklist', 'work'], ...OG_FORMS.obs, ['generated', 'Saved Forms', 'gen']]};
SX_PAGES.gyn = {file: 'obgyn-gynecology.php', module: 'obgyn', unit: 'gyn', title: 'Gynecology', desc: '', tabs: [['worklist', 'Worklist', 'work'], ...OG_FORMS.gyn, ['generated', 'Saved Forms', 'gen']]};

// ============================ buttons, draft / submit / amend ============================
// A form is a draft until submitted. Drafts can be saved and finished later; a submitted form is locked (print / PDF only) and is corrected
// with Amend, which asks for a reason and keeps the original in the audit trail on the server.
function ogButtons(btn){
  window._ogBtn = btn;
  return '<span id="og-btns" style="display:contents;">' + ogBtnHtml() + '</span>';
}
function ogBtnHtml(){
  const b = window._ogBtn, sub = dtV._status === 'submitted';
  return (!sub ? b('dtSaveClick', '#0f766e', 'fa-save', 'Save draft') + b('ogSubmit', '#7c3aed', 'fa-check-double', 'Submit')
    : window._ogAmend ? b('dtSaveClick', '#0f766e', 'fa-save', 'Save amendment') : b('ogAmend', '#d97706', 'fa-pen', 'Amend'))
    + b('ogPrintBlank', '#475569', 'fa-file', 'Blank form');
}
function ogRefreshButtons(){ const el = document.getElementById('og-btns'); if(el) el.innerHTML = ogBtnHtml(); }

function ogApplyLinks(links){
  if(!links) return;
  Object.assign(dtV, links);
  dtT.calc?.(dtV);
  dtRenderForm(); dtPreview();
}

const _ogSaveBase = dtSave;
dtSave = async function(){
  const sub = dtV._status === 'submitted';
  if(sub && !window._ogAmend && !window._ogSubmitting) return dtRef;                 // locked: print / PDF without saving
  if(sub && dtEditId && !window._ogSubmitting && !window._amendReason){
    const r = prompt('Reason for this correction (the original entry is kept in the audit trail):');
    if(!r || !r.trim()) return null;
    window._amendReason = r.trim();
  }
  const wasNew = !dtEditId;
  window._lastSave = null;
  const ref = await _ogSaveBase();
  const j = window._lastSave;
  if(ref && j && j.success){
    if(wasNew && j.data?.id) dtEditId = j.data.id;                                    // the next save updates this form instead of adding another
    ogApplyLinks(j.data?.links);
  }
  return ref;
};

async function ogSubmit(){
  if(!String(dtV.name || '').trim()){ alert('Pick the patient first.'); return; }
  if(!confirm('Submit this form? A submitted form is locked. Corrections are kept in the audit trail.')) return;
  const was = dtV._status;
  window._ogSubmitting = true; dtV._status = 'submitted';
  let r = null;
  try{ r = await dtSave(); }finally{ window._ogSubmitting = false; }
  if(!r){ dtV._status = was || 'draft'; return; }
  window._ogAmend = false; window._amendReason = '';
  ogRefreshButtons(); dtCloseForm(); alert('Submitted: ' + r);
}

function ogAmend(){ window._ogAmend = true; window._amendReason = ''; ogRefreshButtons(); dtOpenForm(); }

const _ogLoadEdit = dtLoadEdit;
dtLoadEdit = async function(id){
  await _ogLoadEdit(id);
  window._ogAmend = false; window._amendReason = '';
  ogRefreshButtons();
  if(dtV._status === 'submitted') dtCloseForm();
};

// Blank copy for handwriting: empty values, extra empty rows, nothing is saved
function ogPrintBlank(){
  const V = {};
  dtT.init?.(V);
  dtT.fields.filter(f => f.type === 'rows').forEach(f => {
    const blank = () => Object.fromEntries(f.cols.map(c => [c.key, '']));
    V[f.key] = (V[f.key] || []).map(r => Object.fromEntries(f.cols.map(c => [c.key, c.type === 'time' ? '' : r[c.key] ?? ''])));
    while(V[f.key].length < 6) V[f.key].push(blank());
  });
  const ref = dtRef; dtRef = null;
  const html = dtFrame(dtT.title, dtT.body(dtHelpers(V, dtT)), '', '');
  dtRef = ref;
  const win = window.open('', '_blank', 'width=800,height=600');
  win.document.write(`<html><head><title>${dtEsc(dtT.title)}</title><style>@page{size:A4;margin:10mm;}body{font-family:'Times New Roman',serif;padding:10px;color:#000;line-height:1.6;font-size:${dtT.size || 12}px;}img{max-width:100%;}</style></head><body><div style="position:relative;overflow:hidden;">${html}</div></body></html>`);
  win.document.close(); win.focus(); setTimeout(() => win.print(), 500);
}

// Opened from the worklist (?patient=&visit=&vno=): the patient and visit are already chosen, nothing to search or retype
async function ogPrefill(){
  const q = new URLSearchParams(location.search);
  if(q.get('edit')) return;
  const pid = +q.get('patient');
  if(pid){ dtList = [{id: pid}]; await dtPick('name', 'patient', 0); }
  if(q.get('visit')){ dtV.visit_id = +q.get('visit'); if(q.get('vno') && dtT.fields.some(f => f.key === 'visit_no')) dtV.visit_no = q.get('vno'); }
  if(dtTypeKey === 'nmc_obg_07') dtV.consult_id = dtV.consult_id || dtRef;
  if(dtTypeKey === 'nmc_obg_10') dtV.procedure_id = dtV.procedure_id || dtRef;
  dtT.calc?.(dtV); dtRenderForm(); dtPreview();
}

// ============================ worklist ============================
const OG_API = () => _mdBase + '/api.php?endpoint=obgyn/obgyn';
const OG_NEXT = {   // suggested form by where the patient is
  obs: {none: 'pregnancy-registration', unbooked: 'pregnancy-registration', active: 'anc-followup', admitted: 'maternity-admission', delivered: 'postnatal', closed: 'pregnancy-registration'},
  gyn: {none: 'gyn-consultation', 'nmc_obg_07': 'gyn-investigations', 'nmc_obg_08': 'gyn-treatment', 'nmc_obg_09': 'gyn-procedure', 'nmc_obg_10': 'gyn-postop', 'nmc_obg_11': 'gyn-discharge', 'nmc_obg_12': 'gyn-consultation'},
};
function ogLinks(unit, r, state){
  const next = OG_NEXT[unit][state] || OG_NEXT[unit].none;
  const q = `&patient=${r.patient_id}` + (r.visit_id ? `&visit=${r.visit_id}&vno=${encodeURIComponent(r.visit_no || '')}` : '');
  return OG_FORMS[unit].map(([sub, label]) => `<a href="${SX_PAGE.file}?module=obgyn&sub=${sub}${q}" style="display:inline-block;margin:2px;padding:4px 9px;border-radius:5px;font-size:11px;font-weight:600;text-decoration:none;${sub === next ? 'background:var(--primary-color);color:white;' : 'background:var(--gray-50);color:var(--gray-700);border:1px solid var(--gray-200);'}">${dtEsc(label)}</a>`).join('');
}
const OG_STATUS = {active: ['Booked', '#1e40af'], unbooked: ['Not booked', '#b45309'], admitted: ['In labour / admitted', '#7c3aed'], delivered: ['Delivered', '#059669'], closed: ['Discharged', '#64748b']};
function ogBadges(r){
  const st = OG_STATUS[r.status];
  return (st ? `<span style="padding:2px 8px;border-radius:10px;font-size:10px;font-weight:700;background:${st[1]}20;color:${st[1]};">${st[0]}</span> ` : '')
    + (r.risk === 'High' ? '<span style="padding:2px 8px;border-radius:10px;font-size:10px;font-weight:700;background:#fee2e2;color:#b91c1c;">HIGH RISK</span> ' : '')
    + (r.alert ? `<span style="padding:2px 8px;border-radius:10px;font-size:10px;font-weight:700;background:#fef3c7;color:#92400e;"><i class="fas fa-exclamation-triangle"></i> ${dtEsc(r.alert)}</span>` : '');
}
async function ogWorkMount(){
  const unit = SX_PAGE.unit, root = document.getElementById('dt-root');
  const box = (title, icon, id) => `<div style="background:white;border-radius:var(--radius);padding:20px 24px;box-shadow:var(--shadow);margin-bottom:16px;">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:12px;"><i class="fas ${icon}" style="color:var(--primary-color);"></i> ${title}</h3><div id="${id}"></div></div>`;
  root.innerHTML = box("Today's visits (Open Visit, department Obstetrics &amp; Gynecology)", 'fa-door-open', 'og-visits')
    + (unit === 'obs' ? box('Pregnancies in care (booked, in labour, delivered, not yet discharged)', 'fa-baby', 'og-cases') : box('Open gynecology episodes (consultation to discharge)', 'fa-notes-medical', 'og-cases'));
  const j = await (await fetch(OG_API() + '&action=worklist&unit=' + unit)).json();
  if(!j.success){ root.innerHTML = '<div style="padding:20px;color:#dc2626;">' + dtEsc(j.message || 'Could not load the worklist') + '</div>'; return; }
  const empty = t => `<div style="padding:18px;text-align:center;color:var(--gray-400);font-size:13px;">${t}</div>`;
  const row = (r, state, extra) => `<tr style="border-bottom:1px solid var(--gray-100);"><td style="padding:10px;vertical-align:top;"><strong>${dtEsc(r.name)}</strong><div style="font-size:11px;color:var(--gray-500);">${dtEsc(r.patient_no || '')}${extra || ''}</div></td>
    <td style="padding:10px;vertical-align:top;">${ogBadges(r)}</td><td style="padding:10px;">${ogLinks(unit, r, state)}</td></tr>`;
  const tbl = rows => `<table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="background:var(--gray-50);"><th style="padding:8px 10px;text-align:left;">Patient</th><th style="padding:8px 10px;text-align:left;">Status</th><th style="padding:8px 10px;text-align:left;">Open form (suggested one is highlighted)</th></tr></thead><tbody>${rows}</tbody></table>`;
  const vs = j.data.visits;
  document.getElementById('og-visits').innerHTML = vs.length ? tbl(vs.map(v => row(v, unit === 'obs' ? (v.preg_status || 'none') : (v.gyn_last || 'none'), ` · ${dtEsc(v.visit_no)}${v.visit_type === 'emergency' ? ' · <b style="color:#b91c1c;">EMERGENCY</b>' : ''}`)).join('')) : empty('No open visits for this department. Register the patient and use Open Visit, department Obstetrics &amp; Gynecology.');
  const cs = j.data.cases;
  document.getElementById('og-cases').innerHTML = cs.length ? tbl(cs.map(c => row(c, unit === 'obs' ? c.status : (c.gyn_last || 'none'), unit === 'obs' ? ` · ${dtEsc(c.pregnancy_no)}${c.admission_no ? ' · ' + dtEsc(c.admission_no) : ''}${c.edd ? ' · EDD ' + dtDate(c.edd) : ''}` : ` · last: ${dtEsc(c.last_label || '')}`)).join('')) : empty('Nobody here yet.');
}

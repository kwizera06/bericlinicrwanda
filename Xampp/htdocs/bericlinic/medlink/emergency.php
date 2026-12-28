<?php
// public/emergency.php
require_once __DIR__ . '/includes/header.php';
$subModule = isset($_GET['sub']) ? $_GET['sub'] : 'triage';
$openRegister = $subModule == 'register'; // sidebar "Register Emergency": the Active Cases page with the new-case form open
if ($openRegister) $subModule = 'triage';
?>
<style>
.em-tab{padding:10px 20px;border:none;background:var(--gray-50);border-radius:8px;font-size:13px;font-weight:500;cursor:pointer;color:var(--gray-600);}
.em-tab.active{background:#dc2626;color:white;}
.triage-red{background:#fee2e2;border-color:#fecaca;} .triage-orange{background:#fff7ed;border-color:#fed7aa;}
.triage-yellow{background:#fefce8;border-color:#fef08a;} .triage-green{background:#f0fdf4;border-color:#bbf7d0;} .triage-blue{background:#eff6ff;border-color:#bfdbfe;}
</style>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;">
  <div>
    <h2 style="font-size:24px;font-weight:600;color:var(--gray-900);">Emergency Department</h2>
    <p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Manage emergency cases, triage, and treatments</p>
  </div>
</div>

<div style="display:flex;gap:8px;margin-bottom:24px;">
  <button class="em-tab <?php echo $subModule=='triage'?'active':'';?>" onclick="location.href='emergency.php?module=emergency&sub=triage'"><i class="fas fa-heartbeat"></i> Active Cases</button>
  <button class="em-tab <?php echo $subModule=='treatment'?'active':'';?>" onclick="location.href='emergency.php?module=emergency&sub=treatment'"><i class="fas fa-notes-medical"></i> Treatment</button>
  <button class="em-tab <?php echo $subModule=='admitted'?'active':'';?>" onclick="location.href='emergency.php?module=emergency&sub=admitted'"><i class="fas fa-bed"></i> Admitted</button>
  <button class="em-tab <?php echo $subModule=='discharged'?'active':'';?>" onclick="location.href='emergency.php?module=emergency&sub=discharged'"><i class="fas fa-check-circle"></i> Closed</button>
</div>

<?php if ($subModule == 'triage'): ?>
<!-- ====== ACTIVE CASES ====== -->
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
    <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-ambulance" style="color:#dc2626;"></i> Active Emergency Cases</h3>
    <div style="display:flex;gap:8px;">
      <button onclick="emNewCase()" style="padding:8px 16px;background:#dc2626;color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;font-weight:600;"><i class="fas fa-plus"></i> New Case</button>
      <button onclick="emLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-sync-alt"></i></button>
    </div>
  </div>
  <div id="em-cases"><div style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></div></div>
</div>

<script>
const emAPI = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=consultation/consult&action=emergency';
function eEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

async function emLoad(){
  try{
    const r = await fetch(emAPI+'&status=active');
    const j = await r.json();
    const div = document.getElementById('em-cases');
    if(j.success && j.data && j.data.length){
      emCases = {}; j.data.forEach(c => emCases[c.id] = c);
      div.innerHTML = j.data.map(c => {
        const triageColors = {red:'#dc2626',orange:'#ea580c',yellow:'#ca8a04',green:'#16a34a',blue:'#2563eb'};
        const color = triageColors[c.triage_level]||'#6b7280';
        return `<div style="border:2px solid ${color}30;border-left:4px solid ${color};border-radius:8px;padding:14px 16px;margin-bottom:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <div>
              <span style="font-size:15px;font-weight:700;color:var(--gray-900);">${eEsc(c.patient_name||'Unknown')}</span>
              <span style="padding:2px 8px;border-radius:12px;font-size:10px;font-weight:700;background:${color}20;color:${color};margin-left:8px;text-transform:uppercase;">${c.triage_level}</span>
              <span style="padding:2px 8px;border-radius:12px;font-size:10px;background:var(--gray-100);color:var(--gray-600);margin-left:4px;">${c.status}</span>
            </div>
            <div style="display:flex;gap:6px;">
              <button onclick="location.href='emergency.php?module=emergency&sub=treatment&case_id=${c.id}'" style="padding:5px 10px;background:#16a34a;color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-syringe"></i> Treat</button>
              <button onclick="emClose(${c.id})" style="padding:5px 10px;background:var(--gray-600);color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-sign-out-alt"></i> Close</button>
              <button onclick="emDeleteCase(${c.id})" title="Delete this case (registered by mistake)" style="padding:5px 10px;background:#fee2e2;color:#dc2626;border:1px solid #fecaca;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-trash"></i> Delete</button>
            </div>
          </div>
          <div style="font-size:12px;color:var(--gray-600);margin-top:6px;"><strong>Complaint:</strong> ${eEsc(c.chief_complaint||'—')} | <strong>Bed:</strong> ${c.bed_label?eEsc(c.bed_label):'<span style="color:var(--gray-400);">none</span>'} | <strong>Care team:</strong> ${c.team?eEsc(c.team):'<span style="color:#dc2626;">none assigned</span>'}</div>
          <div style="font-size:11px;color:var(--gray-400);margin-top:4px;">Arrival: ${c.arrival_mode} | ${c.vitals_bp?'BP:'+c.vitals_bp:''} ${c.vitals_pulse?'P:'+c.vitals_pulse:''} ${c.vitals_temp?'T:'+c.vitals_temp:''} | ${new Date(c.admitted_at||c.created_at).toLocaleString()}</div>
        </div>`;
      }).join('');
    } else div.innerHTML='<div style="padding:30px;text-align:center;color:var(--gray-400);">No active emergency cases.</div>';
  } catch(e){ document.getElementById('em-cases').innerHTML='<p style="color:red;">Error: '+e.message+'</p>'; }
}

// ---- New Admission modal: patient, admission details, optional room/bed, care team, triage ----
const emApi = typeof _apiBase !== 'undefined' ? _apiBase : 'api.php';
const emWard = emApi + '?endpoint=ward/ward-management';
const emIn = 'width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;';
const emLb = 'font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;';
const emH = t => `<div style="display:flex;align-items:center;gap:12px;margin:18px 0 12px;"><h4 style="font-size:16px;font-weight:700;color:#1d1dbf;white-space:nowrap;">${t}</h4><div style="flex:1;height:1px;background:var(--gray-200);"></div></div>`;
let emPatient = null, emVisit = null, emTeam = [], emSearchT = null;
const emOpts = (rows, val, txt, ph) => `<option value="">${ph}</option>` + rows.map(r => `<option value="${r[val]}">${eEsc(txt(r))}</option>`).join('');
async function emGet(url){ try{ const j = await (await fetch(url)).json(); return j.success ? j.data : []; }catch(e){ return []; } }

async function emNewCase(){
  emPatient = null; emTeam = [];
  if(!emStaff){ const j = await emGet(emAPI+'&sub_action=staff'); emStaff = j.staff ? j : {staff:[], me:0}; }
  const wards = await emGet(emWard+'&action=wards');
  const now = new Date(Date.now() - new Date().getTimezoneOffset()*60000).toISOString().slice(0,16);
  const modal = document.createElement('div'); modal.id = 'em-modal';
  modal.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  modal.innerHTML = `<div style="background:white;border-radius:12px;width:900px;max-width:95vw;max-height:92vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-ambulance" style="color:#dc2626;"></i> New Emergency Admission</h3>
      <button onclick="document.getElementById('em-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="display:grid;grid-template-columns:1.3fr 1.3fr 1fr 1fr;gap:14px;">
        <div style="position:relative;"><label style="${emLb}">Patient</label>
          <div style="display:flex;gap:6px;"><input id="em-psearch" autocomplete="off" placeholder="Tap to pick a patient with an open visit (blank = unknown)" onfocus="emPatSearch(this.value,1)" onblur="setTimeout(()=>{const b=document.getElementById('em-pres');if(b)b.style.display='none'},200)" oninput="emPatSearch(this.value)" style="${emIn}"><button type="button" onclick="emPatClear()" title="Clear" style="border:1px solid var(--gray-200);background:white;border-radius:6px;padding:0 10px;cursor:pointer;"><i class="fas fa-trash"></i></button></div>
          <div id="em-pres" style="display:none;position:absolute;left:0;right:0;top:100%;z-index:5;background:white;border:1px solid var(--gray-200);border-radius:6px;max-height:200px;overflow-y:auto;box-shadow:0 8px 20px rgba(0,0,0,.12);"></div></div>
        <div><label style="${emLb}"><span style="color:#dc2626;">*</span> Admission Date</label><input type="datetime-local" id="em-date" value="${now}" style="${emIn}"></div>
        <div><label style="${emLb}"><span style="color:#dc2626;">*</span> Status</label><input value="CheckIn" disabled style="${emIn}background:var(--gray-100);"></div>
        <div><label style="${emLb}"><span style="color:#dc2626;">*</span> Admission Type</label><select id="em-atype" style="${emIn}"><option value="">Select...</option><option>Emergency</option><option>Trauma / Accident</option><option>Obstetric</option><option>Medical</option><option>Surgical</option><option>Other</option></select></div>
      </div>
      <div style="display:grid;grid-template-columns:1.3fr 1fr 1fr;gap:14px;margin-top:12px;align-items:end;">
        <div><label style="${emLb}">Referral Source</label><select id="em-ref" style="${emIn}"><option value="">None</option><option>Self Referral</option><option>Health Center</option><option>District Hospital</option><option>Police</option><option>Ambulance / SAMU</option><option>Other</option></select></div>
        <label style="font-size:13px;display:flex;gap:8px;align-items:center;padding-bottom:8px;"><input type="checkbox" id="em-parole"> On Parole</label>
        <label style="font-size:13px;display:flex;gap:8px;align-items:center;padding-bottom:8px;"><input type="checkbox" id="em-first"> Is First Visit this year?</label>
      </div>

      ${emH('Room Details <span style="font-size:11px;font-weight:400;color:var(--gray-500);">(optional)</span>')}
      <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:14px;">
        <div><label style="${emLb}">Ward</label><select id="em-ward" onchange="emWardChange()" style="${emIn}">${emOpts(wards,'id',w=>w.name,'Select a Ward')}</select></div>
        <div><label style="${emLb}">Room</label><select id="em-room" onchange="emRoomChange()" style="${emIn}"><option value="">Select a Room</option></select></div>
        <div><label style="${emLb}">Available Bed(s)</label><select id="em-bed" onchange="emBedChange()" style="${emIn}"><option value="">Select a Bed</option></select></div>
        <div><label style="${emLb}">Bed Type</label><input id="em-bedtype" disabled placeholder="Select a BedType" style="${emIn}background:var(--gray-100);"></div>
      </div>

      ${emH('Care Team')}
      <div style="display:flex;gap:14px;align-items:end;flex-wrap:wrap;">
        <div style="flex:1;min-width:200px;"><label style="${emLb}">Care Person</label><select id="em-cp" style="${emIn}">${emOpts(emStaff.staff,'id',s=>s.name+(s.role?' ('+s.role+')':''),'Select staff...')}</select></div>
        <div style="flex:1;min-width:160px;"><label style="${emLb}">Role</label><select id="em-crole" style="${emIn}"><option value="">Please select a role</option><option>Doctor</option><option>Nurse</option><option>Anaesthetist</option><option>Other</option></select></div>
        <button type="button" onclick="emTeamAdd()" style="padding:9px 18px;background:#1677ff;color:white;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Add</button>
      </div>
      <div id="em-team" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;"></div>

      ${emH('Triage')}
      <div style="margin-bottom:12px;"><label style="${emLb}">Chief Complaint <span style="color:red;">*</span></label><textarea id="em-complaint" rows="2" placeholder="What happened..." style="${emIn}resize:vertical;"></textarea></div>
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:12px;">
        <div><label style="${emLb}">Triage Level</label><select id="em-triage" style="${emIn}"><option value="red">🔴 Red (Immediate)</option><option value="orange">🟠 Orange (Very Urgent)</option><option value="yellow" selected>🟡 Yellow (Urgent)</option><option value="green">🟢 Green (Standard)</option><option value="blue">🔵 Blue (Non-Urgent)</option></select></div>
        <div><label style="${emLb}">Arrival Mode</label><select id="em-arrival" style="${emIn}"><option value="walk_in">Walk-in</option><option value="ambulance">Ambulance</option><option value="referral">Referral</option><option value="police">Police</option></select></div>
        <div><label style="${emLb}">Consciousness</label><select id="em-avpu" style="${emIn}"><option>alert</option><option>verbal</option><option>pain</option><option>unresponsive</option></select></div>
      </div>
      <div style="display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-bottom:16px;">
        ${[['bp','BP','120/80'],['pulse','Pulse','88'],['temp','Temp','37.5'],['spo2','SpO2','95%'],['rr','RR','20']].map(([k,l,p])=>`<div><label style="font-size:11px;font-weight:600;color:var(--gray-500);">${l}</label><input id="em-${k}" placeholder="${p}" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;"></div>`).join('')}
      </div>
      <button id="em-save" onclick="emSaveCase()" style="width:100%;padding:11px;background:#dc2626;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Admit to Active Cases</button>
    </div>
  </div>`;
  document.body.appendChild(modal);
  if(emStaff.me){ const me = emStaff.staff.find(s => s.id == emStaff.me); if(me){ emTeam.push({user_id:me.id, name:me.name, role: me.role==='doctor'?'Doctor':me.role==='nurse'?'Nurse':'Other'}); emTeamDraw(); } }
}

function emPatSearch(q, now){
  emPatient = null; emVisit = null; clearTimeout(emSearchT);
  const box = document.getElementById('em-pres');
  emSearchT = setTimeout(async () => {
    const rows = await emGet(emAPI+'&sub_action=open_patients&q='+encodeURIComponent(q.trim()));
    box.innerHTML = rows.length ? rows.map(p => `<div onclick="emPatPick(${p.id},${p.visit_id},this.dataset.n)" data-n="${eEsc(p.name+' ('+(p.patient_no||'')+')')}" style="padding:8px 10px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--gray-100);display:flex;justify-content:space-between;gap:8px;" onmouseover="this.style.background='var(--gray-50)'" onmouseout="this.style.background=''"><span>${eEsc(p.name)} <span style="color:var(--gray-500);">${eEsc(p.patient_no||'')}</span></span><span style="color:var(--gray-400);font-size:11px;">${eEsc(p.visit_no||'')}</span></div>`).join('') : '<div style="padding:8px 10px;font-size:12px;color:var(--gray-500);">No patient with an open visit</div>';
    box.style.display = 'block';
  }, now ? 0 : 250);
}
function emPatPick(id, visitId, name){ emPatient = id; emVisit = visitId; document.getElementById('em-psearch').value = name; document.getElementById('em-pres').style.display = 'none'; }
function emPatClear(){ emPatient = null; emVisit = null; document.getElementById('em-psearch').value = ''; document.getElementById('em-pres').style.display = 'none'; }

async function emWardChange(){
  const w = document.getElementById('em-ward').value;
  const rooms = w ? await emGet(emWard+'&action=rooms&ward_id='+w) : [];
  document.getElementById('em-room').innerHTML = emOpts(rooms.filter(r => r.available_beds > 0),'id',r=>r.room_number+' ('+r.room_type+') - '+r.available_beds+' free','Select a Room');
  emRoomChange();
}
async function emRoomChange(){
  const r = document.getElementById('em-room').value;
  const beds = r ? await emGet(emWard+'&action=available_beds&room_id='+r) : [];
  window.emBeds = beds;
  document.getElementById('em-bed').innerHTML = emOpts(beds,'id',b=>b.bed_number+(b.bed_label?' - '+b.bed_label:''),'Select a Bed');
  emBedChange();
}
function emBedChange(){
  const b = (window.emBeds||[]).find(x => x.id == document.getElementById('em-bed').value);
  document.getElementById('em-bedtype').value = b ? b.room_type : '';
}

function emTeamAdd(){
  const id = parseInt(document.getElementById('em-cp').value), role = document.getElementById('em-crole').value;
  if(!id || !role) return alert('Select a care person and a role.');
  if(emTeam.some(t => t.user_id === id)) return alert('Already in the care team.');
  emTeam.push({user_id:id, name:document.getElementById('em-cp').selectedOptions[0].textContent.replace(/ \(.*\)$/,''), role});
  emTeamDraw();
}
function emTeamDraw(){
  document.getElementById('em-team').innerHTML = emTeam.map((t,i) => `<span style="background:var(--gray-100);border-radius:14px;padding:4px 10px;font-size:12px;">${eEsc(t.name)} <b>${eEsc(t.role)}</b> <a href="#" onclick="emTeam.splice(${i},1);emTeamDraw();return false;" style="color:#dc2626;text-decoration:none;">&times;</a></span>`).join('');
}

async function emSaveCase(){
  const v = id => document.getElementById(id).value.trim();
  if(!v('em-complaint')) return alert('Enter chief complaint.');
  if(!v('em-atype')) return alert('Select the admission type.');
  const btn = document.getElementById('em-save'); btn.disabled = true;
  try{
    const r = await fetch(emAPI, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({
      patient_id: emPatient, visit_id: emVisit, admission_date: v('em-date'), admission_type: v('em-atype'), referral_source: v('em-ref'),
      on_parole: document.getElementById('em-parole').checked, first_visit_year: document.getElementById('em-first').checked,
      ward_id: v('em-ward'), room_id: v('em-room'), bed_id: v('em-bed'), bed_type: v('em-bedtype'),
      care_team: emTeam.map(t => ({user_id:t.user_id, role:t.role})),
      chief_complaint: v('em-complaint'), triage_level: v('em-triage'), arrival_mode: v('em-arrival'), consciousness: v('em-avpu'),
      vitals_bp: v('em-bp'), vitals_pulse: v('em-pulse'), vitals_temp: v('em-temp'), vitals_spo2: v('em-spo2'), vitals_rr: v('em-rr')
    })});
    const j = await r.json();
    if(j.success){ document.getElementById('em-modal').remove(); emLoad(); }
    else { alert('Error: '+j.message); btn.disabled = false; }
  } catch(e){ alert('Failed: '+e.message); btn.disabled = false; }
}

// Delete a case registered by mistake. The server refuses (and says why) when something on it is paid or recorded by someone else.
async function emDeleteCase(id){
  const c = emCases[id] || {};
  if(!confirm('Delete the emergency case of ' + (c.patient_name || 'this patient') + '?\n\nIts records and their unpaid invoice lines are removed. This cannot be undone.')) return;
  const box = document.getElementById('em-cases');
  const note = (msg, ok) => {
    let n = document.getElementById('em-del-note');
    if(!n){ n = document.createElement('div'); n.id = 'em-del-note'; box.parentNode.insertBefore(n, box); }
    n.style.cssText = 'margin-bottom:12px;padding:12px 16px;border-radius:8px;font-size:13px;' + (ok ? 'background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;' : 'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;');
    n.innerHTML = '<i class="fas ' + (ok ? 'fa-check-circle' : 'fa-exclamation-circle') + '"></i> ' + eEsc(msg);
  };
  try{
    const res = await fetch(emAPI + '&sub_action=case&id=' + id, {method:'DELETE'});
    const txt = await res.text(); let j;
    try { j = JSON.parse(txt); } catch(e){ j = {success:false, message:'The server could not do it (error ' + res.status + '). ' + txt.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim().slice(0,300)}; }
    note(j.success ? (j.message || 'Case deleted.') : 'Not deleted: ' + (j.message || 'Unknown error'), j.success);
    if(j.success) emLoad();
  }catch(e){ note('Not deleted: ' + e.message, false); }
}
// Close the ER case with an outcome, signed by a doctor and a nurse. "Admitted" sends the patient to the ward's pending admissions.
let emCases = {}, emStaff = null;
async function emClose(id){
  const c = emCases[id], hasPatient = !!c.patient_id;
  if(!emStaff){ const r = await fetch(emAPI+'&sub_action=staff'); const j = await r.json(); emStaff = j.success ? j.data : {staff:[], me:0}; }
  const staffOpts = (role, current) => {
    const byRole = emStaff.staff.filter(s => s.role === role);
    const list = byRole.length ? byRole : emStaff.staff;
    const sel = current || (list.some(s => s.id == emStaff.me) ? emStaff.me : '');
    return `<option value="">Select ${role}...</option>` + list.map(s => `<option value="${s.id}" ${s.id == sel ? 'selected' : ''}>${eEsc(s.name)}</option>`).join('');
  };
  const modal=document.createElement('div'); modal.id='em-modal';
  modal.style.cssText='position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  modal.innerHTML=`<div style="background:white;border-radius:12px;width:480px;max-width:90vw;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-sign-out-alt" style="color:#dc2626;"></i> Close Emergency Case</h3>
      <button onclick="document.getElementById('em-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;">
        <div><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Doctor <span style="color:red;">*</span></label><select id="ec-doctor" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">${staffOpts('doctor', c.doctor_id)}</select></div>
        <div><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Nurse <span style="color:red;">*</span></label><select id="ec-nurse" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">${staffOpts('nurse', c.nurse_id)}</select></div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;">
        <div><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Admission date &amp; time <span style="color:red;">*</span></label><input type="datetime-local" id="ec-admitted" value="${emLocal(c.admitted_at||c.created_at)}" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"></div>
        <div><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Discharge date &amp; time <span style="color:red;">*</span></label><input type="datetime-local" id="ec-discharged" value="${emLocal(new Date())}" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"></div>
      </div>
      <div style="margin-bottom:12px;"><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Outcome</label>
        <select id="ec-status" onchange="document.getElementById('ec-admit').style.display=this.value==='admitted'?'block':'none'" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
          <option value="discharged">Discharged home</option>
          ${hasPatient?'<option value="admitted">Admit to ward</option>':''}
          <option value="transferred">Transferred / referred out</option>
          <option value="deceased">Deceased</option>
        </select>
        ${hasPatient?'':'<div style="font-size:11px;color:var(--gray-500);margin-top:4px;">Register the patient to enable ward admission.</div>'}
      </div>
      <div id="ec-admit" style="display:none;">
        <div style="margin-bottom:12px;"><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Admission diagnosis</label><input id="ec-diagnosis" placeholder="Defaults to chief complaint" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"></div>
        <div style="margin-bottom:12px;"><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Ward preference</label>
          <select id="ec-ward" style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"><option value="">Any available</option><option value="general">General</option><option value="vip">VIP</option><option value="icu">ICU</option><option value="maternity">Maternity</option><option value="pediatric">Pediatric</option><option value="isolation">Isolation</option></select></div>
      </div>
      <div style="margin-bottom:12px;"><label style="font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin-bottom:4px;">Plan / what next</label><textarea id="ec-notes" rows="3" placeholder="Follow-up, medication, instructions, handover..." style="width:100%;padding:8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;resize:vertical;"></textarea></div>
      <button onclick="emSaveClose(${id})" style="width:100%;padding:10px;background:#dc2626;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Close Case</button>
    </div>
  </div>`;
  document.body.appendChild(modal);
}

// value for <input type=datetime-local> (local time, to the minute)
function emLocal(v){ const d = v instanceof Date ? v : new Date(String(v).replace(' ','T')); return new Date(d - d.getTimezoneOffset()*60000).toISOString().slice(0,16); }
async function emSaveClose(id){
  const status = document.getElementById('ec-status').value;
  const doctor_id = parseInt(document.getElementById('ec-doctor').value) || 0;
  const nurse_id = parseInt(document.getElementById('ec-nurse').value) || 0;
  if(!doctor_id || !nurse_id) return alert('Select the doctor and the nurse closing this case.');
  const admitted_at = document.getElementById('ec-admitted').value, discharged_at = document.getElementById('ec-discharged').value;
  if(!admitted_at || !discharged_at) return alert('Enter the admission and discharge date and time.');
  if(discharged_at < admitted_at) return alert('Discharge cannot be before admission.');
  try{
    const r = await fetch(emAPI+'&id='+id, {method:'PUT', headers:{'Content-Type':'application/json'}, body:JSON.stringify({
      status, create_invoice:true, doctor_id, nurse_id, admitted_at, discharged_at,
      notes: document.getElementById('ec-notes').value,
      diagnosis: document.getElementById('ec-diagnosis').value,
      ward_preference: document.getElementById('ec-ward').value
    })});
    const j = await r.json();
    if(!j.success) return alert('Error: '+j.message);
    alert(status==='admitted' ? '✓ Case closed. Patient sent to Ward → pending admissions.' : '✓ Case closed. Invoice created for treatments.');
    document.getElementById('em-modal').remove(); emLoad();
  } catch(e){ alert('Failed: '+e.message); }
}

emLoad(); setInterval(emLoad, 20000);
<?php if (!empty($openRegister)): ?>emNewCase();<?php endif; ?>
</script>

<?php elseif ($subModule == 'treatment'): ?>
<!-- ====== TREATMENT: Add Record (doctor and nurse) ====== -->
<?php $caseId = isset($_GET['case_id']) ? (int)$_GET['case_id'] : 0; ?>
<style>
.ar-tab{padding:6px 14px;border:1px solid var(--gray-200);background:white;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;color:var(--gray-700);}
.ar-tab.on{background:#dbeafe;border-color:#bfdbfe;color:#1d4ed8;}
.ar-in{width:100%;padding:9px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;}
.ar-lb{font-size:12px;font-weight:600;color:var(--gray-700);display:block;margin:10px 0 4px;}
</style>
<div style="max-width:680px;margin:0 auto;background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div style="margin-bottom:14px;">
    <h3 style="font-size:16px;font-weight:700;"><i class="fas fa-plus-circle" style="color:#16a34a;"></i> Add Record</h3>
    <select id="ar-case" onchange="arPick(this.value)" class="ar-in" style="margin-top:8px;font-weight:600;"><option value="">Loading cases...</option></select>
  </div>
  <div id="ar-body" style="display:none;">
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
      <button class="ar-tab on" data-t="medication" onclick="arTab('medication')"><i class="fas fa-pills"></i> Medication</button>
      <button class="ar-tab" data-t="procedure" onclick="arTab('procedure')"><i class="fas fa-syringe"></i> Procedure</button>
      <button class="ar-tab" data-t="vital" onclick="arTab('vital')"><i class="fas fa-heartbeat"></i> Vital</button>
      <button class="ar-tab" data-t="sample" onclick="arTab('sample')"><i class="fas fa-vial"></i> Sample</button>
      <button class="ar-tab" data-t="note" onclick="arTab('note')"><i class="fas fa-sticky-note"></i> Notes</button>
    </div>
    <div id="ar-item-box"><label class="ar-lb" id="ar-item-lb">Medication</label><input id="ar-item" list="ar-dl" class="ar-in" placeholder="Select medication..." oninput="arCharge();arSearch(this.value)"><datalist id="ar-dl"></datalist></div>
    <div id="ar-money" style="display:grid;grid-template-columns:2fr 1fr;gap:12px;">
      <div id="ar-dose-box"><label class="ar-lb">Dosage</label><input id="ar-dosage" class="ar-in" placeholder="e.g. 500mg"></div>
      <div id="ar-route-box"><label class="ar-lb">Route</label><select id="ar-route" class="ar-in"><?php foreach (['Oral','IV','IM','SC','Topical','Inhalation','Rectal','Other'] as $o) echo "<option>$o</option>"; ?></select></div>
      <div><label class="ar-lb">Quantity</label><input type="number" id="ar-qty" class="ar-in" value="1" min="1" oninput="arCharge()"></div>
    </div>
    <div id="ar-vital" style="display:none;grid-template-columns:repeat(3,1fr);gap:10px;">
      <?php foreach ([['bp','BP','120/80'],['temp','Temp','36.5'],['pulse','Pulse','80'],['spo2','SpO2','98'],['rr','RR','18'],['wt','Weight','70']] as $f): ?>
      <div><label class="ar-lb"><?php echo $f[1]; ?></label><input id="arv-<?php echo $f[0]; ?>" class="ar-in" placeholder="<?php echo $f[2]; ?>"></div>
      <?php endforeach; ?>
    </div>
    <div id="ar-sample-box" style="display:none;"><label class="ar-lb">Sample (type / site)</label><input id="ar-sample" class="ar-in" placeholder="e.g. Blood - malaria smear"></div>
    <label class="ar-lb">Notes</label><textarea id="ar-notes" rows="3" class="ar-in" placeholder="Additional notes..." style="resize:vertical;"></textarea>
    <div id="ar-charge" class="px" style="margin:12px 0;padding:10px 12px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;color:#166534;font-weight:700;font-size:13px;">Charge: 0 RWF</div>
    <button id="ar-save" onclick="arSave()" style="width:100%;padding:12px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:700;cursor:pointer;font-size:14px;"><i class="fas fa-save"></i> <span id="ar-save-t">Save &amp; Create Invoice</span></button>
    <div style="border-top:1px solid var(--gray-200);margin-top:18px;padding-top:12px;">
      <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Recent Records</div>
      <div id="em-treat-list"></div>
    </div>
  </div>
</div>

<script>
const emAPI = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=consultation/consult&action=emergency';
const apiBase = typeof _apiBase !== 'undefined' ? _apiBase : 'api.php';
let caseId = <?php echo $caseId ?: 'null'; ?>, arType = 'medication', arMeds = [], arSvcs = [], arMe = 0, arAdmin = false, arCases = {};
function eEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
const arIcons = {medication:'fa-pills',iv_fluid:'fa-pills',procedure:'fa-syringe',oxygen:'fa-syringe',dressing:'fa-syringe',vital:'fa-heartbeat',sample:'fa-vial',note:'fa-sticky-note',other:'fa-sticky-note'};
const arLabels = {medication:'Medication',procedure:'Procedure'};

async function arInit(){
  const sel = document.getElementById('ar-case');
  try{
    const j = await (await fetch(emAPI+'&status=active')).json();
    (j.data||[]).forEach(c => arCases[c.id] = c);
    sel.innerHTML = '<option value="">Select an active case...</option>' + (j.data||[]).map(c => `<option value="${c.id}" ${c.id==caseId?'selected':''}>${eEsc(c.patient_name||'Unknown patient')}${c.bed_label?' | '+eEsc(c.bed_label):''} | ${eEsc((c.chief_complaint||'').substring(0,30))}</option>`).join('');
    const s = await (await fetch(emAPI+'&sub_action=staff')).json(); arMe = s.success ? s.data.me : 0; arAdmin = s.success && !!s.data.admin;
  }catch(e){ sel.innerHTML = '<option value="">Could not load cases</option>'; }
  try{ const r=await (await fetch(apiBase+'?endpoint=pharmacy/items&priced=1&is_medication=1&limit=500')).json(); if(r.success) arMeds=r.data; }catch(e){}
  try{ const r=await (await fetch(apiBase+'?endpoint=patients/billing&action=services&priced=1&category=procedure,nursing,other')).json(); if(r.success) arSvcs=r.data; }catch(e){}
  if(caseId) arPick(caseId);
}
function arPick(id){
  caseId = parseInt(id) || null;
  document.getElementById('ar-body').style.display = caseId ? 'block' : 'none';
  if(caseId){ history.replaceState(null,'','emergency.php?module=emergency&sub=treatment&case_id='+caseId); arTab(arType); arLoad(); }
}
function arTab(t){
  arType = t;
  document.querySelectorAll('.ar-tab').forEach(b => b.classList.toggle('on', b.dataset.t === t));
  const priced = t === 'medication' || t === 'procedure';
  const show = (id, on, d) => document.getElementById(id).style.display = on ? (d||'block') : 'none';
  show('ar-item-box', priced); show('ar-money', priced, 'grid'); show('ar-dose-box', t === 'medication'); show('ar-route-box', t === 'medication');
  show('ar-vital', t === 'vital', 'grid'); show('ar-sample-box', t === 'sample');
  document.getElementById('ar-money').style.gridTemplateColumns = t === 'medication' ? '2fr 1fr 1fr' : '1fr';
  document.getElementById('ar-charge').style.display = priced && arAdmin ? 'block' : 'none';
  document.getElementById('ar-save-t').textContent = priced ? 'Save & Create Invoice' : 'Save Record';
  if(priced){
    document.getElementById('ar-item-lb').textContent = arLabels[t];
    document.getElementById('ar-item').placeholder = 'Select ' + arLabels[t].toLowerCase() + '...';
    document.getElementById('ar-item').value = '';
    document.getElementById('ar-dl').innerHTML = (t === 'medication' ? arMeds : arSvcs).map(x => `<option value="${eEsc(x.name)}" ${arAdmin ? `label="${Math.round(parseFloat(t === 'medication' ? x.selling_price : x.unit_price) || 0).toLocaleString()} RWF"` : ''}></option>`).join('');
  }
  arCharge();
}
// The first load is capped (alphabetical), so look the typed text up on the server and add what it finds to the list
let arSrchT = null;
function arSearch(q){
  clearTimeout(arSrchT); q = q.trim();
  if(q.length < 2) return;
  const t = arType;
  arSrchT = setTimeout(async () => {
    const url = t === 'medication' ? apiBase+'?endpoint=pharmacy/items&priced=1&is_medication=1&limit=100&search='+encodeURIComponent(q)
      : apiBase+'?endpoint=patients/billing&action=services&priced=1&category=procedure,nursing,other&search='+encodeURIComponent(q);
    try{
      const j = await (await fetch(url)).json();
      if(!j.success || t !== arType) return;
      const list = t === 'medication' ? arMeds : arSvcs;
      const have = new Set(list.map(x => x.id));
      j.data.forEach(x => { if(!have.has(x.id)) list.push(x); });
      document.getElementById('ar-dl').innerHTML = list.map(x => `<option value="${eEsc(x.name)}" ${arAdmin ? `label="${Math.round(parseFloat(t === 'medication' ? x.selling_price : x.unit_price) || 0).toLocaleString()} RWF"` : ''}></option>`).join('');
    }catch(e){}
  }, 250);
}
function arPicked(){
  const name = document.getElementById('ar-item').value.trim().toLowerCase();
  if(!name) return null;
  const list = arType === 'medication' ? arMeds : arSvcs;
  const x = list.find(m => String(m.name).toLowerCase() === name);
  return x ? {id:x.id, name:x.name, price:parseFloat(arType === 'medication' ? x.selling_price : x.unit_price) || 0} : null;
}
function arCharge(){
  const p = arPicked(), q = parseFloat(document.getElementById('ar-qty').value) || 0;
  document.getElementById('ar-charge').textContent = 'Charge: ' + Math.round((p ? p.price : 0) * q).toLocaleString() + ' RWF';
}
async function arSave(){
  if(!caseId) return;
  const v = id => document.getElementById(id).value.trim();
  const body = {case_id: caseId, treatment_type: arType, notes: v('ar-notes'), quantity: 1, unit_price: 0};
  if(arType === 'medication' || arType === 'procedure'){
    const p = arPicked();
    if(!p) return alert('Pick the ' + arLabels[arType].toLowerCase() + ' from the list.');
    Object.assign(body, {description: p.name, unit_price: p.price, quantity: parseFloat(v('ar-qty')) || 1, create_invoice: true});
    body[arType === 'medication' ? 'item_id' : 'service_id'] = p.id;
    if(arType === 'medication') body.dosage = [v('ar-dosage'), v('ar-route')].filter(Boolean).join(' · '); // route kept inside dosage text, no new column
  } else if(arType === 'vital'){
    const f = [['BP','bp'],['T','temp'],['P','pulse'],['SpO2','spo2'],['RR','rr'],['Wt','wt']].map(([l,k]) => l+':'+v('arv-'+k));
    if(!['bp','temp','pulse','spo2','rr','wt'].some(k => v('arv-'+k))) return alert('Enter at least one vital sign.');
    body.description = 'Vitals: ' + f.join(' ');
  } else if(arType === 'sample'){
    if(!v('ar-sample')) return alert('Enter the sample.');
    body.description = 'Sample: ' + v('ar-sample');
  } else {
    if(!v('ar-notes')) return alert('Write a note.');
    body.description = 'Note';
  }
  const btn = document.getElementById('ar-save'); btn.disabled = true;
  try{
    const j = await (await fetch(emAPI+'&sub_action=add_treatment', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)})).json();
    if(!j.success) return alert('Error: '+j.message);
    ['ar-notes','ar-dosage','ar-sample'].forEach(i => document.getElementById(i).value = '');
    document.querySelectorAll('#ar-vital input').forEach(i => i.value = '');
    document.getElementById('ar-qty').value = '1'; document.getElementById('ar-item').value = ''; arCharge(); arLoad();
  } catch(e){ alert('Failed: '+e.message); } finally { btn.disabled = false; }
}
function arEdit(id, qty){
  const sp = document.getElementById('ar-q-'+id);
  sp.innerHTML = `<input type="number" id="ar-eq-${id}" value="${qty}" min="0.01" step="any" style="width:70px;padding:2px 4px;border:1px solid var(--gray-300);border-radius:4px;font-size:12px;"> <a href="#" onclick="arEditSave(${id});return false;" style="color:#16a34a;" title="Save"><i class="fas fa-check"></i></a> <a href="#" onclick="arLoad();return false;" style="color:var(--gray-500);" title="Cancel"><i class="fas fa-times"></i></a>`;
  document.getElementById('ar-eq-'+id).focus();
}
async function arEditSave(id){
  const q = parseFloat(document.getElementById('ar-eq-'+id).value);
  if(!(q > 0)) return alert('Quantity must be more than 0.');
  const j = await (await fetch(emAPI+'&sub_action=treatment&id='+id, {method:'PUT', headers:{'Content-Type':'application/json'}, body:JSON.stringify({quantity:q})})).json();
  if(!j.success) return alert(j.message);
  arLoad();
}
async function arDel(id){
  if(!confirm('Delete this record? Its invoice line is removed too.')) return;
  const j = await (await fetch(emAPI+'&sub_action=treatment&id='+id, {method:'DELETE'})).json();
  if(!j.success) return alert(j.message);
  arLoad();
}
async function arLoad(){
  const div = document.getElementById('em-treat-list');
  try{
    const j = await (await fetch(emAPI+'&sub_action=treatments&case_id='+caseId)).json();
    div.innerHTML = j.success && j.data.length ? j.data.map(t => `<div style="display:flex;justify-content:space-between;gap:10px;padding:7px 4px;border-bottom:1px solid var(--gray-100);font-size:12px;">
      <div><i class="fas ${arIcons[t.treatment_type]||'fa-sticky-note'}" style="color:#2563eb;"></i> ${eEsc(t.description)}${t.dosage?' ('+eEsc(t.dosage)+')':''}${(t.treatment_type==='medication'||t.treatment_type==='procedure')?' x<span id="ar-q-'+t.id+'">'+parseFloat(t.quantity)+'</span>'+(arAdmin&&parseFloat(t.unit_price)>0?' = '+Math.round(t.quantity*t.unit_price).toLocaleString()+' RWF':''):''}${t.notes?' <span style="color:var(--gray-500);">- '+eEsc(t.notes)+'</span>':''} <em style="color:var(--gray-500);">— ${eEsc(t.by_name||'')}</em>${t.invoice_no?' <span style="color:#166534;">['+eEsc(t.invoice_no)+']</span>':''}</div>
      <div style="white-space:nowrap;color:var(--gray-400);">${new Date(String(t.administered_at).replace(' ','T')).toLocaleString()} ${t.can_change?((t.treatment_type==='medication'||t.treatment_type==='procedure'?'<a href="#" onclick="arEdit('+t.id+','+parseFloat(t.quantity)+');return false;" style="color:#2563eb;margin-left:8px;" title="Edit quantity"><i class="fas fa-pen"></i></a>':'')+'<a href="#" onclick="arDel('+t.id+');return false;" style="color:#dc2626;margin-left:8px;" title="Delete"><i class="fas fa-trash"></i></a>'):''}</div></div>`).join('')
      : '<div style="padding:12px;text-align:center;color:var(--gray-400);font-size:12px;">No records yet.</div>';
  }catch(e){}
}
arInit();
</script>

<?php elseif ($subModule == 'admitted'): ?>
<!-- ====== ADMITTED: every patient admitted in Emergency (any status) ====== -->
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
    <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-bed" style="color:#dc2626;"></i> Admitted in Emergency</h3>
    <button onclick="emAdmLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-sync-alt"></i></button>
  </div>
  <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:auto;">
    <table style="width:100%;border-collapse:collapse;font-size:13px;">
      <thead><tr style="background:var(--gray-50);"><?php foreach (['Patient','Admission Date','Type','Triage','Complaint','Bed','Care Team','Status','Closed'] as $h) echo '<th style="padding:10px;text-align:left;white-space:nowrap;">'.$h.'</th>'; ?></tr></thead>
      <tbody id="em-adm-tbody"><tr><td colspan="9" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
    </table>
  </div>
</div>
<script>
function eEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
async function emAdmLoad(){
  const tbody = document.getElementById('em-adm-tbody');
  try{
    const j = await (await fetch((typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=consultation/consult&action=emergency')).json();
    const colors = {red:'#dc2626',orange:'#ea580c',yellow:'#ca8a04',green:'#16a34a',blue:'#2563eb'};
    const live = {triage:'Active',treatment:'Active',observation:'Active'};
    const dt = v => v ? new Date(String(v).replace(' ','T')).toLocaleString() : '—';
    tbody.innerHTML = j.success && j.data.length ? j.data.map(c => `<tr style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:8px 10px;font-weight:500;">${eEsc(c.patient_name||'Unknown')}</td>
      <td style="padding:8px 10px;font-size:12px;white-space:nowrap;">${dt(c.admitted_at)}</td>
      <td style="padding:8px 10px;font-size:12px;">${eEsc(c.admission_type||'—')}</td>
      <td style="padding:8px 10px;"><span style="text-transform:uppercase;font-size:11px;font-weight:700;color:${colors[c.triage_level]||'#6b7280'};">${eEsc(c.triage_level)}</span></td>
      <td style="padding:8px 10px;font-size:12px;">${eEsc((c.chief_complaint||'').substring(0,40))}</td>
      <td style="padding:8px 10px;font-size:12px;">${c.bed_label?eEsc(c.bed_label):'—'}</td>
      <td style="padding:8px 10px;font-size:12px;">${c.team?eEsc(c.team):'—'}</td>
      <td style="padding:8px 10px;font-size:12px;"><span style="text-transform:capitalize;">${live[c.status]||eEsc(c.status)}</span>${c.status==='admitted'?'<div style="font-size:11px;color:#7c3aed;">sent to ward</div>':''}</td>
      <td style="padding:8px 10px;font-size:12px;white-space:nowrap;">${dt(c.discharged_at)}</td></tr>`).join('')
      : '<tr><td colspan="9" style="padding:30px;text-align:center;color:var(--gray-400);">No admissions yet.</td></tr>';
  }catch(e){ tbody.innerHTML = '<tr><td colspan="9" style="color:red;padding:20px;">Error: '+e.message+'</td></tr>'; }
}
emAdmLoad();
</script>

<?php elseif ($subModule == 'discharged'): ?>
<!-- ====== CLOSED / ADMITTED ====== -->
<?php $isAdmitted = $subModule == 'admitted'; ?>
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
    <h3 style="font-size:16px;font-weight:600;"><?php echo $isAdmitted ? '<i class="fas fa-bed" style="color:#7c3aed;"></i> Admitted from Emergency' : '<i class="fas fa-check-circle" style="color:#16a34a;"></i> Closed Cases'; ?></h3>
    <button onclick="emDischLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-sync-alt"></i></button>
  </div>
  <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
    <table style="width:100%;border-collapse:collapse;font-size:13px;">
      <thead><tr style="background:var(--gray-50);"><th style="padding:10px;text-align:left;">Patient</th><th style="padding:10px;text-align:left;">Complaint</th><th style="padding:10px;text-align:left;">Triage</th><th style="padding:10px;text-align:left;">Doctor</th><th style="padding:10px;text-align:left;">Nurse</th><th style="padding:10px;text-align:left;">Outcome</th><th style="padding:10px;text-align:left;">Plan / next</th><th style="padding:10px;text-align:left;">Arrived</th><th style="padding:10px;text-align:left;">Closed</th><th style="padding:10px;text-align:center;">File</th></tr></thead>
      <tbody id="em-disch-tbody"><tr><td colspan="10" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
    </table>
  </div>
</div>
<script>
function eEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
async function emDischLoad(){
  try{
    const r = await fetch((typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=consultation/consult&action=emergency&status=<?php echo $isAdmitted ? 'admitted' : 'closed'; ?>');
    const j = await r.json();
    const tbody = document.getElementById('em-disch-tbody');
    if(j.success && j.data && j.data.length){
      tbody.innerHTML = j.data.map(c=>`<tr style="border-bottom:1px solid var(--gray-100);">
        <td style="padding:8px 10px;font-weight:500;">${eEsc(c.patient_name||'Unknown')}</td>
        <td style="padding:8px 10px;font-size:12px;">${eEsc((c.chief_complaint||'').substring(0,40))}</td>
        <td style="padding:8px 10px;"><span style="text-transform:uppercase;font-size:11px;font-weight:600;">${c.triage_level}</span></td>
        <td style="padding:8px 10px;font-size:12px;">${eEsc(c.doctor_name||'—')}${window.DSW ? DSW.btn(c.visit_id) : ''}</td>
        <td style="padding:8px 10px;font-size:12px;">${eEsc(c.nurse_name||'—')}</td>
        <td style="padding:8px 10px;font-size:12px;"><span style="text-transform:capitalize;">${eEsc(c.status)}</span>${c.status==='admitted' ? '<div style="font-size:11px;color:#7c3aed;">'+(c.ward_bed ? eEsc(c.ward_bed) : (c.awaiting_bed>0 ? 'Awaiting bed' : 'Left ward'))+'</div>' : ''}</td>
        <td style="padding:8px 10px;font-size:12px;">${eEsc(c.treatment_notes||'—')}</td>
        <td style="padding:8px 10px;font-size:12px;">${c.admitted_at?new Date(c.admitted_at).toLocaleString():'—'}</td>
        <td style="padding:8px 10px;font-size:12px;">${c.discharged_at?new Date(c.discharged_at).toLocaleString():'—'}</td>
        <td style="padding:8px 10px;text-align:center;">${c.patient_id ? `<button onclick="emViewFile(${c.id})" style="padding:5px 12px;background:var(--primary-color);color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;"><i class="fas fa-folder-open"></i> View</button>` : '—'}</td>
      </tr>`).join('');
      window._emDisch = Object.fromEntries(j.data.map(c => [c.id, c]));
    } else tbody.innerHTML='<tr><td colspan="10" style="padding:30px;text-align:center;color:var(--gray-400);"><?php echo $isAdmitted ? 'No admitted cases.' : 'No closed cases.'; ?></td></tr>';
  } catch(e){}
}
emDischLoad();
// View: the closed case's whole record, read only (ER case + treatments, and the visit's vitals, consultation, prescriptions, medication given, lab, nurse records)
async function emViewFile(id){
  const c = (window._emDisch || {})[id]; if(!c) return;
  const api = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php');
  const get = async u => { try{ const j = await (await fetch(api + u)).json(); return j.success ? j.data : null; }catch(e){ return null; } };
  const dt = t => t ? new Date(String(t).replace(' ','T')).toLocaleString() : '—';
  const sec = (icon, color, title, body) => body ? `<div style="margin-bottom:16px;"><h4 style="font-size:13px;font-weight:700;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;"><i class="fas ${icon}" style="color:${color};"></i> ${title}</h4>${body}</div>` : '';
  const box = h => `<div style="background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;padding:10px 14px;font-size:12px;">${h}</div>`;
  const row = (k, v) => v ? `<div style="padding:4px 0;border-bottom:1px solid var(--gray-100);"><strong style="color:var(--gray-600);">${k}:</strong> ${eEsc(v)}</div>` : '';
  const tbl = (head, rows) => rows.length ? `<table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:var(--gray-50);">${head.map(h => `<th style="text-align:left;padding:5px 6px;border-bottom:1px solid var(--gray-200);">${h}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map(x => `<td style="padding:5px 6px;border-bottom:1px solid var(--gray-100);">${eEsc(x == null ? '' : x)}</td>`).join('')}</tr>`).join('')}</tbody></table>` : '';

  let m = document.getElementById('em-file-modal'); if(m) m.remove();
  m = document.createElement('div'); m.id = 'em-file-modal';
  m.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;display:flex;align-items:flex-start;justify-content:center;padding:30px 12px;overflow:auto;';
  m.onclick = e => { if(e.target === m) m.remove(); };
  m.innerHTML = `<div style="background:white;border-radius:12px;max-width:900px;width:100%;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.3);">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px;">
      <div><h3 style="font-size:18px;font-weight:700;"><i class="fas fa-folder-open" style="color:var(--primary-color);"></i> ${eEsc(c.patient_name || 'Patient')}</h3>
        <div style="font-size:12px;color:var(--gray-500);">${eEsc(c.patient_no || '')}${c.visit_no ? ' · Visit ' + eEsc(c.visit_no) : ''} · <span style="color:#b91c1c;font-weight:600;">Closed — view only</span></div></div>
      <div style="display:flex;gap:8px;"><button onclick="emPrintFile()" style="padding:6px 12px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;"><i class="fas fa-print"></i> Print</button>
      <button onclick="document.getElementById('em-file-modal').remove()" style="border:none;background:none;font-size:24px;cursor:pointer;line-height:1;">&times;</button></div>
    </div>
    <div id="em-file-body"><p style="text-align:center;color:var(--gray-400);padding:30px;"><i class="fas fa-spinner fa-spin"></i> Loading record...</p></div></div>`;
  document.body.appendChild(m);

  const vid = c.visit_id ? +c.visit_id : 0, pid = +c.patient_id;
  const [treat, vitals, cons, rx, labs, meds, links] = await Promise.all([
    get('?endpoint=consultation/consult&action=emergency&sub_action=treatments&case_id=' + id),
    vid ? get('?endpoint=settings/vital-signs&action=records&visit_id=' + vid) : null,
    vid ? get('?endpoint=consultation/consult&action=consultation&visit_id=' + vid) : null,
    vid ? get('?endpoint=pharmacy/prescriptions&visit_id=' + vid) : null,
    vid ? get('?endpoint=consultation/consult&action=lab_orders&visit_id=' + vid) : null,
    get('?endpoint=consultation/consult&action=patient_meds&patient_id=' + pid),
    get('?endpoint=consultation/consult&action=patient_nurse_links&patient_id=' + pid)
  ]);
  let h = '';
  h += sec('fa-ambulance', '#dc2626', 'Emergency case', box(
    row('Triage', (c.triage_level || '').toUpperCase()) + row('Chief complaint', c.chief_complaint) + row('Arrival', c.arrival_mode) + row('Consciousness', c.consciousness)
    + row('Vitals at arrival', ['BP ' + (c.vitals_bp || '—'), 'Pulse ' + (c.vitals_pulse || '—'), 'T ' + (c.vitals_temp || '—'), 'SpO2 ' + (c.vitals_spo2 || '—'), 'RR ' + (c.vitals_rr || '—')].join(' · '))
    + row('Care team', c.team) + row('Outcome', c.status) + row('Plan / next', c.treatment_notes) + row('Arrived', dt(c.admitted_at || c.created_at)) + row('Closed', dt(c.discharged_at))));
  if(treat && treat.length) h += sec('fa-notes-medical', '#16a34a', 'Emergency treatments', tbl(['When','Type','Record','Dosage','Qty','By','Notes'],
    treat.map(t => [dt(t.administered_at), t.treatment_type, t.description, t.dosage || '', t.quantity || '', t.by_name || '', t.notes || ''])));
  if(vitals && vitals.length) h += sec('fa-heartbeat', '#dc2626', 'Vital signs', `<div style="display:flex;flex-wrap:wrap;gap:8px;">${vitals.map(v => `<div style="background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;padding:6px 10px;"><div style="font-size:11px;color:var(--gray-500);">${eEsc(v.sign_name || 'Vital')}</div><div style="font-weight:700;">${eEsc(v.value || '—')} ${eEsc(v.unit || '')}</div></div>`).join('')}</div>`);
  (cons || []).forEach(x => {
    h += sec('fa-stethoscope', 'var(--primary-color)', 'Consultation' + (x.department_name ? ' — ' + eEsc(x.department_name) : ''), box(
      row('Chief complaints', x.chief_complaint) + row('Past medical history', x.history) + row('Antecedents', x.antecedents) + row("Complement d'anamnèse", x.complement_anamnese)
      + row('Physical examination', x.examination) + row('Echographic', x.echographic) + row('Differential diagnosis', x.differential_diagnosis) + row('Final diagnosis', x.diagnosis) + row('Management and follow up', x.treatment_plan)
      + row('Medication note', x.prescription_note) + row('Notes', x.notes) + row('Doctor', x.doctor_name || x.completed_name)));
  });
  const rxl = (rx && (rx.prescriptions || rx)) || [];
  if(rxl.length) h += sec('fa-prescription', '#16a34a', 'Prescriptions', tbl(['Rx','Medication','Dose','Frequency','Duration','Qty','Status'],
    rxl.flatMap(p => (p.items || []).map(it => [p.prescription_no || p.id, it.medication_name || it.item_name || '', it.dosage || '', it.frequency || '', it.duration || '', it.quantity || '', it.status || p.status || '']))));
  const ml = ((meds && meds.given) || []).filter(x => !vid || +x.visit_id === vid);
  if(ml.length) h += sec('fa-pills', '#0d9488', 'Medication given', tbl(['When','Medication','Dosage','Qty','Given by'], ml.map(x => [dt(x.given_at), x.medication, x.dosage || '', x.quantity || '', x.given_by || ''])));
  if(labs && labs.length) h += sec('fa-flask', '#2563eb', 'Lab tests', tbl(['Test','Status','Ordered'], labs.map(l => [l.test_name || l.description || 'Lab test', l.status || 'pending', dt(l.ordered_at || l.created_at)])));
  const nl = (links || []).filter(x => !c.visit_no || x.visit_no === c.visit_no);
  if(nl.length) h += sec('fa-user-nurse', '#b45309', 'Nurse records', tbl(['When','Type','Record','Nurse','Doctor'], nl.map(x => [dt(x.created_at), x.kind, x.summary, x.nurse_name || '', x.doctor_name || ''])));
  document.getElementById('em-file-body').innerHTML = h || '<p style="color:var(--gray-400);text-align:center;">No records.</p>';
}
function emPrintFile(){
  const b = document.getElementById('em-file-modal'); if(!b) return;
  const w = window.open('', '_blank'); if(!w) return alert('Allow pop-ups to print.');
  w.document.write('<html><head><title>Patient record</title><style>body{font-family:system-ui,Segoe UI,sans-serif;font-size:12px;padding:20px}button{display:none}table{width:100%;border-collapse:collapse}td,th{border-bottom:1px solid #ddd;padding:4px 6px;text-align:left}</style></head><body>' + (window.letterhead ? window.letterhead() : '') + b.firstElementChild.innerHTML + '</body></html>');
  w.document.close(); w.onload = () => w.print();
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

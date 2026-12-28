<?php
// physiotherapy.php — Physiotherapy packages ("abonnement"): self-pay patients pay all prescribed sessions in advance, then use them one by one.
// Opened from the sidebar, or from a physiotherapy order in the consultation (?visit_id=&service_id=). Rules: includes/physio_packages.php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/physio_packages.php';
if (!canUsePage($pdo, PHYSIO_PAGE)) {
    echo '<p style="padding:40px;text-align:center;color:var(--gray-500);">You do not have access to this page. Ask an administrator to grant it in Roles &amp; Access.</p>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}
?>
<style>
.ph-card{background:#fff;border-radius:var(--radius);box-shadow:var(--shadow);padding:20px;margin-bottom:20px}
.ph-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px}
.ph-card label{display:block;font-size:12px;font-weight:600;color:var(--gray-700);margin-bottom:4px}
.ph-in{width:100%;padding:9px 11px;border:1px solid var(--gray-300);border-radius:6px;font-size:13px;background:#fff;box-sizing:border-box}
.ph-btn{padding:8px 14px;border:1px solid transparent;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;color:#fff;background:var(--primary-color)}
.ph-btn.ok{background:#16a34a}.ph-btn.line{background:#fff;color:var(--gray-700);border-color:var(--gray-300)}.ph-btn.bad{background:#fff;color:#b91c1c;border-color:#fca5a5}
.ph-btn:disabled{opacity:.5;cursor:default}
.ph-tbl{width:100%;border-collapse:collapse;font-size:13px}
.ph-tbl th{background:var(--gray-50);text-align:left;padding:10px 12px;font-weight:600;color:var(--gray-700)}
.ph-tbl td{padding:10px 12px;border-top:1px solid var(--gray-100);vertical-align:top}
.ph-sub{font-size:11px;color:var(--gray-500)}
.ph-pill{display:inline-block;padding:2px 9px;border-radius:10px;font-size:11px;font-weight:600}
.ph-drop{position:absolute;left:0;right:0;top:100%;z-index:50;background:#fff;border:1px solid var(--gray-200);border-radius:6px;box-shadow:var(--shadow);max-height:260px;overflow:auto;display:none}
.ph-drop div{padding:8px 11px;font-size:13px;cursor:pointer;border-bottom:1px solid var(--gray-100)}
.ph-drop div:hover{background:var(--gray-50)}
.ph-modal{display:none;position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.5);align-items:center;justify-content:center;padding:20px}
.ph-modal>div{background:#fff;border-radius:12px;width:560px;max-width:95vw;max-height:90vh;overflow:auto;padding:22px}
</style>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px;">
  <div>
    <h2 style="font-size:24px;font-weight:600;color:var(--gray-900);">Physiotherapy Packages (Abonnement)</h2>
    <p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Self-pay patients pay all their sessions in advance, then use them one by one.</p>
  </div>
  <button class="ph-btn" onclick="phForm(true)" style="padding:10px 18px;font-size:13px;"><i class="fas fa-plus"></i> New package</button>
</div>

<div class="ph-card" id="ph-form" style="display:none;">
  <h3 style="font-size:16px;font-weight:600;margin-bottom:14px;">New package</h3>
  <div class="ph-grid" style="margin-bottom:14px;">
    <div style="position:relative;grid-column:span 2;"><label for="ph-visit">Patient (open self-pay visit) *</label>
      <input id="ph-visit" class="ph-in" autocomplete="off" placeholder="Name, patient number, phone or visit no." oninput="phFindVisit()" onfocus="phFindVisit()"><div class="ph-drop" id="ph-visit-list"></div></div>
    <div style="position:relative;grid-column:span 2;"><label for="ph-svc">Treatment *</label>
      <input id="ph-svc" class="ph-in" autocomplete="off" placeholder="Choose the patient first" disabled oninput="phSvc=null;phSvcList();phCalc()" onfocus="phSvcList()"><div class="ph-drop" id="ph-svc-list"></div></div>
  </div>
  <div class="ph-grid" style="margin-bottom:14px;">
    <div><label for="ph-week">Sessions per week *</label><input id="ph-week" class="ph-in" type="number" min="1" max="14" value="3" oninput="phAuto()"></div>
    <div><label for="ph-weeks">Number of weeks *</label><input id="ph-weeks" class="ph-in" type="number" min="1" max="52" value="4" oninput="phAuto()"></div>
    <div><label for="ph-total">Prescribed sessions *</label><input id="ph-total" class="ph-in" type="number" min="2" max="<?= PHYSIO_MAX_SESSIONS ?>" value="12" oninput="phCalc()"></div>
    <div><label for="ph-start">First day</label><input id="ph-start" class="ph-in" type="date" value="<?= date('Y-m-d') ?>"></div>
  </div>
  <label for="ph-notes">Notes</label><input id="ph-notes" class="ph-in" maxlength="1000" style="margin-bottom:14px;">
  <div id="ph-sum" style="background:var(--gray-50);border:1px solid var(--gray-200);border-radius:8px;padding:14px;margin-bottom:14px;font-size:14px;">Choose a treatment to see the total.</div>
  <div style="display:flex;gap:10px;"><button class="ph-btn ok" id="ph-save" onclick="phCreate()" style="padding:10px 18px;font-size:13px;"><i class="fas fa-file-invoice-dollar"></i> Send total to Billing</button>
    <button class="ph-btn line" onclick="phForm(false)">Cancel</button></div>
</div>

<div class="ph-card">
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px;">
    <select id="ph-filter" class="ph-in" style="width:auto;" onchange="phRender()" title="Status"><option value="">All packages</option><option value="unpaid">Waiting for payment</option><option value="active">Active</option><option value="finished">Finished</option><option value="stopped">Stopped</option></select>
    <input id="ph-q" class="ph-in" style="width:260px;margin-left:auto;" placeholder="Patient, number, phone or treatment" oninput="clearTimeout(phT);phT=setTimeout(phLoad,350)">
  </div>
  <div style="overflow-x:auto;"><table class="ph-tbl"><thead><tr><th>Patient</th><th>Treatment</th><th>Sessions</th><th>Bill</th><th>Status</th><th></th></tr></thead>
    <tbody id="ph-body"><tr><td colspan="6" style="text-align:center;padding:30px;color:var(--gray-400);">Loading...</td></tr></tbody></table></div>
</div>

<div class="ph-modal" id="ph-modal" onclick="if(event.target===this)phClose()"><div id="ph-modal-box"></div></div>

<script>
const PH_API=location.origin+(window.appBasePath ?? location.pathname.substring(0,location.pathname.lastIndexOf('/')))+'/api.php?endpoint=physiotherapy/packages&action=';
const PH_CLINICAL=<?= physio_is_clinical($pdo) ? 'true' : 'false' ?>, PH_ADMIN=<?= isUserAdmin($pdo) ? 'true' : 'false' ?>, PH_UID=<?= (int)($_SESSION['user_id'] ?? 0) ?>;
const PH_FROM=<?= json_encode(['visit' => (int)($_GET['visit_id'] ?? 0), 'service' => (int)($_GET['service_id'] ?? 0)]) ?>;
let phT, phVT, phRows=[], phVisit=null, phServices=[], phSvc=null;
const phE=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])), phN=v=>Math.round(+v||0).toLocaleString('en-US'), phV=id=>document.getElementById(id);
async function phGet(q){ try{ return await (await fetch(PH_API+q)).json(); }catch(e){ return {success:false,message:'Could not reach the server. Please try again.'}; } }
async function phPost(action,body){ try{ return await (await fetch(PH_API+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})).json(); }catch(e){ return {success:false,message:'Could not reach the server. Please try again.'}; } }

async function phLoad(){
  const q=phV('ph-q').value.trim(), j=await phGet('list&q='+encodeURIComponent(q));
  if(phV('ph-q').value.trim()!==q) return;   // typed on: a newer search is coming
  if(!j.success){ phV('ph-body').innerHTML='<tr><td colspan="6" style="text-align:center;padding:30px;color:#b91c1c;">'+phE(j.message)+'</td></tr>'; return; }
  phRows=j.data; phRender();
}
const phStatus={unpaid:['Waiting for payment','#fef3c7','#92400e'],active:['Active','#dcfce7','#166534'],finished:['Finished','#dbeafe','#1e40af'],stopped:['Stopped','#f3f4f6','#4b5563']};
function phRender(){
  const f=phV('ph-filter').value, list=phRows.filter(r=>!f||r.status===f), today='<?= date('Y-m-d') ?>';
  phV('ph-body').innerHTML=list.length?list.map(r=>{
    const s=phStatus[r.status], late=r.status==='active'&&r.end_date<today;
    return `<tr><td><b>${phE(r.patient_name)}</b><div class="ph-sub">${phE(r.patient_no)}${r.phone?' · '+phE(r.phone):''}</div></td>
      <td>${phE(r.service_name)}<div class="ph-sub">${+r.per_week} per week, ${+r.weeks} week(s) · ${phE(r.start_date)} to ${phE(r.end_date)}</div>${r.notes?`<div class="ph-sub">${phE(r.notes)}</div>`:''}</td>
      <td><b>${r.used} of ${r.sessions}</b> used<div class="ph-sub">${r.status==='active'?r.left+' left':''}${r.last_session?' · last '+phE(r.last_session):''}</div></td>
      <td>${phN(r.total)} RWF<div class="ph-sub">${phE(r.invoice_no)} · ${phN(r.unit_price)} per session</div>${r.status==='unpaid'?`<div class="ph-sub" style="color:#b91c1c;">${phN(r.balance)} RWF to pay</div>`:''}</td>
      <td><span class="ph-pill" style="background:${s[1]};color:${s[2]};">${s[0]}</span>${late?'<div class="ph-sub" style="color:#b45309;">Planned period is over</div>':''}${r.stop_reason?`<div class="ph-sub">${phE(r.stop_reason)}</div>`:''}</td>
      <td style="white-space:nowrap;text-align:right;">${PH_CLINICAL&&r.status==='active'?`<button class="ph-btn ok" onclick="phSession(${r.id})"><i class="fas fa-check"></i> Record session</button> `:''}<button class="ph-btn line" onclick="phHistory(${r.id})">Sessions</button>${r.status==='unpaid'||r.status==='active'?` <button class="ph-btn bad" onclick="phStop(${r.id})">Stop</button>`:''}</td></tr>`;
  }).join(''):'<tr><td colspan="6" style="text-align:center;padding:30px;color:var(--gray-400);">No packages.</td></tr>';
}

// ---- new package ----
function phForm(show){
  phV('ph-form').style.display=show?'block':'none';
  if(show) return phV('ph-visit').focus();
  phVisit=phSvc=null; phServices=[]; ['ph-visit','ph-svc','ph-notes'].forEach(i=>phV(i).value=''); phV('ph-svc').disabled=true; phV('ph-svc').placeholder='Choose the patient first'; phCalc();
}
function phFindVisit(){
  if(phVisit&&phV('ph-visit').value!==phVisit.label){ phVisit=phSvc=null; phServices=[]; phV('ph-svc').value=''; phV('ph-svc').disabled=true; phCalc(); }
  clearTimeout(phVT); phVT=setTimeout(async()=>{
    const q=phVisit?'':phV('ph-visit').value.trim(), j=await phGet('visits&q='+encodeURIComponent(q)), d=phV('ph-visit-list');
    window._phVisits=j.success?j.data:[];
    d.innerHTML=j.success?(j.data.map((v,i)=>`<div onclick="phPickVisit(_phVisits[${i}])"><b>${phE(v.patient_name)}</b> <span class="ph-sub">${phE(v.patient_no)} · ${phE(v.visit_no)} · ${phE(v.visit_date)}</span></div>`).join('')||'<div>No open self-pay visit found</div>'):'<div>'+phE(j.message)+'</div>';
    d.style.display='block';
  },250);
}
async function phPickVisit(v){
  phV('ph-visit-list').style.display='none';
  if(!+v.self_pay) return alert('Packages are for self-pay patients only. This visit is paid by an insurance.');
  phVisit=v; v.label=v.patient_name+' ('+v.visit_no+')'; phV('ph-visit').value=v.label; phSvc=null; phV('ph-svc').value='';
  const j=await phGet('services&visit_id='+v.id);
  if(phVisit!==v) return;
  if(!j.success) return alert(j.message);
  phServices=j.data; phV('ph-svc').disabled=false; phV('ph-svc').placeholder='Type to search a treatment'; phCalc();
}
function phSvcList(){
  const q=phSvc?'':phV('ph-svc').value.toLowerCase().trim(), d=phV('ph-svc-list');
  d.innerHTML=phServices.map((s,i)=>s.name.toLowerCase().includes(q)?`<div onclick="phPickSvc(phServices[${i}])">${phE(s.name)} <span class="ph-sub">${phN(s.price)} RWF per session</span></div>`:'').join('')||'<div>Nothing found</div>';
  d.style.display='block';
}
function phPickSvc(s){ phSvc=s; phV('ph-svc').value=s.name; phV('ph-svc-list').style.display='none'; phCalc(); }
function phAuto(){ phV('ph-total').value=(parseInt(phV('ph-week').value)||0)*(parseInt(phV('ph-weeks').value)||0)||''; phCalc(); }
function phCalc(){
  const n=parseInt(phV('ph-total').value)||0;
  phV('ph-sum').innerHTML=phSvc&&n?`${n} sessions × ${phN(phSvc.price)} RWF = <b style="font-size:18px;">${phN(n*phSvc.price)} RWF</b> <span class="ph-sub">to pay in full before the first session</span>`:'Choose a treatment to see the total.';
}
async function phCreate(){
  if(!phVisit) return alert('Choose the patient from the list.');
  if(!phSvc) return alert('Choose the treatment from the list.');
  const n=parseInt(phV('ph-total').value)||0, b=phV('ph-save');
  if(n<2) return alert('Enter the number of prescribed sessions (2 or more).');
  if(!confirm(phVisit.patient_name+'\n'+phSvc.name+'\n\n'+n+' sessions × '+phN(phSvc.price)+' = '+phN(n*phSvc.price)+' RWF\n\nSend this total to Billing?')) return;
  b.disabled=true;
  const j=await phPost('create',{visit_id:+phVisit.id,service_id:phSvc.id,per_week:+phV('ph-week').value,weeks:+phV('ph-weeks').value,sessions:n,start_date:phV('ph-start').value,notes:phV('ph-notes').value});
  b.disabled=false; alert(j.message);
  if(j.success){ phForm(false); phLoad(); }
}

// ---- sessions ----
function phOpen(html){ phV('ph-modal-box').innerHTML=html; phV('ph-modal').style.display='flex'; }
function phClose(){ phV('ph-modal').style.display='none'; }
const phRow=id=>phRows.find(r=>+r.id===+id), phHead=(t,r)=>`<h3 style="font-size:17px;font-weight:600;">${t}</h3><p class="ph-sub" style="margin:4px 0 14px;font-size:13px;">${phE(r.patient_name)} · ${phE(r.service_name)}</p>`;
function phSession(id){
  const r=phRow(id);
  phOpen(phHead('Record session '+(r.used+1)+' of '+r.sessions,r)+`<label style="font-size:12px;font-weight:600;">Date</label><input type="date" id="ph-s-date" class="ph-in" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" style="margin:4px 0 12px;">
    <label style="font-size:12px;font-weight:600;">Notes (progress, exercises)</label><textarea id="ph-s-notes" class="ph-in" rows="3" style="margin:4px 0 14px;"></textarea>
    <button class="ph-btn ok" id="ph-s-save" onclick="phSessionSave(${r.id})">Save session</button> <button class="ph-btn line" onclick="phClose()">Cancel</button>`);
}
async function phSessionSave(id){
  const b=phV('ph-s-save'); b.disabled=true;
  const j=await phPost('add_session',{id,session_date:phV('ph-s-date').value,notes:phV('ph-s-notes').value});
  b.disabled=false; alert(j.message); if(j.success) phClose(); phLoad();
}
async function phHistory(id){
  const r=phRow(id), j=await phGet('sessions&id='+id);
  if(!j.success) return alert(j.message);
  phOpen(phHead('Sessions used: '+r.used+' of '+r.sessions,r)+(j.data.length?'<table class="ph-tbl"><thead><tr><th>#</th><th>Date</th><th>By</th><th>Notes</th><th></th></tr></thead><tbody>'+j.data.map((s,i)=>`<tr><td>${i+1}</td><td>${phE(s.session_date)}</td><td>${phE(s.by_name)}</td><td>${phE(s.notes)}</td><td>${r.status!=='stopped'&&PH_CLINICAL&&(PH_ADMIN||+s.done_by===PH_UID)?`<button class="ph-btn bad" onclick="phUndo(${s.id},${id})">Remove</button>`:''}</td></tr>`).join('')+'</tbody></table>':'<p class="ph-sub">No session used yet.</p>')+'<div style="margin-top:14px;"><button class="ph-btn line" onclick="phClose()">Close</button></div>');
}
async function phUndo(sid,id){
  if(!confirm('Remove this session? It becomes available again for the patient.')) return;
  const j=await phPost('remove_session',{session_id:sid}); alert(j.message); await phLoad(); if(j.success) phHistory(id);
}
async function phStop(id){
  const r=phRow(id), back=Math.max(0,r.paid_amount-r.used*r.unit_price);
  const reason=prompt('Stop the package of '+r.patient_name+'?\n\nOnly the '+r.used+' session(s) used stay on the bill.'+(back>0?'\nAbout '+phN(back)+' RWF is then given back by the cashier.':'')+'\n\nReason:');
  if(reason===null) return;
  const j=await phPost('stop',{id,reason}); alert(j.message); phLoad();
}
document.addEventListener('click',e=>{ ['ph-visit','ph-svc'].forEach(i=>{ if(e.target.id!==i&&!e.target.closest('#'+i+'-list')) phV(i+'-list').style.display='none'; }); });
phLoad();
if(PH_FROM.visit) (async()=>{   // from the consultation: patient and treatment already chosen
  phForm(true); const j=await phGet('visits&visit_id='+PH_FROM.visit);
  if(!j.success||!j.data.length) return alert(j.message&&!j.success?j.message:'This visit is closed or was not found.');
  await phPickVisit(j.data[0]); const s=phServices.find(x=>x.id===PH_FROM.service); if(s) phPickSvc(s);
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

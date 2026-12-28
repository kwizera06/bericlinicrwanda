<?php
// visit-requests.php — Approvals > Visit Requests: requests to reopen a closed visit (sent from Visit Closure by doctors and nurses),
// or a completed consultation (sent from My Department; kind = consultation). Approving a visit unlocks it for every doctor and nurse;
// approving a consultation puts it back In Consultation for its department. Who may use this tab: admins, and anyone given "Visit Requests" in Roles & Access.
// Data and rules: handlers/workflow/workflow.php (reopen_requests scope=inbox, reopen_decide).
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/auth.php'; // canUsePage
if (!isUserAdmin($pdo) && !canUsePage($pdo, 'visit-requests.php')) {
    echo '<div style="padding:60px;text-align:center;color:var(--gray-500);"><i class="fas fa-lock" style="font-size:30px;margin-bottom:10px;display:block;"></i><h2 style="font-size:18px;">You do not have access to Visit Requests</h2><p style="font-size:13px;">Ask the administrator to give you this tab in Roles &amp; Access.</p></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}
?>
<style>
.vr-card{padding:14px;background:white;border-radius:8px;box-shadow:var(--shadow);text-align:center;}
.vr-card b{display:block;font-size:22px;font-weight:700;} .vr-card span{font-size:12px;color:var(--gray-500);}
.vr-box{background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;margin-bottom:18px;}
.vr-tbl{width:100%;border-collapse:collapse;font-size:13px;} .vr-tbl th{padding:10px 12px;text-align:left;background:var(--gray-50);border-bottom:2px solid var(--gray-200);white-space:nowrap;} .vr-tbl td{padding:10px 12px;border-bottom:1px solid var(--gray-100);vertical-align:top;}
.vr-btn{padding:7px 14px;border:none;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;transition:transform 140ms ease-out;white-space:nowrap;text-decoration:none;display:inline-block;} .vr-btn:active{transform:scale(0.97);} .vr-btn:disabled{opacity:.5;cursor:not-allowed;}
.vr-pill{display:inline-block;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:600;white-space:nowrap;}
.vr-seg{display:inline-flex;background:var(--gray-100);border-radius:8px;padding:3px;gap:2px;} .vr-seg button{padding:7px 14px;border:none;background:transparent;border-radius:6px;font-size:13px;font-weight:500;color:var(--gray-600);cursor:pointer;} .vr-seg button.on{background:white;color:var(--gray-900);box-shadow:var(--shadow);}
.vr-in{padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;}
.vr-ov{position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;}
.vr-dlg{background:white;border-radius:12px;padding:22px;width:480px;max-width:100%;max-height:90vh;overflow-y:auto;}
.vr-err{display:none;margin:0 0 12px;padding:10px 14px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
</style>

<div style="margin-bottom:18px;">
  <h2 style="font-size:24px;font-weight:600;">Visit Requests</h2>
  <p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Requests to reopen a closed visit or a completed consultation. Nothing can be added to either until a request is approved here.</p>
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:16px;">
  <div class="vr-card"><b id="vr-s-wait" style="color:#92400e;">—</b><span>Waiting for a decision</span></div>
</div>
<div class="vr-box">
  <div style="padding:14px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
    <div class="vr-seg" id="vr-seg"><button class="on" data-v="pending" onclick="vrView('pending')">Pending</button><button data-v="decided" onclick="vrView('decided')">Decided</button></div>
    <span id="vr-dates" style="display:none;gap:8px;align-items:center;">
      <label style="font-size:13px;color:var(--gray-500);">From <input type="date" id="vr-from" class="vr-in" onchange="vrLoad()"></label>
      <label style="font-size:13px;color:var(--gray-500);">To <input type="date" id="vr-to" class="vr-in" onchange="vrLoad()"></label>
    </span>
    <input id="vr-search" class="vr-in" placeholder="Patient, number or visit no." style="width:240px;margin-left:auto;" oninput="vrRender()">
  </div>
  <table class="vr-tbl"><thead><tr><th>Visit</th><th>Patient</th><th>Doctor / department</th><th>Reason</th><th>Requested by</th><th id="vr-th-last"></th></tr></thead>
  <tbody id="vr-body"><tr><td colspan="6" style="padding:30px;text-align:center;color:var(--gray-400);">Loading…</td></tr></tbody></table>
</div>

<script>
const vrBase=(typeof window.appBasePath!=='undefined'&&window.appBasePath!==null)?window.appBasePath:(window.location.pathname.substring(0,window.location.pathname.lastIndexOf('/'))||'');
const VR=vrBase+'/api.php?endpoint=workflow/workflow&action=';
const vrEsc=s=>String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
const vrGet=async u=>{try{return await (await fetch(u)).json();}catch(e){return {success:false,message:'Network error'};}};
const vrPost=async(u,b)=>{try{return await (await fetch(u,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(b)})).json();}catch(e){return {success:false,message:'Network error'};}};
const vrDate=d=>d?new Date(String(d).replace(' ','T')).toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
let vrRows=[], vrCur='pending';
function vrClose(){document.querySelectorAll('.vr-ov').forEach(o=>o.remove());}
document.addEventListener('keydown',e=>{if(e.key==='Escape')vrClose();});
function vrDialog(html){vrClose();const o=document.createElement('div');o.className='vr-ov';o.onclick=e=>{if(e.target===o)vrClose();};o.innerHTML='<div class="vr-dlg">'+html+'</div>';document.body.appendChild(o);}
(()=>{const t=new Date(), f=new Date(Date.now()-30*864e5); document.getElementById('vr-to').value=t.toLocaleDateString('en-CA'); document.getElementById('vr-from').value=f.toLocaleDateString('en-CA');})();

function vrView(v){
  vrCur=v; document.querySelectorAll('#vr-seg button').forEach(b=>b.classList.toggle('on',b.dataset.v===v));
  document.getElementById('vr-dates').style.display=v==='decided'?'inline-flex':'none';
  document.getElementById('vr-th-last').textContent=v==='decided'?'Decision':'';
  vrLoad();
}
function vrLast(r){
  if(vrCur==='pending') return `<div style="display:flex;gap:6px;justify-content:flex-end;">
      <a class="vr-btn" href="consultation.php?visit_id=${r.visit_id}&patient_id=${r.patient_id}" title="Read the visit" style="background:white;border:1px solid var(--gray-200);color:var(--gray-700);"><i class="fas fa-eye"></i></a>
      <button class="vr-btn" style="background:#16a34a;color:white;" onclick="vrApprove(${r.id})"><i class="fas fa-check"></i> Approve</button>
      <button class="vr-btn" style="background:#dc2626;color:white;" onclick="vrReject(${r.id})"><i class="fas fa-times"></i> Reject</button></div>`;
  const ok=r.status==='approved';
  return `<span class="vr-pill" style="background:${ok?'#d1fae5':'#fee2e2'};color:${ok?'#065f46':'#991b1b'};">${ok?'Approved, reopened':'Rejected'}</span>
    <div style="font-size:11px;color:var(--gray-500);margin-top:3px;">${vrEsc(r.reviewed_by_name||'')} · ${vrDate(r.reviewed_at)}</div>
    ${r.review_note?`<div style="font-size:12px;margin-top:3px;max-width:240px;">${vrEsc(r.review_note)}</div>`:''}`;
}
const vrIsC=r=>r.kind==='consultation';
const vrKind=r=>vrIsC(r)?'<span class="vr-pill" style="background:#dbeafe;color:#1e40af;">Completed consultation</span>':'<span class="vr-pill" style="background:#f3f4f6;color:#374151;">Closed visit</span>';
function vrRender(){
  const q=document.getElementById('vr-search').value.trim().toLowerCase();
  const rows=vrRows.filter(r=>!q||(r.patient_name+' '+r.patient_no+' '+r.visit_no).toLowerCase().includes(q));
  document.getElementById('vr-body').innerHTML=rows.length?rows.map(r=>`<tr>
    <td style="white-space:nowrap;">${vrKind(r)}<div style="font-weight:600;font-family:monospace;margin-top:4px;">${vrEsc(r.visit_no)}</div><div style="font-size:11px;color:var(--gray-500);">${vrEsc(r.visit_date)}${r.closed_at?' · closed '+vrDate(r.closed_at):''}</div></td>
    <td><div style="font-weight:600;">${vrEsc(r.patient_name)}</div><div style="font-size:11px;color:var(--gray-500);">${vrEsc(r.patient_no)}</div></td>
    <td>${vrEsc(r.doctor_name||'—')}<div style="font-size:11px;color:var(--gray-500);">${vrEsc(r.department||'')}</div></td>
    <td style="max-width:300px;word-break:break-word;">${vrEsc(r.reason)}</td>
    <td>${vrEsc(r.requested_by_name||'—')}<div style="font-size:11px;color:var(--gray-500);">${vrDate(r.requested_at)}</div></td>
    <td style="text-align:right;">${vrLast(r)}</td></tr>`).join('')
    :`<tr><td colspan="6" style="padding:50px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:30px;display:block;margin-bottom:8px;"></i>${vrCur==='pending'?'No visit or consultation is waiting to be reopened.':'No decisions in this period.'}</td></tr>`;
}
async function vrLoad(){
  const u=VR+'reopen_requests&scope=inbox&view='+vrCur+(vrCur==='decided'?'&from='+document.getElementById('vr-from').value+'&to='+document.getElementById('vr-to').value:'');
  const j=await vrGet(u);
  if(!j.success){document.getElementById('vr-body').innerHTML=`<tr><td colspan="6" style="padding:30px;text-align:center;color:#b91c1c;">${vrEsc(j.message)}</td></tr>`;return;}
  vrRows=j.data; vrRender();
  if(vrCur==='pending') document.getElementById('vr-s-wait').textContent=vrRows.length;
}
function vrApprove(id){
  const r=vrRows.find(x=>+x.id===+id);
  vrDialog(`<h3 style="font-size:17px;font-weight:600;margin-bottom:4px;">${vrIsC(r)?'Reopen the consultation of '+vrEsc(r.department||'')+' (visit '+vrEsc(r.visit_no)+')':'Reopen visit '+vrEsc(r.visit_no)}?</h3>
    <p style="font-size:13px;color:var(--gray-500);margin-bottom:12px;">${vrEsc(r.patient_name)} · requested by ${vrEsc(r.requested_by_name||'—')}</p>
    <div style="padding:10px;background:var(--gray-50);border-radius:6px;font-size:13px;margin-bottom:12px;">${vrEsc(r.reason)}</div>
    <div id="vr-err" class="vr-err"></div>
    <div style="padding:10px;background:#fef3c7;color:#92400e;border-radius:6px;font-size:13px;margin-bottom:12px;">${vrIsC(r)?'The consultation goes back to In Consultation for its department: the doctor can add notes, orders and prescriptions, then complete it again. Everything is logged.':'The visit is unlocked for every doctor and nurse: they can open it, add records and close it again. Everything is logged.'}</div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Note (optional)</label>
    <textarea id="vr-note" rows="2" class="vr-in" style="width:100%;resize:vertical;"></textarea>
    <div style="display:flex;gap:10px;margin-top:16px;">
      <button class="vr-btn" id="vr-go" onclick="vrDecide(${r.id},'approve')" style="flex:1;background:#16a34a;color:white;font-weight:600;">Approve and reopen</button>
      <button class="vr-btn" onclick="vrClose()" style="background:white;border:1px solid var(--gray-200);">Cancel</button></div>`);
}
function vrReject(id){
  const r=vrRows.find(x=>+x.id===+id);
  vrDialog(`<h3 style="font-size:17px;font-weight:600;margin-bottom:4px;">Reject the request for ${vrEsc(r.visit_no)}?</h3>
    <p style="font-size:13px;color:var(--gray-500);margin-bottom:12px;">${vrEsc(r.patient_name)} · requested by ${vrEsc(r.requested_by_name||'—')}</p>
    <div id="vr-err" class="vr-err"></div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Reason for rejecting *</label>
    <textarea id="vr-note" rows="3" class="vr-in" style="width:100%;resize:vertical;"></textarea>
    <div style="display:flex;gap:10px;margin-top:16px;">
      <button class="vr-btn" id="vr-go" onclick="vrDecide(${r.id},'reject')" style="flex:1;background:#dc2626;color:white;font-weight:600;">Reject request</button>
      <button class="vr-btn" onclick="vrClose()" style="background:white;border:1px solid var(--gray-200);">Cancel</button></div>`);
}
async function vrDecide(id,decision){
  const err=document.getElementById('vr-err'), btn=document.getElementById('vr-go'), note=document.getElementById('vr-note').value.trim();
  if(decision==='reject'&&!note){err.textContent='Give the reason for rejecting.';err.style.display='block';return;}
  btn.disabled=true; err.style.display='none';
  const j=await vrPost(VR+'reopen_decide',{id,decision,note});
  if(!j.success){err.textContent=j.message||'Failed';err.style.display='block';btn.disabled=false;return;}
  vrClose(); alert('✓ '+j.message); vrLoad();
}
vrView('pending');
setInterval(()=>{ if(!document.hidden&&vrCur==='pending'&&!document.querySelector('.vr-ov')) vrLoad(); },30000); // new requests appear by themselves
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

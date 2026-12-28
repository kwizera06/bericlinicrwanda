<?php
// lab-edit-requests.php — Approvals > Lab Edit Requests: the laboratory asks to change a result already sent to the doctor.
// Approving lets the person who asked change that result one time (logged in edit_audit_log, the request is then used up).
// Who may use this tab: admins, and anyone given "Lab Edit Requests" in Roles & Access (includes/approvers.php).
// Data and rules: handlers/edit-requests.php (lab_pending, lab_decided, review) and includes/lab_rules.php.
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/approvers.php';
if (!appr_can($pdo, APPR_LAB_PAGE)) {
    echo '<div style="padding:60px;text-align:center;color:var(--gray-500);"><i class="fas fa-lock" style="font-size:30px;margin-bottom:10px;display:block;"></i><h2 style="font-size:18px;">You do not have access to Lab Edit Requests</h2><p style="font-size:13px;">Ask the administrator to give you this tab in Roles &amp; Access.</p></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}
?>
<style>
.le-card{padding:14px;background:white;border-radius:8px;box-shadow:var(--shadow);text-align:center;}
.le-card b{display:block;font-size:22px;font-weight:700;} .le-card span{font-size:12px;color:var(--gray-500);}
.le-box{background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;margin-bottom:18px;}
.le-tbl{width:100%;border-collapse:collapse;font-size:13px;} .le-tbl th{padding:10px 12px;text-align:left;background:var(--gray-50);border-bottom:2px solid var(--gray-200);white-space:nowrap;} .le-tbl td{padding:10px 12px;border-bottom:1px solid var(--gray-100);vertical-align:top;}
.le-btn{padding:7px 14px;border:none;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;transition:transform 140ms ease-out;white-space:nowrap;} .le-btn:active{transform:scale(0.97);} .le-btn:disabled{opacity:.5;cursor:not-allowed;}
.le-pill{display:inline-block;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:600;white-space:nowrap;}
.le-seg{display:inline-flex;background:var(--gray-100);border-radius:8px;padding:3px;gap:2px;} .le-seg button{padding:7px 14px;border:none;background:transparent;border-radius:6px;font-size:13px;font-weight:500;color:var(--gray-600);cursor:pointer;} .le-seg button.on{background:white;color:var(--gray-900);box-shadow:var(--shadow);}
.le-in{padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;}
.le-ov{position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;}
.le-dlg{background:white;border-radius:12px;padding:22px;width:520px;max-width:100%;max-height:90vh;overflow-y:auto;}
.le-err{display:none;margin:0 0 12px;padding:10px 14px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
.le-res{padding:10px;background:var(--gray-50);border-radius:6px;font-size:12px;white-space:pre-wrap;word-break:break-word;max-height:180px;overflow-y:auto;margin-bottom:12px;}
</style>

<div style="margin-bottom:18px;">
  <h2 style="font-size:24px;font-weight:600;">Lab Edit Requests</h2>
  <p style="color:var(--gray-500);font-size:14px;margin-top:4px;">A lab result sent to the doctor is locked. The laboratory asks here to change it; once approved, the person who asked can change it one time. Every change is logged.</p>
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:16px;">
  <div class="le-card"><b id="le-s-wait" style="color:#92400e;">—</b><span>Waiting for a decision</span></div>
</div>
<div class="le-box">
  <div style="padding:14px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
    <div class="le-seg" id="le-seg"><button class="on" data-v="pending" onclick="leView('pending')">Pending</button><button data-v="decided" onclick="leView('decided')">Decided</button></div>
    <span id="le-dates" style="display:none;gap:8px;align-items:center;">
      <label style="font-size:13px;color:var(--gray-500);">From <input type="date" id="le-from" class="le-in" onchange="leLoad()"></label>
      <label style="font-size:13px;color:var(--gray-500);">To <input type="date" id="le-to" class="le-in" onchange="leLoad()"></label>
    </span>
    <input id="le-search" class="le-in" placeholder="Patient, test or person" style="width:240px;margin-left:auto;" oninput="leRender()">
  </div>
  <table class="le-tbl"><thead><tr><th>Test / patient</th><th>Reason</th><th>Requested by</th><th id="le-th-last"></th></tr></thead>
  <tbody id="le-body"><tr><td colspan="4" style="padding:30px;text-align:center;color:var(--gray-400);">Loading…</td></tr></tbody></table>
</div>

<script>
const leBase=(typeof window.appBasePath!=='undefined'&&window.appBasePath!==null)?window.appBasePath:(window.location.pathname.substring(0,window.location.pathname.lastIndexOf('/'))||'');
const LE=leBase+'/api.php?endpoint=edit-requests&action=';
const leEsc=s=>String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
const leGet=async u=>{try{return await (await fetch(u)).json();}catch(e){return {success:false,message:'Network error'};}};
const lePost=async(u,b)=>{try{return await (await fetch(u,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(b)})).json();}catch(e){return {success:false,message:'Network error'};}};
const leDate=d=>d?new Date(String(d).replace(' ','T')).toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
let leRows=[], leCur='pending';
function leClose(){document.querySelectorAll('.le-ov').forEach(o=>o.remove());}
document.addEventListener('keydown',e=>{if(e.key==='Escape')leClose();});
function leDialog(html){leClose();const o=document.createElement('div');o.className='le-ov';o.onclick=e=>{if(e.target===o)leClose();};o.innerHTML='<div class="le-dlg">'+html+'</div>';document.body.appendChild(o);}
(()=>{const t=new Date(), f=new Date(Date.now()-30*864e5); document.getElementById('le-to').value=t.toLocaleDateString('en-CA'); document.getElementById('le-from').value=f.toLocaleDateString('en-CA');})();

function leView(v){
  leCur=v; document.querySelectorAll('#le-seg button').forEach(b=>b.classList.toggle('on',b.dataset.v===v));
  document.getElementById('le-dates').style.display=v==='decided'?'inline-flex':'none';
  document.getElementById('le-th-last').textContent=v==='decided'?'Decision':'';
  leLoad();
}
function leLast(r){
  if(leCur==='pending') return `<div style="display:flex;gap:6px;justify-content:flex-end;">
      <button class="le-btn" style="background:#16a34a;color:white;" onclick="leAsk(${r.id},'approved')"><i class="fas fa-check"></i> Approve</button>
      <button class="le-btn" style="background:#dc2626;color:white;" onclick="leAsk(${r.id},'rejected')"><i class="fas fa-times"></i> Reject</button></div>`;
  const pill = r.status==='used' ? ['#dbeafe','#1e40af','Approved, edit made'] : r.status==='approved' ? ['#d1fae5','#065f46','Approved, not used yet'] : ['#fee2e2','#991b1b','Rejected'];
  return `<span class="le-pill" style="background:${pill[0]};color:${pill[1]};">${pill[2]}</span>
    <div style="font-size:11px;color:var(--gray-500);margin-top:3px;">${r.reviewed_by_name?leEsc(r.reviewed_by_name)+' · ':''}${leDate(r.reviewed_at)}</div>
    ${r.review_notes?`<div style="font-size:12px;margin-top:3px;max-width:280px;word-break:break-word;">${leEsc(r.review_notes)}</div>`:''}`;
}
function leRender(){
  const q=document.getElementById('le-search').value.trim().toLowerCase();
  const rows=leRows.filter(r=>!q||((r.entity_name||'')+' '+(r.requested_by_name||'')+' '+(r.description||'')).toLowerCase().includes(q));
  document.getElementById('le-body').innerHTML=rows.length?rows.map(r=>`<tr>
    <td style="max-width:320px;"><div style="font-weight:600;">${leEsc(r.description||r.entity_name)}</div>${r.description?`<div style="font-size:11px;color:var(--gray-500);">${leEsc(r.entity_name)}</div>`:''}</td>
    <td style="max-width:300px;word-break:break-word;">${leEsc(r.reason)}</td>
    <td>${leEsc(r.requested_by_name||'—')}<div style="font-size:11px;color:var(--gray-500);">${leDate(r.requested_at)}</div></td>
    <td style="text-align:right;">${leLast(r)}</td></tr>`).join('')
    :`<tr><td colspan="4" style="padding:50px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:30px;display:block;margin-bottom:8px;"></i>${leCur==='pending'?'No lab result is waiting for an edit approval.':'No decisions in this period.'}</td></tr>`;
}
async function leLoad(){
  const u=leCur==='pending'?LE+'lab_pending':LE+'lab_decided&from='+document.getElementById('le-from').value+'&to='+document.getElementById('le-to').value;
  const j=await leGet(u);
  if(!j.success){document.getElementById('le-body').innerHTML=`<tr><td colspan="4" style="padding:30px;text-align:center;color:#b91c1c;">${leEsc(j.message)}</td></tr>`;return;}
  leRows=j.data||[]; leRender();
  if(leCur==='pending') document.getElementById('le-s-wait').textContent=leRows.length;
}
function leAsk(id,status){
  const r=leRows.find(x=>+x.id===+id), ok=status==='approved';
  leDialog(`<h3 style="font-size:17px;font-weight:600;margin-bottom:4px;">${ok?'Approve':'Reject'} the edit of "${leEsc(r.description||'')}"?</h3>
    <p style="font-size:13px;color:var(--gray-500);margin-bottom:12px;">${leEsc(r.entity_name)} · requested by ${leEsc(r.requested_by_name||'—')}</p>
    <div style="font-size:12px;font-weight:600;margin-bottom:4px;">Reason given</div>
    <div class="le-res">${leEsc(r.reason)}</div>
    <div style="font-size:12px;font-weight:600;margin-bottom:4px;">Result sent to the doctor</div>
    <div class="le-res">${leEsc(r.result||'—')}</div>
    <div id="le-err" class="le-err"></div>
    ${ok?'<div style="padding:10px;background:#fef3c7;color:#92400e;border-radius:6px;font-size:13px;margin-bottom:12px;">The person who asked can change this result one time. The old and new result are logged.</div>':''}
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">${ok?'Note (optional)':'Reason for rejecting *'}</label>
    <textarea id="le-note" rows="2" class="le-in" style="width:100%;resize:vertical;"></textarea>
    <div style="display:flex;gap:10px;margin-top:16px;">
      <button class="le-btn" id="le-go" onclick="leDecide(${r.id},'${status}')" style="flex:1;background:${ok?'#16a34a':'#dc2626'};color:white;font-weight:600;">${ok?'Approve':'Reject request'}</button>
      <button class="le-btn" onclick="leClose()" style="background:white;border:1px solid var(--gray-200);">Cancel</button></div>`);
}
async function leDecide(id,status){
  const err=document.getElementById('le-err'), btn=document.getElementById('le-go'), note=document.getElementById('le-note').value.trim();
  if(status==='rejected'&&!note){err.textContent='Give the reason for rejecting.';err.style.display='block';return;}
  btn.disabled=true; err.style.display='none';
  const j=await lePost(LE+'review',{id,status,review_notes:note});
  if(!j.success){err.textContent=j.message||'Failed';err.style.display='block';btn.disabled=false;return;}
  leClose(); alert('✓ '+(j.message||'Done')); leLoad();
}
leView('pending');
setInterval(()=>{ if(!document.hidden&&leCur==='pending'&&!document.querySelector('.le-ov')) leLoad(); },30000); // new requests appear by themselves
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

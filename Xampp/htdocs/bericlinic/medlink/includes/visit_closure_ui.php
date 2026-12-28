<?php
// includes/visit_closure_ui.php — Visit Closure list (close a visit once the patient has left).
// Shown on workflow.php?sub=closure and under Open Visit (patients.php?sub=open-visit), the same code.
require __DIR__ . '/workflow_common.php';
?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:16px;">
  <div class="wf-card"><b id="cl-s-open" style="color:var(--primary-color);">—</b><span>Visits still open</span></div>
  <div class="wf-card"><b id="cl-s-ready" style="color:var(--success-color);">—</b><span>Ready to close</span></div>
  <div class="wf-card"><b id="cl-s-unpaid" style="color:var(--danger-color);">—</b><span>Waiting for payment</span></div>
  <div class="wf-card"><b id="cl-s-admit" style="color:#b45309;">—</b><span>Still in a bed</span></div>
</div>
<div class="wf-box">
  <div style="padding:14px 16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
    <div class="wf-seg" id="cl-view"><button class="on" data-v="open" onclick="clView('open')">Open visits</button><button data-v="closed" onclick="clView('closed')">Closed (last 30 days)</button><button data-v="requests" onclick="clView('requests')">My reopen requests <span id="cl-req-n" class="wf-pill" style="display:none;background:#fef3c7;color:#92400e;margin:0 0 0 4px;"></span></button></div>
    <label style="display:flex;gap:6px;align-items:center;font-size:13px;color:var(--gray-600);"><input type="checkbox" id="cl-ready" onchange="clRender()"> Only ready to close</label>
    <input id="cl-search" class="wf-in" placeholder="Patient, number or visit no." style="width:230px;margin-left:auto;" onkeydown="if(event.key==='Enter')clLoad()">
    <button class="wf-btn" onclick="clLoad()" style="background:var(--primary-color);color:white;"><i class="fas fa-search"></i> Search</button>
  </div>
  <table class="wf-tbl"><thead><tr><th>Visit</th><th>Patient</th><th>Doctor / department</th><th id="cl-th-checks">Checks</th><th></th></tr></thead><tbody id="cl-body"><tr><td colspan="5" style="padding:30px;text-align:center;color:var(--gray-400);">Loading…</td></tr></tbody></table>
</div>
<?php require_once __DIR__ . '/beri_employee.php'; ?>
<script src="js/beri-employee.js?v=3"></script>
<script>
const CL_BERI=<?= beri_can_mark($pdo) ? 'true' : 'false' ?>; // receptionist: mark a BERI employee on any visit
function clBeri(id){ const r=clRows.find(x=>+x.id===+id); beriMark(id, !+r.beri_employee, r.patient_name+' ('+r.visit_no+')', clLoad); }
let clRows=[], clMode='open';
const clBlocked=r=>+r.admitted>0||+r.unpaid>0;
const clPill=(t,bg,fg)=>`<span class="wf-pill" style="background:${bg};color:${fg};">${t}</span>`;
const WF_UID=<?= (int)($_SESSION['user_id'] ?? 0) ?>;
const WF_REOPEN=<?= (isUserAdmin($pdo) || canUsePage($pdo, 'visit-requests.php')) ? 'true' : 'false' ?>; // admin or Approvals > Visit Requests: reopens directly
function clView(v){clMode=v;document.querySelectorAll('#cl-view button').forEach(b=>b.classList.toggle('on',b.dataset.v===v));document.getElementById('cl-th-checks').textContent=v==='requests'?'Request':v==='closed'?'Closed':'Checks';clLoad();}
function clChecks(r){
  if(clMode==='requests') return `<div style="font-size:13px;">${wfEsc(r.reason)}</div><div style="font-size:11px;color:var(--gray-500);">Requested by ${wfEsc(r.requested_by_name||'—')} · ${wfDate(r.requested_at)}</div>`;
  if(clMode==='closed') return clPill('Closed '+wfDate(r.closed_at||r.completed_at),'#f3f4f6','#374151')+(r.closed_by_name?`<div style="font-size:11px;color:var(--gray-500);">by ${wfEsc(r.closed_by_name)}</div>`:'')
    +(r.reopen_request?`<div style="margin-top:4px;">${clPill('Reopen requested by '+wfEsc(r.reopen_request.by_name||'—'),'#fef3c7','#92400e')}</div>`:'');
  let h=r.reopened_at?clPill('<i class="fas fa-lock-open"></i> Reopened '+wfDate(r.reopened_at),'#ffedd5','#9a3412')+'<br>':'';
  if(+r.admitted>0) h+=clPill('Still in a bed','#fef3c7','#92400e');
  if(+r.unpaid>0) h+=clPill('Unpaid'+(window.canSeePrices?' '+Number(r.unpaid).toLocaleString()+' RWF':''),'#fee2e2','#991b1b');
  if(+r.pending_orders>0) h+=clPill(r.pending_orders+' unfinished order(s)','#dbeafe','#1e40af');
  if(!clBlocked(r)) h=clPill('Ready to close','#d1fae5','#065f46')+h;
  if(!+r.invoices) h+=clPill('No invoice','#f3f4f6','#6b7280');
  return h;
}
function clRender(){
  const onlyReady=document.getElementById('cl-ready').checked&&clMode==='open';
  const rows=clRows.filter(r=>!onlyReady||!clBlocked(r));
  document.getElementById('cl-body').innerHTML=rows.length?rows.map(r=>`<tr>
    <td style="white-space:nowrap;"><div style="font-weight:600;">${wfEsc(r.visit_no)}</div><div style="font-size:11px;color:var(--gray-500);">${wfEsc(r.visit_date)} · ${wfEsc(r.visit_type||'')}</div></td>
    <td><div style="font-weight:600;">${wfEsc(r.patient_name)}</div><div style="font-size:11px;color:var(--gray-500);">${wfEsc(r.patient_no)} · ${wfEsc(r.payment_type||'')}</div>${+r.beri_employee?clPill('BERI employee','#fef3c7','#92400e'):''}</td>
    <td>${wfEsc(r.doctor_name||'—')}<div style="font-size:11px;color:var(--gray-500);">${wfEsc(r.department||'')}</div></td>
    <td>${clChecks(r)}</td>
    <td style="text-align:right;white-space:nowrap;">${CL_BERI&&clMode!=='requests'?`<button class="wf-btn" style="background:white;border:1px solid #b45309;color:#b45309;margin-right:4px;" onclick="clBeri(${r.id})"><i class="fas fa-id-badge"></i> ${+r.beri_employee?'Remove BERI':'BERI employee'}</button>`:''}${clActions(r)}</td></tr>`).join('')
    :`<tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);">${clMode==='requests'?'You have no reopen request waiting.':'Nothing here.'}</td></tr>`;
}
function clActions(r){
  if(clMode==='open') return (r.reopened_at?`<a class="wf-btn" href="consultation.php?visit_id=${r.id}&patient_id=${r.patient_id}" style="display:inline-block;background:var(--primary-color);color:white;text-decoration:none;margin-right:4px;"><i class="fas fa-clipboard-list"></i> Open visit</a>`:'')+(r.close_denied?`<div style="font-size:11px;color:var(--gray-500);max-width:230px;white-space:normal;text-align:left;display:inline-block;"><i class="fas fa-lock"></i> ${wfEsc(r.close_denied)}</div>`:`<button class="wf-btn" ${clBlocked(r)?'disabled title="Resolve the checks first"':''} style="background:var(--success-color);color:white;" onclick="clAsk(${r.id})"><i class="fas fa-clipboard-check"></i> Close visit</button>`);
  if(clMode==='requests') return `<button class="wf-btn" style="background:white;border:1px solid var(--gray-200);" onclick="clReqCancel(${r.id})">Withdraw</button>`; // own requests only
  // closed
  if(WF_REOPEN) return `<button class="wf-btn" style="background:#d97706;color:white;" onclick="clReopenAsk(${r.id})"><i class="fas fa-lock-open"></i> Reopen</button>`;
  if(r.reopen_request) return +r.reopen_request.requested_by===WF_UID?`<span style="font-size:11px;color:#92400e;"><i class="fas fa-hourglass-half"></i> Waiting for approval</span>`:'';
  return `<button class="wf-btn" style="background:white;border:1px solid #d97706;color:#b45309;" onclick="clReopenAsk(${r.id})"><i class="fas fa-lock-open"></i> Request reopen</button>`;
}
// Admin / Visit Requests access: reopen now. Others: send a request to Approvals > Visit Requests. A reopened visit is open to every doctor and nurse.
function clReopenAsk(id){
  const r=clRows.find(x=>+x.id===+id);
  wfDialog(`<h3 style="font-size:17px;font-weight:600;margin-bottom:4px;">${WF_REOPEN?'Reopen':'Request to reopen'} visit ${wfEsc(r.visit_no)}</h3>
    <p style="font-size:13px;color:var(--gray-500);margin-bottom:12px;">${wfEsc(r.patient_name)} · ${wfEsc(r.patient_no)}</p>
    <div id="cl-err" class="wf-err"></div>
    <div style="padding:10px;background:#fef3c7;color:#92400e;border-radius:6px;font-size:13px;margin-bottom:12px;">${WF_REOPEN?'The visit is unlocked for every doctor and nurse: they can open it, add records and close it again. Everything is logged.':'Your request goes to Approvals > Visit Requests. Once approved, every doctor and nurse can work on the visit.'}</div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Reason *</label>
    <textarea id="cl-reason" rows="3" class="wf-in" style="width:100%;resize:vertical;" placeholder="Why the visit must be reopened"></textarea>
    <div style="display:flex;gap:10px;margin-top:16px;">
      <button class="wf-btn" id="cl-go" onclick="clReopen(${r.id})" style="flex:1;background:#d97706;color:white;font-weight:600;">${WF_REOPEN?'Reopen visit':'Send request'}</button>
      <button class="wf-btn" onclick="wfClose()" style="background:white;border:1px solid var(--gray-200);">Cancel</button></div>`);
}
async function clReopen(id){
  const btn=document.getElementById('cl-go'), err=document.getElementById('cl-err'), reason=document.getElementById('cl-reason').value.trim();
  if(!reason){err.textContent='Give the reason for reopening the visit.';err.style.display='block';return;}
  btn.disabled=true; err.style.display='none';
  const j=await wfPost(WF+'reopen',{visit_id:id,reason});
  if(!j.success){err.textContent=j.message||'Failed';err.style.display='block';btn.disabled=false;return;}
  wfClose(); alert('✓ '+j.message); clLoad();
}
async function clReqCancel(id){ if(!confirm('Withdraw your reopen request?')) return; const j=await wfPost(WF+'reopen_cancel',{id}); if(!j.success) alert(j.message); clLoad(); }
function clAsk(id){
  const r=clRows.find(x=>+x.id===+id);
  wfDialog(`<h3 style="font-size:17px;font-weight:600;margin-bottom:4px;">Close visit ${wfEsc(r.visit_no)}</h3>
    <p style="font-size:13px;color:var(--gray-500);margin-bottom:12px;">${wfEsc(r.patient_name)} · ${wfEsc(r.patient_no)}</p>
    <div id="cl-err" class="wf-err"></div>
    ${+r.pending_orders>0?`<div style="padding:10px;background:#dbeafe;color:#1e40af;border-radius:6px;font-size:13px;margin-bottom:12px;">${r.pending_orders} lab / imaging / procedure order(s) are not finished. They stay open after the visit is closed.</div>`:''}
    <div style="padding:10px;background:#fef3c7;color:#92400e;border-radius:6px;font-size:13px;margin-bottom:12px;"><i class="fas fa-lock"></i> Once closed, nobody can add or change anything in this visit. A doctor or nurse can only correct their own record after an administrator approves a correction request. Only an administrator can reopen the visit (staff can request it).</div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Note (optional)</label>
    <textarea id="cl-note" rows="2" class="wf-in" style="width:100%;resize:vertical;"></textarea>
    <div style="display:flex;gap:10px;margin-top:16px;">
      <button class="wf-btn" id="cl-go" onclick="clClose(${r.id},${+r.pending_orders>0})" style="flex:1;background:var(--success-color);color:white;font-weight:600;">Close visit</button>
      <button class="wf-btn" onclick="wfClose()" style="background:white;border:1px solid var(--gray-200);">Cancel</button></div>`);
}
async function clClose(id,confirmPending){
  const btn=document.getElementById('cl-go'), err=document.getElementById('cl-err'); btn.disabled=true; err.style.display='none';
  const j=await wfPost(WF+'closure_close',{visit_id:id,confirm_pending:confirmPending,note:document.getElementById('cl-note').value.trim()});
  if(!j.success){err.textContent=j.message||'Could not close the visit';err.style.display='block';btn.disabled=false;return;}
  wfClose(); clLoad();
  if(typeof ovLoadTodayVisits==='function') ovLoadTodayVisits(); // Open Visit page: refresh its Visits list too
}
async function clReqCount(){
  const j=await wfGet(WF+'reopen_requests&status=pending'), b=document.getElementById('cl-req-n');
  const n=j.success?j.data.length:0; b.textContent=n; b.style.display=n?'inline-block':'none';
}
async function clLoad(){
  clReqCount();
  if(clMode==='requests'){
    const j=await wfGet(WF+'reopen_requests&status=pending');
    if(!j.success){document.getElementById('cl-body').innerHTML=`<tr><td colspan="5" style="padding:30px;text-align:center;color:#b91c1c;">${wfEsc(j.message)}</td></tr>`;return;}
    clRows=j.data; clRender(); return;
  }
  const j=await wfGet(WF+'closure_list&view='+clMode+'&search='+encodeURIComponent(document.getElementById('cl-search').value.trim()));
  if(!j.success){document.getElementById('cl-body').innerHTML=`<tr><td colspan="5" style="padding:30px;text-align:center;color:#b91c1c;">${wfEsc(j.message)}</td></tr>`;return;}
  clRows=j.data; clRender();
  if(clMode==='open'){
    document.getElementById('cl-s-open').textContent=clRows.length;
    document.getElementById('cl-s-ready').textContent=clRows.filter(r=>!clBlocked(r)).length;
    document.getElementById('cl-s-unpaid').textContent=clRows.filter(r=>+r.unpaid>0).length;
    document.getElementById('cl-s-admit').textContent=clRows.filter(r=>+r.admitted>0).length;
  }
}
clLoad();
</script>

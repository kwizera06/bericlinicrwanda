<?php
// includes/workflow_common.php — styles and small helpers shared by workflow.php and the Visit Closure part of Open Visit
if (!empty($GLOBALS['__wf_common_done'])) return;
$GLOBALS['__wf_common_done'] = true;
require_once __DIR__ . '/auth.php';
?>
<style>
.wf-card{padding:14px;background:white;border-radius:8px;box-shadow:var(--shadow);text-align:center;}
.wf-card b{display:block;font-size:22px;font-weight:700;} .wf-card span{font-size:12px;color:var(--gray-500);}
.wf-box{background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;margin-bottom:18px;}
.wf-box h3{font-size:15px;font-weight:600;padding:14px 16px 0;}
.wf-tbl{width:100%;border-collapse:collapse;font-size:13px;} .wf-tbl th{padding:10px 12px;text-align:left;background:var(--gray-50);border-bottom:2px solid var(--gray-200);} .wf-tbl td{padding:10px 12px;border-bottom:1px solid var(--gray-100);vertical-align:top;}
.wf-in{padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;}
.wf-btn{padding:7px 14px;border:none;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;transition:transform 140ms ease-out;white-space:nowrap;} .wf-btn:active{transform:scale(0.97);} .wf-btn:disabled{opacity:.5;cursor:not-allowed;transform:none;}
.wf-pill{display:inline-block;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:600;margin:1px 2px 1px 0;white-space:nowrap;}
.wf-seg{display:inline-flex;background:var(--gray-100);border-radius:8px;padding:3px;gap:2px;} .wf-seg button{padding:7px 14px;border:none;background:transparent;border-radius:6px;font-size:13px;font-weight:500;color:var(--gray-600);cursor:pointer;} .wf-seg button.on{background:white;color:var(--gray-900);box-shadow:0 1px 2px rgba(0,0,0,.08);}
.wf-ov{position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;}
.wf-dlg{background:white;border-radius:12px;padding:22px;width:480px;max-width:100%;max-height:90vh;overflow-y:auto;}
.wf-err{display:none;margin:0 0 12px;padding:10px 14px;border-radius:8px;font-size:13px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
</style>
<script>
const wfBase=(typeof window.appBasePath!=='undefined'&&window.appBasePath!==null)?window.appBasePath:(window.location.pathname.substring(0,window.location.pathname.lastIndexOf('/'))||'');
const WF=wfBase+'/api.php?endpoint=workflow/workflow&action=', WARD=wfBase+'/api.php?endpoint=ward/ward-management&action=';
const WF_ADMIN=<?= isUserAdmin($pdo) ? "true" : "false" ?>;
const wfEsc=s=>String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
const wfGet=async u=>{try{return await (await fetch(u)).json();}catch(e){return {success:false,message:'Network error'};}};
const wfPost=async(u,b,m)=>{try{return await (await fetch(u,{method:m||'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(b)})).json();}catch(e){return {success:false,message:'Network error'};}};
const wfDate=d=>d?new Date(String(d).replace(' ','T')).toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}):'';
function wfClose(){document.querySelectorAll('.wf-ov').forEach(o=>o.remove());}
document.addEventListener('keydown',e=>{if(e.key==='Escape')wfClose();});
function wfDialog(html){wfClose();const o=document.createElement('div');o.className='wf-ov';o.onclick=e=>{if(e.target===o)wfClose();};o.innerHTML='<div class="wf-dlg">'+html+'</div>';document.body.appendChild(o);}
</script>

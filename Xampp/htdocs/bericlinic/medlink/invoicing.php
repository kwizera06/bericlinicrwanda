<?php
require_once __DIR__ . '/includes/header.php';
$subModule = isset($_GET['sub']) ? $_GET['sub'] : 'invoices';
$isAdmin = userHasRole('admin') || userHasRole('administrator') || userHasRole('isadmin') || !empty($_SESSION['user_data']['is_admin']) || in_array(strtolower($_SESSION['user_data']['role'] ?? ''), ['admin', 'administrator', 'isadmin']);

// Month dropdown (Jan–Dec of current year) that fills the tab's date-from/date-to inputs
function invMonthSelect($prefix) {
    $y = date('Y');
    echo '<select id="' . $prefix . '-month" onchange="invPickMonth(this,\'' . $prefix . '\')" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">';
    echo '<option value="">— Month —</option>';
    for ($m = 1; $m <= 12; $m++) {
        echo '<option value="' . $y . '-' . sprintf('%02d', $m) . '">' . date('F', mktime(0, 0, 0, $m, 1)) . ' ' . $y . '</option>';
    }
    echo '</select>';
}
?>
<script src="assets/js/invoice-document.js?v=<?php echo filemtime(__DIR__ . '/assets/js/invoice-document.js'); ?>"></script>
<style>.inv-tab{padding:10px 18px;border:none;background:var(--gray-50);border-radius:8px;font-size:13px;font-weight:500;cursor:pointer;color:var(--gray-600);}.inv-tab.active{background:var(--primary-color);color:white;}</style>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;">
  <div><h2 style="font-size:24px;font-weight:600;">Patient Invoicing</h2><p style="color:var(--gray-500);font-size:14px;margin-top:4px;">Click a patient to view their invoices</p></div>
</div>
<?php if (in_array($subModule, ['partial', 'deferred', 'paid'], true)): ?>
<div style="margin-bottom:16px;"><button class="inv-tab" onclick="location.href=invListURL()"><i class="fas fa-arrow-left"></i> All patients</button></div>
<?php endif; ?>
<?php if (in_array($subModule, ['invoices', 'partial', 'paid'], true)): ?>
<style>
.inv-care{position:relative;display:inline-flex;background:var(--gray-100);border-radius:12px;padding:4px;margin-bottom:20px}
.inv-care button{position:relative;z-index:1;width:150px;padding:9px 0;border:none;background:none;font-size:13px;font-weight:600;color:var(--gray-600);cursor:pointer;border-radius:9px;transition:color 200ms}
.inv-care button.on{color:#fff}
.inv-care-pill{position:absolute;top:4px;left:4px;width:150px;height:calc(100% - 8px);border-radius:9px;background:var(--primary-color);box-shadow:0 2px 6px rgba(0,0,0,.18);transition:transform 220ms cubic-bezier(.2,0,0,1)}
.inv-care[data-care=hosp] .inv-care-pill{transform:translateX(150px)}
.inv-care-n{display:none;margin-left:4px;min-width:18px;padding:1px 6px;border-radius:9px;background:#ef4444;color:#fff;font-size:11px;font-weight:700}
@media (prefers-reduced-motion:reduce){.inv-care-pill,.inv-care button{transition:none}}
</style>
<div style="display:flex;align-items:flex-start;gap:12px;flex-wrap:wrap;">
<div class="inv-care" id="inv-care" data-care="<?php echo (($_GET['care'] ?? '') === 'hosp') ? 'hosp' : 'opd'; ?>">
  <span class="inv-care-pill"></span>
  <button type="button" data-c="opd" onclick="invSetCare('opd')"><i class="fas fa-user"></i> OPD <span class="inv-care-n" id="inv-n-opd"></span></button>
  <button type="button" data-c="hosp" onclick="invSetCare('hosp')"><i class="fas fa-bed"></i> Hospitalization <span class="inv-care-n" id="inv-n-hosp"></span></button>
</div>
<button type="button" onclick="srOpen()" style="padding:11px 16px;border:1px solid var(--gray-200);border-radius:12px;background:#fff;font-size:13px;font-weight:600;color:var(--gray-700);cursor:pointer;"><i class="fas fa-chart-bar"></i> Report</button>
<button type="button" onclick="location.href='invoicing.php?module=finance&sub=deferred'" title="Patients whose care goes on now and who pay later" style="padding:11px 16px;border:1px solid #f5d0fe;border-radius:12px;background:#fdf4ff;font-size:13px;font-weight:600;color:#a21caf;cursor:pointer;"><i class="fas fa-hand-holding-usd"></i> Debt <span class="inv-care-n" id="inv-n-debt" style="background:#a21caf;"></span></button>
</div>
<?php endif; ?>

<script src="assets/js/report-export.js?v=<?php echo @filemtime(__DIR__ . '/assets/js/report-export.js'); ?>"></script>
<script>
// ---- Sales Report modal: one row per invoice, filters run in the browser on the loaded rows ----
var srRows = [], srCare = 'opd';
// Total cards above the Pending / Paid lists: items = [[label, amount, color]]
function invCard(id, items){
  const el=document.getElementById(id); if(!el) return;
  el.innerHTML=items.map(([l,a,c])=>`<div style="flex:1;min-width:170px;padding:12px 16px;border:1px solid var(--gray-200);border-radius:8px;background:#fff;"><div style="font-size:11px;color:var(--gray-500);">${l}</div><div style="font-size:18px;font-weight:700;color:${c};">${(Math.round(a)||0).toLocaleString()} RWF</div></div>`).join('');
}
function srEsc(s){return String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
function srOpen(){
  srCare = invCare;
  let m = document.getElementById('sr-modal');
  if (!m) {
    m = document.createElement('div'); m.id = 'sr-modal';
    m.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:99999;overflow-y:auto;padding:24px 16px;display:none;justify-content:center;align-items:flex-start;';
    const f = 'padding:7px 9px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;';
    m.innerHTML = `<div style="background:#fff;border-radius:12px;width:100%;max-width:1250px;margin:auto;box-shadow:0 20px 50px rgba(0,0,0,.3);">
      <div style="display:flex;justify-content:space-between;align-items:center;padding:14px 20px;border-bottom:1px solid var(--gray-200);">
        <h3 style="margin:0;font-size:17px;"><i class="fas fa-chart-bar"></i> Sales Report</h3>
        <button type="button" onclick="document.getElementById('sr-modal').style.display='none'" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button>
      </div>
      <div style="padding:14px 20px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <span class="inv-care" id="sr-care" data-care="opd" style="margin:0;"><span class="inv-care-pill"></span>
          <button type="button" data-c="opd" onclick="srSetCare('opd')"><i class="fas fa-user"></i> OPD</button>
          <button type="button" data-c="hosp" onclick="srSetCare('hosp')"><i class="fas fa-bed"></i> Hospitalization</button></span>
        From <input type="date" id="sr-from" style="${f}" onchange="srLoad()"> To <input type="date" id="sr-to" style="${f}" onchange="srLoad()">
        <select id="sr-cashier" style="${f}" onchange="srRender()"></select>
        <select id="sr-ins" style="${f}" onchange="srRender()"></select>
        <select id="sr-doctor" style="${f}" onchange="srRender()"></select>
        <span id="sr-bar" style="margin-left:auto;"></span>
      </div>
      <div id="sr-print" style="padding:0 20px 20px;overflow-x:auto;"></div></div>`;
    document.body.appendChild(m);
    invToday('sr-from','sr-to');
  }
  m.style.display = 'flex';
  srSyncCare(); srLoad();
}
function srSyncCare(){const el=document.getElementById('sr-care');el.dataset.care=srCare;el.querySelectorAll('button').forEach(b=>b.classList.toggle('on',b.dataset.c===srCare));}
function srSetCare(c){if(c===srCare)return;srCare=c;srSyncCare();srLoad();}
async function srLoad(){
  const box = document.getElementById('sr-print');
  box.innerHTML = '<p style="text-align:center;padding:30px;color:var(--gray-500);"><i class="fas fa-spinner fa-spin"></i> Loading...</p>';
  const u = globalBillAPI + '&action=sales_report&care=' + srCare + '&date_from=' + document.getElementById('sr-from').value + '&date_to=' + document.getElementById('sr-to').value;
  try { const j = await (await fetch(u)).json(); srRows = j.success ? j.data : []; if(!j.success) box.innerHTML = srEsc(j.message||'Failed'); } catch(e) { srRows = []; box.innerHTML = 'Failed to load'; return; }
  [['sr-cashier','cashier','All cashiers'],['sr-ins','insurance','All insurances'],['sr-doctor','doctor','All doctors']].forEach(([id,k,all])=>{
    const sel = document.getElementById(id);
    sel.innerHTML = '<option value="">' + all + '</option>' + [...new Set(srRows.flatMap(r=>String(r[k]||'').split(', ')).filter(Boolean))].sort().map(v=>'<option>'+srEsc(v)+'</option>').join('');
  });
  srRender();
}
function srRender(){
  const f = id => document.getElementById(id).value;
  const rows = srRows.filter(r => (!f('sr-cashier')||r.cashier.split(', ').includes(f('sr-cashier'))) && (!f('sr-ins')||r.insurance.split(', ').includes(f('sr-ins'))) && (!f('sr-doctor')||r.doctor.split(', ').includes(f('sr-doctor'))));
  const n = v => Number(v).toLocaleString('en-US');
  const d = s => s.split('-').reverse().join('/');
  const t = {total:0,insurance_amount:0,private_amount:0,cash:0,debt:0}; rows.forEach(r => { for (const k in t) t[k] += r[k]; });
  const title = 'Sales Report From ' + f('sr-from') + ' To ' + f('sr-to') + (srCare==='hosp' ? ' (Hospitalization)' : ' (OPD)');
  const td = 'padding:5px 7px;border:1px solid #ddd;', num = td + 'text-align:right;';
  document.getElementById('sr-print').innerHTML = `<table id="sr-table" style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:#f1f5f9;">`
    + ['#','Inv No','Name','Last Name','Doctor','Cashier','Insurance','Total','Insurance Amount','Charged Private','Cash Received','Debt','Date','Time'].map(h=>`<th style="${td}text-align:left;">${h}</th>`).join('') + '</tr></thead><tbody>'
    + (rows.map((r,i) => `<tr><td style="${td}">${i+1}</td><td style="${td}">${srEsc(r.invoice_no)}</td><td style="${td}">${srEsc(r.first_name)}</td><td style="${td}">${srEsc(r.last_name)}</td><td style="${td}">${srEsc(r.doctor)}</td><td style="${td}">${srEsc(r.cashier)}</td><td style="${td}">${srEsc(r.insurance)}</td><td style="${num}">${n(r.total)}</td><td style="${num}">${n(r.insurance_amount)}</td><td style="${num}${r.private_amount>0?'background:#fff7ed;color:#c2410c;font-weight:700;':''}">${n(r.private_amount)}${r.private_items.length?`<div style="font-size:10px;font-weight:400;text-align:left;">${srEsc(r.private_items.join(', '))}</div>`:''}</td><td style="${num}">${n(r.cash)}</td><td style="${num}">${n(r.debt)}</td><td style="${td}">${d(r.date)}</td><td style="${td}">${srEsc(r.time)}</td></tr>`).join('')
       || `<tr><td colspan="14" style="${td}text-align:center;color:#64748b;">No invoices</td></tr>`)
    + `</tbody><tfoot><tr style="font-weight:700;background:#f8fafc;"><td colspan="7" style="${td}text-align:right;">TOTAL (${rows.length})</td><td style="${num}">${n(t.total)}</td><td style="${num}">${n(t.insurance_amount)}</td><td style="${num}">${n(t.private_amount)}</td><td style="${num}">${n(t.cash)}</td><td style="${num}">${n(t.debt)}</td><td style="${td}"></td><td style="${td}"></td></tr></tfoot></table>`;
  rptToolbar('sr-bar', {elementId:'sr-print', tableId:'sr-table', title:title, filename:'Sales_Report_' + f('sr-from') + '_' + f('sr-to') + '_' + srCare});
}

var invCare =<?php echo (($_GET['care'] ?? '') === 'hosp') ? "'hosp'" : "'opd'"; ?>;   // OPD | hosp: which invoices every list on this page shows
function invCareQS(){ return '&care=' + invCare; }
// The single Invoicing list: one colour per payment status
const INV_STATUS={
  pending:{k:'pending',label:'Pending',c:'#ea580c',bg:'#fff7ed',icon:'fa-hourglass-half'},
  partial:{k:'partial',label:'Partial',c:'#7c3aed',bg:'#faf5ff',icon:'fa-adjust'},
  debt:{k:'debt',label:'Debt',c:'#a21caf',bg:'#fdf4ff',icon:'fa-hand-holding-usd'},
  paid:{k:'paid',label:'Paid',c:'#16a34a',bg:'#f0fdf4',icon:'fa-check-circle'},
  none:{k:'none',label:'Nothing to pay yet',c:'#6b7280',bg:'#f9fafb',icon:'fa-minus-circle'}
};
function invStatus(v){ return INV_STATUS[v.pay_status]||INV_STATUS.pending; }
function invStatusBadge(st){ return `<span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:12px;font-size:11px;font-weight:700;white-space:nowrap;background:${st.c};color:#fff;"><i class="fas ${st.icon}"></i>${st.label}</span>`; }
function invListURL(){ return 'invoicing.php?module=finance&sub=invoices&care='+invCare; }
// Partial / Paid pages opened from the list (?open=<visit id>&q=<visit no>): show that visit at once; Back returns to the list
const invFromList=new URLSearchParams(location.search).get('open');
async function invOpenFromList(load, list, show, searchId, dateIds){
  const u=new URLSearchParams(location.search), id=u.get('open');
  if(!id) return load();
  const s=document.getElementById(searchId); if(s) s.value=u.get('q')||'';
  dateIds.forEach(d=>{ const e=document.getElementById(d); if(e) e.value=''; });
  await load();
  if(list().some(v=>String(v.visit_id)===String(id))) show(id);
  else location.replace(invListURL()+'&q='+encodeURIComponent(u.get('q')||'')+'&open='+encodeURIComponent(id)+'&direct=1'); // not here: open it in the payment view
}
function invSetCare(c){
  if (c === invCare) return;
  invCare = c;
  const el = document.getElementById('inv-care'); el.dataset.care = c;
  el.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.c === c));
  const u = new URL(location.href); u.searchParams.set('care', c); history.replaceState(null, '', u);   // survives refresh, no reload
  invMonthDots();
  ['invLoad', 'partialLoad', 'paidLoad'].forEach(f => { if (typeof window[f] === 'function' && document.getElementById({invLoad: 'inv-tbody', partialLoad: 'partial-tbody', paidLoad: 'paid-tbody'}[f])) window[f](); });
}
// One card per service category: every lab test of the visit in one card, imaging in another, medicines in another.
// Each invoice stays a section inside its card (own buttons); paid sections in green, new unpaid ones in red.
const INV_CATS={consultation:{l:'Consultation',i:'fa-user-md'},procedures:{l:'Procedures',i:'fa-procedures'},lab:{l:'Laboratory',i:'fa-flask'},imaging:{l:'Imaging',i:'fa-x-ray'},medicines:{l:'Medicines',i:'fa-pills'},nursing:{l:'Nursing',i:'fa-user-nurse'},emergency:{l:'Emergency',i:'fa-ambulance'}};
const INV_CAT_ORDER=['consultation','procedures','lab','imaging','medicines'];
function invCatKey(items){
  const c=String((items&&items[0]&&items[0].category)||'other').toLowerCase();
  if(c.startsWith('lab')) return 'lab';
  if(/^(imag|radio|x-?ray|ultra|echo|scan)/.test(c)) return 'imaging';
  if(/^(pharm|medic|drug)/.test(c)) return 'medicines';
  if(c.startsWith('consult')) return 'consultation';
  if(c.startsWith('proced')) return 'procedures';
  return c;
}
function invSecStyle(kind){ // kind: 'paid' | 'new' | ''
  return kind==='new'?{bg:'#fee2e2',bd:'#fca5a5',stripe:'#dc2626',row:'#fef2f2',rowBd:'#fecaca'}
       : kind==='paid'?{bg:'#f0fdf4',bd:'#bbf7d0',stripe:'#16a34a',row:'',rowBd:''}
       : {bg:'var(--gray-50)',bd:'var(--gray-200)',stripe:'transparent',row:'',rowBd:''};
}
function invTintRows(rows,kind){
  const s=invSecStyle(kind); if(!s.row) return rows;
  return rows.split('<tr style="border-bottom:1px solid var(--gray-100);">').join(`<tr style="border-bottom:1px solid ${s.rowBd};background:${s.row};">`);
}
function invGroupAdd(grp,key,sec){
  const g=grp[key]=grp[key]||{secs:[],total:0,ins:0,pat:0,paid:0,due:0,news:0,isIns:false};
  g.secs.push(sec.html); g.total+=sec.total; g.ins+=sec.ins; g.pat+=sec.pat; g.paid+=sec.paid; g.due+=sec.due;
  if(sec.isNew) g.news++; if(sec.isIns) g.isIns=true;
}
function invGroupsHtml(grp){
  const rank=k=>{const r=INV_CAT_ORDER.indexOf(k);return r<0?99:r;};
  const f=n=>Math.round(n).toLocaleString()+' RWF';
  return Object.keys(grp).sort((a,b)=>rank(a)-rank(b)||a.localeCompare(b)).map(k=>{
    const g=grp[k],c=INV_CATS[k]||{l:k,i:'fa-layer-group'};
    return `<div style="border:${g.news?'2px solid #dc2626':'1px solid var(--gray-200)'};border-radius:12px;margin-bottom:18px;overflow:hidden;">
      <div style="background:#f3e8ff;color:#6b21a8;padding:10px 16px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;border-bottom:1px solid #e9d5ff;">
        <div style="font-size:14px;font-weight:700;text-transform:capitalize;"><i class="fas ${c.i}"></i> ${iEsc(c.l)} <span style="font-weight:500;font-size:12px;">· ${g.secs.length} invoice${g.secs.length>1?'s':''}</span>${g.news?` <span style="margin-left:6px;padding:2px 8px;border-radius:8px;font-size:10px;font-weight:700;background:#dc2626;color:#fff;text-transform:none;"><i class="fas fa-plus-circle"></i> ${g.news} new — not paid</span>`:''}</div>
        <div style="display:flex;gap:16px;font-size:12px;flex-wrap:wrap;color:var(--gray-700);"><span>Total: <strong>${f(g.total)}</strong></span>${g.isIns?`<span style="color:#059669;">Insurance: <strong>${f(g.ins)}</strong></span>`:''}<span style="color:#2563eb;">Patient: <strong>${f(g.pat)}</strong></span><span style="color:#16a34a;">Paid: <strong>${f(g.paid)}</strong></span><span style="color:${g.due>0?'#dc2626':'#16a34a'};">Still owed: <strong>${f(g.due)}</strong></span></div>
      </div>${g.secs.join('<div style="height:6px;background:var(--gray-100);"></div>')}</div>`;
  }).join('');
}
function invCareTag(inv,cs){
  if(!cs.any) return '';
  const h=inv.care==='hosp';
  return `<span style="padding:2px 7px;border-radius:6px;font-size:10px;font-weight:700;background:${h?'#fef3c7':'#e0f2fe'};color:${h?'#92400e':'#075985'};"><i class="fas fa-${h?'bed':'user'}"></i> ${h?'Hospitalization':'OPD'}</span>`;
}
function invCareHdr(inv,cs){
  if(!cs.any||inv.care===cs.last) return '';
  cs.last=inv.care;
  const h=inv.care==='hosp';
  return `<div style="margin:0 0 10px;padding:8px 14px;border-radius:8px;font-size:13px;font-weight:700;background:${h?'#fef3c7':'#e0f2fe'};color:${h?'#92400e':'#075985'};"><i class="fas fa-${h?'bed':'user'}"></i> ${h?'Hospitalization':'OPD'} invoices</div>`;
}
async function invCareBadges(){
  try {
    const r = await (await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&action=care_counts')).json();
    const d = r.data || r;
    ['opd', 'hosp', 'debt'].forEach(c => { const n = document.getElementById('inv-n-' + c); if (!n) return; n.textContent = d[c] || 0; n.style.display = d[c] > 0 ? 'inline-block' : 'none'; });
  } catch (e) {}
}
// Small red dot after months that still have unpaid invoices (current care type)
async function invMonthDots(){
  try {
    const r = await (await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&action=care_months&care=' + invCare)).json();
    const set = new Set(r.data || []);
    document.querySelectorAll('select[id$="-month"] option[value]').forEach(o => {
      if (!o.value) return;
      o.textContent = o.textContent.replace(/ ●$/, '') + (set.has(o.value) ? ' ●' : '');
      o.style.color = set.has(o.value) ? '#dc2626' : '';
    });
  } catch (e) {}
}
function invRefreshMarks(){ invCareBadges(); invMonthDots(); }
document.addEventListener('DOMContentLoaded', () => { const el = document.getElementById('inv-care'); if (el) { el.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.c === invCare)); } invRefreshMarks(); });
window.invIsAdmin = <?php echo $isAdmin ? 'true' : 'false'; ?>;
window.invGlobalIsAdmin = <?php echo $isAdmin ? 'true' : 'false'; ?>;
// Receptionist / cashier: may revert a paid consultation invoice only (the server checks it too)
window.invCanRevertConsult = <?php echo (!$isAdmin && (userHasRole('receptionist') || userHasRole('cashier'))) ? 'true' : 'false'; ?>;
window.invCanDebt = window.invCanEditPaid = <?php echo ($isAdmin || userHasRole('receptionist')) ? 'true' : 'false'; ?>;
window.invCanRate = <?php echo ($isAdmin || userHasRole('receptionist') || userHasRole('cashier') || userHasRole('accountant')) ? 'true' : 'false'; ?>;   // private items + insurance rate, also on paid bills
var invIsAdmin = window.invIsAdmin;
window.invUid = <?php echo (int)($_SESSION['user_id'] ?? 0); ?>;
// Who entered an invoice line (its own author, else whoever raised the invoice). Only that person (or an admin) may edit / delete it.
function invLineAuthor(it, inv){ const a=parseInt(it.ordered_by||0,10)||(/^\d+$/.test(String(it.added_by||''))?parseInt(it.added_by,10):0)||parseInt((inv&&inv.created_by)||0,10); return a; }
function invMayTouchLine(it, inv){ return !!window.invIsAdmin || (window.invUid>0 && invLineAuthor(it, inv)===window.invUid); }
var invGlobalIsAdmin = window.invGlobalIsAdmin;
window.globalBillAPI = '<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing';
var globalBillAPI = window.globalBillAPI;

// Month dropdown → set date range, then fire the date input's own change handler to reload
function invPickMonth(sel, prefix){
  if(!sel.value) return;
  const [y,m]=sel.value.split('-').map(Number);
  const last=new Date(y,m,0).getDate();
  document.getElementById(prefix+'-date-from').value=sel.value+'-01';
  const to=document.getElementById(prefix+'-date-to');
  to.value=sel.value+'-'+String(last).padStart(2,'0');
  to.dispatchEvent(new Event('change'));
}
// Default for every From/To filter on all tabs: today, local date (toISOString would give the UTC day)
function invToday(f,t){const d=new Date().toLocaleDateString('en-CA');document.getElementById(f).value=d;document.getElementById(t).value=d;}

// ---- ? button: where the money of a line comes from (insurance or not, which insurer, who pays what) ----
const invSrcStore=[];
function invCtx(inv){return {no:inv.invoice_no, ptype:inv.payment_type, insId:inv.insurance_id, visitId:inv.visit_id, insurer:inv.company_name, copay:parseFloat(inv.copayment_percentage ?? 100)};}
function invSrcBtn(it, inv){
  invSrcStore.push([{...it, _ctx:invCtx(inv)}]);
  return ' <button type="button" title="Where does this money come from?" aria-label="Where does this money come from?" onclick="event.stopPropagation();invSrcOpen('+(invSrcStore.length-1)+')" style="background:none;border:none;cursor:pointer;color:#2563eb;padding:0 2px;font-size:13px;"><i class="fa-regular fa-circle-question"></i></button>'+(+it.is_private?'':invInsBtn(it,inv))+invPrivBtn(it,inv)+invLineBtns(it,inv);
}
// Edit price / delete a line with a reason — admin & receptionist, any invoice state (not cancelled)
function invLineBtns(it, inv){
  // Edit & Delete Records right: the line and the test / medicine it bills change together
  if(it.id && window.RM && String(inv.status||'').toLowerCase()!=='cancelled'){
    const all = RM.can('invoice','edit') && RM.can('invoice','delete');
    if(all || !window.invCanEditPaid) return RM.btns('invoice', it.id, 'invAfterManage');
  }
  if(!it.id||!window.invCanEditPaid||String(inv.status||'').toLowerCase()==='cancelled') return '';
  const st='margin-left:4px;padding:1px 6px;border-radius:10px;font-size:10px;font-weight:700;cursor:pointer;border:1px solid ';
  if(!invMayTouchLine(it, inv)){ // entered by someone else (doctor, nurse, lab...): no edit / delete, except setting the price of a 0 RWF line
    if((parseFloat(it.unit_price)||0)>0) return '';
    return ' <button type="button" title="No price: set the price" onclick="event.stopPropagation();invLineEdit('+(+it.id)+',0)" style="'+st+'#fca5a5;background:#fef2f2;color:#b91c1c;"><i class="fas fa-tag" style="font-size:9px;"></i> Set price</button>';
  }
  return ' <button type="button" title="Edit price" onclick="event.stopPropagation();invLineEdit('+(+it.id)+','+(parseFloat(it.unit_price)||0)+')" style="'+st+'#fcd34d;background:#fffbeb;color:#92400e;"><i class="fas fa-pen" style="font-size:9px;"></i></button>'
    +' <button type="button" title="Delete line" onclick="event.stopPropagation();invLineDel('+(+it.id)+')" style="'+st+'#fecaca;background:#fef2f2;color:#dc2626;"><i class="fas fa-trash" style="font-size:9px;"></i></button>';
}
window.invAfterManage = async () => { await invRefreshVisit(); if(typeof paidLoad==='function') paidLoad(); };
async function invLineAct(action, body){
  const j=await (await fetch(billAPI+'&action='+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})).json();
  if(!j.success) return alert(j.message||'Failed');
  await invRefreshVisit(); if(typeof paidLoad==='function') paidLoad();
}
function invLineEdit(id, cur){
  const p=prompt('New unit price (RWF):', cur); if(p===null) return;
  const price=parseFloat(p); if(isNaN(price)||price<0) return alert('Enter a valid price');
  const reason=(prompt('Reason for this price change (required):')||'').trim(); if(!reason) return alert('Reason is required');
  invLineAct('edit_item',{item_id:id,price,reason});
}
function invLineDel(id){
  const reason=(prompt('Reason for deleting this line (required):')||'').trim(); if(!reason) return alert('Reason is required');
  if(confirm('Delete this line from the invoice?')) invLineAct('delete_item',{item_id:id,reason});
}
// "Ins" button: set the insurer's price for this line. Locked once the invoice has any payment.
function invInsBtn(it, inv){
  if(!it.id) return '';
  const stt=String(inv.status||'').toLowerCase();
  const locked=stt==='cancelled'||(!window.invCanEditPaid&&(['paid','partial'].includes(stt)||parseFloat(inv.paid_amount||0)>0));   // paid invoices: admin / receptionist only
  const st='margin-left:4px;padding:1px 7px;border-radius:10px;font-size:10px;font-weight:700;border:1px solid ';
  const cash=String(inv.payment_type||'').toLowerCase()==='self_pay';   // self pay → Cash only; insurance/mixed → Ins only
  if(locked) return ' <span title="Prices are locked (cancelled invoice, or paid: admin / receptionist only)" style="'+st+'#e5e7eb;color:#9ca3af;cursor:not-allowed;"><i class="fas fa-lock" style="font-size:9px;"></i> '+(cash?'Cash':'Ins')+'</span>';
  return cash
    ? ' <button type="button" title="Set the standard price for this item" onclick="event.stopPropagation();invCashSet('+(+it.id)+')" style="'+st+'#86efac;background:#f0fdf4;color:#166534;cursor:pointer;">Cash</button>'
    : ' <button type="button" title="Set insurance price for this item" onclick="event.stopPropagation();invInsOpen('+(+it.id)+')" style="'+st+'#93c5fd;background:#eff6ff;color:#1d4ed8;cursor:pointer;">Ins</button>';
}
// ---- Private item: one procedure / medicine of an insured patient charged at the self-pay price, paid 100% by the patient ----
function invPrivBtn(it, inv){
  const ids=(it._ids||[it.id]).filter(Boolean).map(Number).join(',');
  const can=window.invCanRate&&ids&&String(inv.status||'').toLowerCase()!=='cancelled';
  const st='margin-left:4px;padding:1px 7px;border-radius:10px;font-size:10px;font-weight:700;border:1px solid ';
  const ins=t=>['insurance','mixed'].includes(String(t||'').toLowerCase());
  let back=true; try{ back=+JSON.parse(it.private_prev||'{}').insurance_id>0; }catch(e){}   // the item was with the insurance before
  if(+it.is_private) return ' <span style="'+st+'#c2410c;background:#c2410c;color:#fff;" title="Charged as private: the patient pays all of it"><i class="fas fa-user" style="font-size:9px;"></i> PRIVATE</span>'
    +(can?' <button type="button" class="no-print" title="'+(back?'Give this item back to the insurance':'Remove the Private mark')+'" onclick="event.stopPropagation();invPrivSet(['+ids+'],0,'+back+')" style="'+st+'#d1d5db;background:#fff;color:#374151;cursor:pointer;"><i class="fas fa-undo" style="font-size:9px;"></i> Undo</button>':'');
  // every bill of an insured visit, also a Self Pay one (medicines the insurer has no price for)
  if(!can||!(ins(inv.payment_type)||ins(inv.visit_payment_type)||(invRateVisit.id&&invRateVisit.id===+inv.visit_id))) return '';
  return ' <button type="button" class="no-print" title="Charge this item as private: the insurance does not pay it" onclick="event.stopPropagation();invPrivSet(['+ids+'],1)" style="'+st+'#fdba74;background:#fff7ed;color:#c2410c;cursor:pointer;">Private</button>';
}
async function invPrivSet(ids, on, back=true){
  try{
    if(on){
      const o=await (await fetch(globalBillAPI+'&action=item_private_options&item_id='+ids[0])).json();
      if(!o.success) return alert(o.message||'Failed');
      const d=o.data, f=n=>Math.round(+n||0).toLocaleString()+' RWF';
      if(!confirm('Charge as PRIVATE?\n\n'+d.description+'\nPrice now: '+f(d.unit_price)+'\nPrivate price: '+(+d.private_price>0?f(d.private_price):'none set, the price now is kept')+'\n\nThe insurance pays nothing for this item. The patient pays 100%.'+(d.status==='paid'&&(d.insured||+d.private_price>+d.unit_price)?'\n\nThis invoice is already paid: it goes back to Partial until the patient pays the difference.':''))) return;
    } else if(!confirm(back?'Give this item back to the insurance, at the price it had before?':'Remove the Private mark? The item goes back to the price it had before.')) return;
    const j=await (await fetch(globalBillAPI+'&action=set_item_private',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({item_ids:ids,private:on})})).json();
    alert(j.success?'✓ '+j.message:'Error: '+(j.message||'Failed'));
    if(j.success) await invReopen();
  }catch(e){ alert('Failed: '+e.message); }
}
// ---- Insurance rate of this visit (also when it is paid: paid invoices stay in Paid) ----
// One button at the top of the visit; shown when the visit has an insurance invoice
let invRateVisit={};
function invRateBtnShow(btnId, visitId, invoices){
  const b=document.getElementById(btnId); if(!b) return;
  const i=(invoices||[]).find(x=>['insurance','mixed'].includes(String(x.payment_type||'').toLowerCase())&&String(x.status||'').toLowerCase()!=='cancelled');
  b.style.display=i&&visitId&&window.invCanRate?'inline-flex':'none';
  // BERI employee: the page shows the employee's %, the insurer's own % is in insurer_copayment
  invRateVisit=i?{id:+visitId,cov:100-parseFloat(i.insurer_copayment??i.copayment_percentage??100)}:{};
}
function invRateOpen(){
  const id=invRateVisit.id, cov=invRateVisit.cov; if(!id) return;
  document.getElementById('inv-rate-modal')?.remove();
  const m=document.createElement('div'); m.id='inv-rate-modal';
  m.style.cssText='position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:20px;';
  m.innerHTML=`<div style="background:white;border-radius:12px;width:420px;max-width:95vw;padding:22px;">
    <div style="display:flex;justify-content:space-between;margin-bottom:12px;"><h3 style="font-size:16px;font-weight:600;margin:0;">Insurance rate of this visit</h3><button onclick="document.getElementById('inv-rate-modal').remove()" aria-label="Close" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
    <label for="inv-rate-cov" style="font-size:12px;font-weight:600;">Insurance pays (%)</label>
    <input id="inv-rate-cov" type="number" min="0" max="100" step="any" value="${cov}" oninput="invRateHint()" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0;box-sizing:border-box;">
    <div id="inv-rate-hint" style="font-size:12px;color:#1d4ed8;margin-bottom:10px;"></div>
    <label for="inv-rate-reason" style="font-size:12px;font-weight:600;">Reason *</label>
    <input id="inv-rate-reason" maxlength="200" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 10px;box-sizing:border-box;">
    <div style="font-size:11px;color:var(--gray-500);margin-bottom:12px;">Everything of this visit takes the new rate: consultation, procedures, exams, medicines and other items, also what is added later. Items charged as PRIVATE stay private. Other visits do not change. Paid invoices stay in Paid; any difference is shown on them.</div>
    <button id="inv-rate-save" onclick="invRateSave(${id})" style="width:100%;padding:10px;background:#4338ca;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Save rate</button></div>`;
  document.body.appendChild(m); invRateHint(); document.getElementById('inv-rate-cov').select();
}
function invRateHint(){ const c=parseFloat(document.getElementById('inv-rate-cov').value); document.getElementById('inv-rate-hint').textContent=c>=0&&c<=100?'The patient pays '+Math.round((100-c)*100)/100+'%':'Enter a number from 0 to 100'; }
async function invRateSave(id){
  const cov=parseFloat(document.getElementById('inv-rate-cov').value), reason=document.getElementById('inv-rate-reason').value.trim();
  if(!(cov>=0&&cov<=100)) return alert('Enter a rate from 0 to 100.');
  if(!reason) return alert('Write the reason.');
  const btn=document.getElementById('inv-rate-save'); btn.disabled=true;
  try{
    const j=await (await fetch(globalBillAPI+'&action=set_visit_rate',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:id,coverage_percent:cov,reason})})).json();
    if(!j.success){ btn.disabled=false; return alert('Error: '+(j.message||'Failed')); }
    document.getElementById('inv-rate-modal').remove(); alert('✓ '+j.message); await invReopen();
  }catch(e){ btn.disabled=false; alert('Failed: '+e.message); }
}
// Paid invoice whose rate was changed: what the patient still owes, with a button to collect it
function invRateDueRow(inv){
  const due=Math.round(parseFloat(inv.rate_due||0));
  return due>1?`<div style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-top:2px;"><span style="font-weight:700;color:#c2410c;">Owed after rate change:</span><span style="font-weight:700;color:#c2410c;">${due.toLocaleString()} RWF <button type="button" class="no-print" onclick="event.stopPropagation();invRateCollect(${+inv.id},${due})" style="padding:2px 8px;background:#c2410c;color:#fff;border:0;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;">Collect</button></span></div>`:'';
}
function invRateCollect(id, due){
  document.getElementById('inv-rate-pay')?.remove();
  const m=document.createElement('div'); m.id='inv-rate-pay';
  m.style.cssText='position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:20px;';
  m.innerHTML=`<div style="background:white;border-radius:12px;width:380px;max-width:95vw;padding:22px;">
    <div style="display:flex;justify-content:space-between;margin-bottom:12px;"><h3 style="font-size:16px;font-weight:600;margin:0;">Collect the difference</h3><button onclick="document.getElementById('inv-rate-pay').remove()" aria-label="Close" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
    <label for="inv-rate-amt" style="font-size:12px;font-weight:600;">Amount (RWF)</label>
    <input id="inv-rate-amt" type="number" min="1" max="${due}" step="1" value="${due}" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 10px;box-sizing:border-box;">
    <label for="inv-rate-pm" style="font-size:12px;font-weight:600;">Payment method</label>
    <select id="inv-rate-pm" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 14px;"><option value="">-- Select --</option><option value="cash">Cash</option><option value="card">POS</option><option value="mobile_money">Mobile Money</option></select>
    <button id="inv-rate-paybtn" onclick="invRateCollectSave(${id},${due})" style="width:100%;padding:10px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Record payment</button></div>`;
  document.body.appendChild(m);
}
async function invRateCollectSave(id, due){
  const amt=Math.round(+document.getElementById('inv-rate-amt').value||0), pm=document.getElementById('inv-rate-pm').value;
  if(amt<1||amt>due) return alert('Enter an amount from 1 to '+due.toLocaleString()+' RWF.');
  if(!pm) return alert('Choose Cash, POS or Mobile Money.');
  const btn=document.getElementById('inv-rate-paybtn'); btn.disabled=true;
  try{
    const j=await (await fetch(globalBillAPI+'&action=record_payment_full',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoice_id:id,patient_amount:amt,payment_method:pm})})).json();
    if(!j.success){ btn.disabled=false; return alert('Error: '+(j.message||'Failed')); }
    document.getElementById('inv-rate-pay').remove(); alert('✓ '+amt.toLocaleString()+' RWF received ('+(j.data?.receipt_no||'')+').'); await invReopen();
  }catch(e){ btn.disabled=false; alert('Failed: '+e.message); }
}
// Reload the visit that is open, on whichever tab (Pending, Partial, Paid); back to the list when it left this tab
async function invReopen(){
  if(typeof paidShowVisit==='function'){ const v=paidCurrentVisitData&&paidCurrentVisitData.visit_id; await paidLoad(); if(v&&paidAllVisits.some(x=>String(x.visit_id)===String(v))) await paidShowVisit(v); return; }
  if(typeof partialShowVisit==='function'){ const v=partialCurrentVisitData&&partialCurrentVisitData.visit_id; await partialLoad(); if(v&&partialAllVisits.some(x=>String(x.visit_id)===String(v))) await partialShowVisit(v); return; }
  await invRefreshVisit();
}
// Stay on the open invoice: reload list data + re-render the visit view (falls back to page reload)
async function invRefreshVisit(){const v=invCurrentVisitData&&invCurrentVisitData.visit_id; if(!v) return location.reload(); await invLoad(); invShowVisit(v);}
let invCashId=0;
async function invCashSet(itemId){
  try{
    const j=await (await fetch(billAPI+'&action=item_cash_options&item_id='+itemId)).json();
    if(!j.success) return alert(j.message||'Cannot edit this line');
    const d=j.data; invCashId=itemId;
    document.getElementById('inv-cash-modal')?.remove();
    const m=document.createElement('div'); m.id='inv-cash-modal';
    m.style.cssText='position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:20px;';
    m.innerHTML=`<div style="background:white;border-radius:12px;width:420px;max-width:95vw;padding:22px;">
      <div style="display:flex;justify-content:space-between;margin-bottom:12px;"><h3 style="font-size:16px;font-weight:600;margin:0;">Standard price (cash)</h3><button onclick="document.getElementById('inv-cash-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
      <div style="font-weight:600;font-size:13px;">${iEsc(d.description)}</div>
      <div style="font-size:11px;color:var(--gray-500);margin-bottom:12px;">Invoice ${iEsc(d.invoice_no)} · current price ${(+d.unit_price).toLocaleString()} RWF × ${d.quantity}</div>
      <label style="font-size:12px;font-weight:500;">Standard price per unit (RWF)</label>
      <input id="inv-cash-price" type="number" min="0" step="1" value="${+d.standard_price}" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 10px;box-sizing:border-box;">
      <div style="font-size:11px;color:var(--gray-500);margin-bottom:12px;">Saved as the standard price of this item, so future bills use it. This line is billed at it and the patient pays it in full (BERI insurance: the employee pays 15%).</div>
      <button id="inv-cash-save" onclick="invCashSave()" style="width:100%;padding:10px;background:#166534;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Save price</button></div>`;
    document.body.appendChild(m);
  }catch(e){ alert('Failed: '+e.message); }
}
async function invCashSave(){
  const price=parseFloat(document.getElementById('inv-cash-price').value);
  if(!(price>=0)) return alert('Enter a valid price.');
  const btn=document.getElementById('inv-cash-save'); btn.disabled=true;
  try{
    const j=await (await fetch(billAPI+'&action=set_item_cash_price',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({item_id:invCashId,price})})).json();
    if(!j.success){ btn.disabled=false; return alert('Error: '+(j.message||'')); }
    document.getElementById('inv-ins-modal')?.remove(); document.getElementById('inv-cash-modal')?.remove(); alert('✓ '+j.message); invRefreshVisit();
  }catch(e){ btn.disabled=false; alert('Failed: '+e.message); }
}
let invInsData=null;
async function invInsOpen(itemId){
  try{
    const j=await (await fetch(billAPI+'&action=item_ins_options&item_id='+itemId)).json();
    if(!j.success) return alert(j.message||'Cannot edit this line');
    invInsData={itemId,...j.data};
    const d=invInsData, cur=d.insurers.find(x=>+x.id===+d.current_company_id)||d.insurers[0];
    document.getElementById('inv-ins-modal')?.remove();
    const m=document.createElement('div'); m.id='inv-ins-modal';
    m.style.cssText='position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:20px;';
    m.innerHTML=`<div style="background:white;border-radius:12px;width:440px;max-width:95vw;padding:22px;">
      <div style="display:flex;justify-content:space-between;margin-bottom:12px;"><h3 style="font-size:16px;font-weight:600;margin:0;">Insurance price</h3><button onclick="document.getElementById('inv-ins-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
      <div style="font-weight:600;font-size:13px;">${iEsc(d.description)}</div>
      <div style="font-size:11px;color:var(--gray-500);margin-bottom:12px;">Invoice ${iEsc(d.invoice_no)} · current price ${(+d.unit_price).toLocaleString()} RWF × ${d.quantity}</div>
      <label style="font-size:12px;font-weight:500;">Insurance${d.all_insurers?' <span style="color:#b45309;">(patient has none: all insurers listed)</span>':''}</label>
      <select id="inv-ins-co" onchange="invInsPick()" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 10px;">${d.insurers.map(x=>`<option value="${x.id}" ${cur&&+x.id===+cur.id?'selected':''}>${iEsc(x.name)}</option>`).join('')}</select>
      <label style="font-size:12px;font-weight:500;">Price per unit (RWF)</label>
      <input id="inv-ins-price" type="number" min="0" step="1" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 4px;box-sizing:border-box;">
      <div id="inv-ins-hint" style="font-size:11px;color:var(--gray-500);margin-bottom:10px;"></div>
      <label style="display:flex;gap:8px;align-items:center;font-size:12px;margin-bottom:14px;"><input type="checkbox" id="inv-ins-unpaid" checked> Also update this item on this insurer's other unpaid invoices</label>
      <div style="font-size:11px;color:var(--gray-500);margin-bottom:12px;">Saved to the insurer's price list, so future bills use it.</div>
      <button id="inv-ins-save" onclick="invInsSave()" style="width:100%;padding:10px;background:#1d4ed8;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Save price</button></div>`;
    document.body.appendChild(m); invInsPick();
  }catch(e){ alert('Failed: '+e.message); }
}
function invInsPick(){
  const d=invInsData, co=d.insurers.find(x=>+x.id===+document.getElementById('inv-ins-co').value);
  document.getElementById('inv-ins-price').value=co&&co.list_price!==null?co.list_price:d.unit_price;
  document.getElementById('inv-ins-hint').textContent=co&&co.list_price!==null?'Current list price for '+co.name+': '+(+co.list_price).toLocaleString()+' RWF':'No list price yet for this insurer: it will be created.';
}
async function invInsSave(){
  const d=invInsData, price=parseFloat(document.getElementById('inv-ins-price').value);
  if(!(price>=0)) return alert('Enter a valid price.');
  const btn=document.getElementById('inv-ins-save'); btn.disabled=true;
  try{
    const j=await (await fetch(billAPI+'&action=set_item_insurance_price',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({item_id:d.itemId,insurance_id:+document.getElementById('inv-ins-co').value,price,apply_unpaid:document.getElementById('inv-ins-unpaid').checked})})).json();
    if(!j.success){ btn.disabled=false; return alert('Error: '+(j.message||'')); }
    document.getElementById('inv-ins-modal')?.remove(); document.getElementById('inv-cash-modal')?.remove(); alert('✓ '+j.message); invRefreshVisit();
  }catch(e){ btn.disabled=false; alert('Failed: '+e.message); }
}
function invSrcOpen(idx){
  const fm=n=>Math.floor((parseFloat(n)||0)+0.5+1e-9).toLocaleString();
  const lines=invSrcStore[idx]||[];
  const rows=lines.map(it=>{
    const c=it._ctx||{}, total=parseFloat(it.total)||0, ins=c.ptype==='insurance'||c.ptype==='mixed';
    const m=String(it.description||'').match(/Ins\. pays:\s*([\d,]+)\s*\|\s*Pt\. pays:\s*([\d,]+)/);
    const cp=isNaN(c.copay)?100:c.copay;
    const pat=!ins?total:m?parseFloat(m[2].replace(/,/g,'')):Math.floor(total*cp/100+0.5+1e-9);
    return '<tr style="border-bottom:1px solid #f3f4f6;"><td style="padding:8px 10px;font-family:monospace;">'+iEsc(c.no||'—')+'</td><td style="padding:8px 10px;">'+
      (ins?'<span style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;border-radius:6px;padding:2px 8px;font-weight:600;"><i class="fas fa-shield-alt"></i> Insurance — '+iEsc(c.insurer||'unknown insurer')+'</span>'
          :'<span style="background:#f3f4f6;color:#374151;border-radius:6px;padding:2px 8px;font-weight:600;"><i class="fas fa-user"></i> Non-insurance (patient pays)</span>')+
      '</td><td style="padding:8px 10px;text-align:right;">'+fm(total)+'</td><td style="padding:8px 10px;text-align:right;color:#166534;">'+(ins?fm(total-pat):'—')+'</td><td style="padding:8px 10px;text-align:right;color:#92400e;">'+fm(pat)+'</td></tr>';
  }).join('');
  const old=document.getElementById('inv-src-modal'); if(old) old.remove();
  const m=document.createElement('div');
  m.id='inv-src-modal';
  m.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px;';
  m.innerHTML='<div style="background:white;border-radius:12px;max-width:680px;width:100%;max-height:80vh;overflow:auto;box-shadow:0 10px 30px rgba(0,0,0,.25);">'+
    '<div style="display:flex;justify-content:space-between;align-items:center;padding:14px 18px;border-bottom:1px solid #e5e7eb;"><div><div style="font-weight:700;font-size:14px;">Where this money comes from</div><div style="font-size:12px;color:#6b7280;">'+iEsc((lines[0]||{}).description||'')+'</div></div>'+
    '<button type="button" aria-label="Close" style="background:none;border:none;font-size:18px;cursor:pointer;color:#6b7280;"><i class="fas fa-times"></i></button></div>'+
    '<table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:#f9fafb;text-align:left;"><th style="padding:8px 10px;">Invoice</th><th style="padding:8px 10px;">Billed to</th><th style="padding:8px 10px;text-align:right;">Line total</th><th style="padding:8px 10px;text-align:right;">Insurer pays</th><th style="padding:8px 10px;text-align:right;">Patient pays</th></tr></thead><tbody>'+rows+'</tbody></table>'+
    '<div style="padding:12px 18px 16px;border-top:1px solid #e5e7eb;"><div style="font-weight:700;font-size:13px;margin-bottom:8px;"><i class="fas fa-tags"></i> System tariff</div><div id="inv-src-tariff" style="font-size:12px;color:#6b7280;">Loading…</div></div></div>';
  const close=()=>{m.remove();document.removeEventListener('keydown',onKey);};
  const onKey=e=>{if(e.key==='Escape')close();};
  m.addEventListener('mousedown',e=>{if(e.target===m)close();});
  m.querySelector('button').addEventListener('click',close);
  document.addEventListener('keydown',onKey);
  document.body.appendChild(m);
  Promise.all(lines.map(it=>{
    const c=it._ctx||{}, drug=/^(medication|pharmacy|drug)/i.test(it.category||'');
    const q=(!drug&&it.service_id)?'service_id='+it.service_id:it.item_id?'item_id='+it.item_id:'';
    if(!q) return Promise.resolve({it,none:true});
    return fetch(globalBillAPI.replace('patients/billing','service-catalog')+'&action=tariff_info&'+q+'&insurance_id='+(c.insId||0)+'&visit_id='+(c.visitId||0))
      .then(r=>r.json()).then(j=>({it,j})).catch(()=>({it,none:true}));
  })).then(res=>{
    const box=document.getElementById('inv-src-tariff'); if(!box) return;
    box.innerHTML=res.map(x=>{
      const c=x.it._ctx||{};
      if(x.none||!x.j.success) return '<div style="margin-bottom:8px;">'+iEsc(c.no||'')+': no catalog link for this line, so no tariff to show (price was typed in manually).</div>';
      const d=x.j.data;
      return '<div style="margin-bottom:12px;"><div style="color:#111827;font-weight:600;">'+iEsc(c.no||'')+' — '+iEsc(d.service)+'</div>'+
        '<div style="margin:2px 0 4px;">'+(d.insurer?'Insurer: '+iEsc(d.insurer)+' ('+iEsc(d.tariff_group||'no group')+' tariff)':'Self-pay tariff')+' · patient category: '+iEsc(d.tariff_category)+'</div>'+
        '<table style="width:100%;border-collapse:collapse;"><tbody>'+d.lines.map(l=>{
          const hit=d.applied_label===l.label;
          return '<tr style="border-bottom:1px solid #f3f4f6;'+(hit?'background:#f0fdf4;font-weight:700;color:#166534;':'')+'"><td style="padding:5px 8px;">'+iEsc(l.label)+(hit?' ✓ applied':'')+'</td><td style="padding:5px 8px;text-align:right;">'+(l.price?fm(l.price)+' RWF':'— not set')+'</td></tr>';
        }).join('')+'</tbody></table>'+
        '<div style="margin-top:4px;">System price used: <b>'+fm(d.applied)+' RWF</b> · invoiced unit price: <b>'+fm(x.it.unit_price)+' RWF</b>'+(Math.abs((d.applied||0)-(parseFloat(x.it.unit_price)||0))>0.5?' <span style="color:#b91c1c;">(differs from the system tariff)</span>':'')+'</div></div>';
    }).join('');
  });
}

// Re-price one invoice with the patient's current insurance and show what it was vs what it is now
async function invRecalc(visitId, patientId, invoiceId=0){
  if(!confirm("Recalculate "+(invoiceId?"this invoice":"all unpaid invoices of this visit")+" with the patient's current insurance?\nPrices, totals and the ledger entry will be updated.")) return;
  try{
    const r=await fetch(globalBillAPI+'&action=recalculate_visit',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:visitId,patient_id:patientId,invoice_id:invoiceId||undefined})});
    const j=await r.json();
    if(!j.success){ alert('Error: '+(j.message||'Recalculation failed')); return; }
    const list=j.data.invoices||[]; if(!list.length){ alert(j.message); return; }
    const f=n=>Math.round(n).toLocaleString()+' RWF';
    const row=(l,a,b,c)=>`<tr><td style="padding:6px 8px;color:var(--gray-500);">${l}</td><td style="padding:6px 8px;text-align:right;">${a}</td><td style="padding:6px 8px;text-align:right;font-weight:700;color:${c||'inherit'};">${b}</td></tr>`;
    const card=d=>`<div style="margin-bottom:16px;"><div style="font-weight:700;color:var(--primary-color);margin-bottom:6px;">${iEsc(d.invoice_no)}</div>
      ${d.note?`<div style="padding:8px 10px;background:#fffbeb;border-radius:6px;margin-bottom:6px;">${iEsc(d.note)}</div>`:''}
      <table style="width:100%;border-collapse:collapse;"><thead><tr style="border-bottom:1px solid var(--gray-200);"><th></th><th style="padding:6px 8px;text-align:right;">Was</th><th style="padding:6px 8px;text-align:right;">Now</th></tr></thead><tbody>
        ${row('Insurance / payer',iEsc(d.payer_before),iEsc(d.payer_after),d.payer_before===d.payer_after?'':'#1d4ed8')}
        ${row('Invoice total',f(d.total_before),f(d.total_after))}
        ${row('Patient balance',f(d.balance_before),f(d.balance_after))}
      </tbody></table>
      ${d.items.length?`<table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:8px;">${d.items.map(i=>`<tr style="border-top:1px solid var(--gray-100);"><td style="padding:5px 8px;">${iEsc(i.description)} ×${i.qty}</td><td style="padding:5px 8px;text-align:right;">${Math.round(i.price_before).toLocaleString()}</td><td style="padding:5px 8px;text-align:right;font-weight:600;">${Math.round(i.price_after).toLocaleString()}</td></tr>`).join('')}</table>`:'<div style="margin-top:8px;color:var(--gray-500);">No item prices changed.</div>'}</div>`;
    const m=document.createElement('div'); m.style.cssText='position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;padding:16px;';
    m.innerHTML=`<div style="background:white;border-radius:12px;padding:24px;width:560px;max-width:100%;max-height:90vh;overflow:auto;font-size:13px;">
      <h3 style="font-size:16px;font-weight:600;margin-bottom:12px;"><i class="fas fa-sync-alt" style="color:var(--primary-color);"></i> Recalculated</h3>${list.map(card).join('')}
      <div style="text-align:right;"><button id="inv-rc-ok" style="padding:8px 16px;background:var(--primary-color);color:white;border:none;border-radius:6px;cursor:pointer;">Close</button></div></div>`;
    document.body.appendChild(m);
    m.querySelector('#inv-rc-ok').onclick=()=>{ m.remove(); location.reload(); };
  }catch(e){ alert('Request failed: '+e.message); }
}
// Manual date edit → month no longer applies
document.addEventListener('input',e=>{
  const m=/^(\w+)-date-(from|to)$/.exec(e.target.id||'');
  const s=m&&document.getElementById(m[1]+'-month');
  if(s) s.value='';
});

function iEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function calcAge(dateOfBirth){ return patAge(dateOfBirth); }

// Rounding rule: half-up to whole RWF, same as PHP round() in billing-calc.php
function roundBalance(val){
  const n = parseFloat(val || 0);
  if (isNaN(n) || n <= 0) return 0;
  return Math.floor(n + 0.5 + 1e-9);
}

// Calculate individual item breakdown (insurance share vs patient share - whole RWF)
// Part of the bill is paid by an insurer (also a Self Pay bill of a BERI employee: BERI insurance pays 85%)
const invHasInsurer = inv => ['insurance','mixed'].includes(String(inv.payment_type||'').toLowerCase()) || +inv.beri_share > 0;
// " (85%)" beside a label; nothing for a BERI employee's bill or one with private items, where the % differs from line to line
const invPct = (inv, pct) => +inv.beri_share > 0 || (inv.items||[]).some(x => +x.is_private) ? '' : ` (${pct}%)`;
// Payer printed for several invoices: "RSSB + BERI CLINIC (Staff)" before BERI alone (a Self Pay bill of the same visit)
const invInsurerName = list => { const n = list.map(i => i.company_name).filter(Boolean); return n.find(x => x.includes(' + ')) || n[0] || ''; };

function calcInvoiceItemShares(it, isIns, copayPct, hasExplicitOverrides){
  const qty = parseInt(it.quantity || 1);
  const unitPrice = roundBalance(parseFloat(it.unit_price || 0));
  const lineTotal = roundBalance(parseFloat(it.total !== undefined && it.total !== null ? it.total : (unitPrice * qty)));
  const insPrice = parseFloat(it.insurance_price || 0);
  const topup = 0; // top-ups removed (server ignores them too)
  const applyIns = parseInt(it.apply_insurance || 0);
  const coverPct = Math.max(0, 100 - copayPct);

  let insShare = 0;
  let patShare = lineTotal;

  if (+it.is_private) {
    // charged as private: the patient pays all of it
    insShare = 0;
  } else if (it.beri_patient_pct != null) {
    // BERI employee with another insurer: 0% of covered lines, 15% of the others; the insurer(s) pay the rest
    patShare = roundBalance(lineTotal * it.beri_patient_pct / 100);
    insShare = Math.max(0, lineTotal - patShare);
  } else if (isIns) {
    if (applyIns > 0 && insPrice > 0) {
      // Item has explicit insurance price & topup
      patShare = roundBalance(((insPrice * (copayPct / 100)) * qty) + (topup * qty));
      insShare = Math.max(0, lineTotal - patShare);
    } else if (applyIns > 0) {
      // Explicitly marked as covered with regular unit price
      patShare = roundBalance(lineTotal * (copayPct / 100));
      insShare = Math.max(0, lineTotal - patShare);
    } else if (insPrice > 0) {
      // Insurance price specified
      patShare = roundBalance(((insPrice * (copayPct / 100)) * qty) + (topup * qty));
      insShare = Math.max(0, lineTotal - patShare);
    } else if (!hasExplicitOverrides) {
      // Standard insurance invoice without item-level custom flags: standard copay applies to all items
      patShare = roundBalance(lineTotal * (copayPct / 100));
      insShare = Math.max(0, lineTotal - patShare);
    } else {
      // In an invoice with custom override items, an item with apply_insurance=0 and insurance_price=0 is patient self-pay
      insShare = 0;
      patShare = lineTotal;
    }
  } else {
    insShare = 0;
    patShare = lineTotal;
  }

  return {
    qty,
    unitPrice,
    lineTotal,
    insShare: Math.round(insShare),
    patShare: Math.round(patShare),
    topup,
    insPrice,
    applyIns
  };
}

// Display/print only: drug lines with the same drug and unit price become one line (SUM qty, discount, total). DB rows are untouched.
function invMergeLines(items){
  const out = [], seen = {};
  (items || []).forEach(it => {
    if (!['medication', 'pharmacy', 'drug'].includes(String(it.category || '').toLowerCase())) { out.push(it); return; }
    const k = [it.item_id || it.service_id || it.description, parseFloat(it.unit_price || 0), parseFloat(it.insurance_price || 0), parseFloat(it.patient_topup || 0), parseInt(it.apply_insurance || 0), +it.is_private || 0].join('|');
    if (!(k in seen)) { seen[k] = out.length; out.push({...it, _ids: [it.id]}); return; }
    const m = out[seen[k]];
    m._ids.push(it.id);
    m.quantity = parseFloat(m.quantity || 0) + parseFloat(it.quantity || 0);
    m.discount = parseFloat(m.discount || 0) + parseFloat(it.discount || 0);
    m.total = parseFloat(m.total || 0) + parseFloat(it.total || 0);
  });
  return out;
}

// Calculate patient share consistently using calcInvoiceItemShares or total
function calculatePatientShare(inv){
  if (!inv) return 0;
  const rawComp = inv.company_name || '';
  const isPrivate = (inv.payment_type === 'self_pay' || inv.visit_payment_type === 'self_pay' || !rawComp || rawComp.toLowerCase().includes('prive') || rawComp.toLowerCase().includes('private'));
  const isIns = !isPrivate && (inv.payment_type === 'insurance' || inv.payment_type === 'mixed' || rawComp !== '');
  const copayPct = parseFloat(inv.copayment_percentage ?? (isIns ? 15 : 100));
  const total = roundBalance(parseFloat(inv.total || 0));

  // Server computes patient_share from the items (billing-calc.php) — single source of truth
  if (inv.patient_share !== undefined && inv.patient_share !== null) return roundBalance(parseFloat(inv.patient_share));
  const items = inv._items || inv.items || [];
  if (!items.length) {
    return isIns ? roundBalance(total * (copayPct / 100)) : total;
  }

  const hasExplicit = items.some(item => 
    parseInt(item.apply_insurance || 0) > 0 || parseFloat(item.insurance_price || 0) > 0
  );

  let patSum = 0;
  items.forEach(it => {
    const shares = calcInvoiceItemShares(it, isIns, copayPct, hasExplicit);
    patSum += shares.patShare;
  });

  return roundBalance(patSum);
}

// Cash the patient paid beyond their share (e.g. a line was removed after payment) → refund due
function invSurplusRow(inv){
  const paid=(inv.payment_records||[]).filter(r=>r.status==='completed').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
  const surplus=Math.round(paid-calculatePatientShare(inv));
  return surplus>1?`<div style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-top:2px;"><span style="font-weight:700;color:#7c3aed;">Surplus — refund to patient:</span><span style="font-weight:700;color:#7c3aed;">${surplus.toLocaleString()} RWF <button type="button" class="no-print" onclick="event.stopPropagation();invRefund(${inv.id},${surplus},'${iEsc(inv.invoice_no||'')}')" style="margin-left:8px;padding:3px 10px;border:1px solid #7c3aed;background:#f5f3ff;color:#6d28d9;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;" title="Record the money given back: it comes off your cash check">Record refund</button></span></div>`:'';
}
// Money given back to the patient: recorded as a refund by whoever gives it, so it comes off their cash check
function invRefund(invId,surplus,invNo){
  const m=document.createElement('div');m.id='inv-refund-modal';m.style.cssText='position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  m.innerHTML=`<div style="background:#fff;border-radius:12px;width:420px;max-width:95vw;padding:22px;">
    <div style="display:flex;justify-content:space-between;margin-bottom:12px;"><h3 style="font-size:16px;font-weight:600;margin:0;"><i class="fas fa-undo" style="color:#7c3aed;"></i> Give money back</h3><button onclick="document.getElementById('inv-refund-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
    <div style="background:#f5f3ff;border-radius:8px;padding:10px 12px;margin-bottom:12px;font-size:13px;">${iEsc(invNo)}: the patient paid <strong>${surplus.toLocaleString()} RWF</strong> more than their share.</div>
    <label style="font-size:12px;font-weight:600;">Amount given back</label>
    <input id="inv-refund-amount" type="number" min="1" max="${surplus}" step="1" value="${surplus}" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 10px;">
    <label style="font-size:12px;font-weight:600;">Given back by</label>
    <select id="inv-refund-method" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;margin:4px 0 14px;"><option value="">-- Select --</option><option value="cash">Cash</option><option value="card">POS</option><option value="mobile_money">Mobile Money</option></select>
    <button id="inv-refund-btn" onclick="invRefundConfirm(${invId},${surplus})" style="width:100%;padding:11px;background:#7c3aed;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;"><i class="fas fa-check"></i> Record refund</button></div>`;
  document.body.appendChild(m);
}
async function invRefundConfirm(invId,surplus){
  const amount=Math.round(+document.getElementById('inv-refund-amount').value||0),pm=document.getElementById('inv-refund-method').value;
  if(!pm) return alert('Choose how the money was given back (Cash, POS or Mobile Money).');
  if(amount<=0||amount>surplus) return alert('Enter an amount between 1 and '+surplus.toLocaleString()+' RWF.');
  const btn=document.getElementById('inv-refund-btn');btn.disabled=true;btn.innerHTML='<i class="fas fa-spinner fa-spin"></i> Saving…';
  try{
    const j=await (await fetch(globalBillAPI+'&action=refund_surplus',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoice_id:invId,amount:amount,payment_method:pm})})).json();
    if(!j.success){alert(j.message||'Refund failed');btn.disabled=false;btn.innerHTML='<i class="fas fa-check"></i> Record refund';return;}
    document.getElementById('inv-refund-modal').remove();
    alert('✓ Refund of '+amount.toLocaleString()+' RWF recorded ('+(j.data&&j.data.receipt_no||'')+').');
    if(typeof invRefreshMarks==='function')invRefreshMarks();if(typeof paidShowVisit==='function')await invReopen();else await invLoad();
  }catch(e){alert('Request failed: '+e.message);btn.disabled=false;}
}

// Generate printable HTML for Proforma Invoice
function generateProformaInvoiceHTML(visit, items, grandTotal, grandPatientShare, grandInsShare, grandPaid, grandPatientDue, hospital, isSingleInvoice = false) {
  const invoices = visit.invoices || [];
  const received = invDocReceived(invoices);
  // lines not tagged per invoice take the (only) invoice's payer
  const first = invoices[0] || {};
  const tagged = (items || []).map(it => it._copay === undefined ? invDocTag([it], first)[0] : it);
  return invDocumentHTML({
    fi: visit.fi, hs: hospital || {}, wmText: 'PROFORMA INVOICE',
    patient: { name: visit.patient_name || ((visit.first_name || '') + ' ' + (visit.last_name || '')), patient_no: visit.patient_no, phone: visit.phone, gender: first.gender, dob: first.date_of_birth, visit_type: first.visit_type },
    insurer: invInsurerName(invoices),
    invoiceNos: invoices.map(i => i.invoice_no).filter(Boolean).join(', '),
    items: tagged, total: grandTotal, patient_share: grandPatientShare, insurance_share: grandInsShare, paid: grandPaid,
    receivedBy: received.by, receivedOn: received.on
  });
}

// One proforma per department (invoices of different departments print on separate pages)
function invDeptGroup(groups, inv){
  const k=inv.department_name||'';
  return groups[k]||(groups[k]={dept:k, items:[], total:0, ins:0, pat:0, paid:0, due:0});
}
function invProformaByDept(visit, groups, hospital){
  const list=Object.values(groups);
  return list.map((g,i)=>{
    const invs=(visit.invoices||[]).filter(x=>(x.department_name||'')===g.dept);
    const v=list.length>1 ? {...visit, invoices:invs} : visit;
    const html=generateProformaInvoiceHTML(v, g.items, g.total, g.pat, g.ins, g.paid, g.due, hospital);
    return `<div class="inv-dept-doc" data-dept="${iEsc(g.dept||'General')}" style="${i?'page-break-before:always;':''}">${html}</div>`;
  }).join('');
}

// Show proforma preview modal
function invShowPrintPreviewModal(html, title, docTitle) {
  let modal = document.getElementById('inv-proforma-preview-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'inv-proforma-preview-modal';
    modal.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.65);z-index:99999;overflow-y:auto;padding:30px 20px;display:flex;align-items:flex-start;justify-content:center;';
    modal.innerHTML = `
      <div style="width:100%;max-width:880px;margin:0 auto;position:relative;">
        <div style="background:#0f172a;color:white;padding:12px 20px;border-radius:10px 10px 0 0;display:flex;justify-content:space-between;align-items:center;">
          <span style="font-size:14px;font-weight:700;display:flex;align-items:center;gap:8px;" id="inv-proforma-preview-title">
            <i class="fas fa-file-invoice" style="color:#38bdf8;"></i> Proforma Invoice Preview
          </span>
          <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
            <span id="inv-proforma-dept-btns" style="display:contents;"></span>
            <button id="inv-proforma-print-btn" style="padding:8px 18px;background:#0284c7;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;"><i class="fas fa-print"></i> Print / Save PDF</button>
            <button onclick="document.getElementById('inv-proforma-preview-modal').style.display='none'" style="padding:8px 14px;background:#475569;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;">✕ Close</button>
          </div>
        </div>
        <div id="inv-proforma-preview-body" style="background:white;border-radius:0 0 10px 10px;box-shadow:0 10px 40px rgba(0,0,0,.3);overflow:hidden;"></div>
      </div>
    `;
    document.body.appendChild(modal);
  }

  document.getElementById('inv-proforma-preview-title').innerHTML = `<i class="fas fa-file-invoice" style="color:#38bdf8;"></i> ${iEsc(title || 'Proforma Invoice Preview')}`;
  document.getElementById('inv-proforma-preview-body').innerHTML = html;

  const body = document.getElementById('inv-proforma-preview-body');
  const doPrint = (printContent, name) => {
    const printWin = window.open('', '_blank', 'width=900,height=750');
    printWin.document.write(`<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>${iEsc(name || 'Proforma Invoice')}</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Arial, sans-serif; font-size: 12px; color: #333; background: white; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 6px 8px; border: 1px solid #ddd; }
    thead tr { background: #f0f0f0; }
    @media print {
      body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      @page { margin: 10mm; size: A4; }
    }
  </style>
</head>
<body>${printContent}</body>
</html>`);
    printWin.document.close();
    printWin.focus();
    setTimeout(() => { printWin.print(); printWin.close(); }, 500);
  };
  // One download button per department (browser "Save as PDF" names the file from the title)
  const docs = body.querySelectorAll('.inv-dept-doc');
  document.getElementById('inv-proforma-dept-btns').innerHTML = '';
  if (docs.length > 1) docs.forEach(d => {
    const btn = document.createElement('button');
    btn.style.cssText = 'padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;';
    btn.innerHTML = '<i class="fas fa-download"></i> ' + iEsc(d.dataset.dept);
    btn.onclick = () => doPrint(d.outerHTML.replace('page-break-before:always;', ''), (docTitle || 'Proforma_Invoice') + '_' + d.dataset.dept.replace(/\s+/g, '_'));
    document.getElementById('inv-proforma-dept-btns').appendChild(btn);
  });
  const printBtn = document.getElementById('inv-proforma-print-btn');
  printBtn.innerHTML = docs.length > 1 ? '<i class="fas fa-print"></i> Print All' : '<i class="fas fa-print"></i> Print / Save PDF';
  printBtn.onclick = () => doPrint(body.innerHTML, docTitle);

  modal.style.display = 'flex';
}

const invGlobalBillAPI = '<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing';
invGlobalIsAdmin = <?php echo $isAdmin ? 'true' : 'false'; ?>;

let _editInvCurrentData = null;
let _editInvCompaniesList = [];
let _editInvServicesList = [];

async function invDeleteInvoice(id,visitId,reload){
  if(window.RM && RM.can('invoice','delete')) return RM.delInvoice(+id, () => reload(visitId));   // with the tests / medicines it bills
  if(!confirm('Delete this invoice? It is cancelled and its journal entries are reversed.')) return;
  try{
    const j=await (await fetch(invGlobalBillAPI+'&id='+id,{method:'DELETE'})).json();
    if(!j.success) return alert(j.message||'Delete failed');
    reload(visitId);
  }catch(e){alert('Delete failed');}
}

async function invOpenEditModal(invoiceId) {
let modal = document.getElementById('inv-edit-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'inv-edit-modal';
    modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.65);z-index:99999;overflow-y:auto;padding:24px 16px;display:flex;align-items:flex-start;justify-content:center;';
    document.body.appendChild(modal);
  }

  modal.innerHTML = `
    <div style="background:white;border-radius:12px;width:100%;max-width:960px;margin:auto;box-shadow:0 20px 50px rgba(0,0,0,0.3);overflow:hidden;">
      <div style="padding:30px;text-align:center;color:var(--gray-500);font-size:14px;"><i class="fas fa-spinner fa-spin" style="margin-right:8px;"></i> Loading invoice details and pricing catalogs...</div>
    </div>
  `;
  modal.style.display = 'flex';

  try {
    const rootPath = '<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>';
    const [rInv, rComp, rServ, rCons] = await Promise.all([
      fetch(invGlobalBillAPI + '&id=' + invoiceId).then(r => r.json()),
      fetch(rootPath + '/api.php?endpoint=insurance/companies').then(r => r.json()).catch(() => ({ data: [] })),
      fetch(rootPath + '/api.php?endpoint=settings/service-catalog&limit=500').then(r => r.json()).catch(() => ({ data: [] })),
      fetch(rootPath + '/api.php?endpoint=patients/visits&action=consult_all').then(r => r.json()).catch(() => ({ data: [] }))
    ]);
    window._invConsultSvcs = rCons.data || [];

    if (!rInv.success || !rInv.data) {
      alert('Failed to load invoice: ' + (rInv.message || 'Not found'));
      modal.style.display = 'none';
      return;
    }

    _editInvCurrentData = rInv.data;
    const compData = rComp.data || [];
    _editInvCompaniesList = Array.isArray(compData) ? compData : (compData.companies || []);
    const servData = rServ.data || [];
    _editInvServicesList = Array.isArray(servData) ? servData : (servData.services || []);

    invRenderEditModalContent();
  } catch(e) {
    alert('Error loading invoice: ' + e.message);
    modal.style.display = 'none';
  }
}

function invRenderEditModalContent() {
  const inv = _editInvCurrentData;
  const modal = document.getElementById('inv-edit-modal');
  if (!inv || !modal) return;

  const isIns = (inv.payment_type || '').toLowerCase() === 'insurance' || (inv.payment_type || '').toLowerCase() === 'mixed';
  const copayPct = parseFloat(inv.copayment_percentage ?? (isIns ? 15 : 100));
  const patientName = iEsc((inv.first_name || '') + ' ' + (inv.last_name || ''));

  let compOpts = '<option value="">-- Select Insurance Provider --</option>';
  if (Array.isArray(_editInvCompaniesList)) {
    _editInvCompaniesList.forEach(c => {
      const sel = (String(c.id) === String(inv.insurance_id || '')) ? 'selected' : '';
      compOpts += `<option value="${c.id}" ${sel}>${iEsc(c.name)}</option>`;
    });
  }

  const categories = ['consultation', 'laboratory', 'pharmacy', 'nursing', 'radiology', 'procedure', 'ambulance', 'other'];

  const items = inv.items || [];
  let itemsRowsHtml = '';
  items.forEach((it, idx) => {
    itemsRowsHtml += invBuildEditItemRowHtml(it, idx, categories);
  });

  modal.innerHTML = `
    <div style="background:white;border-radius:12px;width:100%;max-width:980px;margin:auto;box-shadow:0 20px 60px rgba(0,0,0,0.35);overflow:hidden;">
      <!-- Header -->
      <div style="background:linear-gradient(135deg, #1e293b, #0f172a);color:white;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;">
        <div>
          <div style="display:flex;align-items:center;gap:10px;">
            <span style="font-size:17px;font-weight:700;"><i class="fas fa-tag" style="color:#f59e0b;"></i> Edit Invoice Pricing — ${iEsc(inv.invoice_no)}</span>
            <span style="background:#fef3c7;color:#92400e;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;"><i class="fas fa-user-shield"></i> Audited edit</span>
          </div>
          <div style="font-size:12px;color:#94a3b8;margin-top:4px;display:flex;gap:14px;flex-wrap:wrap;">
            <span>Patient: <strong style="color:white;">${patientName}</strong> (${iEsc(inv.patient_no || '—')})</span>
            <span>Visit: <strong style="color:white;">${iEsc(inv.visit_no || '—')}</strong></span>
            <span>Status: <strong style="color:#38bdf8;">${(inv.status||'').toUpperCase()}</strong></span>
            <span><i class="fas fa-user-edit" style="color:#f59e0b;"></i> Created by: <strong style="color:#fef3c7;">${iEsc(inv.created_by_name || 'Staff / System')}</strong>${inv.created_at ? ' (' + iEsc(inv.created_at.substring(0,16)) + ')' : ''}</span>
          </div>
        </div>
        <button onclick="document.getElementById('inv-edit-modal').style.display='none'" style="background:none;border:none;color:#94a3b8;font-size:24px;cursor:pointer;line-height:1;" title="Close">&times;</button>
      </div>

      <!-- Body -->
      <div style="padding:20px 24px;max-height:78vh;overflow-y:auto;background:#f8fafc;">
        <!-- Price Only Notice Banner -->
        <div style="background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:10px 14px;margin-bottom:16px;color:#92400e;font-size:12px;display:flex;align-items:center;gap:10px;">
          <i class="fas fa-lock" style="font-size:16px;color:#d97706;flex-shrink:0;"></i>
          <div>
            <strong>Price-Only Edit Mode:</strong> Only item unit prices, insurance prices, and patient topups can be edited. Item names, quantities, and billing schemes are locked.
          </div>
        </div>

        <!-- Items Table -->
        <div style="background:white;padding:16px;border-radius:8px;border:1px solid var(--gray-200);margin-bottom:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <div style="font-size:13px;font-weight:700;color:var(--gray-800);display:flex;align-items:center;gap:6px;">
              <i class="fas fa-list" style="color:var(--primary-color);"></i> Invoice Items &amp; Unit Pricing (Editable by Price)
            </div>
            <span style="font-size:11px;color:var(--gray-500);font-style:italic;">
              <i class="fas fa-info-circle"></i> Item quantities &amp; descriptions are fixed
            </span>
          </div>

          <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;font-size:12px;">
              <thead>
                <tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
                  <th style="padding:8px 8px;text-align:left;min-width:180px;">Item / Service Description</th>
                  <th style="padding:8px 8px;text-align:center;width:100px;">Category</th>
                  <th style="padding:8px 8px;text-align:center;width:60px;">Qty</th>
                  <th style="padding:8px 8px;text-align:right;width:120px;color:#0284c7;">Unit Price (RWF) *</th>
                  ${isIns ? `<th style="padding:8px 8px;text-align:center;width:80px;">Insurance</th>` : ''}
                  ${isIns ? `<th style="padding:8px 8px;text-align:right;width:110px;">Ins Price (RWF)</th>` : ''}
                  ${isIns ? `<th style="padding:8px 8px;text-align:right;width:100px;">Topup (RWF)</th>` : ''}
                  <th style="padding:8px 8px;text-align:right;width:110px;">Line Total</th>
                  <th style="padding:8px 8px;text-align:center;width:30px;"></th>
                </tr>
              </thead>
              <tbody id="edit-inv-items-tbody">
                ${itemsRowsHtml}
              </tbody>
            </table>
          </div>
        </div>

        <!-- Financial Breakdown Card -->
        <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:14px 18px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
          <div>
            <div style="font-size:11px;color:#1e40af;font-weight:700;text-transform:uppercase;">Live Calculated Breakdown</div>
            <div style="font-size:12px;color:#3b82f6;margin-top:2px;">Dynamic sync of insurance vs patient shares &amp; journal entry</div>
          </div>
          <div style="display:flex;gap:20px;flex-wrap:wrap;text-align:right;">
            <div>
              <div style="font-size:10px;color:#64748b;">Subtotal</div>
              <div style="font-size:14px;font-weight:700;color:#1e293b;" id="edit-inv-calc-subtotal">0 RWF</div>
            </div>
            ${isIns ? `
            <div>
              <div style="font-size:10px;color:#059669;">Insurance Share</div>
              <div style="font-size:14px;font-weight:700;color:#059669;" id="edit-inv-calc-insshare">0 RWF</div>
            </div>
            <div>
              <div style="font-size:10px;color:#2563eb;">Patient Share</div>
              <div style="font-size:14px;font-weight:700;color:#2563eb;" id="edit-inv-calc-patshare">0 RWF</div>
            </div>
            ` : ''}
            <div>
              <div style="font-size:10px;color:#dc2626;">Net Grand Total</div>
              <div style="font-size:16px;font-weight:800;color:#dc2626;" id="edit-inv-calc-grandtotal">0 RWF</div>
            </div>
          </div>
        </div>

        <!-- Mandatory Audit Reason -->
        <div style="background:#fffbeb;border:1px solid #fef3c7;border-radius:8px;padding:14px 18px;">
          <label style="font-size:12px;font-weight:800;color:#92400e;display:flex;align-items:center;gap:6px;margin-bottom:6px;">
            <i class="fas fa-shield-alt"></i> Reason for Price Modification (Mandatory Audit Trail) <span style="color:#dc2626;">*</span>
          </label>
          <textarea id="edit-inv-reason" rows="2" placeholder="State specifically why prices are being adjusted (e.g. Approved fee adjustment, price correction per hospital policy)..." style="width:100%;padding:8px 12px;border:1px solid #d97706;border-radius:6px;font-size:12px;background:white;" required></textarea>
        </div>
      </div>

      <!-- Footer Action Buttons -->
      <div style="background:white;padding:14px 24px;border-top:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
        <button onclick="document.getElementById('inv-edit-modal').style.display='none'" style="padding:9px 18px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-300);border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;">
          Cancel
        </button>
        <button onclick="invSaveEditedInvoice('${inv.id}')" id="edit-inv-save-btn" style="padding:10px 24px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:13px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:8px;">
          <i class="fas fa-save"></i> Save Price Changes &amp; Update Journal Entry
        </button>
      </div>
    </div>
  `;

  invRecalcEditModalTotals();
}

function invBuildEditItemRowHtml(it, idx, categories) {
  const qty = parseInt(it.quantity || 1);
  const price = parseFloat(it.unit_price || 0);
  const disc = parseFloat(it.discount || 0);
  const insPrice = parseFloat(it.insurance_price || 0);
  const topup = parseFloat(it.patient_topup || 0);
  const applyIns = parseInt(it.apply_insurance || 0) > 0;
  const lineTotal = Math.max(0, (qty * price) - disc);
  const isIns = (_editInvCurrentData?.payment_type || '').toLowerCase() === 'insurance' || (_editInvCurrentData?.payment_type || '').toLowerCase() === 'mixed';
  const mine = invMayTouchLine(it, _editInvCurrentData) || price <= 0;   // someone else's line: shown, but its price cannot be changed (a 0 RWF line can be priced)
  const lock = mine ? '' : ' readonly tabindex="-1" title="Entered by someone else: only they (or an admin) can change it" ';

  return `
    <tr class="edit-inv-row" style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:8px 8px;">
        <div style="font-weight:600;color:var(--gray-900);">${iEsc(it.description || 'Service')}</div>
        ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
        ${(mine && it.category === 'consultation' && (window._invConsultSvcs || []).length) ? invConsultSelect(it) : ''}
        ${mine ? '' : '<div style="font-size:10px;color:#9ca3af;margin-top:2px;"><i class="fas fa-lock"></i> Entered by someone else: read only</div>'}
        <input type="hidden" class="edit-it-id" value="${it.id || ''}">
        <input type="hidden" class="edit-it-disc" value="${disc}">
        <input type="hidden" class="edit-it-desc" value="${iEsc(it.description || '')}">
        <input type="hidden" class="edit-it-service-id" value="${it.service_id || ''}">
      </td>
      <td style="padding:8px 8px;text-align:center;">
        <span style="padding:2px 8px;border-radius:6px;font-size:11px;background:#f3e8ff;color:#6b21a8;font-weight:600;text-transform:capitalize;">${iEsc(it.category || 'service')}</span>
        <input type="hidden" class="edit-it-cat" value="${iEsc(it.category || 'consultation')}">
      </td>
      <td style="padding:8px 8px;text-align:center;">
        <span style="font-weight:700;color:var(--gray-800);font-size:13px;">${qty}</span>
        <input type="hidden" class="edit-it-qty" value="${qty}">
      </td>
      <td style="padding:8px 8px;text-align:right;">
        <input type="number" class="edit-it-price" min="0" step="any" value="${price}"${lock} oninput="invRecalcEditModalTotals()" style="width:100%;padding:6px 8px;border:1.5px solid #0284c7;border-radius:6px;font-size:12px;font-weight:700;text-align:right;background:#f0f9ff;color:#0369a1;" required>
      </td>
      ${isIns ? `
      <td style="padding:8px 8px;text-align:center;">
        ${applyIns ? '<span style="color:#059669;font-weight:700;font-size:11px;"><i class="fas fa-check-circle"></i> Covered</span>' : '<span style="color:var(--gray-400);font-size:11px;">No</span>'}
        <input type="hidden" class="edit-it-apply-ins" value="${applyIns ? 1 : 0}">
      </td>
      <td style="padding:8px 8px;text-align:right;">
        <input type="number" class="edit-it-ins-price" min="0" step="any" value="${insPrice}"${lock} oninput="invRecalcEditModalTotals()" style="width:100%;padding:6px 6px;border:1px solid var(--gray-300);border-radius:6px;font-size:12px;text-align:right;" ${!applyIns ? 'disabled' : ''}>
      </td>
      <td style="padding:8px 8px;text-align:right;">
        <input type="number" class="edit-it-topup" min="0" step="any" value="${topup}" oninput="invRecalcEditModalTotals()" style="width:100%;padding:6px 6px;border:1px solid var(--gray-300);border-radius:6px;font-size:12px;text-align:right;" ${!applyIns ? 'disabled' : ''}>
      </td>
      ` : ''}
      <td style="padding:8px 8px;text-align:right;font-weight:700;color:var(--gray-900);">
        <span class="edit-it-linetotal">${lineTotal.toLocaleString()}</span>
      </td>
      <td style="padding:8px 8px;text-align:center;">
        <span style="color:var(--gray-400);font-size:11px;" title="Item is locked: price only editable"><i class="fas fa-lock"></i></span>
      </td>
    </tr>
  `;
}

// Consultation line: new service id goes to the server (which sets name + insurer price); the price box is only a preview
// Same list as Open Visit: PRIMARY prices, =====, SECONDARY prices (same ids, price differs)
function invConsultSelect(it) {
  const svcs = window._invConsultSvcs || [], cur = parseFloat(it.unit_price ?? it.price ?? 0);
  let done = false;
  const list = k => svcs.map(s => {
    const hit = !done && String(s.id) === String(it.service_id) && Number(s[k]) === cur;
    if (hit) done = true;
    return `<option value="${s.id}" data-price="${s[k]}" ${hit ? 'selected' : ''}>${iEsc(s.name)} — ${Number(s[k]).toLocaleString()} RWF</option>`;
  }).join('');
  return `<select class="edit-it-svc" onchange="invConsultSvcChanged(this)" style="margin-top:4px;width:100%;padding:5px 6px;border:1.5px solid #0284c7;border-radius:6px;font-size:12px;"><option disabled>PRIMARY</option>${list('price_primary')}<option disabled>=====</option><option disabled>SECONDARY</option>${list('price_secondary')}</select>`;
}

function invConsultSvcChanged(sel) {
  const row = sel.closest('tr');
  row.querySelector('.edit-it-service-id').value = sel.value;
  row.querySelector('.edit-it-price').value = sel.selectedOptions[0].dataset.price;
  const ins = row.querySelector('.edit-it-ins-price');
  if (ins && !ins.disabled) ins.value = sel.selectedOptions[0].dataset.price; // covered line: insurer price follows (server re-applies agreed price on save)
  invRecalcEditModalTotals();
}

function invRecalcEditModalTotals() {
  const rows = document.querySelectorAll('.edit-inv-row');
  const payType = (_editInvCurrentData?.payment_type || 'self_pay').toLowerCase();
  const isIns = payType === 'insurance' || payType === 'mixed';
  const copayPct = parseFloat(_editInvCurrentData?.copayment_percentage ?? (isIns ? 15 : 100));
  const discount = parseFloat(_editInvCurrentData?.discount || 0);
  const tax = parseFloat(_editInvCurrentData?.tax || 0);

  let subtotal = 0;
  let totalInsShare = 0;
  let totalPatShare = 0;
  // same flag as calculatePatientShare: any covered / insurer-priced line means the rest are self-pay
  const hasExplicit = [...rows].some(r => parseInt(r.querySelector('.edit-it-apply-ins')?.value || 0) > 0 || parseFloat(r.querySelector('.edit-it-ins-price')?.value || 0) > 0);

  rows.forEach(row => {
    const qty = Math.max(1, parseInt(row.querySelector('.edit-it-qty')?.value || 1));
    const price = Math.max(0, parseFloat(row.querySelector('.edit-it-price')?.value || 0));
    const applyIns = parseInt(row.querySelector('.edit-it-apply-ins')?.value || 0) > 0;
    const insPrice = Math.max(0, parseFloat(row.querySelector('.edit-it-ins-price')?.value || 0));
    const topup = Math.max(0, parseFloat(row.querySelector('.edit-it-topup')?.value || 0));
    const disc = Math.max(0, parseFloat(row.querySelector('.edit-it-disc')?.value || 0));
    const lineTotal = Math.max(0, qty * price - disc);

    const lineTotalEl = row.querySelector('.edit-it-linetotal');
    if (lineTotalEl) lineTotalEl.textContent = lineTotal.toLocaleString();

    subtotal += lineTotal;

    const shares = calcInvoiceItemShares({
      quantity: qty,
      unit_price: price,
      apply_insurance: applyIns ? 1 : 0,
      insurance_price: insPrice,
      patient_topup: 0,
      total: lineTotal
    }, isIns, copayPct, hasExplicit);

    totalInsShare += shares.insShare;
    totalPatShare += shares.patShare;
  });

  const grandTotal = Math.max(0, subtotal - discount + tax);
  // New invoices (discount_spread=1): the invoice discount is shared across lines, same as itemsPatientShare() on the server
  if (parseInt(_editInvCurrentData?.discount_spread || 0) && subtotal > 0 && grandTotal < subtotal) {
    totalPatShare = Math.min(Math.round(totalPatShare * grandTotal / subtotal), Math.round(grandTotal));
    totalInsShare = Math.round(grandTotal) - totalPatShare;
  }

  const subEl = document.getElementById('edit-inv-calc-subtotal');
  const insEl = document.getElementById('edit-inv-calc-insshare');
  const patEl = document.getElementById('edit-inv-calc-patshare');
  const totEl = document.getElementById('edit-inv-calc-grandtotal');

  if (subEl) subEl.textContent = subtotal.toLocaleString() + ' RWF';
  if (insEl) insEl.textContent = Math.round(totalInsShare).toLocaleString() + ' RWF';
  if (patEl) patEl.textContent = Math.round(totalPatShare).toLocaleString() + ' RWF';
  if (totEl) totEl.textContent = grandTotal.toLocaleString() + ' RWF';
}

async function invSaveEditedInvoice(invoiceId) {
const reason = (document.getElementById('edit-inv-reason')?.value || '').trim();
  if (!reason) {
    alert('Please enter a mandatory Reason for this price adjustment (required for audit trail).');
    document.getElementById('edit-inv-reason')?.focus();
    return;
  }

  const rows = document.querySelectorAll('.edit-inv-row');
  if (!rows.length) {
    alert('Invoice must contain at least one item.');
    return;
  }

  const items = [];
  rows.forEach(row => {
    const itemId = row.querySelector('.edit-it-id')?.value || null;
    const desc = (row.querySelector('.edit-it-desc')?.value || '').trim();
    const serviceId = row.querySelector('.edit-it-service-id')?.value || null;
    const cat = row.querySelector('.edit-it-cat')?.value || 'consultation';
    const qty = parseInt(row.querySelector('.edit-it-qty')?.value || 1);
    const unitPrice = parseFloat(row.querySelector('.edit-it-price')?.value || 0);
    const applyIns = parseInt(row.querySelector('.edit-it-apply-ins')?.value || 0);
    const insPrice = parseFloat(row.querySelector('.edit-it-ins-price')?.value || 0);
    const topup = parseFloat(row.querySelector('.edit-it-topup')?.value || 0);

    items.push({
      id: itemId ? parseInt(itemId) : null,
      service_id: serviceId ? parseInt(serviceId) : null,
      description: desc,
      category: cat,
      quantity: qty,
      unit_price: unitPrice,
      apply_insurance: applyIns,
      insurance_price: insPrice,
      patient_topup: topup,
      discount: 0
    });
  });

  const saveBtn = document.getElementById('edit-inv-save-btn');
  if (saveBtn) {
    saveBtn.disabled = true;
    saveBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating Prices &amp; Journal Entry...';
  }

  try {
    const r = await fetch(invGlobalBillAPI + '&action=edit_invoice_full', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'edit_invoice_full',
        invoice_id: parseInt(invoiceId),
        visit_id: _editInvCurrentData?.visit_id ? parseInt(_editInvCurrentData.visit_id) : null,
        patient_id: _editInvCurrentData?.patient_id ? parseInt(_editInvCurrentData.patient_id) : null,
        edit_reason: reason,
        items: items
      })
    });

    const j = await r.json();
    if (j.success) {
      alert('✓ Invoice pricing updated successfully! Related accounting journal entry has been synchronized.');
      document.getElementById('inv-edit-modal').style.display = 'none';

      // Reload current view
      if (typeof invLoad === 'function' && document.getElementById('inv-visit-view')?.style.display !== 'none') {
        if (typeof invShowVisit === 'function' && _editInvCurrentData?.visit_id) {
          invShowVisit(_editInvCurrentData.visit_id);
        } else {
          invLoad();
        }
      } else if (typeof partialLoad === 'function' && document.getElementById('partial-visit-view')?.style.display !== 'none') {
        if (typeof partialShowVisit === 'function' && _editInvCurrentData?.visit_id) {
          partialShowVisit(_editInvCurrentData.visit_id);
        } else {
          partialLoad();
        }
      } else if (typeof paidLoad === 'function') {
        paidLoad();
      }
    } else {
      alert('Error updating invoice: ' + (j.message || 'Unknown error'));
      if (saveBtn) {
        saveBtn.disabled = false;
        saveBtn.innerHTML = '<i class="fas fa-save"></i> Save Price Changes &amp; Update Journal Entry';
      }
    }
  } catch(e) {
    alert('Failed to save invoice: ' + e.message);
    if (saveBtn) {
      saveBtn.disabled = false;
      saveBtn.innerHTML = '<i class="fas fa-save"></i> Save Price Changes &amp; Update Journal Entry';
    }
  }
}

async function invOpenAuditLogModal(invoiceId) {
  let modal = document.getElementById('inv-audit-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'inv-audit-modal';
    modal.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.65);z-index:99999;overflow-y:auto;padding:24px 16px;display:flex;align-items:flex-start;justify-content:center;';
    document.body.appendChild(modal);
  }

  modal.innerHTML = `
    <div style="background:white;border-radius:12px;width:100%;max-width:860px;margin:auto;box-shadow:0 20px 50px rgba(0,0,0,0.3);overflow:hidden;">
      <div style="padding:30px;text-align:center;color:var(--gray-500);font-size:14px;"><i class="fas fa-spinner fa-spin" style="margin-right:8px;"></i> Loading audit trail...</div>
    </div>
  `;
  modal.style.display = 'flex';

  try {
    const r = await fetch(invGlobalBillAPI + '&action=invoice_logs&id=' + invoiceId);
    const j = await r.json();
    const logs = (j.success && j.data) ? j.data : [];

    let rowsHtml = '';
    if (!logs.length) {
      rowsHtml = `<tr><td colspan="4" style="padding:30px;text-align:center;color:var(--gray-400);font-size:13px;"><i class="fas fa-info-circle" style="margin-right:6px;"></i> No modifications recorded for this invoice. Original invoice as created.</td></tr>`;
    } else {
      rowsHtml = logs.map(lg => {
        const dateStr = lg.created_at ? lg.created_at.substring(0, 16) : '—';
        return `
          <tr style="border-bottom:1px solid var(--gray-100);">
            <td style="padding:10px 12px;font-size:12px;color:var(--gray-600);white-space:nowrap;">${dateStr}</td>
            <td style="padding:10px 12px;font-size:12px;font-weight:600;color:var(--gray-800);"><i class="fas fa-user-shield" style="color:#d97706;margin-right:4px;"></i>${iEsc(lg.editor_name || lg.user_name || 'Admin')}</td>
            <td style="padding:10px 12px;font-size:12px;color:#1e40af;font-weight:500;">${iEsc(lg.edit_summary || 'Invoice updated')}</td>
            <td style="padding:10px 12px;font-size:12px;color:#92400e;background:#fffbeb;border-radius:4px;"><em>${iEsc(lg.edit_reason || '—')}</em></td>
          </tr>
        `;
      }).join('');
    }

    modal.innerHTML = `
      <div style="background:white;border-radius:12px;width:100%;max-width:880px;margin:auto;box-shadow:0 20px 60px rgba(0,0,0,0.35);overflow:hidden;">
        <!-- Header -->
        <div style="background:#0f172a;color:white;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;">
          <div>
            <div style="font-size:16px;font-weight:700;display:flex;align-items:center;gap:8px;">
              <i class="fas fa-history" style="color:#38bdf8;"></i> Invoice Edit History &amp; Audit Trail
            </div>
            <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Complete chronological log of administrative edits, modifications, and reasons</div>
          </div>
          <button onclick="document.getElementById('inv-audit-modal').style.display='none'" style="background:none;border:none;color:#94a3b8;font-size:24px;cursor:pointer;line-height:1;" title="Close">&times;</button>
        </div>

        <!-- Body -->
        <div style="padding:20px;max-height:70vh;overflow-y:auto;">
          <table style="width:100%;border-collapse:collapse;font-size:12px;">
            <thead>
              <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
                <th style="padding:8px 12px;text-align:left;color:var(--gray-700);width:140px;">Timestamp</th>
                <th style="padding:8px 12px;text-align:left;color:var(--gray-700);width:150px;">Edited By</th>
                <th style="padding:8px 12px;text-align:left;color:var(--gray-700);">Change Summary</th>
                <th style="padding:8px 12px;text-align:left;color:var(--gray-700);width:220px;">Reason</th>
              </tr>
            </thead>
            <tbody>${rowsHtml}</tbody>
          </table>
        </div>

        <!-- Footer -->
        <div style="background:var(--gray-50);padding:12px 20px;border-top:1px solid var(--gray-200);text-align:right;">
          <button onclick="document.getElementById('inv-audit-modal').style.display='none'" style="padding:8px 16px;background:var(--gray-700);color:white;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">Close</button>
        </div>
      </div>
    `;
  } catch(e) {
    alert('Failed to load audit logs: ' + e.message);
    modal.style.display = 'none';
  }
}

// "Revert to Pending": administrators for any invoice with something to undo (paid, partly paid, or in Debt);
// receptionist / cashier only for a paid consultation invoice (all its lines are consultation) that is not in Debt
function invRevertBtn(inv, items) {
  const st = String(inv.status || '').toLowerCase();
  const has = st === 'paid' || st === 'partial' || parseFloat(inv.paid_amount || 0) > 0 || parseFloat(inv.debt_amount || 0) > 0
    || (inv.payment_records || []).some(r => ['completed', 'written_off', 'pending'].includes(r.status));
  const consultOnly = Array.isArray(items) && items.length > 0 && items.every(it => String(it.category || '').toLowerCase() === 'consultation');
  const deskOk = window.invCanRevertConsult && consultOnly && !(parseFloat(inv.debt_amount || 0) > 0) && (st === 'paid' || st === 'partial' || parseFloat(inv.paid_amount || 0) > 0);
  if (!(window.invGlobalIsAdmin || deskOk) || st === 'cancelled' || !has) return '';
  return `<button onclick="invOpenRevertModal('${inv.id}','${iEsc(inv.invoice_no)}')" style="padding:3px 9px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="Undo payment: back to Pending"><i class="fas fa-undo"></i> Revert to Pending</button>`;
}

// Open Revert to Pending Modal (administrators; receptionist / cashier for a paid consultation invoice: the server checks which)
async function invOpenRevertModal(invoiceId, invoiceNo) {
  if (!window.invGlobalIsAdmin && !window.invCanRevertConsult) {
    alert('Access Denied: Only Administrators can revert paid invoices.');
    return;
  }

  let modal = document.getElementById('inv-revert-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'inv-revert-modal';
    modal.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.55);display:flex;align-items:center;justify-content:center;z-index:99999;padding:20px;';
    document.body.appendChild(modal);
  }

  modal.style.display = 'flex';
  modal.innerHTML = `
    <div style="background:white;border-radius:12px;width:100%;max-width:560px;margin:auto;box-shadow:0 20px 60px rgba(0,0,0,0.35);overflow:hidden;">
      <div style="background:linear-gradient(135deg, #7f1d1d, #991b1b);color:white;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;">
        <div style="display:flex;align-items:center;gap:10px;">
          <i class="fas fa-undo" style="font-size:18px;color:#fca5a5;"></i>
          <span style="font-size:16px;font-weight:700;">Revert Invoice to Pending</span>
        </div>
        <button onclick="document.getElementById('inv-revert-modal').style.display='none'" style="background:none;border:none;color:#fca5a5;font-size:24px;cursor:pointer;line-height:1;" title="Close">&times;</button>
      </div>

      <div style="padding:16px 22px;background:#fef2f2;border-bottom:1px solid #fee2e2;">
        <div style="display:flex;align-items:flex-start;gap:12px;">
          <i class="fas fa-exclamation-triangle" style="font-size:22px;color:#dc2626;flex-shrink:0;margin-top:2px;"></i>
          <div style="font-size:13px;color:#991b1b;line-height:1.5;">
            <strong>Administrator Action:</strong> You are about to put the payment of <strong>${iEsc(invoiceNo || ('#' + invoiceId))}</strong> back to <strong>Pending (Issued)</strong>.
            <ul style="margin:6px 0 0 16px;padding:0;font-size:12px;color:#7f1d1d;">
              <li>Payments are marked <strong>reversed</strong> (kept for the audit trail) and reversed in the General Ledger.</li>
              <li>Bills in Debt leave Debt: their exams wait for payment again.</li>
              <li>The full patient share is due again.</li>
            </ul>
          </div>
        </div>
      </div>

      <div id="inv-revert-list" style="padding:14px 22px 0;font-size:13px;color:var(--gray-600);"><i class="fas fa-spinner fa-spin"></i> Loading the paid invoices of this visit...</div>

      <div style="padding:20px 22px;">
        <label style="display:block;font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:6px;">
          Reason / Description for Reversion <span style="color:#dc2626;">*</span>
        </label>
        <textarea id="inv-revert-reason" rows="3" placeholder="Enter reason for reverting (e.g., Mistaken entry, patient changed payment method, refund)..." style="width:100%;padding:10px 12px;border:1px solid var(--gray-300);border-radius:8px;font-size:13px;box-sizing:border-box;resize:vertical;font-family:inherit;"></textarea>
        <div style="font-size:11px;color:var(--gray-500);margin-top:4px;">This reason will be recorded on the Reversal Journal Entry and audit logs.</div>
      </div>

      <div style="background:var(--gray-50);padding:14px 22px;border-top:1px solid var(--gray-200);display:flex;justify-content:flex-end;gap:10px;">
        <button onclick="document.getElementById('inv-revert-modal').style.display='none'" style="padding:8px 16px;background:white;color:var(--gray-700);border:1px solid var(--gray-300);border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;">Cancel</button>
        <button id="inv-revert-confirm-btn" onclick="invSubmitRevert(${invoiceId})" style="padding:8px 18px;background:#dc2626;color:white;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;">
          <i class="fas fa-undo"></i> Confirm &amp; Revert to Pending
        </button>
      </div>
    </div>
  `;

  // Every paid invoice of the visit is ticked: they are normally paid together, so they go back together
  const list = document.getElementById('inv-revert-list');
  const btn = document.getElementById('inv-revert-confirm-btn');
  btn.disabled = true;
  try {
    const targetApi = window.globalBillAPI || (typeof billAPI !== 'undefined' ? billAPI : 'api.php?endpoint=patients/billing');
    const j = await (await fetch(targetApi + '&action=revert_preview&invoice_id=' + encodeURIComponent(invoiceId))).json();
    if (!j.success) throw new Error(j.message || 'Failed to load');
    const rows = j.data || [];
    list.innerHTML = rows.length ? `
      <div style="font-weight:600;color:var(--gray-700);margin-bottom:6px;">Paid and partly paid invoices of this visit to revert</div>
      <div style="border:1px solid var(--gray-200);border-radius:8px;max-height:210px;overflow-y:auto;">
        ${rows.map(r => `<label style="display:flex;gap:10px;align-items:center;padding:8px 12px;border-bottom:1px solid var(--gray-100);cursor:pointer;">
          <input type="checkbox" class="inv-revert-id" value="${parseInt(r.id)}" data-paid="${Math.round(parseFloat(r.paid) || 0)}" checked onchange="invRevertCount()">
          <span style="flex:1;min-width:0;"><strong>${iEsc(r.invoice_no)}</strong>${r.paid_at ? ` <span style="font-size:11px;color:var(--gray-500);">paid ${iEsc(String(r.paid_at).slice(0, 16))}</span>` : ''}
            <span style="display:block;font-size:11px;color:var(--gray-500);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${iEsc(r.items)}</span></span>
          <span style="font-weight:600;text-align:right;">${Math.round(parseFloat(r.paid) || 0).toLocaleString()} RWF${r.status === 'partial' ? ' <span style="font-size:10px;color:#1e40af;">PARTIAL</span>' : ''}${parseFloat(r.debt) > 0 ? `<span style="display:block;font-size:11px;font-weight:400;color:#7c3aed;">+ ${Math.round(parseFloat(r.debt)).toLocaleString()} RWF with Finance</span>` : ''}</span>
        </label>`).join('')}
      </div>
      <div id="inv-revert-count" style="font-size:12px;margin-top:6px;"></div>` : '';
    if (rows.length) invRevertCount(); else btn.disabled = false;   // nothing paid: the server answers "already pending"
  } catch (e) {
    list.innerHTML = '<span style="color:#dc2626;">Could not load the paid invoices: ' + iEsc(e.message) + '. Close and try again.</span>';
  }
}

function invRevertCount() {
  const on = [...document.querySelectorAll('.inv-revert-id:checked')];
  document.getElementById('inv-revert-count').textContent = on.length + ' invoice(s) selected, ' + on.reduce((s, c) => s + Number(c.dataset.paid), 0).toLocaleString() + ' RWF of payments to undo';
  document.getElementById('inv-revert-confirm-btn').disabled = !on.length;
}

async function invEditAmount(invoiceId, mode) {
  document.getElementById('inv-revert-modal').style.display = 'none';
  await invOpenEditModal(invoiceId);
  // Ins: unlock insurer price on every line (normally only editable on covered lines)
  if (mode === 'ins') document.querySelectorAll('.edit-it-ins-price').forEach(i => { i.disabled = false; i.focus(); });
  else document.querySelector('.edit-it-price')?.focus();
}

// Submit Revert
async function invSubmitRevert(invoiceId) {
  const reason = (document.getElementById('inv-revert-reason')?.value || '').trim();
  if (!reason) {
    alert('Please provide a reason / description for reverting this invoice.');
    document.getElementById('inv-revert-reason')?.focus();
    return;
  }

  const ids = [...document.querySelectorAll('.inv-revert-id:checked')].map(c => Number(c.value));
  const btn = document.getElementById('inv-revert-confirm-btn');
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Reverting...';
  }

  try {
    const targetApi = window.globalBillAPI || (typeof billAPI !== 'undefined' ? billAPI : 'api.php?endpoint=patients/billing');
    const r = await fetch(targetApi + '&action=revert_payment', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(ids.length ? { invoice_id: invoiceId, invoice_ids: ids, reason: reason } : { invoice_id: invoiceId, reason: reason })
    });
    const j = await r.json();

    if (!j.success && /already pending/i.test(j.message || '')) {
      // Nothing to revert: let the user change the amount directly (Cash = unit price, Insurance = insurer price)
      document.getElementById('inv-revert-modal').innerHTML = `
        <div style="background:white;border-radius:12px;width:100%;max-width:420px;margin:auto;padding:22px;text-align:center;">
          <div style="font-size:14px;color:var(--gray-700);margin-bottom:16px;">This invoice is already pending (no payment to revert).<br>Change the invoicing amount instead:</div>
          <div style="display:flex;gap:10px;justify-content:center;">
            <button onclick="invEditAmount(${invoiceId},'cash')" style="padding:9px 18px;background:#16a34a;color:white;border:none;border-radius:6px;font-weight:700;cursor:pointer;"><i class="fas fa-money-bill"></i> Cash</button>
            <button onclick="invEditAmount(${invoiceId},'ins')" style="padding:9px 18px;background:#2563eb;color:white;border:none;border-radius:6px;font-weight:700;cursor:pointer;"><i class="fas fa-shield-alt"></i> Ins</button>
            <button onclick="document.getElementById('inv-revert-modal').style.display='none'" style="padding:9px 18px;background:white;border:1px solid var(--gray-300);border-radius:6px;cursor:pointer;">Cancel</button>
          </div>
        </div>`;
      return;
    }
    if (!j.success) {
      alert('Error: ' + (j.message || 'Failed to revert invoice'));
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-undo"></i> Confirm &amp; Revert to Pending';
      }
      return;
    }

    alert('✓ ' + (j.message || 'Invoice reverted to pending successfully.'));
    const modal = document.getElementById('inv-revert-modal');
    if (modal) modal.style.display = 'none';

    // Go to Pending filtered by patient — the visit is usually outside Pending's default "today" date range
    location.href = 'invoicing.php?module=finance&sub=invoices&search=' + encodeURIComponent(j.data?.patient_no || '');
  } catch (err) {
    alert('Request failed: ' + err.message);
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="fas fa-undo"></i> Confirm &amp; Revert to Pending';
    }
  }
}

// Pay All Outstanding (Pending tab) and Pay Outstanding Balance (Partial / Deferred tabs) share this one copy.
// It works on invCurrentVisitData, which each tab fills before calling invPayAll().
let invPayScope=null; // invoice id when paying a single invoice, null = whole visit
function invPayInvs(){ return invPayScope ? invCurrentVisitData.invoices.filter(i=>String(i.id)===String(invPayScope)) : invCurrentVisitData.invoices; }
function invDueOf(inv){
  const paid=(inv.payment_records||[]).filter(r=>r.status==='completed'||r.status==='written_off').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
  const due=Math.max(0,calculatePatientShare(inv)-paid);
  return (inv.status==='paid'||due<=1.05)?0:due;
}
async function invPayAll(invId){
  invPayScope=invId||null;
  if(!invCurrentVisitData)return;
  const totalDue=invPayScope?invPayInvs().reduce((s,i)=>s+invDueOf(i),0):invCurrentVisitData.total;
  if(totalDue<=0)return;
  if(invCurrentVisitData.unassigned>0){ alert('This visit has several insurances: assign an insurance to each of the '+invCurrentVisitData.unassigned+' invoice(s) before paying.'); return; }
  const modal=document.createElement('div');modal.id='inv-pay-modal';modal.style.cssText='position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;';
  modal.innerHTML=`<div style="background:white;border-radius:12px;width:500px;max-width:95vw;max-height:90vh;overflow-y:auto;padding:24px;">
    <div style="display:flex;justify-content:space-between;margin-bottom:16px;"><h3 style="font-size:16px;font-weight:600;"><i class="fas fa-money-bill" style="color:#16a34a;"></i> Record Payment</h3><button onclick="document.getElementById('inv-pay-modal').remove()" style="border:none;background:none;font-size:22px;cursor:pointer;">&times;</button></div>
    <div style="background:var(--gray-50);border-radius:8px;padding:12px;margin-bottom:16px;font-size:13px;">
      <div><strong>Visit:</strong> ${iEsc(invCurrentVisitData.visit_no)} | <strong>Patient:</strong> ${iEsc(invCurrentVisitData.patient_name)}</div>
      <div style="margin-top:6px;font-size:15px;font-weight:700;color:#dc2626;">Total Due: ${totalDue.toLocaleString()} RWF</div>
      <div style="font-size:11px;color:var(--gray-500);margin-top:4px;">${invPayScope?'Invoice '+iEsc(invPayInvs()[0]?.invoice_no||''):invCurrentVisitData.invoices.length+' invoice(s)'}</div>
    </div>
    <div style="margin-bottom:12px;">
      <label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Amount to Pay <span style="color:#dc2626;">*</span></label>
      <div style="display:flex;gap:8px;align-items:center;">
        <input id="inv-pay-amount" type="number" min="1" step="1" value="${totalDue}" oninput="invUpdatePayBtn(${totalDue})" style="flex:1;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:14px;font-weight:600;">
        <button onclick="document.getElementById('inv-pay-amount').value=${totalDue};invUpdatePayBtn(${totalDue})" style="padding:9px 12px;background:var(--gray-100);border:1px solid var(--gray-200);border-radius:6px;font-size:11px;cursor:pointer;white-space:nowrap;">Full Amount</button>
      </div>
      <div id="inv-pay-amount-hint" style="font-size:11px;color:var(--gray-500);margin-top:4px;">Enter a partial amount to make a partial payment.</div>
    </div>
    <div style="margin-bottom:12px;"><label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px;">Payment Method <span style="color:#dc2626;">*</span></label>
      <select id="inv-pay-method" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;" required>
        <option value="">-- Select Payment Method --</option>
        <option value="cash">Cash</option>
        <option value="card">POS</option>
        <option value="mobile_money">Mobile Money</option>
      </select>
    </div>
    <div style="margin-bottom:4px;"></div>
    <button id="inv-pay-btn" onclick="invPayAllConfirm(${totalDue})" style="width:100%;padding:12px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px;"><i class="fas fa-check"></i> Confirm Payment — ${totalDue.toLocaleString()} RWF</button>
  </div>`;
  document.body.appendChild(modal);
}

// Cash, POS or Mobile Money only; the server puts the money in that method's account (Finance > Account Mapping).
async function invPayAllConfirm(totalDue){
  const payMethod=document.getElementById('inv-pay-method').value;
  const enteredAmount=parseFloat(document.getElementById('inv-pay-amount').value)||0;
  if(!payMethod) return alert('Please select a Payment Method (Cash, POS or Mobile Money).');
  if(enteredAmount<=0) return alert('Please enter a valid amount greater than 0.');
  const btn=document.getElementById('inv-pay-btn');
  btn.disabled=true;btn.innerHTML='<i class="fas fa-spinner fa-spin"></i> Processing...';
  let remaining=enteredAmount;
  let success=0,failed=0,lastErr='';
  const payInvs=invPayInvs(), stayVisit=invPayScope?invCurrentVisitData.visit_id:null;
  for(let i = 0; i < payInvs.length; i++){
    const inv = payInvs[i];
    if(remaining<=0) break;
    const isLast = (i === payInvs.length - 1);
    const patientShare=calculatePatientShare(inv);
    const payRecords=inv.payment_records||[];
    const alreadyPaid=payRecords.filter(r=>r.status==='completed'||r.status==='written_off').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
    let patientDue=Math.max(0,patientShare-alreadyPaid);
    if(inv.status === 'paid' || patientDue<=1.05) continue;
    let payThis=Math.min(patientDue,remaining);
    if(isLast && remaining > 0 && Math.abs(patientDue - remaining) <= 1.05){
      payThis = patientDue;
    }
    try{
      const r=await fetch(billAPI+'&action=record_payment_full',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoice_id:inv.id,patient_amount:payThis,insurance_amount:0,insurance_id:inv.insurance_id||0,payment_method:payMethod})});
      const j=await r.json();
      if(j.success){success++;remaining-=payThis;}else{failed++;lastErr=j.message||lastErr;}
    }catch(e){failed++;}
  }
  document.getElementById('inv-pay-modal').remove();
  invRefreshMarks();
  if(failed===0){
    alert('✓ Payment of '+(enteredAmount-remaining).toLocaleString()+' RWF recorded across '+success+' invoice(s).'
      +(remaining>0?'\n\nSURPLUS — refund to patient: '+remaining.toLocaleString()+' RWF':'')
      +(enteredAmount<totalDue?'\n\nStill to pay: '+(totalDue-enteredAmount).toLocaleString()+' RWF':''));
  } else {
    alert(success+' invoice(s) paid, '+failed+' failed.'+(lastErr?'\n\n'+lastErr:' Please check and retry.'));
  }
  await invLoad();
  if(stayVisit) invShowVisit(stayVisit); // single-invoice payment: back to the visit (list if it is now fully paid)
}
</script>

<?php if ($subModule == 'invoices'): ?>
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <!-- List Section -->
  <div id="inv-list-section">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-file-invoice-dollar" style="color:#d97706;"></i> Patients and their invoices</h3>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <span style="font-size:12px;font-weight:600;color:var(--gray-600);">Visit date:</span>
        <?php invMonthSelect('inv'); ?>
        <input type="date" id="inv-date-from" onchange="invCurrentPage=1;invLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <span style="font-size:12px;color:var(--gray-400);">to</span>
        <input type="date" id="inv-date-to" onchange="invCurrentPage=1;invLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <label style="font-size:12px;display:flex;align-items:center;gap:4px;cursor:pointer;" title="Only visits with a medication or lab test at 0 RWF"><input type="checkbox" id="inv-zero-only" onchange="invCurrentPage=1;invRenderTable(invAllVisits)"> No price (0 RWF)</label>
        <input type="text" id="inv-search" placeholder="Search name, phone, visit no (all dates)..." oninput="invSearchDebounce()" style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;width:200px;">
        <button onclick="invLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
      </div>
    </div>
    <div id="inv-legend" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;"></div>
    <div id="inv-totals" style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;"></div>
    <div style="border:1px solid var(--gray-200);border-radius:8px;overflow-x:auto;-webkit-overflow-scrolling:touch;">
      <table style="width:100%;min-width:1400px;border-collapse:collapse;font-size:13px;">
        <thead><tr style="background:var(--gray-50);">
          <th style="padding:10px 12px;text-align:left;">#</th>
          <th style="padding:10px 12px;text-align:left;">Date</th>
          <th style="padding:10px 12px;text-align:left;">Patient</th>
          <th style="padding:10px 12px;text-align:left;">Phone Number</th>
          <th style="padding:10px 12px;text-align:left;">Visit No</th>
          <th style="padding:10px 12px;text-align:left;">Age</th>
          <th style="padding:10px 12px;text-align:left;">Insurance</th>
          <th style="padding:10px 12px;text-align:center;">Status / Invoices</th>
          <th style="padding:10px 12px;text-align:right;">Left to pay</th>
          <th style="padding:10px 12px;text-align:left;">Created By</th>
          <th style="padding:10px 12px;text-align:center;">Action</th>
        </tr></thead>
        <tbody id="inv-tbody"><tr><td colspan="11" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
      </table>
    </div>
    <div id="inv-pagination" style="display:flex;justify-content:space-between;align-items:center;padding:12px 0;"></div>
  </div>

  <!-- Visit Invoice Detail (full page, hidden until click) -->
  <div id="inv-visit-view" style="display:none;">
    <div style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
      <button onclick="invBackToList()" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-arrow-left"></i> Back to List</button>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <button id="inv-rate-btn" onclick="invRateOpen()" title="Change the % the insurance pays for everything of this visit" style="padding:10px 18px;background:#4338ca;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;align-items:center;gap:6px;"><i class="fas fa-percent"></i> Change rate</button>
        <button id="inv-print-proforma-btn" onclick="invPrintProformaGrouped()" style="padding:10px 18px;background:#0284c7;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;"><i class="fas fa-print"></i> Print Proforma Invoice</button>
        <button id="inv-debt-btn" onclick="invDebtOpen()" title="The patient pays later: the lab and other services go ahead now" style="padding:10px 18px;background:#a21caf;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;"><i class="fas fa-hand-holding-usd"></i> Add to Debt</button>
        <button id="inv-pay-all-btn" onclick="invPayAll()" style="padding:10px 20px;background:#16a34a;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;"><i class="fas fa-money-bill"></i> Pay All Outstanding</button>
      </div>
    </div>
    <!-- Visit Header -->
    <div style="background:linear-gradient(135deg,var(--primary-color),var(--secondary-color));border-radius:10px;padding:18px 24px;color:white;margin-bottom:20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
      <div style="width:46px;height:46px;background:rgba(255,255,255,0.2);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;" id="inv-v-avatar">?</div>
      <div style="flex:1;min-width:180px;">
        <div style="font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span id="inv-v-name">—</span>
          <span id="inv-v-badge" style="display:none;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;background:rgba(255,255,255,0.25);color:white;"></span>
        </div>
        <div style="font-size:12px;opacity:0.9;margin-top:4px;" id="inv-v-info">—</div>
      </div>
      <div style="display:flex;gap:20px;flex-wrap:wrap;text-align:right;">
        <div>
          <div style="font-size:11px;opacity:0.8;">Grand Total</div>
          <div style="font-size:18px;font-weight:700;" id="inv-v-grand-total">—</div>
        </div>
        <div id="inv-v-ins-block" style="display:none;">
          <div style="font-size:11px;opacity:0.8;" id="inv-v-ins-label">Insurance Covers</div>
          <div style="font-size:18px;font-weight:700;color:#a7f3d0;" id="inv-v-ins-total">—</div>
        </div>
        <div id="inv-v-copay-block" style="display:none;">
          <div style="font-size:11px;opacity:0.8;" id="inv-v-copay-label">Patient Share</div>
          <div style="font-size:18px;font-weight:700;color:#bfdbfe;" id="inv-v-copay-total">—</div>
        </div>
        <div>
          <div style="font-size:11px;opacity:0.8;">Total Outstanding</div>
          <div style="font-size:22px;font-weight:700;color:#fecaca;" id="inv-v-total">0 RWF</div>
        </div>
      </div>
    </div>
    <!-- Invoices with items inline -->
    <div id="inv-visit-invoices"></div>
  </div>
</div>

<script>
const billAPI='<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing';
invIsAdmin=<?php echo $isAdmin ? 'true' : 'false'; ?>;

let invAllVisits=[];
let invCancelled=[];
let invCurrentPage=1;
const invPageSize=20;
let invSearchTimer;
let invStatusFilter='';

// Init dates to today or URL search
(function(){
  const urlParams = new URLSearchParams(window.location.search);
  const qSearch = urlParams.get('search') || urlParams.get('q');
  if (qSearch) {
    const searchInp = document.getElementById('inv-search');
    if (searchInp) searchInp.value = qSearch;
    document.getElementById('inv-date-from').value = '';
    document.getElementById('inv-date-to').value = '';
  } else {
    invToday('inv-date-from','inv-date-to');
  }
})();

function invSearchDebounce(){clearTimeout(invSearchTimer);invSearchTimer=setTimeout(()=>{invCurrentPage=1;invLoad();},300);}

async function invLoad(){
  const tbody=document.getElementById('inv-tbody');
  tbody.innerHTML='<tr><td colspan="10" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading visits...</td></tr>';
  const from=document.getElementById('inv-date-from').value;
  const to=document.getElementById('inv-date-to').value;
  const q=(document.getElementById('inv-search').value||'').trim();
  const base='<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&action=visits_billing&view=overview'+invCareQS();
  let url=base;
  if(from && !q) url+='&date_from='+encodeURIComponent(from); // a search looks through every date
  if(to && !q)   url+='&date_to='+encodeURIComponent(to);
  if(q)    url+='&search='+encodeURIComponent(q);
  try{
    const r=await fetch(url);
    const j=await r.json();
    if(q!==(document.getElementById('inv-search').value||'').trim()) return; // typed on meanwhile: a newer load follows
    invAllVisits=j.data||[];
    // Visits cancelled less than 12 hours ago: listed on top, can still be reopened
    invCancelled=[];
    try{ const c=await (await fetch(billAPI+'&action=cancelled_visits'+invCareQS()+(q?'&search='+encodeURIComponent(q):''))).json(); if(c.success) invCancelled=c.data||[]; }catch(e){}
    invRenderTable(invAllVisits);
  }catch(e){
    tbody.innerHTML='<tr><td colspan="10" style="padding:30px;text-align:center;color:#dc2626;">Error loading visits</td></tr>';
  }
  document.getElementById('inv-visit-view').style.display='none';
  document.getElementById('inv-list-section').style.display='block';
}

function invGoPage(p){invCurrentPage=p;invRenderTable(invAllVisits);}
// Coloured legend with counts; a click shows only that status
function invLegend(list){
  const el=document.getElementById('inv-legend'); if(!el) return;
  const n={}; list.forEach(v=>{ const k=invStatus(v).k; n[k]=(n[k]||0)+1; });
  const chip=(k,label,c,cnt)=>{ const on=invStatusFilter===k;
    return `<button onclick="invSetStatusFilter('${k}')" style="display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:16px;font-size:12px;font-weight:600;cursor:pointer;border:2px solid ${c};background:${on?c:'#fff'};color:${on?'#fff':c};">${label} <span style="min-width:18px;padding:0 6px;border-radius:9px;background:${on?'rgba(255,255,255,.3)':c};color:#fff;font-size:11px;">${cnt}</span></button>`; };
  el.innerHTML=chip('','All','#334155',list.length)+Object.values(INV_STATUS).map(s=>chip(s.k,s.label,s.c,n[s.k]||0)).join('');
}
function invSetStatusFilter(k){ invStatusFilter=k; invCurrentPage=1; invRenderTable(invAllVisits); }
// Something to collect here (pending, part-paid, nothing billed yet): the payment view on this page.
// Paid visits open in the Paid view; a visit whose whole rest is in Debt opens in the Debt view.
function invOpenRow(id){
  const v=invAllVisits.find(x=>String(x.visit_id)===String(id)); if(!v) return;
  const k=invStatus(v).k;
  const collectHere=parseFloat(v.pending_balance||0)>0||parseInt(v.covered||0)>0||parseInt(v.zero_items||0)>0;
  if(k==='pending'||k==='none'||(k==='partial'&&(collectHere||!parseInt(v.deferred||0)))) return invShowVisit(id);
  const sub=k==='paid'?'paid':'deferred';
  location.href='invoicing.php?module=finance&sub='+sub+'&care='+invCare+'&q='+encodeURIComponent(v.visit_no||'')+'&open='+encodeURIComponent(id);
}

function invRenderTable(list){
  const tbody=document.getElementById('inv-tbody');
  const pgEl=document.getElementById('inv-pagination');
  // Keep visits with at least one invoice not yet paid at all (e.g. reverted); paid-on invoices live in Partial/Deferred
  const zeroOnly=document.getElementById('inv-zero-only')?.checked;
  // Default: only visits with money to collect (or insurance-covered invoices to confirm). Lines / invoices at 0 RWF have nothing to pay:
  // they would keep a paid visit in Pending, so they are listed only under the "No price (0 RWF)" filter, where their price can be set.
  // A procedure / lab / medication line without a price (nurse or doctor orders) also shows by default, so its price gets set.
  const filtered=list.filter(v=>zeroOnly?(parseInt(v.zero_items||0)>0||parseInt(v.zero_billed||0)>0):(!invStatusFilter||invStatus(v).k===invStatusFilter));
  invLegend(list);
  invCard('inv-totals',[['Left to pay',filtered.reduce((a,v)=>a+parseFloat(v.total_balance||0),0),'#dc2626'],['In Debt',filtered.reduce((a,v)=>a+parseFloat(v.debt_amount||0),0),'#a21caf'],['Paid',filtered.reduce((a,v)=>a+parseFloat(v.paid_sum||0),0),'#16a34a'],['Insurance covers',filtered.reduce((a,v)=>a+parseFloat(v.covered_amount||0),0),'#1e40af']]);
  const cancelledRows=(!zeroOnly&&invCurrentPage<=1)?invCancelledRows():'';
  if(!filtered.length){tbody.innerHTML=cancelledRows+'<tr><td colspan="11" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:20px;display:block;margin-bottom:8px;color:var(--success-color);"></i>No patients found.</td></tr>';pgEl.innerHTML='';return;}
  const totalPages=Math.ceil(filtered.length/invPageSize);
  if(invCurrentPage>totalPages)invCurrentPage=totalPages;
  if(invCurrentPage<1)invCurrentPage=1;
  const start=(invCurrentPage-1)*invPageSize;
  const page=filtered.slice(start,start+invPageSize);

  tbody.innerHTML=cancelledRows+page.map((v,i)=>{
    const name=iEsc((v.first_name||'')+' '+(v.last_name||''));
    const date=iEsc((v.visit_date||'').substring(0,10));
    const balance=parseFloat(v.total_balance||0);
    const paid=parseFloat(v.paid_sum||0);
    const st=invStatus(v);
    const time=String(v.visit_time||'').substring(0,5);
    const payType=(v.visit_payment_type||'self_pay').toLowerCase();
    const isIns=payType==='insurance'||payType==='mixed';
    const copayVal=(v.copayment_percentage !== undefined && v.copayment_percentage !== null) ? parseFloat(v.copayment_percentage) : null;
    let insurance = 'Self-pay';
    if (isIns) {
      const comp = v.company_name || 'Insurance';
      insurance = copayVal !== null ? `${comp} (${copayVal}% Copay)` : comp;
    }
    const age=calcAge(v.date_of_birth);
    return `<tr style="border-bottom:1px solid var(--gray-100);cursor:pointer;background:${st.bg};box-shadow:inset 4px 0 0 ${st.c};" onclick="invOpenRow('${v.visit_id}')" onmouseover="this.style.filter='brightness(.97)'" onmouseout="this.style.filter=''">
      <td style="padding:10px 12px;color:var(--gray-500);font-size:12px;">${start+i+1}</td>
      <td style="padding:10px 12px;font-size:12px;white-space:nowrap;">${date}${time?`<div style="font-size:11px;color:var(--gray-500);"><i class="far fa-clock"></i> ${iEsc(time)}</div>`:''}</td>
      <td style="padding:10px 12px;font-weight:600;">${name}</td>
      <td style="padding:10px 12px;font-family:monospace;font-size:12px;color:var(--gray-700);white-space:nowrap;">${invPhone(v.patient_phone)}</td>
      <td style="padding:10px 12px;font-family:monospace;font-size:12px;color:var(--primary-color);font-weight:600;">${iEsc(v.visit_no||'')}</td>
      <td style="padding:10px 12px;font-size:12px;">${iEsc(age)}</td>
      <td style="padding:10px 12px;font-size:12px;">${isIns ? `<span style="padding:3px 8px;border-radius:12px;font-size:11px;font-weight:600;background:#dbeafe;color:#1e40af;"><i class="fas fa-shield-alt" style="margin-right:3px;"></i>${iEsc(insurance)}</span>` : `<span style="padding:3px 8px;border-radius:12px;font-size:11px;background:#f3f4f6;color:#4b5563;">Self-pay</span>`}</td>
      <td style="padding:10px 12px;text-align:center;">${invStatusBadge(st)} <span title="Invoices" style="background:var(--primary-light);color:var(--primary-color);padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;">${v.invoice_count||0}</span>${parseInt(v.zero_items||0)>0?` <span title="Procedures / lab tests / medication at 0 RWF: no price yet, open the visit and click Set price" style="background:#fef3c7;color:#b45309;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;">${v.zero_items} at 0 RWF</span>`:''}</td>
      <td style="padding:10px 12px;text-align:right;">
        <div style="font-weight:700;color:${balance>0?'#dc2626':'#16a34a'};">${balance.toLocaleString()} RWF</div>
        ${parseFloat(v.debt_amount||0)>0?`<div style="font-size:11px;color:#a21caf;font-weight:600;margin-top:2px;"><i class="fas fa-hand-holding-usd"></i> Debt: ${parseFloat(v.debt_amount).toLocaleString()} RWF</div>`:''}
        ${paid>0?`<div style="font-size:11px;color:#16a34a;margin-top:2px;"><i class="fas fa-check-circle"></i> Paid: ${paid.toLocaleString()} RWF</div>`:''}
      </td>
      <td style="padding:10px 12px;font-size:12px;color:var(--gray-700);">${iEsc(v.created_by_name||'—')}</td>
      <td style="padding:10px 12px;text-align:center;white-space:nowrap;">
        <button onclick="event.stopPropagation();invPrintProformaForVisit('${v.visit_id}')" style="padding:5px 10px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;margin-right:4px;" title="Print Proforma Invoice"><i class="fas fa-print"></i> Proforma</button>
        ${st.k==='pending'||st.k==='partial'?`<button onclick="event.stopPropagation();invRecalc(${v.visit_id},${v.patient_id})" style="padding:5px 10px;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;margin-right:4px;" title="Re-price this visit's unpaid invoices with the patient's current insurance"><i class="fas fa-sync-alt"></i> Recalculate</button>`:''}
        <button onclick="event.stopPropagation();invOpenRow('${v.visit_id}')" style="padding:5px 12px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:11px;cursor:pointer;font-weight:500;margin-right:4px;"><i class="fas fa-eye"></i> View</button>
        ${st.k==='pending'||st.k==='none'?`<button onclick="event.stopPropagation();invCancelVisit(${v.visit_id},'${iEsc(v.visit_no||'')}')" style="padding:5px 10px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;" title="Cancel this visit (can be reopened for 12 hours)"><i class="fas fa-ban"></i> Cancel</button>`:''}
      </td>
    </tr>`;
  }).join('');

  if(totalPages<=1){pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">${filtered.length} visit${filtered.length!==1?'s':''}</span><div></div>`;return;}
  let btns=`<button onclick="invGoPage(${invCurrentPage-1})" ${invCurrentPage===1?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:${invCurrentPage===1?'var(--gray-100)':'white'};border-radius:6px;cursor:${invCurrentPage===1?'not-allowed':'pointer'};font-size:12px;"><i class="fas fa-chevron-left"></i></button>`;
  let sp=Math.max(1,invCurrentPage-3),ep=Math.min(totalPages,sp+6);if(ep-sp<6)sp=Math.max(1,ep-6);
  for(let p=sp;p<=ep;p++){const a=p===invCurrentPage;btns+=`<button onclick="invGoPage(${p})" style="padding:6px 10px;border:1px solid ${a?'var(--primary-color)':'var(--gray-200)'};background:${a?'var(--primary-color)':'white'};color:${a?'white':'var(--gray-700)'};border-radius:6px;cursor:pointer;font-size:12px;font-weight:${a?'600':'400'};">${p}</button>`;}
  btns+=`<button onclick="invGoPage(${invCurrentPage+1})" ${invCurrentPage===totalPages?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:${invCurrentPage===totalPages?'var(--gray-100)':'white'};border-radius:6px;cursor:${invCurrentPage===totalPages?'not-allowed':'pointer'};font-size:12px;"><i class="fas fa-chevron-right"></i></button>`;
  pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">Page ${invCurrentPage} of ${totalPages} (${filtered.length} visits)</span><div style="display:flex;gap:4px;">${btns}</div>`;
}

// Patient's phone number in the list (click to call on a phone); '—' when none was registered
function invPhone(p){
  p=String(p||'').trim();
  return p?`<a href="tel:${iEsc(p.replace(/[^0-9+]/g,''))}" onclick="event.stopPropagation()" style="color:inherit;text-decoration:none;"><i class="fas fa-phone" style="font-size:10px;color:var(--gray-400);margin-right:4px;"></i>${iEsc(p)}</a>`:'<span style="color:var(--gray-400);">—</span>';
}
// Cancelled visits (less than 12 hours ago): grey rows on top of the list, with the time left to reopen
function invCancelledRows(){
  return invCancelled.map(v=>{
    const s=Math.max(0,parseInt(v.seconds_left||0)), h=Math.floor(s/3600), m=Math.floor((s%3600)/60);
    const left=h>0?`${h}h ${m}m`:`${m}m`;
    return `<tr style="border-bottom:1px solid var(--gray-100);background:#f9fafb;color:var(--gray-500);">
      <td style="padding:10px 12px;"><i class="fas fa-ban" style="color:#b91c1c;"></i></td>
      <td style="padding:10px 12px;font-size:12px;">${iEsc((v.visit_date||'').substring(0,10))}</td>
      <td style="padding:10px 12px;font-weight:600;text-decoration:line-through;">${iEsc((v.first_name||'')+' '+(v.last_name||''))}</td>
      <td style="padding:10px 12px;font-family:monospace;font-size:12px;white-space:nowrap;">${invPhone(v.patient_phone)}</td>
      <td style="padding:10px 12px;font-family:monospace;font-size:12px;">${iEsc(v.visit_no||'')}</td>
      <td style="padding:10px 12px;font-size:12px;">${iEsc(calcAge(v.date_of_birth))}</td>
      <td colspan="2" style="padding:10px 12px;font-size:12px;"><span style="padding:3px 8px;border-radius:12px;font-size:11px;font-weight:700;background:#fee2e2;color:#b91c1c;">CANCELLED</span>
        <div style="font-size:11px;margin-top:4px;" title="${iEsc(v.reason||'')}">${iEsc(v.reason||'')}</div></td>
      <td style="padding:10px 12px;text-align:right;text-decoration:line-through;">${parseFloat(v.total_amount||0).toLocaleString()} RWF</td>
      <td style="padding:10px 12px;font-size:12px;">${iEsc(v.cancelled_by_name||'—')}<div style="font-size:11px;">${iEsc(String(v.cancelled_at||'').substring(11,16))}</div></td>
      <td style="padding:10px 12px;text-align:center;white-space:nowrap;">
        <button onclick="invReopenVisit(${v.visit_id},'${iEsc(v.visit_no||'')}')" style="padding:5px 12px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:11px;cursor:pointer;font-weight:600;"><i class="fas fa-undo"></i> Reopen</button>
        <div style="font-size:11px;margin-top:4px;color:#b45309;"><i class="far fa-clock"></i> ${left} left to reopen</div>
      </td>
    </tr>`;
  }).join('');
}
// Cancel / reopen box drawn in the page (browser pop-ups can be switched off, this cannot)
function invVcBox(o){
  document.getElementById('inv-vc-box')?.remove();
  const d=document.createElement('div');
  d.id='inv-vc-box';
  d.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:10000;display:flex;align-items:flex-start;justify-content:center;padding:60px 16px;';
  d.innerHTML=`<div style="background:white;border-radius:12px;width:100%;max-width:460px;box-shadow:0 20px 50px rgba(0,0,0,.25);overflow:hidden;">
    <div style="background:${o.color};color:white;padding:14px 18px;font-weight:700;font-size:15px;"><i class="fas ${o.icon}"></i> ${iEsc(o.title)}</div>
    <div style="padding:16px 18px;font-size:13px;color:var(--gray-700);">
      <div style="margin-bottom:10px;">${o.text}</div>
      ${o.reason?'<label style="font-weight:600;font-size:12px;">Reason for cancelling *</label><textarea id="inv-vc-reason" rows="3" style="width:100%;margin-top:4px;padding:8px 10px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;"></textarea>':''}
      <div id="inv-vc-msg" style="display:none;margin-top:10px;padding:8px 10px;border-radius:8px;font-size:12px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;"></div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" id="inv-vc-close" style="padding:8px 16px;background:var(--gray-100);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;">Close</button>
        <button type="button" id="inv-vc-ok" style="padding:8px 16px;background:${o.color};color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;">${iEsc(o.ok)}</button>
      </div>
    </div></div>`;
  document.body.appendChild(d);
  const msg=t=>{const m=document.getElementById('inv-vc-msg'); m.textContent=t; m.style.display='block';};
  document.getElementById('inv-vc-close').onclick=()=>d.remove();
  document.getElementById('inv-vc-ok').onclick=async()=>{
    const reason=o.reason?document.getElementById('inv-vc-reason').value.trim():'';
    if(o.reason&&!reason){ msg('Please give the reason for cancelling.'); return; }
    const btn=document.getElementById('inv-vc-ok'); btn.disabled=true;
    try{
      const j=await (await fetch(billAPI+'&action='+o.action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:o.visitId,reason})})).json();
      if(!j.success) throw new Error(j.message||'Something went wrong');
      d.remove(); invLoad();
    }catch(e){ msg(e.message); btn.disabled=false; }
  };
  if(o.reason) setTimeout(()=>document.getElementById('inv-vc-reason')?.focus(),50);
}
function invCancelVisit(visitId, visitNo){
  invVcBox({visitId, action:'cancel_visit', reason:true, color:'#b91c1c', icon:'fa-ban', ok:'Cancel visit', title:'Cancel visit '+visitNo,
    text:'All unpaid invoices of this visit will be cancelled. You can reopen it within <b>12 hours</b>; after that the cancellation is final.'});
}
function invReopenVisit(visitId, visitNo){
  invVcBox({visitId, action:'reopen_visit', reason:false, color:'#16a34a', icon:'fa-undo', ok:'Reopen visit', title:'Reopen visit '+visitNo,
    text:'The visit and its invoices come back to Pending exactly as they were.'});
}

function invBackToList(){
  document.getElementById('inv-visit-view').style.display='none';
  document.getElementById('inv-list-section').style.display='block';
}

let invCurrentVisitData=null;
// Visit with several insurers: every insured invoice must be assigned one before "Pay All Outstanding" works
async function invInsAssignPanel(visitId, invoices, container){
  return; // one insurance per visit: no per-invoice insurance choice
  const old=document.getElementById('inv-assign-panel'); if(old) old.remove();
  let insurers=[];
  try{ insurers=(await (await fetch(billAPI+'&action=visit_insurers&visit_id='+visitId)).json()).data||[]; }catch(e){}
  if(!insurers.length) return;
  const todo=invoices.filter(i=>(i.payment_type==='insurance'||i.payment_type==='mixed')&&parseFloat(i.total||0)>0&&parseInt(i.ins_assigned||0)!==1&&parseFloat(i.paid_amount||0)===0);
  invCurrentVisitData.unassigned=todo.length;
  const btn=document.getElementById('inv-pay-all-btn');
  if(btn&&todo.length){ btn.style.opacity='.5'; btn.title='Assign an insurance to every invoice first'; }
  const opts=insurers.map(r=>'<option value="'+r.pi_id+'">'+iEsc(r.company_name)+(r.package_name?' — '+iEsc(r.package_name):'')+'</option>').join('');
  const rows=invoices.filter(i=>(i.payment_type==='insurance'||i.payment_type==='mixed'||parseInt(i.ins_assigned||0)===1)&&parseFloat(i.total||0)>0).map(i=>{
    const done=parseInt(i.ins_assigned||0)===1, locked=parseFloat(i.paid_amount||0)>0;
    return '<div style="display:flex;align-items:center;gap:10px;padding:6px 0;font-size:13px;"><span style="min-width:150px;font-weight:600;">'+iEsc(i.invoice_no||('#'+i.id))+'</span>'
      +'<span style="min-width:90px;">'+Math.round(parseFloat(i.total)).toLocaleString()+' RWF</span>'
      +'<select id="inv-asg-'+i.id+'" '+(locked?'disabled ':'')+'style="flex:1;padding:6px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;"><option value="">— Select insurance —</option>'+opts+'<option value="0">Self pay (no insurance)</option></select>'
      +'<button '+(locked?'disabled ':'')+'onclick="invAssignIns('+i.id+','+visitId+')" style="padding:6px 12px;background:#1d4ed8;color:#fff;border:none;border-radius:6px;font-size:12px;cursor:pointer;">Assign</button>'
      +(done?'<i class="fas fa-check-circle" style="color:#16a34a;" title="Assigned"></i>':'<i class="fas fa-exclamation-circle" style="color:#d97706;" title="Not assigned"></i>')+'</div>';
  }).join('');
  container.insertAdjacentHTML('beforebegin','<div id="inv-assign-panel" style="margin-bottom:14px;padding:12px 16px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;"><div style="font-weight:700;color:#1e40af;font-size:13px;margin-bottom:6px;"><i class="fas fa-shield-alt"></i> This visit has several insurances — choose which one covers each invoice'+(todo.length?' <span style="color:#b45309;">('+todo.length+' not assigned yet; Pay All is locked)</span>':'')+'</div>'+rows+'</div>');
  // preselect what is already assigned
  invoices.forEach(i=>{ const s=document.getElementById('inv-asg-'+i.id); if(s&&parseInt(i.ins_assigned||0)===1) s.value=i.payment_type==='self_pay'?'0':String(i.insurance_id); });
}
async function invAssignIns(invoiceId, visitId){
  const piId=document.getElementById('inv-asg-'+invoiceId).value;
  if(!piId){ alert('Select an insurance first'); return; }
  try{
    const j=await (await fetch(billAPI+'&action=assign_invoice_insurance',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoice_id:invoiceId,pi_id:parseInt(piId)})})).json();
    if(!j.success){ alert('Error: '+(j.message||'Failed')); return; }
    await invLoad(); invShowVisit(visitId);
  }catch(e){ alert('Failed: '+e.message); }
}
// Self-pay visit with unpaid invoices: if the patient has an active insurer, show a hint + "Apply insurance" button
async function invOfferInsurance(visitRow, invoices, badgeEl){
  try{
    const j=await (await fetch(billAPI+'&action=patient_insurers&patient_id='+visitRow.patient_id)).json();
    const insurers=(j.data||[]);
    if(!insurers.length) return;
    const old=document.getElementById('inv-ins-hint'); if(old) old.remove();
    badgeEl.insertAdjacentHTML('afterend','<span id="inv-ins-hint" style="display:inline-flex;align-items:center;gap:8px;margin-left:8px;padding:4px 10px;background:#fef3c7;color:#92400e;border:1px solid #f59e0b;border-radius:6px;font-size:12px;font-weight:600;"><i class="fas fa-exclamation-triangle"></i> Patient has active insurance ('+insurers.map(i=>iEsc(i.company_name)).join(', ')+') but this visit is self-pay <button type="button" style="background:#16a34a;color:#fff;border:none;border-radius:6px;padding:4px 10px;cursor:pointer;" id="inv-ins-apply">Apply insurance</button></span>');
    document.getElementById('inv-ins-apply').onclick=()=>invApplyInsurance(visitRow, invoices, insurers);
  }catch(e){}
}
async function invApplyInsurance(visitRow, invoices, insurers){
  let pick=insurers[0];
  if(insurers.length>1){
    const n=prompt('Choose insurer:\n'+insurers.map((i,k)=>(k+1)+'. '+i.company_name).join('\n'),'1');
    pick=insurers[(parseInt(n)||0)-1];
    if(!pick) return;
  }
  const lines=invoices.map(i=>'  - '+(i.invoice_no||('#'+i.id))+'  '+Math.round(parseFloat(i.total||0)).toLocaleString()+' RWF').join('\n');
  if(!confirm('Apply insurance for visit '+(visitRow.visit_no||'')+'?\n\nWill change:\n- Visit payment: self-pay -> '+pick.company_name+(pick.copayment_percentage!=null?' (patient co-pay '+pick.copayment_percentage+'%)':'')+'\n- Unpaid invoices re-priced with insurer prices:\n'+lines+'\n\nPaid invoices are not changed.')) return;
  try{
    const r=await fetch(billAPI+'&action=recalculate_visit',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:visitRow.visit_id,patient_id:visitRow.patient_id,apply_company_id:pick.company_id})});
    const j=await r.json();
    alert(j.success?('Done. '+j.message):('Error: '+(j.message||'Failed')));
    if(j.success){ await invLoad(); invShowVisit(visitRow.visit_id); }
  }catch(e){ alert('Failed: '+e.message); }
}

async function invShowVisit(visitId){
  // Find visit row from the already-loaded list for header info
  const visitRow=invAllVisits.find(v=>String(v.visit_id)===String(visitId));
  if(!visitRow) return;

  document.getElementById('inv-list-section').style.display='none';
  document.getElementById('inv-visit-view').style.display='block';

  const patientName=(visitRow.first_name||'')+' '+(visitRow.last_name||'');
  document.getElementById('inv-v-avatar').textContent=(patientName||'?').charAt(0).toUpperCase();
  document.getElementById('inv-v-name').textContent=patientName;
  document.getElementById('inv-v-info').textContent='Patient: '+(visitRow.patient_no||'')+'  |  Visit: '+(visitRow.visit_no||'')+'  |  Date: '+((visitRow.visit_date||'').substring(0,10));
  document.getElementById('inv-v-total').textContent=parseFloat(visitRow.total_balance||0).toLocaleString()+' RWF';
  document.getElementById('inv-pay-all-btn').style.display=parseFloat(visitRow.total_balance||0)>0?'inline-flex':'none';
  document.getElementById('inv-debt-btn').style.display='none'; // shown once the bills are loaded
  invRateBtnShow('inv-rate-btn',0,[]);

  // Fetch all invoices for this visit from the API
  const container=document.getElementById('inv-visit-invoices');
  container.innerHTML='<div style="text-align:center;padding:20px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading invoices...</div>';

  let invoices=[];
  try{
    const r=await fetch(billAPI+'&visit_id='+visitId+'&status=all');
    const j=await r.json();
    invoices=j.data||[];
  }catch(e){
    container.innerHTML='<div style="text-align:center;padding:20px;color:#dc2626;">Error loading invoices</div>';
    return;
  }

  // Load items for all invoices first (needed for accurate patient share calculation)
  for(const inv of invoices){
    try{
      const r=await fetch(billAPI+'&id='+inv.id);
      const j=await r.json();
      if(j.success&&j.data&&j.data.items) inv._items=j.data.items;
    }catch(e){
      inv._items=[];
    }
  }

  // Still owed on this visit's partly-paid invoices: they live in the Partial tab, so warn the cashier here
  const partlyPaidOwed = invoices.reduce((sum, inv)=>{
    if(!['issued','partial'].includes(inv.status)) return sum;
    const paid=(inv.payment_records||[]).filter(r=>r.status==='completed'||r.status==='written_off').reduce((s,r)=>s+parseFloat(r.amount_paid||0),0);
    return (paid>0 && !(parseFloat(inv.debt_amount||0)>0) && (inv.payment_records||[]).some(r=>r.status==='pending')) ? sum+Math.max(0, calculatePatientShare(inv)-paid) : sum;
  }, 0);

  // Bills in Debt are not listed here: they stay in Debt until paid. Only what was added after them is Pending.
  const debtOwed=invoices.reduce((s,inv)=>s+parseFloat(inv.debt_amount||0),0);
  const debtNote=debtOwed>0?`<div style="margin-bottom:12px;padding:10px 14px;background:#fdf4ff;border:1px solid #f5d0fe;border-radius:8px;font-size:13px;color:#86198f;"><i class="fas fa-hand-holding-usd"></i> This visit also has <strong>${Math.round(debtOwed).toLocaleString()} RWF in Debt</strong>. <a href="invoicing.php?module=finance&sub=deferred&q=${encodeURIComponent(visitRow.visit_no||'')}&open=${encodeURIComponent(visitId)}" style="color:#86198f;font-weight:700;">Open the debt</a> to see it or receive the payment.</div>`:'';

  // Filter: pending = patient owes something AND has NOT made any payment yet
  // Partial = patient has paid something but still owes more → goes to Partial tab
  invoices=invoices.filter(inv=>{
    const coveredByIns = inv.payment_type==='insurance' && parseFloat(inv.paid_amount||0)===0 && (inv.status==='paid' || (['issued','draft'].includes(inv.status) && parseFloat(inv.total||0)>0 && calculatePatientShare(inv)<=0));
    if(inv.status==='paid' && !coveredByIns) return true; // fully paid invoices stay visible next to the pending ones (no amount due)
    if(!['issued','partial','draft'].includes(inv.status) && !coveredByIns) return false;
    const payRecords=inv.payment_records||[];
    const alreadyPaid = payRecords
      .filter(r=>r.status==='completed'||r.status==='written_off')
      .reduce((s,r)=>s+parseFloat(r.amount_paid||0), 0);
    const patientShare=calculatePatientShare(inv);
    // Must owe something AND have paid nothing yet (partial payments → Partial tab, Finance debts / unpaid → Deferred tab)
    const isDeferred=parseFloat(inv.debt_amount||0)>0 || payRecords.some(r=>r.status==='pending');
    return (patientShare > 0 || coveredByIns || parseFloat(inv.total||0) <= 0) && !isDeferred; // partly-paid invoices stay until fully paid; 0 RWF invoices stay so the price can be set
  });

  const paidCardsInVisit = invoices.some(inv=>inv.status==='paid'); // something already paid: unpaid invoices are new additions
  const firstInv = invoices[0] || {};
  const rawCompName = firstInv.company_name || visitRow.company_name || '';
  const isPrivate = (visitRow.visit_payment_type === 'self_pay' || visitRow.payment_type === 'self_pay' || (firstInv.payment_type === 'self_pay' && !(+firstInv.beri_share > 0)) || !rawCompName || rawCompName.toLowerCase().includes('prive') || rawCompName.toLowerCase().includes('private'));
  const isIns = !isPrivate && rawCompName !== '';
  const copayPct = (firstInv.copayment_percentage !== undefined && firstInv.copayment_percentage !== null)
    ? parseFloat(firstInv.copayment_percentage)
    : ((visitRow.copayment_percentage !== undefined && visitRow.copayment_percentage !== null) ? parseFloat(visitRow.copayment_percentage) : (isIns ? 15 : 100));
  const coverPct = Math.max(0, 100 - copayPct);

  invRateBtnShow('inv-rate-btn',visitId,invoices);
  // Update header badge
  const badgeEl = document.getElementById('inv-v-badge');
  if (badgeEl) {
    badgeEl.style.display = 'inline-flex';
    if (isIns) {
      badgeEl.innerHTML = `<i class="fas fa-shield-alt" style="margin-right:4px;"></i> ${iEsc((invoices.some(i => +i.beri_share > 0) ? invInsurerName(invoices) : rawCompName).toUpperCase())}${invoices.some(i => +i.beri_share > 0) ? "" : ` (${coverPct}%) COPAY(${copayPct}%)`}`;
    } else {
      badgeEl.innerHTML = `<i class="fas fa-user" style="margin-right:4px;"></i> SELF-PAY`;
      if (invoices.length && (visitRow.visit_payment_type || 'self_pay') === 'self_pay') invOfferInsurance(visitRow, invoices, badgeEl);
    }
  }

  let visitGrandTotal = 0;
  let visitTotalInsCovers = 0;
  let visitTotalPatientShare = 0;
  let visitTotalPatientDue = 0;

  for (const inv of invoices) {
    const total = parseFloat(inv.total || 0);
    if (total <= 0) continue;
    const items = inv._items || [];
    const invCopay = inv.copayment_percentage != null ? parseFloat(inv.copayment_percentage) : copayPct;
    const invIsIns = invHasInsurer(inv) && isIns;
    const hasExplicit = items.some(it => parseInt(it.apply_insurance || 0) > 0 || parseFloat(it.insurance_price || 0) > 0);

    let invIns = 0;
    let invPat = 0;

    if (items.length) {
      items.forEach(it => {
        const shares = calcInvoiceItemShares(it, invIsIns, invCopay, hasExplicit);
        invIns += shares.insShare;
        invPat += shares.patShare;
      });
    } else {
      invPat = calculatePatientShare(inv);
      invIns = total - invPat;
    }

    const payRecords = inv.payment_records || [];
    const totalPaidByPatient = payRecords
      .filter(r => r.status === 'completed' || r.status === 'written_off')
      .reduce((s, r) => s + parseFloat(r.amount_paid || 0), 0);

    let invDue = Math.max(0, invPat - totalPaidByPatient);
    if (inv.status === 'paid' || invDue <= 1.05) {
      invDue = 0;
    }

    visitGrandTotal += total;
    visitTotalInsCovers += invIns;
    visitTotalPatientShare += invPat;
    visitTotalPatientDue += invDue;
  }

  document.getElementById('inv-v-grand-total').textContent = Math.round(visitGrandTotal).toLocaleString() + ' RWF';
  if (isIns) {
    document.getElementById('inv-v-ins-block').style.display = 'block';
    document.getElementById('inv-v-ins-label').textContent = invoices.some(i => +i.beri_share > 0) ? 'Insurance + BERI' : `Insurance (${coverPct}%)`;
    document.getElementById('inv-v-ins-total').textContent = Math.round(visitTotalInsCovers).toLocaleString() + ' RWF';
    document.getElementById('inv-v-copay-block').style.display = 'block';
    document.getElementById('inv-v-copay-label').textContent = invoices.some(i => +i.beri_share > 0) ? 'Patient Share' : `Patient Share (${copayPct}%)`;
    document.getElementById('inv-v-copay-total').textContent = Math.round(visitTotalPatientShare).toLocaleString() + ' RWF';
  } else {
    document.getElementById('inv-v-ins-block').style.display = 'none';
    document.getElementById('inv-v-copay-block').style.display = 'none';
  }
  document.getElementById('inv-v-total').textContent = Math.round(visitTotalPatientDue).toLocaleString() + ' RWF';
  document.getElementById('inv-pay-all-btn').style.display = visitTotalPatientDue > 0 ? 'inline-flex' : 'none';
  document.getElementById('inv-debt-btn').style.display = window.invCanDebt && visitTotalPatientDue > 0 ? 'inline-flex' : 'none';

  // Store for pay-all
  invCurrentVisitData = {
    visit_id: visitId,
    visit_no: visitRow.visit_no || '',
    patient_name: patientName,
    patient_no: visitRow.patient_no || '',
    phone: visitRow.phone || '',
    date: (visitRow.visit_date || '').substring(0, 10),
    age: calcAge(visitRow.date_of_birth),
    insurance: visitRow.company_name || (visitRow.visit_payment_type === 'insurance' ? 'Insurance' : 'Self-pay'),
    created_by_name: visitRow.created_by_name || '',
    total: visitTotalPatientDue,
    invoices: invoices
  };
  await invInsAssignPanel(visitId, invoices, container);

  if(!invoices.length){
    container.innerHTML=debtNote+'<div style="text-align:center;padding:30px;color:var(--gray-400);">No pending invoices for this visit.</div>';
    return;
  }

  let html='';
  const _grp={};
  const _cs={last:null,any:(invoices).some(x=>x.care==='hosp')};
  for(const inv of invoices){
    const items=inv._items||[]; // Items already loaded above
    if(parseFloat(inv.total||0)<=0 && !items.length) continue; // hide only truly empty invoices; 0-priced lines (e.g. consultation) must match the proforma
    const total=parseFloat(inv.total||0),balance=parseFloat(inv.balance||0);
    const paidAmt=parseFloat(inv.paid_amount||0);
    const unpaidAmt=parseFloat(inv.unpaid_amount||0);
    const patientShare=calculatePatientShare(inv);
    
    // Calculate total paid including write-offs (they reduce patient balance too)
    const payRecords=inv.payment_records||[];
    const totalPaidByPatient = payRecords
      .filter(r=>r.status==='completed' || r.status==='written_off')
      .reduce((sum,r)=>sum+parseFloat(r.amount_paid||0), 0);
    
    let patientDue=Math.max(0, patientShare - totalPaidByPatient);
    if (inv.status === 'paid' || patientDue <= 1.05) {
      patientDue = 0;
    }
    const isIns=invHasInsurer(inv);
    const statusColors={issued:'#fef3c7',partial:'#dbeafe',paid:'#dcfce7',draft:'#f3f4f6'};
    const statusText={issued:'#92400e',partial:'#1e40af',paid:'#166534',draft:'#6b7280'};

    // Calculate insurance coverage from items
    const copayPct=parseFloat(inv.copayment_percentage??100);
    let insurancePays = 0;
    if(inv._items && inv._items.length){
      const hasInsuranceFields = inv._items.some(item => 
        parseInt(item.apply_insurance||0) > 0 || parseFloat(item.insurance_price||0) > 0
      );
      
      if(hasInsuranceFields && !(+inv.beri_share>0)){
        // NEW invoices: calculate from items
        inv._items.forEach(item=>{
          const qty=parseInt(item.quantity||1);
          const insPrice=parseFloat(item.insurance_price||0);
          const applyIns=parseInt(item.apply_insurance||0);
          if(applyIns && insPrice>0){
            insurancePays += insPrice * ((100-copayPct)/100) * qty;
          }
        });
      } else {
        // OLD invoices: use total - patientShare
        insurancePays = total - patientShare;
      }
    } else {
      // Fallback
      insurancePays = total - patientShare;
    }

    let payBreakdown='';
    if(payRecords.length){
      const completed=payRecords.filter(r=>r.status==='completed');
      const writtenOff=payRecords.filter(r=>r.status==='written_off');
      const pending=payRecords.filter(r=>r.status==='pending');
      if(completed.length||writtenOff.length||pending.length){
        payBreakdown+=`<div style="margin:8px 0;padding:10px 12px;background:#f8fafc;border-radius:6px;border:1px solid var(--gray-200);">`;
        payBreakdown+=`<div style="font-size:11px;font-weight:700;color:var(--gray-600);text-transform:uppercase;margin-bottom:6px;">Payment Breakdown</div>`;
        completed.forEach(r=>{payBreakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:3px 0;"><span><i class="fas fa-check-circle" style="color:#16a34a;margin-right:4px;"></i>${parseFloat(r.amount_paid)<0?'<strong style="color:#7c3aed">Refund</strong> ':''}${r.payment_method.replace(/_/g,' ')} ${r.payment_date?'('+r.payment_date+')':''} ${r.receipt_number?'— '+r.receipt_number:''}</span><span style="font-weight:600;color:#16a34a;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;});
        writtenOff.forEach(r=>{payBreakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:4px 6px;background:#fef2f2;border-radius:4px;margin-top:2px;"><span><i class="fas fa-times-circle" style="color:#dc2626;margin-right:4px;"></i><strong>Written off</strong> ${r.payment_date?'('+r.payment_date+')':''}</span><span style="font-weight:600;color:#dc2626;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;});
        pending.forEach(r=>{payBreakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:3px 0;"><span><i class="fas fa-clock" style="color:#7c3aed;margin-right:4px;"></i>Pending ${r.payment_date?'('+r.payment_date+')':''}</span><span style="font-weight:600;color:#7c3aed;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;});
        payBreakdown+=`<div style="border-top:1px solid var(--gray-200);margin-top:6px;padding-top:6px;display:flex;justify-content:space-between;font-size:12px;font-weight:700;"><span>Patient Balance Due</span><span style="color:#dc2626;">${patientDue.toLocaleString()} RWF</span></div>`;
        payBreakdown+=`</div>`;
      }
    }
    const coverPct = Math.max(0, 100 - copayPct);
    const insBadgeText = isIns 
      ? `${(inv.company_name || "Insurance").toUpperCase()}${+inv.beri_share > 0 ? "" : ` (${coverPct}%) COPAY(${copayPct}%)`}` 
      : 'SELF-PAY';

    let totalInsCovers = 0;
    let totalPatientPays = 0;
    const hasExplicitOverrides = items && items.some(it => parseInt(it.apply_insurance || 0) > 0 || parseFloat(it.insurance_price || 0) > 0);

    const itemRows = invMergeLines(items).map(it => {
      const shares = calcInvoiceItemShares(it, isIns, copayPct, hasExplicitOverrides);
      totalInsCovers += shares.insShare;
      totalPatientPays += shares.patShare;

      if (isIns) {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invSrcBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;color:#059669;font-weight:600;background:#f0fdf4;">${shares.insShare.toLocaleString()} RWF</td>
          <td style="padding:8px 12px;text-align:right;color:#2563eb;font-weight:600;background:#eff6ff;">${Math.round(shares.patShare).toLocaleString()} RWF</td>
        </tr>`;
      } else {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invSrcBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
        </tr>`;
      }
    }).join('');

    // Paid invoices in green; unpaid ones added after something was paid (a new exam, a new medicine) in red
    const _isPaidCard = inv.status==='paid' || (patientDue<=0 && totalPaidByPatient>0);
    const _isNew = !_isPaidCard && inv.status!=='cancelled' && paidCardsInVisit;
    const _kind = _isNew?'new':(_isPaidCard?'paid':'');
    const _ss = invSecStyle(_kind);
    invGroupAdd(_grp, invCatKey(items), {total, ins:totalInsCovers, pat:totalPatientPays, paid:totalPaidByPatient, due:patientDue, isNew:_isNew, isIns, html:`<div style="box-shadow:inset 5px 0 0 ${_ss.stripe};">
      <div style="background:${_ss.bg};padding:12px 16px 12px 20px;display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid ${_ss.bd};flex-wrap:wrap;gap:12px;">
        <div>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <span style="font-weight:700;font-size:14px;color:${_isNew?'#b91c1c':'var(--primary-color)'};">${iEsc(inv.invoice_no)}</span>
            ${_isNew?`<span style="padding:3px 8px;border-radius:8px;font-size:10px;font-weight:700;background:#dc2626;color:#fff;"><i class="fas fa-plus-circle"></i> NEW — NOT PAID</span>`:''}
            ${invCareTag(inv,_cs)}
            <span style="padding:3px 8px;border-radius:8px;font-size:10px;font-weight:600;background:${statusColors[inv.status]||'#f3f4f6'};color:${statusText[inv.status]||'#6b7280'};">${(inv.status||'').toUpperCase()}</span>
            <span style="padding:3px 8px;border-radius:6px;font-size:11px;font-weight:700;background:${isIns?'#dbeafe':'#f3f4f6'};color:${isIns?'#1e40af':'#374151'};"><i class="${isIns?'fas fa-shield-alt':'fas fa-user'}"></i> ${iEsc(insBadgeText)}</span>
            ${isIns&&inv.status!=='paid'&&patientDue<=0&&total>0&&totalPaidByPatient===0?`<button onclick="invConfirmCovered(${inv.id},${inv.visit_id})" title="Insurance covers everything: confirm to move this invoice to Paid" style="padding:3px 9px;background:#16a34a;color:#fff;border:0;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;"><i class="fas fa-check"></i> Confirm &amp; Mark Paid</button>`:''}
            ${inv.status!=='paid'?`<button onclick="invRecalc(${inv.visit_id},${inv.patient_id},${inv.id})" title="Re-price this invoice with the patient's current insurance" style="padding:3px 9px;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;"><i class="fas fa-sync-alt"></i> Recalculate</button>`:''}
            ${patientDue>0&&!(isIns&&patientShare<=0)?`<button onclick="invPayAll(${inv.id})" title="Pay this invoice only (full or partial)" style="padding:3px 9px;background:#16a34a;color:#fff;border:0;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;"><i class="fas fa-money-bill"></i> Pay</button>`:''}
            ${(inv.status==='paid'||totalPaidByPatient>0)?`<button onclick="invPrintPaidInvoice('${inv.id}')" title="Print the invoice with what was paid" style="padding:3px 9px;background:#dcfce7;color:#166534;border:1px solid #bbf7d0;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;"><i class="fas fa-print"></i> Print Invoice</button>`:''}
            <button onclick="invPrintSingleProforma('${inv.id}')" style="padding:3px 9px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="Print Proforma for this invoice"><i class="fas fa-print"></i> Proforma</button>
            <button onclick="invOpenAuditLogModal('${inv.id}')" style="padding:3px 9px;background:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="View Invoice Edit History &amp; Audit Trail"><i class="fas fa-history"></i> Logs</button>${invRevertBtn(inv, items)}${(invGlobalIsAdmin||(window.RM&&RM.can('invoice','delete')))?`<button onclick="invDeleteInvoice('${inv.id}',${inv.visit_id},invShowVisit)" style="padding:3px 9px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="Delete (cancel) invoice"><i class="fas fa-trash"></i> Delete</button>`:''}
          </div>
          <div style="font-size:11px;color:var(--gray-600);margin-top:6px;display:flex;gap:14px;flex-wrap:wrap;align-items:center;">
            <span><i class="fas fa-user-edit" style="color:var(--primary-color);"></i> Created by: <strong style="color:var(--gray-800);">${iEsc(inv.created_by_name || 'Staff / System')}</strong></span>
            ${(inv.payment_received_by_name || inv.received_by_name) ? `<span><i class="fas fa-user-check" style="color:#16a34a;"></i> Payment Received by: <strong style="color:#166534;">${iEsc(inv.payment_received_by_name || inv.received_by_name)}</strong></span>` : ''}
            ${inv.created_at ? `<span style="color:var(--gray-400);"><i class="far fa-clock"></i> ${iEsc(inv.created_at.substring(0,16))}</span>` : ''}
          </div>
        </div>
        <div style="text-align:right;font-size:12px;min-width:200px;">
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:var(--gray-500);">Invoice total:</span>
            <span style="font-weight:600;">${total.toLocaleString()} RWF</span>
          </div>
          ${isIns?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#059669;font-weight:500;">Insurance covers${invPct(inv,coverPct)}:</span>
            <span style="color:#059669;font-weight:600;">${Math.round(totalInsCovers).toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#2563eb;font-weight:500;">Patient share${isIns?invPct(inv,copayPct):''}:</span>
            <span style="font-weight:600;color:#2563eb;">${Math.round(totalPatientPays).toLocaleString()} RWF</span>
          </div>
          ${totalPaidByPatient>0?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#16a34a;">Paid so far:</span>
            <span style="font-weight:600;color:#16a34a;">${totalPaidByPatient.toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;border-top:1px solid var(--gray-200);padding-top:4px;margin-top:2px;">
            <span style="font-weight:700;color:#dc2626;">Still owed:</span>
            <span style="font-weight:700;color:#dc2626;">${patientDue.toLocaleString()} RWF</span>
          </div>
          ${invSurplusRow(inv)}
        </div>
      </div>
      <table style="width:100%;border-collapse:collapse;font-size:12px;">
        <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
          <th style="padding:8px 12px;text-align:left;font-weight:600;color:var(--gray-600);">Service / Description</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:90px;">Category</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:50px;">Qty</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Unit Price</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Total</th>
          ${isIns?`<th style="padding:8px 12px;text-align:right;font-weight:600;color:#059669;background:#f0fdf4;width:130px;">Insurance${invPct(inv,coverPct)}</th><th style="padding:8px 12px;text-align:right;font-weight:600;color:#2563eb;background:#eff6ff;width:120px;">Patient${invPct(inv,copayPct)}</th>`:''}
        </tr></thead>
        <tbody>${items.length?invTintRows(itemRows,_kind):`<tr><td colspan="${isIns?7:5}" style="padding:12px;text-align:center;color:var(--gray-400);">No items</td></tr>`}</tbody>
        ${items.length>1?`<tfoot><tr style="border-top:2px solid var(--gray-200);background:var(--gray-50);font-weight:700;">
          <td colspan="4" style="padding:8px 12px;">Total</td>
          <td style="padding:8px 12px;text-align:right;">${total.toLocaleString()} RWF</td>
          ${isIns?`<td style="padding:8px 12px;text-align:right;color:#059669;background:#f0fdf4;">${Math.round(totalInsCovers).toLocaleString()} RWF</td><td style="padding:8px 12px;text-align:right;color:#2563eb;background:#eff6ff;">${Math.round(totalPatientPays).toLocaleString()} RWF</td>`:''}
        </tr></tfoot>`:''}
      </table>
      ${payBreakdown}
    </div>`});
  }
  // One card per category (all lab tests together, imaging together, medicines together)
  html+=invGroupsHtml(_grp);
  const partlyPaidNote = Math.round(partlyPaidOwed) > 0
    ? `<div style="margin-bottom:12px;padding:10px 14px;background:#faf5ff;border:1px solid #e9d5ff;border-radius:8px;font-size:13px;color:#6b21a8;"><i class="fas fa-exclamation-circle"></i> This visit also has <strong>${Math.round(partlyPaidOwed).toLocaleString()} RWF</strong> still owed on partly-paid invoices — collect it from the <a href="invoicing.php?module=finance&sub=partial&search=${encodeURIComponent(visitRow.visit_no||'')}" style="color:#6b21a8;font-weight:700;">Partial tab</a>. Total still owed for the visit: <strong>${Math.round(visitTotalPatientDue+partlyPaidOwed).toLocaleString()} RWF</strong>.</div>`
    : '';
  container.innerHTML=debtNote+partlyPaidNote+(html||'<div style="text-align:center;padding:30px;color:var(--gray-400);">No invoice details found.</div>');
  window.scrollTo({top:0,behavior:'smooth'});
}


// ---- Add to Debt: the ticked unpaid bills leave Pending and their exams / medicines go ahead; paid later from the Debt page ----
function invDebtOpen(){
  if(!invCurrentVisitData) return;
  if(invCurrentVisitData.unassigned>0){ alert('This visit has several insurances: assign an insurance to each of the '+invCurrentVisitData.unassigned+' invoice(s) first.'); return; }
  const bills=invCurrentVisitData.invoices.map(inv=>({inv,due:invDueOf(inv)})).filter(b=>b.due>0);
  if(!bills.length) return;
  document.getElementById('inv-debt-modal')?.remove();
  const m=document.createElement('div'); m.id='inv-debt-modal';
  m.style.cssText='position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;padding:16px;';
  m.innerHTML=`<div style="background:white;border-radius:12px;width:560px;max-width:100%;max-height:90vh;overflow-y:auto;">
    <div style="background:#a21caf;color:white;padding:14px 20px;display:flex;justify-content:space-between;align-items:center;"><strong style="font-size:15px;"><i class="fas fa-hand-holding-usd"></i> Add to Debt</strong><button type="button" onclick="document.getElementById('inv-debt-modal').remove()" style="border:none;background:none;color:white;font-size:22px;cursor:pointer;" title="Close">&times;</button></div>
    <div style="padding:16px 20px;font-size:13px;color:var(--gray-700);">
      <div style="margin-bottom:6px;"><strong>${iEsc(invCurrentVisitData.patient_name)}</strong> · ${iEsc(invCurrentVisitData.visit_no)}</div>
      <p style="margin:0 0 12px;">The lab and other services continue with these bills now, and the patient pays later. Anything ordered after this goes to Pending as usual.</p>
      <div style="border:1px solid var(--gray-200);border-radius:8px;margin-bottom:12px;">${bills.map(b=>`<label style="display:flex;gap:10px;align-items:center;padding:9px 12px;border-bottom:1px solid var(--gray-100);cursor:pointer;">
        <input type="checkbox" class="inv-debt-id" value="${parseInt(b.inv.id)}" data-due="${b.due}" checked onchange="invDebtSum()">
        <span style="flex:1;"><strong>${iEsc(b.inv.invoice_no)}</strong><span style="display:block;font-size:11px;color:var(--gray-500);">${iEsc((b.inv._items||[]).map(i=>i.description).join(', '))}</span></span>
        <strong style="white-space:nowrap;">${b.due.toLocaleString()} RWF</strong></label>`).join('')}</div>
      <label for="inv-debt-note" style="font-weight:600;font-size:12px;">Why does the patient pay later? *</label>
      <textarea id="inv-debt-note" rows="2" maxlength="200" style="width:100%;box-sizing:border-box;margin-top:4px;padding:8px 10px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;font-family:inherit;"></textarea>
      <div id="inv-debt-msg" style="display:none;margin-top:10px;padding:8px 10px;border-radius:8px;font-size:12px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;"></div>
      <button type="button" id="inv-debt-ok" onclick="invDebtSave()" style="width:100%;margin-top:14px;padding:12px;background:#a21caf;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px;"></button>
    </div></div>`;
  document.body.appendChild(m);
  invDebtSum();
  document.getElementById('inv-debt-note').focus();
}
function invDebtSum(){
  const t=[...document.querySelectorAll('.inv-debt-id:checked')], b=document.getElementById('inv-debt-ok');
  b.disabled=!t.length; b.style.opacity=t.length?1:.5;
  b.textContent='Add '+t.reduce((s,c)=>s+(+c.dataset.due),0).toLocaleString()+' RWF to Debt';
}
async function invDebtSave(){
  const msg=t=>{ const e=document.getElementById('inv-debt-msg'); e.textContent=t; e.style.display='block'; };
  const ids=[...document.querySelectorAll('.inv-debt-id:checked')].map(c=>+c.value), note=document.getElementById('inv-debt-note').value.trim();
  if(note.length<3) return msg('Please write why the patient pays later.');
  const btn=document.getElementById('inv-debt-ok'); btn.disabled=true;
  try{
    const j=await (await fetch(billAPI+'&action=add_debt',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:invCurrentVisitData.visit_id,invoice_ids:ids,note})})).json();
    if(!j.success) throw new Error(j.message||'Something went wrong');
    document.getElementById('inv-debt-modal').remove();
    alert(j.message);
    invRefreshMarks(); invLoad();
  }catch(e){ msg(e.message); btn.disabled=false; }
}

async function invConfirmCovered(invoiceId, visitId){
  if(!confirm('Confirm this insurance-covered invoice? It will move to Paid.')) return;
  const j=await (await fetch(billAPI+'&action=confirm_covered',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoice_id:invoiceId})})).json();
  if(!j.success) return alert(j.message||'Failed');
  invLoad(); invShowVisit(visitId);
}

function invUpdatePayBtn(totalDue){
  const amount=parseFloat(document.getElementById('inv-pay-amount').value)||0;
  const btn=document.getElementById('inv-pay-btn');
  const hint=document.getElementById('inv-pay-amount-hint');
  if(amount<=0){btn.disabled=true;return;}
  btn.disabled=false;
  btn.innerHTML='<i class="fas fa-check"></i> Confirm Payment — '+amount.toLocaleString()+' RWF';
  if(amount<totalDue){
    hint.innerHTML='<span style="color:#d97706;font-weight:600;">⚠ Partial payment — still to pay: '+(totalDue-amount).toLocaleString()+' RWF. Invoice will be marked as <em>partial</em>.</span>';
    btn.style.background='#d97706';
  } else if(amount>totalDue){
    hint.innerHTML='<span style="color:#7c3aed;font-weight:600;">Surplus — refund to patient: '+(amount-totalDue).toLocaleString()+' RWF. Only '+totalDue.toLocaleString()+' RWF is recorded.</span>';
    btn.style.background='#16a34a';
  } else {
    hint.innerHTML='Full payment — invoice(s) will be marked as <em>paid</em>.';
    btn.style.background='#16a34a';
  }
}

async function invPrintProformaGrouped(){
  if(!invCurrentVisitData) return;
  const visit=invCurrentVisitData;
  let hospital={};
  try{
    const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=settings/hospital');
    const j=await r.json();
    if(j.success) hospital=j.data||{};
  }catch(e){}

  const groups={};

  for(const inv of visit.invoices){
    let items=inv._items||[];
    if(!items.length){
      try{
        const r=await fetch(billAPI+'&id='+inv.id);
        const j=await r.json();
        if(j.success&&j.data&&j.data.items){
          items=j.data.items;
          inv._items=items;
        }
      }catch(e){}
    }

    const g=invDeptGroup(groups, inv);
    const total=parseFloat(inv.total||0);
    const isIns=invHasInsurer(inv);
    const copayPct=parseFloat(inv.copayment_percentage??(isIns?15:100));
    const hasExplicit=items.some(it=>parseInt(it.apply_insurance||0)>0||parseFloat(it.insurance_price||0)>0);

    let invIns=0;
    let invPat=0;
    if(items.length){
      items.forEach(it=>{
        const shares=calcInvoiceItemShares(it, isIns, copayPct, hasExplicit);
        invIns+=shares.insShare;
        invPat+=shares.patShare;
        g.items.push({...invDocTag([it], inv)[0], _invoice_no:inv.invoice_no});
      });
    } else {
      invPat=calculatePatientShare(inv);
      invIns=total-invPat;
    }

    const payRecords=inv.payment_records||[];
    const totalPaid=payRecords
      .filter(r=>r.status==='completed'||r.status==='written_off')
      .reduce((s,r)=>s+parseFloat(r.amount_paid||0), 0);

    let invDue=Math.max(0, invPat - totalPaid);
    if(inv.status === 'paid' || invDue <= 1.05) invDue = 0;

    g.total+=total;
    g.ins+=invIns;
    g.pat+=invPat;
    g.paid+=totalPaid;
    g.due+=invDue;
  }

  visit.fi=await invDocVisitInfo(visit.visit_id||(visit.invoices[0]||{}).visit_id);
  const html=invProformaByDept(visit, groups, hospital);
  invShowPrintPreviewModal(html, 'Proforma Invoice — '+visit.patient_name+' | '+visit.visit_no, 'Proforma_Invoice_'+visit.visit_no);
}

async function invPrintProformaForVisit(visitId){
  const visitRow=invAllVisits.find(v=>String(v.visit_id)===String(visitId));
  const patientName=visitRow ? ((visitRow.first_name||'')+' '+(visitRow.last_name||'')) : 'Patient';

  let hospital={};
  try{
    const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=settings/hospital');
    const j=await r.json();
    if(j.success) hospital=j.data||{};
  }catch(e){}

  let invoices=[];
  try{
    const r=await fetch(billAPI+'&visit_id='+visitId+'&status=all');
    const j=await r.json();
    invoices=j.data||[];
  }catch(e){
    alert('Failed to load visit invoices for proforma');
    return;
  }

  invoices=invoices.filter(inv=>['issued','partial','draft'].includes(inv.status));
  if(!invoices.length){
    alert('No pending invoices found for this visit');
    return;
  }

  const groups={};

  for(const inv of invoices){
    let items=[];
    try{
      const r=await fetch(billAPI+'&id='+inv.id);
      const j=await r.json();
      if(j.success&&j.data&&j.data.items) items=j.data.items;
    }catch(e){}

    const g=invDeptGroup(groups, inv);
    const total=parseFloat(inv.total||0);
    const isIns=invHasInsurer(inv);
    const copayPct=parseFloat(inv.copayment_percentage??(isIns?15:100));
    const hasExplicit=items.some(it=>parseInt(it.apply_insurance||0)>0||parseFloat(it.insurance_price||0)>0);

    let invIns=0;
    let invPat=0;
    if(items.length){
      items.forEach(it=>{
        const shares=calcInvoiceItemShares(it, isIns, copayPct, hasExplicit);
        invIns+=shares.insShare;
        invPat+=shares.patShare;
        g.items.push({...invDocTag([it], inv)[0], _invoice_no:inv.invoice_no});
      });
    } else {
      invPat=calculatePatientShare(inv);
      invIns=total-invPat;
    }

    const payRecords=inv.payment_records||[];
    const totalPaid=payRecords
      .filter(r=>r.status==='completed'||r.status==='written_off')
      .reduce((s,r)=>s+parseFloat(r.amount_paid||0), 0);

    let invDue=Math.max(0, invPat - totalPaid);
    if(inv.status === 'paid' || invDue <= 1.05) invDue = 0;

    g.total+=total;
    g.ins+=invIns;
    g.pat+=invPat;
    g.paid+=totalPaid;
    g.due+=invDue;
  }

  const visitData={
    visit_id:visitId,
    visit_no:visitRow ? (visitRow.visit_no||'') : (invoices[0]?.visit_no||''),
    patient_name:patientName,
    patient_no:visitRow ? (visitRow.patient_no||'') : (invoices[0]?.patient_no||''),
    phone:(visitRow&&visitRow.phone)||invoices[0]?.phone||'',
    date:visitRow ? (visitRow.visit_date||'').substring(0,10) : (invoices[0]?.visit_date||'').substring(0,10),
    age:visitRow ? calcAge(visitRow.date_of_birth) : '',
    insurance:visitRow ? (visitRow.company_name||(visitRow.visit_payment_type==='insurance'?'Insurance':'Self-pay')) : (invoices[0]?.company_name||'Self-pay'),
    created_by_name:visitRow ? visitRow.created_by_name : (invoices[0]?.created_by_name||''),
    invoices:invoices
  };

  visitData.fi=await invDocVisitInfo(visitId);
  const html=invProformaByDept(visitData, groups, hospital);
  invShowPrintPreviewModal(html, 'Proforma Invoice — '+visitData.patient_name+' | '+visitData.visit_no, 'Proforma_Invoice_'+visitData.visit_no);
}

async function invPrintSingleProforma(invoiceId){
  let hospital={};
  try{
    const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=settings/hospital');
    const j=await r.json();
    if(j.success) hospital=j.data||{};
  }catch(e){}

  let inv=null;
  try{
    const r=await fetch(billAPI+'&id='+invoiceId);
    const j=await r.json();
    if(j.success&&j.data) inv=j.data;
  }catch(e){
    alert('Failed to load invoice for proforma');
    return;
  }

  if(!inv){
    alert('Invoice not found');
    return;
  }

  const items=inv.items||[];
  const total=parseFloat(inv.total||0);
  const isIns=invHasInsurer(inv);
  const copayPct=parseFloat(inv.copayment_percentage??(isIns?15:100));
  const hasExplicit=items.some(it=>parseInt(it.apply_insurance||0)>0||parseFloat(it.insurance_price||0)>0);

  let invIns=0;
  let invPat=0;
  if(items.length){
    items.forEach(it=>{
      const shares=calcInvoiceItemShares(it, isIns, copayPct, hasExplicit);
      invIns+=shares.insShare;
      invPat+=shares.patShare;
      it._invoice_no=inv.invoice_no;
    });
  } else {
    invPat=calculatePatientShare(inv);
    invIns=total-invPat;
  }

  const payRecords=inv.payment_records||[];
  const totalPaid=payRecords
    .filter(r=>r.status==='completed'||r.status==='written_off')
    .reduce((s,r)=>s+parseFloat(r.amount_paid||0), 0);

  let patientDue=Math.max(0, invPat - totalPaid);
  if(inv.status === 'paid' || patientDue <= 1.05) patientDue = 0;
  const patientName=(inv.first_name||'')+' '+(inv.last_name||'');

  const visitData={
    visit_id:inv.visit_id,
    visit_no:inv.visit_no||('INV-'+inv.invoice_no),
    patient_name:patientName,
    patient_no:inv.patient_no||'',
    phone:inv.phone||'',
    date:(inv.invoice_date||inv.visit_date||'').substring(0,10),
    age:calcAge(inv.date_of_birth),
    insurance:isIns ? ((inv.company_name||'Insurance')+' ('+copayPct+'% Copay)') : 'Self-pay',
    created_by_name:inv.created_by_name||'',
    invoices:[inv]
  };

  visitData.fi=await invDocVisitInfo(inv.visit_id);
  const html=generateProformaInvoiceHTML(visitData, items, total, invPat, invIns, totalPaid, patientDue, hospital, true);
  invShowPrintPreviewModal(html, 'Proforma Invoice — '+inv.invoice_no+' ('+patientName+')', 'Proforma_Invoice_'+inv.invoice_no);
}

// Printable invoice for ONE invoice: items, patient share, every payment taken, balance
async function invPrintPaidInvoice(invoiceId){
  let inv=null;
  try{ const j=await (await fetch(billAPI+'&id='+invoiceId)).json(); if(j.success&&j.data) inv=j.data; }catch(e){}
  if(!inv) return alert('Failed to load invoice');
  const items=inv.items||[], isIns=invHasInsurer(inv);
  const copay=parseFloat(inv.copayment_percentage??(isIns?15:100));
  const hasExp=items.some(it=>parseInt(it.apply_insurance||0)>0||parseFloat(it.insurance_price||0)>0);
  let pat=0, ins=0;
  invMergeLines(items).forEach(it=>{const s=calcInvoiceItemShares(it,isIns,copay,hasExp);pat+=s.patShare;ins+=s.insShare;});
  if(!items.length) pat=calculatePatientShare(inv);
  const paid=(inv.payment_records||[]).filter(r=>r.status==='completed').reduce((s,r)=>s+parseFloat(r.amount_paid||0),0);
  let hs={};
  try{const j=await (await fetch('api.php?endpoint=settings/hospital')).json();if(j.success)hs=j.data||{};}catch(e){}
  const received=invDocReceived([inv]);
  const html=invDocumentHTML({
    fi:await invDocVisitInfo(inv.visit_id), hs,
    patient:{name:(inv.first_name||'')+' '+(inv.last_name||''), patient_no:inv.patient_no, phone:inv.phone, gender:inv.gender, dob:inv.date_of_birth, visit_type:inv.visit_type},
    insurer:inv.company_name||'', invoiceNos:inv.invoice_no, items:invDocTag(items, inv),
    total:parseFloat(inv.total||0), patient_share:pat, insurance_share:isIns?ins:0, paid,
    receivedBy:received.by, receivedOn:received.on
  });
  invShowPrintPreviewModal(html,'Invoice — '+inv.invoice_no+' ('+(inv.first_name||'')+' '+(inv.last_name||'')+')','Invoice_'+inv.invoice_no);
}

(async()=>{ await invLoad(); const u=new URLSearchParams(location.search); if(u.get('open')&&u.get('direct')) invShowVisit(u.get('open')); })();
</script>

<?php elseif ($subModule == 'partial' || $subModule == 'deferred'): ?>
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <div id="partial-list-section">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
      <h3 style="font-size:16px;font-weight:600;"><?php echo $subModule == 'deferred'
        ? '<i class="fas fa-hand-holding-usd" style="color:#a21caf;"></i> Debt — patients who pay later'
        : '<i class="fas fa-adjust" style="color:#7c3aed;"></i> Partial Payments'; ?></h3>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <?php invMonthSelect('partial'); ?>
        <input type="date" id="partial-date-from" onchange="partialCurrentPage=1;partialLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <span style="font-size:12px;color:var(--gray-400);">to</span>
        <input type="date" id="partial-date-to" onchange="partialCurrentPage=1;partialLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <input type="text" id="partial-search" placeholder="Search patient, visit (all dates)..." oninput="partialSearchDebounce()" style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;width:200px;">
        <button onclick="partialLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
      </div>
    </div>
    <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
      <table style="width:100%;border-collapse:collapse;font-size:13px;">
        <thead><tr style="background:var(--gray-50);">
          <th style="padding:10px 12px;text-align:left;">#</th>
          <th style="padding:10px 12px;text-align:left;">Date</th>
          <th style="padding:10px 12px;text-align:left;">Patient</th>
          <th style="padding:10px 12px;text-align:left;">Visit No</th>
          <th style="padding:10px 12px;text-align:left;">Insurance</th>
          <th style="padding:10px 12px;text-align:right;">Invoice Total</th>
          <th style="padding:10px 12px;text-align:right;color:#16a34a;">Paid</th>
          <th style="padding:10px 12px;text-align:right;color:#7c3aed;"><?php echo $subModule == 'deferred' ? 'Debt' : 'Deferred'; ?></th>
          <th style="padding:10px 12px;text-align:right;color:#dc2626;">Balance</th>
          <th style="padding:10px 12px;text-align:left;"><?php echo $subModule == 'deferred' ? 'Added to Debt' : 'Created By'; ?></th>
          <th style="padding:10px 12px;text-align:center;">Action</th>
        </tr></thead>
        <tbody id="partial-tbody"><tr><td colspan="11" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
      </table>
    </div>
    <div id="partial-pagination" style="display:flex;justify-content:space-between;align-items:center;padding:12px 0;"></div>
  </div>

  <!-- Visit detail view for partial tab -->
  <div id="partial-visit-view" style="display:none;">
    <div style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;">
      <button onclick="partialBackToList()" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-arrow-left"></i> Back to List</button>
      <button id="partial-rate-btn" onclick="invRateOpen()" title="Change the % the insurance pays for everything of this visit" style="padding:10px 18px;background:#4338ca;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;margin-left:auto;margin-right:8px;align-items:center;gap:6px;"><i class="fas fa-percent"></i> Change rate</button>
      <button id="partial-pay-btn" onclick="partialPayNow()" style="padding:10px 20px;background:#16a34a;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;"><i class="fas fa-money-bill"></i> Pay Outstanding Balance</button>
    </div>
    <div style="background:linear-gradient(135deg,#7c3aed,#a855f7);border-radius:10px;padding:18px 24px;color:white;margin-bottom:20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
      <div style="width:46px;height:46px;background:rgba(255,255,255,0.2);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;" id="partial-v-avatar">?</div>
      <div style="flex:1;min-width:180px;">
        <div style="font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span id="partial-v-name">—</span>
          <span id="partial-v-badge" style="display:none;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;background:rgba(255,255,255,0.25);color:white;"></span>
        </div>
        <div style="font-size:12px;opacity:0.9;margin-top:4px;" id="partial-v-info">—</div>
      </div>
      <div style="display:flex;gap:20px;flex-wrap:wrap;text-align:right;">
        <div>
          <div style="font-size:11px;opacity:0.8;">Grand Total</div>
          <div style="font-size:18px;font-weight:700;" id="partial-v-grand-total">—</div>
        </div>
        <div id="partial-v-ins-block" style="display:none;">
          <div style="font-size:11px;opacity:0.8;" id="partial-v-ins-label">Insurance Covers</div>
          <div style="font-size:18px;font-weight:700;color:#a7f3d0;" id="partial-v-ins-total">—</div>
        </div>
        <div id="partial-v-copay-block" style="display:none;">
          <div style="font-size:11px;opacity:0.8;" id="partial-v-copay-label">Patient Share</div>
          <div style="font-size:18px;font-weight:700;color:#bfdbfe;" id="partial-v-copay-total">—</div>
        </div>
        <div>
          <div style="font-size:11px;opacity:0.8;">Paid</div>
          <div style="font-size:18px;font-weight:700;color:#bbf7d0;" id="partial-v-paid">0 RWF</div>
        </div>
        <div>
          <div style="font-size:11px;opacity:0.8;"><?php echo $subModule == 'deferred' ? 'Debt' : 'Deferred'; ?></div>
          <div style="font-size:18px;font-weight:700;color:#ddd6fe;" id="partial-v-deferred">0 RWF</div>
        </div>
        <div>
          <div style="font-size:11px;opacity:0.8;">Balance</div>
          <div style="font-size:22px;font-weight:700;color:#fecaca;" id="partial-v-balance">0 RWF</div>
        </div>
      </div>
    </div>
    <div id="partial-visit-invoices"></div>
  </div>
</div>

<script>
const partialBillAPI='<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing';
const partialMode='<?php echo $subModule; ?>'; // 'partial' or 'deferred' — same page, different filter
// On the Debt page the debt is what the cashier collects; elsewhere a bill in Debt is not asked for
const partialDebtOut=inv=>partialMode==='deferred'?0:Math.round(parseFloat(inv.debt_amount||0));
let partialAllVisits=[], partialCurrentPage=1;
const partialPageSize=20;
let partialSearchTimer, partialCurrentVisitData=null;

// Shared payment modal globals (used by partialPayNow → invPayAll)
const billAPI=partialBillAPI;
invIsAdmin=<?php echo $isAdmin ? 'true' : 'false'; ?>;
let invCurrentVisitData=null;
function invLoad(){partialLoad();}


function invUpdatePayBtn(totalDue){
  const amount=parseFloat(document.getElementById('inv-pay-amount').value)||0;
  const btn=document.getElementById('inv-pay-btn');
  const hint=document.getElementById('inv-pay-amount-hint');
  if(amount<=0){btn.disabled=true;return;}
  btn.disabled=false;
  btn.innerHTML='<i class="fas fa-check"></i> Confirm Payment — '+amount.toLocaleString()+' RWF';
  if(amount<totalDue){
    hint.innerHTML='<span style="color:#d97706;font-weight:600;">⚠ Partial payment — still to pay: '+(totalDue-amount).toLocaleString()+' RWF. Invoice will be marked as <em>partial</em>.</span>';
    btn.style.background='#d97706';
  } else if(amount>totalDue){
    hint.innerHTML='<span style="color:#7c3aed;font-weight:600;">Surplus — refund to patient: '+(amount-totalDue).toLocaleString()+' RWF. Only '+totalDue.toLocaleString()+' RWF is recorded.</span>';
    btn.style.background='#16a34a';
  } else {
    hint.innerHTML='Full payment — invoice(s) will be marked as <em>paid</em>.';
    btn.style.background='#16a34a';
  }
}

(function(){
  if(partialMode!=='deferred') invToday('partial-date-from','partial-date-to'); // every debt shows until it is paid, whatever its date
})();

function partialSearchDebounce(){clearTimeout(partialSearchTimer);partialSearchTimer=setTimeout(()=>{partialCurrentPage=1;partialLoad();},400);} // reload: the server searches all dates

async function partialLoad(){
  const tbody=document.getElementById('partial-tbody');
  tbody.innerHTML='<tr><td colspan="10" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr>';
  try{
    // Fetch all invoices with partial/issued status
    const from=document.getElementById('partial-date-from').value;
    const to=document.getElementById('partial-date-to').value;
    let partialUrl=partialBillAPI+'&status=all'+(partialMode==='deferred'?'&deferred=1':invCareQS()); // Debt: OPD and hospitalization together
    const pq=(document.getElementById('partial-search').value||'').trim();
    if(pq) partialUrl+='&search='+encodeURIComponent(pq); // a search looks through every date
    else {
      if(from) partialUrl+='&date_from='+encodeURIComponent(from);
      if(to)   partialUrl+='&date_to='+encodeURIComponent(to);
    }
    const r=await fetch(partialUrl);
    const j=await r.json();
    if(pq!==(document.getElementById('partial-search').value||'').trim()) return; // typed on meanwhile: a newer load follows
    const invoices=j.data||[];

    // First pass: group ALL invoices by visit
    const allGrouped={};
    invoices.forEach(inv=>{
      const key=inv.visit_id||inv.id;
      const payType=(inv.payment_type||'self_pay').toLowerCase();
      const isIns=payType==='insurance'||payType==='mixed';
      const copayVal=inv.copayment_percentage!==undefined&&inv.copayment_percentage!==null?parseFloat(inv.copayment_percentage):null;
      const insName=isIns?(inv.company_name||'Insurance')+(copayVal!==null?' ('+copayVal+'% Copay)':''):'Self-pay';
      if(!allGrouped[key]) allGrouped[key]={
        visit_id:inv.visit_id,visit_no:inv.visit_no||'—',
        patient_name:(inv.first_name||'')+' '+(inv.last_name||''),
        patient_no:inv.patient_no||'',patient_id:inv.patient_id,
        date:(inv.visit_date||'').substring(0,10),
        age:calcAge(inv.date_of_birth),
        insurance:insName,
        invoices:[],total:0,paid:0,deferred:0,balance:0,
        hasAnyPayment:false, hasDeferred:false,
        created_by_set:new Set()
      };
      const paidAmt=parseFloat(inv.paid_amount||0);
      const unpaidAmt=parseFloat(inv.unpaid_amount||0);
      if(paidAmt>0) allGrouped[key].hasAnyPayment=true;
      if(unpaidAmt>0) allGrouped[key].hasDeferred=true;
      const cre=(inv.created_by_name||'').trim();
      if(cre) allGrouped[key].created_by_set.add(cre);
      allGrouped[key].invoices.push(inv);
    });

    // Second pass: keep visits that have partial or deferred payment and still have balance,
    // including ALL non-cancelled invoices for that visit so complete financials and pending items are shown.
    const grouped={};
    Object.entries(allGrouped).forEach(([key,visit])=>{
      let visitTotal=0;
      let visitPaid=0;
      let visitDeferred=0;
      let visitBalance=0;
      let hasPartialOrDeferred=false;
      let visitDebt=0;

      visit.invoices.forEach(inv=>{
        if(inv.status==='cancelled' || inv.status==='paid') return;
        const total=Math.round(parseFloat(inv.total||0));
        const copay=parseFloat(inv.copayment_percentage??100);
        const patientShare=calculatePatientShare(inv);
        
        const payRecords=inv.payment_records||[];
        const completedPaid=payRecords
          .filter(r=>r.status==='completed')
          .reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
        const writtenOffPaid=payRecords
          .filter(r=>r.status==='written_off')
          .reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
        const totalPaidByRecords=completedPaid+writtenOffPaid;

        const paidAmt=payRecords.length ? completedPaid : Math.round(parseFloat(inv.paid_amount||0));
        const deferredAmt=payRecords.length ? writtenOffPaid : Math.round(parseFloat(inv.writtenoff_amount||0));
        const unpaidAmt=Math.round(parseFloat(inv.unpaid_amount||0));

        const debtAmt=Math.round(parseFloat(inv.debt_amount||0)); // in Debt: collected on the Debt page only
        const effectivePaid=payRecords.length ? totalPaidByRecords : (paidAmt+deferredAmt);
        let patientDue=Math.max(0, patientShare - effectivePaid - partialDebtOut(inv));
        if(patientDue <= 1.05){
          patientDue = 0;
        }

        // Deferred = transferred to Finance or left unpaid/written off; Partial = paid part, nothing deferred.
        // Untouched (e.g. reverted) invoices belong in Pending.
        const isDeferred = debtAmt > 0 || deferredAmt > 0 || unpaidAmt > 0;
        const isPartial  = !isDeferred && (paidAmt > 0 || inv.status === 'partial');
        if(partialMode === 'deferred' ? isDeferred : isPartial){
          hasPartialOrDeferred=true;
        }

        inv._inDebt=debtAmt>0;
        visitTotal+=total;
        visitPaid+=paidAmt;
        visitDeferred+=(unpaidAmt+deferredAmt+debtAmt);
        visitDebt+=debtAmt;
        visitBalance+=patientDue;
      });

      if(hasPartialOrDeferred && (visitBalance > 1.05 || (partialMode==='deferred' && visitDebt > 0))){
        if(partialMode!=='deferred') visit.invoices=visit.invoices.filter(i=>!i._inDebt);
        const d=visit.invoices.filter(i=>i._inDebt).sort((a,b)=>String(b.debt_at||'').localeCompare(String(a.debt_at||'')))[0];
        if(d) visit.debt_info={by:d.debt_by,at:String(d.debt_at||'').substring(0,16),note:d.debt_note};
        visit.total=visitTotal;
        visit.paid=visitPaid;
        visit.deferred=visitDeferred;
        visit.balance=visitBalance;
        visit.created_by=visit.created_by_set && visit.created_by_set.size > 0
          ? Array.from(visit.created_by_set).join(', ')
          : '—';
        grouped[key]=visit;
      }
    });

    partialAllVisits=Object.values(grouped).filter(v=>v.invoices.length>0)
      .sort((a,b)=>(b.date||'').localeCompare(a.date||''));
    partialApplyFilter();
  }catch(e){
    tbody.innerHTML='<tr><td colspan="11" style="padding:30px;text-align:center;color:#dc2626;">Error loading</td></tr>';
  }
  document.getElementById('partial-visit-view').style.display='none';
  document.getElementById('partial-list-section').style.display='block';
}

function partialApplyFilter(){
  const from=document.getElementById('partial-date-from').value;
  const to=document.getElementById('partial-date-to').value;
  const q=(document.getElementById('partial-search').value||'').toLowerCase();
  let filtered=partialAllVisits;
  if(from && !q) filtered=filtered.filter(v=>v.date>=from); // a search ignores the dates
  if(to && !q) filtered=filtered.filter(v=>v.date<=to);
  // the search itself is done by the server (name, patient no, phone, visit / invoice no, staff), see partialLoad
  partialRenderTable(filtered);
}

function partialRenderTable(list){
  const tbody=document.getElementById('partial-tbody');
  const pgEl=document.getElementById('partial-pagination');
  if(!list.length){
    tbody.innerHTML='<tr><td colspan="11" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-clock" style="font-size:20px;display:block;margin-bottom:8px;color:#7c3aed;"></i>No '+(partialMode==='deferred'?'debts':'partial payments')+' found.</td></tr>';
    pgEl.innerHTML='';return;
  }
  const totalPages=Math.ceil(list.length/partialPageSize);
  if(partialCurrentPage>totalPages) partialCurrentPage=totalPages;
  if(partialCurrentPage<1) partialCurrentPage=1;
  const start=(partialCurrentPage-1)*partialPageSize;
  const page=list.slice(start,start+partialPageSize);

  tbody.innerHTML=page.map((v,i)=>`<tr style="border-bottom:1px solid var(--gray-100);cursor:pointer;" onclick="partialShowVisit('${v.visit_id}')" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''">
    <td style="padding:10px 12px;color:var(--gray-500);font-size:12px;">${start+i+1}</td>
    <td style="padding:10px 12px;font-size:12px;">${iEsc(v.date)}</td>
    <td style="padding:10px 12px;font-weight:600;">${iEsc(v.patient_name)}<div style="font-size:11px;color:var(--gray-500);">${iEsc(v.patient_no)}</div></td>
    <td style="padding:10px 12px;font-family:monospace;font-size:12px;color:var(--primary-color);font-weight:600;">${iEsc(v.visit_no)}</td>
    <td style="padding:10px 12px;font-size:12px;">${v.insurance.toLowerCase()!=='self-pay'?`<span style="padding:3px 8px;border-radius:12px;font-size:11px;font-weight:600;background:#dbeafe;color:#1e40af;"><i class="fas fa-shield-alt" style="margin-right:3px;"></i>${iEsc(v.insurance)}</span>`:`<span style="padding:3px 8px;border-radius:12px;font-size:11px;background:#f3f4f6;color:#4b5563;">Self-pay</span>`}</td>
    <td style="padding:10px 12px;text-align:right;font-weight:600;">${v.total.toLocaleString()} RWF</td>
    <td style="padding:10px 12px;text-align:right;color:#16a34a;font-weight:600;">${v.paid.toLocaleString()} RWF</td>
    <td style="padding:10px 12px;text-align:right;color:#7c3aed;font-weight:600;">${v.deferred>0?v.deferred.toLocaleString()+' RWF':'—'}</td>
    <td style="padding:10px 12px;text-align:right;color:#dc2626;font-weight:700;">${v.balance.toLocaleString()} RWF</td>
    <td style="padding:10px 12px;font-size:12px;color:var(--gray-700);">${v.debt_info?`${iEsc(v.debt_info.by||'—')}<div style="font-size:11px;color:var(--gray-500);">${iEsc(v.debt_info.at)}</div><div style="font-size:11px;">${iEsc(v.debt_info.note||'')}</div>`:iEsc(v.created_by||'—')}</td>
    <td style="padding:10px 12px;text-align:center;"><button style="padding:5px 12px;background:#7c3aed;color:white;border:none;border-radius:6px;font-size:11px;cursor:pointer;font-weight:500;"><i class="fas fa-eye"></i> View</button></td>
  </tr>`).join('');

  if(totalPages<=1){pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">${list.length} visit${list.length!==1?'s':''}</span><div></div>`;return;}
  pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">Page ${partialCurrentPage} of ${totalPages} (${list.length} visits)</span>
    <div style="display:flex;gap:4px;">
      <button onclick="partialCurrentPage--;partialApplyFilter()" ${partialCurrentPage===1?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:white;border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-chevron-left"></i></button>
      <button onclick="partialCurrentPage++;partialApplyFilter()" ${partialCurrentPage===totalPages?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:white;border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-chevron-right"></i></button>
    </div>`;
}

function partialBackToList(){
  if(invFromList){ location.href=invListURL(); return; }
  document.getElementById('partial-visit-view').style.display='none';
  document.getElementById('partial-list-section').style.display='block';
}

async function partialShowVisit(visitId){
  const visit=partialAllVisits.find(v=>String(v.visit_id)===String(visitId));
  if(!visit) return;
  partialCurrentVisitData=visit;
  invRateBtnShow('partial-rate-btn',visit.visit_id,visit.invoices);
  document.getElementById('partial-list-section').style.display='none';
  document.getElementById('partial-visit-view').style.display='block';
  document.getElementById('partial-v-avatar').textContent=(visit.patient_name||'?').charAt(0).toUpperCase();
  document.getElementById('partial-v-name').textContent=visit.patient_name;
  document.getElementById('partial-v-info').textContent='Patient: '+visit.patient_no+' | Visit: '+visit.visit_no+' | Date: '+visit.date;

  const rawCompName = visit.insurance && visit.insurance.toLowerCase() !== 'self-pay' ? visit.insurance : '';
  const isVisitIns = Boolean(rawCompName);
  const firstCopay = visit.invoices && visit.invoices[0] ? parseFloat(visit.invoices[0].copayment_percentage ?? 100) : (isVisitIns ? 15 : 100);
  const coverPct = Math.max(0, 100 - firstCopay);

  const badgeEl = document.getElementById('partial-v-badge');
  if (badgeEl) {
    badgeEl.style.display = 'inline-flex';
    if (isVisitIns) {
      badgeEl.innerHTML = `<i class="fas fa-shield-alt" style="margin-right:4px;"></i> ${iEsc(rawCompName.toUpperCase())} (${coverPct}%) COPAY(${firstCopay}%)`;
    } else {
      badgeEl.innerHTML = `<i class="fas fa-user" style="margin-right:4px;"></i> SELF-PAY`;
    }
  }

  let grandTotal = 0;
  let totalInsShare = 0;
  let totalPatShare = 0;
  for (const inv of (visit.invoices || [])) {
    const invTotal = Math.round(parseFloat(inv.total || 0));
    const invCopay = parseFloat(inv.copayment_percentage ?? firstCopay);
    const invIsIns = (inv.payment_type || '').toLowerCase() === 'insurance' || (inv.payment_type || '').toLowerCase() === 'mixed';
    grandTotal += invTotal;
    if (invIsIns) {
      const pShare = calculatePatientShare(inv);
      totalPatShare += pShare;
      totalInsShare += Math.max(0, invTotal - pShare);
    } else {
      totalPatShare += invTotal;
    }
  }

  document.getElementById('partial-v-grand-total').textContent = Math.round(grandTotal).toLocaleString() + ' RWF';
  if (isVisitIns) {
    document.getElementById('partial-v-ins-block').style.display = 'block';
    document.getElementById('partial-v-ins-label').textContent = `Insurance (${coverPct}%)`;
    document.getElementById('partial-v-ins-total').textContent = Math.round(totalInsShare).toLocaleString() + ' RWF';
    document.getElementById('partial-v-copay-block').style.display = 'block';
    document.getElementById('partial-v-copay-label').textContent = `Patient Share (${firstCopay}%)`;
    document.getElementById('partial-v-copay-total').textContent = Math.round(totalPatShare).toLocaleString() + ' RWF';
  } else {
    document.getElementById('partial-v-ins-block').style.display = 'none';
    document.getElementById('partial-v-copay-block').style.display = 'none';
  }

  document.getElementById('partial-v-paid').textContent=visit.paid.toLocaleString()+' RWF';
  document.getElementById('partial-v-deferred').textContent=visit.deferred.toLocaleString()+' RWF';
  document.getElementById('partial-v-balance').textContent=visit.balance.toLocaleString()+' RWF';
  document.getElementById('partial-pay-btn').style.display=visit.balance>0?'inline-flex':'none';

  const container=document.getElementById('partial-visit-invoices');
  container.innerHTML='<div style="text-align:center;padding:20px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
  let html='';
  const _cs={last:null,any:(visit.invoices).some(x=>x.care==='hosp')};
  for(const inv of visit.invoices){
    if(inv.status==='cancelled') continue;
    const isPaid = (inv.status === 'paid');
    const _total=Math.round(parseFloat(inv.total||0));
    const _copay=parseFloat(inv.copayment_percentage??100);
    const _patientShare=calculatePatientShare(inv);
    // Use payment_records as source of truth
    const _payRecords=inv.payment_records||[];
    const _completedPaid=_payRecords.filter(r=>r.status==='completed').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
    const _writtenOff=_payRecords.filter(r=>r.status==='written_off').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
    const _paidByRecords=_completedPaid+_writtenOff;
    const _unpaid=Math.round(parseFloat(inv.unpaid_amount||0));
    const _paidAmt=_payRecords.length ? _completedPaid : Math.round(parseFloat(inv.paid_amount||0));
    const _deferredAmt=_payRecords.length ? _writtenOff : Math.round(parseFloat(inv.writtenoff_amount||0));
    const _debt=Math.round(parseFloat(inv.debt_amount||0));
    let _patientDue=Math.max(0,_patientShare - (_payRecords.length ? _paidByRecords : (_paidAmt+_deferredAmt)) - partialDebtOut(inv));
    if (isPaid || _patientDue <= 1.05) {
      _patientDue = 0;
    }

    let items=inv._items||[];
    if(!items.length){
      try{const r=await fetch(partialBillAPI+'&id='+inv.id);const j=await r.json();if(j.success&&j.data&&j.data.items)items=j.data.items;}catch(e){}
    }
    const total=_total;
    const unpaidAmt=_unpaid + _deferredAmt;
    const copayPct=_copay;
    const patientShare=_patientShare;
    const totalPaidByPatient=_paidAmt;
    const patientDue=_patientDue;
    const isIns=invHasInsurer(inv);
    const insurancePays=isIns?Math.max(0,total-patientShare):0;
    const payRecords=_payRecords;
    const statusColors={issued:'#fef3c7',partial:'#dbeafe',paid:'#dcfce7',draft:'#f3f4f6'};
    const statusText={issued:'#92400e',partial:'#1e40af',paid:'#166534',draft:'#6b7280'};
    const computedStatus = (isPaid || (_patientDue <= 0 && total > 0)) ? 'paid' : (_paidAmt > 0 ? 'partial' : (_deferredAmt > 0 || _unpaid > 0 ? 'partial' : (inv.status || 'issued')));

    // Payment breakdown
    const completed=payRecords.filter(r=>r.status==='completed');
    const writtenOff=payRecords.filter(r=>r.status==='written_off');
    const pending=payRecords.filter(r=>r.status==='pending');
    let breakdown='';
    if(completed.length||writtenOff.length||pending.length){
      breakdown+=`<div style="margin:0 12px 12px;padding:10px 12px;background:#f8fafc;border-radius:6px;border:1px solid var(--gray-200);">
        <div style="font-size:11px;font-weight:700;color:var(--gray-600);text-transform:uppercase;margin-bottom:6px;">Payment Breakdown</div>`;
      completed.forEach(r=>{
        breakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:3px 0;">
          <span><i class="fas fa-check-circle" style="color:#16a34a;margin-right:4px;"></i>${parseFloat(r.amount_paid)<0?'<strong style="color:#7c3aed">Refund</strong> ':''}${(r.payment_method||'cash').replace(/_/g,' ')} ${r.payment_date?'('+r.payment_date+')':''} ${r.receipt_number?'— '+r.receipt_number:''}</span>
          <span style="font-weight:600;color:#16a34a;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;
      });
      writtenOff.forEach(r=>{
        breakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:4px 6px;background:#fef2f2;border-radius:4px;margin-top:2px;">
          <span><i class="fas fa-times-circle" style="color:#dc2626;margin-right:4px;"></i><strong>Written off / Deferred</strong> ${r.payment_date?'('+r.payment_date+')':''}</span>
          <span style="font-weight:600;color:#dc2626;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;
      });
      pending.forEach(r=>{
        breakdown+=`<div style="display:flex;justify-content:space-between;font-size:12px;padding:3px 0;background:#faf5ff;border-radius:4px;padding:4px 6px;margin-top:2px;">
          <span><i class="fas fa-clock" style="color:#7c3aed;margin-right:4px;"></i><strong>Pending</strong> ${r.payment_date?'('+r.payment_date+')':''}</span>
          <span style="font-weight:600;color:#7c3aed;">${parseFloat(r.amount_paid).toLocaleString()} RWF</span></div>`;
      });
      if(patientDue>0){
        breakdown+=`<div style="border-top:1px solid var(--gray-200);margin-top:6px;padding-top:6px;display:flex;justify-content:space-between;font-size:12px;font-weight:700;">
          <span>Patient Balance Due</span><span style="color:#dc2626;">${patientDue.toLocaleString()} RWF</span></div>`;
      }
      breakdown+=`</div>`;
    }

    const coverPct = Math.max(0, 100 - copayPct);
    const insBadgeText = isIns 
      ? `${(inv.company_name || "Insurance").toUpperCase()}${+inv.beri_share > 0 ? "" : ` (${coverPct}%) COPAY(${copayPct}%)`}` 
      : 'SELF-PAY';

    let totalInsCovers = 0;
    let totalPatientPays = 0;
    const hasExplicitOverrides = items && items.some(it => parseInt(it.apply_insurance || 0) > 0 || parseFloat(it.insurance_price || 0) > 0);

    const itemRows = invMergeLines(items).map(it => {
      const shares = calcInvoiceItemShares(it, isIns, copayPct, hasExplicitOverrides);
      totalInsCovers += shares.insShare;
      totalPatientPays += shares.patShare;

      if (isIns) {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invSrcBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;color:#059669;font-weight:600;background:#f0fdf4;">${shares.insShare.toLocaleString()} RWF</td>
          <td style="padding:8px 12px;text-align:right;color:#2563eb;font-weight:600;background:#eff6ff;">${Math.round(shares.patShare).toLocaleString()} RWF</td>
        </tr>`;
      } else {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invSrcBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
        </tr>`;
      }
    }).join('');

    if (computedStatus === 'paid' && Math.abs(totalPatientPays - totalPaidByPatient) <= 1.05) {
      totalPatientPays = totalPaidByPatient;
    }

    html+=invCareHdr(inv,_cs)+`<div style="border:1px solid var(--gray-200);border-radius:10px;margin-bottom:16px;overflow:hidden;">
      <div style="background:var(--gray-50);padding:12px 16px;display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid var(--gray-200);flex-wrap:wrap;gap:12px;">
        <div>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <span style="font-weight:700;font-size:14px;color:#7c3aed;">${iEsc(inv.invoice_no)}</span>
            <span style="padding:3px 8px;border-radius:8px;font-size:10px;font-weight:600;background:${statusColors[computedStatus]||'#f3f4f6'};color:${statusText[computedStatus]||'#6b7280'};margin-left:6px;">${(computedStatus).toUpperCase()}</span>
            <span style="padding:3px 8px;border-radius:6px;font-size:11px;font-weight:700;background:${isIns?'#dbeafe':'#f3f4f6'};color:${isIns?'#1e40af':'#374151'};"><i class="${isIns?'fas fa-shield-alt':'fas fa-user'}"></i> ${iEsc(insBadgeText)}</span>
            <button onclick="invPrintSingleProforma('${inv.id}')" style="padding:3px 9px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="Print Proforma for this invoice"><i class="fas fa-print"></i> Proforma</button>
            <button onclick="invOpenAuditLogModal('${inv.id}')" style="padding:3px 9px;background:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="View Invoice Edit History &amp; Audit Trail"><i class="fas fa-history"></i> Logs</button>
            ${invRevertBtn(inv, items)}
          </div>
          <div style="font-size:11px;color:var(--gray-600);margin-top:6px;display:flex;gap:14px;flex-wrap:wrap;align-items:center;">
            <span><i class="fas fa-user-edit" style="color:#7c3aed;"></i> Created by: <strong style="color:var(--gray-800);">${iEsc(inv.created_by_name || 'Staff / System')}</strong></span>
            ${(inv.payment_received_by_name || inv.received_by_name) ? `<span><i class="fas fa-user-check" style="color:#16a34a;"></i> Payment Received by: <strong style="color:#166534;">${iEsc(inv.payment_received_by_name || inv.received_by_name)}</strong></span>` : ''}
            ${inv.created_at ? `<span style="color:var(--gray-400);"><i class="far fa-clock"></i> ${iEsc(inv.created_at.substring(0,16))}</span>` : ''}
          </div>
        </div>
        <div style="text-align:right;font-size:12px;min-width:200px;">
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:var(--gray-500);">Invoice total:</span>
            <span style="font-weight:600;">${total.toLocaleString()} RWF</span>
          </div>
          ${isIns?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#059669;font-weight:500;">Insurance covers${invPct(inv,coverPct)}:</span>
            <span style="color:#059669;font-weight:600;">${Math.round(totalInsCovers).toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#2563eb;font-weight:500;">Patient share${isIns?invPct(inv,copayPct):''}:</span>
            <span style="font-weight:600;color:#2563eb;">${Math.round(totalPatientPays).toLocaleString()} RWF</span>
          </div>
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#16a34a;"><i class="fas fa-check-circle"></i> Paid so far:</span>
            <span style="font-weight:600;color:#16a34a;">${totalPaidByPatient.toLocaleString()} RWF</span>
          </div>
          ${unpaidAmt>0?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#7c3aed;"><i class="fas fa-clock"></i> Deferred:</span>
            <span style="font-weight:600;color:#7c3aed;">${unpaidAmt.toLocaleString()} RWF</span>
          </div>`:''}
          ${_debt>0?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#a21caf;"><i class="fas fa-hand-holding-usd"></i> In Debt${inv.debt_note?' ('+iEsc(inv.debt_note)+')':''}:</span>
            <span style="font-weight:600;color:#a21caf;">${_debt.toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;border-top:1px solid var(--gray-200);padding-top:4px;margin-top:2px;">
            <span style="font-weight:700;color:${patientDue>0?'#dc2626':'#16a34a'};">Still owed:</span>
            <span style="font-weight:700;color:${patientDue>0?'#dc2626':'#16a34a'};">${patientDue>0 ? patientDue.toLocaleString()+' RWF' : '0 RWF (Settled)'}</span>
          </div>
          ${invSurplusRow(inv)}
        </div>
      </div>
      <table style="width:100%;border-collapse:collapse;font-size:12px;">
        <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
          <th style="padding:8px 12px;text-align:left;font-weight:600;color:var(--gray-600);">Description</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:90px;">Category</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:50px;">Qty</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Unit Price</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Total</th>
          ${isIns?`<th style="padding:8px 12px;text-align:right;font-weight:600;color:#059669;background:#f0fdf4;width:130px;">Insurance${invPct(inv,coverPct)}</th><th style="padding:8px 12px;text-align:right;font-weight:600;color:#2563eb;background:#eff6ff;width:120px;">Patient${invPct(inv,copayPct)}</th>`:''}
        </tr></thead>
        <tbody>${items.length?itemRows:`<tr><td colspan="${isIns?7:5}" style="padding:12px;text-align:center;color:var(--gray-400);">No items</td></tr>`}</tbody>
        <tfoot><tr style="border-top:2px solid var(--gray-200);background:var(--gray-50);font-weight:700;">
          <td colspan="4" style="padding:8px 12px;">Total</td>
          <td style="padding:8px 12px;text-align:right;">${total.toLocaleString()} RWF</td>
          ${isIns?`<td style="padding:8px 12px;text-align:right;color:#059669;background:#f0fdf4;">${Math.round(totalInsCovers).toLocaleString()} RWF</td><td style="padding:8px 12px;text-align:right;color:#2563eb;background:#eff6ff;">${Math.round(totalPatientPays).toLocaleString()} RWF</td>`:''}
        </tr></tfoot>
      </table>
      ${breakdown}
    </div>`;
  }
  container.innerHTML=html||'<p style="text-align:center;color:var(--gray-400);">No invoice details.</p>';
  window.scrollTo({top:0,behavior:'smooth'});
}

async function partialPayNow(){
  if(!partialCurrentVisitData||partialCurrentVisitData.balance<=0) return;
  // Reuse the same payment modal logic from pending tab — wire it to partialCurrentVisitData
  invCurrentVisitData = {
    visit_id: partialCurrentVisitData.visit_id,
    visit_no: partialCurrentVisitData.visit_no,
    patient_name: partialCurrentVisitData.patient_name,
    patient_no: partialCurrentVisitData.patient_no,
    age: partialCurrentVisitData.age,
    insurance: partialCurrentVisitData.insurance,
    created_by_name: [...(partialCurrentVisitData.created_by_set||[])].join(', '),
    total: partialCurrentVisitData.balance,
    invoices: partialCurrentVisitData.invoices.filter(i=>{
      if(i.status === 'cancelled') return false;
      const total=Math.round(parseFloat(i.total||0));
      const copay=parseFloat(i.copayment_percentage??100);
      const patientShare=calculatePatientShare(i);
      const payRecords=i.payment_records||[];
      const completedPaid=payRecords.filter(r=>r.status==='completed').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
      const writtenOffPaid=payRecords.filter(r=>r.status==='written_off').reduce((s,r)=>s+Math.round(parseFloat(r.amount_paid||0)),0);
      const paidAmt=payRecords.length ? (completedPaid + writtenOffPaid) : (Math.round(parseFloat(i.paid_amount||0)) + Math.round(parseFloat(i.writtenoff_amount||0)));
      return Math.max(0, patientShare - paidAmt - partialDebtOut(i)) > 0;
    })
  };
  await invPayAll();
}

invOpenFromList(partialLoad, ()=>partialAllVisits, partialShowVisit, 'partial-search', ['partial-date-from','partial-date-to']);
</script>

<?php elseif ($subModule == 'paid'): ?>
<div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
  <!-- List Section -->
  <div id="paid-list-section">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-check-circle" style="color:#16a34a;"></i> Paid Invoices — Grouped by Visit</h3>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <?php invMonthSelect('paid'); ?>
        <input type="date" id="paid-date-from" onchange="paidCurrentPage=1;paidLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <span style="font-size:12px;color:var(--gray-400);">to</span>
        <input type="date" id="paid-date-to" onchange="paidCurrentPage=1;paidLoad()" style="padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">
        <input type="text" id="paid-search" placeholder="Search visit no, patient (all dates)..." oninput="paidSearchDebounce()" style="padding:8px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;width:200px;">
        <button onclick="paidLoad()" style="padding:8px 14px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;cursor:pointer;font-size:12px;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
      </div>
    </div>
    <div id="paid-totals" style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;"></div>
    <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
      <table style="width:100%;border-collapse:collapse;font-size:13px;">
        <thead><tr style="background:var(--gray-50);">
          <th style="padding:10px 12px;text-align:left;">#</th>
          <th style="padding:10px 12px;text-align:left;">Date</th>
          <th style="padding:10px 12px;text-align:left;">Patient</th>
          <th style="padding:10px 12px;text-align:left;">Patient No</th>
          <th style="padding:10px 12px;text-align:left;">Visit No</th>
          <th style="padding:10px 12px;text-align:left;">Age</th>
          <th style="padding:10px 12px;text-align:left;">Insurance</th>
          <th style="padding:10px 12px;text-align:center;">Invoices</th>
          <th style="padding:10px 12px;text-align:right;">Patient Share</th>
          <th style="padding:10px 12px;text-align:right;">Insurance Share</th>
          <th style="padding:10px 12px;text-align:right;">Total</th>
          <th style="padding:10px 12px;text-align:left;">Received By</th>
          <th style="padding:10px 12px;text-align:center;">Action</th>
        </tr></thead>
        <tbody id="paid-tbody"><tr><td colspan="13" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
      </table>
    </div>
    <div id="paid-pagination" style="display:flex;justify-content:space-between;align-items:center;padding:12px 0;"></div>
  </div>

  <!-- Visit Detail View (hidden until click) -->
  <div id="paid-visit-view" style="display:none;">
    <div style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;">
      <button onclick="paidBackToList()" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;"><i class="fas fa-arrow-left"></i> Back to List</button>
      <button id="paid-rate-btn" onclick="invRateOpen()" title="Change the % the insurance pays for everything of this visit" style="padding:10px 18px;background:#4338ca;color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;display:none;margin-left:auto;margin-right:8px;align-items:center;gap:6px;"><i class="fas fa-percent"></i> Change rate</button>
      <button id="paid-download-btn" onclick="paidDownloadGrouped()" style="padding:10px 20px;background:var(--primary-color);color:white;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;"><i class="fas fa-eye"></i> Preview & Download</button>
    </div>
    <div style="background:linear-gradient(135deg,#16a34a,#059669);border-radius:10px;padding:18px 24px;color:white;margin-bottom:20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
      <div style="width:46px;height:46px;background:rgba(255,255,255,0.2);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;" id="paid-v-avatar">?</div>
      <div style="flex:1;min-width:180px;">
        <div style="font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span id="paid-v-name">—</span>
          <span id="paid-v-badge" style="display:none;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;background:rgba(255,255,255,0.25);color:white;"></span>
        </div>
        <div style="font-size:12px;opacity:0.9;margin-top:4px;" id="paid-v-info">—</div>
      </div>
      <div style="display:flex;gap:20px;flex-wrap:wrap;text-align:right;">
        <div><div style="font-size:11px;opacity:0.8;">Grand Total</div><div style="font-size:18px;font-weight:700;" id="paid-v-total">—</div></div>
        <div><div style="font-size:11px;opacity:0.8;">Patient Share</div><div style="font-size:18px;font-weight:700;color:#bfdbfe;" id="paid-v-patient-share">—</div></div>
        <div id="paid-v-ins-block" style="display:none;"><div style="font-size:11px;opacity:0.8;">Insurance Share</div><div style="font-size:18px;font-weight:700;color:#ddd6fe;" id="paid-v-ins-share">—</div></div>
        <div><div style="font-size:11px;opacity:0.8;">Collected from Patient</div><div style="font-size:18px;font-weight:700;color:#bbf7d0;" id="paid-v-collected">—</div></div>
      </div>
    </div>
    <div id="paid-visit-invoices"></div>
  </div>
</div>
<script>
let paidAllVisits=[];
let paidCurrentPage=1;
const paidPageSize=20;
let paidSearchTimer;
let paidCurrentVisitData=null;

(function(){
  invToday('paid-date-from','paid-date-to');
})();

function paidSearchDebounce(){clearTimeout(paidSearchTimer);paidSearchTimer=setTimeout(()=>{paidCurrentPage=1;paidLoad();},400);} // reload: the server searches all dates

async function paidLoad(){
  const tbody=document.getElementById('paid-tbody');
  tbody.innerHTML='<tr><td colspan="13" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i></td></tr>';
  try{
    const from=document.getElementById('paid-date-from').value;
    const to=document.getElementById('paid-date-to').value;
    let paidUrl='<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&status=paid'+invCareQS();
    const pdq=(document.getElementById('paid-search').value||'').trim();
    if(pdq) paidUrl+='&search='+encodeURIComponent(pdq); // a search looks through every date
    else {
      if(from) paidUrl+='&date_from='+encodeURIComponent(from);
      if(to)   paidUrl+='&date_to='+encodeURIComponent(to);
    }
    const r=await fetch(paidUrl);
    const j=await r.json();
    if(pdq!==(document.getElementById('paid-search').value||'').trim()) return; // typed on meanwhile: a newer load follows
    // paid invoices always list here, even when the visit still has unpaid ones in Pending
    const invoices=j.data||[];
    const grouped={};
    invoices.forEach(inv=>{
      const key=inv.visit_id||inv.id;
      const payType=(inv.payment_type||inv.visit_payment_type||'self_pay').toLowerCase();
      const isIns=payType==='insurance'||payType==='mixed';
      const copayVal=inv.copayment_percentage!==undefined&&inv.copayment_percentage!==null?parseFloat(inv.copayment_percentage):null;
      const insName=isIns?(inv.company_name||'Insurance')+(copayVal!==null?' ('+copayVal+'% Copay)':''):'Self-pay';
      if(!grouped[key]) {
        grouped[key]={
          visit_id:inv.visit_id,
          visit_no:inv.visit_no||'—',
          patient_name:(inv.first_name||'')+' '+(inv.last_name||''),
          patient_no:inv.patient_no||'',
          patient_id:inv.patient_id,
          patient_phone:inv.patient_phone||inv.phone||'',
          date:(inv.visit_date||'').substring(0,10),
          age:calcAge(inv.date_of_birth),
          insurance:insName,
          invoices:[],
          total:0,
          patient_paid:0,
          collected:0,
          insurance_owes:0,
          received_by_set:new Set(),
          created_by_set:new Set()
        };
      }
      grouped[key].invoices.push(inv);
      const rec = (inv.payment_received_by_name || inv.received_by_name || '').trim();
      if(rec) grouped[key].received_by_set.add(rec);
      const cre = (inv.created_by_name || '').trim();
      if(cre) grouped[key].created_by_set.add(cre);

      const invTotal=Math.round(parseFloat(inv.total||0));
      const copay=parseFloat(inv.copayment_percentage??100);
      const paidAmt=Math.round(parseFloat(inv.paid_amount||0));
      let patAmt=calculatePatientShare(inv);
      if (Math.abs(patAmt - paidAmt) <= 1.05 && paidAmt > 0) {
        patAmt = paidAmt;
      }
      const insAmt=isIns?Math.max(0, invTotal - patAmt):0;
      grouped[key].total+=invTotal;
      grouped[key].patient_paid+=patAmt;
      grouped[key].collected+=paidAmt;
      grouped[key].rate_due=(grouped[key].rate_due||0)+Math.round(parseFloat(inv.rate_due||0));   // rate changed after payment: still to collect
      grouped[key].insurance_owes+=insAmt;
      const d=(inv.visit_date||'').substring(0,10);
      if(d&&(!grouped[key].date||d>grouped[key].date)) grouped[key].date=d;
    });

    Object.values(grouped).forEach(v => {
      v.received_by = v.received_by_set && v.received_by_set.size > 0
        ? Array.from(v.received_by_set).join(', ')
        : '—';
      v.created_by = v.created_by_set && v.created_by_set.size > 0
        ? Array.from(v.created_by_set).join(', ')
        : '—';
    });

    paidAllVisits=Object.values(grouped).sort((a,b)=>(b.date||'').localeCompare(a.date||''));
    paidApplyFilter();
  }catch(e){tbody.innerHTML='<tr><td colspan="13" style="padding:30px;text-align:center;color:#dc2626;">Error loading</td></tr>';}
  document.getElementById('paid-visit-view').style.display='none';
  document.getElementById('paid-list-section').style.display='block';
}

function paidApplyFilter(){
  const filtered=paidAllVisits; // date range and search already applied by the server (a search covers every date)
  paidRenderTable(filtered);
}

function paidGoPage(p){paidCurrentPage=p;paidApplyFilter();}

function paidRenderTable(list){
  invCard('paid-totals',[['Total amount',list.reduce((a,v)=>a+v.total,0),'#065f46'],['Patient paid',list.reduce((a,v)=>a+v.patient_paid-(v.rate_due||0),0),'#2563eb'],['Insurance share',list.reduce((a,v)=>a+(v.insurance_owes||0),0),'#7c3aed'],...(list.some(v=>v.rate_due>0)?[['Owed after rate change',list.reduce((a,v)=>a+(v.rate_due||0),0),'#c2410c']]:[])]);
  const tbody=document.getElementById('paid-tbody');
  const pgEl=document.getElementById('paid-pagination');
  if(!list.length){tbody.innerHTML='<tr><td colspan="13" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-receipt" style="font-size:20px;display:block;margin-bottom:8px;"></i>No paid invoices found for this period.</td></tr>';pgEl.innerHTML='';return;}
  const totalPages=Math.ceil(list.length/paidPageSize);
  if(paidCurrentPage>totalPages)paidCurrentPage=totalPages;
  if(paidCurrentPage<1)paidCurrentPage=1;
  const start=(paidCurrentPage-1)*paidPageSize;
  const page=list.slice(start,start+paidPageSize);
  tbody.innerHTML=page.map((v,i)=>`<tr style="border-bottom:1px solid var(--gray-100);cursor:pointer;" onclick="paidShowVisit('${v.visit_id||v.invoices[0].id}')" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''">
    <td style="padding:10px 12px;color:var(--gray-500);font-size:12px;">${start+i+1}</td>
    <td style="padding:10px 12px;font-size:12px;">${iEsc(v.date)}</td>
    <td style="padding:10px 12px;font-weight:600;">${iEsc(v.patient_name)}</td>
    <td style="padding:10px 12px;font-family:monospace;font-size:12px;color:var(--gray-500);">${iEsc(v.patient_no)}</td>
    <td style="padding:10px 12px;font-family:monospace;font-size:12px;color:var(--primary-color);font-weight:600;">${iEsc(v.visit_no)}</td>
    <td style="padding:10px 12px;font-size:12px;">${iEsc(v.age||'—')}</td>
    <td style="padding:10px 12px;font-size:12px;">${v.insurance.toLowerCase()!=='self-pay'?`<span style="padding:3px 8px;border-radius:12px;font-size:11px;font-weight:600;background:#dbeafe;color:#1e40af;"><i class="fas fa-shield-alt" style="margin-right:3px;"></i>${iEsc(v.insurance)}</span>`:`<span style="padding:3px 8px;border-radius:12px;font-size:11px;background:#f3f4f6;color:#4b5563;">Self-pay</span>`}</td>
    <td style="padding:10px 12px;text-align:center;"><span style="background:#d1fae5;color:#065f46;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;">${v.invoices.length}</span></td>
    <td style="padding:10px 12px;text-align:right;font-weight:600;color:#2563eb;">${v.patient_paid.toLocaleString()} RWF${v.rate_due>0?`<div style="font-size:11px;font-weight:700;color:#c2410c;" title="The insurance rate was changed after payment">owes ${v.rate_due.toLocaleString()}</div>`:''}</td>
    <td style="padding:10px 12px;text-align:right;font-weight:600;color:${v.insurance_owes>0?'#7c3aed':'var(--gray-400)'};">${v.insurance_owes>0?v.insurance_owes.toLocaleString()+' RWF':'—'}</td>
    <td style="padding:10px 12px;text-align:right;font-weight:700;color:#065f46;">${v.total.toLocaleString()} RWF</td>
    <td style="padding:10px 12px;font-size:12px;color:#166534;font-weight:500;">
      <div><i class="fas fa-user-check" style="color:#16a34a;margin-right:4px;font-size:11px;"></i>${iEsc(v.received_by||'—')}</div>
    </td>
    <td style="padding:10px 12px;text-align:center;"><button style="padding:5px 12px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:11px;cursor:pointer;font-weight:500;"><i class="fas fa-eye"></i> View</button></td>
  </tr>`).join('');
  if(totalPages<=1){pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">${list.length} visit${list.length!==1?'s':''}</span><div></div>`;return;}
  let btns=`<button onclick="paidGoPage(${paidCurrentPage-1})" ${paidCurrentPage===1?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:${paidCurrentPage===1?'var(--gray-100)':'white'};border-radius:6px;cursor:${paidCurrentPage===1?'not-allowed':'pointer'};font-size:12px;"><i class="fas fa-chevron-left"></i></button>`;
  let sp=Math.max(1,paidCurrentPage-3),ep=Math.min(totalPages,sp+6);if(ep-sp<6)sp=Math.max(1,ep-6);
  for(let p=sp;p<=ep;p++){const a=p===paidCurrentPage;btns+=`<button onclick="paidGoPage(${p})" style="padding:6px 10px;border:1px solid ${a?'var(--primary-color)':'var(--gray-200)'};background:${a?'var(--primary-color)':'white'};color:${a?'white':'var(--gray-700)'};border-radius:6px;cursor:pointer;font-size:12px;font-weight:${a?'600':'400'};">${p}</button>`;}
  btns+=`<button onclick="paidGoPage(${paidCurrentPage+1})" ${paidCurrentPage===totalPages?'disabled':''} style="padding:6px 12px;border:1px solid var(--gray-200);background:${paidCurrentPage===totalPages?'var(--gray-100)':'white'};border-radius:6px;cursor:${paidCurrentPage===totalPages?'not-allowed':'pointer'};font-size:12px;"><i class="fas fa-chevron-right"></i></button>`;
  pgEl.innerHTML=`<span style="font-size:12px;color:var(--gray-500);">Page ${paidCurrentPage} of ${totalPages} (${list.length} visits)</span><div style="display:flex;gap:4px;">${btns}</div>`;
}

function paidBackToList(){
  if(invFromList){ location.href=invListURL(); return; }
  document.getElementById('paid-visit-view').style.display='none';
  document.getElementById('paid-list-section').style.display='block';
}

async function paidShowVisit(visitId){
  // visit_id first: an invoice id can equal another visit's id (invoice 213 belongs to visit 110, visit 213 is someone else)
  const visit=paidAllVisits.find(v=>String(v.visit_id)===String(visitId))||paidAllVisits.find(v=>!v.visit_id&&v.invoices.some(i=>String(i.id)===String(visitId)));
  if(!visit)return;
  paidCurrentVisitData=visit;
  invRateBtnShow('paid-rate-btn',visit.visit_id,visit.invoices);
  document.getElementById('paid-list-section').style.display='none';
  document.getElementById('paid-visit-view').style.display='block';
  document.getElementById('paid-v-avatar').textContent=(visit.patient_name||'?').charAt(0).toUpperCase();
  document.getElementById('paid-v-name').textContent=visit.patient_name;
  document.getElementById('paid-v-info').textContent='Patient: '+visit.patient_no+' | Visit: '+visit.visit_no+' | Date: '+visit.date+' | Created by: '+(visit.created_by||'—')+' | Received by: '+(visit.received_by||'—');
  
  const rawCompName = visit.insurance && visit.insurance.toLowerCase() !== 'self-pay' ? visit.insurance : '';
  const isVisitIns = Boolean(rawCompName);
  const firstCopay = visit.invoices && visit.invoices[0] ? parseFloat(visit.invoices[0].copayment_percentage ?? 100) : (isVisitIns ? 15 : 100);
  const coverPct = Math.max(0, 100 - firstCopay);

  const badgeEl = document.getElementById('paid-v-badge');
  if (badgeEl) {
    badgeEl.style.display = 'inline-flex';
    if (isVisitIns) {
      badgeEl.innerHTML = `<i class="fas fa-shield-alt" style="margin-right:4px;"></i> ${iEsc(rawCompName.toUpperCase())} (${coverPct}%) COPAY(${firstCopay}%)`;
    } else {
      badgeEl.innerHTML = `<i class="fas fa-user" style="margin-right:4px;"></i> SELF-PAY`;
    }
  }

  document.getElementById('paid-v-total').textContent=visit.total.toLocaleString()+' RWF';
  document.getElementById('paid-v-patient-share').textContent=visit.patient_paid.toLocaleString()+' RWF';
  document.getElementById('paid-v-collected').textContent=(visit.collected !== undefined && visit.collected > 0 ? visit.collected : visit.patient_paid).toLocaleString()+' RWF';
  const insBlock=document.getElementById('paid-v-ins-block');
  if(visit.insurance_owes>0){
    document.getElementById('paid-v-ins-share').textContent=visit.insurance_owes.toLocaleString()+' RWF';
    insBlock.style.display='block';
  } else {
    insBlock.style.display='none';
  }
  const container=document.getElementById('paid-visit-invoices');
  container.innerHTML='<div style="text-align:center;padding:20px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
  let html='';
  const _cs={last:null,any:(visit.invoices).some(x=>x.care==='hosp')};
  // Exams / services added after payment land on a new unpaid invoice: list those first, in red, so they stand out from the paid ones
  let unpaidInvs=[];
  if(visit.visit_id){
    try{const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&visit_id='+encodeURIComponent(visit.visit_id)+'&status=pending');const j=await r.json();if(j.success&&Array.isArray(j.data))unpaidInvs=j.data;}catch(e){}
  }
  if(unpaidInvs.length){
    html+=`<div style="margin-bottom:14px;padding:10px 14px;background:#fef2f2;border:1px solid #fca5a5;border-left:5px solid #dc2626;border-radius:8px;font-size:13px;color:#991b1b;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
      <span><i class="fas fa-exclamation-triangle"></i> <strong>${unpaidInvs.length} new unpaid invoice${unpaidInvs.length>1?'s':''}</strong> added to this visit after payment (shown in red below).</span>
      <a href="${invListURL()}&q=${encodeURIComponent(visit.visit_no||'')}&open=${encodeURIComponent(visit.visit_id)}" style="padding:5px 12px;background:#dc2626;color:#fff;border-radius:6px;font-size:12px;font-weight:700;text-decoration:none;"><i class="fas fa-money-bill"></i> Collect payment</a>
    </div>`;
  }
  const _grp={};
  for(const inv of [...visit.invoices, ...unpaidInvs.map(x=>Object.assign(x,{_unpaid:true}))]){ // paid first, the new ones after them in the same category card
    const unpaidCard=!!inv._unpaid;
    let items=[];
    try{const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&id='+inv.id);const j=await r.json();if(j.success&&j.data&&j.data.items)items=j.data.items;}catch(e){}
    const total=Math.round(parseFloat(inv.total||0)),paid=Math.round(parseFloat(inv.paid_amount||0));
    const method=(inv.payment_method||'cash').replace(/_/g,' ');
    const receivedBy = inv.payment_received_by_name || inv.received_by_name || inv.created_by_name || '—';
    const isIns = invHasInsurer(inv);
    const copayPct = parseFloat(inv.copayment_percentage ?? (isIns ? 10 : 100));
    const coverPct = Math.max(0, 100 - copayPct);
    const insBadgeText = isIns 
      ? `${(inv.company_name || "Insurance").toUpperCase()}${+inv.beri_share > 0 ? "" : ` (${coverPct}%) COPAY(${copayPct}%)`}` 
      : 'SELF-PAY';

    let totalInsCovers = 0;
    let totalPatientPays = 0;
    const hasExplicitOverrides = items && items.some(it => parseInt(it.apply_insurance || 0) > 0 || parseFloat(it.insurance_price || 0) > 0);

    const itemRows = invMergeLines(items).map(it => {
      const shares = calcInvoiceItemShares(it, isIns, copayPct, hasExplicitOverrides);
      totalInsCovers += shares.insShare;
      totalPatientPays += shares.patShare;

      if (isIns) {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invPrivBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;color:#059669;font-weight:600;background:#f0fdf4;">${shares.insShare.toLocaleString()} RWF</td>
          <td style="padding:8px 12px;text-align:right;color:#2563eb;font-weight:600;background:#eff6ff;">${Math.round(shares.patShare).toLocaleString()} RWF</td>
        </tr>`;
      } else {
        return `<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:8px 12px;">
            <div style="font-weight:500;">${iEsc(it.description)}${invPrivBtn(it,inv)}</div>
            ${it.service_code ? `<span style="font-size:10px;color:var(--gray-400);font-family:monospace;">${iEsc(it.service_code)}</span>` : ''}
          </td>
          <td style="padding:8px 12px;text-align:center;"><span style="padding:1px 6px;border-radius:8px;font-size:10px;background:#f3e8ff;color:#6b21a8;">${iEsc(it.category||'—')}</span></td>
          <td style="padding:8px 12px;text-align:center;">${shares.qty}</td>
          <td style="padding:8px 12px;text-align:right;">${shares.unitPrice.toLocaleString()}</td>
          <td style="padding:8px 12px;text-align:right;font-weight:600;">${shares.lineTotal.toLocaleString()}</td>
        </tr>`;
      }
    }).join('');

    if (paid > 0 && Math.abs(totalPatientPays - paid) <= 1.05) {
      totalPatientPays = paid;
    }
    const owed = unpaidCard ? Math.max(0, Math.round(totalPatientPays - paid)) : 0;
    const _kind = unpaidCard?'new':'paid', _ss = invSecStyle(_kind);
    const rowsHtml = invTintRows(itemRows,_kind);

    invGroupAdd(_grp, invCatKey(items), {total, ins:totalInsCovers, pat:totalPatientPays, paid, due:unpaidCard?owed:Math.round(parseFloat(inv.rate_due||0)), isNew:unpaidCard, isIns, html:`<div style="box-shadow:inset 5px 0 0 ${_ss.stripe};">
      <div style="background:${_ss.bg};padding:12px 16px 12px 20px;display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid ${_ss.bd};flex-wrap:wrap;gap:8px;">
        <div>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <span style="font-weight:700;font-size:14px;color:${unpaidCard?'#b91c1c':'var(--primary-color)'};">${iEsc(inv.invoice_no)}</span>
            ${invCareTag(inv,_cs)}
            ${unpaidCard
              ? `<span style="padding:3px 8px;border-radius:8px;font-size:10px;font-weight:700;background:#dc2626;color:#fff;"><i class="fas fa-plus-circle"></i> NEW — NOT PAID</span>`
              : `<span style="padding:3px 8px;border-radius:8px;font-size:10px;font-weight:600;background:#dcfce7;color:#166534;">PAID</span>
            <span style="padding:2px 6px;border-radius:6px;font-size:10px;background:#f3f4f6;color:#374151;">${method}</span>`}
            <span style="padding:3px 8px;border-radius:6px;font-size:11px;font-weight:700;background:${isIns?'#dbeafe':'#f3f4f6'};color:${isIns?'#1e40af':'#374151'};"><i class="${isIns?'fas fa-shield-alt':'fas fa-user'}"></i> ${iEsc(insBadgeText)}</span>
            <button onclick="invOpenAuditLogModal('${inv.id}')" style="padding:3px 9px;background:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;margin-left:4px;" title="View Invoice Edit History &amp; Audit Trail"><i class="fas fa-history"></i> Logs</button>
            ${invRevertBtn(inv, items)}
          </div>
          <div style="font-size:11px;color:var(--gray-600);margin-top:6px;display:flex;gap:14px;flex-wrap:wrap;align-items:center;">
            <span><i class="fas fa-user-edit" style="color:#16a34a;"></i> Created by: <strong style="color:var(--gray-800);">${iEsc(inv.created_by_name || 'Staff / System')}</strong></span>
            ${unpaidCard
              ? `<span style="color:#b91c1c;font-weight:600;"><i class="fas fa-hourglass-half"></i> Awaiting payment</span>`
              : `<span><i class="fas fa-user-check" style="color:#166534;"></i> Payment Received by: <strong style="color:#166534;">${iEsc(inv.payment_received_by_name || inv.received_by_name || receivedBy || 'Cashier')}</strong></span>`}
            ${inv.created_at ? `<span style="color:${unpaidCard?'#b91c1c':'var(--gray-400)'};"><i class="far fa-clock"></i> ${iEsc(inv.created_at.substring(0,16))}</span>` : ''}
          </div>
        </div>
        <div style="text-align:right;font-size:12px;min-width:200px;">
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:var(--gray-500);">Invoice total:</span>
            <span style="font-weight:600;">${total.toLocaleString()} RWF</span>
          </div>
          ${isIns?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#059669;font-weight:500;">Insurance covers${invPct(inv,coverPct)}:</span>
            <span style="color:#059669;font-weight:600;">${Math.round(totalInsCovers).toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#2563eb;font-weight:500;">Patient share${isIns?invPct(inv,copayPct):''}:</span>
            <span style="font-weight:600;color:#2563eb;">${Math.round(totalPatientPays).toLocaleString()} RWF</span>
          </div>
          ${unpaidCard ? `${paid>0?`<div style="display:flex;justify-content:space-between;gap:16px;margin-bottom:2px;">
            <span style="color:#16a34a;">Paid so far:</span>
            <span style="font-weight:600;color:#16a34a;">${paid.toLocaleString()} RWF</span>
          </div>`:''}
          <div style="display:flex;justify-content:space-between;gap:16px;border-top:1px solid #fca5a5;padding-top:4px;margin-top:2px;">
            <span style="font-weight:700;color:#b91c1c;">Still owed:</span>
            <span style="font-weight:700;color:#b91c1c;">${owed.toLocaleString()} RWF</span>
          </div>` : `<div style="display:flex;justify-content:space-between;gap:16px;border-top:1px solid var(--gray-200);padding-top:4px;margin-top:2px;">
            <span style="font-weight:700;color:#065f46;">Paid:</span>
            <span style="font-weight:700;color:#065f46;">${paid.toLocaleString()} RWF</span>
          </div>${invRateDueRow(inv)}${invSurplusRow(inv)}`}
        </div>
      </div>
      <table style="width:100%;border-collapse:collapse;font-size:12px;">
        <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
          <th style="padding:8px 12px;text-align:left;font-weight:600;color:var(--gray-600);">Description</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:90px;">Category</th>
          <th style="padding:8px 12px;text-align:center;font-weight:600;color:var(--gray-600);width:50px;">Qty</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Unit Price</th>
          <th style="padding:8px 12px;text-align:right;font-weight:600;color:var(--gray-600);width:90px;">Total</th>
          ${isIns?`<th style="padding:8px 12px;text-align:right;font-weight:600;color:#059669;background:#f0fdf4;width:130px;">Insurance${invPct(inv,coverPct)}</th><th style="padding:8px 12px;text-align:right;font-weight:600;color:#2563eb;background:#eff6ff;width:120px;">Patient${invPct(inv,copayPct)}</th>`:''}
        </tr></thead>
        <tbody>${items.length?rowsHtml:`<tr><td colspan="${isIns?7:5}" style="padding:12px;text-align:center;color:var(--gray-400);">No items</td></tr>`}</tbody>
        ${items.length>1?`<tfoot><tr style="border-top:2px solid var(--gray-200);background:var(--gray-50);font-weight:700;">
          <td colspan="4" style="padding:8px 12px;">Total</td>
          <td style="padding:8px 12px;text-align:right;">${total.toLocaleString()} RWF</td>
          ${isIns?`<td style="padding:8px 12px;text-align:right;color:#059669;background:#f0fdf4;">${Math.round(totalInsCovers).toLocaleString()} RWF</td><td style="padding:8px 12px;text-align:right;color:#2563eb;background:#eff6ff;">${Math.round(totalPatientPays).toLocaleString()} RWF</td>`:''}
        </tr></tfoot>`:''}
      </table>
    </div>`});
  }
  html+=invGroupsHtml(_grp); // one card per category: lab tests together, imaging together, medicines together
  container.innerHTML=html;
  window.scrollTo({top:0,behavior:'smooth'});
}

invOpenFromList(paidLoad, ()=>paidAllVisits, paidShowVisit, 'paid-search', ['paid-date-from','paid-date-to']);

// Modal: pick which invoices go into the download. Resolves to chosen invoices, or null if cancelled.
function paidPickInvoices(invs){
  return new Promise(resolve=>{
    const m=document.createElement('div');
    m.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px;';
    const rows=invs.map((x,i)=>`<label style="display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--gray-200);border-radius:8px;margin-bottom:6px;cursor:pointer;">
      <input type="checkbox" class="pick-inv" value="${i}" checked>
      <span style="flex:1;"><strong>${iEsc(x.invoice_no)}</strong><br><small style="color:var(--gray-500);">${iEsc(x.department_name||'General')}</small></span>
      <span style="font-weight:600;">${Math.round(parseFloat(x.total||0)).toLocaleString()} RWF</span></label>`).join('');
    m.innerHTML=`<div style="background:white;border-radius:12px;padding:20px;width:100%;max-width:460px;max-height:85vh;display:flex;flex-direction:column;">
      <h3 style="font-size:16px;font-weight:600;margin-bottom:12px;">Select invoices to download</h3>
      <label style="display:flex;align-items:center;gap:10px;padding:0 12px 10px;font-weight:600;cursor:pointer;"><input type="checkbox" id="pick-all" checked> Select all (${invs.length})</label>
      <div style="overflow-y:auto;flex:1;">${rows}</div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button id="pick-cancel" style="padding:9px 16px;background:var(--gray-100);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;">Cancel</button>
        <button id="pick-ok" style="padding:9px 18px;background:var(--primary-color);color:white;border:none;border-radius:8px;cursor:pointer;font-weight:600;">Continue</button>
      </div></div>`;
    document.body.appendChild(m);
    const boxes=[...m.querySelectorAll('.pick-inv')], all=m.querySelector('#pick-all'), ok=m.querySelector('#pick-ok');
    const sync=()=>{const n=boxes.filter(b=>b.checked).length;all.checked=n===boxes.length;ok.disabled=!n;ok.style.opacity=n?1:.5;};
    all.onchange=()=>{boxes.forEach(b=>b.checked=all.checked);sync();};
    boxes.forEach(b=>b.onchange=sync);
    const done=v=>{m.remove();resolve(v);};
    m.querySelector('#pick-cancel').onclick=()=>done(null);
    ok.onclick=()=>done(boxes.filter(b=>b.checked).map(b=>invs[b.value]));
  });
}

async function paidDownloadGrouped(){
  if(!paidCurrentVisitData) return;
  const picked=await paidPickInvoices(paidCurrentVisitData.invoices);
  if(!picked) return;
  const visit={...paidCurrentVisitData,invoices:picked};
  let hospital={};
  try{const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=settings/hospital');const j=await r.json();if(j.success)hospital=j.data||{};}catch(e){}
  // Load all items for all invoices
  const groups={};
  for(const inv of visit.invoices){
    const g=groups[inv.department_name||'']||(groups[inv.department_name||'']={dept:inv.department_name||'',invs:[],items:[],grandTotal:0,grandPatientPaid:0,grandInsOwes:0});
    g.invs.push(inv);
    let items=[];
    try{const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&id='+inv.id);const j=await r.json();if(j.success&&j.data&&j.data.items)items=j.data.items;}catch(e){}
    invDocTag(items, inv).forEach(it=>{it._invoice_no=inv.invoice_no;g.items.push(it);});
    const invTotal=Math.round(parseFloat(inv.total||0));
    const copay=parseFloat(inv.copayment_percentage??100);
    const isIns=(inv.payment_type||inv.visit_payment_type||'').toLowerCase()==='insurance'||+inv.beri_share>0;
    g.grandTotal+=invTotal;
    const invPatShare=calculatePatientShare(inv);
    g.grandPatientPaid+=invPatShare;
    g.grandInsOwes+=isIns?Math.max(0, invTotal - invPatShare):0;
  }
  try{const r=await fetch('<?php echo rtrim(dirname($_SERVER["SCRIPT_NAME"]),"/"); ?>/api.php?endpoint=patients/billing&action=final_invoice&visit_id='+visit.visit_id);const j=await r.json();if(j.success)visit.fi=j.data;}catch(e){}
  paidPreviewAndDownload(visit, Object.values(groups), hospital);
}

function paidPreviewAndDownload(visit, groups, hospital){
  // One FINAL INVOICE per department (invoices of the same department stay together)
  const invoiceHtml = groups.map((g,i)=>{
    const nos = new Set(g.invs.map(x=>x.invoice_no));
    const v = {...visit, invoices:g.invs, fi:visit.fi&&{...visit.fi, invoices:(visit.fi.invoices||[]).filter(x=>nos.has(x.invoice_no))}};
    const el = document.createElement('div');
    document.body.appendChild(el);
    paidGenerateGroupedPDF(v, g.items, g.grandTotal, g.grandPatientPaid, g.grandInsOwes, hospital, el);
    const h = el.innerHTML;
    document.body.removeChild(el);
    return `<div class="inv-dept-doc" data-dept="${iEsc(g.dept||'General')}" style="${i?'page-break-before:always;':''}">${h}</div>`;
  }).join('');

  // Show preview modal
  let modal = document.getElementById('paid-preview-modal');
  if(!modal){
    modal = document.createElement('div');
    modal.id = 'paid-preview-modal';
    modal.style.cssText = 'display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.6);z-index:99999;overflow-y:auto;padding:30px 20px;';
    modal.innerHTML = '<div style="max-width:860px;margin:0 auto;">'
      + '<div style="background:#1e293b;color:white;padding:12px 20px;border-radius:8px 8px 0 0;display:flex;justify-content:space-between;align-items:center;">'
      + '<span style="font-size:14px;font-weight:600;" id="paid-preview-title">Invoice Preview</span>'
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;"><span id="paid-dept-btns" style="display:contents;"></span>'
      + '<button id="paid-preview-dl-btn" style="padding:8px 18px;background:#16a34a;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;"><i class="fas fa-print"></i> Print / Save PDF</button>'
      + '<button onclick="document.getElementById(\'paid-preview-modal\').style.display=\'none\'" style="padding:8px 14px;background:#6b7280;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;">✕ Close</button>'
      + '</div></div>'
      + '<div id="paid-preview-body" style="background:white;box-shadow:0 4px 20px rgba(0,0,0,.2);"></div>'
      + '</div>';
    document.body.appendChild(modal);
  }

  document.getElementById('paid-preview-title').textContent = 'Invoice — '+visit.patient_name+' | '+visit.visit_no;
  document.getElementById('paid-preview-body').innerHTML = invoiceHtml;

  // Print dialog with invoice only; one extra button per department when there are several
  const body = document.getElementById('paid-preview-body');
  const doPrint = (printContent, name) => {
    const printWin = window.open('', '_blank', 'width=900,height=700');
    printWin.document.write(`<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>${iEsc(name)}</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Arial, sans-serif; font-size: 12px; color: #333; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 6px 8px; border: 1px solid #ddd; }
    thead tr { background: #f0f0f0; }
    @media print {
      body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      @page { margin: 10mm; size: A4; }
    }
  </style>
</head>
<body>${printContent}</body>
</html>`);
    printWin.document.close();
    printWin.focus();
    setTimeout(()=>{ printWin.print(); printWin.close(); }, 500);
  };
  const docs = body.querySelectorAll('.inv-dept-doc');
  const btns = document.getElementById('paid-dept-btns');
  btns.innerHTML = '';
  if (docs.length > 1) docs.forEach(d => {
    const b = document.createElement('button');
    b.style.cssText = 'padding:8px 14px;background:#0284c7;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;';
    b.innerHTML = '<i class="fas fa-download"></i> ' + iEsc(d.dataset.dept);
    b.onclick = () => doPrint(d.outerHTML.replace('page-break-before:always;', ''), 'Invoice_' + visit.visit_no + '_' + d.dataset.dept.replace(/\s+/g, '_'));
    btns.appendChild(b);
  });
  const dlBtn = document.getElementById('paid-preview-dl-btn');
  dlBtn.innerHTML = docs.length > 1 ? '<i class="fas fa-print"></i> Print All' : '<i class="fas fa-print"></i> Print / Save PDF';
  dlBtn.onclick = () => doPrint(body.innerHTML, 'Invoice — ' + visit.visit_no);

  modal.style.display = 'block';
}

function paidNumWords(n){
  n=Math.floor(Math.abs(n));
  if(n===0) return 'ZERO';
  const a=['','ONE','TWO','THREE','FOUR','FIVE','SIX','SEVEN','EIGHT','NINE','TEN','ELEVEN','TWELVE','THIRTEEN','FOURTEEN','FIFTEEN','SIXTEEN','SEVENTEEN','EIGHTEEN','NINETEEN'];
  const t=['','','TWENTY','THIRTY','FORTY','FIFTY','SIXTY','SEVENTY','EIGHTY','NINETY'];
  const h=x=>{let s='';if(x>=100){s+=a[Math.floor(x/100)]+' HUNDRED ';x%=100;}if(x>=20){s+=t[Math.floor(x/10)]+' '+a[x%10]+' ';}else if(x>0){s+=a[x]+' ';}return s;};
  let out='';
  [[1e9,'BILLION'],[1e6,'MILLION'],[1e3,'THOUSAND']].forEach(([d,w])=>{if(n>=d){out+=h(Math.floor(n/d))+w+' ';n%=d;}});
  return (out+h(n)).trim().replace(/\s+/g,' ');
}

// FINAL INVOICE layout (paid tab). visit.fi = data from billing.php?action=final_invoice (optional; falls back to visit fields)
function paidGenerateGroupedPDF(visit, items, grandTotal, grandPatientPaid, grandInsOwes, hospital, previewContainer){
  const fi = visit.fi || {};
  const fiInvoices = fi.invoices || [];
  const receipts = fiInvoices.flatMap(i => i.receipts || []);
  const received = invDocReceived(fiInvoices);
  const first = (visit.invoices || [])[0] || {};
  const html = invDocumentHTML({
    fi: visit.fi, hs: hospital || {},
    patient: { name: visit.patient_name, patient_no: visit.patient_no, phone: first.phone, gender: first.gender, dob: first.date_of_birth, visit_type: first.visit_type },
    insurer: invInsurerName(visit.invoices || []),
    invoiceNos: (visit.invoices || []).map(i => i.invoice_no).filter(Boolean).join(', '),
    items, total: grandTotal, patient_share: grandPatientPaid, insurance_share: grandInsOwes,
    paid: receipts.reduce((s, r) => s + (parseFloat(r.amount_paid) || 0), 0),
    receivedBy: received.by || (visit.received_by && visit.received_by !== '—' ? visit.received_by : ''), receivedOn: received.on
  });
  if(previewContainer) previewContainer.innerHTML = html;
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

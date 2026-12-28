<?php
// manage-records.php — Edit & Delete Records: lab tests, medicines, imaging and invoice lines, changed everywhere they are connected.
// Each tab is one right in Roles & Access (role or person). Rules: includes/record_manage.php
require_once __DIR__ . '/includes/header.php';
$rmSub = isset(RM_TYPES[$_GET['sub'] ?? '']) ? $_GET['sub'] : 'lab';
if (!rm_can($pdo, $rmSub, 'edit') && !rm_can($pdo, $rmSub, 'delete')) {
    echo '<div style="padding:60px;text-align:center;color:var(--gray-500);"><i class="fas fa-lock" style="font-size:30px;margin-bottom:10px;display:block;"></i><h2 style="font-size:18px;">You do not have this right</h2><p style="font-size:13px;">Ask the administrator to give it to you in Roles &amp; Access.</p></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}
?>
<style>
.rm-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}.rm-tabs a{padding:9px 16px;border-radius:8px;background:var(--gray-100);color:var(--gray-600);text-decoration:none;font-size:13px;font-weight:500}.rm-tabs a.on{background:var(--primary-color);color:#fff}
.rm-in{padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:#fff}
.rm-tbl{width:100%;border-collapse:collapse;font-size:13px}.rm-tbl th{padding:10px 12px;text-align:left;background:var(--gray-50);border-bottom:2px solid var(--gray-200);white-space:nowrap}.rm-tbl td{padding:9px 12px;border-bottom:1px solid var(--gray-100);vertical-align:top}
.rm-sub{font-size:11px;color:var(--gray-500)}
</style>
<h2 style="font-size:24px;font-weight:600;">Edit &amp; Delete Records</h2>
<p style="color:var(--gray-500);font-size:14px;margin:4px 0 16px;">A change here is made everywhere: the order or prescription, its invoice, the accounts and the store. Every change is kept in the history with its reason.</p>
<div class="rm-tabs"><?php foreach (RM_TYPES as $t => [$label, $icon]) if (rm_can($pdo, $t, 'edit') || rm_can($pdo, $t, 'delete')): ?>
  <a href="<?php echo htmlspecialchars(rm_url($t)); ?>" class="<?php echo $t === $rmSub ? 'on' : ''; ?>"><i class="<?php echo $icon; ?>"></i> <?php echo $label; ?></a>
<?php endif; ?></div>
<div style="background:#fff;border-radius:var(--radius);box-shadow:var(--shadow);overflow-x:auto;">
  <div style="padding:14px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:13px;color:var(--gray-500);">
    <label>From <input type="date" id="rm-from" class="rm-in" value="<?php echo date('Y-m-d', strtotime('-30 days')); ?>"></label>
    <label>To <input type="date" id="rm-to" class="rm-in" value="<?php echo date('Y-m-d'); ?>"></label>
    <input id="rm-q" class="rm-in" placeholder="Patient, number, item or invoice" aria-label="Search" style="width:260px;margin-left:auto;">
  </div>
  <table class="rm-tbl"><thead><tr><th>Date</th><th>Patient</th><th><?php echo htmlspecialchars(RM_TYPES[$rmSub][0]); ?></th><th>Qty</th><th>Amount</th><th>Invoice</th><th></th></tr></thead><tbody id="rm-body"></tbody></table>
  <div id="rm-pages" style="padding:12px 16px;display:flex;gap:10px;align-items:center;justify-content:flex-end;font-size:13px;"></div>
</div>
<script>
const rmType = <?php echo json_encode($rmSub); ?>; let rmPage = 1, rmSeq = 0, rmT;
async function rmLoad(){
  const n = ++rmSeq, v = i => encodeURIComponent(document.getElementById(i).value), E = RM.esc, b = document.getElementById('rm-body');
  const msg = m => b.innerHTML = `<tr><td colspan="7" style="padding:36px;text-align:center;color:var(--gray-400);">${E(m)}</td></tr>`;
  const j = await RM.call(`&action=list&type=${rmType}&page=${rmPage}&from=${v('rm-from')}&to=${v('rm-to')}&q=${v('rm-q')}`);
  if(n !== rmSeq) return;
  if(!j.success) return msg(j.message);
  const d = j.data;
  if(!d.rows.length && rmPage > 1){ rmPage--; return rmLoad(); }
  if(d.rows.length) b.innerHTML = d.rows.map(r => `<tr><td style="white-space:nowrap;">${E(String(r.at||'').slice(0,16))}</td>
    <td><b>${E(r.patient)}</b><div class="rm-sub">${E(r.patient_no)} · ${E(r.visit_no||'')}</div></td>
    <td>${E(r.name)}<div class="rm-sub">${E(String(r.status||'').replace(/_/g,' '))}${+r.has_result?' · has a result':''}</div></td>
    <td>${+r.qty}</td><td style="white-space:nowrap;">${r.total===null?'—':Number(r.total).toLocaleString()+' RWF'}</td>
    <td>${r.invoice_no?E(r.invoice_no)+`<div class="rm-sub">${E(r.inv_status)}${+r.paid_amount>0?' · '+Number(r.paid_amount).toLocaleString()+' paid':''}</div>`:'<span class="rm-sub">not billed</span>'}</td>
    <td style="white-space:nowrap;text-align:right;">${RM.btns(rmType, r.id, 'rmLoad')}</td></tr>`).join('');
  else msg('Nothing in this period.');
  document.getElementById('rm-pages').innerHTML = `<span style="color:var(--gray-500);">${d.total} record(s)</span>` + (d.pages > 1 ? `<button class="rm-in" ${rmPage<=1?'disabled':''} onclick="rmPage--;rmLoad()">Previous</button><span>${rmPage} / ${d.pages}</span><button class="rm-in" ${rmPage>=d.pages?'disabled':''} onclick="rmPage++;rmLoad()">Next</button>` : '');
}
window.rmLoad = rmLoad;
['rm-from','rm-to'].forEach(i => document.getElementById(i).onchange = () => { rmPage = 1; rmLoad(); });
document.getElementById('rm-q').oninput = () => { clearTimeout(rmT); rmT = setTimeout(() => { rmPage = 1; rmLoad(); }, 300); };
rmLoad();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

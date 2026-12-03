<script>
function nEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function nsParseLabResult(result){
  if(!result || String(result).trim()[0] !== '[') return null;
  try { const r = JSON.parse(result); return Array.isArray(r) ? r : null; } catch(e){ return null; }
}
function nsLabResultHtml(result, status, completedBy, completedAt){
  if(!result){
    if(status === 'completed') return '<span style="color:var(--gray-500);font-style:italic;">Completed (no values recorded)</span>';
    return '<span style="color:var(--gray-400);font-style:italic;"><i class="fas fa-clock"></i> Pending...</span>';
  }
  const rows = nsParseLabResult(result);
  let content = '';
  if(!rows){
    content = `<div style="white-space:pre-wrap;font-family:inherit;background:#f8fafc;padding:6px 10px;border-radius:6px;border:1px solid var(--gray-200);font-size:12px;color:var(--gray-800);">${nEsc(result)}</div>`;
  } else {
    content = `<table style="width:100%;border-collapse:collapse;font-size:11px;background:#f8fafc;border-radius:6px;overflow:hidden;border:1px solid var(--gray-200);">
      <thead><tr style="background:#f1f5f9;color:var(--gray-600);text-align:left;border-bottom:1px solid var(--gray-200);">
        <th style="padding:4px 8px;">Parameter</th>
        <th style="padding:4px 8px;text-align:center;">Result</th>
        <th style="padding:4px 8px;text-align:center;">Unit</th>
        <th style="padding:4px 8px;text-align:center;">Ref Range</th>
        <th style="padding:4px 8px;text-align:center;">Flag</th>
      </tr></thead>
      <tbody>
      ${rows.map(r=>{
        if(!r) return '';
        if(r.param_type === 'note') return `<tr><td colspan="5" style="padding:4px 8px;color:var(--gray-700);"><strong>Note:</strong> ${nEsc(r.value)}</td></tr>`;
        const val=parseFloat(r.value);
        const min=r.normal_min!=null&&r.normal_min!==''?parseFloat(r.normal_min):null;
        const max=r.normal_max!=null&&r.normal_max!==''?parseFloat(r.normal_max):null;
        let flag='';
        const choice = r.param_type === 'pos_neg' || (r.normal_value && r.param_type !== 'numeric');
        if(choice){
          flag = r.value ? (String(r.value).trim().toLowerCase() === String(r.normal_value||'Negative').trim().toLowerCase()
            ? '<span style="color:#059669;font-weight:600;">Normal</span>'
            : '<span style="color:#dc2626;font-weight:700;">Abnormal</span>') : '';
        } else if(r.param_type === 'numeric_text' && isNaN(val)){
          const w = String(r.value||'').trim().toLowerCase();
          flag = w === 'negative' ? '<span style="color:#059669;font-weight:600;">Normal</span>' : (w === 'positive' ? '<span style="color:#dc2626;font-weight:700;">Abnormal</span>' : '');
        } else if(!isNaN(val)&&min!=null&&max!=null){
          if(val<min) flag='<span style="color:#dc2626;font-weight:700;">↓ Low</span>';
          else if(val>max) flag='<span style="color:#dc2626;font-weight:700;">↑ High</span>';
          else flag='<span style="color:#059669;font-weight:600;">Normal</span>';
        }
        return `<tr style="border-bottom:1px solid var(--gray-200);">
          <td style="padding:3px 8px;font-weight:500;">${nEsc(r.test_name||'')}</td>
          <td style="padding:3px 8px;text-align:center;font-weight:700;color:#1e3a8a;">${nEsc(r.value||'—')}</td>
          <td style="padding:3px 8px;text-align:center;color:var(--gray-500);">${nEsc(r.unit||'')}</td>
          <td style="padding:3px 8px;text-align:center;color:var(--gray-500);">${choice?nEsc(r.normal_value||'Negative'):(min!=null&&max!=null?min+' - '+max:'—')}</td>
          <td style="padding:3px 8px;text-align:center;">${flag}</td>
        </tr>`;
      }).join('')}
      </tbody>
    </table>`;
  }
  let meta = '';
  if(completedBy || completedAt){
    meta = `<div style="font-size:10px;color:var(--gray-500);margin-top:4px;"><i class="fas fa-check-circle" style="color:#10b981;"></i> `+
      (completedBy ? `Reported by <strong>${nEsc(completedBy)}</strong>` : '') +
      (completedAt ? ` on ${new Date(String(completedAt).replace(' ','T')).toLocaleString()}` : '') + `</div>`;
  }
  return content + meta;
}
function nsImagingResultHtml(result, status, completedBy, completedAt){
  if(!result){
    if(status === 'completed') return '<span style="color:var(--gray-500);font-style:italic;">Completed (no report attached)</span>';
    return '<span style="color:var(--gray-400);font-style:italic;"><i class="fas fa-clock"></i> Pending...</span>';
  }
  let meta = '';
  if(completedBy || completedAt){
    meta = `<div style="font-size:10px;color:var(--gray-500);margin-top:4px;"><i class="fas fa-check-circle" style="color:#10b981;"></i> `+
      (completedBy ? `Reported by <strong>${nEsc(completedBy)}</strong>` : '') +
      (completedAt ? ` on ${new Date(String(completedAt).replace(' ','T')).toLocaleString()}` : '') + `</div>`;
  }
  return `<div style="white-space:pre-wrap;background:#f8fafc;padding:6px 10px;border-radius:6px;border:1px solid var(--gray-200);font-size:12px;color:var(--gray-800);">${nEsc(result)}</div>` + meta;
}
// --- Read-only visit view (View button on each admitted patient) ---
function nsViewTable(title, color, heads, rows){
  if(!rows.length) return '';
  return `<div style="padding:12px 0;border-bottom:1px solid var(--gray-200);">
    <div style="font-size:13px;font-weight:700;color:${color};margin-bottom:8px;">${title} (${rows.length})</div>
    <div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:12px;">
      <thead><tr style="background:#f8fafc;color:var(--gray-600);text-align:left;border-bottom:1px solid var(--gray-200);">${heads.map(h=>`<th style="padding:6px 10px;">${h}</th>`).join('')}</tr></thead>
      <tbody>${rows.map(r=>`<tr style="border-bottom:1px solid var(--gray-100);">${r.map(c=>`<td style="padding:8px 10px;vertical-align:top;">${c}</td>`).join('')}</tr>`).join('')}</tbody>
    </table></div></div>`;
}
async function nsViewVisit(visitId, name, loc, extra){
  let m = document.getElementById('ns-view-modal');
  if(!m){
    m = document.createElement('div');
    m.id = 'ns-view-modal';
    m.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;';
    m.onclick = e => { if(e.target===m) m.style.display='none'; };
    document.body.appendChild(m);
  }
  m.style.display = 'flex';
  m.innerHTML = '<div style="background:white;border-radius:12px;width:950px;max-width:95vw;max-height:88vh;overflow-y:auto;padding:20px;"><div style="text-align:center;color:var(--gray-400);">Loading...</div></div>';
  const base = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php')+'?endpoint=consultation/consult';
  let d = {}, recs = [];
  try{
    const [r1, r2] = await Promise.all([
      fetch(base+'&action=visit_orders_summary&visit_id='+visitId).then(r=>r.json()),
      fetch(base+'&action=nursing_records&visit_id='+visitId+'&limit=1000').then(r=>r.json())
    ]);
    if(!r1.success) throw new Error(r1.message||'Could not load visit');
    d = r1.data||{}; recs = r2.success ? (r2.data||[]) : [];
  } catch(e){
    m.firstChild.innerHTML = '<div style="color:#dc2626;">Error: '+nEsc(e.message)+'</div>';
    return;
  }
  const dt = x => x ? new Date(String(x).replace(' ','T')).toLocaleString() : '—';
  const v = d.visit||{}, num = x => x ? parseFloat(x).toLocaleString() : '—';
  const badge = (txt, bg, fg) => `<span style="background:${bg};color:${fg};padding:2px 8px;border-radius:10px;font-size:10px;font-weight:600;">${nEsc(txt)}</span>`;
  const done = s => ['completed','dispensed'].includes(s) ? badge(s,'#dcfce7','#166534') : badge(s||'ordered','#eff6ff','#1e40af');
  const sample = s => s==='ordered' ? 'Not collected' : s==='no_sample' ? 'Not taken' : ['in_progress','completed'].includes(s) ? 'Collected' : nEsc(s||'—');
  const paid = (bal) => +bal>0 ? badge('Unpaid · '+Math.round(+bal).toLocaleString(),'#fee2e2','#991b1b') : badge('Paid','#d1fae5','#065f46');
  let html = `<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
      <h3 style="font-size:16px;font-weight:600;margin:0;"><i class="fas fa-eye" style="color:var(--primary-color);"></i> ${nEsc(name)}</h3>
      <div style="display:flex;align-items:center;gap:8px;">
        <button type="button" onclick="if(typeof admOrderTestModal==='function') admOrderTestModal(${visitId}, ${v.patient_id||0}, '${nEsc(name).replace(/'/g,"\\'")}', 0, '${nEsc(loc||'').replace(/'/g,"\\'")}')" style="padding:5px 12px;background:#2563eb;color:white;border:none;border-radius:5px;font-size:11px;font-weight:600;cursor:pointer;"><i class="fas fa-flask"></i> Request Test</button>
        <button onclick="document.getElementById('ns-view-modal').style.display='none'" style="border:none;background:none;font-size:22px;cursor:pointer;line-height:1;">&times;</button>
      </div>
    </div>
    <div style="font-size:12px;color:var(--gray-600);margin-bottom:8px;">Ward / Room / Bed: <strong>${nEsc(loc||'—')}</strong> &nbsp;|&nbsp; Visit: <strong>${nEsc(v.visit_no||visitId)}</strong> &nbsp;|&nbsp; Status: <strong>${nEsc(v.status||'—')}</strong> &nbsp;|&nbsp; Payment: <strong>${nEsc(v.payment_type||'—')}</strong>${v.company_name?' &nbsp;|&nbsp; Insurance: <strong>'+nEsc(v.company_name)+'</strong>':''}</div>${extra||''}`;
  html += nsViewTable('Medications','#166534',['Medication','Dosage & Frequency','Qty','Total (RWF)','Status','Prescribed by','Date & time'],
    (d.pharmacy||[]).map(i=>[nEsc(i.medication_name),nEsc(i.dosage||'—')+(i.frequency?' · '+nEsc(i.frequency):''),i.quantity||1,num(i.invoice_total),done(i.item_status),nEsc(i.prescribed_by_name||'—'),dt(i.created_at)]));
  html += nsViewTable('Lab Orders & Results','#1e40af',['Test','Price (RWF)','Order status','Result','Sample','Ordered by','Date & time'],
    (d.labs||[]).map(i=>[
      `<div style="font-weight:600;color:var(--gray-800);">${nEsc(i.test_name)}</div>`,
      num(i.unit_price),
      done(i.status),
      nsLabResultHtml(i.result, i.status, i.completed_by_name, i.completed_at),
      sample(i.status),
      nEsc(i.ordered_by_name||'—'),
      dt(i.ordered_at)
    ]));
  html += nsViewTable('Imaging Studies & Reports','#6d28d9',['Study','Price (RWF)','Status','Findings / Report','Ordered by','Date & time'],
    (d.imaging||[]).map(i=>[
      `<div style="font-weight:600;color:var(--gray-800);">${nEsc(i.imaging_name)}</div>`,
      num(i.unit_price),
      done(i.status),
      nsImagingResultHtml(i.result, i.status, i.completed_by_name, i.completed_at),
      nEsc(i.ordered_by_name||'—'),
      dt(i.ordered_at)
    ]));
  html += nsViewTable('Procedures','#9d174d',['Procedure','Qty','Total (RWF)','Date & time'],
    (d.procedures||[]).map(i=>[nEsc(i.procedure_name),i.quantity||1,num(i.total),dt(i.added_at)]));
  html += nsViewTable('Billed Items','#92400e',['Item','Category','Qty','Unit (RWF)','Total (RWF)','Invoice','Payment','Added by','Date & time'],
    (d.billed_items||[]).map(i=>[nEsc(i.description),nEsc(i.category||''),i.quantity||1,num(i.unit_price),num(i.total),nEsc(i.invoice_no||''),paid(i.balance),nEsc(i.added_by_name||'—'),dt(i.added_at)]));
  html += nsViewTable('Vitals & Nursing Records','#0f766e',['When','Type','Record','By'],
    recs.map(r=>[new Date(String(r.administered_at||r.created_at||'').replace(/-/g,'/')).toLocaleString(),nEsc(r.record_type),nEsc(r.description),nEsc(r.nurse_name||'')]));
  m.firstChild.innerHTML = html;
}
</script>

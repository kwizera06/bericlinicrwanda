// js/lab-report.js: shows lab results on screen and prints them on the BERI letterhead (used by the nurse for lab-only patients).
// window.labReport.orderHTML(order)  → HTML for one test (a table of parameters, or plain text)
// window.labReport.print({patient:{name,no,gender,dob}, visitNo, orders:[lab_results rows], nurse})
(function () {
  const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const parse = r => { if (r == null || r === '') return null; try { const j = JSON.parse(r); return Array.isArray(j) ? j : null; } catch (e) { return null; } };
  const num = v => (v === null || v === undefined || v === '' ? null : (isNaN(parseFloat(v)) ? null : parseFloat(v)));
  const flag = r => { const v = parseFloat(r.value), lo = num(r.normal_min), hi = num(r.normal_max); if (isNaN(v)) return ''; return lo !== null && v < lo ? 'L' : hi !== null && v > hi ? 'H' : ''; };
  const ref = r => r.normal_value ? String(r.normal_value) : (num(r.normal_min) !== null || num(r.normal_max) !== null ? (r.normal_min ?? '') + ' - ' + (r.normal_max ?? '') : '—');
  const val = v => Array.isArray(v) ? v.join(', ') : v;

  function orderHTML(o) {
    if (o.status !== 'completed') return '<div style="font-size:12px;color:#92400e;">Result pending</div>';
    const rows = parse(o.result);
    if (!rows) return '<div style="font-size:13px;white-space:pre-wrap;">' + esc(o.result || '—') + '</div>';
    const body = rows.map(r => {
      if (r.param_type === 'note') return '<tr><td colspan="4" style="padding:4px 8px;font-size:12px;"><b>Note:</b> ' + esc(val(r.value)) + '</td></tr>';
      const f = flag(r);
      return '<tr><td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;">' + esc(r.test_name) + '</td>'
        + '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;font-weight:600;' + (f ? 'color:#b91c1c;' : '') + '">' + esc(val(r.value)) + (f ? ' <small>(' + f + ')</small>' : '') + '</td>'
        + '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;">' + esc(r.unit || '') + '</td>'
        + '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;color:#475569;">' + esc(ref(r)) + '</td></tr>';
    }).join('');
    return '<table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="text-align:left;">'
      + '<th style="padding:4px 8px;border-bottom:1px solid #cbd5e1;">Parameter</th><th style="padding:4px 8px;border-bottom:1px solid #cbd5e1;">Result</th>'
      + '<th style="padding:4px 8px;border-bottom:1px solid #cbd5e1;">Unit</th><th style="padding:4px 8px;border-bottom:1px solid #cbd5e1;">Reference</th></tr></thead><tbody>' + body + '</tbody></table>';
  }

  function print(ctx) {
    const p = ctx.patient || {}, orders = ctx.orders || [];
    const age = window.patAge ? window.patAge(p.dob) : '';
    const dt = x => x ? new Date(String(x).replace(' ', 'T')).toLocaleString() : '';
    const techs = [...new Set(orders.filter(o => o.status === 'completed' && o.completed_by_name).map(o => o.completed_by_name))];
    const blocks = orders.map(o => '<div style="border:1px solid #e2e8f0;border-radius:6px;padding:10px 12px;margin-bottom:10px;page-break-inside:avoid;">'
      + '<div style="font-size:14px;font-weight:700;margin-bottom:6px;">' + esc(o.test_name) + (o.completed_at ? ' <span style="font-size:11px;font-weight:400;color:#64748b;">· ' + esc(dt(o.completed_at)) + '</span>' : '') + '</div>'
      + orderHTML(o) + '</div>').join('');
    const w = window.open('', '_blank', 'width=900,height=800');
    if (!w) return alert('Please allow pop-ups to print.');
    w.document.write('<!DOCTYPE html><html><head><title>Laboratory results - ' + esc(p.name) + '</title><style>'
      + 'body{font-family:Arial,sans-serif;padding:20px;color:#111;font-size:13px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:4px 24px;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;margin:10px 0 14px}'
      + '.sig{display:flex;justify-content:space-between;gap:30px;margin-top:40px}.sig div{flex:1;border-top:1px solid #111;padding-top:4px;font-size:12px}@media print{body{padding:10px}}</style></head><body>'
      + (window.letterhead ? window.letterhead() : '')
      + '<div style="text-align:center;font-size:15px;font-weight:700;margin:6px 0;">LABORATORY RESULTS</div>'
      + '<div class="grid"><div><b>Name:</b> ' + esc(p.name) + '</div><div><b>Patient No:</b> ' + esc(p.no) + '</div>'
      + '<div><b>Gender:</b> ' + esc(p.gender || '') + '</div><div><b>Age:</b> ' + esc(age) + '</div>'
      + '<div><b>Visit:</b> ' + esc(ctx.visitNo) + '</div><div><b>Printed:</b> ' + esc(new Date().toLocaleString()) + '</div></div>'
      + blocks
      + '<div style="font-size:12px;margin-top:8px;">' + (techs.length ? '<b>Tests done by:</b> ' + esc(techs.join(', ')) + '<br>' : '') + (ctx.nurse ? '<b>Ordered by (nurse):</b> ' + esc(ctx.nurse) : '') + '</div>'
      + '<div class="sig"><div>Laboratory technician (signature)</div><div>Nurse (signature)</div><div>Stamp</div></div></body></html>');
    w.document.close();
    if (window.printWhenReady) window.printWhenReady(w); else setTimeout(() => w.print(), 500);
  }
  window.labReport = { orderHTML, print };
})();

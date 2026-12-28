// Tell the nurse/doctor when a procedure was already billed for this patient (visit or today). Never blocks: always resolves true.
async function dupWarnProcedures(apiBase, patientId, visitId, names) {
  try {
    const q = new URLSearchParams({endpoint: 'patients/billing', action: 'dup_check', patient_id: patientId, visit_id: visitId});
    names.forEach(n => q.append('names[]', n));
    const j = await (await fetch(apiBase + '/api.php?' + q)).json();
    if (!j.success || !j.data.length) return true;
    dupWarnNotice('Already on this visit, added again:', j.data.map(d => d.name + ' (by ' + d.role + ' ' + d.by + ', ' + d.at + ')'));
    fetch(apiBase + '/api.php?endpoint=patients/billing&action=dup_override', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({patient_id: patientId, names: j.data.map(d => d.name)})});   // audit trail
  } catch (e) {}
  return true;
}
// Small notice in the corner that closes by itself (no click needed)
function dupWarnNotice(title, lines) {
  const esc = s => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const n = document.createElement('div');
  n.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:10050;max-width:380px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:10px;padding:12px 14px;font-size:13px;box-shadow:0 8px 24px rgba(0,0,0,.15);';
  n.innerHTML = '<b>' + esc(title) + '</b><br>• ' + lines.map(esc).join('<br>• ');
  document.body.appendChild(n);
  setTimeout(() => n.remove(), 8000);
}

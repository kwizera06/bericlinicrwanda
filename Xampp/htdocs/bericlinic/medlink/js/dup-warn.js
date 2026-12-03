// Warn when a procedure was already billed for this patient (visit or today) by a nurse/doctor. Resolves true = proceed.
async function dupWarnProcedures(apiBase, patientId, visitId, names) {
  try {
    const q = new URLSearchParams({endpoint: 'patients/billing', action: 'dup_check', patient_id: patientId, visit_id: visitId});
    names.forEach(n => q.append('names[]', n));
    const j = await (await fetch(apiBase + '/api.php?' + q)).json();
    if (!j.success || !j.data.length) return true;
    const lines = j.data.map(d => '• ' + d.name + ' — already recorded by ' + d.role + ' ' + d.by + ' (' + d.at + ')').join('\n');
    if (!confirm('⚠️ Duplicate warning:\n\n' + lines + '\n\nAdd anyway?')) return false;
    fetch(apiBase + '/api.php?endpoint=patients/billing&action=dup_override', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({patient_id: patientId, names: j.data.map(d => d.name)})});
    return true;
  } catch (e) { return true; }   // never block billing because the check failed
}

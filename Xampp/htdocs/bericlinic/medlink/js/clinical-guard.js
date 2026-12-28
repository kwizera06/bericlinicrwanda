// Clinical records lock (includes/clinical_guard.php), on every page.
// When the server answers code "correction_needed" (the visit is closed and the record is the user's own), ask for the reason and
// send a correction request to the administrator. The page then shows the outcome as the request's message.
(function () {
  if (window.__cgFetch) return;
  window.__cgFetch = true;
  const base = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/'));
  const erAPI = window.location.origin + base + '/api.php?endpoint=edit-requests';
  const orig = window.fetch.bind(window);

  // Ask once for a reason and send the request. Returns the message to show.
  window.cgRequestCorrection = async function (entityType, entityId, entityName, why) {
    const reason = window.prompt((why ? why + '\n\n' : '') + 'Why does your record need correcting? (at least 10 characters)\n'
      + 'The request goes to the administrator. Once it is approved you can make the change one time.');
    if (reason === null) return null;
    if (reason.trim().length < 10) return 'The reason must be at least 10 characters. Nothing was sent.';
    try {
      const r = await (await orig(erAPI + '&action=create', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ entity_type: entityType, entity_id: entityId, entity_name: entityName || '', reason: reason.trim() })
      })).json();
      return r.success ? 'Correction request sent to the administrator. Make the change again once it is approved.' : (r.message || 'The correction request could not be sent.');
    } catch (e) { return 'The correction request could not be sent.'; }
  };

  window.fetch = async function (input, init) {
    const res = await orig(input, init);
    if (res.status !== 409) return res;
    let j;
    try { j = await res.clone().json(); } catch (e) { return res; }
    if (!j || j.code !== 'correction_needed') return res;
    const msg = await window.cgRequestCorrection(j.entity_type, j.entity_id, j.entity_name, j.message);
    return new Response(JSON.stringify(Object.assign({}, j, { message: msg || j.message })), { status: 409, headers: { 'Content-Type': 'application/json' } });
  };
})();

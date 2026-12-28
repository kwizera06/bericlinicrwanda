// user-guard.js — one browser, several people. Every request says who opened this page (X-Page-User). When somebody else has signed in
// since then, api.php refuses it (code "user_changed") and this page is covered, so nothing is ever saved under the wrong name.
(() => {
  const {uid, api} = window.PAGE_USER, KEY = 'medlink_user', orig = window.fetch.bind(window);
  let changed = null;
  const other = () => { try { return localStorage.getItem(KEY); } catch (e) { return null; } };

  function cover(j) {
    if (changed) return;
    changed = j; window.onbeforeunload = null;
    const draw = () => {
      const box = document.createElement('div'); box.id = 'user-guard'; box.setAttribute('role', 'alertdialog');
      box.style.cssText = 'position:fixed;inset:0;z-index:2147483600;background:rgba(15,23,42,.88);display:flex;align-items:center;justify-content:center;padding:16px;';
      box.innerHTML = '<div style="background:#fff;border-radius:12px;padding:26px;max-width:420px;text-align:center;font-family:inherit;"><h3 style="margin:0 0 8px;font-size:18px;color:#111827;">Another person has signed in</h3><p style="margin:0 0 16px;font-size:14px;color:#4b5563;line-height:1.5;"></p><button type="button" style="padding:10px 20px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-weight:600;cursor:pointer;"></button></div>';
      box.querySelector('p').textContent = (j.now || 'Somebody else') + ' is now signed in on this browser. This page was opened by ' + (window.PAGE_USER.name || 'the previous user') + ', so it is closed. Anything not saved before is not saved.';
      const b = box.querySelector('button'); b.textContent = 'Continue as ' + (j.now || 'the new user');
      b.onclick = () => location.reload();
      document.body.appendChild(box); b.focus();
    };
    document.body ? draw() : document.addEventListener('DOMContentLoaded', draw);
  }

  window.fetch = async function (input, init) {
    let url; try { url = new URL(input instanceof Request ? input.url : input, location.href); } catch (e) { return orig(input, init); }
    if (url.origin !== location.origin || !/\/api\.php$/.test(url.pathname)) return orig(input, init);
    const headers = new Headers((init && init.headers) || (input instanceof Request ? input.headers : undefined));
    headers.set('X-Page-User', uid);
    const res = await orig(input, Object.assign({}, init, {headers}));
    if (res.status === 409) { try { const j = await res.clone().json(); if (j.code === 'user_changed') cover(j); } catch (e) {} }
    return res;
  };

  // Do not wait for a click: ask as soon as another tab signs in, or when this tab is looked at again
  const check = () => { if (!changed) window.fetch(api + '?endpoint=auth/same-user').catch(() => {}); };
  try { localStorage.setItem(KEY, uid); } catch (e) {}
  addEventListener('storage', e => { if (e.key === KEY && e.newValue !== String(uid)) check(); });
  document.addEventListener('visibilitychange', () => { if (!document.hidden && other() !== String(uid)) check(); });
  addEventListener('pageshow', e => { if (e.persisted) location.reload(); });   // Back button: never show a page kept from an earlier sign-in
})();

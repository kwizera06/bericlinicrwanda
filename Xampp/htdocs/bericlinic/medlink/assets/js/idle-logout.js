// idle-logout.js — signs the user out after 30 minutes (SESSION_TIMEOUT, includes/session.php) without mouse, keyboard or touch.
// The page's own background refreshes do not count as use. All tabs share one clock, so working in one tab keeps the others signed in.
(() => {
  const {limit, login, api} = window.IDLE_CFG, KEY = 'medlink_last_use', WARN = 120, PING = 60;
  let last = Date.now(), pinged = Date.now(), waiting = null, box = null, out = false;
  const read = () => { try { return Math.max(last, +localStorage.getItem(KEY) || 0); } catch (e) { return last; } };
  const idle = () => (Date.now() - read()) / 1000;
  const write = () => { last = Date.now(); try { localStorage.setItem(KEY, last); } catch (e) {} };
  function leave() { if (out) return; out = true; window.onbeforeunload = null; location.href = login + '?logout=1&timeout=1'; }
  async function ping() {
    waiting = null; pinged = Date.now();
    try { if ((await fetch(api + '?endpoint=auth/ping', {method: 'POST'})).status === 401) leave(); } catch (e) {}   // offline: the next use tries again
  }
  function used() {
    if (out) return;
    if (idle() >= limit) return leave();                       // e.g. the computer slept: the first mouse move must not revive the session
    if (Date.now() - last < 1000 && !box) return;
    write(); if (box) { box.remove(); box = null; }
    if (!waiting) waiting = setTimeout(ping, Math.max(0, PING * 1000 - (Date.now() - pinged)));   // at most one per minute, and always one after the last use
  }
  function tick() {
    const left = Math.ceil(limit - idle());
    if (left <= 0) return leave();
    if (left > Math.min(WARN, limit / 2)) { if (box) { box.remove(); box = null; } return; }
    if (!box) {
      box = document.createElement('div'); box.id = 'idle-box'; box.setAttribute('role', 'alertdialog');
      box.style.cssText = 'position:fixed;inset:0;z-index:2147483000;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;';
      box.innerHTML = '<div style="background:#fff;border-radius:12px;padding:26px;max-width:380px;text-align:center;"><h3 style="margin:0 0 8px;font-size:18px;">Are you still there?</h3><p style="margin:0 0 16px;font-size:14px;color:#4b5563;">You will be signed out in <b id="idle-s"></b> because the system is not being used.</p><button type="button" style="padding:10px 20px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-weight:600;cursor:pointer;">Stay signed in</button></div>';
      document.body.appendChild(box);
    }
    box.querySelector('#idle-s').textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
  }
  write();   // opening a page is use (the server has just counted it too)
  ['mousemove', 'mousedown', 'keydown', 'touchstart', 'wheel', 'scroll'].forEach(e => document.addEventListener(e, used, {passive: true, capture: true}));
  document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
  setInterval(tick, 1000);
})();

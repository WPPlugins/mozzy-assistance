(function ($) {
  'use strict';
  const wrap = document.querySelector('#wp-auth-check-wrap');
  if (!wrap) return;
  const dialog = wrap.querySelector('#wp-auth-check');
  dialog?.setAttribute('role', 'dialog');
  dialog?.setAttribute('aria-modal', 'true');
  dialog?.setAttribute('aria-label', document.querySelector('#wp-auth-check-form')?.dataset.src ? 'Sign in again' : 'Session expired');
  wrap.querySelector('#wp-auth-check-bg')?.setAttribute('aria-hidden', 'true');
  const started = Date.now();
  let shown = false;
  let previousFocus;
  wrap.addEventListener('load', function (event) {
    if (event.target.id !== 'wp-auth-check-frame') return;
    try {
      if (event.target.contentDocument?.body.classList.contains('interim-login-success')) wrap.classList.add('mozzy-session-clearing');
    } catch (error) {}
  }, true);
  function signoutTime() {
    try { return Number(localStorage.getItem('mozzy-session-signout')) || 0; } catch (error) { return 0; }
  }
  function checkSession() {
    if (document.visibilityState === 'visible' && wp.heartbeat) wp.heartbeat.connectNow();
  }
  window.addEventListener('focus', checkSession);
  document.addEventListener('visibilitychange', checkSession);
  window.addEventListener('storage', function (event) { if (event.key === 'mozzy-session-signout') checkSession(); });
  // Keep WordPress's authentication iframe and editor state intact.
  $(document).on('heartbeat-tick.mozzy-session', function (event, data) {
    if (data['wp-auth-check'] === false) wrap.dataset.mozzySessionReason = signoutTime() >= started ? 'signed-out' : 'expired';
    if (data['wp-auth-check'] === true && shown) wrap.classList.add('mozzy-session-clearing');
  });
  function sync() {
    const open = !wrap.classList.contains('hidden');
    if (open === shown) return;
    shown = open;
    const bg = wrap.querySelector('#wp-auth-check-bg');
    if (!bg) return;
    bg.querySelectorAll('.mozzy-session-cell').forEach(cell => cell.remove());
    if (!open) {
      if (previousFocus?.isConnected) previousFocus.focus();
      return;
    }
    previousFocus = document.activeElement;
    wrap.classList.remove('mozzy-session-clearing');
    wrap.dataset.mozzySessionReason = signoutTime() >= started ? 'signed-out' : 'expired';
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const width = innerWidth, height = innerHeight, reach = Math.hypot(width / 2, height / 2);
    for (let column = 0; column < Math.ceil(width / 105) + 1; column++) {
      for (let row = -1; row < Math.ceil(height / 121) + 1; row++) {
        const x = column * 105, y = row * 121 + (column % 2 ? 60.5 : 0);
        const cell = document.createElement('span');
        cell.className = 'mozzy-session-cell';
        cell.style.left = (x - 70) + 'px'; cell.style.top = (y - 60.5) + 'px';
        cell.innerHTML = '<svg viewBox="0 0 140 121" preserveAspectRatio="none" aria-hidden="true"><polygon points="140,60.5 105,121 35,121 0,60.5 35,0 105,0"/></svg>';
        bg.appendChild(cell);
        if (!reduce && cell.animate) cell.animate([{opacity:0},{opacity:1}], {duration:350,delay:(1-Math.min(1,Math.hypot(x-width/2,y-height/2)/reach))*450,fill:'both'});
      }
    }
  }
  new MutationObserver(sync).observe(wrap, {attributes:true,attributeFilter:['class']});
  sync();
})(jQuery);

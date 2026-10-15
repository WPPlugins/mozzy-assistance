(function () {
  'use strict';

  if (document.body.classList.contains('mozzy-login-logged-out')) {
    try { localStorage.setItem('mozzy-session-signout', String(Date.now())); } catch (error) {}
  }

  const addressLinks = document.querySelectorAll('[data-mozzy-address-directions]');
  if (addressLinks.length) {
    const desktopView = window.matchMedia('(min-width: 1025px)');
    const platform = navigator.userAgentData?.platform || navigator.platform || navigator.userAgent;
    const isMacDesktop = /mac/i.test(platform) && !(navigator.maxTouchPoints > 1);
    function updateAddressDirections() {
      const useAppleMaps = desktopView.matches && isMacDesktop;
      const labels = window.mozzyLoginLabels || {};
      addressLinks.forEach(function (link) {
        link.href = link.getAttribute(useAppleMaps ? 'data-apple-directions' : 'data-google-directions');
        link.title = useAppleMaps ? (labels.appleDirections || 'Open directions in Apple Maps') : (labels.googleDirections || 'Open directions in Google Maps');
        link.setAttribute('target', '_blank');
      });
    }
    updateAddressDirections();
    desktopView.addEventListener('change', updateAddressDirections);
  }

  const card = document.querySelector('#login :is(#loginform, #lostpasswordform, #registerform, #resetpassform)');
  const cardHeader = document.querySelector('#login > .mozzy-login-form-intro');
  if (card && cardHeader && !document.querySelector('#jetpack-sso-wrap, .jetpack-sso-wrap')) {
    card.prepend(cardHeader);
  }

  const detailAnimations = new WeakMap();
  const detailTargets = new WeakMap();
  let switchToken = 0;
  const details = Array.from(document.querySelectorAll('.mozzy-login-detail'));
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  if (Element.prototype.animate && !reducedMotion.matches) {
    // The native name group remains a fallback when scripts or animation are unavailable.
    details.forEach(function (detail) { detail.removeAttribute('name'); });
  }

  function animateDetail(detail, opening) {
    const summary = detail.querySelector('summary');
    if (!summary) {
      return Promise.resolve();
    }

    const startHeight = detail.getBoundingClientRect().height;
    detailAnimations.get(detail)?.cancel();

    detail.open = true;
    detail.style.height = 'auto';
    const borderHeight = detail.offsetHeight - detail.clientHeight;
    const endHeight = opening ? detail.getBoundingClientRect().height : summary.getBoundingClientRect().height + borderHeight;
    detail.style.height = startHeight + 'px';
    detail.style.overflow = 'hidden';
    detail.dataset.mozzyTarget = opening ? 'open' : 'closed';
    detailTargets.set(detail, opening);

    const animation = detail.animate([
      { height: startHeight + 'px' },
      { height: endHeight + 'px' },
    ], { duration: 320, easing: 'cubic-bezier(.22, 1, .36, 1)' });
    detailAnimations.set(detail, animation);
    animation.onfinish = function () {
      if (detailAnimations.get(detail) !== animation) {
        return;
      }
      detail.open = opening;
      detail.style.height = '';
      detail.style.overflow = '';
      delete detail.dataset.mozzyTarget;
      detailTargets.delete(detail);
      detailAnimations.delete(detail);
    };
    return animation.finished.catch(function () {});
  }

  details.forEach(function (detail) {
    const summary = detail.querySelector('summary');
    if (!summary) {
      return;
    }

    summary.addEventListener('click', function (event) {
      const token = ++switchToken;
      const currentTarget = detailTargets.has(detail) ? detailTargets.get(detail) : detail.open;
      const opening = !currentTarget;
      const animate = Boolean(detail.animate) && !reducedMotion.matches;

      if (opening) {
        const others = details.filter(function (other) { return other !== detail && other.open; });
        if (animate && others.length) {
          event.preventDefault();
          const closing = others.map(function (other) {
            return detailTargets.get(other) === false
              ? detailAnimations.get(other)?.finished.catch(function () {}) || Promise.resolve()
              : animateDetail(other, false);
          });
          Promise.all(closing).then(function () {
            if (switchToken === token && !reducedMotion.matches) {
              animateDetail(detail, true);
            }
          });
          return;
        }

        if (!animate) {
          others.forEach(function (other) {
            detailAnimations.get(other)?.cancel();
            other.style.height = '';
            other.style.overflow = '';
            delete other.dataset.mozzyTarget;
            detailTargets.delete(other);
            detailAnimations.delete(other);
            other.open = false;
          });
        }
      }

      if (!animate) {
        return;
      }

      event.preventDefault();
      animateDetail(detail, opening);
    });
  });

  if (document.body.classList.contains('interim-login')) {
    const labels = window.mozzyLoginLabels || {};
    const title = document.querySelector('[data-mozzy-session-title]');
    const message = document.querySelector('[data-mozzy-session-message]');
    try {
      if (window.parent.document.querySelector('#wp-auth-check-wrap')?.dataset.mozzySessionReason === 'signed-out') {
        if (title) title.textContent = labels.signedOutTitle || 'You’ve been signed out';
        if (message) message.textContent = labels.signedOutMessage || 'Sign in again to continue where you left off.';
      }
    } catch (error) {}
    const button = document.querySelector('#wp-submit');
    if (button) button.value = labels.signInAgain || 'Sign in again';
  }

  const form = document.querySelector('#loginform');
  if (form) {
    const nav = document.querySelector('#login > #nav');
    const lostLink = nav?.querySelector('.wp-login-lost-password');
    const passwordRow = form.querySelector('.user-pass-wrap');
    if (lostLink && passwordRow) {
      const help = document.createElement('p');
      help.className = 'mozzy-login-password-help';
      help.appendChild(lostLink);
      passwordRow.insertAdjacentElement('afterend', help);
      if (!nav.querySelector('a')) {
        nav.remove();
      } else {
        Array.from(nav.childNodes).forEach(function (node) {
          if (node.nodeType === Node.TEXT_NODE && node.textContent.trim() === '|') {
            node.remove();
          }
        });
      }
    }
  }

  if (form && document.body.classList.contains('mozzy-login-centered')) {
    try {
      window.sessionStorage.removeItem('mozzy-admin-reveal-pending');
    } catch (error) {
      // Storage can be unavailable in privacy-restricted browser contexts.
    }

    form.addEventListener('submit', function () {
      const button = form.querySelector('#wp-submit');
      const loggingLabel = window.mozzyLoginLabels && window.mozzyLoginLabels.logging || 'Logging now..';
      if (button) {
        if (button.tagName === 'INPUT') {
          button.value = loggingLabel;
        } else {
          button.textContent = loggingLabel;
        }
        button.setAttribute('aria-busy', 'true');
      }

      try {
        window.sessionStorage.setItem('mozzy-admin-reveal-pending', '1');
      } catch (error) {
        // The login continues normally without the reveal effect.
      }
    });
  }

  const toastIcons = {
    success: '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
    info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7h.01"/>',
    warning: '<path d="m12 3 10 18H2L12 3Z"/><path d="M12 9v5M12 17h.01"/>',
    error: '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/>'
  };
  document.querySelectorAll('#login .message, #login #login_error, #login .notice').forEach(function (notice) {
    const labels = window.mozzyLoginLabels || {};
    let status = notice.classList.contains('notice-warning') ? 'warning'
      : (notice.id === 'login_error' || notice.classList.contains('notice-error')) ? 'error'
      : notice.classList.contains('notice-success') ? 'success'
      : notice.id === 'login-message' ? labels.noticeStatus || 'info' : 'info';
    if (notice.id === 'login-message' && document.body.classList.contains('mozzy-login-logged-out')) status = 'success';
    if (!toastIcons[status]) status = 'info';
    notice.classList.add('mozzy-login-toast');
    notice.setAttribute('data-toast-status', status);
    notice.setAttribute('role', status === 'error' || status === 'warning' ? 'alert' : 'status');
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('aria-hidden', 'true');
    icon.classList.add('mozzy-login-toast-icon');
    icon.innerHTML = toastIcons[status];
    notice.prepend(icon);
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'mozzy-login-toast-close';
    close.setAttribute('aria-label', labels.dismissNotice || 'Dismiss notice');
    close.textContent = '×';
    notice.append(close);
    let dismissTimer;
    let leaving = false;
    function dismissToast() {
      if (leaving) return;
      leaving = true;
      window.clearTimeout(dismissTimer);
      if (notice.contains(document.activeElement)) {
        const input = document.querySelector('#login input:not([type="hidden"]):not([type="submit"])');
        if (input) input.focus();
      }
      notice.classList.add('mozzy-login-toast-leaving');
      window.setTimeout(function () {
        if (notice.id) document.querySelectorAll('[aria-describedby]').forEach(function (element) {
          const ids = element.getAttribute('aria-describedby').split(/\s+/).filter(function (id) { return id !== notice.id; });
          if (ids.length) element.setAttribute('aria-describedby', ids.join(' '));
          else element.removeAttribute('aria-describedby');
        });
        notice.remove();
      }, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 200);
    }
    close.addEventListener('click', dismissToast);
    if (status === 'success' || status === 'info') dismissTimer = window.setTimeout(dismissToast, 4000);
  });
}());

(function () {
  'use strict';

  let signingOut = false;
  let redirectTimer;

  function logoutLink(target) {
    const link = target instanceof Element ? target.closest('a[href]') : null;
    if (!link || link.target && link.target !== '_self') {
      return null;
    }

    const url = new URL(link.href, window.location.href);
    return url.origin === window.location.origin
      && /\/wp-login\.php$/.test(url.pathname)
      && url.searchParams.get('action') === 'logout' ? link : null;
  }

  function closeTowardCenter(url) {
    const cells = document.createElement('div');
    cells.className = 'mozzy-logout-cells';
    cells.setAttribute('aria-hidden', 'true');

    const radius = 52;
    const height = Math.sqrt(3) * radius;
    const width = window.innerWidth;
    const viewportHeight = window.innerHeight;
    const centerX = width / 2;
    const centerY = viewportHeight / 2;
    const reach = Math.hypot(centerX, centerY);
    const maxColumn = Math.ceil(centerX / (radius * 1.5)) + 2;
    const maxRow = Math.ceil(centerY / height) + 2;

    for (let column = -maxColumn; column <= maxColumn; column += 1) {
      for (let row = -maxRow; row <= maxRow; row += 1) {
        const x = centerX + column * radius * 1.5;
        const y = centerY + (row + (Math.abs(column % 2) ? .5 : 0)) * height;
        if (x + radius < 0 || x - radius > width || y + height / 2 < 0 || y - height / 2 > viewportHeight) {
          continue;
        }

        const distance = Math.hypot(x - centerX, y - centerY);
        const progress = Math.min(1, distance / reach);
        const fillStart = (1 - progress) * 550;
        const cell = document.createElement('span');
        cell.className = 'mozzy-logout-cell';
        cell.style.width = (radius * 2) + 'px';
        cell.style.height = height + 'px';
        cell.style.left = (x - radius) + 'px';
        cell.style.top = (y - height / 2) + 'px';

        const outline = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        outline.setAttribute('viewBox', '0 0 140 121');
        outline.setAttribute('preserveAspectRatio', 'none');
        outline.setAttribute('aria-hidden', 'true');
        const hexagon = document.createElementNS('http://www.w3.org/2000/svg', 'polygon');
        hexagon.setAttribute('points', '140,60.5 105,121 35,121 0,60.5 35,0 105,0');
        outline.appendChild(hexagon);
        cell.appendChild(outline);
        cells.appendChild(cell);

        cell.animate([
          { offset: 0, opacity: 0 },
          { offset: fillStart / 760, opacity: 0, easing: 'ease-out' },
          { offset: (fillStart + 190) / 760, opacity: 1 },
          { offset: 1, opacity: 1 },
        ], { duration: 760, fill: 'both' });
      }
    }

    document.body.appendChild(cells);
    window.setTimeout(function () {
      cells.classList.add('mozzy-logout-covered');
    }, 760);
    redirectTimer = window.setTimeout(function () {
      window.location.assign(url);
    }, 1000);
  }

  document.addEventListener('click', function (event) {
    if (signingOut || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return;
    }

    const link = logoutLink(event.target);
    if (link) {
      try { localStorage.setItem('mozzy-session-signout', String(Date.now())); } catch (error) {}
    }
    if (!link || window.matchMedia('(prefers-reduced-motion: reduce)').matches || document.hidden || navigator.connection?.saveData || !Element.prototype.animate) {
      return;
    }

    event.preventDefault();
    signingOut = true;
    closeTowardCenter(link.href);
  });

  window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
      window.clearTimeout(redirectTimer);
      document.querySelector('.mozzy-logout-cells')?.remove();
      signingOut = false;
    }
  });
}());

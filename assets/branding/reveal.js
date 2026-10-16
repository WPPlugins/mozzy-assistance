(function () {
  'use strict';

  const key = 'mozzy-admin-reveal-pending';
  let pending = false;

  try {
    pending = window.sessionStorage.getItem(key) === '1';
    window.sessionStorage.removeItem(key);
  } catch (error) {
    return;
  }

  if (!pending || window.matchMedia('(prefers-reduced-motion: reduce)').matches || document.hidden || navigator.connection?.saveData || !Element.prototype.animate) {
    return;
  }

  const root = document.documentElement;
  root.classList.add('mozzy-admin-reveal-pending');
  let expired = false;

  // Never leave the dashboard hidden if the page stalls before it is ready.
  window.setTimeout(function () {
    expired = true;
    document.querySelector('.mozzy-admin-reveal-cells')?.remove();
    root.classList.remove('mozzy-admin-reveal-active', 'mozzy-admin-reveal-show-dashboard', 'mozzy-admin-reveal-pending');
  }, 3200);

  function reveal() {
    if (expired) {
      return;
    }

    if (!document.body.classList.contains('mozzy-admin-theme')) {
      root.classList.remove('mozzy-admin-reveal-pending');
      return;
    }

    const cells = document.createElement('div');
    cells.className = 'mozzy-admin-reveal-cells';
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
        const fillStart = distance < 1 ? 0 : 150 + progress * 500;
        const clearStart = 900 + progress * 300;
        const cell = document.createElement('span');
        cell.className = 'mozzy-admin-reveal-cell';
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
          { offset: fillStart / 1900, opacity: 0, easing: 'ease-out' },
          { offset: (fillStart + 180) / 1900, opacity: 1 },
          { offset: clearStart / 1900, opacity: 1, easing: 'ease-in-out' },
          { offset: (clearStart + 300) / 1900, opacity: 1 },
          { offset: (clearStart + 600) / 1900, opacity: 0 },
        ], { duration: 1900, fill: 'both' });
      }
    }

    document.body.appendChild(cells);
    root.classList.add('mozzy-admin-reveal-active');

    // All cells have arrived before the dashboard begins to appear beneath them.
    window.setTimeout(function () {
      root.classList.add('mozzy-admin-reveal-show-dashboard');
    }, 850);

    window.setTimeout(function () {
      cells.remove();
      root.classList.remove('mozzy-admin-reveal-active', 'mozzy-admin-reveal-show-dashboard', 'mozzy-admin-reveal-pending');
    }, 1950);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', reveal, { once: true });
  } else {
    reveal();
  }
}());

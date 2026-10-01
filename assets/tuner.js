(function () {
  'use strict';

  document.querySelectorAll('.mozzy-tuner-settings .mozzy-setting-switch input[role="switch"]').forEach((input) => {
    const state = input.parentElement.querySelector('[data-mozzy-tuner-switch-state]');
    if (!state) return;
    input.addEventListener('change', () => {
      state.textContent = input.checked ? state.dataset.on : state.dataset.off;
    });
  });

  const button = document.querySelector('[data-mozzy-tuner-checks]');
  const status = document.querySelector('[data-mozzy-tuner-status]');
  const results = document.querySelector('[data-mozzy-tuner-results]');
  if (!button || !status || !results) return;

  const formatBytes = (bytes) => {
    const number = Number(bytes) || 0;
    return number >= 1000000 ? (number / 1000000).toFixed(1) + ' MB' : Math.round(number / 1000) + ' KB';
  };
  const element = (tag, className, content) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (content !== undefined) node.textContent = content;
    return node;
  };
  const localLink = (label, value) => {
    if (!value) return null;
    try {
      const url = new URL(value, window.location.href);
      if (url.origin !== window.location.origin) return null;
      const link = element('a', '', label);
      link.href = url.href;
      return link;
    } catch (error) {
      return null;
    }
  };
  const finding = (title, summary, state, actionLabel, actionUrl) => {
    const row = element('article', 'mozzy-tuner-finding is-' + state);
    const icon = element('span', 'mozzy-tuner-finding-icon', state === 'good' ? '✓' : '!');
    icon.setAttribute('aria-hidden', 'true');
    const content = element('div', 'mozzy-tuner-finding-content');
    const heading = element('div', 'mozzy-tuner-finding-heading');
    heading.append(element('h4', '', title));
    heading.append(element('span', 'mozzy-tuner-finding-label', state === 'critical' ? 'Action needed' : state === 'good' ? 'Healthy' : 'Review'));
    content.append(heading, element('p', '', summary));
    row.append(icon, content);
    const action = localLink(actionLabel, actionUrl);
    if (action) {
      action.className = 'mozzy-tuner-finding-action';
      row.append(action);
    }
    return row;
  };
  const detailList = (row, label, items, renderItem, note) => {
    if (!items.length && !note) return;
    const details = element('details', 'mozzy-tuner-finding-details');
    details.append(element('summary', '', label));
    if (note) details.append(element('p', 'description', note));
    if (items.length) {
      const list = element('ul');
      items.forEach((item) => {
        const li = element('li');
        renderItem(li, item);
        list.append(li);
      });
      details.append(list);
    }
    row.append(details);
  };

  const render = (data) => {
    const autoload = data.autoload || {};
    const optionsOverLimit = Number(autoload.total_bytes) >= Number(autoload.threshold_bytes);
    const images = data.images || {};
    const largeCount = Number(images.large_count) || 0;
    const unavailable = Number(images.unavailable) || 0;
    const cache = data.cache || {};
    const healthUrl = button.dataset.siteHealthUrl;
    const checks = [
      {
        title: 'Scheduled tasks',
        state: cache.scheduled && cache.scheduled.status || 'recommended',
        summary: cache.scheduled && cache.scheduled.label || 'No result available.',
        actionLabel: 'Open Site Health',
        action: healthUrl
      },
      {
        title: 'Persistent object cache',
        state: cache.object && cache.object.status || 'recommended',
        summary: cache.object && cache.object.label || 'No result available.',
        actionLabel: 'Open Site Health',
        action: healthUrl
      },
      {
        title: 'Page cache',
        state: cache.page && cache.page.status || 'recommended',
        summary: cache.page && cache.page.label || 'No result available.',
        actionLabel: 'Open Site Health',
        action: healthUrl
      },
      {
        title: 'Autoloaded options',
        state: optionsOverLimit ? 'recommended' : 'good',
        summary: formatBytes(autoload.total_bytes) + ' across ' + (autoload.count || 0) + ' options. ' + (optionsOverLimit ? 'Above the review point.' : 'Below the review point.'),
        details: (row) => detailList(row, 'Largest options', autoload.largest || [], (li, item) => {
          li.textContent = item.name + ' — ' + formatBytes(item.bytes);
        }, 'Review point: ' + formatBytes(autoload.threshold_bytes) + '. Option values are not shown.')
      },
      {
        title: 'Large images',
        state: largeCount || unavailable ? 'recommended' : 'good',
        summary: (largeCount ? largeCount + ' large images found' : 'No large images found') + ' in the latest ' + (images.scanned || 0) + ' uploads.' + (unavailable ? ' ' + unavailable + ' local files were unavailable.' : ''),
        actionLabel: 'Open Media Library',
        action: largeCount ? button.dataset.mediaUrl : '',
        details: (row) => detailList(row, 'See flagged images', images.large || [], (li, item) => {
          const label = item.title + ' — ' + formatBytes(item.bytes) + (item.width && item.height ? ', ' + item.width + ' × ' + item.height + ' px' : '');
          li.append(localLink(label, item.url) || document.createTextNode(label));
        }, largeCount ? 'Images are flagged at 2 MB or 3000 px in either dimension.' : '')
      }
    ];

    const critical = checks.filter((check) => check.state === 'critical');
    const review = checks.filter((check) => check.state !== 'critical' && check.state !== 'good');
    const healthy = checks.filter((check) => check.state === 'good');
    const summaryParts = [];
    if (critical.length) summaryParts.push(critical.length + ' action needed');
    if (review.length) summaryParts.push(review.length + ' to review');
    if (healthy.length) summaryParts.push(healthy.length + ' healthy');

    results.replaceChildren();
    const summary = element('div', 'mozzy-tuner-summary');
    summary.append(element('strong', '', summaryParts.join(' · ')));
    summary.append(element('span', '', 'Checked at ' + new Date().toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })));
    results.append(summary);

    const addGroup = (title, group, className) => {
      if (!group.length) return;
      const section = element('section', 'mozzy-tuner-group ' + className);
      section.append(element('h3', '', title));
      const list = element('div', 'mozzy-tuner-finding-list');
      group.forEach((check) => {
        const row = finding(check.title, check.summary, check.state, check.actionLabel, check.action);
        if (check.details) check.details(row);
        list.append(row);
      });
      section.append(list);
      results.append(section);
    };
    addGroup('Needs review', critical.concat(review), 'is-review');
    addGroup('Looking good', healthy, 'is-healthy');
    results.hidden = false;
    button.textContent = 'Run checks again';
    status.textContent = 'Checks complete. ' + summaryParts.join(', ') + '.';
    status.classList.add('screen-reader-text');
  };

  button.addEventListener('click', async () => {
    const readyLabel = button.textContent;
    button.disabled = true;
    button.textContent = 'Checking it now...';
    status.classList.add('screen-reader-text');
    status.textContent = 'Checking site health…';
    try {
      const body = new URLSearchParams({ action: 'mozzy_assistance_tuner_checks', nonce: button.dataset.nonce });
      const response = await fetch(button.dataset.ajaxUrl, { method: 'POST', credentials: 'same-origin', body });
      const payload = await response.json();
      if (!response.ok || !payload.success) throw new Error(payload.data && payload.data.message ? payload.data.message : 'The checks could not be completed.');
      render(payload.data);
    } catch (error) {
      button.textContent = readyLabel;
      status.classList.remove('screen-reader-text');
      status.textContent = error.message || 'The checks could not be completed.';
    } finally {
      button.disabled = false;
    }
  });
})();

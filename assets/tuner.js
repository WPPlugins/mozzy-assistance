(function () {
  'use strict';
  const button = document.querySelector('[data-mozzy-tuner-checks]');
  const status = document.querySelector('[data-mozzy-tuner-status]');
  const results = document.querySelector('[data-mozzy-tuner-results]');
  if (!button || !status || !results) return;
  const buttonLabel = button.querySelector('[data-mozzy-tuner-checks-label]');
  const ids = ['scheduled', 'object', 'page', 'autoload', 'images'];
  const titles = {scheduled: 'Scheduled tasks', object: 'Persistent object cache', page: 'Page cache', autoload: 'Autoloaded options', images: 'Large images'};
  const labels = {good: 'Healthy', recommended: 'Review', critical: 'Action needed', unavailable: 'Couldn’t check', unsupported: 'Unsupported', not_applicable: 'Not applicable', pending: 'Checking…'};
  let running = false;
  const previous = {};
  let current = {};
  const node = (tag, className, text) => {
    const item = document.createElement(tag);
    if (className) item.className = className;
    if (text !== undefined) item.textContent = text;
    return item;
  };
  const bytes = (value) => value >= 1000000 ? (value / 1000000).toFixed(1) + ' MB' : Math.round(value / 1000) + ' KB';
  const time = (value) => new Date(value * 1000).toLocaleString(undefined, {dateStyle: 'medium', timeStyle: 'short'});
  const number = (value) => typeof value === 'number' && Number.isFinite(value) && value >= 0;
  const validate = (value, id) => {
    if (!value || value.id !== id || !Object.prototype.hasOwnProperty.call(labels, value.state) || value.state === 'pending' || typeof value.summary !== 'string' || !value.summary.trim() || !number(value.checked_at) || !value.checked_at || !value.data || typeof value.data !== 'object' || Array.isArray(value.data)) throw new Error('This check returned an incomplete result. Try again.');
    if (['unavailable', 'unsupported'].includes(value.state)) return Object.assign({}, value, {data: {}});
    const data = value.data;
    if (['good', 'recommended', 'not_applicable'].includes(value.state)) {
      if (id === 'autoload' && (!number(data.total_bytes) || !Number.isInteger(data.count) || data.count < 0 || !number(data.threshold_bytes) || data.threshold_bytes === 0 || !Array.isArray(data.largest) || !data.largest.every(item => item && typeof item.name === 'string' && number(item.bytes)))) throw new Error('The autoload check returned incomplete data.');
      if (id === 'images' && (!['scanned', 'sample_count', 'unavailable', 'large_count'].every(key => Number.isInteger(data[key]) && data[key] >= 0) || typeof data.incomplete !== 'boolean' || !Array.isArray(data.large) || !data.large.every(item => item && typeof item.title === 'string' && number(item.bytes) && number(item.width) && number(item.height)))) throw new Error('The image check returned incomplete data.');
      if (id === 'images' && (data.incomplete || data.unavailable > 0 || data.scanned !== data.sample_count)) throw new Error('The image scan did not finish.');
      if (id === 'images' && ((data.sample_count === 0) !== (value.state === 'not_applicable'))) throw new Error('The image check returned an inconsistent result.');
      if (id === 'autoload' && ((data.total_bytes >= data.threshold_bytes) !== (value.state === 'recommended'))) throw new Error('The autoload check returned an inconsistent result.');
      if (id === 'images' && data.sample_count > 0 && ((data.large_count > 0) !== (value.state === 'recommended'))) throw new Error('The image check returned an inconsistent result.');
    }
    return value;
  };
  const link = (text, value) => {
    if (!value) return null;
    try {
      const url = new URL(value, window.location.href);
      if (url.origin !== window.location.origin) return null;
      const item = node('a', 'mozzy-tuner-finding-action', text);
      item.href = url.href;
      return item;
    } catch (error) { return null; }
  };
  const details = (row, result) => {
    const data = result.data || {};
    const items = result.id === 'autoload' ? data.largest : result.id === 'images' ? data.large : null;
    if (!Array.isArray(items) || !items.length) return;
    const detail = node('details', 'mozzy-tuner-finding-details');
    detail.append(node('summary', '', result.id === 'autoload' ? 'Largest options' : 'See flagged images'));
    const list = node('ul');
    items.forEach(item => {
      const li = node('li');
      if (result.id === 'autoload') li.textContent = item.name + ' — ' + bytes(item.bytes);
      else {
        const text = item.title + ' — ' + bytes(item.bytes) + (item.width && item.height ? ', ' + item.width + ' × ' + item.height + ' px' : '');
        li.append(link(text, item.url) || document.createTextNode(text));
      }
      list.append(li);
    });
    detail.append(list);
    detail.append(node('p', 'description', result.id === 'autoload' ? 'Review point: ' + bytes(data.threshold_bytes) + '. Option values are not shown.' : 'Latest 200 image uploads; flagged at 2 MB or 3000 px. Showing up to 10 flagged images.'));
    row.append(detail);
  };
  const render = () => {
    results.replaceChildren();
    results.hidden = false;
    const all = ids.map(id => current[id]);
    const count = state => all.filter(item => item.state === state).length;
    const parts = [];
    [['critical', 'action needed'], ['recommended', 'to review'], ['unavailable', 'couldn’t check'], ['unsupported', 'unsupported'], ['not_applicable', 'not applicable'], ['good', 'healthy'], ['pending', 'checking']].forEach(([state, label]) => { if (count(state)) parts.push(count(state) + ' ' + label); });
    const summary = node('div', 'mozzy-tuner-summary');
    summary.append(node('strong', '', parts.join(' · ')));
    results.append(summary);
    const groups = [
      ['Needs attention', ['critical', 'recommended']],
      ['Checking', ['pending']],
      ['Couldn’t complete', ['unavailable', 'unsupported']],
      ['Not applicable', ['not_applicable']],
      ['Looking good', ['good']]
    ];
    groups.forEach(([title, states]) => {
      const items = all.filter(item => states.includes(item.state));
      if (!items.length) return;
      const group = node('section', 'mozzy-tuner-group');
      group.append(node('h3', '', title));
      const list = node('div', 'mozzy-tuner-finding-list');
      items.forEach(result => {
        const row = node('article', 'mozzy-tuner-finding is-' + result.state);
        const icon = node('span', 'mozzy-tuner-finding-icon', result.state === 'good' ? '✓' : ['critical', 'recommended'].includes(result.state) ? '!' : '–');
        icon.setAttribute('aria-hidden', 'true');
        const content = node('div', 'mozzy-tuner-finding-content');
        const heading = node('div', 'mozzy-tuner-finding-heading');
        heading.append(node('h4', '', titles[result.id]), node('span', 'mozzy-tuner-finding-label', labels[result.state]));
        content.append(heading, node('p', '', result.summary));
        if (result.checked_at) content.append(node('p', 'mozzy-tuner-checked-at', 'Checked ' + time(result.checked_at)));
        if (['pending', 'unavailable'].includes(result.state) && previous[result.id]) {
          const old = previous[result.id];
          const stale = node('div', 'mozzy-tuner-stale');
          stale.append(node('strong', '', 'Previous result — out of date'), node('p', '', labels[old.state] + ' · ' + time(old.checked_at)), node('p', '', old.summary));
          content.append(stale);
        }
        row.append(icon, content);
        const action = ['page', 'object', 'scheduled'].includes(result.id) ? link('Open Site Health', button.dataset.siteHealthUrl) : result.id === 'images' && result.data && result.data.large_count ? link('Open Media Library', button.dataset.mediaUrl) : null;
        if (action || result.state === 'unavailable') {
          const actions = node('div', 'mozzy-tuner-result-actions');
          if (action) actions.append(action);
          if (result.state === 'unavailable') {
            const retry = node('button', 'button button-secondary mozzy-action-neutral', 'Retry');
            retry.type = 'button'; retry.disabled = running;
            retry.setAttribute('aria-label', 'Retry ' + titles[result.id]);
            retry.addEventListener('click', () => run([result.id]));
            actions.append(retry);
          }
          row.append(actions);
        }
        details(row, result);
        list.append(row);
      });
      group.append(list);
      results.append(group);
    });
  };
  const request = async (id) => {
    const controller = new AbortController();
    let timer;
    try {
      return await Promise.race([
        (async () => {
          const body = new URLSearchParams({action: 'mozzy_assistance_tuner_checks', nonce: button.dataset.nonce, check: id});
          const response = await fetch(button.dataset.ajaxUrl, {method: 'POST', credentials: 'same-origin', body, signal: controller.signal}).catch(() => { throw new Error('This check could not reach the server. Try again.'); });
          if (response.status === 401 || response.status === 403) throw new Error('Your session or permission changed. Reload the page and try again.');
          let payload;
          try { payload = await response.json(); } catch (error) { throw new Error('This check returned an unreadable response. Try again.'); }
          if (!response.ok || !payload || payload.success !== true || !payload.data || payload.data.schema_version !== 1) throw new Error('This check could not finish. Try again.');
          return validate(payload.data.result, id);
        })(),
        new Promise((resolve, reject) => { timer = setTimeout(() => { controller.abort(); reject(new Error('This check timed out after 15 seconds. Try again.')); }, 15000); })
      ]);
    } finally { clearTimeout(timer); }
  };
  const run = async (selectedIds) => {
    if (running) return;
    running = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    results.setAttribute('aria-busy', 'true');
    buttonLabel.textContent = 'Checking…';
    status.classList.remove('screen-reader-text');
    selectedIds.forEach(id => { current[id] = {id, state: 'pending', summary: 'Waiting for this check.', data: {}}; });
    render();
    let next = 0, completed = 0;
    const worker = async () => {
      while (next < selectedIds.length) {
        const id = selectedIds[next++];
        try {
          current[id] = await request(id);
          if (current[id].state !== 'unavailable') previous[id] = current[id];
        } catch (error) {
          current[id] = {id, state: 'unavailable', summary: error.message || 'This check could not finish. Try again.', data: {}};
        }
        completed++;
        status.textContent = 'Checked ' + completed + ' of ' + selectedIds.length + '.';
        render();
      }
    };
    try {
      status.textContent = 'Checking 0 of ' + ids.length + '.';
      await Promise.all([worker(), worker()]);
      const failed = ids.filter(id => current[id].state === 'unavailable').length;
      status.textContent = failed ? failed + ' checks couldn’t finish. Any previous results are marked out of date.' : 'Checks complete.';
    } finally {
      running = false;
      button.disabled = false;
      button.setAttribute('aria-busy', 'false');
      results.setAttribute('aria-busy', 'false');
      buttonLabel.textContent = 'Run checks again';
      render();
    }
  };
  button.addEventListener('click', () => run(ids));
})();

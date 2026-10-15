(function () {
    var preset = document.querySelector("[data-mozzy-backup-preset]");
    var components = Array.prototype.slice.call(
        document.querySelectorAll("[data-mozzy-backup-component]"),
    );
    var scopeSelects = Array.prototype.slice.call(
        document.querySelectorAll("[data-mozzy-scope-select]"),
    );
    var presetValues = {
        full: {
            backup_database: true,
            backup_uploads: true,
            backup_plugins: true,
            backup_themes: true,
            backup_wordpress_core: true,
            backup_other_content: true,
            plugin: "all",
            theme: "all",
        },
        essential: {
            backup_database: true,
            backup_uploads: true,
            backup_plugins: true,
            backup_themes: true,
            backup_wordpress_core: false,
            backup_other_content: true,
            plugin: "all",
            theme: "all",
        },
    };
    function syncScopeSelects() {
        scopeSelects.forEach(function (select) {
            var key = select.getAttribute("data-mozzy-scope-select");
            var toggle = document.querySelector(
                '[data-mozzy-scope-toggle="' + key + '"]',
            );
            select.disabled = !toggle || !toggle.checked;
            if (select.parentNode)
                select.parentNode.classList.toggle(
                    "is-disabled",
                    select.disabled,
                );
        });
    }
    var childControls = Array.from(document.querySelectorAll('[data-backup-child]'));
    function customSelected() {
        return preset && preset.querySelector('input[value="custom"]').checked;
    }
    function syncCustom() {
        var custom = customSelected();
        document.querySelectorAll('[data-backup-children], [data-backup-custom-help]').forEach(function (panel) { panel.hidden = !custom; });
        scopeSelects.forEach(function (select) { select.hidden = custom; });
        components.forEach(function (parent) {
            var category = parent.name.replace('backup_', '');
            var children = childControls.filter(function (child) { return child.dataset.backupChild === category; });
            var selected = children.filter(function (child) { return child.checked; }).length;
            parent.indeterminate = custom && selected > 0 && selected < children.length;
        });
    }
    function applyPreset() {
        var selected = preset && preset.querySelector("input:checked");
        var values = selected && presetValues[selected.value];
        if (!values) {
            syncScopeSelects();
            syncCustom();
            return;
        }
        components.forEach(function (component) {
            component.checked = !!values[component.name];
        });
        scopeSelects.forEach(function (select) {
            select.value =
                values[select.getAttribute("data-mozzy-scope-select")];
        });
        childControls.forEach(function (child) {
            var category = child.dataset.backupChild;
            child.checked = !!values['backup_' + category] &&
                (!['plugins', 'themes'].includes(category) || values[category === 'plugins' ? 'plugin' : 'theme'] === 'all' || child.dataset.backupActive === 'yes');
        });
        syncScopeSelects();
        syncCustom();
    }
    if (preset) preset.addEventListener("change", applyPreset);
    components.concat(scopeSelects).forEach(function (control) {
        control.addEventListener("change", function () {
            if (preset) preset.querySelector('input[value="custom"]').checked = true;
            var category = control.name.replace('backup_', '');
            if (control.matches('[data-mozzy-backup-component]')) {
                childControls.forEach(function (child) { if (child.dataset.backupChild === category) child.checked = control.checked; });
            } else {
                category = control.dataset.mozzyScopeSelect === 'plugin' ? 'plugins' : 'themes';
                childControls.forEach(function (child) { if (child.dataset.backupChild === category) child.checked = control.value === 'all' || child.dataset.backupActive === 'yes'; });
            }
            syncScopeSelects();
            syncCustom();
        });
    });
    childControls.forEach(function (child) {
        child.addEventListener('change', function () {
            if (preset) preset.querySelector('input[value="custom"]').checked = true;
            var category = child.dataset.backupChild;
            var parent = components.find(function (control) { return control.name === 'backup_' + category; });
            if (parent) parent.checked = childControls.some(function (item) { return item.dataset.backupChild === category && item.checked; });
            syncScopeSelects();
            syncCustom();
        });
    });
    syncScopeSelects();
    syncCustom();
    var connectForm = document.querySelector(
        "[data-mozzy-destination-connect]",
    );
    var destinationForms = Array.prototype.slice.call(
        document.querySelectorAll("[data-mozzy-destination-save]"),
    );
    var testForms = Array.prototype.slice.call(
        document.querySelectorAll("[data-mozzy-destination-test]"),
    );
    if (connectForm) destinationForms.push(connectForm);
    destinationForms = destinationForms.concat(testForms);
    destinationForms.forEach(function (destinationForm) {
        destinationForm.addEventListener("submit", function () {
            var backupButton = document.querySelector(
                "[data-mozzy-backup-now]",
            );
            var destination = document.querySelector(
                "[data-mozzy-destination]",
            );
            var status = document.querySelector(
                "[data-mozzy-destination-status]",
            );
            if (backupButton) {
                backupButton.disabled = true;
                backupButton.setAttribute("aria-disabled", "true");
            }
            if (destinationForm === connectForm && destination)
                destination.open = true;
            if (destinationForm === connectForm && status)
                status.textContent = "Connecting…";
        });
    });
})();

(function () {
    if (document.querySelector("[data-mozzy-auto-refresh]")) {
        window.setTimeout(function () {
            window.location.reload();
        }, 5000);
    }
})();


(function () {
    var card = document.querySelector('[data-mozzy-backup-progress]');
    if (!card || card.dataset.running !== 'yes') return;
    var timer, busy = false, workerBusy = false, delay = 5000, previous = '', stopped = false;
    var connection = card.querySelector('[data-progress-connection]');
    var cancelForm = document.querySelector('[data-progress-cancel]');
    var completionTimer;
    async function collapseCompletedHeader(normalHeader) {
        var hero = card.closest('.mozzy-assistance-hero');
        if (!hero || !normalHeader || !hero.isConnected) return;
        var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (hero.contains(document.activeElement)) {
            var backupButton = document.querySelector('[data-mozzy-backup-now]');
            if (backupButton) backupButton.focus();
        }
        var oldHeight = getComputedStyle(hero).height;
        if (!reduced && hero.animate) {
            await Promise.all(Array.from(hero.children, function (element) {
                return element.animate([{ opacity: 1, filter: 'blur(0px)' }, { opacity: 0, filter: 'blur(6px)' }], { duration: 350, fill: 'forwards', easing: 'ease-in' }).finished.catch(function () {});
            }));
        }
        hero.replaceChildren(...Array.from(normalHeader.childNodes));
        var newHeight = getComputedStyle(hero).height;
        if (!reduced && hero.animate) {
            hero.animate([{ height: oldHeight, overflow: 'hidden' }, { height: newHeight, overflow: 'hidden' }], { duration: 450, easing: 'cubic-bezier(.22, 1, .36, 1)' });
            Array.from(hero.children).forEach(function (element) {
                element.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 300, delay: 100, fill: 'backwards', easing: 'ease-out' });
            });
        }
    }
    window.addEventListener('pagehide', function () { clearTimeout(completionTimer); });
    async function refreshCompletedHistory() {
        var current = document.querySelector('[data-backup-history-slot]');
        if (!current) return;
        var known = new Set(Array.from(current.querySelectorAll('[data-backup-file]'), function (row) { return row.dataset.backupFile; }));
        var response = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(15000) });
        if (!response.ok) throw new Error('Could not refresh recent backups. Refresh the page to reload them.');
        var page = new DOMParser().parseFromString(await response.text(), 'text/html');
        var updated = page.querySelector('[data-backup-history-slot]');
        if (!updated) throw new Error('Could not refresh recent backups. Refresh the page to reload them.');
        var incoming = document.importNode(updated, true);
        // Bring in the server-rendered, nonce-protected dialogs for new rows.
        page.querySelectorAll('dialog[id^="mozzy-restore-"], dialog[id^="mozzy-delete-"]').forEach(function (dialog) {
            if (!document.getElementById(dialog.id)) {
                var copy = document.importNode(dialog, true);
                document.querySelector('.mozzy-assistance-backup').appendChild(copy);
            }
        });
        incoming.querySelectorAll('[data-open-dialog], [data-backup-delete-open]').forEach(function (button) {
            var dialog = incoming.querySelector('#' + (button.dataset.openDialog || button.dataset.backupDeleteOpen)) || document.getElementById(button.dataset.openDialog || button.dataset.backupDeleteOpen);
            if (!dialog) return;
            button.addEventListener('click', function () { dialog.showModal(); });
            if (!dialog.dataset.historyBound) {
                dialog.dataset.historyBound = 'yes';
                dialog.querySelectorAll('[data-close-dialog], [data-backup-delete-close]').forEach(function (close) {
                    close.addEventListener('click', function () { dialog.close(); });
                });
            }
            dialog.addEventListener('close', function () { button.focus(); }, { once: true });
        });
        
        var added = Array.from(incoming.querySelectorAll('[data-backup-file]')).filter(function (row) { return !known.has(row.dataset.backupFile); });
        current.replaceWith(incoming);
        document.dispatchEvent(new Event('mozzy-backup-history-updated'));
        var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        added.forEach(function (row) {
            if (reduced || !row.animate) return;
            Array.from(row.cells).forEach(function (cell) {
                var content = document.createElement('div');
                while (cell.firstChild) content.appendChild(cell.firstChild);
                cell.appendChild(content);
                var height = content.getBoundingClientRect().height;
                content.animate([{ height: '0px', overflow: 'hidden' }, { height: height + 'px', overflow: 'hidden' }], { duration: 240, easing: 'ease-out' });
                content.animate([{ opacity: 0, filter: 'blur(7px)', transform: 'translateY(4px)' }, { opacity: 1, filter: 'blur(0px)', transform: 'translateY(0)' }], { duration: 520, delay: 240, fill: 'backwards', easing: 'ease-out' });
            });
        });
        var announcement = document.createElement('p');
        announcement.className = 'screen-reader-text';
        announcement.setAttribute('role', 'status');
        incoming.appendChild(announcement);
        requestAnimationFrame(function () { announcement.textContent = added.length ? 'New backup added to Recent backups.' : 'Recent backups updated.'; });
        var normalHeader = page.querySelector('.mozzy-assistance-hero');
        return normalHeader && !normalHeader.querySelector('[data-mozzy-backup-progress]') ? document.importNode(normalHeader, true) : null;
    }
    function showCancelling() {
        if (cancelForm) {
            cancelForm.querySelector('button').disabled = true;
            cancelForm.querySelector('button').textContent = 'Cancelling…';
        }
        document.querySelector('[data-progress-state]').textContent = 'Cancelling';
        connection.textContent = 'Cancellation requested. Waiting for the current operation to finish safely.';
    }
    if (cancelForm) cancelForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        showCancelling();
        try {
            var response = await fetch(card.dataset.url, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({action: 'mozzy_assistance_backup_cancel', nonce: card.dataset.nonce})});
            if (!response.ok || !(await response.json()).success) throw new Error('Cancel request failed. Please try again or refresh the page.');
            delay = 5000;
            if (!busy) poll();
        } catch (error) {
            connection.textContent = error instanceof TypeError ? 'Could not confirm the cancellation request. Check the connection and retry cancellation; live status updates will continue.' : error.message;
            cancelForm.querySelector('button').disabled = false;
            cancelForm.querySelector('button').textContent = 'Retry cancellation';
        }
    });
    function schedule() {
        clearTimeout(timer);
        if (!stopped && !document.hidden) timer = setTimeout(poll, delay);
    }
    async function poll() {
        if (busy || stopped || document.hidden) return;
        busy = true;
        var controller = new AbortController();
        var timeout = setTimeout(function () { controller.abort(); }, 15000);
        try {
            var body = new URLSearchParams({action: 'mozzy_assistance_backup_progress', nonce: card.dataset.nonce});
            var response = await fetch(card.dataset.url, {method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal, cache: 'no-store'});
            if (response.status === 403 || response.status === 401) {
                stopped = true;
                throw new Error('Your session expired. Refresh this page to resume progress updates.');
            }
            if (!response.ok) throw new Error('Progress updates paused. Retrying automatically; the backup may still be running.');
            var payload = await response.json();
            if (!payload.success) throw new Error('Progress updates are temporarily unavailable. Retrying…');
            var data = payload.data;
            if (data.feedback) {
                var feedback = data.feedback;
                card.querySelector('[data-progress-heading]').textContent = feedback.heading;
                card.querySelectorAll('[data-backup-step]').forEach(function (step, index) {
                    var state = feedback.steps[index];
                    step.className = 'is-' + state;
                    if (state === 'current') step.setAttribute('aria-current', 'step');
                    else step.removeAttribute('aria-current');
                    step.querySelector('.mozzy-assistance-step-dot').textContent = state === 'complete' ? '✓' : state === 'attention' ? '!' : index + 1;
                    step.querySelector('[data-step-status]').textContent = ' — ' + state;
                });
                var seconds = feedback.started_at ? Math.max(0, (feedback.finished_at || Math.floor(Date.now() / 1000)) - feedback.started_at) : 0;
                card.querySelector('[data-progress-elapsed]').dispatchEvent(new CustomEvent('mozzy-elapsed-sync', { detail: { seconds: seconds, running: data.running } }));
            }
            var signature = JSON.stringify(data);
            delay = signature === previous ? Math.min(15000, delay + 2500) : 5000;
            previous = signature;
            var percent = Math.max(0, Math.min(100, Number(data.progress) || 0));
            card.dataset.running = data.running ? 'yes' : 'no';
            card.dataset.state = data.state;
            document.querySelector('[data-progress-state]').textContent = data.running ? ({processing: 'In progress', retrying: 'Retrying', waiting: 'Waiting for worker', stalled: 'Worker delayed'}[data.worker_state] || 'In progress') : ({success: 'Complete', warning: 'Needs attention', error: 'Failed', cancelled: 'Cancelled'}[data.state] || data.state);
            card.querySelector('[data-progress-message]').textContent = data.message;
            card.querySelector('[role="progressbar"]').setAttribute('aria-valuenow', percent);
            card.querySelector('.mozzy-assistance-progress-fill').style.width = percent + '%';
            card.querySelector('.mozzy-assistance-progress-value').textContent = percent + '% overall · estimated';
            var track = card.querySelector('[role="progressbar"]');
            var unknownTotal = data.running && ['scan', 'verify', 'upload'].includes(data.phase);
            track.dataset.indeterminate = unknownTotal ? 'yes' : 'no';
            track.setAttribute('aria-valuetext', data.message);
            if (unknownTotal) {
                track.removeAttribute('aria-valuenow');
                card.querySelector('.mozzy-assistance-progress-value').textContent = data.phase === 'scan' ? Number(data.files_discovered || 0).toLocaleString() + ' files found' : data.phase === 'verify' ? 'Verifying backup' : 'Saving backup';
            }

            card.querySelector('[data-progress-detail]').textContent = data.running ? data.phase.charAt(0).toUpperCase() + data.phase.slice(1) + ' · Progress is approximate. Backups continue in the background.' : '';
            var age = data.last_progress_at ? Math.max(0, Math.floor(Date.now() / 1000) - data.last_progress_at) : 0;
            var workerMessages = {
                processing: 'Worker is active · Last saved progress ' + age + ' seconds ago.',
                waiting: 'Waiting for the next worker run · Last saved progress ' + age + ' seconds ago.',
                retrying: 'The last step failed. The worker will retry automatically.',
                stalled: 'No checkpoint for ' + age + ' seconds and no active worker. Trying to restart processing; check cron and the backup diagnostics if this continues.'
            };
            connection.textContent = data.running ? (workerMessages[data.worker_state] || 'Last saved progress ' + age + ' seconds ago.') : '';
            var metrics = card.querySelector('[data-progress-metrics]');
            if (metrics && data.last_archive_metrics) {
                var timing = data.last_archive_metrics;
                metrics.textContent = 'Last archive batch: open ' + (timing.open_ms / 1000).toFixed(2) + 's · queue ' + (timing.queue_ms / 1000).toFixed(2) + 's · finalize ' + (timing.close_ms / 1000).toFixed(2) + 's · full restarts ' + (data.archive_restarts || 0);
            }
            if (data.running && data.resume_needed && !workerBusy) {
                workerBusy = true;
                var workerController = new AbortController();
                var workerTimeout = setTimeout(function () { workerController.abort(); }, 60000);
                fetch(card.dataset.url, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({action: 'mozzy_assistance_backup_resume_batch', nonce: card.dataset.nonce}), signal: workerController.signal})
                    .catch(function () { /* Status polling continues independently. */ })
                    .finally(function () { clearTimeout(workerTimeout); workerBusy = false; });
            }
            if (data.running && data.cancel_requested) showCancelling();
            if (!data.running) {
                if (cancelForm) cancelForm.hidden = true;
                stopped = true;
                var actions = document.querySelector('[data-mozzy-backup-actions]');
                if (actions) actions.hidden = true;
                try {
                    var normalHeader = await refreshCompletedHistory();
                    if (normalHeader) completionTimer = setTimeout(function () { collapseCompletedHeader(normalHeader); }, 10000);
                }
                catch (refreshError) { connection.textContent = 'Backup controls could not refresh. Refresh the page to reload them; the result is shown here.'; }
            }
        } catch (error) {
            var networkFailure = error.name === 'AbortError' || error instanceof TypeError;
            connection.textContent = networkFailure
                ? 'Connection to live updates was interrupted. Retrying automatically. The backup may still be running; the figures above are the last confirmed progress.'
                : error.message;
            document.querySelector('[data-progress-state]').textContent = stopped ? 'Updates paused' : 'Reconnecting';
            delay = Math.min(30000, delay * 2);
        } finally {
            clearTimeout(timeout);
            busy = false;
            schedule();
        }
    }
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (!document.hidden && !stopped && !busy) poll();
    });
    schedule();
})();

(function () {
    var help = document.getElementById('mozzy-retention-help');
    if (!help) return;
    document.querySelectorAll('input[name="backup_retention"]').forEach(function (input) {
        input.addEventListener('change', function () {
            if (!input.checked) return;
            var count = Number(input.value);
            help.textContent = count === 1
                ? 'Keep the most recent backup. After a new backup completes successfully, the previous backup is removed.'
                : 'Keep the ' + count + ' most recent backups. After a new backup completes successfully, the oldest is removed if there are more than ' + count + '.';
        });
    });
})();

(function () {
    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-mozzy-destination], .mozzy-application-exports, .mozzy-backup-advanced'));
    var states = new WeakMap();
    var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    function setExpanded(card, expanded) {
        var state = states.get(card);
        if (state.expanded === expanded) return;
        state.expanded = expanded;
        var startHeight = card.getBoundingClientRect().height;
        if (state.animation) {
            state.animation.cancel();
            state.animation = null;
        }
        if (expanded) {
            cards.forEach(function (other) { if (other !== card) setExpanded(other, false); });
        }
        if (reducedMotion.matches || !card.animate) {
            card.open = expanded;
            return;
        }
        card.open = true;
        var endHeight = expanded ? card.getBoundingClientRect().height : state.summary.getBoundingClientRect().height;
        var style = getComputedStyle(card);
        if (!expanded) endHeight += parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth);
        var animation = card.animate([
            { height: startHeight + 'px', overflow: 'hidden' },
            { height: endHeight + 'px', overflow: 'hidden' }
        ], { duration: 260, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' });
        state.animation = animation;
        animation.onfinish = function () {
            if (state.animation !== animation) return;
            card.open = state.expanded;
            state.animation = null;
        };
    }
    cards.forEach(function (card) {
        if (card.id && location.hash === '#' + card.id) card.open = true;
        var summary = card.querySelector('summary');
        states.set(card, { expanded: card.open, animation: null, summary: summary });
        summary.addEventListener('click', function (event) {
            if (event.target.closest('button, input, a, label, select')) return;
            event.preventDefault();
            setExpanded(card, !states.get(card).expanded);
        });
        card.addEventListener('toggle', function () {
            var state = states.get(card);
            if (state.animation) return;
            state.expanded = card.open;
            if (card.open) cards.forEach(function (other) { if (other !== card) setExpanded(other, false); });
        });
    });
    var initial = cards.find(function (card) { return card.open; });
    cards.forEach(function (card) {
        if (initial && card !== initial && card.open) setExpanded(card, false);
    });
})();


(function () {
    var pending = [];
    var actions = ['mozzy_assistance_backup_now', 'mozzy_assistance_backup_delete', 'mozzy_assistance_backup_settings', 'mozzy_assistance_backup_default_destination', 'mozzy_assistance_backup_destination_settings', 'mozzy_assistance_object_storage_settings', 'mozzy_assistance_backup_test_destination', 'mozzy_assistance_google_managed_connect'];
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches('.mozzy-assistance-backup form')) return;
        var action = form.querySelector('input[name="action"]');
        if (!action || actions.indexOf(action.value) === -1) return;
            if (event.defaultPrevented) return;
            if (form.dataset.mozzySubmitting === 'yes') { event.preventDefault(); return; }
            var button = event.submitter || Array.prototype.find.call(form.elements, function (element) { return element.type === 'submit'; });
            if (!button) return;
            var state = { form: form, button: button, html: button.innerHTML, label: button.getAttribute('aria-label'), width: button.style.width, height: button.style.height, disabled: button.disabled };
            pending.push(state);
            form.dataset.mozzySubmitting = 'yes';
            button.style.width = button.getBoundingClientRect().width + 'px';
            button.style.height = button.getBoundingClientRect().height + 'px';
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            var label = action.value === 'mozzy_assistance_backup_now' ? 'Starting backup…' : action.value.indexOf('delete') !== -1 ? 'Deleting…' : action.value.indexOf('test') !== -1 ? 'Testing…' : action.value.indexOf('connect') !== -1 ? 'Connecting…' : 'Saving…';
            button.setAttribute('aria-label', label);
            button.innerHTML = '<span class="mozzy-button-spinner" aria-hidden="true"></span><span class="screen-reader-text" role="status"></span>';
            button.querySelector('[role="status"]').textContent = label;
            button.classList.add('is-mozzy-loading');
    });
    window.addEventListener('pageshow', function () {
        pending.forEach(function (state) {
            var button = state.button;
            button.innerHTML = state.html;
            button.disabled = state.disabled;
            button.style.width = state.width;
            button.style.height = state.height;
            button.removeAttribute('aria-busy');
            if (state.label === null) button.removeAttribute('aria-label'); else button.setAttribute('aria-label', state.label);
            button.classList.remove('is-mozzy-loading');
            delete state.form.dataset.mozzySubmitting;
        });
        pending = [];
    });
})();

(function () {
    var estimate = document.querySelector('[data-backup-size]');
    if (!estimate) return;
    var form = estimate.closest('form');
    var value = estimate.querySelector('[data-backup-size-value]');
    var exclusionField = form.querySelector('[name="backup_excluded_entries"]');
    var exclusions = {};
    try { exclusions = JSON.parse(exclusionField ? exclusionField.value : '{}') || {}; } catch (error) {}
    if (Array.isArray(exclusions)) exclusions = {};
    function pathContains(root, path) {
        return path === root || path.startsWith(root + '/');
    }
    function excludedRoots(category) {
        var paths = (exclusions[category] || []).slice().sort(function (a, b) { return a.length - b.length; });
        return paths.filter(function (path, index) { return !paths.slice(0, index).some(function (parent) { return pathContains(parent, path); }); });
    }
    function entryExcluded(category, name) {
        var path = name.replace(/\/$/, '');
        return excludedRoots(category).some(function (root) { return pathContains(root, path); });
    }
    var expandedFolders = new Set();
    var folderEntries = null;
    var folderPanels = Array.from(form.querySelectorAll('[data-backup-folder-sizes]'));
    var buckets = null, shown = 0, frame = null, timer = null, failures = 0;
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    function format(bytes) {
        if (bytes < 1024) return Math.round(bytes) + ' B';
        var units = ['KB', 'MB', 'GB', 'TB'];
        var index = Math.min(3, Math.floor(Math.log(bytes) / Math.log(1024)) - 1);
        return (bytes / Math.pow(1024, index + 1)).toFixed(1) + ' ' + units[index];
    }
    function childSelected(category, child, custom) {
        var parent = form.querySelector('[name="backup_' + category + '"]');
        if (!parent || !parent.checked) return false;
        var selected = Array.from(form.querySelectorAll('[data-backup-child="' + category + '"]')).filter(function (input) { return input.checked; }).map(function (input) { return input.value; });
        if (custom) return selected.includes(child);
        if (['plugins', 'themes'].includes(category)) {
            var kind = category === 'plugins' ? 'plugin' : 'theme';
            var scope = form.querySelector('[name="backup_' + kind + '_scope"]');
            if (scope.value === 'active') return selected.includes(child);
        }
        return true;
    }
    function updateFolderSizes(custom) {
        folderPanels.forEach(function (panel) {
            var category = panel.dataset.backupFolderSizes;
            var status = panel.querySelector('[data-content-sizes-status]');
            var list = panel.querySelector('[data-content-sizes-list]');
            list.replaceChildren();
            list.hidden = true;
            if (!folderEntries) { status.hidden = false; status.textContent = 'Updating folder sizes…'; return; }
            var groups = folderEntries[category] || {};
            var omitted = excludedRoots(category);
            var totals = new Map();
            Object.keys(groups).forEach(function (group) {
                var selected = childSelected(category, group, custom);
                Object.keys(groups[group]).forEach(function (name) {
                    var entry = totals.get(name) || { name: name, bytes: 0, selectedBytes: 0, eligibleBytes: 0 };
                    var bytes = groups[group][name];
                    entry.bytes += bytes;
                    if (selected) {
                        entry.eligibleBytes += bytes;
                        var removed = 0;
                        var key = name.replace(/\/$/, '');
                        if (entryExcluded(category, name)) removed = bytes;
                        else if (name.endsWith('/')) {
                            omitted.forEach(function (path) {
                                if (pathContains(key, path)) removed += groups[group][path + '/'] || groups[group][path] || 0;
                            });
                        }
                        entry.selectedBytes += Math.max(0, bytes - removed);
                    }
                    totals.set(name, entry);
                });
            });
            // Keep the tiny root placeholder in backups, but omit its row unless explicitly excluded.
            if (!entryExcluded(category, 'index.php')) totals.delete('index.php');
            var children = new Map();
            totals.forEach(function (entry) {
                var key = entry.name.replace(/\/$/, '');
                var slash = key.lastIndexOf('/');
                var parent = slash < 0 ? '' : key.slice(0, slash + 1);
                if (!children.has(parent)) children.set(parent, []);
                children.get(parent).push(entry);
            });
            children.forEach(function (entries) { entries.sort(function (a, b) { return b.bytes - a.bytes || a.name.localeCompare(b.name); }); });
            function render(parent, container) {
                (children.get(parent) || []).forEach(function (entry) {
                    var key = entry.name.replace(/\/$/, '');
                    var expandable = children.has(entry.name) && entry.name.endsWith('/');
                    var wrapper = document.createElement(expandable ? 'details' : 'div');
                    wrapper.className = 'mozzy-folder-node';
                    var row = document.createElement(expandable ? 'summary' : 'div');
                    row.className = 'mozzy-folder-row';
                    var label = document.createElement('label');
                    var checkbox = document.createElement('input');
                    var excluded = entryExcluded(category, entry.name);
                    var inherited = omitted.some(function (path) { return path !== key && pathContains(path, key); });
                    checkbox.type = 'checkbox';
                    checkbox.checked = !excluded;
                    checkbox.disabled = inherited;
                    checkbox.indeterminate = !excluded && omitted.some(function (path) { return path !== key && pathContains(key, path); });
                    checkbox.setAttribute('aria-label', 'Include ' + entry.name + ' in backup');
                    checkbox.addEventListener('change', function () {
                        var remaining = (exclusions[category] || []).filter(function (path) { return !pathContains(key, path); });
                        if (!checkbox.checked) remaining.push(key);
                        exclusions[category] = remaining;
                        if (exclusionField) exclusionField.value = JSON.stringify(exclusions);
                        update();
                    });
                    var text = document.createElement('span');
                    text.textContent = key.slice(key.lastIndexOf('/') + 1) + (entry.name.endsWith('/') ? '/' : '');
                    text.title = entry.name;
                    label.append(checkbox, text);
                    var size = document.createElement('span');
                    size.className = 'mozzy-folder-size';
                    size.textContent = format(entry.bytes);
                    if (excluded) {
                        var badge = document.createElement('span');
                        badge.className = 'mozzy-folder-excluded';
                        badge.textContent = 'Excluded';
                        if (inherited) badge.title = 'Excluded by its parent folder';
                        size.appendChild(badge);
                    }
                    else if (!entry.eligibleBytes) size.textContent += ' · Not selected';
                    else if (entry.selectedBytes < entry.bytes) size.textContent += ' · ' + format(entry.selectedBytes) + ' selected';
                    row.append(label, size);
                    wrapper.appendChild(row);
                    if (expandable) {
                        var nested = document.createElement('div');
                        nested.className = 'mozzy-folder-tree';
                        wrapper.appendChild(nested);
                        var expandedKey = category + ':' + entry.name;
                        wrapper.open = expandedFolders.has(expandedKey);
                        if (wrapper.open) render(entry.name, nested);
                        wrapper.addEventListener('toggle', function () {
                            if (wrapper.open) {
                                expandedFolders.add(expandedKey);
                                if (!nested.childElementCount) render(entry.name, nested);
                            } else expandedFolders.delete(expandedKey);
                        });
                    }
                    container.appendChild(wrapper);
                });
            }
            render('', list);
            list.hidden = totals.size === 0;
            status.hidden = totals.size > 0;
            status.textContent = 'No folders or other files to show.';
        });
    }
    function update() {
        if (!buckets) return;
        var custom = form.querySelector('[name="backup_preset"]:checked').value === 'custom';
        updateFolderSizes(custom);
        var total = 0;
        Object.keys(buckets).forEach(function (category) {
            Object.keys(buckets[category]).forEach(function (child) {
                if (childSelected(category, child, custom)) total += buckets[category][child];
            });
        });
        if (folderEntries) {
            Object.keys(folderEntries).forEach(function (category) {
                Object.keys(folderEntries[category]).forEach(function (child) {
                    if (!childSelected(category, child, custom)) return;
                    excludedRoots(category).forEach(function (path) {
                        total -= folderEntries[category][child][path + '/'] || folderEntries[category][child][path] || 0;
                    });
                });
            });
        }
        total = Math.max(0, total);
        cancelAnimationFrame(frame);
        var start = shown, started = performance.now();
        function tick(now) {
            var progress = reduced.matches ? 1 : Math.min(1, (now - started) / 320);
            shown = start + (total - start) * (1 - Math.pow(1 - progress, 3));
            value.textContent = format(shown);
            if (progress < 1) frame = requestAnimationFrame(tick);
        }
        frame = requestAnimationFrame(tick);
        estimate.setAttribute('aria-label', 'Estimated source size ' + format(total) + '. Final archive size depends on compression.');
    }
    var detail = document.createElement('small');
    detail.className = 'mozzy-size-freshness';
    estimate.appendChild(detail);
    function display(data) {
        folderEntries = data.folder_entries || null;
        if (data.buckets) { buckets = data.buckets; update(); }
        var age = data.measured_at ? Math.max(0, Math.floor((Date.now() / 1000 - data.measured_at) / 60)) : null;
        var when = age === null ? '' : (age < 1 ? 'Just updated' : (age < 60 ? age + ' min ago' : Math.floor(age / 60) + ' hr ago'));
        detail.textContent = data.complete ? when : (data.paused ? 'Refresh waits for backup or restore' : 'Updating…') + (when ? ' · ' + when : '');
        estimate.querySelector('[data-backup-size-label]').textContent = age === null && !data.complete ? 'Size found so far' : (data.partial ? 'Estimated size (partial)' : 'Estimated source size');
        document.getElementById('mozzy-size-tooltip').textContent = 'Estimated size before compression. The last completed estimate remains visible while refreshing.' + (data.partial && data.complete ? ' Some files could not be measured.' : '');
    }
    var initial = null;
    try { initial = JSON.parse(estimate.dataset.cached || 'null'); } catch (error) {}
    if (initial) { display(Object.assign({}, initial, { complete: true })); }
    form.addEventListener('change', update);
    async function load() {
        if (document.hidden) { timer = setTimeout(load, 2000); return; }
        try {
            var response = await fetch(estimate.dataset.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'mozzy_assistance_backup_size', nonce: estimate.dataset.nonce }), signal: AbortSignal.timeout(20000) });
            if (!response.ok) throw new Error('Size unavailable');
            var payload = await response.json();
            if (!payload.success) throw new Error('Size unavailable');
            failures = 0;
            display(payload.data);
            if (!payload.data.complete) {
                if (!buckets) value.textContent = payload.data.paused ? 'Waiting for backup…' : 'Calculating…';
                timer = setTimeout(load, payload.data.paused ? 10000 : 3000);
            } else {
                timer = setTimeout(load, 15 * 60 * 1000);
            }
        } catch (error) {
            if (++failures < 3) timer = setTimeout(load, 3000 * failures);
            else if (buckets) detail.textContent = 'Refresh unavailable · showing last estimate';
            else value.textContent = 'Unavailable';
        }
    }
    window.addEventListener('pagehide', function () { clearTimeout(timer); cancelAnimationFrame(frame); });
    load();
})();

(function () {
    document.querySelectorAll('[data-backup-delete-open]').forEach(function (button) {
        var dialog = document.getElementById(button.dataset.backupDeleteOpen);
        if (!dialog) return;
        button.addEventListener('click', function () { dialog.showModal(); });
        dialog.querySelector('[data-backup-delete-close]').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('close', function () { button.focus(); });
    });
})();

(function () {
    var hero = document.querySelector('.mozzy-assistance-hero');
    var progress = hero && hero.querySelector('.mozzy-assistance-progress-card');
    if (!progress || !hero.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var height = hero.getBoundingClientRect().height;
    hero.animate([{ height: '145px', overflow: 'hidden' }, { height: height + 'px', overflow: 'hidden' }], { duration: 520, easing: 'cubic-bezier(.22, 1, .36, 1)' });
    progress.animate([{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 380, delay: 120, fill: 'backwards', easing: 'ease-out' });
})();

(function () {
    var elapsed = document.querySelector('[data-progress-elapsed]');
    if (!elapsed) return;
    var seconds = Number(elapsed.dataset.elapsedSeconds) || 0;
    var anchor = performance.now(), running = true, last = -1, animation = null;
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    elapsed.textContent = 'Elapsed: ';
    var value = document.createElement('span');
    value.className = 'mozzy-elapsed-value';
    elapsed.appendChild(value);
    function render() {
        var total = seconds + (running ? Math.floor((performance.now() - anchor) / 1000) : 0);
        if (total === last) return;
        var hours = Math.floor(total / 3600), minutes = Math.floor(total % 3600 / 60);
        value.textContent = (hours ? hours + 'h ' : '') + minutes + 'm ' + total % 60 + 's';
        if (last !== -1 && !reduced.matches && value.animate) {
            if (animation) animation.cancel();
            animation = value.animate([{ opacity: .45, transform: 'translateY(2px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
        }
        last = total;
    }
    elapsed.addEventListener('mozzy-elapsed-sync', function (event) {
        seconds = Math.max(0, Math.floor(event.detail.seconds));
        anchor = performance.now();
        running = !!event.detail.running;
        render();
    });
    render();
    var timer = setInterval(render, 200);
    window.addEventListener('pagehide', function () { clearInterval(timer); });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { render(); timer = setInterval(render, 200); } });
})();


(function () {
    document.querySelectorAll('[data-component-scope]').forEach(function (group) {
        var kind = group.dataset.componentScope;
        var select = document.querySelector('[data-mozzy-scope-select="' + kind + '"]');
        var parent = document.querySelector('[data-mozzy-scope-toggle="' + kind + '"]');
        var form = group.closest('form');
        var children = Array.from(form.querySelectorAll('[data-backup-child="' + (kind === 'plugin' ? 'plugins' : 'themes') + '"]'));
        function sync() {
            var custom = form.querySelector('[name="backup_preset"]:checked').value === 'custom';
            var all = children.every(function (child) { return child.checked; });
            var active = children.every(function (child) { return child.checked === (child.dataset.backupActive === 'yes'); });
            group.querySelectorAll('input').forEach(function (radio) {
                radio.disabled = !parent.checked;
                radio.checked = parent.checked && (custom ? (radio.value === 'all' ? all : active && !all) : radio.value === select.value);
            });
        }
        group.addEventListener('change', function (event) {
            if (event.target.type !== 'radio') return;
            select.value = event.target.value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        form.addEventListener('change', sync);
        sync();
    });
})();


(function () {
    var active = null, hideTimer = null;
    var margin = 12, gap = 8;
    function position() {
        if (!active) return;
        var tip = active.tip, rect = active.trigger.getBoundingClientRect();
        var viewport = window.visualViewport;
        var leftEdge = viewport ? viewport.offsetLeft : 0;
        var topEdge = viewport ? viewport.offsetTop : 0;
        var width = viewport ? viewport.width : window.innerWidth;
        var height = viewport ? viewport.height : window.innerHeight;
        tip.style.maxWidth = Math.min(310, Math.max(0, width - margin * 2)) + 'px';
        tip.style.maxHeight = Math.max(0, height - margin * 2) + 'px';
        var bounds = tip.getBoundingClientRect();
        var above = rect.top - topEdge - gap - margin;
        var below = topEdge + height - rect.bottom - gap - margin;
        var top = below >= bounds.height || below >= above ? rect.bottom + gap : rect.top - bounds.height - gap;
        var left = rect.left + rect.width / 2 - bounds.width / 2;
        tip.style.left = Math.max(leftEdge + margin, Math.min(left, leftEdge + width - bounds.width - margin)) + 'px';
        tip.style.top = Math.max(topEdge + margin, Math.min(top, topEdge + height - bounds.height - margin)) + 'px';
    }
    function close() {
        clearTimeout(hideTimer);
        if (active) active.tip.hidden = true;
        active = null;
    }
    function show(entry) {
        clearTimeout(hideTimer);
        if (active && active !== entry) active.tip.hidden = true;
        active = entry;
        entry.tip.hidden = false;
        position();
    }
    function later() { clearTimeout(hideTimer); hideTimer = setTimeout(close, 140); }
    var initialized = new WeakSet();
    var tooltipIndex = 0;
    function initializeTooltips() {
    var triggers = Array.from(document.querySelectorAll('.mozzy-assistance-backup button[aria-describedby], .mozzy-backup-icon-choice[aria-describedby], [data-backup-size-value][aria-describedby], [data-action-tooltip]'));
    triggers.forEach(function (trigger) {
        if (initialized.has(trigger)) return;
        initialized.add(trigger);
        var index = tooltipIndex++;
        var tip;
        if (trigger.hasAttribute('data-action-tooltip')) {
            tip = document.createElement('span');
            tip.id = 'mozzy-action-tip-' + index;
            tip.textContent = trigger.dataset.actionTooltip;
            tip.setAttribute('role', 'tooltip');
            trigger.setAttribute('aria-describedby', tip.id);
        } else tip = document.getElementById(trigger.getAttribute('aria-describedby'));
        if (!tip) return;
        tip.className = 'mozzy-smart-tooltip';
        tip.hidden = true;
        document.body.appendChild(tip);
        var entry = { trigger: trigger, tip: tip };
        trigger.addEventListener('mouseenter', function () { show(entry); });
        trigger.addEventListener('mouseleave', function () { if (!trigger.contains(document.activeElement)) later(); });
        trigger.addEventListener('focusin', function () { show(entry); });
        trigger.addEventListener('focusout', later);
        trigger.addEventListener('click', function () { if (trigger.hasAttribute('data-action-tooltip')) close(); else show(entry); });
        tip.addEventListener('mouseenter', function () { clearTimeout(hideTimer); });
        tip.addEventListener('mouseleave', function () { if (!trigger.contains(document.activeElement)) later(); });
        new ResizeObserver(function () { if (active === entry) position(); }).observe(tip);
    });
    }
    initializeTooltips();
    document.addEventListener('mozzy-backup-history-updated', function () { close(); initializeTooltips(); });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape') close(); });
    document.addEventListener('click', function (event) { if (active && !active.trigger.contains(event.target) && !active.tip.contains(event.target)) close(); });
    window.addEventListener('scroll', position, true);
    window.addEventListener('resize', position);
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', position);
        window.visualViewport.addEventListener('scroll', position);
    }
})();

(function () {
    var dialog = document.getElementById('mozzy-encryption-dialog');
    var input = document.querySelector('input[name="backup_encryption"]');
    if (!dialog || !input) return;
    var trigger = input.closest('label');
    var feedback = dialog.querySelector('[data-encryption-feedback]');
    var enable = dialog.querySelector('[data-encryption-enable]');
    var disable = dialog.querySelector('[data-encryption-disable]');
    function open() {
        disable.hidden = !input.checked;
        enable.textContent = input.checked ? 'Done' : 'Enable encryption';
        dialog.showModal();
    }
    trigger.addEventListener('click', function (event) { event.preventDefault(); setTimeout(open, 0); });
    dialog.querySelector('[data-encryption-close]').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', function () { input.focus(); });
    async function toggle(enabled) {
        enable.disabled = true; disable.disabled = true;
        feedback.textContent = 'Saving…';
        try {
            var response = await fetch(dialog.dataset.url, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({action: 'mozzy_encryption_toggle', nonce: dialog.dataset.nonce, enabled: enabled ? 'yes' : 'no'})});
            var result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.data && result.data.message || 'Could not save encryption settings.');
            input.checked = result.data.enabled;
            input.dispatchEvent(new Event('change', {bubbles:true}));
            feedback.textContent = '';
            dialog.close();
        } catch (error) { feedback.textContent = error.message; }
        finally { enable.disabled = dialog.dataset.ready !== 'yes'; disable.disabled = false; }
    }
    enable.addEventListener('click', function () { if (input.checked) dialog.close(); else toggle(true); });
    disable.addEventListener('click', function () { toggle(false); });
    dialog.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            var button = form.querySelector('button[type="submit"]');
            if (button.disabled) return;
            button.disabled = true; feedback.textContent = 'Preparing your recovery key…';
            try {
                var data = new FormData(form); data.append('modal_request', '1');
                var response = await fetch(form.action, {method:'POST', credentials:'same-origin', body:data});
                if (!response.ok) { var error = await response.json().catch(function () { return null; }); throw new Error(error && error.data && error.data.message || 'Could not prepare the recovery key. Please try again.'); }
                if (data.get('action') === 'mozzy_assistance_encryption_generate') {
                    var blob = await response.blob();
                    if (!response.headers.get('Content-Disposition') || !response.headers.get('Content-Disposition').includes('attachment')) throw new Error('Key generation failed. Refresh and try again.');
                    var url = URL.createObjectURL(blob), link = document.createElement('a');
                    link.href = url; link.download = 'mozzy-recovery-key.json'; document.body.appendChild(link); link.click(); link.remove();
                    setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
                    feedback.textContent = 'Recovery key download started. Keep the file somewhere safe, then enable encryption.';
                } else {
                    var result = await response.json();
                    if (!result.success) throw new Error(result.data.message || 'Import failed.');
                    feedback.textContent = result.data.message;
                    form.reset();
                }
                dialog.dataset.ready = 'yes'; enable.disabled = false;
            } catch (error) { feedback.textContent = error.message; }
            finally { button.disabled = false; }
        });
    });
})();

(function () {
    var preset = document.querySelector('[data-mozzy-backup-preset]');
    var grid = document.querySelector('[data-mozzy-backup-components]');
    if (!preset || !grid || !grid.animate) return;
    var animations = [];
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    preset.addEventListener('change', function () {
        animations.forEach(function (animation) { animation.cancel(); });
        animations = [];
        if (reduced.matches) return;
        var previousHeight = grid.getBoundingClientRect().height;
        queueMicrotask(function () {
            var height = grid.getBoundingClientRect().height;
            if (Math.abs(height - previousHeight) > 1) {
                animations.push(grid.animate([
                    { height: previousHeight + 'px', overflow: 'hidden' },
                    { height: height + 'px', overflow: 'hidden' }
                ], { duration: 340, easing: 'cubic-bezier(.22, 1, .36, 1)' }));
            }
            Array.from(grid.children).forEach(function (card, index) {
                var opacity = getComputedStyle(card).opacity;
                animations.push(card.animate([
                    { opacity: .15, transform: 'translateY(7px)' },
                    { opacity: opacity, transform: 'translateY(0)' }
                ], { duration: 260, delay: index * 35, fill: 'backwards', easing: 'ease-out' }));
            });
        });
    }, true);
    reduced.addEventListener('change', function () {
        if (reduced.matches) animations.forEach(function (animation) { animation.cancel(); });
    });
})();

(function () {
    var dialog = document.querySelector('[data-guided-restore-modal]');
    var trigger = document.querySelector('[data-guided-restore-open]');
    if (!dialog) return;
    var key = 'mozzy-guided-restore:' + dialog.dataset.restoreKey;
    var acknowledgementKey = 'mozzy-guided-restore-acknowledgement';
    function syncAcknowledgement() {
        var indicator = document.querySelector('[data-guided-restore-open]');
        if (!indicator) return;
        try { indicator.hidden = localStorage.getItem(acknowledgementKey) === indicator.dataset.guidedRestoreResult; } catch (error) {}
    }
    syncAcknowledgement();
    document.addEventListener('mozzy-backup-history-updated', syncAcknowledgement);
    dialog.querySelector('[data-guided-restore-acknowledge]').addEventListener('click', function () {
        var indicator = document.querySelector('[data-guided-restore-open]');
        if (indicator) {
            try { localStorage.setItem(acknowledgementKey, indicator.dataset.guidedRestoreResult); } catch (error) {}
            indicator.hidden = true;
        }
        dialog.close();
        var backupButton = document.querySelector('[data-mozzy-backup-now]');
        if (backupButton) backupButton.focus();
    });
    function remember(value) { try { sessionStorage.setItem(key, value); } catch (error) {} }
    document.addEventListener('click', function (event) {
        var indicator = event.target.closest('[data-guided-restore-open]');
        if (!indicator) return;
        trigger = indicator;
        remember('open');
        dialog.showModal();
    });
    dialog.querySelector('[data-guided-restore-close]').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', function () { remember('closed'); var current = document.querySelector('[data-guided-restore-open]'); if (current && !current.hidden) current.focus(); });
    var saved;
    try { saved = sessionStorage.getItem(key); } catch (error) {}
    if (trigger && !trigger.hidden && (saved === 'open' || (dialog.dataset.active === 'yes' && saved !== 'closed'))) dialog.showModal();
})();

(function () {
    document.addEventListener('click', function (event) {
        var close = event.target.closest('[data-backup-warning-close]');
        if (!close) return;
        var warning = close.closest('[data-backup-result-warning]');
        if (warning) warning.remove();
        var backupButton = document.querySelector('[data-mozzy-backup-now]');
        if (backupButton) backupButton.focus();
    });
})();


(function () {
    var items = Array.from(document.querySelectorAll('.mozzy-overview-main > details.mozzy-overview-privacy'));
    if (!items.length) return;
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var states = new Map();
    function setOpen(item, open) {
        var state = states.get(item);
        var start = item.getBoundingClientRect().height;
        state.open = open;
        if (state.animation) { state.animation.cancel(); state.animation = null; }
        item.style.height = '';
        item.open = open;
        var end = item.getBoundingClientRect().height;
        if (reduced.matches || !item.animate) { item.style.overflow = ''; return; }
        item.open = true;
        item.style.height = start + 'px';
        item.style.overflow = 'hidden';
        var animation = item.animate([{height: start + 'px'}, {height: end + 'px'}], {duration: 280, easing: 'cubic-bezier(.2,.7,.2,1)'});
        state.animation = animation;
        animation.onfinish = function () {
            if (state.animation !== animation) return;
            item.open = state.open;
            item.style.height = '';
            item.style.overflow = '';
            state.animation = null;
        };
    }
    items.forEach(function (item) {
        item.removeAttribute('name');
        states.set(item, {open: item.open, animation: null});
        item.querySelector('summary').addEventListener('click', function (event) {
            event.preventDefault();
            var open = !states.get(item).open;
            if (open) items.forEach(function (other) { if (other !== item && states.get(other).open) setOpen(other, false); });
            setOpen(item, open);
        });
    });
    reduced.addEventListener('change', function () {
        items.forEach(function (item) {
            var state = states.get(item);
            if (state.animation) { state.animation.cancel(); state.animation = null; }
            item.open = state.open;
            item.style.height = '';
            item.style.overflow = '';
        });
    });
})();

(function () {
    document.addEventListener('click', function (event) {
        var open = event.target.closest('[data-open-dialog]');
        if (open) {
            var modal = document.getElementById(open.dataset.openDialog);
            if (modal && !modal.open) { modal.showModal(); modal.addEventListener('close', function () { open.focus(); }, {once: true}); }
        }
        var close = event.target.closest('[data-close-dialog]');
        if (close) { var modal = close.closest('dialog'); if (modal) modal.close(); }
    });
})();

// Dismiss only this notice; the saved diagnostic report remains available.
document.addEventListener('click', function (event) {
    var close = event.target.closest('[data-diagnostic-close]');
    if (close) close.closest('[data-backup-diagnostic]').remove();
});

(function () {
    var toggle = document.querySelector('[data-diagnostics-toggle]');
    if (!toggle) return;
    toggle.addEventListener('change', async function () {
        var requested = toggle.checked;
        var feedback = document.querySelector('[data-diagnostics-feedback]');
        toggle.disabled = true;
        feedback.textContent = 'Saving…';
        try {
            var response = await fetch(toggle.dataset.url, {method: 'POST', credentials: 'same-origin', signal: AbortSignal.timeout(15000), body: new URLSearchParams({action: 'mozzy_diagnostics_visibility', nonce: toggle.dataset.nonce, enabled: requested ? 'yes' : 'no'})});
            var result = await response.json();
            if (!response.ok || !result.success || result.data.enabled !== requested) throw new Error('Save failed');
            document.querySelectorAll('[data-diagnostic-content]').forEach(function (panel) { panel.hidden = !requested; });
            feedback.textContent = requested ? 'Diagnostics shown. Preference saved.' : 'Diagnostics hidden. Preference saved.';
        } catch (error) {
            toggle.checked = !requested;
            feedback.textContent = 'Could not save this preference. Please try again.';
        } finally { toggle.disabled = false; }
    });
})();

(function () {
    var card = document.querySelector('.mozzy-backup-advanced');
    if (!card) return;
    var summary = card.querySelector('summary');
    var expanded = card.open;
    var animation = null;
    summary.addEventListener('click', function (event) {
        event.preventDefault();
        var start = card.getBoundingClientRect().height;
        expanded = !expanded;
        if (animation) { animation.cancel(); animation = null; }
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !card.animate) {
            card.open = expanded;
            return;
        }
        card.open = true;
        var style = getComputedStyle(card);
        var end = expanded ? card.getBoundingClientRect().height : summary.getBoundingClientRect().height + parseFloat(style.paddingTop) + parseFloat(style.paddingBottom) + parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth);
        var current = card.animate([
            {height: start + 'px', overflow: 'hidden'},
            {height: end + 'px', overflow: 'hidden'}
        ], {duration: 260, easing: 'cubic-bezier(0.22, 1, 0.36, 1)'});
        animation = current;
        current.onfinish = function () {
            if (animation !== current) return;
            card.open = expanded;
            animation = null;
        };
    });
})();

(function () {
    document.querySelectorAll('[data-backup-children]').forEach(function (list) {
        function update() {
            var overflowing = list.scrollHeight > list.clientHeight + 2 && list.clientHeight > 0;
            list.classList.toggle('has-more-below', overflowing && list.scrollTop + list.clientHeight < list.scrollHeight - 2);
            list.classList.toggle('has-more-above', overflowing && list.scrollTop > 2);
            if (overflowing) { list.tabIndex = 0; list.setAttribute('aria-label', list.dataset.backupChildren.replace(/_/g, ' ') + ' selection'); }
            else { list.removeAttribute('tabindex'); list.removeAttribute('aria-label'); }
        }
        list.addEventListener('scroll', update, {passive: true});
        new ResizeObserver(update).observe(list);
        new MutationObserver(update).observe(list, {attributes: true, attributeFilter: ['hidden']});
        update();
    });
})();


(function () {
    'use strict';
    var form = document.querySelector('[data-mozzy-support-form]');
    if (!form) return;
    var button = form.querySelector('[type="submit"]');
    var status = form.querySelector('[data-support-status]');
    var lastPayload = null;
    var busy = false;
    function uuid() {
        return '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, function (c) {
            return (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16);
        });
    }
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        var fields = new FormData(form);
        var payload = JSON.stringify([fields.get('email'), fields.get('topic'), fields.get('message'), fields.get('include_details')]);
        // Reuse the same reference after a timeout; changed drafts are new submissions.
        if (lastPayload !== null && payload !== lastPayload) form.elements.request_id.value = uuid();
        lastPayload = payload;
        fields.set('request_id', form.elements.request_id.value);
        busy = true;
        button.disabled = true;
        button.textContent = 'Sending…';
        form.setAttribute('aria-busy', 'true');
        var inputs = Array.from(form.querySelectorAll('input:not([type="hidden"]),select,textarea'));
        inputs.forEach(function (input) { input.disabled = true; });
        status.hidden = false;
        status.textContent = 'Sending your message to Geckada…';
        status.classList.remove('is-error');
        var controller = new AbortController();
        var timeout = setTimeout(function () { controller.abort(); }, 25000);
        try {
            // The hidden input named action shadows form.action in browsers.
            var response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin', headers: {'Accept': 'application/json'}, body: fields, signal: controller.signal});
            var result;
            try { result = await response.json(); } catch (parseError) {
                throw new Error('WordPress returned an unexpected response. Your draft is still here. Reload the page after copying your message, then try again.');
            }
            if (!response.ok || !result || !result.success) throw new Error(result && result.data && result.data.message || 'Unable to confirm receipt. Your draft is still here; please try again.');
            status.textContent = result.data.message + ' Reference #' + result.data.reference + '.';
            form.elements.message.value = '';
            form.elements.include_details.checked = false;
            form.elements.request_id.value = uuid();
            lastPayload = null;
            form.closest('dialog').close();
        } catch (error) {
            status.textContent = error.name === 'AbortError' ? 'Unable to confirm receipt. Your draft is still here; please try again.' : error.message;
            status.classList.add('is-error');
        } finally {
            clearTimeout(timeout);
            busy = false;
            inputs.forEach(function (input) { input.disabled = false; });
            button.disabled = false;
            button.textContent = 'Send message';
            form.removeAttribute('aria-busy');
            if (form.closest('dialog').open) status.focus();
        }
    });
}());


(function () {
    'use strict';
    var panel = document.querySelector('[data-license-sync]');
    if (!panel) return;
    var button = panel.querySelector('[data-license-refresh]');
    var feedback = panel.querySelector('[data-license-feedback]');
    var content = panel.querySelector('[data-license-content]');
    if (!content) return;
    var busy = false;
    var checkedAt = 0;
    async function refresh() {
        if (busy) return;
        busy = true;
        if (button) { button.disabled = true; button.textContent = 'Checking…'; }
        panel.setAttribute('aria-busy', 'true');
        var controller = new AbortController();
        var timeout = setTimeout(function () { controller.abort(); }, 15000);
        try {
            var response = await fetch(panel.dataset.url, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                body: new URLSearchParams({action: 'mozzy_assistance_license_sync', nonce: panel.dataset.nonce})
            });
            var result = await response.json();
            if (!response.ok || !result.success) {
                if (result.data && result.data.html) content.innerHTML = result.data.html;
                if (feedback) feedback.textContent = result.data && result.data.message || 'Could not refresh. Reload this page and try again.';
                return;
            }
            // Markup comes only from our nonce-protected same-origin PHP renderer.
            content.innerHTML = result.data.html;
            if (feedback) feedback.textContent = result.data.message;
            checkedAt = Date.now();
        } catch (error) {
            if (feedback) feedback.textContent = 'Unable to reach Geckada. Showing the last saved plan; try again shortly.';
        } finally {
            clearTimeout(timeout); busy = false; if (button) button.disabled = false;
            if (button) button.textContent = 'Refresh plan'; panel.removeAttribute('aria-busy');
        }
    }
    if (button) button.addEventListener('click', refresh);
    document.addEventListener('visibilitychange', function () { if (!document.hidden && Date.now() - checkedAt > 60000) refresh(); });
    setInterval(function () { if (!document.hidden && Date.now() - checkedAt >= 60000) refresh(); }, 60000);
    refresh();
}());


(function () {
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var closers = new WeakMap();
    var rowRequest = 0;
    function animate(box, open, done) {
        if (reduced.matches || !box.animate) { if (done) done(); return; }
        var height = box.getBoundingClientRect().height;
        var padding = getComputedStyle(box);
        box.animate([{height: (open ? 0 : height) + 'px', paddingTop: open ? '0px' : padding.paddingTop, paddingBottom: open ? '0px' : padding.paddingBottom, opacity: open ? 0 : 1}, {height: (open ? height : 0) + 'px', paddingTop: open ? padding.paddingTop : '0px', paddingBottom: open ? padding.paddingBottom : '0px', opacity: open ? 1 : 0}], {duration:260,easing:'cubic-bezier(0.22,1,0.36,1)'}).onfinish = function () { if(done) done(); };
    }
    document.addEventListener('click', async function (event) {
        var trigger = event.target.closest('[data-backup-download-row]');
        if (!trigger) return;
        event.preventDefault();
        var request = ++rowRequest;
        var parent = trigger.closest('tr');
        if (!parent) return;
        var next = parent.nextElementSibling;
        if (next && next.classList.contains('mozzy-download-row')) {
            var closeExisting = closers.get(next); if (closeExisting) closeExisting(); return;
        }
        var previousRows = Array.from(document.querySelectorAll('.mozzy-download-row'));
        await Promise.all(previousRows.map(function (previous) { var close = closers.get(previous); return close ? close() : Promise.resolve(previous.remove()); }));
        if (request !== rowRequest || !parent.isConnected) return;
        var row = document.createElement('tr'); row.className = 'mozzy-download-row';
        var cell = document.createElement('td'); cell.colSpan = parent.cells.length; row.appendChild(cell);
        var box = document.createElement('div'); box.className = 'mozzy-download-panel'; cell.appendChild(box);
        var closing = false;
        var closePromise = null;
        var pendingController = null;
        var closeButton = document.createElement('button'); closeButton.type = 'button'; closeButton.className = 'mozzy-download-close'; closeButton.setAttribute('aria-label', 'Close downloads');
        var closeIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); closeIcon.setAttribute('viewBox', '0 0 24 24'); closeIcon.setAttribute('aria-hidden', 'true');
        var closePath = document.createElementNS('http://www.w3.org/2000/svg', 'path'); closePath.setAttribute('d', 'M6 6l12 12M18 6 6 18'); closeIcon.appendChild(closePath); closeButton.appendChild(closeIcon); box.appendChild(closeButton);
        function closeRow() {
            if (closing) return closePromise;
            var finishClose;
            closePromise = new Promise(function (resolve) { finishClose = resolve; });
            closing = true;
            if (pendingController) pendingController.abort();
            trigger.setAttribute('aria-expanded', 'false');
            if (row.contains(document.activeElement)) trigger.focus();
            closeButton.disabled = true;
            var cards = box.querySelector('.mozzy-download-groups') || status;
            function collapse() { animate(box, false, function () { row.remove(); closers.delete(row); finishClose(); }); }
            if (!reduced.matches && cards && cards.animate) {
                cards.style.pointerEvents = 'none';
                cards.animate([{opacity:1, filter:'blur(0)'}, {opacity:0, filter:'blur(5px)'}], {duration:180, easing:'ease-in', fill:'forwards'}).onfinish = collapse;
            } else { collapse(); }
            return closePromise;
        }
        closers.set(row, closeRow); closeButton.addEventListener('click', closeRow);
        parent.after(row); trigger.setAttribute('aria-expanded','true');
        var status = document.createElement('p'); status.setAttribute('role','status'); status.className = 'mozzy-download-status'; box.appendChild(status);
        var spinner = document.createElement('span'); spinner.className = 'mozzy-button-spinner'; spinner.setAttribute('aria-hidden','true'); status.append(spinner,document.createTextNode('Preparing downloads…'));
        box.setAttribute('aria-busy','true'); animate(box,true);
        async function prepare() {
            var revealStartedAt = Date.now();
            var controller = new AbortController(); pendingController = controller; var timeout = setTimeout(function () {controller.abort();},20000);
            try {
                var response = await fetch(trigger.dataset.url,{method:'POST',credentials:'same-origin',signal:controller.signal,body:new URLSearchParams({action:'mozzy_assistance_prepare_downloads',nonce:trigger.dataset.nonce,file:trigger.dataset.file})});
                var result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.data && result.data.message || 'Downloads could not be prepared.');
                var revealDelay = Math.max(0, 2000 - (Date.now() - revealStartedAt));
                if (revealDelay) await new Promise(function (resolve) { window.setTimeout(resolve, revealDelay); });
                if (!row.isConnected || closing) return;
                box.replaceChildren(closeButton);
                var links = document.createElement('div'); links.className = 'mozzy-download-groups';
                var icons = {
                    complete: 'M4 7h16v14H4z M3 3h18v4H3z M9 11h6',
                    database: 'M4 5c0-4 16-4 16 0s-16 4-16 0 M4 5v14c0 4 16 4 16 0V5 M4 12c0 4 16 4 16 0',
                    plugins: 'M8 3v5m8-5v5 M6 8h12v4a6 6 0 0 1-12 0z M12 18v4',
                    themes: 'M4 3h16v7H4z M8 10v4h8v-4 M12 14v7',
                    uploads: 'M3 4h18v16H3z M3 16l6-6 5 5 3-3 4 4 M16 8h.01',
                    core: 'M8 6l-6 6 6 6 M16 6l6 6-6 6 M14 3l-4 18',
                    other: 'M3 6h7l2 3h9v12H3z'
                };
                result.data.groups.forEach(function (group,index) {
                    var link=document.createElement('a'); link.className='button '+(index===0?'button-primary':'button-secondary'); link.href=group.url;
                    var key=new URL(group.url,window.location.href).searchParams.get('group');
                    var icon=document.createElementNS('http://www.w3.org/2000/svg','svg'); icon.setAttribute('viewBox','0 0 24 24'); icon.setAttribute('aria-hidden','true');
                    var path=document.createElementNS('http://www.w3.org/2000/svg','path'); path.setAttribute('d',icons[key] || icons.other); icon.appendChild(path);
                    if (key === 'core') { var logo=document.createElement('img'); logo.src=trigger.dataset.coreLogo; logo.alt=''; logo.width=20; logo.height=20; logo.className='mozzy-download-wordpress-logo'; icon=logo; }
                    var label=document.createElement('span'); label.textContent=group.label; link.append(icon,label); links.appendChild(link);
                });
                box.append(links);
                if (!reduced.matches && links.animate) links.animate([{opacity:0,filter:'blur(5px)',transform:'translateY(5px)'},{opacity:1,filter:'blur(0)',transform:'translateY(0)'}],{duration:350,easing:'ease-out'});
            } catch (error) {
                if (!row.isConnected || closing) return;
                status.replaceChildren(document.createTextNode(error.name==='AbortError'?'Preparation timed out. Please try again.':(error instanceof SyntaxError?'The server returned an unexpected response. Please try again.':error.message)));
                var retry=document.createElement('button'); retry.type='button'; retry.className='button button-secondary'; retry.textContent='Retry'; box.appendChild(retry);
                retry.addEventListener('click',function () {retry.remove(); status.replaceChildren(spinner,document.createTextNode('Preparing downloads…')); box.setAttribute('aria-busy','true'); prepare();});
            } finally {clearTimeout(timeout); box.removeAttribute('aria-busy');}
        }
        prepare();
    });
}());

// Google connection methods share one panel, with no nested accordion.
(function () {
    document.querySelectorAll('[data-drive-viewport]').forEach(function (viewport) {
        var track = viewport.querySelector('[data-drive-panels]');
        var main = viewport.querySelector('[data-drive-main]');
        var manual = viewport.querySelector('[data-drive-manual]');
        var open = viewport.querySelector('[data-drive-manual-open]');
        var back = viewport.querySelector('[data-drive-manual-back]');
        var destination = viewport.closest('details');
        var active = main;
        var scrollRequest = 0;
        function measure() {
            if (destination.open) viewport.style.height = Math.ceil(Math.max(active.scrollHeight, active.getBoundingClientRect().height)) + 'px';
        }
        function revealManual(show, focus) {
            var request = ++scrollRequest;
            active = show ? manual : main;
            main.inert = show;
            manual.inert = !show;
            main.setAttribute('aria-hidden', String(show));
            manual.setAttribute('aria-hidden', String(!show));
            if (open) open.setAttribute('aria-expanded', String(show));
            viewport.classList.toggle('is-manual', show);
            measure();
            if (focus) (show ? manual.querySelector('[data-drive-manual-heading]') : open || main.querySelector('button')).focus({ preventScroll: true });
            if (show && focus) {
                var scrolled = false;
                function scrollToManual(event) {
                    if (event && event.propertyName !== 'transform') return;
                    track.removeEventListener('transitionend', scrollToManual);
                    if (scrolled || active !== manual || request !== scrollRequest) return;
                    scrolled = true;
                    window.requestAnimationFrame(function () {
                        if (active !== manual || request !== scrollRequest) return;
                        var heading = manual.querySelector('[data-drive-manual-heading]');
                        var toolbar = document.getElementById('wpadminbar');
                        var toolbarBottom = toolbar ? Math.max(0, toolbar.getBoundingClientRect().bottom) : 0;
                        window.scrollTo({
                            top: Math.max(0, window.scrollY + heading.getBoundingClientRect().top - toolbarBottom - 24),
                            behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
                        });
                    });
                }
                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) scrollToManual();
                else {
                    track.addEventListener('transitionend', scrollToManual);
                    window.setTimeout(scrollToManual, 350);
                }
            }
        }
        if (open) open.addEventListener('click', function () { revealManual(true, true); });
        back.addEventListener('click', function () { revealManual(false, true); });
        destination.addEventListener('toggle', measure);
        window.addEventListener('resize', measure);
        if (window.ResizeObserver) {
            var observer = new ResizeObserver(measure);
            observer.observe(main); observer.observe(manual);
        }
        if (location.hash === '#geckada-drive-setup') {
            destination.open = true;
            revealManual(true, false);
        }
    });
})();

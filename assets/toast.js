(function () {
    'use strict';
    var notices = document.querySelectorAll('[data-geckada-toast], [data-mozzy-notice].is-success');
    if (!notices.length) return;
    var stack = document.createElement('div');
    stack.className = 'geckada-toast-stack';
    document.body.appendChild(stack);
    notices.forEach(function (notice) {
        notice.className = 'geckada-toast';
        notice.setAttribute('role', 'status');
        notice.setAttribute('aria-atomic', 'true');
        var icon = document.createElement('span');
        icon.className = 'geckada-toast-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '✓';
        notice.prepend(icon);
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'geckada-toast-close';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';
        var progress = document.createElement('span');
        progress.className = 'geckada-toast-progress';
        progress.setAttribute('aria-hidden', 'true');
        notice.append(close, progress);
        stack.appendChild(notice);
        var dismissed = false;
        var holdTimer;
        function dismiss() {
            if (dismissed) return;
            dismissed = true;
            window.clearTimeout(holdTimer);
            notice.classList.add('is-leaving');
            window.setTimeout(function () {
                notice.remove();
                if (!stack.children.length) stack.remove();
            }, 260);
        }
        close.addEventListener('click', dismiss);
        // Start the full four-second countdown after the entrance finishes.
        window.setTimeout(function () {
            if (dismissed) return;
            notice.classList.add('is-counting');
            holdTimer = window.setTimeout(dismiss, 4000);
        }, 260);
    });
})();

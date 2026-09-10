(function () {
    var notices = document.querySelectorAll("[data-mozzy-notice]:not(.is-error)");
    if (!notices.length) return;
    window.setTimeout(function () {
        Array.prototype.forEach.call(notices, function (notice) {
            notice.classList.add("is-leaving");
            window.setTimeout(function () {
                if (notice.parentNode) notice.parentNode.removeChild(notice);
            }, 260);
        });
    }, 4000);
})();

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
            plugin: "active",
            theme: "active",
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
    function applyPreset() {
        var values = preset && presetValues[preset.value];
        if (!values) {
            syncScopeSelects();
            return;
        }
        components.forEach(function (component) {
            component.checked = !!values[component.name];
        });
        scopeSelects.forEach(function (select) {
            select.value =
                values[select.getAttribute("data-mozzy-scope-select")];
        });
        syncScopeSelects();
    }
    if (preset) preset.addEventListener("change", applyPreset);
    components.concat(scopeSelects).forEach(function (control) {
        control.addEventListener("change", function () {
            if (preset) preset.value = "custom";
            syncScopeSelects();
        });
    });
    syncScopeSelects();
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
            var connectButton = destinationForm.querySelector(
                'button[type="submit"]',
            );
            var backupButton = document.querySelector(
                "[data-mozzy-backup-now]",
            );
            var destination = document.querySelector(
                "[data-mozzy-destination]",
            );
            var status = document.querySelector(
                "[data-mozzy-destination-status]",
            );
            if (connectButton) {
                connectButton.disabled = true;
                connectButton.textContent = destinationForm.hasAttribute(
                    "data-mozzy-destination-test",
                )
                    ? "Testing…"
                    : "Connecting…";
            }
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

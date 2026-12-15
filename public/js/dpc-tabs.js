/**
 * The DPC proposal page in tabs (2026-12-15). Every tab is rendered with the page;
 * this only picks which one opens, and keeps it in the address so a refresh or a
 * shared link lands on the same tab.
 *
 * Opened, in order: the tab the address names (a tab, or any element inside one),
 * the tab holding a validation error, the tab holding the element the next-step
 * banner flags; otherwise the Overview, as rendered.
 *
 * External file with no inline script, because the CSP forbids one (TD-29).
 */
(function () {
    'use strict';

    var tabs = document.getElementById('dpc-tabs');
    var content = document.getElementById('dpc-tab-content');
    if (!tabs || !content || !window.bootstrap || !window.bootstrap.Tab) { return; }

    function paneOf(element) {
        return element ? element.closest('#dpc-tab-content > .tab-pane') : null;
    }

    function open(pane) {
        var button = pane ? tabs.querySelector('[data-bs-target="#' + pane.id + '"]') : null;
        if (button) { window.bootstrap.Tab.getOrCreateInstance(button).show(); }
    }

    var start = null;
    var namedTab = false;
    var hash = window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : '';
    if (hash) {
        var named = document.getElementById(hash);
        namedTab = named !== null && named.parentElement === content;
        start = namedTab ? named : paneOf(named);
    }
    if (!start) {
        start = paneOf(content.querySelector('.is-invalid, .invalid-feedback.d-block, .alert-danger'));
    }
    if (!start) {
        var banner = document.querySelector('[data-next-step-target]');
        start = banner ? paneOf(document.getElementById(banner.getAttribute('data-next-step-target'))) : null;
    }
    open(start);
    // The browser jumps to a tab named in the address, past the tab bar itself.
    if (namedTab) { tabs.scrollIntoView({block: 'start'}); }

    tabs.addEventListener('shown.bs.tab', function (event) {
        var target = event.target.getAttribute('data-bs-target');
        if (target && window.history && window.history.replaceState) {
            window.history.replaceState(null, '', target);
        }
    });
})();

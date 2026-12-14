(function () {
    'use strict';

    if (!window.matchMedia) return;
    var smallScreen = window.matchMedia('(max-width: 900px)');

    document.querySelectorAll('details[data-catalog-filters]').forEach(function (panel) {
        // The server leaves filters open so native GET forms work without JavaScript.
        if (!('open' in panel)) return;
        var mobileOpen = false;

        function syncLayout() {
            if (!smallScreen.matches) {
                panel.open = true;
                return;
            }
            // Never hide a field the user is currently editing during a resize.
            panel.open = mobileOpen || panel.contains(document.activeElement);
        }

        panel.addEventListener('toggle', function () {
            if (smallScreen.matches) {
                mobileOpen = panel.open;
            }
        });

        // Toolbar submit buttons belong to the same form via form="catalog-filters".
        // Reveal invalid controls before the browser moves focus to them.
        panel.addEventListener('invalid', function () {
            mobileOpen = true;
            panel.open = true;
        }, true);

        if (typeof smallScreen.addEventListener === 'function') {
            smallScreen.addEventListener('change', syncLayout);
        } else if (typeof smallScreen.addListener === 'function') {
            smallScreen.addListener(syncLayout);
        }
        syncLayout();
    });
}());

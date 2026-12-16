/*
 * The sanctioned posts split by the Pre-DPC's recruitment terms (2026-12-16), kept in
 * step with the Sanctioned Posts field as it is typed. Display only: the server makes
 * the same sum (floor for Direct, the rest for Promotion) and stores only the total.
 */
(function () {
    'use strict';

    function update() {
        var total = document.getElementById('sanctioned_total');
        var direct = document.querySelector('[data-sanctioned-split="direct"]');
        var promotion = document.querySelector('[data-sanctioned-split="promotion"]');
        if (!total || !direct || !promotion) {
            return;
        }
        var value = total.value.trim();
        var n = Number(value);
        if (value === '' || !Number.isInteger(n) || n < 0) {
            direct.value = '';
            promotion.value = '';
            return;
        }
        var pct = Number(direct.getAttribute('data-direct-pct'));
        // Rounded first, as on the server, so 10 x 30 / 100 is 3 and not 2.9999.
        var d = Math.floor(Math.round(n * pct / 100 * 1e6) / 1e6);
        direct.value = String(d);
        promotion.value = String(n - d);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var total = document.getElementById('sanctioned_total');
        if (total) {
            total.addEventListener('input', update);
            update();
        }
    });
})();

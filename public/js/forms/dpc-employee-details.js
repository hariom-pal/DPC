/**
 * Employee details — the questionnaires' "ask the next question only when the
 * previous answer leads to it" (Coder Instructions, page 3 for CR, rule 2.1 for PH).
 *
 * Any element carrying `data-show-when="field=value"` is shown only while the radio
 * named `field` in the same form is checked at `value`. Purely a convenience: the
 * server clears answers a branch does not reach (EmployeeDetailsService), so a form
 * submitted without this script still records the right thing.
 *
 * External file with no inline script, because the CSP forbids one (TD-29).
 */
(function () {
    'use strict';

    function init(root) {
    root.querySelectorAll('form').forEach(function (form) {
        var dependants = form.querySelectorAll('[data-show-when]');

        if (dependants.length === 0) {
            return;
        }

        function checkedValue(name) {
            var checked = form.querySelector('input[name="' + name + '"]:checked');

            return checked ? checked.value : null;
        }

        function visible(element) {
            var rule = element.getAttribute('data-show-when').split('=');

            if (checkedValue(rule[0]) !== rule[1]) {
                return false;
            }

            // Only for the years listed (2026-11-05): a Property Return the promotion
            // rule makes mandatory.
            var years = element.getAttribute('data-only-years');
            var year = form.querySelector('[name="year"]');

            if (years !== null && (year === null || years.split(',').indexOf(year.value) === -1)) {
                return false;
            }

            // A year already justified is shown, but not asked again (2026-11-16): its
            // reason and document can be replaced, and need not be (see alreadyJustified).

            // The late-return questions only for a return submitted after 31 January
            // of the next year — the 2025 return after 31 January 2026 (2026-11-16).
            if (element.hasAttribute('data-show-if-late')) {
                var on = form.querySelector('[name="submitted_on"]');

                if (year === null || year.value === '' || on === null || on.value === '' || on.value <= (parseInt(year.value, 10) + 1) + '-01-31') {
                    return false;
                }
            }

            // A question is reachable only if the question it depends on is.
            var radio = form.querySelector('input[name="' + rule[0] + '"]');
            var parent = radio ? radio.closest('[data-show-when]') : null;

            return parent === null || visible(parent);
        }

        function alreadyJustified(element) {
            var except = element.getAttribute('data-except-years');
            var year = form.querySelector('[name="year"]');

            return !!(except && year !== null && except.split(',').indexOf(year.value) !== -1);
        }

        function sync() {
            dependants.forEach(function (element) {
                var shown = visible(element);
                var justified = alreadyJustified(element);

                element.classList.toggle('d-none', !shown);
                // Required only while shown (2026-11-05), and not for a year whose reason
                // and document are already recorded.
                element.querySelectorAll('[data-required-when-shown]').forEach(function (input) {
                    input.required = shown && !justified;
                });
                element.querySelectorAll('[data-justified-note]').forEach(function (note) {
                    note.hidden = !justified;
                });
            });

            // No submission date before 1 January of the Property File's year (2026-11-16).
            form.querySelectorAll('[data-min-from-year]').forEach(function (input) {
                var yearField = form.querySelector('[name="year"]');
                if (yearField && /^\d{4}$/.test(yearField.value)) {
                    input.min = yearField.value + '-01-01';
                } else {
                    input.removeAttribute('min');
                }
            });

            // Date of next increment: 1 January or 1 July of the year after the Property
            // File's year, nothing else (2026-11-16).
            form.querySelectorAll('select[data-increment-from-year]').forEach(function (select) {
                var yearField = form.querySelector('[name="year"]');
                var year = yearField && /^\d{4}$/.test(yearField.value) ? parseInt(yearField.value, 10) + 1 : null;

                if (select.getAttribute('data-for-year') === String(year)) {
                    return;
                }

                select.setAttribute('data-for-year', String(year));
                var chosen = select.value;
                while (select.options.length > 1) { select.remove(1); }

                if (year !== null) {
                    [['01-01', '01'], ['07-01', '07']].forEach(function (pair) {
                        var value = year + '-' + pair[0];
                        var option = new Option('01-' + pair[1] + '-' + year, value);
                        option.selected = value === chosen;
                        select.add(option);
                    });
                }
            });

            // The Final Departmental View Regarding Integrity, for an answer that asks for it (2026-11-16).
            form.querySelectorAll('select[name="integrity_option_id"]').forEach(function (select) {
                var option = select.options[select.selectedIndex];
                var needsView = !!(option && option.hasAttribute('data-needs-view'));
                var shown = needsView && !select.closest('.d-none');

                form.querySelectorAll('[data-integrity-view]').forEach(function (box) {
                    box.hidden = !shown;
                    var view = box.querySelector('select[name="integrity_departmental_view"]');
                    if (view) { view.required = shown; }

                    // The Department's letter (MoM 27-11-2026, point 5): Certified decided
                    // Not certified, Not certified decided Certified, Not mentioned decided Certified.
                    // An earlier option (no certification) asks it as it did.
                    var kind = option ? (option.getAttribute('data-certification') || '') : '';
                    var decided = view ? view.value : '';
                    var letter = (kind === 'not_mentioned' && decided === 'certified')
                        || (kind === 'certified' && decided === 'not_certified')
                        || (kind === 'not_certified' && decided === 'certified')
                        || (kind === '' && needsView);
                    box.querySelectorAll('[data-integrity-letter]').forEach(function (part) { part.hidden = !letter; });
                });
            });

            // A missing-record reason that makes the officer Unfit ("appointed in this
            // year") asks for no document: there is no record to produce (2026-11-14).
            form.querySelectorAll('[data-missing-record]').forEach(function (box) {
                var reason = box.querySelector('select[name="missing_reason_id"]');
                var option = reason ? reason.options[reason.selectedIndex] : null;
                var unfit = !!(option && option.hasAttribute('data-makes-unfit'));

                // The document is asked for every reason; a reason that names its document
                // (the appointment letter) shows that name (2026-11-16).
                var named = option ? option.getAttribute('data-document-label') : null;
                box.querySelectorAll('label[data-document-label-default]').forEach(function (label) {
                    label.textContent = named ? named + ' (PDF)' : label.getAttribute('data-document-label-default');
                });
                box.querySelectorAll('[data-missing-unfit]').forEach(function (note) { note.hidden = !unfit; });
                // The CIR explanation does not apply to a year that makes the officer Unfit.
                box.querySelectorAll('[data-missing-help]').forEach(function (help) { help.hidden = unfit; });
            });
        }

        form.addEventListener('change', sync);
        form.addEventListener('input', sync);
        sync();
    });
    }

    init(document);
    // Sections saved without a page load are drawn again (2026-11-14).
    document.addEventListener('edpc:content', function (event) { init(event.detail.root); });
})();

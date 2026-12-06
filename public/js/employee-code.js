/**
 * An Employee Code is digits only, 0–9 (CGPSC correction list, item 7,
 * 2026-12-06), the same rule as App\Support\Validation\EmployeeCode on the server,
 * which still decides.
 *
 * A field marked `data-employee-code` is judged only once the officer changes it:
 * a code already on the record (an older one with letters, say) is shown and sent
 * back as it was, so a list saved for an unrelated correction is not held back.
 * A changed code that is not digits only says so under the field, and the browser
 * then refuses the form until it is put right. Empty is left to `required`.
 *
 * Event delegation, so rows added later by the list forms are covered too.
 * External file with no inline script, because the CSP forbids one (TD-29).
 */
(function () {
    'use strict';

    var hindi = (document.documentElement.lang || '').toLowerCase().indexOf('hi') === 0;
    var MESSAGE = hindi
        ? 'कर्मचारी कोड में केवल 0–9 अंक हो सकते हैं: अक्षर, रिक्त स्थान, हाइफ़न या दशमलव नहीं।'
        : 'Employee Code must contain digits 0–9 only: no letters, spaces, hyphens or decimal points.';
    var DIGITS = /^[0-9]+$/;
    var SELECTOR = 'input[data-employee-code]';

    function feedback(field) {
        var next = field.nextElementSibling;

        if (next && next.classList.contains('employee-code-feedback')) {
            return next;
        }

        var box = document.createElement('div');
        box.className = 'invalid-feedback employee-code-feedback';
        box.textContent = MESSAGE;
        field.insertAdjacentElement('afterend', box);

        return box;
    }

    function check(field) {
        var value = field.value.trim();
        var changed = field.dataset.employeeCodeOriginal !== undefined && value !== field.dataset.employeeCodeOriginal;
        var wrong = changed && value !== '' && !DIGITS.test(value);

        field.setCustomValidity(wrong ? MESSAGE : '');
        field.classList.toggle('is-invalid', wrong);

        if (wrong) {
            feedback(field).style.display = 'block';
        } else if (field.nextElementSibling && field.nextElementSibling.classList.contains('employee-code-feedback')) {
            field.nextElementSibling.style.display = 'none';
        }
    }

    // What the field held before the officer touched it: the stored code.
    document.addEventListener('focusin', function (event) {
        var field = event.target;

        if (field.matches && field.matches(SELECTOR) && field.dataset.employeeCodeOriginal === undefined) {
            field.dataset.employeeCodeOriginal = field.value.trim();
        }
    });

    ['input', 'change'].forEach(function (type) {
        document.addEventListener(type, function (event) {
            if (event.target.matches && event.target.matches(SELECTOR)) {
                check(event.target);
            }
        });
    });
})();

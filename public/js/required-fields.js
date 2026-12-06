/**
 * A mandatory field left empty says so at once (CGPSC correction list, item 13,
 * 2026-12-06), under the field, not only after the form is sent.
 *
 * A field is mandatory when it carries `required`, or when its label carries the
 * red asterisk the forms mark mandatory fields with. It is checked when the officer
 * leaves it, and every mandatory field when the form is sent:
 *
 *  - `required`: the browser already refuses the form; this names each field.
 *  - the asterisk alone: a draft may still be saved without it, so the form is
 *    never held back; the message is only shown.
 *
 * A field that is hidden or disabled is not asked. The server's own validation is
 * unchanged and still decides. External file with no inline script, because the
 * CSP forbids one (TD-29).
 */
(function () {
    'use strict';

    var hindi = (document.documentElement.lang || '').toLowerCase().indexOf('hi') === 0;
    var MESSAGE = hindi ? 'यह जानकारी भरना अनिवार्य है।' : 'This field is required.';
    var FIELDS = 'input, select, textarea';
    var SKIPPED_TYPES = ['hidden', 'submit', 'button', 'reset', 'image'];

    function form(field) {
        return field.form && !field.form.noValidate ? field.form : null;
    }

    // The searchable dropdown moves its label to its own box (`<id>-search`).
    function labelOf(field) {
        if (!field.id) {
            return null;
        }

        var id = field.id.replace(/"/g, '\\"');

        return document.querySelector('label[for="' + id + '"]')
            || (box(field) ? document.querySelector('label[for="' + id + '-search"]') : null);
    }

    // A hidden asterisk (one a script shows only in some cases) marks nothing.
    function starred(field) {
        var label = labelOf(field);
        var star = label ? label.querySelector('.text-danger') : null;

        return star !== null && star.textContent.trim() === '*' && star.getClientRects().length > 0;
    }

    function mandatory(field) {
        // The searchable dropdown's own text box is never asked: its select is.
        return field.matches(FIELDS)
            && !field.classList.contains('ss-input')
            && SKIPPED_TYPES.indexOf(field.type) === -1
            && !field.disabled
            && !field.readOnly
            && (field.required || starred(field));
    }

    // A select the searchable dropdown replaced is hidden inside its box
    // (searchable-select.js moves it into `.ss-wrap`); the box stands in for it.
    function box(field) {
        var parent = field.parentElement;

        return field.tagName === 'SELECT' && parent && parent.classList.contains('ss-wrap') ? parent : null;
    }

    function shown(field) {
        var stand = box(field);

        return (stand || field).getClientRects().length > 0;
    }

    function empty(field) {
        if (field.type === 'checkbox') {
            return !field.checked;
        }

        if (field.type === 'radio') {
            var scope = field.form || document;

            return scope.querySelector('input[type="radio"][name="' + field.name.replace(/"/g, '\\"') + '"]:checked') === null;
        }

        if (field.type === 'file') {
            return field.files === null || field.files.length === 0;
        }

        return String(field.value || '').trim() === '';
    }

    // Where the message goes: under the field, or under a tick-box's own line.
    function anchor(field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.closest('.form-check') || field;
        }

        return box(field) || field;
    }

    function feedback(field) {
        var next = anchor(field).nextElementSibling;

        return next && next.hasAttribute('data-required-feedback') ? next : null;
    }

    function hasServerError(field) {
        var next = anchor(field).nextElementSibling;

        return next !== null && next.classList.contains('invalid-feedback') && !next.hasAttribute('data-required-feedback') && field.classList.contains('is-invalid');
    }

    function mark(field) {
        if (feedback(field) || hasServerError(field)) {
            return;
        }

        var message = document.createElement('div');
        message.className = 'invalid-feedback d-block';
        message.setAttribute('data-required-feedback', '');
        message.textContent = MESSAGE;
        anchor(field).insertAdjacentElement('afterend', message);
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
    }

    function clear(field) {
        var message = feedback(field);

        if (message) {
            message.remove();
            field.classList.remove('is-invalid');
            field.removeAttribute('aria-invalid');
        }
    }

    function check(field) {
        if (!form(field) || !mandatory(field)) {
            return true;
        }

        if (!shown(field) || !empty(field)) {
            clear(field);

            return true;
        }

        mark(field);

        return false;
    }

    function fieldOf(target) {
        if (!target || !target.closest) {
            return null;
        }

        // Leaving a searchable dropdown's box leaves its select.
        var wrap = target.closest('.ss-wrap');
        if (wrap) {
            return wrap.querySelector('select');
        }

        return target.matches(FIELDS) ? target : null;
    }

    document.addEventListener('focusout', function (event) {
        var field = fieldOf(event.target);

        if (field) {
            // After a dropdown's option click has landed.
            window.setTimeout(function () { check(field); }, 150);
        }
    });

    function settle(event) {
        var field = fieldOf(event.target);

        if (field && feedback(field) && !empty(field)) {
            clear(field);
        }

        // A radio answered clears its whole group.
        if (field && field.type === 'radio' && field.form) {
            field.form.querySelectorAll('input[type="radio"][name="' + field.name.replace(/"/g, '\\"') + '"]').forEach(clear);
        }
    }

    document.addEventListener('input', settle);
    document.addEventListener('change', settle);

    // The browser refuses a `required` field on sending: name every one, not only the first.
    document.addEventListener('invalid', function (event) {
        var field = event.target;

        if (field && field.validity && field.validity.valueMissing && form(field) && shown(field)) {
            mark(field);
        }
    }, true);

    // On sending, the asterisk-only fields are named too, without holding the form back.
    document.addEventListener('submit', function (event) {
        var sent = event.target;

        if (!(sent instanceof HTMLFormElement) || sent.noValidate) {
            return;
        }

        Array.prototype.forEach.call(sent.elements, function (field) {
            if (field.matches && field.matches(FIELDS) && !field.required) {
                check(field);
            }
        });
    }, true);
}());

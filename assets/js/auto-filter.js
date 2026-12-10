/*
 * Filters that apply themselves: no Filter / Apply / Search button to press.
 *
 * Add data-auto-filter to a filter <form> (method GET). Then:
 *   - dropdowns, dates, checkboxes and radios apply as soon as they change;
 *   - text, search and number boxes apply after a short pause in typing, and
 *     the cursor is put back in the same box when the page reloads;
 *   - the form's submit buttons are hidden (they stay if JavaScript is off,
 *     or if the button has data-keep).
 *
 * Options:
 *   data-auto-filter-wait="custom" on a dropdown: do not apply while it has
 *     that value (e.g. "Custom" period that reveals date boxes).
 *   A date range waits until every visible date box in the form is filled
 *   (or all are empty), so picking the first date does not reload the page.
 *
 * Works for forms added later (e.g. tabs loaded over AJAX): it listens on
 * the document. The form is submitted with requestSubmit(), so any submit
 * handler on the form still runs.
 */
(function () {
    'use strict';

    var TYPING_DELAY = 600;
    var FOCUS_KEY = 'autoFilterFocus:' + location.pathname;
    var timers = new WeakMap();
    var TEXT_TYPES = ['text', 'search', 'number', 'email', 'tel', ''];

    document.documentElement.classList.add('auto-filter-on');
    var style = document.createElement('style');
    style.textContent =
        'html.auto-filter-on form[data-auto-filter] button[type=submit]:not([data-keep]),' +
        'html.auto-filter-on form[data-auto-filter] input[type=submit]:not([data-keep]){display:none!important}' +
        'form[data-auto-filter].auto-filter-busy{opacity:.6;pointer-events:none}';
    document.head.appendChild(style);

    function filterForm(el) {
        var form = el && el.form;
        return form && form.hasAttribute('data-auto-filter') ? form : null;
    }

    function isTextBox(el) {
        if (el.tagName === 'TEXTAREA') return true;
        return el.tagName === 'INPUT' && TEXT_TYPES.indexOf((el.getAttribute('type') || '').toLowerCase()) !== -1;
    }

    function visible(el) {
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    }

    function shouldWait(form) {
        var waiting = form.querySelectorAll('[data-auto-filter-wait]');
        for (var i = 0; i < waiting.length; i++) {
            var waitFor = waiting[i].getAttribute('data-auto-filter-wait');
            if (waiting[i].value === waitFor) {
                // A "custom" choice reveals date boxes: wait until they are filled.
                if (!datesComplete(form, true)) return true;
            }
        }
        return !datesComplete(form, false);
    }

    // True when the visible date boxes are all filled or all empty.
    // With needFilled, all must be filled (and there must be some).
    function datesComplete(form, needFilled) {
        var dates = Array.prototype.filter.call(
            form.querySelectorAll('input[type=date], input[type=month], input[type=week]'),
            visible
        );
        var filled = dates.filter(function (d) { return d.value !== ''; }).length;
        if (needFilled) return dates.length > 0 && filled === dates.length;
        return filled === 0 || filled === dates.length;
    }

    function state(form) {
        return new URLSearchParams(new FormData(form)).toString();
    }

    function apply(form, fromField) {
        clearTimeout(timers.get(form));
        if (shouldWait(form)) return;
        if (form.dataset.autoFilterState === state(form)) return; // nothing changed
        if (fromField && isTextBox(fromField) && fromField.name) {
            try {
                sessionStorage.setItem(FOCUS_KEY, JSON.stringify({
                    name: fromField.name,
                    start: fromField.selectionStart,
                    end: fromField.selectionEnd
                }));
            } catch (e) { /* private mode: no focus restore */ }
        }
        form.dataset.autoFilterState = state(form);
        form.classList.add('auto-filter-busy');
        form.setAttribute('aria-busy', 'true');
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
        // If a submit handler loads results without leaving the page.
        setTimeout(function () {
            form.classList.remove('auto-filter-busy');
            form.removeAttribute('aria-busy');
        }, 1500);
    }

    document.addEventListener('change', function (e) {
        var form = filterForm(e.target);
        if (!form) return;
        if (isTextBox(e.target)) {
            apply(form, e.target); // leaving a box applies straight away
            return;
        }
        apply(form, null);
    });

    document.addEventListener('input', function (e) {
        var form = filterForm(e.target);
        if (!form || !isTextBox(e.target) || e.isComposing) return;
        clearTimeout(timers.get(form));
        var field = e.target;
        timers.set(form, setTimeout(function () { apply(form, field); }, TYPING_DELAY));
    });

    // Remember each form's starting values, so an unchanged form is not resubmitted.
    function remember(root) {
        var forms = (root || document).querySelectorAll('form[data-auto-filter]');
        for (var i = 0; i < forms.length; i++) {
            if (!forms[i].dataset.autoFilterState) forms[i].dataset.autoFilterState = state(forms[i]);
        }
    }

    function restoreFocus() {
        var saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(FOCUS_KEY) || 'null');
            sessionStorage.removeItem(FOCUS_KEY);
        } catch (e) { return; }
        if (!saved) return;
        var field = document.querySelector('form[data-auto-filter] [name="' + CSS.escape(saved.name) + '"]');
        if (!field) return;
        field.focus();
        try {
            var end = field.value.length;
            field.setSelectionRange(Math.min(saved.start, end), Math.min(saved.end, end));
        } catch (e) { /* number inputs have no selection */ }
    }

    // Forms inserted later (AJAX tabs) record their state on first focus.
    document.addEventListener('focusin', function (e) {
        var form = filterForm(e.target);
        if (form && !form.dataset.autoFilterState) form.dataset.autoFilterState = state(form);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { remember(); restoreFocus(); });
    } else {
        remember();
        restoreFocus();
    }
})();

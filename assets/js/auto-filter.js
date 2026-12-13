/*
 * Filters that apply themselves: no Filter / Apply / Search button to press.
 *
 * Add data-auto-filter to a filter <form> (method GET). Then:
 *   - dropdowns, dates, checkboxes and radios apply as soon as they change;
 *   - text, search and number boxes apply after a short pause in typing, and
 *     the cursor is put back in the same box when the page reloads. Typing
 *     is never lost: it cancels a reload that has not arrived yet, and keys
 *     pressed while the new page opens are added (admin/nav-head.php keeps them);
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
    var FOCUS_MAX_AGE = 30000;
    var timers = new WeakMap();
    var leaving = null; // the reload on its way: {form, field, sent, before}
    var TEXT_TYPES = ['text', 'search', 'number', 'email', 'tel', ''];

    document.documentElement.classList.add('auto-filter-on');
    var style = document.createElement('style');
    style.textContent =
        'html.auto-filter-on form[data-auto-filter] button[type=submit]:not([data-keep]),' +
        'html.auto-filter-on form[data-auto-filter] input[type=submit]:not([data-keep]){display:none!important}' +
        'form[data-auto-filter].auto-filter-busy{opacity:.6}';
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
        // Spaces at the ends change nothing: "john " is not a new search.
        var list = new URLSearchParams();
        new FormData(form).forEach(function (value, name) {
            if (typeof value === 'string') list.append(name, value.trim());
        });
        return list.toString();
    }

    function apply(form) {
        clearTimeout(timers.get(form));
        if (shouldWait(form)) return;
        if (form.dataset.autoFilterState === state(form)) return; // nothing changed
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(); // the submit listener below does the rest
        } else {
            depart(form);
            form.submit();
        }
    }

    function depart(form) {
        clearTimeout(timers.get(form));
        var field = document.activeElement;
        if (!field || field.form !== form || !isTextBox(field) || !field.name) field = null;
        leaving = {
            form: form,
            field: field,
            sent: field ? field.value : '',
            before: leaving && leaving.form === form ? leaving.before : form.dataset.autoFilterState
        };
        form.dataset.autoFilterState = state(form);
        saveTyping();
        form.classList.add('auto-filter-busy');
        form.setAttribute('aria-busy', 'true');
        // If a submit handler loads results without leaving the page.
        setTimeout(function () { idle(form); }, 1500);
    }

    function idle(form) {
        form.classList.remove('auto-filter-busy');
        form.removeAttribute('aria-busy');
    }

    // What is in the box now, for the next page.
    function saveTyping() {
        if (!leaving || !leaving.field) return;
        var field = leaving.field, start = null, end = null;
        try { start = field.selectionStart; end = field.selectionEnd; } catch (e) { /* number inputs */ }
        try {
            sessionStorage.setItem(FOCUS_KEY, JSON.stringify({
                name: field.name, value: field.value, sent: leaving.sent, start: start, end: end, at: Date.now()
            }));
        } catch (e) { /* private mode: no focus restore */ }
    }

    // Typing goes on: drop the reload, the next pause starts a newer one.
    function stay() {
        if (!leaving) return;
        var was = leaving;
        leaving = null;
        window.stop();
        if (was.before !== undefined) was.form.dataset.autoFilterState = was.before;
        try { sessionStorage.removeItem(FOCUS_KEY); } catch (e) { /* private mode */ }
        idle(was.form);
    }

    // Any way a filter form is sent, Enter included. A page that loads its
    // results itself cancels the event, and then nothing is left to do here.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.hasAttribute || !form.hasAttribute('data-auto-filter')) return;
        if (e.defaultPrevented) {
            form.dataset.autoFilterState = state(form);
            return;
        }
        depart(form);
    });
    window.addEventListener('pagehide', saveTyping);
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted || !leaving) return; // Back: this page is in use again
        idle(leaving.form);
        leaving = null;
    });

    document.addEventListener('change', function (e) {
        var form = filterForm(e.target);
        if (!form) return;
        if (isTextBox(e.target)) {
            apply(form); // leaving a box applies straight away
            return;
        }
        apply(form);
    });

    document.addEventListener('input', function (e) {
        var form = filterForm(e.target);
        // Android keyboards are "composing" all the time, so that is not a reason to wait.
        if (!form || !isTextBox(e.target)) return;
        stay();
        clearTimeout(timers.get(form));
        timers.set(form, setTimeout(function () { apply(form); }, TYPING_DELAY));
    });

    // Remember each form's starting values, so an unchanged form is not resubmitted.
    function remember(root) {
        var forms = (root || document).querySelectorAll('form[data-auto-filter]');
        for (var i = 0; i < forms.length; i++) {
            if (!forms[i].dataset.autoFilterState) forms[i].dataset.autoFilterState = state(forms[i]);
        }
    }

    function restoreFocus() {
        var saved, early = window.autoFilterEarlyKeys;
        var keys = early ? early.stop() : [];
        try {
            saved = JSON.parse(sessionStorage.getItem(FOCUS_KEY) || 'null');
            sessionStorage.removeItem(FOCUS_KEY);
        } catch (e) { return; }
        if (!saved || Date.now() - saved.at > FOCUS_MAX_AGE) return;
        // Only on the page that search opened, not on a fresh visit.
        var searched = new URLSearchParams(location.search).get(saved.name);
        if (searched === null || searched.trim() !== saved.sent.trim()) return;
        var field = document.querySelector('form[data-auto-filter] [name="' + CSS.escape(saved.name) + '"]');
        if (!field || !isTextBox(field)) return;
        var text = saved.value;
        var start = saved.start === null ? text.length : saved.start;
        var end = saved.end === null ? text.length : saved.end;
        keys.forEach(function (key) {
            if (key === 'Backspace') {
                if (start === end && start > 0) start--;
                key = '';
            }
            text = text.slice(0, start) + key + text.slice(end);
            start = end = start + key.length;
        });
        field.focus();
        if (field.value !== text) field.value = text;
        try { field.setSelectionRange(start, end); } catch (e) { /* number inputs have no selection */ }
        // More was typed than this page searched for: search again after a pause.
        if (text.trim() !== saved.sent.trim()) field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // "Quick search" in the admin top bar: Enter uses the page's own search
    // box, or looks in All Loans on pages without one.
    function quickSearch() {
        var top = document.getElementById('global-search');
        if (!top || document.getElementById('pcSearch')) return; // Payouts to Check connects its own
        function pageBox() {
            return Array.prototype.filter.call(
                document.querySelectorAll('form[data-auto-filter] input[type=text][name], form[data-auto-filter] input[type=search][name]'),
                visible
            )[0];
        }
        var own = pageBox();
        if (own) top.value = own.value;
        top.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            var box = pageBox(), words = top.value.trim();
            if (box) {
                box.value = words;
                box.focus();
                apply(box.form);
            } else if (words) {
                location.assign('loans.php?q=' + encodeURIComponent(words));
            }
        });
    }

    // Forms inserted later (AJAX tabs) record their state on first focus.
    document.addEventListener('focusin', function (e) {
        var form = filterForm(e.target);
        if (form && !form.dataset.autoFilterState) form.dataset.autoFilterState = state(form);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { remember(); restoreFocus(); quickSearch(); });
    } else {
        remember();
        restoreFocus();
        quickSearch();
    }
})();

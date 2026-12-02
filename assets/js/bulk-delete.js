/*
 * bulk-delete.js - tick several table rows and delete them in one go.
 *
 * Loaded from the admin footer; it does nothing on pages without the markup:
 *
 *   <form method="post" action="..." id="clientsBulk" data-bulk-form
 *         data-bulk-noun="client" data-bulk-nouns="clients"
 *         [data-bulk-note="Clients with loans are skipped."] [data-bulk-ajax]>
 *       <input type="hidden" name="action" value="bulk_delete"> (+ CSRF token)
 *       <div data-bulk-bar hidden>... <span data-bulk-count></span> ...
 *           <button type="submit">Delete selected</button>
 *           <button type="button" data-bulk-clear>Clear</button></div>
 *   </form>
 *   <th class="bulk-col"><input type="checkbox" data-bulk-all="clientsBulk"></th>
 *   <td class="bulk-col"><input type="checkbox" name="ids[]" value="7" form="clientsBulk"></td>
 *
 * The row checkboxes sit in the table but belong to the form through form="",
 * so tables that already hold per-row forms still work. "Select all" ticks
 * the rows on screen (not those hidden by a search, a filter or the pager).
 * Plain forms are posted and the server redirects back with a message;
 * data-bulk-ajax forms are posted with fetch, expect {success, message} JSON,
 * show the message and reload.
 */
(function () {
    'use strict';

    function injectStyles() {
        if (document.getElementById('bulk-delete-styles')) return;
        var style = document.createElement('style');
        style.id = 'bulk-delete-styles';
        style.textContent =
            '.bulk-col{width:38px;text-align:center !important;vertical-align:middle !important}' +
            '.bulk-col input[type=checkbox]{width:16px;height:16px;cursor:pointer;accent-color:#4f46e5;vertical-align:middle}' +
            '.bulk-bar{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem .75rem;margin:.5rem 0;padding:.5rem .85rem;' +
                'background:#fef2f2;border:1px solid #fecaca;border-radius:10px;font-size:.88rem;color:#7f1d1d}' +
            '.bulk-bar[hidden]{display:none !important}' +
            '.bulk-bar strong{font-weight:700}' +
            '.bulk-bar .bulk-actions{display:flex;gap:.4rem;margin-left:auto}' +
            'tr.bulk-selected > td{background:#fff7ed !important}';
        document.head.appendChild(style);
    }

    function forms() {
        return Array.prototype.slice.call(document.querySelectorAll('form[data-bulk-form]'));
    }

    // Row checkboxes of a form that are still in the page (DataTables takes
    // rows of other pages out of the DOM, so those are never counted or sent).
    function items(form) {
        return Array.prototype.filter.call(
            document.querySelectorAll('input[type=checkbox][name="ids[]"]'),
            function (cb) { return cb.form === form && !cb.disabled; }
        );
    }

    function shown(el) {
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    }

    function selected(form) {
        return items(form).filter(function (cb) { return cb.checked; });
    }

    function nounFor(form, n) {
        var one = form.getAttribute('data-bulk-noun') || 'record';
        return n === 1 ? one : (form.getAttribute('data-bulk-nouns') || one + 's');
    }

    function update(form) {
        var list = items(form);
        var n = 0;
        list.forEach(function (cb) {
            if (cb.checked) n++;
            var row = cb.closest('tr');
            if (row) row.classList.toggle('bulk-selected', cb.checked);
        });

        var bar = form.querySelector('[data-bulk-bar]');
        if (bar) bar.hidden = n === 0;
        form.querySelectorAll('[data-bulk-count]').forEach(function (el) {
            el.textContent = n + ' ' + nounFor(form, n);
        });

        var onScreen = list.filter(shown);
        var ticked = onScreen.filter(function (cb) { return cb.checked; }).length;
        document.querySelectorAll('[data-bulk-all="' + form.id + '"]').forEach(function (all) {
            all.disabled = onScreen.length === 0;
            all.checked = onScreen.length > 0 && ticked === onScreen.length;
            all.indeterminate = ticked > 0 && ticked < onScreen.length;
        });
    }

    function updateAll() {
        forms().forEach(update);
    }

    var pending = null;
    function updateSoon() {
        if (pending) return;
        pending = setTimeout(function () { pending = null; updateAll(); }, 0);
    }

    function ask(message) {
        if (window.Popup && typeof window.Popup.confirm === 'function') {
            return window.Popup.confirm(message, { tone: 'danger', title: 'Delete selected?', okText: 'Yes, delete' });
        }
        return Promise.resolve(window.confirm(message));
    }

    function tell(message, ok) {
        if (window.Popup && typeof window.Popup.alert === 'function') {
            return window.Popup.alert(message, { tone: ok ? 'success' : 'danger' });
        }
        window.alert(message);
        return Promise.resolve();
    }

    async function submit(form) {
        var n = selected(form).length;
        if (n === 0) return;

        var note = form.getAttribute('data-bulk-note');
        var message = 'Delete ' + n + ' selected ' + nounFor(form, n) + '? This cannot be undone.' + (note ? ' ' + note : '');
        if (!(await ask(message))) return;

        var buttons = form.querySelectorAll('button');
        buttons.forEach(function (b) { b.disabled = true; });

        if (!form.hasAttribute('data-bulk-ajax')) {
            HTMLFormElement.prototype.submit.call(form);
            return;
        }

        try {
            var response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form)
            });
            var text = await response.text();
            var data;
            try { data = JSON.parse(text); } catch (e) { throw new Error('The server did not answer as expected. Please refresh and try again.'); }
            await tell(data.message || (data.success ? 'Done.' : 'Nothing was deleted.'), !!data.success);
            window.location.reload();
        } catch (error) {
            buttons.forEach(function (b) { b.disabled = false; });
            tell(error.message || 'Delete failed. Please try again.', false);
        }
    }

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (!(t instanceof HTMLInputElement) || t.type !== 'checkbox') return;

        var allFor = t.getAttribute('data-bulk-all');
        if (allFor) {
            var form = document.getElementById(allFor);
            if (!form) return;
            items(form).filter(shown).forEach(function (cb) { cb.checked = t.checked; });
            update(form);
        } else if (t.name === 'ids[]' && t.form && t.form.hasAttribute('data-bulk-form')) {
            update(t.form);
        }
    });

    // A click on a checkbox in a header cell must not also sort the table.
    document.addEventListener('click', function (e) {
        if (e.target instanceof Element && e.target.closest('.bulk-col')) e.stopPropagation();
    }, true);

    document.addEventListener('click', function (e) {
        var clear = e.target instanceof Element && e.target.closest('[data-bulk-clear]');
        if (clear && clear.form) {
            items(clear.form).forEach(function (cb) { cb.checked = false; });
            update(clear.form);
            return;
        }
        // Pager buttons, tabs and the like change which rows are on screen.
        updateSoon();
    });
    document.addEventListener('input', updateSoon);

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-bulk-form')) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        submit(form);
    }, true);

    function init() {
        injectStyles();
        updateAll();
        // DataTables redraws (search, paging) swap the rows that are in the page.
        if (window.jQuery) window.jQuery(document).on('draw.dt', updateSoon);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

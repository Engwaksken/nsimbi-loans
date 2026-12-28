/*
 * row-menu.js - puts the actions of each table row behind a three-dot button.
 *
 * Loaded on every signed-in page by includes/portal_nav.php. Pages keep writing
 * plain links, buttons and small forms in the action cell; this moves them into
 * a menu in the same cell, so their handlers, confirmations and permissions
 * work as before. It covers:
 *   - columns headed Action, Actions or Manage
 *   - a last column with no heading, when some row has two or more actions
 *
 * Icon-only buttons are named by their title, aria-label or icon: give new ones
 * a title. Text and badges in the cell stay visible next to the dots. Cells with
 * fields to fill in are left alone, and so are tables marked data-no-row-menu.
 * Rows added later (AJAX, DataTables) are handled too.
 */
(function () {
    'use strict';

    var ACTION = 'a[href], a[onclick], button, input[type="submit"], input[type="button"]';
    var FIELD = 'select, textarea, input:not([type="hidden"]):not([type="submit"]):not([type="button"])';
    var MODAL = '.modal, .modal-overlay, dialog';
    var ICON_NAMES = [
        [/fa-(eye|search)\b(?!-)/, 'View'], [/fa-(edit|pen|pencil)/, 'Edit'], [/fa-trash/, 'Delete'],
        [/fa-download/, 'Download'], [/fa-(times|xmark)/, 'Reject'], [/fa-check\b(?!-)/, 'Approve'],
        [/fa-money/, 'Record payment'], [/fa-print/, 'Print']
    ];
    var openMenu = null;

    var style = document.createElement('style');
    style.textContent =
        '.rm-toggle{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;padding:0;margin:0;' +
            'border:1px solid transparent;border-radius:8px;background:transparent;color:#475569;cursor:pointer;vertical-align:middle}' +
        '.rm-toggle:hover,.rm-toggle[aria-expanded="true"]{background:#eef2f7;border-color:#dbe2ea;color:#0f172a}' +
        '.rm-toggle:focus-visible{outline:2px solid #2563eb;outline-offset:1px}' +
        '.rm-toggle svg{pointer-events:none}' +
        '.rm-panel{display:none}' +
        '.rm-panel.rm-open{display:block;position:fixed;inset:auto;margin:0;z-index:3000;min-width:170px;max-width:280px;' +
            'max-height:calc(100vh - 16px);overflow-y:auto;padding:5px;background:#fff;color:#1f2937;border:1px solid #e2e8f0;' +
            'border-radius:10px;box-shadow:0 10px 30px rgba(15,23,42,.18);text-align:left;white-space:normal}' +
        '.rm-panel form{display:block;margin:0;padding:0;width:100%}' +
        '.rm-panel .rm-item{display:flex;align-items:center;justify-content:flex-start;gap:10px;width:100%;height:auto;min-width:0;min-height:36px;' +
            'margin:0!important;padding:8px 10px!important;border:0!important;border-radius:7px;background:transparent!important;box-shadow:none!important;' +
            'color:#1f2937!important;font-family:inherit;font-size:13.5px!important;font-weight:500;line-height:1.3;letter-spacing:normal;' +
            'text-align:left;text-decoration:none;text-transform:none;white-space:normal;transform:none!important;cursor:pointer}' +
        '.rm-panel .rm-item:hover,.rm-panel .rm-item:focus-visible{background:#f1f5f9!important;outline:none}' +
        '.rm-panel .rm-item i{flex:0 0 18px;width:18px;margin:0!important;text-align:center;font-size:13px;color:#64748b}' +
        '.rm-panel .rm-danger,.rm-panel .rm-danger i{color:#dc2626!important}' +
        '.rm-panel .rm-danger:hover,.rm-panel .rm-danger:focus-visible{background:#fef2f2!important}' +
        '.rm-panel .rm-item:disabled,.rm-panel span.rm-item{opacity:.55;cursor:not-allowed}' +
        '@media print{.rm-toggle,.rm-panel{display:none!important}}';
    document.head.appendChild(style);

    /* ---- Building ---- */

    function name(item) {
        if (item.tagName === 'INPUT' || item.textContent.trim() !== '') return;
        var label = (item.getAttribute('title') || item.getAttribute('aria-label') || '').trim();
        for (var i = 0; !label && i < ICON_NAMES.length; i++) {
            if (ICON_NAMES[i][0].test(item.innerHTML)) label = ICON_NAMES[i][1];
        }
        var span = document.createElement('span');
        span.className = 'rm-label';
        span.textContent = label || 'Open';
        item.appendChild(span);
    }

    function dress(item) {
        item.classList.add('rm-item');
        name(item);
        // Red only for what removes or refuses something, not for every red button.
        var says = item.textContent + ' ' + (item.value || '') + ' ' + (item.title || '');
        item.classList.toggle('rm-danger', /\b(delete|remove|reject|decline|block|deactivate|cancel)\b/i.test(says));
    }

    /** The cell's actions, outermost first: a form counts as one block. */
    function actionsIn(cell) {
        var found = [];
        cell.querySelectorAll(ACTION + ', span.badge[title]').forEach(function (el) {
            if (el.closest('.rm-panel') || el.classList.contains('rm-toggle')) return;
            var modal = el.closest(MODAL);
            if (modal && cell.contains(modal)) return;
            found.push(el);
        });
        // A greyed-out badge ("Plan", already cleared) is only an action beside real ones.
        return found.some(function (el) { return el.tagName !== 'SPAN'; }) ? found : [];
    }

    function hasFields(cell) {
        return Array.prototype.some.call(cell.querySelectorAll(FIELD), function (el) {
            var modal = el.closest(MODAL);
            return !(modal && cell.contains(modal));
        });
    }

    function build(cell) {
        var items = actionsIn(cell);
        if (!items.length || hasFields(cell)) return;
        var panel = cell.querySelector('.rm-panel');
        if (!panel) {
            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'rm-toggle';
            toggle.title = 'Actions';
            toggle.setAttribute('aria-label', 'Actions');
            toggle.setAttribute('aria-haspopup', 'true');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.innerHTML = '<svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">' +
                '<circle cx="8" cy="2.5" r="1.6"/><circle cx="8" cy="8" r="1.6"/><circle cx="8" cy="13.5" r="1.6"/></svg>';
            panel = document.createElement('div');
            panel.className = 'rm-panel';
            // The browser's top layer: never cut off by a scrolling table or covered by a header.
            if (panel.showPopover) panel.setAttribute('popover', 'manual');
            // Where the first action was, so scripts looking for a wrapper around it still find it.
            var first = items[0].closest('form');
            first = first && cell.contains(first) ? first : items[0];
            first.parentNode.insertBefore(toggle, first);
            first.parentNode.insertBefore(panel, first);
        }
        items.forEach(function (item) {
            var form = item.closest('form');
            var block = form && cell.contains(form) ? form : item;
            if (!panel.contains(block)) panel.appendChild(block);
            dress(item);
        });
    }

    function buildTable(table) {
        if (table.closest('[data-no-row-menu]') || !table.tHead || !table.tHead.rows.length) return;
        var heads = table.tHead.rows[table.tHead.rows.length - 1].cells;
        Array.prototype.forEach.call(heads, function (head, index) {
            var text = head.textContent.trim();
            var named = /^(actions?|manage)$/i.test(text);
            if (!named && !(text === '' && index > 0 && index === heads.length - 1)) return;
            var cells = [];
            Array.prototype.forEach.call(table.tBodies, function (body) {
                Array.prototype.forEach.call(body.rows, function (row) {
                    if (row.cells.length === heads.length) cells.push(row.cells[index]);
                });
            });
            if (named || cells.some(function (c) { return c.querySelector('.rm-panel') || actionsIn(c).length > 1; })) {
                cells.forEach(build);
            }
        });
    }

    function buildAll() { document.querySelectorAll('table').forEach(buildTable); }

    /* ---- Opening and closing ---- */

    function close(focusBack) {
        if (!openMenu) return;
        var menu = openMenu;
        openMenu = null;
        menu.panel.classList.remove('rm-open');
        if (menu.panel.hidePopover && menu.panel.hasAttribute('popover')) {
            try { menu.panel.hidePopover(); } catch (e) { /* already closed */ }
        }
        menu.toggle.setAttribute('aria-expanded', 'false');
        if (focusBack) menu.toggle.focus();
    }

    function open(toggle, focusFirst) {
        close();
        var panel = toggle.nextElementSibling;
        if (!panel || !panel.classList.contains('rm-panel')) return;
        openMenu = { toggle: toggle, panel: panel };
        panel.classList.add('rm-open');
        if (panel.showPopover && panel.hasAttribute('popover')) {
            try { panel.showPopover(); } catch (e) { /* shown by the class alone */ }
        }
        var at = toggle.getBoundingClientRect();
        var width = panel.offsetWidth, height = panel.offsetHeight;
        var top = at.bottom + 4;
        if (top + height > window.innerHeight - 8) top = Math.max(8, at.top - height - 4);
        panel.style.top = Math.min(top, Math.max(8, window.innerHeight - height - 8)) + 'px';
        panel.style.left = Math.max(8, Math.min(at.right - width, window.innerWidth - width - 8)) + 'px';
        toggle.setAttribute('aria-expanded', 'true');
        if (focusFirst) move(0);
    }

    function move(step) {
        var items = Array.prototype.filter.call(openMenu.panel.querySelectorAll('.rm-item'), function (el) {
            return el.tagName !== 'SPAN' && !el.disabled && el.offsetParent !== null || el === document.activeElement;
        });
        if (!items.length) return;
        var now = items.indexOf(document.activeElement);
        items[now < 0 ? 0 : (now + step + items.length) % items.length].focus({ preventScroll: true });
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest && e.target.closest('.rm-toggle');
        if (toggle) {
            if (openMenu && openMenu.toggle === toggle) close(); else open(toggle, e.detail === 0);
            return;
        }
        if (!openMenu) return;
        if (!openMenu.panel.contains(e.target)) { close(); return; }
        var item = e.target.closest('.rm-item');
        // "Copy link" answers on the button itself, so leave the menu open to show it.
        if (item && item.tagName !== 'SPAN' && !item.matches('[data-copy], [data-copy-ref]')) {
            var menu = openMenu;
            setTimeout(function () { if (openMenu === menu) close(); }, 0);
        }
    }, true);

    document.addEventListener('keydown', function (e) {
        if (!openMenu) return;
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
        else if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
        else if (e.key === 'Tab') close(true);
    }, true);
    window.addEventListener('scroll', function (e) {
        if (openMenu && !(e.target.nodeType === 1 && openMenu.panel.contains(e.target))) close();
    }, true);
    window.addEventListener('resize', function () { close(); });

    /* ---- Start ---- */

    function start() {
        buildAll();
        var waiting = false;
        new MutationObserver(function () {
            if (waiting) return;
            waiting = true;
            setTimeout(function () { waiting = false; buildAll(); }, 30);
        }).observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();

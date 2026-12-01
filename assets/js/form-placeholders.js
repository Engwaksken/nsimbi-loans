/*
 * Gives every text box without a placeholder one built from its label,
 * e.g. "Business name" -> "Enter business name". Placeholders written in the
 * HTML are kept. Forms added later (modals loaded by AJAX) are covered too.
 * Loaded by every portal footer and the public website.
 */
(function () {
    'use strict';

    var TEXT_TYPES = ['', 'text', 'email', 'tel', 'number', 'password', 'url', 'search'];

    function clean(text) {
        return String(text || '')
            .replace(/\([^)]*\)/g, ' ')      // "(optional, ...)"
            .replace(/[*:]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function labelText(el) {
        var text = '';
        if (el.labels && el.labels.length) {
            // Use the label's own text, not the text of a field nested inside it.
            var label = el.labels[0];
            text = Array.prototype.map.call(label.childNodes, function (n) {
                return n.nodeType === 3 || (n.nodeType === 1 && !/^(INPUT|SELECT|TEXTAREA|SMALL|DIV)$/.test(n.tagName)
                    && !n.classList.contains('hint') && !n.classList.contains('text-danger')) ? n.textContent : '';
            }).join(' ');
        }
        if (!clean(text)) {
            text = el.getAttribute('aria-label') || el.getAttribute('title') || '';
        }
        if (!clean(text)) {
            // A label just before the field that isn't tied to another field.
            var prev = el.previousElementSibling;
            while (prev && /^(SMALL|BR|SPAN|I)$/.test(prev.tagName)) prev = prev.previousElementSibling;
            if (prev && (prev.tagName === 'LABEL' || prev.classList.contains('form-label'))
                && !prev.querySelector('input, select, textarea')
                && (!prev.htmlFor || prev.htmlFor === el.id)) {
                text = prev.textContent;
            }
        }
        if (!clean(text)) {
            text = (el.name || el.id || '').replace(/\[\]$/, '').replace(/[_-]+/g, ' ');
        }
        return clean(text);
    }

    function placeholderFor(el) {
        var type = (el.getAttribute('type') || '').toLowerCase();
        var label = labelText(el);
        // "Business Name" -> "business name"; acronyms such as NIN or UGX stay.
        var lower = label.split(' ').map(function (word) {
            return /^[A-Z][a-z]/.test(word) || /^[A-Z]$/.test(word) ? word.toLowerCase() : word;
        }).join(' ');

        if (type === 'email') return 'e.g. name@example.com';
        if (type === 'tel') return 'e.g. 256700000000';
        if (type === 'url') return 'https://';
        if (type === 'search') return label ? 'Search ' + lower.replace(/^search\s*/i, '') : 'Search...';
        if (type === 'password') {
            return /confirm|again|repeat|retype/i.test(label) ? 'Re-enter the password' : (label ? 'Enter ' + lower : 'Enter password');
        }
        if (!label) return '';
        if (type === 'number' && /amount|ugx|price|fee|balance|limit|salary|cost/i.test(label)) return 'e.g. 500000';
        return (el.tagName === 'TEXTAREA' ? 'Write ' : 'Enter ') + lower;
    }

    function fill(root) {
        if (!root || !root.querySelectorAll) return;
        var fields = root.querySelectorAll('input:not([placeholder]), textarea:not([placeholder])');
        Array.prototype.forEach.call(fields, function (el) {
            if (el.tagName === 'INPUT' && TEXT_TYPES.indexOf((el.getAttribute('type') || '').toLowerCase()) === -1) return;
            if (el.readOnly || el.disabled || el.tabIndex === -1 || el.closest('[aria-hidden="true"].hp-field, .hp-field')) return;
            var text = placeholderFor(el);
            if (text) el.setAttribute('placeholder', text);
        });
    }

    function start() {
        fill(document);
        if (window.MutationObserver) {
            new MutationObserver(function (records) {
                records.forEach(function (r) {
                    Array.prototype.forEach.call(r.addedNodes, function (n) {
                        if (n.nodeType === 1) fill(n.matches && n.matches('input, textarea') ? n.parentElement : n);
                    });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

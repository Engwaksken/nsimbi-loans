/*
 * Fills Net Salary from Gross Salary as you type, on any form that has
 * inputs named gross_salary and net_salary (also forms loaded later, such as
 * modals). Net Salary becomes read-only; the server recalculates it on save
 * with the same rules (includes/salary.php): Uganda monthly PAYE plus 5%
 * employee NSSF.
 */
(function () {
  function paye(g) {
    if (g <= 235000) return 0;
    if (g <= 335000) return (g - 235000) * 0.10;
    if (g <= 410000) return 10000 + (g - 335000) * 0.20;
    var t = 25000 + (g - 410000) * 0.30;
    if (g > 10000000) t += (g - 10000000) * 0.10;
    return t;
  }

  function breakdown(gross) {
    var g = Math.max(0, Math.round(gross));
    var p = Math.round(paye(g));
    var n = Math.round(g * 0.05);
    return { gross: g, paye: p, nssf: n, net: Math.max(0, g - p - n) };
  }

  function parse(value) {
    var clean = String(value || '').replace(/[,\s]/g, '');
    return clean !== '' && isFinite(clean) ? parseFloat(clean) : null;
  }

  function fmt(n) { return Math.round(n).toLocaleString('en-US'); }

  function prepare(net) {
    if (net.dataset.netAuto) return;
    net.dataset.netAuto = '1';
    net.readOnly = true;
    net.required = false;
    net.tabIndex = -1;
    net.style.background = '#f5f7fa';
    net.style.cursor = 'default';
    net.title = 'Calculated from gross salary';
    if (!net.placeholder || /net/i.test(net.placeholder)) net.placeholder = 'Net salary (calculated)';
    var note = document.createElement('small');
    note.className = 'net-salary-note';
    note.style.cssText = 'display:block;margin-top:4px;font-size:.75rem;color:#6b7280';
    net.insertAdjacentElement('afterend', note);
  }

  function update(gross) {
    var form = gross.form;
    var net = form && form.querySelector('input[name="net_salary"]');
    if (!net) return;
    prepare(net);
    var note = net.nextElementSibling && net.nextElementSibling.classList.contains('net-salary-note') ? net.nextElementSibling : null;
    var g = parse(gross.value);
    if (g === null) {
      net.value = '';
      if (note) note.textContent = 'Calculated from gross salary: PAYE and 5% NSSF deducted.';
      return;
    }
    var b = breakdown(g);
    // Match the gross field: plain number for type=number, commas for text fields.
    net.value = net.type === 'number' ? String(b.net) : fmt(b.net);
    if (note) note.textContent = 'UGX ' + fmt(b.gross) + ' - PAYE ' + fmt(b.paye) + ' - NSSF 5% ' + fmt(b.nssf) + ' = UGX ' + fmt(b.net);
  }

  function scan(root) {
    (root || document).querySelectorAll('input[name="gross_salary"]').forEach(function (g) {
      if (g.form && g.form.querySelector('input[name="net_salary"]')) update(g);
    });
  }

  document.addEventListener('input', function (e) {
    if (e.target.matches && e.target.matches('input[name="gross_salary"]')) update(e.target);
  });

  // Forms that arrive later (AJAX modals).
  new MutationObserver(function (records) {
    records.forEach(function (r) {
      r.addedNodes.forEach(function (node) {
        if (node.nodeType === 1 && node.querySelector && node.querySelector('input[name="gross_salary"]')) scan(node);
      });
    });
  }).observe(document.documentElement, { childList: true, subtree: true });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(); });
  else scan();
})();

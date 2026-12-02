/*
 * Turns a long form into tabbed steps: <form data-apply-tabs>.
 * Each <h2> starts a step; everything up to the next <h2> belongs to it.
 * The consent checkbox and submit button (or anything marked
 * data-tabs-footer) show on the last step only. Still one form and one
 * submit, so the server side does not change. Without JavaScript the form
 * stays a single long page.
 */
(function () {
  function fieldsIn(panel) {
    return Array.prototype.filter.call(panel.querySelectorAll('input,select,textarea'), function (el) {
      return el.type !== 'hidden' && !el.disabled && !el.closest('.hp-field');
    });
  }

  function setup(form) {
    var children = Array.prototype.slice.call(form.children);
    if (!children.some(function (c) { return c.tagName === 'H2'; })) return;

    var isFooter = function (el) {
      return el.matches('.consent, button[type="submit"], [data-tabs-footer]');
    };
    var panels = [], footer = [], current = null;
    children.forEach(function (el) {
      if (isFooter(el)) { footer.push(el); return; }
      if (el.tagName === 'H2') {
        current = document.createElement('section');
        current.className = 'at-panel';
        current.setAttribute('role', 'tabpanel');
        form.insertBefore(current, el);
        panels.push({ panel: current, title: (el.childNodes[0] && el.childNodes[0].textContent || el.textContent).trim() });
      }
      if (current) current.appendChild(el);
    });
    if (panels.length < 2) return;

    var footerBox = document.createElement('div');
    footerBox.className = 'at-footer';
    footer.forEach(function (el) { footerBox.appendChild(el); });

    var bar = document.createElement('div');
    bar.className = 'at-tabs';
    bar.setAttribute('role', 'tablist');
    form.insertBefore(bar, panels[0].panel);

    var index = 0;
    panels.forEach(function (p, i) {
      var id = (form.id || 'apply') + '-step-' + (i + 1);
      p.panel.id = id;
      var tab = document.createElement('button');
      tab.type = 'button';
      tab.className = 'at-tab';
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', id);
      tab.innerHTML = '<span class="at-num">' + (i + 1) + '</span><span class="at-label"></span>';
      tab.querySelector('.at-label').textContent = p.title;
      tab.addEventListener('click', function () { show(i); });
      bar.appendChild(tab);
      p.tab = tab;

      var nav = document.createElement('div');
      nav.className = 'at-nav';
      if (i > 0) {
        var back = document.createElement('button');
        back.type = 'button';
        back.className = 'button at-back';
        back.innerHTML = '<i class="fa-solid fa-arrow-left"></i> Back';
        back.addEventListener('click', function () { show(i - 1); });
        nav.appendChild(back);
      }
      if (i < panels.length - 1) {
        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'button button-dark at-next';
        next.innerHTML = 'Next: ' + escapeHtml(panels[i + 1].title) + ' <i class="fa-solid fa-arrow-right"></i>';
        next.addEventListener('click', function () {
          if (validate(i)) show(i + 1);
        });
        nav.appendChild(next);
      } else {
        p.panel.appendChild(footerBox);
      }
      p.panel.appendChild(nav);
    });

    function escapeHtml(s) {
      var d = document.createElement('div'); d.textContent = s; return d.innerHTML;
    }

    function validate(i) {
      var bad = fieldsIn(panels[i].panel).filter(function (el) { return !el.checkValidity(); });
      panels[i].tab.classList.toggle('has-error', bad.length > 0);
      if (bad.length) { bad[0].reportValidity(); return false; }
      panels[i].tab.classList.add('is-done');
      return true;
    }

    function show(i, noScroll) {
      index = i;
      panels.forEach(function (p, j) {
        p.panel.hidden = j !== i;
        p.tab.classList.toggle('active', j === i);
        p.tab.setAttribute('aria-selected', j === i ? 'true' : 'false');
        p.tab.tabIndex = j === i ? 0 : -1;
      });
      if (!noScroll) {
        var top = bar.getBoundingClientRect().top;
        if (top < 0 || top > window.innerHeight * 0.4) bar.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
      var active = panels[i].tab;
      if (bar.scrollWidth > bar.clientWidth) bar.scrollLeft = active.offsetLeft - 16;
    }

    // Arrow keys move between tabs.
    bar.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      e.preventDefault();
      var n = (index + (e.key === 'ArrowRight' ? 1 : panels.length - 1)) % panels.length;
      show(n, true);
      panels[n].tab.focus();
    });

    // Submitting with a problem on another step: jump there and point at it.
    form.addEventListener('click', function (e) {
      var btn = e.target.closest('button[type="submit"]');
      if (!btn || form.checkValidity()) return;
      e.preventDefault();
      for (var i = 0; i < panels.length; i++) {
        var bad = fieldsIn(panels[i].panel).filter(function (el) { return !el.checkValidity(); });
        panels[i].tab.classList.toggle('has-error', bad.length > 0);
        if (bad.length && i !== index) { show(i); }
        if (bad.length) { setTimeout(function () { bad[0].reportValidity(); }, 50); return; }
      }
      form.reportValidity();
    });

    show(0, true);
    form.classList.add('at-ready');
  }

  document.querySelectorAll('form[data-apply-tabs]').forEach(setup);
})();

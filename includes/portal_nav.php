<?php
declare(strict_types=1);

/*
 * Phone / tablet menu for every signed-in portal (admin, clients, staff,
 * startups). Printed inline right after <body> by each portal header, so the
 * menu button works as soon as the page starts showing, without waiting for
 * jQuery, Bootstrap or other footer scripts.
 *
 * Any menu button (.hamburger, #iconNavbarSidenav, .stp-menu-btn or
 * [data-nav-toggle]) opens the portal's sidebar (#sidebar, #sidenav-main or
 * #stpSidebar) as a drawer over the page, with a dark backdrop. Tapping the
 * backdrop, a menu link or Escape closes it. On wide screens, where the
 * sidebar is always shown, nothing changes.
 *
 * It also loads assets/js/row-menu.js (three-dot action menus in tables), as
 * this is the one place every portal shares.
 */

function portal_nav_tags(): string
{
    // Three-dot menus for table row actions, on every signed-in page. The version
    // changes with the file because css/js are cached for a year.
    $rowMenu = '<script src="../assets/js/row-menu.js?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/row-menu.js') . "\"></script>\n";
    return $rowMenu . <<<'HTML'
<style>
.portal-nav-backdrop{display:none}
@media (max-width:1199.98px){
  body.portal-nav-open #sidebar,
  body.portal-nav-open #sidenav-main,
  body.portal-nav-open #stpSidebar{
    position:fixed!important;top:0!important;bottom:0!important;left:0!important;margin:0!important;
    height:100vh!important;height:100dvh!important;max-height:none!important;
    transform:none!important;visibility:visible!important;opacity:1!important;
    z-index:1101!important;overflow-y:auto!important;-webkit-overflow-scrolling:touch;
    box-shadow:0 0 40px rgba(15,23,42,.35)!important;border-radius:0!important
  }
  body.portal-nav-open #sidenav-main{background:#fff!important;width:260px!important;max-width:85vw}
  body.portal-nav-open .portal-nav-backdrop{display:block;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:1100}
  body.portal-nav-open{overflow:hidden!important}
}
</style>
<script>
(function () {
  var SIDEBAR = '#sidebar, #sidenav-main, #stpSidebar';
  var BUTTON = '[data-nav-toggle], .hamburger, #iconNavbarSidenav, .stp-menu-btn';
  var backdrop = null;

  function isOpen() { return document.body.classList.contains('portal-nav-open'); }
  function setOpen(open) {
    if (!document.querySelector(SIDEBAR)) return;
    if (open && !backdrop) {
      backdrop = document.createElement('div');
      backdrop.className = 'portal-nav-backdrop';
      document.body.appendChild(backdrop);
    }
    document.body.classList.toggle('portal-nav-open', open);
    document.querySelectorAll(BUTTON).forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
  }
  window.portalNav = { open: function () { setOpen(true); }, close: function () { setOpen(false); }, toggle: function () { setOpen(!isOpen()); } };
  // Older inline handlers call these.
  window.toggleSidebar = window.portalNav.toggle;
  window.toggleStartupSidebar = function (force) { setOpen(typeof force === 'boolean' ? force : !isOpen()); };

  document.addEventListener('click', function (e) {
    var button = e.target.closest(BUTTON);
    if (button) {
      // Handle it here only, so other scripts or inline onclick cannot toggle it back.
      e.preventDefault();
      e.stopImmediatePropagation();
      setOpen(!isOpen());
      return;
    }
    if (!isOpen()) return;
    if (e.target.classList.contains('portal-nav-backdrop')) { setOpen(false); return; }
    var link = e.target.closest('a[href]');
    if (link && link.closest(SIDEBAR) && !link.matches('[data-bs-toggle], [href="#"], .nav-group-toggle')) setOpen(false);
  }, true);

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && isOpen()) setOpen(false); });
  window.addEventListener('resize', function () { if (isOpen() && window.innerWidth >= 1200) setOpen(false); });
  // Back/forward cache: never come back to a page with the menu stuck open.
  window.addEventListener('pageshow', function () { if (isOpen()) setOpen(false); });
})();
</script>
HTML;
}

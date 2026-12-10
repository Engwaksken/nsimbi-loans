</main>
</div>
<div class="toast-container" id="toast-container"></div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="datatables/jquery.dataTables.min.js"></script>
<script src="js/loanpro.js"></script>
<script src="../assets/js/table-pager.js"></script>
<script src="../assets/js/auto-filter.js"></script>
<script src="/assets/js/form-placeholders.js" defer></script>
<script>
/* Top-bar dropdowns (profile, messages, alerts) use data-bs-toggle="dropdown",
   but the staff portal does not load Bootstrap's JavaScript, so they never
   opened and the Profile link could not be reached. Open them here instead. */
(function () {
    if (window.bootstrap && window.bootstrap.Dropdown) return;
    function closeAll(except) {
        document.querySelectorAll('.dropdown-menu.show').forEach(function (menu) {
            if (menu !== except) {
                menu.classList.remove('show');
                var t = menu.parentElement && menu.parentElement.querySelector('[data-bs-toggle="dropdown"]');
                if (t) t.setAttribute('aria-expanded', 'false');
            }
        });
    }
    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-bs-toggle="dropdown"]');
        if (toggle) {
            event.preventDefault();
            var menu = toggle.parentElement.querySelector('.dropdown-menu');
            if (!menu) return;
            closeAll(menu);
            var open = menu.classList.toggle('show');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!event.target.closest('.dropdown-menu')) closeAll(null);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeAll(null);
    });
})();
</script>
</body></html>

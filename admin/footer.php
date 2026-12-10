<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script src="../datatables2/datatables.min.js"></script>
<script src="<?= htmlspecialchars(function_exists('asset_url') ? asset_url('assets/js/loanpro.js') : '../assets/js/loanpro.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(function_exists('asset_url') ? asset_url('assets/js/net-salary.js') : '../assets/js/net-salary.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(function_exists('asset_url') ? asset_url('assets/js/table-pager.js') : '../assets/js/table-pager.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(function_exists('asset_url') ? asset_url('assets/js/auto-filter.js') : '../assets/js/auto-filter.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(function_exists('asset_url') ? asset_url('assets/js/bulk-delete.js') : '../assets/js/bulk-delete.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php foreach (($pageScripts ?? []) as $pageScript): ?>
<script src="<?= htmlspecialchars($pageScript, ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endforeach; ?>

<script>
$(function() {
  if ($.fn.DataTable) {
    $('.data-table').each(function() {
      if (!$.fn.DataTable.isDataTable(this)) {
        // A leading tick-box column (bulk delete) is not sorted; sort on the next one.
        var bulkCol = $(this).find('thead th').first().hasClass('bulk-col') ? 1 : 0;
        $(this).DataTable({
          order: [[bulkCol,'desc']],
          columnDefs: bulkCol ? [{ targets: 0, orderable: false, searchable: false }] : [],
          pageLength: 25,
          responsive: true,
          dom: '<"dt-top"lf>t<"pag-wrap"ip>',
          language: {
            search: '',
            searchPlaceholder: 'Search records...',
            lengthMenu: 'Show _MENU_ records',
            info: 'Showing _START_-_END_ of _TOTAL_ records',
            paginate: {
              previous: '<i class="fas fa-chevron-left"></i>',
              next: '<i class="fas fa-chevron-right"></i>'
            }
          }
        });
      }
    });
  }
});
</script>
<script src="/assets/js/form-placeholders.js" defer></script>
</body>
</html>
<?php
/*
 * Admin > Notifications (loan_messages).
 * Filter by period (today, this week, custom range...), read status and
 * search; select several notifications to mark them read/unread or delete
 * them (delete: administrators only). The list is loaded from
 * fetch_notifications.php; bulk actions go to loan_messages_bulk.php.
 */
require "nav-head.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn)) {
    exit("Database connection not established.");
}

require_once dirname(__DIR__) . '/includes/loan_messages_filter.php';

function h($v){
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$canDelete = (int)($_SESSION['role'] ?? 0) === 1;
$stats = lm_stats($conn, []);
?>

<style>
.lm-filters { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.lm-filters .form-select, .lm-filters .form-control { width: auto; min-width: 150px; }
.lm-filters .search-box { min-width: 220px; flex: 1 1 220px; }
.lm-range { display: none; gap: .4rem; align-items: center; }
.lm-range.show { display: flex; }
.lm-check { width: 36px; }
.lm-bulkbar { display: none; align-items: center; gap: .5rem; flex-wrap: wrap; padding: .6rem 1rem; background: #eef2ff; border-bottom: 1px solid #e0e7ff; font-size: .88rem; }
.lm-bulkbar.show { display: flex; }
.lm-bulkbar .lm-count { font-weight: 600; margin-right: .25rem; }
.lm-bulkbar a { cursor: pointer; }
.lm-summary { color: #64748b; font-size: .82rem; }
tr.lm-selected td { background: #f5f7ff; }
</style>

<div class="container-fluid py-4">

<!-- ===== STATS (follow the period filter) ===== -->
<div class="stats-row mb-4">
    <?php
    $cards = [
        ['TOTAL MESSAGES', 'total_messages', 'primary', 'fa-envelope'],
        ['READ', 'total_read', 'success', 'fa-envelope-open'],
        ['UNREAD', 'total_unread', 'warning', 'fa-bell'],
        ['SENDERS', 'total_senders', 'dark', 'fa-users'],
    ];
    foreach ($cards as $c): ?>
    <div class="stats-col">
        <div class="stat-card border-<?= $c[2] ?>-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label"><?= $c[0] ?></div>
                    <div class="stat-value" data-stat="<?= $c[1] ?>"><?= number_format($stats[$c[1]]) ?></div>
                </div>
                <div class="stat-icon bg-<?= $c[2] ?>">
                    <i class="fas <?= $c[3] ?>"></i>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ===== NOTIFICATIONS ===== -->
<div class="card notifications-card">

    <div class="notifications-header">
        <div class="lm-filters">
            <input type="text" id="liveSearch" class="form-control form-control-sm search-box" placeholder="Search notifications...">

            <select id="lmPeriod" class="form-select form-select-sm" aria-label="Period">
                <?php foreach (LM_PERIODS as $value => $label): ?>
                    <option value="<?= h($value) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>

            <div class="lm-range" id="lmRange">
                <input type="date" id="lmFrom" class="form-control form-control-sm" aria-label="From date">
                <span class="text-muted small">to</span>
                <input type="date" id="lmTo" class="form-control form-control-sm" aria-label="To date">
            </div>

            <select id="lmStatus" class="form-select form-select-sm" aria-label="Status">
                <option value="">Read and unread</option>
                <option value="unread">Unread only</option>
                <option value="read">Read only</option>
            </select>

            <button type="button" id="lmReset" class="btn btn-sm btn-outline-secondary" title="Clear filters">
                <i class="fas fa-undo"></i> Reset
            </button>
        </div>
    </div>

    <div class="lm-bulkbar" id="lmBulkBar" role="region" aria-label="Selected notifications">
        <span class="lm-count" id="lmCount">0 selected</span>
        <span id="lmAllNote" class="small"></span>
        <button type="button" class="btn btn-sm btn-primary" data-bulk="read"><i class="fas fa-envelope-open me-1"></i> Mark as read</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk="unread"><i class="fas fa-envelope me-1"></i> Mark as unread</button>
        <?php if ($canDelete): ?>
            <button type="button" class="btn btn-sm btn-outline-danger" data-bulk="delete"><i class="fas fa-trash me-1"></i> Delete</button>
        <?php endif; ?>
        <button type="button" class="btn btn-sm btn-link" id="lmClear">Clear selection</button>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0" data-no-paginate>
                <thead>
                    <tr>
                        <th class="lm-check"><input type="checkbox" class="form-check-input" id="lmSelectPage" aria-label="Select all on this page"></th>
                        <th>#</th>
                        <th>Sender</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Date</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="notificationTable">
                    <tr><td colspan="7" class="text-center text-muted py-4">Loading...</td></tr>
                </tbody>
            </table>
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3">
            <span class="lm-summary" id="lmSummary"></span>
            <div id="paginationArea"></div>
        </div>
    </div>
</div>

</div>

<script>
(function () {
    var CSRF = <?= json_encode(lm_csrf()) ?>;
    var state = { page: 1, search: '', period: '', from: '', to: '', status: '', total: 0 };
    var selected = new Set();     // ids ticked on the current page
    var allMatching = false;      // "select all N matching" chosen

    var $ = function (id) { return document.getElementById(id); };
    var table = $('notificationTable');

    function filterParams() {
        var p = new URLSearchParams();
        ['search', 'period', 'status'].forEach(function (k) { if (state[k]) p.set(k, state[k]); });
        if (state.period === 'custom') {
            if (state.from) p.set('from', state.from);
            if (state.to) p.set('to', state.to);
        }
        return p;
    }

    function notify(type, message) {
        if (window.Toast && Toast[type]) { Toast[type](message); } else { alert(message); }
    }

    function load(page) {
        state.page = page || 1;
        var p = filterParams();
        p.set('page', state.page);
        fetch('fetch_notifications.php?' + p.toString(), { credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                table.innerHTML = data.rows;
                $('paginationArea').innerHTML = data.pagination;
                $('lmSummary').textContent = data.summary || '';
                state.total = data.total || 0;
                Object.keys(data.stats || {}).forEach(function (key) {
                    var el = document.querySelector('[data-stat="' + key + '"]');
                    if (el) el.textContent = Number(data.stats[key]).toLocaleString();
                });
                clearSelection();
            })
            .catch(function () {
                table.innerHTML = "<tr><td colspan='7' class='text-center text-danger py-4'>Could not load notifications. Refresh the page.</td></tr>";
            });
    }

    /* ---------- selection ---------- */
    function rowBoxes() { return table.querySelectorAll('.lm-select'); }

    function refreshSelection() {
        var boxes = rowBoxes();
        boxes.forEach(function (b) { b.closest('tr').classList.toggle('lm-selected', b.checked); });
        var count = allMatching ? state.total : selected.size;
        $('lmBulkBar').classList.toggle('show', count > 0);
        $('lmCount').textContent = Number(count).toLocaleString() + ' selected';

        var pageBox = $('lmSelectPage');
        pageBox.checked = boxes.length > 0 && selected.size === boxes.length;
        pageBox.indeterminate = selected.size > 0 && selected.size < boxes.length;

        // Offer every matching notification once the whole page is ticked.
        var note = $('lmAllNote');
        if (allMatching) {
            note.innerHTML = 'All notifications matching these filters are selected.';
        } else if (pageBox.checked && state.total > boxes.length) {
            note.innerHTML = 'All ' + boxes.length + ' on this page. <a id="lmSelectAll">Select all ' + Number(state.total).toLocaleString() + ' matching</a>';
        } else {
            note.innerHTML = '';
        }
    }

    function clearSelection() {
        selected.clear();
        allMatching = false;
        rowBoxes().forEach(function (b) { b.checked = false; });
        refreshSelection();
    }

    $('lmSelectPage').addEventListener('change', function () {
        allMatching = false;
        var on = this.checked;
        rowBoxes().forEach(function (b) {
            b.checked = on;
            if (on) { selected.add(b.value); } else { selected.delete(b.value); }
        });
        refreshSelection();
    });

    table.addEventListener('change', function (e) {
        var box = e.target.closest('.lm-select');
        if (!box) return;
        allMatching = false;
        if (box.checked) { selected.add(box.value); } else { selected.delete(box.value); }
        refreshSelection();
    });

    $('lmBulkBar').addEventListener('click', function (e) {
        if (e.target.id === 'lmSelectAll') {
            allMatching = true;
            refreshSelection();
            return;
        }
        if (e.target.closest('#lmClear')) {
            clearSelection();
            return;
        }
        var btn = e.target.closest('[data-bulk]');
        if (btn) bulk(btn.getAttribute('data-bulk'), btn);
    });

    function bulk(action, btn) {
        var count = allMatching ? state.total : selected.size;
        if (!count) return;
        var proceed = action !== 'delete'
            ? Promise.resolve(true)
            : (window.Popup && Popup.confirm
                ? Popup.confirm('Delete ' + Number(count).toLocaleString() + ' notification(s) for all staff? This can\'t be undone.')
                : Promise.resolve(confirm('Delete ' + count + ' notification(s) for all staff? This can\'t be undone.')));

        proceed.then(function (ok) {
            if (!ok) return;
            var body = allMatching ? filterParams() : new URLSearchParams();
            body.set('csrf', CSRF);
            body.set('action', action);
            if (allMatching) {
                body.set('all', '1');
            } else {
                selected.forEach(function (id) { body.append('ids[]', id); });
            }
            var old = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
            fetch('loan_messages_bulk.php', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    notify(data.success ? 'success' : 'error', data.message || 'Request failed.');
                    if (data.success) load(action === 'delete' ? state.page : state.page);
                })
                .catch(function () { notify('error', 'Request failed. Please try again.'); })
                .finally(function () { btn.disabled = false; btn.innerHTML = old; });
        });
    }

    /* ---------- single row: click or "Read" marks it read ---------- */
    function markAsRead(row) {
        var body = new URLSearchParams();
        body.set('id', row.dataset.id);
        fetch('mark_read.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function () {
                row.classList.remove('unread-row');
                row.querySelector('td:nth-child(5)').innerHTML = "<span class='badge badge-read'>Read</span>";
                row.querySelector('td:nth-child(7)').innerHTML = "<span class='text-muted small'>Done</span>";
                var unread = document.querySelector('[data-stat="total_unread"]');
                var read = document.querySelector('[data-stat="total_read"]');
                var toNum = function (el) { return parseInt(el.textContent.replace(/,/g, ''), 10) || 0; };
                if (unread && read) {
                    unread.textContent = Math.max(0, toNum(unread) - 1).toLocaleString();
                    read.textContent = (toNum(read) + 1).toLocaleString();
                }
            });
    }

    table.addEventListener('click', function (e) {
        if (e.target.closest('.lm-check')) return; // ticking a box doesn't open/read
        var row = e.target.closest('.notification-row');
        if (!row || !row.classList.contains('unread-row')) return;
        e.stopPropagation();
        markAsRead(row);
    });

    /* ---------- filters ---------- */
    $('paginationArea').addEventListener('click', function (e) {
        var link = e.target.closest('[data-page]');
        if (!link) return;
        e.preventDefault();
        load(parseInt(link.getAttribute('data-page'), 10));
    });

    var timer;
    $('liveSearch').addEventListener('input', function () {
        clearTimeout(timer);
        var value = this.value;
        timer = setTimeout(function () { state.search = value; load(1); }, 300);
    });

    $('lmPeriod').addEventListener('change', function () {
        state.period = this.value;
        $('lmRange').classList.toggle('show', state.period === 'custom');
        if (state.period !== 'custom' || state.from || state.to) load(1);
    });
    ['lmFrom', 'lmTo'].forEach(function (id) {
        $(id).addEventListener('change', function () {
            state.from = $('lmFrom').value;
            state.to = $('lmTo').value;
            load(1);
        });
    });
    $('lmStatus').addEventListener('change', function () { state.status = this.value; load(1); });

    $('lmReset').addEventListener('click', function () {
        state = { page: 1, search: '', period: '', from: '', to: '', status: '', total: 0 };
        $('liveSearch').value = '';
        $('lmPeriod').value = '';
        $('lmStatus').value = '';
        $('lmFrom').value = '';
        $('lmTo').value = '';
        $('lmRange').classList.remove('show');
        load(1);
    });

    // Kept for any old links that call it directly.
    window.loadNotifications = load;

    load(1);
})();
</script>

<?php require "footer.php"; ?>

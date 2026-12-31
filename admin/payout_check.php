<?php
declare(strict_types=1);

/*
 * Loans > Payouts to Check: loans being repaid with no payout recorded.
 * Accountants (role 6) answer for each one; admins (role 1) can look.
 * See includes/payout_check.php.
 */

$phead = 'Payouts to Check';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payout_check.php';
require_once dirname(__DIR__) . '/includes/roles.php';
require_once dirname(__DIR__) . '/includes/period_filter.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (!isset($_SESSION['logged_in']) || !role_can_check_payouts($conn, $role, $actorId)) {
    header('Location: dashboard.php');
    exit;
}
$canAnswer = $actorId > 0;
$csrf = $_SESSION['payout_csrf'] ??= bin2hex(random_bytes(32));
$show = in_array($_GET['show'] ?? '', ['paid', 'unpaid'], true) ? $_GET['show'] : 'all';
$search = mb_substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 100);
[$period, $from, $to] = period_from_request($_GET);
$filtered = $search !== '' || $period !== 'all';
// Address of this list, keeping the filters. The page's script builds the same.
$listUrl = static fn(string $show, int $page = 1): string => 'payout_check.php?'
    . http_build_query(array_filter([
        'show' => $show,
        'q' => $search,
        'period' => $period !== 'all' ? $period : '',
        'from' => $period === 'custom' ? (string)$from : '',
        'to' => $period === 'custom' ? (string)$to : '',
        'page' => $page > 1 ? (string)$page : '',
    ], 'strlen'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = static fn(string $key, int $max): string => mb_substr(trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : ''), 0, $max);
    $ids = payout_posted_ids();
    try {
        if (!$canAnswer) {
            throw new DomainException('Only accountants can answer for a payout.');
        }
        if (!hash_equals($csrf, $text('csrf_token', 128))) {
            throw new DomainException('Your session expired. Please try again.');
        }
        if (!$ids) {
            throw new DomainException('Select at least one loan.');
        }
        if ($text('action', 20) === 'confirm') {
            $done = 'Payout recorded for';
            [$saved, $refused] = payout_answer_each($ids, static fn(int $id) => payout_confirm($conn, $id, $actorId, $role,
                $text('date', 10), $text('method', 30), $text('reference', 60), $text('notes', 500), $text('entered_late', 1) === '1'));
        } elseif ($text('action', 20) === 'move_back') {
            $done = 'Moved back to Approved - Pending Disbursement:';
            [$saved, $refused] = payout_answer_each($ids, static fn(int $id) => payout_move_back($conn, $id, $actorId, $role, $text('reason', 500)));
        } else {
            throw new DomainException('Unknown action.');
        }
        $flash = [payout_summary($saved, $refused, $done), !$refused ? 'success' : ($saved ? 'warning' : 'danger')];
    } catch (DomainException $e) {
        $flash = [$e->getMessage(), 'danger'];
    }
    $_SESSION['payout_flash'] = $flash;
    header('Location: ' . $listUrl($show, (int)($_GET['page'] ?? 1)), true, 303);
    exit;
}

[$flashMsg, $flashType] = $_SESSION['payout_flash'] ?? ['', ''];
unset($_SESSION['payout_flash']);

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

// While someone types in the search box only the results are fetched, without
// the menu and its counts, and without holding up the next request.
$partial = isset($_GET['partial']);
if ($partial) {
    session_write_close();
    header('Cache-Control: no-store');
} else {
    require 'nav-head.php';
}

$ready = loan_table_has_column($conn, 'loan', 'disbursed_at');
$loans = [];
$stats = ['count' => 0, 'balance' => 0, 'with_payments' => 0];
$perPage = 25;
$page = $pages = 1;
$rows = 0;
$found = ['balance' => 0];
if ($ready) {
    $unrecorded = payout_unrecorded_sql();
    $hasPayment = payout_has_payment_sql();
    $stats = $conn->query("SELECT COUNT(*) AS count, COALESCE(SUM(l.loan_balance), 0) AS balance,
        COALESCE(SUM({$hasPayment}), 0) AS with_payments FROM loan l WHERE {$unrecorded}")->fetch_assoc();
    $filter = ['all' => '', 'paid' => " AND {$hasPayment}", 'unpaid' => " AND NOT {$hasPayment}"][$show];
    [$matches, $values] = payout_search_sql($conn, $search);
    $where = "{$unrecorded}{$filter} AND {$matches}";
    foreach ([['>=', $from], ['<=', $to]] as [$compare, $date]) {
        if ($date !== null) {
            $where .= ' AND ' . payout_approved_sql() . " {$compare} ?";
            $values[] = $date;
        }
    }
    $query = static function (string $sql) use ($conn, $values): mysqli_result {
        $stmt = $conn->prepare($sql);
        if ($values) {
            $stmt->bind_param(str_repeat('s', count($values)), ...$values);
        }
        $stmt->execute();
        return $stmt->get_result();
    };
    $found = $query("SELECT COUNT(*) AS c, COALESCE(SUM(l.loan_balance), 0) AS balance FROM loan l WHERE {$where}")->fetch_assoc();
    $rows = (int)$found['c'];
    $pages = max(1, (int)ceil($rows / $perPage));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $loans = $query("SELECT l.*, {$hasPayment} AS has_payment,
        (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.loan_id = l.id AND UPPER(TRIM(COALESCE(p.status, ''))) = 'SUCCESSFUL') AS repaid
        FROM loan l WHERE {$where} ORDER BY l.id LIMIT {$perPage} OFFSET " . ($page - 1) * $perPage)->fetch_all(MYSQLI_ASSOC);
}
$trails = getLoanAuditTrailBulk($conn, array_column($loans, 'id'));
$day = static fn($value): string => !empty($value) && strtotime((string)$value) > 0 ? date('M j, Y', strtotime((string)$value)) : 'N/A';
$self = $listUrl($show, $page);
if (!$partial):
?>


<div class="page-header mb-4">
    <div>
        <div class="title">Payouts to Check</div>
        <div class="sub">These loans count as Outstanding or Overdue, but no payout was recorded. Check each one against the bank, mobile money and cash records.</div>
    </div>
</div>

<?php if ($flashMsg !== ''): ?><div class="alert alert-<?= h($flashType) ?>" role="status"><?= h($flashMsg) ?></div><?php endif; ?>
<?php if (!$canAnswer): ?><div class="alert alert-info">You can view this list. Please log in again to record answers.</div><?php endif; ?>

<div class="stats-grid g3 stats-compact mb-4">
    <div class="stat-card c-orange">
        <div class="stat-head">
            <div class="stat-ico c-orange"><i class="fas fa-search-dollar"></i></div>
        </div>
        <div class="stat-value"><?= number_format((int)$stats['count']) ?></div>
        <div class="stat-label">Loans to Check</div>
        <div class="stat-foot"><i class="fas fa-clock"></i> No payout recorded</div>
    </div>

    <div class="stat-card c-red">
        <div class="stat-head">
            <div class="stat-ico c-red"><i class="fas fa-balance-scale"></i></div>
        </div>
        <div class="stat-value">UGX <?= number_format((float)$stats['balance']) ?></div>
        <div class="stat-label">Balance Not Confirmed</div>
        <div class="stat-foot"><i class="fas fa-exclamation-circle"></i> Counted in outstanding and overdue totals</div>
    </div>

    <div class="stat-card c-green">
        <div class="stat-head">
            <div class="stat-ico c-green"><i class="fas fa-receipt"></i></div>
        </div>
        <div class="stat-value"><?= number_format((int)$stats['with_payments']) ?></div>
        <div class="stat-label">Have Repayments</div>
        <div class="stat-foot"><i class="fas fa-check-circle"></i> Probably paid out</div>
    </div>
</div>

<div class="d-flex align-center justify-between flex-wrap gap-3 mb-3">
<div class="pills" id="pcPills">
    <?php foreach (['all' => 'All', 'unpaid' => 'No repayments', 'paid' => 'Have repayments'] as $key => $label): ?>
        <a href="<?= h($listUrl($key)) ?>" class="pill <?= $show === $key ? 'active' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>
<form method="get" action="payout_check.php" class="d-flex gap-2 align-center flex-wrap" id="pcSearch" role="search" data-shown="<?= h($listUrl($show)) ?>">
    <input type="hidden" name="show" value="<?= h($show) ?>">
    <select name="period" class="form-select" style="width:auto" aria-label="Approval period" title="By approval date, or request date when no approval was logged">
        <?php foreach (PERIOD_OPTIONS as $key => $label): ?>
            <option value="<?= $key ?>"<?= $period === $key ? ' selected' : '' ?>><?= $key === 'all' ? 'Approved: All time' : $label ?></option>
        <?php endforeach; ?>
    </select>
    <span class="gap-2 align-center" id="pcDates" style="display:<?= $period === 'custom' ? 'flex' : 'none' ?>">
        <input type="date" name="from" class="form-control" style="width:auto" value="<?= $period === 'custom' ? h($from) : '' ?>" aria-label="Approved from">
        <input type="date" name="to" class="form-control" style="width:auto" value="<?= $period === 'custom' ? h($to) : '' ?>" aria-label="Approved to">
    </span>
    <input type="search" name="q" class="form-control" value="<?= h($search) ?>" maxlength="100" style="width:260px"
           placeholder="Loan no., name, business, phone..." aria-label="Search loans to check" autocomplete="off">
    <button type="submit" class="btn btn-primary btn-sm" id="pcGo"><i class="fas fa-search"></i> Search</button>
</form>
</div>
<div id="pcResults">
<?php endif; // full page ?>
<?php if ($filtered): ?>
    <p class="text-muted fs-sm mb-2" role="status">
        <strong><?= number_format($rows) ?> <?= $rows === 1 ? 'loan' : 'loans' ?></strong>, balance UGX <?= number_format((float)$found['balance']) ?><?php
        if ($period !== 'all') {
            echo ', approved ' . ($from !== null && $from === $to ? h($day($from)) : h($from !== null ? 'from ' . $day($from) . ' ' : '') . h($to !== null ? 'to ' . $day($to) : ''));
        }
        if ($search !== '') {
            echo ', matching "' . h($search) . '"';
        }
        ?>. <a href="payout_check.php?show=<?= h($show) ?>">Clear filters</a>
    </p>
<?php endif; ?>

<?php if (!$loans): ?>
    <div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3><?= $filtered ? 'No loans found' : 'Nothing to check' ?></h3><p><?= $filtered ? 'No loan waiting for an answer matches. It may already have a payout recorded, or be outside the dates chosen.' : 'Every loan in this list has a payout recorded.' ?></p></div></div></div>
<?php else: ?>
<?php if ($canAnswer): ?>
<div class="select-bar" id="pcBulk" hidden>
    <span role="status"><i class="fas fa-check-square"></i> <strong id="pcCount"></strong></span>
    <span class="btn-row">
        <button type="button" class="btn btn-ghost btn-sm" id="pcClear">Clear</button>
        <button type="button" class="btn btn-primary btn-sm" data-pc-answer="bulk">Answer selected</button>
    </span>
</div>
<?php endif; ?>
<div class="card mb-3"><div class="card-body no-pad"><div class="table-wide">
<table class="table table-nowrap">
    <thead>
        <tr>
            <?php if ($canAnswer): ?><th><input type="checkbox" id="pcAll" aria-label="Select all loans on this page"></th><?php endif; ?>
            <th>Loan</th><th>Client</th><th>Amount</th><th>Balance</th><th>Repaid</th><th>Requested</th><th>Approved</th><th>Due</th><th>Status</th>
            <?php if ($canAnswer): ?><th>Action</th><?php endif; ?>
        </tr>
    </thead>
    <tbody>
<?php foreach ($loans as $loan):
    $id = (int)$loan['id'];
    $approved = null;
    foreach ($trails[$id] ?? [] as $entry) {
        if ($entry['action'] === 'approved') { $approved = $entry; break; }
    }
    ?>
        <tr id="loan-<?= $id ?>">
            <?php if ($canAnswer): ?><td><input type="checkbox" class="pc-pick" value="<?= $id ?>" data-balance="<?= (float)$loan['loan_balance'] ?>" aria-label="Select loan #<?= $id ?>"></td><?php endif; ?>
            <td><a href="view_loan.php?id=<?= $id ?>">#<?= $id ?></a></td>
            <td class="td-wrap td-dark"><?= h(loan_borrower($conn, $loan)['name']) ?></td>
            <td>UGX <?= number_format((float)$loan['amount']) ?></td>
            <td>UGX <?= number_format((float)$loan['loan_balance']) ?></td>
            <td>UGX <?= number_format((float)$loan['repaid']) ?></td>
            <td><?= h($day($loan['datetime'] ?? null)) ?></td>
            <td><?= h($day($approved['created_at'] ?? null)) ?></td>
            <td><?= h($day($loan['due_date'] ?? null)) ?></td>
            <td><span class="badge <?= strtoupper((string)$loan['status']) === 'OUTSTANDING' ? 'badge-warning' : 'badge-danger' ?>"><?= h($loan['status']) ?></span></td>
            <?php if ($canAnswer): ?>
                <td><button type="button" class="btn btn-primary btn-sm" data-pc-answer="<?= $id ?>"
                        data-label="Loan #<?= $id ?> - <?= h(loan_borrower($conn, $loan)['name']) ?>"
                        data-balance="<?= (float)$loan['loan_balance'] ?>" data-repaid="<?= (int)$loan['has_payment'] ?>">Answer</button></td>
            <?php endif; ?>
        </tr>
<?php endforeach; ?>
    </tbody>
</table>
</div></div></div>
<?php endif; ?>

<?php if ($pages > 1): ?>
    <div class="d-flex gap-2 align-center">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= h($listUrl($show, $page - 1)) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= h($listUrl($show, $page + 1)) ?>">Next</a><?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($partial) { exit; } ?>
</div>

<?php if ($canAnswer): ?>
<!-- Answer for one loan or the ticked ones: filled in by the page's script -->
<div class="modal-overlay pc-modal" id="pcAnswerModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="pcAnswerTitle">
        <div class="modal-header">
            <div class="modal-title"><div class="modal-ico"><i class="fas fa-search-dollar"></i></div>
                <span class="modal-title-text" id="pcAnswerTitle">Answer for this payout</span></div>
            <button type="button" class="modal-close" data-pc-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="detail-grid mb-4">
                <div class="detail-item"><div class="lbl">For</div><div class="val" id="pcAnswerFor"></div></div>
                <div class="detail-item"><div class="lbl">Balance</div><div class="val" id="pcAnswerBalance"></div></div>
            </div>
            <div class="modal-choice" role="tablist">
                <button type="button" class="pill active" data-pc-pane="pcSent" role="tab" aria-selected="true"><i class="fas fa-check"></i> The money was sent</button>
                <button type="button" class="pill" data-pc-pane="pcNotSent" role="tab" aria-selected="false"><i class="fas fa-undo"></i> It was not sent</button>
            </div>
            <form method="post" class="modal-pane" id="pcSent">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="confirm">
                <div class="form-group">
                    <label class="form-label" for="pcDate">Date sent <span data-pc-many>(the same for all)</span></label>
                    <input id="pcDate" class="form-control" type="date" name="date" required max="<?= payout_today() ?>">
                    <label class="check-line mt-2"><input type="checkbox" name="entered_late" value="1"> The loan was entered here after it was paid out</label>
                    <div class="form-help">Tick this when the date sent is before the request date.</div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="pcMethod">How it was sent</label>
                    <select id="pcMethod" class="form-select" name="method" required>
                        <option value="">Select...</option>
                        <?php foreach (PAYOUT_METHODS as $key => $label): ?><option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="grid-2">
                    <div class="form-group">
                        <label class="form-label" for="pcRef">Reference <span class="fw-400">(optional)</span></label>
                        <input id="pcRef" class="form-control" name="reference" maxlength="60">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pcNotes">Notes <span class="fw-400">(optional)</span></label>
                        <input id="pcNotes" class="form-control" name="notes" maxlength="500">
                    </div>
                </div>
                <div class="form-help">Balances and due dates stay the same. Clients are not emailed.</div>
                <div class="form-actions">
                    <button type="button" class="btn btn-ghost" data-pc-close>Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Record payout</button>
                </div>
            </form>
            <form method="post" class="modal-pane" id="pcNotSent" hidden>
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="move_back">
                <div class="alert alert-warning" id="pcRepaidNote" hidden><i class="fas fa-exclamation-triangle"></i>
                    <span>This loan has repayments, so the money was almost certainly sent. It cannot be moved back.</span></div>
                <div class="form-group">
                    <label class="form-label" for="pcReason">How you know <span data-pc-many>(the same for all)</span></label>
                    <input id="pcReason" class="form-control" name="reason" required maxlength="500">
                </div>
                <div class="form-help">The loan goes back to Approved - Pending Disbursement, late penalties are removed, and it can be paid out
                    from the Disbursement page. <span data-pc-many>Loans with repayments are skipped.</span></div>
                <div class="form-actions">
                    <button type="button" class="btn btn-ghost" data-pc-close>Cancel</button>
                    <button type="submit" class="btn btn-warning" id="pcMoveBack"><i class="fas fa-undo"></i> Move back</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var results = document.getElementById('pcResults');
    var form = document.getElementById('pcSearch'), box = form.elements.q;
    var top = document.getElementById('global-search');

    /* ---------- Answering: listeners sit on the results box, so they also work on fetched rows ---------- */
    function boxes() { return Array.from(results.querySelectorAll('.pc-pick')); }
    function picked() { return boxes().filter(function (b) { return b.checked; }); }
    function label() { var n = picked().length; return n + (n === 1 ? ' loan' : ' loans'); }
    function refresh() {
        var bulk = document.getElementById('pcBulk'), all = document.getElementById('pcAll');
        if (!bulk || !all) return;
        var chosen = picked(), total = boxes().length;
        var balance = chosen.reduce(function (sum, b) { return sum + Number(b.dataset.balance); }, 0);
        bulk.hidden = chosen.length === 0;
        document.getElementById('pcCount').textContent = label() + ' selected, balance UGX ' + Math.round(balance).toLocaleString();
        all.checked = chosen.length > 0 && chosen.length === total;
        all.indeterminate = chosen.length > 0 && chosen.length < total;
    }
    function setAll(on) { boxes().forEach(function (b) { b.checked = on; }); refresh(); }

    results.addEventListener('change', function (e) {
        if (e.target.id === 'pcAll') setAll(e.target.checked);
        else if (e.target.classList.contains('pc-pick')) refresh();
    });
    /* ---------- The Answer modal: one loan, or every ticked one ---------- */
    var modal = document.getElementById('pcAnswerModal');
    function money(n) { return 'UGX ' + Math.round(n).toLocaleString(); }
    function showPane(id) {
        modal.querySelectorAll('[data-pc-pane]').forEach(function (b) {
            var on = b.dataset.pcPane === id;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', String(on));
        });
        modal.querySelectorAll('.modal-pane').forEach(function (p) { p.hidden = p.id !== id; });
    }
    function openAnswer(button) {
        var bulk = button.dataset.pcAnswer === 'bulk';
        var ids = bulk ? picked().map(function (b) { return b.value; }) : [button.dataset.pcAnswer];
        if (!ids.length) return;
        var balance = bulk ? picked().reduce(function (sum, b) { return sum + Number(b.dataset.balance); }, 0) : Number(button.dataset.balance);
        var repaid = !bulk && button.dataset.repaid === '1';
        document.getElementById('pcAnswerTitle').textContent = bulk ? 'Answer for ' + label() : 'Answer for this payout';
        document.getElementById('pcAnswerFor').textContent = bulk ? label() + ' selected' : button.dataset.label;
        document.getElementById('pcAnswerBalance').textContent = money(balance);
        modal.querySelectorAll('[data-pc-many]').forEach(function (el) { el.hidden = !bulk; });
        document.getElementById('pcRepaidNote').hidden = !repaid;
        document.getElementById('pcReason').disabled = repaid;
        document.getElementById('pcMoveBack').disabled = repaid;
        modal.querySelectorAll('form').forEach(function (f) {
            f.reset();
            f.action = location.pathname + location.search; // the list as filtered now
            f.querySelectorAll('[name="loan_ids[]"]').forEach(function (i) { i.remove(); });
            ids.forEach(function (id) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'loan_ids[]';
                input.value = id;
                f.appendChild(input);
            });
        });
        showPane('pcSent');
        if (window.Modal) { Modal.open(modal.id); } else { modal.classList.add('open'); }
        modal.setAttribute('aria-hidden', 'false');
    }
    function closeAnswer() {
        if (window.Modal) { Modal.close(modal.id); } else { modal.classList.remove('open'); }
        modal.setAttribute('aria-hidden', 'true');
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('#pcClear')) return setAll(false);
        var button = e.target.closest('[data-pc-answer]');
        if (button && modal) return openAnswer(button);
        if (!modal || !modal.contains(e.target)) return;
        var pane = e.target.closest('[data-pc-pane]');
        if (pane) return showPane(pane.dataset.pcPane);
        if (e.target === modal || e.target.closest('[data-pc-close]')) closeAnswer();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal && modal.classList.contains('open')) closeAnswer();
    });
    if (modal) modal.addEventListener('submit', function (e) {
        var button = e.target.querySelector('button[type=submit]');
        setTimeout(function () { button.disabled = true; button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving'; }, 0);
    });
    refresh(); // the browser may restore ticks on Back

    /* ---------- Searching and filtering: the box itself is never reloaded, so typing is not interrupted ---------- */
    var timer = null, loading = false, shown = form.dataset.shown;
    function address(show) {
        var f = form.elements, custom = f.period.value === 'custom';
        var query = new URLSearchParams({ show: show || f.show.value });
        if (box.value.trim()) query.set('q', box.value.trim());
        if (f.period.value !== 'all') query.set('period', f.period.value);
        if (custom && f.from.value) query.set('from', f.from.value);
        if (custom && f.to.value) query.set('to', f.to.value);
        return 'payout_check.php?' + query;
    }
    // One request at a time, so a slow server is never flooded. When it answers,
    // anything typed meanwhile is searched next.
    function search() {
        clearTimeout(timer);
        var url = address();
        if (loading || url === shown) return;
        loading = true;
        results.style.opacity = '.55';
        fetch(url + '&partial=1', { credentials: 'same-origin' }).then(function (res) {
            // Signed out, or an error: let the full page deal with it.
            if (!res.ok || res.redirected) throw new Error('reload');
            return res.text();
        }).then(function (html) {
            results.innerHTML = html;
            results.style.opacity = '';
            loading = false;
            shown = url;
            history.replaceState(null, '', url);
            document.querySelectorAll('#pcPills a').forEach(function (a) {
                a.href = address(new URL(a.href).searchParams.get('show'));
            });
            refresh();
            search();
        }).catch(function () { location.assign(address()); });
    }
    document.getElementById('pcGo').style.display = 'none'; // only needed without JavaScript
    function soon() { clearTimeout(timer); timer = setTimeout(search, 300); }

    box.addEventListener('input', function () { if (top) top.value = box.value; soon(); });
    form.addEventListener('submit', function (e) { e.preventDefault(); search(); });
    form.addEventListener('change', function (e) {
        if (e.target === box) return;
        document.getElementById('pcDates').style.display = form.elements.period.value === 'custom' ? 'flex' : 'none';
        search();
    });
    if (top) { // the search box in the top bar searches this list too
        top.value = box.value;
        top.addEventListener('input', function () { box.value = top.value; soon(); });
        top.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); search(); } });
    }
})();
</script>

<?php require 'footer.php'; ?>

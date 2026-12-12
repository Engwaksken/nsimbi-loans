<?php
declare(strict_types=1);

/*
 * Loans > Payment Slips: repayments clients sent with a payment slip.
 * A loan officer checks the slip, then approves (the loan balance goes down
 * automatically, and the loan is cleared when fully paid) or rejects with a
 * reason. Reviewer (1), loan officer (2) and accountant (6); officers only see
 * the loans assigned to them.
 */

$phead = 'Payment Slips';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payment_slips.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (!isset($_SESSION['logged_in']) || !in_array($role, PAYMENT_SLIP_REVIEW_ROLES, true) || $actorId <= 0) {
    header('Location: dashboard.php');
    exit();
}

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

require_once dirname(__DIR__) . '/includes/officer_assignment.php';
// A database problem used to stop the page with a blank screen; it is now
// logged and shown (to administrators) above an empty list.
$loadError = '';
try {
    payment_slips_ensure_schema($conn);
    organisations_ensure_table($conn);
} catch (Throwable $e) {
    $loadError = $e->getMessage();
    error_log('Payment slips schema: ' . $loadError);
}

if (empty($_SESSION['payment_slips_csrf'])) {
    $_SESSION['payment_slips_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['payment_slips_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['Your session expired. Please try again.', 'error'];
    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $decision = (string)($_POST['decision'] ?? '');
        $raw = preg_replace('/[^0-9.]/', '', (string)($_POST['approved_amount'] ?? ''));
        try {
            $r = payment_slip_review(
                $conn,
                (int)($_POST['payment_id'] ?? 0),
                $actorId,
                $role,
                $decision,
                (string)($_POST['note'] ?? ''),
                $raw !== '' && is_numeric($raw) ? (float)$raw : null
            );
            $flash = $r['status'] === 'SUCCESSFUL'
                ? ['Payment approved. Loan #' . $r['loan_id'] . ' balance: ' . loan_money($r['old_balance']) . ' → ' . loan_money($r['new_balance'])
                    . ($r['new_balance'] <= 0 ? ' (loan cleared).' : '.'), 'success']
                : ['Payment rejected. The client has been told why.', 'success'];
        } catch (DomainException $e) {
            $flash = [$e->getMessage(), 'error'];
        } catch (Throwable $e) {
            error_log('payment slip review: ' . $e->getMessage());
            $flash = ['The payment could not be saved. Please try again.', 'error'];
        }
    }
    $_SESSION['payment_slips_flash'] = $flash;
    // Back to the same list: status, filters and page are kept.
    $keep = array_intersect_key($_GET, array_flip(['status', 'search', 'method', 'from', 'to', 'per_page', 'page']));
    $keep = array_filter(array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $keep), static fn($v) => $v !== '');
    header('Location: payment_slips.php' . ($keep ? '?' . http_build_query($keep) : ''), true, 303);
    exit;
}


/* ---------------------------------------------------------------------------
 | Filters (GET): status, search, method, sent between, per page, page
 * ------------------------------------------------------------------------- */
$statusOptions = ['pending' => 'Waiting for review', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'];
$status = (string)($_GET['status'] ?? ($_GET['tab'] ?? 'pending'));
if ($status === 'reviewed') {
    $status = 'all'; // old "Reviewed" tab links
}
if (!isset($statusOptions[$status])) {
    $status = 'pending';
}
$search = mb_substr(trim((string)($_GET['search'] ?? '')), 0, 100, 'UTF-8');
$method = (string)($_GET['method'] ?? '');
if ($method !== '' && !array_key_exists($method, PAYMENT_METHODS)) {
    $method = '';
}
$validDate = static fn(string $d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false ? $d : '';
$dateFrom = $validDate((string)($_GET['from'] ?? ''));
$dateTo = $validDate((string)($_GET['to'] ?? ''));
$perPageOptions = [10, 25, 50, 100];
$perPage = (int)($_GET['per_page'] ?? 25);
if (!in_array($perPage, $perPageOptions, true)) {
    $perPage = 25;
}
$page = max(1, (int)($_GET['page'] ?? 1));

/** This page's URL with the current filters, changed by $over. */
function ps_url(array $over = []): string
{
    global $status, $search, $method, $dateFrom, $dateTo, $perPage, $page;
    $q = array_merge([
        'status' => $status, 'search' => $search, 'method' => $method,
        'from' => $dateFrom, 'to' => $dateTo, 'per_page' => $perPage, 'page' => $page,
    ], $over);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    return 'payment_slips.php' . ($q ? '?' . http_build_query($q) : '');
}

// Names come from tables created at different times (organisations by this
// app, user/startups/customers earlier), so their collations can differ;
// convert before COALESCE so MySQL doesn't refuse to mix them.
$txt = static fn(string $expr): string => "CONVERT({$expr} USING utf8mb4) COLLATE utf8mb4_unicode_ci";
$clientNameSql = "COALESCE({$txt('org.company_name')}, {$txt('st.company_name')}, "
    . $txt("TRIM(CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, '')))") . ')';
$clientPhoneSql = "COALESCE({$txt('org.phone')}, {$txt('st.phone')}, {$txt('c.phone')})";

$from = "
    FROM payments p
    INNER JOIN loan l ON l.id = p.loan_id
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN startups st ON " . loan_startup_on($conn) . "
    LEFT JOIN user u ON l.organisation_id IS NULL AND u.id = COALESCE(p.user_id, l.client_id)
    LEFT JOIN customers c ON c.user_id = u.id
";

// Slip payments: waiting, or reviewed on this page. Loan officers only see
// payments on their own loans (officer_loan_sql() is '' for everyone else).
$scope = "(UPPER(p.status) = 'PENDING' OR (UPPER(p.status) IN ('SUCCESSFUL', 'REJECTED') AND p.reviewed_at IS NOT NULL))"
    . officer_loan_sql('l');

$where = $scope;
$params = [];
$types = '';
$where .= match ($status) {
    'pending'  => " AND UPPER(p.status) = 'PENDING'",
    'approved' => " AND UPPER(p.status) = 'SUCCESSFUL'",
    'rejected' => " AND UPPER(p.status) = 'REJECTED'",
    default    => '',
};
if ($search !== '') {
    $like = '%' . $search . '%';
    $where .= " AND ({$clientNameSql} LIKE ? OR {$clientPhoneSql} LIKE ? OR "
        . $txt('p.transaction_reference') . ' LIKE ? OR CAST(p.loan_id AS CHAR) = ?)';
    array_push($params, $like, $like, $like, ltrim($search, '#'));
    $types .= 'ssss';
}
if ($method !== '') {
    $where .= ' AND p.payment_method = ?';
    $params[] = $method;
    $types .= 's';
}
if ($dateFrom !== '') {
    $where .= ' AND p.datetime >= ?';
    $params[] = $dateFrom . ' 00:00:00';
    $types .= 's';
}
if ($dateTo !== '') {
    $where .= ' AND p.datetime <= ?';
    $params[] = $dateTo . ' 23:59:59';
    $types .= 's';
}
// Waiting slips oldest first (first come, first served); reviewed newest first.
$order = $status === 'pending' ? 'p.id ASC' : 'COALESCE(p.reviewed_at, p.datetime) DESC, p.id DESC';

$stats = ['pending' => [0, 0.0], 'approved' => [0, 0.0], 'rejected' => [0, 0.0], 'month' => [0, 0.0]];
$rows = [];
$totalRows = 0;
try {
    // Statistics: everything this user may see, whatever the filters.
    $monthStart = date('Y-m-01 00:00:00');
    $r = $conn->query("
        SELECT
            SUM(UPPER(p.status) = 'PENDING') AS pc, COALESCE(SUM(CASE WHEN UPPER(p.status) = 'PENDING' THEN p.amount END), 0) AS pa,
            SUM(UPPER(p.status) = 'SUCCESSFUL') AS ac, COALESCE(SUM(CASE WHEN UPPER(p.status) = 'SUCCESSFUL' THEN p.amount END), 0) AS aa,
            SUM(UPPER(p.status) = 'REJECTED') AS rc, COALESCE(SUM(CASE WHEN UPPER(p.status) = 'REJECTED' THEN p.amount END), 0) AS ra,
            SUM(UPPER(p.status) = 'SUCCESSFUL' AND p.reviewed_at >= '{$monthStart}') AS mc,
            COALESCE(SUM(CASE WHEN UPPER(p.status) = 'SUCCESSFUL' AND p.reviewed_at >= '{$monthStart}' THEN p.amount END), 0) AS ma
        FROM payments p INNER JOIN loan l ON l.id = p.loan_id
        WHERE {$scope}
    ");
    $s = $r ? $r->fetch_assoc() : [];
    $stats = [
        'pending'  => [(int)($s['pc'] ?? 0), (float)($s['pa'] ?? 0)],
        'approved' => [(int)($s['ac'] ?? 0), (float)($s['aa'] ?? 0)],
        'rejected' => [(int)($s['rc'] ?? 0), (float)($s['ra'] ?? 0)],
        'month'    => [(int)($s['mc'] ?? 0), (float)($s['ma'] ?? 0)],
    ];

    $stmt = $conn->prepare("SELECT COUNT(*) AS n {$from} WHERE {$where}");
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $totalRows = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();

    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $conn->prepare("
        SELECT p.*, l.loan_balance, l.status AS loan_status,
               {$clientNameSql} AS client_name, {$clientPhoneSql} AS client_phone,
               TRIM(CONCAT(COALESCE(r.fname, ''), ' ', COALESCE(r.lname, ''))) AS reviewer_name,
               (SELECT COALESCE(SUM(p2.amount), 0) FROM payments p2
                 WHERE p2.loan_id = p.loan_id AND UPPER(p2.status) = 'PENDING' AND p2.id < p.id) AS pending_before
        {$from}
        LEFT JOIN user r ON r.id = p.reviewed_by
        WHERE {$where}
        ORDER BY {$order}
        LIMIT {$perPage} OFFSET {$offset}
    ");
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    $loadError = $e->getMessage();
    error_log('Payment slips list: ' . $loadError);
    $rows = [];
    $totalRows = 0;
}
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$showingFrom = $totalRows ? ($page - 1) * $perPage + 1 : 0;
$showingTo = min($totalRows, $page * $perPage);
$filtersOn = $search !== '' || $method !== '' || $dateFrom !== '' || $dateTo !== '';

[$flashMsg, $flashType] = $_SESSION['payment_slips_flash'] ?? ['', ''];
unset($_SESSION['payment_slips_flash']);

$psDate = static fn($v): string => !empty($v) ? date('j M Y, g:i A', (int)strtotime((string)$v)) : '-';

require "nav-head.php";
?>

<style>
.ps-filters { display:grid; grid-template-columns: 2fr 1fr 1fr 1fr 1fr .7fr auto; gap:.6rem; align-items:end; padding:1rem 1.35rem; }
.ps-filters label { font-size:.7rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; letter-spacing:.04em; margin-bottom:.2rem; display:block; }
.ps-filters .btns { display:flex; gap:.4rem; white-space:nowrap; }
@media (max-width:1100px) { .ps-filters { grid-template-columns: repeat(3, minmax(0, 1fr)); } .ps-filters .ps-search { grid-column: 1 / -1; } }
@media (max-width:560px)  { .ps-filters { grid-template-columns: 1fr 1fr; } }
.ps-status-tabs { display:flex; gap:.4rem; flex-wrap:wrap; }
.ps-status-tabs a { padding:.32rem .85rem; border-radius:999px; border:1px solid var(--border); font-weight:700; font-size:.76rem; text-decoration:none; color:var(--text-secondary); background:#fff; }
.ps-status-tabs a.active { background:var(--primary); border-color:var(--primary); color:#fff; }
.ps-status-tabs a .n { opacity:.75; margin-left:.25rem; }
.ps-thumb { width:46px; height:46px; border-radius:8px; background:#f3f7fb; display:flex; align-items:center; justify-content:center; overflow:hidden; color:#6b7280; flex-shrink:0; }
.ps-thumb img { width:100%; height:100%; object-fit:cover; }
.ps-amount { font-weight:800; color:var(--primary); white-space:nowrap; }
.ps-warn { color:#92400e; font-size:.7rem; }
.ps-modal-slip { display:block; border-radius:10px; background:#f3f7fb; min-height:160px; max-height:360px; overflow:hidden; text-align:center; }
.ps-modal-slip img { max-width:100%; max-height:360px; object-fit:contain; }
.ps-modal-slip .ps-noslip { display:flex; min-height:160px; align-items:center; justify-content:center; flex-direction:column; gap:.3rem; color:#6b7280; font-size:.85rem; }
.ps-kv { display:flex; justify-content:space-between; gap:.5rem; font-size:.84rem; padding:.2rem 0; border-bottom:1px dashed var(--border-light); }
.ps-kv span:first-child { color:var(--text-muted); }
.ps-review-grid { display:grid; grid-template-columns:1fr 1fr; gap:1.1rem; }
.ps-approve-fields { display:grid; grid-template-columns:1fr 1fr; gap:.8rem 1.1rem; margin-top:1rem; padding-top:1rem; border-top:1px solid var(--border); }
.ps-modal [hidden] { display:none !important; }
#psRejectModal .modal-body { min-height:0; }
.ps-modal .modal-footer .ps-left { margin-right:auto; }
.ps-actions { display:inline-flex; gap:.35rem; }
@media (max-width:700px) { .ps-review-grid, .ps-approve-fields { grid-template-columns:1fr; } .ps-modal .modal-footer { flex-wrap:wrap; } }
</style>

<div class="page-header">
    <div>
        <div class="title">Payment Slips</div>
        <div class="sub">Repayments sent with a payment slip. Check the slip, then approve (the loan balance goes down) or reject with a reason.</div>
    </div>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert <?= $flashType === 'error' ? 'alert-danger' : 'alert-success' ?>"><?= h($flashMsg) ?></div>
<?php endif; ?>
<?php if ($loadError !== ''): ?>
    <div class="alert alert-danger">Payment slips could not be loaded.
        <?php if ((int)($_SESSION['role'] ?? 0) === 1): ?><br><small>Database said: <?= h($loadError) ?></small><?php endif; ?>
    </div>
<?php endif; ?>

<div class="stats-grid stats-compact">
    <a class="stat-card c-orange" href="<?= h(ps_url(['status' => 'pending', 'page' => 1])) ?>">
        <div class="stat-head"><div class="stat-ico c-orange"><i class="fas fa-hourglass-half"></i></div></div>
        <div class="stat-value"><?= number_format($stats['pending'][0]) ?></div>
        <div class="stat-label">Waiting for review</div>
        <div class="stat-foot"><?= h(loan_money($stats['pending'][1])) ?></div>
    </a>
    <a class="stat-card c-green" href="<?= h(ps_url(['status' => 'approved', 'page' => 1])) ?>">
        <div class="stat-head"><div class="stat-ico c-green"><i class="fas fa-check-circle"></i></div></div>
        <div class="stat-value"><?= number_format($stats['approved'][0]) ?></div>
        <div class="stat-label">Approved</div>
        <div class="stat-foot"><?= h(loan_money($stats['approved'][1])) ?></div>
    </a>
    <a class="stat-card c-red" href="<?= h(ps_url(['status' => 'rejected', 'page' => 1])) ?>">
        <div class="stat-head"><div class="stat-ico c-red"><i class="fas fa-times-circle"></i></div></div>
        <div class="stat-value"><?= number_format($stats['rejected'][0]) ?></div>
        <div class="stat-label">Rejected</div>
        <div class="stat-foot"><?= h(loan_money($stats['rejected'][1])) ?></div>
    </a>
    <div class="stat-card c-blue">
        <div class="stat-head"><div class="stat-ico c-blue"><i class="fas fa-calendar-check"></i></div></div>
        <div class="stat-value"><?= h(loan_money($stats['month'][1])) ?></div>
        <div class="stat-label">Approved this month</div>
        <div class="stat-foot"><?= number_format($stats['month'][0]) ?> payment<?= $stats['month'][0] === 1 ? '' : 's' ?> in <?= h(date('F')) ?></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="ps-status-tabs">
            <?php foreach ($statusOptions as $key => $label):
                $n = match ($key) { 'pending' => $stats['pending'][0], 'approved' => $stats['approved'][0], 'rejected' => $stats['rejected'][0],
                    default => $stats['pending'][0] + $stats['approved'][0] + $stats['rejected'][0] }; ?>
                <a href="<?= h(ps_url(['status' => $key, 'page' => 1])) ?>" class="<?= $status === $key ? 'active' : '' ?>"><?= h($label) ?><span class="n"><?= number_format($n) ?></span></a>
            <?php endforeach; ?>
        </div>
        <div class="fs-sm text-muted">
            <?= $totalRows ? 'Showing ' . number_format($showingFrom) . '-' . number_format($showingTo) . ' of ' . number_format($totalRows) : 'No payments' ?>
        </div>
    </div>

    <form data-auto-filter method="GET" action="payment_slips.php" class="ps-filters">
        <input type="hidden" name="status" value="<?= h($status) ?>">
        <div class="ps-search">
            <label for="psSearch">Search</label>
            <input type="search" id="psSearch" name="search" value="<?= h($search) ?>" class="form-control form-control-sm" placeholder="Client, phone, transaction ID or loan #">
        </div>
        <div>
            <label for="psMethod">Method</label>
            <select id="psMethod" name="method" class="form-select form-select-sm">
                <option value="">All methods</option>
                <?php foreach (PAYMENT_METHODS as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $method === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="psFrom">Sent from</label>
            <input type="date" id="psFrom" name="from" value="<?= h($dateFrom) ?>" class="form-control form-control-sm">
        </div>
        <div>
            <label for="psTo">Sent to</label>
            <input type="date" id="psTo" name="to" value="<?= h($dateTo) ?>" class="form-control form-control-sm">
        </div>
        <div>
            <label for="psStatus">Status</label>
            <select id="psStatus" class="form-select form-select-sm" onchange="this.form.status.value=this.value">
                <?php foreach ($statusOptions as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $status === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="psPer">Per page</label>
            <select id="psPer" name="per_page" class="form-select form-select-sm">
                <?php foreach ($perPageOptions as $n): ?>
                    <option value="<?= $n ?>" <?= $perPage === $n ? 'selected' : '' ?>><?= $n ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="btns">
            <button type="submit" class="btn btn-primary btn-sm mb-0"><i class="fas fa-filter"></i> Filter</button>
            <?php if ($filtersOn): ?>
                <a href="<?= h(ps_url(['search' => '', 'method' => '', 'from' => '', 'to' => '', 'page' => 1])) ?>" class="btn btn-outline-secondary btn-sm mb-0">Clear</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Slip</th>
                    <th>Client</th>
                    <th>Loan</th>
                    <th>Amount</th>
                    <th>Method / Transaction ID</th>
                    <th>Sent</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">
                    <?= $loadError !== '' ? 'Nothing to show.' : ($filtersOn ? 'No payments match these filters.'
                        : ($status === 'pending' ? 'No payments are waiting for review.' : 'No payments here yet.')) ?>
                </td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $p):
                $id = (int)$p['id'];
                $hasSlip = !empty($p['slip_path']);
                $isImage = str_starts_with((string)($p['slip_mime'] ?? ''), 'image/');
                $rowStatus = strtoupper((string)$p['status']);
                $balance = (float)$p['loan_balance'];
                $amount = (float)$p['amount'];
                $methodLabel = PAYMENT_METHODS[$p['payment_method'] ?? ''] ?? ((string)($p['payment_method'] ?? '') ?: '-');
                $clientName = (string)($p['client_name'] ?: 'Client');
                ?>
                <tr>
                    <td>
                        <?php if ($hasSlip): ?>
                            <a class="ps-thumb" href="payment_slip_file.php?id=<?= $id ?>" target="_blank" rel="noopener" title="Open slip">
                                <?php if ($isImage): ?><img src="payment_slip_file.php?id=<?= $id ?>" alt="Slip" loading="lazy">
                                <?php else: ?><i class="fas fa-file-pdf fa-lg"></i><?php endif; ?>
                            </a>
                        <?php else: ?>
                            <span class="ps-thumb" title="No slip attached (older app version)"><i class="fas fa-exclamation-triangle"></i></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="cell-name"><?= h($clientName) ?></div>
                        <div class="cell-sub"><?= h($p['client_phone'] ?? '') ?></div>
                    </td>
                    <td><a href="view_loan.php?id=<?= (int)$p['loan_id'] ?>">#<?= (int)$p['loan_id'] ?></a>
                        <div class="cell-sub">Balance <?= h(loan_money($balance)) ?></div></td>
                    <td>
                        <div class="ps-amount"><?= h(loan_money($amount)) ?></div>
                        <?php if ($p['claimed_amount'] !== null && abs((float)$p['claimed_amount'] - $amount) > 0.009): ?>
                            <div class="cell-sub">Client entered <?= h(loan_money((float)$p['claimed_amount'])) ?></div>
                        <?php endif; ?>
                        <?php if ($rowStatus === 'PENDING' && (float)$p['pending_before'] > 0): ?>
                            <div class="ps-warn"><i class="fas fa-exclamation-circle"></i> Another <?= h(loan_money((float)$p['pending_before'])) ?> waiting on this loan</div>
                        <?php endif; ?>
                    </td>
                    <td><?= h($methodLabel) ?><div class="cell-sub"><?= h($p['transaction_reference'] ?: '-') ?></div></td>
                    <td class="text-nowrap"><?= h($psDate($p['datetime'] ?? null)) ?></td>
                    <td>
                        <?php if ($rowStatus === 'PENDING'): ?>
                            <span class="badge badge-warning">Waiting</span>
                        <?php else: ?>
                            <span class="badge <?= $rowStatus === 'SUCCESSFUL' ? 'badge-success' : 'badge-danger' ?>"><?= $rowStatus === 'SUCCESSFUL' ? 'Approved' : 'Rejected' ?></span>
                            <div class="cell-sub">by <?= h($p['reviewer_name'] ?: 'staff') ?>, <?= h($psDate($p['reviewed_at'] ?? null)) ?></div>
                            <?php if (!empty($p['review_note'])): ?><div class="cell-sub" title="<?= h($p['review_note']) ?>"><?= h(mb_strimwidth((string)$p['review_note'], 0, 60, '...')) ?></div><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="text-end">
                        <?php if ($rowStatus === 'PENDING'): ?>
                            <div class="ps-actions" data-payment
                                data-id="<?= $id ?>"
                                data-client="<?= h($clientName) ?>"
                                data-phone="<?= h($p['client_phone'] ?? '') ?>"
                                data-loan="<?= (int)$p['loan_id'] ?>"
                                data-amount="<?= (int)round($amount) ?>"
                                data-amount-text="<?= h(loan_money($amount)) ?>"
                                data-balance="<?= (int)ceil($balance) ?>"
                                data-balance-text="<?= h(loan_money($balance)) ?>"
                                data-after-text="<?= h(loan_money(max(0, $balance - $amount)) . ($balance - $amount <= 0 ? ' (cleared)' : '')) ?>"
                                data-method="<?= h($methodLabel) ?>"
                                data-ref="<?= h($p['transaction_reference'] ?: '-') ?>"
                                data-sent="<?= h($psDate($p['datetime'] ?? null)) ?>"
                                data-slip="<?= $hasSlip ? ($isImage ? 'image' : 'file') : '' ?>"
                                data-warn="<?= (float)$p['pending_before'] > 0 ? h('Another payment of ' . loan_money((float)$p['pending_before']) . ' on this loan is also waiting. Check they are not the same slip.') : '' ?>">
                                <button type="button" class="btn btn-primary btn-sm mb-0" data-ps-review><i class="fas fa-search"></i> Review</button>
                                <button type="button" class="btn btn-danger btn-sm mb-0" data-ps-reject><i class="fas fa-times"></i> Reject</button>
                            </div>
                        <?php elseif ($hasSlip): ?>
                            <a class="btn btn-outline-secondary btn-sm mb-0" href="payment_slip_file.php?id=<?= $id ?>" target="_blank" rel="noopener">View slip</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pag-wrap">
        <div class="pag-info">Page <?= $page ?> of <?= $totalPages ?></div>
        <div class="pagination">
            <a class="pg-btn <?= $page <= 1 ? 'dis' : '' ?>" href="<?= h(ps_url(['page' => $page - 1])) ?>" aria-label="Previous"><i class="fas fa-chevron-left"></i></a>
            <?php
            $window = array_unique(array_filter([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $totalPages], static fn($n) => $n >= 1 && $n <= $totalPages));
            sort($window);
            $prev = 0;
            foreach ($window as $n):
                if ($n - $prev > 1): ?><span class="pg-dots">...</span><?php endif; ?>
                <a class="pg-btn <?= $n === $page ? 'act' : '' ?>" href="<?= h(ps_url(['page' => $n])) ?>"><?= $n ?></a>
            <?php $prev = $n; endforeach; ?>
            <a class="pg-btn <?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= h(ps_url(['page' => $page + 1])) ?>" aria-label="Next"><i class="fas fa-chevron-right"></i></a>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Review a waiting payment: slip preview and details, then approve. -->
<div class="modal-overlay ps-modal" id="psReviewModal" aria-hidden="true">
    <div class="modal-box lg" role="dialog" aria-modal="true" aria-labelledby="psReviewTitle">
        <form method="POST" action="<?= h(ps_url()) ?>" onsubmit="return confirm('Approve this payment and reduce the loan balance?')">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-receipt"></i></div>
                    <span class="modal-title-text" id="psReviewTitle">Review payment</span></div>
                <button type="button" class="modal-close" data-ps-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="payment_id" class="ps-pid">
                <input type="hidden" name="decision" value="approve">
                <div class="ps-review-grid">
                    <div>
                        <a class="ps-modal-slip" id="psSlipLink" target="_blank" rel="noopener"></a>
                        <div class="fs-xs text-muted mt-1" id="psSlipHint">Click the slip to open it full size.</div>
                    </div>
                    <div>
                        <div class="ps-kv"><span>Client</span><strong id="psClient"></strong></div>
                        <div class="ps-kv"><span>Phone</span><span id="psPhone"></span></div>
                        <div class="ps-kv"><span>Loan</span><a id="psLoan" href="#"></a></div>
                        <div class="ps-kv"><span>Amount</span><strong id="psAmount"></strong></div>
                        <div class="ps-kv"><span>Method</span><span id="psMethodText"></span></div>
                        <div class="ps-kv"><span>Transaction ID</span><span id="psRef"></span></div>
                        <div class="ps-kv"><span>Sent</span><span id="psSent"></span></div>
                        <div class="ps-kv"><span>Loan balance now</span><span id="psBalance"></span></div>
                        <div class="ps-kv"><span>After approval</span><strong id="psAfter"></strong></div>
                        <div class="alert alert-warning mt-2 mb-0 fs-sm" id="psWarn" hidden></div>
                    </div>
                </div>
                <div class="ps-approve-fields">
                    <div>
                        <label class="form-label" for="psApprovedAmount">Amount on the slip</label>
                        <input type="number" name="approved_amount" id="psApprovedAmount" class="form-control" min="1" step="1" required>
                        <div class="fs-xs text-muted mt-1">Change it if the slip shows a different amount.</div>
                    </div>
                    <div>
                        <label class="form-label" for="psApproveNote">Note (optional)</label>
                        <input type="text" name="note" id="psApproveNote" class="form-control" maxlength="500">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger ps-left" data-ps-to-reject><i class="fas fa-times"></i> Reject payment</button>
                <button type="button" class="btn btn-ghost" data-ps-close>Cancel</button>
                <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Approve payment</button>
            </div>
        </form>
    </div>
</div>

<!-- Reject a waiting payment, with the reason the client is sent. -->
<div class="modal-overlay ps-modal" id="psRejectModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="psRejectTitle">
        <form method="POST" action="<?= h(ps_url()) ?>">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-times-circle"></i></div>
                    <span class="modal-title-text" id="psRejectTitle">Reject payment</span></div>
                <button type="button" class="modal-close" data-ps-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="payment_id" class="ps-pid">
                <input type="hidden" name="decision" value="reject">
                <p id="psRejectText" style="margin-bottom:1rem"></p>
                <label class="form-label" for="psRejectNote">Reason (sent to the client) <span class="text-danger">*</span></label>
                <textarea name="note" id="psRejectNote" class="form-control" rows="4" maxlength="500" required
                          placeholder="e.g. The amount on the slip does not match the amount you entered"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost ps-left" data-ps-to-review><i class="fas fa-arrow-left"></i> Back to review</button>
                <button type="button" class="btn btn-ghost" data-ps-close>Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="fas fa-times"></i> Reject payment</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var $ = function (id) { return document.getElementById(id); };
    var opener = null;

    function close(m) {
        Modal.close(m.id);
        m.setAttribute('aria-hidden', 'true');
    }
    function closeAll() {
        document.querySelectorAll('.ps-modal.open').forEach(close);
        if (opener) opener.focus();
    }
    function show(id, focusId) {
        document.querySelectorAll('.ps-modal.open').forEach(close);
        Modal.open(id);
        $(id).setAttribute('aria-hidden', 'false');
        // After the opening transition: a hidden field cannot take focus.
        setTimeout(function () { $(focusId).focus(); }, 220);
    }

    function fill(d) {
        var slipUrl = 'payment_slip_file.php?id=' + encodeURIComponent(d.id);
        var link = $('psSlipLink');
        link.innerHTML = '';
        if (d.slip) link.href = slipUrl; else link.removeAttribute('href');
        $('psSlipHint').hidden = !d.slip;
        if (d.slip === 'image') {
            var img = document.createElement('img');
            img.src = slipUrl;
            img.alt = 'Payment slip';
            link.appendChild(img);
        } else {
            link.innerHTML = d.slip === 'file'
                ? '<span class="ps-noslip"><i class="fas fa-file-pdf fa-2x"></i>Open PDF slip</span>'
                : '<span class="ps-noslip"><i class="fas fa-exclamation-triangle fa-2x"></i>No slip attached<br>(older app version)</span>';
        }
        $('psClient').textContent = d.client;
        $('psPhone').textContent = d.phone || '-';
        $('psLoan').textContent = '#' + d.loan;
        $('psLoan').href = 'view_loan.php?id=' + encodeURIComponent(d.loan);
        $('psAmount').textContent = d.amountText;
        $('psMethodText').textContent = d.method;
        $('psRef').textContent = d.ref;
        $('psSent').textContent = d.sent;
        $('psBalance').textContent = d.balanceText;
        $('psAfter').textContent = d.afterText;
        $('psWarn').textContent = d.warn || '';
        $('psWarn').hidden = !d.warn;
        document.querySelectorAll('.ps-modal .ps-pid').forEach(function (i) { i.value = d.id; });
        $('psApprovedAmount').value = d.amount;
        $('psApprovedAmount').max = d.balance;
        $('psApproveNote').value = '';
        $('psRejectNote').value = '';
        $('psReviewTitle').textContent = 'Review payment - ' + d.client;
        $('psRejectText').textContent = 'Reject the payment of ' + d.amountText + ' from ' + d.client
            + ' on loan #' + d.loan + '? The loan balance will not change.';
    }

    document.addEventListener('click', function (e) {
        var row = e.target.closest('[data-ps-review], [data-ps-reject]');
        if (row) {
            opener = row;
            fill(row.closest('[data-payment]').dataset);
            if (row.hasAttribute('data-ps-reject')) show('psRejectModal', 'psRejectNote');
            else show('psReviewModal', 'psApprovedAmount');
        } else if (e.target.closest('[data-ps-to-reject]')) {
            show('psRejectModal', 'psRejectNote');
        } else if (e.target.closest('[data-ps-to-review]')) {
            show('psReviewModal', 'psApprovedAmount');
        } else if (e.target.closest('[data-ps-close]') || e.target.classList.contains('ps-modal')) {
            closeAll();
        }
    });
    document.addEventListener('keydown', function (e) {
        // The approve confirmation handles its own Escape.
        if (e.key === 'Escape' && !document.querySelector('.ns-pop-overlay') && document.querySelector('.ps-modal.open')) closeAll();
    });
})();
</script>

<?php require "footer.php"; ?>

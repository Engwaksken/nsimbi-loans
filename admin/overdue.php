<?php
declare(strict_types=1);

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/organisations.php';
organisations_ensure_table($conn);
// Fully paid loans still marked overdue move to Cleared.
require_once dirname(__DIR__) . '/includes/loan_workflow.php';
loan_clear_paid_overdue($conn);
require "services_check.php";
require_once __DIR__ . '/includes/loan_manage_modals.php';

if (!isset($conn)) {
    page_error(500, '', 'Database connection not established.');
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)$value);
}

function badgeStatus($status): string
{
    $status = strtoupper((string)($status ?? 'OVERDUE'));

    $class = match ($status) {
        'CLEARED' => 'badge-success',
        'ACTIVE' => 'badge-primary',
        'APPROVED' => 'badge-success',
        'OUTSTANDING' => 'badge-warning',
        'OVERDUE', 'DEFAULTED' => 'badge-danger',
        'REJECTED', 'DECLINED', 'CANCELLED', 'DENIED' => 'badge-muted',
        default => 'badge-muted',
    };

    return '<span class="badge ' . $class . '">' . h($status) . '</span>';
}

function typeBadge(string $type): string
{
    return match ($type) {
        'customer' => 'badge-primary',
        'member'   => 'badge-purple',
        'startup'  => 'badge-warning',
        'organisation' => 'badge-info',
        default    => 'badge-muted',
    };
}

function daysOverdue($date): string
{
    if (empty($date)) {
        return 'N/A';
    }

    try {
        $due = new DateTime(date('Y-m-d', strtotime((string)$date)));
        $today = new DateTime(date('Y-m-d'));

        if ($due < $today) {
            return $due->diff($today)->days . ' day(s)';
        }

        return '0 day(s)';
    } catch (Throwable $e) {
        return 'N/A';
    }
}

$phead = "Overdue Loans";

$search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
$typeFilter = isset($_GET['type']) ? trim((string)$_GET['type']) : 'all';

$allowedTypes = ['all', 'customer', 'member', 'startup', 'organisation'];

if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = 'all';
}

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 10;
$offset = ($page - 1) * $limit;

/*
|--------------------------------------------------------------------------
| Overdue condition
|--------------------------------------------------------------------------
| Fix:
| - Only loans paid out to the borrower (loan_disbursed_sql): applications,
|   rejected loans and approved loans awaiting disbursement are never overdue.
| - Applies exclusion to table, pagination count, and stats because all queries
|   are built from this same condition.
*/
// Nothing left to pay (under UGX 1: a rounding remainder) is never overdue;
// loans with an unknown / NULL balance still show.
$overdueCondition = "
    (
        " . loan_disbursed_sql('l.status') . "
        AND UPPER(COALESCE(l.status, '')) <> 'CLEARED'
        AND NOT (l.loan_balance IS NOT NULL AND l.loan_balance < 1)
        AND (
            UPPER(COALESCE(l.status, '')) IN ('OVERDUE', 'DEFAULTED')
            OR (
                l.due_date IS NOT NULL
                AND l.due_date != ''
                AND DATE(l.due_date) < CURDATE()
                AND COALESCE(l.loan_balance, 0) >= 1
            )
        )
    )
" . officer_loan_sql('l');

$searchSqlCustomer = '';
$searchSqlMember = '';
$searchSqlStartup = '';

$paramsCustomer = [];
$paramsMember = [];
$paramsStartup = [];

$typesCustomer = '';
$typesMember = '';
$typesStartup = '';

if ($search !== '') {
    $like = "%{$search}%";

    $searchSqlCustomer = "
        AND (
            u.fname LIKE ?
            OR u.lname LIKE ?
            OR CONCAT(u.fname, ' ', u.lname) LIKE ?
            OR COALESCE(c.email, u.email) LIKE ?
            OR c.phone LIKE ?
            OR c.nin LIKE ?
            OR c.business_name LIKE ?
            OR c.location LIKE ?
            OR c.district LIKE ?
            OR l.status LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 15; $i++) {
        $paramsCustomer[] = $like;
        $typesCustomer .= 's';
    }

    $searchSqlMember = "
        AND (
            u.fname LIKE ?
            OR u.lname LIKE ?
            OR CONCAT(u.fname, ' ', u.lname) LIKE ?
            OR COALESCE(m.work_email, u.email) LIKE ?
            OR m.phone LIKE ?
            OR m.nin LIKE ?
            OR m.employer LIKE ?
            OR m.department LIKE ?
            OR m.home_address LIKE ?
            OR l.status LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 15; $i++) {
        $paramsMember[] = $like;
        $typesMember .= 's';
    }

    $searchSqlStartup = "
        AND (
            st.company_name LIKE ?
            OR st.ceo_name LIKE ?
            OR st.email LIKE ?
            OR st.phone LIKE ?
            OR st.company_location LIKE ?
            OR st.status LIKE ?
            OR l.status LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 12; $i++) {
        $paramsStartup[] = $like;
        $typesStartup .= 's';
    }
}

$customerSql = "
    SELECT 
        l.*,
        'customer' AS client_type,
        u.fname,
        u.lname,
        COALESCE(c.email, u.email) AS client_email,
        c.phone AS client_phone,
        c.nin AS client_nin,
        c.business_name AS organization_name,
        c.location AS client_location,
        c.district AS client_district
    FROM loan l
    INNER JOIN customers c ON l.client_id = c.user_id AND " . loan_person_on($conn) . "
    INNER JOIN user u ON c.user_id = u.id
    WHERE {$overdueCondition}
    {$searchSqlCustomer}
";

$memberSql = "
    SELECT 
        l.*,
        'member' AS client_type,
        u.fname,
        u.lname,
        COALESCE(m.work_email, u.email) AS client_email,
        m.phone AS client_phone,
        m.nin AS client_nin,
        m.employer AS organization_name,
        m.department AS client_location,
        m.home_address AS client_district
    FROM loan l
    INNER JOIN members m ON l.client_id = m.user_id AND " . loan_person_on($conn) . "
    INNER JOIN user u ON m.user_id = u.id
    WHERE {$overdueCondition}
    {$searchSqlMember}
";

// Startup loans: see loan_startup_on() for which id they hold.
$startupSql = "
    SELECT 
        l.*,
        'startup' AS client_type,
        st.ceo_name AS fname,
        '' AS lname,
        st.email AS client_email,
        st.phone AS client_phone,
        '' AS client_nin,
        st.company_name AS organization_name,
        st.company_location AS client_location,
        st.status AS startup_status
    FROM loan l
    INNER JOIN startups st ON " . loan_startup_on($conn) . "
    WHERE {$overdueCondition}
    {$searchSqlStartup}
";

// Organisation loans (loan.organisation_id); same columns as startups.
$organisationSql = "
    SELECT 
        l.*,
        'organisation' AS client_type,
        st.ceo_name AS fname,
        '' AS lname,
        st.email AS client_email,
        st.phone AS client_phone,
        '' AS client_nin,
        st.company_name AS organization_name,
        st.company_location AS client_location,
        st.status AS startup_status
    FROM loan l
    INNER JOIN organisations st ON l.organisation_id = st.id
    WHERE {$overdueCondition}
    {$searchSqlStartup}
";

if ($typeFilter === 'customer') {
    $baseSql = $customerSql;
    $bindParams = $paramsCustomer;
    $bindTypes = $typesCustomer;
} elseif ($typeFilter === 'member') {
    $baseSql = $memberSql;
    $bindParams = $paramsMember;
    $bindTypes = $typesMember;
} elseif ($typeFilter === 'startup') {
    $baseSql = $startupSql;
    $bindParams = $paramsStartup;
    $bindTypes = $typesStartup;

} elseif ($typeFilter === 'organisation') {
    $baseSql = $organisationSql;
    $bindParams = $paramsStartup;
    $bindTypes = $typesStartup;
} else {
    $baseSql = "
        ($customerSql)
        UNION ALL
        ($memberSql)
        UNION ALL
        ($startupSql)
        UNION ALL
        ($organisationSql)
    ";

    $bindParams = array_merge($paramsCustomer, $paramsMember, $paramsStartup, $paramsStartup);
    $bindTypes = $typesCustomer . $typesMember . $typesStartup . $typesStartup;
}

// Inside a derived table the type label must not be called client_type:
// l.* already has that column on newer databases and MySQL rejects the
// duplicate. The outer SELECT renames it back (the last column wins).
$derivedSql = str_replace(' AS client_type,', ' AS loan_type_label,', $baseSql);

$countSql = "SELECT COUNT(*) AS total FROM ($derivedSql) x";
$countStmt = $conn->prepare($countSql);

if (!$countStmt) {
    page_error(500, '', 'Count query failed: ' . $conn->error);
}

if (!empty($bindParams)) {
    $countStmt->bind_param($bindTypes, ...$bindParams);
}

$countStmt->execute();
$countResult = $countStmt->get_result();
$totalRows = $countResult ? (int)($countResult->fetch_assoc()['total'] ?? 0) : 0;
$countStmt->close();

$totalPages = max(1, (int)ceil($totalRows / $limit));

$dataSql = "
    SELECT x.*, x.loan_type_label AS client_type
    FROM ($derivedSql) x
    ORDER BY DATE(due_date) ASC, id DESC
    LIMIT ? OFFSET ?
";

$dataParams = array_merge($bindParams, [$limit, $offset]);
$dataTypes = $bindTypes . 'ii';

$stmt = $conn->prepare($dataSql);

if (!$stmt) {
    page_error(500, '', 'Loan query failed: ' . $conn->error);
}

$stmt->bind_param($dataTypes, ...$dataParams);
$stmt->execute();
$result = $stmt->get_result();

$loans = [];

while ($row = $result->fetch_assoc()) {
    $loans[] = $row;
}

$statsSql = "SELECT x.*, x.loan_type_label AS client_type FROM ($derivedSql) x";
$statsStmt = $conn->prepare($statsSql);

if (!$statsStmt) {
    page_error(500, '', 'Stats query failed: ' . $conn->error);
}

if (!empty($bindParams)) {
    $statsStmt->bind_param($bindTypes, ...$bindParams);
}

$statsStmt->execute();
$statsResult = $statsStmt->get_result();

$stats = [
    'total_overdue' => 0,
    'total_amount' => 0,
    'total_interest' => 0,
    'total_balance' => 0,
];

$typeStats = [
    'customer' => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'member'   => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'startup'  => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'organisation' => ['count' => 0, 'amount' => 0, 'balance' => 0],
];

while ($r = $statsResult->fetch_assoc()) {
    $clientType = (string)($r['client_type'] ?? 'unknown');
    $amount = (float)($r['amount'] ?? 0);
    $interest = (float)($r['interest'] ?? 0);
    $balance = (float)($r['loan_balance'] ?? 0);

    $stats['total_overdue']++;
    $stats['total_amount'] += $amount;
    $stats['total_interest'] += $interest;
    $stats['total_balance'] += $balance;

    if (isset($typeStats[$clientType])) {
        $typeStats[$clientType]['count']++;
        $typeStats[$clientType]['amount'] += $amount;
        $typeStats[$clientType]['balance'] += $balance;
    }
}

$statsStmt->close();
?>

<div class="pg-overdue">
<div class="container-fluid py-4">

    <div class="page-header mb-4">
        <div>
            <div class="title"><?= h($phead) ?></div>
            <div class="sub"><?= number_format($totalRows) ?> overdue loan<?= $totalRows === 1 ? '' : 's' ?></div>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card border-danger-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Overdue Loans</div>
                    <div class="stat-value"><?= number_format($stats['total_overdue']) ?></div>
                </div>
                <div class="stat-icon bg-danger">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Principal</div>
                    <div class="stat-value"><?= money($stats['total_amount']) ?></div>
                </div>
                <div class="stat-icon bg-primary">
                    <i class="fas fa-coins"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-warning-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Interest</div>
                    <div class="stat-value"><?= money($stats['total_interest']) ?></div>
                </div>
                <div class="stat-icon bg-warning">
                    <i class="fas fa-percentage"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-dark-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Outstanding Balance</div>
                    <div class="stat-value text-danger"><?= money($stats['total_balance']) ?></div>
                </div>
                <div class="stat-icon bg-dark">
                    <i class="fas fa-wallet"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="stats-grid g3 mb-4">
        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Customer Overdue</div>
                    <div class="stat-value"><?= number_format($typeStats['customer']['count']) ?></div>
                    <div class="stat-small"><?= money($typeStats['customer']['balance']) ?> balance</div>
                </div>
                <div class="stat-icon bg-primary">
                    <i class="fas fa-users"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-purple-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Member / Staff Overdue</div>
                    <div class="stat-value"><?= number_format($typeStats['member']['count']) ?></div>
                    <div class="stat-small"><?= money($typeStats['member']['balance']) ?> balance</div>
                </div>
                <div class="stat-icon bg-purple">
                    <i class="fas fa-user-tie"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-orange-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Startup Overdue</div>
                    <div class="stat-value"><?= number_format($typeStats['startup']['count']) ?></div>
                    <div class="stat-small"><?= money($typeStats['startup']['balance']) ?> balance</div>
                </div>
                <div class="stat-icon bg-orange">
                    <i class="fas fa-rocket"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex align-center justify-between flex-wrap gap-3 mb-3">
        <div class="pills">
            <?php foreach ([
                'all' => 'All',
                'customer' => 'Customers',
                'member' => 'Members / Staff',
                'startup' => 'Startups',
                'organisation' => 'Organisations'
            ] as $k => $label): ?>
                <a href="?type=<?= h($k) ?>&search=<?= urlencode($search) ?>"
                   class="pill <?= $typeFilter === $k ? 'active' : '' ?>">
                    <?= h($label) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h5 class="mb-0"><?= h($phead) ?></h5>
                <small class="text-muted">
                    Showing <?= number_format($totalRows) ?> overdue loan<?= $totalRows === 1 ? '' : 's' ?>
                </small>
            </div>

            <form data-auto-filter method="GET" class="d-flex search-box w-100 w-md-auto">
                <input type="hidden" name="type" value="<?= h($typeFilter) ?>">

                <input type="text"
                       name="search"
                       value="<?= h($search) ?>"
                       class="form-control form-control-sm me-2"
                       placeholder="Search client, phone, company, amount, date...">

                <button type="submit" class="btn btn-sm bg-gradient-primary me-2">
                    <i class="fas fa-search"></i>
                </button>

                <?php if ($search !== ''): ?>
                    <a href="<?= h(basename($_SERVER['PHP_SELF'])) ?>?type=<?= h($typeFilter) ?>"
                       class="btn btn-sm btn-light">
                        <i class="fas fa-times"></i>
                    </a>
                <?php endif; ?>

                <button type="button"
                        class="btn btn-sm bg-gradient-success ms-2"
                        onclick="download_table_as_csv('report','overdue_loans.csv')">
                    <i class="fas fa-file-csv me-1"></i> CSV
                </button>
            </form>
        </div>

        <div class="card-body p-0">
            <?php if (!empty($loans)): ?>
                <div class="table-wide">
                    <table class="table table-nowrap align-items-center mb-0" id="report">
                        <thead>
                        <tr>
                            <th class="ps-4">#</th>
                            <th>Client</th>
                            <th>Type</th>
                            <th>Contact</th>
                            <th>Amount</th>
                            <th>Interest</th>
                            <th>Balance</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Issue Date</th>
                            <th class="text-center">Due Date</th>
                            <th class="text-center">Days Overdue</th>
                            <th class="text-center">Action</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($loans as $index => $loan): ?>
                            <?php
                            $clientType = (string)($loan['client_type'] ?? 'unknown');
                            $clientName = trim(($loan['fname'] ?? '') . ' ' . ($loan['lname'] ?? ''));

                            if (in_array($clientType, ['startup', 'organisation'], true)) {
                                $clientName = $loan['organization_name'] ?: ($loan['fname'] ?? 'Startup');
                            }

                            if ($clientName === '') {
                                $clientName = $loan['organization_name'] ?? 'N/A';
                            }

                            $issueDate = !empty($loan['datetime'])
                                ? date("M d, Y", strtotime((string)$loan['datetime']))
                                : 'N/A';

                            $dueDate = !empty($loan['due_date'])
                                ? date("M d, Y", strtotime((string)$loan['due_date']))
                                : 'N/A';
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <span class="text-sm fw-bold"><?= number_format($offset + $index + 1) ?></span>
                                </td>

                                <td>
                                    <div class="cell-name">
                                        <i class="fas fa-user-circle me-1 text-secondary"></i>
                                        <?= h($clientName) ?>
                                    </div>
                                    <small class="client-sub">
                                        Loan ID: #<?= (int)$loan['id'] ?>
                                        <?php if (!empty($loan['organization_name']) && !in_array($clientType, ['startup', 'organisation'], true)): ?>
                                            . <?= h($loan['organization_name']) ?>
                                        <?php endif; ?>
                                    </small>
                                </td>

                                <td>
                                    <span class="badge <?= typeBadge($clientType) ?>">
                                        <?= h(loan_client_type_label($loan, $clientType)) ?>
                                    </span>
                                </td>

                                <td>
                                    <div><?= h($loan['client_phone'] ?? 'N/A') ?></div>
                                    <small class="text-muted"><?= h($loan['client_email'] ?? '') ?></small>
                                </td>

                                <td><span class="fw-700"><?= money($loan['amount'] ?? 0) ?></span></td>
                                <td><span class="fw-700"><?= money($loan['interest'] ?? 0) ?></span></td>
                                <td><span class="fw-700 text-danger"><?= money($loan['loan_balance'] ?? 0) ?></span></td>

                                <td class="text-center">
                                    <?= badgeStatus($loan['status'] ?? 'OVERDUE') ?>
                                </td>

                                <td class="text-center">
                                    <span class="text-secondary text-xs fw-bold"><?= h($issueDate) ?></span>
                                </td>

                                <td class="text-center">
                                    <span class="text-secondary text-xs fw-bold"><?= h($dueDate) ?></span>
                                </td>

                                <td class="text-center">
                                    <span class="text-danger text-xs fw-bold">
                                        <?= h(daysOverdue($loan['due_date'] ?? '')) ?>
                                    </span>
                                </td>

                                <td class="text-center">
                                    <div class="d-flex justify-content-center gap-1 flex-nowrap">
                                        <a href="view_loan.php?id=<?= urlencode((string)$loan['id']) ?>"
                                           class="btn btn-sm btn-outline-primary">
                                            <i class="fas fa-eye"></i>
                                        </a>

                                        <button type="button"
                                                class="btn btn-sm btn-success js-open-repay"
                                                data-loan-id="<?= (int)$loan['id'] ?>"
                                                data-client="<?= h($clientName) ?>"
                                                data-staff="<?= $clientType === 'member' ? 1 : 0 ?>"
                                                data-balance="<?= h($loan['loan_balance'] ?? 0) ?>">
                                            <i class="fas fa-money-bill-wave"></i>
                                        </button>
                                        <?= loan_manage_buttons($loan, (string)$clientName) ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div class="px-3 py-3">
                        <ul class="pagination justify-content-center flex-wrap mb-0">
                            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link"
                                   href="?page=<?= max(1, $page - 1) ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($typeFilter) ?>">
                                    Previous
                                </a>
                            </li>

                            <?php
                            $start = max(1, $page - 2);
                            $end = min($totalPages, $page + 2);
                            ?>

                            <?php for ($p = $start; $p <= $end; $p++): ?>
                                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                    <a class="page-link"
                                       href="?page=<?= $p ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($typeFilter) ?>">
                                        <?= $p ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link"
                                   href="?page=<?= min($totalPages, $page + 1) ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($typeFilter) ?>">
                                    Next
                                </a>
                            </li>
                        </ul>
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <div class="text-center py-5">
                    <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                    <h6>No overdue loans found</h6>
                    <p class="text-muted mb-0">
                        Loans appear here when status is OVERDUE or due date has passed with a remaining balance.
                        Rejected, declined, cancelled, and denied loans are excluded.
                    </p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal-overlay loan-modal-overlay" id="repayLoanModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="repayLoanTitle">
        <form method="POST" class="ajax-form" action="includes/process-repayment.php">
            <div class="modal-header">
                <div class="modal-title">
                    <div class="modal-ico"><i class="fas fa-money-bill-wave"></i></div>
                    <span class="modal-title-text" id="repayLoanTitle">Repay Overdue Loan</span>
                </div>

                <button type="button" class="modal-close js-close-loan-modal" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <input type="hidden" name="loan_id" id="repay_loan_id">

                <div class="loan-modal-alert">
                    <strong id="repay_client_name">Client</strong><br>
                    Outstanding Balance:
                    <strong id="repay_balance_text">UGX 0</strong>
                </div>

                <div class="mb-3">
                    <label class="form-label">Amount</label>
                    <input type="number"
                           name="amount"
                           id="repay_amount"
                           class="form-control"
                           min="1"
                           step="0.01"
                           required>
                </div>

                <?php require_once dirname(__DIR__) . '/includes/payment_date.php'; ?>
                <?= payment_date_field($conn, true) ?>

                <div class="mb-3">
                    <label class="form-label">Payment Method</label>
                    <select name="payment_method" class="form-select">
                        <option value="Cash">Cash</option>
                        <option value="Mobile Money">Mobile Money</option>
                        <option value="Bank">Bank</option>
                        <option value="Cheque">Cheque</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Reference</label>
                    <input type="text" name="reference" class="form-control">
                </div>

                <div>
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-control" rows="2"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-light js-close-loan-modal">
                    Cancel
                </button>

                <button type="submit" class="btn btn-success">
                    <i class="fas fa-save me-1"></i>
                    Save Repayment
                </button>
            </div>
        </form>
    </div>
</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    function moneyFormat(amount) {
        return 'UGX ' + Math.round(Number(amount || 0)).toLocaleString();
    }

    function openModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;

        if (window.Modal) { Modal.open(id); } else { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModals() {
        document.querySelectorAll('.loan-modal-overlay').forEach(modal => {
            if (window.Modal) { Modal.close(modal.id); } else { modal.classList.remove('open'); }
            modal.setAttribute('aria-hidden', 'true');
        });

        document.body.style.overflow = '';
    }

    document.querySelectorAll('.js-open-repay').forEach(btn => {
        btn.addEventListener('click', function () {
            const loanId = this.dataset.loanId;
            const client = this.dataset.client || 'Client';
            const balance = parseFloat(this.dataset.balance || 0);

            document.getElementById('repay_loan_id').value = loanId;
            document.getElementById('repay_client_name').textContent = client;
            document.getElementById('repay_balance_text').textContent = moneyFormat(balance);

            const amountInput = document.getElementById('repay_amount');
            amountInput.value = '';
            amountInput.max = balance;

            paymentDateFor(this.dataset.staff === '1');
            openModal('repayLoanModal');
        });
    });

    document.querySelectorAll('.js-close-loan-modal').forEach(btn => {
        btn.addEventListener('click', closeModals);
    });

    document.querySelectorAll('.loan-modal-overlay').forEach(modal => {
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModals();
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeModals();
        }
    });
});
</script>

<?php
$stmt->close();
loan_manage_modals();
require "footer.php";
?>
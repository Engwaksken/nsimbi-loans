<?php
declare(strict_types=1);

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/organisations.php';
organisations_ensure_table($conn);
require "services_check.php";
require_once __DIR__ . '/includes/loan_manage_modals.php';
require_once __DIR__ . "/loan_audit.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn)) {
    page_error(500, '', 'Database connection not established.');
}

$phead = "Outstanding Loans";

$currentRole = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)$value);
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

function statusBadge(string $status): string
{
    return match (strtoupper($status)) {
        'CLEARED'     => 'badge-success',
        'ACTIVE'      => 'badge-primary',
        'APPROVED'    => 'badge-success',
        'OUTSTANDING' => 'badge-warning',
        'OVERDUE'     => 'badge-danger',
        'DEFAULTED'   => 'badge-danger',
        default       => 'badge-muted',
    };
}

function topupStatusBadge(string $status): string
{
    return match ($status) {
        'PENDING'        => 'badge-warning',
        'INFO_REQUESTED' => 'badge-info',
        'INFO_PROVIDED'  => 'badge-purple',
        'APPROVED'       => 'badge-teal',
        default          => 'badge-secondary',
    };
}

function topupStatusLabel(string $status): string
{
    return match ($status) {
        'PENDING'        => 'Top-Up Pending Review',
        'INFO_REQUESTED' => 'Top-Up Awaiting Officer',
        'INFO_PROVIDED'  => 'Top-Up Ready for Review',
        'APPROVED'       => 'Top-Up Awaiting Disbursement',
        default          => 'Top-Up ' . ucfirst(strtolower($status)),
    };
}

$search = trim($_GET['search'] ?? '');
$typeFilter = trim($_GET['type'] ?? 'all');

$allowedTypes = ['all', 'customer', 'member', 'startup', 'organisation'];

if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = 'all';
}

$whereStatus = "l.status = 'OUTSTANDING'" . officer_loan_sql('l');

$searchCustomer = '';
$searchMember = '';
$searchStartup = '';

$paramsCustomer = [];
$paramsMember = [];
$paramsStartup = [];

$typesCustomer = '';
$typesMember = '';
$typesStartup = '';

if ($search !== '') {
    $like = "%{$search}%";

    $searchCustomer = "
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
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 14; $i++) {
        $paramsCustomer[] = $like;
        $typesCustomer .= 's';
    }

    $searchMember = "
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
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 14; $i++) {
        $paramsMember[] = $like;
        $typesMember .= 's';
    }

    $searchStartup = "
        AND (
            st.company_name LIKE ?
            OR st.ceo_name LIKE ?
            OR st.email LIKE ?
            OR st.phone LIKE ?
            OR st.company_location LIKE ?
            OR st.status LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.due_date AS CHAR) LIKE ?
        )
    ";

    for ($i = 0; $i < 11; $i++) {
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
    WHERE {$whereStatus}
    {$searchCustomer}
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
    WHERE {$whereStatus}
    {$searchMember}
";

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
        st.status AS client_district
    FROM loan l
    INNER JOIN startups st ON " . loan_startup_on($conn) . "
    WHERE {$whereStatus}
    {$searchStartup}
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
        '' AS client_district
    FROM loan l
    INNER JOIN organisations st ON l.organisation_id = st.id
    WHERE {$whereStatus}
    {$searchStartup}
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

$sql = "
    SELECT x.*, x.loan_type_label AS client_type
    FROM ($derivedSql) x
    ORDER BY id DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    page_error(500, '', 'Loan query failed: ' . $conn->error);
}

if (!empty($bindParams)) {
    $stmt->bind_param($bindTypes, ...$bindParams);
}

$stmt->execute();
$result = $stmt->get_result();

$loans = [];

while ($row = $result->fetch_assoc()) {
    $loans[] = $row;
}


$activeTopupsByLoan = getActiveTopupsByLoan($conn, array_column($loans, 'id'));

$stats = [
    'count' => 0,
    'amount' => 0,
    'interest' => 0,
    'balance' => 0,
];

$typeStats = [
    'customer' => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'member'   => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'startup'  => ['count' => 0, 'amount' => 0, 'balance' => 0],
    'organisation' => ['count' => 0, 'amount' => 0, 'balance' => 0],
];

foreach ($loans as $loan) {
    $clientType = (string)($loan['client_type'] ?? 'unknown');
    $amount = (float)($loan['amount'] ?? 0);
    $interest = (float)($loan['interest'] ?? 0);
    $balance = (float)($loan['loan_balance'] ?? 0);

    $stats['count']++;
    $stats['amount'] += $amount;
    $stats['interest'] += $interest;
    $stats['balance'] += $balance;

    if (isset($typeStats[$clientType])) {
        $typeStats[$clientType]['count']++;
        $typeStats[$clientType]['amount'] += $amount;
        $typeStats[$clientType]['balance'] += $balance;
    }
}
?>
<div class="pg-outstanding">
<div class="container-fluid py-4">

    <!-- PAGE HEADER -->
    <div class="page-header mb-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <div class="title"><?= h($phead) ?></div>
            <div class="sub">
                <?= number_format($stats['count']) ?>
                outstanding loan<?= $stats['count'] === 1 ? '' : 's' ?>
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap align-items-center">
            <span class="role-badge">
                <i class="fas fa-user-shield"></i>
                Top-ups you submit here now go through reviewer approval and accountant disbursement.
            </span>
            <button class="btn btn-sm bg-gradient-success"
                    onclick="download_table_as_csv('report','outstanding_loans.csv')">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
        </div>
    </div>

    <!-- STATS -->
    <div class="stats-grid">

        <div class="stat-card border-warning-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Outstanding Loans</div>
                    <div class="stat-value"><?= number_format($stats['count']) ?></div>
                </div>

                <div class="stat-icon bg-warning">
                    <i class="fas fa-exclamation-circle"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Principal</div>
                    <div class="stat-value"><?= money($stats['amount']) ?></div>
                </div>

                <div class="stat-icon bg-primary">
                    <i class="fas fa-coins"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-dark-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Interest</div>
                    <div class="stat-value"><?= money($stats['interest']) ?></div>
                </div>

                <div class="stat-icon bg-dark">
                    <i class="fas fa-percentage"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-danger-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Outstanding Balance</div>
                    <div class="stat-value text-danger">
                        <?= money($stats['balance']) ?>
                    </div>
                </div>

                <div class="stat-icon bg-danger">
                    <i class="fas fa-wallet"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- TYPE STATS -->
    <div class="stats-grid g3 mb-4">

        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Customer Outstanding</div>
                    <div class="stat-value">
                        <?= number_format($typeStats['customer']['count']) ?>
                    </div>

                    <div class="stat-small">
                        <?= money($typeStats['customer']['balance']) ?> balance
                    </div>
                </div>

                <div class="stat-icon bg-primary">
                    <i class="fas fa-users"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-purple-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Member / Staff Outstanding</div>

                    <div class="stat-value">
                        <?= number_format($typeStats['member']['count']) ?>
                    </div>

                    <div class="stat-small">
                        <?= money($typeStats['member']['balance']) ?> balance
                    </div>
                </div>

                <div class="stat-icon bg-purple">
                    <i class="fas fa-user-tie"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-orange-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Startup Outstanding</div>

                    <div class="stat-value">
                        <?= number_format($typeStats['startup']['count']) ?>
                    </div>

                    <div class="stat-small">
                        <?= money($typeStats['startup']['balance']) ?> balance
                    </div>
                </div>

                <div class="stat-icon bg-orange">
                    <i class="fas fa-rocket"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- FILTERS -->
    <div class="d-flex align-center justify-between flex-wrap gap-3 mb-3">

        <div class="pills">
            <?php foreach ([
                'all'      => 'All',
                'customer' => 'Customers',
                'member'   => 'Members / Staff',
                'startup' => 'Startups',
                'organisation' => 'Organisations'
            ] as $key => $label): ?>

                <a href="?type=<?= h($key) ?>&search=<?= urlencode($search) ?>"
                   class="pill <?= $typeFilter === $key ? 'active' : '' ?>">

                    <?= h($label) ?>
                </a>

            <?php endforeach; ?>
        </div>

    </div>

    <!-- TABLE -->
    <div class="card mb-4">

        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-3">

            <div>
                <h5 class="mb-0"><?= h($phead) ?></h5>

                <small class="text-muted">
                    Showing <?= number_format($stats['count']) ?>
                    outstanding loan<?= $stats['count'] === 1 ? '' : 's' ?>
                </small>
            </div>

            <!-- SEARCH -->
            <form data-auto-filter method="GET" class="d-flex search-box w-100 w-md-auto">

                <input type="hidden"
                       name="type"
                       value="<?= h($typeFilter) ?>">

                <input type="text"
                       name="search"
                       value="<?= h($search) ?>"
                       class="form-control form-control-sm me-2"
                       placeholder="Search client, phone, company, amount, date...">

                <button type="submit"
                        class="btn btn-sm bg-gradient-primary me-2">
                    <i class="fas fa-search"></i>
                </button>

                <?php if ($search !== ''): ?>

                    <a href="<?= h(basename($_SERVER['PHP_SELF'])) ?>?type=<?= h($typeFilter) ?>"
                       class="btn btn-sm btn-light">
                        <i class="fas fa-times"></i>
                    </a>

                <?php endif; ?>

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
                            <th class="text-center">Action</th>
                        </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($loans as $index => $loan): ?>

                            <?php
                            $clientType = (string)($loan['client_type'] ?? 'unknown');

                            $clientName = trim(
                                ($loan['fname'] ?? '') . ' ' .
                                ($loan['lname'] ?? '')
                            );

                            if (in_array($clientType, ['startup', 'organisation'], true)) {
                                $clientName = $loan['organization_name']
                                    ?: ($loan['fname'] ?? 'Startup');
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

                            $loanIdInt = (int)$loan['id'];
                            $activeTopup = $activeTopupsByLoan[$loanIdInt] ?? null;
                            ?>

                            <tr>

                                <td class="ps-4">
                                    <span class="text-sm fw-bold">
                                        <?= number_format($index + 1) ?>
                                    </span>
                                </td>

                                <!-- CLIENT -->
                                <td>
                                    <div class="cell-name">
                                        <i class="fas fa-user-circle me-1 text-secondary"></i>
                                        <?= h($clientName) ?>
                                    </div>

                                    <small class="client-sub">
                                        Loan ID: #<?= (int)$loan['id'] ?>

                                        <?php if (
                                            !empty($loan['organization_name']) &&
                                            !in_array($clientType, ['startup', 'organisation'], true)
                                        ): ?>

                                            . <?= h($loan['organization_name']) ?>

                                        <?php endif; ?>
                                    </small>
                                </td>

                                <!-- TYPE -->
                                <td>
                                    <span class="badge <?= typeBadge($clientType) ?>">
                                        <?= h(loan_client_type_label($loan, $clientType)) ?>
                                    </span>
                                </td>

                                <!-- CONTACT -->
                                <td>
                                    <div>
                                        <?= h($loan['client_phone'] ?? 'N/A') ?>
                                    </div>

                                    <small class="text-muted">
                                        <?= h($loan['client_email'] ?? '') ?>
                                    </small>
                                </td>

                                <!-- MONEY -->
                                <td>
                                    <span class="fw-700">
                                        <?= money($loan['amount'] ?? 0) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="fw-700">
                                        <?= money($loan['interest'] ?? 0) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="fw-700 text-danger">
                                        <?= money($loan['loan_balance'] ?? 0) ?>
                                    </span>
                                </td>

                                <!-- STATUS -->
                                <td class="text-center">
                                    <span class="badge <?= statusBadge((string)($loan['status'] ?? 'OUTSTANDING')) ?>">
                                        <?= h($loan['status'] ?? 'OUTSTANDING') ?>
                                    </span>
                                </td>

                                <!-- DATES -->
                                <td class="text-center">
                                    <span class="text-secondary text-xs fw-bold">
                                        <?= h($issueDate) ?>
                                    </span>
                                </td>

                                <td class="text-center">
                                    <span class="text-secondary text-xs fw-bold">
                                        <?= h($dueDate) ?>
                                    </span>
                                </td>

                                <!-- ACTIONS -->
                                <td class="text-center">

                                    <div class="d-flex justify-content-center gap-1 flex-nowrap">

                                        <!-- VIEW -->
                                        <a href="view_loan.php?id=<?= urlencode((string)$loan['id']) ?>"
                                           class="btn btn-sm btn-outline-primary">

                                            <i class="fas fa-eye"></i>
                                        </a>

                                        <!-- REPAY -->
                                        <button type="button"
                                                class="btn btn-sm btn-success js-open-repay" title="Record payment"
                                                data-loan-id="<?= (int)$loan['id'] ?>"
                                                data-client="<?= h($clientName) ?>"
                                                data-staff="<?= $clientType === 'member' ? 1 : 0 ?>"
                                                data-balance="<?= h($loan['loan_balance'] ?? 0) ?>">

                                            <i class="fas fa-money-bill-wave"></i>
                                        </button>

                                        <!-- TOPUP: only offered when no active request exists -->
                                        <?php if (!$activeTopup): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-warning js-open-topup" title="Top up"
                                                    data-loan-id="<?= (int)$loan['id'] ?>"
                                                    data-client-id="<?= (int)$loan['client_id'] ?>"
                                                    data-client-type="<?= h($clientType) ?>"
                                                    data-client="<?= h($clientName) ?>"
                                                    data-balance="<?= h($loan['loan_balance'] ?? 0) ?>">

                                                <i class="fas fa-plus-circle"></i>
                                            </button>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm btn-light" disabled
                                                    title="A top-up request is already in progress for this loan">
                                                <i class="fas fa-hourglass-half"></i> Top-up in progress
                                            </button>
                                        <?php endif; ?>
                                        <?= loan_manage_buttons($loan, (string)$clientName) ?>

                                    </div>

                                    <?php if ($activeTopup): ?>
                                        <span class="badge <?= topupStatusBadge((string)$activeTopup['status']) ?> topup-status-note">
                                            <?= h(topupStatusLabel((string)$activeTopup['status'])) ?>
                                        </span>
                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>
                    </table>
                </div>

            <?php else: ?>

                <div class="text-center py-5">

                    <i class="fas fa-check-circle fa-3x text-success mb-3"></i>

                    <h6>No outstanding loans found</h6>

                    <p class="text-muted mb-0">
                        Outstanding loans will appear here.
                    </p>

                </div>

            <?php endif; ?>

        </div>
    </div>
</div>

<!-- REPAY MODAL -->
<div class="modal-overlay loan-modal-overlay" id="repayLoanModal" aria-hidden="true">

    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="repayLoanTitle">

        <form method="POST" class="ajax-form"
              action="includes/process-repayment.php">

            <div class="modal-header">
                <div class="modal-title">
                    <div class="modal-ico"><i class="fas fa-money-bill-wave"></i></div>
                    <span class="modal-title-text" id="repayLoanTitle">Repay Loan</span>
                </div>

                <button type="button"
                        class="modal-close js-close-loan-modal" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">

                <input type="hidden"
                       name="loan_id"
                       id="repay_loan_id">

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

                    <select name="payment_method"
                            class="form-select">

                        <option value="Cash">Cash</option>
                        <option value="Mobile Money">Mobile Money</option>
                        <option value="Bank">Bank</option>
                        <option value="Cheque">Cheque</option>
                        <option value="Other">Other</option>

                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Reference</label>

                    <input type="text"
                           name="reference"
                           class="form-control">
                </div>

                <div>
                    <label class="form-label">Notes</label>

                    <textarea name="notes"
                              class="form-control"
                              rows="2"></textarea>
                </div>

            </div>

            <div class="modal-footer">

                <button type="button"
                        class="btn btn-light js-close-loan-modal">
                    Cancel
                </button>

                <button type="submit"
                        class="btn btn-success">

                    <i class="fas fa-save me-1"></i>
                    Save Repayment

                </button>

            </div>

        </form>

    </div>
</div>

<!-- TOPUP MODAL: this now submits a REQUEST for reviewer approval, not an
     instant change to the loan. See includes/process-loan-topup.php -->
<div class="modal-overlay loan-modal-overlay" id="topupLoanModal" aria-hidden="true">

    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="topupLoanTitle">

        <form method="POST"
              action="includes/process-loan-topup.php">

            <div class="modal-header">
                <div class="modal-title">
                    <div class="modal-ico"><i class="fas fa-plus-circle"></i></div>
                    <span class="modal-title-text" id="topupLoanTitle">Request Loan Top-Up</span>
                </div>

                <button type="button"
                        class="modal-close js-close-loan-modal" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">

                <input type="hidden"
                       name="loan_id"
                       id="topup_loan_id">

                <input type="hidden"
                       name="user_id"
                       id="topup_client_id">

                <input type="hidden"
                       name="client_type"
                       id="topup_client_type">

                <div class="loan-modal-alert warning">

                    <strong id="topup_client_name">Client</strong><br>

                    Current Balance:
                    <strong id="topup_balance_text">UGX 0</strong>

                    <div class="mt-2 fs-sm">
                        <i class="fas fa-info-circle me-1"></i>
                        This request will go to a reviewer for approval, then to
                        accounts for disbursement - it will not change the loan
                        immediately.
                    </div>

                </div>

                <div class="mb-3">
                    <label class="form-label">Top Up Amount</label>

                    <input type="number"
                           name="amount"
                           class="form-control"
                           min="1"
                           step="0.01"
                           required>
                </div>

                <div class="mb-3">
                    <label class="form-label">Additional Loan Period</label>

                    <input type="number"
                           name="loan_period"
                           class="form-control"
                           min="1"
                           required>

                    <small class="text-muted">
                        Interest follows the loan's product.
                    </small>
                </div>

                <div>
                    <label class="form-label">Notes</label>

                    <textarea name="notes"
                              class="form-control"
                              rows="2"
                              placeholder="Why is this top-up needed? Helps the reviewer decide faster."></textarea>
                </div>

            </div>

            <div class="modal-footer">

                <button type="button"
                        class="btn btn-light js-close-loan-modal">
                    Cancel
                </button>

                <button type="submit"
                        class="btn btn-warning">

                    <i class="fas fa-paper-plane me-1"></i>
                    Submit for Review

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

    /* REPAY */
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

    /* TOPUP */
    document.querySelectorAll('.js-open-topup').forEach(btn => {

        btn.addEventListener('click', function () {

            const loanId = this.dataset.loanId;
            const clientId = this.dataset.clientId;
            const clientType = this.dataset.clientType;
            const client = this.dataset.client || 'Client';
            const balance = parseFloat(this.dataset.balance || 0);

            document.getElementById('topup_loan_id').value = loanId;
            document.getElementById('topup_client_id').value = clientId;
            document.getElementById('topup_client_type').value = clientType;

            document.getElementById('topup_client_name').textContent = client;
            document.getElementById('topup_balance_text').textContent = moneyFormat(balance);

            openModal('topupLoanModal');
        });
    });

    /* CLOSE BUTTONS */
    document.querySelectorAll('.js-close-loan-modal').forEach(btn => {

        btn.addEventListener('click', closeModals);
    });

    /* CLICK OUTSIDE */
    document.querySelectorAll('.loan-modal-overlay').forEach(modal => {

        modal.addEventListener('click', function (event) {

            if (event.target === modal) {
                closeModals();
            }
        });
    });

    /* ESC KEY */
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
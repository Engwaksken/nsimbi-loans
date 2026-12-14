<?php
declare(strict_types=1);

$phead = 'Loans';
require "nav-head.php";
require "services_check.php";
require_once dirname(__DIR__) . '/includes/organisations.php';
organisations_ensure_table($conn);
require_once dirname(__DIR__) . '/includes/districts.php';

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($v): string
{
    return 'UGX ' . number_format((float)$v);
}

function lbadge($s): string
{
    $s = strtoupper((string)($s ?? ''));

    $m = [
        'CLEARED'     => 'badge-success',
        'OUTSTANDING' => 'badge-warning',
        'OVERDUE'     => 'badge-danger',
        'ACTIVE'      => 'badge-primary',
        'APPROVED'    => 'badge-info',
        'PENDING'     => 'badge-muted',
        'DEFAULTED'   => 'badge-danger',
        'REJECTED'    => 'badge-danger',
    ];

    return '<span class="badge ' . ($m[$s] ?? 'badge-muted') . '">' . e(loan_status_label($s) ?: 'N/A') . '</span>';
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

$filter = $_GET['filter'] ?? 'all';

$allowedFilters = [
    'all',
    'approved',
    'cleared',
    'outstanding',
    'overdue',
    'active',
    'customer',
    'member',
    'startup',
    'organisation'
];

if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

/* ---- Search ---- */
$search = trim((string)($_GET['q'] ?? ''));
$districtFilter = trim((string)($_GET['district'] ?? ''));
$activeTab = ($_GET['tab'] ?? '') === 'districts' ? 'districts' : 'records';
$likeSearch = '%' . $conn->real_escape_string($search) . '%';

/* ---- Pagination ---- */
$perPage = 15;
$page = max(1, (int)($_GET['page'] ?? 1));

$whereParts = ["l.status != 'PENDING'"];

if ($filter === 'approved') {
    $whereParts[] = "l.status = 'APPROVED'";
} elseif ($filter === 'cleared') {
    $whereParts[] = "l.status = 'CLEARED'";
} elseif ($filter === 'outstanding') {
    $whereParts[] = "l.status = 'OUTSTANDING'";
} elseif ($filter === 'overdue') {
    $whereParts[] = "l.status = 'OVERDUE'";
} elseif ($filter === 'active') {
    $whereParts[] = "l.status = 'ACTIVE'";
}

$wsql = implode(" AND ", $whereParts) . officer_loan_sql('l');

$customerSearch = $search !== ''
    ? "AND (u.fname LIKE '$likeSearch' OR u.lname LIKE '$likeSearch' OR c.phone LIKE '$likeSearch' OR COALESCE(c.email, u.email) LIKE '$likeSearch' OR c.business_name LIKE '$likeSearch')"
    : '';

$memberSearch = $search !== ''
    ? "AND (u.fname LIKE '$likeSearch' OR u.lname LIKE '$likeSearch' OR m.phone LIKE '$likeSearch' OR COALESCE(m.work_email, u.email) LIKE '$likeSearch' OR m.employer LIKE '$likeSearch')"
    : '';

$startupSearch = $search !== ''
    ? "AND (st.company_name LIKE '$likeSearch' OR st.ceo_name LIKE '$likeSearch' OR st.phone LIKE '$likeSearch' OR st.email LIKE '$likeSearch')"
    : '';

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
    WHERE $wsql $customerSearch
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
        m.home_address AS client_location,
        '' AS client_district
    FROM loan l
    INNER JOIN members m ON l.client_id = m.user_id AND " . loan_person_on($conn) . "
    INNER JOIN user u ON m.user_id = u.id
    WHERE $wsql $memberSearch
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
        '' AS client_district
    FROM loan l
    INNER JOIN startups st ON " . loan_startup_on($conn) . "
    WHERE $wsql $startupSearch
";

// Organisation loans: recognised by loan.organisation_id (ids overlap user ids).
$organisationSearch = $search !== ''
    ? "AND (org.company_name LIKE '$likeSearch' OR org.ceo_name LIKE '$likeSearch' OR org.phone LIKE '$likeSearch' OR org.email LIKE '$likeSearch' OR org.company_location LIKE '$likeSearch')"
    : '';

$organisationSql = "
    SELECT
        l.*,
        'organisation' AS client_type,
        org.ceo_name AS fname,
        '' AS lname,
        org.email AS client_email,
        org.phone AS client_phone,
        '' AS client_nin,
        org.company_name AS organization_name,
        org.company_location AS client_location,
        '' AS client_district
    FROM loan l
    INNER JOIN organisations org ON l.organisation_id = org.id
    WHERE $wsql $organisationSearch
";

if ($filter === 'customer') {
    $baseSql = $customerSql;
} elseif ($filter === 'member') {
    $baseSql = $memberSql;
} elseif ($filter === 'startup') {
    $baseSql = $startupSql;
} elseif ($filter === 'organisation') {
    $baseSql = $organisationSql;
} else {
    $baseSql = "($customerSql) UNION ALL ($memberSql) UNION ALL ($startupSql) UNION ALL ($organisationSql)";
}

// No derived table: l.* already has client_type on newer databases, and a
// derived table rejects the duplicate name. In a plain SELECT the literal
// type column (listed after l.*) wins when rows are fetched.
$sql = "$baseSql ORDER BY id DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("SQL Prepare Error: " . e($conn->error));
}

$stmt->execute();
$result = $stmt->get_result();

$allLoans = [];

while ($row = $result->fetch_assoc()) {
    $allLoans[] = $row;
}

/* ---- District: from the client's district field or their address ---- */
$paidOutStatuses = ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'CLEARED'];
$districtStats = [];

foreach ($allLoans as $i => $loan) {
    $district = location_district(
        (string)($loan['client_district'] ?? ''),
        (string)($loan['client_location'] ?? '')
    );
    $allLoans[$i]['district_name'] = $district;

    $key = $district !== '' ? $district : 'Not recorded';
    $districtStats[$key] ??= ['loans' => 0, 'paid_out' => 0, 'amount' => 0.0, 'balance' => 0.0];
    $districtStats[$key]['loans']++;

    if (in_array(strtoupper((string)($loan['status'] ?? '')), $paidOutStatuses, true)) {
        $districtStats[$key]['paid_out']++;
        $districtStats[$key]['amount'] += (float)($loan['amount'] ?? 0);
        $districtStats[$key]['balance'] += (float)($loan['loan_balance'] ?? 0);
    }
}

uasort($districtStats, static fn(array $a, array $b): int => $b['paid_out'] <=> $a['paid_out'] ?: $b['loans'] <=> $a['loans']);

if ($districtFilter !== '') {
    $allLoans = array_values(array_filter(
        $allLoans,
        static fn(array $loan): bool => $districtFilter === 'Not recorded'
            ? $loan['district_name'] === ''
            : strcasecmp($loan['district_name'], $districtFilter) === 0
    ));
}

$totalLoans = count($allLoans);

/* ---- Stats computed over the FULL filtered/searched set ---- */
// Only loans paid out to the borrower count as disbursed, interest or balance.
$approvedAmount = 0;
$sumAmount = 0;
$sumInterest = 0;
$sumBalance = 0;

$typeStats = [
    'customer' => ['count' => 0, 'amount' => 0, 'interest' => 0, 'balance' => 0],
    'member'   => ['count' => 0, 'amount' => 0, 'interest' => 0, 'balance' => 0],
    'startup'  => ['count' => 0, 'amount' => 0, 'interest' => 0, 'balance' => 0],
    'organisation' => ['count' => 0, 'amount' => 0, 'interest' => 0, 'balance' => 0],
];

$statusStats = [
    'APPROVED' => 0,
    'CLEARED' => 0,
    'ACTIVE' => 0,
    'OUTSTANDING' => 0,
    'OVERDUE' => 0,
    'DEFAULTED' => 0,
];

foreach ($allLoans as $loan) {
    $amount = (float)($loan['amount'] ?? 0);
    $interest = (float)($loan['interest'] ?? 0);
    $balance = (float)($loan['loan_balance'] ?? 0);
    $typeKey = (string)($loan['client_type'] ?? 'unknown');
    $statusKey = strtoupper((string)($loan['status'] ?? ''));

    $disbursed = loan_is_disbursed($statusKey);

    if ($disbursed) {
        $sumAmount += $amount;
        $sumInterest += $interest;
        $sumBalance += $balance;
    } elseif ($statusKey === 'APPROVED') {
        $approvedAmount += $amount;
    }

    if (isset($typeStats[$typeKey])) {
        $typeStats[$typeKey]['count']++;
        // The approved list shows approved amounts; everywhere else, money paid out.
        if ($disbursed || $filter === 'approved') {
            $typeStats[$typeKey]['amount'] += $amount;
        }
        if ($disbursed) {
            $typeStats[$typeKey]['interest'] += $interest;
            $typeStats[$typeKey]['balance'] += $balance;
        }
    }

    if (isset($statusStats[$statusKey])) {
        $statusStats[$statusKey]++;
    }
}

/* ---- Paginate the already-filtered/searched set for display ---- */
$totalPages = max(1, (int)ceil($totalLoans / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$loans = array_slice($allLoans, $offset, $perPage);

function pageUrl(int $p, string $filter, string $search): string
{
    global $districtFilter;

    $params = ['filter' => $filter, 'page' => $p];

    if ($search !== '') {
        $params['q'] = $search;
    }

    if ($districtFilter !== '') {
        $params['district'] = $districtFilter;
    }

    return '?' . http_build_query($params);
}
?>

<style>
.loan-tabs {
    display: flex;
    gap: .25rem;
    border-bottom: 1px solid var(--border, #e5e7eb);
    margin-bottom: 1rem;
    overflow-x: auto;
}

.loan-tab {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .6rem .95rem;
    border: 0;
    border-bottom: 2px solid transparent;
    margin-bottom: -1px;
    background: none;
    color: var(--text-secondary, #64748b);
    font-weight: 600;
    font-size: .86rem;
    white-space: nowrap;
    cursor: pointer;
}

.loan-tab:hover {
    color: var(--primary, #123299);
}

.loan-tab.active {
    color: var(--primary, #123299);
    border-bottom-color: var(--primary, #123299);
}

.loan-tab-count {
    font-size: .7rem;
    padding: .05rem .45rem;
    border-radius: 999px;
    background: var(--primary-xlight, #eef2ff);
    color: var(--primary, #123299);
}

.loan-tab-panel[hidden] {
    display: none !important;
}

.loan-table-card {
    overflow: hidden;
}

.loan-table-scroll {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    overflow-y: hidden;
    -webkit-overflow-scrolling: touch;
}

.loan-table-scroll table {
    min-width: 1320px;
    width: 100%;
    margin-bottom: 0;
}

.loan-table-scroll th,
.loan-table-scroll td {
    white-space: nowrap;
    vertical-align: middle;
}

.loan-table-scroll .client-col {
    min-width: 240px;
    white-space: normal;
}

.loan-table-scroll .contact-col {
    min-width: 180px;
    white-space: normal;
}

.loan-table-scroll .action-col {
    min-width: 170px;
}

.loan-table-scroll::-webkit-scrollbar {
    height: 9px;
}

.loan-table-scroll::-webkit-scrollbar-track {
    background: #f1f5f9;
    border-radius: 999px;
}

.loan-table-scroll::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 999px;
}

.loan-table-scroll::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}

.badge-purple {
    background: #f3e8ff;
    color: #7e22ce;
}

.cell-user {
    display: flex;
    align-items: center;
    gap: .65rem;
}

.cell-user > div:last-child {
    min-width: 0;
}

.cell-name {
    display: block;
    font-weight: 800;
    color: #111827;
}

.cell-sub {
    display: block;
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    color: #64748b;
    font-size: .78rem;
}

.loan-table-toolbar {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    align-items: center;
}

.loan-search-form {
    display: flex;
    gap: .6rem;
    align-items: center;
    flex-wrap: wrap;
}

.loan-search-form input[type="text"] {
    min-width: 240px;
    border-radius: 10px;
    border: 1px solid #dbe2ea;
    padding: .55rem .85rem;
    font-size: .85rem;
}

.loan-pagination {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .35rem;
    padding: 1rem;
    flex-wrap: wrap;
}

.loan-pagination a,
.loan-pagination span {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 36px;
    height: 36px;
    padding: 0 .6rem;
    border-radius: 8px;
    font-size: .82rem;
    font-weight: 700;
    text-decoration: none;
    color: #334155;
    border: 1px solid #e2e8f0;
    background: #fff;
}

.loan-pagination a:hover {
    background: #f8fafc;
}

.loan-pagination .active {
    background: #2563eb;
    color: #fff;
    border-color: #2563eb;
}

.loan-pagination .disabled {
    opacity: .4;
    pointer-events: none;
}

@media (max-width: 768px) {
    .loan-table-scroll table {
        min-width: 1180px;
    }
}
</style>

<div class="page-header">
    <div>
        <div class="title"><?= $filter === 'approved' ? 'Approved - Pending Disbursement' : 'All Loans' ?></div>
        <div class="sub"><?= number_format($totalLoans) ?> record(s)<?= $filter === 'approved' ? '. An accountant records each payout; the loan then becomes Outstanding.' : '' ?></div>
    </div>

    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-primary" onclick="addLoanModal()">
            <i class="fas fa-plus"></i> New Loan
        </button>

        <button class="btn btn-ghost btn-sm" onclick="download_table_as_csv('tbl-loans','all_loans.csv')">
            <i class="fas fa-file-csv"></i> CSV
        </button>
    </div>
</div>

<div class="stats-grid stats-compact mb-3" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr))">
    <a href="loans.php?filter=approved" class="stat-card c-teal">
        <div class="stat-head">
            <div class="stat-ico c-teal"><i class="fas fa-hourglass-end"></i></div>
            <span class="stat-badge flat"><?= number_format($statusStats['APPROVED']) ?> loans</span>
        </div>
        <div class="stat-value"><?= money($approvedAmount) ?></div>
        <div class="stat-label">Approved - Pending Disbursement</div>
    </a>

    <div class="stat-card c-blue">
        <div class="stat-head">
            <div class="stat-ico c-blue"><i class="fas fa-file-invoice-dollar"></i></div>
            <span class="stat-badge flat"><?= number_format($totalLoans) ?> loans</span>
        </div>
        <div class="stat-value"><?= money($sumAmount) ?></div>
        <div class="stat-label">Total Disbursed</div>
    </div>

    <div class="stat-card c-orange">
        <div class="stat-head">
            <div class="stat-ico c-orange"><i class="fas fa-percentage"></i></div>
        </div>
        <div class="stat-value"><?= money($sumInterest) ?></div>
        <div class="stat-label">Total Interest</div>
    </div>

    <div class="stat-card c-red">
        <div class="stat-head">
            <div class="stat-ico c-red"><i class="fas fa-balance-scale"></i></div>
        </div>
        <div class="stat-value"><?= money($sumBalance) ?></div>
        <div class="stat-label">Total Balance</div>
    </div>

    <div class="stat-card c-green">
        <div class="stat-head">
            <div class="stat-ico c-green"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="stat-value"><?= number_format($statusStats['CLEARED']) ?></div>
        <div class="stat-label">Cleared Loans</div>
    </div>
</div>

<div class="stats-grid g3 stats-compact mb-4">
    <div class="stat-card c-blue">
        <div class="stat-head">
            <div class="stat-ico c-blue"><i class="fas fa-users"></i></div>
            <span class="stat-badge flat"><?= number_format($typeStats['customer']['count']) ?> loans</span>
        </div>
        <div class="stat-value"><?= money($typeStats['customer']['amount']) ?></div>
        <div class="stat-label">Customer Loans</div>
        <div class="stat-foot">Balance: <?= money($typeStats['customer']['balance']) ?></div>
    </div>

    <div class="stat-card c-purple">
        <div class="stat-head">
            <div class="stat-ico c-purple"><i class="fas fa-user-tie"></i></div>
            <span class="stat-badge flat"><?= number_format($typeStats['member']['count']) ?> loans</span>
        </div>
        <div class="stat-value"><?= money($typeStats['member']['amount']) ?></div>
        <div class="stat-label">Member / Staff Loans</div>
        <div class="stat-foot">Balance: <?= money($typeStats['member']['balance']) ?></div>
    </div>

    <div class="stat-card c-orange">
        <div class="stat-head">
            <div class="stat-ico c-orange"><i class="fas fa-rocket"></i></div>
            <span class="stat-badge flat"><?= number_format($typeStats['startup']['count']) ?> loans</span>
        </div>
        <div class="stat-value"><?= money($typeStats['startup']['amount']) ?></div>
        <div class="stat-label">Startup Loans</div>
        <div class="stat-foot">Balance: <?= money($typeStats['startup']['balance']) ?></div>
    </div>
</div>

<div class="loan-tabs" role="tablist" aria-label="Loan views">
    <button type="button" class="loan-tab <?= $activeTab === 'records' ? 'active' : '' ?>" role="tab" id="tabbtn-records"
            aria-controls="tab-records" aria-selected="<?= $activeTab === 'records' ? 'true' : 'false' ?>" data-loan-tab="records">
        <i class="fas fa-list"></i> Loan Records <span class="loan-tab-count"><?= number_format($totalLoans) ?></span>
    </button>
    <button type="button" class="loan-tab <?= $activeTab === 'districts' ? 'active' : '' ?>" role="tab" id="tabbtn-districts"
            aria-controls="tab-districts" aria-selected="<?= $activeTab === 'districts' ? 'true' : 'false' ?>" data-loan-tab="districts">
        <i class="fas fa-map-marker-alt"></i> Paid-out loans by district <span class="loan-tab-count"><?= number_format(count($districtStats)) ?></span>
    </button>
</div>

<div class="loan-tab-panel" id="tab-records" role="tabpanel" aria-labelledby="tabbtn-records" <?= $activeTab === 'records' ? '' : 'hidden' ?>>
<div class="d-flex align-center justify-between flex-wrap gap-3 mb-4">
    <div class="pills">
        <?php foreach ([
            'all'         => 'All Loans',
            'customer'    => 'Customers',
            'member'      => 'Members / Staff',
            'startup'     => 'Startups',
            'organisation' => 'Organisations',
          
            'approved'    => 'Approved - Pending Disbursement',
            'cleared'     => 'Cleared',
            'outstanding' => 'Outstanding',
            'overdue'     => 'Overdue'
        ] as $k => $lbl): ?>
            <a href="?<?= e(http_build_query(array_filter(['filter' => $k, 'q' => $search, 'district' => $districtFilter], 'strlen'))) ?>" class="pill <?= $filter === $k ? 'active' : '' ?>">
                <?= e($lbl) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <form data-auto-filter method="GET" class="loan-search-form">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <select name="district" class="form-select form-select-sm" style="max-width:200px" aria-label="District">
            <option value="">All districts</option>
            <?php foreach (array_keys($districtStats) as $name): ?>
                <option value="<?= e((string)$name) ?>" <?= strcasecmp((string)$name, $districtFilter) === 0 ? 'selected' : '' ?>>
                    <?= e((string)$name) ?> (<?= number_format($districtStats[$name]['loans']) ?>)
                </option>
            <?php endforeach; ?>
        </select>
        <input
            type="text"
            name="q"
            value="<?= e($search) ?>"
            placeholder="Search name, phone, email, company..."
        >
        <button type="submit" class="btn btn-primary btn-sm">
            <i class="fas fa-search"></i> Search
        </button>
        <?php if ($search !== '' || $districtFilter !== ''): ?>
            <a href="?filter=<?= e($filter) ?>" class="btn btn-ghost btn-sm">
                <i class="fas fa-times"></i> Clear
            </a>
        <?php endif; ?>
    </form>
</div>

<div class="card loan-table-card">
    <div class="card-header">
        <div class="loan-table-toolbar">
            <div>
                <div class="card-title">
                    <span class="card-dot"></span>Loan Records
                </div>
                <div class="card-sub">
                    Scroll sideways to view all columns.
                    <?php if ($search !== ''): ?>
                        Showing results for "<strong><?= e($search) ?></strong>".
                    <?php endif; ?>
                    <?php if ($districtFilter !== ''): ?>
                        District: <strong><?= e($districtFilter) ?></strong>.
                    <?php endif; ?>
                </div>
            </div>

            <span class="badge badge-muted">
                <?= number_format($totalLoans) ?> records
                <?php if ($totalLoans > 0): ?>
                    - page <?= $page ?> of <?= $totalPages ?>
                <?php endif; ?>
            </span>
        </div>
    </div>

    <div class="card-body no-pad">
        <div class="loan-table-scroll">
            <table class="table data-table" id="tbl-loans">
                <thead>
                <tr>
                    <th>#</th>
                    <th class="client-col">Client</th>
                    <th>Type</th>
                    <th class="contact-col">Contact</th>
                    <th>District</th>
                    <th>Amount</th>
                    <th>Interest</th>
                    <th>Balance</th>
                    <th>Due Date</th>
                    <th>Status</th>
                    <th>Issued</th>
                    <th class="action-col">Actions</th>
                </tr>
                </thead>

                <tbody>
                <?php foreach ($loans as $loan): ?>
                    <?php
                    $dueDate = !empty($loan['due_date']) ? strtotime((string)$loan['due_date']) : false;
                    $issuedDate = !empty($loan['datetime']) ? strtotime((string)$loan['datetime']) : false;

                    $loanStatus = strtoupper((string)($loan['status'] ?? ''));
                    $overdue = $loanStatus !== 'CLEARED' && loan_is_disbursed($loanStatus) && $dueDate && $dueDate < time();

                    $fname = $loan['fname'] ?? '';
                    $lname = $loan['lname'] ?? '';

                    $clientName = trim($fname . ' ' . $lname);

                    if ($clientName === '') {
                        $clientName = $loan['organization_name'] ?? 'Unknown Client';
                    }

                    if (in_array($loan['client_type'] ?? '', ['startup', 'organisation'], true)) {
                        $clientName = $loan['organization_name'] ?: $clientName;
                    }

                    $initials = strtoupper(substr((string)$clientName, 0, 1));
                    $clientType = (string)($loan['client_type'] ?? 'unknown');
                    ?>
                    <tr>
                        <td class="td-dark"><?= (int)$loan['id'] ?></td>

                        <td class="client-col">
                            <div class="cell-user">
                                <div class="cell-av"><?= e($initials ?: 'U') ?></div>
                                <div>
                                    <span class="cell-name"><?= e($clientName) ?></span>
                                    <span class="cell-sub"><?= e($loan['organization_name'] ?? '') ?></span>
                                </div>
                            </div>
                        </td>

                        <td>
                            <span class="badge <?= typeBadge($clientType) ?>">
                                <?= e(ucfirst($clientType)) ?>
                            </span>
                        </td>

                        <td class="contact-col">
                            <div class="td-dark"><?= e($loan['client_phone'] ?? 'N/A') ?></div>
                            <span class="cell-sub"><?= e($loan['client_email'] ?? '') ?></span>
                        </td>

                        <td>
                            <div class="td-dark"><?= e($loan['district_name'] !== '' ? $loan['district_name'] : '-') ?></div>
                            <span class="cell-sub"><?= e($loan['client_location'] ?? '') ?></span>
                        </td>

                        <td class="td-dark"><?= money($loan['amount'] ?? 0) ?></td>

                        <td><?= money($loan['interest'] ?? 0) ?></td>

                        <td class="<?= ((float)($loan['loan_balance'] ?? 0) > 0) ? 'text-warning' : 'text-success' ?> fw-600">
                            <?= money($loan['loan_balance'] ?? 0) ?>
                        </td>

                        <td>
                            <?php if ($dueDate): ?>
                                <span class="<?= $overdue ? 'text-danger fw-600' : 'text-muted' ?> fs-sm">
                                    <?= date('M j, Y', $dueDate) ?>
                                </span>

                                <?php if ($overdue): ?>
                                    <span class="badge badge-danger" style="margin-left:3px;font-size:.6rem">Overdue</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">N/A</span>
                            <?php endif; ?>
                        </td>

                        <td><?= lbadge($loanStatus) ?></td>

                        <td class="text-muted fs-sm">
                            <?= $issuedDate ? date('M j, Y', $issuedDate) : 'N/A' ?>
                        </td>

                        <td class="action-col">
                            <div class="d-flex gap-1 flex-nowrap">
                                <a href="view_loan.php?id=<?= (int)$loan['id'] ?>" class="btn btn-ghost btn-icon-sm" title="View">
                                    <i class="fas fa-eye"></i>
                                </a>

                                <?php if ($loanStatus === 'APPROVED' && role_can_disburse($conn, (int)($_SESSION['role'] ?? 0), (int)($_SESSION['user_id'] ?? 0))): ?>
                                    <a href="disbursement.php#loan-<?= (int)$loan['id'] ?>" class="btn btn-primary btn-sm" title="Record the payout">
                                        <i class="fas fa-hand-holding-usd"></i> Disburse
                                    </a>
                                <?php endif; ?>

                                <?php if (in_array($loanStatus, ['OUTSTANDING', 'OVERDUE', 'ACTIVE'], true)): ?>
                                    <button class="btn btn-success btn-icon-sm" onclick="addPaymentModal(<?= (int)$loan['id'] ?>)" title="Payment">
                                        <i class="fas fa-money-bill"></i>
                                    </button>
                                <?php endif; ?>

                              

                                <?php if (loan_is_disbursed($loanStatus)): ?>
                                <a href="repayment_schedule.php?id=<?= (int)$loan['id'] ?>" class="btn btn-ghost btn-icon-sm" title="Schedule">
                                    <i class="fas fa-calendar-alt"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if (empty($loans)): ?>
                    <tr>
                        <td colspan="12">
                            <div class="empty-state">
                                <i class="fas fa-search"></i>
                                <h3>No loans found</h3>
                                <p><?= $search !== '' ? 'Try a different search term.' : 'Try a different filter.' ?></p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="loan-pagination">
                <a
                    href="<?= e(pageUrl(max(1, $page - 1), $filter, $search)) ?>"
                    class="<?= $page <= 1 ? 'disabled' : '' ?>"
                >
                    <i class="fas fa-chevron-left"></i>
                </a>

                <?php
                $start = max(1, $page - 2);
                $end = min($totalPages, $page + 2);

                if ($start > 1) {
                    echo '<a href="' . e(pageUrl(1, $filter, $search)) . '">1</a>';
                    if ($start > 2) {
                        echo '<span>...</span>';
                    }
                }

                for ($p = $start; $p <= $end; $p++):
                    if ($p === $page): ?>
                        <span class="active"><?= $p ?></span>
                    <?php else: ?>
                        <a href="<?= e(pageUrl($p, $filter, $search)) ?>"><?= $p ?></a>
                    <?php endif;
                endfor;

                if ($end < $totalPages) {
                    if ($end < $totalPages - 1) {
                        echo '<span>...</span>';
                    }
                    echo '<a href="' . e(pageUrl($totalPages, $filter, $search)) . '">' . $totalPages . '</a>';
                }
                ?>

                <a
                    href="<?= e(pageUrl(min($totalPages, $page + 1), $filter, $search)) ?>"
                    class="<?= $page >= $totalPages ? 'disabled' : '' ?>"
                >
                    <i class="fas fa-chevron-right"></i>
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>
</div>

<div class="loan-tab-panel" id="tab-districts" role="tabpanel" aria-labelledby="tabbtn-districts" <?= $activeTab === 'districts' ? '' : 'hidden' ?>>
    <div class="card">
        <div class="card-header">
            <div class="card-title"><span class="card-dot"></span>Paid-out loans by district</div>
            <div class="card-sub">
                Loans paid out (outstanding, overdue, active or cleared)<?= $filter !== 'all' || $search !== '' ? ' for the current filter' : '' ?>.
                Click a district to see its loans.
            </div>
        </div>
        <div class="card-body no-pad">
            <?php if ($districtStats): ?>
                <div class="loan-table-scroll">
                    <table class="table" id="tbl-districts">
                        <thead>
                        <tr><th>District</th><th>Loans paid out</th><th>Amount paid out</th><th>Balance</th><th>All loans</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($districtStats as $name => $row): ?>
                            <tr class="<?= strcasecmp((string)$name, $districtFilter) === 0 ? 'table-active' : '' ?>">
                                <td><a href="?<?= e(http_build_query(array_filter(['filter' => $filter, 'q' => $search, 'district' => (string)$name], 'strlen'))) ?>" class="fw-600"><?= e((string)$name) ?></a></td>
                                <td class="td-dark"><?= number_format($row['paid_out']) ?></td>
                                <td><?= money($row['amount']) ?></td>
                                <td><?= money($row['balance']) ?></td>
                                <td class="text-muted"><?= number_format($row['loans']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-map-marker-alt"></i>
                    <h3>No loans found</h3>
                    <p>Try a different filter.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    var tabs = document.querySelectorAll('[data-loan-tab]');
    function show(name, updateUrl) {
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-loan-tab') === name;
            tab.classList.toggle('active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            document.getElementById('tab-' + tab.getAttribute('data-loan-tab')).hidden = !on;
        });
        if (updateUrl && window.history && history.replaceState) {
            var url = new URL(window.location.href);
            if (name === 'districts') { url.searchParams.set('tab', 'districts'); } else { url.searchParams.delete('tab'); }
            history.replaceState(null, '', url.toString());
        }
    }
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () { show(tab.getAttribute('data-loan-tab'), true); });
        tab.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            var list = Array.prototype.slice.call(tabs);
            var next = list[(list.indexOf(tab) + (e.key === 'ArrowRight' ? 1 : list.length - 1)) % list.length];
            next.focus();
            show(next.getAttribute('data-loan-tab'), true);
        });
    });
})();
</script>

<?php require "footer.php"; ?>
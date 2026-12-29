<?php
declare(strict_types=1);

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/organisations.php';
organisations_ensure_table($conn);
require "services_check.php";
require_once __DIR__ . "/loan_audit.php";
require_once __DIR__ . "/../includes/loan_assessment.php";
require_once __DIR__ . "/../includes/loan_offers.php";
loan_offers_ensure_schema($conn);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !$conn instanceof mysqli) {
    page_error(500, '', 'Database connection not established.');
}

$current_user_role = $_SESSION['role'] ?? 0;
$phead = "Rejected Loans";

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

$search = trim($_GET['search'] ?? '');
$typeFilter = trim($_GET['type'] ?? 'all');

$allowedTypes = ['all', 'customer', 'member', 'startup', 'organisation'];

if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = 'all';
}

$whereStatus = "l.status = 'REJECTED'" . officer_loan_sql('l');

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
            OR c.business_name LIKE ?
            OR c.location LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.loan_period AS CHAR) LIKE ?
            OR COALESCE(l.rejection_reason, '') LIKE ?
        )
    ";

    for ($i = 0; $i < 11; $i++) {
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
            OR m.employer LIKE ?
            OR m.department LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.loan_period AS CHAR) LIKE ?
            OR COALESCE(l.rejection_reason, '') LIKE ?
        )
    ";

    for ($i = 0; $i < 11; $i++) {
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
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.loan_period AS CHAR) LIKE ?
            OR COALESCE(l.rejection_reason, '') LIKE ?
        )
    ";

    for ($i = 0; $i < 9; $i++) {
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
        c.business_name AS organization_name,
        c.location AS client_location,
        c.business_type AS assess_business_type,
        c.amount_last AS assess_amount_last,
        c.amount_this AS assess_amount_this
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
        m.employer AS organization_name,
        m.department AS client_location,
        NULL AS assess_business_type,
        NULL AS assess_amount_last,
        NULL AS assess_amount_this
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
        st.company_name AS organization_name,
        st.company_location AS client_location,
        NULL AS assess_business_type,
        NULL AS assess_amount_last,
        NULL AS assess_amount_this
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
        st.company_name AS organization_name,
        st.company_location AS client_location,
        NULL AS assess_business_type,
        NULL AS assess_amount_last,
        NULL AS assess_amount_this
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

    $bindParams = array_merge(
        $paramsCustomer,
        $paramsMember,
        $paramsStartup, $paramsStartup
    );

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
    page_error(500, '', 'Query failed: ' . $conn->error);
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

// Pull the audit trail for every rejected loan on this page in one query,
// so we can show the reviewer's optional comments alongside the mandatory
// rejection reason already stored on the loan row itself.
$auditTrailByLoan = getLoanAuditTrailBulk($conn, array_column($loans, 'id'));

function latestRejectionComment(array $trail): ?string
{
    foreach ($trail as $entry) {
        if (($entry['action'] ?? '') === 'rejected' && !empty($entry['comments'])) {
            return (string)$entry['comments'];
        }
    }

    return null;
}

function rejectedByName(array $trail): ?string
{
    foreach ($trail as $entry) {
        if (($entry['action'] ?? '') === 'rejected') {
            $name = trim(($entry['fname'] ?? '') . ' ' . ($entry['lname'] ?? ''));
            return $name !== '' ? $name : null;
        }
    }

    return null;
}

$stats = [
    'count' => 0,
    'amount' => 0,
    'interest' => 0,
];

$typeStats = [
    'customer' => ['count' => 0],
    'member'   => ['count' => 0],
    'startup'  => ['count' => 0],
    'organisation' => ['count' => 0],
];

foreach ($loans as $loan) {

    $stats['count']++;
    $stats['amount'] += (float)($loan['amount'] ?? 0);
    $stats['interest'] += (float)($loan['interest'] ?? 0);

    $type = (string)($loan['client_type'] ?? '');

    if (isset($typeStats[$type])) {
        $typeStats[$type]['count']++;
    }
}
?>

<div class="container-fluid py-4 pg-rejected-loans">

    <div class="page-header mb-4">
        <div>
            <div class="title"><?= h($phead) ?></div>
            <div class="sub">
                <?= number_format($stats['count']) ?> rejected loan<?= $stats['count'] === 1 ? '' : 's' ?>
            </div>
        </div>

        <button class="btn btn-sm bg-gradient-success"
                onclick="download_table_as_csv('rejected_report','rejected_loans.csv')">
            <i class="fas fa-file-csv me-1"></i> Export CSV
        </button>
    </div>

    <div class="stats-grid">

        <div class="stat-card border-danger-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Rejected Loans</div>
                    <div class="stat-value"><?= number_format($stats['count']) ?></div>
                </div>

                <div class="stat-icon bg-danger">
                    <i class="fas fa-times-circle"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Total Requested</div>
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
                    <div class="stat-label">Interest Requested</div>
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
                    <div class="stat-label">Review Status</div>
                    <div class="stat-value">Rejected</div>
                </div>

                <div class="stat-icon bg-danger">
                    <i class="fas fa-ban"></i>
                </div>
            </div>
        </div>

    </div>

    <div class="stats-grid g3 mb-4">

        <div class="stat-card border-primary-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Customer Rejected</div>
                    <div class="stat-value"><?= number_format($typeStats['customer']['count']) ?></div>
                </div>

                <div class="stat-icon bg-primary">
                    <i class="fas fa-users"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-purple-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Member Rejected</div>
                    <div class="stat-value"><?= number_format($typeStats['member']['count']) ?></div>
                </div>

                <div class="stat-icon bg-purple">
                    <i class="fas fa-user-tie"></i>
                </div>
            </div>
        </div>

        <div class="stat-card border-orange-band">
            <div class="stat-flex">
                <div>
                    <div class="stat-label">Startup Rejected</div>
                    <div class="stat-value"><?= number_format($typeStats['startup']['count']) ?></div>
                </div>

                <div class="stat-icon bg-orange">
                    <i class="fas fa-rocket"></i>
                </div>
            </div>
        </div>

    </div>

    <div class="card mb-4">

        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-3">

            <div>
                <h5 class="mb-0"><?= h($phead) ?></h5>
                <small class="text-muted">
                    Showing rejected loan applications
                </small>
            </div>

            <form data-auto-filter method="GET" class="d-flex w-100" style="max-width:580px">

                <input type="hidden"
                       name="type"
                       value="<?= h($typeFilter) ?>">

                <input type="text"
                       name="search"
                       value="<?= h($search) ?>"
                       class="form-control form-control-sm me-2"
                       placeholder="Search client, company, amount, reason...">

                <button type="submit"
                        class="btn btn-sm bg-gradient-primary me-2">
                    <i class="fas fa-search"></i>
                </button>

                <?php if ($search !== ''): ?>
                    <a href="<?= h(basename($_SERVER['PHP_SELF'])) ?>"
                       class="btn btn-sm btn-light">
                        <i class="fas fa-times"></i>
                    </a>
                <?php endif; ?>

            </form>

        </div>

        <div class="card-body px-0 pt-0 pb-2">

            <div class="d-flex align-center justify-between flex-wrap gap-3 px-3 pt-3">

                <div class="pills">
                    <?php foreach ([
                        'all' => 'All',
                        'customer' => 'Customers',
                        'member' => 'Members',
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

            <?php if (!empty($loans)): ?>

                <div class="table-responsive p-0">

                    <table class="table align-items-center mb-0"
                           id="rejected_report">

                        <thead>
                        <tr>
                            <th class="ps-4">#</th>
                            <th>Client</th>
                            <th>Type</th>
                            <th>Contact</th>
                            <th>Amount</th>
                            <th>Interest</th>
                            <th>Loan Period</th>
                            <th class="text-center">Request Date</th>
                            <th>Rejection Reason</th>
                            <th>Reviewer Comments</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Action</th>
                        </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($loans as $index => $loan): ?>

                            <?php
                            $clientType = (string)($loan['client_type'] ?? '');
                            $loanIdInt = (int)$loan['id'];

                            $clientName = trim(
                                ($loan['fname'] ?? '') . ' ' .
                                ($loan['lname'] ?? '')
                            );

                            if (in_array($clientType, ['startup', 'organisation'], true)) {
                                $clientName = $loan['organization_name']
                                    ?: ($loan['fname'] ?? 'Startup');
                            }

                            if ($clientName === '') {
                                $clientName = 'N/A';
                            }

                            $requestDate = !empty($loan['datetime'])
                                ? date('M d, Y', strtotime((string)$loan['datetime']))
                                : 'N/A';

                            $trail = $auditTrailByLoan[$loanIdInt] ?? [];
                            $reason = trim((string)($loan['rejection_reason'] ?? ''));
                            $comment = latestRejectionComment($trail);
                            $rejectedBy = rejectedByName($trail);
                            ?>

                            <tr>

                                <td class="ps-4">
                                    <?= number_format($index + 1) ?>
                                </td>

                                <td>

                                    <div class="cell-name">
                                        <i class="fas fa-user-circle me-1 text-secondary"></i>
                                        <?= h($clientName) ?>
                                    </div>

                                    <small class="text-muted">
                                        Loan ID: #<?= (int)$loan['id'] ?>

                                        <?php if (!empty($loan['organization_name'])): ?>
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

                                    <div>
                                        <?= h($loan['client_phone'] ?? 'N/A') ?>
                                    </div>

                                    <small class="text-muted">
                                        <?= h($loan['client_email'] ?? '') ?>
                                    </small>

                                </td>

                                <td>
                                    <?= money($loan['amount'] ?? 0) ?>
                                    <?php $aiAmount = ai_recommended_amount($loan); ?>
                                    <?php if ($aiAmount > 0): ?>
                                        <div class="ai-recommend-sm">AI recommended: <?= money($aiAmount) ?></div>
                                    <?php endif; ?>
                                </td>

                                <td><?= money($loan['interest'] ?? 0) ?></td>

                                <td>
                                    <?= h(loan_term_label((int)($loan['loan_period'] ?? 0), (string)($loan['loan_period_unit'] ?? 'month'))) ?>
                                </td>

                                <td class="text-center">
                                    <?= h($requestDate) ?>
                                </td>

                                <!-- REJECTION REASON -->
                                <td>
                                    <?php if ($reason !== ''): ?>
                                        <span class="reason-cell"><?= nl2br(h($reason)) ?></span>
                                    <?php else: ?>
                                        <span class="reason-empty">No reason recorded</span>
                                    <?php endif; ?>

                                    <?php if ($rejectedBy !== null): ?>
                                        <span class="rejected-by">by <?= h($rejectedBy) ?></span>
                                    <?php endif; ?>
                                </td>

                                <!-- REVIEWER COMMENTS -->
                                <td>
                                    <?php if ($comment !== null && $comment !== ''): ?>
                                        <span class="comment-cell"><?= nl2br(h($comment)) ?></span>
                                    <?php else: ?>
                                        <span class="comment-empty">No additional comments</span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center">
                                    <span class="badge bg-danger">
                                        REJECTED
                                    </span>
                                </td>

                                <td class="text-center">

                                    <?php if ($current_user_role == 1): ?>

                                        <button
                                            class="btn btn-sm btn-info"
                                            onclick="openActionModal('<?= (int)$loan['id'] ?>','approve')">
                                            <i class="fas fa-check"></i>
                                        </button>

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

                    <h6>No rejected loans found</h6>

                    <p class="text-muted mb-0">
                        Rejected loans will appear here.
                    </p>

                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

<!-- This re-approves a previously rejected loan. It posts to
     review_loan_action.php (the same reviewer action handler used on
     pending_loans.php), which moves the loan to APPROVED and hands it to
     an accountant for disbursement - the same path as any fresh approval. -->
<div class="modal-overlay"
     id="actionModal"
     aria-hidden="true">

    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="actionModalLabel">

        <form method="POST"
              action="review_loan_action.php">

            <input type="hidden"
                   name="id"
                   id="actionLoanId">

            <input type="hidden"
                   name="action"
                   id="actionType">

            <div class="modal-header">
                <div class="modal-title">
                    <div class="modal-ico"><i class="fas fa-check"></i></div>
                    <span class="modal-title-text" id="actionModalLabel"></span>
                </div>

                <button type="button"
                        class="modal-close"
                        data-action-close
                        aria-label="Close"><i class="fas fa-times"></i></button>
            </div>

            <div class="modal-body text-center"
                 id="actionModalBody"></div>

            <div class="modal-footer">

                <button type="button"
                        class="btn btn-secondary"
                        data-action-close>
                    Cancel
                </button>

                <button type="submit"
                        class="btn"
                        id="actionModalBtn"></button>

            </div>

        </form>

    </div>

</div>

<script>
(function () {
    var m = document.getElementById('actionModal');
    if (!m) return;
    function closeActionModal() {
        if (window.Modal) { Modal.close(m.id); } else { m.classList.remove('open'); }
        m.setAttribute('aria-hidden', 'true');
    }
    m.addEventListener('click', function (e) {
        if (e.target === m || e.target.closest('[data-action-close]')) closeActionModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && m.classList.contains('open')) closeActionModal();
    });
})();

function openActionModal(loanId, action)
{
    document.getElementById('actionLoanId').value = loanId;
    document.getElementById('actionType').value = action;

    const title = document.getElementById('actionModalLabel');
    const body  = document.getElementById('actionModalBody');
    const btn   = document.getElementById('actionModalBtn');

    if (action === 'approve') {

        title.innerText = 'Confirm Approval';

        body.innerHTML =
            'Are you sure you want to approve this previously rejected loan? ' +
            'It will be sent to accounts for disbursement.';

        btn.innerText = 'Approve';
        btn.className = 'btn btn-info';
    }

    const modal = document.getElementById('actionModal');

    if (window.Modal) { Modal.open('actionModal'); } else { modal.classList.add('open'); }
    modal.setAttribute('aria-hidden', 'false');
}

function download_table_as_csv(table_id, filename)
{
    let table = document.getElementById(table_id);

    let rows = Array.from(table.querySelectorAll('tr'));

    let csv = rows.map(row => {

        let cols = Array.from(row.querySelectorAll('th,td'));

        return cols.map(col =>
            `"${col.innerText.replace(/"/g,'""')}"`
        ).join(',');

    }).join('\n');

    let a = document.createElement('a');

    a.href =
        'data:text/csv;charset=utf-8,' +
        encodeURIComponent(csv);

    a.download = filename || 'export.csv';

    a.click();
}
</script>

<?php
$stmt->close();
require "footer.php";
?>
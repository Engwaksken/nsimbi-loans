<?php
declare(strict_types=1);

$phead = 'Pending Loans';
require "nav-head.php";
require "services_check.php";
require_once __DIR__ . "/loan_audit.php";
require_once __DIR__ . "/../includes/loan_workflow.php";
require_once __DIR__ . "/../includes/loan_assessment.php";
require_once __DIR__ . "/../includes/loan_offers.php";
require_once __DIR__ . "/../includes/loan_products.php";
require_once __DIR__ . "/../includes/districts.php";
require_once __DIR__ . "/../includes/profile_photo.php";
require_once __DIR__ . "/../includes/organisations.php";
require_once __DIR__ . "/../includes/loan_info_requests.php";
loan_info_ensure_schema($conn);
organisations_ensure_table($conn);
loan_products_ensure_schema($conn);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !$conn instanceof mysqli) {
    die("Database connection not established.");
}
loan_offers_ensure_schema($conn);


$currentRole   = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;
$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$isReviewer    = ($currentRole === 1);
$isOfficer     = ($currentRole === 2);

$roleLabel = match ($currentRole) {
    1 => 'Reviewer',
    2 => 'Loan Officer',
    default => 'Viewer (read-only)',
};

// Older pending requests may not have an officer yet. Backfill them so every
// loan in this queue is owned by a loan officer.
if ($isReviewer) {
    loan_backfill_pending_assignments($conn);
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)($value ?? 0));
}

/**
 * Plain-language explanation of how the AI recommended amount was worked out,
 * from the loan_assessment() result. Admin screens only.
 */
function aiExplanationHtml(array $a): string
{
    $fmt = static fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
    $toneClass = ['success' => 'ok', 'warning' => 'warn', 'danger' => 'bad'][$a['tone']] ?? 'warn';
    $p = $a['profile'] ?? null;
    $fromProfile = ($a['source'] ?? '') === 'profile' && is_array($p);
    $score = (float)($a['score'] ?? 0);

    ob_start(); ?>
    <div class="ai-verdict ai-<?= $toneClass ?>">
        <div class="ai-verdict-head"><?= h($a['headline']) ?></div>
        <div><?= h($a['detail']) ?></div>
    </div>

    <h6 class="ai-h">1. Monthly income used</h6>
    <?php if ($fromProfile && (float)$p['verified_income'] > 0): ?>
        <p class="ai-p"><strong><?= money($p['income_used']) ?></strong> a month, verified from the client's approved documents (mobile money statement or business records).
            <?php if ((float)$p['declared_income'] > 0): ?>The client declared <?= money($p['declared_income']) ?>, but verified income takes priority.<?php endif; ?></p>
    <?php else: ?>
        <?php
        $last = loan_assessment_parse_turnover((string)$a['amount_last'])[0];
        $this_ = loan_assessment_parse_turnover((string)$a['amount_this'])[0];
        ?>
        <table class="ai-table">
            <tr><td>Turnover last month (declared)</td><td><?= h(loan_assessment_turnover((string)$a['amount_last'])) ?></td><td class="text-end"><?= money($last) ?></td></tr>
            <tr><td>Turnover this month (declared)</td><td><?= h(loan_assessment_turnover((string)$a['amount_this'])) ?></td><td class="text-end"><?= money($this_) ?></td></tr>
            <tr class="ai-total"><td colspan="2">Average monthly income</td><td class="text-end"><?= money(($last + $this_) / 2) ?></td></tr>
        </table>
        <p class="ai-p fs-xs text-muted">Ranges such as "100,000 - 500,000" use their midpoint. No documents have verified this income yet.</p>
    <?php endif; ?>

    <h6 class="ai-h">2. Credit score: <?= h($fmt($score)) ?>/10 <span class="badge badge-<?= h($a['score_tone']) ?>"><?= h($a['score_band']) ?></span></h6>
    <?php if ($fromProfile && !empty($p['components'])): ?>
        <table class="ai-table">
            <thead><tr><th>Factor</th><th class="text-end">Score</th><th class="text-end">Weight</th><th class="text-end">Points</th></tr></thead>
            <tbody>
            <?php foreach ($p['components'] as $c): ?>
                <tr>
                    <td><?= h($c['label']) ?>
                        <?php if ((string)$c['note'] !== ''): ?><div class="fs-xs text-muted"><?= h($c['note']) ?></div><?php endif; ?>
                    </td>
                    <td class="text-end"><?= $c['counted'] ? h($fmt($c['score'])) . '/10' : 'Not counted' ?></td>
                    <td class="text-end"><?= h($fmt($c['weight'] * 100)) ?>%</td>
                    <td class="text-end"><?= h($fmt($c['score'] * $c['weight'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ai-total"><td colspan="3">Credit score</td><td class="text-end"><?= h($fmt($score)) ?></td></tr>
            </tbody>
        </table>
        <p class="ai-p fs-xs text-muted">Factors with no document or repayment record yet count as 0. The ESO recommendation is not collected yet, so its weight is shared among the others.
            <?php if ((int)($p['overdue_days'] ?? 0) > 30): ?>The score is capped because a loan is <?= (int)$p['overdue_days'] ?> days overdue.<?php endif; ?></p>
    <?php else: ?>
        <p class="ai-p">Based on the business type <strong><?= h($a['business_type'] !== '' ? $a['business_type'] : 'not given') ?></strong><?php if (!empty($a['matched_type']) && strcasecmp((string)$a['matched_type'], (string)$a['business_type']) !== 0): ?> (scored as "<?= h($a['matched_type']) ?>")<?php endif; ?>.
            No approved documents or repayment record change it yet.</p>
    <?php endif; ?>

    <h6 class="ai-h">3. Recommended amount</h6>
    <?php
    $income = $fromProfile ? (float)$p['income_used'] : (loan_assessment_parse_turnover((string)$a['amount_last'])[0] + loan_assessment_parse_turnover((string)$a['amount_this'])[0]) / 2;
    $full = round($income + $income * $score / 10);
    ?>
    <div class="ai-formula">
        income + income &times; (score &divide; 10)<br>
        = <?= money($income) ?> + <?= money($income) ?> &times; <?= h($fmt($score / 10)) ?><br>
        = <strong><?= money($full) ?></strong>
    </div>
    <?php if ((string)$a['limit_note'] !== ''): ?>
        <p class="ai-p"><i class="fas fa-scissors"></i> <?= h($a['limit_note']) ?>, giving <strong><?= money($a['limit']) ?></strong>.</p>
    <?php endif; ?>
    <p class="ai-p">The applicant asked for <strong><?= money($a['requested']) ?></strong>.</p>

    <?php if (!empty($a['warnings'])): ?>
        <h6 class="ai-h">Things to check</h6>
        <ul class="ai-warn">
            <?php foreach ($a['warnings'] as $w): ?><li><?= h($w) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <p class="ai-p fs-xs text-muted mb-0">This is worked out fresh each time from the client's business type, turnover, approved documents and repayment record. It is a guide: the reviewer makes the decision.</p>
    <?php
    return (string)ob_get_clean();
}

function typeBadge(string $type): string
{
    return match ($type) {
        'customer' => 'badge-primary',
        'member'   => 'badge-purple',
        'startup'  => 'badge-warning',
        'organisation' => 'badge-info',
        'unknown'  => 'badge-secondary',
        default    => 'badge-muted',
    };
}

function statusBadge(string $status): string
{
    return match ($status) {
        'PENDING'        => 'badge-warning',
        'INFO_REQUESTED' => 'badge-info',
        'INFO_PROVIDED'  => 'badge-purple',
        default          => 'badge-secondary',
    };
}

function statusLabel(string $status): string
{
    return match ($status) {
        'PENDING'        => 'Pending',
        'INFO_REQUESTED' => 'Awaiting Officer',
        'INFO_PROVIDED'  => 'Ready for Review',
        default          => ucfirst(strtolower($status)),
    };
}

$search = trim($_GET['search'] ?? '');
$typeFilter = trim($_GET['type'] ?? 'all');

$allowedTypes = ['all', 'customer', 'member', 'startup', 'organisation', 'unknown'];
if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = 'all';
}

// Pagination
$perPageOptions = [10, 20, 50, 100];
$perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if (!in_array($perPage, $perPageOptions, true)) {
    $perPage = 10;
}

$page = max(1, (int)($_GET['page'] ?? 1));

$reviewableStatuses = ['PENDING', 'INFO_PROVIDED'];
if (empty($_SESSION['loan_review_csrf'])) {
    $_SESSION['loan_review_csrf'] = bin2hex(random_bytes(32));
}
$reviewCsrf = $_SESSION['loan_review_csrf'];

/*
|--------------------------------------------------------------------------
| Resolve the loan owner safely
|--------------------------------------------------------------------------
|
| client_id values can overlap between customers, members and startups.
| Joining all three tables using client_id alone can therefore display the
| wrong client. The preferred fix is a loan.client_type column.
|
| When that column exists, every join is restricted by client_type.
| For older databases without the column, the fallback resolver only accepts
| IDs that appear in exactly one client table. Ambiguous IDs are shown as
| "unknown" rather than exposing another client's information.
|
*/
$hasClientTypeColumn = false;
$columnCheck = $conn->query("SHOW COLUMNS FROM loan LIKE 'client_type'");

if ($columnCheck instanceof mysqli_result) {
    $hasClientTypeColumn = $columnCheck->num_rows > 0;
    $columnCheck->free();
}

$clientResolverJoin = '';

if ($hasClientTypeColumn) {
    $clientTypeExpr = "
        CASE
            WHEN LOWER(TRIM(COALESCE(l.client_type, ''))) = 'customer' THEN 'customer'
            WHEN LOWER(TRIM(COALESCE(l.client_type, ''))) = 'member' THEN 'member'
            WHEN LOWER(TRIM(COALESCE(l.client_type, ''))) = 'startup' THEN 'startup'
            ELSE 'unknown'
        END
    ";
} else {
    $clientResolverJoin = "
        LEFT JOIN (
            SELECT
                client_links.client_id,
                CASE
                    WHEN COUNT(*) = 1 THEN MAX(client_links.client_type)
                    ELSE 'unknown'
                END AS client_type
            FROM (
                SELECT user_id AS client_id, 'customer' AS client_type
                FROM customers
                WHERE user_id IS NOT NULL

                UNION ALL

                SELECT user_id AS client_id, 'member' AS client_type
                FROM members
                WHERE user_id IS NOT NULL

                UNION ALL

                SELECT id AS client_id, 'startup' AS client_type
                FROM startups
                WHERE id IS NOT NULL
            ) AS client_links
            GROUP BY client_links.client_id
        ) AS client_map
            ON client_map.client_id = l.client_id
    ";

    $clientTypeExpr = "COALESCE(client_map.client_type, 'unknown')";
}

$customerJoinType = $hasClientTypeColumn
    ? "LOWER(TRIM(COALESCE(l.client_type, ''))) = 'customer'"
    : "client_map.client_type = 'customer'";

$memberJoinType = $hasClientTypeColumn
    ? "LOWER(TRIM(COALESCE(l.client_type, ''))) = 'member'"
    : "client_map.client_type = 'member'";

$startupJoinType = $hasClientTypeColumn
    ? "LOWER(TRIM(COALESCE(l.client_type, ''))) = 'startup'"
    : "client_map.client_type = 'startup'";

// Organisation loans are recognised by loan.organisation_id (organisation
// ids overlap user ids), and never matched to a customer, member or startup.
$clientTypeExpr = "CASE WHEN l.organisation_id IS NOT NULL THEN 'organisation' ELSE ({$clientTypeExpr}) END";
$customerJoinType .= ' AND l.organisation_id IS NULL';
$memberJoinType .= ' AND l.organisation_id IS NULL';
$startupJoinType .= ' AND l.organisation_id IS NULL';

$baseFrom = "
    FROM loan l

    {$clientResolverJoin}

    LEFT JOIN customers c
        ON {$customerJoinType}
       AND l.client_id = c.user_id

    LEFT JOIN user uc
        ON c.user_id = uc.id

    LEFT JOIN members m
        ON {$memberJoinType}
       AND l.client_id = m.user_id

    LEFT JOIN user um
        ON m.user_id = um.id

    LEFT JOIN startups st
        ON {$startupJoinType}
       AND l.client_id = st.id

    LEFT JOIN organisations org
        ON l.organisation_id = org.id

    LEFT JOIN user officer
        ON l.assigned_officer_id = officer.id
";

$whereSql = "
    WHERE UPPER(TRIM(COALESCE(l.status, ''))) IN ('PENDING', 'INFO_PROVIDED')
" . officer_loan_sql('l') . "
";

$bindParams = [];
$bindTypes = '';

if ($typeFilter !== 'all') {
    $whereSql .= " AND ({$clientTypeExpr}) = ? ";
    $bindParams[] = $typeFilter;
    $bindTypes .= 's';
}

if ($search !== '') {
    $like = "%{$search}%";

    $whereSql .= "
        AND (
            COALESCE(uc.fname, um.fname, st.ceo_name, c.business_name, '') LIKE ?
            OR COALESCE(uc.lname, um.lname, '') LIKE ?
            OR CONCAT(COALESCE(uc.fname, um.fname, st.ceo_name, c.business_name, ''), ' ', COALESCE(uc.lname, um.lname, '')) LIKE ?
            OR COALESCE(c.business_name, m.employer, st.company_name, org.company_name, '') LIKE ?
            OR COALESCE(c.email, uc.email, m.work_email, um.email, st.email, org.email, '') LIKE ?
            OR COALESCE(c.phone, m.phone, st.phone, org.phone, '') LIKE ?
            OR COALESCE(c.nin, m.nin, '') LIKE ?
            OR COALESCE(c.location, m.department, st.company_location, '') LIKE ?
            OR COALESCE(c.district, m.home_address, st.status, '') LIKE ?
            OR CAST(l.id AS CHAR) LIKE ?
            OR CAST(l.client_id AS CHAR) LIKE ?
            OR CAST(l.amount AS CHAR) LIKE ?
            OR CAST(l.interest AS CHAR) LIKE ?
            OR CAST(l.loan_balance AS CHAR) LIKE ?
            OR CAST(l.datetime AS CHAR) LIKE ?
            OR COALESCE(l.status, '') LIKE ?
        )
    ";

    for ($i = 0; $i < 16; $i++) {
        $bindParams[] = $like;
        $bindTypes .= 's';
    }
}

// Full filtered totals for statistics and pagination.
$summarySql = "
    SELECT
        COUNT(*) AS total_count,
        COALESCE(SUM(l.amount), 0) AS total_amount,
        COALESCE(SUM(l.interest), 0) AS total_interest,
        COALESCE(SUM(l.loan_balance), 0) AS total_balance,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'customer' THEN 1 ELSE 0 END), 0) AS customer_count,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'customer' THEN l.amount ELSE 0 END), 0) AS customer_amount,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'member' THEN 1 ELSE 0 END), 0) AS member_count,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'member' THEN l.amount ELSE 0 END), 0) AS member_amount,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) IN ('startup', 'organisation') THEN 1 ELSE 0 END), 0) AS startup_count,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) IN ('startup', 'organisation') THEN l.amount ELSE 0 END), 0) AS startup_amount,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'unknown' THEN 1 ELSE 0 END), 0) AS unknown_count,
        COALESCE(SUM(CASE WHEN ({$clientTypeExpr}) = 'unknown' THEN l.amount ELSE 0 END), 0) AS unknown_amount
    {$baseFrom}
    {$whereSql}
";

$summaryStmt = $conn->prepare($summarySql);
if (!$summaryStmt) {
    die("Loan summary query failed: " . h($conn->error));
}
if (!empty($bindParams)) {
    $summaryStmt->bind_param($bindTypes, ...$bindParams);
}
$summaryStmt->execute();
$summary = $summaryStmt->get_result()->fetch_assoc() ?: [];
$summaryStmt->close();

$totalRows = (int)($summary['total_count'] ?? 0);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT
        l.*,
        {$clientTypeExpr} AS resolved_client_type,

        COALESCE(
            NULLIF(uc.fname, ''),
            NULLIF(um.fname, ''),
            NULLIF(st.ceo_name, ''),
            NULLIF(org.ceo_name, ''),
            NULLIF(c.business_name, ''),
            ''
        ) AS fname,

        COALESCE(
            NULLIF(uc.lname, ''),
            NULLIF(um.lname, ''),
            ''
        ) AS lname,

        COALESCE(NULLIF(uc.image_url, ''), NULLIF(um.image_url, ''), '') AS client_photo,

        COALESCE(
            NULLIF(c.email, ''),
            NULLIF(uc.email, ''),
            NULLIF(m.work_email, ''),
            NULLIF(um.email, ''),
            NULLIF(st.email, ''),
            NULLIF(org.email, ''),
            ''
        ) AS client_email,

        COALESCE(
            NULLIF(c.phone, ''),
            NULLIF(m.phone, ''),
            NULLIF(st.phone, ''),
            NULLIF(org.phone, ''),
            ''
        ) AS client_phone,

        COALESCE(
            NULLIF(c.nin, ''),
            NULLIF(m.nin, ''),
            ''
        ) AS client_nin,

        COALESCE(
            NULLIF(c.business_name, ''),
            NULLIF(m.employer, ''),
            NULLIF(st.company_name, ''),
            NULLIF(org.company_name, ''),
            ''
        ) AS organization_name,

        COALESCE(
            NULLIF(c.location, ''),
            NULLIF(m.home_address, ''),
            NULLIF(st.company_location, ''),
            NULLIF(org.company_location, ''),
            ''
        ) AS client_location,

        COALESCE(
            NULLIF(c.district, ''),
            ''
        ) AS client_district,

        officer.fname AS officer_fname,
        officer.lname AS officer_lname,

        c.credit_score AS assess_credit_score,
        c.loan_limit AS assess_loan_limit,
        c.business_type AS assess_business_type,
        c.business_period AS assess_business_period,
        c.amount_last AS assess_amount_last,
        c.amount_this AS assess_amount_this,

        c.nin AS assess_nin,
        c.nin_verified_at AS assess_nin_verified_at,
        c.nin_verification_ref AS assess_nin_ref,

        c.id AS customer_table_id,
        c.user_id AS customer_user_id,
        m.id AS member_table_id,
        m.user_id AS member_user_id,
        st.id AS startup_table_id,
        org.id AS organisation_table_id

    {$baseFrom}
    {$whereSql}
    ORDER BY l.id DESC
    LIMIT ? OFFSET ?
";

$pageBindParams = $bindParams;
$pageBindTypes = $bindTypes . 'ii';
$pageBindParams[] = $perPage;
$pageBindParams[] = $offset;

$stmt = $conn->prepare($sql);
if (!$stmt) {
    die("Loan query failed: " . h($conn->error));
}
$stmt->bind_param($pageBindTypes, ...$pageBindParams);
$stmt->execute();
$result = $stmt->get_result();

$loans = [];
while ($row = $result->fetch_assoc()) {
    $loans[] = $row;
}
$stmt->close();

// Pull the full audit trail for every loan on this page in a single query.
$auditTrailByLoan = getLoanAuditTrailBulk($conn, array_column($loans, 'id'));

// Warnings for loans that look already dealt with (seen with organisation
// loans that stayed here after being rejected):
// - the audit trail records a rejection but the loan is still pending;
// - an organisation loan matches an already rejected loan of the same
//   organisation and amount, i.e. it is probably a duplicate entry.
$rejectedButPending = [];
foreach ($auditTrailByLoan as $trailLoanId => $trailEntries) {
    foreach ($trailEntries as $entry) {
        if (($entry['action'] ?? '') === 'rejected' || strtoupper((string)($entry['new_status'] ?? '')) === 'REJECTED') {
            $rejectedButPending[(int)$trailLoanId] = $entry;
            break;
        }
    }
}
$possibleDuplicateOf = [];
$orgIdsOnPage = array_values(array_unique(array_filter(array_map(
    static fn($row) => (int)($row['organisation_id'] ?? 0), $loans
))));
if ($orgIdsOnPage) {
    try {
        $rejectedByOrg = [];
        $res = $conn->query("
            SELECT id, organisation_id, amount FROM loan
            WHERE organisation_id IN (" . implode(',', $orgIdsOnPage) . ") AND UPPER(TRIM(status)) = 'REJECTED'
            ORDER BY id DESC
        ");
        while ($res && ($row = $res->fetch_assoc())) {
            $rejectedByOrg[(int)$row['organisation_id']][] = $row;
        }
        foreach ($loans as $row) {
            foreach ($rejectedByOrg[(int)($row['organisation_id'] ?? 0)] ?? [] as $rejected) {
                if (abs((float)$rejected['amount'] - (float)$row['amount']) < 1) {
                    $possibleDuplicateOf[(int)$row['id']] = (int)$rejected['id'];
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Pending loans duplicate check: ' . $e->getMessage());
    }
}

// Officers available for the "Assign to Loan Officer" dropdown.
$loanOfficers = getLoanOfficers($conn);

$stats = [
    'count' => $totalRows,
    'amount' => (float)($summary['total_amount'] ?? 0),
    'interest' => (float)($summary['total_interest'] ?? 0),
    'balance' => (float)($summary['total_balance'] ?? 0),
];

$typeStats = [
    'customer' => [
        'count' => (int)($summary['customer_count'] ?? 0),
        'amount' => (float)($summary['customer_amount'] ?? 0),
    ],
    'member' => [
        'count' => (int)($summary['member_count'] ?? 0),
        'amount' => (float)($summary['member_amount'] ?? 0),
    ],
    'startup' => [
        'count' => (int)($summary['startup_count'] ?? 0),
        'amount' => (float)($summary['startup_amount'] ?? 0),
    ],
    'unknown' => [
        'count' => (int)($summary['unknown_count'] ?? 0),
        'amount' => (float)($summary['unknown_amount'] ?? 0),
    ],
];

$avgAmount = $stats['count'] > 0 ? $stats['amount'] / $stats['count'] : 0;

$showingFrom = $totalRows > 0 ? $offset + 1 : 0;
$showingTo = min($offset + $perPage, $totalRows);

function paginationUrl(int $targetPage, string $search, string $typeFilter, int $perPage): string
{
    return '?' . http_build_query([
        'type' => $typeFilter,
        'search' => $search,
        'per_page' => $perPage,
        'page' => $targetPage,
    ]);
}
?>

<style>
.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 1rem;
    margin-bottom: 1rem;
}

.stats-grid.g3 {
    grid-template-columns: repeat(3, minmax(0, 1fr));
}

.stat-card {
    border: 0;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 6px 20px rgba(15,23,42,.06);
    overflow: hidden;
    position: relative;
    padding: 1rem;
}

.stat-card::before {
    content: "";
    position: absolute;
    left: 0;
    top: 0;
    width: 5px;
    height: 100%;
}

.border-purple-band::before { background: #7e22ce; }
.border-primary-band::before { background: #0d6efd; }
.border-orange-band::before { background: #f97316; }
.border-warning-band::before { background: #f59e0b; }
.border-secondary-band::before { background: #6b7280; }

.stat-flex {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
}

.stat-icon {
    width: 50px;
    height: 50px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
}

.stat-icon.bg-purple { background: #7e22ce; }
.stat-icon.bg-primary { background: #0d6efd; }
.stat-icon.bg-orange { background: #f97316; }
.stat-icon.bg-warning { background: #f59e0b; }
.stat-icon.bg-secondary { background: #6b7280; }

.stat-label {
    font-size: .72rem;
    font-weight: 700;
    color: #6b7280;
    margin-bottom: .35rem;
    letter-spacing: .05em;
    text-transform: uppercase;
}

.stat-value {
    font-size: 1.15rem;
    font-weight: 800;
    color: #111827;
    margin: 0;
}

.stat-small {
    font-size: .78rem;
    color: #64748b;
    margin-top: .3rem;
}

.pending-table-card { overflow: hidden; }
.pending-table { margin: 0; }
.pending-table thead th { white-space: nowrap; }
.pending-table .col-pick { width: 44px; padding-right: 0; }
.pending-table tr.loan-row td:first-child { box-shadow: inset 4px 0 0 #f59e0b; }
.pending-table tr.loan-row.status-info_requested td:first-child { box-shadow: inset 4px 0 0 #0ea5e9; }
.pending-table tr.loan-row.status-info_provided td:first-child { box-shadow: inset 4px 0 0 #7e22ce; }
.pending-table tr.loan-row.selected-loan td { background: #eff6ff; }
.review-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .9rem 1.2rem;
    padding: .9rem 1rem; border: 1px solid #e5e7eb; border-radius: 12px; background: #f8fafc; }
.review-summary .rs-label { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #64748b; }
.review-summary .rs-value { font-weight: 700; color: #111827; overflow-wrap: anywhere; }
.review-summary .amount-main { font-weight: 800; color: var(--primary); font-family: 'Outfit', sans-serif; }
.review-modal .review-panel { margin-top: 1rem; }
.review-purpose { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .9rem 1.2rem;
    margin-top: .75rem; padding: .9rem 1rem; border: 1px solid #e5e7eb; border-radius: 12px; background: #fff; }
.review-purpose .rs-label { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #64748b; margin-bottom: .25rem; }
.review-purpose .rp-text { font-size: .9rem; color: #111827; overflow-wrap: anywhere; }
.review-purpose .rp-empty { color: #94a3b8; font-style: italic; }
.ai-why { border: 0; background: none; padding: 0; margin-top: .2rem; font-size: .72rem; font-weight: 700; color: #1d4ed8; cursor: pointer; white-space: nowrap; }
.ai-why:hover { text-decoration: underline; }
.ai-verdict { border-radius: 12px; padding: .75rem .9rem; font-size: .86rem; margin-bottom: 1rem; border: 1px solid; }
.ai-verdict-head { font-weight: 800; margin-bottom: .15rem; }
.ai-verdict.ai-ok { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
.ai-verdict.ai-warn { background: #fffbeb; border-color: #fde68a; color: #92400e; }
.ai-verdict.ai-bad { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
.ai-h { font-size: .82rem; font-weight: 800; color: #111827; margin: 1rem 0 .45rem; display: flex; align-items: center; gap: .4rem; }
.ai-p { font-size: .85rem; color: #334155; margin: 0 0 .5rem; }
.ai-table { width: 100%; border-collapse: collapse; font-size: .82rem; margin-bottom: .4rem; }
.ai-table th { font-size: .66rem; text-transform: uppercase; letter-spacing: .05em; color: #64748b; font-weight: 700; padding: .35rem .5rem; border-bottom: 1px solid #e5e7eb; }
.ai-table td { padding: .45rem .5rem; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
.ai-table td.text-end, .ai-table th.text-end { white-space: nowrap; }
.ai-table .ai-total td { font-weight: 800; border-top: 1.5px solid #cbd5e1; border-bottom: 0; }
.ai-formula { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: .82rem; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 10px; padding: .65rem .85rem; margin-bottom: .6rem; line-height: 1.7; overflow-x: auto; }
.ai-warn { font-size: .82rem; color: #92400e; padding-left: 1.1rem; margin: 0 0 .7rem; }
.badge-success { background: #dcfce7; color: #166534; }
.badge-danger { background: #fee2e2; color: #b91c1c; }
.pending-table .applicant-name { font-weight: 700; color: var(--text-dark); font-size: .88rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px; }
.pending-table .amount-main { font-weight: 800; color: var(--primary); font-family: 'Outfit', sans-serif; }
.pending-table .ai-amount { font-weight: 700; color: #1d4ed8; }
.pending-table .row-actions { display: inline-flex; gap: .35rem; flex-wrap: nowrap; justify-content: flex-end; }

.cell-av {
    width: 34px;
    height: 34px;
    font-size: .85rem;
    border-radius: 50%;
    background: #2563eb;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    flex-shrink: 0;
}

.search-box {
    max-width: 580px;
}

.badge-purple {
    background: #f3e8ff;
    color: #7e22ce;
}

.badge-secondary {
    background: #e5e7eb;
    color: #374151;
}

.badge-info {
    background: #e0f2fe;
    color: #0369a1;
}

.fs-sm { font-size: .85rem; }
.fs-xs { font-size: .72rem; }
.text-muted { color: #64748b !important; }

.workflow-note {
    margin-top: .6rem;
    padding: .6rem .8rem;
    border-radius: 10px;
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    font-size: .82rem;
    color: #334155;
}

.workflow-note strong { color: #111827; }

.audit-entry {
    border-bottom: 1px solid #eef0f3;
    padding: .55rem 0;
}

.audit-entry:last-child { border-bottom: 0; }

.audit-action {
    font-weight: 700;
    font-size: .78rem;
    text-transform: uppercase;
    letter-spacing: .04em;
}

.audit-action.approved { color: #16a34a; }
.audit-action.rejected { color: #dc2626; }
.audit-action.info_requested { color: #0369a1; }
.audit-action.info_provided { color: #7e22ce; }

.role-badge {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    font-size: .75rem;
    font-weight: 700;
    color: #374151;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    border-radius: 999px;
    padding: .3rem .75rem;
}

.ai-recommend {
    display: inline-flex;
    align-items: center;
    gap: .5rem;
    margin-top: .75rem;
    padding: .5rem .9rem;
    border-radius: 10px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #1e3a8a;
    font-size: .9rem;
}
.ai-recommend strong { color: #1d4ed8; }

.review-panel {
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    background: #fff;
    padding: 1rem;
    margin-top: .75rem;
}

.review-tabs {
    display: flex;
    gap: .35rem;
    border-bottom: 1px solid #e5e7eb;
    margin-bottom: 1rem;
    flex-wrap: wrap;
}

.review-tab-btn {
    border: none;
    background: transparent;
    padding: .5rem 1rem;
    font-size: .8rem;
    font-weight: 700;
    color: #64748b;
    border-bottom: 3px solid transparent;
    border-radius: 8px 8px 0 0;
    cursor: pointer;
}

.review-tab-btn:hover { background: #f1f5f9; }

.review-tab-btn.tab-approve.active { color: #16a34a; border-bottom-color: #16a34a; background: #f0fdf4; }
.review-tab-btn.tab-reject.active { color: #dc2626; border-bottom-color: #dc2626; background: #fef2f2; }
.review-tab-btn.tab-info.active { color: #0369a1; border-bottom-color: #0369a1; background: #f0f9ff; }

.review-tab-content.d-none { display: none; }


@media (max-width: 992px) {
    .stats-grid,
    .stats-grid.g3 {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 576px) {
    .stats-grid,
    .stats-grid.g3 {
        grid-template-columns: 1fr;
    }
}

.bulk-bar [hidden], .bulk-fields[hidden] { display:none !important; }
.bulk-bar { display:flex; align-items:center; flex-wrap:wrap; gap:.75rem; padding:1rem;
    border:1px solid #cbd5e1; border-left:5px solid #2563eb; background:#eff6ff; border-radius:14px; margin-bottom:1rem; }
.bulk-bar .selection-count { font-weight:800; color:#1d4ed8; }
/* Select all, Bulk action and the Apply button share one row (wraps on phones). */
.bulk-row { width:100%; display:flex; align-items:center; flex-wrap:nowrap; gap:.75rem; }
.bulk-row label, .bulk-row .btn, .bulk-row .selection-count { white-space:nowrap; margin-bottom:0; }
.bulk-row .bulk-action-select { width:auto; min-width:190px; max-width:320px; flex:0 1 auto; }
@media(max-width:900px) { .bulk-row, .bulk-row .ms-auto { flex-wrap:wrap; } .bulk-row .ms-auto { margin-left:0 !important; } }
.loan-pick { width:19px; height:19px; accent-color:#2563eb; cursor:pointer; flex-shrink:0; }
.bulk-fields { width:100%; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.7rem; }
.bulk-fields label { font-size:.82rem; font-weight:700; }
.bulk-fields .wide { grid-column:1 / -1; }
@media(max-width:650px) { .bulk-fields { grid-template-columns:1fr; } .bulk-fields .wide { grid-column:auto; } }
</style>

<?php if (!empty($_SESSION['loan_action_feedback'])): ?>
<div class="alert alert-info" role="status"><?= h($_SESSION['loan_action_feedback']) ?></div>
<?php unset($_SESSION['loan_action_feedback']); endif; ?>
<div class="page-header mb-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
        <div class="title">Pending Loan Applications</div>
        <div class="sub">
            <?= number_format($stats['count']) ?>
            application<?= $stats['count'] === 1 ? '' : 's' ?> awaiting review
        </div>
    </div>
    <span class="role-badge"><i class="fas fa-user-shield"></i> Viewing as: <?= h($roleLabel) ?></span>
</div>

<?php if ($isReviewer && !empty($count_topups_admin)): ?>
    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <span><i class="fas fa-plus-circle me-1"></i>
            <?= (int)$count_topups_admin ?> loan top-up request<?= (int)$count_topups_admin === 1 ? '' : 's' ?> awaiting your approval.</span>
        <a href="pending_topups.php" class="btn btn-sm btn-warning">Review top-ups</a>
    </div>
<?php elseif ($isOfficer && !empty($count_topups_officer)): ?>
    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <span><i class="fas fa-plus-circle me-1"></i>
            <?= (int)$count_topups_officer ?> loan top-up request<?= (int)$count_topups_officer === 1 ? '' : 's' ?> waiting for your review.</span>
        <a href="officer_topup_requests.php" class="btn btn-sm btn-warning">Review top-ups</a>
    </div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card border-purple-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Pending Applications</div>
                <div class="stat-value"><?= number_format($stats['count']) ?></div>
            </div>
            <div class="stat-icon bg-purple">
                <i class="fas fa-hourglass-half"></i>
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

    <div class="stat-card border-orange-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Avg. Amount</div>
                <div class="stat-value"><?= money($avgAmount) ?></div>
            </div>
            <div class="stat-icon bg-orange">
                <i class="fas fa-calculator"></i>
            </div>
        </div>
    </div>

    <div class="stat-card border-warning-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Pending Interest</div>
                <div class="stat-value"><?= money($stats['interest']) ?></div>
            </div>
            <div class="stat-icon bg-warning">
                <i class="fas fa-percentage"></i>
            </div>
        </div>
    </div>
</div>

<div class="stats-grid g3 mb-4">
    <div class="stat-card border-primary-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Customer Pending</div>
                <div class="stat-value"><?= number_format($typeStats['customer']['count']) ?></div>
                <div class="stat-small"><?= money($typeStats['customer']['amount']) ?> requested</div>
            </div>
            <div class="stat-icon bg-primary">
                <i class="fas fa-users"></i>
            </div>
        </div>
    </div>

    <div class="stat-card border-purple-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Member / Staff Pending</div>
                <div class="stat-value"><?= number_format($typeStats['member']['count']) ?></div>
                <div class="stat-small"><?= money($typeStats['member']['amount']) ?> requested</div>
            </div>
            <div class="stat-icon bg-purple">
                <i class="fas fa-user-tie"></i>
            </div>
        </div>
    </div>

    <div class="stat-card border-orange-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Startup / Organisation Pending</div>
                <div class="stat-value"><?= number_format($typeStats['startup']['count']) ?></div>
                <div class="stat-small"><?= money($typeStats['startup']['amount']) ?> requested</div>
            </div>
            <div class="stat-icon bg-orange">
                <i class="fas fa-rocket"></i>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h5 class="mb-0"><?= h($phead) ?></h5>
            <small class="text-muted">Filter pending applications by client type or search.</small>
        </div>

        <form data-auto-filter method="GET" class="d-flex search-box w-100 w-md-auto">
            <input type="hidden" name="type" value="<?= h($typeFilter) ?>">

            <input type="text"
                   name="search"
                   value="<?= h($search) ?>"
                   class="form-control form-control-sm me-2"
                   placeholder="Search name, phone, company, amount...">

            <select name="per_page" class="form-select form-select-sm me-2" style="max-width:105px" title="Items per page">
                <?php foreach ($perPageOptions as $option): ?>
                    <option value="<?= $option ?>" <?= $perPage === $option ? 'selected' : '' ?>>
                        <?= $option ?> / page
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn btn-sm bg-gradient-primary me-2">
                <i class="fas fa-search"></i>
            </button>

            <?php if ($search !== ''): ?>
                <a href="<?= h(basename($_SERVER['PHP_SELF'])) ?>?type=<?= h($typeFilter) ?>&per_page=<?= $perPage ?>"
                   class="btn btn-sm btn-light">
                    <i class="fas fa-times"></i>
                </a>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="d-flex align-center justify-between flex-wrap gap-3 mb-4">
    <div class="pills">
        <?php foreach ([
            'all' => 'All',
            'customer' => 'Customers',
            'member' => 'Members / Staff',
            'startup' => 'Startups',
            'organisation' => 'Organisations',
            'unknown' => 'Unknown'
        ] as $key => $label): ?>
            <a href="?type=<?= h($key) ?>&search=<?= urlencode($search) ?>&per_page=<?= $perPage ?>"
               class="pill <?= $typeFilter === $key ? 'active' : '' ?>">
                <?= h($label) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="fs-sm text-muted">
        Showing <?= number_format($showingFrom) ?>-<?= number_format($showingTo) ?>
        of <?= number_format($totalRows) ?> application<?= $totalRows === 1 ? '' : 's' ?>
    </div>
</div>

<?php if ($isReviewer && !empty($loans)): ?>
<form method="POST" action="review_loan_action.php" id="bulkLoanForm">
    <input type="hidden" name="csrf_token" value="<?= h($reviewCsrf) ?>">
    <input type="hidden" name="bulk" value="1">
    <div class="bulk-bar" aria-label="Bulk loan actions">
      <div class="bulk-row">
        <label class="d-flex align-items-center gap-2 mb-0">
            <input class="loan-pick" type="checkbox" id="selectAllLoans" aria-label="Select all loans on this page">
            <strong>Select all on this page</strong>
        </label>
        <span class="selection-count" id="loanSelectionCount" aria-live="polite">0 selected</span>
        <button class="btn btn-sm btn-outline-secondary" id="clearLoanSelection" type="button">Clear</button>
        <div class="ms-auto d-flex align-items-center gap-2">
            <label class="mb-0" for="bulkLoanAction"><strong>Bulk action</strong></label>
            <select name="action" id="bulkLoanAction" class="form-select form-select-sm bulk-action-select" required>
                <option value="">Choose action...</option>
                <option value="approve">Approve selected (offer the requested amount)</option>
                <option value="reject">Reject selected</option>
                <option value="request_info">Request review / more info</option>
                <option value="delete">Delete selected (soft delete)</option>
            </select>
            <button class="btn btn-primary btn-sm" type="submit" id="submitBulkLoans" disabled>
                <i class="fas fa-check-double"></i> Apply to selected
            </button>
        </div>
      </div>
        <div class="bulk-fields" id="bulkLoanFields" hidden>
            <div class="wide" data-bulk-field="reason" hidden>
                <label for="bulkRejectReason">Reason for rejection (required)</label>
                <textarea class="form-control" id="bulkRejectReason" name="reason" rows="2" disabled></textarea>
            </div>
            <div class="wide" data-bulk-field="info" hidden>
                <label for="bulkInfoDetails">Information required (required)</label>
                <textarea class="form-control" id="bulkInfoDetails" name="info_details" rows="2" disabled></textarea>
            </div>
            <div data-bulk-field="officer" hidden>
                <label for="bulkOfficer">Assign to loan officer (required)</label>
                <select class="form-select" name="officer_id" id="bulkOfficer" disabled>
                    <option value="">Select a loan officer...</option>
                    <?php foreach ($loanOfficers as $officer): ?>
                        <option value="<?= (int)$officer['id'] ?>"><?= h(trim($officer['fname'].' '.$officer['lname'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="wide" data-bulk-field="nin" hidden>
                <label><input type="checkbox" id="bulkNinVerified" name="nin_verified" value="1" disabled>
                    I checked the NIN of every selected applicant on Laboremus STREAMLINE Flex (UGX 1,000 per check).</label>
                <div class="fs-xs text-muted">Applicants whose NIN is not yet verified are skipped unless this is ticked.</div>
            </div>
            <div class="wide" data-bulk-field="delete_reason" hidden>
                <label for="bulkDeleteReason">Reason for deletion (required; applications will be retained for audit)</label>
                <textarea class="form-control" id="bulkDeleteReason" name="delete_reason" rows="2" disabled></textarea>
            </div>
            <div class="wide">
                <label for="bulkComments">Internal comments (optional)</label>
                <textarea class="form-control" id="bulkComments" name="comments" rows="2" placeholder="One note applied to all selected loans"></textarea>
            </div>
        </div>
        <small class="text-muted w-100">Selection covers the current page only. Choose one action for all selected applications. Deletion is a soft deletion (status DELETED).</small>
    </div>
</form>
<?php endif; ?>

<?php if (empty($loans)): ?>

    <div class="card">
        <div class="card-body">
            <div class="empty-state">
                <i class="fas fa-check-circle" style="color:var(--secondary);opacity:.5"></i>
                <h3>All Clear!</h3>
                <p>No pending loan applications at this time.</p>
            </div>
        </div>
    </div>

<?php else: ?>

    <div class="card mb-3 pending-table-card">
        <div class="table-wrap">
            <table class="table pending-table">
                <thead>
                    <tr>
                        <?php if ($isReviewer): ?><th class="col-pick"></th><?php endif; ?>
                        <th>Applicant</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Requested</th>
                        <th>Interest</th>
                        <th>AI recommended</th>
                        <th>Applied</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
    <?php $reviewModals = []; $aiModals = []; ?>
    <?php foreach ($loans as $loan): ?>
        <?php
        $loanId = (int)$loan['id'];
        $clientType = (string)($loan['resolved_client_type'] ?? 'unknown');
        $status = strtoupper(trim((string)($loan['status'] ?? 'PENDING')));

        $fname = trim((string)($loan['fname'] ?? ''));
        $lname = trim((string)($loan['lname'] ?? ''));
        $organization = trim((string)($loan['organization_name'] ?? ''));
        $phone = trim((string)($loan['client_phone'] ?? ''));

        $clientName = trim($fname . ' ' . $lname);

        if ($clientType === 'startup') {
            $clientName = $organization !== '' ? $organization : ($fname !== '' ? $fname : 'Startup');
        }

        if ($clientType === 'organisation') {
            $clientName = $organization !== '' ? $organization : 'Organisation #' . (int)($loan['client_id'] ?? 0);
        }

        if ($clientType === 'customer' && $clientName === '') {
            if ($organization !== '') {
                $clientName = $organization;
            } elseif ($phone !== '') {
                $clientName = 'Customer - ' . $phone;
            } else {
                $clientName = 'Customer #' . (int)($loan['client_id'] ?? 0);
            }
        }

        if ($clientType === 'member' && $clientName === '') {
            if ($organization !== '') {
                $clientName = $organization;
            } elseif ($phone !== '') {
                $clientName = 'Member - ' . $phone;
            } else {
                $clientName = 'Member #' . (int)($loan['client_id'] ?? 0);
            }
        }

        if ($clientName === '') {
            $clientName = 'Unknown Client #' . (int)($loan['client_id'] ?? 0);
        }

        $initials = strtoupper(substr($clientName, 0, 1));
        $districtName = location_district((string)($loan['client_district'] ?? ''), (string)($loan['client_location'] ?? ''));
        $locationText = trim((string)($loan['client_location'] ?? ''));
        $placeLabel = trim($districtName . ($locationText !== '' && strcasecmp($locationText, $districtName) !== 0 ? ' - ' . $locationText : ''), ' -');

        $appliedDate = !empty($loan['datetime'])
            ? date('M j, Y', strtotime((string)$loan['datetime']))
            : 'N/A';

        $officerName = trim((string)($loan['officer_fname'] ?? '') . ' ' . (string)($loan['officer_lname'] ?? ''));
        $officerResponse = trim((string)($loan['officer_response'] ?? ''));
        $infoRequestDetails = trim((string)($loan['info_request_details'] ?? ''));

        $trail = $auditTrailByLoan[$loanId] ?? [];

        $assignedOfficerId = (int)($loan['assigned_officer_id'] ?? 0);
        $isAssignedToMe = $isOfficer && $currentUserId > 0 && $assignedOfficerId === $currentUserId;

        $assessment = loan_assessment(
            !empty($loan['customer_table_id']) ? [
                'user_id'         => (int)($loan['customer_user_id'] ?? 0),
                'credit_score'    => $loan['assess_credit_score'] ?? 0,
                'loan_limit'      => $loan['assess_loan_limit'] ?? 0,
                'business_type'   => $loan['assess_business_type'] ?? '',
                'business_period' => $loan['assess_business_period'] ?? '',
                'amount_last'     => $loan['assess_amount_last'] ?? '',
                'amount_this'     => $loan['assess_amount_this'] ?? '',
            ] : null,
            (float)($loan['amount'] ?? 0)
        );
        ?>
        <?php
        $infoState = strtolower((string)($loan['info_request_status'] ?? ''));
        $clientReply = trim((string)($loan['info_client_response'] ?? ''));
        $hasNotes = in_array($status, ['INFO_PROVIDED', 'INFO_REQUESTED'], true) || in_array($infoState, ['requested', 'provided'], true);
        $hasDetail = $isReviewer || $hasNotes || !empty($trail);
        $hasAiAmount = $assessment['available'] && $assessment['limit'] > 0;
        if ($hasAiAmount) {
            ob_start(); ?>
<div class="modal-overlay review-modal" id="aiModal-<?= $loanId ?>" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="aiModalTitle-<?= $loanId ?>">
        <div class="modal-header">
            <div class="modal-title">
                <div class="modal-ico"><i class="fas fa-wand-magic-sparkles"></i></div>
                <span class="modal-title-text" id="aiModalTitle-<?= $loanId ?>">AI recommended amount: <?= money($assessment['limit']) ?></span>
            </div>
            <button type="button" class="modal-close" data-review-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <p class="ai-p text-muted">How this amount was worked out for <strong><?= h($clientName) ?></strong>.</p>
            <?= aiExplanationHtml($assessment) ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-review-close>Close</button>
        </div>
    </div>
</div>
            <?php $aiModals[] = ob_get_clean();
        }
        ?>
                    <tr class="loan-row status-<?= h(strtolower($status)) ?>">
                        <?php if ($isReviewer): ?>
                            <td class="col-pick">
                                <input type="checkbox" class="loan-pick loan-row-check" form="bulkLoanForm"
                                       name="ids[]" value="<?= $loanId ?>" aria-label="Select loan #<?= $loanId ?>">
                            </td>
                        <?php endif; ?>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <?= profile_avatar($loan['client_photo'] ?? '', $initials ?: 'U', 'cell-av') ?>
                                <div style="min-width:0">
                                    <div class="applicant-name"><?= h($clientName) ?></div>
                                    <div class="fs-xs text-muted">
                                        <?php if ($organization !== '' && $organization !== $clientName): ?><?= h($organization) ?><?php endif; ?>
                                        <?php if ($phone !== ''): ?><?= $organization !== '' && $organization !== $clientName ? ' | ' : '' ?><?= h($phone) ?><?php endif; ?>
                                        <?php if ($organization === '' && $phone === ''): ?>Client ID: <?= h($loan['client_id'] ?? '') ?><?php endif; ?>
                                    </div>
                                    <?php if ($placeLabel !== ''): ?>
                                        <div class="fs-xs text-muted"><i class="fas fa-map-marker-alt"></i> <?= h($placeLabel) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge <?= typeBadge($clientType) ?>"><?= h(ucfirst($clientType)) ?></span></td>
                        <td>
                            <span class="badge <?= statusBadge($status) ?>"><?= h(statusLabel($status)) ?></span>
                            <?php if ($status === 'INFO_PROVIDED'): ?>
                                <div class="fs-xs text-muted mt-1"><i class="fas fa-reply"></i> Officer replied</div>
                            <?php elseif ($status === 'INFO_REQUESTED'): ?>
                                <div class="fs-xs text-muted mt-1"><i class="fas fa-user-clock"></i> <?= $officerName !== '' ? h($officerName) : 'With officer' ?></div>
                            <?php elseif ($infoState === 'requested'): ?>
                                <div class="fs-xs mt-1" style="color:#b45309"><i class="fas fa-hourglass-half"></i> Waiting for client's information</div>
                            <?php elseif ($infoState === 'provided'): ?>
                                <div class="fs-xs mt-1" style="color:#15803d"><i class="fas fa-paperclip"></i> Requested information received</div>
                            <?php endif; ?>
                            <?php if (isset($rejectedButPending[$loanId])): ?>
                                <?php $rej = $rejectedButPending[$loanId]; ?>
                                <div class="fs-xs text-danger mt-1"><i class="fas fa-triangle-exclamation"></i>
                                    Recorded as rejected<?= !empty($rej['created_at']) ? ' on ' . h(date('M j, Y', strtotime((string)$rej['created_at']))) : '' ?>, but still pending. Reject it again.</div>
                            <?php endif; ?>
                            <?php if (isset($possibleDuplicateOf[$loanId])): ?>
                                <div class="fs-xs text-danger mt-1"><i class="fas fa-clone"></i>
                                    Possible duplicate of rejected loan
                                    <a href="view_loan.php?id=<?= (int)$possibleDuplicateOf[$loanId] ?>">#<?= (int)$possibleDuplicateOf[$loanId] ?></a></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <div class="amount-main"><?= money((float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0)) ?></div>
                            <div class="fs-xs text-muted"><?= h(loan_term_label((int)($loan['loan_period'] ?? 1), (string)($loan['loan_period_unit'] ?? 'month'))) ?></div>
                        </td>
                        <td class="text-nowrap"><?= money($loan['interest'] ?? 0) ?></td>
                        <td class="text-nowrap">
                            <?php if ($hasAiAmount): ?>
                                <span class="ai-amount"><?= money($assessment['limit']) ?></span>
                                <div><button type="button" class="ai-why" data-review-open="aiModal-<?= $loanId ?>" aria-haspopup="dialog">
                                    <i class="fas fa-wand-magic-sparkles"></i> View AI explanation
                                </button></div>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?= h($appliedDate) ?></td>
                        <td class="text-end">
                            <div class="row-actions">
                                <a href="view_loan.php?id=<?= urlencode((string)$loanId) ?>" class="btn btn-ghost btn-sm" title="View loan">
                                    <i class="fas fa-eye"></i> View
                                </a>
                                <?php if ($isReviewer): ?>
                                    <?php if ($status === 'INFO_REQUESTED'): ?>
                                        <a href="officer_loan_requests.php" class="btn btn-info btn-sm" title="Answer for the loan officer">
                                            <i class="fas fa-reply"></i> Respond
                                        </a>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-outline-primary btn-sm"
                                            data-review-open="reviewModal-<?= $loanId ?>" aria-haspopup="dialog">
                                        <i class="fas fa-clipboard-check"></i> Review
                                    </button>
                                <?php else: ?>
                                    <?php if ($isAssignedToMe && $status === 'INFO_REQUESTED'): ?>
                                        <a href="officer_loan_requests.php" class="btn btn-info btn-sm">
                                            <i class="fas fa-reply"></i> Respond
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($hasDetail): ?>
                                        <button type="button" class="btn btn-ghost btn-sm"
                                                data-review-open="reviewModal-<?= $loanId ?>" aria-haspopup="dialog">
                                            <i class="fas fa-circle-info"></i> Details
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <?php if (!$isReviewer && !($isAssignedToMe && $status === 'INFO_REQUESTED')): ?>
                                <div class="fs-xs text-muted mt-1"><?= ($isOfficer && !$isAssignedToMe) ? 'Read-only - not assigned to you' : 'Read-only for your role' ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
        <?php if ($hasDetail): ?>
        <?php ob_start(); ?>
<div class="modal-overlay review-modal" id="reviewModal-<?= $loanId ?>" aria-hidden="true">
    <div class="modal-box md" role="dialog" aria-modal="true" aria-labelledby="reviewModalTitle-<?= $loanId ?>">
        <div class="modal-header">
            <div class="modal-title">
                <div class="modal-ico"><i class="fas fa-<?= $isReviewer ? 'clipboard-check' : 'circle-info' ?>"></i></div>
                <span class="modal-title-text" id="reviewModalTitle-<?= $loanId ?>"><?= $isReviewer ? 'Review application' : 'Application details' ?>: <?= h($clientName) ?></span>
            </div>
            <button type="button" class="modal-close" data-review-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="review-summary">
                <div>
                    <div class="rs-label">Applicant</div>
                    <?php if (profile_photo_url($loan['client_photo'] ?? '') !== ''): ?>
                        <a href="<?= h(profile_photo_url($loan['client_photo'])) ?>" target="_blank" rel="noopener" title="Open photo">
                            <?= profile_avatar($loan['client_photo'], $initials ?: 'U', 'review-photo', 'Photo of ' . $clientName) ?>
                        </a>
                    <?php endif; ?>
                    <div class="rs-value"><?= h($clientName) ?></div>
                    <div class="fs-xs text-muted"><?= $phone !== '' ? h($phone) : 'Client ID: ' . h($loan['client_id'] ?? '') ?></div>
                    <div class="fs-xs text-muted"><i class="fas fa-map-marker-alt"></i> <?= h($placeLabel !== '' ? $placeLabel : 'Location not recorded') ?></div>
                </div>
                <div>
                    <div class="rs-label">Requested</div>
                    <div class="rs-value amount-main"><?= money((float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0)) ?></div>
                    <div class="fs-xs text-muted"><?= h(loan_term_label((int)($loan['loan_period'] ?? 1), (string)($loan['loan_period_unit'] ?? 'month'))) ?></div>
                </div>
                <div>
                    <div class="rs-label">Interest</div>
                    <div class="rs-value"><?= money($loan['interest'] ?? 0) ?></div>
                </div>
                <div>
                    <div class="rs-label">AI recommended</div>
                    <div class="rs-value"><?= $hasAiAmount ? money($assessment['limit']) : '-' ?></div>
                    <?php if ($hasAiAmount): ?>
                        <button type="button" class="ai-why" data-review-open="aiModal-<?= $loanId ?>" aria-haspopup="dialog">
                            <i class="fas fa-wand-magic-sparkles"></i> View AI explanation
                        </button>
                    <?php endif; ?>
                </div>
                <div>
                    <div class="rs-label">Applied</div>
                    <div class="rs-value"><?= h($appliedDate) ?></div>
                    <div class="mt-1">
                        <span class="badge <?= typeBadge($clientType) ?>"><?= h(ucfirst($clientType)) ?></span>
                        <span class="badge <?= statusBadge($status) ?>"><?= h(statusLabel($status)) ?></span>
                    </div>
                </div>
            </div>
            <?php
            $loanReason = trim((string)($loan['notes'] ?? ''));
            $loanImpact = trim((string)($loan['expected_impact'] ?? ''));
            ?>
            <div class="review-purpose">
                <div>
                    <div class="rs-label"><i class="fas fa-bullseye"></i> Reason for the loan</div>
                    <div class="rp-text<?= $loanReason === '' ? ' rp-empty' : '' ?>"><?= $loanReason !== '' ? nl2br(h($loanReason)) : 'Not given' ?></div>
                </div>
                <div>
                    <div class="rs-label"><i class="fas fa-chart-line"></i> Expected growth or impact</div>
                    <div class="rp-text<?= $loanImpact === '' ? ' rp-empty' : '' ?>"><?= $loanImpact !== '' ? nl2br(h($loanImpact)) : 'Not given' ?></div>
                </div>
            </div>
            <?php if ($status === 'INFO_PROVIDED'): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-reply"></i> Loan officer response<?= $officerName !== '' ? ' from ' . h($officerName) : '' ?>:</strong>
                    <div class="mt-1"><?= nl2br(h($officerResponse !== '' ? $officerResponse : 'No response text was recorded.')) ?></div>
                    <?php if ($infoRequestDetails !== ''): ?>
                        <div class="mt-2 text-muted"><strong>Original request:</strong> <?= nl2br(h($infoRequestDetails)) ?></div>
                    <?php endif; ?>
                </div>
            <?php elseif ($status === 'INFO_REQUESTED'): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-user-clock"></i> Awaiting <?= $officerName !== '' ? h($officerName) : 'assigned officer' ?>:</strong>
                    <div class="mt-1"><?= nl2br(h($infoRequestDetails)) ?></div>
                </div>
            <?php elseif ($infoState === 'requested'): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-hourglass-half"></i> More information requested from the client<?= !empty($loan['info_requested_at']) ? ' on ' . h(date('M j, Y', strtotime((string)$loan['info_requested_at']))) : '' ?>:</strong>
                    <div class="mt-1"><?= nl2br(h($infoRequestDetails)) ?></div>
                    <div class="mt-1 text-muted">The client was emailed and can attach the files from their account.<?= $officerName !== '' ? ' Officer: ' . h($officerName) . '.' : '' ?></div>
                </div>
            <?php elseif ($infoState === 'provided'): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-paperclip"></i> Requested information received<?= !empty($loan['info_provided_at']) ? ' on ' . h(date('M j, Y', strtotime((string)$loan['info_provided_at']))) : '' ?>:</strong>
                    <?php if ($clientReply !== ''): ?><div class="mt-1"><strong>Client:</strong> <?= nl2br(h($clientReply)) ?></div><?php endif; ?>
                    <?php if ($officerResponse !== ''): ?><div class="mt-1"><strong>Officer<?= $officerName !== '' ? ' ' . h($officerName) : '' ?>:</strong> <?= nl2br(h($officerResponse)) ?></div><?php endif; ?>
                    <div class="mt-1"><a href="view_loan.php?id=<?= $loanId ?>&amp;tab=documents"><i class="fas fa-folder-open"></i> View the attached files</a></div>
                    <?php if ($infoRequestDetails !== ''): ?>
                        <div class="mt-2 text-muted"><strong>Original request:</strong> <?= nl2br(h($infoRequestDetails)) ?></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($trail)): ?>
                <div class="mt-2">
                    <a class="fs-xs text-muted" data-bs-toggle="collapse" href="#audit-<?= $loanId ?>" role="button">
                        <i class="fas fa-clock-rotate-left"></i> View history (<?= count($trail) ?>)
                    </a>
                    <div class="collapse mt-2" id="audit-<?= $loanId ?>">
                        <div class="p-2" style="background:#fafbfc;border-radius:10px;border:1px solid #eef0f3;">
                            <?php foreach ($trail as $entry): ?>
                                <?php
                                $entryActor = trim((string)($entry['fname'] ?? '') . ' ' . (string)($entry['lname'] ?? ''));
                                $entryActor = $entryActor !== '' ? $entryActor : 'User #' . (int)$entry['actor_id'];
                                $entryWhen = !empty($entry['created_at']) ? date('M j, Y g:i A', strtotime((string)$entry['created_at'])) : '';
                                ?>
                                <div class="audit-entry fs-sm">
                                    <span class="audit-action <?= h($entry['action']) ?>"><?= h(str_replace('_', ' ', $entry['action'])) ?></span>
                                    <span class="text-muted"> | <?= h($entryActor) ?> | <?= h($entryWhen) ?></span>
                                    <?php if (!empty($entry['reason'])): ?>
                                        <div><strong>Reason:</strong> <?= nl2br(h($entry['reason'])) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($entry['comments'])): ?>
                                        <div><strong>Comment:</strong> <?= nl2br(h($entry['comments'])) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($isReviewer): ?>
                <div id="reviewPanel-<?= $loanId ?>" class="review-panel">
                    <div class="review-tabs" role="tablist">
                        <button type="button" class="review-tab-btn tab-approve active" data-tab="approve-<?= $loanId ?>">
                            <i class="fas fa-check"></i> Approve
                        </button>
                        <button type="button" class="review-tab-btn tab-reject" data-tab="reject-<?= $loanId ?>">
                            <i class="fas fa-times"></i> Reject
                        </button>
                        <button type="button" class="review-tab-btn tab-info" data-tab="info-<?= $loanId ?>">
                            <i class="fas fa-circle-question"></i> Request More Info
                        </button>
                    </div>

                    <div class="review-tab-content" data-tab-content="approve-<?= $loanId ?>">
                        <form method="POST" action="review_loan_action.php" class="offer-form">
                            <input type="hidden" name="csrf_token" value="<?= h($reviewCsrf) ?>">
                            <input type="hidden" name="id" value="<?= $loanId ?>">
                            <input type="hidden" name="action" value="approve">

                            <?php if ($clientType === 'customer'):
                                $reqAmount = (float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0);
                                $sysAmount = (float)($loan['system_amount'] ?? 0) ?: (float)($loan['assess_loan_limit'] ?? 0);
                                $termLabel = loan_term_label((int)($loan['loan_period'] ?? 1), (string)($loan['loan_period_unit'] ?? 'month'));
                                $ninDone = !empty($loan['assess_nin_verified_at']);
                                $product = loan_product_get($conn, (int)($loan['loan_product_id'] ?? 0));
                                $offerMin = $product ? max(10000.0, $product['minimum_amount']) : 10000.0;
                                $offerMax = $product ? $product['maximum_amount'] : 0.0;
                                $outside = static fn(float $a): bool => $product !== null && loan_product_amount_error($product, $a) !== '';
                            ?>
                            <?php if ($product): ?>
                                <div class="fs-sm mb-2 p-2" style="background:#f1f5ff;border-radius:8px">
                                    <strong><?= h($product['name']) ?></strong>:
                                    <?= h(loan_product_term_label($product)) ?>,
                                    <?= h(rtrim(rtrim(number_format((float)($loan['interest_rate'] ?? 0), 2), '0'), '.')) ?>% per month (<?= h((string)($loan['interest_type'] ?? 'flat')) ?>),
                                    <?= h((string)($loan['repayment_frequency'] ?? 'monthly')) ?> repayments,
                                    fee <?= money($product['processing_fee']) ?>,
                                    penalty <?= h(rtrim(rtrim(number_format((float)($loan['penalty_rate'] ?? 0), 2), '0'), '.')) ?>% / 30 days late.
                                    <div class="text-muted fs-xs">Offer between <?= money($offerMin) ?> and <?= $offerMax > 0 ? money($offerMax) : 'any amount' ?>.</div>
                                </div>
                            <?php elseif (!empty($loan['loan_product_name'])): ?>
                                <div class="fs-sm mb-2 text-warning">Product "<?= h($loan['loan_product_name']) ?>" no longer exists; the terms saved on the loan are used.</div>
                            <?php else: ?>
                                <div class="fs-xs mb-2 text-muted">Requested before loan products: priced with the standard rates.</div>
                            <?php endif; ?>
                            <label class="form-label fs-sm">Amount to offer <span class="text-muted">(term: <?= h($termLabel) ?>)</span></label>
                            <div class="mb-2">
                                <label class="d-block fs-sm"><input type="radio" name="offer_choice" value="requested" <?= $outside($reqAmount) ? 'disabled' : 'checked' ?>
                                    data-amount="<?= (int)$reqAmount ?>"> Applicant's request: <strong><?= money($reqAmount) ?></strong><?= $outside($reqAmount) ? ' <span class="text-danger fs-xs">outside product limits</span>' : '' ?></label>
                                <label class="d-block fs-sm"><input type="radio" name="offer_choice" value="system"
                                    data-amount="<?= (int)$sysAmount ?>" <?= $sysAmount <= 0 || $outside($sysAmount) ? 'disabled' : '' ?>> System-calculated: <strong><?= money($sysAmount) ?></strong><?= $sysAmount > 0 && $outside($sysAmount) ? ' <span class="text-danger fs-xs">outside product limits</span>' : '' ?></label>
                                <label class="d-block fs-sm"><input type="radio" name="offer_choice" value="custom" <?= $outside($reqAmount) ? 'checked' : '' ?>> Custom amount:</label>
                                <input type="number" name="custom_amount" class="form-control form-control-sm mt-1" min="<?= (int)$offerMin ?>" <?= $offerMax > 0 ? 'max="' . (int)$offerMax . '"' : '' ?> step="1000"
                                       placeholder="e.g. 300000" style="max-width:220px">
                            </div>
                            <div class="fs-xs text-muted mb-3">
                                The client sees this offer in the app and accepts or rejects it. If you offer a different amount
                                and the client rejects it, the loan goes to the accountant at the amount they asked for,
                                capped at their loan limit (and within the product limits). A processing fee of
                                <?= money($product ? $product['processing_fee'] : (!empty($loan['loan_product_id']) ? (float)($loan['processing_fee'] ?? 0) : loan_processing_fee($conn))) ?> is taken from the payout; repayments are on the full amount.
                            </div>

                            <?php if ($ninDone): ?>
                                <div class="fs-sm mb-3 text-success"><i class="fas fa-id-card"></i>
                                    NIN <?= h($loan['assess_nin'] ?? '') ?> verified <?= h(date('j M Y', strtotime((string)$loan['assess_nin_verified_at']))) ?><?= !empty($loan['assess_nin_ref']) ? ' (ref ' . h($loan['assess_nin_ref']) . ')' : '' ?>.
                                </div>
                            <?php else: ?>
                                <div class="mb-3 p-2" style="background:#fff8e6;border-radius:8px">
                                    <label class="fs-sm d-block"><input type="checkbox" name="nin_verified" value="1" required>
                                        I checked NIN <strong><?= h($loan['assess_nin'] ?? '-') ?></strong> on Laboremus STREAMLINE Flex and it matches this applicant.</label>
                                    <input type="text" name="nin_reference" class="form-control form-control-sm mt-1" maxlength="100"
                                           placeholder="Check reference (optional)" style="max-width:260px">
                                    <div class="fs-xs text-muted mt-1">Each check costs UGX 1,000. It is only needed once per client.</div>
                                </div>
                            <?php endif; ?>
                            <?php endif; ?>

                            <label class="form-label fs-sm">Reviewer comments (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="3"
                                      placeholder="Any notes for the audit trail..."></textarea>

                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-success btn-sm"
                                        onclick="return confirm('<?= $clientType === 'customer' ? 'Send this offer to the applicant?' : 'Approve this loan application?' ?>')">
                                    <?= $clientType === 'customer' ? 'Send Offer' : 'Confirm Approval' ?>
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="review-tab-content d-none" data-tab-content="reject-<?= $loanId ?>">
                        <form method="POST" action="review_loan_action.php"
                              onsubmit="return this.reason.value.trim().length > 0 || (alert('A rejection reason is required.') && false);">
                            <input type="hidden" name="csrf_token" value="<?= h($reviewCsrf) ?>">
                            <input type="hidden" name="id" value="<?= $loanId ?>">
                            <input type="hidden" name="action" value="reject">

                            <label class="form-label fs-sm">Reason for rejection <span class="text-danger">*</span></label>
                            <textarea name="reason" class="form-control mb-3" rows="2" required
                                      placeholder="Visible to the applicant and the assigned loan officer"></textarea>

                            <label class="form-label fs-sm">Additional comments (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="2"
                                      placeholder="Internal note for the audit trail"></textarea>

                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-danger btn-sm">Confirm Rejection</button>
                            </div>
                        </form>
                    </div>

                    <div class="review-tab-content d-none" data-tab-content="info-<?= $loanId ?>">
                        <form method="POST" action="review_loan_action.php"
                              onsubmit="return this.info_details.value.trim().length > 0 || (alert('Please describe what information is needed.') && false);">
                            <input type="hidden" name="csrf_token" value="<?= h($reviewCsrf) ?>">
                            <input type="hidden" name="id" value="<?= $loanId ?>">
                            <input type="hidden" name="action" value="request_info">

                            <label class="form-label fs-sm">What's needed from the applicant? <span class="text-danger">*</span></label>
                            <textarea name="info_details" class="form-control mb-3" rows="3" required
                                      placeholder="e.g. proof of income, updated NIN, collateral documents..."></textarea>
                            <div class="fs-xs text-muted mb-3" style="margin-top:-.6rem">
                                The loan stays pending. The applicant is emailed this text and can edit the application
                                and attach the files from their account; the officer can help them.
                            </div>

                            <label class="form-label fs-sm">Assign to loan officer <span class="text-danger">*</span></label>
                            <select name="officer_id" class="form-select mb-3" required>
                                <option value="">Select a loan officer...</option>
                                <?php foreach ($loanOfficers as $officer): ?>
                                    <option value="<?= (int)$officer['id'] ?>">
                                        <?= h(trim($officer['fname'] . ' ' . $officer['lname'])) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (empty($loanOfficers)): ?>
                                <div class="text-danger fs-xs mb-3">No loan officers found. Add a user with role = 2 first.</div>
                            <?php endif; ?>

                            <label class="form-label fs-sm">Notes for the officer (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="2"
                                      placeholder="Any extra context for the audit trail"></textarea>

                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-info btn-sm">Send Request</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <a href="view_loan.php?id=<?= urlencode((string)$loanId) ?>" class="btn btn-ghost"><i class="fas fa-eye"></i> Full loan details</a>
            <button type="button" class="btn btn-secondary" data-review-close>Close</button>
        </div>
    </div>
</div>
        <?php $reviewModals[] = ob_get_clean(); ?>
        <?php endif; ?>

    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?= implode('', $reviewModals) ?>
    <?php /* After the review modals so it opens on top of one. */ ?>
    <?= implode('', $aiModals) ?>

    <?php if ($totalPages > 1): ?>
        <?php
        $windowStart = max(1, $page - 2);
        $windowEnd = min($totalPages, $page + 2);
        ?>
        <nav class="mt-4 mb-3" aria-label="Pending loans pagination">
            <ul class="pagination pagination-sm justify-content-center flex-wrap">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= $page > 1 ? h(paginationUrl($page - 1, $search, $typeFilter, $perPage)) : '#' ?>" aria-label="Previous">
                        <i class="fas fa-chevron-left"></i>
                    </a>
                </li>

                <?php if ($windowStart > 1): ?>
                    <li class="page-item">
                        <a class="page-link" href="<?= h(paginationUrl(1, $search, $typeFilter, $perPage)) ?>">1</a>
                    </li>
                    <?php if ($windowStart > 2): ?>
                        <li class="page-item disabled"><span class="page-link">...</span></li>
                    <?php endif; ?>
                <?php endif; ?>

                <?php for ($i = $windowStart; $i <= $windowEnd; $i++): ?>
                    <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                        <a class="page-link" href="<?= h(paginationUrl($i, $search, $typeFilter, $perPage)) ?>">
                            <?= $i ?>
                        </a>
                    </li>
                <?php endfor; ?>

                <?php if ($windowEnd < $totalPages): ?>
                    <?php if ($windowEnd < $totalPages - 1): ?>
                        <li class="page-item disabled"><span class="page-link">...</span></li>
                    <?php endif; ?>
                    <li class="page-item">
                        <a class="page-link" href="<?= h(paginationUrl($totalPages, $search, $typeFilter, $perPage)) ?>">
                            <?= $totalPages ?>
                        </a>
                    </li>
                <?php endif; ?>

                <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= $page < $totalPages ? h(paginationUrl($page + 1, $search, $typeFilter, $perPage)) : '#' ?>" aria-label="Next">
                        <i class="fas fa-chevron-right"></i>
                    </a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>

<?php endif; ?>

<script>
document.querySelectorAll('.offer-form input[name="custom_amount"]').forEach(input => {
    input.addEventListener('input', () => {
        const radio = input.form.querySelector('input[name="offer_choice"][value="custom"]');
        if (radio) radio.checked = true;
    });
});
function openReviewModal(id) {
    var modal = document.getElementById(id);
    if (!modal) return;
    if (window.Modal) { Modal.open(id); } else { modal.classList.add('open'); }
    modal.setAttribute('aria-hidden', 'false');
}
function closeReviewModal(id) {
    var modal = document.getElementById(id);
    if (!modal) return;
    if (window.Modal) { Modal.close(id); } else { modal.classList.remove('open'); }
    modal.setAttribute('aria-hidden', 'true');
}
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    // Close only the top one, e.g. the AI explanation opened over a review.
    var open = document.querySelectorAll('.review-modal.open');
    if (open.length) closeReviewModal(open[open.length - 1].id);
});
document.addEventListener('click', function (e) {
    var openBtn = e.target.closest('[data-review-open]');
    if (openBtn) {
        openReviewModal(openBtn.getAttribute('data-review-open'));
        return;
    }
    var openModal = e.target.closest('.review-modal');
    if (openModal && (e.target === openModal || e.target.closest('[data-review-close]'))) {
        closeReviewModal(openModal.id);
        return;
    }

    var tabBtn = e.target.closest('.review-tab-btn');
    if (tabBtn) {
        var panelRoot = tabBtn.closest('.review-panel');
        if (!panelRoot) {
            return;
        }

        panelRoot.querySelectorAll('.review-tab-btn').forEach(function (btn) {
            btn.classList.remove('active');
        });
        tabBtn.classList.add('active');

        panelRoot.querySelectorAll('.review-tab-content').forEach(function (content) {
            content.classList.add('d-none');
        });

        var target = tabBtn.getAttribute('data-tab');
        var activeContent = panelRoot.querySelector('[data-tab-content="' + target + '"]');
        if (activeContent) {
            activeContent.classList.remove('d-none');
        }
    }
});

document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('bulkLoanForm');
    if (!form) return;
    const checks = Array.from(document.querySelectorAll('.loan-row-check'));
    const selectAll = document.getElementById('selectAllLoans');
    const clear = document.getElementById('clearLoanSelection');
    const counter = document.getElementById('loanSelectionCount');
    const action = document.getElementById('bulkLoanAction');
    const submit = document.getElementById('submitBulkLoans');
    const fields = document.getElementById('bulkLoanFields');
    function updateSelection() {
        const count = checks.filter(x => x.checked).length;
        counter.textContent = `${count} selected`;
        selectAll.checked = checks.length > 0 && count === checks.length;
        selectAll.indeterminate = count > 0 && count < checks.length;
        checks.forEach(x => x.closest('tr')?.classList.toggle('selected-loan', x.checked));
        submit.disabled = count === 0 || action.value === '';
    }
    function updateAction() {
        const val = action.value;
        const enabled = {reason: val === 'reject', info: val === 'request_info', officer: val === 'request_info', delete_reason: val === 'delete', nin: val === 'approve'};
        fields.hidden = !val;
        Object.entries(enabled).forEach(([name, active]) => {
            const group = fields.querySelector(`[data-bulk-field="${name}"]`);
            if (!group) return;
            group.hidden = !active;
            group.querySelectorAll('textarea,select,input').forEach(control => {
                control.disabled = !active;
                control.required = active && name !== 'nin';
            });
        });
        updateSelection();
    }
    checks.forEach(x => x.addEventListener('change', updateSelection));
    selectAll.addEventListener('change', () => { checks.forEach(x => x.checked = selectAll.checked); updateSelection(); });
    clear.addEventListener('click', () => { checks.forEach(x => x.checked = false); updateSelection(); });
    action.addEventListener('change', updateAction);
    form.addEventListener('submit', e => {
        if (form.dataset.bulkOk === '1') { delete form.dataset.bulkOk; return; }
        e.preventDefault();
        const count = checks.filter(x => x.checked).length;
        if (!count || !action.value) { Popup.alert('Select at least one loan and an action.'); return; }
        const labels = {approve:'approve',reject:'reject',request_info:'request additional information for',delete:'soft-delete'};
        Popup.confirm(`Are you sure you want to ${labels[action.value]} ${count} selected loan(s)?`).then(ok => {
            if (!ok) return;
            form.dataset.bulkOk = '1';
            form.requestSubmit ? form.requestSubmit() : form.submit();
        });
    });
    updateAction();
});
</script>

<?php require "footer.php"; ?>
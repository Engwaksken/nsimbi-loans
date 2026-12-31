<?php
declare(strict_types=1);

$phead = 'Loan Disbursement';
require "nav-head.php";
require "services_check.php";
require_once __DIR__ . "/loan_audit.php";
require_once dirname(__DIR__) . '/includes/roles.php';
require_once __DIR__ . "/../includes/loan_offers.php";
require_once __DIR__ . "/../includes/loan_workflow.php";
require_once __DIR__ . "/../includes/payout_check.php";
loan_offers_ensure_schema($conn);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !$conn instanceof mysqli) {
    page_error(500, '', 'Database connection not established.');
}

// Accountants (role 6), admins (role 1) and Esther Kayondo disburse funds. Role 5 is startups.
$currentRole   = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;
$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$isAccountant  = role_can_disburse($conn, $currentRole, $currentUserId);

if (!$isAccountant) {
    page_error(403, 'This page is for accountants, admins and Esther Kayondo only.');
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)($value ?? 0));
}

/** The queries below join the user table; a startup's client_id is not a user id. */
function withStartupName(mysqli $conn, array $row): array
{
    if (empty($row['organisation_id']) && strtolower(trim((string)($row['client_type'] ?? ''))) === 'startup') {
        $borrower = loan_borrower($conn, $row);
        $row['client_fname'] = $borrower['name'];
        $row['client_lname'] = '';
        $row['client_email'] = $borrower['email'];
    }
    return $row;
}

function methodLabel(?string $method): string
{
    return match ($method) {
        'cash'          => 'Cash',
        'bank_transfer' => 'Bank Transfer',
        'mobile_money'  => 'Mobile Money',
        default         => $method !== null && $method !== '' ? ucfirst($method) : 'N/A',
    };
}

// --------------------------------------------------------------
// Loans approved by a reviewer, awaiting disbursement
// --------------------------------------------------------------
$pendingSql = "
    SELECT
        l.*,
        COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname,
        COALESCE(NULLIF(u.lname, ''), '') AS client_lname,
        COALESCE(org.email, u.email) AS client_email
    FROM loan l
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = l.client_id AND l.organisation_id IS NULL
    WHERE l.status = 'APPROVED'
    ORDER BY l.id DESC
";
$pendingResult = $conn->query($pendingSql);
$pendingLoans = [];
if ($pendingResult) {
    while ($row = $pendingResult->fetch_assoc()) {
        $pendingLoans[] = withStartupName($conn, $row);
    }
}

$auditTrailByLoan = getLoanAuditTrailBulk($conn, array_column($pendingLoans, 'id'));

// --------------------------------------------------------------
// Top-ups approved by a reviewer, awaiting disbursement
// --------------------------------------------------------------
$pendingTopupSql = "
    SELECT
        t.*,
        l.amount AS current_amount,
        l.loan_balance AS current_balance,
        l.due_date AS current_due_date,
        COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname,
        COALESCE(NULLIF(u.lname, ''), '') AS client_lname,
        COALESCE(org.email, u.email) AS client_email
    FROM loan_topup_requests t
    INNER JOIN loan l ON l.id = t.loan_id
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = t.client_id AND l.organisation_id IS NULL
    WHERE t.status = 'APPROVED'
    ORDER BY t.id DESC
";
$pendingTopupResult = $conn->query($pendingTopupSql);
$pendingTopups = [];
if ($pendingTopupResult) {
    while ($row = $pendingTopupResult->fetch_assoc()) {
        $pendingTopups[] = withStartupName($conn, $row);
    }
}

$auditTrailByTopup = getTopupAuditTrailBulk($conn, array_column($pendingTopups, 'id'));

// --------------------------------------------------------------
// Recently disbursed loans (for voucher lookup / reference), or every paid-out
// loan matching the search, so an old payout date can be corrected too
// --------------------------------------------------------------
$payoutDateCsrf = $_SESSION['payout_date_csrf'] ??= bin2hex(random_bytes(32));
$paidSearch = mb_substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 100);
[$paidMatch, $paidValues] = payout_search_sql($conn, $paidSearch);
$paidStatuses = "'" . implode("','", PAYOUT_DATE_STATUSES) . "'";
$recentSql = "
    SELECT
        l.*,
        COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname,
        COALESCE(NULLIF(u.lname, ''), '') AS client_lname
    FROM loan l
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = l.client_id AND l.organisation_id IS NULL
    WHERE UPPER(TRIM(l.status)) IN ({$paidStatuses}) AND l.disbursed_at IS NOT NULL AND {$paidMatch}
    ORDER BY l.disbursed_at DESC
    LIMIT " . ($paidSearch !== '' ? 100 : 25);
$recentStmt = $conn->prepare($recentSql);
if ($paidValues) {
    $recentStmt->bind_param(str_repeat('s', count($paidValues)), ...$paidValues);
}
$recentStmt->execute();
$recentResult = $recentStmt->get_result();
$recentLoans = [];
if ($recentResult) {
    while ($row = $recentResult->fetch_assoc()) {
        $recentLoans[] = withStartupName($conn, $row);
    }
}

// --------------------------------------------------------------
// Recently disbursed top-ups, or every one on a loan matching the search
// --------------------------------------------------------------
$recentTopupSql = "
    SELECT
        t.*,
        l.due_date AS loan_due_date,
        COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname,
        COALESCE(NULLIF(u.lname, ''), '') AS client_lname
    FROM loan_topup_requests t
    LEFT JOIN loan l ON l.id = t.loan_id
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = t.client_id AND l.organisation_id IS NULL
    WHERE t.status = 'DISBURSED' AND t.disbursed_at IS NOT NULL AND {$paidMatch}
    ORDER BY t.disbursed_at DESC
    LIMIT " . ($paidSearch !== '' ? 100 : 25);
$recentTopupStmt = $conn->prepare($recentTopupSql);
if ($paidValues) {
    $recentTopupStmt->bind_param(str_repeat('s', count($paidValues)), ...$paidValues);
}
$recentTopupStmt->execute();
$recentTopupResult = $recentTopupStmt->get_result();
$recentTopups = [];
if ($recentTopupResult) {
    while ($row = $recentTopupResult->fetch_assoc()) {
        $recentTopups[] = withStartupName($conn, $row);
    }
}

$stats = ['count' => 0, 'amount' => 0];
foreach ($pendingLoans as $loan) {
    $stats['count']++;
    $stats['amount'] += (float)($loan['amount'] ?? 0);
}

$topupStats = ['count' => 0, 'amount' => 0];
foreach ($pendingTopups as $topup) {
    $topupStats['count']++;
    $topupStats['amount'] += (float)($topup['amount'] ?? 0);
}
?>


<div class="pg-disbursement">
<div class="page-header mb-4">
    <div class="title">Loan Disbursement</div>
    <div class="sub">
        <?= number_format($stats['count']) ?> new loan<?= $stats['count'] === 1 ? '' : 's' ?>
        and <?= number_format($topupStats['count']) ?> top-up<?= $topupStats['count'] === 1 ? '' : 's' ?> awaiting disbursement
    </div>
</div>

<div class="stats-grid" style="grid-template-columns: repeat(4, minmax(0, 1fr));">
    <div class="stat-card border-teal-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">New Loans Awaiting</div>
                <div class="stat-value"><?= number_format($stats['count']) ?></div>
            </div>
            <div class="stat-icon bg-teal"><i class="fas fa-hand-holding-dollar"></i></div>
        </div>
    </div>

    <div class="stat-card border-primary-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">New Loan Amount</div>
                <div class="stat-value"><?= money($stats['amount']) ?></div>
            </div>
            <div class="stat-icon bg-primary"><i class="fas fa-coins"></i></div>
        </div>
    </div>

    <div class="stat-card" style="border:0;border-radius:16px;background:#fff;box-shadow:0 6px 20px rgba(15,23,42,.06);position:relative;overflow:hidden;">
        <div style="content:'';position:absolute;left:0;top:0;width:5px;height:100%;background:#7e22ce;"></div>
        <div class="stat-flex">
            <div>
                <div class="stat-label">Top-Ups Awaiting</div>
                <div class="stat-value"><?= number_format($topupStats['count']) ?></div>
            </div>
            <div class="stat-icon" style="background:#7e22ce;"><i class="fas fa-layer-group"></i></div>
        </div>
    </div>

    <div class="stat-card" style="border:0;border-radius:16px;background:#fff;box-shadow:0 6px 20px rgba(15,23,42,.06);position:relative;overflow:hidden;">
        <div style="content:'';position:absolute;left:0;top:0;width:5px;height:100%;background:#7e22ce;"></div>
        <div class="stat-flex">
            <div>
                <div class="stat-label">Top-Up Amount</div>
                <div class="stat-value"><?= money($topupStats['amount']) ?></div>
            </div>
            <div class="stat-icon" style="background:#7e22ce;"><i class="fas fa-coins"></i></div>
        </div>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/yo_payments.php'; if (yo_enabled($conn)): ?>
    <div class="alert alert-info"><i class="fas fa-mobile-alt me-1"></i> Yo! Payments is on: send approved loans and top-ups to mobile money from
        <a href="yo_payouts.php">Loans &gt; Yo Payments</a>. Record a payout here only for cash or bank transfers.</div>
<?php endif; ?>
<h5 class="mb-3">New Loans - Ready to Disburse</h5>

<?php if (empty($pendingLoans)): ?>

    <div class="card">
        <div class="card-body">
            <div class="empty-state">
                <i class="fas fa-check-circle" style="color:var(--secondary);opacity:.5"></i>
                <h3>All caught up!</h3>
                <p>No approved loans are waiting on disbursement.</p>
            </div>
        </div>
    </div>

<?php else: ?>

    <?php foreach ($pendingLoans as $loan): ?>
        <?php
        $loanId = (int)$loan['id'];
        $clientName = trim((string)($loan['client_fname'] ?? '') . ' ' . (string)($loan['client_lname'] ?? ''));
        $clientName = $clientName !== '' ? $clientName : ('Client #' . (int)$loan['client_id']);
        $initials = strtoupper(substr($clientName, 0, 1));
        $appliedDate = !empty($loan['datetime']) ? date('M j, Y', strtotime((string)$loan['datetime'])) : 'N/A';
        $trail = $auditTrailByLoan[$loanId] ?? [];

        $approvedEntry = null;
        foreach ($trail as $entry) {
            if ($entry['action'] === 'approved') {
                $approvedEntry = $entry;
                break;
            }
        }
        ?>

        <div class="disb-card" id="loan-<?= $loanId ?>">
            <div class="disb-card-top">
                <div class="d-flex align-center gap-3">
                    <div class="cell-av"><?= h($initials ?: 'U') ?></div>
                    <div>
                        <div style="font-weight:700"><?= h($clientName) ?></div>
                        <div class="fs-sm text-muted">Loan #<?= $loanId ?> | Applied <?= h($appliedDate) ?></div>
                        <div class="mt-1">
                            <span class="badge badge-teal">APPROVED - PENDING DISBURSEMENT</span>
                            <span class="badge badge-secondary">Interest: <?= h((string)($loan['interest_rate'] ?? '')) ?>%</span>
                        </div>
                    </div>
                </div>

                <div class="disb-meta">
                    <?php
                    $disbFee = $loan['processing_fee'] !== null ? (float)$loan['processing_fee'] : 0.0;
                    $disbNet = $loan['net_disbursement'] !== null ? (float)$loan['net_disbursement'] : (float)($loan['amount'] ?? 0) - $disbFee;
                    ?>
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Approved</div>
                        <div style="font-weight:800;color:var(--primary)"><?= money($loan['amount'] ?? 0) ?></div>
                    </div>
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Send to client</div>
                        <div style="font-weight:800;color:#0d9488"><?= money($disbNet) ?></div>
                        <?php if ($disbFee > 0): ?>
                            <div class="fs-xs text-muted">after <?= money($disbFee) ?> processing fee</div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Loan Period</div>
                        <div class="fs-sm text-muted"><?= h(loan_term_label((int)($loan['loan_period'] ?? 0), (string)($loan['loan_period_unit'] ?? 'month'))) ?></div>
                    </div>
                </div>
            </div>

            <?php if ($approvedEntry): ?>
                <div class="fs-xs text-muted mt-2">
                    Approved by <?= h(trim(($approvedEntry['fname'] ?? '') . ' ' . ($approvedEntry['lname'] ?? '')) ?: 'reviewer') ?>
                    on <?= h(date('M j, Y g:i A', strtotime((string)$approvedEntry['created_at']))) ?>
                    <?php if (!empty($approvedEntry['comments'])): ?>
                        - "<?= h($approvedEntry['comments']) ?>"
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="d-flex gap-2 flex-wrap mt-3">
                <a href="view_loan.php?id=<?= $loanId ?>" class="btn btn-ghost btn-sm">
                    <i class="fas fa-eye"></i> View
                </a>
                <button type="button" class="btn btn-teal btn-sm disb-toggle-btn"
                        style="background:#0d9488;color:#fff;"
                        data-panel="disbPanel-<?= $loanId ?>" aria-expanded="false">
                    <i class="fas fa-hand-holding-dollar"></i> Disburse Funds
                </button>
            </div>

            <div id="disbPanel-<?= $loanId ?>" class="disb-panel d-none">
                <form method="POST" action="disbursement_action.php">
                    <input type="hidden" name="id" value="<?= $loanId ?>">

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fs-sm" for="paidOn-<?= $loanId ?>">Date paid out <span class="text-danger">*</span></label>
                            <input type="date" name="paid_on" id="paidOn-<?= $loanId ?>" class="form-control" required
                                   value="<?= payout_today() ?>" max="<?= payout_today() ?>">
                            <div class="form-help">The loan period starts on this date.</div>
                        </div>
                        <div class="col-md-8">
                            <label class="check-line mt-4"><input type="checkbox" name="entered_late" value="1"> The loan was entered here after it was paid out</label>
                            <div class="form-help">Tick this when the date is before the loan was requested.</div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Disbursement method <span class="text-danger">*</span></label>
                            <select name="method" class="form-select" required>
                                <option value="">Select...</option>
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="mobile_money">Mobile Money</option>
                                <option value="cash">Cash</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Reference # (optional)</label>
                            <input type="text" name="reference" class="form-control"
                                   placeholder="Auto-generated if left blank">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Notes (optional)</label>
                            <input type="text" name="notes" class="form-control" placeholder="Any context for the audit trail">
                        </div>
                    </div>

                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" class="btn btn-sm text-white" style="background:#0d9488;"
                                onclick="return confirm('Confirm you are disbursing UGX <?= (int)($loan['amount'] ?? 0) ?> for loan #<?= $loanId ?>?')">
                            Confirm Disbursement
                        </button>
                    </div>
                </form>
            </div>
        </div>

    <?php endforeach; ?>

<?php endif; ?>

<h5 class="mt-4 mb-3">Top-Ups - Ready to Disburse</h5>

<?php if (empty($pendingTopups)): ?>

    <div class="card mb-4">
        <div class="card-body">
            <div class="empty-state">
                <i class="fas fa-check-circle" style="color:var(--secondary);opacity:.5"></i>
                <h3>No top-ups waiting</h3>
                <p>Approved top-up requests will appear here.</p>
            </div>
        </div>
    </div>

<?php else: ?>

    <?php foreach ($pendingTopups as $topup): ?>
        <?php
        $topupId = (int)$topup['id'];
        $loanId = (int)$topup['loan_id'];
        $clientName = trim((string)($topup['client_fname'] ?? '') . ' ' . (string)($topup['client_lname'] ?? ''));
        $clientName = $clientName !== '' ? $clientName : ('Client #' . (int)$topup['client_id']);
        $initials = strtoupper(substr($clientName, 0, 1));
        $requestedDate = !empty($topup['created_at']) ? date('M j, Y', strtotime((string)$topup['created_at'])) : 'N/A';
        $trail = $auditTrailByTopup[$topupId] ?? [];

        $approvedEntry = null;
        foreach ($trail as $entry) {
            if ($entry['action'] === 'topup_approved') {
                $approvedEntry = $entry;
                break;
            }
        }
        ?>

        <div class="disb-card topup-card">
            <div class="disb-card-top">
                <div class="d-flex align-center gap-3">
                    <div class="cell-av" style="background:#7e22ce;"><?= h($initials ?: 'U') ?></div>
                    <div>
                        <div style="font-weight:700"><?= h($clientName) ?></div>
                        <div class="fs-sm text-muted">Top-up on Loan #<?= $loanId ?> | Requested <?= h($requestedDate) ?></div>
                        <div class="mt-1">
                            <span class="badge badge-teal" style="background:#f3e8ff;color:#7e22ce;">APPROVED TOP-UP</span>
                        </div>
                    </div>
                </div>

                <div class="disb-meta">
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Top-Up Amount</div>
                        <div style="font-weight:800;color:var(--primary)"><?= money($topup['amount'] ?? 0) ?></div>
                    </div>
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Extra Period</div>
                        <div class="fs-sm text-muted"><?= (int)($topup['loan_period'] ?? 0) ?> month(s)</div>
                    </div>
                    <div>
                        <div class="fs-xs text-muted" style="text-transform:uppercase;letter-spacing:.06em">Current Balance</div>
                        <div class="fs-sm text-muted"><?= money($topup['current_balance'] ?? 0) ?></div>
                    </div>
                </div>
            </div>

            <?php if ($approvedEntry): ?>
                <div class="fs-xs text-muted mt-2">
                    Approved by <?= h(trim(($approvedEntry['fname'] ?? '') . ' ' . ($approvedEntry['lname'] ?? '')) ?: 'reviewer') ?>
                    on <?= h(date('M j, Y g:i A', strtotime((string)$approvedEntry['created_at']))) ?>
                    <?php if (!empty($approvedEntry['comments'])): ?>
                        - "<?= h($approvedEntry['comments']) ?>"
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="d-flex gap-2 flex-wrap mt-3">
                <a href="view_loan.php?id=<?= $loanId ?>" class="btn btn-ghost btn-sm">
                    <i class="fas fa-eye"></i> View Loan
                </a>
                <button type="button" class="btn btn-sm disb-toggle-btn"
                        style="background:#7e22ce;color:#fff;"
                        data-panel="topupDisbPanel-<?= $topupId ?>" aria-expanded="false">
                    <i class="fas fa-hand-holding-dollar"></i> Disburse Top-Up
                </button>
            </div>

            <div id="topupDisbPanel-<?= $topupId ?>" class="disb-panel d-none">
                <form method="POST" action="disbursement_topup_action.php">
                    <input type="hidden" name="topup_id" value="<?= $topupId ?>">

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fs-sm" for="topupPaidOn-<?= $topupId ?>">Date paid out <span class="text-danger">*</span></label>
                            <input type="date" name="paid_on" id="topupPaidOn-<?= $topupId ?>" class="form-control" required
                                   value="<?= payout_today() ?>" max="<?= payout_today() ?>">
                            <div class="form-help">The due date moves on from the loan's current one, not from this date.</div>
                        </div>
                        <div class="col-md-8">
                            <label class="check-line mt-4"><input type="checkbox" name="entered_late" value="1"> The top-up was entered here after it was paid out</label>
                            <div class="form-help">Tick this when the date is before the top-up was requested.</div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Disbursement method <span class="text-danger">*</span></label>
                            <select name="method" class="form-select" required>
                                <option value="">Select...</option>
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="mobile_money">Mobile Money</option>
                                <option value="cash">Cash</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Reference # (optional)</label>
                            <input type="text" name="reference" class="form-control" placeholder="Auto-generated if left blank">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-sm">Notes (optional)</label>
                            <input type="text" name="notes" class="form-control" placeholder="Any context for the audit trail">
                        </div>
                    </div>

                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" class="btn btn-sm text-white" style="background:#7e22ce;"
                                onclick="return confirm('Confirm you are disbursing a UGX <?= (int)($topup['amount'] ?? 0) ?> top-up for loan #<?= $loanId ?>?')">
                            Confirm Disbursement
                        </button>
                    </div>
                </form>
            </div>
        </div>

    <?php endforeach; ?>

<?php endif; ?>

<div class="d-flex align-center justify-between flex-wrap gap-3 mt-4 mb-3" id="paidLoans">
    <h5><?= $paidSearch !== '' ? 'Paid-Out Loans Found' : 'New Loans Recently Disbursed' ?></h5>
    <form method="get" action="disbursement.php#paidLoans" class="d-flex gap-2 align-center flex-wrap" role="search">
        <input type="search" name="q" class="form-control" value="<?= h($paidSearch) ?>" maxlength="100" style="width:260px"
               placeholder="Loan no., name, business, phone..." aria-label="Search paid-out loans and top-ups">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Search</button>
        <?php if ($paidSearch !== ''): ?><a class="btn btn-ghost btn-sm" href="disbursement.php#paidLoans">Clear</a><?php endif; ?>
    </form>
</div>

<?php if (empty($recentLoans)): ?>
    <p class="text-muted fs-sm"><?php if ($paidSearch !== ''): ?>No recorded payout matches. If none was recorded yet, answer for it on <a href="payout_check.php?q=<?= h(rawurlencode($paidSearch)) ?>">Payouts to Check</a>.<?php else: ?>No disbursements recorded yet.<?php endif; ?></p>
<?php else: ?>
    <div class="card">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Loan #</th>
                        <th>Client</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Disbursed</th>
                        <th>Voucher</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentLoans as $loan): ?>
                        <?php
                        $clientName = trim((string)($loan['client_fname'] ?? '') . ' ' . (string)($loan['client_lname'] ?? ''));
                        $clientName = $clientName !== '' ? $clientName : ('Client #' . (int)$loan['client_id']);
                        $disbursedWhen = !empty($loan['disbursed_at']) ? date('M j, Y g:i A', strtotime((string)$loan['disbursed_at'])) : 'N/A';
                        ?>
                        <tr>
                            <td>#<?= (int)$loan['id'] ?></td>
                            <td><?= h($clientName) ?></td>
                            <td><?= money($loan['amount'] ?? 0) ?></td>
                            <td><?= h(methodLabel($loan['disbursement_method'] ?? null)) ?></td>
                            <td><?= h($loan['disbursement_reference'] ?? '') ?></td>
                            <td><?= h($disbursedWhen) ?></td>
                            <td>
                                <a href="disbursement_pdf.php?id=<?= (int)$loan['id'] ?>" target="_blank"
                                   class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-file-pdf"></i> PDF
                                </a>
                                <button type="button" class="btn btn-sm btn-ghost js-payout-date" data-loan="<?= (int)$loan['id'] ?>"
                                        data-for="Loan #<?= (int)$loan['id'] ?> - <?= h($clientName) ?>"
                                        data-date="<?= h(substr((string)$loan['disbursed_at'], 0, 10)) ?>"
                                        data-requested="<?= h(substr((string)($loan['datetime'] ?? ''), 0, 10)) ?>"
                                        data-due="<?= h(substr((string)($loan['due_date'] ?? ''), 0, 10)) ?>"
                                        data-running="<?= in_array(strtoupper(trim((string)$loan['status'])), ['CLEARED', 'PAID', 'COMPLETED'], true) ? '' : '1' ?>">
                                    <i class="fas fa-calendar-alt"></i> Correct date
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<h5 class="mt-4 mb-3"><?= $paidSearch !== '' ? 'Paid-Out Top-Ups Found' : 'Top-Ups Recently Disbursed' ?></h5>

<?php if (empty($recentTopups)): ?>
    <p class="text-muted fs-sm"><?= $paidSearch !== '' ? 'No paid-out top-up matches.' : 'No top-up disbursements recorded yet.' ?></p>
<?php else: ?>
    <div class="card">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Loan #</th>
                        <th>Client</th>
                        <th>Top-Up Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Disbursed</th>
                        <th>Voucher</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentTopups as $topup): ?>
                        <?php
                        $clientName = trim((string)($topup['client_fname'] ?? '') . ' ' . (string)($topup['client_lname'] ?? ''));
                        $clientName = $clientName !== '' ? $clientName : ('Client #' . (int)$topup['client_id']);
                        $disbursedWhen = !empty($topup['disbursed_at']) ? date('M j, Y g:i A', strtotime((string)$topup['disbursed_at'])) : 'N/A';
                        ?>
                        <tr>
                            <td>#<?= (int)$topup['loan_id'] ?></td>
                            <td><?= h($clientName) ?></td>
                            <td><?= money($topup['amount'] ?? 0) ?></td>
                            <td><?= h(methodLabel($topup['disbursement_method'] ?? null)) ?></td>
                            <td><?= h($topup['disbursement_reference'] ?? '') ?></td>
                            <td><?= h($disbursedWhen) ?></td>
                            <td>
                                <a href="topup_disbursement_pdf.php?id=<?= (int)$topup['id'] ?>" target="_blank"
                                   class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-file-pdf"></i> PDF
                                </a>
                                <button type="button" class="btn btn-sm btn-ghost js-payout-date" data-topup="<?= (int)$topup['id'] ?>" data-loan="<?= (int)$topup['loan_id'] ?>"
                                        data-for="Top-up of <?= money($topup['amount'] ?? 0) ?> on loan #<?= (int)$topup['loan_id'] ?> - <?= h($clientName) ?>"
                                        data-date="<?= h(substr((string)$topup['disbursed_at'], 0, 10)) ?>"
                                        data-requested="<?= h(substr((string)($topup['created_at'] ?? ''), 0, 10)) ?>"
                                        data-due="<?= h(substr((string)($topup['loan_due_date'] ?? ''), 0, 10)) ?>" data-running="">
                                    <i class="fas fa-calendar-alt"></i> Correct date
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

</div>

<div class="modal-overlay" id="payoutDateModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="payoutDateTitle">
        <form method="post" class="ajax-form" action="includes/payout-date.php">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-calendar-alt"></i></div><span class="modal-title-text" id="payoutDateTitle">Correct payout date</span></div>
                <button type="button" class="modal-close" data-pd-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($payoutDateCsrf) ?>">
                <input type="hidden" name="loan_id">
                <input type="hidden" name="topup_id">
                <input type="hidden" name="was">
                <p class="fw-600" id="pdFor"></p>
                <div class="detail-grid mb-4">
                    <div class="detail-item"><div class="lbl">Requested</div><div class="val" id="pdRequested"></div></div>
                    <div class="detail-item"><div class="lbl">Loan due date</div><div class="val" id="pdDue"></div></div>
                </div>
                <div class="form-group"><label class="form-label" for="pdDate">Date paid out</label>
                    <input class="form-control" id="pdDate" type="date" name="date" max="<?= payout_today() ?>" required>
                    <label class="check-line mt-2"><input type="checkbox" name="entered_late" value="1"> <span>The <span id="pdWhat">loan</span> was entered here after it was paid out</span></label>
                    <div class="form-help">Tick this when the date is before the request date.</div></div>
                <?php if ($currentRole === 1): ?>
                <div class="form-group" id="pdMoveBox"><label class="check-line"><input type="checkbox" name="move_due" value="1"> Also move the due date</label>
                    <div class="form-help">Due date becomes the new payout date plus the loan period. If that has passed, the loan becomes overdue and late penalties can be charged.</div></div>
                <?php endif; ?>
                <div class="form-group"><label class="form-label" for="pdReason">Reason</label>
                    <textarea class="form-control" id="pdReason" name="reason" rows="2" minlength="5" maxlength="500" required></textarea>
                    <div class="form-help">Kept in the loan's history. The balance stays the same and the client is not emailed.</div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-pd-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save date</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('payoutDateModal'), f = modal.querySelector('form');
    function toggle(open) {
        modal.classList.toggle('open', open);
        modal.setAttribute('aria-hidden', open ? 'false' : 'true');
        document.body.style.overflow = open ? 'hidden' : '';
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest('.js-payout-date');
        if (!b) {
            if (e.target === modal || e.target.closest('[data-pd-close]')) toggle(false);
            return;
        }
        var d = b.dataset, move = document.getElementById('pdMoveBox');
        f.reset();
        f.loan_id.value = d.loan;
        f.topup_id.value = d.topup || '';
        document.getElementById('pdWhat').textContent = d.topup ? 'top-up' : 'loan';
        f.was.value = f.date.value = d.date;
        document.getElementById('pdFor').textContent = d.for;
        document.getElementById('pdRequested').textContent = d.requested || 'N/A';
        document.getElementById('pdDue').textContent = d.due || 'N/A';
        if (move) move.hidden = !d.running;
        toggle(true);
        setTimeout(function () { f.date.focus(); }, 300);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal.classList.contains('open')) toggle(false); });
})();
document.addEventListener('click', function (e) {
    var toggleBtn = e.target.closest('.disb-toggle-btn');
    if (!toggleBtn) {
        return;
    }
    var panel = document.getElementById(toggleBtn.getAttribute('data-panel'));
    if (panel) {
        var nowHidden = panel.classList.toggle('d-none');
        toggleBtn.setAttribute('aria-expanded', nowHidden ? 'false' : 'true');
    }
});
</script>

<?php require "footer.php"; ?>
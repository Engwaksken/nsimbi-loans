<?php
declare(strict_types=1);

require "nav-head.php";
// payments.slip_path: payment slips from clients and staff Add Payment.
require_once dirname(__DIR__) . '/includes/payment_slips.php';
payment_slips_ensure_schema($conn);
require_once dirname(__DIR__) . '/includes/payment_date.php';
require_once __DIR__ . '/includes/payment_reverse_modal.php';

$phead = "LOAN PAYMENTS REPORT";

function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function money($v): string { return 'UGX ' . number_format((float)$v); }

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

$selected_month = $_GET['month'] ?? date('Y-m');
$filter_type = $_GET['filter'] ?? 'all';
$type_filter = $_GET['type'] ?? 'all';

if (!preg_match('/^\d{4}-\d{2}$/', $selected_month)) {
    $selected_month = date('Y-m');
}

$allowed_filters = ['all', 'successful', 'failed'];
$allowed_types = ['all', 'customer', 'member', 'startup', 'organisation'];

if (!in_array($filter_type, $allowed_filters, true)) $filter_type = 'all';
if (!in_array($type_filter, $allowed_types, true)) $type_filter = 'all';

$month_display = date('F Y', strtotime($selected_month . '-01'));

// Loan officers see payments on their own loans; Esther Kayondo sees every loan ('' = no restriction).
$wherePayment = "DATE_FORMAT(p.datetime, '%Y-%m') = ?" . officer_payment_sql($conn, 'l');
$paramsCustomer = [$selected_month];
$paramsMember = [$selected_month];
$paramsStartup = [$selected_month];
$typesCustomer = "s";
$typesMember = "s";
$typesStartup = "s";

if ($filter_type === 'successful') {
    $wherePayment .= " AND p.status = 'SUCCESSFUL'";
} elseif ($filter_type === 'failed') {
    $wherePayment .= " AND p.status != 'SUCCESSFUL'";
}

$customerSql = "
    SELECT 
        p.id AS payment_id,
        p.amount,
        p.status,
        p.datetime,
        p.slip_path,
        l.id AS loan_id,
        l.client_id,
        l.amount AS loan_amount,
        l.interest AS loan_interest,
        l.loan_balance,
        'customer' AS client_type,
        u.fname,
        u.lname,
        COALESCE(c.email, u.email) AS client_email,
        c.phone AS client_phone,
        c.business_name AS organization_name
    FROM payments p
    INNER JOIN loan l ON p.loan_id = l.id
    INNER JOIN customers c ON l.client_id = c.user_id AND " . loan_person_on($conn) . "
    INNER JOIN user u ON c.user_id = u.id
    WHERE {$wherePayment}
";

$memberSql = "
    SELECT 
        p.id AS payment_id,
        p.amount,
        p.status,
        p.datetime,
        p.slip_path,
        l.id AS loan_id,
        l.client_id,
        l.amount AS loan_amount,
        l.interest AS loan_interest,
        l.loan_balance,
        'member' AS client_type,
        u.fname,
        u.lname,
        COALESCE(m.work_email, u.email) AS client_email,
        m.phone AS client_phone,
        m.employer AS organization_name
    FROM payments p
    INNER JOIN loan l ON p.loan_id = l.id
    INNER JOIN members m ON l.client_id = m.user_id AND " . loan_person_on($conn) . "
    INNER JOIN user u ON m.user_id = u.id
    WHERE {$wherePayment}
";

// Startup loans: see loan_startup_on() for which id they hold.
$startupSql = "
    SELECT 
        p.id AS payment_id,
        p.amount,
        p.status,
        p.datetime,
        p.slip_path,
        l.id AS loan_id,
        l.client_id,
        l.amount AS loan_amount,
        l.interest AS loan_interest,
        l.loan_balance,
        'startup' AS client_type,
        st.ceo_name AS fname,
        '' AS lname,
        st.email AS client_email,
        st.phone AS client_phone,
        st.company_name AS organization_name
    FROM payments p
    INNER JOIN loan l ON p.loan_id = l.id
    INNER JOIN startups st ON " . loan_startup_on($conn) . "
    WHERE {$wherePayment}
";

// Organisation loans: recognised by loan.organisation_id (ids overlap user ids).
$organisationSql = "
    SELECT 
        p.id AS payment_id,
        p.amount,
        p.status,
        p.datetime,
        p.slip_path,
        l.id AS loan_id,
        l.client_id,
        l.amount AS loan_amount,
        l.interest AS loan_interest,
        l.loan_balance,
        'organisation' AS client_type,
        org.ceo_name AS fname,
        '' AS lname,
        org.email AS client_email,
        org.phone AS client_phone,
        org.company_name AS organization_name
    FROM payments p
    INNER JOIN loan l ON p.loan_id = l.id
    INNER JOIN organisations org ON l.organisation_id = org.id
    WHERE {$wherePayment}
";

if ($type_filter === 'customer') {
    $baseSql = $customerSql;
    $bindParams = $paramsCustomer;
    $bindTypes = $typesCustomer;
} elseif ($type_filter === 'member') {
    $baseSql = $memberSql;
    $bindParams = $paramsMember;
    $bindTypes = $typesMember;
} elseif ($type_filter === 'startup') {
    $baseSql = $startupSql;
    $bindParams = $paramsStartup;
    $bindTypes = $typesStartup;
} elseif ($type_filter === 'organisation') {
    $baseSql = $organisationSql;
    $bindParams = $paramsStartup;
    $bindTypes = $typesStartup;
} else {
    $baseSql = "($customerSql) UNION ALL ($memberSql) UNION ALL ($startupSql) UNION ALL ($organisationSql)";
    $bindParams = array_merge($paramsCustomer, $paramsMember, $paramsStartup, $paramsStartup);
    $bindTypes = $typesCustomer . $typesMember . $typesStartup . $typesStartup;
}

$query = "SELECT * FROM ($baseSql) x ORDER BY payment_id DESC";
$stmt = $conn->prepare($query);

if (!$stmt) {
    page_error(500, '', 'Payment query failed: ' . $conn->error);
}

$stmt->bind_param($bindTypes, ...$bindParams);
$stmt->execute();
$result = $stmt->get_result();

$payments = [];
while ($row = $result->fetch_assoc()) {
    $payments[] = $row;
}

$total_payments = count($payments);
$successful_count = 0;
$failed_count = 0;
$total_amount = 0;
$successful_amount = 0;
$failed_amount = 0;

$typeStats = [
    'customer' => ['count' => 0, 'amount' => 0],
    'member'   => ['count' => 0, 'amount' => 0],
    'startup'  => ['count' => 0, 'amount' => 0],
    'organisation' => ['count' => 0, 'amount' => 0],
];

foreach ($payments as $payment) {
    $amount = (float)($payment['amount'] ?? 0);
    $status = strtoupper((string)($payment['status'] ?? ''));
    $clientType = (string)($payment['client_type'] ?? '');

    // Totals are money received; the Failed filter adds up what it lists.
    $received = $filter_type === 'failed' || payment_is_counted($status) ? $amount : 0;
    $total_amount += $received;

    if ($status === 'SUCCESSFUL') {
        $successful_count++;
        $successful_amount += $amount;
    } else {
        $failed_count++;
        $failed_amount += $amount;
    }

    if (isset($typeStats[$clientType])) {
        $typeStats[$clientType]['count']++;
        $typeStats[$clientType]['amount'] += $received;
    }
}


$openScope = officer_payment_sql($conn, 'l');
$openLoansSql = "
    (
        SELECT 
            l.id AS loan_id,
            l.client_id,
            l.amount,
            l.interest,
            l.loan_balance,
            l.status,
            'customer' AS client_type,
            CONCAT(u.fname, ' ', u.lname) AS client_name,
            c.phone AS client_phone,
            c.business_name AS organization_name
        FROM loan l
        INNER JOIN customers c ON l.client_id = c.user_id AND " . loan_person_on($conn) . "
        INNER JOIN user u ON c.user_id = u.id
        WHERE l.status IN ('OUTSTANDING','OVERDUE','ACTIVE')
        AND COALESCE(l.loan_balance,0) > 0{$openScope}
    )
    UNION ALL
    (
        SELECT 
            l.id AS loan_id,
            l.client_id,
            l.amount,
            l.interest,
            l.loan_balance,
            l.status,
            'member' AS client_type,
            CONCAT(u.fname, ' ', u.lname) AS client_name,
            m.phone AS client_phone,
            m.employer AS organization_name
        FROM loan l
        INNER JOIN members m ON l.client_id = m.user_id AND " . loan_person_on($conn) . "
        INNER JOIN user u ON m.user_id = u.id
        WHERE l.status IN ('OUTSTANDING','OVERDUE','ACTIVE')
        AND COALESCE(l.loan_balance,0) > 0{$openScope}
    )
    UNION ALL
    (
        SELECT 
            l.id AS loan_id,
            l.client_id,
            l.amount,
            l.interest,
            l.loan_balance,
            l.status,
            'startup' AS client_type,
            st.company_name AS client_name,
            st.phone AS client_phone,
            st.ceo_name AS organization_name
        FROM loan l
        INNER JOIN startups st ON " . loan_startup_on($conn) . "
        WHERE l.status IN ('OUTSTANDING','OVERDUE','ACTIVE')
        AND COALESCE(l.loan_balance,0) > 0{$openScope}
    )
    UNION ALL
    (
        SELECT 
            l.id AS loan_id,
            l.client_id,
            l.amount,
            l.interest,
            l.loan_balance,
            l.status,
            'organisation' AS client_type,
            org.company_name AS client_name,
            org.phone AS client_phone,
            org.ceo_name AS organization_name
        FROM loan l
        INNER JOIN organisations org ON l.organisation_id = org.id
        WHERE l.status IN ('OUTSTANDING','OVERDUE','ACTIVE')
        AND COALESCE(l.loan_balance,0) > 0{$openScope}
    )
    ORDER BY loan_id DESC
";

$openLoans = [];
$openRes = $conn->query($openLoansSql);
if ($openRes) {
    while ($r = $openRes->fetch_assoc()) {
        $openLoans[] = $r;
    }
}
?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.31/jspdf.plugin.autotable.min.js"></script>


<div class="container-fluid py-4 loan-page pg-loan-payments">
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white border-0 pb-0">
            <div class="row align-items-center">
                <div class="col-md-6">
                    <h5 class="mb-1 fw-bold"><?= h($phead) ?></h5>
                    <p class="text-muted mb-0">Report for <?= h($month_display) ?></p>
                </div>

                <div class="col-md-6 text-md-end mt-3 mt-md-0">
                    <div class="btn-group">
                        <button class="btn btn-primary btn-sm" onclick="openRepaymentModal()">
                            <i class="fas fa-plus-circle me-1"></i> Add Repayment
                        </button>

                        <button class="btn btn-outline-success btn-sm" onclick="exportToPDF()">
                            <i class="fas fa-file-pdf me-1"></i> Export PDF
                        </button>

                        <button class="btn btn-outline-info btn-sm" onclick="download_table_as_csv('report')">
                            <i class="fas fa-file-csv me-1"></i> Export CSV
                        </button>
                    </div>
                </div>
            </div>

            <div class="mt-4">
                <form data-auto-filter method="GET" class="filter-form">
                    <div class="filter-group">
                        <label>Select Month</label>
                        <input type="month" name="month" class="form-control" value="<?= h($selected_month) ?>">
                    </div>

                    <div class="filter-group">
                        <label>Payment Status</label>
                        <select name="filter" class="form-select">
                            <option value="all" <?= $filter_type === 'all' ? 'selected' : '' ?>>All Payments</option>
                            <option value="successful" <?= $filter_type === 'successful' ? 'selected' : '' ?>>Successful Only</option>
                            <option value="failed" <?= $filter_type === 'failed' ? 'selected' : '' ?>>Failed Only</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Client Type</label>
                        <select name="type" class="form-select">
                            <option value="all" <?= $type_filter === 'all' ? 'selected' : '' ?>>All Types</option>
                            <option value="customer" <?= $type_filter === 'customer' ? 'selected' : '' ?>>Customers</option>
                            <option value="member" <?= $type_filter === 'member' ? 'selected' : '' ?>>Members / Staff</option>
                            <option value="startup" <?= $type_filter === 'startup' ? 'selected' : '' ?>>Startups</option>
                            <option value="organisation" <?= $type_filter === 'organisation' ? 'selected' : '' ?>>Organisations</option>
                        </select>
                    </div>

                    <div>
                        <button type="submit" class="btn bg-gradient-primary">
                            <i class="fas fa-filter me-1"></i> Apply Filter
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card-body p-0">
            <div class="loan-summary-grid">
                <div class="loan-summary-card">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Total Payments</p>
                                <h3 class="loan-summary-value"><?= number_format($total_payments) ?></h3>
                            </div>
                            <div class="loan-summary-icon primary"><i class="fas fa-list"></i></div>
                        </div>
                    </div>
                </div>

                <div class="loan-summary-card success">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Successful</p>
                                <h3 class="loan-summary-value"><?= number_format($successful_count) ?></h3>
                            </div>
                            <div class="loan-summary-icon success"><i class="fas fa-check-circle"></i></div>
                        </div>
                    </div>
                </div>

                <div class="loan-summary-card danger">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Failed / Other</p>
                                <h3 class="loan-summary-value"><?= number_format($failed_count) ?></h3>
                            </div>
                            <div class="loan-summary-icon danger"><i class="fas fa-times-circle"></i></div>
                        </div>
                    </div>
                </div>

                <div class="loan-summary-card info">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Total Amount</p>
                                <h3 class="loan-summary-value"><?= money($total_amount) ?></h3>
                            </div>
                            <div class="loan-summary-icon info"><i class="fas fa-money-bill-wave"></i></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="loan-summary-grid g3">
                <div class="loan-summary-card">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Customer Payments</p>
                                <h3 class="loan-summary-value"><?= number_format($typeStats['customer']['count']) ?></h3>
                                <small class="text-muted"><?= money($typeStats['customer']['amount']) ?></small>
                            </div>
                            <div class="loan-summary-icon primary"><i class="fas fa-users"></i></div>
                        </div>
                    </div>
                </div>

                <div class="loan-summary-card purple">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Member / Staff Payments</p>
                                <h3 class="loan-summary-value"><?= number_format($typeStats['member']['count']) ?></h3>
                                <small class="text-muted"><?= money($typeStats['member']['amount']) ?></small>
                            </div>
                            <div class="loan-summary-icon purple"><i class="fas fa-user-tie"></i></div>
                        </div>
                    </div>
                </div>

                <div class="loan-summary-card orange">
                    <div class="loan-summary-body">
                        <div class="loan-summary-flex">
                            <div>
                                <p class="loan-summary-title">Startup Payments</p>
                                <h3 class="loan-summary-value"><?= number_format($typeStats['startup']['count']) ?></h3>
                                <small class="text-muted"><?= money($typeStats['startup']['amount']) ?></small>
                            </div>
                            <div class="loan-summary-icon orange"><i class="fas fa-rocket"></i></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="loan-table-wrap">
                <div class="loan-table-scroll">
                    <table class="table loan-table align-items-center" id="report">
                        <thead>
                        <tr>
                            <th>#</th>
                            <th>Client</th>
                            <th>Type</th>
                            <th>Contact</th>
                            <th>Amount</th>
                            <th>Loan ID</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Datetime</th>
                            <th class="text-center">Receipt / Slip</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if (!empty($payments)): ?>
                            <?php foreach ($payments as $index => $row): ?>
                                <?php
                                $clientType = (string)($row['client_type'] ?? '');
                                $clientName = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));

                                if (in_array($clientType, ['startup', 'organisation'], true)) {
                                    $clientName = $row['organization_name'] ?: ($row['fname'] ?? 'Startup');
                                }

                                if ($clientName === '') $clientName = 'N/A';

                                $status = strtoupper((string)($row['status'] ?? ''));
                                ?>
                                <tr>
                                    <td><?= number_format($index + 1) ?></td>
                                    <td>
                                        <div class="loan-client"><?= h($clientName) ?></div>
                                        <small class="text-muted"><?= h($row['organization_name'] ?? '') ?></small>
                                    </td>
                                    <td>
                                        <span class="badge <?= typeBadge($clientType) ?>">
                                            <?= h(ucfirst($clientType)) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?= h($row['client_phone'] ?? 'N/A') ?></div>
                                        <small class="text-muted"><?= h($row['client_email'] ?? '') ?></small>
                                    </td>
                                    <td><span class="loan-amount"><?= money($row['amount'] ?? 0) ?></span></td>
                                    <td>#<?= h($row['loan_id'] ?? '') ?></td>
                                    <td class="text-center">
                                        <?php if ($status === 'SUCCESSFUL'): ?>
                                            <span class="status-badge status-success">SUCCESSFUL</span>
                                        <?php elseif ($status === 'PENDING'): ?>
                                            <a href="payment_slips.php" class="status-badge" style="background:#fff8e6;color:#92400e">PENDING REVIEW</a>
                                        <?php else: ?>
                                            <span class="status-badge status-failed"><?= h($status ?: 'FAILED') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?= !empty($row['datetime']) ? date('Y-m-d H:i', strtotime((string)$row['datetime'])) : 'N/A' ?>
                                    </td>
                                    <td class="text-center">
                                        <a href="receipt.php?payment_id=<?= (int)$row['payment_id'] ?>" target="_blank" class="receipt-link">
                                            <i class="fas fa-receipt"></i> View
                                        </a>
                                        <?php if (!empty($row['slip_path'])): ?>
                                            <br>
                                            <a href="payment_slip_file.php?id=<?= (int)$row['payment_id'] ?>" target="_blank" rel="noopener" class="receipt-link">
                                                <i class="fas fa-file-image"></i> Slip
                                            </a>
                                        <?php endif; ?>
                                        <?= payment_reverse_button((int)$row['payment_id'], (string)$row['status'], (float)$row['amount'], (int)$row['loan_id'], trim($row['fname'] . ' ' . $row['lname'])) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center py-4">No records found for the selected filters.</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>



<div class="modal-overlay" id="repaymentModal">
    <div class="modal-box md">
        <form method="POST" action="includes/process-repayment.php" id="repaymentForm">
            <div class="modal-header">
                <h5 class="modal-title">
                    <span class="modal-ico"><i class="fas fa-money-bill-wave"></i></span><span class="modal-title-text">Add Loan Repayment</span>
                </h5>
                <button type="button" class="modal-close" onclick="closeRepaymentModal()" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div id="repaymentMessage"></div>

                <div class="modal-form-grid">
                    <div>
                        <label class="form-label fw-bold">Select Loan</label>
                        <select name="loan_id" id="loan_id" class="form-select" required>
                            <option value="">Select loan...</option>
                            <?php foreach ($openLoans as $loan): ?>
                                <option
                                    value="<?= (int)$loan['loan_id'] ?>"
                                    data-balance="<?= h($loan['loan_balance']) ?>"
                                    data-client="<?= h($loan['client_name']) ?>"
                                    data-type="<?= h($loan['client_type']) ?>">
                                    #<?= (int)$loan['loan_id'] ?> - <?= h($loan['client_name']) ?>
                                    (<?= h(ucfirst($loan['client_type'])) ?>) -
                                    Balance: <?= money($loan['loan_balance']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label fw-bold">Payment Amount</label>
                        <input type="number" name="amount" id="payment_amount" class="form-control" min="1" step="0.01" required>
                        <small class="text-muted" id="loanBalanceHint">Select loan to view balance.</small>
                    </div>

                    <div>
                        <label class="form-label fw-bold">Payment Method</label>
                        <select name="payment_method" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Mobile Money">Mobile Money</option>
                            <option value="Bank">Bank</option>
                            <option value="Cheque">Cheque</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>

                    <?= payment_date_field($conn, true, 'form-control', '') ?>

                    <div>
                        <label class="form-label fw-bold">Reference</label>
                        <input type="text" name="reference" class="form-control" placeholder="Transaction reference">
                    </div>
                </div>

                <div class="mt-3">
                    <label class="form-label fw-bold">Notes</label>
                    <textarea name="notes" class="form-control" rows="3" placeholder="Optional notes"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-light" onclick="closeRepaymentModal()">Cancel</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save me-1"></i>Save Repayment
                </button>
            </div>
        </form>
    </div>
</div>


<script>
function openRepaymentModal() {
    const overlay = document.getElementById('repaymentModal');
    overlay.classList.add('open');
    document.body.classList.add('rp-modal-locked');
}

function closeRepaymentModal() {
    const overlay = document.getElementById('repaymentModal');
    overlay.classList.remove('open');
    document.body.classList.remove('rp-modal-locked');
}

document.getElementById('repaymentModal')?.addEventListener('click', function (e) {
    if (e.target === this) {
        closeRepaymentModal();
    }
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeRepaymentModal();
    }
});

const loanSelect = document.getElementById('loan_id');
const amountInput = document.getElementById('payment_amount');
const balanceHint = document.getElementById('loanBalanceHint');
const repaymentForm = document.getElementById('repaymentForm');
const repaymentMessage = document.getElementById('repaymentMessage');

loanSelect?.addEventListener('change', function () {
    const selected = this.options[this.selectedIndex];
    const balance = parseFloat(selected.dataset.balance || 0);
    paymentDateFor(selected.dataset.type === 'member');

    if (balance > 0) {
        amountInput.max = balance;
        balanceHint.textContent = 'Outstanding balance: UGX ' + Math.round(balance).toLocaleString();
    } else {
        amountInput.removeAttribute('max');
        balanceHint.textContent = 'Select loan to view balance.';
    }
});

repaymentForm?.addEventListener('submit', async function (e) {
    e.preventDefault();

    repaymentMessage.innerHTML = '';

    const btn = repaymentForm.querySelector('[type="submit"]');
    const oldHtml = btn.innerHTML;

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Saving...';

    let saved = false;
    // Open the receipt tab now, while the click still counts as the user's:
    // browsers block a tab opened later, after the save finishes.
    let receiptTab = null;
    try {
        receiptTab = window.open('', '_blank');
        if (receiptTab) {
            receiptTab.document.write('<p style="font:16px system-ui;padding:24px">Saving the payment and preparing the receipt...</p>');
        }
    } catch (ignored) {
        receiptTab = null;
    }
    const escapeHtml = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    try {
        const res = await fetch(repaymentForm.action, {
            method: 'POST',
            body: new FormData(repaymentForm),
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const data = await res.json();

        if (!data.success) {
            throw new Error(data.message || 'Repayment failed.');
        }
        saved = true; // the button stays off until the page reloads, so it cannot save twice

        const receiptUrl = data.receipt_url
            || (data.payment_id ? 'receipt.php?payment_id=' + encodeURIComponent(data.payment_id) : '');

        if (receiptUrl && receiptTab && !receiptTab.closed) {
            receiptTab.location.href = receiptUrl;
            repaymentMessage.innerHTML = '<div class="alert alert-success">' + escapeHtml(data.message)
                + ' The receipt opened in a new tab.</div>';
            setTimeout(() => window.location.reload(), 1500);
        } else {
            // Tab blocked: keep the page (no reload) so the link stays.
            if (receiptTab && !receiptTab.closed) receiptTab.close();
            repaymentMessage.innerHTML = '<div class="alert alert-success">' + escapeHtml(data.message)
                + (receiptUrl ? ' <a class="btn btn-sm btn-primary ms-2" target="_blank" href="' + escapeHtml(receiptUrl)
                    + '"><i class="fas fa-receipt"></i> View / print receipt</a>' : '')
                + ' <button type="button" class="btn btn-sm btn-light ms-1" onclick="location.reload()">Refresh list</button></div>';
        }

    } catch (err) {
        if (receiptTab && !receiptTab.closed) receiptTab.close();
        repaymentMessage.innerHTML =
            '<div class="alert alert-danger">' + escapeHtml(err.message) + '</div>';
    } finally {
        btn.disabled = saved;
        btn.innerHTML = saved ? 'Saved' : oldHtml;
    }
});

function exportToPDF() {
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF('landscape');

    doc.setFontSize(16);
    doc.text('Loan Payments Report', 14, 20);
    doc.setFontSize(11);
    doc.text('Report Period: <?= addslashes($month_display) ?>', 14, 30);

    doc.autoTable({
        html: '#report',
        startY: 40,
        styles: { fontSize: 8 },
        headStyles: { fillColor: [37, 99, 235] }
    });

    doc.save('loan-payments-report-<?= h($selected_month) ?>.pdf');
}

function download_table_as_csv(table_id) {
    const rows = document.querySelectorAll('table#' + table_id + ' tr');
    let csv = [];

    rows.forEach(row => {
        const cols = row.querySelectorAll('td, th');
        let rowData = [];

        cols.forEach(col => {
            rowData.push('"' + col.innerText.replace(/"/g, '""') + '"');
        });

        csv.push(rowData.join(','));
    });

    const csvFile = new Blob([csv.join('\n')], { type:'text/csv' });
    const downloadLink = document.createElement('a');
    downloadLink.download = 'loan-payments-report-<?= h($selected_month) ?>.csv';
    downloadLink.href = window.URL.createObjectURL(csvFile);
    downloadLink.style.display = 'none';
    document.body.appendChild(downloadLink);
    downloadLink.click();
}
</script>

<?php
payment_reverse_modal();
$stmt->close();
require "footer.php";
?>
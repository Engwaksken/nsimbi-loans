<?php
declare(strict_types=1);

// Session/auth check first; the PDF library is only loaded for ?export=pdf
// so a problem with it can never blank the normal view page.
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_assessment.php';
require_once dirname(__DIR__) . '/includes/loan_workflow.php';
require_once dirname(__DIR__) . '/includes/credit_scoring.php';
require_once dirname(__DIR__) . '/includes/file_links.php';
require_once dirname(__DIR__) . '/includes/loan_financing.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? null, ['1', '2', 1, 2], true)) {
    header('Location: ../login.php');
    exit();
}

use Dompdf\Dompdf;
use Dompdf\Options;

date_default_timezone_set('Africa/Nairobi');

/* ============================================================
   HELPERS
============================================================ */
function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($amount): string
{
    return 'UGX ' . number_format((float)$amount);
}

function safeDate($date): string
{
    if (empty($date)) return 'N/A';

    $ts = strtotime((string)$date);

    return $ts ? date('d M Y', $ts) : h($date);
}

function fetchOne(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Prepare failed: ' . $conn->error);
    }

    if (!empty($params)) {
        if (strlen($types) !== count($params)) {
            throw new RuntimeException('Bind mismatch.');
        }

        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        throw new RuntimeException('Execute failed: ' . $stmt->error);
    }

    $res = $stmt->get_result();

    if ($res && $res->num_rows > 0) {
        return $res->fetch_assoc();
    }

    return null;
}

function fetchAllRows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Prepare failed: ' . $conn->error);
    }

    if (!empty($params)) {
        if (strlen($types) !== count($params)) {
            throw new RuntimeException('Bind mismatch.');
        }

        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        throw new RuntimeException('Execute failed: ' . $stmt->error);
    }

    $res = $stmt->get_result();
    $rows = [];

    while ($res && $row = $res->fetch_assoc()) {
        $rows[] = $row;
    }

    return $rows;
}

function pickLoanDate(array $loan): string
{
    return (string)($loan['datetime'] ?? $loan['created_at'] ?? $loan['date_created'] ?? '');
}

function pickDueDate(array $loan): string
{
    return (string)($loan['due_date'] ?? $loan['return_date'] ?? $loan['maturity_date'] ?? '');
}

/* ============================================================
   VALIDATE LOAN
============================================================ */
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die('Invalid loan selected.');
}

$loan_id = (int)$_GET['id'];

try {
    require_once dirname(__DIR__) . '/includes/organisations.php';
    organisations_ensure_table($conn);

    $loan = fetchOne($conn, "SELECT * FROM loan WHERE id = ? LIMIT 1", 'i', [$loan_id]);

    if (!$loan) {
        die('Loan not found.');
    }

    // Loan officers may only open their own loans (also covers ?export=pdf).
    require_once dirname(__DIR__) . '/includes/officer_assignment.php';
    officer_require_loan($conn, $loan_id);

    $client_id = (int)($loan['client_id'] ?? 0);

    $clientType = 'Unknown';
    $clientSource = 'unknown';
    $client = [];

    /* ORGANISATION: loan.organisation_id = organisations.id. Checked first and
       exclusively, because organisation ids overlap user ids. Shown with the
       startup layout (company, CEO, contacts, location, status). */
    $organisationId = (int)($loan['organisation_id'] ?? 0);
    if ($organisationId > 0) {
        $org = organisation_find($conn, $organisationId);
        if ($org) {
            $clientType = 'Organisation';
            $clientSource = 'startup';
            $client = [
                'client_source'    => 'organisation',
                'company_name'     => $org['company_name'],
                'ceo_name'         => $org['ceo_name'],
                'email'            => $org['email'],
                'phone'            => $org['phone'],
                'company_location' => $org['company_location'],
                'startup_status'   => $org['status'],
            ];
        }
    }

    /* CUSTOMER: loan.client_id = customers.user_id */
    $customer = $organisationId > 0 ? null : fetchOne($conn, "
        SELECT 
            'customer' AS client_source,
            u.id AS user_id,
            u.fname,
            u.lname,
            u.email,
            c.phone,
            c.nin,
            c.business_name,
            c.location,
            c.district,
            c.credit_score,
            c.loan_limit,
            c.business_type,
            c.business_period,
            c.amount_last,
            c.amount_this,
            u.image_url,
            c.id_front,
            c.id_back,
            c.license,
            c.stock,
            c.applicant_signature
        FROM customers c
        INNER JOIN user u ON c.user_id = u.id
        WHERE c.user_id = ?
        LIMIT 1
    ", 'i', [$client_id]);

    if ($customer) {
        $clientType = 'Customer';
        $clientSource = 'customer';
        $client = $customer;
    }

    /* STAFF / MEMBER: loan.client_id = members.user_id */
    if (!$client && $organisationId === 0) {
        $member = fetchOne($conn, "
            SELECT 
                'member' AS client_source,
                u.id AS user_id,
                u.fname,
                u.lname,
                u.email,
                m.phone,
                m.nin,
                m.employer,
                m.department,
                m.job_title,
                m.home_address,
                m.loan_limit
            FROM members m
            INNER JOIN user u ON m.user_id = u.id
            WHERE m.user_id = ?
            LIMIT 1
        ", 'i', [$client_id]);

        if ($member) {
            $clientType = 'Staff Member';
            $clientSource = 'member';
            $client = $member;
        }
    }

   
    if (!$client && $organisationId === 0) {
        $startup = fetchOne($conn, "
            SELECT
                'startup' AS client_source,
                st.id AS startup_id,
                st.company_name,
                st.ceo_name,
                st.email,
                st.phone,
                st.company_location,
             
                st.status AS startup_status
            FROM startups st
            WHERE st.id = ?
            LIMIT 1
        ", 'i', [$client_id]);

        if ($startup) {
            $clientType = 'Startup';
            $clientSource = 'startup';
            $client = $startup;
        }
    }

    // slip_path: payment slips (client uploads and staff Add Payment).
    require_once dirname(__DIR__) . '/includes/payment_slips.php';
    payment_slips_ensure_schema($conn);
    $payments = fetchAllRows($conn, "
        SELECT 
            id,
            amount,
            status,
            datetime,
            slip_path
        FROM payments
        WHERE loan_id = ?
        ORDER BY datetime ASC, id ASC
    ", 'i', [$loan_id]);

} catch (Throwable $e) {
    die('
        <div style="padding:20px;margin:20px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;border-radius:8px;font-family:Arial">
            <strong>Error:</strong> ' . h($e->getMessage()) . '
        </div>
    ');
}

/* ============================================================
   DERIVED VALUES
============================================================ */
$total_paid = 0;

foreach ($payments as $payment) {
    $total_paid += (float)($payment['amount'] ?? 0);
}

$principal = (float)($loan['amount'] ?? 0);
$interest = (float)($loan['interest'] ?? 0);
$total_due = $principal + $interest;

$loan_balance = isset($loan['loan_balance'])
    ? (float)$loan['loan_balance']
    : max($total_due - $total_paid, 0);

$status = strtoupper((string)($loan['status'] ?? 'PENDING'));

$statusClass = match ($status) {
    'CLEARED' => 'success',
    'ACTIVE' => 'primary',
    'APPROVED' => 'info',
    'PENDING' => 'warning',
    'DEFAULTED', 'OVERDUE', 'OUTSTANDING' => 'danger',
    default => 'secondary',
};

if ($clientSource === 'startup') {
    $fullName = $client['ceo_name'] ?? 'N/A';
    $displayTitle = $client['company_name'] ?? $fullName;
} else {
    $fullName = trim(($client['fname'] ?? '') . ' ' . ($client['lname'] ?? ''));
    $fullName = $fullName !== '' ? $fullName : 'N/A';
    $displayTitle = $fullName;
}

$issueDate = pickLoanDate($loan);
$dueDate = pickDueDate($loan);

$assessment = loan_assessment($clientSource === 'customer' ? $client : null, $principal);

/* Everything the applicant attached: registration files, collateral,
   supporting documents and credit documents. */
$regFiles = [];
if ($clientSource === 'customer') {
    $regFiles = [
        'National ID (front)'    => $client['id_front'] ?? '',
        'National ID (back)'     => $client['id_back'] ?? '',
        'Profile photo'          => $client['image_url'] ?? '',
        'Trading licence'        => $client['license'] ?? '',
        'Business photo / stock' => $client['stock'] ?? '',
        'Signature'              => $client['applicant_signature'] ?? '',
    ];
}
$collateralDesc = trim((string)($loan['collateral_description'] ?? ''));
$collateralDoc  = trim((string)($loan['collateral_document'] ?? ''));
$supportDocs = [];
$creditDocs  = [];
if ($clientSource === 'customer' && $client_id > 0) {
    try {
        $supportDocs = client_docs_for_user($conn, $client_id);
    } catch (Throwable $e) {
        error_log('view_loan supporting docs: ' . $e->getMessage());
    }
    try {
        $creditDocs = credit_evidence_for_user($conn, $client_id);
    } catch (Throwable $e) {
        error_log('view_loan credit docs: ' . $e->getMessage());
    }
}
// Loan type (standard / LPO / asset financing) and the files attached to the loan.
$loanTypeKey = (string)($loan['loan_type'] ?? '');
$loanTypeLabel = loan_financing_type_label($loanTypeKey);
$financingParty = trim((string)($loan['financing_party'] ?? ''));
// What the applicant wrote: the reason for the loan and the growth or impact they expect.
$loanReason = trim((string)($loan['notes'] ?? ''));
$loanImpact = trim((string)($loan['expected_impact'] ?? ''));
$loanAttachments = loan_attachments_for($conn, (int)$loan_id);

$docCount = count(array_filter($regFiles, static fn($p) => trim((string)$p) !== ''))
    + ($collateralDoc !== '' ? 1 : 0) + count($supportDocs) + count($creditDocs) + count($loanAttachments);

/* ============================================================
   PDF EXPORT
============================================================ */
if (isset($_GET['export']) && $_GET['export'] === 'pdf') {
    ob_start();
    ?>
    <!doctype html>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            @page { margin: 18mm 14mm; }

            body {
                font-family: DejaVu Sans, Arial, sans-serif;
                font-size: 11px;
                color: #1f2937;
            }

            .header {
                text-align: center;
                border-bottom: 3px solid #2563eb;
                padding-bottom: 12px;
                margin-bottom: 18px;
            }

            .header h1 {
                margin: 0;
                color: #1e3a8a;
                font-size: 22px;
            }

            .header p {
                margin: 4px 0 0;
                color: #64748b;
            }

            .section {
                background: #2563eb;
                color: #fff;
                padding: 8px 10px;
                font-weight: bold;
                margin: 16px 0 8px;
            }

            table {
                width: 100%;
                border-collapse: collapse;
            }

            td, th {
                border-bottom: 1px solid #e5e7eb;
                padding: 7px;
                text-align: left;
                vertical-align: top;
            }

            td:first-child {
                font-weight: bold;
                background: #f8fafc;
                width: 32%;
            }

            th {
                background: #eff6ff;
                color: #1e3a8a;
            }
        </style>
    </head>
    <body>

    <div class="header">
        <h1>Loan Report</h1>
        <p>Loan #<?= h($loan_id) ?> | <?= h($displayTitle) ?> | <?= h($clientType) ?></p>
    </div>

    <div class="section">Client Information</div>
    <table>
        <tr><td>Client Type</td><td><?= h($clientType) ?></td></tr>
        <tr><td>Type of Loan</td><td><?= h($loanTypeLabel) ?><?= $financingParty !== '' ? ' (' . h($financingParty) . ')' : '' ?></td></tr>

        <?php if ($clientSource === 'startup'): ?>
            <tr><td>Company Name</td><td><?= h($client['company_name'] ?? 'N/A') ?></td></tr>
            <tr><td>CEO Name</td><td><?= h($client['ceo_name'] ?? 'N/A') ?></td></tr>
            <tr><td>Email</td><td><?= h($client['email'] ?? 'N/A') ?></td></tr>
            <tr><td>Phone</td><td><?= h($client['phone'] ?? 'N/A') ?></td></tr>
            <tr><td>Location</td><td><?= h($client['company_location'] ?? 'N/A') ?></td></tr>
            <tr><td>Business Type</td><td><?= h($client['business_type'] ?? 'N/A') ?></td></tr>
            <tr><td>Stage</td><td><?= h($client['stage'] ?? 'N/A') ?></td></tr>
            <tr><td>Startup Status</td><td><?= h($client['startup_status'] ?? 'N/A') ?></td></tr>
        <?php elseif ($clientSource === 'member'): ?>
            <tr><td>Full Name</td><td><?= h($fullName) ?></td></tr>
            <tr><td>Email</td><td><?= h($client['email'] ?? 'N/A') ?></td></tr>
            <tr><td>Phone</td><td><?= h($client['phone'] ?? 'N/A') ?></td></tr>
            <tr><td>NIN</td><td><?= h($client['nin'] ?? 'N/A') ?></td></tr>
            <tr><td>Employer</td><td><?= h($client['employer'] ?? 'N/A') ?></td></tr>
            <tr><td>Department</td><td><?= h($client['department'] ?? 'N/A') ?></td></tr>
            <tr><td>Job Title</td><td><?= h($client['job_title'] ?? 'N/A') ?></td></tr>
            <tr><td>Home Address</td><td><?= h($client['home_address'] ?? 'N/A') ?></td></tr>
        <?php elseif ($clientSource === 'customer'): ?>
            <tr><td>Full Name</td><td><?= h($fullName) ?></td></tr>
            <tr><td>Email</td><td><?= h($client['email'] ?? 'N/A') ?></td></tr>
            <tr><td>Phone</td><td><?= h($client['phone'] ?? 'N/A') ?></td></tr>
            <tr><td>NIN</td><td><?= h($client['nin'] ?? 'N/A') ?></td></tr>
            <tr><td>Business Name</td><td><?= h($client['business_name'] ?? 'N/A') ?></td></tr>
            <tr><td>Location</td><td><?= h($client['location'] ?? 'N/A') ?></td></tr>
            <tr><td>District</td><td><?= h($client['district'] ?? 'N/A') ?></td></tr>
            <tr><td>Credit Score</td><td><?= h($client['credit_score'] ?? 'N/A') ?></td></tr>
        <?php else: ?>
            <tr><td>Client</td><td>No matching customer, member, or startup record found.</td></tr>
        <?php endif; ?>
    </table>

    <div class="section">Loan Details</div>
    <table>
        <tr><td>Principal</td><td><?= money($principal) ?></td></tr>
        <tr><td>Interest</td><td><?= money($interest) ?></td></tr>
        <tr><td>Total Due</td><td><?= money($total_due) ?></td></tr>
        <tr><td>Total Paid</td><td><?= money($total_paid) ?></td></tr>
        <tr><td>Balance</td><td><?= money($loan_balance) ?></td></tr>
        <tr><td>Status</td><td><?= h(loan_status_label($status)) ?></td></tr>
        <tr><td>Issued Date</td><td><?= h(safeDate($issueDate)) ?></td></tr>
        <tr><td>Due Date</td><td><?= h(safeDate($dueDate)) ?></td></tr>
    </table>

    <?php if ($assessment['available'] && $assessment['limit'] > 0): ?>
    <div class="section">AI Recommendation</div>
    <table>
        <tr><td>AI recommended amount</td><td><?= money($assessment['limit']) ?></td></tr>
    </table>
    <?php endif; ?>

    <div class="section">Payment History</div>
    <table>
        <thead>
        <tr>
            <th>#</th>
            <th>Date</th>
            <th>Amount</th>
            <th>Status</th>
            <th>Running Balance</th>
        </tr>
        </thead>
        <tbody>
        <?php if ($payments): ?>
            <?php $running = $total_due; ?>
            <?php foreach ($payments as $i => $payment): ?>
                <?php
                $running -= (float)($payment['amount'] ?? 0);
                $runningBalance = max($running, 0);
                ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= h(safeDate($payment['datetime'] ?? '')) ?></td>
                    <td><?= money($payment['amount'] ?? 0) ?></td>
                    <td><?= h($payment['status'] ?? 'N/A') ?></td>
                    <td><?= money($runningBalance) ?></td>
                </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr>
                <td colspan="5">No payments recorded.</td>
            </tr>
        <?php endif; ?>
        </tbody>
    </table>

    </body>
    </html>
    <?php

    $html = ob_get_clean();

    $autoload = __DIR__ . '/vendor/autoload.php';
    try {
        if (!is_file($autoload)) {
            throw new RuntimeException('PDF library is not installed on the server (admin/vendor).');
        }
        require_once $autoload;
    } catch (Throwable $e) {
        error_log('view_loan PDF export failed: ' . $e->getMessage());
        http_response_code(500);
        exit('PDF export is unavailable: ' . h($e->getMessage()));
    }

    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf($options);
    require_once dirname(__DIR__) . '/includes/pdf_brand.php';
    $dompdf->loadHtml(pdf_brand_html($conn, $html));
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    pdf_brand_footer($dompdf, $conn);
    $dompdf->stream('Loan_Report_' . $loan_id . '.pdf', ['Attachment' => false]);
    exit;
}

/* ============================================================
   HTML PAGE
============================================================ */
require 'nav-head.php';

/* Admins edit loans that have not been paid out (edit_loan_action.php). */
$canEditLoan = (int)($_SESSION['role'] ?? 0) === 1
    && in_array($status, ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED'], true);
$editProducts = [];
$editLoanType = (int)($loan['organisation_id'] ?? 0) > 0 ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
if ($canEditLoan) {
    $_SESSION['edit_loan_csrf'] ??= bin2hex(random_bytes(32));
    try {
        if ($editLoanType === 'member') {
            $editProducts = loan_products_for_client($conn, 'staff');
        } elseif ($editLoanType === 'customer') {
            $editCategory = 'business';
            if (loan_table_has_column($conn, 'customers', 'client_category')) {
                $s = $conn->prepare('SELECT client_category FROM customers WHERE user_id = ? LIMIT 1');
                $s->bind_param('i', $client_id);
                $s->execute();
                $editCategory = ($s->get_result()->fetch_assoc()['client_category'] ?? '') === 'new_onboarded' ? 'new_onboarded' : 'business';
                $s->close();
            }
            $editProducts = loan_products_for_client($conn, $editCategory);
        }
    } catch (Throwable $e) {
        error_log('view_loan edit products: ' . $e->getMessage());
    }
}
[$viewFlashMsg, $viewFlashType] = ($_SESSION['view_loan_flash'] ?? []) + ['', ''];
unset($_SESSION['view_loan_flash']);

// Staff discussion tab (includes/staff_discussions.php).
require_once dirname(__DIR__) . '/includes/staff_discussions.php';
[$discussionKind, $discussionClient] = officer_loan_client($conn, $loan);
$openDiscussions = $discussionKind !== '' ? discussion_open_count($conn, $discussionKind, $discussionClient, $loan_id) : 0;
?>

<style>
.loan-view-page {
    padding: 1rem;
}

.loan-hero {
    background: linear-gradient(135deg, #123299, #2563eb);
    color: #fff;
    padding: 1.5rem;
    border-radius: 18px;
    margin-bottom: 1rem;
}

.loan-hero-title {
    margin: 0;
    font-weight: 800;
}

.loan-hero-subtitle {
    margin: .35rem 0 0;
    opacity: .9;
}

.loan-status-pill {
    background: rgba(255,255,255,.16);
    border: 1px solid rgba(255,255,255,.25);
    padding: .45rem .8rem;
    border-radius: 999px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    gap: .4rem;
}

.loan-tabs-wrapper {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    padding: .7rem;
    margin-bottom: 1rem;
    overflow-x: auto;
}

.loan-tabs {
    display: flex;
    flex-wrap: nowrap;
    gap: .5rem;
}

.loan-tabs .nav-link {
    border: 0;
    border-radius: 10px;
    color: #475569;
    background: #f8fafc;
    font-weight: 700;
    white-space: nowrap;
    padding: .65rem .9rem;
}

.loan-tabs .nav-link.active {
    background: #2563eb;
    color: #fff;
}

.loan-view-page .tab-pane {
    display: none;
}

.loan-view-page .tab-pane.show.active,
.loan-view-page .tab-pane.active {
    display: block;
}

.loan-tab-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 1.2rem;
    box-shadow: 0 8px 24px rgba(15,23,42,.05);
}

.loan-tab-header {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    border-bottom: 1px solid #e5e7eb;
    padding-bottom: 1rem;
    margin-bottom: 1rem;
}

.loan-tab-header h5 {
    margin: 0;
    font-weight: 800;
}

.loan-tab-header p {
    margin: .25rem 0 0;
    color: #64748b;
}

.loan-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0,1fr));
    gap: 1rem;
}

.loan-kpi {
    border: 1px solid #e5e7eb;
    border-left: 5px solid #2563eb;
    border-radius: 14px;
    padding: 1rem;
    background: #f8fafc;
}

.loan-purpose-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 1rem;
    margin-top: 1rem;
}

.loan-purpose {
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    padding: 1rem;
}

.loan-purpose-text {
    margin-top: .35rem;
    color: #111827;
    overflow-wrap: anywhere;
}

.loan-purpose-text.is-empty {
    color: #94a3b8;
    font-style: italic;
}

.loan-kpi.warning {
    border-left-color: #f59e0b;
}

.loan-kpi.success {
    border-left-color: #16a34a;
}

.loan-kpi.danger {
    border-left-color: #dc2626;
}

.loan-kpi-label {
    margin: 0;
    color: #64748b;
    font-size: .8rem;
    text-transform: uppercase;
    font-weight: 800;
}

.loan-kpi-value {
    margin: .4rem 0 0;
    font-weight: 900;
    color: #111827;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0,1fr));
    gap: 1rem;
}

.info-item {
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: .9rem;
}

.info-label {
    display: block;
    color: #64748b;
    font-size: .75rem;
    text-transform: uppercase;
    font-weight: 800;
    margin-bottom: .25rem;
}

.info-value {
    display: block;
    color: #111827;
    font-weight: 800;
}

.loan-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 760px;
}

.loan-table th {
    background: #f8fafc;
    color: #475569;
    font-size: .78rem;
    text-transform: uppercase;
    padding: .8rem;
    border-bottom: 1px solid #e5e7eb;
    text-align: left;
}

.loan-table td {
    padding: .85rem;
    border-bottom: 1px solid #e5e7eb;
}

.badge-soft-primary {
    background:#dbeafe;
    color:#1d4ed8;
}

.badge-soft-success {
    background:#dcfce7;
    color:#166534;
}

.badge-soft-warning {
    background:#fef3c7;
    color:#92400e;
}

.badge-soft-danger {
    background:#fee2e2;
    color:#b91c1c;
}

.badge-soft-secondary {
    background:#f1f5f9;
    color:#475569;
}

.payment-form-box {
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    padding: 1rem;
}

.payment-input {
    width: 100%;
    border: 1px solid #d1d5db;
    border-radius: 10px;
    padding: .75rem;
}

.lp-form-error {
    color: #b91c1c;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 8px;
    padding: .6rem .8rem;
}

.loan-empty-state {
    padding: 2rem;
    text-align: center;
    color: #64748b;
}

.text-success {
    color: #16a34a;
}

.text-end {
    text-align: right;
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

@media (max-width: 992px) {
    .loan-kpi-grid,
    .info-grid {
        grid-template-columns: repeat(2, minmax(0,1fr));
    }
}

@media (max-width: 576px) {
    .loan-kpi-grid,
    .info-grid {
        grid-template-columns: 1fr;
    }
}
</style>

<div class="container-fluid loan-view-page">

    <div class="loan-hero">
        <div class="row align-items-center">
            <div class="col-lg-8">
                <h4 class="loan-hero-title">Loan #<?= h($loan_id) ?></h4>
                <p class="loan-hero-subtitle">
                    <?= h($displayTitle) ?> | <?= h($clientType) ?> | <?= h(loan_status_label($status)) ?>
                </p>
            </div>

            <div class="col-lg-4 text-lg-end mt-3 mt-lg-0">
                <span class="loan-status-pill me-2">
                    <i class="fas fa-circle" style="font-size:.5rem"></i>
                    <?= h(loan_status_label($status)) ?>
                </span>

                <?php if ($canEditLoan): ?>
                    <button type="button" class="btn btn-primary btn-sm me-1" id="btnEditLoan">
                        <i class="fas fa-edit me-1"></i>Edit loan
                    </button>
                <?php endif; ?>
                <a id="btn-export-pdf"
                   href="?id=<?= h($loan_id) ?>&export=pdf"
                   target="_blank"
                   class="btn btn-secondary btn-sm">
                    <i class="fas fa-file-pdf me-2"></i>Export PDF
                </a>
            </div>
        </div>
    </div>

    <?php if ($viewFlashMsg !== ''): ?>
        <div class="alert <?= $viewFlashType === 'error' ? 'alert-danger' : 'alert-success' ?> mt-3"><?= h($viewFlashMsg) ?></div>
    <?php endif; ?>

    <div class="loan-tabs-wrapper">
        <ul class="nav nav-pills loan-tabs" id="loanTabs" role="tablist">

            <li class="nav-item" role="presentation">
                <button class="nav-link active"
                        id="loan-overview-tab"
                        data-bs-toggle="pill"
                        data-bs-target="#overview"
                        type="button"
                        role="tab"
                        aria-controls="overview"
                        aria-selected="true">
                    <i class="fas fa-chart-line me-2"></i>Overview
                </button>
            </li>

            <li class="nav-item" role="presentation">
                <button class="nav-link"
                        id="client-tab"
                        data-bs-toggle="pill"
                        data-bs-target="#client"
                        type="button"
                        role="tab"
                        aria-controls="client"
                        aria-selected="false">
                    <i class="fas fa-user me-2"></i>Client
                </button>
            </li>

            <li class="nav-item" role="presentation">
                <button class="nav-link"
                        id="documents-tab"
                        data-bs-toggle="pill"
                        data-bs-target="#documents"
                        type="button"
                        role="tab"
                        aria-controls="documents"
                        aria-selected="false">
                    <i class="fas fa-folder-open me-2"></i>Documents
                    <span class="badge badge-soft-secondary ms-1"><?= (int)$docCount ?></span>
                </button>
            </li>

            <li class="nav-item" role="presentation">
                <button class="nav-link"
                        id="details-tab"
                        data-bs-toggle="pill"
                        data-bs-target="#details"
                        type="button"
                        role="tab"
                        aria-controls="details"
                        aria-selected="false">
                    <i class="fas fa-file-invoice-dollar me-2"></i>Loan Details
                </button>
            </li>

            <li class="nav-item" role="presentation">
                <button class="nav-link"
                        id="payment-history-tab"
                        data-bs-toggle="pill"
                        data-bs-target="#payments"
                        type="button"
                        role="tab"
                        aria-controls="payments"
                        aria-selected="false">
                    <i class="fas fa-receipt me-2"></i>Payment History
                    <span class="badge badge-soft-secondary ms-1"><?= count($payments) ?></span>
                </button>
            </li>

            <?php if ($status !== 'CLEARED' && loan_is_disbursed($status)): ?>
                <li class="nav-item" role="presentation">
                    <button class="nav-link"
                            id="add-payment-tab"
                            data-bs-toggle="pill"
                            data-bs-target="#add-payment"
                            type="button"
                            role="tab"
                            aria-controls="add-payment"
                            aria-selected="false">
                        <i class="fas fa-plus-circle me-2"></i>Add Payment
                    </button>
                </li>
            <?php endif; ?>

            <?php if ($discussionKind !== ''): ?>
                <li class="nav-item" role="presentation">
                    <button class="nav-link"
                            id="discussion-tab"
                            data-bs-toggle="pill"
                            data-bs-target="#discussion"
                            type="button"
                            role="tab"
                            aria-controls="discussion"
                            aria-selected="false">
                        <i class="fas fa-comments me-2"></i>Discussion
                        <?php if ($openDiscussions > 0): ?><span class="badge badge-soft-secondary ms-1"><?= (int)$openDiscussions ?></span><?php endif; ?>
                    </button>
                </li>
            <?php endif; ?>

        </ul>
    </div>

    <div class="tab-content" id="loanTabsContent">

        <div class="tab-pane fade show active"
             id="overview"
             role="tabpanel"
             aria-labelledby="loan-overview-tab">
            <div class="loan-tab-card">
                <div class="loan-tab-header">
                    <div>
                        <h5><i class="fas fa-chart-line text-primary me-2"></i>Loan Overview</h5>
                        <p>Summary of principal, interest, repayments, and balance.</p>
                    </div>

                    <span class="badge badge-soft-<?= h($statusClass) ?> px-3 py-2">
                        <?= h(loan_status_label($status)) ?>
                    </span>
                </div>

                <div class="loan-kpi-grid">
                    <div class="loan-kpi">
                        <p class="loan-kpi-label">Principal</p>
                        <h5 class="loan-kpi-value"><?= money($principal) ?></h5>
                    </div>

                    <div class="loan-kpi warning">
                        <p class="loan-kpi-label">Interest</p>
                        <h5 class="loan-kpi-value"><?= money($interest) ?></h5>
                    </div>

                    <div class="loan-kpi success">
                        <p class="loan-kpi-label">Total Paid</p>
                        <h5 class="loan-kpi-value"><?= money($total_paid) ?></h5>
                    </div>

                    <div class="loan-kpi danger">
                        <p class="loan-kpi-label">Balance</p>
                        <h5 class="loan-kpi-value"><?= money($loan_balance) ?></h5>
                    </div>
                </div>

                <div class="loan-purpose-grid">
                    <div class="loan-purpose">
                        <p class="loan-kpi-label"><i class="fas fa-bullseye me-1"></i>Reason for the loan</p>
                        <div class="loan-purpose-text<?= $loanReason === '' ? ' is-empty' : '' ?>"><?= $loanReason !== '' ? nl2br(h($loanReason)) : 'Not given' ?></div>
                    </div>
                    <div class="loan-purpose">
                        <p class="loan-kpi-label"><i class="fas fa-chart-line me-1"></i>Expected growth or impact</p>
                        <div class="loan-purpose-text<?= $loanImpact === '' ? ' is-empty' : '' ?>"><?= $loanImpact !== '' ? nl2br(h($loanImpact)) : 'Not given' ?></div>
                    </div>
                </div>
            </div>

            <?php if ($assessment['available'] && $assessment['limit'] > 0): ?>
            <div class="ai-recommend mt-3">
                AI recommended amount: <strong><?= money($assessment['limit']) ?></strong>
            </div>
            <?php endif; ?>
        </div>

        <div class="tab-pane fade"
             id="client"
             role="tabpanel"
             aria-labelledby="client-tab">
            <div class="loan-tab-card">
                <div class="loan-tab-header">
                    <div>
                        <h5><i class="fas fa-user text-primary me-2"></i>Client Information</h5>
                        <p>Details fetched from <?= h(strtolower($clientType)) ?> record.</p>
                    </div>

                    <span class="badge badge-soft-primary px-3 py-2">
                        <?= h($clientType) ?>
                    </span>
                </div>

                <div class="info-grid">
                    <?php if ($clientSource === 'startup'): ?>

                        <div class="info-item">
                            <span class="info-label">Company Name</span>
                            <span class="info-value"><?= h($client['company_name'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">CEO Name</span>
                            <span class="info-value"><?= h($client['ceo_name'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Email</span>
                            <span class="info-value"><?= h($client['email'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Phone</span>
                            <span class="info-value"><?= h($client['phone'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Location</span>
                            <span class="info-value"><?= h($client['company_location'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Business Type</span>
                            <span class="info-value"><?= h($client['business_type'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Stage</span>
                            <span class="info-value"><?= h($client['stage'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Startup Status</span>
                            <span class="info-value"><?= h($client['startup_status'] ?? 'N/A') ?></span>
                        </div>

                    <?php elseif ($clientSource === 'member'): ?>

                        <div class="info-item">
                            <span class="info-label">Full Name</span>
                            <span class="info-value"><?= h($fullName) ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Email</span>
                            <span class="info-value"><?= h($client['email'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Phone</span>
                            <span class="info-value"><?= h($client['phone'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">NIN</span>
                            <span class="info-value"><?= h($client['nin'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Employer</span>
                            <span class="info-value"><?= h($client['employer'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Department</span>
                            <span class="info-value"><?= h($client['department'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Job Title</span>
                            <span class="info-value"><?= h($client['job_title'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Home Address</span>
                            <span class="info-value"><?= h($client['home_address'] ?? 'N/A') ?></span>
                        </div>

                    <?php elseif ($clientSource === 'customer'): ?>

                        <div class="info-item">
                            <span class="info-label">Full Name</span>
                            <span class="info-value"><?= h($fullName) ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Email</span>
                            <span class="info-value"><?= h($client['email'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Phone</span>
                            <span class="info-value"><?= h($client['phone'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">NIN</span>
                            <span class="info-value"><?= h($client['nin'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Business Name</span>
                            <span class="info-value"><?= h($client['business_name'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Location</span>
                            <span class="info-value"><?= h($client['location'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">District</span>
                            <span class="info-value"><?= h($client['district'] ?? 'N/A') ?></span>
                        </div>

                        <div class="info-item">
                            <span class="info-label">Credit Score</span>
                            <span class="info-value"><?= h($client['credit_score'] ?? 'N/A') ?></span>
                        </div>

                    <?php else: ?>

                        <div class="info-item">
                            <span class="info-label">Client</span>
                            <span class="info-value">No matching customer, member, or startup record found.</span>
                        </div>

                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="tab-pane fade"
             id="documents"
             role="tabpanel"
             aria-labelledby="documents-tab">
            <div class="loan-tab-card">
                <div class="loan-tab-header">
                    <div>
                        <h5><i class="fas fa-folder-open text-primary me-2"></i>Documents</h5>
                        <p>Everything this applicant has attached: registration files, collateral and supporting documents.</p>
                    </div>
                    <?php if ($clientSource === 'customer'): ?>
                        <div class="d-flex gap-2 flex-wrap">
                            <?= credit_import_panel((int)$client_id, 'view_loan.php?id=' . (int)$loan_id . '&tab=documents') ?>
                            <a class="btn btn-sm btn-outline-primary" href="view_client.php?user_id=<?= (int)$client_id ?>"><i class="fas fa-user me-1"></i>Client profile</a>
                        </div>
                    <?php endif; ?>
                </div>
                <?= stored_file_card_css() ?>

                <?php if ($loanAttachments): ?>
                    <h6 class="fw-bold mt-1">Attached to this loan (<?= h($loanTypeLabel) ?>)</h6>
                    <div class="table-responsive mb-3">
                        <table class="loan-table" data-no-paginate>
                            <thead><tr><th>File</th><th>Uploaded</th><th>Size</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($loanAttachments as $att): ?>
                                <tr>
                                    <td><?= h($att['original_name']) ?></td>
                                    <td><?= h(safeDate($att['created_at'] ?? '')) ?></td>
                                    <td><?= h(number_format(((int)$att['file_size']) / 1024, 0)) ?> KB</td>
                                    <td class="text-nowrap">
                                        <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="loan_attachment.php?id=<?= (int)$att['id'] ?>"><i class="fas fa-eye"></i> View</a>
                                        <a class="btn btn-sm btn-outline-secondary" href="loan_attachment.php?id=<?= (int)$att['id'] ?>&amp;download=1"><i class="fas fa-download"></i></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($collateralDesc !== '' || $collateralDoc !== ''): ?>
                    <h6 class="fw-bold mt-1">Collateral offered with this loan</h6>
                    <?php if ($collateralDesc !== ''): ?><p class="mb-2"><?= nl2br(h($collateralDesc)) ?></p><?php endif; ?>
                    <div class="sf-grid mb-3"><?= stored_file_card('Collateral evidence', $collateralDoc) ?></div>
                <?php endif; ?>

                <?php if ($regFiles): ?>
                    <h6 class="fw-bold mt-1">Registration documents</h6>
                    <div class="sf-grid mb-3">
                        <?php foreach ($regFiles as $label => $path): ?>
                            <?= stored_file_card($label, (string)$path) ?>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($clientSource !== 'customer'): ?>
                    <p class="text-muted">Registration documents for <?= h(strtolower($clientType)) ?> clients are on their profile.</p>
                <?php endif; ?>

                <?php if ($supportDocs): ?>
                    <h6 class="fw-bold mt-1">Supporting documents uploaded from the client profile</h6>
                    <div class="table-responsive mb-3">
                        <table class="loan-table" data-no-paginate>
                            <thead><tr><th>Document</th><th>Uploaded</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($supportDocs as $d): ?>
                                <tr>
                                    <td><?= h($d['title'] ?: (client_doc_types()[$d['doc_type']]['label'] ?? $d['doc_type'])) ?></td>
                                    <td><?= h(safeDate($d['created_at'] ?? '')) ?></td>
                                    <td><?= h(ucfirst((string)$d['status'])) ?></td>
                                    <td><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="client_document.php?id=<?= (int)$d['id'] ?>"><i class="fas fa-eye"></i> View</a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($creditDocs): ?>
                    <h6 class="fw-bold mt-1">Credit documents (statements, bills, business records)</h6>
                    <div class="table-responsive mb-3">
                        <table class="loan-table" data-no-paginate>
                            <thead><tr><th>Document</th><th>Uploaded</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($creditDocs as $d): ?>
                                <?php [$stText] = credit_evidence_status_label((string)$d['status']); ?>
                                <tr>
                                    <td><?= h(CREDIT_EVIDENCE_TYPES[$d['doc_type']]['label'] ?? $d['doc_type']) ?></td>
                                    <td><?= h(safeDate($d['created_at'] ?? '')) ?></td>
                                    <td><?= h($stText) ?></td>
                                    <td><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="credit_evidence_file.php?id=<?= (int)$d['id'] ?>"><i class="fas fa-eye"></i> View</a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($docCount === 0): ?>
                    <div class="loan-empty-state">
                        <i class="fas fa-folder-open fa-2x"></i>
                        <p>This applicant has not attached any documents.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade"
             id="details"
             role="tabpanel"
             aria-labelledby="details-tab">
            <div class="loan-tab-card">
                <div class="loan-tab-header">
                    <div>
                        <h5><i class="fas fa-file-invoice-dollar text-primary me-2"></i>Loan Details</h5>
                        <p>Loan dates, financial values, and current status.</p>
                    </div>
                </div>

                <div class="info-grid">
                    <div class="info-item">
                        <span class="info-label">Loan ID</span>
                        <span class="info-value">#<?= h($loan_id) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Status</span>
                        <span class="info-value"><?= h(loan_status_label($status)) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Type of Loan</span>
                        <span class="info-value"><?= h($loanTypeLabel) ?></span>
                    </div>

                    <?php if ($financingParty !== ''): ?>
                    <div class="info-item">
                        <span class="info-label"><?= $loanTypeKey === 'lpo' ? 'LPO Issued By' : 'Supplier' ?></span>
                        <span class="info-value"><?= h($financingParty) ?></span>
                    </div>
                    <?php endif; ?>

                    <div class="info-item">
                        <span class="info-label">Period</span>
                        <span class="info-value"><?= (int)($loan['loan_period'] ?? 0) ?> month(s) at <?= h(rtrim(rtrim(number_format((float)($loan['interest_rate'] ?? 0), 2), '0'), '.')) ?>%</span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Principal</span>
                        <span class="info-value"><?= money($principal) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Interest</span>
                        <span class="info-value"><?= money($interest) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Total Due</span>
                        <span class="info-value"><?= money($total_due) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Total Paid</span>
                        <span class="info-value"><?= money($total_paid) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Balance</span>
                        <span class="info-value"><?= money($loan_balance) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Payments Made</span>
                        <span class="info-value"><?= count($payments) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Issued Date</span>
                        <span class="info-value"><?= h(safeDate($issueDate)) ?></span>
                    </div>

                    <div class="info-item">
                        <span class="info-label">Due Date</span>
                        <span class="info-value"><?= h(safeDate($dueDate)) ?></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade"
             id="payments"
             role="tabpanel"
             aria-labelledby="payment-history-tab">
            <div class="loan-tab-card">
                <div class="loan-tab-header">
                    <div>
                        <h5><i class="fas fa-receipt text-primary me-2"></i>Payment History</h5>
                        <p>All payments recorded for this loan.</p>
                    </div>
                </div>

                <?php if ($payments): ?>
                    <div class="table-responsive">
                        <table class="loan-table">
                            <thead>
                            <tr>
                                <th>#</th>
                                <th>Date</th>
                                <th>Amount</th>
                                <th>Status</th>
                                <th>Slip</th>
                                <th class="text-end">Running Balance</th>
                            </tr>
                            </thead>

                            <tbody>
                            <?php $running = $total_due; ?>
                            <?php foreach ($payments as $i => $payment): ?>
                                <?php
                                $running -= (float)($payment['amount'] ?? 0);
                                $runningBalance = max($running, 0);
                                ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><?= h(safeDate($payment['datetime'] ?? '')) ?></td>
                                    <td>
                                        <strong class="text-success">
                                            <?= money($payment['amount'] ?? 0) ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <span class="badge badge-soft-secondary px-3 py-2">
                                            <?= h($payment['status'] ?? 'N/A') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (!empty($payment['slip_path'])): ?>
                                            <a href="payment_slip_file.php?id=<?= (int)$payment['id'] ?>" target="_blank" rel="noopener"
                                               class="btn btn-sm btn-ghost"><i class="fas fa-receipt me-1"></i>View slip</a>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <strong data-balance="<?= h($runningBalance) ?>">
                                            <?= money($runningBalance) ?>
                                        </strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="loan-empty-state">
                        <i class="fas fa-receipt fa-2x"></i>
                        <p>No payments have been recorded yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($discussionKind !== ''): ?>
            <div class="tab-pane fade"
                 id="discussion"
                 role="tabpanel"
                 aria-labelledby="discussion-tab">
                <div class="loan-tab-card">
                    <?php
                    $dsc = [
                        'kind'      => $discussionKind,
                        'client_id' => $discussionClient,
                        'loan_id'   => $loan_id,
                        'return'    => 'view_loan.php?id=' . $loan_id . '&tab=discussion',
                    ];
                    require __DIR__ . '/partials/discussion-panel.php';
                    ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($status !== 'CLEARED' && loan_is_disbursed($status)): ?>
            <div class="tab-pane fade"
                 id="add-payment"
                 role="tabpanel"
                 aria-labelledby="add-payment-tab">
                <div class="loan-tab-card">
                    <div class="loan-tab-header">
                        <div>
                            <h5><i class="fas fa-plus-circle text-primary me-2"></i>Add Payment</h5>
                            <p>Record a new repayment against this loan.</p>
                        </div>
                    </div>

                    <div class="payment-form-box">
                        <form id="form-add-payment-inline"
                              method="post"
                              action="added_payment.php"
                              enctype="multipart/form-data"
                              data-balance="<?= h($loan_balance) ?>">

                            <div class="row">
                                <div class="col-lg-5 col-md-7">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold" for="payment-amount">
                                            Payment Amount
                                        </label>

                                        <input type="number"
                                               id="payment-amount"
                                               name="amount"
                                               class="payment-input"
                                               step="0.01"
                                               min="1"
                                               max="<?= h($loan_balance) ?>"
                                               placeholder="Enter payment amount"
                                               required>

                                        <small class="text-muted d-block mt-1">
                                            Outstanding balance:
                                            <strong><?= money($loan_balance) ?></strong>
                                        </small>
                                    </div>
                                </div>

                                <div class="col-lg-5 col-md-7">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold" for="payment-method">Payment Method</label>
                                        <select id="payment-method" name="payment_method" class="payment-input">
                                            <option value="mobile_money">Mobile Money</option>
                                            <option value="bank_transfer">Bank deposit / transfer</option>
                                            <option value="cash">Cash at office</option>
                                            <option value="other">Other</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="col-lg-5 col-md-7">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold" for="payment-reference">Transaction ID (Optional)</label>
                                        <input type="text" id="payment-reference" name="transaction_reference"
                                               class="payment-input" maxlength="100" placeholder="e.g. mobile money or bank reference">
                                    </div>
                                </div>

                                <div class="col-lg-5 col-md-7">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold" for="payment-slip">Payment Slip</label>
                                        <input type="file" id="payment-slip" name="slip" class="payment-input"
                                               accept="image/jpeg,image/png,image/webp,application/pdf" required>
                                        <small class="text-muted d-block mt-1">Photo or PDF of the slip or receipt, up to 5 MB.</small>
                                    </div>
                                </div>
                            </div>

                            <p id="payment-feedback" class="lp-form-error" style="display:none"></p>

                            <input type="hidden" name="loan" value="<?= h($loan_id) ?>">
                            <input type="hidden" name="client_id" value="<?= h($client_id) ?>">

                            <button type="submit" name="add" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>Save Payment
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const buttons = document.querySelectorAll('#loanTabs .nav-link');
    const panes = document.querySelectorAll('#loanTabsContent .tab-pane');

    function openLoanTab(targetId) {
        buttons.forEach(btn => {
            btn.classList.remove('active');
            btn.setAttribute('aria-selected', 'false');
        });

        panes.forEach(pane => {
            pane.classList.remove('show', 'active');
            pane.style.display = 'none';
        });

        const btn = document.querySelector('#loanTabs .nav-link[data-bs-target="' + targetId + '"]');
        const pane = document.querySelector(targetId);

        if (btn) {
            btn.classList.add('active');
            btn.setAttribute('aria-selected', 'true');
        }

        if (pane) {
            pane.classList.add('show', 'active');
            pane.style.display = 'block';
        }
    }

    buttons.forEach(btn => {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();

            const target = this.getAttribute('data-bs-target');
            openLoanTab(target);
        });
    });

    const startTab = new URLSearchParams(window.location.search).get('tab');
    openLoanTab(startTab && document.getElementById(startTab) ? '#' + startTab : '#overview');
});
</script>

<?php if ($canEditLoan): ?>
<!-- Edit loan (admins) -->
<div class="modal-overlay" id="editLoanModal" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="editLoanTitle">
        <form method="POST" action="edit_loan_action.php">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-edit"></i></div>
                    <span class="modal-title-text" id="editLoanTitle">Edit loan #<?= (int)$loan_id ?></span></div>
                <button type="button" class="modal-close" data-edit-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['edit_loan_csrf']) ?>">
                <input type="hidden" name="loan_id" value="<?= (int)$loan_id ?>">
                <div class="mb-3">
                    <label class="form-label fs-sm" for="edit_amount">Amount (UGX)</label>
                    <input type="number" class="form-control" id="edit_amount" name="amount" min="10000" step="1000"
                           value="<?= h((string)(int)round((float)($loan['amount'] ?? 0))) ?>" required>
                </div>
                <?php if ($editProducts): ?>
                    <div class="mb-3">
                        <label class="form-label fs-sm" for="edit_product">Loan product</label>
                        <select class="form-select" id="edit_product" name="product_id">
                            <?php $currentProduct = (int)($loan['loan_product_id'] ?? 0); ?>
                            <?php if ($currentProduct <= 0 || !in_array($currentProduct, array_column($editProducts, 'id'), true)): ?>
                                <option value="0">Keep current terms<?= !empty($loan['loan_product_name']) ? ' (' . h($loan['loan_product_name']) . ')' : '' ?></option>
                            <?php endif; ?>
                            <?php foreach ($editProducts as $p): ?>
                                <option value="<?= (int)$p['id'] ?>" <?= $p['id'] === $currentProduct ? 'selected' : '' ?>><?= h(loan_product_label($p)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label fs-sm" for="edit_reason">Reason for the loan</label>
                    <textarea class="form-control" id="edit_reason" name="reason" rows="3" maxlength="5000"><?= h($loan['notes'] ?? '') ?></textarea>
                </div>
                <div class="mb-2">
                    <label class="form-label fs-sm" for="edit_note">Note (saved in the audit trail<?= $editLoanType === 'customer' && in_array($status, ['OFFERED', 'APPROVED'], true) ? ' and sent to the client' : '' ?>)</label>
                    <input type="text" class="form-control" id="edit_note" name="note" maxlength="1000">
                </div>
                <div class="fs-xs text-muted">
                    Interest, balances, installments and the processing fee are worked out again from the new amount.
                    <?php if ($editLoanType === 'customer' && in_array($status, ['OFFERED', 'APPROVED'], true)): ?>
                        Changing the amount or product sends the client a new offer to accept or reject before the accountant can pay out.
                    <?php endif; ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-edit-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Save changes</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('editLoanModal');
    var open = document.getElementById('btnEditLoan');
    if (!modal || !open) return;
    function setOpen(on) {
        modal.classList.toggle('open', on);
        modal.setAttribute('aria-hidden', on ? 'false' : 'true');
        document.body.style.overflow = on ? 'hidden' : '';
    }
    open.addEventListener('click', function () { setOpen(true); });
    modal.addEventListener('click', function (e) {
        if (e.target === modal || e.target.closest('[data-edit-close]')) setOpen(false);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
})();
</script>
<?php endif; ?>
<?php require 'footer.php'; ?>
<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../php/db.php';
require_once __DIR__ . '/../includes/loan_workflow.php';
require_once __DIR__ . '/../includes/loan_offers.php';
require_once __DIR__ . '/../includes/loan_products.php';
require_once __DIR__ . '/../includes/loan_info_requests.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    page_error(500, '', 'Database connection error.');
}

$conn->set_charset('utf8mb4');

if (empty($_SESSION['is_logged_in']) || empty($_SESSION['logged_in'])) {
    header('Location: ../login.php');
    exit;
}

if ((int)($_SESSION['role'] ?? 0) !== 3) {
    header('Location: ../login.php');
    exit;
}

$user_id = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);

if ($user_id <= 0) {
    header('Location: ../login.php');
    exit;
}

function esc($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($amount): string
{
    return 'UGX ' . number_format((float)$amount, 0);
}

function fetch_one(mysqli $conn, string $sql, int $id): float
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;

    $stmt->bind_param('i', $id);
    $stmt->execute();

    $res = $stmt->get_result();
    $row = $res ? $res->fetch_row() : [0];

    $stmt->close();

    return (float)($row[0] ?? 0);
}

/*
|--------------------------------------------------------------------------
| Customer profile
|--------------------------------------------------------------------------
*/
$customerStmt = $conn->prepare("
    SELECT
        c.id,
        c.user_id,
        c.phone,
        c.bank_name,
        c.bank_account,
        c.loan_limit,
        c.active,
        c.business_name,
        c.district,
        c.location,
        " . (loan_table_has_column($conn, 'customers', 'client_category') ? 'c.client_category' : "'business' AS client_category") . ",
        u.fname,
        u.lname,
        u.email,
        u.username
    FROM customers c
    INNER JOIN user u ON u.id = c.user_id
    WHERE c.user_id = ?
    LIMIT 1
");

if (!$customerStmt) {
    page_error(500, '', 'Failed to prepare customer query.');
}

$customerStmt->bind_param('i', $user_id);
$customerStmt->execute();
$customerResult = $customerStmt->get_result();
$customer = $customerResult ? $customerResult->fetch_assoc() : null;
$customerStmt->close();

require_once __DIR__ . '/nav-head.php';

if (!$customer) {
    echo '<div class="page-content">
            <div class="alert alert-danger">
                <i class="fa fa-exclamation-circle"></i>
                <span><strong>Client profile not found.</strong><br>Please contact the administrator.</span>
            </div>
          </div>';

    require_once __DIR__ . '/footer.php';
    exit;
}

// loans.client_id stores the user id (customers.user_id), not customers.id.
$client_id = (int)($customer['user_id'] ?? $user_id);
$loan_limit = (float)($customer['loan_limit'] ?? 0);
$customer_active = (int)($customer['active'] ?? 0);

$full_name = trim((string)($customer['fname'] ?? '') . ' ' . (string)($customer['lname'] ?? ''));
if ($full_name === '') {
    $full_name = (string)($customer['username'] ?? 'Client');
}

/*
|--------------------------------------------------------------------------
| Loan statistics
|--------------------------------------------------------------------------
*/
$totalLoans = fetch_one(
    $conn,
    "SELECT COALESCE(SUM(amount),0) FROM loan WHERE client_id = ?",
    $client_id
);

$totalBalance = fetch_one(
    $conn,
    "SELECT COALESCE(SUM(loan_balance),0)
     FROM loan
     WHERE client_id = ?
       AND UPPER(status) IN ('OUTSTANDING','OVERDUE')",
    $client_id
);

$totalPaid = fetch_one(
    $conn,
    "SELECT COALESCE(SUM(p.amount),0)
     FROM payments p
     INNER JOIN loan l ON l.id = p.loan_id
     WHERE l.client_id = ?
       AND UPPER(COALESCE(p.status, '')) NOT IN ('PENDING','FAILED','REJECTED','CANCELLED','REVERSED','DECLINED')",
    $client_id
);

$pendingCount = (int)fetch_one(
    $conn,
    "SELECT COUNT(*)
     FROM loan
     WHERE client_id = ?
       AND UPPER(status) = 'PENDING'",
    $client_id
);

$activeLoan = (int)fetch_one(
    $conn,
    "SELECT COUNT(*)
     FROM loan
     WHERE client_id = ?
       AND UPPER(status) NOT IN ('CLEARED','REJECTED','CANCELLED')",
    $client_id
);

$can_request_new = ($customer_active === 1 && $activeLoan < 1);

/*
|--------------------------------------------------------------------------
| Loan request modal state
|--------------------------------------------------------------------------
*/
$active_loan = null;
if (!$can_request_new && $customer_active === 1) {
    $stmt = $conn->prepare("
        SELECT id, amount, loan_balance, status
        FROM loan
        WHERE client_id = ?
          AND UPPER(status) NOT IN ('CLEARED','REJECTED','CANCELLED')
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->bind_param('i', $client_id);
    $stmt->execute();
    $active_loan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$can_request      = $can_request_new;
$is_active        = $customer_active === 1;
$is_new_onboarded = ($customer['client_category'] ?? 'business') === 'new_onboarded';
$phone            = trim((string)($customer['phone'] ?? ''));
$bank_name        = trim((string)($customer['bank_name'] ?? ''));
$bank_account     = trim((string)($customer['bank_account'] ?? ''));

// Loan products this client may choose (Admin > Loan Products).
$loan_products = loan_products_for_client($conn, $is_new_onboarded ? 'new_onboarded' : 'business');

// An offer from staff waiting for the client's answer.
loan_offers_ensure_schema($conn);
$pending_offer = null;
$stmt = $conn->prepare("SELECT * FROM loan WHERE client_id = ? AND UPPER(status) = 'OFFERED' ORDER BY id DESC LIMIT 1");
$stmt->bind_param('i', $client_id);
$stmt->execute();
$pending_offer = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($pending_offer) {
    $offer_principal = (float)($pending_offer['offer_amount'] ?? 0) ?: (float)$pending_offer['amount'];
    $offer_quote = loan_quote_for_loan($conn, $pending_offer, $offer_principal);
    if ($pending_offer['processing_fee'] !== null) {
        $offer_quote['processing_fee'] = (float)$pending_offer['processing_fee'];
        $offer_quote['net_disbursement'] = max(0.0, $offer_principal - (float)$pending_offer['processing_fee']);
    }
    if (empty($_SESSION['loan_offer_csrf'])) {
        $_SESSION['loan_offer_csrf'] = bin2hex(random_bytes(32));
    }
}

// requested_loan.php redirects back here with a message.
$flash_message = (string)($_SESSION['message'] ?? '');
$flash_type    = (string)($_SESSION['message_type'] ?? 'info');
unset($_SESSION['message'], $_SESSION['message_type']);

// A failed submission reopens the form with the error inside it.
$reopen_with_error = $flash_message !== '' && $flash_type !== 'success' && $can_request;
$open_request = $reopen_with_error || isset($_GET['request']);

/*
|--------------------------------------------------------------------------
| Loans
|--------------------------------------------------------------------------
*/
loan_info_ensure_schema($conn);
$loanStmt = $conn->prepare("
    SELECT
        id,
        client_id,
        amount,
        interest_rate,
        interest,
        loan_balance,
        loan_period,
        loan_period_unit,
        loan_method,
        phone,
        bank_name,
        bank_account,
        status,
        due_date,
        datetime,
        info_request_status,
        info_request_details
    FROM loan
    WHERE client_id = ?
    ORDER BY id DESC
");

if (!$loanStmt) {
    page_error(500, '', 'Failed to prepare loan query.');
}

$loanStmt->bind_param('i', $client_id);
$loanStmt->execute();
$loans = $loanStmt->get_result();

// Applications where we asked the client for more information.
$infoStmt = $conn->prepare("
    SELECT id, amount, info_request_details FROM loan
    WHERE client_id = ? AND UPPER(COALESCE(status, '')) IN ('PENDING', 'INFO_REQUESTED')
      AND (info_request_status = 'requested' OR UPPER(status) = 'INFO_REQUESTED')
    ORDER BY id DESC
");
$infoStmt->bind_param('i', $client_id);
$infoStmt->execute();
$info_needed = $infoStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$infoStmt->close();

if (file_exists(__DIR__ . '/services_check.php')) {
    require_once __DIR__ . '/services_check.php';
}
?>

<style>
.my-loans-page {
    padding: 1.4rem 1.5rem;
}

.loan-page-hero {
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    border-radius: var(--r-xl);
    padding: 1.4rem;
    color: #fff;
    box-shadow: var(--shadow-md);
    margin-bottom: 1rem;
}

.loan-page-hero h4 {
    color: #fff;
    font-size: 1.25rem;
    font-weight: 900;
    margin-bottom: .25rem;
}

.loan-page-hero p {
    color: rgba(255,255,255,.75);
    margin: 0;
    font-size: .86rem;
}

.loan-hero-inner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
}

.loan-summary-box {
    background: var(--body-bg);
    border: 1px dashed var(--border);
    border-radius: var(--r-lg);
    padding: 1rem;
}

.summary-line {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    border-bottom: 1px solid var(--border-light);
    padding: .48rem 0;
}

.summary-line:last-child {
    border-bottom: 0;
}

.summary-line span:first-child {
    color: var(--text-muted);
}

.summary-line span:last-child {
    color: var(--text-dark);
    font-weight: 800;
}

.loan-form-grid {
    display: grid;
    grid-template-columns: 1.4fr .9fr;
    gap: 1rem;
}

.loan-form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .85rem;
}

.modal-alert {
    display: none;
}

.loan-actions {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .35rem;
    flex-wrap: nowrap;
}

.loan-action-btn {
    border: 0;
    cursor: pointer;
}

.loan-table-min {
    min-width: 1050px;
}

@media(max-width: 900px) {
    .loan-form-grid,
    .loan-form-row {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 640px) {
    .my-loans-page {
        padding: 1rem;
    }
}

/* =========================
   CUSTOM MODALS
========================= */

.modal-overlay{
    position: fixed;
    inset: 0;
    background: rgba(15,23,42,.65);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 99999;
    padding: 1rem;
    overflow-y: auto;
}

.modal-overlay.open{
    display: flex;
}

.modal-box{
    width: 100%;
    max-width: 520px;
    background: #fff;
    border-radius: 22px;
    overflow: hidden;
    box-shadow: 0 25px 80px rgba(0,0,0,.25);
    animation: modalIn .22s ease;
}

.modal-box.md{
    max-width: 920px;
}

/* Keep the header and footer (Submit/Save buttons) on screen and scroll the
   body instead. dvh = the visible height on phones (excludes browser bars). */
.modal-overlay .modal-box{
    display: flex;
    flex-direction: column;
    max-height: calc(100vh - 2rem);
    max-height: calc(100dvh - 2rem);
    margin: auto;
}
.modal-overlay .modal-box > form{
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-height: 0;
}
.modal-overlay .modal-header,
.modal-overlay .modal-footer{
    flex-shrink: 0;
}
.modal-overlay .modal-body{
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
}
@media (max-width: 640px){
    .modal-overlay{ padding: .5rem; }
    .modal-overlay .modal-box{
        max-height: calc(100vh - 1rem);
        max-height: calc(100dvh - 1rem);
        border-radius: 16px;
    }
    .modal-overlay .modal-footer{ padding: .75rem 1rem; }
    .modal-overlay .modal-footer .btn{ flex: 1; justify-content: center; }
}

.modal-header{
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:1rem 1.2rem;
    border-bottom:1px solid #edf2f7;
    background:#fff;
}

.modal-title{
    display:flex;
    align-items:center;
    gap:.7rem;
    font-size:1rem;
    font-weight:800;
    color:#0f172a;
    margin:0;
}

.modal-ico{
    width:38px;
    height:38px;
    border-radius:12px;
    background:#eff6ff;
    color:#2563eb;
    display:flex;
    align-items:center;
    justify-content:center;
}

.modal-close{
    border:0;
    background:transparent;
    width:38px;
    height:38px;
    border-radius:10px;
    cursor:pointer;
    color:#64748b;
    transition:.2s;
}

.modal-close:hover{
    background:#f1f5f9;
    color:#0f172a;
}

.modal-body{
    padding:1.2rem;
    background:#fff;
}

.modal-footer{
    padding:1rem 1.2rem;
    border-top:1px solid #edf2f7;
    display:flex;
    justify-content:flex-end;
    gap:.7rem;
    background:#fff;
}

@keyframes modalIn{
    from{
        opacity:0;
        transform:translateY(12px) scale(.97);
    }
    to{
        opacity:1;
        transform:translateY(0) scale(1);
    }
}

/* ---------- Loan request modal ---------- */
.lr-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:1rem}
.lr-step{display:flex;gap:.75rem;align-items:flex-start}
.lr-step-no{width:30px;height:30px;border-radius:50%;background:var(--primary-xlight);color:var(--primary);font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:.85rem}
.lr-step h4{font-size:.86rem;margin:0 0 .15rem;color:var(--text-dark)}
.lr-step p{font-size:.78rem;margin:0;color:var(--text-muted)}
.lr-rates{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.25rem}
.lr-rate{border:1px solid var(--border);border-radius:var(--r);padding:.5rem .8rem;background:var(--body-bg);font-size:.8rem}
.lr-rate b{display:block;color:var(--text-dark);font-size:.92rem}
.lr-form{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:1.4rem}
.lr-section{font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:var(--primary);margin:0 0 .75rem;display:flex;align-items:center;gap:.4rem}
.lr-section:not(:first-child){margin-top:1.1rem;padding-top:1.1rem;border-top:1px dashed var(--border)}
.lr-methods{display:grid;grid-template-columns:1fr 1fr;gap:.6rem;margin-bottom:1rem}
.lr-method{position:relative;border:1.5px solid var(--border);border-radius:var(--r);padding:.7rem .8rem;cursor:pointer;display:flex;align-items:center;gap:.6rem;font-size:.85rem;font-weight:600;color:var(--text-dark);transition:border-color .15s,background .15s}
.lr-method input{position:absolute;opacity:0;pointer-events:none}
.lr-method i{color:var(--primary);width:18px;text-align:center}
.lr-method:has(input:checked){border-color:var(--primary);background:var(--primary-xlight)}
.lr-method:has(input:focus-visible){outline:2px solid var(--primary);outline-offset:2px}
.lr-input-prefix{position:relative}
.lr-input-prefix span{position:absolute;left:.85rem;top:50%;transform:translateY(-50%);font-size:.78rem;font-weight:700;color:var(--text-muted);pointer-events:none}
.lr-input-prefix .form-control{padding-left:3.1rem;font-weight:700;font-size:1rem}
.lr-summary{position:sticky;top:0;background:var(--body-bg);border:1px solid var(--border);border-radius:var(--r-lg);padding:1.1rem}
.lr-summary h5{margin:0 0 .8rem;font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted)}
.lr-row{display:flex;justify-content:space-between;gap:.75rem;font-size:.84rem;padding:.42rem 0;color:var(--text-body)}
.lr-row b{color:var(--text-dark);text-align:right}
.lr-row.total{border-top:1px solid var(--border);margin-top:.35rem;padding-top:.75rem;font-size:.95rem}
.lr-row.total b{color:var(--primary);font-size:1.1rem}
.lr-note{font-size:.75rem;color:var(--text-muted);margin-top:.9rem;line-height:1.5}
.lr-limit{height:6px;background:var(--border);border-radius:6px;overflow:hidden;margin-top:.45rem}
.lr-limit div{height:100%;width:0;background:var(--primary);transition:width .2s}
.lr-limit.over div{background:var(--danger)}
.form-control.is-invalid,.form-select.is-invalid{border-color:var(--danger)}
.lr-tabs{display:flex;flex-wrap:wrap;gap:.45rem;margin-bottom:1.1rem}
.lr-tabs[hidden],#loanRequestModal .modal-footer [hidden]{display:none!important}
.lr-tab{flex:1 1 auto;border:0;border-radius:50px;padding:.65rem .6rem;background:var(--body-bg);color:var(--text-muted);font:inherit;font-size:.82rem;font-weight:700;cursor:pointer}
.lr-tab.done{background:#dcfce7;color:#166534}
.lr-tab.active{background:var(--primary);color:#fff}
#loanRequestModal .modal-box{max-width:900px}
.lr-blocked{text-align:center;padding:1rem .5rem}
.lr-blocked i.lr-blocked-ico{font-size:2.2rem;color:var(--warning);display:block;margin-bottom:.8rem}
.lr-blocked h4{font-size:1rem;margin:0 0 .4rem;color:var(--text-dark)}
.lr-blocked p{font-size:.85rem;color:var(--text-muted);margin:0}
@media(max-width:575.98px){
    /* Under 16px, iPhones zoom in when a box is tapped. */
    .modal-overlay .form-control,.modal-overlay .form-select{font-size:16px!important;min-height:44px}
}
@media(max-width:860px){.lr-form,.lr-steps{grid-template-columns:1fr}.lr-summary{position:static}}
</style>

<?php if ($flash_message !== '' && !$reopen_with_error): ?>
    <div id="_flash" data-type="<?= esc($flash_type); ?>" style="display:none"><?= esc($flash_message); ?></div>
<?php endif; ?>

<div class="my-loans-page">

<?php foreach ($info_needed as $info_loan): ?>
    <div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:14px;padding:1rem 1.2rem;margin-bottom:1rem">
        <h5 style="margin:0 0 .4rem;font-weight:800"><i class="fa fa-paperclip"></i> More information needed for application #<?= (int)$info_loan['id']; ?></h5>
        <p style="margin:0 0 .6rem;white-space:pre-line"><?= esc($info_loan['info_request_details'] ?? ''); ?></p>
        <button type="button" class="btn btn-warning btn-edit-loan" data-id="<?= (int)$info_loan['id']; ?>">
            <i class="fa fa-upload"></i> Edit application &amp; attach files
        </button>
    </div>
<?php endforeach; ?>

<?php if ($pending_offer): ?>
    <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:14px;padding:1rem 1.2rem;margin-bottom:1rem">
        <h5 style="margin:0 0 .4rem;font-weight:800">Your loan offer is ready</h5>
        <p style="margin:0 0 .6rem">
            You asked for <?= money((float)($pending_offer['requested_amount'] ?? 0) ?: $offer_principal); ?>.
            We can offer you <strong><?= money($offer_principal); ?></strong> for <?= esc($offer_quote['term_label']); ?>.
        </p>
        <ul style="margin:0 0 .8rem;padding-left:1.1rem;font-size:.9rem">
            <li>You repay <strong><?= money($offer_quote['total_repayment']); ?></strong> (including <?= esc(rtrim(rtrim(number_format($offer_quote['interest_rate'], 2), '0'), '.')); ?>%<?= ($offer_quote['interest_rate_basis'] ?? '') === 'per_month' ? ' per month' : ''; ?> interest)</li>
            <?php if (($offer_quote['installments'] ?? 1) > 1): ?>
                <li><?= (int)$offer_quote['installments']; ?> <?= esc($offer_quote['installment_unit']); ?> installments of about <?= money($offer_quote['installment_amount']); ?></li>
            <?php endif; ?>
            <?php if (($offer_quote['penalty_rate'] ?? 0) > 0): ?>
                <li>Late payment: <?= esc(rtrim(rtrim(number_format($offer_quote['penalty_rate'], 2), '0'), '.')); ?>% of the unpaid balance for every 30 days overdue</li>
            <?php endif; ?>
            <li>Processing fee: <?= money($offer_quote['processing_fee']); ?>, taken from the payout</li>
            <li>You receive <strong><?= money($offer_quote['net_disbursement']); ?></strong></li>
        </ul>
        <form method="POST" action="loan_offer_action.php" style="display:flex;gap:.5rem;flex-wrap:wrap">
            <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['loan_offer_csrf']); ?>">
            <input type="hidden" name="loan_id" value="<?= (int)$pending_offer['id']; ?>">
            <button type="submit" name="decision" value="accept" class="btn btn-primary">Accept offer</button>
            <?php
            // Rejecting a lower offer pays what they asked for, up to their loan
            // limit. The limit is not shown to clients, so neither is the amount.
            $offer_pays_on_reject = loan_offer_reject_amount($conn, $pending_offer) > 0;
            ?>
            <?php if ($offer_pays_on_reject): ?>
                <button type="submit" name="decision" value="reject" class="btn btn-outline-secondary"
                        onclick="return confirm('Reject this offer and take the amount you asked for instead, up to the most you qualify for?')">Reject, take my requested amount</button>
            <?php else: ?>
                <button type="submit" name="decision" value="reject" class="btn btn-outline-secondary"
                        onclick="return confirm('Reject this offer? You can apply again later.')">Reject</button>
            <?php endif; ?>
        </form>
        <?php if ($offer_pays_on_reject): ?>
            <p style="margin:.6rem 0 0;font-size:.85rem">If you reject this offer, we will send the amount you asked for, up to the most you qualify for.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

    <div class="loan-page-hero">
        <div class="loan-hero-inner">
            <div>
                <h4>My Loans</h4>
                <p>View your loans, request a new loan, edit pending requests, and submit repayments.</p>
            </div>

          <button
    type="button"
    class="btn btn-secondary"
    data-open-modal="loanRequestModal"
>
    <i class="fa fa-plus"></i>
    Request New Loan
</button>
        </div>
    </div>

    <?php if ($customer_active !== 1): ?>
        <div class="alert alert-warning">
            <i class="fa fa-exclamation-triangle"></i>
            <span>Your customer profile is inactive. You cannot request a new loan until your profile is activated.</span>
        </div>
    <?php endif; ?>

    <?php if (!$can_request_new && $customer_active === 1): ?>
        <div class="alert alert-info">
            <i class="fa fa-info-circle"></i>
            <span>You currently have a pending, outstanding, or overdue loan. You can only request a new loan after the current one is cleared, rejected, or cancelled.</span>
        </div>
    <?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card c-blue">
            <div class="stat-head">
                <div>
                    <div class="stat-label">Client Name</div>
                    <div class="stat-value sm"><?= esc($full_name); ?></div>
                </div>
                <div class="stat-ico c-blue"><i class="fa fa-user"></i></div>
            </div>
        </div>

        <div class="stat-card c-purple">
            <div class="stat-head">
                <div>
                    <div class="stat-label">Total Borrowed</div>
                    <div class="stat-value sm"><?= money($totalLoans); ?></div>
                </div>
                <div class="stat-ico c-purple"><i class="fa fa-hand-holding-usd"></i></div>
            </div>
        </div>

        <div class="stat-card c-orange">
            <div class="stat-head">
                <div>
                    <div class="stat-label">Outstanding Balance</div>
                    <div class="stat-value sm"><?= money($totalBalance); ?></div>
                </div>
                <div class="stat-ico c-orange"><i class="fa fa-balance-scale"></i></div>
            </div>
        </div>

        <div class="stat-card c-teal">
            <div class="stat-head">
                <div>
                    <div class="stat-label">Total Paid</div>
                    <div class="stat-value sm"><?= money($totalPaid); ?></div>
                </div>
                <div class="stat-ico c-teal"><i class="fa fa-check-circle"></i></div>
            </div>
        </div>

        <div class="stat-card c-indigo">
            <div class="stat-head">
                <div>
                    <div class="stat-label">Pending Loans</div>
                    <div class="stat-value sm"><?= $pendingCount; ?></div>
                </div>
                <div class="stat-ico c-indigo"><i class="fa fa-clock"></i></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <div class="card-title">
                    <span class="card-dot"></span>
                    Loan History
                </div>
                <div class="card-sub">Pending loans can be edited. Outstanding or overdue loans can be paid.</div>
            </div>

            <button type="button" class="btn btn-sm btn-outline" onclick="download_table_as_csv('loanTable')">
                <i class="fa fa-download"></i>
                Export CSV
            </button>
        </div>

        <div class="card-body no-pad">
            <div class="table-wrap">
                <table class="table loan-table-min data-table" id="loanTable">
                    <thead>
                    <tr>
                        <th>#</th>
                        <th>Amount</th>
                        <th>Interest</th>
                        <th>Balance</th>
                        <th>Period</th>
                        <th>Method</th>
                        <th class="text-center">Status</th>
                        <th class="text-center">Issue Date</th>
                        <th class="text-center">Due Date</th>
                        <th class="text-center">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if ($loans && $loans->num_rows > 0): ?>
                        <?php $counter = 1; ?>
                        <?php while ($loan = $loans->fetch_assoc()): ?>
                            <?php
                            $status = strtoupper((string)$loan['status']);

                            $badgeClass = match ($status) {
                                'CLEARED' => 'badge-success',
                                'PENDING' => 'badge-warning',
                                'OUTSTANDING' => 'badge-info',
                                'OVERDUE' => 'badge-danger',
                                'REJECTED', 'CANCELLED' => 'badge-muted',
                                default => 'badge-muted',
                            };

                            $canEdit = in_array($status, ['PENDING', 'INFO_REQUESTED'], true);
                            $needsInfo = $canEdit && loan_info_is_open($loan);
                            $canPay = in_array($status, ['OUTSTANDING', 'OVERDUE'], true)
                                && (float)$loan['loan_balance'] > 0;
                            ?>

                            <tr>
                                <td><?= $counter++; ?></td>
                                <td class="td-dark"><?= money($loan['amount']); ?></td>
                                <td><?= money($loan['interest']); ?></td>
                                <td><?= money($loan['loan_balance']); ?></td>
                                <td><?= esc(loan_term_label((int)$loan['loan_period'], (string)($loan['loan_period_unit'] ?? 'month'))); ?></td>
                                <td><?= esc($loan['loan_method'] ?? '-'); ?></td>

                                <td class="text-center">
                                    <span class="badge <?= $badgeClass; ?>">
                                        <?= esc($status === 'INFO_REQUESTED' ? 'PENDING' : $status); ?>
                                    </span>
                                    <?php if ($needsInfo): ?>
                                        <div style="font-size:.72rem;color:#b45309;margin-top:.25rem">More info needed</div>
                                    <?php endif; ?>
                                </td>

                                <td class="text-center"><?= esc($loan['datetime'] ?? '-'); ?></td>
                                <td class="text-center"><?= esc($loan['due_date'] ?? '-'); ?></td>

                                <td class="text-center">
                                    <div class="loan-actions">
                                        <a
                                            href="view_loan.php?id=<?= (int)$loan['id']; ?>&user_id=<?= (int)$loan['client_id']; ?>"
                                            class="badge badge-info"
                                            title="View"
                                        >
                                            <i class="fa fa-eye"></i>
                                        </a>

                                        <?php if ($canEdit): ?>
                                            <button
                                                type="button"
                                                class="badge badge-warning loan-action-btn btn-edit-loan"
                                                data-id="<?= (int)$loan['id']; ?>"
                                                title="Edit Pending Loan"
                                            >
                                                <i class="fa fa-edit"></i>
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($canPay): ?>
                                            <button
                                                type="button"
                                                class="badge badge-success loan-action-btn btn-pay-loan"
                                                data-id="<?= (int)$loan['id']; ?>"
                                                data-balance="<?= esc($loan['loan_balance']); ?>"
                                                title="Pay Loan"
                                            >
                                                <i class="fa fa-credit-card"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="10">
                                <div class="empty-state">
                                    <i class="fa fa-folder-open"></i>
                                    <h3>No loans found</h3>
                                    <p>Your loan history will appear here.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php /* Outside the check below: Edit and Pay in the loans table need it too. */ ?>
<?= loan_products_script($loan_products); ?>
<?php if (!$can_request): ?>
<!-- Not eligible: explain why instead of a dead button -->
<div class="modal-overlay" id="loanRequestModal">
    <div class="modal-box sm">
        <div class="modal-header">
            <div class="modal-title">
                <span class="modal-ico"><i class="fas fa-info-circle"></i></span>
                New Loan Request
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div class="lr-blocked">
                <i class="fas fa-pause-circle lr-blocked-ico"></i>
                <?php if (!$is_active): ?>
                    <h4>Your profile is inactive</h4>
                    <p>Please contact the administrator to activate your profile before requesting a loan.</p>
                <?php else: ?>
                    <h4>You have a loan in progress</h4>
                    <p>
                        Loan #<?= (int)$active_loan['id']; ?> (<?= money($active_loan['amount']); ?>) is
                        <strong><?= esc(strtolower((string)$active_loan['status'])); ?></strong>.
                        You can request a new loan once it is cleared<?= strtoupper((string)$active_loan['status']) === 'PENDING' ? ', or cancel the pending request' : ''; ?>.
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-ghost" data-close-modal>Close</button>
            <?php if ($active_loan): ?>
                <a href="<?= strtoupper((string)$active_loan['status']) === 'PENDING' ? 'pending_loans' : 'view_loan.php?id=' . (int)$active_loan['id']; ?>" class="btn btn-primary">View loan</a>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php else: ?>
<!-- Loan Request Modal -->
<div class="modal-overlay" id="loanRequestModal">
    <div class="modal-box md">
        <form method="post" enctype="multipart/form-data" action="requested_loan.php" id="loanRequestForm" novalidate>
            <div class="modal-header">
                <div class="modal-title">
                    <span class="modal-ico"><i class="fas fa-file-invoice-dollar"></i></span>
                    New Loan Request
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="alert alert-danger" id="lrError" <?= $reopen_with_error ? '' : 'style="display:none"'; ?>>
                    <i class="fas fa-exclamation-circle"></i>
                    <span><?= $reopen_with_error ? esc($flash_message) : ''; ?></span>
                </div>

                <!-- Each [data-step] is one tab; without JavaScript they show as one long form. -->
                <div class="lr-tabs" id="lrTabs" role="tablist" aria-label="Sections of the form" hidden></div>

                <div class="lr-form">
                    <div>
                        <div data-step="Loan">
                        <div class="lr-section"><i class="fas fa-calculator"></i> Loan details</div>

                        <div class="form-group">
                            <label for="amount" class="form-label">Amount</label>
                            <div class="lr-input-prefix">
                                <span>UGX</span>
                                <input type="text" class="form-control" id="amount" name="amount" placeholder="0" inputmode="decimal" autocomplete="off" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="loan_product" class="form-label">Loan product</label>
                            <?php if ($loan_products): ?>
                                <select class="form-select" id="loan_product" name="product_id" required>
                                    <option value="">Select a loan product</option>
                                    <?php foreach ($loan_products as $product): ?>
                                        <option value="<?= (int)$product['id']; ?>"><?= esc(loan_product_label($product)); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-help" id="lrProductHelp"></div>
                            <?php else: ?>
                                <div class="alert alert-warning mb-0">No loan products are available right now. Please contact us.</div>
                                <input type="hidden" id="loan_product" name="product_id" value="">
                            <?php endif; ?>
                        </div>

                        </div>

                        <div data-step="Reason">
                        <div class="lr-section"><i class="fas fa-bullseye"></i> About the loan</div>

                        <div class="form-group">
                            <label for="loan_reason" class="form-label">Reason for the loan</label>
                            <textarea class="form-control" id="loan_reason" name="loan_reason" rows="3" maxlength="1000" required placeholder="e.g. Buy more stock for my shop before the school term starts"></textarea>
                        </div>

                        <div class="form-group">
                            <label for="expected_impact" class="form-label">Expected growth or impact</label>
                            <textarea class="form-control" id="expected_impact" name="expected_impact" rows="3" maxlength="1000" required placeholder="e.g. Sell twice as much each week and hire one more worker"></textarea>
                            <div class="form-help">If the loan is approved, what do you expect to achieve with it?</div>
                        </div>

                        <div class="form-group">
                            <label for="has_existing_loans" class="form-label"><?= esc(LOAN_EXISTING_LOANS_QUESTION); ?></label>
                            <select class="form-select" id="has_existing_loans" name="has_existing_loans" data-existing-loans-box="existing_loans_box" required>
                                <option value="">Choose</option>
                                <option value="no">No</option>
                                <option value="yes">Yes</option>
                            </select>
                            <div class="form-help"><?= esc(LOAN_EXISTING_LOANS_HINT); ?></div>
                        </div>

                        <div class="form-group" id="existing_loans_box" hidden>
                            <label for="existing_loans_details" class="form-label">About your other loans</label>
                            <textarea class="form-control" id="existing_loans_details" name="existing_loans_details" rows="3" maxlength="1000"
                                      placeholder="e.g. Centenary Bank, UGX 2,000,000 left, paying UGX 250,000 a month"></textarea>
                            <div class="form-help"><?= esc(LOAN_EXISTING_LOANS_DETAILS_HINT); ?></div>
                        </div>

                        </div>

                        <div data-step="Payout">
                        <div class="lr-section"><i class="fas fa-wallet"></i> Receive money via</div>

                        <div class="lr-methods">
                            <label class="lr-method">
                                <input type="radio" name="loan_method" value="Mobile Money" <?= $phone !== '' || $bank_account === '' ? 'checked' : ''; ?>>
                                <i class="fas fa-mobile-alt"></i> Mobile Money
                            </label>
                            <label class="lr-method">
                                <input type="radio" name="loan_method" value="Bank Transfer" <?= $phone === '' && $bank_account !== '' ? 'checked' : ''; ?>>
                                <i class="fas fa-university"></i> Bank Transfer
                            </label>
                        </div>

                        <div class="form-group" data-method="Mobile Money">
                            <label for="phone" class="form-label">Mobile Money number</label>
                            <input type="tel" class="form-control" id="phone" name="phone" value="<?= esc($phone); ?>" placeholder="e.g. 0772 123456">
                        </div>

                        <div class="grid-2" data-method="Bank Transfer">
                            <div class="form-group">
                                <label for="bank_name" class="form-label">Bank name</label>
                                <input type="text" class="form-control" id="bank_name" name="bank_name" value="<?= esc($bank_name); ?>" placeholder="e.g. Stanbic Bank">
                            </div>
                            <div class="form-group">
                                <label for="bank_account" class="form-label">Account number</label>
                                <input type="text" class="form-control" id="bank_account" name="bank_account" value="<?= esc($bank_account); ?>" placeholder="e.g. 9030012345678">
                            </div>
                        </div>

                        </div>

                        <?php if ($is_new_onboarded): ?>
                            <div data-step="Collateral">
                            <div class="lr-section"><i class="fas fa-shield-alt"></i> Collateral</div>
                            <div class="form-group">
                                <label for="collateral_description" class="form-label">Description</label>
                                <textarea class="form-control" id="collateral_description" name="collateral_description" rows="3" required placeholder="e.g. Motorcycle UBF 123K, logbook in my name"></textarea>
                            </div>
                            <div class="form-group">
                                <label for="collateral_document" class="form-label">Evidence</label>
                                <input class="form-control" type="file" id="collateral_document" name="collateral_document" accept=".jpg,.jpeg,.png,.pdf" required>
                                <div class="form-help">JPG, PNG or PDF, up to 5 MB.</div>
                            </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <aside>
                        <div class="lr-summary">
                            <h5>Loan summary</h5>
                            <div class="lr-row"><span>Amount</span><b id="sumAmount">UGX 0.00</b></div>
                            <div class="lr-row"><span>Period</span><b id="sumPeriod">-</b></div>
                            <div class="lr-row"><span>Interest rate</span><b id="sumRate">-</b></div>
                            <div class="lr-row"><span>Interest</span><b id="sumInterest">UGX 0.00</b></div>
                            <div class="lr-row"><span>Processing fee</span><b id="sumFee">-</b></div>
                            <div class="lr-row"><span>You receive</span><b id="sumNet">-</b></div>
                            <div class="lr-row"><span>Installments</span><b id="sumInstallments">-</b></div>
                            <div class="lr-row"><span>Late penalty</span><b id="sumPenalty">-</b></div>
                            <div class="lr-row total"><span>Total repayable</span><b id="sumTotal">UGX 0.00</b></div>
                            <div class="lr-note">
                                <i class="fas fa-info-circle"></i>
                                Your request is submitted as <strong>PENDING</strong> and reviewed by a loan officer.
                                You can edit or cancel it from Pending Loans until then.
                            </div>
                        </div>
                    </aside>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" id="lrCancel" data-close-modal>Cancel</button>
                <button type="button" class="btn btn-ghost" id="lrBack" hidden><i class="fas fa-arrow-left"></i> Back</button>
                <button type="button" class="btn btn-primary" id="lrNext" hidden></button>
                <button type="submit" class="btn btn-primary" id="lrSubmit">
                    <i class="fas fa-paper-plane"></i> Submit Request
                </button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const MODAL_ID = 'loanRequestModal';

    const form = document.getElementById('loanRequestForm');
    const amountInput = document.getElementById('amount');
    const periodInput = document.getElementById('loan_product');
    const errorBox = document.getElementById('lrError');
    const submitBtn = document.getElementById('lrSubmit');
    const $id = (id) => document.getElementById(id);

    const toNumber = (v) => parseFloat(String(v || '').replace(/[^\d.]/g, '')) || 0;
    const money = (v) => 'UGX ' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });


    function method() {
        const checked = form.querySelector('input[name="loan_method"]:checked');
        return checked ? checked.value : '';
    }

    function showError(message, field) {
        form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
        errorBox.querySelector('span').textContent = message || '';
        errorBox.style.display = message ? '' : 'none';
        if (field) {
            field.classList.add('is-invalid');
            field.focus();
        }
        return false;
    }

    function toggleMethod() {
        const current = method();
        form.querySelectorAll('[data-method]').forEach((el) => {
            el.style.display = el.dataset.method === current ? '' : 'none';
        });
    }

    function update() {
        const amount = toNumber(amountInput.value);
        const product = LoanProducts.get(periodInput.value);
        const q = LoanProducts.quote(product, amount);
        const help = $id('lrProductHelp');

        $id('sumAmount').textContent = money(amount);
        $id('sumPeriod').textContent = product ? product.term_label : '-';
        $id('sumRate').textContent = product ? LoanProducts.rateLabel(product) : '-';
        $id('sumInterest').textContent = money(q ? q.interest : 0);
        $id('sumFee').textContent = product ? money(q ? q.fee : product.processing_fee) : '-';
        $id('sumNet').textContent = q ? money(q.net) : '-';
        $id('sumInstallments').textContent = q ? q.installments + ' × ' + money(q.installment) + ' (' + product.repayment_frequency + ')' : '-';
        $id('sumPenalty').textContent = product ? (product.penalty_rate > 0 ? product.penalty_rate + '% / 30 days late' : 'None') : '-';
        $id('sumTotal').textContent = money(q ? q.total : amount);
        if (help) {
            help.textContent = product
                ? (product.description ? product.description + ' ' : '') + 'Amount: UGX ' + Number(product.minimum_amount).toLocaleString()
                    + (product.maximum_amount > 0 ? ' to UGX ' + Number(product.maximum_amount).toLocaleString() : ' or more') + '.'
                : '';
        }

    }

    amountInput.addEventListener('input', function () {
        // Thousands separators while typing.
        const raw = this.value.replace(/[^\d.]/g, '');
        if (raw !== '') {
            const parts = raw.split('.');
            parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            this.value = parts.slice(0, 2).join('.');
        }
        this.classList.remove('is-invalid');
        update();
    });
    periodInput.addEventListener('change', update);
    form.querySelectorAll('input[name="loan_method"]').forEach((r) => r.addEventListener('change', toggleMethod));

    /* What is still missing on a tab: [message, field], or null when it is complete. */
    function problem(step) {
        const empty = (id) => !$id(id).value.trim();
        if (step === 'Loan') {
            const amount = toNumber(amountInput.value);
            if (amount <= 0) return ['Please enter the amount you want to borrow.', amountInput];
            if (!periodInput.value) return ['Please choose a loan product.', periodInput];
            const productError = LoanProducts.amountError(LoanProducts.get(periodInput.value), amount);
            return productError ? [productError, amountInput] : null;
        }
        if (step === 'Reason') {
            if (empty('loan_reason')) return ['Please tell us the reason for the loan.', $id('loan_reason')];
            if (empty('expected_impact')) return ['Please tell us the growth or impact you expect from the loan.', $id('expected_impact')];
            if (!$id('has_existing_loans').value) return ['Please tell us if you have any other loans right now.', $id('has_existing_loans')];
            if ($id('has_existing_loans').value === 'yes' && empty('existing_loans_details')) return ['Please tell us about your other loans: who you owe, how much is left and what you pay each month.', $id('existing_loans_details')];
            return null;
        }
        if (step === 'Payout') {
            if (method() === 'Mobile Money' && empty('phone')) return ['Please enter your Mobile Money number.', $id('phone')];
            if (method() === 'Bank Transfer') {
                if (empty('bank_name')) return ['Please enter your bank name.', $id('bank_name')];
                if (empty('bank_account')) return ['Please enter your account number.', $id('bank_account')];
            }
            return null;
        }
        const file = $id('collateral_document');
        if (empty('collateral_description')) return ['Please describe your collateral.', $id('collateral_description')];
        if (!file.files.length) return ['Please upload collateral evidence.', file];
        if (file.files[0].size > 5 * 1024 * 1024) return ['Collateral evidence must be 5 MB or smaller.', file];
        return null;
    }

    // The sections as tabs. Next checks the open tab; submitting checks them all.
    const steps = Array.from(form.querySelectorAll('[data-step]'));
    const tabBar = $id('lrTabs');
    let current = 0;

    steps.forEach((step, i) => {
        const tab = document.createElement('button');
        tab.type = 'button';
        tab.className = 'lr-tab';
        tab.textContent = step.dataset.step;
        tab.setAttribute('role', 'tab');
        tab.addEventListener('click', () => { showError(''); showStep(i); });
        step.setAttribute('role', 'tabpanel');
        tabBar.appendChild(tab);
    });

    function showStep(i) {
        current = i;
        const last = i === steps.length - 1;
        steps.forEach((step, n) => {
            const tab = tabBar.children[n];
            step.hidden = n !== i;
            tab.classList.toggle('active', n === i);
            tab.classList.toggle('done', !problem(step.dataset.step));
            tab.setAttribute('aria-selected', n === i ? 'true' : 'false');
        });
        $id('lrCancel').hidden = i > 0;
        $id('lrBack').hidden = i === 0;
        $id('lrNext').hidden = last;
        submitBtn.hidden = !last;
        if (!last) $id('lrNext').innerHTML = 'Next: ' + steps[i + 1].dataset.step + ' <i class="fas fa-arrow-right"></i>';
        form.querySelector('.modal-body').scrollTop = 0;
    }

    /* Opens the tab with the problem and points at the field. */
    function stopAt(i, found) {
        showStep(i);
        return showError(found[0], found[1]);
    }

    function goNext() {
        const found = problem(steps[current].dataset.step);
        if (found) return stopAt(current, found);
        showError('');
        showStep(current + 1);
    }

    $id('lrNext').addEventListener('click', goNext);
    $id('lrBack').addEventListener('click', () => { showError(''); showStep(current - 1); });
    tabBar.hidden = false;
    showStep(0);

    form.addEventListener('submit', function (e) {
        if (current < steps.length - 1) { // Enter pressed on an earlier tab
            e.preventDefault();
            goNext();
            return;
        }
        for (let i = 0; i < steps.length; i++) {
            const found = problem(steps[i].dataset.step);
            if (found) { e.preventDefault(); return stopAt(i, found); }
        }

        const amount = toNumber(amountInput.value);
        showError('');
        amountInput.value = String(amount);
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';
    });

    // Browser back-button restores the page from cache with the button disabled.
    window.addEventListener('pageshow', function () {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Request';
    });

    toggleMethod();
    update();
})();
</script>
<?php endif; ?>
<!-- Edit Loan Modal -->
<div class="modal-overlay" id="editLoanModal">
    <div class="modal-box md">
        <form id="editLoanForm" class="ajax-loan-form">
            <input type="hidden" name="action" value="update_pending_loan">
            <input type="hidden" name="loan_id" id="edit_loan_id">

            <div class="modal-header">
                <h5 class="modal-title">
                    <span class="modal-ico"><i class="fa fa-edit"></i></span>
                    Edit Pending Loan
                </h5>
                <button type="button" class="modal-close" data-close-modal>
                    <i class="fa fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="alert modal-alert" role="alert"></div>

                <div id="edit_info_box" style="display:none;background:#fff7ed;border:1px solid #fed7aa;border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem">
                    <strong><i class="fa fa-paperclip"></i> We need more information:</strong>
                    <div id="edit_info_details" style="white-space:pre-line;margin-top:.3rem"></div>
                </div>

                <div class="loan-form-grid">
                    <div>
                        <div class="form-group">
                            <label class="form-label">Loan Amount</label>
                            <input type="text" class="form-control amount-input" name="amount" id="edit_amount" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Loan Product</label>
                            <select class="form-select period-input" name="product_id" id="edit_loan_period" required>
                                <option value="">Select a loan product</option>
                                <?php foreach ($loan_products as $product): ?>
                                    <option value="<?= (int)$product['id']; ?>"><?= esc(loan_product_label($product)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Disbursement Method</label>
                            <select class="form-select method-input" name="loan_method" id="edit_loan_method" required>
                                <option value="">Select method</option>
                                <option value="Mobile Money">Mobile Money</option>
                                <option value="Bank Transfer">Bank Transfer</option>
                            </select>
                        </div>

                        <div class="method-mobile" style="display:none;">
                            <div class="form-group">
                                <label class="form-label">Mobile Money Number</label>
                                <input type="text" class="form-control phone-input" name="phone" id="edit_phone">
                            </div>
                        </div>

                        <div class="method-bank" style="display:none;">
                            <div class="loan-form-row">
                                <div class="form-group">
                                    <label class="form-label">Bank Name</label>
                                    <input type="text" class="form-control bank-name-input" name="bank_name" id="edit_bank_name">
                                </div>

                                <div class="form-group">
                                    <label class="form-label">Bank Account</label>
                                    <input type="text" class="form-control bank-account-input" name="bank_account" id="edit_bank_account">
                                </div>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="edit_loan_reason">Reason for the loan</label>
                            <textarea class="form-control" id="edit_loan_reason" name="loan_reason" rows="3" maxlength="1000" required></textarea>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="edit_expected_impact">Expected growth or impact</label>
                            <textarea class="form-control" id="edit_expected_impact" name="expected_impact" rows="3" maxlength="1000" required
                                      placeholder="If the loan is approved, what do you expect to achieve with it?"></textarea>
                        </div>

                        <div class="form-group">
                            <label for="edit_has_existing_loans" class="form-label"><?= esc(LOAN_EXISTING_LOANS_QUESTION); ?></label>
                            <select class="form-select" id="edit_has_existing_loans" name="has_existing_loans" data-existing-loans-box="edit_existing_loans_box" required>
                                <option value="">Choose</option>
                                <option value="no">No</option>
                                <option value="yes">Yes</option>
                            </select>
                            <div class="form-help"><?= esc(LOAN_EXISTING_LOANS_HINT); ?></div>
                        </div>

                        <div class="form-group" id="edit_existing_loans_box" hidden>
                            <label for="edit_existing_loans_details" class="form-label">About your other loans</label>
                            <textarea class="form-control" id="edit_existing_loans_details" name="existing_loans_details" rows="3" maxlength="1000"
                                      placeholder="e.g. Centenary Bank, UGX 2,000,000 left, paying UGX 250,000 a month"></textarea>
                            <div class="form-help"><?= esc(LOAN_EXISTING_LOANS_DETAILS_HINT); ?></div>
                        </div>
                    </div>

                    <div>
                        <div class="loan-summary-box">
                            <h6 class="mb-3">Updated Summary</h6>
                            <div class="summary-line"><span>Amount</span><span class="summary-amount">UGX 0</span></div>
                            <div class="summary-line"><span>Rate</span><span class="summary-rate">0%</span></div>
                            <div class="summary-line"><span>Interest</span><span class="summary-interest">UGX 0</span></div>
                            <div class="summary-line"><span>Total Repayable</span><span class="summary-total">UGX 0</span></div>
                        </div>

                        <div class="form-group" style="margin-top:1rem">
                            <label class="form-label" for="edit_info_files">Attach files</label>
                            <input type="file" class="form-control" name="info_files[]" id="edit_info_files" multiple
                                   accept="application/pdf,image/jpeg,image/png,image/webp">
                            <div class="form-help">PDF or photos, up to <?= (int)LOAN_ATTACHMENT_MAX_FILES; ?> files of 8 MB each.</div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="edit_info_note">Message to our team (optional)</label>
                            <textarea class="form-control" name="info_note" id="edit_info_note" rows="3" maxlength="2000"
                                      placeholder="Anything you want to explain about the files or changes"></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-close-modal>Close</button>
                <button type="submit" class="btn btn-warning btn-submit">Update Pending Loan</button>
            </div>
        </form>
    </div>
</div>

<!-- Pay Loan Modal -->
<div class="modal-overlay" id="payLoanModal">
    <div class="modal-box">
        <form id="payLoanForm">
            <input type="hidden" name="action" value="pay_loan">
            <input type="hidden" name="loan_id" id="pay_loan_id">

            <div class="modal-header">
                <h5 class="modal-title">
                    <span class="modal-ico"><i class="fa fa-credit-card"></i></span>
                    Pay Loan
                </h5>
                <button type="button" class="modal-close" data-close-modal>
                    <i class="fa fa-times"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="alert modal-alert" role="alert"></div>

                <div class="form-group">
                    <label class="form-label">Outstanding Balance</label>
                    <input type="text" class="form-control" id="pay_balance_display" readonly>
                </div>

                <div class="form-group">
                    <label class="form-label">Payment Amount</label>
                    <input type="text" class="form-control" name="amount" id="pay_amount" required placeholder="e.g. 50,000">
                </div>

                <div class="form-group">
                    <label class="form-label">Payment Method</label>
                    <select class="form-select" name="payment_method" required>
                        <option value="">Select method</option>
                        <option value="mobile_money">Mobile Money</option>
                        <option value="bank_transfer">Bank deposit / transfer</option>
                        <option value="cash">Cash at office</option>
                        <option value="other">Other</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Transaction Number</label>
                    <input type="text" class="form-control" name="reference" maxlength="100" required placeholder="e.g. MP240312.1234.A56789">
                </div>

                <div class="form-group">
                    <label class="form-label" for="pay_slip">Payment Slip</label>
                    <input type="file" class="form-control" id="pay_slip" name="slip" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                    <div class="form-help">Photo or screenshot of the receipt (JPG, PNG, WebP or PDF, max 5 MB).</div>
                </div>

                <div class="alert alert-info">
                    <i class="fa fa-info-circle"></i>
                    <span>Pay first, then send the details here. A loan officer checks your slip, then your balance is updated.</span>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-close-modal>Close</button>
                <button type="submit" class="btn btn-success btn-submit">Submit Payment</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    'use strict';

    const PROCESS_URL = 'includes/process-loans.php';

    function toNumber(value) {
        return parseFloat(String(value ?? '').replace(/,/g, '').replace(/[^\d.]/g, '')) || 0;
    }

    function formatMoney(amount) {
        return 'UGX ' + Number(amount || 0).toLocaleString(undefined, {
            maximumFractionDigits: 0
        });
    }

    function formatInputMoney(input) {
        const raw = input.value.replace(/,/g, '').replace(/[^\d.]/g, '');

        if (raw === '') {
            input.value = '';
            return;
        }

        const parts = raw.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        input.value = parts.join('.');
    }

    const IS_NEW_ONBOARDED_CLIENT = <?= json_encode($is_new_onboarded); ?>;


    function showAlert(container, message, type = 'danger') {
        if (!container) return;

        container.className = 'alert modal-alert alert-' + type;
        container.textContent = message;
        container.style.display = 'flex';
    }

    function clearAlert(container) {
        if (!container) return;

        container.style.display = 'none';
        container.className = 'alert modal-alert';
        container.textContent = '';
    }

    function openModal(modalId) {
        const modal = document.getElementById(modalId);

        if (!modal) {
            alert('Modal not found: ' + modalId);
            return;
        }

        const alertBox = modal.querySelector('.modal-alert');
        clearAlert(alertBox);

        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(modal) {
        if (!modal) return;

        modal.classList.remove('open');

        if (!document.querySelector('.modal-overlay.open')) {
            document.body.style.overflow = '';
        }
    }

    document.addEventListener('click', function (e) {
        const openBtn = e.target.closest('[data-open-modal]');

        if (openBtn) {
            e.preventDefault();

            const modalId = openBtn.getAttribute('data-open-modal');
            openModal(modalId);
            return;
        }

        const closeBtn = e.target.closest('[data-close-modal]');

        if (closeBtn) {
            e.preventDefault();

            const modal = closeBtn.closest('.modal-overlay');
            closeModal(modal);
            return;
        }

        if (e.target.classList.contains('modal-overlay')) {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay.open').forEach(function (modal) {
                closeModal(modal);
            });
        }
    });

    function setupLoanForm(form) {
        const amountInput = form.querySelector('.amount-input');
        const periodInput = form.querySelector('.period-input');
        const methodInput = form.querySelector('.method-input');
        const mobileSection = form.querySelector('.method-mobile');
        const bankSection = form.querySelector('.method-bank');
        const phoneInput = form.querySelector('.phone-input');
        const bankNameInput = form.querySelector('.bank-name-input');
        const bankAccountInput = form.querySelector('.bank-account-input');
        const summaryAmount = form.querySelector('.summary-amount');
        const summaryRate = form.querySelector('.summary-rate');
        const summaryInterest = form.querySelector('.summary-interest');
        const summaryTotal = form.querySelector('.summary-total');
        const alertBox = form.querySelector('.modal-alert');

        function updateSummary() {
            const amount = toNumber(amountInput?.value);
            const product = LoanProducts.get(periodInput?.value);
            const q = LoanProducts.quote(product, amount);

            if (summaryAmount) summaryAmount.textContent = formatMoney(amount);
            if (summaryRate) summaryRate.textContent = product ? LoanProducts.rateLabel(product) : '-';
            if (summaryInterest) summaryInterest.textContent = formatMoney(q ? q.interest : 0);
            if (summaryTotal) summaryTotal.textContent = formatMoney(q ? q.total : amount);
        }

        function toggleMethodFields() {
            const method = methodInput ? methodInput.value : '';

            if (mobileSection) mobileSection.style.display = 'none';
            if (bankSection) bankSection.style.display = 'none';

            if (phoneInput) phoneInput.required = false;
            if (bankNameInput) bankNameInput.required = false;
            if (bankAccountInput) bankAccountInput.required = false;

            if (method === 'Mobile Money') {
                if (mobileSection) mobileSection.style.display = 'block';
                if (phoneInput) phoneInput.required = true;
            }

            if (method === 'Bank Transfer') {
                if (bankSection) bankSection.style.display = 'block';
                if (bankNameInput) bankNameInput.required = true;
                if (bankAccountInput) bankAccountInput.required = true;
            }
        }

        if (amountInput) {
            amountInput.addEventListener('input', function () {
                formatInputMoney(amountInput);
                updateSummary();
            });
        }

        if (periodInput) {
            periodInput.addEventListener('change', updateSummary);
        }

        if (methodInput) {
            methodInput.addEventListener('change', toggleMethodFields);
        }

        toggleMethodFields();
        updateSummary();

        form.addEventListener('submit', async function (e) {
            e.preventDefault();

            clearAlert(alertBox);

            const amount = toNumber(amountInput?.value);

            if (amount <= 0) {
                showAlert(alertBox, 'Please enter a valid loan amount.');
                return;
            }


            const formData = new FormData(form);
            formData.set('amount', amount);

            const btn = form.querySelector('.btn-submit');
            const originalText = btn ? btn.textContent.trim() : '';

            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Processing...';
            }

            try {
                const response = await fetch(PROCESS_URL, {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();

                if (!data.success) {
                    showAlert(alertBox, data.message || 'Request failed.');
                    return;
                }

                showAlert(alertBox, data.message || 'Saved successfully.', 'success');

                setTimeout(function () {
                    window.location.reload();
                }, 900);

            } catch (error) {
                showAlert(alertBox, 'Network error. Please try again.');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = originalText;
                }
            }
        });
    }

    document.querySelectorAll('.ajax-loan-form').forEach(setupLoanForm);

    document.querySelectorAll('.btn-edit-loan').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const loanId = this.dataset.id;

            const formData = new FormData();
            formData.append('action', 'get_loan');
            formData.append('loan_id', loanId);

            try {
                const response = await fetch(PROCESS_URL, {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();

                if (!data.success) {
                    alert(data.message || 'Failed to load loan.');
                    return;
                }

                const loan = data.loan || {};

                document.getElementById('edit_loan_id').value = loan.id || '';
                const infoBox = document.getElementById('edit_info_box');
                const infoOpen = loan.info_request_status === 'requested' || String(loan.status || '').toUpperCase() === 'INFO_REQUESTED';
                infoBox.style.display = infoOpen ? '' : 'none';
                document.getElementById('edit_info_details').textContent = loan.info_request_details || '';
                document.getElementById('edit_info_files').value = '';
                document.getElementById('edit_info_note').value = '';
                // Pending requests made before products existed have none: the client picks one.
                document.getElementById('edit_loan_period').value = loan.loan_product_id || '';
                document.getElementById('edit_loan_method').value = loan.loan_method || '';
                document.getElementById('edit_phone').value = loan.phone || '';
                document.getElementById('edit_bank_name').value = loan.bank_name || '';
                document.getElementById('edit_bank_account').value = loan.bank_account || '';
                document.getElementById('edit_loan_reason').value = loan.notes || '';
                document.getElementById('edit_expected_impact').value = loan.expected_impact || '';
                document.getElementById('edit_has_existing_loans').value = loan.has_existing_loans || '';
                document.getElementById('edit_existing_loans_details').value = loan.existing_loans_details || '';
                document.getElementById('edit_has_existing_loans').dispatchEvent(new Event('change', { bubbles: true }));

                const amountInput = document.getElementById('edit_amount');
                amountInput.value = String(parseFloat(loan.amount) || 0);
                amountInput.dispatchEvent(new Event('input', { bubbles: true }));

                document.getElementById('edit_loan_method').dispatchEvent(new Event('change', { bubbles: true }));

                openModal('editLoanModal');

            } catch (error) {
                alert('Network error. Please try again.');
            }
        });
    });

    document.querySelectorAll('.btn-pay-loan').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const payModal = document.getElementById('payLoanModal');
            const alertBox = payModal.querySelector('.modal-alert');

            clearAlert(alertBox);

            document.getElementById('pay_loan_id').value = this.dataset.id || '';
            document.getElementById('pay_balance_display').value = formatMoney(toNumber(this.dataset.balance));
            document.getElementById('pay_amount').value = '';

            const methodSel = payModal.querySelector('[name="payment_method"]');
            const refInput = payModal.querySelector('[name="reference"]');

            if (methodSel) methodSel.value = '';
            if (refInput) refInput.value = '';
            document.getElementById('pay_slip').value = '';

            openModal('payLoanModal');
        });
    });

    const payAmountInput = document.getElementById('pay_amount');

    if (payAmountInput) {
        payAmountInput.addEventListener('input', function () {
            formatInputMoney(this);
        });
    }

    const payLoanForm = document.getElementById('payLoanForm');

    if (payLoanForm) {
        payLoanForm.addEventListener('submit', async function (e) {
            e.preventDefault();

            const form = this;
            const alertBox = form.querySelector('.modal-alert');

            clearAlert(alertBox);

            const amount = toNumber(document.getElementById('pay_amount').value);

            if (amount <= 0) {
                showAlert(alertBox, 'Please enter a valid payment amount.');
                return;
            }

            const formData = new FormData(form);
            formData.set('amount', amount);

            const btn = form.querySelector('.btn-submit');
            const originalText = btn ? btn.textContent.trim() : '';
            let saved = false;

            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Processing...';
            }

            try {
                const response = await fetch(PROCESS_URL, {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();

                if (!data.success) {
                    showAlert(alertBox, data.message || 'Payment failed.');
                    return;
                }

                showAlert(alertBox, data.message || 'Payment submitted successfully.', 'success');

                saved = true; // Keeps the button off, so a second click cannot send it twice.
                setTimeout(function () {
                    window.location.reload();
                }, 2500);

            } catch (error) {
                showAlert(alertBox, 'Network error. Please try again.');
            } finally {
                if (btn && !saved) {
                    btn.disabled = false;
                    btn.textContent = originalText;
                }
            }
        });
    }

    window.download_table_as_csv = function (tableId, sep = ',') {
        const table = document.getElementById(tableId);
        if (!table) return;

        const csv = Array.from(table.querySelectorAll('tr')).map(function (row) {
            return Array.from(row.querySelectorAll('td, th')).map(function (cell) {
                return '"' + cell.innerText.replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"';
            }).join(sep);
        }).join('\n');

        const a = Object.assign(document.createElement('a'), {
            href: 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv),
            download: tableId + '_' + new Date().toISOString().slice(0, 10) + '.csv'
        });

        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    };
})();
</script>
<?= loan_existing_loans_script(); ?>
<?php if ($open_request): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('loanRequestModal');
    if (modal) {
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }
    // Drop ?request=1 so a refresh does not reopen the form.
    if (window.history && history.replaceState && location.search.indexOf('request=') !== -1) {
        history.replaceState(null, '', location.pathname);
    }
});
</script>
<?php endif; ?>
<?php
$loanStmt->close();
require_once __DIR__ . '/footer.php';
?>
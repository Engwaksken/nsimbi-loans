<?php
declare(strict_types=1);

/*
 * Staff record a repayment on a loan (Loans > View Loan > Add Payment, and the
 * Add Payment modal on Loans). A payment slip must be attached, except on staff
 * loans: the employer deducts those from the salary, so there may be no slip.
 *
 * The payment goes through the same steps as a client's slip
 * (includes/payment_slips.php): it is saved with the slip, then approved
 * straight away by the staff member recording it, so the balance comes off
 * interest first, a receipt is issued and the client is told. The slip can
 * be opened later from Loans > Payment Slips.
 *
 * Answers JSON to the page's fetch(); a plain form post gets a popup and a
 * redirect back.
 */

require_once __DIR__ . '/includes/alert_bridge.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payment_slips.php';
require_once dirname(__DIR__) . '/includes/officer_assignment.php';
require_once dirname(__DIR__) . '/includes/payment_date.php';

$isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$loanId = (int)($_POST['loan'] ?? $_POST['loan_id'] ?? 0);

function payment_done(bool $ok, string $message, int $loanId): never
{
    global $isAjax;
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $back = $loanId > 0 ? 'view_loan.php?id=' . $loanId : 'loans.php';
    echo '<script>alert(' . json_encode($message) . '); window.location.replace(' . json_encode($back) . ');</script>';
    exit;
}

$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
if (!isset($_SESSION['logged_in']) || $actorId <= 0 || !in_array($role, PAYMENT_SLIP_REVIEW_ROLES, true)) {
    payment_done(false, 'You are not allowed to record payments.', $loanId);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    payment_done(false, 'Invalid request.', $loanId);
}

$amount = round((float)str_replace([',', ' '], '', (string)($_POST['amount'] ?? '0')), 2);
$method = (string)($_POST['payment_method'] ?? 'mobile_money');
$reference = trim((string)($_POST['transaction_reference'] ?? ''));
$notes = trim((string)($_POST['notes'] ?? ''));

if ($loanId <= 0 || $amount <= 0) {
    payment_done(false, 'Enter the amount paid.', $loanId);
}

$stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $loanId);
$stmt->execute();
$loan = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$loan) {
    payment_done(false, 'Loan not found.', $loanId);
}
// Loan officers take payments on their own loans; Esther Kayondo on every loan.
officer_require_payment_loan($conn, $loanId);

$slip = $_FILES['slip'] ?? null;
$hasSlip = $slip && (int)($slip['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
if (!$hasSlip && !payment_loan_is_staff($conn, $loan)) {
    payment_done(false, 'Attach the payment slip (photo or PDF).', $loanId);
}
if ($hasSlip && ((int)$slip['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$slip['tmp_name']))) {
    payment_done(false, (int)$slip['error'] === UPLOAD_ERR_INI_SIZE || (int)$slip['error'] === UPLOAD_ERR_FORM_SIZE
        ? 'The slip is too large. The maximum size is 5 MB.'
        : 'The slip could not be uploaded. Please try again.', $loanId);
}
$slipBytes = $hasSlip ? (string)file_get_contents((string)$slip['tmp_name']) : null;

try {
    $paidAt = payment_date_from_form($conn, $loan, $_POST['payment_date'] ?? '');
    $submitted = payment_slip_submit(
        $conn,
        (int)$loan['client_id'],
        $loanId,
        $amount,
        $method,
        $reference,
        $slipBytes,
        (string)($slip['name'] ?? ''),
        'staff',
        null,
        $paidAt
    );
    $result = payment_slip_review(
        $conn,
        $submitted['payment_id'],
        $actorId,
        $role,
        'approve',
        $notes !== '' ? $notes : 'Recorded by staff'
    );
    if (payment_is_backdated($paidAt)) {
        payment_date_log($conn, $loanId, (int)$submitted['payment_id'], (float)$result['amount'], $paidAt);
    }
} catch (DomainException $e) {
    payment_done(false, $e->getMessage(), $loanId);
} catch (Throwable $e) {
    error_log('Add payment on loan #' . $loanId . ' failed: ' . $e->getMessage());
    payment_done(false, 'The payment could not be saved. Please try again.', $loanId);
}

payment_done(true, 'Payment of ' . loan_money($result['amount']) . ' recorded. '
    . ($result['new_balance'] <= 0 ? 'The loan is fully repaid.' : 'Balance now ' . loan_money($result['new_balance']) . '.'), $loanId);

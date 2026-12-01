<?php
declare(strict_types=1);

/*
 * Staff (members) send a loan repayment with its payment slip / receipt, from
 * Loan Payments > Make Loan Repayment and from View Loan > Add Payment.
 *
 * Same steps as a client's slip (includes/payment_slips.php): the payment is
 * saved as PENDING with the slip, staff see it on admin Payment Slips, and the
 * balance only goes down when a loan officer approves it. Slips are stored
 * privately (storage/client_documents/), not in a public uploads folder.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payment_slips.php';

function repayment_back(string $message, string $type = 'error', string $to = 'loan_payments.php'): never
{
    $_SESSION[$type === 'success' ? 'success' : 'error'] = $message;
    header('Location: ' . $to, true, 303);
    exit;
}

$back = ($_POST['return_to'] ?? '') === 'view_loan' && (int)($_POST['loan_id'] ?? 0) > 0
    ? 'view_loan.php?id=' . (int)$_POST['loan_id']
    : 'loan_payments.php';

if (empty($_SESSION['logged_in']) || (string)($_SESSION['role'] ?? '') !== '4') {
    header('Location: ../index.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    repayment_back('Invalid request.', 'error', $back);
}
if (!isset($conn) || !($conn instanceof mysqli)) {
    repayment_back('Database connection not established.', 'error', $back);
}
$conn->set_charset('utf8mb4');

// Always the signed-in member; never trust a client id from the form.
$clientId = (int)$_SESSION['logged_in'];
$loanId = (int)($_POST['loan_id'] ?? 0);
$amount = (float)str_replace([',', ' '], '', (string)($_POST['amount'] ?? '0'));
$reference = trim((string)($_POST['reference_number'] ?? ''));

// Older form values ("Mobile Money", "Bank Deposit", ...) map to the slip method keys.
$rawMethod = strtolower(trim((string)($_POST['payment_method'] ?? '')));
$method = match (true) {
    isset(PAYMENT_METHODS[$rawMethod])        => $rawMethod,
    str_contains($rawMethod, 'mobile')        => 'mobile_money',
    str_contains($rawMethod, 'bank')          => 'bank_transfer',
    str_contains($rawMethod, 'cash')          => 'cash',
    default                                   => 'other',
};

if ($loanId <= 0 || $amount <= 0) {
    repayment_back('Please choose the loan and enter the amount you paid.', 'error', $back);
}

$slip = $_FILES['receipt_file'] ?? $_FILES['slip'] ?? null;
if (!is_array($slip) || (int)($slip['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    repayment_back('Please attach your payment slip or receipt.', 'error', $back);
}
if ((int)$slip['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$slip['tmp_name'])) {
    repayment_back('The payment slip did not upload. Please try again (max 5 MB).', 'error', $back);
}

try {
    $result = payment_slip_submit(
        $conn,
        $clientId,
        $loanId,
        $amount,
        $method,
        $reference,
        (string)file_get_contents((string)$slip['tmp_name']),
        (string)($slip['name'] ?? ''),
        'staff_portal'
    );
} catch (DomainException $e) {
    repayment_back($e->getMessage(), 'error', $back);
} catch (Throwable $e) {
    error_log('Staff repayment on loan #' . $loanId . ' failed: ' . $e->getMessage());
    repayment_back('Your payment could not be saved. Please try again.', 'error', $back);
}

repayment_back(
    'Payment of ' . loan_money($result['amount']) . ' sent with your slip. Your balance will be updated once a loan officer confirms it.',
    'success',
    $back
);

<?php
declare(strict_types=1);

session_start();

require "db.php";
require_once __DIR__ . '/../includes/loan_products.php';
require_once __DIR__ . '/../includes/loan_info_requests.php';
require_once __DIR__ . '/../includes/staff_business_loans.php';

header("Content-Type: application/json");

function json_response(bool $success, string $message): void
{
    echo json_encode([
        "success" => $success,
        "message" => $message
    ]);
    exit;
}

if (empty($_SESSION['logged_in'])) {
    json_response(false, "Unauthorized access.");
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    json_response(false, "Database connection not found.");
}

$conn->set_charset("utf8mb4");

$client_id = (int)$_SESSION['logged_in'];
$loan_id = (int)($_POST['loan_id'] ?? 0);
$amount = (float)($_POST['amount'] ?? 0);
$product_id = (int)($_POST['product_id'] ?? 0);

if ($loan_id <= 0) {
    json_response(false, "Invalid loan selected.");
}

if ($amount <= 0) {
    json_response(false, "Loan amount is required.");
}

// Files and a note sent with the edit (e.g. information the loan team asked for).
try {
    $info_files = loan_info_files_from_request('info_files');
} catch (DomainException $e) {
    json_response(false, $e->getMessage());
}
$info_note = trim((string)($_POST['info_note'] ?? ''));

loan_info_ensure_schema($conn);
staff_business_ensure_schema($conn);
$stmt = $conn->prepare("
    SELECT *
    FROM loan
    WHERE id = ?
    AND client_id = ?
    AND UPPER(status) IN ('PENDING', 'INFO_REQUESTED')
    LIMIT 1
");
$stmt->bind_param("ii", $loan_id, $client_id);
$stmt->execute();
$loan = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$loan) {
    json_response(false, "Loan not found or cannot be edited.");
}

// Salary loans use Staff products; business loans use the business products.
$product = loan_product_for_request($conn, $product_id, staff_loan_product_category(staff_loan_purpose($loan['loan_purpose'] ?? '')));
if (!$product) {
    json_response(false, "Please choose a loan product.");
}
$product_error = loan_product_amount_error($product, $amount);
if ($product_error !== '') {
    json_response(false, $product_error);
}
// Salary loans: same limit as a new request; an amount already on the loan (set by an admin) may stay.
// Business loans are limited by the chosen product only, checked above.
$loan_limit = staff_loan_limit($conn, $client_id, $loan);
if (!loan_is_staff_business($loan) && $amount > $loan_limit && $amount > (float)$loan['amount']) {
    json_response(false, "The most you can request for this loan is " . loan_money($loan_limit) . ".");
}
if (loan_info_is_open($loan) && !$info_files && $info_note === '') {
    json_response(false, "Please attach the requested files (or write a short message) before saving.");
}

// All of the product's terms (period, rate, fee, penalty, balances, due date).
$now = date("Y-m-d H:i:s");
$columns = loan_product_request_columns($product, $amount) + [
    'amount'           => ['d', $amount],
    'requested_amount' => ['d', $amount],
    'datetime'         => ['s', $now],
    'updated_at'       => ['s', $now],
];
[$names, $types, $values] = loan_product_existing_columns($conn, $columns);

$stmt = $conn->prepare(
    'UPDATE loan SET ' . implode(' = ?, ', $names) . " = ? WHERE id = ? AND client_id = ? AND UPPER(status) IN ('PENDING', 'INFO_REQUESTED')"
);
$types .= 'ii';
$values[] = $loan_id;
$values[] = $client_id;
$stmt->bind_param($types, ...$values);

if (!$stmt->execute()) {
    json_response(false, "Failed to update loan.");
}

$stmt->close();

$saved_files = 0;
if ($info_files || $info_note !== '') {
    try {
        $saved_files = loan_info_submit($conn, $loan, $client_id, $info_note, $info_files);
    } catch (DomainException $e) {
        json_response(false, $e->getMessage());
    } catch (Throwable $e) {
        error_log('Staff loan files for #' . $loan_id . ' failed: ' . $e->getMessage());
        json_response(false, "The loan was updated but the files could not be saved. Please try again.");
    }
}

$files_text = $saved_files ? $saved_files . ' file' . ($saved_files === 1 ? '' : 's') : '';
json_response(true, loan_info_is_open($loan)
    ? 'Thank you. Your information was sent' . ($files_text !== '' ? ' with ' . $files_text : '') . '. The review will continue.'
    : 'Loan updated successfully.' . ($files_text !== '' ? ' ' . $files_text . ' attached.' : ''));
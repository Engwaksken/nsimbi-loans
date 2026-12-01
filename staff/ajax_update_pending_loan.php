<?php
declare(strict_types=1);

session_start();

require "db.php";
require_once __DIR__ . '/../includes/loan_products.php';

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

// Staff loans are priced by a loan product available to Staff.
$product = loan_product_for_request($conn, $product_id, 'staff');
if (!$product) {
    json_response(false, "Please choose a loan product.");
}
$product_error = loan_product_amount_error($product, $amount);
if ($product_error !== '') {
    json_response(false, $product_error);
}

$stmt = $conn->prepare("
    SELECT id
    FROM loan
    WHERE id = ?
    AND client_id = ?
    AND UPPER(status) = 'PENDING'
    LIMIT 1
");
$stmt->bind_param("ii", $loan_id, $client_id);
$stmt->execute();
$loan = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$loan) {
    json_response(false, "Loan not found or cannot be edited.");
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
    'UPDATE loan SET ' . implode(' = ?, ', $names) . " = ? WHERE id = ? AND client_id = ? AND UPPER(status) = 'PENDING'"
);
$types .= 'ii';
$values[] = $loan_id;
$values[] = $client_id;
$stmt->bind_param($types, ...$values);

if (!$stmt->execute()) {
    json_response(false, "Failed to update loan.");
}

$stmt->close();

json_response(true, "Loan updated successfully.");
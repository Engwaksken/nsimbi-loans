<?php
session_start();
require 'db.php';
require_once __DIR__ . '/../php/mail-function.php';
require_once __DIR__ . '/../includes/loan_workflow.php';
require_once __DIR__ . '/../includes/loan_products.php';
require_once __DIR__ . '/../includes/staff_business_loans.php';

date_default_timezone_set('Africa/Nairobi');

$client_id = (int)($_SESSION['logged_in'] ?? 0);
$fname = $_SESSION['fname'] ?? '';
$lname = $_SESSION['lname'] ?? '';
$userName = trim("$fname $lname");
$userEmail = $_SESSION['email'] ?? '';

$amount = floatval($_POST['amount'] ?? 0);
$product_id = intval($_POST['product_id'] ?? 0);
$loan_method = $_POST['loan_method'] ?? '';
$phone = $_POST['phone'] ?? '';
$bank_name = $_POST['bank_name'] ?? '';
$bank_account = $_POST['bank_account'] ?? '';

function redirect_with_message($message, $type = 'error', $location = 'requesting_loan.php') {
    // Back to the tab they were on.
    if ($location === 'requesting_loan.php' && ($_POST['loan_purpose'] ?? '') === 'business') {
        $location .= '?type=business';
    }
    $_SESSION['message'] = $message;
    $_SESSION['message_type'] = $type;
    header("Location: $location");
    exit;
}

if (!$client_id || $amount <= 0 || !$loan_method) {
    redirect_with_message("Invalid input. Please try again.");
}

$application_text = loan_application_text($_POST['loan_reason'] ?? '', $_POST['expected_impact'] ?? '');
$application_text_error = loan_application_text_error($application_text);
if ($application_text_error !== '') {
    redirect_with_message($application_text_error);
}
$existing_loans = loan_existing_loans_answer($_POST['has_existing_loans'] ?? '', $_POST['existing_loans_details'] ?? '');
$existing_loans_error = loan_existing_loans_error($existing_loans);
if ($existing_loans_error !== '') {
    redirect_with_message($existing_loans_error);
}
staff_business_ensure_schema($conn);

// Salary loans use Staff products; business loans use the business products.
$purpose = staff_loan_purpose($_POST['loan_purpose'] ?? '');
$product = loan_product_for_request($conn, $product_id, staff_loan_product_category($purpose));
if (!$product) {
    redirect_with_message("Please choose a loan product.");
}
$product_error = loan_product_amount_error($product, $amount);
if ($product_error !== '') {
    redirect_with_message($product_error);
}

$client_stmt = $conn->prepare("SELECT * FROM members WHERE user_id = ?");
$client_stmt->bind_param('i', $client_id);
$client_stmt->execute();
$get_client = $client_stmt->get_result();
$client_stmt->close();
if ($get_client->num_rows === 0) {
    redirect_with_message("Client not found.");
}
$client = $get_client->fetch_assoc();

$loan_limit = (float)$client['loan_limit'];
$system_amount = null;
if ($purpose === 'business') {
    $business = staff_business_from_input($_POST);
    $business_error = staff_business_error($business);
    if ($business_error !== '') {
        redirect_with_message($business_error);
    }
}

// One open loan of each kind: a salary loan does not block a business loan.
if (staff_open_loan($conn, $client_id, $purpose)) {
    redirect_with_message("FAILED. You already have an uncleared " . strtolower(STAFF_LOAN_PURPOSES[$purpose]) . ".");
}

if ($purpose === 'business') {
    // Kept for the next application too; the limit comes from the business's sales.
    staff_business_save($conn, $client_id, $business);
    $loan_limit = $system_amount = staff_business_limit($business, $client_id);
}
if ($amount > $loan_limit) {
    redirect_with_message("FAILED. The most you can request for a " . strtolower(STAFF_LOAN_PURPOSES[$purpose]) . " is " . loan_money($loan_limit) . ".");
}

// Interest, balance and due date from the product (all its terms are saved below).
$quote = loan_product_quote($product, $amount);
$interest_rate = $product['interest_rate'];
$interest = $quote['interest'];
$loan_balance = $quote['total_repayment'];
$loan_period = $product['period'];
$status = "PENDING";

$due_date = loan_term_due_date($product['period'], $product['period_unit']);

// Insert loan
$stmt = $conn->prepare("INSERT INTO loan (amount, interest_rate, client_id, status, interest, due_date, loan_balance, loan_period, loan_method, phone, bank_name, bank_account)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$stmt->bind_param("dddsssdsssss", $amount, $interest_rate, $client_id, $status, $interest, $due_date, $loan_balance, $loan_period, $loan_method, $phone, $bank_name, $bank_account);

if ($stmt->execute()) {
    $loan_id = (int)$stmt->insert_id;
    $stmt->close();

    // Save the product's terms (period unit, fee, penalty, installments...) on the loan.
    [$names, $types, $values] = loan_product_existing_columns(
        $conn,
        loan_product_request_columns($product, $amount) + ['requested_amount' => ['d', $amount], 'loan_purpose' => ['s', $purpose]]
            + ($system_amount !== null ? ['system_amount' => ['d', $system_amount]] : [])
            + loan_application_text_columns($application_text)
            + loan_existing_loans_columns($existing_loans)
    );
    if ($names) {
        $terms_stmt = $conn->prepare('UPDATE loan SET ' . implode(' = ?, ', $names) . ' = ? WHERE id = ?');
        $types .= 'i';
        $values[] = $loan_id;
        $terms_stmt->bind_param($types, ...$values);
        $terms_stmt->execute();
        $terms_stmt->close();
    }

    // Tag this as a staff/member loan and auto-assign a loan officer.
    loan_finalize_new_request($conn, $loan_id, 'member');

    // Log message
    $msg_stmt = $conn->prepare("INSERT INTO loan_messages (user_id, loan_id, sender_name, message_type, is_read, created_at)
    VALUES (?, ?, ?, 'loan_request', 0, NOW())");
    if ($msg_stmt) {
        $msg_stmt->bind_param("iis", $client_id, $loan_id, $userName);
        $msg_stmt->execute();
        $msg_stmt->close();
    }

    // Administrators are emailed by loan_finalize_new_request().

    redirect_with_message("LOAN SUCCESSFULLY REQUESTED", 'success', 'pending_loans.php');
} else {
    redirect_with_message("Loan request failed. Please try again.");
}
?>

<?php
session_start();
require 'db.php';
require_once __DIR__ . '/../php/mail-function.php';
require_once __DIR__ . '/../includes/loan_workflow.php';
require_once __DIR__ . '/../includes/loan_products.php';
require_once __DIR__ . '/../includes/staff_business_loans.php';

date_default_timezone_set('Africa/Nairobi');

$client_id = (int)($_SESSION['logged_in'] ?? 0);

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

// The rules are shared with the app: staff_loan_request() in includes/staff_business_loans.php.
try {
    staff_loan_request($conn, $client_id, $_POST);
} catch (DomainException $e) {
    redirect_with_message($e->getMessage());
} catch (Throwable $e) {
    error_log('Staff loan request failed: ' . $e->getMessage());
    redirect_with_message("Loan request failed. Please try again.");
}
redirect_with_message("LOAN SUCCESSFULLY REQUESTED", 'success', 'pending_loans.php');

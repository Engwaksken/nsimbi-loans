<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/alert_bridge.php';

/*
 * Disbursement > record the payout of an approved loan.
 * The rules live in includes/loan_disbursement.php, shared with the app.
 */

session_start();
date_default_timezone_set('Africa/Nairobi');

require "db.php";
require_once dirname(__DIR__) . '/includes/roles.php';
require_once dirname(__DIR__) . '/includes/loan_disbursement.php';

function redirectWithAlert(string $message, string $url = 'disbursement.php'): never
{
    $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    echo "<script>
        alert('{$safeMsg}');
        window.location.replace('{$safeUrl}');
    </script>";
    exit;
}

if (!$conn) {
    page_error(500, '', 'Connection failed: ' . mysqli_connect_error());
}

$role    = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;
$actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

$loan_id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if (!$loan_id) {
    $loan_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
}
if (!$loan_id || $loan_id <= 0) {
    redirectWithAlert("Invalid Loan ID");
}
if (!role_can_disburse($conn, $role, $actorId)) {
    redirectWithAlert("Not Authorized for this Action");
}

try {
    $r = loan_disburse(
        $conn,
        (int)$loan_id,
        $actorId,
        $role,
        (string)($_POST['method'] ?? ''),
        (string)($_POST['reference'] ?? ''),
        (string)($_POST['notes'] ?? ''),
        false,
        is_string($_POST['paid_on'] ?? null) ? trim($_POST['paid_on']) : '',
        ($_POST['entered_late'] ?? '') === '1'
    );
    redirectWithAlert("Loan #{$r['loan_id']} disbursed successfully");
} catch (DomainException $e) {
    redirectWithAlert($e->getMessage());
} catch (Throwable $e) {
    error_log("Loan #{$loan_id} disbursement failed: " . $e->getMessage());
    redirectWithAlert("Error recording disbursement");
}

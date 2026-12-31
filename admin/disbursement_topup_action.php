<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/alert_bridge.php';

/*
 * Disbursement > record the payout of an approved top-up (merged into its loan).
 * The rules live in includes/loan_disbursement.php, shared with the app.
 */

session_start();

require "db.php";
require_once dirname(__DIR__) . '/includes/roles.php';
require_once dirname(__DIR__) . '/includes/loan_disbursement.php';

date_default_timezone_set('Africa/Nairobi');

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

$topupId = filter_input(INPUT_POST, 'topup_id', FILTER_VALIDATE_INT);
if (!$topupId) {
    $topupId = filter_input(INPUT_GET, 'topup_id', FILTER_VALIDATE_INT);
}
if (!$topupId || $topupId <= 0) {
    redirectWithAlert("Invalid top-up request ID");
}
if (!role_can_disburse($conn, $role, $actorId)) {
    redirectWithAlert("Not Authorized for this Action");
}

try {
    $r = loan_topup_disburse(
        $conn,
        (int)$topupId,
        $actorId,
        $role,
        (string)($_POST['method'] ?? ''),
        (string)($_POST['reference'] ?? ''),
        (string)($_POST['notes'] ?? ''),
        false,
        is_string($_POST['paid_on'] ?? null) ? trim($_POST['paid_on']) : '',
        ($_POST['entered_late'] ?? '') === '1'
    );
    redirectWithAlert("Top-up #{$r['topup_id']} disbursed and merged into loan #{$r['loan_id']}");
} catch (Throwable $e) {
    redirectWithAlert($e->getMessage());
}

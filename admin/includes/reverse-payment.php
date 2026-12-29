<?php
declare(strict_types=1);

/* Reverses a payment for the Reverse form (payment_reverse_modal.php). JSON. */

session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../db.php';
require_once dirname(__DIR__, 2) . '/includes/staff_guard.php';
staff_area_require('json');
require_once dirname(__DIR__, 2) . '/includes/payment_reversal.php';

date_default_timezone_set('Africa/Nairobi');

$respond = static function (bool $success, string $message): never {
    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
};
$csrf = (string)($_SESSION['reverse_csrf'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $csrf === '' || !hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
    $respond(false, 'Your session expired. Reload the page and try again.');
}
try {
    $done = payment_reverse($conn, (int)($_POST['payment_id'] ?? 0), (int)($_SESSION['user_id'] ?? 0), (int)($_SESSION['role'] ?? 0),
        (string)($_POST['reason'] ?? ''), !empty($_POST['notify']));
    $respond(true, 'Payment reversed. The balance on loan #' . $done['loan_id'] . ' is now ' . loan_money($done['new_balance'])
        . ($done['reopened'] ? ' and the loan is ' . strtolower($done['loan_status']) . ' again.' : '.'));
} catch (DomainException $e) {
    $respond(false, $e->getMessage());
} catch (Throwable $e) {
    error_log('Payment reversal failed: ' . $e->getMessage());
    $respond(false, 'The payment could not be reversed. Nothing was changed. Please try again.');
}

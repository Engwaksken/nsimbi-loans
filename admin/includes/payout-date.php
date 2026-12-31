<?php
declare(strict_types=1);

/* Saves the "Correct payout date" form on admin/disbursement.php. JSON. */

session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../db.php';
require_once dirname(__DIR__, 2) . '/includes/staff_guard.php';
staff_area_require('json');
require_once dirname(__DIR__, 2) . '/includes/roles.php';
require_once dirname(__DIR__, 2) . '/includes/payout_date.php';

date_default_timezone_set('Africa/Nairobi');

$respond = static function (bool $success, string $message): never {
    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
};
$text = static fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$csrf = (string)($_SESSION['payout_date_csrf'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $csrf === '' || !hash_equals($csrf, $text('csrf_token'))) {
    $respond(false, 'Your session expired. Reload the page and try again.');
}
$loanId = (int)$text('loan_id');
$topupId = (int)$text('topup_id'); // set when the date is a top-up's
$actorId = (int)($_SESSION['user_id'] ?? 0);
$role = (int)($_SESSION['role'] ?? 0);
if ($actorId <= 0 || !role_can_disburse($conn, $role, $actorId)) {
    $respond(false, 'Only accountants, administrators and Esther Kayondo can correct a payout date.');
}
try {
    if ($topupId > 0) {
        $loanId = topup_payout_date_correct($conn, $topupId, $actorId, $role, $text('date'), $text('was'), $text('reason'), $text('entered_late') === '1');
        $respond(true, "Top-up on loan #{$loanId}: payout date saved.");
    }
    $due = payout_date_correct($conn, $loanId, $actorId, $role, $text('date'), $text('was'), $text('reason'),
        $text('entered_late') === '1', $text('move_due') === '1');
    $respond(true, "Loan #{$loanId}: payout date saved." . ($due !== '' ? ' Due ' . date('j M Y', strtotime($due)) . '.' : ''));
} catch (DomainException $e) {
    $respond(false, $e->getMessage());
} catch (Throwable $e) {
    error_log('Correcting the payout date of ' . ($topupId > 0 ? "top-up #{$topupId}" : "loan #{$loanId}") . ' failed: ' . $e->getMessage());
    $respond(false, 'The change could not be saved. Nothing was changed. Please try again.');
}

<?php
declare(strict_types=1);

/* Saves the Edit and Delete forms in loan_manage_modals.php. JSON. */

session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../db.php';
require_once dirname(__DIR__, 2) . '/includes/staff_guard.php';
staff_area_require('json');
require_once dirname(__DIR__, 2) . '/includes/loan_manage.php';

date_default_timezone_set('Africa/Nairobi');

$respond = static function (bool $success, string $message): never {
    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
};
$text = static fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$csrf = (string)($_SESSION['manage_loan_csrf'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $csrf === '' || !hash_equals($csrf, $text('csrf_token'))) {
    $respond(false, 'Your session expired. Reload the page and try again.');
}
$loanId = (int)$text('loan_id');
$actorId = (int)($_SESSION['user_id'] ?? 0);
$role = (int)($_SESSION['role'] ?? 0);
try {
    if ($text('task') === 'edit') {
        foreach (['amount', 'interest', 'penalties'] as $key) {
            if (!is_numeric($text($key))) {
                throw new DomainException('Enter the ' . $key . ' as a number.');
            }
        }
        $done = loan_manage_edit($conn, $loanId, $actorId, $role, ['amount' => (float)$text('amount'), 'interest' => (float)$text('interest'),
            'penalties' => (float)$text('penalties'), 'due_date' => $text('due_date'), 'was' => $text('was')], $text('reason'), $text('notify') === '1');
        $respond(true, "Loan #{$loanId} updated. The balance is now " . loan_money($done['balance']) . '.');
    }
    if ($text('task') === 'delete') {
        loan_manage_delete($conn, $loanId, $actorId, $role, $text('reason'), $text('notify') === '1');
        $respond(true, "Loan #{$loanId} deleted.");
    }
    $respond(false, 'Unknown action.');
} catch (DomainException $e) {
    $respond(false, $e->getMessage());
} catch (Throwable $e) {
    error_log("Managing loan #{$loanId} failed: " . $e->getMessage());
    $respond(false, 'The change could not be saved. Nothing was changed. Please try again.');
}

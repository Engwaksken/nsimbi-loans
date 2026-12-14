<?php
declare(strict_types=1);

/*
 * View Loan > Edit loan: admins (role 1) edit a loan that has not been paid
 * out. The rules live in includes/loan_edit.php, shared with the app.
 */

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_edit.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$loanId = (int)($_POST['loan_id'] ?? 0);
$back = static function (string $message, string $type) use ($loanId): never {
    $_SESSION['view_loan_flash'] = [$message, $type];
    header('Location: view_loan.php?id=' . $loanId, true, 303);
    exit;
};

$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['logged_in']) || $role !== 1 || $actorId <= 0) {
    header('Location: dashboard.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $loanId <= 0) {
    header('Location: loans.php');
    exit;
}
if (!hash_equals((string)($_SESSION['edit_loan_csrf'] ?? ''), (string)($_POST['csrf_token'] ?? ''))) {
    $back('Your session expired. Please try again.', 'error');
}

try {
    $r = loan_edit_apply(
        $conn,
        $actorId,
        $role,
        $loanId,
        (float)preg_replace('/[^0-9.]/', '', (string)($_POST['amount'] ?? '')),
        (int)($_POST['product_id'] ?? 0),
        (string)($_POST['reason'] ?? ''),
        (string)($_POST['note'] ?? '')
    );
    $back($r['message'], 'success');
} catch (DomainException $e) {
    $back($e->getMessage(), 'error');
} catch (Throwable $e) {
    $back('Could not save the changes. Please try again.', 'error');
}

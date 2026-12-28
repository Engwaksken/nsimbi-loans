<?php
/**
 * Staff borrower notifications: news about loans and payments, newest first.
 * The bell in the header opens this page. See includes/client_notices.php.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../includes/client_notices.php';

date_default_timezone_set('Africa/Nairobi');

$user_id = (int)($_SESSION['logged_in'] ?? 0);
if ($user_id <= 0 || (int)($_SESSION['role'] ?? 0) !== 4) {
    header('Location: ../login.php');
    exit;
}

// Read before the header is printed, so the bell no longer counts them.
$notices = null;
try {
    $notices = client_notices_open($conn, $user_id);
} catch (Throwable $e) {
    error_log('Notifications page failed: ' . $e->getMessage());
}

$phead = 'Notifications';
require 'nav-head.php';
?>
<div class="container-fluid py-4">
    <h4 class="mb-1">Notifications</h4>
    <p class="text-muted mb-4">News about your loans and payments, newest first.</p>
    <?php if ($notices === null): ?>
        <div class="alert alert-danger">Notifications are not available right now. Please try again later.</div>
    <?php else: ?>
        <div class="card"><div class="card-body p-0"><?= client_notices_table($notices) ?></div></div>
    <?php endif; ?>
</div>
<?php require 'footer.php'; ?>

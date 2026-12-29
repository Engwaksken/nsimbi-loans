<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/alert_bridge.php';

/*
 * Pending Top-Ups: approve, reject or ask for information, one at a time or
 * ticked in bulk. The rules live in includes/topup_review.php, shared with
 * the app.
 */

session_start();

require "db.php";
require_once dirname(__DIR__) . '/includes/topup_review.php';

if (!$conn) {
    page_error(500, '', 'Connection failed: ' . mysqli_connect_error());
}

$role    = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;
$actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

$topupId = filter_input(INPUT_POST, 'topup_id', FILTER_VALIDATE_INT);
if (!$topupId) {
    $topupId = filter_input(INPUT_GET, 'topup_id', FILTER_VALIDATE_INT);
}

$action = strtolower(trim((string)($_POST['action'] ?? $_GET['action'] ?? '')));

$comments        = trim((string)($_POST['comments'] ?? ''));
$rejectionReason = trim((string)($_POST['reason'] ?? ''));

function redirectWithAlert(string $message, string $url = 'pending_topups.php'): never
{
    $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

    echo "<script>
        alert('{$safeMsg}');
        window.location.replace('{$safeUrl}');
    </script>";
    exit;
}

// Bulk approve / reject: ids[] from the checkboxes on Pending Top-Ups.
if ($action === 'bulk_approve' || $action === 'bulk_reject') {
    $rejecting = $action === 'bulk_reject';
    if ($role !== 1) {
        redirectWithAlert("Not Authorized for this Action");
    }
    if ($actorId <= 0) {
        redirectWithAlert("Your session is missing a user id. Please log in again.");
    }
    $ids = array_values(array_unique(array_filter(
        array_map('intval', (array)($_POST['ids'] ?? [])),
        static fn(int $id): bool => $id > 0
    )));
    if ($ids === []) {
        redirectWithAlert("Select at least one top-up request");
    }
    if ($rejecting && $rejectionReason === '') {
        redirectWithAlert("A reason for rejection is required");
    }

    $done = 0;
    $skipped = 0;
    $stmt = $conn->prepare("SELECT * FROM loan_topup_requests WHERE id = ? LIMIT 1");
    foreach ($ids as $id) {
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $ok = $row && in_array((string)$row['status'], TOPUP_REVIEWABLE_STATUSES, true)
            && ($rejecting
                ? rejectTopupRequest($conn, $row, $actorId, $role, $rejectionReason, $comments)
                : approveTopupRequest($conn, $row, $actorId, $role, $comments));
        $ok ? $done++ : $skipped++;
    }
    $stmt->close();

    $message = "{$done} top-up request" . ($done === 1 ? '' : 's')
        . ($rejecting ? ' rejected' : ' approved and sent to accounts for disbursement');
    if ($skipped > 0) {
        $message .= ". {$skipped} skipped (no longer awaiting review)";
    }
    redirectWithAlert($message);
}

if (!$topupId || $topupId <= 0) {
    redirectWithAlert("Invalid top-up request ID");
}
if ($role !== 1) {
    redirectWithAlert("Not Authorized for this Action");
}
if ($actorId <= 0) {
    redirectWithAlert("Your session is missing a user id. Please log in again.");
}

try {
    redirectWithAlert(topup_review_apply($conn, $actorId, $role, (int)$topupId, $action, [
        'comments'     => $comments,
        'reason'       => $rejectionReason,
        'info_details' => trim((string)($_POST['info_details'] ?? '')),
        'officer_id'   => filter_input(INPUT_POST, 'officer_id', FILTER_VALIDATE_INT) ?: 0,
    ]));
} catch (DomainException $e) {
    redirectWithAlert($e->getMessage());
} catch (Throwable $e) {
    error_log("Top-up #{$topupId} review failed: " . $e->getMessage());
    redirectWithAlert("The top-up request could not be saved. Please try again.");
}

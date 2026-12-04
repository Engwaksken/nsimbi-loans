<?php
/**
 * Open an in-app notification (admin header bell): mark it read for the
 * signed-in user and go to the page it links to (notifications.link, a page
 * inside admin/). Notifications without a link go to the dashboard.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_workflow.php';

if (empty($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2, 6], true)) {
    header('Location: ../login.php');
    exit;
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$id = (int)($_GET['id'] ?? 0);
$target = 'dashboard.php';

if ($id > 0 && $userId > 0 && loan_table_has_column($conn, 'notifications', 'link')) {
    $stmt = $conn->prepare('SELECT link FROM notifications WHERE id = ? AND (user_id = ? OR user_id IS NULL) LIMIT 1');
    $stmt->bind_param('ii', $id, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $link = trim((string)($row['link'] ?? ''));
    // Only pages inside admin/: no scheme, host or path traversal.
    if ($link !== '' && preg_match('~^[a-z0-9_\-]+\.php(\?[^\s]*)?$~i', $link)) {
        $target = $link;
    }
    $stmt = $conn->prepare("UPDATE notifications SET status = 'read' WHERE id = ? AND user_id = ?");
    $stmt->bind_param('ii', $id, $userId);
    $stmt->execute();
    $stmt->close();
}

header('Location: ' . $target);
exit;

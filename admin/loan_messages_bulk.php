<?php
declare(strict_types=1);

/*
 * Admin > Notifications: bulk actions (JSON).
 *   action  read | unread | delete (delete: administrators only)
 *   ids[]   the selected notifications, or
 *   all=1   every notification matching the filters sent with it
 *           (search, period, from, to, status)
 * Loan officers only affect messages about their own loans/clients.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_messages_filter.php';

header('Content-Type: application/json; charset=utf-8');

function lm_reply(bool $ok, string $message, int $status = 200, int $affected = 0): never
{
    http_response_code($status);
    echo json_encode(['success' => $ok, 'message' => $message, 'affected' => $affected]);
    exit;
}

$role = (int)($_SESSION['role'] ?? 0);
if (empty($_SESSION['logged_in']) || !in_array($role, [1, 2, 6], true)) {
    lm_reply(false, 'Not authorized.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(lm_csrf(), (string)($_POST['csrf'] ?? ''))) {
    lm_reply(false, 'Your session expired. Refresh the page and try again.', 403);
}

$action = (string)($_POST['action'] ?? '');
if (!in_array($action, ['read', 'unread', 'delete'], true)) {
    lm_reply(false, 'Unknown action.', 400);
}
if ($action === 'delete' && $role !== 1) {
    lm_reply(false, 'Only administrators can delete notifications.', 403);
}

if (($_POST['all'] ?? '') === '1') {
    // Everything matching the filters on screen.
    [$where, $types, $params] = lm_filter_where($_POST);
} else {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), static fn($id) => $id > 0)));
    if (!$ids) {
        lm_reply(false, 'Select at least one notification.', 400);
    }
    if (count($ids) > 1000) {
        lm_reply(false, 'Select at most 1,000 notifications at a time.', 400);
    }
    $conditions = ['id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'];
    if (($officer = lm_officer_sql()) !== '') {
        $conditions[] = $officer;
    }
    $where = 'WHERE ' . implode(' AND ', $conditions);
    $types = str_repeat('i', count($ids));
    $params = $ids;
}

$sql = match ($action) {
    'read'   => "UPDATE loan_messages SET is_read = 1 {$where}",
    'unread' => "UPDATE loan_messages SET is_read = 0 {$where}",
    'delete' => "DELETE FROM loan_messages {$where}",
};

try {
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $affected = max(0, (int)$stmt->affected_rows);
    $stmt->close();
} catch (Throwable $e) {
    error_log('Notification bulk action failed: ' . $e->getMessage());
    lm_reply(false, 'Could not update the notifications. Please try again.', 500);
}

$label = match ($action) {
    'read'   => 'marked as read',
    'unread' => 'marked as unread',
    'delete' => 'deleted',
};
lm_reply(true, number_format($affected) . ' notification' . ($affected === 1 ? '' : 's') . ' ' . $label . '.', 200, $affected);

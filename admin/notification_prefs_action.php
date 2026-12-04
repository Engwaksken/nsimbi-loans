<?php
declare(strict_types=1);

/**
 * Saves the signed-in team member's own notification preferences (email and
 * in-app) from the form on profile.php. Only the session user is updated.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/notification_preferences.php';

$userId = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
if ($userId <= 0) {
    header('Location: ../login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: profile.php');
    exit;
}

[$message, $type] = notification_prefs_handle_post($conn);
$_SESSION['message'] = $message;
$_SESSION['message_type'] = $type;
header('Location: profile.php', true, 303);
exit;

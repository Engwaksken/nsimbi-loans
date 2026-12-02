<?php
declare(strict_types=1);

/**
 * Saves the Change password form on settings.php for the signed-in staff
 * member: checks the current password, a minimum length and the form token.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require "db.php";

function staff_settings_back(string $message, string $type): never
{
    $_SESSION['message'] = $message;
    $_SESSION['message_type'] = $type;
    header('Location: settings.php', true, 303);
    exit;
}

$userId = (int)($_SESSION['logged_in'] ?? 0);
if ($userId <= 0 || (string)($_SESSION['role'] ?? '') !== '4') {
    header('Location: ../login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: settings.php');
    exit;
}
if (empty($_SESSION['staff_settings_csrf']) || !hash_equals($_SESSION['staff_settings_csrf'], (string)($_POST['csrf'] ?? ''))) {
    staff_settings_back('This page expired. Please try again.', 'danger');
}

$current = (string)($_POST['current_password'] ?? '');
$password = (string)($_POST['password'] ?? '');
$confirm = (string)($_POST['con_password'] ?? '');

if ($current === '' || $password === '' || $confirm === '') {
    staff_settings_back('Please fill in all fields.', 'danger');
}
if (strlen($password) < 8) {
    staff_settings_back('The new password must be at least 8 characters.', 'danger');
}
if (!hash_equals($password, $confirm)) {
    staff_settings_back('The new passwords do not match.', 'danger');
}

try {
    $stmt = $conn->prepare('SELECT password FROM user WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_assoc()['password'] ?? '');
    $stmt->close();

    if ($hash === '' || !password_verify($current, $hash)) {
        staff_settings_back('Your current password is not correct.', 'danger');
    }
    if (password_verify($password, $hash)) {
        staff_settings_back('Choose a new password that is different from the current one.', 'danger');
    }

    $newHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('UPDATE user SET password = ? WHERE id = ?');
    $stmt->bind_param('si', $newHash, $userId);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    error_log('Staff password change failed: ' . $e->getMessage());
    staff_settings_back('We could not update your password right now. Please try again later.', 'danger');
}

session_regenerate_id(true);
staff_settings_back('Your password was updated.', 'success');

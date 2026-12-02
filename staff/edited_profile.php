<?php
declare(strict_types=1);

/**
 * Saves the "Update details" form on profile.php. Always updates the
 * signed-in staff member's own record (never an id from the form).
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require "db.php";

function staff_profile_back(string $message, string $type): never
{
    $_SESSION['staff_profile_flash'] = [$message, $type];
    header('Location: profile.php', true, 303);
    exit;
}

$userId = (int)($_SESSION['logged_in'] ?? 0);
if ($userId <= 0 || (string)($_SESSION['role'] ?? '') !== '4') {
    header('Location: ../login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: profile.php');
    exit;
}
if (empty($_SESSION['staff_profile_csrf']) || !hash_equals($_SESSION['staff_profile_csrf'], (string)($_POST['csrf'] ?? ''))) {
    staff_profile_back('This page expired. Please try again.', 'error');
}

$text = static fn(string $key, int $max): string => mb_substr(trim((string)($_POST[$key] ?? '')), 0, $max, 'UTF-8');
$gross = $text('gross_salary', 20);
$net = $text('net_salary', 20);
$phone = $text('phone', 40);
$address = $text('home_address', 255);
$bank = $text('bank_name', 190);
$account = preg_replace('/[\s-]+/', '', $text('bank_account', 40)) ?? '';

$errors = [];
if (!is_numeric($gross) || (float)$gross < 0) $errors[] = 'gross salary';
if (!is_numeric($net) || (float)$net < 0) $errors[] = 'net salary';
if ($phone === '') $errors[] = 'phone';
if ($address === '') $errors[] = 'home address';
if ($bank === '') $errors[] = 'bank';
if (!preg_match('/^\d{5,40}$/', $account)) $errors[] = 'account number (digits only)';
if ($errors) {
    staff_profile_back('Please check: ' . implode(', ', $errors) . '.', 'error');
}
if ((float)$net > (float)$gross) {
    staff_profile_back('Net salary cannot be more than gross salary.', 'error');
}

try {
    $stmt = $conn->prepare('UPDATE members SET gross_salary = ?, net_salary = ?, phone = ?, home_address = ?, bank_name = ?, bank_account = ? WHERE user_id = ?');
    $stmt->bind_param('ssssssi', $gross, $net, $phone, $address, $bank, $account, $userId);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    error_log('Staff profile update failed: ' . $e->getMessage());
    staff_profile_back('We could not save your details right now. Please try again later.', 'error');
}

staff_profile_back('Your details were updated.', 'success');

<?php
declare(strict_types=1);

/**
 * Shows a protected sign-up photo (National ID or selfie) to a signed-in
 * administrator, to a loan officer who may see that client, or to the member
 * it belongs to. See includes/private_uploads.php.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/private_uploads.php';

$path = (string)($_GET['p'] ?? '');
$role = (int)($_SESSION['role'] ?? 0);
$userId = isset($_SESSION['logged_in']) ? (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0) : 0;

if ($userId <= 0) {
    http_response_code(403);
    exit('Please sign in.');
}
if (!private_upload_may_view($conn, $path, $role, $userId)) {
    http_response_code(403);
    exit('You may not view this file.');
}
$abs = private_upload_abs($path);
if ($abs === null) {
    http_response_code(404);
    exit('File not found.');
}
private_upload_stream($abs);

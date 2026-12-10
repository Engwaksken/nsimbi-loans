<?php
declare(strict_types=1);

/**
 * Mobile API configuration (JWT).
 *
 * Loaded by api.php after the .env file has been read into the environment,
 * so values here come from .env (JWT_SECRET, JWT_EXPIRE).
 */

$jwtSecret = getenv('JWT_SECRET');
if ($jwtSecret === false || trim((string)$jwtSecret) === '') {
    // The fallback secret is public (it is in this file), so anyone could sign
    // tokens with it. Allow it only on the command line and on local hosts;
    // anywhere else the API refuses to run until JWT_SECRET is set in .env.
    $jwtHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $jwtLocal = PHP_SAPI === 'cli' || in_array($jwtHost, ['localhost', '127.0.0.1', '10.0.2.2', '::1', '[::1]'], true);
    if (!$jwtLocal) {
        error_log('JWT_SECRET is not set in .env; mobile API disabled.');
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'The service is not configured. Please contact the office.']);
        exit;
    }
    $jwtSecret = 'nsimbi-impact-local-dev-secret-change-me';
    error_log('JWT_SECRET is not set in .env; using an insecure development secret.');
}

define('JWT_SECRET', (string)$jwtSecret);
define('JWT_EXPIRE', (int)(getenv('JWT_EXPIRE') ?: 86400));

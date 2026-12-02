<?php
declare(strict_types=1);

/**
 * Step 1 check on /apply: tells the applicant straight away if their NIN,
 * email or phone already belongs to an account (so they sign in instead of
 * filling in the whole form), or if the username is taken. Uses the same
 * rules as added_client.php, which checks again on submit.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require "db.php";
require_once __DIR__ . '/../includes/auth_lookup.php';

function check_reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    check_reply(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

// Light per-browser limit so the check cannot be used to probe many accounts.
$now = time();
$hits = array_values(array_filter((array)($_SESSION['apply_account_checks'] ?? []), static fn($t) => $t > $now - 3600));
if (count($hits) >= 30) {
    check_reply(['ok' => true]); // Fall back to the check on submit.
}
$hits[] = $now;
$_SESSION['apply_account_checks'] = $hits;

$value = static fn(string $key): string => trim((string)($_POST[$key] ?? ''));
$username = $value('username');
$email = $value('email');
$phone = $value('phone');
$nin = strtoupper($value('nin'));

try {
    if ($nin !== '') {
        $stmt = $conn->prepare('SELECT 1 FROM customers WHERE nin = ? LIMIT 1');
        $stmt->bind_param('s', $nin);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($exists) {
            check_reply(['ok' => false, 'existing_account' => true,
                'message' => 'You already have an account with this NIN. Sign in to apply for a new loan.']);
        }
    }
    $conflict = auth_identity_conflict($conn, $username, $email, auth_phone_key($phone) !== '' ? $phone : '');
    if ($conflict !== '') {
        check_reply(['ok' => false, 'existing_account' => str_contains($conflict, 'sign in'), 'message' => $conflict]);
    }
} catch (Throwable $e) {
    error_log('Apply account check failed: ' . $e->getMessage());
}

check_reply(['ok' => true]);

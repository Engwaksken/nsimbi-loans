<?php
declare(strict_types=1);

/*
 * Pending Loans > Review: approve, reject, ask for information or delete.
 * The rules live in includes/loan_review.php, shared with the app.
 */

if (session_status() === PHP_SESSION_NONE) session_start();
require 'db.php';
require_once __DIR__ . '/../includes/loan_review.php';

function finishReview(string $message): never {
    $_SESSION['loan_action_feedback'] = $message;
    header('Location: pending_loans.php', true, 303);
    exit;
}
function postText(string $key, int $max = 4000): string {
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) return '';
    return mb_substr(trim($value), 0, $max, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') finishReview('Only POST requests are accepted.');
if (!($conn instanceof mysqli)) finishReview('Database connection is unavailable.');
$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if ($role !== 1 || $actorId <= 0) finishReview('Not authorized to review loans.');
$csrf = postText('csrf_token', 128);
if (empty($_SESSION['loan_review_csrf']) || !hash_equals((string)$_SESSION['loan_review_csrf'], $csrf)) {
    finishReview('Security token invalid or expired. Reload the pending loans page and try again.');
}

$bulk = ($_POST['bulk'] ?? '') === '1';
$rawIds = $bulk ? ($_POST['ids'] ?? []) : [$_POST['id'] ?? null];
if (!is_array($rawIds)) finishReview('Invalid loan selection.');
$ids = [];
foreach ($rawIds as $raw) {
    if (is_scalar($raw) && preg_match('/^[1-9][0-9]*$/', (string)$raw)) $ids[] = (int)$raw;
}

$result = loan_review_apply($conn, $actorId, $role, postText('action', 30), $ids, [
    'comments'      => postText('comments'),
    'reason'        => postText('reason'),
    'info_details'  => postText('info_details'),
    'delete_reason' => postText('delete_reason'),
    'officer_id'    => filter_var($_POST['officer_id'] ?? null, FILTER_VALIDATE_INT) ?: 0,
    'offer_choice'  => postText('offer_choice', 20),
    'custom_amount' => postText('custom_amount', 30),
    'nin_verified'  => ($_POST['nin_verified'] ?? '') === '1',
    'nin_reference' => postText('nin_reference', 100),
    'bulk'          => $bulk,
]);
finishReview(loan_review_summary($result));

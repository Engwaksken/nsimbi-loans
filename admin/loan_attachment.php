<?php
declare(strict_types=1);

/**
 * Shows a file attached to a loan (LPO, supplier invoice, ...) to staff.
 * Loan officers only see attachments on their own clients' loans.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_financing.php';
require_once dirname(__DIR__) . '/includes/officer_assignment.php';

if (empty($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2, 6], true)) {
    http_response_code(403);
    exit('Staff only.');
}

$attachment = loan_attachment_find($conn, (int)($_GET['id'] ?? 0));
if (!$attachment) {
    http_response_code(404);
    exit('File not found.');
}

officer_require_loan($conn, (int)$attachment['loan_id']);

loan_attachment_stream($attachment, isset($_GET['download']));

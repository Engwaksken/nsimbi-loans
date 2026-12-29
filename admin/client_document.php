<?php
/**
 * Shows a client-uploaded document to staff (admins and loan officers).
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/client_documents.php';

if (!isset($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2], true)) {
    page_error(403, 'This is for staff only.');
}

$doc = client_docs_find($conn, (int)($_GET['id'] ?? 0));
if (!$doc) {
    page_error(404, 'Document not found.');
}

client_docs_stream($doc, isset($_GET['download']));

<?php
declare(strict_types=1);

/**
 * Access check for back-office scripts that load without admin/nav-head.php
 * (the AJAX endpoints in admin/ajax). Allows the same roles as the admin
 * area: admins (1), loan officers (2) and accountants (6). Clients, staff
 * borrowers, startups and ESOs have web sessions too, so "logged in" alone
 * is not enough. Officer scoping (officer_require_loan and friends) still
 * applies after this check.
 */

const STAFF_AREA_ROLES = [1, 2, 6];

function staff_area_allowed(array $roles = STAFF_AREA_ROLES): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    return !empty($_SESSION['logged_in']) && in_array((int)($_SESSION['role'] ?? 0), $roles, true);
}

/**
 * Stops the request with 403 unless a staff member is signed in.
 * $format: 'html' for fragments, 'json' for {success,message}, or
 * 'search' for {results: [], message}.
 */
function staff_area_require(string $format = 'html', array $roles = STAFF_AREA_ROLES): void
{
    if (staff_area_allowed($roles)) {
        return;
    }
    http_response_code(403);
    $message = 'Please sign in with a staff account.';
    if ($format === 'json' || $format === 'search') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($format === 'search'
            ? ['results' => [], 'message' => $message]
            : ['success' => false, 'message' => $message]);
    } else {
        echo '<div class="alert alert-danger">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    exit;
}

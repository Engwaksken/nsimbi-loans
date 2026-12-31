<?php
declare(strict_types=1);

/*
 * Startup portal bootstrap: session, database, sign-in check and the signed-in
 * startup ($stpStartup, $stpUserId). Every startup page requires this first;
 * pages then call stp_page_start() / stp_page_end() around their content.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once dirname(__DIR__) . '/includes/database.php';
require_once dirname(__DIR__) . '/includes/startup_applications.php';
require_once dirname(__DIR__) . '/includes/loan_financing.php';

function stp_kick(string $message): never
{
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['error'] = $message;
    header('Location: /login');
    exit;
}

if (!isset($_SESSION['id'], $_SESSION['role']) || (int)$_SESSION['role'] !== ROLE_STARTUP) {
    $_SESSION['error'] = 'Please sign in to the startup portal.';
    header('Location: /login');
    exit;
}

startup_apps_ensure_schema($conn);
loan_financing_ensure_schema($conn);

$stpUserId = (int)$_SESSION['id'];
$stmt = $conn->prepare('
    SELECT s.*, u.username, u.status AS user_status
    FROM startups s INNER JOIN user u ON u.id = s.startup_id
    WHERE s.startup_id = ? AND u.role = ' . ROLE_STARTUP . ' LIMIT 1
');
$stmt->bind_param('i', $stpUserId);
$stmt->execute();
$stpStartup = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$stpStartup) {
    stp_kick('Startup profile not found. Please contact us.');
}
if ((int)$stpStartup['user_status'] !== 1) {
    stp_kick('Your account is not active yet. We will email you once it is approved.');
}
if (in_array(strtolower((string)$stpStartup['status']), ['blocked', 'rejected'], true)) {
    stp_kick('Your startup account is not active. Please contact us.');
}

/** True when the startup may apply for financing (approved and active). */
function stp_can_apply(array $startup): bool
{
    $status = strtolower(trim((string)($startup['status'] ?? '')));
    return $status === '' || $status === 'active';
}

function stp_e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function stp_money($amount): string
{
    return 'UGX ' . number_format((float)$amount);
}

function stp_date(?string $date): string
{
    $ts = $date ? strtotime($date) : false;
    return $ts ? date('j M Y', $ts) : '-';
}

/** Badge class for a loan status. */
function stp_status_class(string $status): string
{
    return match (strtoupper(trim($status))) {
        'PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED' => 'warning',
        'APPROVED', 'OUTSTANDING', 'ACTIVE' => 'primary',
        'CLEARED', 'SUCCESSFUL', 'PAID' => 'success',
        'OVERDUE', 'REJECTED', 'CANCELLED', 'FAILED', 'REVERSED' => 'danger',
        default => 'secondary',
    };
}

function stp_status_label(string $status): string
{
    $status = strtoupper(trim($status));
    return match ($status) {
        'PENDING', 'INFO_PROVIDED' => 'Under review',
        'INFO_REQUESTED' => 'More information needed',
        'APPROVED' => 'Approved - payment on the way',
        'OUTSTANDING', 'ACTIVE' => 'Active',
        default => ucfirst(strtolower(str_replace('_', ' ', $status))),
    };
}

/** This startup's loans, newest first. */
function stp_loans(mysqli $conn, int $startupId): array
{
    $stmt = $conn->prepare("
        SELECT l.*, COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.loan_id = l.id
                              AND UPPER(COALESCE(p.status, '')) NOT IN ('PENDING', 'REJECTED', 'REVERSED')), 0) AS paid
        FROM loan l
        WHERE l.client_id = ? AND l.client_type = 'startup' AND l.organisation_id IS NULL
        ORDER BY l.id DESC
    ");
    $stmt->bind_param('i', $startupId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Flash messages set before a redirect. */
function stp_flash_html(): string
{
    $html = '';
    foreach (['success' => 'success', 'error' => 'danger'] as $key => $class) {
        if (!empty($_SESSION[$key])) {
            $html .= '<div class="alert alert-' . $class . '">' . stp_e($_SESSION[$key]) . '</div>';
            unset($_SESSION[$key]);
        }
    }
    return $html;
}

function stp_page_start(string $title): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . stp_e($title) . ' | Startup Portal</title>'
        . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">'
        . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">'
        . '<style>
            body{background:#f6f8fb}
            .stp-main{flex:1;min-width:0;padding:28px}
            .stp-card{background:#fff;border:0;border-radius:16px;box-shadow:0 8px 24px rgba(15,23,42,.06);padding:24px;margin-bottom:22px}
            .stp-page-title{font-weight:700;margin:0 0 4px}
            .stp-sub{color:#64748b;margin:0 0 22px}
            .stp-stat{display:flex;gap:11px;align-items:center;min-height:70px;padding:10px 14px;border-radius:12px}
            .stp-stat i{width:32px;height:32px;flex-shrink:0;border-radius:8px;display:grid;place-items:center;background:rgba(13,110,253,.1);color:#0d6efd;font-size:13px}
            .stp-stat b{display:block;font-size:17px;line-height:1.2}
            .stp-stat span{color:#64748b;font-size:12px}
            .stp-table th{font-size:12px;text-transform:uppercase;color:#64748b;font-weight:600}
            .stp-type{font-size:12px;color:#64748b}
          </style></head><body>';
    global $stpStartup;
    require __DIR__ . '/sidebar.php';
}

function stp_page_end(): void
{
    require __DIR__ . '/footer.php';
}

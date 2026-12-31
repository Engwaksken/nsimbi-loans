<?php
declare(strict_types=1);

/*
 * ESO portal bootstrap: session, database, sign-in check (user role 7) and the
 * signed-in ESO ($esoRow). Pages call eso_page_start() / eso_page_end().
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once dirname(__DIR__) . '/includes/database.php';
require_once dirname(__DIR__) . '/includes/startup_applications.php';

function eso_portal_kick(string $message): never
{
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['error'] = $message;
    header('Location: /login');
    exit;
}

if (!isset($_SESSION['id'], $_SESSION['role']) || (int)$_SESSION['role'] !== ROLE_ESO) {
    $_SESSION['error'] = 'Please sign in to the ESO portal.';
    header('Location: /login');
    exit;
}

startup_apps_ensure_schema($conn);
$esoUserId = (int)$_SESSION['id'];
$esoRow = eso_for_user($conn, $esoUserId);
if (!$esoRow) {
    eso_portal_kick('No ESO is linked to this account. Please contact us.');
}
if ($esoRow['status'] !== 'active') {
    eso_portal_kick('Your ESO account is not active. Please contact us.');
}

function eso_p_e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function eso_page_start(string $title, string $active): void
{
    global $esoRow;
    $nav = [
        'dashboard'   => ['fa-chart-line', 'My Startups'],
        'add-startup' => ['fa-plus-circle', 'Register a Startup'],
    ];
    $links = '';
    foreach ($nav as $page => [$icon, $label]) {
        $links .= '<a class="' . ($page === $active ? 'active' : '') . '" href="' . $page . '"><i class="fas ' . $icon . '"></i> ' . $label . '</a>';
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . eso_p_e($title) . ' | ESO Portal</title>'
        . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">'
        . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">'
        . '<style>
            body{background:#f6f8fb}
            .eso-layout{display:flex;min-height:100vh}
            .eso-side{width:260px;flex-shrink:0;background:linear-gradient(180deg,#0f2f26,#173f32);color:#fff;padding:22px 16px;position:sticky;top:0;height:100vh}
            .eso-side h1{font-size:17px;font-weight:700;margin:0 0 4px}
            .eso-side small{color:#b9cbbf}
            .eso-side nav{margin-top:26px;display:grid;gap:4px}
            .eso-side nav a{color:#dbe7df;text-decoration:none;padding:10px 12px;border-radius:10px;font-size:14px}
            .eso-side nav a i{width:22px}
            .eso-side nav a.active,.eso-side nav a:hover{background:rgba(255,255,255,.1);color:#fff}
            .eso-main{flex:1;min-width:0;padding:28px}
            .eso-card{background:#fff;border-radius:16px;box-shadow:0 8px 24px rgba(15,23,42,.06);padding:24px;margin-bottom:22px}
            .eso-card .enquiry-form h2{font-size:17px;font-weight:700;margin:20px 0 4px;padding-top:16px;border-top:1px solid #eef1f5}
            .eso-card .enquiry-form h2:first-child{border:0;margin-top:0;padding-top:0}
            .enquiry-form label{display:block;font-weight:600;font-size:13px;margin-bottom:12px}
            .enquiry-form input,.enquiry-form select,.enquiry-form textarea{display:block;width:100%;margin-top:6px;padding:9px 12px;border:1px solid #d6dbe3;border-radius:8px;font-weight:400}
            .ef-grid{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
            .hint{font-weight:400;color:#6b7280;font-size:12px}
            .eso-stat{min-height:70px;padding:10px 14px;border-radius:12px}.eso-stat b{display:block;font-size:17px;line-height:1.2}.eso-stat span{color:#64748b;font-size:12px}
            @media(max-width:900px){.eso-layout{display:block}.eso-side{width:auto;height:auto;position:static}.ef-grid{grid-template-columns:1fr}}
          </style></head><body><div class="eso-layout">'
        . '<aside class="eso-side"><h1>' . eso_p_e($esoRow['name']) . '</h1><small>ESO partner portal</small>'
        . '<nav>' . $links . '<a href="logout"><i class="fas fa-sign-out-alt"></i> Logout</a></nav></aside>'
        . '<main class="eso-main">';
}

function eso_page_end(): void
{
    echo '</main></div><script src="/assets/js/form-placeholders.js" defer></script></body></html>';
}

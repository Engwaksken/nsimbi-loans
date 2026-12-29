<?php
declare(strict_types=1);

/*
 * page_error(): stop a page with the site's standard error page.
 *
 * Loaded by includes/database.php, so every page and portal can use it.
 *  - Nothing printed yet: the full error page (includes/error_page.php).
 *  - The portal menu is already printed: the same message inside the portal.
 *  - Requests that are not page visits (AJAX, the mobile app, images): the
 *    message as plain text.
 * Never put SQL or other technical detail in $message; pass it as $detail,
 * which only goes to the PHP error log.
 */

/** True when a person opened this address in the browser (not AJAX or the app). */
function page_error_is_visit(): bool
{
    return PHP_SAPI !== 'cli'
        && stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false
        && strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') !== 0;
}

/** Where the main button goes: the signed-in person's dashboard, or the login page. */
function page_error_button(): array
{
    $area = [1 => 'admin', 2 => 'admin', 6 => 'admin', 3 => 'clients', 4 => 'staff', 5 => 'startups', 7 => 'esos'][(int)($_SESSION['role'] ?? 0)] ?? '';
    return !empty($_SESSION['logged_in']) && $area !== ''
        ? ['href' => '/' . $area . '/dashboard', 'label' => 'Back to dashboard']
        : ['href' => '/login', 'label' => 'Sign in'];
}

function page_error_title(int $code): string
{
    return [
        400 => 'This page could not be opened',
        403 => 'You do not have access to this page',
        404 => 'Page not found',
        410 => 'This is no longer available',
        503 => 'We will be back shortly',
    ][$code] ?? 'Something went wrong';
}

function page_error(int $code, string $message = '', string $detail = ''): never
{
    if ($detail !== '') {
        error_log('Page error ' . $code . ' (' . ($_SERVER['SCRIPT_NAME'] ?? '') . '): ' . $detail);
    }
    if ($message === '') {
        $message = $code >= 500 ? 'The problem is on our side. Please try again in a few minutes.' : 'Please check the link and try again.';
    }

    if (!page_error_is_visit()) {
        if (!headers_sent()) http_response_code($code);
        exit(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
    }

    // Has the portal's own page (menu, top bar) been started?
    $printed = '';
    while (ob_get_level() > 0) {
        $level = ob_get_level();
        $printed = ob_get_contents() . $printed;
        if (!@ob_end_clean() || ob_get_level() >= $level) break;
    }
    $inPortal = headers_sent() || (stripos($printed, '<body') !== false && stripos($printed, 'sidebar') !== false);
    if (!headers_sent()) http_response_code($code);

    $button = page_error_button();
    if ($inPortal) {
        echo $printed;
        page_error_panel($code, $message, $button);
    }

    $db = $GLOBALS['conn'] ?? null;
    if ($db instanceof mysqli) {
        try {
            require_once __DIR__ . '/error_page.php';
            site_error_page($db, $code, page_error_title($code), $message, $button);
        } catch (Throwable $e) {
            error_log('Error page failed: ' . $e->getMessage());
        }
    }
    page_error_plain_page($code, $message);
}

/** The message inside a portal page whose menu is already on screen. */
function page_error_panel(int $code, string $message, array $button): never
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    echo '<div class="page-content"><div class="card"><div class="card-body" style="text-align:center;padding:3rem 1.5rem">'
        . '<h2 style="font-size:1.5rem;margin:0 0 .6rem">' . $e(page_error_title($code)) . '</h2><p style="margin:0 0 1.2rem">' . $e($message) . '</p>'
        . '<p><a class="btn btn-primary" href="' . $e($button['href']) . '">' . $e($button['label']) . '</a></p>'
        . '<p class="text-muted" style="margin:1.2rem 0 0;font-size:.8rem">Error code: ' . $code . '</p></div></div></div>';
    $footer = dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) . '/footer.php';
    if (is_file($footer)) {
        try {
            require_once $footer; // Closes the page and loads the menu scripts.
        } catch (Throwable $ex) {
            error_log('Error page footer failed: ' . $ex->getMessage());
        }
    }
    exit;
}

/** Simple page that needs neither the database nor the website settings. */
function page_error_plain_page(int $code, string $message): never
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $title = page_error_title($code);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $title . ' | Nsimbi Impact</title>'
        . '<link rel="stylesheet" href="/assets/css/public-site.css"><link rel="stylesheet" href="/assets/css/nsimbi-theme.css"></head>'
        . '<body><main><div class="editorial-page"><h1>' . $title . '</h1>'
        . '<p class="editorial-lede">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><a class="button button-dark" href="/">Go to the homepage</a></p>'
        . '<p>Error code: ' . $code . '</p></div></main></body></html>';
    exit;
}

// A page that crashes shows the error page instead of a blank screen. AJAX and
// app requests keep an empty 500 reply; scripts with their own handler
// (admin/includes/process-new-loan.php) replace this one.
if (PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $e): void {
        error_log('PHP Fatal error:  Uncaught ' . $e);
        if (page_error_is_visit()) {
            page_error(500);
        }
        if (!headers_sent()) http_response_code(500);
    });
}

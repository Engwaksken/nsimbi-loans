<?php
declare(strict_types=1);

/*
 * Error page for the whole site: ErrorDocument in the root .htaccess points
 * here with ?code=404 and so on. The shared page needs the database (theme,
 * menu), so check first and show a simple page when the database is down.
 */

require_once __DIR__ . '/includes/env.php';
require_once __DIR__ . '/includes/page_error.php';

$code = (int)($_GET['code'] ?? 404);
if (!in_array($code, [400, 403, 404, 500, 503], true)) {
    $code = 404;
}

$databaseUp = false;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $pass = getenv('DB_PASS');
    $probe = new mysqli(getenv('DB_HOST') ?: 'localhost', (string)getenv('DB_USER'),
        $pass !== false ? $pass : (string)getenv('DB_PASSWORD'), (string)getenv('DB_NAME'), (int)(getenv('DB_PORT') ?: 3306));
    $probe->close();
    $databaseUp = getenv('DB_USER') && getenv('DB_NAME');
} catch (Throwable $e) {
    error_log('Error page shown without the database: ' . $e->getMessage());
}

if ($databaseUp) {
    require_once __DIR__ . '/includes/config.php';
    require_once __DIR__ . '/includes/error_page.php';
    site_error_page($conn, $code);
}

page_error_plain_page($code, 'Please check the link, or try again in a few minutes.');

<?php
declare(strict_types=1);

/*
 * Error page for the whole site: ErrorDocument in the root .htaccess points
 * here with ?code=404 and so on. The shared page needs the database (theme,
 * menu), and includes/database.php stops with plain text when it cannot
 * connect, so check first and show a simple page when the database is down.
 */

require_once __DIR__ . '/includes/env.php';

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

http_response_code($code);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$title = $code === 404 ? 'Page not found' : ($code === 403 ? 'You do not have access to this page' : 'Something went wrong');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $title ?> | Nsimbi Impact</title>
<link rel="stylesheet" href="/assets/css/public-site.css">
<link rel="stylesheet" href="/assets/css/nsimbi-theme.css">
</head>
<body>
<main><div class="editorial-page">
<h1><?= $title ?></h1>
<p class="editorial-lede">Please check the link, or try again in a few minutes.</p>
<p><a class="button button-dark" href="/">Go to the homepage</a></p>
<p>Error code: <?= $code ?></p>
</div></main>
</body>
</html>

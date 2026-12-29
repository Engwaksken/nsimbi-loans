<?php
declare(strict_types=1);

/*
 * The site's standard error page (public header, footer and theme).
 *
 * Shown by error.php for errors the web server raises (ErrorDocument in the
 * root .htaccess) and by public pages for their own "not found" cases.
 */

require_once __DIR__ . '/site_public.php';

/** code => [title, message] */
function site_error_texts(): array
{
    return [
        400 => ['This page could not be opened', 'The link may be incomplete. Please check it and try again.'],
        403 => ['You do not have access to this page', 'If you think you should, sign in with the right account or contact us.'],
        404 => ['Page not found', 'The page may have moved, or the link may be incomplete or out of date.'],
        410 => ['This is no longer available', 'It has been removed.'],
        500 => ['Something went wrong', 'The problem is on our side. Please try again in a few minutes.'],
        503 => ['We will be back shortly', 'The site is busy or being updated. Please try again in a few minutes.'],
    ];
}

/**
 * Send the error page with its status code and stop.
 *
 * @param array $button ['href' => ..., 'label' => ...] main button; the homepage by default
 */
function site_error_page(mysqli $db, int $code, string $title = '', string $message = '', array $button = []): never
{
    $texts = site_error_texts();
    if (!isset($texts[$code])) $code = 404;
    $title = $title !== '' ? $title : $texts[$code][0];
    $message = $message !== '' ? $message : $texts[$code][1];
    $button = $button ?: ['href' => '/', 'label' => 'Go to the homepage'];

    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');

    $settings = site_settings($db);
    echo site_public_head($title . ' | ' . $settings['site_name'], $message);
    echo site_public_header([], site_nav_pages($db));
    echo '<main><div class="editorial-page"><h1>' . site_e($title) . '</h1>'
        . '<p class="editorial-lede">' . site_e($message) . '</p>'
        . '<p><a class="button button-dark" href="' . site_e($button['href']) . '">' . site_e($button['label']) . ' <i class="fa-solid fa-arrow-right"></i></a></p>'
        . '<p>You can also <a href="/login" style="text-decoration:underline">sign in</a> or <a href="/contact-us" style="text-decoration:underline">contact us</a>. Error code: ' . $code . '</p>'
        . '</div></main>';
    echo site_public_footer();
    exit;
}

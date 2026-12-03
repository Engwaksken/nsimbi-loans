<?php
declare(strict_types=1);

/** Shared public layout (head, header, footer) for the homepage and CMS pages. */

require_once __DIR__ . '/site_cms.php';

function site_public_head(string $title, string $description): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . site_e($title) . '</title><meta name="description" content="' . site_e($description) . '">'
        . site_seo_tags($title, $description)
        . site_favicon_tags()
        . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
        . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">'
        . '<link rel="stylesheet" href="' . site_asset('/assets/css/public-site.css') . '">'
        . '<link rel="stylesheet" href="' . site_asset('/assets/css/nsimbi-theme.css') . '">'
        . '<link rel="stylesheet" href="' . site_asset('/assets/css/site-builder.css') . '">'
        . site_public_style_tags()
        . '</head><body>';
}

/** Public base URL of the site as visitors reach it, e.g. https://nsimbiimpact.com. */
function site_base_url(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:[0-9]+)?$/', $host)) {
        return rtrim(SITE_URL, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || !in_array($host, ['localhost', '127.0.0.1'], true) && !str_starts_with($host, 'localhost:');
    return ($https ? 'https://' : 'http://') . $host;
}

/** Search-engine and social tags: canonical URL, Open Graph, and organisation data on the homepage. */
function site_seo_tags(string $title, string $description): string
{
    $s = site_settings();
    $base = site_base_url();
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $url = $base . $path;
    $logo = preg_match('#^https?://#i', $s['logo']) ? $s['logo'] : $base . '/' . ltrim($s['logo'], '/');
    $html = '<meta name="robots" content="index,follow">'
        . '<link rel="canonical" href="' . site_e($url) . '">'
        . '<meta property="og:type" content="website">'
        . '<meta property="og:site_name" content="' . site_e($s['site_name']) . '">'
        . '<meta property="og:title" content="' . site_e($title) . '">'
        . '<meta property="og:description" content="' . site_e($description) . '">'
        . '<meta property="og:url" content="' . site_e($url) . '">'
        . '<meta property="og:image" content="' . site_e($logo) . '">'
        . '<meta name="twitter:card" content="summary">';
    $play = site_play_store_url();
    if ($play !== '') {
        $html .= '<meta name="google-play-app" content="app-id=' . site_e(site_play_app_id($play)) . '">';
    }
    if ($path === '/') {
        $data = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Organization',
                'name' => $s['site_name'],
                'url' => $base . '/',
                'logo' => $logo,
                'email' => $s['enquiry_email'],
                'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Plot 12, Corporation Rise, Bukoto', 'addressLocality' => 'Kampala', 'addressCountry' => 'UG'],
                'sameAs' => array_values(array_filter(['https://www.facebook.com/witug/', 'https://x.com/wituganda', 'https://www.linkedin.com/company/witu/', $play])),
            ],
            ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $s['site_name'], 'url' => $base . '/'],
        ];
        if ($play !== '') {
            $data[] = [
                '@context' => 'https://schema.org',
                '@type' => 'MobileApplication',
                'name' => $s['site_name'],
                'operatingSystem' => 'ANDROID',
                'applicationCategory' => 'FinanceApplication',
                'downloadUrl' => $play,
                'installUrl' => $play,
                'url' => $play,
                'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'UGX'],
                'publisher' => ['@type' => 'Organization', 'name' => $s['site_name'], 'url' => $base . '/'],
            ];
        }
        $html .= '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';
    }
    return $html;
}

/** Cache-busted asset URL. */
function site_asset(string $path): string
{
    $file = dirname(__DIR__) . $path;
    return site_e($path . (is_file($file) ? '?v=' . filemtime($file) : ''));
}

/**
 * @param array $menu     [['href' => '#story', 'label' => 'Overview'], ...]
 * @param array $navPages published CMS pages (title, slug)
 */
function site_public_header(array $menu, array $navPages): string
{
    $s = site_settings();
    $donor = '/join-us';
    $play = site_play_store_url();
    $html = '<div class="top-strip"><span><i class="fa-solid fa-location-dot"></i> Plot 12, Corporation Rise, Bukoto | Kampala | Uganda</span><div>'
        . ($play !== '' ? '<a class="strip-app" href="' . site_e($play) . '" target="_blank" rel="noopener"><i class="fa-brands fa-google-play"></i> Download the App</a>' : '')
        . '<a href="/apply-startup">Register a Startup</a>'
        . '<a href="/eso-apply">ESO Partners</a>'
        . '<a href="' . $donor . '">Partner with Us</a>'
        . '<a href="https://www.facebook.com/witug/" aria-label="Facebook"><i class="fa-brands fa-facebook-f"></i></a>'
        . '<a href="https://x.com/wituganda" aria-label="X"><i class="fa-brands fa-x-twitter"></i></a>'
        . '<a href="https://www.linkedin.com/company/witu/" aria-label="LinkedIn"><i class="fa-brands fa-linkedin-in"></i></a></div></div>'
        . '<header class="public-header">' . site_brand_link('header') . '<nav>';
    foreach ($menu as $item) {
        $html .= '<a href="' . site_e($item['href']) . '">' . site_e($item['label']) . '</a>';
    }
    $html .= '<a class="mobile-apply" href="/apply">Apply for a Loan</a>';
    $html .= '<a class="mobile-apply" href="/apply-startup">Register a Startup</a>';
    if ($play !== '') {
        $html .= '<a class="mobile-apply" href="' . site_e($play) . '" target="_blank" rel="noopener"><i class="fa-brands fa-google-play"></i> Download the App</a>';
    }
    foreach ($navPages as $navPage) {
        $html .= '<a href="/' . site_e($navPage['slug']) . '">' . site_e($navPage['title']) . '</a>';
    }
    return $html . '</nav><div class="header-actions"><a class="header-cta donor-cta" href="' . $donor . '">Partner with Us</a>'
        . '<a class="header-cta" href="/apply">Apply for a Loan <i class="fa-solid fa-arrow-right"></i></a></div>'
        . '<button class="menu-toggle" aria-label="Toggle menu"><i class="fa-solid fa-bars"></i></button></header>';
}

function site_public_footer(): string
{
    $s = site_settings();
    $play = site_play_store_url();
    $app = $play === '' ? '' : '<section class="app-band" aria-label="Mobile app"><div><span class="app-band-label">MOBILE APP</span>'
        . '<h2>Download the ' . site_e($s['site_name']) . ' app</h2>'
        . '<p>Apply for a loan, track your repayments and stay in touch with your loan officer from your phone.</p></div>'
        . '<a class="play-badge" href="' . site_e($play) . '" target="_blank" rel="noopener"><i class="fa-brands fa-google-play"></i><span><small>GET IT ON</small>Google Play</span></a></section>';
    return $app . '<footer class="public-footer"><div class="footer-top">' . site_brand_link('footer')
        . '<p>Dignity for women, wrapped in capital.<br>Building opportunity, one business at a time.</p><div class="socials">'
        . '<a href="https://www.facebook.com/witug/" aria-label="Facebook"><i class="fa-brands fa-facebook-f"></i></a>'
        . '<a href="https://x.com/wituganda" aria-label="X"><i class="fa-brands fa-x-twitter"></i></a>'
        . '<a href="https://www.linkedin.com/company/witu/" aria-label="LinkedIn"><i class="fa-brands fa-linkedin-in"></i></a></div></div>'
        . '<div class="footer-bottom"><span>© ' . date('Y') . ' ' . site_e($s['site_name']) . ' | Plot 12, Corporation Rise, Bukoto | Kampala, Uganda</span>'
        . '<nav class="footer-links" aria-label="Footer"><a href="/contact-us">Contact us</a><a href="/join-us">Partner with Us</a><a href="/apply-startup">Register a startup</a><a href="/eso-apply">Apply as an ESO</a><a href="/privacy-policy">Privacy policy</a>'
        . ($play !== '' ? '<a href="' . site_e($play) . '" target="_blank" rel="noopener">Download the app</a>' : '')
        . '<a href="/login">Client &amp; staff login <i class="fa-solid fa-arrow-right"></i></a></nav></div></footer>'
        . '<script src="' . site_asset('/assets/js/site-builder.js') . '" defer></script><script src="' . site_asset('/assets/js/form-placeholders.js') . '" defer></script></body></html>';
}

/** Published pages for the header menu (excluding home). */
function site_nav_pages(mysqli $db): array
{
    try {
        return $db->query("SELECT title, slug FROM site_pages WHERE status='published' AND slug <> 'home' AND show_in_menu = 1 ORDER BY title LIMIT 5")->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $ignored) {
        // Before the CMS upgrade adds show_in_menu.
        try {
            return $db->query("SELECT title, slug FROM site_pages WHERE status='published' AND slug <> 'home' ORDER BY title LIMIT 5")->fetch_all(MYSQLI_ASSOC);
        } catch (Throwable $alsoIgnored) {
            return [];
        }
    }
}

/** Legacy CTA paths stored before clean URLs existed. */
function site_normalize_cta(string $url): string
{
    $url = trim($url);
    if ($url === 'clients/index.php') return '/apply';
    if ($url === 'login.php') return '/login';
    return site_clean_link($url) ?: '#';
}

/** Sections and slides for a page; failures (tables missing) yield empty lists. */
function site_page_blocks(mysqli $db, int $pageId): array
{
    try {
        return [site_page_sections($db, $pageId), site_page_slides($db, $pageId)];
    } catch (Throwable $ignored) {
        return [null, []];
    }
}

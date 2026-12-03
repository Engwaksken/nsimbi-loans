<?php
declare(strict_types=1);

/* XML sitemap served at /sitemap.xml: public routes plus published CMS pages. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/site_public.php';

$base = site_base_url();
$paths = ['/', '/apply', '/apply-startup', '/eso-apply', '/join-us', '/login'];
try {
    $result = $conn->query("SELECT slug FROM site_pages WHERE status = 'published' AND slug <> 'home' ORDER BY slug");
    while ($row = $result->fetch_assoc()) {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', (string)$row['slug'])) {
            $paths[] = '/' . $row['slug'];
        }
    }
} catch (Throwable $ignored) {
    // CMS tables missing: list the fixed routes only.
}

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach (array_unique($paths) as $path) {
    echo '  <url><loc>' . htmlspecialchars($base . $path, ENT_XML1) . '</loc>'
        . '<changefreq>' . ($path === '/' ? 'weekly' : 'monthly') . '</changefreq>'
        . '<priority>' . ($path === '/' ? '1.0' : '0.7') . '</priority></url>' . "\n";
}
echo '</urlset>' . "\n";

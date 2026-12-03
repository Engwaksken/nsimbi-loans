<?php
declare(strict_types=1);

/**
 * Shared website CMS helpers: global brand settings (name, logo, favicon,
 * fonts), page sections, hero slides, media uploads and public rendering.
 *
 * Include from a page's top-level scope so $conn from database.php is global.
 */

require_once __DIR__ . '/database.php';

const SITE_UPLOAD_DIR = 'uploads/site';

/* ------------------------------------------------------------------ */
/* Schema                                                              */
/* ------------------------------------------------------------------ */

function site_cms_ensure_schema(mysqli $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $db->query("CREATE TABLE IF NOT EXISTS site_settings (
        setting_key VARCHAR(60) NOT NULL PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS site_page_sections (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        page_id INT UNSIGNED NOT NULL,
        section_type VARCHAR(30) NOT NULL DEFAULT 'text',
        label VARCHAR(120) NOT NULL DEFAULT '',
        heading VARCHAR(220) NOT NULL DEFAULT '',
        heading_accent VARCHAR(220) NOT NULL DEFAULT '',
        body TEXT NULL,
        items TEXT NULL,
        media_type ENUM('none','image','video') NOT NULL DEFAULT 'none',
        media_url VARCHAR(500) NOT NULL DEFAULT '',
        button_label VARCHAR(80) NOT NULL DEFAULT '',
        button_url VARCHAR(500) NOT NULL DEFAULT '',
        anchor VARCHAR(60) NOT NULL DEFAULT '',
        menu_label VARCHAR(60) NOT NULL DEFAULT '',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_sections_page (page_id, sort_order),
        CONSTRAINT fk_sections_page FOREIGN KEY (page_id) REFERENCES site_pages(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS site_page_slides (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        page_id INT UNSIGNED NOT NULL,
        media_type ENUM('image','video') NOT NULL DEFAULT 'image',
        media_url VARCHAR(500) NOT NULL,
        title VARCHAR(220) NOT NULL DEFAULT '',
        caption VARCHAR(500) NOT NULL DEFAULT '',
        button_label VARCHAR(80) NOT NULL DEFAULT '',
        button_url VARCHAR(500) NOT NULL DEFAULT '',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_slides_page (page_id, sort_order),
        CONSTRAINT fk_slides_page FOREIGN KEY (page_id) REFERENCES site_pages(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS site_enquiries (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        form_type ENUM('contact','donor') NOT NULL,
        partner_type VARCHAR(40) NOT NULL DEFAULT '',
        name VARCHAR(150) NOT NULL,
        organisation VARCHAR(200) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL,
        phone VARCHAR(40) NOT NULL DEFAULT '',
        country VARCHAR(100) NOT NULL DEFAULT '',
        website VARCHAR(255) NOT NULL DEFAULT '',
        subject VARCHAR(200) NOT NULL DEFAULT '',
        interests VARCHAR(500) NOT NULL DEFAULT '',
        message TEXT NULL,
        status ENUM('new','read','handled') NOT NULL DEFAULT 'new',
        ip_hash CHAR(64) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_enquiries_status (status, created_at),
        INDEX idx_enquiries_ip (ip_hash, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Answers to the partner-specific questions on /join-us forms, as JSON {label: answer}.
    if ($db->query("SHOW COLUMNS FROM site_enquiries LIKE 'details'")->num_rows === 0) {
        $db->query("ALTER TABLE site_enquiries ADD COLUMN details TEXT NULL AFTER message");
    }

    if ($db->query("SHOW COLUMNS FROM site_pages LIKE 'show_in_menu'")->num_rows === 0) {
        $db->query("ALTER TABLE site_pages ADD COLUMN show_in_menu TINYINT(1) NOT NULL DEFAULT 1 AFTER status");
    }

    site_cms_seed_home_sections($db);
    site_cms_seed_default_pages($db);
}

/** Create Contact and Privacy Policy pages once (skips slugs already in use). */
function site_cms_seed_default_pages(mysqli $db): void
{
    if (site_settings($db)['default_pages_seeded'] === '1') return;
    $base = ['label' => '', 'heading' => '', 'heading_accent' => '', 'body' => '', 'items' => '', 'media_type' => 'none', 'media_url' => '', 'button_label' => '', 'button_url' => '', 'anchor' => '', 'menu_label' => '', 'is_active' => 1];
    foreach (site_default_pages() as $page) {
        $check = $db->prepare('SELECT id FROM site_pages WHERE slug=?');
        $check->bind_param('s', $page['slug']); $check->execute();
        $exists = $check->get_result()->fetch_assoc(); $check->close();
        if ($exists) continue;
        $empty = '';
        $stmt = $db->prepare("INSERT INTO site_pages (title, slug, meta_description, hero_title, hero_subtitle, body_content, cta_label, cta_url, hero_image, status, show_in_menu) VALUES (?,?,?,?,?,?,?,?,?,'published',?)");
        $stmt->bind_param('sssssssssi', $page['title'], $page['slug'], $page['meta'], $page['hero_title'], $page['hero_subtitle'], $empty, $empty, $empty, $empty, $page['menu']);
        $stmt->execute(); $pageId = (int)$stmt->insert_id; $stmt->close();
        $order = 0;
        foreach ($page['sections'] as $section) {
            $section += $base;
            $section['sort_order'] = ($order += 10);
            site_section_save($db, $pageId, 0, $section);
        }
    }
    site_settings_save($db, ['default_pages_seeded' => '1']);
}

function site_default_pages(): array
{
    $privacy = <<<'TXT'
Last updated: 5 November 2026

Nsimbi Impact ("we", "us") respects your privacy. This policy explains what personal information we collect through this website, our loan application and our client, staff and partner portals, how we use it, and the choices you have. We handle personal data in line with Uganda's Data Protection and Privacy Act, 2019 and its regulations.

## Information we collect
- Contact details you give us: name, email address, phone number and postal or business address.
- Loan application details: date of birth, gender, National Identification Number (NIN), copies of your national ID, bank name and account number, business information, next-of-kin details and your electronic signature.
- Loan account information: loan amounts, repayments, schedules and credit assessments.
- Donor, ESO and partner enquiries: your organisation, role, country, website and how you would like to work with us.
- Messages you send through our contact forms, and newsletter subscriptions.
- Basic technical information such as your browser type and the pages you visit, used to keep the site secure and working.

## How we use your information
- To assess and process loan applications, verify identity and manage loans and repayments.
- To provide business support, training and partner programmes.
- To respond to enquiries and keep in touch with donors, ESOs and partners.
- To send newsletters you have subscribed to. You can unsubscribe at any time.
- To meet legal, regulatory, audit and reporting obligations, and to prevent fraud.

## Legal basis
We process personal data with your consent, to take steps towards or perform a loan agreement with you, to comply with the law, or where we have a legitimate interest that does not override your rights.

## Sharing your information
We do not sell your personal data. We share it only where needed with:
- Our staff and loan officers who process your application or account.
- Service providers that host our systems, send email or process payments for us, under confidentiality obligations.
- Funding and programme partners, using aggregated or anonymised data wherever possible.
- Regulators, law enforcement or courts when the law requires it.

## Keeping your information safe
Access to personal data is limited to authorised people, accounts are protected by passwords, and documents you upload are stored on secured servers. No system is completely secure, so please keep your login details private and tell us straight away if you think your account has been misused.

## How long we keep it
We keep personal data only for as long as needed for the purposes above, including for the life of a loan and any period afterwards required by law, accounting or audit rules. We then delete or anonymise it.

## Your rights
You may ask to access the personal data we hold about you, correct it, object to or restrict certain processing, withdraw consent, or ask us to delete it where the law allows. To make a request, contact us using the details below. You may also complain to Uganda's Personal Data Protection Office.

## Cookies
We use essential cookies to keep you signed in and to keep the site secure. We do not use advertising cookies.

## Changes to this policy
We may update this policy from time to time. The latest version will always be on this page with the date it was last updated.

## Contact us
Nsimbi Impact, Plot 12, Corporation Rise, Bukoto, Kampala, Uganda
Email: info@nsimbiimpact.com
TXT;
    return [
        [
            'title' => 'Contact Us', 'slug' => 'contact-us', 'menu' => 1,
            'meta' => 'Get in touch with Nsimbi Impact in Kampala, Uganda.',
            'hero_title' => 'Contact us', 'hero_subtitle' => "Questions about financing, partnerships or your account? We'd love to hear from you.",
            'sections' => [[
                'section_type' => 'contact_form', 'label' => 'GET IN TOUCH', 'heading' => "Let's talk about", 'heading_accent' => 'what comes next.',
                'body' => 'Send us a message and our team will get back to you. Existing clients can also reach their loan officer through the client portal.',
                'items' => "fa-location-dot | Plot 12, Corporation Rise, Bukoto, Kampala, Uganda | https://www.google.com/maps/search/?api=1&query=Corporation+Rise+Bukoto+Kampala
fa-envelope | info@nsimbiimpact.com | mailto:info@nsimbiimpact.com
fa-clock | Monday - Friday, 8:30am - 5:00pm",
            ]],
        ],
        // /join-us (Partner with Nsimbi Impact) is join.php, not a CMS page.
        [
            'title' => 'Privacy Policy', 'slug' => 'privacy-policy', 'menu' => 0,
            'meta' => 'How Nsimbi Impact collects, uses and protects personal information.',
            'hero_title' => 'Privacy policy', 'hero_subtitle' => 'How we collect, use and protect your personal information.',
            'sections' => [['section_type' => 'prose', 'body' => $privacy]],
        ],
    ];
}

/** Copy the original homepage layout into editable sections, once. */
function site_cms_seed_home_sections(mysqli $db): void
{
    if (site_settings($db)['home_sections_seeded'] === '1') return;
    $home = $db->query("SELECT id, body_content FROM site_pages WHERE slug='home' LIMIT 1")->fetch_assoc();
    if (!$home) return;

    $count = (int)$db->query('SELECT COUNT(*) AS c FROM site_page_sections WHERE page_id=' . (int)$home['id'])->fetch_assoc()['c'];
    if ($count === 0) {
        $order = 0;
        foreach (site_default_home_sections((string)$home['body_content']) as $section) {
            $section['sort_order'] = ($order += 10);
            $section['is_active'] = 1;
            site_section_save($db, (int)$home['id'], 0, $section);
        }
    }
    site_settings_save($db, ['home_sections_seeded' => '1']);
}

/* ------------------------------------------------------------------ */
/* Global settings                                                     */
/* ------------------------------------------------------------------ */

function site_font_catalog(): array
{
    // name => [CSS fallback, Google Fonts weight axis]
    return [
        'DM Sans' => ['sans-serif', '400;500;600;700'],
        'Inter' => ['sans-serif', '400;500;600;700;800'],
        'Lato' => ['sans-serif', '400;700;900'],
        'Manrope' => ['sans-serif', '400;500;600;700;800'],
        'Montserrat' => ['sans-serif', '400;500;600;700;800'],
        'Nunito' => ['sans-serif', '400;500;600;700;800'],
        'Open Sans' => ['sans-serif', '400;500;600;700;800'],
        'Outfit' => ['sans-serif', '400;500;600;700;800'],
        'Plus Jakarta Sans' => ['sans-serif', '400;500;600;700;800'],
        'Poppins' => ['sans-serif', '400;500;600;700;800'],
        'Raleway' => ['sans-serif', '400;500;600;700;800'],
        'Roboto' => ['sans-serif', '400;500;700;900'],
        'Source Sans 3' => ['sans-serif', '400;500;600;700;800'],
        'Work Sans' => ['sans-serif', '400;500;600;700;800'],
        'Cormorant Garamond' => ['serif', '400;500;600;700'],
        'Libre Baskerville' => ['serif', '400;700'],
        'Lora' => ['serif', '400;500;600;700'],
        'Merriweather' => ['serif', '400;700;900'],
        'Playfair Display' => ['serif', '400;500;600;700;800'],
    ];
}

function site_setting_defaults(): array
{
    return [
        'site_name' => 'Nsimbi Impact',
        'logo' => '/assets/img/logo.png',
        'footer_logo' => '',
        'favicon' => '/assets/img/favicon.png',
        'heading_font' => 'Playfair Display',
        'body_font' => 'DM Sans',
        'panel_font' => 'Plus Jakarta Sans',
        'text_size' => '14',
        'heading_scale' => '100',
        'panel_text_size' => '14',
        'sidebar_group_size' => '17',
        'sidebar_link_size' => '12',
        'header_size' => '12',
        'header_weight' => '400',
        'header_case' => 'none',
        'header_font' => 'body',
        'footer_size' => '11',
        'footer_weight' => '400',
        'footer_case' => 'none',
        'footer_font' => 'body',
        'header_brand' => 'both',
        'footer_brand' => 'both',
        'color_primary' => '#0f3399',
        'color_dark' => '#001284',
        'color_accent' => '#20d959',
        'color_accent_text' => '#25a073',
        'enquiry_email' => 'info@nsimbiimpact.com',
        'play_store_url' => 'https://play.google.com/store/apps/details?id=nsimbiimpact.com',
        'home_sections_seeded' => '0',
        'default_pages_seeded' => '0',
    ];
}

function site_settings(?mysqli $db = null, bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) return $cache;
    $settings = site_setting_defaults();
    $db ??= ($GLOBALS['conn'] ?? null);
    if ($db instanceof mysqli) {
        try {
            $result = $db->query('SELECT setting_key, setting_value FROM site_settings');
            while ($row = $result->fetch_assoc()) {
                if (array_key_exists($row['setting_key'], $settings) && trim((string)$row['setting_value']) !== '') {
                    $settings[$row['setting_key']] = (string)$row['setting_value'];
                }
            }
        } catch (Throwable $ignored) {
            // Table not created yet: defaults apply until an admin opens the CMS.
        }
    }
    $fonts = site_font_catalog();
    foreach (['heading_font', 'body_font', 'panel_font'] as $key) {
        if (!isset($fonts[$settings[$key]])) $settings[$key] = site_setting_defaults()[$key];
    }
    foreach (site_size_limits() as $key => [$min, $max]) {
        $value = (int)$settings[$key];
        $settings[$key] = (string)($value >= $min && $value <= $max ? $value : (int)site_setting_defaults()[$key]);
    }
    foreach (array_keys(site_color_keys()) as $key) {
        $settings[$key] = site_clean_color($settings[$key]) ?? site_setting_defaults()[$key];
    }
    foreach (site_choice_settings() as $key => $options) {
        if (!isset($options[$settings[$key]])) $settings[$key] = site_setting_defaults()[$key];
    }
    return $cache = $settings;
}

function site_settings_save(mysqli $db, array $values): void
{
    $stmt = $db->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($values as $key => $value) {
        $key = (string)$key; $value = (string)$value;
        $stmt->bind_param('ss', $key, $value);
        $stmt->execute();
    }
    $stmt->close();
    site_settings($db, true);
}

function site_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** CSS font-family value. Only catalog names reach here, so it is safe inside <style>. */
function site_font_stack(string $font): string
{
    if (!isset(site_font_catalog()[$font])) $font = 'DM Sans';
    $fallback = site_font_catalog()[$font][0] ?? 'sans-serif';
    return "'" . str_replace("'", '', $font) . "', " . ($fallback === 'serif' ? 'Georgia, serif' : 'Arial, sans-serif');
}

function site_google_fonts_url(array $fonts): string
{
    $catalog = site_font_catalog();
    $families = [];
    foreach (array_unique($fonts) as $font) {
        if (!isset($catalog[$font])) continue;
        $families[] = 'family=' . str_replace(' ', '+', $font) . ':wght@' . $catalog[$font][1];
    }
    return 'https://fonts.googleapis.com/css2?' . implode('&', $families) . '&display=swap';
}

/** Google Play package id from a Play Store link, or '' when the link is not a Play Store app page. */
function site_play_app_id(string $url): string
{
    $parts = parse_url(trim($url));
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== 'play.google.com'
        || ($parts['path'] ?? '') !== '/store/apps/details') {
        return '';
    }
    parse_str((string)($parts['query'] ?? ''), $query);
    $id = (string)($query['id'] ?? '');
    return preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z0-9_]+)+$/', $id) ? $id : '';
}

/** Clean Play Store link for the mobile app, or '' when none is set. */
function site_play_store_url(): string
{
    $id = site_play_app_id(site_settings()['play_store_url']);
    return $id !== '' ? 'https://play.google.com/store/apps/details?id=' . $id : '';
}

/** Favicon tags for any page on the platform. */
function site_favicon_tags(): string
{
    $icon = site_e(site_settings()['favicon']);
    return '<link rel="icon" href="' . $icon . '"><link rel="apple-touch-icon" href="' . $icon . '">';
}

/** Allowed ranges for size settings: key => [min, max]. */
function site_size_limits(): array
{
    return ['text_size' => [12, 20], 'heading_scale' => [70, 140], 'panel_text_size' => [12, 18], 'sidebar_group_size' => [10, 22], 'sidebar_link_size' => [11, 18], 'header_size' => [10, 20], 'footer_size' => [9, 18]];
}

/** Theme colour settings: key => [label, help]. */
function site_color_keys(): array
{
    return [
        'color_primary' => ['Primary', 'Top strip, headings, buttons and the dashboard sidebar.'],
        'color_dark' => ['Dark', 'Deep end of gradients and hero shading.'],
        'color_accent' => ['Accent', 'Main call-to-action buttons, icons and highlights.'],
        'color_accent_text' => ['Accent text', 'Highlighted second line of headings. Keep it readable on white.'],
    ];
}

/** Normalise "#abc" / "#aabbcc" to lowercase "#aabbcc", or null when invalid. */
function site_clean_color(string $value): ?string
{
    $value = strtolower(trim($value));
    if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m)) $value = "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
    return preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : null;
}

function site_rgb(string $hex): string
{
    return implode(',', array_map('hexdec', str_split(substr($hex, 1), 2)));
}

/** Blend a colour toward white (positive amount) or black (negative), amount 0..1. */
function site_shade(string $hex, float $amount): string
{
    $target = $amount >= 0 ? 255 : 0;
    $amount = abs($amount);
    $parts = array_map(static fn($c) => (int)round(hexdec($c) + ($target - hexdec($c)) * $amount), str_split(substr($hex, 1), 2));
    return '#' . implode('', array_map(static fn($c) => str_pad(dechex($c), 2, '0', STR_PAD_LEFT), $parts));
}

function site_colors_customised(array $s): bool
{
    $defaults = site_setting_defaults();
    foreach (array_keys(site_color_keys()) as $key) {
        if ($s[$key] !== $defaults[$key]) return true;
    }
    return false;
}

/** How the brand appears in the public header / footer. */
function site_brand_modes(): array
{
    return ['both' => 'Logo and name', 'logo' => 'Logo only', 'name' => 'Name only'];
}

/** Wordmark link for the public header or footer, following the header_brand / footer_brand setting. */
function site_brand_link(string $where): string
{
    $s = site_settings();
    $mode = $s[$where . '_brand'] ?? 'both';
    $name = site_e($s['site_name']);
    $src = $where === 'footer' && $s['footer_logo'] !== '' ? $s['footer_logo'] : $s['logo'];
    $logo = $mode !== 'name' ? '<img src="' . site_e($src) . '" alt="' . ($mode === 'logo' ? $name : '') . '">' : '';
    $text = $mode !== 'logo' ? '<span>' . site_wordmark_html() . '</span>' : '';
    return '<a class="wordmark wordmark--' . $mode . '" href="/" aria-label="' . $name . ' home">' . $logo . $text . '</a>';
}

/** Settings with a fixed list of options: key => [value => label]. */
function site_choice_settings(): array
{
    $weights = ['400' => 'Regular', '500' => 'Medium', '600' => 'Semibold', '700' => 'Bold'];
    $cases = ['none' => 'As typed', 'uppercase' => 'UPPERCASE', 'capitalize' => 'Capitalise Each Word'];
    $fonts = ['body' => 'Body font', 'heading' => 'Heading font'];
    return [
        'header_weight' => $weights, 'header_case' => $cases, 'header_font' => $fonts,
        'footer_weight' => $weights, 'footer_case' => $cases, 'footer_font' => $fonts,
        'header_brand' => site_brand_modes(), 'footer_brand' => site_brand_modes(),
    ];
}

/** CSS for the public header (top strip, menu, buttons) and footer. Empty when all defaults. */
function site_header_footer_css(array $s): string
{
    $d = site_setting_defaults();
    $css = '';
    $changed = static function (string $prefix) use ($s, $d): bool {
        foreach (['size', 'weight', 'case', 'font'] as $part) {
            if ($s[$prefix . '_' . $part] !== $d[$prefix . '_' . $part]) return true;
        }
        return false;
    };
    $family = static fn(string $font): string => $font === 'heading' ? 'var(--display)' : 'var(--sans)';
    $spacing = static fn(string $case): string => $case === 'uppercase' ? '.05em' : 'normal';

    if ($changed('header')) {
        $size = (int)$s['header_size'];
        $style = 'font-family:' . $family($s['header_font']) . ';text-transform:' . $s['header_case'] . ';letter-spacing:' . $spacing($s['header_case']);
        $css .= '.public-header nav{' . $style . ';font-weight:' . (int)$s['header_weight'] . '}'
            . '.header-cta,.top-strip{' . $style . '}'
            . '@media(min-width:951px){.public-header nav,.header-cta{font-size:' . $size . 'px}.top-strip{font-size:' . round($size * 10 / 12, 1) . 'px}}'
            . '@media(max-width:950px){.public-header nav{font-size:' . round($size * 10 / 12, 1) . 'px}}'
            . '@media(max-width:800px){.public-header nav{font-size:' . max(13, $size) . 'px}}';
    }
    if ($changed('footer')) {
        $size = (int)$s['footer_size'];
        $css .= '.public-footer .footer-top p,.footer-bottom{font-family:' . $family($s['footer_font']) . ';font-weight:' . (int)$s['footer_weight']
            . ';text-transform:' . $s['footer_case'] . ';letter-spacing:' . $spacing($s['footer_case']) . '}'
            . '.public-footer .footer-top p{font-size:' . $size . 'px}.footer-bottom{font-size:' . max(9, $size - 1) . 'px}';
    }
    return $css;
}

/** Theme colours for the loan application page (/apply). */
function site_apply_style_tags(): string
{
    $s = site_settings();
    $p = $s['color_primary'];
    return '<style>.client-registration-page{--reg-primary:' . $p . ';--reg-dark:' . $s['color_dark'] . ';--reg-accent:' . $s['color_accent']
        . ';--reg-accent-text:' . $s['color_accent_text'] . ';--reg-primary-rgb:' . site_rgb($p) . ';--reg-tint:' . site_shade($p, .88) . '}</style>';
}

/** Public website fonts, colours and sizes (overrides the stylesheet defaults). */
function site_public_style_tags(): string
{
    $s = site_settings();
    $css = ':root{--display:' . site_font_stack($s['heading_font']) . ';--sans:' . site_font_stack($s['body_font']) . '}'
        . 'body{font-family:var(--sans)}h1,h2,h3,.hero h1,.editorial-page h1{font-family:var(--display)}';

    if (site_colors_customised($s)) {
        [$p, $d, $a, $t] = [$s['color_primary'], $s['color_dark'], $s['color_accent'], $s['color_accent_text']];
        $prgb = site_rgb($p); $drgb = site_rgb($d); $argb = site_rgb($a);
        $css .= ":root{--color-2:{$p};--color-4:{$p};--color-9:{$p};--color-5:{$d};--color-3:{$a};--color-8:{$a};--color-7:{$t};"
            . '--color-6:' . site_shade($p, .35) . ';--muted:' . site_shade($p, .35) . ";--primary-rgb:{$prgb};--dark-rgb:{$drgb};--line:rgba({$prgb},.15)}"
            . ".hero.wp-hero:before{background:radial-gradient(ellipse at 80% 48%,rgba({$argb},.2),transparent 42%),linear-gradient(100deg,rgba({$prgb},.98),rgba({$prgb},.88) 55%,rgba({$drgb},.74))}"
            . ".hero.wp-hero.has-image:before{background:linear-gradient(90deg,rgba({$prgb},.97),rgba({$prgb},.85) 52%,rgba({$drgb},.54)),var(--hero-image) center/cover}"
            . ".public-header{box-shadow:0 3px 15px rgba({$prgb},.07)}.vision-band,.approach-grid article,.media-frame{background:" . site_shade($p, .95) . '}'
            . '.socials a{border-color:' . site_shade($d, .45) . '}.footer-bottom{border-color:' . site_shade($d, .3) . '}'
            . '.public-footer .footer-top p{color:rgba(255,255,255,.78)}.footer-bottom{color:rgba(255,255,255,.7)}';
    }

    $text = (int)$s['text_size'] / 14;
    if ((int)$s['text_size'] !== 14) {
        $copy = [
            '.story-copy p,.vision-grid p,.approach-heading>p,.media-caption,.cta-band p' => 14,
            '.hero-content>p,.hs-content p' => 16,
            '.editorial-lede' => 18,
            '.editorial-copy' => 15,
            '.approach-grid li,.impact li' => 12,
        ];
        foreach ($copy as $selector => $px) $css .= $selector . '{font-size:' . round($px * $text, 1) . 'px}';
    }

    $scale = (int)$s['heading_scale'] / 100;
    if ((int)$s['heading_scale'] !== 100) {
        $fluid = [
            '.hero.wp-hero h1' => [48, 5.5, 76],
            '.hs-content h1,.hs-content .hs-title' => [40, 5, 70],
            '.editorial-page h1' => [42, 6, 70],
            '.wordpress-overview h2' => [38, 4.2, 57],
            '.approach-heading h2,.impact-section h2' => [38, 4, 54],
            '.text-media-grid h2,.media-section h2' => [34, 3.6, 50],
            '.cta-band h2' => [32, 3.5, 46],
        ];
        foreach ($fluid as $selector => [$min, $vw, $max]) {
            $css .= $selector . '{font-size:clamp(' . round($min * $scale) . 'px,' . round($vw * $scale, 2) . 'vw,' . round($max * $scale) . 'px)}';
        }
        foreach (['.vision-grid h2' => 34, '.newsletter-section h2' => 37, '.approach-grid h3' => 25, '.impact-cards h3' => 20] as $selector => $px) {
            $css .= $selector . '{font-size:' . round($px * $scale) . 'px}';
        }
    }

    $css .= site_header_footer_css($s);

    return '<link rel="stylesheet" href="' . site_e(site_google_fonts_url([$s['heading_font'], $s['body_font']])) . '"><style>' . $css . '</style>';
}

/** Dashboard (admin, client, staff, sign-in) font, text size and colours. Icons keep their own font. */
function site_panel_style_tags(): string
{
    $s = site_settings();
    $defaults = site_setting_defaults();
    $html = '';
    $css = '';
    if ($s['panel_font'] !== $defaults['panel_font']) {
        $html .= '<link rel="stylesheet" href="' . site_e(site_google_fonts_url([$s['panel_font']])) . '">';
        $css .= 'body,body *:not(i):not([class*="fa"]):not([class^="ni"]):not([class*=" ni-"]):not(.material-icons){font-family:'
            . site_font_stack($s['panel_font']) . '!important}';
    }
    if ($s['sidebar_group_size'] !== $defaults['sidebar_group_size'] || $s['sidebar_link_size'] !== $defaults['sidebar_link_size']) {
        $css .= ':root{--sb-group-size:' . (int)$s['sidebar_group_size'] . 'px;--sb-link-size:' . (int)$s['sidebar_link_size'] . 'px}';
    }
    if ($s['panel_text_size'] !== $defaults['panel_text_size']) {
        $css .= 'html{font-size:' . (int)$s['panel_text_size'] . 'px}';
    }
    if (site_colors_customised($s)) {
        $p = $s['color_primary']; $prgb = site_rgb($p);
        $css .= ":root{--primary:{$p};--primary-dark:{$s['color_dark']};--primary-mid:" . site_shade($p, .15)
            . ";--primary-light:rgba({$prgb},.14);--primary-xlight:rgba({$prgb},.06);--secondary:{$s['color_accent']};--sidebar-bg:{$p}}";
    }
    return $css === '' ? $html : $html . '<style>' . $css . '</style>';
}

/** Wordmark HTML: last word of the site name is highlighted. */
function site_wordmark_html(): string
{
    $name = trim(site_settings()['site_name']);
    $parts = preg_split('/\s+/', $name) ?: [$name];
    if (count($parts) < 2) return site_e($name);
    $last = array_pop($parts);
    return site_e(implode(' ', $parts)) . ' <b>' . site_e($last) . '</b>';
}

/* ------------------------------------------------------------------ */
/* URLs and uploads                                                    */
/* ------------------------------------------------------------------ */

/** Link targets for buttons: anchors, site paths, https, mailto and tel. */
function site_clean_link(string $url): string
{
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('/^#[A-Za-z0-9_-]*$/', $url)) return $url;
    if (preg_match('#^/(?!/)[A-Za-z0-9._~/?=&%\#+-]*$#', $url)) return $url;
    if (preg_match('#^https?://[^\s"\'<>]+$#i', $url)) return $url;
    if (preg_match('/^(mailto|tel):[^\s"\'<>]+$/i', $url)) return $url;
    if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/?=&%\#-]*$#', $url)) return $url;
    return '#';
}

/** Media sources: https URLs or files on this site. */
function site_clean_media(string $url): string
{
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('#^https://[^\s"\'<>]+$#i', $url)) return $url;
    if (preg_match('#^/(?!/)[A-Za-z0-9._~/-]+$#', $url)) return $url;
    return '';
}

function site_upload_rules(string $kind): array
{
    return match ($kind) {
        'favicon' => [1 * 1024 * 1024, ['image/png' => 'png', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico']],
        'video' => [100 * 1024 * 1024, ['video/mp4' => 'mp4', 'video/webm' => 'webm']],
        default => [8 * 1024 * 1024, ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif']],
    };
}

/**
 * Store an uploaded file under /uploads/site.
 * Returns ['url' => string|null, 'error' => string|null]; url is null when nothing was uploaded.
 */
function site_store_upload(?array $file, string $kind): array
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return ['url' => null, 'error' => null];
    [$maxBytes, $types] = site_upload_rules($kind);
    $error = (int)$file['error'];
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        return ['url' => null, 'error' => 'The file is larger than the server allows (' . ini_get('upload_max_filesize') . '). Use a smaller file or paste a link instead.'];
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        return ['url' => null, 'error' => 'The upload did not complete. Please try again.'];
    }
    if ((int)$file['size'] > $maxBytes) {
        return ['url' => null, 'error' => 'The file is too large. Maximum size is ' . round($maxBytes / 1048576) . ' MB.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']) ?: '';
    if (!isset($types[$mime])) {
        return ['url' => null, 'error' => 'Unsupported file type. Allowed: ' . implode(', ', array_unique(array_values($types))) . '.'];
    }

    $dir = dirname(__DIR__) . '/' . SITE_UPLOAD_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['url' => null, 'error' => 'Could not create the upload folder.'];
    }
    $guard = $dir . '/.htaccess';
    if (!is_file($guard)) {
        file_put_contents($guard, "Options -Indexes -ExecCGI\n<FilesMatch \"\\.(?i:php[0-9]?|phtml|phar|pl|py|cgi|sh|html?|svg)$\">\n    Require all denied\n</FilesMatch>\n");
    }
    $name = date('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $types[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
        return ['url' => null, 'error' => 'Could not save the uploaded file.'];
    }
    return ['url' => '/' . SITE_UPLOAD_DIR . '/' . $name, 'error' => null];
}

/** Delete an uploaded file when nothing references it any more. */
function site_discard_media(mysqli $db, string $url): void
{
    $prefix = '/' . SITE_UPLOAD_DIR . '/';
    if (!str_starts_with($url, $prefix) || !preg_match('#^[A-Za-z0-9.-]+$#', substr($url, strlen($prefix)))) return;
    $checks = [
        'SELECT COUNT(*) AS c FROM site_settings WHERE setting_value = ?',
        'SELECT COUNT(*) AS c FROM site_page_sections WHERE media_url = ?',
        'SELECT COUNT(*) AS c FROM site_page_slides WHERE media_url = ?',
        'SELECT COUNT(*) AS c FROM site_pages WHERE hero_image = ?',
    ];
    foreach ($checks as $sql) {
        $stmt = $db->prepare($sql); $stmt->bind_param('s', $url); $stmt->execute();
        $inUse = (int)$stmt->get_result()->fetch_assoc()['c'] > 0; $stmt->close();
        if ($inUse) return;
    }
    $path = dirname(__DIR__) . $url;
    if (is_file($path)) @unlink($path);
}

/** YouTube / Vimeo link -> embeddable player URL, or null for direct files. */
function site_video_embed(string $url, bool $background): ?string
{
    if (preg_match('#^https://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m)) {
        $id = $m[1];
        $query = $background
            ? "autoplay=1&mute=1&loop=1&playlist={$id}&controls=0&rel=0&playsinline=1&modestbranding=1"
            : 'rel=0&modestbranding=1';
        return "https://www.youtube-nocookie.com/embed/{$id}?{$query}";
    }
    if (preg_match('#^https://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d+)#', $url, $m)) {
        return 'https://player.vimeo.com/video/' . $m[1] . ($background ? '?background=1' : '');
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Sections                                                            */
/* ------------------------------------------------------------------ */

/**
 * Section types. "fields" drives which inputs the admin modal shows.
 */
function site_section_types(): array
{
    return [
        'text' => ['name' => 'Text block', 'icon' => 'align-left', 'help' => 'Heading on the left, text on the right. Add an image or video to show it beside the text.', 'fields' => ['label', 'heading', 'heading_accent', 'body', 'media', 'button']],
        'statement' => ['name' => 'Highlight statement', 'icon' => 'quote-left', 'help' => 'Short statement on a soft background. Two in a row sit side by side (e.g. Vision and Mission).', 'fields' => ['label', 'heading', 'heading_accent', 'body']],
        'features' => ['name' => 'Checklist cards', 'icon' => 'list-check', 'help' => 'Cards with ticked points.', 'fields' => ['label', 'heading', 'heading_accent', 'body', 'items', 'media']],
        'cards' => ['name' => 'Numbered icon cards', 'icon' => 'table-cells-large', 'help' => 'A row of numbered cards, each with an icon and a short line.', 'fields' => ['label', 'heading', 'heading_accent', 'items']],
        'media' => ['name' => 'Image / video', 'icon' => 'photo-film', 'help' => 'A wide image or video with an optional heading and caption.', 'fields' => ['label', 'heading', 'heading_accent', 'body', 'media']],
        'cta' => ['name' => 'Call to action', 'icon' => 'bullhorn', 'help' => 'A bold band with a heading, a sentence and a button.', 'fields' => ['heading', 'heading_accent', 'body', 'button']],
        'newsletter' => ['name' => 'Newsletter signup', 'icon' => 'envelope-open-text', 'help' => 'Email signup form. The text field becomes the form label.', 'fields' => ['label', 'heading', 'heading_accent', 'body']],
        'prose' => ['name' => 'Long text / article', 'icon' => 'file-lines', 'help' => 'Single-column text for policies and articles. Use "## " for a sub-heading and "- " for bullet points.', 'fields' => ['label', 'heading', 'heading_accent', 'body']],
        'contact_form' => ['name' => 'Contact form', 'icon' => 'address-card', 'help' => 'Contact details beside a message form. Messages arrive in Website > Enquiries.', 'fields' => ['label', 'heading', 'heading_accent', 'body', 'items']],
        'donor_form' => ['name' => 'Donor / ESO form', 'icon' => 'hand-holding-heart', 'help' => 'Ways to get involved beside a donor, ESO and partner sign-up form. Sign-ups arrive in Website > Enquiries.', 'fields' => ['label', 'heading', 'heading_accent', 'body', 'items']],
    ];
}

function site_default_home_sections(string $overviewBody = ''): array
{
    $overviewBody = $overviewBody !== '' ? $overviewBody : "Nsimbi Impact is a data-driven, female-led investment platform transforming financial access for women-led businesses across Sub-Saharan Africa, starting in Uganda.\n\nWe combine flexible capital with trusted community partnerships and practical business support-because talent is everywhere, but access to finance is not.";
    $base = ['label' => '', 'heading' => '', 'heading_accent' => '', 'body' => '', 'items' => '', 'media_type' => 'none', 'media_url' => '', 'button_label' => '', 'button_url' => '', 'anchor' => '', 'menu_label' => '', 'is_active' => 1];
    return array_map(static fn(array $s): array => $s + $base, [
        ['section_type' => 'text', 'anchor' => 'story', 'menu_label' => 'Overview', 'label' => 'AN OVERVIEW', 'heading' => 'Investing in the', 'heading_accent' => 'power of women.', 'body' => $overviewBody, 'button_label' => 'Already a client? Sign in', 'button_url' => '/login'],
        ['section_type' => 'statement', 'anchor' => 'vision', 'menu_label' => 'Our Vision', 'label' => 'OUR VISION', 'heading' => 'Empowered women.', 'heading_accent' => 'Stronger communities.', 'body' => 'Our vision is to cultivate a robust community of empowered, financially independent women who make a positive difference in their communities and the world.'],
        ['section_type' => 'statement', 'anchor' => 'mission', 'menu_label' => 'Our Mission', 'label' => 'OUR MISSION', 'heading' => 'Data-informed investment.', 'heading_accent' => 'Lasting change.', 'body' => 'We catalyze change by using data insights to drive smart investments and fuel the success of the next generation of women business leaders in Africa.'],
        ['section_type' => 'features', 'anchor' => 'approach', 'menu_label' => 'Approach & Insight', 'label' => 'APPROACH & INSIGHT', 'heading' => 'Why this moment.', 'heading_accent' => 'Why this model.', 'body' => 'We bring community trust, technology and financial access together to help women-led businesses move forward.', 'items' => "## Why Now?\nGrowing digital penetration\nShifting financial regulations\nRising demand for financial inclusion\n## What is New?\nVoice-powered multilingual interfaces\nAI-driven credit scoring\nCapital designed around women's realities\n> Access creates possibility. | Community, Capital and Confidence"],
        ['section_type' => 'cards', 'anchor' => 'impact', 'menu_label' => 'Impact', 'label' => 'OUR IMPACT VISION', 'heading' => 'A ripple effect that', 'heading_accent' => 'reaches everyone.', 'items' => "fa-chart-line | Economic empowerment and independence\nfa-house-chimney | Enhanced quality of life and family wellbeing\nfa-people-group | Social empowerment and community development"],
        ['section_type' => 'newsletter', 'label' => 'STAY CONNECTED', 'heading' => 'Stories, insights and', 'heading_accent' => 'new possibilities.', 'body' => 'Subscribe to our newsletter'],
    ]);
}

function site_section_save(mysqli $db, int $pageId, int $id, array $s): int
{
    $type = array_key_exists($s['section_type'] ?? '', site_section_types()) ? $s['section_type'] : 'text';
    $mediaType = in_array($s['media_type'] ?? 'none', ['image', 'video'], true) ? $s['media_type'] : 'none';
    $mediaUrl = site_clean_media((string)($s['media_url'] ?? ''));
    if ($mediaUrl === '') $mediaType = 'none';
    $anchor = trim((string)preg_replace('/[^a-z0-9-]+/', '-', strtolower((string)($s['anchor'] ?? ''))), '-');
    $vals = [
        $type,
        mb_substr(trim((string)($s['label'] ?? '')), 0, 120),
        mb_substr(trim((string)($s['heading'] ?? '')), 0, 220),
        mb_substr(trim((string)($s['heading_accent'] ?? '')), 0, 220),
        trim((string)($s['body'] ?? '')),
        trim((string)($s['items'] ?? '')),
        $mediaType,
        $mediaUrl,
        mb_substr(trim((string)($s['button_label'] ?? '')), 0, 80),
        site_clean_link((string)($s['button_url'] ?? '')),
        mb_substr($anchor, 0, 60),
        mb_substr(trim((string)($s['menu_label'] ?? '')), 0, 60),
        !empty($s['is_active']) ? 1 : 0,
    ];
    if ($id > 0) {
        $stmt = $db->prepare('UPDATE site_page_sections SET section_type=?, label=?, heading=?, heading_accent=?, body=?, items=?, media_type=?, media_url=?, button_label=?, button_url=?, anchor=?, menu_label=?, is_active=? WHERE id=? AND page_id=?');
        $params = [...$vals, $id, $pageId];
        $stmt->bind_param('ssssssssssssiii', ...$params);
    } else {
        $sort = (int)($s['sort_order'] ?? 0);
        if ($sort === 0) {
            $q = $db->prepare('SELECT COALESCE(MAX(sort_order),0)+10 AS n FROM site_page_sections WHERE page_id=?');
            $q->bind_param('i', $pageId); $q->execute(); $sort = (int)$q->get_result()->fetch_assoc()['n']; $q->close();
        }
        $stmt = $db->prepare('INSERT INTO site_page_sections (section_type,label,heading,heading_accent,body,items,media_type,media_url,button_label,button_url,anchor,menu_label,is_active,page_id,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $params = [...$vals, $pageId, $sort];
        $stmt->bind_param('ssssssssssssiii', ...$params);
    }
    $stmt->execute();
    $newId = $id > 0 ? $id : (int)$stmt->insert_id;
    $stmt->close();
    return $newId;
}

/** Swap an item with its neighbour. $table is one of the two CMS tables. */
function site_move_item(mysqli $db, string $table, int $pageId, int $id, string $direction): void
{
    if (!in_array($table, ['site_page_sections', 'site_page_slides'], true)) return;
    $stmt = $db->prepare("SELECT id FROM {$table} WHERE page_id=? ORDER BY sort_order, id");
    $stmt->bind_param('i', $pageId); $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id')); $stmt->close();
    $pos = array_search($id, $ids, true);
    if ($pos === false) return;
    $swap = $direction === 'up' ? $pos - 1 : $pos + 1;
    if (!isset($ids[$swap])) return;
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $update = $db->prepare("UPDATE {$table} SET sort_order=? WHERE id=?");
    foreach ($ids as $i => $itemId) {
        $order = ($i + 1) * 10;
        $update->bind_param('ii', $order, $itemId); $update->execute();
    }
    $update->close();
}

function site_page_sections(mysqli $db, int $pageId, bool $activeOnly = true): array
{
    $stmt = $db->prepare('SELECT * FROM site_page_sections WHERE page_id=?' . ($activeOnly ? ' AND is_active=1' : '') . ' ORDER BY sort_order, id');
    $stmt->bind_param('i', $pageId); $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    return $rows;
}

function site_page_slides(mysqli $db, int $pageId, bool $activeOnly = true): array
{
    $stmt = $db->prepare('SELECT * FROM site_page_slides WHERE page_id=?' . ($activeOnly ? ' AND is_active=1' : '') . ' ORDER BY sort_order, id');
    $stmt->bind_param('i', $pageId); $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    return $rows;
}

/** Header menu entries from sections that have both an anchor and a menu label. */
function site_section_menu(array $sections): array
{
    $menu = [];
    foreach ($sections as $s) {
        if ($s['anchor'] !== '' && $s['menu_label'] !== '') $menu[] = ['href' => '#' . $s['anchor'], 'label' => $s['menu_label']];
    }
    return $menu;
}

/* ------------------------------------------------------------------ */
/* Public rendering                                                    */
/* ------------------------------------------------------------------ */

function site_heading_html(array $s): string
{
    $html = site_e($s['heading']);
    if ($s['heading_accent'] !== '') $html .= ($html !== '' ? '<br>' : '') . '<em>' . site_e($s['heading_accent']) . '</em>';
    return $html;
}

function site_media_html(string $type, string $url, string $alt = '', bool $background = false): string
{
    $url = site_clean_media($url);
    if ($url === '') return '';
    if ($type === 'video') {
        $embed = site_video_embed($url, $background);
        if ($embed !== null) {
            return '<iframe src="' . site_e($embed) . '" title="' . site_e($alt ?: 'Video') . '" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen loading="lazy"' . ($background ? ' tabindex="-1" aria-hidden="true"' : '') . '></iframe>';
        }
        return $background
            ? '<video src="' . site_e($url) . '" autoplay muted loop playsinline preload="metadata" aria-hidden="true"></video>'
            : '<video src="' . site_e($url) . '" controls playsinline preload="metadata"></video>';
    }
    return '<img src="' . site_e($url) . '" alt="' . site_e($alt) . '" loading="lazy">';
}

/**
 * Hero slider. $fallback holds the page hero title/subtitle/CTA used when a
 * slide leaves its own text empty.
 */
function site_render_slider(array $slides, array $fallback): string
{
    if (!$slides) return '';
    $out = '<section class="hero-slider" data-slider aria-roledescription="carousel" aria-label="Featured">';
    foreach (array_values($slides) as $i => $slide) {
        $title = $slide['title'] !== '' ? $slide['title'] : ($i === 0 ? $fallback['title'] : '');
        $caption = $slide['caption'] !== '' ? $slide['caption'] : ($i === 0 ? $fallback['subtitle'] : '');
        $btnLabel = $slide['button_label'] !== '' ? $slide['button_label'] : $fallback['cta_label'];
        $btnUrl = $slide['button_label'] !== '' ? $slide['button_url'] : $fallback['cta_url'];
        $out .= '<div class="hs-slide' . ($i === 0 ? ' is-active' : '') . '" role="group" aria-roledescription="slide" aria-label="' . ($i + 1) . ' of ' . count($slides) . '"' . ($i === 0 ? '' : ' aria-hidden="true"') . '>'
            . '<div class="hs-media">' . site_media_html($slide['media_type'], $slide['media_url'], $title, true) . '</div>'
            . '<div class="hs-content">'
            . ($title !== '' ? ($i === 0 ? '<h1>' : '<h2 class="hs-title">') . site_e($title) . ($i === 0 ? '</h1>' : '</h2>') : '')
            . ($caption !== '' ? '<p>' . site_e($caption) . '</p>' : '')
            . '<div class="hero-actions">'
            . ($btnLabel !== '' ? '<a class="button button-lime" href="' . site_e(site_clean_link($btnUrl) ?: '#') . '">' . site_e($btnLabel) . ' <i class="fa-solid fa-arrow-right"></i></a>' : '')
            . ($fallback['secondary'] ?? '')
            . '</div></div></div>';
    }
    if (count($slides) > 1) {
        $out .= '<button type="button" class="hs-nav hs-prev" aria-label="Previous slide"><i class="fa-solid fa-chevron-left"></i></button>'
            . '<button type="button" class="hs-nav hs-next" aria-label="Next slide"><i class="fa-solid fa-chevron-right"></i></button><div class="hs-dots">';
        foreach (array_keys($slides) as $i) {
            $out .= '<button type="button" aria-label="Go to slide ' . ($i + 1) . '"' . ($i === 0 ? ' aria-current="true"' : '') . '></button>';
        }
        $out .= '</div>';
    }
    return $out . '</section>';
}

function site_render_sections(array $sections): string
{
    $out = '';
    $number = 0;
    $count = count($sections);
    for ($i = 0; $i < $count; $i++) {
        $s = $sections[$i];
        if ($s['section_type'] === 'statement') {
            // Group consecutive statements into one band.
            $group = [$s];
            while ($i + 1 < $count && $sections[$i + 1]['section_type'] === 'statement') $group[] = $sections[++$i];
            $out .= '<section class="vision-band"' . ($group[0]['anchor'] !== '' ? ' id="' . site_e($group[0]['anchor']) . '"' : '') . '><div class="section-wrap vision-grid' . (count($group) === 1 ? ' single' : '') . '">';
            foreach ($group as $j => $g) {
                $label = $g['label'] !== '' ? site_section_label($g['label'], ++$number) : '';
                $id = $j > 0 && $g['anchor'] !== '' ? ' id="' . site_e($g['anchor']) . '"' : '';
                $out .= '<article' . $id . '>' . $label . '<h2>' . site_heading_html($g) . '</h2>' . site_paragraphs($g['body']) . '</article>';
            }
            $out .= '</div></section>';
            continue;
        }
        $numbered = !in_array($s['section_type'], ['newsletter', 'cta', 'prose', 'contact_form', 'donor_form'], true) && $s['label'] !== '';
        $label = $s['label'] !== '' ? ($numbered ? site_section_label($s['label'], ++$number) : '<div class="section-label">' . site_e($s['label']) . '</div>') : '';
        $out .= site_render_section($s, $label);
    }
    return $out;
}

function site_section_label(string $label, int $number): string
{
    return '<div class="section-label"><span>' . sprintf('%02d', $number) . '</span> ' . site_e($label) . '</div>';
}

function site_paragraphs(?string $text, string $class = ''): string
{
    $text = trim((string)$text);
    if ($text === '') return '';
    $html = '';
    foreach (preg_split("/\R{2,}/", $text) as $para) {
        $html .= '<p' . ($class ? ' class="' . $class . '"' : '') . '>' . nl2br(site_e(trim($para))) . '</p>';
    }
    return $html;
}

function site_render_section(array $s, string $label): string
{
    $id = $s['anchor'] !== '' ? ' id="' . site_e($s['anchor']) . '"' : '';
    $heading = site_heading_html($s);
    $media = $s['media_type'] !== 'none' ? site_media_html($s['media_type'], $s['media_url'], $s['heading']) : '';
    $button = $s['button_label'] !== '' ? '<a class="under-link" href="' . site_e($s['button_url'] ?: '#') . '">' . site_e($s['button_label']) . ' <i class="fa-solid fa-arrow-right"></i></a>' : '';

    switch ($s['section_type']) {
        case 'features':
            [$cards, $highlight] = site_parse_feature_items((string)$s['items']);
            $html = '<section class="approach-section"' . $id . '><div class="section-wrap">' . $label
                . '<div class="approach-heading"><h2>' . $heading . '</h2>' . ($s['body'] !== '' ? '<p>' . nl2br(site_e($s['body'])) . '</p>' : '') . '</div><div class="approach-grid">';
            foreach ($cards as $n => $card) {
                $html .= '<article><span class="approach-number">' . sprintf('%02d', $n + 1) . '</span><h3>' . site_e($card['title']) . '</h3><ul>';
                foreach ($card['points'] as $point) $html .= '<li><i class="fa-solid fa-check" aria-hidden="true"></i> ' . site_e($point) . '</li>';
                $html .= '</ul></article>';
            }
            if ($media !== '') {
                $html .= '<article class="approach-image has-media">' . $media . ($highlight ? '<div><strong>' . site_e($highlight[0]) . '</strong><span>' . site_e($highlight[1]) . '</span></div>' : '') . '</article>';
            } elseif ($highlight) {
                $html .= '<article class="approach-image"><i class="fa-solid fa-seedling"></i><strong>' . site_e($highlight[0]) . '</strong><span>' . site_e($highlight[1]) . '</span></article>';
            }
            return $html . '</div></div></section>';

        case 'cards':
            $html = '<section class="impact-section"' . $id . '><div class="section-wrap">' . $label . '<h2>' . $heading . '</h2><div class="impact-cards">';
            $n = 0;
            foreach (preg_split('/\R/', (string)$s['items']) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                [$icon, $text] = str_contains($line, '|') ? array_map('trim', explode('|', $line, 2)) : ['fa-star', $line];
                $icon = preg_match('/^fa-[a-z0-9-]+$/', $icon) ? $icon : 'fa-star';
                $html .= '<article><span>' . sprintf('%02d', ++$n) . '</span><i class="fa-solid ' . $icon . '"></i><h3>' . site_e($text) . '</h3></article>';
            }
            return $html . '</div></div></section>';

        case 'media':
            return '<section class="media-section section-wrap"' . $id . '>' . $label . ($heading !== '' ? '<h2>' . $heading . '</h2>' : '')
                . '<figure class="media-frame' . ($s['media_type'] === 'video' ? ' is-video' : '') . '">' . $media . '</figure>'
                . ($s['body'] !== '' ? site_paragraphs($s['body'], 'media-caption') : '') . '</section>';

        case 'cta':
            return '<section class="cta-band"' . $id . '><div class="section-wrap"><div><h2>' . $heading . '</h2>' . site_paragraphs($s['body']) . '</div>'
                . ($s['button_label'] !== '' ? '<a class="button button-lime" href="' . site_e($s['button_url'] ?: '#') . '">' . site_e($s['button_label']) . ' <i class="fa-solid fa-arrow-right"></i></a>' : '')
                . '</div></section>';

        case 'prose':
            return '<section class="prose-section section-wrap"' . $id . '>' . $label . ($heading !== '' ? '<h2>' . $heading . '</h2>' : '')
                . '<div class="prose">' . site_prose_html((string)$s['body']) . '</div></section>';

        case 'contact_form':
        case 'donor_form':
            $isDonor = $s['section_type'] === 'donor_form';
            $list = '';
            foreach (preg_split('/\R/', (string)$s['items']) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                $parts = array_map('trim', explode('|', $line));
                $icon = preg_match('/^fa-[a-z0-9-]+$/', $parts[0]) ? array_shift($parts) : 'fa-circle-check';
                if ($isDonor) {
                    $list .= '<li><i class="fa-solid ' . $icon . '" aria-hidden="true"></i><div><strong>' . site_e($parts[0] ?? '') . '</strong>'
                        . (isset($parts[1]) ? '<span>' . site_e($parts[1]) . '</span>' : '') . '</div></li>';
                } else {
                    $text = site_e($parts[0] ?? '');
                    $link = isset($parts[1]) ? site_clean_link($parts[1]) : '';
                    $list .= '<li><i class="fa-solid ' . $icon . '" aria-hidden="true"></i><div>'
                        . ($link !== '' && $link !== '#' ? '<a href="' . site_e($link) . '"' . (str_starts_with($link, 'http') ? ' target="_blank" rel="noopener"' : '') . '>' . $text . '</a>' : $text) . '</div></li>';
                }
            }
            return '<section class="enquiry-section section-wrap"' . $id . '><div class="enquiry-grid"><div class="enquiry-intro">' . $label
                . ($heading !== '' ? '<h2>' . $heading . '</h2>' : '') . site_paragraphs($s['body'])
                . ($list !== '' ? '<ul class="' . ($isDonor ? 'support-list' : 'contact-list') . '">' . $list . '</ul>' : '') . '</div>'
                . ($isDonor ? site_donor_form_html() : site_contact_form_html()) . '</div></section>';

        case 'newsletter':
            return '<section class="newsletter-section"' . $id . '><div>' . ($s['label'] !== '' ? '<span class="section-label">' . site_e($s['label']) . '</span>' : '') . '<h2>' . $heading . '</h2></div>'
                . '<form class="site-newsletter"><label>' . site_e($s['body'] !== '' ? $s['body'] : 'Subscribe to our newsletter')
                . '</label><div><input type="email" name="email" placeholder="Your email address" required aria-label="Email address"><button type="submit">Subscribe <i class="fa-solid fa-arrow-right"></i></button></div><p aria-live="polite"></p></form></section>';

        default: // text
            $copy = site_paragraphs($s['body']) . $button;
            if ($media !== '') {
                return '<section class="story section-wrap wordpress-overview text-media"' . $id . '>' . $label
                    . '<div class="text-media-grid"><div class="story-copy">' . ($heading !== '' ? '<h2>' . $heading . '</h2>' : '') . $copy . '</div><figure class="media-frame' . ($s['media_type'] === 'video' ? ' is-video' : '') . '">' . $media . '</figure></div></section>';
            }
            return '<section class="story section-wrap wordpress-overview"' . $id . '>' . $label
                . '<div class="story-grid"><h2>' . $heading . '</h2><div class="story-copy">' . $copy . '</div></div></section>';
    }
}

/**
 * Checklist syntax: "## Title" starts a card, plain lines are its points,
 * "> Big line | small line" is the highlight card.
 */
function site_parse_feature_items(string $items): array
{
    $cards = []; $highlight = null;
    foreach (preg_split('/\R/', $items) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (str_starts_with($line, '##')) { $cards[] = ['title' => trim(substr($line, 2)), 'points' => []]; continue; }
        if (str_starts_with($line, '>')) { $parts = array_map('trim', explode('|', substr($line, 1), 2)); $highlight = [$parts[0], $parts[1] ?? '']; continue; }
        if (!$cards) $cards[] = ['title' => '', 'points' => []];
        $cards[count($cards) - 1]['points'][] = ltrim($line, "-* \t");
    }
    return [$cards, $highlight];
}

/* ------------------------------------------------------------------ */
/* Public forms                                                        */
/* ------------------------------------------------------------------ */

/** Simple formatting for long text: "## " sub-headings, "- " bullets, blank lines between paragraphs. */
function site_prose_html(string $text): string
{
    $html = ''; $para = []; $list = [];
    $flushPara = static function () use (&$para, &$html): void {
        if ($para) $html .= '<p>' . implode('<br>', array_map('site_e', $para)) . '</p>';
        $para = [];
    };
    $flushList = static function () use (&$list, &$html): void {
        if ($list) $html .= '<ul>' . implode('', array_map(static fn($i) => '<li>' . site_e($i) . '</li>', $list)) . '</ul>';
        $list = [];
    };
    foreach (preg_split('/\R/', $text) as $line) {
        $trim = trim($line);
        if ($trim === '') { $flushPara(); $flushList(); continue; }
        if (str_starts_with($trim, '## ')) { $flushPara(); $flushList(); $html .= '<h3>' . site_e(substr($trim, 3)) . '</h3>'; continue; }
        if (preg_match('/^[-*\x{2022}]\s+(.*)$/u', $trim, $m)) { $flushPara(); $list[] = $m[1]; continue; }
        $flushList(); $para[] = $trim;
    }
    $flushPara(); $flushList();
    return $html;
}

/** Choices offered on the donor / ESO form. */
function site_partner_types(): array
{
    return [
        'donor_individual' => 'Individual donor',
        'donor_organisation' => 'Foundation or institutional donor',
        'eso' => 'Enterprise Support Organisation (ESO)',
        'corporate' => 'Corporate or programme partner',
        'other' => 'Other',
    ];
}

function site_partner_interests(): array
{
    return [
        'funding' => 'Funding or loan capital',
        'mentorship' => 'Mentorship & coaching',
        'training' => 'Training & capacity building',
        'market_access' => 'Market access & partnerships',
        'volunteering' => 'Volunteering',
        'other' => 'Something else',
    ];
}

/**
 * The three ways to partner, shown on /join-us. Each button leads straight to
 * its form: ESOs to /eso-apply, the others to /join-us/<slug>.
 */
function site_partner_paths(): array
{
    return [
        'eso' => [
            'title' => 'Enterprise Support Organizations (ESOs)', 'icon' => 'fa-people-group',
            'description' => 'Recommend women entrepreneurs in your network who need working capital and connect them with Nsimbi.',
            'button' => 'Apply as an ESO partner', 'url' => '/eso-apply',
        ],
        'donor_funder' => [
            'title' => 'Donors and Funders', 'icon' => 'fa-hand-holding-dollar', 'slug' => 'donor',
            'description' => 'Provide grants or loan capital to help Nsimbi reach more women-owned businesses.',
            'button' => 'Discuss funding', 'url' => '/join-us/donor',
        ],
        'corporate_program' => [
            'title' => 'Corporate and Program Partners', 'icon' => 'fa-handshake', 'slug' => 'corporate',
            'description' => 'Connect women-owned businesses with buyers, business services, training, or mentorship.',
            'button' => 'Explore a partnership', 'url' => '/join-us/corporate',
        ],
    ];
}

/**
 * Questions on the donor and corporate partner forms (besides name, email,
 * phone, organisation and country, which have their own columns). Answers are
 * stored in site_enquiries.details and listed in the notification email.
 */
function site_partner_form_fields(string $type): array
{
    if ($type === 'donor_funder') {
        return [
            ['key' => 'funding_type', 'label' => 'What type of funding would you like to discuss?', 'type' => 'checkboxes', 'required' => true, 'options' => [
                'Grant', 'Loan capital (lending to Nsimbi)', 'Guarantee or first-loss capital', 'In-kind or technical support', 'Not sure yet, happy to discuss',
            ]],
            ['key' => 'support', 'label' => 'What would you like to support?', 'type' => 'checkboxes', 'required' => true, 'options' => [
                'Working capital loans for women-owned businesses', 'Women in a particular district, region or sector',
                'Business training and mentorship alongside financing', "Nsimbi's operations and growth", 'Something else',
            ]],
            ['key' => 'support_details', 'label' => 'Tell us more about what you would like to support', 'type' => 'textarea', 'required' => false,
                'placeholder' => 'e.g. women traders in northern Uganda, agribusinesses, young women entrepreneurs'],
            ['key' => 'amount', 'label' => 'Do you have an amount in mind? (optional)', 'type' => 'text', 'required' => false, 'max' => 120,
                'placeholder' => 'e.g. USD 25,000 or UGX 50 million'],
            ['key' => 'timeline', 'label' => 'Do you have a timeline in mind? (optional)', 'type' => 'select', 'required' => false, 'options' => [
                'Within the next 3 months', 'In 3 to 6 months', 'In 6 to 12 months', 'More than a year from now', 'Not sure yet',
            ]],
        ];
    }
    if ($type === 'corporate_program') {
        return [
            ['key' => 'role', 'label' => 'Your role', 'type' => 'text', 'required' => false, 'max' => 120, 'placeholder' => 'e.g. Procurement Manager'],
            ['key' => 'offer_type', 'label' => 'What opportunity or service can you offer?', 'type' => 'checkboxes', 'required' => true, 'options' => [
                'Buying from women-owned businesses (market access or supply contracts)', 'Business services (e.g. accounting, legal, logistics, digital tools)',
                'Training', 'Mentorship', 'Something else',
            ]],
            ['key' => 'offer_details', 'label' => 'Describe the opportunity or service', 'type' => 'textarea', 'required' => true,
                'placeholder' => 'What you offer, and any cost or conditions'],
            ['key' => 'beneficiaries', 'label' => 'Which businesses could benefit?', 'type' => 'textarea', 'required' => true,
                'placeholder' => 'Sector, size or stage, and any requirements they need to meet'],
            ['key' => 'where', 'label' => 'Where will it be available?', 'type' => 'text', 'required' => true, 'max' => 200,
                'placeholder' => 'e.g. Kampala and Wakiso, nationwide, or online'],
            ['key' => 'when', 'label' => 'When will it be available?', 'type' => 'select', 'required' => true, 'options' => [
                'Available now', 'Within the next 3 months', 'Later this year', 'Ongoing or year-round', 'Not decided yet',
            ]],
            ['key' => 'when_details', 'label' => 'Dates or schedule (optional)', 'type' => 'text', 'required' => false, 'max' => 200,
                'placeholder' => 'e.g. Intake in March 2027, weekly sessions'],
        ];
    }
    return [];
}

/** The donor or corporate partner form on /join-us/<slug>. */
function site_partner_form_html(string $type): string
{
    $isDonor = $type === 'donor_funder';
    $field = static function (array $f): string {
        $req = $f['required'] ? ' required' : '';
        $star = $f['required'] ? ' *' : '';
        $name = 'detail_' . $f['key'];
        $ph = isset($f['placeholder']) ? ' placeholder="' . site_e($f['placeholder']) . '"' : '';
        switch ($f['type']) {
            case 'checkboxes':
                $boxes = '';
                foreach ($f['options'] as $option) {
                    $boxes .= '<label class="check"><input type="checkbox" name="' . $name . '[]" value="' . site_e($option) . '"> ' . site_e($option) . '</label>';
                }
                return '<fieldset><legend>' . site_e($f['label']) . $star . ' <span style="font-weight:400">(choose all that apply)</span></legend><div class="ef-checks">' . $boxes . '</div></fieldset>';
            case 'select':
                $opts = '<option value="">Choose one...</option>';
                foreach ($f['options'] as $option) $opts .= '<option>' . site_e($option) . '</option>';
                return '<label>' . site_e($f['label']) . $star . '<select name="' . $name . '"' . $req . '>' . $opts . '</select></label>';
            case 'textarea':
                return '<label>' . site_e($f['label']) . $star . '<textarea name="' . $name . '" rows="4" maxlength="3000"' . $ph . $req . '></textarea></label>';
            default:
                return '<label>' . site_e($f['label']) . $star . '<input name="' . $name . '" maxlength="' . (int)($f['max'] ?? 200) . '"' . $ph . $req . '></label>';
        }
    };
    $questions = '';
    foreach (site_partner_form_fields($type) as $f) $questions .= $field($f);

    return '<form class="enquiry-form" data-enquiry-form novalidate>' . site_form_guard_fields('donor')
        . '<input type="hidden" name="partner_type" value="' . site_e($type) . '">'
        . '<div class="ef-grid"><label>Full name *<input name="name" required maxlength="150" autocomplete="name" placeholder="e.g. Sarah Akello"></label>'
        . '<label>' . ($isDonor ? 'Organization (optional)' : 'Company or organization *') . '<input name="organisation" maxlength="200" autocomplete="organization"'
        . ($isDonor ? ' placeholder="Leave blank if you are enquiring as an individual"' : ' required') . '></label></div>'
        . '<div class="ef-grid"><label>Email *<input type="email" name="email" required maxlength="190" autocomplete="email" placeholder="e.g. name@example.org"></label>'
        . '<label>Phone<input type="tel" name="phone" maxlength="40" autocomplete="tel" placeholder="e.g. +256 772 000111"></label></div>'
        . '<label>Country<input name="country" maxlength="100" autocomplete="country-name" placeholder="e.g. Uganda"></label>'
        . $questions
        . '<label>Anything else we should know?<textarea name="message" rows="3" maxlength="5000"></textarea></label>'
        . site_form_consent_html()
        . '<button type="submit" class="button button-lime">Send <i class="fa-solid fa-arrow-right"></i></button><p class="ef-status" role="status" aria-live="polite"></p></form>';
}

/**
 * Read and check the partner-specific answers from a submission.
 * @return array{0: array<string, string>, 1: string[]} [label => answer, missing labels]
 */
function site_partner_form_read(string $type, array $post): array
{
    $answers = []; $missing = [];
    foreach (site_partner_form_fields($type) as $f) {
        $raw = $post['detail_' . $f['key']] ?? '';
        if ($f['type'] === 'checkboxes') {
            $value = implode('; ', array_values(array_intersect($f['options'], (array)$raw)));
        } elseif ($f['type'] === 'select') {
            $value = in_array((string)$raw, $f['options'], true) ? (string)$raw : '';
        } else {
            $value = mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$raw) ?? ''), 0, $f['type'] === 'textarea' ? 3000 : (int)($f['max'] ?? 200));
        }
        $label = rtrim(preg_replace('/\s*\(optional\)$/i', '', $f['label']), '?');
        if ($value === '') {
            if ($f['required']) $missing[] = strtolower($label);
            continue;
        }
        $answers[$label] = $value;
    }
    return [$answers, $missing];
}

/** Hidden anti-spam fields shared by the public forms. */
function site_form_guard_fields(string $type): string
{
    return '<input type="hidden" name="form_type" value="' . site_e($type) . '"><input type="hidden" name="started" value="' . time() . '">'
        . '<div class="hp-field" aria-hidden="true"><label>Leave this empty<input type="text" name="company_url" tabindex="-1" autocomplete="off"></label></div>';
}

function site_form_consent_html(): string
{
    return '<label class="consent"><input type="checkbox" name="consent" value="1" required> <span>I agree that ' . site_e(site_settings()['site_name'])
        . ' may store and use these details to respond to me, as described in the <a href="/privacy-policy" target="_blank">privacy policy</a>.</span></label>';
}

function site_contact_form_html(): string
{
    return '<form class="enquiry-form" data-enquiry-form novalidate>' . site_form_guard_fields('contact')
        . '<div class="ef-grid"><label>Full name *<input name="name" required maxlength="150" autocomplete="name"></label>'
        . '<label>Email *<input type="email" name="email" required maxlength="190" autocomplete="email"></label></div>'
        . '<div class="ef-grid"><label>Phone<input type="tel" name="phone" maxlength="40" autocomplete="tel"></label>'
        . '<label>Subject<input name="subject" maxlength="200"></label></div>'
        . '<label>Message *<textarea name="message" rows="6" required maxlength="5000"></textarea></label>'
        . site_form_consent_html()
        . '<button type="submit" class="button button-lime">Send message <i class="fa-solid fa-arrow-right"></i></button><p class="ef-status" role="status" aria-live="polite"></p></form>';
}

function site_donor_form_html(): string
{
    $types = '';
    foreach (site_partner_types() as $value => $label) $types .= '<option value="' . site_e($value) . '">' . site_e($label) . '</option>';
    $interests = '';
    foreach (site_partner_interests() as $value => $label) {
        $interests .= '<label class="check"><input type="checkbox" name="interests[]" value="' . site_e($value) . '"> ' . site_e($label) . '</label>';
    }
    return '<form class="enquiry-form" data-enquiry-form novalidate>' . site_form_guard_fields('donor')
        . '<label>I am joining as *<select name="partner_type" required><option value="">Choose one...</option>' . $types . '</select></label>'
        . '<div class="ef-grid"><label>Full name *<input name="name" required maxlength="150" autocomplete="name"></label>'
        . '<label>Organisation<input name="organisation" maxlength="200" autocomplete="organization"></label></div>'
        . '<div class="ef-grid"><label>Email *<input type="email" name="email" required maxlength="190" autocomplete="email"></label>'
        . '<label>Phone<input type="tel" name="phone" maxlength="40" autocomplete="tel"></label></div>'
        . '<div class="ef-grid"><label>Country<input name="country" maxlength="100" autocomplete="country-name"></label>'
        . '<label>Website<input type="url" name="website" maxlength="255" placeholder="https://"></label></div>'
        . '<fieldset><legend>How would you like to support?</legend><div class="ef-checks">' . $interests . '</div></fieldset>'
        . '<label>Tell us more<textarea name="message" rows="4" maxlength="5000"></textarea></label>'
        . site_form_consent_html()
        . '<button type="submit" class="button button-lime">Submit <i class="fa-solid fa-arrow-right"></i></button><p class="ef-status" role="status" aria-live="polite"></p></form>';
}

/* ------------------------------------------------------------------ */
/* Admin helpers                                                       */
/* ------------------------------------------------------------------ */

/** Allow admins (role 1) and managers (role 2) only. */
function site_admin_guard(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (!isset($_SESSION['logged_in']) || !in_array((string)($_SESSION['role'] ?? ''), ['1', '2'], true)) {
        header('Location: /login'); exit;
    }
}

function site_csrf_token(): string
{
    if (empty($_SESSION['site_cms_csrf'])) $_SESSION['site_cms_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['site_cms_csrf'];
}

function site_csrf_check(): void
{
    if (!hash_equals(site_csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('Your session expired. Go back, refresh the page and try again.');
    }
}

function site_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/** Uploaded file wins over a pasted link. Returns [url, error]. */
function site_media_from_request(string $fileField, string $urlField, string $kind): array
{
    $upload = site_store_upload($_FILES[$fileField] ?? null, $kind);
    if ($upload['error'] !== null) return [null, $upload['error']];
    if ($upload['url'] !== null) return [$upload['url'], null];
    $url = trim((string)($_POST[$urlField] ?? ''));
    if ($url !== '' && site_clean_media($url) === '') return [null, 'Links must start with https:// or point to a file on this site.'];
    return [site_clean_media($url), null];
}

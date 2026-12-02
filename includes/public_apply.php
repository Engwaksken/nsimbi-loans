<?php
declare(strict_types=1);

/*
 * Layout for the public application pages (/apply-startup, /eso-apply):
 * the website header and footer around a form styled like the Contact form.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site_public.php';
require_once __DIR__ . '/startup_applications.php';
require_once __DIR__ . '/districts.php';

function public_apply_render(mysqli $conn, string $title, string $lede, string $body): void
{
    site_settings($conn);
    echo site_public_head($title . ' | ' . site_settings()['site_name'], $lede);
    echo site_public_header([], site_nav_pages($conn));
    echo '<style>
        .apply-page{max-width:880px}
        .apply-page h1{margin-bottom:14px}
        .apply-page .enquiry-form{margin-top:30px}
        .apply-page .enquiry-form h2{font:700 20px/1.3 var(--display);color:var(--color-2);margin:14px 0 0;padding-top:14px;border-top:1px solid var(--line)}
        .apply-page .enquiry-form h2:first-of-type{border-top:0;padding-top:0;margin-top:0}
        .apply-page .hint{font-weight:400;color:var(--muted);font-size:12px}
        .apply-alert{padding:14px 16px;border-radius:3px;margin:22px 0 0;font-size:14px;line-height:1.6}
        .apply-alert ul{margin:6px 0 0 18px;padding:0}
        .apply-alert.error{background:#fdecea;color:#8a1f11;border-left:3px solid #c0392b}
        .apply-alert.success{background:#eef7e6;color:#24461c;border-left:3px solid #5b8c3a}
        .apply-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin:28px 0 0;padding:0;list-style:none;counter-reset:step}
        .apply-steps li{background:#fff;padding:16px 18px;font-size:13px;line-height:1.6;color:#45564b;counter-increment:step}
        .apply-steps li:before{content:counter(step);display:inline-grid;place-items:center;width:24px;height:24px;border-radius:50%;background:var(--color-3,#d7f36b);color:var(--ink);font-weight:700;font-size:12px;margin-right:8px}
        .apply-switch{margin-top:18px;font-size:13px;color:var(--muted)}
        .apply-switch a{color:var(--color-2);text-decoration:underline}
        @media(max-width:800px){.apply-steps{grid-template-columns:1fr}}
        /* Tabbed steps (assets/js/apply-tabs.js) */
        .at-tabs{display:flex;gap:6px;overflow-x:auto;scrollbar-width:thin;margin:-4px 0 4px;padding:4px 0 10px;border-bottom:1px solid var(--line);scroll-margin-top:90px}
        .at-tab{display:flex;align-items:center;gap:8px;flex-shrink:0;border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:30px;padding:7px 14px 7px 7px;font:600 13px/1.2 inherit;cursor:pointer;white-space:nowrap}
        .at-tab:hover{border-color:var(--color-2)}
        .at-num{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:50%;background:#eef1ee;color:var(--ink);font-size:12px;font-weight:700}
        .at-tab.active{background:var(--color-2);border-color:var(--color-2);color:#fff}
        .at-tab.active .at-num{background:var(--color-3,#d7f36b);color:var(--ink)}
        .at-tab.is-done:not(.active) .at-num{background:var(--color-3,#d7f36b)}
        .at-tab.has-error:not(.active){border-color:#c0392b;color:#8a1f11}
        .at-tab.has-error .at-num{background:#c0392b;color:#fff}
        .at-panel{display:grid;gap:16px}
        .at-panel[hidden]{display:none}
        .apply-page .at-ready .at-panel > h2{border-top:0;padding-top:0;margin-top:4px}
        .at-footer{display:grid;gap:16px;padding-top:6px;border-top:1px dashed var(--line)}
        .at-footer button[type=submit]{justify-self:start}
        .at-nav{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
        .at-nav:empty{display:none}
        .at-back{background:#fff;border:1px solid var(--line);color:var(--color-2)}
        .at-next{margin-left:auto}
        @media(max-width:600px){.at-tab:not(.active) .at-label{display:none}.at-tab:not(.active){padding:7px}}
    </style>';
    echo '<main><div class="editorial-page apply-page"><h1>' . site_e($title) . '</h1><p class="editorial-lede">' . site_e($lede) . '</p>'
        . $body . '</div></main>';
    echo '<script src="' . site_asset('/assets/js/apply-tabs.js') . '" defer></script>';
    echo site_public_footer();
}

/** Error list or success message box. */
function public_apply_alert(array $errors, string $success = ''): string
{
    if ($errors) {
        $items = '';
        foreach ($errors as $error) {
            $items .= '<li>' . site_e($error) . '</li>';
        }
        return '<div class="apply-alert error" role="alert"><strong>Please check the form:</strong><ul>' . $items . '</ul></div>';
    }
    if ($success !== '') {
        return '<div class="apply-alert success" role="status">' . $success . '</div>';
    }
    return '';
}

/** <option> list of districts. */
function public_apply_district_options(string $selected): string
{
    $html = '<option value="">Choose a district...</option>';
    foreach (UGANDA_DISTRICTS as $district) {
        $html .= '<option' . ($district === $selected ? ' selected' : '') . '>' . site_e($district) . '</option>';
    }
    return $html;
}

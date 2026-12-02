<?php
declare(strict_types=1);

/*
 * Partner with Nsimbi Impact (/join-us).
 *
 *   /join-us            three ways to partner, each with a button to its form,
 *                       plus loan / startup links for women seeking financing.
 *   /join-us/donor      donors and funders enquiry form.
 *   /join-us/corporate  corporate and program partners enquiry form.
 * ESOs go to /eso-apply. Donor and corporate submissions are posted to
 * includes/site_enquiry.php and arrive in Website > Enquiries.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/public_apply.php';

$paths = site_partner_paths();
$slug = preg_replace('/[^a-z]/', '', strtolower((string)($_GET['type'] ?? '')));
if ($slug === 'eso') {
    header('Location: /eso-apply', true, 302);
    exit;
}

$css = '<style>
    .partner-cards{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin:30px 0 0}
    .partner-card{background:#fff;padding:26px 24px;display:flex;flex-direction:column;gap:12px;border-top:3px solid var(--color-3,#d7f36b);box-shadow:0 14px 40px rgba(var(--primary-rgb,20,60,45),.08)}
    .partner-card i.fa-solid{font-size:26px;color:var(--color-2)}
    .partner-card h2{font:700 19px/1.3 var(--display);color:var(--color-2);margin:0}
    .partner-card p{margin:0;font-size:14px;line-height:1.6;color:#45564b;flex:1}
    .partner-card .button{align-self:flex-start}
    .seeking-finance{margin:34px 0 0;padding:22px 24px;background:#fff;display:flex;flex-wrap:wrap;gap:14px 24px;align-items:center;justify-content:space-between}
    .seeking-finance p{margin:0;font-size:14px;color:#45564b;max-width:460px}
    .seeking-finance strong{display:block;color:var(--color-2);font-size:16px;margin-bottom:4px}
    .seeking-finance div{display:flex;gap:10px;flex-wrap:wrap}
    .partner-back{display:inline-block;margin-top:6px;font-size:13px;color:var(--color-2);text-decoration:underline}
    @media(max-width:860px){.partner-cards{grid-template-columns:1fr}}
</style>';

$formType = null;
foreach ($paths as $key => $path) {
    if (($path['slug'] ?? '') === $slug && $slug !== '') {
        $formType = $key;
    }
}

if ($slug !== '' && $formType === null) {
    header('Location: /join-us', true, 302);
    exit;
}

if ($formType !== null) {
    $path = $paths[$formType];
    $body = $css . '<a class="partner-back" href="/join-us"><i class="fa-solid fa-arrow-left"></i> All partnership options</a>'
        . site_partner_form_html($formType);
    public_apply_render($conn, $path['title'], $path['description'], $body);
    exit;
}

$cards = '';
foreach ($paths as $path) {
    $cards .= '<div class="partner-card"><i class="fa-solid ' . site_e($path['icon']) . '" aria-hidden="true"></i>'
        . '<h2>' . site_e($path['title']) . '</h2><p>' . site_e($path['description']) . '</p>'
        . '<a class="button button-dark" href="' . site_e($path['url']) . '">' . site_e($path['button']) . ' <i class="fa-solid fa-arrow-right"></i></a></div>';
}

$body = $css . '<div class="partner-cards">' . $cards . '</div>'
    . '<div class="seeking-finance"><p><strong>Seeking financing for your own business?</strong>'
    . 'Women entrepreneurs can apply to us directly.</p>'
    . '<div><a class="button button-lime" href="/apply">Apply for a Loan <i class="fa-solid fa-arrow-right"></i></a>'
    . '<a class="button button-outline" href="/apply-startup">Register a Startup</a></div></div>';

public_apply_render($conn, 'Partner with Nsimbi Impact', 'Choose how you would like to work with us.', $body);

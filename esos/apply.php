<?php
declare(strict_types=1);

/*
 * Public ESO application (/eso-apply).
 *
 * An Enterprise Support Organisation applies to partner with us. Its account
 * stays inactive until an admin approves it on People > ESOs; it then signs in
 * to the ESO portal (/esos/dashboard) and registers the startups it supports.
 */

require_once dirname(__DIR__) . '/includes/public_apply.php';

startup_apps_ensure_schema($conn);

$values = [];
$errors = [];
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$values, $errors] = eso_application_read($_POST);
    if (empty($_POST['consent'])) {
        $errors[] = 'Please agree to the privacy policy.';
    }
    if (!startup_apps_csrf_ok()) {
        $errors = ['This page expired. Please submit the form again.'];
    } elseif (trim((string)($_POST['company_url'] ?? '')) !== '') {
        $done = true; // bot
    } elseif (!$errors && startup_apps_rate_limited('eso', 3)) {
        $errors[] = 'Too many applications from this browser. Please try again in an hour.';
    }

    if (!$errors && !$done) {
        try {
            eso_application_create($conn, $values);
            $done = true;
        } catch (DomainException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('ESO application failed: ' . $e->getMessage());
            $errors[] = 'We could not save your application right now. Please try again later.';
        }
    }
}

if ($done) {
    $body = public_apply_alert([], '<strong>Thank you, your application was received.</strong><br>'
        . 'Our team will review it and email you once it is approved. You can then <a href="/login">sign in</a> '
        . 'to the ESO portal and register the businesses you support.');
    public_apply_render($conn, 'Application received', 'We will be in touch soon.', $body);
    exit;
}

$v = static fn(string $k): string => site_e($values[$k] ?? '');

$body = '<ol class="apply-steps">'
    . '<li>Apply below to become a partner ESO.</li>'
    . '<li>We review and approve your organisation.</li>'
    . '<li>Sign in and register the startups you support. They can then apply for financing.</li>'
    . '</ol>'
    . public_apply_alert($errors)
    . '<form class="enquiry-form" method="post" action="/eso-apply">'
    . '<input type="hidden" name="csrf" value="' . site_e(startup_apps_csrf()) . '">'
    . '<div class="hp-field" aria-hidden="true"><label>Leave this empty<input type="text" name="company_url" tabindex="-1" autocomplete="off"></label></div>'
    . '<h2>Your organisation</h2>'
    . '<div class="ef-grid"><label>Organisation name *<input name="name" placeholder="e.g. Hive Incubator" required maxlength="190" value="' . $v('name') . '" autocomplete="organization"></label>'
    . '<label>Registration number<input name="registration_number" placeholder="e.g. 80020001234567" maxlength="100" value="' . $v('registration_number') . '"></label></div>'
    . '<div class="ef-grid"><label>Location / district *<input name="location" placeholder="e.g. Kampala" required maxlength="190" value="' . $v('location') . '"></label>'
    . '<label>Website<input name="website" maxlength="255" value="' . $v('website') . '" placeholder="https://"></label></div>'
    . '<label>How many businesses do you currently support?<input type="number" name="businesses_supported" placeholder="e.g. 40" min="0" value="' . ((int)($values['businesses_supported'] ?? 0) ?: '') . '"></label>'
    . '<label>How do you support businesses? *<span class="hint">Training, incubation, mentorship, sectors you work in...</span>'
    . '<textarea name="services" placeholder="e.g. incubation, mentorship, bookkeeping training for agri-businesses" rows="4" required maxlength="2000">' . $v('services') . '</textarea></label>'
    . '<h2>Contact person</h2>'
    . '<div class="ef-grid"><label>Full name *<input name="contact_person" placeholder="e.g. Sarah Akello" required maxlength="190" value="' . $v('contact_person') . '" autocomplete="name"></label>'
    . '<label>Phone *<input type="tel" name="phone" placeholder="e.g. 256772000111" required maxlength="40" value="' . $v('phone') . '" autocomplete="tel"></label></div>'
    . '<label>Email *<input type="email" name="email" placeholder="e.g. name@organisation.org" required maxlength="190" value="' . $v('email') . '" autocomplete="email"></label>'
    . '<h2>Sign-in details</h2><p class="hint" style="margin:0">You will use these to sign in to the ESO portal once approved.</p>'
    . '<label>Username *<input name="username" placeholder="e.g. hiveincubator" required minlength="3" maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" value="' . $v('username') . '" autocomplete="username"></label>'
    . '<div class="ef-grid"><label>Password * <span class="hint">(at least ' . PASSWORD_MIN_LENGTH . ' characters)</span><input type="password" name="password" placeholder="At least 8 characters" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label>'
    . '<label>Confirm password *<input type="password" name="password_confirm" placeholder="Type the password again" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label></div>'
    . site_form_consent_html()
    . '<button type="submit" class="button button-lime">Submit application <i class="fa-solid fa-arrow-right"></i></button>'
    . '</form>'
    . '<p class="apply-switch">Are you a single business? <a href="/apply-startup">Register your startup</a> instead.</p>';

public_apply_render(
    $conn,
    'Partner with us as an ESO',
    'Enterprise Support Organisations can bring the businesses they support to Nsimbi Impact for financing.',
    $body
);

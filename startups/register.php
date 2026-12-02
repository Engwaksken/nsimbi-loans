<?php
declare(strict_types=1);

/*
 * Public startup registration (/apply-startup).
 *
 * Creates the startup's account as pending; an admin approves it on
 * People > Startups, and the startup can then sign in and apply for loans
 * (including LPO and asset financing) from the startup portal.
 * ?eso=<id> pre-selects the ESO that sent the startup here.
 */

require_once dirname(__DIR__) . '/includes/public_apply.php';

startup_apps_ensure_schema($conn);
$esos = esos_list($conn);

$values = [];
$errors = [];
$done = false;
$esoChoice = (string)($_POST['eso_id'] ?? $_GET['eso'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$values, $errors] = startup_application_read($_POST);
    [$files, $fileErrors] = startup_docs_from_request($_FILES);
    $errors = array_merge($errors, $fileErrors);

    $esoId = null;
    if ($esoChoice !== '' && $esoChoice !== 'none') {
        $eso = eso_find($conn, (int)$esoChoice);
        if ($eso && $eso['status'] === 'active') {
            $esoId = (int)$eso['id'];
        } else {
            $errors[] = 'Choose the ESO that referred you from the list, or "None".';
        }
    }
    if (empty($_POST['consent'])) {
        $errors[] = 'Please agree to the privacy policy.';
    }
    if (!startup_apps_csrf_ok()) {
        $errors = ['This page expired. Please submit the form again.'];
    } elseif (trim((string)($_POST['company_url'] ?? '')) !== '') {
        $done = true; // bot
    } elseif (!$errors && startup_apps_rate_limited('startup')) {
        $errors[] = 'Too many applications from this browser. Please try again in an hour.';
    }

    if (!$errors && !$done) {
        try {
            startup_application_create($conn, $values, $esoId ? 'eso' : 'self', $esoId, $files);
            $done = true;
        } catch (DomainException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Startup registration failed: ' . $e->getMessage());
            $errors[] = 'We could not save your application right now. Please try again later.';
        }
    }
}

if ($done) {
    $body = public_apply_alert([], '<strong>Thank you, your application was received.</strong><br>'
        . 'Our team will review it and email you when your account is approved. You can then '
        . '<a href="/login">sign in</a> and apply for financing.');
    public_apply_render($conn, 'Application received', 'We will be in touch soon.', $body);
    exit;
}

$esoOptions = '<option value="none">None - we applied on our own</option>';
foreach ($esos as $eso) {
    $esoOptions .= '<option value="' . (int)$eso['id'] . '"' . ($esoChoice === (string)$eso['id'] ? ' selected' : '') . '>' . site_e($eso['name']) . '</option>';
}

$body = '<ol class="apply-steps">'
    . '<li>Register your startup below.</li>'
    . '<li>We review and approve your registration.</li>'
    . '<li>Sign in and apply for a loan, LPO or asset financing.</li>'
    . '</ol>'
    . public_apply_alert($errors)
    . ($errors ? '<p class="hint">For your security, files are not kept when the form has errors. Please attach your documents again.</p>' : '')
    . '<form class="enquiry-form" method="post" action="/apply-startup" enctype="multipart/form-data" id="startupApply" data-apply-tabs>'
    . '<input type="hidden" name="csrf" value="' . site_e(startup_apps_csrf()) . '">'
    . '<div class="hp-field" aria-hidden="true"><label>Leave this empty<input type="text" name="company_url" tabindex="-1" autocomplete="off"></label></div>'
    . startup_application_fields_html($values, 'You will use these to sign in once your registration is approved.')
    . '<h2>Referral</h2>'
    . '<label>Were you referred by an Enterprise Support Organisation (ESO)?<select name="eso_id">' . $esoOptions . '</select></label>'
    . site_form_consent_html()
    . '<button type="submit" class="button button-lime">Submit application <i class="fa-solid fa-arrow-right"></i></button>'
    . '</form>'
    . '<p class="apply-switch">Applying as an individual? <a href="/apply">Use the individual loan application</a>. '
    . 'Supporting several businesses? <a href="/eso-apply">Apply as an ESO</a>.</p>';

public_apply_render(
    $conn,
    'Register your startup',
    'Startups and growing businesses can apply for working capital, LPO financing and asset financing.',
    $body
);

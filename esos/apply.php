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
$options = eso_application_options();
$checks = static function (string $key) use ($options, $values): string {
    $html = '';
    foreach ($options[$key] as $option) {
        $on = in_array($option, (array)($values[$key] ?? []), true) ? ' checked' : '';
        $html .= '<label class="check"><input type="checkbox" name="' . $key . '[]" value="' . site_e($option) . '"' . $on . '> ' . site_e($option) . '</label>';
    }
    return '<div class="ef-checks">' . $html . '</div>';
};
$countOptions = '<option value="">Choose one...</option>';
foreach ($options['women_count'] as $option) {
    $countOptions .= '<option' . (($values['women_count'] ?? '') === $option ? ' selected' : '') . '>' . site_e($option) . '</option>';
}

$body = '<p class="eso-intro" style="background:#fff;padding:18px 20px;margin:24px 0 0;font-size:15px;line-height:1.7;color:#45564b;border-left:3px solid var(--color-3,#d7f36b)">'
    . 'Once we agree to work together, your organization recommends women who are interested in financing and, with their permission, '
    . 'shares their names and contact details with Nsimbi. Each woman applies directly to us. We review applications, disburse approved loans, '
    . 'and manage repayment. With each borrower&rsquo;s consent, we let your organization know when she receives her loan.</p>'
    . public_apply_alert($errors)
    . '<form class="enquiry-form" method="post" action="/eso-apply" id="esoApply" data-apply-tabs>'
    . '<input type="hidden" name="csrf" value="' . site_e(startup_apps_csrf()) . '">'
    . '<div class="hp-field" aria-hidden="true"><label>Leave this empty<input type="text" name="company_url" tabindex="-1" autocomplete="off"></label></div>'
    . '<h2>Your organization</h2>'
    . '<div class="ef-grid"><label>Organization name *<input name="name" placeholder="e.g. Hive Incubator" required maxlength="190" value="' . $v('name') . '" autocomplete="organization"></label>'
    . '<label>Registration number <span class="hint">(optional)</span><input name="registration_number" placeholder="e.g. 80020001234567" maxlength="100" value="' . $v('registration_number') . '"></label></div>'
    . '<div class="ef-grid"><label>Districts you serve *<input name="location" placeholder="e.g. Kampala, Wakiso, Mukono" required maxlength="190" value="' . $v('location') . '"></label>'
    . '<label>Website <span class="hint">(optional)</span><input name="website" maxlength="255" value="' . $v('website') . '" placeholder="https://"></label></div>'
    . '<h2>Contact person</h2>'
    . '<div class="ef-grid"><label>Full name *<input name="contact_person" placeholder="e.g. Sarah Akello" required maxlength="190" value="' . $v('contact_person') . '" autocomplete="name"></label>'
    . '<label>Role / position <span class="hint">(optional)</span><input name="contact_role" placeholder="e.g. Programme Manager" maxlength="120" value="' . $v('contact_role') . '" autocomplete="organization-title"></label></div>'
    . '<div class="ef-grid"><label>Phone *<input type="tel" name="phone" placeholder="e.g. 256772000111" required maxlength="40" value="' . $v('phone') . '" autocomplete="tel"></label>'
    . '<label>Email *<input type="email" name="email" placeholder="e.g. name@organization.org" required maxlength="190" value="' . $v('email') . '" autocomplete="email"></label></div>'
    . '<h2>The women you would like to recommend</h2>'
    . '<fieldset><legend>Which group of women would you like to recommend? * <span class="hint">(choose all that apply)</span></legend>' . $checks('women_group') . '</fieldset>'
    . '<label>Tell us more about this group <span class="hint">(required if you chose Other)</span><textarea name="women_group_details" rows="2" maxlength="1000" placeholder="e.g. women in our 2026 incubation cohort in Gulu">' . $v('women_group_details') . '</textarea></label>'
    . '<label>How many women may be interested in financing? *<select name="women_count" required>' . $countOptions . '</select></label>'
    . '<fieldset><legend>What do they need financing for? * <span class="hint">(choose all that apply)</span></legend>' . $checks('financing_needs') . '</fieldset>'
    . '<label>Anything else about their financing needs? <span class="hint">(required if you chose Other)</span><textarea name="financing_details" rows="2" maxlength="1000">' . $v('financing_details') . '</textarea></label>'
    . '<p class="hint" style="margin:0">You do not need to send names yet. We will collect the referral list once the partnership is in place.</p>'
    . '<h2>Sign-in details</h2><p class="hint" style="margin:0">Once the partnership is in place, you will use these to sign in to the ESO portal and share your referrals.</p>'
    . '<label>Username *<input name="username" placeholder="e.g. hiveincubator" required minlength="3" maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" value="' . $v('username') . '" autocomplete="username"></label>'
    . '<div class="ef-grid"><label>Password * <span class="hint">(at least ' . PASSWORD_MIN_LENGTH . ' characters)</span><input type="password" name="password" placeholder="At least 8 characters" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label>'
    . '<label>Confirm password *<input type="password" name="password_confirm" placeholder="Type the password again" required minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"></label></div>'
    . site_form_consent_html()
    . '<button type="submit" class="button button-lime">Submit application <i class="fa-solid fa-arrow-right"></i></button>'
    . '</form>'
    . '<p class="apply-switch"><a href="/join-us">Other ways to partner</a> &middot; Seeking financing for your own business? <a href="/apply">Apply for a Loan</a> or <a href="/apply-startup">register your startup</a>.</p>';

public_apply_render(
    $conn,
    'Apply as an ESO partner',
    'Recommend women entrepreneurs in your network who need working capital and connect them with Nsimbi.',
    $body
);

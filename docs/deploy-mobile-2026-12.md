# Deploying the December 2026 changes

This puts the following changes on the live server:

- the new Flutter app's officer features (weekly plans and trips);
- client contact editing;
- the security fixes;
- filters that apply automatically.

It covers commits `4de1340` to `3700389` on `main`, and assumes the server
currently runs `21ace73` or later. If you deploy with `git pull`, that is
handled for you.

Set aside about 30 minutes. Pick a quiet time: everyone using the current
Android app may have to sign in again once (see step 2).

## 1. Before you start

1. **Back up** the database and the site files (cPanel > Backup, or your
   host's tool). Keep the `.env` file safe: it holds the passwords.
2. In phpMyAdmin, run:

   ```sql
   SHOW TABLES LIKE 'outreach_plans';
   SHOW TABLES LIKE 'outreach_plan_items';
   SHOW TABLES LIKE 'travel_logs';
   SHOW TABLES LIKE 'password_change_fails';
   ```

   All four should return nothing. **If any table already exists, stop**
   and check what it is. The new code would reuse it as it is, without the
   columns it expects.
3. Open the server's `.env` file and note which of these have a value:
   `JWT_SECRET`, `APP_KEY`.

## 2. Set the secrets in `.env`

The new code **turns the mobile API off** until `JWT_SECRET` is set. While
it is off, the current Android app cannot be used either. The old code signed
sign-ins with a fallback secret written in the code, which anyone could read.

Make a long random value on any computer with PHP:

```
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

| What `.env` has now | What to do |
|---|---|
| `JWT_SECRET` has a value | **Leave it as it is.** If `APP_KEY` is empty, the saved AI keys are locked with `JWT_SECRET`, and changing it would make them unreadable. |
| `JWT_SECRET` is empty, `APP_KEY` has a value | Set `JWT_SECRET` to a new random value. Don't touch `APP_KEY`. |
| Both are empty | Set `JWT_SECRET` and `APP_KEY` to two **different** random values. (No AI keys can have been saved, so nothing is lost.) |

If `JWT_SECRET` was empty, everyone signed in to the Android app is signed
out once and must sign in again. This is expected: their old sign-ins used
the public fallback secret.

`.env` must not be reachable from the web. The new root `.htaccess` blocks
`.env` and every `error_log` file (PHP's error logs, which can hold SQL and
personal data); the smoke test in step 5 checks both.

## 3. Put the code on the server

**With git on the server:** `git pull origin main`.

**By uploading files** (cPanel File Manager or FTP): upload everything in
the "new" and "changed" lists below. Then **delete** the files in the
"delete" list. Uploading alone leaves them on the server. They are open to
SQL injection, and `admin/edited_profile.php` lets anyone change any user's
name and email without signing in.

Delete:

```
admin/ajax/fetch_notifications.php
admin/edited_profile.php
ajax/loans/approve.php
ajax/loans/history.php
ajax/loans/save.php
ajax/loans/topup.php
ajax/repayments/save.php
includes/auth.php
includes/helpers.php
```

New:

```
admin/outreach-travel.sql      admin/travel_logs.php       assets/js/auto-filter.js
docs/mobile-api-outreach.md    includes/outreach.php       includes/staff_guard.php
outreach_api.php               tests/.htaccess             tests/client_contact_test.php
startup_eso_api.php            includes/upload_files.php   tests/startup_eso_api_test.php
includes/password_change.php   tests/change_password_test.php
tests/outreach_api_test.php    tests/smoke_live.php        docs/deploy-mobile-2026-12.md
tests/register_test.php        file.php                    includes/private_uploads.php
```

Changed:

```
.htaccess  api.php  books_api.php  config.php
admin/added_user.php  admin/all_loans_report.php  admin/books_history.php  admin/cleared.php
admin/clients.php  admin/credit_evidence.php  admin/delete_staff.php  admin/expenses.php
admin/footer.php  admin/income_expenses.php  admin/loan_payments.php  admin/loans.php
admin/nav-head.php  admin/officer_referrals.php  admin/organisations.php  admin/outstanding.php
admin/overdue.php  admin/payment_slips.php  admin/pending_loans.php  admin/recalculate_limits.php
admin/rejected_loans.php  admin/staff.php  admin/users.php
admin/ajax/add_loan_form.php  admin/ajax/payment_form.php  admin/ajax/process_payment.php
admin/ajax/search_client.php  admin/ajax/search_clients.php  admin/ajax/view_client.php
admin/ajax/view_loan.php
admin/partials/books_history.php  admin/partials/client-books-tab.php
clients/footer.php  clients/partials/books-dashboard-view.php
includes/form-submit.php  includes/newsletter.php  includes/officer_assignment.php
includes/payment_slips.php  includes/loan_financing.php  includes/startup_applications.php
esos/dashboard.php  startups/change-password.php
admin/view_client.php  admin/includes/view_client_process.php  includes/file_links.php
staff/footer.php  staff/requested_loan.php
```

## 4. Database

You don't need to do anything here. The three outreach tables are created
the first time an officer opens the plan or trips screen, and
`password_change_fails` (wrong current passwords when changing a password
in the app) the first time someone changes a password in the app, and
`signup_attempts` (the sign-up limit) at the first sign-up. No existing table is
changed. To create them in advance, run `admin/outreach-travel.sql` in
phpMyAdmin; it only creates tables that don't already exist.

## 5. Check it works

From your own computer, in a copy of this repository:

```
php tests/smoke_live.php https://www.nsimbiimpact.com
```

It only reads: it never creates, changes or deletes anything. It should end
with `0 failed`. Every failure line says what is wrong, for example "delete
it from the server" or "old api.php still live?".

To also check what signed-in accounts get, give it a **test** officer and a
**test** client account. It only signs in and reads.

```
SMOKE_OFFICER_LOGIN=... SMOKE_OFFICER_PASSWORD=... \
SMOKE_CLIENT_LOGIN=...  SMOKE_CLIENT_PASSWORD=... \
php tests/smoke_live.php https://www.nsimbiimpact.com
```

Then check by hand:

- [ ] **Current Android app** (from Google Play): sign in as a client and
      open home, loans, books and credit score.
- [ ] **Website:** on Admin > Loans (or any list with filters), changing a
      filter updates the list with no Filter button. On a "Custom" period,
      it waits until both dates are chosen.
- [ ] **Website:** Admin > Travel Logs opens for an admin and an accountant.
- [ ] **New app** (test build): an officer can make this week's plan and
      log a trip, and the trip shows on Admin > Travel Logs. A client can
      change their phone number under My details.
- [ ] The server's PHP error log shows no new errors.

## 6. If something goes wrong

- **Mobile API says "The service is not configured":** `JWT_SECRET` is
  missing or empty in `.env` (step 2).
- **To go back:** restore the files from step 1's backup, or run
  `git checkout 21ace73` on the server. Keep the `.env` changes. The new
  tables can stay; the old code ignores them. Don't put back the deleted
  files, because they were unsafe.

## Things to know

- Sign-up (`add_client`) now asks for passwords of at least 8 characters,
  checks the NIN (14 letters and digits) and that the person is 18 to 100.
  The current Android app asks for 6 characters: someone choosing 6 or 7
  sees "The password must be at least 8 characters." and can change it.
  Passwords are no longer trimmed at sign-up, so a password with a space at
  either end now works for sign-in.
- New members' National ID photos and selfie are saved in `storage/signup/`
  (created by PHP; `storage/` must stay writable, as it already is for client
  documents) and are never served directly. Staff see them on the client
  pages as before, through `file.php`. Check `storage/.htaccess` is on the
  server: the smoke test checks it. The current Android app shows the
  default avatar instead of a new member's selfie.
- Sign-up allows 3 attempts a day per phone number and 30 an hour per IP
  address; more get "Too many sign-up attempts...". Change with
  `SIGNUP_LIMIT_PER_PHONE_DAY` / `SIGNUP_LIMIT_PER_IP_HOUR` in `.env`.

- Before this change, any signed-in account could use the client features of
  the mobile API. Now only clients (roles 3 and 4) can. If a staff, startup
  or ESO account signs in to the current Android app, client screens will say
  "This account cannot use this feature."
- The current Android app has a sign-in-by-code option that calls
  `request_login_otp` and `verify_login_otp`. Neither action has ever
  existed in this backend, so that option didn't work before this change
  either. This deployment doesn't change it.

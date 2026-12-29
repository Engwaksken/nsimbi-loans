# Mobile API: audiences, outreach plans and travel logs

Applies to `api.php`. Every call is `POST {base}api.php` with a JSON body that
includes `action` (form-encoded bodies also work). Authenticated calls send
`Authorization: Bearer <token>` from `login`.

## Audiences and access

| `user.role` | `audience` | Uses in the app | Mobile actions allowed |
|---|---|---|---|
| 2 loan officer | `staff` | weekly outreach plans, travel logs | `officer_*`, `whoami` |
| 3 client, 4 staff borrower | `client` | existing client features | existing client actions, `whoami` |
| 5 startup | `startup` | information screen only (v1) | `whoami` |
| 7 ESO | `eso` | information screen only (v1) | `whoami` |
| 1 admin, 6 accountant | `back_office` | loan reviews, payouts, payment slips (app 1.8) | `bo_*`, `whoami` (see `mobile-api-backoffice.md`) |

Rules enforced on the server for every authenticated action:

- The token must be valid and unexpired, and the account must still exist and
  be active (`user.status = 1`). Otherwise **401** (bad token) or **403**
  (inactive).
- The account's **current role from the database** (not the role in the
  token) must be allowed for the action. Otherwise **403** "This account
  cannot use this feature."
- Identity is the token's `sub` only. An `officer_id`, `user_id` or similar
  field in a request body is ignored.
- An officer can only read and change their own plans and trips, and can only
  link a plan item or trip to a client or startup in their scope. That scope
  is the same as on the website: records assigned to the officer, plus any
  category or district grants an admin has given them in Roles & Permissions.
- Admins and accountants see all officers' plans and trips on the website
  (Finance → Travel Logs, `admin/travel_logs.php`). There is no management
  data in the mobile API.
- Clients, startups and ESOs cannot call any `officer_*` action. Stipend
  amounts, travel logs and plans are never returned to them.

## Response shape

As in the rest of `api.php`: `status` (`"success"`/`"error"`), `success`
(bool), `message`, and `data`. New in these actions:

- `code`: `validation` (422), `conflict` (409), `not_found` (404) or `server` (500).
- `errors`: on 422, an object of field → message, ready to show under the
  field. Plan item fields are keyed `items.<index>.<field>`, e.g.
  `items.2.location`.

`api.php` encodes with `JSON_NUMERIC_CHECK`, so numeric-looking strings (a
note that is just "100", a target like "5") arrive as numbers. Parse text
fields with `toString()`.

Dates are `YYYY-MM-DD`; times are `YYYY-MM-DD HH:MM[:SS]`, Uganda time (EAT,
UTC+3, no daylight saving). Amounts are whole Uganda shillings (integers).

## Actions

### `login` (changed)
The `user` object now also has `audience` (see the table). Nothing else changed.

### `whoami` (new, any role)
`data`: `{id, role, audience, username, email, fname, lname}`. Use it on
app start to check a stored token and pick the experience.

### `officer_outreach_options`
`data`:
```json
{
  "activities": [{"code": "client_visit", "label": "Client visit"}, ...],
  "transport":  [{"code": "boda", "label": "Boda boda"}, ...],
  "outcomes":   [{"code": "met", "label": "Met the client or startup"}, ...],
  "max_amount": 1000000, "max_age_days": 31,
  "this_week_start": "2026-12-07", "earliest_week_start": "2026-11-30",
  "latest_week_start": "2027-02-01", "server_time": "2026-12-10 13:06:31"
}
```
Codes: activities `client_visit, startup_visit, recruitment, loan_follow_up,
repayment_follow_up, training, eso_meeting, other`; transport `boda, taxi,
bus, special_hire, own_vehicle, walk, other`; outcomes `met, not_available,
application_started, repayment_collected, recruited, training_held, other`.

### `officer_get_plan`
Request: `{week_start?}`: any date in the week; defaults to this week.
`data`: `{week_start, editable, plan}` where `plan` is `null` or:
```json
{"id": 12, "week_start": "2026-12-07", "notes": "", "created_at": "...", "updated_at": "...",
 "items": [{"id": 40, "planned_date": "2026-12-08", "location": "Nakawa market",
            "activity": "client_visit", "subject_type": "client", "subject_id": 77,
            "subject_name": "Jane Doe", "target": "Collect repayment", "notes": "",
            "trip_count": 1}]}
```

### `officer_list_plans`
Request: `{offset?}`. `data`: `{plans: [{id, week_start, item_count}], offset, has_more}`;
20 per page, newest week first.

### `officer_save_plan`
Creates or updates the officer's plan for one week; all or nothing.
```json
{"week_start": "2026-12-07", "plan_id": 12, "notes": "...",
 "items": [{"id": 40, "planned_date": "2026-12-08", "location": "Nakawa market",
            "activity": "client_visit", "subject_type": "client", "subject_id": 77,
            "target": "...", "notes": "..."}]}
```
- Omit `plan_id` to create. If the officer already has a plan for that week:
  **409** with `data.plan_id`; open that plan instead. The database has a
  unique key on (officer, week), so duplicates cannot be stored.
- With `plan_id`: items with an `id` are updated, items without are added,
  missing ones are removed. An item that has trips cannot be removed (**422**,
  `errors.items`). Another officer's `plan_id` gives **404**.
- `week_start` must be a Monday, from last week up to 8 weeks ahead.
  `planned_date` must be in that week. 1–60 items. `location` (≤150) and
  `activity` are required. `subject_type`/`subject_id` are optional
  (`client` = `customers.user_id`, `startup` = `startups.id`) and must be in
  the officer's scope.
- **201** on create, **200** on update; `data.plan` as in `officer_get_plan`.

### `officer_search_subjects`
Request: `{q}` (may be empty). `data.results`: up to 30 of
`{type: "client"|"startup", id, name, detail, district}` in the officer's
scope. Names and places only, no contact or loan details.

### `officer_my_clients` (new, read-only)

The officer's own clients and startups (`assigned_officer_id` = the signed-in
officer), with each one's current loan, to help plan visits. It is narrower
than the website: clients reached only through category or district grants
(Roles & Permissions) are not listed. Deactivated client accounts are left out.

Request: `q` (optional; matches name, business or place, or 3+ digits of the
phone), `filter` (`all`, default; `owing`; `overdue`), `offset` (pages of 30).

```json
{"status": "success", "data": {
  "clients": [{"type": "client", "id": 20, "name": "Amina Nakato", "phone": "0772 123456",
               "business": "Amina Shop", "place": "Nakawa, Kampala",
               "loan_status": "OVERDUE", "balance": 120000, "due_date": "2026-11-30", "days_overdue": 10}],
  "counts": {"all": 41, "owing": 12, "overdue": 3},
  "offset": 0, "has_more": true}}
```

`type` is `client` (id = `customers.user_id`) or `startup` (id = `startups.id`),
the same as plan and trip subjects. `loan_status` is worked out as in
`get_client`: `NONE`, `PENDING`, `INFO_REQUESTED`, `INFO_PROVIDED`, `OFFERED`,
`APPROVED`, `REJECTED`, `DECLINED`, `OUTSTANDING`, `OVERDUE` or `CLEARED`.
`balance` and `due_date` are only given for `OUTSTANDING` and `OVERDUE`.
Overdue loans come first (most days first), then loans by due date, then the
rest by name. `counts` are for the whole list, before `q` and `filter`.
Startup loans are those with `loan.client_type = 'startup'`.

### `officer_add_travel_log`
```json
{"client_key": "3f0c2b9e-8d1a-4c5e-9b7a-2e6f1d0c4a55",
 "trip_at": "2026-12-10 09:30", "amount": 5000, "transport": "boda",
 "destination": "Nakawa market", "purpose": "Repayment visit",
 "plan_item_id": 40, "subject_type": "client", "subject_id": 77,
 "outcome": "met", "outcome_notes": "Paid 50,000"}
```
- Required: `client_key`, `trip_at`, `amount`, `transport`, `destination`.
  Optional: `purpose`, `plan_item_id` (must be in one of the officer's own
  plans), `subject_type`/`subject_id`, `outcome`, `outcome_notes`.
- No receipt or photo is required or accepted.
- `amount`: whole UGX, 0–1,000,000. `"3,000"` is accepted. 0 is only allowed
  for `walk`, `own_vehicle` and `other`.
- `trip_at`: not more than 15 minutes ahead of server time, and not older than
  31 days.
- **Idempotency.** `client_key` is a UUID the app creates once per trip and
  sends again on every retry. The first request stores the trip (**201**,
  `data.duplicate: false`). Any later request from the same officer with the
  same key stores nothing and returns the original trip (**200**,
  `data.duplicate: true`), even if the body differs. The unique key
  (officer, client_key) guarantees this under concurrent retries.
- Trips cannot be edited or deleted from the app. Ask an admin to correct one.
- `data.log`: `{id, client_key, trip_at, amount, transport, destination,
  purpose, plan_item_id, plan_item_date, plan_item_location,
  plan_item_activity, subject_type, subject_id, subject_name, outcome,
  outcome_notes, created_at}`.

### `officer_get_travel_logs`
Request: `{from?, to?, offset?}`; defaults to the first of this month through
today; at most 366 days. `data`: `{from, to, offset, logs: [...], has_more,
trip_count, total_amount}`; 30 per page, newest first. The totals cover the
whole period, not only the page.

### `update_client_contact` (new, clients: roles 3 and 4)
The app's "My details" screen. Request: `{phone, email?, district?, location?,
nok_name?, nok_tel?, nok_rel?}`. Saves only these fields (and the sign-in
email on `user`). Name, NIN, business figures, credit score and loan limit are
never changed, even if sent; staff change those on the web. `update_client`,
which the existing Android app uses, is unchanged.

- 422 with `errors` per field: missing or invalid phone, invalid email or next
  of kin phone, too long, or a phone or email that another account uses (both
  are accepted at sign-in; the phone is compared on its last nine digits).
- 404 when the account has no client record.
- `data`: the saved values.

### Startups (role 5)

All four use the signed-in startup (`startups.startup_id` = the token's user).
A blocked or rejected startup gets 403. Startup loans are `loan.client_type =
'startup'` with `client_id = startups.id`.

- `startup_get`: `data.startup` (company_name, ceo_name, phone, email,
  company_location, district, status, `approved`, `can_apply`), `loans`
  (id, loan_type, type_label, amount, interest_rate, months, paid,
  pending_payments, balance, due_date, applied_on, status, can_pay,
  rejection_reason), `payments` (latest 50), `loan_types`, `periods`
  (`{months, rate}` for 1-36, the website's rates), `payment_methods`,
  `districts`. Status is the stored one, with `OVERDUE`/`CLEARED` worked out
  as in `get_client` (`ACTIVE` reads as `OUTSTANDING`).
- `startup_request_loan`: `amount`, `months`, `loan_type`
  (`standard`|`lpo`|`asset`), `financing_party`, `notes` (reason for
  the loan) and `expected_impact` (both required), `has_existing_loans`
  (`yes`|`no`) with `existing_loans_details` (who they owe, balance left,
  monthly payment; required for `yes`), `attachments`:
  `[{file_base64, file_name}]` (up to 5, JPG/PNG/WebP/PDF, 8 MB each; LPO and
  asset financing need one). Creates a PENDING loan through
  `startup_loan_request()`, so the website's rules apply (one open loan, the
  startup must be approved). 201 with `loan_id`.
- `startup_pay_loan`: `loan_id`, `amount`, `payment_method`, `reference`,
  `slip_base64`, `slip_name`. Saved PENDING for staff, like the website. 201
  with `payment_id`, `amount`, `pending_total`.
- `startup_update_contact`: `phone`, `email`, `company_location`, `district`
  only (the email is also the sign-in email, so it must be free).

### ESOs (role 7)

The ESO is `esos.user_id` = the token's user, and must be active.

- `eso_get`: `data.eso.name`, `startups` (only `startups.eso_id` = this ESO):
  id, company_name, ceo_name, phone, location, district, sector, status,
  review_note (rejected only), registered_on. **No loan, repayment or balance
  information**: the startups have not consented to share it.
  Also `document_types`, `districts`, `password_min_length`.
- `eso_add_startup`: the website form's fields (company_name, ceo_name,
  ceo_nin, tin, phone, email, company_location, district, sector,
  registration_number, year_started, employees, description, bank_name,
  account_name, account_number, bank_branch, username, password,
  password_confirm) and `documents: {startup_national_id: {file_base64,
  file_name}, startup_authority: {...}, startup_tin?, startup_ursb?}`.
  Creates the startup and its login waiting for approval through
  `startup_application_create(..., 'eso', esoId)`. 422 errors are keyed by
  field, and `doc_<type>` for documents. 201 with `startup_id`.

Files sent as base64 go through `includes/upload_files.php`, which checks the
size and real type and then hands them to the website's own storage code.

### `change_password` (new, any role)

`current_password`, `new_password`, `confirm_password`. Changes the signed-in
account's own password: the current one must be right, the new one at least
8 characters (`PASSWORD_MIN_LENGTH`, at most 72) and different. 422 errors are
keyed by those field names. After 5 wrong current passwords in 15 minutes the
action answers 429 for that account, even with the right password, so a
stolen token cannot be used to guess it. Tokens already issued stay valid
until they expire.

### `add_client` (self-registration, no sign-in; changed)

Also routed as `register_client` and `register`; used by the existing app's
sign-up and the Flutter app's. Stricter checks, each a 422 with an `errors`
map keyed by field:

- the password must be 8 to 72 characters (`PASSWORD_MIN_LENGTH`) and is no
  longer trimmed, so the password signs in exactly as typed (before, a
  password with a space at either end could never sign in). The existing
  app asks for 6, and shows the server's message for 6 or 7;
- the NIN must be 14 letters and digits; spaces are removed and letters made
  upper case before it is checked and stored;
- a date of birth, when sent, must be a real date for someone aged 18 to 100;
- every photo is checked before any is saved, so a refused request leaves no
  files in `uploads/`.

Duplicate username, email, phone or NIN is still 409.

The National ID photos (`id_front`, `id_back`) and the selfie (`image_url`)
are saved in `storage/signup/`, which the web server never serves
(`storage/.htaccess`). The database keeps `storage/signup/<file>`, and web
pages link to it through `/file.php`, which shows the photo only to a
signed-in administrator, a loan officer who may open that client, or the
member it belongs to (`includes/private_uploads.php`). Business photos and
the licence stay in `uploads/`; photos saved before this change stay where
they are. The existing app shows the default avatar for new members'
selfies, as it loads them from a public URL.

At most 3 attempts a day per phone number and 30 an hour per IP address
reach the duplicate checks and saving; more get 429 (the phone limit with
an `errors.phone` message). Attempts are kept two days in
`signup_attempts`, created on first use. Change the limits with
`SIGNUP_LIMIT_PER_PHONE_DAY` and `SIGNUP_LIMIT_PER_IP_HOUR` in `.env`.

## Database

New tables `outreach_plans`, `outreach_plan_items` and `travel_logs` are
created on first use (`includes/outreach.php`), and `password_change_fails`
by `includes/password_change.php`, and `signup_attempts` by `add_client`. The same DDL with a rollback
is in `admin/outreach-travel.sql`. No existing table is altered.

## Verification

`tests/outreach_api_test.php` runs 53 checks against a running copy of the
API and a disposable database: each audience's access boundaries, ownership,
validation, duplicate plans and idempotent trips. See the header of the file
for how to run it.

`tests/register_test.php` runs 41 checks on `add_client`: each refusal, that
refusals leave no account or files, that the new account signs in with
its password as typed, that ID photos and the selfie are only shown through
the viewer to those allowed, and both sign-up limits.

`tests/client_contact_test.php` runs 16 checks on `update_client_contact`
in the same way, after the outreach test has created its fixtures.

## Staff members who borrow (role 4 with a `members` row)

They use the client actions. The rules are the website's: `staff_loan_request()`
in `includes/staff_business_loans.php`. One salary loan and one business loan
may be open at the same time.

- `get_client`: details come from `members`. Adds `account_type` (`staff`;
  `client` for everyone else), `open_loans`, `can_apply`, and `loan_kind` and
  `loan_purpose` of the loan shown. That loan is the one to repay first, then
  an application, then the latest finished loan.
- `get_loans`: each loan has `loan_kind` (`Salary loan` or `Business loan`;
  empty for clients) and `loan_purpose`.
- `get_loan_terms`: adds `staff`: `kinds` (`purpose`, `label`, `open`, `limit`,
  `products`), the saved `business` details, the lists `business_types`,
  `business_periods` and `business_sales`, and `phone`, `bank_name`,
  `bank_account`. `limit` is for salary loans. For a business loan it
  is always 0: the `maximum_amount` of the chosen product is the limit (0 = none).
- `request_loan`: also needs `loan_purpose` (`salary` or `business`) and
  `loan_method` (`Mobile Money` with `phone`, or `Bank Transfer` with
  `bank_name` and `bank_account`); a business loan needs `business_name`,
  `business_type`, `business_location`, `business_period`,
  `business_sales_last` and `business_sales_prev`. Without `loan_purpose` (an
  older app) the answer is **422**, asking them to update the app.

Deploy the website before releasing an app version that uses these.

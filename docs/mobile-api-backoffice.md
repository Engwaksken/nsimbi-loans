# Mobile API: back office (admins and accountants)

Applies to `api.php` (actions in `backoffice_api.php`). Calls are
`POST {base}api.php` with a JSON body holding `action`, and
`Authorization: Bearer <token>` from `login`. Answers are
`{"status": "success"|"error", "message": "...", "data": {...}}`. Unlike the
other actions, numbers that are text (phones, references) stay strings.

Each action calls the same functions as the website, so the rules, audit
trail, notices and emails are the same whichever one is used:

| Job | Who | Shared code |
|---|---|---|
| `review_loans` | admins (1) | `includes/loan_review.php` |
| `edit_loans` | admins (1) | `includes/loan_edit.php` |
| `review_topups` | admins (1) | `includes/topup_review.php` |
| `disburse` | accountants (6), admins, Esther Kayondo (2) | `includes/loan_disbursement.php` |
| `payment_slips` | accountants, admins | `includes/payment_slips.php` |
| `check_payouts` | accountants, admins, Esther Kayondo | `includes/payout_check.php` |
| `correct_payouts` | as `disburse` | `includes/payout_date.php` |
| `yo_payouts` | as `disburse`, once Yo! Payments is switched on | `includes/yo_payments.php` |

Who may do which job is `includes/roles.php`. Any other account gets **403**.

## Actions

| Action | Job | Body | Data |
|---|---|---|---|
| `bo_summary` | any of the above | | `caps` (job => bool), `counts` (`pending_loans`, `loans_to_edit`, `pending_topups`, `to_disburse`, `payment_slips`, `payouts_to_check`) |
| `bo_pending_loans` | `review_loans` | | `loans` (PENDING and INFO_PROVIDED, oldest first, max 200), `officers`. Each loan has `repayment_record`: how the client has repaid before, as on the website: `level` (`late`, `was_late`, `good`, `new`), `label`, `text`; null when it can't be read. Staff loans also have `loan_purpose` (`salary` or `business`) and, for a business loan, `business` (list of `label`, `value`); `loan_limit` is the limit for that kind of loan. `other_open_loans` lists the person's other open loans, also on another account with the same NIN or phone; empty when none |
| `bo_review_loan` | `review_loans` | `loan_id`, `decision` (`approve`, `reject`, `request_info`, `delete`), `comments`; approve: `offer_choice` (`requested`, `system`, `custom`), `custom_amount`, `nin_verified`, `nin_reference`; reject: `reason`; request_info: `info_details`, `officer_id` | `loan_id` |
| `bo_editable_loans` | `edit_loans` | | `loans` (not yet paid out: PENDING, INFO_REQUESTED, INFO_PROVIDED, OFFERED, APPROVED; newest first, max 200), each with `products` it may move to (empty for startups and organisations) and `makes_offer` (a change sends a client a new offer) |
| `bo_edit_loan` | `edit_loans` | `loan_id`, `amount`, `product_id` (0 keeps it), `reason`, `note` (sent with a new offer) | `status`, `offered` |
| `bo_pending_topups` | `review_topups` | | `topups` (PENDING and INFO_PROVIDED, oldest first), `officers` |
| `bo_review_topup` | `review_topups` | `topup_id`, `decision` (`approve`, `reject`, `request_info`), `comments`; reject: `reason`; request_info: `info_details`, `officer_id` | |
| `bo_disbursements` | `disburse` | | `loans` (APPROVED, with `applied_on`), `topups` (APPROVED, with `requested_on`), `methods`, `paid_on` (true: `bo_disburse` takes a date), `yo` (`enabled`, `mode`, `mode_label`); each loan and top-up has `yo` (null when Yo is off): `phone` (number to suggest), `payout` (latest Yo payout or null) |
| `bo_disburse` | `disburse` | `kind` (`loan` or `topup`), `id`, `method`, `reference` (optional), `notes`, `paid_on` (YYYY-MM-DD, optional: today), `entered_late` (true allows a date before the request) | |
| `bo_yo_send` | `disburse` | `kind` (`loan` or `topup`), `id`, `phone` | `payout_status`, `payout` |
| `bo_yo_check` | `disburse` | `payout_id` | `payout_status`, `payout` |
| `bo_payment_slips` | `payment_slips` | | `slips` (PENDING, oldest first) |
| `bo_payment_slip_file` | `payment_slips` | `payment_id` | `mime`, `base64` |
| `bo_review_slip` | `payment_slips` | `payment_id`, `decision` (`approve`, `reject`), `note` (needed to reject), `approved_amount` (optional) | `status` |
| `bo_payouts` | `check_payouts` | | `loans` (being repaid with no payout recorded), `methods`, `entered_late` (true: `bo_answer_payout` takes it) |
| `bo_answer_payout` | `check_payouts` | `loan_id`, `decision` (`confirm`: `date` YYYY-MM-DD, `method`, `reference`, `notes`, `entered_late`; `move_back`: `reason`) | `loan_id` |
| `bo_paid_out` | `correct_payouts` | `q` (optional: loan no., name, business, email or phone) | `loans`, `topups` (latest 50 of each): `id`, `loan_id`, `borrower`, `client_type`, `amount`, `paid_on`, `requested_on`, `due_on`, `can_move_due` |
| `bo_correct_payout_date` | `correct_payouts` | `kind` (`loan` or `topup`), `id`, `date`, `was` (the `paid_on` it was opened with), `reason`, `entered_late`, `move_due` (loans, admins only) | `id` |

Refusals: **422** for missing or invalid input, **409** when the record is no
longer in the state the action needs (already decided, paid out, NIN not
checked, outside the product's limits), **500** when saving failed.

Customer loans become an offer the client accepts or rejects; staff, startup
and organisation loans are approved straight to payout. An offer needs the
client's NIN checked once: send `nin_verified: true` (and the reference) the
first time.

## Yo! Payments payouts

When an admin switches on Yo! Payments on the website (System > Yo! Payments),
approved loans and top-ups can be paid to the borrower's mobile money from the
app as well as from Loans > Yo Payments. `caps.yo_payouts` says whether to
offer it; `bo_disbursements` gives each row's `yo.phone` and latest
`yo.payout`.

- **Send** (`bo_yo_send`): show the borrower, amount (`net_payout` for a loan,
  `amount` for a top-up: top-ups have no fee) and an editable number, and ask
  to confirm. Any Uganda mobile number works (0772123456, +256772123456).
  Disable the button until the answer comes back: Yo can take up to about
  90 seconds.
- **Answer**: `payout_status` is `SUCCEEDED` (paid and recorded as paid out:
  the loan is now OUTSTANDING, or the top-up added to its loan), `PENDING` or
  `UNKNOWN` (not settled yet), or `FAILED` (Yo's reason is in `message`; Send
  can be used again). Show `message` in every case.
- **In progress** (`payout.active` true: `SENDING`, `PENDING` or `UNKNOWN`):
  show Check status (`bo_yo_check` with `payout.id`) instead of Send. Send and
  `bo_disburse` both answer **409** for that loan or top-up until it settles,
  so it can never be paid twice.
- `yo.mode` `sandbox` is Yo's test account: no real money moves, but a
  confirmed payout still marks the loan paid out. Show `mode_label`.

`payout`: `id`, `status`, `status_label`, `active`, `phone` (2567XXXXXXXX),
`amount`, `message`, `yo_reference`, `sent_at`.

**409** also when Yo is off, the number is not a Uganda mobile number, or a
top-up would go over the client's loan limit (checked before any money is sent).

Test: `tests/backoffice_api_test.php` (the payouts themselves:
`tests/yo_payments_test.php`).

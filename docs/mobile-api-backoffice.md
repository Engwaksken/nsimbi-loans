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

Who may do which job is `includes/roles.php`. Any other account gets **403**.

## Actions

| Action | Job | Body | Data |
|---|---|---|---|
| `bo_summary` | any of the above | | `caps` (job => bool), `counts` (`pending_loans`, `loans_to_edit`, `pending_topups`, `to_disburse`, `payment_slips`, `payouts_to_check`) |
| `bo_pending_loans` | `review_loans` | | `loans` (PENDING and INFO_PROVIDED, oldest first, max 200), `officers` |
| `bo_review_loan` | `review_loans` | `loan_id`, `decision` (`approve`, `reject`, `request_info`, `delete`), `comments`; approve: `offer_choice` (`requested`, `system`, `custom`), `custom_amount`, `nin_verified`, `nin_reference`; reject: `reason`; request_info: `info_details`, `officer_id` | `loan_id` |
| `bo_editable_loans` | `edit_loans` | | `loans` (not yet paid out: PENDING, INFO_REQUESTED, INFO_PROVIDED, OFFERED, APPROVED; newest first, max 200), each with `products` it may move to (empty for startups and organisations) and `makes_offer` (a change sends a client a new offer) |
| `bo_edit_loan` | `edit_loans` | `loan_id`, `amount`, `product_id` (0 keeps it), `reason`, `note` (sent with a new offer) | `status`, `offered` |
| `bo_pending_topups` | `review_topups` | | `topups` (PENDING and INFO_PROVIDED, oldest first), `officers` |
| `bo_review_topup` | `review_topups` | `topup_id`, `decision` (`approve`, `reject`, `request_info`), `comments`; reject: `reason`; request_info: `info_details`, `officer_id` | |
| `bo_disbursements` | `disburse` | | `loans` (APPROVED), `topups` (APPROVED), `methods` |
| `bo_disburse` | `disburse` | `kind` (`loan` or `topup`), `id`, `method`, `reference` (optional), `notes` | |
| `bo_payment_slips` | `payment_slips` | | `slips` (PENDING, oldest first) |
| `bo_payment_slip_file` | `payment_slips` | `payment_id` | `mime`, `base64` |
| `bo_review_slip` | `payment_slips` | `payment_id`, `decision` (`approve`, `reject`), `note` (needed to reject), `approved_amount` (optional) | `status` |
| `bo_payouts` | `check_payouts` | | `loans` (being repaid with no payout recorded), `methods` |
| `bo_answer_payout` | `check_payouts` | `loan_id`, `decision` (`confirm`: `date` YYYY-MM-DD, `method`, `reference`, `notes`; `move_back`: `reason`) | `loan_id` |

Refusals: **422** for missing or invalid input, **409** when the record is no
longer in the state the action needs (already decided, paid out, NIN not
checked, outside the product's limits), **500** when saving failed.

Customer loans become an offer the client accepts or rejects; staff, startup
and organisation loans are approved straight to payout. An offer needs the
client's NIN checked once: send `nin_verified: true` (and the reference) the
first time.

Test: `tests/backoffice_api_test.php`.

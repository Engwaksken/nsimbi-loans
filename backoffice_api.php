<?php
declare(strict_types=1);

/**
 * Mobile API actions for back-office staff (loaded from api.php).
 * Expects requireAuth() to exist.
 *
 * - Loan reviews, editing unpaid loans and top-up reviews: admins (role 1).
 * - Disbursing loans and top-ups: accountants, admins and Esther Kayondo
 *   (role_can_disburse in includes/roles.php).
 * - Payment slips: accountants and admins.
 * - Payouts to Check, and correcting the date of a recorded payout: as disbursing.
 * - Yo! Payments payouts to mobile money: as disbursing, once Yo is switched
 *   on (System > Yo! Payments on the website).
 *
 * Every action calls the same functions as the website, so the rules,
 * audit trail and emails are the same whichever one is used. The contract
 * is in docs/mobile-api-backoffice.md.
 */

require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/includes/loan_review.php';
require_once __DIR__ . '/includes/loan_edit.php';
require_once __DIR__ . '/includes/topup_review.php';
require_once __DIR__ . '/includes/loan_disbursement.php';
require_once __DIR__ . '/includes/payout_check.php';
require_once __DIR__ . '/includes/yo_payments.php';
require_once __DIR__ . '/includes/officer_assignment.php';
require_once __DIR__ . '/includes/client_documents.php';
require_once __DIR__ . '/includes/loan_repayments.php';
require_once __DIR__ . '/includes/staff_business_loans.php';

/** Roles that may sign in to the back-office screens (each action checks its own job). */
const BO_ROLES = [1, 2, 6];

/**
 * Like respond(), without JSON_NUMERIC_CHECK: phone numbers and references
 * such as 0772000111 must stay text.
 */
function bo_respond(array $data, int $code = 200): never
{
    http_response_code($code);
    $data['success'] ??= $code >= 200 && $code < 300 && ($data['status'] ?? '') !== 'error';
    $data['status'] ??= $data['success'] ? 'success' : 'error';
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function bo_error(string $message, int $code = 422): never
{
    bo_respond(['status' => 'error', 'message' => $message, 'data' => null], $code);
}

/** What this account may do in the back office. */
function bo_caps(mysqli $conn, int $role, int $userId): array
{
    return [
        'review_loans' => $role === 1,
        'edit_loans' => $role === 1,
        'review_topups' => $role === 1,
        'disburse' => role_can_disburse($conn, $role, $userId),
        'yo_payouts' => role_can_disburse($conn, $role, $userId) && yo_enabled($conn),
        'payment_slips' => role_does_accountant_work($role),
        'check_payouts' => role_can_check_payouts($conn, $role, $userId),
        'correct_payouts' => role_can_disburse($conn, $role, $userId),
    ];
}

/**
 * The signed-in staff member, refused (403) unless they may do $job.
 *
 * @return array{0: int, 1: int, 2: array} user id, role, caps
 */
function bo_user(mysqli $conn, ?string $job = null): array
{
    $user = requireAuth(BO_ROLES);
    $userId = (int)$user['sub'];
    $role = (int)$user['role'];
    $caps = bo_caps($conn, $role, $userId);
    if ($job !== null ? empty($caps[$job]) : !in_array(true, $caps, true)) {
        bo_error('This account cannot use this feature.', 403);
    }
    return [$userId, $role, $caps];
}

function bo_text(array $input, string $key, int $max = 4000): string
{
    $v = $input[$key] ?? '';
    return is_scalar($v) ? mb_substr(trim((string)$v), 0, $max, 'UTF-8') : '';
}

function bo_date(?string $value): string
{
    $ts = $value ? strtotime($value) : false;
    return $ts && $ts > 0 ? date('Y-m-d', $ts) : '';
}

/** Borrower name, kind and phone for a loan row. */
function bo_borrower(mysqli $conn, array $loan): array
{
    $b = loan_borrower($conn, $loan);
    $type = (int)($loan['organisation_id'] ?? 0) > 0 ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
    return ['name' => $b['name'], 'type' => $type, 'phone' => trim((string)($loan['phone'] ?? ''))];
}

/** Counts for the home screen, and what this account may do. */
function bo_summary(mysqli $conn): void
{
    [, , $caps] = bo_user($conn);
    $count = static function (string $sql) use ($conn): int {
        try {
            $r = $conn->query($sql);
            return $r ? (int)($r->fetch_row()[0] ?? 0) : 0;
        } catch (Throwable $e) {
            error_log('bo_summary: ' . $e->getMessage());
            return 0;
        }
    };
    $hasTopups = $conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0;
    bo_respond(['status' => 'success', 'data' => [
        'caps' => $caps,
        'counts' => [
            'pending_loans' => $caps['review_loans']
                ? $count("SELECT COUNT(*) FROM loan WHERE UPPER(TRIM(COALESCE(status, ''))) IN ('PENDING','INFO_PROVIDED')") : 0,
            'loans_to_edit' => $caps['edit_loans']
                ? $count("SELECT COUNT(*) FROM loan WHERE UPPER(TRIM(COALESCE(status, ''))) IN ('" . implode("','", LOAN_EDITABLE_STATUSES) . "')") : 0,
            'pending_topups' => $caps['review_topups'] && $hasTopups
                ? $count("SELECT COUNT(*) FROM loan_topup_requests WHERE status IN ('PENDING','INFO_PROVIDED')") : 0,
            'to_disburse' => $caps['disburse']
                ? $count("SELECT COUNT(*) FROM loan WHERE status = 'APPROVED'")
                    + ($hasTopups ? $count("SELECT COUNT(*) FROM loan_topup_requests WHERE status = 'APPROVED'") : 0) : 0,
            'payment_slips' => $caps['payment_slips'] ? payment_slip_pending_count($conn) : 0,
            'payouts_to_check' => $caps['check_payouts'] ? payout_unrecorded_count($conn) : 0,
        ],
    ]]);
}

/* ------------------------------------------------------------------ */
/* Loan reviews (admins)                                               */
/* ------------------------------------------------------------------ */

function bo_pending_loans(mysqli $conn): void
{
    bo_user($conn, 'review_loans');
    loan_offers_ensure_schema($conn);
    staff_business_ensure_schema($conn);
    loan_info_ensure_schema($conn);
    $rows = $conn->query("
        SELECT * FROM loan
        WHERE UPPER(TRIM(COALESCE(status, ''))) IN ('PENDING','INFO_PROVIDED')
        ORDER BY id ASC
        LIMIT 200
    ")->fetch_all(MYSQLI_ASSOC);

    $products = [];
    $loans = [];
    foreach ($rows as $loan) {
        $b = bo_borrower($conn, $loan);
        $productId = (int)($loan['loan_product_id'] ?? 0);
        if ($productId > 0 && !array_key_exists($productId, $products)) {
            $products[$productId] = loan_product_get($conn, $productId);
        }
        $product = $products[$productId] ?? null;
        $limit = 0.0;
        $ninVerified = true;
        if ($b['type'] === 'customer') {
            $s = $conn->prepare('SELECT loan_limit, nin, nin_verified_at, phone FROM customers WHERE user_id = ? LIMIT 1');
            $clientId = (int)$loan['client_id'];
            $s->bind_param('i', $clientId);
            $s->execute();
            $c = $s->get_result()->fetch_assoc() ?: [];
            $s->close();
            $limit = (float)($c['loan_limit'] ?? 0);
            $ninVerified = !empty($c['nin_verified_at']);
            if ($b['phone'] === '') {
                $b['phone'] = trim((string)($c['phone'] ?? ''));
            }
            $nin = trim((string)($c['nin'] ?? ''));
        }
        // Staff: a salary loan is limited by net salary, a business loan by its loan product (0 = no maximum).
        $purpose = '';
        $business = [];
        $otherLoans = '';
        if ($b['type'] === 'member') {
            $clientId = (int)$loan['client_id'];
            $purpose = staff_loan_purpose($loan['loan_purpose'] ?? '');
            $limit = staff_loan_limit($conn, $clientId, $loan);
            if ($purpose === 'business') {
                $details = staff_business_details($conn, $clientId);
                foreach (STAFF_BUSINESS_FIELDS as $field => $label) {
                    $business[] = ['label' => $label, 'value' => $details[$field]];
                }
            }
            $s = $conn->prepare('SELECT nin, phone FROM members WHERE user_id = ? LIMIT 1');
            $s->bind_param('i', $clientId);
            $s->execute();
            $c = $s->get_result()->fetch_assoc() ?: [];
            $s->close();
        }
        if (in_array($b['type'], ['customer', 'member'], true)) {
            $otherLoans = person_other_loans_text($conn, (int)$loan['client_id'], $c['nin'] ?? '', $c['phone'] ?? '', (int)$loan['id']);
        }
        $record = repayment_record_for_loan($conn, $loan);
        $requested = (float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0);
        $system = (float)($loan['system_amount'] ?? 0) ?: $limit;
        $loans[] = [
            'id' => (int)$loan['id'],
            'borrower' => $b['name'],
            'client_type' => $b['type'],
            // Staff loans: 'salary' or 'business'; '' for everyone else.
            'loan_purpose' => $purpose,
            'business' => $business,
            // Other open loans of the same person (same account, NIN or phone); '' when none.
            'other_open_loans' => $otherLoans,
            'phone' => $b['phone'],
            'status' => strtoupper(trim((string)$loan['status'])),
            'applied_on' => bo_date($loan['datetime'] ?? null),
            'amount' => (float)($loan['amount'] ?? 0),
            'requested_amount' => $requested,
            'system_amount' => $system,
            'loan_limit' => $limit,
            'term' => loan_term_label(max(1, (int)($loan['loan_period'] ?? 1)), loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'))),
            'product' => (string)($product['name'] ?? ''),
            'min_amount' => LOAN_STAFF_MINIMUM_AMOUNT,
            'max_amount' => 0.0, // admins may go above the product maximum
            'reason' => trim((string)($loan['notes'] ?? '')),
            'expected_impact' => trim((string)($loan['expected_impact'] ?? '')),
            // 'yes', 'no' or '' (applied before the question was asked).
            'has_existing_loans' => strtolower(trim((string)($loan['has_existing_loans'] ?? ''))),
            'existing_loans_details' => trim((string)($loan['existing_loans_details'] ?? '')),
            'info_status' => (string)($loan['info_request_status'] ?? ''),
            'info_request' => trim((string)($loan['info_request_details'] ?? '')),
            'info_response' => trim((string)($loan['info_client_response'] ?? '')),
            // Customer offers need the NIN checked once per client.
            'makes_offer' => $b['type'] === 'customer',
            'nin' => $nin ?? '',
            'nin_verified' => $ninVerified,
            // How the client has repaid before; null when it can't be read.
            'repayment_record' => $record === null ? null : [
                'level' => $record['level'],
                'label' => repayment_record_badge($record)[0],
                'text' => repayment_record_text($record),
            ],
        ];
        unset($nin);
    }
    $officers = [];
    foreach (officer_list($conn) as $id => $name) {
        $officers[] = ['id' => $id, 'name' => $name];
    }
    bo_respond(['status' => 'success', 'data' => ['loans' => $loans, 'officers' => $officers]]);
}

function bo_review_loan(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'review_loans');
    $loanId = (int)($input['loan_id'] ?? 0);
    $r = loan_review_apply($conn, $userId, $role, bo_text($input, 'decision', 30), [$loanId], [
        'comments' => bo_text($input, 'comments'),
        'reason' => bo_text($input, 'reason'),
        'info_details' => bo_text($input, 'info_details'),
        'officer_id' => (int)($input['officer_id'] ?? 0),
        'offer_choice' => bo_text($input, 'offer_choice', 20),
        'custom_amount' => bo_text($input, 'custom_amount', 30),
        'nin_verified' => !empty($input['nin_verified']),
        'nin_reference' => bo_text($input, 'nin_reference', 100),
    ]);
    if ($r['error'] !== '') {
        bo_error($r['error']);
    }
    if ($r['success'] !== 1) {
        // One loan: say why it was not processed.
        $why = $r['errors'] ? preg_replace('/^#\d+ \((.*)\)$/s', '$1', $r['errors'][0]) : 'This loan is no longer waiting for review.';
        if ($r['failed'] > 0) {
            bo_error('The loan could not be saved. Please try again.', 500);
        }
        bo_error((string)$why, 409);
    }
    $done = [
        'approve' => 'Loan #' . $loanId . ' approved.',
        'reject' => 'Loan #' . $loanId . ' rejected. The client has been told why.',
        'request_info' => 'Information requested for loan #' . $loanId . '.',
        'delete' => 'Loan #' . $loanId . ' deleted.',
    ];
    bo_respond(['status' => 'success', 'message' => $done[bo_text($input, 'decision', 30)] ?? 'Saved.', 'data' => ['loan_id' => $loanId]]);
}

/* ------------------------------------------------------------------ */
/* Editing unpaid loans (admins)                                       */
/* ------------------------------------------------------------------ */

/** The loan products a borrower may be moved to, for the app's list. */
function bo_product_rows(array $products): array
{
    return array_map(static fn(array $p): array => [
        'id' => (int)$p['id'],
        'name' => (string)$p['name'],
        'min_amount' => LOAN_STAFF_MINIMUM_AMOUNT,
        'max_amount' => 0.0,
        'term' => loan_term_label((int)$p['period'], (string)$p['period_unit']),
    ], array_values($products));
}

function bo_editable_loans(mysqli $conn): void
{
    bo_user($conn, 'edit_loans');
    loan_offers_ensure_schema($conn);
    staff_business_ensure_schema($conn);
    $rows = $conn->query("SELECT * FROM loan WHERE UPPER(TRIM(COALESCE(status, ''))) IN ('" . implode("','", LOAN_EDITABLE_STATUSES) . "')
        ORDER BY id DESC LIMIT 200")->fetch_all(MYSQLI_ASSOC);
    $byCategory = [];
    $loans = [];
    foreach ($rows as $loan) {
        $b = bo_borrower($conn, $loan);
        $category = loan_edit_category($conn, $loan);
        if ($category !== null && !array_key_exists($category, $byCategory)) {
            $byCategory[$category] = bo_product_rows(loan_products_for_client($conn, $category));
        }
        $productId = (int)($loan['loan_product_id'] ?? 0);
        $loans[] = [
            'id' => (int)$loan['id'],
            'borrower' => $b['name'],
            'client_type' => $b['type'],
            'loan_purpose' => $b['type'] === 'member' ? staff_loan_purpose($loan['loan_purpose'] ?? '') : '',
            'phone' => $b['phone'],
            'status' => strtoupper(trim((string)$loan['status'])),
            'amount' => (float)($loan['amount'] ?? 0),
            'requested_amount' => (float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0),
            'term' => loan_term_label(max(1, (int)($loan['loan_period'] ?? 1)), loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'))),
            'product_id' => $productId,
            'product' => $productId > 0 ? (string)(loan_product_get($conn, $productId)['name'] ?? '') : '',
            'reason' => trim((string)($loan['notes'] ?? '')),
            'applied_on' => bo_date($loan['datetime'] ?? null),
            // Customers get a new offer to accept when an offered or approved loan changes.
            'makes_offer' => $b['type'] === 'customer' && in_array(strtoupper(trim((string)$loan['status'])), ['OFFERED', 'APPROVED'], true),
            'products' => $category === null ? [] : $byCategory[$category],
        ];
    }
    bo_respond(['status' => 'success', 'data' => ['loans' => $loans]]);
}

function bo_edit_loan(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'edit_loans');
    try {
        $r = loan_edit_apply(
            $conn,
            $userId,
            $role,
            (int)($input['loan_id'] ?? 0),
            (float)preg_replace('/[^0-9.]/', '', bo_text($input, 'amount', 30)),
            (int)($input['product_id'] ?? 0),
            bo_text($input, 'reason', 5000),
            bo_text($input, 'note', 1000)
        );
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_edit_loan: ' . $e->getMessage());
        bo_error('Could not save the changes. Please try again.', 500);
    }
    bo_respond(['status' => 'success', 'message' => $r['message'], 'data' => ['status' => $r['status'], 'offered' => $r['offered']]]);
}

/* ------------------------------------------------------------------ */
/* Top-up reviews (admins)                                             */
/* ------------------------------------------------------------------ */

function bo_pending_topups(mysqli $conn): void
{
    bo_user($conn, 'review_topups');
    $topups = [];
    if ($conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0) {
        $rows = $conn->query("
            SELECT t.*, l.client_type AS loan_client_type, l.organisation_id, l.phone, l.amount AS current_amount,
                   l.loan_balance AS current_balance, l.due_date AS current_due_date
            FROM loan_topup_requests t
            INNER JOIN loan l ON l.id = t.loan_id
            WHERE t.status IN ('PENDING','INFO_PROVIDED')
            ORDER BY t.id ASC
            LIMIT 200
        ")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $t) {
            $b = bo_borrower($conn, [
                'client_id' => $t['client_id'],
                'client_type' => $t['loan_client_type'] ?: $t['client_type'],
                'organisation_id' => $t['organisation_id'],
                'phone' => $t['phone'],
            ]);
            $topups[] = [
                'id' => (int)$t['id'],
                'loan_id' => (int)$t['loan_id'],
                'borrower' => $b['name'],
                'client_type' => $b['type'],
                'phone' => $b['phone'],
                'status' => (string)$t['status'],
                'amount' => (float)$t['amount'],
                'months' => (int)($t['loan_period'] ?? 0),
                'current_amount' => (float)$t['current_amount'],
                'current_balance' => (float)$t['current_balance'],
                'due_date' => bo_date($t['current_due_date'] ?? null),
                'requested_on' => bo_date($t['created_at'] ?? null),
                'notes' => trim((string)($t['request_notes'] ?? '')),
                'info_request' => trim((string)($t['info_request_details'] ?? '')),
                'officer_response' => trim((string)($t['officer_response'] ?? '')),
            ];
        }
    }
    $officers = [];
    foreach (officer_list($conn) as $id => $name) {
        $officers[] = ['id' => $id, 'name' => $name];
    }
    bo_respond(['status' => 'success', 'data' => ['topups' => $topups, 'officers' => $officers]]);
}

function bo_review_topup(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'review_topups');
    try {
        $message = topup_review_apply($conn, $userId, $role, (int)($input['topup_id'] ?? 0), bo_text($input, 'decision', 20), [
            'comments' => bo_text($input, 'comments'),
            'reason' => bo_text($input, 'reason'),
            'info_details' => bo_text($input, 'info_details'),
            'officer_id' => (int)($input['officer_id'] ?? 0),
        ]);
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_review_topup: ' . $e->getMessage());
        bo_error('The top-up request could not be saved. Please try again.', 500);
    }
    bo_respond(['status' => 'success', 'message' => $message . '.', 'data' => null]);
}

/* ------------------------------------------------------------------ */
/* Disbursements (accountants, admins, Esther)                         */
/* ------------------------------------------------------------------ */

function bo_disbursements(mysqli $conn): void
{
    bo_user($conn, 'disburse');
    loan_offers_ensure_schema($conn);
    $yoOn = yo_enabled($conn);
    $loanRows = $conn->query("SELECT * FROM loan WHERE status = 'APPROVED' ORDER BY id ASC LIMIT 200")->fetch_all(MYSQLI_ASSOC);
    $yoLatest = $yoOn ? yo_latest_payouts($conn, array_column($loanRows, 'id')) : [];
    $loans = [];
    foreach ($loanRows as $loan) {
        $b = bo_borrower($conn, $loan);
        $amount = (float)($loan['amount'] ?? 0);
        $fee = $loan['processing_fee'] !== null ? (float)$loan['processing_fee'] : 0.0;
        $loans[] = [
            'id' => (int)$loan['id'],
            'borrower' => $b['name'],
            'client_type' => $b['type'],
            'phone' => $b['phone'],
            'amount' => $amount,
            'processing_fee' => $fee,
            'net_payout' => $loan['net_disbursement'] !== null ? (float)$loan['net_disbursement'] : max(0.0, $amount - $fee),
            'term' => loan_term_label(max(1, (int)($loan['loan_period'] ?? 1)), loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'))),
            'pay_to' => trim(implode(' ', array_filter([
                (string)($loan['loan_method'] ?? ''), (string)($loan['bank_name'] ?? ''), (string)($loan['bank_account'] ?? ''),
            ]))),
            'approved_on' => bo_date($loan['offer_response_at'] ?? ($loan['updated_at'] ?? null)),
            'applied_on' => bo_date($loan['datetime'] ?? null),
            'yo' => $yoOn ? bo_yo_row($conn, $loan, $yoLatest[(int)$loan['id']] ?? null) : null,
        ];
    }
    $topups = [];
    if ($conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0) {
        $rows = $conn->query("
            SELECT t.*, l.client_type AS loan_client_type, l.organisation_id, l.loan_balance AS current_balance, l.phone
            FROM loan_topup_requests t
            INNER JOIN loan l ON l.id = t.loan_id
            WHERE t.status = 'APPROVED'
            ORDER BY t.id ASC
            LIMIT 200
        ")->fetch_all(MYSQLI_ASSOC);
        $yoTopups = $yoOn ? yo_latest_topup_payouts($conn, array_column($rows, 'id')) : [];
        foreach ($rows as $t) {
            $b = bo_borrower($conn, [
                'client_id' => $t['client_id'],
                'client_type' => $t['loan_client_type'] ?: $t['client_type'],
                'organisation_id' => $t['organisation_id'],
                'phone' => $t['phone'],
            ]);
            $topups[] = [
                'id' => (int)$t['id'],
                'loan_id' => (int)$t['loan_id'],
                'borrower' => $b['name'],
                'client_type' => $b['type'],
                'phone' => $b['phone'],
                'amount' => (float)$t['amount'],
                'months' => (int)$t['loan_period'],
                'requested_on' => bo_date($t['created_at'] ?? null),
                'current_balance' => (float)$t['current_balance'],
                'yo' => $yoOn ? bo_yo_row($conn, [
                    'id' => $t['loan_id'], 'client_id' => $t['client_id'], 'client_type' => $t['loan_client_type'] ?: $t['client_type'],
                    'organisation_id' => $t['organisation_id'], 'phone' => $t['phone'],
                ], $yoTopups[(int)$t['id']] ?? null) : null,
            ];
        }
    }
    bo_respond(['status' => 'success', 'data' => [
        'loans' => $loans,
        'topups' => $topups,
        'methods' => array_map(static fn($k, $v) => ['code' => $k, 'label' => $v], array_keys(DISBURSEMENT_METHODS), DISBURSEMENT_METHODS),
        'yo' => bo_yo_state($conn),
        // bo_disburse takes paid_on and entered_late; the app asks for the date only then.
        'paid_on' => true,
    ]]);
}

/* ------------------------------------------------------------------ */
/* Yo! Payments payouts (as disbursing, once Yo is switched on)        */
/* ------------------------------------------------------------------ */

function bo_yo_state(mysqli $conn): array
{
    $mode = yo_settings($conn)['mode'];
    return ['enabled' => yo_enabled($conn), 'mode' => $mode, 'mode_label' => YO_MODE_LABELS[$mode]];
}

/** The number to pay and the latest Yo payout, for a row of bo_disbursements. */
function bo_yo_row(mysqli $conn, array $loan, ?array $payout): array
{
    return [
        // After a failed payout, suggest the number it was sent to.
        'phone' => $payout && $payout['status'] === 'FAILED' ? (string)$payout['phone'] : yo_loan_phone($conn, $loan),
        'payout' => $payout ? bo_yo_payout($payout) : null,
    ];
}

function bo_yo_payout(array $p): array
{
    return [
        'id' => (int)$p['id'],
        'status' => (string)$p['status'],
        'status_label' => YO_STATUS_LABELS[$p['status']] ?? (string)$p['status'],
        // In progress: the app shows Check status, not Send.
        'active' => in_array($p['status'], YO_ACTIVE_STATUSES, true),
        'phone' => (string)$p['phone'],
        'amount' => (float)$p['amount'],
        'message' => (string)($p['message'] ?? ''),
        'yo_reference' => (string)($p['yo_reference'] ?? ''),
        'sent_at' => (string)$p['created_at'],
    ];
}

/** Send a loan's or top-up's payout to mobile money through Yo. */
function bo_yo_send(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'disburse');
    $id = (int)($input['id'] ?? 0);
    $phone = bo_text($input, 'phone', 30);
    $topup = bo_text($input, 'kind', 10) === 'topup';
    @set_time_limit(150);
    try {
        $r = $topup
            ? yo_topup_payout_send($conn, $id, $phone, $userId, $role)
            : yo_payout_send($conn, $id, $phone, $userId, $role);
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_yo_send: ' . $e->getMessage());
        bo_error('The payout could not be started. Check the payout list before trying again.', 500);
    }
    $latest = $topup ? yo_latest_topup_payouts($conn, [$id]) : yo_latest_payouts($conn, [$id]);
    bo_respond(['status' => 'success', 'message' => $r['message'], 'data' => [
        'payout_status' => $r['status'],
        'payout' => isset($latest[$id]) ? bo_yo_payout($latest[$id]) : null,
    ]]);
}

/** Ask Yo where a payout stands; a confirmed one is recorded as paid out. */
function bo_yo_check(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'disburse');
    $payoutId = (int)($input['payout_id'] ?? 0);
    try {
        $r = yo_payout_check($conn, $payoutId, $userId, $role);
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_yo_check: ' . $e->getMessage());
        bo_error('The status could not be checked. Please try again.', 500);
    }
    $row = $conn->query('SELECT * FROM yo_payouts WHERE id = ' . $payoutId)->fetch_assoc();
    bo_respond(['status' => 'success', 'message' => $r['message'], 'data' => [
        'payout_status' => $r['status'],
        'payout' => $row ? bo_yo_payout($row) : null,
    ]]);
}

function bo_disburse(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'disburse');
    $method = bo_text($input, 'method', 30);
    $reference = bo_text($input, 'reference', 100);
    $notes = bo_text($input, 'notes', 2000);
    $paidOn = bo_text($input, 'paid_on', 10); // Y-m-d, '' for today
    $enteredLate = ($input['entered_late'] ?? false) === true;
    try {
        if (bo_text($input, 'kind', 10) === 'topup') {
            $r = loan_topup_disburse($conn, (int)($input['id'] ?? 0), $userId, $role, $method, $reference, $notes, false, $paidOn, $enteredLate);
            $message = 'Top-up #' . $r['topup_id'] . ' paid out and added to loan #' . $r['loan_id'] . '.';
        } else {
            $r = loan_disburse($conn, (int)($input['id'] ?? 0), $userId, $role, $method, $reference, $notes, false, $paidOn, $enteredLate);
            $message = 'Loan #' . $r['loan_id'] . ' paid out. Reference: ' . $r['reference'] . '.';
        }
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_disburse: ' . $e->getMessage());
        bo_error('The payout could not be saved. Please try again.', 500);
    }
    bo_respond(['status' => 'success', 'message' => $message, 'data' => $r]);
}

/* ------------------------------------------------------------------ */
/* Payment slips (accountants, admins)                                 */
/* ------------------------------------------------------------------ */

function bo_payment_slips(mysqli $conn): void
{
    bo_user($conn, 'payment_slips');
    payment_slips_ensure_schema($conn);
    $rows = $conn->query("
        SELECT p.id, p.loan_id, p.user_id, p.amount, p.datetime, p.payment_method, p.transaction_reference,
               p.slip_path, p.slip_mime, l.client_id, l.client_type, l.organisation_id, l.phone, l.loan_balance
        FROM payments p
        INNER JOIN loan l ON l.id = p.loan_id
        WHERE UPPER(p.status) = 'PENDING'
        ORDER BY p.id ASC
        LIMIT 200
    ")->fetch_all(MYSQLI_ASSOC);
    $slips = [];
    foreach ($rows as $p) {
        $b = bo_borrower($conn, $p);
        $slips[] = [
            'id' => (int)$p['id'],
            'loan_id' => (int)$p['loan_id'],
            'borrower' => $b['name'],
            'client_type' => $b['type'],
            'phone' => $b['phone'],
            'amount' => (float)$p['amount'],
            'loan_balance' => (float)$p['loan_balance'],
            'sent_on' => bo_date($p['datetime'] ?? null),
            'method' => PAYMENT_METHODS[(string)$p['payment_method']] ?? (string)$p['payment_method'],
            'reference' => (string)($p['transaction_reference'] ?? ''),
            'has_slip' => trim((string)($p['slip_path'] ?? '')) !== '',
        ];
    }
    bo_respond(['status' => 'success', 'data' => ['slips' => $slips]]);
}

/** The slip picture, base64 in JSON (the app has no web session to open the website's link). */
function bo_payment_slip_file(mysqli $conn, array $input): void
{
    bo_user($conn, 'payment_slips');
    payment_slips_ensure_schema($conn);
    $id = (int)($input['payment_id'] ?? 0);
    $stmt = $conn->prepare('SELECT slip_path, slip_mime FROM payments WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $path = $row && !empty($row['slip_path']) ? client_docs_file_path(['file_path' => (string)$row['slip_path']]) : null;
    if ($path === null) {
        bo_error('Slip not found.', 404);
    }
    bo_respond(['status' => 'success', 'data' => [
        'mime' => (string)$row['slip_mime'],
        'base64' => base64_encode((string)file_get_contents($path)),
    ]]);
}

function bo_review_slip(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'payment_slips');
    $raw = preg_replace('/[^0-9.]/', '', bo_text($input, 'approved_amount', 30));
    try {
        $r = payment_slip_review(
            $conn,
            (int)($input['payment_id'] ?? 0),
            $userId,
            $role,
            bo_text($input, 'decision', 10),
            bo_text($input, 'note', 500),
            $raw !== '' && is_numeric($raw) ? (float)$raw : null
        );
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_review_slip: ' . $e->getMessage());
        bo_error('The payment could not be saved. Please try again.', 500);
    }
    $message = $r['status'] === 'SUCCESSFUL'
        ? 'Payment approved. Loan #' . $r['loan_id'] . ' balance: ' . loan_money($r['new_balance']) . ($r['new_balance'] <= 0 ? ' (loan cleared).' : '.')
        : 'Payment rejected. The client has been told why.';
    bo_respond(['status' => 'success', 'message' => $message, 'data' => ['status' => $r['status']]]);
}

/* ------------------------------------------------------------------ */
/* Payouts to Check (accountants, admins, Esther)                      */
/* ------------------------------------------------------------------ */

function bo_payouts(mysqli $conn): void
{
    bo_user($conn, 'check_payouts');
    $loans = [];
    if (loan_table_has_column($conn, 'loan', 'disbursed_at')) {
        $rows = $conn->query('SELECT l.*, ' . payout_has_payment_sql() . ' AS has_payment, ' . payout_approved_sql() . ' AS approved_day
            FROM loan l WHERE ' . payout_unrecorded_sql() . ' ORDER BY l.id ASC LIMIT 200')->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $loan) {
            $b = bo_borrower($conn, $loan);
            $loans[] = [
                'id' => (int)$loan['id'],
                'borrower' => $b['name'],
                'client_type' => $b['type'],
                'phone' => $b['phone'],
                'amount' => (float)($loan['amount'] ?? 0),
                'balance' => (float)($loan['loan_balance'] ?? 0),
                'status' => strtoupper(trim((string)$loan['status'])),
                'approved_on' => (string)($loan['approved_day'] ?? ''),
                'applied_on' => bo_date($loan['datetime'] ?? null),
                // Loans with repayments cannot be moved back.
                'has_payment' => (bool)$loan['has_payment'],
            ];
        }
    }
    bo_respond(['status' => 'success', 'data' => [
        'loans' => $loans,
        'methods' => array_map(static fn($k, $v) => ['code' => $k, 'label' => $v], array_keys(PAYOUT_METHODS), PAYOUT_METHODS),
        'entered_late' => true, // bo_answer_payout takes entered_late
    ]]);
}

function bo_answer_payout(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'check_payouts');
    $loanId = (int)($input['loan_id'] ?? 0);
    try {
        if (bo_text($input, 'decision', 20) === 'confirm') {
            payout_confirm($conn, $loanId, $userId, $role, bo_text($input, 'date', 10), bo_text($input, 'method', 30),
                bo_text($input, 'reference', 60), bo_text($input, 'notes', 500), ($input['entered_late'] ?? false) === true);
            $message = 'Payout recorded for loan #' . $loanId . '.';
        } elseif (bo_text($input, 'decision', 20) === 'move_back') {
            payout_move_back($conn, $loanId, $userId, $role, bo_text($input, 'reason', 500));
            $message = 'Loan #' . $loanId . ' moved back to Approved - Pending Disbursement.';
        } else {
            bo_error('Unknown action.');
        }
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_answer_payout: ' . $e->getMessage());
        bo_error('The answer could not be saved. Please try again.', 500);
    }
    bo_respond(['status' => 'success', 'message' => $message, 'data' => ['loan_id' => $loanId]]);
}

/* ------------------------------------------------------------------ */
/* Correcting the date of a recorded payout (as disbursing)            */
/* ------------------------------------------------------------------ */

/** Paid-out loans and top-ups, latest first; q searches as on the website's Disbursement page. */
function bo_paid_out(mysqli $conn, array $input): void
{
    [, $role] = bo_user($conn, 'correct_payouts');
    $loans = $topups = [];
    if (loan_table_has_column($conn, 'loan', 'disbursed_at')) {
        [$match, $values] = payout_search_sql($conn, bo_text($input, 'q', 100));
        $rows = static function (string $sql) use ($conn, $values): array {
            $stmt = $conn->prepare($sql . ' LIMIT 50');
            if ($values) {
                $stmt->bind_param(str_repeat('s', count($values)), ...$values);
            }
            $stmt->execute();
            return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        };
        $row = static function (array $loan, array $own) use ($conn): array {
            $b = bo_borrower($conn, $loan);
            return $own + [
                'loan_id' => (int)$loan['id'],
                'borrower' => $b['name'],
                'client_type' => $b['type'],
                'due_on' => bo_date($loan['due_date'] ?? null),
            ];
        };
        $running = ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'DEFAULTED'];
        foreach ($rows("SELECT l.* FROM loan l WHERE UPPER(TRIM(l.status)) IN ('" . implode("','", PAYOUT_DATE_STATUSES) . "')
                AND l.disbursed_at IS NOT NULL AND {$match} ORDER BY l.disbursed_at DESC, l.id DESC") as $l) {
            $loans[] = $row($l, [
                'id' => (int)$l['id'],
                'amount' => (float)($l['amount'] ?? 0),
                'paid_on' => bo_date($l['disbursed_at']),
                'requested_on' => bo_date($l['datetime'] ?? null),
                // Due dates are changed by admins only, and not once the loan is cleared.
                'can_move_due' => $role === 1 && in_array(strtoupper(trim((string)$l['status'])), $running, true),
            ]);
        }
        if ($conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0) {
            foreach ($rows("SELECT l.*, t.id AS topup_id, t.amount AS topup_amount, t.disbursed_at AS topup_paid, t.created_at AS topup_requested
                    FROM loan_topup_requests t INNER JOIN loan l ON l.id = t.loan_id
                    WHERE t.status = 'DISBURSED' AND t.disbursed_at IS NOT NULL AND {$match} ORDER BY t.disbursed_at DESC, t.id DESC") as $t) {
                $topups[] = $row($t, [
                    'id' => (int)$t['topup_id'],
                    'amount' => (float)$t['topup_amount'],
                    'paid_on' => bo_date($t['topup_paid']),
                    'requested_on' => bo_date($t['topup_requested']),
                    'can_move_due' => false,
                ]);
            }
        }
    }
    bo_respond(['status' => 'success', 'data' => ['loans' => $loans, 'topups' => $topups]]);
}

function bo_correct_payout_date(mysqli $conn, array $input): void
{
    [$userId, $role] = bo_user($conn, 'correct_payouts');
    $id = (int)($input['id'] ?? 0);
    $date = bo_text($input, 'date', 10);
    $was = bo_text($input, 'was', 10);
    $reason = bo_text($input, 'reason', 500);
    $late = ($input['entered_late'] ?? false) === true;
    try {
        if (bo_text($input, 'kind', 10) === 'topup') {
            $loanId = topup_payout_date_correct($conn, $id, $userId, $role, $date, $was, $reason, $late);
            $message = "Top-up on loan #{$loanId}: payout date saved.";
        } else {
            $due = payout_date_correct($conn, $id, $userId, $role, $date, $was, $reason, $late, ($input['move_due'] ?? false) === true);
            $message = "Loan #{$id}: payout date saved." . ($due !== '' ? ' Due ' . date('j M Y', strtotime($due)) . '.' : '');
        }
    } catch (DomainException $e) {
        bo_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        error_log('bo_correct_payout_date: ' . $e->getMessage());
        bo_error('The change could not be saved. Nothing was changed. Please try again.', 500);
    }
    bo_respond(['status' => 'success', 'message' => $message, 'data' => ['id' => $id]]);
}

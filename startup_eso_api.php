<?php
declare(strict_types=1);

/**
 * Mobile API for startups (role 5) and ESOs (role 7). Loaded by api.php.
 * See docs/mobile-api-outreach.md.
 *
 * The startup or ESO is always the one in the token: no id from the request
 * is trusted. The rules are the website's (startups/portal.php,
 * esos/portal.php), using the same functions where they exist.
 *
 * ESOs see only startups linked to their own organisation (startups.eso_id),
 * and no loan or repayment information about them.
 */

require_once __DIR__ . '/includes/startup_applications.php';
require_once __DIR__ . '/includes/loan_financing.php';
require_once __DIR__ . '/includes/payment_slips.php';
require_once __DIR__ . '/includes/loan_repayments.php';
require_once __DIR__ . '/includes/districts.php';
require_once __DIR__ . '/includes/upload_files.php';
require_once __DIR__ . '/includes/password_change.php';

const API_STARTUP_ROLES = [5];
const API_ESO_ROLES = [7];

/** Respond 422 with per-field errors. */
function api_field_errors(array $errors, string $message = 'Please check the highlighted fields.'): never
{
    respond(['status' => 'error', 'message' => $message, 'errors' => $errors], 422);
    exit;
}

/** Runs an action: DomainException becomes 422 with its message; anything else a plain 500. */
function startup_eso_run(string $what, callable $fn): void
{
    try {
        $fn();
    } catch (DomainException $e) {
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log("{$what} failed: " . $e->getMessage());
        respond(['status' => 'error', 'message' => 'Something went wrong. Please try again.'], 500);
    }
}

/* ------------------------------------------------------------- startups --- */

/** The signed-in startup's row (with the user's status), as startups/portal.php requires it. */
function startup_api_account(mysqli $conn): array
{
    $user = requireAuth(API_STARTUP_ROLES);
    startup_apps_ensure_schema($conn);
    loan_financing_ensure_schema($conn);
    $userId = (int)$user['sub'];
    $stmt = $conn->prepare('SELECT s.*, u.email AS user_email FROM startups s INNER JOIN user u ON u.id = s.startup_id WHERE s.startup_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        respond(['status' => 'error', 'message' => 'Startup profile not found. Please contact us.'], 404);
    }
    if (in_array(strtolower((string)$row['status']), ['blocked', 'rejected'], true)) {
        respond(['status' => 'error', 'message' => 'Your startup account is not active. Please contact us.'], 403);
    }
    $row['_user_id'] = $userId;
    return $row;
}

function startup_api_can_apply(array $startup): bool
{
    $status = strtolower(trim((string)($startup['status'] ?? '')));
    return $status === '' || $status === 'active';
}

/** Status as the app shows it: the stored one, with OVERDUE and CLEARED worked out like get_client. */
function startup_api_loan_status(array $loan): string
{
    $db = strtoupper(trim((string)($loan['status'] ?? '')));
    if ($db === 'ACTIVE') {
        $db = 'OUTSTANDING';
    }
    if (!in_array($db, ['OUTSTANDING', 'OVERDUE', 'CLEARED'], true)) {
        return $db;
    }
    $balance = (float)($loan['loan_balance'] ?? 0);
    if ($db === 'CLEARED' || $balance < 1) {
        return 'CLEARED';
    }
    $due = (string)($loan['due_date'] ?? '');
    if ($due !== '' && !str_starts_with($due, '0000') && substr($due, 0, 10) < date('Y-m-d')) {
        return 'OVERDUE';
    }
    return 'OUTSTANDING';
}

function startup_get(mysqli $conn, array $input): void
{
    $s = startup_api_account($conn);
    startup_eso_run('startup_get', function () use ($conn, $s) {
        payment_slips_ensure_schema($conn);
        $startupId = (int)$s['id'];

        $stmt = $conn->prepare("
            SELECT l.*, COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.loan_id = l.id
                                  AND UPPER(COALESCE(p.status, '')) NOT IN ('PENDING', 'REJECTED', 'REVERSED')), 0) AS paid,
                        COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.loan_id = l.id
                                  AND UPPER(COALESCE(p.status, '')) = 'PENDING'), 0) AS pending
            FROM loan l
            WHERE l.client_id = ? AND l.client_type = 'startup' AND l.organisation_id IS NULL
            ORDER BY l.id DESC
        ");
        $stmt->bind_param('i', $startupId);
        $stmt->execute();
        $loans = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $l) {
            $status = startup_api_loan_status($l);
            $owing = in_array($status, ['OUTSTANDING', 'OVERDUE'], true);
            $loans[] = [
                'id' => (int)$l['id'],
                'loan_type' => (string)($l['loan_type'] ?? 'standard') ?: 'standard',
                'type_label' => loan_financing_type_label($l['loan_type'] ?? null),
                'amount' => (int)round((float)$l['amount']),
                'interest_rate' => (float)($l['interest_rate'] ?? 0),
                'months' => (int)($l['loan_period'] ?? 0),
                'paid' => (int)round((float)$l['paid']),
                'pending_payments' => (int)round((float)$l['pending']),
                'balance' => $owing ? (int)round((float)$l['loan_balance']) : 0,
                'due_date' => $owing && !empty($l['due_date']) ? substr((string)$l['due_date'], 0, 10) : '',
                'applied_on' => substr((string)($l['datetime'] ?? ''), 0, 10),
                'status' => $status,
                'can_pay' => $owing && (float)$l['loan_balance'] >= 1,
                'rejection_reason' => $status === 'REJECTED' ? (string)($l['rejection_reason'] ?? '') : '',
            ];
        }
        $stmt->close();
        $next = repayment_next_payments($conn, array_column($loans, 'id'));
        $loans = array_map(static fn(array $l): array => $l + ($next[$l['id']] ?? []), $loans);

        $stmt = $conn->prepare("
            SELECT p.id, p.loan_id, p.amount, p.datetime, p.status, p.review_note
            FROM payments p INNER JOIN loan l ON l.id = p.loan_id
            WHERE l.client_id = ? AND l.client_type = 'startup' AND l.organisation_id IS NULL
            ORDER BY p.datetime DESC, p.id DESC
            LIMIT 50
        ");
        $stmt->bind_param('i', $startupId);
        $stmt->execute();
        $payments = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $p) {
            $status = strtoupper((string)($p['status'] ?? '')) ?: 'APPROVED';
            $status = $status === 'REVERSED' ? 'REJECTED' : $status; // the app knows no REVERSED
            $payments[] = [
                'id' => (int)$p['id'],
                'loan_id' => (int)$p['loan_id'],
                'amount' => (int)round((float)$p['amount']),
                'date' => substr((string)$p['datetime'], 0, 10),
                'status' => $status,
                'review_note' => $status === 'REJECTED' ? (string)($p['review_note'] ?? '') : '',
            ];
        }
        $stmt->close();

        $open = array_values(array_filter($loans, fn($l) => in_array($l['status'], ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED', 'OUTSTANDING', 'OVERDUE'], true)));
        $types = [];
        foreach (loan_financing_types() as $code => $t) {
            $types[] = ['code' => $code, 'label' => $t['label'], 'document' => $t['document'], 'hint' => $t['hint']];
        }
        respond(['status' => 'success', 'data' => [
            'startup' => [
                'company_name' => (string)$s['company_name'],
                'ceo_name' => (string)($s['ceo_name'] ?? ''),
                'phone' => (string)($s['phone'] ?? ''),
                'email' => (string)(($s['email'] ?? '') ?: ($s['user_email'] ?? '')),
                'company_location' => (string)($s['company_location'] ?? ''),
                'district' => (string)($s['district'] ?? ''),
                'status' => strtolower((string)($s['status'] ?? '')),
                'can_apply' => startup_api_can_apply($s) && !$open,
                'approved' => startup_api_can_apply($s),
            ],
            'loans' => $loans,
            'payments' => $payments,
            'loan_types' => $types,
            'periods' => array_map(fn(int $m) => ['months' => $m, 'rate' => startup_loan_rate($m)], startup_loan_periods()),
            'payment_methods' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(PAYMENT_METHODS), PAYMENT_METHODS),
            'districts' => UGANDA_DISTRICTS,
        ]]);
    });
}

/**
 * New PENDING loan request, as startups/new-application.php.
 * Input: amount, months, loan_type, financing_party, notes (reason for the loan),
 * expected_impact (both required), has_existing_loans (yes|no) and
 * existing_loans_details (needed for yes; the question is required once sent,
 * app versions without it store "Not asked"),
 * attachments: [{file_base64, file_name}] (up to 5; needed for LPO and asset financing).
 */
function startup_request_loan(mysqli $conn, array $input): void
{
    $s = startup_api_account($conn);
    startup_eso_run('startup_request_loan', function () use ($conn, $s, $input) {
        if (!startup_api_can_apply($s)) {
            throw new DomainException('You can apply once our team has approved your startup.');
        }
        $amount = (float)str_replace([',', ' '], '', (string)($input['amount'] ?? ''));
        $months = (int)($input['months'] ?? 0);
        $type = (string)($input['loan_type'] ?? 'standard');
        $errors = [];
        if ($amount < 1000) {
            $errors['amount'] = 'The loan amount must be at least UGX 1,000.';
        } elseif ($amount > 1000000000 || floor($amount) != $amount) {
            $errors['amount'] = 'Enter the amount in whole shillings.';
        }
        if (!startup_loan_period_valid($months)) {
            $errors['months'] = 'Choose a loan period between 1 and 36 months.';
        }
        if (!isset(loan_financing_types()[$type])) {
            $errors['loan_type'] = 'Choose the type of loan.';
        }
        $text = loan_application_text($input['notes'] ?? '', $input['expected_impact'] ?? '');
        if ($text['reason'] === '') {
            $errors['notes'] = 'Please tell us the reason for the loan.';
        }
        if ($text['impact'] === '') {
            $errors['expected_impact'] = 'Please tell us the growth or impact you expect from the loan.';
        }
        $existingLoans = null;
        if (array_key_exists('has_existing_loans', $input)) {
            $existingLoans = loan_existing_loans_answer($input['has_existing_loans'], $input['existing_loans_details'] ?? '');
            $existingError = loan_existing_loans_error($existingLoans);
            if ($existingError !== '') {
                $errors[$existingLoans['has'] === '' ? 'has_existing_loans' : 'existing_loans_details'] = $existingError;
            }
        }
        $raw = is_array($input['attachments'] ?? null) ? $input['attachments'] : [];
        if (count($raw) > LOAN_ATTACHMENT_MAX_FILES) {
            $errors['attachments'] = 'Attach up to ' . LOAN_ATTACHMENT_MAX_FILES . ' files.';
        }
        $needed = loan_financing_types()[$type]['document'] ?? '';
        if (!isset($errors['loan_type']) && $needed !== '' && !$raw) {
            $errors['attachments'] = 'Attach the ' . $needed . '.';
        }
        if ($errors) {
            api_field_errors($errors);
        }
        $files = [];
        foreach (array_values($raw) as $i => $a) {
            try {
                $f = api_upload_from_base64((string)($a['file_base64'] ?? ''), (string)($a['file_name'] ?? ''), 'file ' . ($i + 1), LOAN_ATTACHMENT_MAX_BYTES, LOAN_ATTACHMENT_MIME);
            } catch (DomainException $e) {
                api_field_errors(['attachments' => $e->getMessage()]);
            }
            $files[] = ['tmp' => $f['tmp_name'], 'name' => $f['name'], 'mime' => $f['mime'], 'ext' => LOAN_ATTACHMENT_MIME[$f['mime']], 'size' => $f['size'], 'api_tmp' => true];
        }
        $loanId = startup_loan_request(
            $conn,
            (int)$s['id'],
            (int)$s['_user_id'],
            $amount,
            $months,
            $type,
            mb_substr(trim((string)($input['financing_party'] ?? '')), 0, 190, 'UTF-8'),
            $text['reason'],
            $files,
            $text['impact'],
            $existingLoans
        );
        respond(['status' => 'success', 'message' => 'Your application was sent. We will review it and contact you.', 'data' => ['loan_id' => $loanId]], 201);
    });
}

/** A repayment with its slip, saved PENDING for staff to check (startups/repayments.php). */
function startup_pay_loan(mysqli $conn, array $input): void
{
    $s = startup_api_account($conn);
    startup_eso_run('startup_pay_loan', function () use ($conn, $s, $input) {
        $loanId = (int)($input['loan_id'] ?? 0);
        $amount = (float)str_replace([',', ' '], '', (string)($input['amount'] ?? '0'));
        $b64 = (string)($input['slip_base64'] ?? '');
        if ($b64 === '') {
            api_field_errors(['slip' => 'Please attach your payment slip or receipt.']);
        }
        try {
            $slip = api_upload_from_base64($b64, (string)($input['slip_name'] ?? ''), 'payment slip', 5 * 1024 * 1024, CLIENT_DOC_MIME);
        } catch (DomainException $e) {
            api_field_errors(['slip' => $e->getMessage()]);
        }
        $result = payment_slip_submit(
            $conn,
            (int)$s['_user_id'],
            $loanId,
            $amount,
            (string)($input['payment_method'] ?? 'mobile_money'),
            (string)($input['reference'] ?? ''),
            (string)file_get_contents($slip['tmp_name']),
            $slip['name'],
            'app',
            (int)$s['id']
        );
        respond(['status' => 'success', 'message' => 'Payment sent with your slip. Your balance will be updated once our team confirms it.', 'data' => [
            'payment_id' => (int)$result['payment_id'],
            'amount' => (int)round((float)$result['amount']),
            'pending_total' => (int)round((float)$result['pending_total']),
        ]], 201);
    });
}

/** Contact details only: phone, email, location and district. */
function startup_update_contact(mysqli $conn, array $input): void
{
    $s = startup_api_account($conn);
    $userId = (int)$s['_user_id'];
    $phone = trim((string)($input['phone'] ?? ''));
    $email = strtolower(trim((string)($input['email'] ?? '')));
    $location = trim((string)($input['company_location'] ?? ''));
    $district = trim((string)($input['district'] ?? ''));

    $errors = [];
    if ($phone === '') {
        $errors['phone'] = 'Enter a phone number.';
    } elseif (auth_phone_key($phone) === '') {
        $errors['phone'] = 'Enter a valid phone number, e.g. 0772 123456.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($location === '') {
        $errors['company_location'] = 'Enter where the business is located.';
    }
    if ($district !== '' && !in_array($district, UGANDA_DISTRICTS, true)) {
        $errors['district'] = 'Choose a district from the list.';
    }
    foreach (['phone' => [$phone, 40], 'email' => [$email, 190], 'company_location' => [$location, 190]] as $field => [$value, $max]) {
        if (!isset($errors[$field]) && mb_strlen($value) > $max) {
            $errors[$field] = "This is too long (at most {$max} characters).";
        }
    }
    if ($errors) {
        api_field_errors($errors);
    }
    $stmt = $conn->prepare('SELECT 1 FROM user WHERE id <> ? AND (email = ? OR username = ?) LIMIT 1');
    $stmt->bind_param('iss', $userId, $email, $email);
    $stmt->execute();
    $taken = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($taken) {
        api_field_errors(['email' => 'Another account uses this email address.']);
    }

    startup_eso_run('startup_update_contact', function () use ($conn, $s, $userId, $phone, $email, $location, $district) {
        $startupId = (int)$s['id'];
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('UPDATE startups SET phone = ?, email = ?, company_location = ?, district = ? WHERE id = ?');
            $stmt->bind_param('ssssi', $phone, $email, $location, $district, $startupId);
            $stmt->execute();
            $stmt->close();
            $stmt = $conn->prepare('UPDATE user SET email = ? WHERE id = ?');
            $stmt->bind_param('si', $email, $userId);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        respond(['status' => 'success', 'message' => 'Your details were saved.', 'data' => [
            'phone' => $phone, 'email' => $email, 'company_location' => $location, 'district' => $district,
        ]]);
    });
}

/* ----------------------------------------------------------------- ESOs --- */

/** The signed-in ESO's organisation, which must be active (esos/portal.php). */
function eso_api_account(mysqli $conn): array
{
    $user = requireAuth(API_ESO_ROLES);
    startup_apps_ensure_schema($conn);
    $eso = eso_for_user($conn, (int)$user['sub']);
    if (!$eso) {
        respond(['status' => 'error', 'message' => 'No ESO is linked to this account. Please contact us.'], 404);
    }
    if (($eso['status'] ?? '') !== 'active') {
        respond(['status' => 'error', 'message' => 'Your ESO account is not active. Please contact us.'], 403);
    }
    return $eso;
}

/** The ESO's own startups. Names, founder contact, place and approval status; no loan information. */
function eso_get(mysqli $conn, array $input): void
{
    $eso = eso_api_account($conn);
    startup_eso_run('eso_get', function () use ($conn, $eso) {
        $esoId = (int)$eso['id'];
        $stmt = $conn->prepare('
            SELECT s.id, s.company_name, s.ceo_name, s.phone, s.company_location, s.district, s.sector,
                   s.status, s.review_note, s.created_at
            FROM startups s
            WHERE s.eso_id = ?
            ORDER BY s.id DESC
        ');
        $stmt->bind_param('i', $esoId);
        $stmt->execute();
        $startups = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $status = strtolower((string)($r['status'] ?? '')) ?: 'active';
            $startups[] = [
                'id' => (int)$r['id'],
                'company_name' => (string)$r['company_name'],
                'ceo_name' => (string)($r['ceo_name'] ?? ''),
                'phone' => (string)($r['phone'] ?? ''),
                'location' => (string)($r['company_location'] ?? ''),
                'district' => (string)($r['district'] ?? ''),
                'sector' => (string)($r['sector'] ?? ''),
                'status' => $status,
                'review_note' => $status === 'rejected' ? (string)($r['review_note'] ?? '') : '',
                'registered_on' => substr((string)($r['created_at'] ?? ''), 0, 10),
            ];
        }
        $stmt->close();
        $docs = [];
        foreach (startup_doc_types() as $code => $d) {
            $docs[] = ['code' => $code, 'label' => $d['label'], 'required' => (bool)$d['required'], 'hint' => $d['hint']];
        }
        respond(['status' => 'success', 'data' => [
            'eso' => ['name' => (string)($eso['name'] ?? '')],
            'startups' => $startups,
            'document_types' => $docs,
            'districts' => UGANDA_DISTRICTS,
            'password_min_length' => PASSWORD_MIN_LENGTH,
        ]]);
    });
}

/** Field name for each startup_application_read() message, so the app can show it on the field. */
function eso_application_error_field(string $message): string
{
    $map = [
        'company name' => 'company_name', "founder or CEO's name" => 'ceo_name', 'phone number' => 'phone',
        'business is located' => 'company_location', 'what the business does' => 'description',
        'email' => 'email', 'NIN' => 'ceo_nin', 'TIN' => 'tin', 'year the business started' => 'year_started',
        'username' => 'username', 'password' => 'password',
    ];
    foreach ($map as $needle => $field) {
        if (str_contains($message, $needle)) {
            return $field;
        }
    }
    return 'form';
}

/**
 * Register a startup for the ESO, as esos/add-startup.php: the startup and
 * its login are created waiting for approval, linked to this ESO.
 * Input: the website form's fields, and documents: {type: {file_base64, file_name}}.
 */
function eso_add_startup(mysqli $conn, array $input): void
{
    $eso = eso_api_account($conn);
    $post = [];
    foreach ($input as $k => $v) {
        if (is_scalar($v)) {
            $post[$k] = (string)$v;
        }
    }
    [$d, $messages] = startup_application_read($post);
    $errors = [];
    foreach ($messages as $m) {
        $field = eso_application_error_field($m);
        $errors[$field] ??= $m;
    }
    if ($d['district'] !== '' && !in_array($d['district'], UGANDA_DISTRICTS, true)) {
        $errors['district'] = 'Choose a district from the list.';
    }
    $docsIn = is_array($input['documents'] ?? null) ? $input['documents'] : [];
    $files = [];
    foreach (startup_doc_types() as $type => $info) {
        $doc = $docsIn[$type] ?? null;
        $b64 = is_array($doc) ? (string)($doc['file_base64'] ?? '') : '';
        if ($b64 === '') {
            if ($info['required']) {
                $errors["doc_{$type}"] = 'Attach this document: ' . $info['label'] . '.';
            }
            continue;
        }
        try {
            $files[$type] = api_upload_from_base64($b64, (string)($doc['file_name'] ?? ''), $info['label'], CLIENT_DOC_MAX_BYTES, CLIENT_DOC_MIME);
        } catch (DomainException $e) {
            $errors["doc_{$type}"] = $e->getMessage();
        }
    }
    if ($errors) {
        api_field_errors($errors);
    }
    startup_eso_run('eso_add_startup', function () use ($conn, $eso, $d, $files) {
        try {
            $startupId = startup_application_create($conn, $d, 'eso', (int)$eso['id'], $files);
        } catch (DomainException $e) {
            $field = stripos($e->getMessage(), 'username') !== false ? 'username' : (stripos($e->getMessage(), 'email') !== false ? 'email' : 'form');
            api_field_errors([$field => $e->getMessage()]);
        }
        respond(['status' => 'success', 'message' => 'The startup was registered. Our team will review it; the founder can sign in once it is approved.',
            'data' => ['startup_id' => $startupId]], 201);
    });
}

/* ---------------------------------------------------- every audience --- */

/** Any signed-in account changes its own password (current one required). */
function change_password(mysqli $conn, array $input): void
{
    $user = requireAuth([1, 2, 3, 4, 5, 6, 7]);
    try {
        password_change(
            $conn,
            (int)$user['sub'],
            (string)($input['current_password'] ?? ''),
            (string)($input['new_password'] ?? ''),
            (string)($input['confirm_password'] ?? '')
        );
    } catch (PasswordChangeError $e) {
        respond(['status' => 'error', 'message' => $e->getMessage(), 'errors' => (object)$e->errors], $e->status);
    } catch (Throwable $e) {
        error_log('change_password failed: ' . $e->getMessage());
        respond(['status' => 'error', 'message' => 'Your password could not be changed. Please try again.'], 500);
    }
    respond(['status' => 'success', 'message' => 'Your password was changed. Use the new one next time you sign in.']);
}

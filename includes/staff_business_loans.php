<?php
declare(strict_types=1);

/**
 * Staff (members) may hold a salary loan and a business loan at the same time,
 * on the same account.
 *
 * Both are ordinary staff loans (client_type = 'member'); loan.loan_purpose
 * tells them apart ('business', or 'salary' / blank for older loans):
 *
 *   salary    Staff loan products, limited by net salary (members.loan_limit)
 *   business  business loan products, limited only by the product chosen
 *             (its minimum and maximum), never by the salary. The sales of the
 *             business (members.business_*) give reviewers a suggested amount
 *
 * One open loan of each purpose is allowed. This file also finds open loans the
 * same person has under other loans or accounts (same NIN or phone number), so
 * reviewers see everything they owe.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_offers.php';

const STAFF_LOAN_PURPOSES = ['salary' => 'Salary loan', 'business' => 'Business loan'];

/** Loans in these statuses are finished; any other status is an open loan. */
const STAFF_LOAN_CLOSED_STATUSES = ['', 'CLEARED', 'REJECTED', 'CANCELLED', 'DELETED', 'DECLINED', 'DENIED'];

const STAFF_BUSINESS_TYPES = [
    'Beauty salon', 'Education', 'Electronics', 'Farming', 'Healthcare', 'Market stall', 'Poultry keeping',
    'Restaurant', 'Retail shop', 'Sell second hand clothes', 'Tailoring', 'Transportation',
];
const STAFF_BUSINESS_PERIODS = ['Less than 6 months', '6 months - 1 year', '1 - 2 years', '2 - 5 years', 'More than 5 years'];
const STAFF_BUSINESS_SALES = ['10,000 - 50,000', '50,000 - 100,000', '100,000 - 500,000', '500,000 - 1M', '1 - 2M', 'Above 2M'];

/** Column on members => label. */
const STAFF_BUSINESS_FIELDS = [
    'business_name'       => 'Business name',
    'business_type'       => 'Type of business',
    'business_location'   => 'Business location',
    'business_period'     => 'Time in business',
    'business_sales_last' => 'Sales last week (UGX)',
    'business_sales_prev' => 'Sales two weeks ago (UGX)',
];

/** Adds the columns on first use. Call before starting a transaction. */
function staff_business_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    loan_offers_ensure_schema($conn); // loan.loan_purpose, loan.client_type
    require_once __DIR__ . '/organisations.php';
    organisations_ensure_table($conn); // loan.organisation_id
    foreach (array_keys(STAFF_BUSINESS_FIELDS) as $column) {
        loan_offers_add_column($conn, 'members', $column, "ADD COLUMN {$column} VARCHAR(190) NULL");
    }
}

/** 'business' or 'salary' for a staff loan request. */
function staff_loan_purpose(mixed $value): string
{
    return is_string($value) && strtolower(trim($value)) === 'business' ? 'business' : 'salary';
}

/** The loan product category for a purpose (see loan_products_for_client()). */
function staff_loan_product_category(string $purpose): string
{
    return $purpose === 'business' ? 'business' : 'staff';
}

/**
 * SQL condition: $alias is an open loan of this purpose held by a person. A
 * loan taken as a business client on the same login counts as a business loan.
 * Needs staff_business_ensure_schema() first.
 */
function staff_open_loan_sql(string $alias, string $purpose): string
{
    $type = "LOWER(TRIM(COALESCE({$alias}.client_type, '')))";
    $business = "(COALESCE({$alias}.loan_purpose, '') = 'business' OR {$type} = 'customer')";
    return "{$alias}.organisation_id IS NULL AND {$type} NOT IN ('startup', 'organisation')"
        . " AND UPPER(TRIM(COALESCE({$alias}.status, ''))) NOT IN ('" . implode("','", STAFF_LOAN_CLOSED_STATUSES) . "')"
        . ' AND ' . ($purpose === 'business' ? $business : "NOT {$business}");
}

/** The staff member's open loan of this purpose, or null. */
function staff_open_loan(mysqli $conn, int $userId, string $purpose): ?array
{
    $stmt = $conn->prepare('SELECT l.* FROM loan l WHERE l.client_id = ? AND ' . staff_open_loan_sql('l', $purpose)
        . ' ORDER BY l.id DESC LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $loan;
}

/* ---------------------------------------------------------------------------
 | The staff member's business
 * ------------------------------------------------------------------------- */

/** @return array<string, string> the business fields saved for this staff member ('' when not given) */
function staff_business_details(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT ' . implode(', ', array_keys(STAFF_BUSINESS_FIELDS)) . ' FROM members WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    return staff_business_from_input($row);
}

/** The business fields from a form or a members row, trimmed. */
function staff_business_from_input(array $input): array
{
    $details = [];
    foreach (array_keys(STAFF_BUSINESS_FIELDS) as $field) {
        $value = $input[$field] ?? '';
        $details[$field] = mb_substr(trim(is_scalar($value) ? (string)$value : ''), 0, 190, 'UTF-8');
    }
    return $details;
}

/** '' when complete, otherwise what is missing. */
function staff_business_error(array $details): string
{
    foreach (STAFF_BUSINESS_FIELDS as $field => $label) {
        if (($details[$field] ?? '') === '') {
            return 'A business loan needs the details of the business. Please fill in: ' . $label . '.';
        }
    }
    if (!in_array($details['business_period'], STAFF_BUSINESS_PERIODS, true)
        || !in_array($details['business_sales_last'], STAFF_BUSINESS_SALES, true)
        || !in_array($details['business_sales_prev'], STAFF_BUSINESS_SALES, true)) {
        return 'Please choose the time in business and the sales from the lists.';
    }
    return '';
}

function staff_business_save(mysqli $conn, int $userId, array $details): void
{
    $fields = array_keys(STAFF_BUSINESS_FIELDS);
    $values = array_map(static fn(string $f): string => $details[$f], $fields);
    $values[] = $userId;
    $stmt = $conn->prepare('UPDATE members SET ' . implode(' = ?, ', $fields) . ' = ? WHERE user_id = ?');
    $stmt->bind_param(str_repeat('s', count($fields)) . 'i', ...$values);
    $stmt->execute();
    $stmt->close();
}

/** The business written the way loan_assessment() reads a client. */
function staff_business_assessment_row(array $details, int $userId): array
{
    require_once __DIR__ . '/loan_assessment.php';
    $calc = loan_assessment_limit($details['business_type'], $details['business_sales_last'], $details['business_sales_prev'], $userId);
    return [
        'user_id'         => $userId,
        'credit_score'    => $calc['score'],
        'loan_limit'      => $calc['limit'],
        'business_type'   => $details['business_type'],
        'business_period' => $details['business_period'],
        'amount_last'     => $details['business_sales_last'],
        'amount_this'     => $details['business_sales_prev'],
    ];
}

/** Amount suggested to reviewers from the declared sales (same formula as business clients). Not a limit. 0 = no sales given. */
function staff_business_suggested_amount(array $details, int $userId): float
{
    return (float)staff_business_assessment_row($details, $userId)['loan_limit'];
}

/**
 * The limit that applies to a staff loan: net salary for a salary loan, the
 * maximum of its loan product for a business loan (0 = the product has none).
 */
function staff_loan_limit(mysqli $conn, int $userId, array $loan): float
{
    if (loan_is_staff_business($loan)) {
        require_once __DIR__ . '/loan_products.php';
        return (float)(loan_product_get($conn, (int)($loan['loan_product_id'] ?? 0))['maximum_amount'] ?? 0);
    }
    $stmt = $conn->prepare('SELECT loan_limit FROM members WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $limit = (float)($stmt->get_result()->fetch_assoc()['loan_limit'] ?? 0);
    $stmt->close();
    return $limit;
}

/**
 * A staff member applies for a salary or business loan. One set of rules for
 * the website (staff/requested_loan.php) and the app (api.php request_loan).
 *
 * @param array $input amount, product_id, loan_purpose, loan_method, phone, bank_name, bank_account,
 *                     loan_reason, expected_impact, has_existing_loans, existing_loans_details
 *                     and, for a business loan, the STAFF_BUSINESS_FIELDS
 * @return array{loan_id: int, purpose: string, product: array}
 * @throws DomainException with a message for the applicant
 */
function staff_loan_request(mysqli $conn, int $userId, array $input): array
{
    require_once __DIR__ . '/loan_products.php';
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string)$input[$key]) : '';

    $amount = (float)($input['amount'] ?? 0);
    $method = $text('loan_method');
    if ($userId <= 0 || $amount <= 0 || $method === '') {
        throw new DomainException('Invalid input. Please try again.');
    }
    $applicationText = loan_application_text($input['loan_reason'] ?? '', $input['expected_impact'] ?? '');
    $existingLoans = loan_existing_loans_answer($input['has_existing_loans'] ?? '', $input['existing_loans_details'] ?? '');
    foreach ([loan_application_text_error($applicationText), loan_existing_loans_error($existingLoans)] as $error) {
        if ($error !== '') {
            throw new DomainException($error);
        }
    }
    staff_business_ensure_schema($conn);

    // Salary loans use Staff products; business loans use the business products.
    $purpose = staff_loan_purpose($input['loan_purpose'] ?? '');
    $kind = strtolower(STAFF_LOAN_PURPOSES[$purpose]);
    $product = loan_product_for_request($conn, (int)($input['product_id'] ?? 0), staff_loan_product_category($purpose));
    if (!$product) {
        throw new DomainException('Please choose a loan product.');
    }
    $productError = loan_product_amount_error($product, $amount);
    if ($productError !== '') {
        throw new DomainException($productError);
    }

    $stmt = $conn->prepare('SELECT m.loan_limit, u.fname, u.lname FROM members m LEFT JOIN user u ON u.id = m.user_id WHERE m.user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) {
        throw new DomainException('Client not found.');
    }

    $business = [];
    if ($purpose === 'business') {
        $business = staff_business_from_input($input);
        $businessError = staff_business_error($business);
        if ($businessError !== '') {
            throw new DomainException($businessError);
        }
    }

    // One open loan of each kind: a salary loan does not block a business loan.
    if (staff_open_loan($conn, $userId, $purpose)) {
        throw new DomainException("FAILED. You already have an uncleared {$kind}.");
    }

    // Only salary loans are limited by the salary; the product's own minimum
    // and maximum, checked above, are the limits of a business loan.
    $limit = (float)$member['loan_limit'];
    if ($purpose === 'salary' && $amount > $limit) {
        throw new DomainException("FAILED. The most you can request for a {$kind} is " . loan_money($limit) . '.');
    }
    if ($purpose === 'business') {
        staff_business_save($conn, $userId, $business); // kept for the next application too
    }

    // Interest, balance and due date from the product (all its terms are saved below).
    $quote = loan_product_quote($product, $amount);
    $rate = $product['interest_rate'];
    $interest = $quote['interest'];
    $balance = $quote['total_repayment'];
    $period = $product['period'];
    $dueDate = loan_term_due_date($product['period'], $product['period_unit']);
    $status = 'PENDING';
    [$phone, $bankName, $bankAccount] = [$text('phone'), $text('bank_name'), $text('bank_account')];

    $stmt = $conn->prepare('INSERT INTO loan (amount, interest_rate, client_id, status, interest, due_date, loan_balance, loan_period, loan_method, phone, bank_name, bank_account)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('ddisdsdissss', $amount, $rate, $userId, $status, $interest, $dueDate, $balance, $period, $method, $phone, $bankName, $bankAccount);
    $stmt->execute();
    $loanId = (int)$stmt->insert_id;
    $stmt->close();

    // Save the product's terms (period unit, fee, penalty, installments...) on the loan.
    [$names, $types, $values] = loan_product_existing_columns(
        $conn,
        loan_product_request_columns($product, $amount) + ['requested_amount' => ['d', $amount], 'loan_purpose' => ['s', $purpose]]
            + ($purpose === 'business' ? ['system_amount' => ['d', staff_business_suggested_amount($business, $userId)]] : [])
            + loan_application_text_columns($applicationText)
            + loan_existing_loans_columns($existingLoans)
    );
    if ($names) {
        $stmt = $conn->prepare('UPDATE loan SET ' . implode(' = ?, ', $names) . ' = ? WHERE id = ?');
        $values[] = $loanId;
        $stmt->bind_param($types . 'i', ...$values);
        $stmt->execute();
        $stmt->close();
    }

    // Tags it as a staff loan, assigns a loan officer and emails the administrators.
    loan_finalize_new_request($conn, $loanId, 'member');

    try {
        $sender = trim($member['fname'] . ' ' . $member['lname']);
        $stmt = $conn->prepare("INSERT INTO loan_messages (user_id, loan_id, sender_name, message_type, is_read, created_at)
            VALUES (?, ?, ?, 'loan_request', 0, NOW())");
        $stmt->bind_param('iis', $userId, $loanId, $sender);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Loan request message failed: ' . $e->getMessage());
    }

    return ['loan_id' => $loanId, 'purpose' => $purpose, 'product' => $product];
}

/** The business inputs, shared by the staff application and the admin New Loan form. */
function staff_business_fields_html(array $details, string $groupClass, bool $disabled = false): string
{
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $lists = [
        'business_period'     => STAFF_BUSINESS_PERIODS,
        'business_sales_last' => STAFF_BUSINESS_SALES,
        'business_sales_prev' => STAFF_BUSINESS_SALES,
    ];
    $html = '';
    foreach (STAFF_BUSINESS_FIELDS as $field => $label) {
        $value = (string)($details[$field] ?? '');
        $attrs = 'id="' . $field . '" name="' . $field . '" data-business-field required' . ($disabled ? ' disabled' : '');
        $html .= '<div class="' . $h($groupClass) . '"><label class="form-label" for="' . $field . '">' . $h($label) . '</label>';
        if (isset($lists[$field])) {
            $html .= '<select class="form-select" ' . $attrs . '><option value="">Choose</option>';
            foreach ($lists[$field] as $option) {
                $html .= '<option value="' . $h($option) . '"' . ($option === $value ? ' selected' : '') . '>' . $h($option) . '</option>';
            }
            $html .= '</select>';
        } else {
            $html .= '<input type="text" class="form-control" maxlength="190" value="' . $h($value) . '" ' . $attrs
                . ($field === 'business_type' ? ' list="staff_business_types" placeholder="e.g. Retail shop"' : '') . '>';
        }
        $html .= '</div>';
    }
    $html .= '<datalist id="staff_business_types">';
    foreach (STAFF_BUSINESS_TYPES as $type) {
        $html .= '<option value="' . $h($type) . '"></option>';
    }
    return $html . '</datalist>';
}

/* ---------------------------------------------------------------------------
 | Other open loans of the same person
 * ------------------------------------------------------------------------- */

/** @return string[] what identifies a person across accounts: NIN and last 9 phone digits */
function person_match_keys(?string $nin, ?string $phone): array
{
    $keys = [];
    $nin = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)$nin));
    if (strlen($nin) >= 8) {
        $keys[] = 'nin:' . $nin;
    }
    $digits = (string)preg_replace('/\D/', '', (string)$phone);
    if (strlen($digits) >= 9) {
        $keys[] = 'tel:' . substr($digits, -9);
    }
    return $keys;
}

/** Open loans of clients and staff, with the keys that identify each borrower. Read once per page. */
function person_open_loans(mysqli $conn): array
{
    static $loans = null;
    if ($loans !== null) {
        return $loans;
    }
    staff_business_ensure_schema($conn);
    $loans = [];
    $result = $conn->query("
        SELECT l.id, l.client_id, l.client_type, l.loan_purpose, l.status, l.amount, l.loan_balance,
               c.user_id AS customer_id, c.nin AS c_nin, c.phone AS c_phone, m.nin AS m_nin, m.phone AS m_phone
        FROM loan l
        LEFT JOIN customers c ON c.user_id = l.client_id
        LEFT JOIN members m ON m.user_id = l.client_id
        WHERE (" . staff_open_loan_sql('l', 'salary') . ') OR (' . staff_open_loan_sql('l', 'business') . ')
        ORDER BY l.id DESC
    ');
    while ($row = $result->fetch_assoc()) {
        $type = strtolower(trim((string)$row['client_type']));
        if (!in_array($type, ['customer', 'member'], true)) {
            $type = $row['customer_id'] !== null ? 'customer' : 'member';
        }
        $row['label'] = $type === 'customer' ? 'client loan' : strtolower(STAFF_LOAN_PURPOSES[staff_loan_purpose($row['loan_purpose'])]);
        $row['keys'] = array_merge(person_match_keys($row['c_nin'], $row['c_phone']), person_match_keys($row['m_nin'], $row['m_phone']));
        $loans[(int)$row['id']] = $row;
    }
    return $loans;
}

/**
 * Other open loans of the person behind a loan or a new application, on this
 * account or on another one with the same NIN or phone. '' when there are none
 * (or, logged, when they can't be read, so pages still open).
 */
function person_other_loans_text(mysqli $conn, int $userId, ?string $nin, ?string $phone, int $exceptLoanId = 0): string
{
    try {
        $keys = person_match_keys($nin, $phone);
        $parts = [];
        foreach (person_open_loans($conn) as $id => $loan) {
            $sameAccount = $userId > 0 && (int)$loan['client_id'] === $userId;
            if ($id === $exceptLoanId || (!$sameAccount && !array_intersect($keys, $loan['keys']))) {
                continue;
            }
            $paidOut = loan_is_disbursed($loan['status']);
            $parts[] = '#' . $id . ' (' . $loan['label'] . ', ' . strtolower(loan_status_label($loan['status'])) . ', '
                . ($paidOut ? 'balance ' . loan_money((float)$loan['loan_balance']) : loan_money((float)$loan['amount']))
                . ($sameAccount ? '' : ', on another account with the same NIN or phone') . ')';
        }
        return implode('; ', $parts);
    } catch (Throwable $e) {
        error_log('Other open loans check failed: ' . $e->getMessage());
        return '';
    }
}

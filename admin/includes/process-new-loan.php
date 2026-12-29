<?php

declare(strict_types=1);

// Keep notices or accidental output from included files out of the JSON API response.
ob_start();

/*
|--------------------------------------------------------------------------
| Session
|--------------------------------------------------------------------------
*/
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| JSON response
|--------------------------------------------------------------------------
*/
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/*
|--------------------------------------------------------------------------
| Utility functions
|--------------------------------------------------------------------------
*/
$GLOBALS['loanResponded'] = false;

function loanRespond(
    bool $success,
    string $message,
    array $data = [],
    int $statusCode = 200
): void {
    $GLOBALS['loanResponded'] = true;

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }

    http_response_code($statusCode);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message,
            ],
            $data
        ),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Database/schema checks before the transaction can also throw under strict
// mysqli reporting. Convert those failures to JSON instead of returning HTML.
set_exception_handler(static function (Throwable $exception): void {
    error_log('[New Loan] Unhandled request error: ' . $exception->getMessage());
    loanRespond(false, 'The loan could not be created due to a server error.', [], 500);
});

// Fatal errors and exit() calls inside included files (for example a failed
// database connection) would otherwise send plain text or HTML to the form.
register_shutdown_function(static function (): void {
    if (!empty($GLOBALS['loanResponded'])) {
        return;
    }

    $error  = error_get_last();
    $output = '';

    while (ob_get_level() > 0) {
        $output .= (string)ob_get_clean();
    }

    error_log(
        '[New Loan] Request ended without a JSON response.' .
        ($error ? ' Last error: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line'] : '') .
        ($output !== '' ? ' Output: ' . substr(trim(strip_tags($output)), 0, 500) : '')
    );

    $GLOBALS['loanResponded'] = true;

    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }

    echo json_encode([
        'success' => false,
        'message' => 'The loan could not be created due to a server error.',
    ]);
});

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../../includes/loan_workflow.php';
require_once __DIR__ . '/../../includes/loan_products.php';
require_once __DIR__ . '/../../includes/organisations.php';
require_once __DIR__ . '/../../includes/loan_financing.php';
require_once __DIR__ . '/../../includes/staff_business_loans.php';
// Before any transaction: adding a column would commit it early.
organisations_ensure_table($conn);
loan_financing_ensure_schema($conn);
loan_offers_ensure_schema($conn); // has_existing_loans / existing_loans_details

date_default_timezone_set('Africa/Kampala');

if (empty($_SESSION['logged_in'])) {
    loanRespond(false, 'Your session has expired. Please sign in again.', [], 401);
}

function loanPostString(string $key, string $default = ''): string
{
    return trim((string)($_POST[$key] ?? $default));
}

function loanPostInt(string $key, int $default = 0): int
{
    $value = $_POST[$key] ?? $default;

    return filter_var($value, FILTER_VALIDATE_INT) !== false
        ? (int)$value
        : $default;
}

function loanPostFloat(string $key, float $default = 0.0): float
{
    $value = $_POST[$key] ?? $default;

    if (is_string($value)) {
        $value = str_replace([',', 'UGX', 'ugx', ' '], '', $value);
    }

    return is_numeric($value) ? (float)$value : $default;
}

function loanTableHasColumn(
    mysqli $conn,
    string $table,
    string $column
): bool {
    $sql = "
        SELECT COUNT(*) AS column_count
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();

    $result = $stmt->get_result();
    $exists = false;

    if ($result && ($row = $result->fetch_assoc())) {
        $exists = (int)$row['column_count'] > 0;
    }

    $stmt->close();

    return $exists;
}

/**
 * Dynamically bind mysqli parameters by reference.
 *
 * @param array<int, mixed> $values
 */
function loanBindParams(
    mysqli_stmt $stmt,
    string $types,
    array &$values
): void {
    $references = [];
    $references[] = &$types;

    foreach ($values as &$value) {
        $references[] = &$value;
    }

    unset($value);

    if (!call_user_func_array([$stmt, 'bind_param'], $references)) {
        throw new RuntimeException(
            'Unable to bind database parameters.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| Validate request
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    loanRespond(
        false,
        'Invalid request method. Please submit the loan form.',
        [],
        405
    );
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    loanRespond(
        false,
        'Database connection was not established.',
        [],
        500
    );
}

$conn->set_charset('utf8mb4');

/*
|--------------------------------------------------------------------------
| Read submitted fields
|--------------------------------------------------------------------------
*/
$clientType = strtolower(loanPostString('client_type'));

$clientId = loanPostInt('client_id');

if ($clientId <= 0) {
    // Support older forms that submit user_id instead.
    $clientId = loanPostInt('user_id');
}

$amount     = loanPostFloat('amount');
$loanPeriod = loanPostInt('loan_period');
$applicationText = loan_application_text($_POST['notes'] ?? '', $_POST['expected_impact'] ?? '');
$notes      = $applicationText['reason'];
$expectedImpact = $applicationText['impact'];
$existingLoans = loan_existing_loans_answer($_POST['has_existing_loans'] ?? '', $_POST['existing_loans_details'] ?? '');
$productId  = loanPostInt('product_id');
$loanType   = loanPostString('loan_type', 'standard');
$financingParty = mb_substr(loanPostString('financing_party'), 0, 190, 'UTF-8');

if (!isset(loan_financing_types()[$loanType])) {
    loanRespond(false, 'Please choose the type of loan.');
}

// LPO and asset financing need the LPO or supplier invoice attached.
try {
    $attachmentFiles = loan_attachments_from_request('attachments', $loanType);
} catch (DomainException $e) {
    loanRespond(false, $e->getMessage());
}

$allowedClientTypes = [
    'customer',
    'member',
    'startup',
    'organisation',
];

/*
|--------------------------------------------------------------------------
| Basic validation
|--------------------------------------------------------------------------
*/
if (!in_array($clientType, $allowedClientTypes, true)) {
    loanRespond(
        false,
        'Please select a valid client type.'
    );
}

if ($clientId <= 0) {
    loanRespond(
        false,
        'Please select a valid client.'
    );
}

if ($amount <= 0) {
    loanRespond(
        false,
        'The loan amount must be greater than zero.'
    );
}

if ($notes === '') {
    loanRespond(false, 'Please enter the reason for the loan.');
}

if ($expectedImpact === '') {
    loanRespond(false, 'Please enter the growth or impact the applicant expects from the loan.');
}

if ($existingLoans['has'] === '') {
    loanRespond(false, 'Please say whether the applicant has any other loans right now.');
}
if ($existingLoans['has'] === 'yes' && $existingLoans['details'] === '') {
    loanRespond(false, 'Please describe the applicant\'s other loans: who they owe, how much is left and the monthly payment.');
}

// Loan officers may only issue loans to their own clients.
require_once __DIR__ . '/../../includes/officer_assignment.php';
if (!officer_may_access_client($conn, $clientType, $clientId)) {
    loanRespond(false, 'This client is assigned to another loan officer.', [], 403);
}

/*
|--------------------------------------------------------------------------
| Customer and staff (member) loans use a loan product (Loans > Loan Products)
|--------------------------------------------------------------------------
| The product sets the period, interest, processing fee and penalty; it must
| be active, available to the client's category (Staff for members) and
| cover the amount.
|--------------------------------------------------------------------------
*/
$product = null;

// Staff may hold a salary loan and a business loan at the same time.
staff_business_ensure_schema($conn);
$loanPurpose = $clientType === 'member' ? staff_loan_purpose($_POST['loan_purpose'] ?? '') : '';
$business = null;

if ($loanPurpose === 'business') {
    $business = staff_business_from_input($_POST);
    $businessError = staff_business_error($business);
    if ($businessError !== '') {
        loanRespond(false, $businessError);
    }
}

if ($clientType === 'customer' || $clientType === 'member') {
    $customerCategory = $clientType === 'member' ? staff_loan_product_category($loanPurpose) : 'business';

    if ($clientType === 'customer' && loanTableHasColumn($conn, 'customers', 'client_category')) {
        $categoryStatement = $conn->prepare(
            'SELECT client_category FROM customers WHERE user_id = ? LIMIT 1'
        );
        $categoryStatement->bind_param('i', $clientId);
        $categoryStatement->execute();
        $customerCategory = (string)(
            $categoryStatement->get_result()->fetch_assoc()['client_category'] ?? 'business'
        );
        $categoryStatement->close();
    }

    $product = loan_product_for_request(
        $conn,
        $productId,
        in_array($customerCategory, ['new_onboarded', 'staff'], true) ? $customerCategory : 'business'
    );

    if (!$product) {
        loanRespond(
            false,
            'Please choose a loan product available to this client.'
        );
    }

    $productError = loan_staff_amount_error($product, $amount);

    if ($productError !== '') {
        loanRespond(false, $productError);
    }

    $loanPeriod = $product['period'];
}

if ($loanPeriod <= 0) {
    loanRespond(
        false,
        'Please select a valid loan period.'
    );
}

if ($loanPeriod > 120) {
    loanRespond(
        false,
        'The selected loan period is too long.'
    );
}

/*
|--------------------------------------------------------------------------
| Determine interest rate
|--------------------------------------------------------------------------
*/
$interestRate = 0.0;

switch ($clientType) {
    case 'member':
    case 'customer':
        // Provisional; replaced by the product's terms after the insert.
        $interestRate = $product['interest_rate'];
        break;

    case 'startup':
    case 'organisation':
        if (!startup_loan_period_valid($loanPeriod)) {
            loanRespond(
                false,
                ucfirst($clientType) . ' loans must have a period between 1 and 36 months.'
            );
        }

        // 1 month 10%, 2-6 months 12%, 7+ months 2.8% per month.
        $interestRate = startup_loan_rate($loanPeriod);
        break;
}

/*
|--------------------------------------------------------------------------
| Calculate loan amounts and dates
|--------------------------------------------------------------------------
*/
$interest = round(
    $amount * ($interestRate / 100),
    2
);

$loanBalance = round(
    $amount + $interest,
    2
);

$status = 'PENDING';

$timezone = new DateTimeZone('Africa/Kampala');
$now      = new DateTimeImmutable('now', $timezone);

$dueDateObject = $now->modify(
    sprintf('+%d months', $loanPeriod)
);

$createdAt = $now->format('Y-m-d H:i:s');
$dueDate   = $dueDateObject->format('Y-m-d H:i:s');

/*
|--------------------------------------------------------------------------
| Find selected client
|--------------------------------------------------------------------------
*/
switch ($clientType) {
    case 'customer':
        $clientSql = "
            SELECT
                c.user_id AS client_id,
                TRIM(CONCAT(
                    COALESCE(u.fname, ''),
                    ' ',
                    COALESCE(u.lname, '')
                )) AS client_name,
                COALESCE(c.loan_limit, 0) AS loan_limit,
                COALESCE(c.phone, '') AS phone,
                COALESCE(c.email, u.email, '') AS email,
                COALESCE(c.business_name, '') AS organisation
            FROM customers c
            INNER JOIN user u
                ON u.id = c.user_id
            WHERE c.user_id = ?
            LIMIT 1
        ";
        break;

    case 'member':
        $clientSql = "
            SELECT
                m.user_id AS client_id,
                TRIM(CONCAT(
                    COALESCE(u.fname, ''),
                    ' ',
                    COALESCE(u.lname, '')
                )) AS client_name,
                COALESCE(m.loan_limit, 0) AS loan_limit,
                COALESCE(m.phone, '') AS phone,
                COALESCE(m.work_email, u.email, '') AS email,
                COALESCE(m.employer, '') AS organisation
            FROM members m
            INNER JOIN user u
                ON u.id = m.user_id
            WHERE m.user_id = ?
            LIMIT 1
        ";
        break;

    case 'startup':
        // Match the form, which supports startups.id or startups.startup_id.
        $startupIdColumn = loanTableHasColumn($conn, 'startups', 'id')
            ? 'id'
            : 'startup_id';

        $clientSql = "
            SELECT
                s.{$startupIdColumn} AS client_id,
                COALESCE(
                    NULLIF(s.company_name, ''),
                    NULLIF(s.ceo_name, ''),
                    CONCAT('Startup #', s.{$startupIdColumn})
                ) AS client_name,
                0 AS loan_limit,
                COALESCE(s.phone, '') AS phone,
                COALESCE(s.email, '') AS email,
                COALESCE(s.company_name, '') AS organisation
            FROM startups s
            WHERE s.{$startupIdColumn} = ?
            LIMIT 1
        ";
        break;

    case 'organisation':
        $clientSql = "SELECT id AS client_id, company_name AS client_name, 0 AS loan_limit, phone, email, company_name AS organisation FROM organisations WHERE id = ? AND status = 'active' LIMIT 1";
        break;

    default:
        loanRespond(
            false,
            'Invalid client type selected.'
        );
}

$clientStatement = $conn->prepare($clientSql);

if (!$clientStatement) {
    error_log(
        '[New Loan] Client lookup prepare failed: ' .
        $conn->error
    );

    loanRespond(
        false,
        'The selected client could not be checked.',
        [],
        500
    );
}

$clientStatement->bind_param(
    'i',
    $clientId
);

if (!$clientStatement->execute()) {
    $error = $clientStatement->error;
    $clientStatement->close();

    error_log(
        '[New Loan] Client lookup failed: ' .
        $error
    );

    loanRespond(
        false,
        'The selected client could not be loaded.',
        [],
        500
    );
}

$clientResult = $clientStatement->get_result();

if (!$clientResult || $clientResult->num_rows === 0) {
    $clientStatement->close();

    loanRespond(
        false,
        'The selected client was not found.'
    );
}

$client = $clientResult->fetch_assoc();
$clientStatement->close();

// The client's loan limit binds what clients request, not loans an admin
// adds: the form shows the limit, and the admin may go above it.

/*
|--------------------------------------------------------------------------
| Detect optional loan table columns
|--------------------------------------------------------------------------
*/
$hasClientTypeColumn = loanTableHasColumn(
    $conn,
    'loan',
    'client_type'
);

$hasNotesColumn = loanTableHasColumn(
    $conn,
    'loan',
    'notes'
);

/*
|--------------------------------------------------------------------------
| Create loan
|--------------------------------------------------------------------------
*/
try {
    $conn->begin_transaction();

    /*
    |--------------------------------------------------------------------------
    | Lock and check for an existing open loan
    |--------------------------------------------------------------------------
    */
    $blockedStatuses = [
        'PENDING',
        'OUTSTANDING',
        'OVERDUE',
        'ACTIVE',
        'APPROVED',
    ];

    if ($clientType === 'member') {
        // One open loan of each purpose: a salary loan does not block a business loan.
        $duplicateSql = 'SELECT l.id, l.status FROM loan l WHERE l.client_id = ? AND '
            . staff_open_loan_sql('l', $loanPurpose) . ' ORDER BY l.id DESC LIMIT 1 FOR UPDATE';
        $duplicateValues = [$clientId];
        $duplicateTypes = 'i';
    } elseif ($clientType === 'organisation') {
        $duplicateSql = "
            SELECT id, status
            FROM loan
            WHERE organisation_id = ?
              AND status IN (?, ?, ?, ?, ?)
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ";

        $duplicateValues = [
            $clientId,
            $blockedStatuses[0],
            $blockedStatuses[1],
            $blockedStatuses[2],
            $blockedStatuses[3],
            $blockedStatuses[4],
        ];

        $duplicateTypes = 'isssss';
    } elseif ($hasClientTypeColumn) {
        $duplicateSql = "
            SELECT id, status
            FROM loan
            WHERE client_id = ?
              AND client_type = ?
              AND status IN (?, ?, ?, ?, ?)
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ";

        $duplicateValues = [
            $clientId,
            $clientType,
            $blockedStatuses[0],
            $blockedStatuses[1],
            $blockedStatuses[2],
            $blockedStatuses[3],
            $blockedStatuses[4],
        ];

        $duplicateTypes = 'issssss';
    } else {
        $duplicateSql = "
            SELECT id, status
            FROM loan
            WHERE client_id = ?
              AND organisation_id IS NULL
              AND status IN (?, ?, ?, ?, ?)
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ";

        $duplicateValues = [
            $clientId,
            $blockedStatuses[0],
            $blockedStatuses[1],
            $blockedStatuses[2],
            $blockedStatuses[3],
            $blockedStatuses[4],
        ];

        $duplicateTypes = 'isssss';
    }

    $duplicateStatement = $conn->prepare(
        $duplicateSql
    );

    if (!$duplicateStatement) {
        throw new RuntimeException(
            'The existing-loan check could not be prepared.'
        );
    }

    loanBindParams(
        $duplicateStatement,
        $duplicateTypes,
        $duplicateValues
    );

    if (!$duplicateStatement->execute()) {
        throw new RuntimeException(
            'The existing-loan check failed.'
        );
    }

    $duplicateResult = $duplicateStatement->get_result();

    if (
        $duplicateResult &&
        $duplicateResult->num_rows > 0
    ) {
        $existingLoan = $duplicateResult->fetch_assoc();
        $duplicateStatement->close();

        $conn->rollback();

        loanRespond(
            false,
            sprintf(
                'This client already has loan #%d with status %s.',
                (int)$existingLoan['id'],
                strtoupper((string)$existingLoan['status'])
            ),
            [
                'existing_loan_id' =>
                    (int)$existingLoan['id'],

                'existing_status' =>
                    strtoupper((string)$existingLoan['status']),
            ]
        );
    }

    $duplicateStatement->close();

    /*
    |--------------------------------------------------------------------------
    | Build INSERT statement
    |--------------------------------------------------------------------------
    */
    $insertColumns = [
        'amount',
        'interest_rate',
        'client_id',
    ];

    $insertTypes = 'ddi';

    $insertValues = [
        $amount,
        $interestRate,
        $clientId,
    ];

    if ($hasClientTypeColumn) {
        $insertColumns[] = 'client_type';
        $insertTypes    .= 's';
        $insertValues[]  = $clientType;
    }

    if ($loanPurpose !== '') {
        $insertColumns[] = 'loan_purpose';
        $insertTypes    .= 's';
        $insertValues[]  = $loanPurpose;
    }

    $insertColumns[] = 'status';
    $insertTypes    .= 's';
    $insertValues[]  = $status;

    $insertColumns[] = 'interest';
    $insertTypes    .= 'd';
    $insertValues[]  = $interest;

    $insertColumns[] = 'due_date';
    $insertTypes    .= 's';
    $insertValues[]  = $dueDate;

    $insertColumns[] = 'loan_balance';
    $insertTypes    .= 'd';
    $insertValues[]  = $loanBalance;

    $insertColumns[] = 'loan_period';
    $insertTypes    .= 'i';
    $insertValues[]  = $loanPeriod;

    $insertColumns[] = 'datetime';
    $insertTypes    .= 's';
    $insertValues[]  = $createdAt;

    if ($hasNotesColumn) {
        $insertColumns[] = 'notes';
        $insertTypes    .= 's';
        $insertValues[]  = $notes;
    }

    if (loanTableHasColumn($conn, 'loan', 'expected_impact')) {
        $insertColumns[] = 'expected_impact';
        $insertTypes    .= 's';
        $insertValues[]  = $expectedImpact;
    }

    foreach (loan_existing_loans_columns($existingLoans) as $column => [$type, $value]) {
        if (loanTableHasColumn($conn, 'loan', $column)) {
            $insertColumns[] = $column;
            $insertTypes    .= $type;
            $insertValues[]  = $value;
        }
    }

    $placeholders = implode(
        ', ',
        array_fill(
            0,
            count($insertColumns),
            '?'
        )
    );

    $insertSql = sprintf(
        'INSERT INTO loan (%s) VALUES (%s)',
        implode(', ', $insertColumns),
        $placeholders
    );

    $insertStatement = $conn->prepare(
        $insertSql
    );

    if (!$insertStatement) {
        throw new RuntimeException(
            'The loan record could not be prepared: ' .
            $conn->error
        );
    }

    loanBindParams(
        $insertStatement,
        $insertTypes,
        $insertValues
    );

    if (!$insertStatement->execute()) {
        throw new RuntimeException(
            'The loan could not be saved: ' .
            $insertStatement->error
        );
    }

    $loanId = (int)$insertStatement->insert_id;

    $insertStatement->close();

    if ($loanId <= 0) {
        throw new RuntimeException(
            'The loan was not assigned a valid record number.'
        );
    }

    // Organisation loans: record the organisation so every page can tell this
    // loan apart from a customer or staff loan with the same client id.
    if ($clientType === 'organisation') {
        $organisationStatement = $conn->prepare('UPDATE loan SET organisation_id = ? WHERE id = ?');
        $organisationStatement->bind_param('ii', $clientId, $loanId);
        if (!$organisationStatement->execute()) {
            throw new RuntimeException('The organisation could not be linked to the loan.');
        }
        $organisationStatement->close();
    }

    if ($business !== null) {
        staff_business_save($conn, $clientId, $business);
    }

    // Loan type (standard / LPO / asset financing) and its documents.
    $typeStatement = $conn->prepare('UPDATE loan SET loan_type = ?, financing_party = ? WHERE id = ?');
    $partyValue = $financingParty !== '' ? $financingParty : null;
    $typeStatement->bind_param('ssi', $loanType, $partyValue, $loanId);
    $typeStatement->execute();
    $typeStatement->close();
    $attachmentPaths = loan_attachments_save($conn, $loanId, $attachmentFiles, (int)$_SESSION['logged_in']);

    // Customer and staff loans: save the product's terms and figures on the loan.
    if ($product) {
        [$productColumns, $productTypes, $productValues] = loan_product_existing_columns(
            $conn,
            loan_product_request_columns($product, $amount) + ['requested_amount' => ['d', $amount]]
        );

        $productStatement = $conn->prepare(
            'UPDATE loan SET ' . implode(' = ?, ', $productColumns) . ' = ? WHERE id = ?'
        );

        $productValues[] = $loanId;
        loanBindParams($productStatement, $productTypes . 'i', $productValues);

        if (!$productStatement->execute()) {
            throw new RuntimeException(
                'The loan product terms could not be saved: ' . $productStatement->error
            );
        }

        $productStatement->close();

        $productQuote = loan_product_quote($product, $amount);
        $interest     = $productQuote['interest'];
        $loanBalance  = $productQuote['total_repayment'];
        $dueDate      = loan_term_due_date($product['period'], $product['period_unit']);
    }

    // Automatically assign the least-busy loan officer so the new request does
    // not sit unassigned in the reviewer queue.
    $assignedOfficerId = loan_finalize_new_request($conn, $loanId, $clientType);

    $conn->commit();

    loanRespond(
        true,
        'Loan successfully added and submitted for approval.',
        [
            'loan_id'       => $loanId,
            'client_type'   => $clientType,
            'client_id'     => $clientId,
            'client_name'   =>
                (string)($client['client_name'] ?? ''),

            'amount'        => $amount,
            'interest_rate' => $interestRate,
            'interest'      => $interest,
            'loan_balance'  => $loanBalance,
            'loan_period'   => $loanPeriod,
            'loan_product'  => $product ? $product['name'] : null,
            'loan_type'     => $loanType,
            'attachments'   => count($attachmentFiles),
            'status'        => $status,
            'due_date'      => $dueDate,
            'redirect'      => 'pending_loans.php',
        ],
        201
    );
} catch (Throwable $exception) {
    loan_attachments_discard($attachmentPaths ?? []);
    try {
        $conn->rollback();
    } catch (Throwable $rollbackException) {
        error_log(
            '[New Loan] Rollback failed: ' .
            $rollbackException->getMessage()
        );
    }

    error_log(
        '[New Loan] ' .
        $exception->getMessage()
    );

    loanRespond(
        false,
        'The loan could not be created due to a server error.',
        [],
        500
    );
}

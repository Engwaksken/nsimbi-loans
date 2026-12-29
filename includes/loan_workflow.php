<?php
declare(strict_types=1);

/**
 * Shared loan workflow helpers.
 *
 * New loan requests must:
 *  - be recorded with the correct client type (customer, member or startup),
 *  - be assigned to a loan officer automatically, and
 *  - remain PENDING until a reviewer approves them.
 *
 * The helpers below are defensive: they check for optional columns first so an
 * older database can still create loans instead of throwing a fatal error.
 */

function loan_table_has_column(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];

    $key = strtolower($table . '.' . $column);

    // Only "yes" is remembered: a missing column may be added later in the request.
    if (isset($cache[$key])) {
        return true;
    }

    $stmt = $conn->prepare("
        SELECT 1
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    if ($exists) {
        $cache[$key] = true;
    }
    return $exists;
}

/**
 * Detect what kind of client a loan belongs to.
 * Only used when the caller does not already know the type.
 */
function loan_resolve_client_type(mysqli $conn, int $clientId): string
{
    if ($clientId <= 0) {
        return 'unknown';
    }

    $checks = [
        'customer' => ["SELECT 1 FROM customers WHERE user_id = ? LIMIT 1", 'user_id'],
        'member'   => ["SELECT 1 FROM members WHERE user_id = ? LIMIT 1", 'user_id'],
        'startup'  => ["SELECT 1 FROM startups WHERE %s = ? LIMIT 1", 'startup_key'],
    ];

    foreach ($checks as $type => $check) {
        [$sql, $kind] = $check;

        if ($kind === 'startup_key') {
            $column = loan_table_has_column($conn, 'startups', 'startup_id')
                ? 'startup_id'
                : (loan_table_has_column($conn, 'startups', 'id') ? 'id' : '');

            if ($column === '') {
                continue;
            }

            $sql = sprintf($sql, $column);
        }

        $stmt = $conn->prepare($sql);

        if (!$stmt) {
            continue;
        }

        $stmt->bind_param('i', $clientId);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        if ($found) {
            return $type;
        }
    }

    return 'unknown';
}

/**
 * The startup behind a loan, or null. Startup loans store startups.id; older
 * records may hold startups.startup_id (the sign-in user's id) instead.
 */
function loan_startup(mysqli $conn, int $clientId): ?array
{
    foreach (['id', 'startup_id'] as $column) {
        if ($clientId <= 0 || !loan_table_has_column($conn, 'startups', $column)) {
            continue;
        }
        $stmt = $conn->prepare("SELECT * FROM startups WHERE `{$column}` = ? LIMIT 1");
        $stmt->bind_param('i', $clientId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            return $row;
        }
    }
    return null;
}

/**
 * JOIN condition linking a startup (alias $st) to its own loans (alias $l), by
 * the same rule as loan_startup(). Startup, organisation and user ids overlap,
 * so the loan's type decides; loans with no type recorded are older ones, which
 * hold startups.startup_id.
 */
function loan_startup_on(mysqli $conn, string $l = 'l', string $st = 'st'): string
{
    $guard = "{$l}.organisation_id IS NULL AND ";
    $byId = "{$st}.id = {$l}.client_id";
    if (!loan_table_has_column($conn, 'startups', 'startup_id')) {
        return loan_table_has_column($conn, 'loan', 'client_type')
            ? "{$guard}LOWER(TRIM(COALESCE({$l}.client_type, ''))) = 'startup' AND {$byId}"
            : $guard . $byId;
    }
    $byUser = "{$st}.startup_id = {$l}.client_id";
    if (!loan_table_has_column($conn, 'loan', 'client_type')) {
        return "{$guard}({$byUser} OR ({$byId} AND NOT EXISTS (SELECT 1 FROM user ux WHERE ux.id = {$l}.client_id)))";
    }
    $type = "LOWER(TRIM(COALESCE({$l}.client_type, '')))";
    return "{$guard}(({$type} = 'startup' AND ({$byId} OR ({$byUser}"
        . " AND NOT EXISTS (SELECT 1 FROM startups sx WHERE sx.id = {$l}.client_id))))"
        . " OR ({$type} IN ('', 'unknown') AND {$byUser}))";
}

/**
 * Extra JOIN condition for customers and members: keeps a startup's or
 * organisation's loan from matching a person whose user id is the same number.
 */
function loan_person_on(mysqli $conn, string $l = 'l'): string
{
    return "{$l}.organisation_id IS NULL" . (loan_table_has_column($conn, 'loan', 'client_type')
        ? " AND LOWER(TRIM(COALESCE({$l}.client_type, ''))) NOT IN ('startup', 'organisation')"
        : '');
}

/**
 * Who a loan (or top-up) belongs to. client_id is a user id only for customers
 * and staff; never look a startup or organisation up in the user table.
 *
 * @param array $loan row with client_id, client_type and organisation_id
 * @return array{name: string, email: string, user_id: int} user_id is the sign-in account (0 when there is none)
 */
function loan_borrower(mysqli $conn, array $loan): array
{
    $clientId = (int)($loan['client_id'] ?? 0);
    $organisationId = (int)($loan['organisation_id'] ?? 0);
    $type = $organisationId > 0 ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
    $name = $email = '';
    $userId = 0;

    if ($type === 'organisation') {
        require_once __DIR__ . '/organisations.php';
        $org = organisation_find($conn, $organisationId ?: $clientId);
        $name = trim((string)($org['company_name'] ?? ''));
        $email = trim((string)($org['email'] ?? ''));
    } elseif ($type === 'startup') {
        $startup = loan_startup($conn, $clientId);
        $name = trim((string)($startup['company_name'] ?? '')) ?: trim((string)($startup['ceo_name'] ?? ''));
        $email = trim((string)($startup['email'] ?? ''));
        $userId = (int)($startup['startup_id'] ?? 0);
    } else {
        $stmt = $conn->prepare('SELECT fname, lname, email FROM user WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $clientId);
        $stmt->execute();
        if ($user = $stmt->get_result()->fetch_assoc()) {
            $name = trim((string)$user['fname'] . ' ' . (string)$user['lname']);
            $email = trim((string)$user['email']);
            $userId = $clientId;
        }
        $stmt->close();
    }
    return ['name' => $name !== '' ? $name : 'Client #' . $clientId, 'email' => $email, 'user_id' => $userId];
}

/** A staff member's business loan (they may also hold a salary loan; includes/staff_business_loans.php). */
function loan_is_staff_business(array $loan): bool
{
    return strtolower(trim((string)($loan['loan_purpose'] ?? ''))) === 'business';
}

/** Client type as shown on admin pages: staff business loans are marked. */
function loan_client_type_label(array $loan, string $type): string
{
    return ucfirst($type) . (strtolower($type) === 'member' && loan_is_staff_business($loan) ? ' - business' : '');
}

/**
 * Assign a loan to the loan officer with the smallest active workload.
 * Existing manual assignments are never overwritten.
 *
 * @return int The officer id now assigned to the loan (0 when none exists).
 */
function loan_assign_officer(mysqli $conn, int $loanId): int
{
    if ($loanId <= 0) {
        return 0;
    }

    if (!loan_table_has_column($conn, 'loan', 'assigned_officer_id')) {
        return 0;
    }

    // District rules first: the loan goes to its client's officer
    // (includes/officer_assignment.php). The least-busy officer below is only
    // used when no rules are set up.
    require_once __DIR__ . '/officer_assignment.php';
    $byDistrict = officer_assign_loan($conn, $loanId);
    if ($byDistrict > 0) {
        return $byDistrict;
    }

    $activeStatuses = "'PENDING','INFO_REQUESTED','INFO_PROVIDED','OUTSTANDING','OVERDUE','ACTIVE','APPROVED'";
    $userStatusSql = loan_table_has_column($conn, 'user', 'status')
        ? ' AND COALESCE(u.status, 1) = 1'
        : '';

    $stmt = $conn->prepare("
        SELECT u.id
        FROM user u
        LEFT JOIN loan l
            ON l.assigned_officer_id = u.id
           AND UPPER(TRIM(COALESCE(l.status, ''))) IN ({$activeStatuses})
        WHERE u.role = 2{$userStatusSql}
        GROUP BY u.id
        ORDER BY COUNT(l.id) ASC, u.id ASC
        LIMIT 1
    ");

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $officerId = (int)($row['id'] ?? 0);

    if ($officerId <= 0) {
        return 0;
    }

    $update = $conn->prepare("
        UPDATE loan
        SET assigned_officer_id = ?
        WHERE id = ?
          AND (assigned_officer_id IS NULL OR assigned_officer_id = 0)
    ");

    if (!$update) {
        return 0;
    }

    $update->bind_param('ii', $officerId, $loanId);
    $update->execute();
    $assigned = $update->affected_rows > 0;
    $update->close();

    if ($assigned) {
        return $officerId;
    }

    // If the loan already had an officer, return that officer instead.
    $current = $conn->prepare("SELECT assigned_officer_id FROM loan WHERE id = ? LIMIT 1");

    if (!$current) {
        return 0;
    }

    $current->bind_param('i', $loanId);
    $current->execute();
    $existing = $current->get_result()->fetch_assoc();
    $current->close();

    return (int)($existing['assigned_officer_id'] ?? 0);
}

/**
 * Statuses of loans whose money has not been sent to the borrower. They are
 * never part of the disbursed, outstanding or overdue figures. An APPROVED loan
 * is "Approved - Pending Disbursement" until the payout is recorded on the
 * Disbursement page, which makes it OUTSTANDING.
 */
const LOAN_NOT_DISBURSED_STATUSES = [
    'PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED',
    'DECLINED', 'DENIED', 'REJECTED', 'CANCELLED', 'DELETED',
];

/** SQL condition: the loan was paid out to the borrower. $column is the status column, e.g. 'l.status'. */
function loan_disbursed_sql(string $column = 'status'): string
{
    return "UPPER(TRIM(COALESCE({$column}, ''))) NOT IN ('" . implode("','", LOAN_NOT_DISBURSED_STATUSES) . "')";
}

/** Same rule as loan_disbursed_sql() for a status already read. */
function loan_is_disbursed(?string $status): bool
{
    return !in_array(strtoupper(trim((string)$status)), LOAN_NOT_DISBURSED_STATUSES, true);
}

/** Status as staff read it: APPROVED is shown as waiting for its payout. */
function loan_status_label(?string $status): string
{
    $status = strtoupper(trim((string)$status));
    return $status === 'APPROVED' ? 'APPROVED - PENDING DISBURSEMENT' : $status;
}

/** A balance under this (UGX) is a rounding remainder: the loan is paid. */
const LOAN_PAID_BELOW = 1;

/**
 * Fully paid loans (balance under UGX 1) that are still marked overdue,
 * defaulted or outstanding are cleared. Older repayment paths lowered the
 * balance without changing the status, and interest rounding can leave a
 * few cents, so these stayed on the Overdue page. Outstanding loans are only
 * cleared once past due and with at least one successful payment, so a new
 * loan whose balance is not set yet is never touched. Loans whose balance
 * is unknown (NULL) are left alone. Safe on every page load: once fixed the
 * update matches nothing. Returns how many loans were cleared.
 */
function loan_clear_paid_overdue(mysqli $conn): int
{
    try {
        $paid = 'loan_balance IS NOT NULL AND loan_balance < ' . LOAN_PAID_BELOW;
        $zero = '';
        foreach (['outstanding_balance', 'interest_balance', 'principal_balance'] as $column) {
            $zero .= loan_table_has_column($conn, 'loan', $column) ? ", {$column} = 0" : '';
        }
        $conn->query("
            UPDATE loan SET status = 'CLEARED', loan_balance = 0{$zero}
            WHERE {$paid}
              AND (
                UPPER(TRIM(COALESCE(status, ''))) IN ('OVERDUE', 'DEFAULTED')
                OR (
                    UPPER(TRIM(COALESCE(status, ''))) = 'OUTSTANDING'
                    AND due_date IS NOT NULL AND DATE(due_date) < CURDATE()
                    AND EXISTS (SELECT 1 FROM payments p WHERE p.loan_id = loan.id AND UPPER(p.status) = 'SUCCESSFUL')
                )
              )
        ");
        $cleared = max(0, (int)$conn->affected_rows);
        if ($cleared > 0) {
            error_log("Cleared {$cleared} fully paid loan(s) that were still marked overdue.");
        }
        return $cleared;
    } catch (Throwable $e) {
        error_log('Clearing paid overdue loans failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Assign any pending loan requests that were created before automatic
 * assignment was enabled. Safe to call on every page load: once every loan
 * has an owner the lookup returns no rows.
 */
function loan_backfill_pending_assignments(mysqli $conn, int $limit = 200): int
{
    if (!loan_table_has_column($conn, 'loan', 'assigned_officer_id')) {
        return 0;
    }

    $limit = max(1, min(1000, $limit));

    $stmt = $conn->prepare("
        SELECT id
        FROM loan
        WHERE UPPER(TRIM(COALESCE(status, ''))) = 'PENDING'
          AND (assigned_officer_id IS NULL OR assigned_officer_id = 0)
        ORDER BY id ASC
        LIMIT {$limit}
    ");

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $ids = [];

    while ($row = $result->fetch_assoc()) {
        $ids[] = (int)$row['id'];
    }

    $stmt->close();

    $assigned = 0;

    foreach ($ids as $loanId) {
        if (loan_assign_officer($conn, $loanId) > 0) {
            $assigned++;
        }
    }

    return $assigned;
}

/**
 * Finish setting up a newly created loan request.
 *
 * @param string $clientType customer|member|startup|organisation
 * @return int Assigned officer id (0 when no officer could be assigned).
 */
function loan_finalize_new_request(mysqli $conn, int $loanId, string $clientType = ''): int
{
    if ($loanId <= 0) {
        return 0;
    }

    $clientType = strtolower(trim($clientType));

    if (!in_array($clientType, ['customer', 'member', 'startup', 'organisation'], true)) {
        $clientType = '';
    }

    if ($clientType !== '' && loan_table_has_column($conn, 'loan', 'client_type')) {
        $update = $conn->prepare("
            UPDATE loan
            SET client_type = ?
            WHERE id = ?
              AND (client_type IS NULL OR TRIM(client_type) = '')
        ");

        if ($update) {
            $update->bind_param('si', $clientType, $loanId);
            $update->execute();
            $update->close();
        }
    }

    $officerId = loan_assign_officer($conn, $loanId);

    // Email administrators once the response is sent (skipped if the insert is rolled back).
    require_once __DIR__ . '/loan_notifications.php';
    loan_notify_new_request($conn, $loanId);
    // Tell the client it was received and where to track it.
    loan_notify_client_received($conn, $loanId);

    return $officerId;
}

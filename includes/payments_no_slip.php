<?php
declare(strict_types=1);

/*
 * Finance > Payments Without Slips (admin/payments_no_slip.php): payments
 * counted as paid that have no payment slip, grouped by how they were entered.
 *
 * Until 29 December 2026 the Pay button on a client's My Loans page marked
 * payments successful at once, with nobody checking. Who entered a payment was
 * not stored, but each page filled in different columns:
 *   client   Pay button: the borrower's user_id with a method or reference,
 *            and no review or receipt
 *   unclear  user_id only: the old staff Add Payment page (until 1 December
 *            2026) and the old mobile app (until 21 November 2026) look alike
 *   checked  approved or recorded by staff under Payment Slips, without a slip
 *   staff    the staff repayment forms: no user_id, or a receipt was issued
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/payment_slips.php';

const NO_SLIP_GROUPS = [
    'client'  => 'Entered by client',
    'unclear' => 'Not sure who entered it',
    'checked' => 'Approved by staff',
    'staff'   => 'Recorded by staff',
];

/** FROM and WHERE for the list, plus the SQL that names each payment's group and reads its reference. */
function no_slip_sql(mysqli $conn): array
{
    payment_slips_ensure_schema($conn);
    $receipts = $conn->query("SHOW TABLES LIKE 'receipts'")->num_rows > 0 && loan_table_has_column($conn, 'receipts', 'payment_id');
    $reference = "NULLIF(TRIM(COALESCE(p.transaction_reference, '')), '')";
    if (loan_table_has_column($conn, 'payments', 'reference')) {
        $reference = "COALESCE({$reference}, NULLIF(TRIM(COALESCE(p.reference, '')), ''))";
    }
    $hasReceipt = $receipts ? 'EXISTS (SELECT 1 FROM receipts r WHERE r.payment_id = p.id)' : '0';
    $receiptBy = $receipts && loan_table_has_column($conn, 'receipts', 'created_by')
        ? '(SELECT MAX(r.created_by) FROM receipts r WHERE r.payment_id = p.id)' : 'NULL';
    return [
        'from' => "FROM payments p LEFT JOIN loan l ON l.id = p.loan_id
            WHERE COALESCE(p.slip_path, '') = ''
              AND UPPER(TRIM(COALESCE(p.status, ''))) NOT IN ('PENDING','REJECTED','FAILED','CANCELLED','REVERSED','DECLINED')",
        'group' => "CASE WHEN COALESCE(p.reviewed_by, 0) > 0 THEN 'checked'
            WHEN COALESCE(p.user_id, 0) = 0 OR {$hasReceipt} THEN 'staff'
            WHEN TRIM(COALESCE(p.payment_method, '')) <> '' OR {$reference} IS NOT NULL THEN 'client'
            ELSE 'unclear' END",
        'reference' => $reference,
        'staff' => "COALESCE(NULLIF(p.reviewed_by, 0), {$receiptBy})",
    ];
}

/** SQL (with its values) limiting payments to a period; null means open. */
function no_slip_period(?string $from, ?string $to): array
{
    $sql = '';
    $values = [];
    foreach ([['>=', $from], ['<=', $to]] as [$compare, $date]) {
        if ($date !== null) {
            $sql .= " AND DATE(p.datetime) {$compare} ?";
            $values[] = $date;
        }
    }
    return [$sql, $values];
}

function no_slip_query(mysqli $conn, string $sql, array $values): array
{
    $stmt = $conn->prepare($sql);
    if ($values) {
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** @return array<string, array{count: int, amount: float}> per group */
function no_slip_totals(mysqli $conn, ?string $from = null, ?string $to = null): array
{
    $sql = no_slip_sql($conn);
    [$period, $values] = no_slip_period($from, $to);
    $totals = array_fill_keys(array_keys(NO_SLIP_GROUPS), ['count' => 0, 'amount' => 0.0]);
    foreach (no_slip_query($conn, "SELECT {$sql['group']} AS grp, COUNT(*) AS c, COALESCE(SUM(p.amount), 0) AS amount {$sql['from']}{$period} GROUP BY grp", $values) as $row) {
        $totals[$row['grp']] = ['count' => (int)$row['c'], 'amount' => (float)$row['amount']];
    }
    return $totals;
}

/** Payments in a group, newest first, with the borrower's and staff member's names. $limit 0 = all. */
function no_slip_payments(mysqli $conn, string $group, ?string $from = null, ?string $to = null, int $limit = 0, int $offset = 0): array
{
    $sql = no_slip_sql($conn);
    [$period, $values] = no_slip_period($from, $to);
    $rows = no_slip_query($conn, "SELECT p.id AS payment_id, p.loan_id, p.amount AS paid, p.datetime AS paid_at, p.payment_method,
            {$sql['reference']} AS payment_ref, {$sql['staff']} AS staff_id, l.*
        {$sql['from']} AND {$sql['group']} = ?{$period}
        ORDER BY p.id DESC" . ($limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : ''), [$group, ...$values]);
    $borrowers = $staff = [];
    foreach ($rows as &$row) {
        $loanId = (int)$row['loan_id'];
        $row['found'] = $row['id'] !== null;
        $row['borrower'] = $borrowers[$loanId] ??= $row['found'] ? loan_borrower($conn, $row)['name'] : 'Loan not found';
        $staffId = (int)$row['staff_id'];
        $row['staff_name'] = $staff[$staffId] ??= $staffId > 0
            ? trim((string)($conn->query("SELECT CONCAT_WS(' ', fname, lname) FROM user WHERE id = {$staffId}")->fetch_row()[0] ?? '')) : '';
        $row['method'] = PAYMENT_METHODS[$row['payment_method']] ?? (string)$row['payment_method'];
    }
    unset($row);
    return $rows;
}

/** A value for a CSV cell: text that a spreadsheet would run as a formula is quoted. */
function no_slip_csv_cell(string $value): string
{
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

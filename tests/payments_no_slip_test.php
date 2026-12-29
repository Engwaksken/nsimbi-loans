<?php
declare(strict_types=1);

/**
 * Checks how payments without a slip are grouped (includes/payments_no_slip.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=noslip_test php tests/payments_no_slip_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!str_contains(strtolower((string)getenv('DB_NAME')), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain \"test\".\n");
    exit(2);
}
require dirname(__DIR__) . '/includes/database.php';
require dirname(__DIR__) . '/includes/payments_no_slip.php';
$conn->query('DROP TABLE IF EXISTS user, loan, payments, receipts');
$conn->query('CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(100))');
$conn->query("INSERT INTO user VALUES (30,'Ann','Client',''), (12,'Ruth','Officer','')");
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, client_id INT, client_type VARCHAR(20), organisation_id INT NULL, loan_balance DECIMAL(14,2), status VARCHAR(30))');
$conn->query("INSERT INTO loan VALUES (5, 30, 'customer', NULL, 900, 'OUTSTANDING')");
$conn->query('CREATE TABLE payments (id INT PRIMARY KEY, loan_id INT, user_id INT NULL, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME NULL, payment_method VARCHAR(40) NULL, reference VARCHAR(100) NULL)');
payment_slips_ensure_schema($conn);
$conn->query("INSERT INTO payments (id, loan_id, user_id, amount, status, datetime, payment_method, reference, slip_path, reviewed_by) VALUES
    (1, 5, 30, 10, 'SUCCESSFUL', '2026-12-10 09:00:00', 'Mobile Money', '', NULL, NULL),
    (2, 5, 30, 20, 'SUCCESSFUL', '2026-11-05 09:00:00', NULL, 'MP1', NULL, NULL),
    (3, 5, 30, 40, 'SUCCESSFUL', '2026-11-06 09:00:00', NULL, NULL, NULL, NULL),
    (4, 5, NULL, 80, 'SUCCESSFUL', '2026-12-11 09:00:00', NULL, NULL, NULL, NULL),
    (5, 5, 30, 160, 'SUCCESSFUL', '2026-12-12 09:00:00', 'cash', 'R', NULL, 12),
    (6, 5, 30, 320, 'SUCCESSFUL', '2026-12-12 09:00:00', 'cash', 'R', '30/slip.png', 12),
    (7, 5, 30, 640, 'PENDING', '2026-12-12 09:00:00', 'cash', 'R', NULL, NULL),
    (8, 5, 30, 640, 'REJECTED', '2026-12-12 09:00:00', 'cash', 'R', NULL, 12),
    (9, 99, 30, 1280, 'SUCCESSFUL', NULL, 'cash', '', '', NULL)");

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
$ids = static fn(string $group, ?string $from = null, ?string $to = null): string => implode(',', array_column(no_slip_payments($conn, $group, $from, $to), 'payment_id'));

check('works without a receipts table', $ids('client') === '9,2,1', $ids('client'));
$conn->query('CREATE TABLE receipts (id INT AUTO_INCREMENT PRIMARY KEY, payment_id INT, created_by INT)');
$conn->query('INSERT INTO receipts (payment_id, created_by) VALUES (4, 12)');
check('client: method or reference and nobody checked', $ids('client') === '9,2,1', $ids('client'));
check('unclear: only the borrower stored', $ids('unclear') === '3', $ids('unclear'));
check('checked: staff approved without a slip', $ids('checked') === '5', $ids('checked'));
check('staff: repayment forms', $ids('staff') === '4', $ids('staff'));
check('staff name from the review and the receipt', no_slip_payments($conn, 'checked')[0]['staff_name'] === 'Ruth Officer' && no_slip_payments($conn, 'staff')[0]['staff_name'] === 'Ruth Officer');
$client = no_slip_payments($conn, 'client');
check('borrower name, and a deleted loan', $client[2]['borrower'] === 'Ann Client' && $client[0]['borrower'] === 'Loan not found', array_column($client, 'borrower'));
check('period includes its last day', $ids('client', '2026-12-01', '2026-12-10') === '1', $ids('client', '2026-12-01', '2026-12-10'));
check('paging', array_column(no_slip_payments($conn, 'client', null, null, 1, 1), 'payment_id') == [2]);
$totals = no_slip_totals($conn);
check('totals match the lists', $totals['client'] === ['count' => 3, 'amount' => 1310.0] && array_sum(array_column($totals, 'count')) === 6, $totals);
check('formula text is made safe in the download', no_slip_csv_cell('=1+1') === "'=1+1" && no_slip_csv_cell('MP1') === 'MP1');

echo $failed ? "{$failed} check(s) FAILED.\n" : "All checks passed.\n";
exit($failed ? 1 : 0);

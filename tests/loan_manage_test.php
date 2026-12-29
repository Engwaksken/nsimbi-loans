<?php
declare(strict_types=1);

/**
 * Checks admins editing and deleting loans (includes/loan_manage.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=manage_test php tests/loan_manage_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Emails are caught here, never sent. Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!str_contains(strtolower((string)getenv('DB_NAME')), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain \"test\".\n");
    exit(2);
}
$emails = [];
function sendEmail($to, $subject, $body, $altBody = '', $bccList = [])
{
    $GLOBALS['emails'][] = $altBody;
    return true;
}
require dirname(__DIR__) . '/includes/database.php';
require dirname(__DIR__) . '/includes/loan_manage.php';
require dirname(__DIR__) . '/includes/yo_payments.php';
$conn->query('DROP TABLE IF EXISTS user, customers, loan, payments, loan_audit_trail, client_notifications, loan_topup_requests, yo_payouts');
$conn->query('CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(100))');
$conn->query("INSERT INTO user VALUES (30,'Ann','Client','ann@example.test')");
$conn->query('CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, email VARCHAR(50))');
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, client_id INT, client_type VARCHAR(20), organisation_id INT NULL, amount DECIMAL(14,2), interest DECIMAL(14,2), loan_balance DECIMAL(14,2) NULL,
    outstanding_balance DECIMAL(14,2) NULL, interest_balance DECIMAL(14,2) NULL, principal_balance DECIMAL(14,2) NULL, sur_charge DECIMAL(14,2) DEFAULT 0, penalty_periods_charged INT DEFAULT 0,
    installment_count INT NULL, installment_amount DECIMAL(14,2) NULL, status VARCHAR(30), due_date DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$conn->query('CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT, reason TEXT,
    old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
yo_ensure_schema($conn);

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
/** 100,000 + 10,000 interest, with 30,000 repaid; $penalty charged on top. */
function add_loan(mysqli $conn, int $id, string $status = 'OUTSTANDING', string $due = '2099-01-01', float $penalty = 0): array
{
    $conn->query("REPLACE INTO loan (id, client_id, client_type, organisation_id, amount, interest, loan_balance, outstanding_balance, interest_balance, principal_balance, sur_charge, penalty_periods_charged, installment_count, installment_amount, status, due_date, updated_at)
        VALUES ({$id}, 30, 'customer', NULL, 100000, 10000, 80000 + {$penalty}, 80000 + {$penalty}, 0, 80000, {$penalty}, " . ($penalty > 0 ? 2 : 0) . ", 2, 55000, '{$status}', '{$due}', NULL)");
    return loan($conn, $id);
}
function loan(mysqli $conn, int $id): array
{
    return $conn->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc();
}
function edit(mysqli $conn, array $loan, array $in, int $role = 1, bool $notify = false): string
{
    try {
        loan_manage_edit($conn, (int)$loan['id'], 5, $role, $in + ['amount' => (float)$loan['amount'], 'interest' => (float)$loan['interest'], 'penalties' => loan_manage_penalties($loan),
            'due_date' => substr((string)$loan['due_date'], 0, 10), 'was' => loan_manage_was($loan)], 'Typed wrongly', $notify);
        return '';
    } catch (DomainException $e) {
        return $e->getMessage();
    }
}
function delete(mysqli $conn, int $id, int $role = 1, string $reason = 'Entered twice', bool $notify = false): string
{
    try { loan_manage_delete($conn, $id, 5, $role, $reason, $notify); return ''; } catch (DomainException $e) { return $e->getMessage(); }
}
$money = static fn(array $l): array => [(float)$l['loan_balance'], (float)$l['outstanding_balance'], (float)$l['interest_balance'], (float)$l['principal_balance'], $l['status']];

$r = edit($conn, add_loan($conn, 1), ['amount' => 150000, 'interest' => 15000], 1, true);
$l = loan($conn, 1);
check('higher amount: what was repaid still counts', $r === '' && $money($l) === [135000.0, 135000.0, 0.0, 135000.0, 'OUTSTANDING'], [$r, $l]);
check('installment follows', (float)$l['installment_amount'] === 82500.0, $l['installment_amount']);
$log = $conn->query('SELECT * FROM loan_audit_trail')->fetch_all(MYSQLI_ASSOC);
check('logged with the old and new figures', count($log) === 1 && $log[0]['action'] === 'loan_edited' && str_contains($log[0]['comments'], '100,000') && $log[0]['reason'] === 'Typed wrongly', $log);
check('borrower told, without the reason', count($emails) === 1 && str_contains($emails[0], '135,000') && !str_contains($emails[0], 'Typed'), $emails);
edit($conn, add_loan($conn, 2), ['interest' => 40000]);
check('higher interest is owed as interest', $money(loan($conn, 2)) === [110000.0, 110000.0, 10000.0, 100000.0, 'OUTSTANDING'], loan($conn, 2));
check('cannot go below what was repaid', str_contains(edit($conn, add_loan($conn, 3), ['amount' => 20000, 'interest' => 5000]), '30,000') && (float)loan($conn, 3)['loan_balance'] === 80000.0);
edit($conn, add_loan($conn, 4), ['due_date' => '2020-01-01']);
check('past due date makes it overdue', loan($conn, 4)['status'] === 'OVERDUE');
edit($conn, add_loan($conn, 5, 'OVERDUE', '2020-01-01', 6000), ['due_date' => '2099-01-01', 'penalties' => 0]);
$l = loan($conn, 5);
check('later due date and no penalties: outstanding again', $money($l) === [80000.0, 80000.0, 0.0, 80000.0, 'OUTSTANDING'] && (int)$l['penalty_periods_charged'] === 0, $l);
edit($conn, add_loan($conn, 6, 'OVERDUE', '2020-01-01', 6000), ['penalties' => 1000]);
$l = loan($conn, 6);
check('lower penalties, still late: not charged again', $money($l) === [81000.0, 81000.0, 0.0, 80000.0, 'OVERDUE'] && (int)$l['penalty_periods_charged'] === 2, $l);
check('penalties cannot be raised', edit($conn, add_loan($conn, 7, 'OVERDUE', '2020-01-01', 6000), ['penalties' => 9000]) !== '');
$old = add_loan($conn, 8);
$conn->query('UPDATE loan SET amount = 120000 WHERE id = 8');
check('a top-up meanwhile is not overwritten', str_contains(edit($conn, $old, ['interest' => 1000]), 'changed') && (float)loan($conn, 8)['amount'] === 120000.0);
check('no change, bad date and other staff refused', edit($conn, add_loan($conn, 9), []) !== '' && edit($conn, loan($conn, 9), ['due_date' => '2027-02-31']) !== ''
    && edit($conn, loan($conn, 9), ['amount' => 200000], 2) !== '' && edit($conn, loan($conn, 9), ['amount' => 200000], 6) !== '' && (float)loan($conn, 9)['amount'] === 100000.0);
check('cleared and pending loans are not edited here', edit($conn, add_loan($conn, 10, 'CLEARED'), ['amount' => 200000]) !== '' && edit($conn, add_loan($conn, 10, 'PENDING'), ['amount' => 200000]) !== '');

foreach (['PENDING', 'INFO_REQUESTED', 'OUTSTANDING', 'OVERDUE'] as $i => $status) {
    add_loan($conn, 20 + $i, $status);
    check("{$status} loan deleted, figures kept", delete($conn, 20 + $i) === '' && loan($conn, 20 + $i)['status'] === 'DELETED' && (float)loan($conn, 20 + $i)['loan_balance'] === 80000.0);
}
check('deleted loans leave the outstanding totals', (int)$conn->query('SELECT COUNT(*) FROM loan WHERE id >= 20 AND ' . loan_disbursed_sql())->fetch_row()[0] === 0);
check('deletion logged', (int)$conn->query("SELECT COUNT(*) FROM loan_audit_trail WHERE action = 'deleted' AND new_status = 'DELETED'")->fetch_row()[0] === 4);
check('not deleted twice', delete($conn, 20) !== '');
add_loan($conn, 30);
check('others, and no reason, refused', delete($conn, 30, 2) !== '' && delete($conn, 30, 6) !== '' && delete($conn, 30, 1, ' ') !== '' && loan($conn, 30)['status'] === 'OUTSTANDING');
$conn->query("INSERT INTO payments (loan_id, amount, status) VALUES (30, 5000, 'PENDING')");
check('refused while a slip waits', str_contains(delete($conn, 30), 'slip'));
$conn->query("UPDATE payments SET status = 'SUCCESSFUL'");
$conn->query("INSERT INTO loan_topup_requests (loan_id, status) VALUES (30, 'APPROVED')");
check('refused while a top-up is open', str_contains(delete($conn, 30), 'top-up'));
$conn->query("UPDATE loan_topup_requests SET status = 'DISBURSED'");
check('then deleted, and its payments stay', delete($conn, 30, 1, 'Entered twice', true) === '' && (int)$conn->query("SELECT COUNT(*) FROM payments WHERE status = 'SUCCESSFUL'")->fetch_row()[0] === 1 && count($emails) === 2);
check('cleared loan refused', delete($conn, (int)add_loan($conn, 31, 'CLEARED')['id']) !== '');

echo $failed ? "{$failed} check(s) FAILED.\n" : "All checks passed.\n";
exit($failed ? 1 : 0);

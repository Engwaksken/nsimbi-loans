<?php
declare(strict_types=1);

/**
 * Checks reversing payments (includes/payment_reversal.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=reversal_test php tests/payment_reversal_test.php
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
    $GLOBALS['emails'][] = [$to, $altBody];
    return true;
}
require dirname(__DIR__) . '/includes/database.php';
require dirname(__DIR__) . '/includes/payment_reversal.php';
$conn->query('DROP TABLE IF EXISTS user, customers, loan, payments, loan_audit_trail, client_notifications');
$conn->query('CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(100))');
$conn->query("INSERT INTO user VALUES (30,'Ann','Client','ann@example.test')");
$conn->query('CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, email VARCHAR(50))');
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, client_id INT, client_type VARCHAR(20), organisation_id INT NULL, amount DECIMAL(14,2), interest DECIMAL(14,2), loan_balance DECIMAL(14,2) NULL,
    outstanding_balance DECIMAL(14,2) NULL, interest_balance DECIMAL(14,2) NULL, principal_balance DECIMAL(14,2) NULL, sur_charge DECIMAL(14,2) DEFAULT 0, penalty_periods_charged INT DEFAULT 0,
    status VARCHAR(30), due_date DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB');
$conn->query('CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT, reason TEXT,
    old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
/** A new loan of 1000 + 100 interest, paid down by each amount the way the pages do it. Returns the payment ids. */
function paid_loan(mysqli $conn, int $id, array $amounts, string $due = '2099-01-01', float $penalty = 0): array
{
    $conn->query("INSERT INTO loan (id, client_id, client_type, amount, interest, loan_balance, outstanding_balance, interest_balance, principal_balance, sur_charge, penalty_periods_charged, status, due_date)
        VALUES ({$id}, 30, 'customer', 1000, 100, 1100 + {$penalty}, 1100 + {$penalty}, 100, 1000, {$penalty}, " . ($penalty > 0 ? 1 : 0) . ", 'OUTSTANDING', '{$due}')");
    $ids = [];
    foreach ($amounts as $amount) {
        $loan = loan($conn, $id);
        loan_save_payment($conn, $loan, $amount, (float)$loan['loan_balance'] - $amount <= 0 ? 'CLEARED' : 'OUTSTANDING');
        $conn->query("INSERT INTO payments (loan_id, amount, status) VALUES ({$id}, {$amount}, 'SUCCESSFUL')");
        $ids[] = (int)$conn->insert_id;
    }
    return $ids;
}
function loan(mysqli $conn, int $id): array
{
    return $conn->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc();
}
function state(mysqli $conn, int $id): array
{
    $l = loan($conn, $id);
    return [(float)$l['loan_balance'], (float)$l['outstanding_balance'], (float)$l['interest_balance'], (float)$l['principal_balance'], $l['status']];
}
function refused(callable $do): string
{
    try { $do(); return ''; } catch (DomainException $e) { return $e->getMessage(); }
}

[$a, $b] = paid_loan($conn, 1, [60, 340]);
$r = payment_reverse($conn, $b, 5, 6, 'Not on the statement');
check('the balance goes back in every column', state($conn, 1) === [1040.0, 1040.0, 40.0, 1000.0, 'OUTSTANDING'], state($conn, 1));
$p = $conn->query("SELECT * FROM payments WHERE id = {$b}")->fetch_assoc();
check('payment kept as reversed, with who and why', $p['status'] === 'REVERSED' && (int)$p['reversed_by'] === 5 && $p['reversal_reason'] === 'Not on the statement' && $p['reversed_at'] !== null, $p);
$log = $conn->query('SELECT * FROM loan_audit_trail')->fetch_all(MYSQLI_ASSOC);
check('logged once on the loan', count($log) === 1 && $log[0]['action'] === 'payment_reversed' && $log[0]['reason'] === 'Not on the statement', $log);
check('borrower told, without the reason', count($emails) === 1 && $emails[0][0] === 'ann@example.test' && !str_contains($emails[0][1], 'statement'), $emails);
check('cannot be reversed twice', str_contains(refused(fn() => payment_reverse($conn, $b, 5, 6, 'Again please')), 'already reversed') && state($conn, 1)[0] === 1040.0);
payment_reverse($conn, $a, 5, 1, 'Wrong loan', false);
check('all reversed: back to the full loan', state($conn, 1) === [1100.0, 1100.0, 100.0, 1000.0, 'OUTSTANDING'], state($conn, 1));
check('no message when not asked for', count($emails) === 1);

[$c] = paid_loan($conn, 2, [1100]);
$r = payment_reverse($conn, $c, 5, 1, 'Never received', false);
check('cleared loan opens again', state($conn, 2) === [1100.0, 1100.0, 100.0, 1000.0, 'OUTSTANDING'] && $r['reopened'], state($conn, 2));
[$d] = paid_loan($conn, 3, [1100], '2020-01-01');
payment_reverse($conn, $d, 5, 1, 'Never received', false);
check('as overdue when past its due date', state($conn, 3)[4] === 'OVERDUE', state($conn, 3));

[, $e] = paid_loan($conn, 4, [1000, 150], '2099-01-01', 50);
payment_reverse($conn, $e, 5, 1, 'Never received', false);
check('late penalty is put back outside principal', state($conn, 4) === [150.0, 150.0, 0.0, 100.0, 'OUTSTANDING'], state($conn, 4));

[$f] = paid_loan($conn, 5, [200]);
$conn->query('UPDATE loan SET loan_balance = 1100 WHERE id = 5'); // the balance was never lowered
check('refused when the balance would pass the whole loan', str_contains(refused(fn() => payment_reverse($conn, $f, 5, 1, 'Never received')), 'more than the whole loan')
    && state($conn, 5)[0] === 1100.0 && $conn->query("SELECT status FROM payments WHERE id = {$f}")->fetch_row()[0] === 'SUCCESSFUL');
[$g] = paid_loan($conn, 6, [100]);
check('loan officers cannot', refused(fn() => payment_reverse($conn, $g, 5, 2, 'Never received')) !== '');
check('a reason is needed', refused(fn() => payment_reverse($conn, $g, 5, 1, '  ')) !== '');
$conn->query("UPDATE payments SET status = 'PENDING' WHERE id = {$g}");
check('pending payments are left to Payment Slips', refused(fn() => payment_reverse($conn, $g, 5, 1, 'Never received')) !== '' && state($conn, 6)[0] === 1000.0);
$counted = $conn->query('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE ' . payment_counted_sql())->fetch_row()[0];
check('only payments that count are added up', (float)$counted === 1200.0, $counted);

echo $failed ? "{$failed} check(s) FAILED.\n" : "All checks passed.\n";
exit($failed ? 1 : 0);

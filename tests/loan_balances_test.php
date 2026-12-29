<?php
declare(strict_types=1);

/**
 * Checks that the two stored loan balances stay equal and that Balance Check
 * corrects old differences (includes/loan_balances.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=balance_test php tests/loan_balances_test.php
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
require dirname(__DIR__) . '/includes/loan_balances.php';
$conn->query('DROP TABLE IF EXISTS loan, payments, loan_audit_trail');
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, status VARCHAR(30), due_date DATETIME NULL, loan_balance DECIMAL(14,2) NULL, outstanding_balance DECIMAL(14,2) NULL,
    interest_balance DECIMAL(14,2) NULL, principal_balance DECIMAL(14,2) NULL, sur_charge DECIMAL(14,2) DEFAULT 0, penalty_periods_charged INT DEFAULT 0, updated_at DATETIME NULL) ENGINE=InnoDB');
$conn->query('CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT, reason TEXT,
    old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$conn->query("INSERT INTO loan (id, status, loan_balance, outstanding_balance, interest_balance, principal_balance, sur_charge, penalty_periods_charged) VALUES
    (1, 'OUTSTANDING', 1100, 1100, 100, 1000, 0, 0),
    (2, 'OUTSTANDING', 800, 1100, 100, 1000, 0, 0),
    (3, 'OVERDUE', 850, 1150, 100, 1000, 50, 1),
    (4, 'OUTSTANDING', 1600, 1100, 100, 1000, 0, 0),
    (5, 'CLEARED', 0, 300, 0, 300, 0, 0),
    (6, 'CLEARED', 200, 0, 0, 0, 0, 0),
    (7, 'OUTSTANDING', 0, 500, 0, 500, 0, 0),
    (8, 'PENDING', 100, 0, 0, 0, 0, 0),
    (9, 'OUTSTANDING', NULL, 500, 0, 500, 0, 0),
    (10, 'OUTSTANDING', 500.40, 500, 0, 500, 0, 0),
    (11, 'OVERDUE', 0.5, 400, 0, 400, 0, 0)");

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
$row = static fn(int $id): array => $conn->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc();
$balances = static fn(int $id): array => array_map('floatval', array_intersect_key($row($id), array_flip(['loan_balance', 'outstanding_balance', 'interest_balance', 'principal_balance'])));
$is = static function (string $what, int $id, float $loan, float $out, float $int, float $pri) use ($balances): void {
    $got = array_values($balances($id));
    check($what, $got === [$loan, $out, $int, $pri], $got);
};
$listed = static fn(): string => implode(',', array_column($conn->query('SELECT id FROM loan l WHERE ' . loan_balance_mismatch_sql() . ' ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'id'));
$refused = static function (int $id) use ($conn): bool {
    try { loan_balance_correct($conn, $id, 1, 1); return false; } catch (DomainException) { return true; }
};

loan_save_payment($conn, $row(1), 60, 'OUTSTANDING');
$is('a payment comes off interest first, in every column', 1, 1040, 1040, 40, 1000);
loan_save_payment($conn, $row(1), 240, 'OUTSTANDING');
$is('then off principal', 1, 800, 800, 0, 800);
loan_save_payment($conn, $row(1), 800, 'CLEARED');
$is('the last payment empties every column', 1, 0, 0, 0, 0);

check('only paid-out loans that differ are listed', $listed() === '2,3,4,5,6,7,11', $listed());
loan_balance_correct($conn, 2, 1, 1);
$is('missed payment of 300', 2, 800, 800, 0, 800);
loan_balance_correct($conn, 3, 1, 1);
$is('late penalty is not counted as principal', 3, 850, 850, 0, 800);
loan_balance_correct($conn, 4, 1, 1);
$is('missed top-up raises the balance only', 4, 1600, 1600, 100, 1000);
loan_balance_correct($conn, 5, 1, 1);
$is('cleared loan', 5, 0, 0, 0, 0);
check('cleared with money left is refused', $refused(6) && (float)$row(6)['outstanding_balance'] === 0.0);
check('running with nothing left is refused', $refused(7) && (float)$row(7)['outstanding_balance'] === 500.0);
check('a correct loan is refused', $refused(2));
check('a request not paid out is refused', $refused(8));
check('each correction is logged once', (int)$conn->query("SELECT COUNT(*) FROM loan_audit_trail WHERE action = 'balance_corrected'")->fetch_row()[0] === 4);
loan_clear_paid_overdue($conn);
$is('clearing a paid overdue loan empties every column', 11, 0, 0, 0, 0);

echo $failed ? "{$failed} check(s) FAILED.\n" : "All checks passed.\n";
exit($failed ? 1 : 0);

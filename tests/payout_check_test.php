<?php
declare(strict_types=1);

/**
 * Checks Loans > Payouts to Check (includes/payout_check.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=payout_test php tests/payout_check_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$dbName = (string)(getenv('DB_NAME') ?: '');
if (!str_contains(strtolower($dbName), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain \"test\".\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');
$conn->query('DROP TABLE IF EXISTS loan, payments, loan_topup_requests, loan_audit_trail');
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), loan_balance DECIMAL(14,2), outstanding_balance DECIMAL(14,2),
    status VARCHAR(30), datetime DATETIME, due_date DATETIME, sur_charge DECIMAL(15,2) NOT NULL DEFAULT 0, penalty_periods_charged INT NOT NULL DEFAULT 0,
    penalty_last_at DATETIME NULL, disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL,
    disbursement_reference VARCHAR(60) NULL, disbursement_notes TEXT NULL) ENGINE=InnoDB');
$conn->query('CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, status VARCHAR(20)) ENGINE=InnoDB');
$conn->query('CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50),
    comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$conn->query("INSERT INTO loan (id, client_id, amount, loan_balance, outstanding_balance, status, datetime, due_date, sur_charge, penalty_periods_charged, disbursed_at) VALUES
    (1, 1, 1000, 1100, 1100, 'OUTSTANDING', '2026-10-01 09:00:00', '2026-11-01', 0, 0, NULL),
    (2, 1, 1000, 1150, 1150, 'OVERDUE',     '2026-10-01 09:00:00', '2026-11-01', 50, 1, NULL),
    (3, 1, 1000, 600, 600,   'OUTSTANDING', '2026-10-01 09:00:00', '2026-11-01', 0, 0, NULL),
    (4, 1, 1000, 1100, 1100, 'OUTSTANDING', '2026-10-01 09:00:00', '2026-11-01', 0, 0, '2026-10-02'),
    (5, 1, 1000, 1100, 1100, 'APPROVED',    '2026-10-01 09:00:00', '2026-11-01', 0, 0, NULL),
    (6, 1, 1000, 0, 0,       'CLEARED',     '2026-10-01 09:00:00', '2026-11-01', 0, 0, NULL),
    (7, 1, 1000, 1100, 1100, 'OUTSTANDING', '2026-10-01 09:00:00', '2026-11-01', 0, 0, NULL)");
$conn->query("INSERT INTO payments (loan_id, amount, status) VALUES (2, 100, 'REJECTED'), (3, 500, 'SUCCESSFUL')");
$conn->query("INSERT INTO loan_topup_requests (loan_id, status) VALUES (7, 'DISBURSED')");

require dirname(__DIR__) . '/includes/payout_check.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
function refused(callable $f): bool
{
    try {
        $f();
        return false;
    } catch (DomainException) {
        return true;
    }
}
$loan = static fn(int $id): array => $conn->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc();
$confirm = static fn(int $id, string $date, string $method = 'cash') => payout_confirm($conn, $id, 6, 6, $date, $method, '', '');
$back = static fn(int $id, string $reason = 'Not in the bank statement') => payout_move_back($conn, $id, 6, 6, $reason);

check('lists only loans being repaid with no payout', payout_unrecorded_count($conn) === 4, payout_unrecorded_count($conn));

echo "Sent\n";
check('date, method and order are checked', refused(fn() => $confirm(1, '')) && refused(fn() => $confirm(1, '2026-02-31'))
    && refused(fn() => $confirm(1, date('Y-m-d', strtotime('+2 days')))) && refused(fn() => $confirm(1, '2026-09-30')) && refused(fn() => $confirm(1, '2026-10-02', 'magic')));
$confirm(1, '2026-10-02');
$l = $loan(1);
check('payout recorded, the rest unchanged', $l['disbursed_at'] === '2026-10-02 00:00:00' && $l['disbursement_method'] === 'cash' && (int)$l['disbursed_by'] === 6
    && $l['status'] === 'OUTSTANDING' && (float)$l['loan_balance'] === 1100.0 && str_starts_with($l['due_date'], '2026-11-01'), $l);
check('cannot be answered twice', refused(fn() => $confirm(1, '2026-10-03')) && refused(fn() => $back(1)));

echo "Not sent\n";
check('a reason is needed', refused(fn() => $back(2, '')));
$back(2);
$l = $loan(2);
check('back to approved, penalty taken off', $l['status'] === 'APPROVED' && (float)$l['loan_balance'] === 1100.0 && (float)$l['outstanding_balance'] === 1100.0
    && (float)$l['sur_charge'] === 0.0 && (int)$l['penalty_periods_charged'] === 0, $l);
check('refused with repayments', refused(fn() => $back(3)) && $loan(3)['status'] === 'OUTSTANDING');
check('refused after a paid top-up', refused(fn() => $back(7)) && $loan(7)['status'] === 'OUTSTANDING');
check('refused for approved, cleared and recorded loans', refused(fn() => $back(4)) && refused(fn() => $back(5)) && refused(fn() => $back(6)));

$audit = $conn->query('SELECT loan_id, action, old_status, new_status FROM loan_audit_trail ORDER BY id')->fetch_all(MYSQLI_NUM);
check('both answers are in the audit trail', $audit == [[1, 'payout_confirmed', 'OUTSTANDING', 'OUTSTANDING'], [2, 'payout_not_made', 'OVERDUE', 'APPROVED']], $audit);

echo "Several at once\n";
$conn->query("INSERT INTO loan (id, client_id, amount, loan_balance, outstanding_balance, status, datetime, due_date) VALUES
    (11, 1, 1000, 1100, 1100, 'OUTSTANDING', '2026-10-01', '2026-11-01'), (12, 1, 1000, 1100, 1100, 'OVERDUE', '2026-10-20', '2026-11-01'),
    (13, 1, 1000, 1100, 1100, 'OUTSTANDING', '2026-10-01', '2026-11-01')");
[$saved, $refused] = payout_answer_each([11, 12, 13], static fn(int $id) => $confirm($id, '2026-10-05'));
check('one refused does not stop the rest', $saved === [11, 13] && array_keys($refused) === [12] && $loan(12)['disbursed_at'] === null && $loan(13)['disbursed_at'] !== null, [$saved, $refused]);
check('each gets its own reference', $loan(11)['disbursement_reference'] === 'DISB-11-20261005' && $loan(13)['disbursement_reference'] === 'DISB-13-20261005');
check('the summary names both', str_contains(payout_summary($saved, $refused, 'Payout recorded for'), '2 loans: #11, #13. 1 not saved: #12 - '), payout_summary($saved, $refused, 'Payout recorded for'));
$_POST = ['loan_ids' => ['3', '3', '-1', 'x', ['9'], '7']];
check('posted ids are cleaned', payout_posted_ids() === [3, 7], payout_posted_ids());

echo "Search\n";
$conn->query('DROP TABLE IF EXISTS user, customers, members, startups, organisations');
$conn->query('ALTER TABLE loan ADD COLUMN IF NOT EXISTS client_type VARCHAR(20) NULL, ADD COLUMN IF NOT EXISTS organisation_id INT NULL');
$conn->query('CREATE TABLE user (id INT, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90))');
$conn->query('CREATE TABLE customers (user_id INT, business_name VARCHAR(90), phone VARCHAR(30))');
$conn->query('CREATE TABLE members (user_id INT, employer VARCHAR(90), phone VARCHAR(30))');
$conn->query('CREATE TABLE startups (id INT, startup_id INT, company_name VARCHAR(90), ceo_name VARCHAR(90), email VARCHAR(90), phone VARCHAR(30))');
$conn->query('CREATE TABLE organisations (id INT, company_name VARCHAR(90), ceo_name VARCHAR(90), email VARCHAR(90), phone VARCHAR(30))');
// All three borrowers have the id 50.
$conn->query("INSERT INTO user VALUES (50, 'Amina', 'Okello', 'amina@example.test'), (51, 'Sam', '100%', NULL)");
$conn->query("INSERT INTO customers VALUES (50, 'Okello Stores', '+256 772-123 456')");
$conn->query("INSERT INTO members VALUES (51, 'City School', '0701000111')");
$conn->query("INSERT INTO startups VALUES (50, 900, 'Agri Ltd', 'Founder', NULL, '0755999888')");
$conn->query("INSERT INTO organisations VALUES (50, 'Health Org', 'Director', NULL, '0744555666')");
$conn->query("INSERT INTO loan (id, client_id, client_type, organisation_id, amount, loan_balance, status, datetime) VALUES
    (101, 50, 'customer', NULL, 1, 1, 'OUTSTANDING', NOW()), (102, 50, 'startup', NULL, 1, 1, 'OUTSTANDING', NOW()),
    (103, 50, 'organisation', 50, 1, 1, 'OUTSTANDING', NOW()), (104, 51, 'member', NULL, 1, 1, 'OUTSTANDING', NOW())");
$find = static function (string $q) use ($conn): array {
    [$sql, $values] = payout_search_sql($conn, $q);
    $stmt = $conn->prepare("SELECT l.id FROM loan l WHERE l.id > 100 AND {$sql} ORDER BY l.id");
    if ($values) {
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    }
    $stmt->execute();
    return array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
};
foreach (['' => [101, 102, 103, 104], '102' => [102], '#103' => [103], 'amina okello' => [101], 'OKELLO ST' => [101], 'agri' => [102],
    'health' => [103], 'city school' => [104], '0772123456' => [101], '+256 772 123456' => [101], '0755 999 888' => [102],
    '%' => [104], "o'brien" => [], 'nobody' => []] as $q => $expected) {
    check('finds "' . $q . '"', $find((string)$q) === $expected, $find((string)$q));
}

echo "Period\n";
require dirname(__DIR__) . '/includes/period_filter.php';
$on = new DateTimeImmutable('2026-03-31');
foreach (['today' => ['2026-03-31', '2026-03-31'], 'this_week' => ['2026-03-30', '2026-03-31'], 'this_month' => ['2026-03-01', '2026-03-31'],
    'last_month' => ['2026-02-01', '2026-02-28'], 'last_90' => ['2026-01-01', '2026-03-31'], 'this_year' => ['2026-01-01', '2026-03-31'], 'nonsense' => [null, null]] as $name => $range) {
    $got = period_from_request(['period' => $name], $on);
    check($name, [$got[1], $got[2]] === $range, $got);
}
check('custom dates: swapped, one-sided and wrong ones', period_from_request(['period' => 'custom', 'from' => '2026-05-02', 'to' => '2026-05-01']) === ['custom', '2026-05-01', '2026-05-02']
    && period_from_request(['period' => 'custom', 'from' => '2026-05-02']) === ['custom', '2026-05-02', null]
    && period_from_request(['period' => 'custom', 'from' => '2026-02-31', 'to' => ['x']]) === ['custom', null, null]);
$conn->query("UPDATE loan SET datetime = '2026-08-01 10:00:00' WHERE id IN (101, 102)");
$conn->query("INSERT INTO loan_audit_trail (loan_id, action, created_at) VALUES (101, 'approved', '2026-08-20 23:30:00')");
$days = array_column($conn->query('SELECT l.id, ' . payout_approved_sql() . ' AS d FROM loan l WHERE l.id IN (101, 102) ORDER BY l.id')->fetch_all(MYSQLI_ASSOC), 'd');
check('approval day, or request day when none is logged', $days === ['2026-08-20', '2026-08-01'], $days);

echo $failed ? "{$failed} failed\n" : "All passed\n";
exit($failed ? 1 : 0);

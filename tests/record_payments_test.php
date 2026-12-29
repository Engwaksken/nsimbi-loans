<?php
declare(strict_types=1);

/**
 * Who may record payments: Esther Kayondo on every loan, other loan officers
 * on their own loans only (includes/officer_assignment.php, payment_slips.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=record_test php tests/record_payments_test.php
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
function sendEmail($to, $subject, $body, $altBody = '', $bccList = [])
{
    return true;
}
require dirname(__DIR__) . '/includes/database.php';
$conn->query('DROP TABLE IF EXISTS user, loan, payments, app_settings, customers, members, startups, organisations, receipts, loan_messages');
$conn->query('CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), username VARCHAR(50), email VARCHAR(100), role INT, status INT)');
$conn->query("INSERT INTO user VALUES (15,'Esther','Kayondo','e','',2,1),(12,'Ruth','Musiimenta','r','',2,1),(30,'Ann','Client','a','',3,1),(31,'Ben','Staff','b','',4,1)");
$conn->query('CREATE TABLE loan (id INT PRIMARY KEY, client_id INT, client_type VARCHAR(20), organisation_id INT NULL, assigned_officer_id INT NULL,
    amount DECIMAL(14,2), interest DECIMAL(14,2) DEFAULT 0, loan_balance DECIMAL(14,2), outstanding_balance DECIMAL(14,2), interest_balance DECIMAL(14,2) DEFAULT 0,
    principal_balance DECIMAL(14,2) DEFAULT 0, status VARCHAR(30), datetime DATETIME, due_date DATETIME, updated_at DATETIME NULL)');
// 1-4: Ruth's (Mbarara) loans of each kind. 5: Esther's own.
$conn->query("INSERT INTO loan (id,client_id,client_type,organisation_id,assigned_officer_id,amount,loan_balance,outstanding_balance,principal_balance,status,datetime,due_date) VALUES
    (1,30,'customer',NULL,12,1000,1000,1000,1000,'OUTSTANDING',NOW(),NOW()), (2,31,'member',NULL,12,1000,1000,1000,1000,'OUTSTANDING',NOW(),NOW()),
    (3,7,'startup',NULL,12,1000,1000,1000,1000,'OUTSTANDING',NOW(),NOW()), (4,8,'organisation',8,12,1000,1000,1000,1000,'OUTSTANDING',NOW(),NOW()),
    (5,30,'customer',NULL,15,1000,1000,1000,1000,'OUTSTANDING',NOW(),NOW())");
$conn->query('CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20))');
$conn->query('CREATE TABLE app_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT, updated_by INT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
$conn->query('CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, email VARCHAR(50), phone VARCHAR(30), business_name VARCHAR(50), district VARCHAR(50), location VARCHAR(50), assigned_officer_id INT)');
$conn->query('CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, work_email VARCHAR(50), phone VARCHAR(30), employer VARCHAR(50), home_address VARCHAR(50), assigned_officer_id INT)');
$conn->query('CREATE TABLE startups (id INT PRIMARY KEY, startup_id INT, ceo_name VARCHAR(50), company_name VARCHAR(50), email VARCHAR(50), phone VARCHAR(30), company_location VARCHAR(50), assigned_officer_id INT)');

require_once dirname(__DIR__) . '/includes/officer_assignment.php';
require_once dirname(__DIR__) . '/includes/payment_slips.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
function sign_in(int $id, int $role): void
{
    $_SESSION = ['logged_in' => $id, 'user_id' => $id, 'role' => $role];
}
/** Records UGX 100 as admin/added_payment.php does; returns '' or the refusal. */
function record(mysqli $conn, int $loanId, int $clientId, int $actor, string $via = 'staff'): string
{
    try {
        $p = payment_slip_submit($conn, $clientId, $loanId, 100, 'cash', '', null, '', $via);
        payment_slip_review($conn, $p['payment_id'], $actor, 2, 'approve', 'test');
        return '';
    } catch (DomainException $e) {
        return $e->getMessage();
    }
}
$balance = static fn(int $id): float => (float)$conn->query("SELECT loan_balance FROM loan WHERE id = {$id}")->fetch_row()[0];

$clients = [1 => 30, 2 => 31, 3 => 7, 4 => 8];
$kinds = [1 => 'client', 2 => 'staff', 3 => 'startup', 4 => 'organisation'];

sign_in(15, 2);
check('Esther: payment pages list every loan', officer_payment_sql($conn, 'l') === '', officer_payment_sql($conn, 'l'));
check('Esther: other loan lists are unchanged', officer_loan_sql('l') !== '');
check("Esther: still cannot open Ruth's loan itself", !officer_may_access_loan($conn, 1));
foreach ($clients as $loanId => $clientId) {
    check("Esther may record on a Mbarara {$kinds[$loanId]} loan", officer_may_record_payment($conn, $loanId));
    $said = record($conn, $loanId, $clientId, 15);
    check("Esther records on a Mbarara {$kinds[$loanId]} loan", $said === '' && $balance($loanId) === 900.0, [$said, $balance($loanId)]);
}
check('Esther records on her own loan', record($conn, 5, 30, 15) === '' && $balance(5) === 900.0);
$said = record($conn, 1, 30, 15, 'web');
check("a client's own slip still goes to the assigned officer", $said === 'This loan is not assigned to you.' && $balance(1) === 900.0, $said);

sign_in(12, 2);
check('Ruth: own loan', officer_may_record_payment($conn, 1));
check("Ruth: not Esther's loan", !officer_may_record_payment($conn, 5));
check('Ruth: payment pages stay limited', officer_payment_sql($conn, 'l') !== '');
check("Ruth's recording on Esther's loan is refused", record($conn, 5, 30, 12) !== '' && $balance(5) === 900.0);

sign_in(1, 1);
check('admin and accountant: every loan', officer_may_record_payment($conn, 5) && officer_payment_sql($conn, 'l') === '');

echo $failed ? "{$failed} check(s) FAILED.\n" : "All checks passed.\n";
exit($failed ? 1 : 0);

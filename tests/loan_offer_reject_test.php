<?php
declare(strict_types=1);

/**
 * Checks rejecting a loan offer and pricing a loan again at a new amount
 * (includes/loan_offers.php, includes/loan_products.php).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=offer_test php tests/loan_offer_reject_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * No email is sent. Exit code 0 means every check passed.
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

$sent = [];
function sendEmail($to, $subject, $body, $altBody = '', $bccList = [])
{
    $GLOBALS['sent'][] = [$to, $subject];
    return true;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');

foreach ([
    'DROP TABLE IF EXISTS user, customers, loan, notifications, app_settings, loan_messages, loan_audit_trail, loan_products, client_notifications',
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90), role INT, status INT, image_url VARCHAR(90))',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, email VARCHAR(90), loan_limit DECIMAL(14,2))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, organisation_id INT NULL, client_type VARCHAR(20), amount DECIMAL(14,2),
        principal_balance DECIMAL(14,2), interest DECIMAL(14,2), interest_balance DECIMAL(14,2), interest_rate DECIMAL(8,3), outstanding_balance DECIMAL(14,2),
        loan_balance DECIMAL(14,2), loan_period INT, loan_product_id INT NULL, loan_product_name VARCHAR(100) NULL, interest_type VARCHAR(20) NULL,
        repayment_frequency VARCHAR(20) NULL, penalty_rate DECIMAL(6,2) NULL, installment_count INT NULL, installment_amount DECIMAL(14,2) NULL,
        due_date DATETIME, datetime DATETIME, updated_at DATETIME, status VARCHAR(30))',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, title VARCHAR(200), message TEXT, type VARCHAR(40), status VARCHAR(20), created_at DATETIME, updated_at DATETIME)',
    'CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE loan_messages (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, sender_name VARCHAR(100), message_type VARCHAR(40), is_read INT, created_at DATETIME)',
    "INSERT INTO user VALUES (1,'Cli','Ent','client@example.test',3,1,''),(2,'Acc','Off','acc@example.test',6,1,'')",
    'INSERT INTO customers (user_id, loan_limit) VALUES (1, 400000)',
] as $sql) {
    $conn->query($sql);
}

require dirname(__DIR__) . '/includes/loan_notifications.php';
require_once dirname(__DIR__) . '/includes/loan_products.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}

loan_products_ensure_schema($conn);
// 2% per month flat for 3 months, UGX 10,000 fee, UGX 50,000 to 1,000,000.
$conn->query("INSERT INTO loan_products (id, product_code, product_name, loan_period_months, period_unit, interest_rate, interest_type, repayment_frequency,
    minimum_amount, maximum_amount, processing_fee, penalty_rate, client_category, status)
    VALUES (1, 'P3', 'Three months', 3, 'month', 2, 'flat', 'monthly', 50000, 1000000, 10000, 0, 'all', 'active')");
$offerSql = "INSERT INTO loan (id, client_id, client_type, amount, offer_amount, requested_amount, loan_period, loan_period_unit, loan_product_id,
    interest_rate, interest_type, repayment_frequency, processing_fee, penalty_rate, datetime, status)
    VALUES (%d, 1, 'customer', %d, %d, %d, 3, 'month', 1, 2, 'flat', 'monthly', 10000, 0, NOW(), 'OFFERED')";

echo "Rejecting a lower offer: the request is above the loan limit (UGX 400,000)\n";
$conn->query(sprintf($offerSql, 70, 300000, 300000, 500000));
$r = loan_offer_respond($conn, 1, 70, 'reject');
$row = $conn->query('SELECT * FROM loan WHERE id = 70')->fetch_assoc();
check('the answer is saved', $r['ok'] === true && $r['data']['loan_status'] === 'APPROVED', $r);
check('the loan waits for the accountant', $row['status'] === 'APPROVED', $row['status']);
check('the amount is capped at the loan limit', (float)$row['amount'] === 400000.0, $row['amount']);
check('interest is worked out again (2% x 3 months)', (float)$row['interest'] === 24000.0, $row['interest']);
check('the balance is amount plus interest', (float)$row['loan_balance'] === 424000.0 && (float)$row['outstanding_balance'] === 424000.0, $row);
check('the payout is the amount less the fee', (float)$row['net_disbursement'] === 390000.0, $row['net_disbursement']);
check('the client is told it is the most they qualify for', str_contains($r['message'], 'the most you qualify for'), $r['message']);
check('the offer made is kept for the record', (float)$row['offer_amount'] === 300000.0, $row['offer_amount']);
$audit = $conn->query("SELECT action, new_status FROM loan_audit_trail WHERE loan_id = 70")->fetch_assoc();
check('the audit trail records it', ($audit['action'] ?? '') === 'offer_take_requested' && $audit['new_status'] === 'APPROVED', $audit);

echo "Rejecting a lower offer: the request is within the loan limit\n";
$conn->query(sprintf($offerSql, 74, 200000, 200000, 350000));
$r = loan_offer_respond($conn, 1, 74, 'reject');
$row = $conn->query('SELECT status, amount FROM loan WHERE id = 74')->fetch_assoc();
check('the amount asked for is paid', $row['status'] === 'APPROVED' && (float)$row['amount'] === 350000.0, $row);
check('the client is told it is the amount asked for', str_contains($r['message'], 'the amount you asked for'), $r['message']);

echo "Rejecting an offer already at or above the loan limit\n";
$conn->query(sprintf($offerSql, 75, 400000, 400000, 600000));
$r = loan_offer_respond($conn, 1, 75, 'reject');
check('the loan is declined', $r['data']['loan_status'] === 'DECLINED', $r);

echo "Rejecting the amount asked for\n";
$conn->query(sprintf($offerSql, 71, 500000, 500000, 500000));
$r = loan_offer_respond($conn, 1, 71, 'reject');
check('the loan is declined', $r['data']['loan_status'] === 'DECLINED' && $conn->query('SELECT status FROM loan WHERE id = 71')->fetch_row()[0] === 'DECLINED', $r);

echo "Rejecting when the amount asked for is outside the product\n";
$conn->query(sprintf($offerSql, 72, 800000, 800000, 2000000));
$r = loan_offer_respond($conn, 1, 72, 'reject');
check('the loan is declined', $r['data']['loan_status'] === 'DECLINED', $r);

echo "Accepting is unchanged\n";
$conn->query(sprintf($offerSql, 73, 300000, 300000, 500000));
$r = loan_offer_respond($conn, 1, 73, 'accept');
$row = $conn->query('SELECT status, amount, net_disbursement FROM loan WHERE id = 73')->fetch_assoc();
check('accepted at the offered amount', $row['status'] === 'APPROVED' && (float)$row['amount'] === 300000.0 && (float)$row['net_disbursement'] === 290000.0, $row);

echo "Pricing again while the status matches\n";
$loan = $conn->query('SELECT * FROM loan WHERE id = 73')->fetch_assoc();
[$columns] = loan_reprice_columns($conn, $loan, 200000.0);
check('a loan in another status is left alone', loan_update_while_status($conn, 73, $columns, ['PENDING']) === false);
check('a loan in the status is updated', loan_update_while_status($conn, 73, $columns, ['approved']) === true);
$row = $conn->query('SELECT amount, interest, loan_balance FROM loan WHERE id = 73')->fetch_assoc();
check('new amount, interest and balance', (float)$row['amount'] === 200000.0 && (float)$row['interest'] === 12000.0 && (float)$row['loan_balance'] === 212000.0, $row);

// Emails go out after the response; check them once everything has run.
register_shutdown_function(static function (): void {
    global $failed;
    echo "Emails\n";
    check('the client is told the requested amount is coming', (bool)array_filter($GLOBALS['sent'], static fn($m) => $m[0] === 'client@example.test' && str_contains($m[1], 'rejected')), $GLOBALS['sent']);
    check('the accountant is told to disburse', (bool)array_filter($GLOBALS['sent'], static fn($m) => $m[0] === 'acc@example.test' && str_contains($m[1], 'Disburse loan #70')), $GLOBALS['sent']);
    echo $failed === 0 ? "All checks passed.\n" : "{$failed} check(s) failed.\n";
    exit($failed === 0 ? 0 : 1);
});

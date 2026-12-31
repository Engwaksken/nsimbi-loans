<?php
declare(strict_types=1);

/**
 * Checks paying approved loans and top-ups through Yo! Payments (includes/yo_payments.php)
 * against a stand-in for the Yo API. Start it first, then run:
 *
 *   php -S 127.0.0.1:3397 tests/fake_yo.php
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=yo_test php tests/yo_payments_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * No email is sent (the borrowers have no email address). Exit code 0 means
 * every check passed.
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

$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/nsimbi_yo_test';
@mkdir($dir);
@unlink($dir . '/state.json');
putenv('YO_API_URL=http://127.0.0.1:' . (getenv('YO_FAKE_PORT') ?: '3397') . '/?dir=' . rawurlencode($dir));

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');

$conn->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($conn->query('SHOW TABLES')->fetch_all() as [$table]) {
    $conn->query("DROP TABLE `{$table}`");
}
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90), role INT, status INT, image_url VARCHAR(90))',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), email VARCHAR(90), loan_limit DECIMAL(14,2))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, organisation_id INT NULL, client_type VARCHAR(20), amount DECIMAL(14,2),
        processing_fee DECIMAL(14,2) NULL, interest DECIMAL(14,2) NULL, interest_rate DECIMAL(8,3) NULL, loan_balance DECIMAL(14,2) NULL, outstanding_balance DECIMAL(14,2) NULL, interest_balance DECIMAL(14,2) NULL, principal_balance DECIMAL(14,2) NULL, loan_period INT, loan_period_unit VARCHAR(10) NULL, phone VARCHAR(30) NULL, loan_method VARCHAR(30) NULL,
        disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL, disbursement_reference VARCHAR(60) NULL,
        disbursement_notes TEXT NULL, due_date DATETIME NULL, datetime DATETIME NULL, updated_at DATETIME NULL, status VARCHAR(30))',
    'CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, topup_id INT NULL, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT,
        reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, client_id INT, client_type VARCHAR(20), amount DECIMAL(14,2),
        loan_period INT, status VARCHAR(20), disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL,
        disbursement_reference VARCHAR(60) NULL, disbursement_notes TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)',
    'CREATE TABLE topup_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, topup_id INT, actor_id INT, actor_role INT, action VARCHAR(50),
        comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    // yo_payouts as first released, before top-ups: the topup_id column must be added.
    'CREATE TABLE yo_payouts (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT NOT NULL, phone VARCHAR(20) NOT NULL, amount DECIMAL(15,2) NOT NULL,
        mode VARCHAR(10) NOT NULL, external_ref VARCHAR(60) NOT NULL, status VARCHAR(20) NOT NULL, yo_reference VARCHAR(120) NULL,
        network_reference VARCHAR(120) NULL, message TEXT NULL, sent_by INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_yo_payouts_ref (external_ref))',
    "INSERT INTO user VALUES (1,'Cli','Ent','',3,1,''),(2,'Acc','Ountant','',6,1,''),(3,'Lim','Ited','',3,1,'')",
    "INSERT INTO customers (user_id, phone) VALUES (1, '0772000001')",
    "INSERT INTO customers (user_id, phone, loan_limit) VALUES (3, '0772000001', 250000)",
] as $sql) {
    $conn->query($sql);
}

require dirname(__DIR__) . '/includes/loan_disbursement.php';
require dirname(__DIR__) . '/includes/yo_payments.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
function refused(callable $fn, string $needle = ''): string
{
    try {
        $fn();
    } catch (DomainException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle) ? 'refused' : 'other: ' . $e->getMessage();
    }
    return 'allowed';
}
function loan_row(mysqli $conn, int $id): array
{
    return $conn->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc();
}
function add_loan(mysqli $conn, int $id, ?string $phone): void
{
    $stmt = $conn->prepare("INSERT INTO loan (id, client_id, client_type, amount, processing_fee, loan_period, loan_period_unit, phone, loan_method, datetime, status)
        VALUES (?, 1, 'customer', 300000, 10000, 3, 'month', ?, 'Mobile Money', NOW(), 'APPROVED')");
    $stmt->bind_param('is', $id, $phone);
    $stmt->execute();
}
$sent = static fn(): array => is_file($dir . '/state.json') ? json_decode((string)file_get_contents($dir . '/state.json'), true) : [];

echo "Settings\n";
check('off by default', yo_enabled($conn) === false);
check('topup_id added to an older payouts table', $conn->query("SHOW COLUMNS FROM yo_payouts LIKE 'topup_id'")->num_rows === 1);
check('cannot switch on without details', refused(fn() => yo_settings_save($conn, ['enabled' => '1', 'mode' => 'sandbox'], 2), 'cannot be switched on') === 'refused');
check('a bad private key is refused', refused(fn() => yo_settings_save($conn, ['mode' => 'sandbox', 'private_key' => 'nonsense'], 2), 'not valid') === 'refused');
$pair = yo_generate_key_pair();
file_put_contents($dir . '/public.pem', $pair['public']);
yo_settings_save($conn, ['enabled' => '1', 'mode' => 'sandbox', 'api_username' => 'yo-user', 'api_password' => 'yo-pass', 'private_key' => $pair['private']], 2);
check('switched on', yo_enabled($conn) === true);
yo_settings_save($conn, ['enabled' => '1', 'mode' => 'sandbox', 'api_username' => 'yo-user', 'api_password' => '', 'private_key' => ''], 2);
$s = yo_settings($conn);
check('blank password and key keep the saved ones', $s['api_password'] === 'yo-pass' && $s['private_key'] === trim($pair['private']));
check('public key matches', yo_public_key($s['private_key']) === $pair['public']);
$balances = yo_balance($s);
check('balance read', count($balances) === 2 && $balances[0] === ['code' => 'UGX-MTNMM', 'balance' => '2500000'], $balances);
check('wrong password: Yo error shown', refused(fn() => yo_balance(['api_password' => 'nope'] + $s), 'Invalid API credentials') === 'refused');

echo "Phone numbers\n";
check('0772 000 001 -> 256772000001', yo_msisdn('0772 000 001') === '256772000001');
check('+256 772 000001 -> 256772000001', yo_msisdn('+256 772 000001') === '256772000001');
check('772000001 -> 256772000001', yo_msisdn('772000001') === '256772000001');
check('landline and short numbers refused', yo_msisdn('0414123456') === '' && yo_msisdn('07720001') === '');

echo "Paid at once\n";
add_loan($conn, 1, null);
check('borrower phone used when the loan has none', yo_loan_phone($conn, loan_row($conn, 1)) === '0772000001');
check('bad number refused', refused(fn() => yo_payout_send($conn, 1, '12345', 2, 6), 'Uganda mobile') === 'refused');
$r = yo_payout_send($conn, 1, '0772 000 001', 2, 6);
$loan = loan_row($conn, 1);
$state = $sent();
check('paid', $r['status'] === 'SUCCEEDED', $r);
check('amount sent is the loan less the fee', (end($state)['amount'] ?? '') === '290000', $state);
check('loan disbursed by mobile money with the Yo reference', $loan['status'] === 'OUTSTANDING' && $loan['disbursement_method'] === 'mobile_money'
    && str_starts_with((string)$loan['disbursement_reference'], 'YO') && (int)$loan['disbursed_by'] === 2
    && str_contains((string)$loan['disbursement_notes'], 'Test (sandbox)'), $loan);
check('disbursement audited', (int)$conn->query("SELECT COUNT(*) FROM loan_audit_trail WHERE loan_id = 1 AND action = 'disbursed'")->fetch_row()[0] === 1);
check('cannot pay the same loan twice', refused(fn() => yo_payout_send($conn, 1, '0772000001', 2, 6), 'not awaiting') === 'refused');

echo "Pending, then paid\n";
add_loan($conn, 2, '0772000002');
$r = yo_payout_send($conn, 2, yo_loan_phone($conn, loan_row($conn, 2)), 2, 6);
check('pending', $r['status'] === 'PENDING' && loan_row($conn, 2)['status'] === 'APPROVED', $r);
check('second Send refused while pending', refused(fn() => yo_payout_send($conn, 2, '0772000002', 2, 6), 'already in progress') === 'refused');
check('recording by hand refused while pending', refused(fn() => loan_disburse($conn, 2, 2, 6, 'cash', '', ''), 'Yo! Payments payout') === 'refused');
$payout = yo_active_payout($conn, 2);
$r = yo_payout_check($conn, (int)$payout['id'], 2, 6);
check('status check: paid and disbursed', $r['status'] === 'SUCCEEDED' && loan_row($conn, 2)['status'] === 'OUTSTANDING', $r);
check('nothing in progress afterwards', yo_active_payout($conn, 2) === null);

echo "Refused by Yo, sent again\n";
add_loan($conn, 3, '0772000003');
$r = yo_payout_send($conn, 3, '0772000003', 2, 6);
check('failed with Yo\'s reason, loan still approved', $r['status'] === 'FAILED' && str_contains($r['message'], 'Insufficient balance')
    && loan_row($conn, 3)['status'] === 'APPROVED', $r);
$r = yo_payout_send($conn, 3, '0772000001', 2, 6);
check('sent again to another number: paid', $r['status'] === 'SUCCEEDED' && loan_row($conn, 3)['status'] === 'OUTSTANDING', $r);

echo "No clear answer\n";
add_loan($conn, 4, '0772000004');
$r = yo_payout_send($conn, 4, '0772000004', 2, 6);
check('unclear: kept for a status check', $r['status'] === 'UNKNOWN' && yo_active_payout($conn, 4) !== null, $r);
$r = yo_payout_check($conn, (int)yo_active_payout($conn, 4)['id'], 2, 6);
check('status check: failed, loan still approved, can be sent again', $r['status'] === 'FAILED' && loan_row($conn, 4)['status'] === 'APPROVED'
    && yo_active_payout($conn, 4) === null, $r);

echo "Key Yo does not have\n";
add_loan($conn, 5, '0772000001');
yo_settings_save($conn, ['enabled' => '1', 'mode' => 'sandbox', 'api_username' => 'yo-user', 'private_key' => yo_generate_key_pair()['private']], 2);
$r = yo_payout_send($conn, 5, '0772000001', 2, 6);
check('signature refused, nothing paid', $r['status'] === 'FAILED' && str_contains($r['message'], 'Signature') && loan_row($conn, 5)['status'] === 'APPROVED', $r);

echo "Top-ups\n";
yo_settings_save($conn, ['enabled' => '1', 'mode' => 'sandbox', 'api_username' => 'yo-user', 'private_key' => $pair['private']], 2); // the key Yo has
// Outstanding loans with UGX 200,000 owed and 2% interest; top-ups of UGX 100,000 for 1 month.
foreach ([[6, 1, '0772000001'], [7, 1, '0772000002'], [8, 3, '0772000001']] as [$loanId, $clientId, $phone]) {
    $conn->query("INSERT INTO loan (id, client_id, client_type, amount, interest, interest_rate, loan_balance, loan_period, loan_period_unit, phone,
        due_date, datetime, status) VALUES ({$loanId}, {$clientId}, 'customer', 200000, 0, 2, 200000, 3, 'month', '{$phone}',
        DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), 'OUTSTANDING')");
    $conn->query("INSERT INTO loan_topup_requests (id, loan_id, client_id, client_type, amount, loan_period, status, created_at)
        VALUES ({$loanId}, {$loanId}, {$clientId}, 'customer', 100000, 1, 'APPROVED', NOW())");
}
$topup = static fn(int $id): array => $conn->query("SELECT * FROM loan_topup_requests WHERE id = {$id}")->fetch_assoc();

$r = yo_topup_payout_send($conn, 6, '0772000001', 2, 6);
$state = $sent();
$loan = loan_row($conn, 6);
check('top-up paid in full (no fee)', $r['status'] === 'SUCCEEDED' && (end($state)['amount'] ?? '') === '100000', [$r, end($state)]);
check('top-up recorded and added to its loan', $topup(6)['status'] === 'DISBURSED' && $topup(6)['disbursement_method'] === 'mobile_money'
    && str_starts_with((string)$topup(6)['disbursement_reference'], 'YO') && (float)$loan['amount'] === 300000.0
    && (float)$loan['loan_balance'] === 302000.0, [$topup(6), $loan]);
check('top-up added to the balance the borrower sees', (float)$loan['outstanding_balance'] === 302000.0
    && (float)$loan['principal_balance'] === (float)$topup(6)['amount'], $loan);
check('top-up history labelled', yo_latest_topup_payouts($conn, [6])[6]['loan_id'] == 6 && yo_latest_payouts($conn, [6]) === []);
check('cannot pay the same top-up twice', refused(fn() => yo_topup_payout_send($conn, 6, '0772000001', 2, 6), 'not awaiting') === 'refused');

$r = yo_topup_payout_send($conn, 7, '0772000002', 2, 6);
check('top-up pending', $r['status'] === 'PENDING' && $topup(7)['status'] === 'APPROVED', $r);
check('recording the top-up by hand refused while pending', refused(fn() => loan_topup_disburse($conn, 7, 2, 6, 'cash', '', ''), 'Yo! Payments payout') === 'refused');
check('a loan payout is not mistaken for the top-up', yo_active_payout($conn, 7) === null);
$r = yo_payout_check($conn, (int)yo_active_topup_payout($conn, 7)['id'], 2, 6);
check('status check: top-up paid and recorded', $r['status'] === 'SUCCEEDED' && $topup(7)['status'] === 'DISBURSED', $r);

$before = count($sent());
check('top-up over the loan limit refused before sending', refused(fn() => yo_topup_payout_send($conn, 8, '0772000001', 2, 6), 'loan limit') === 'refused'
    && count($sent()) === $before && $topup(8)['status'] === 'APPROVED');

echo "Switched off\n";
yo_settings_save($conn, ['mode' => 'sandbox', 'api_username' => 'yo-user'], 2);
check('off', yo_enabled($conn) === false);
check('Send refused', refused(fn() => yo_payout_send($conn, 5, '0772000001', 2, 6), 'not switched on') === 'refused');
check('recording by hand works again', loan_disburse($conn, 5, 2, 6, 'cash', '', '')['loan_id'] === 5 && loan_row($conn, 5)['status'] === 'OUTSTANDING');

echo "Recorded by hand with an earlier date\n";
add_loan($conn, 9, '0772000001');
$conn->query("UPDATE loan SET datetime = '2026-03-10 08:00:00' WHERE id = 9");
check('date before the request refused, loan still approved', refused(fn() => loan_disburse($conn, 9, 2, 6, 'cash', '', '', false, '2026-03-01'), 'before the loan was requested') === 'refused'
    && loan_row($conn, 9)['status'] === 'APPROVED');
loan_disburse($conn, 9, 2, 6, 'cash', '', '', false, '2026-03-01', true);
$loan = loan_row($conn, 9);
$due = (new DateTimeImmutable('2026-03-01'))->add(loan_term_interval((int)$loan['loan_period'], (string)$loan['loan_period_unit']))->format('Y-m-d H:i:s');
check('loan period starts on the day given', $loan['disbursed_at'] === '2026-03-01 00:00:00' && $loan['due_date'] === $due && $loan['status'] === 'OUTSTANDING', $loan);

echo "Top-up recorded by hand with an earlier date\n";
$conn->query("INSERT INTO loan_topup_requests (id, loan_id, client_id, client_type, amount, loan_period, status, created_at)
    VALUES (9, 9, " . (int)$loan['client_id'] . ", 'customer', 1000, 1, 'APPROVED', '2026-04-10 08:00:00')");
$record = static fn(string $date, bool $late = false) => loan_topup_disburse($conn, 9, 2, 6, 'cash', '', '', false, $date, $late);
check('before the request, before the loan and future dates refused', refused(fn() => $record('2026-04-01'), 'before the top-up was requested') === 'refused'
    && refused(fn() => $record('2026-02-20', true), 'loan itself was paid out') === 'refused' && refused(fn() => $record('2099-01-01'), 'future') === 'refused'
    && $topup(9)['status'] === 'APPROVED' && loan_row($conn, 9) == $loan);
$record('2026-04-01', true);
$after = loan_row($conn, 9);
check('saved with that date, due date one month on from the old one', $topup(9)['status'] === 'DISBURSED' && $topup(9)['disbursed_at'] === '2026-04-01 00:00:00'
    && $after['due_date'] === (new DateTimeImmutable($due))->modify('+1 months')->format('Y-m-d H:i:s') && (float)$after['amount'] === (float)$loan['amount'] + 1000, [$topup(9), $after]);

echo $failed === 0 ? "All checks passed.\n" : "{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);

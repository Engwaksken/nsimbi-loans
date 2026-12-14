<?php
declare(strict_types=1);

/**
 * Repeatable check of the back-office actions in the mobile API
 * (backoffice_api.php): loan reviews, payouts, payment slips and
 * Payouts to Check, and who may use each.
 *
 * It DROPS and creates tables, so it only runs against a database whose
 * name contains "test". Start a server with the same DB_* variables and no
 * MAIL_HOST (no email leaves the machine):
 *
 *   php -S 127.0.0.1:8099
 *   php tests/backoffice_api_test.php http://127.0.0.1:8099/api.php
 *
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$apiUrl = $argv[1] ?? 'http://127.0.0.1:8099/api.php';
$dbName = (string)(getenv('DB_NAME') ?: '');
if (!str_contains(strtolower($dbName), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must name a disposable test database (it must contain \"test\").\n");
    exit(2);
}

require dirname(__DIR__) . '/config.php';
require dirname(__DIR__) . '/jwt.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$db->set_charset('utf8mb4');

/* ------------------------------------------------------------- fixtures --- */

$db->query('SET FOREIGN_KEY_CHECKS = 0');
$tables = $db->query('SHOW TABLES')->fetch_all();
foreach ($tables as [$table]) {
    $db->query("DROP TABLE `{$table}`");
}
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(60), lname VARCHAR(60), username VARCHAR(60), role INT NOT NULL, password VARCHAR(255),
        email VARCHAR(120), image_url VARCHAR(255), datetime DATETIME NULL, status INT NOT NULL DEFAULT 1) ENGINE=InnoDB',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), email VARCHAR(120), nin VARCHAR(30),
        nin_verified_at DATETIME NULL, nin_verified_by INT NULL, nin_verification_ref VARCHAR(100) NULL, loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB',
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB',
    'CREATE TABLE startups (id INT AUTO_INCREMENT PRIMARY KEY, startup_id INT, company_name VARCHAR(120), ceo_name VARCHAR(120), email VARCHAR(120), phone VARCHAR(40)) ENGINE=InnoDB',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, client_type VARCHAR(20), amount DECIMAL(14,2),
        principal_balance DECIMAL(14,2), interest DECIMAL(14,2), interest_balance DECIMAL(14,2), interest_rate DECIMAL(8,3), outstanding_balance DECIMAL(14,2),
        loan_balance DECIMAL(14,2), loan_period INT, loan_product_id INT NULL, interest_type VARCHAR(20) NULL, repayment_frequency VARCHAR(20) NULL,
        penalty_rate DECIMAL(6,2) NULL, installment_count INT NULL, installment_amount DECIMAL(14,2) NULL, sur_charge DECIMAL(15,2) NOT NULL DEFAULT 0,
        penalty_periods_charged INT NOT NULL DEFAULT 0, penalty_last_at DATETIME NULL, phone VARCHAR(30) NULL, loan_method VARCHAR(30) NULL,
        bank_name VARCHAR(60) NULL, bank_account VARCHAR(60) NULL, notes TEXT NULL, assigned_officer_id INT NULL,
        disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL, disbursement_reference VARCHAR(60) NULL,
        disbursement_notes TEXT NULL, due_date DATETIME, datetime DATETIME, updated_at DATETIME, status VARCHAR(30)) ENGINE=InnoDB',
    'CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, client_id INT, client_type VARCHAR(20), amount DECIMAL(14,2),
        loan_period INT, status VARCHAR(20), disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL,
        disbursement_reference VARCHAR(60) NULL, disbursement_notes TEXT NULL, updated_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE topup_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, topup_id INT, actor_id INT, actor_role INT, action VARCHAR(50),
        comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, user_id INT NULL, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, title VARCHAR(200), message TEXT, type VARCHAR(40),
        status VARCHAR(20), created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB',
    'CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT,
        reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE loan_messages (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, sender_name VARCHAR(100), message_type VARCHAR(40),
        is_read INT, created_at DATETIME) ENGINE=InnoDB',
    "INSERT INTO user (id, fname, lname, username, role, email) VALUES
        (1, 'Ada', 'Admin', 'admin', 1, 'admin@example.test'),
        (2, 'Abel', 'Accounts', 'acc', 6, 'acc@example.test'),
        (3, 'Esther', 'Kayondo', 'esther', 2, 'esther@example.test'),
        (4, 'Otto', 'Officer', 'otto', 2, 'otto@example.test'),
        (10, 'Cara', 'Client', 'cara', 3, 'cara@example.test'),
        (11, 'Moses', 'Member', 'moses', 4, 'moses@example.test')",
    "INSERT INTO customers (user_id, phone, nin, nin_verified_at, loan_limit) VALUES (10, '0772000111', 'CM900', NULL, 800000)",
    "INSERT INTO members (user_id, loan_limit) VALUES (11, 2000000)",
] as $sql) {
    $db->query($sql);
}
$db->query('SET FOREIGN_KEY_CHECKS = 1');

function token(int $id, int $role): string
{
    return createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
}

function call(string $action, array $body = [], ?string $token = null): array
{
    global $apiUrl;
    $headers = "Content-Type: application/json\r\n" . ($token !== null ? "Authorization: Bearer {$token}\r\n" : '');
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'ignore_errors' => true, 'timeout' => 60,
        'content' => json_encode(['action' => $action] + $body),
    ]]);
    $raw = @file_get_contents($apiUrl, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int)$m[1];
        }
    }
    $json = json_decode((string)$raw, true);
    return ['code' => $code, 'body' => is_array($json) ? $json : ['raw' => substr((string)$raw, 0, 400)]];
}

$failures = 0;
function check(string $name, bool $ok, $res = []): void
{
    global $failures;
    if ($ok) {
        echo "  ok    {$name}\n";
        return;
    }
    $failures++;
    echo "  FAIL  {$name}\n        " . substr(json_encode($res), 0, 600) . "\n";
}

function loan_row(mysqli $db, int $id): array
{
    return $db->query("SELECT * FROM loan WHERE id = {$id}")->fetch_assoc() ?: [];
}

$admin = token(1, 1);
$accountant = token(2, 6);
$esther = token(3, 2);
$otto = token(4, 2);
$client = token(10, 3);

/* ------------------------------------------------------------- access --- */

echo "Who may do what\n";
// The first call runs the schema helpers (loan_products, offers, info requests...).
$r = call('bo_summary', [], $admin);
check('admin: summary', $r['code'] === 200 && $r['body']['data']['caps'] === [
    'review_loans' => true, 'disburse' => true, 'payment_slips' => true, 'check_payouts' => true,
], $r);
$r = call('bo_summary', [], $accountant);
check('accountant: no loan reviews', $r['code'] === 200 && $r['body']['data']['caps']['review_loans'] === false
    && $r['body']['data']['caps']['disburse'] === true && $r['body']['data']['caps']['payment_slips'] === true, $r);
$r = call('bo_summary', [], $esther);
check('Esther: disburse and payouts only', $r['code'] === 200 && $r['body']['data']['caps'] === [
    'review_loans' => false, 'disburse' => true, 'payment_slips' => false, 'check_payouts' => true,
], $r);
check('other officer: refused', call('bo_summary', [], $otto)['code'] === 403);
check('client: refused', call('bo_summary', [], $client)['code'] === 403);
check('no token: refused', call('bo_summary')['code'] === 401);
check('accountant cannot review loans', call('bo_pending_loans', [], $accountant)['code'] === 403);
check('Esther cannot review slips', call('bo_payment_slips', [], $esther)['code'] === 403);

/* ------------------------------------------------------------- reviews --- */

$db->query("INSERT INTO loan_products (id, product_code, product_name, loan_period_months, period_unit, interest_rate, interest_type, repayment_frequency,
    minimum_amount, maximum_amount, processing_fee, penalty_rate, client_category, status)
    VALUES (1, 'P3', 'Three months', 3, 'month', 2, 'flat', 'monthly', 50000, 1000000, 10000, 0, 'all', 'active')");
$db->query("INSERT INTO loan (id, client_id, client_type, amount, requested_amount, loan_period, loan_period_unit, loan_product_id, interest_rate,
    interest_type, repayment_frequency, processing_fee, penalty_rate, notes, datetime, status) VALUES
    (21, 10, 'customer', 500000, 500000, 3, 'month', 1, 2, 'flat', 'monthly', 10000, 0, 'Stock for December', NOW(), 'PENDING'),
    (22, 11, 'member',   300000, 300000, 3, 'month', 1, 2, 'flat', 'monthly', 10000, 0, 'School fees', NOW(), 'PENDING'),
    (23, 11, 'member',   200000, 200000, 3, 'month', 1, 2, 'flat', 'monthly', 10000, 0, '', NOW(), 'PENDING')");

echo "Loan reviews\n";
$r = call('bo_pending_loans', [], $admin);
$byId = array_column($r['body']['data']['loans'] ?? [], null, 'id');
check('lists the pending loans', $r['code'] === 200 && count($byId) === 3, $r);
check('customer loan: offer, NIN not checked, limit shown', ($byId[21]['makes_offer'] ?? null) === true && ($byId[21]['nin_verified'] ?? null) === false
    && (float)($byId[21]['loan_limit'] ?? 0) === 800000.0 && ($byId[21]['phone'] ?? '') === '0772000111' && ($byId[21]['product'] ?? '') === 'Three months', $byId[21] ?? $r);
check('member loan: no offer step', ($byId[22]['makes_offer'] ?? null) === false && ($byId[22]['reason'] ?? '') === 'School fees', $byId[22] ?? $r);
check('officers listed for info requests', array_column($r['body']['data']['officers'] ?? [], 'name', 'id') === [3 => 'Esther Kayondo', 4 => 'Otto Officer'], $r);

$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'requested'], $admin);
check('offer refused until the NIN is checked', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'NIN'), $r);
$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'custom', 'custom_amount' => '5000',
    'nin_verified' => true], $admin);
check('custom offer under 10,000 refused', $r['code'] === 422, $r);
$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'custom', 'custom_amount' => '450,000',
    'nin_verified' => true, 'nin_reference' => 'STREAM-1', 'comments' => 'Welcome'], $admin);
$loan = loan_row($db, 21);
check('custom offer sent', $r['code'] === 200 && $loan['status'] === 'OFFERED' && (float)$loan['offer_amount'] === 450000.0
    && $loan['offer_choice'] === 'custom', [$r, $loan]);
check('NIN recorded as checked', $db->query("SELECT nin_verification_ref FROM customers WHERE user_id = 10")->fetch_row()[0] === 'STREAM-1');
check('offer audited', (int)$db->query("SELECT COUNT(*) FROM loan_audit_trail WHERE loan_id = 21 AND action = 'approved' AND actor_id = 1")->fetch_row()[0] === 1);
$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve'], $admin);
check('a loan already decided is refused', $r['code'] === 409, $r);

$r = call('bo_review_loan', ['loan_id' => 22, 'decision' => 'approve'], $admin);
check('member loan approved for payout', $r['code'] === 200 && loan_row($db, 22)['status'] === 'APPROVED', $r);
$r = call('bo_review_loan', ['loan_id' => 23, 'decision' => 'reject'], $admin);
check('reject needs a reason', $r['code'] === 422, $r);
$r = call('bo_review_loan', ['loan_id' => 23, 'decision' => 'request_info', 'info_details' => 'Payslip please', 'officer_id' => 3], $admin);
$loan = loan_row($db, 23);
check('information requested', $r['code'] === 200 && $loan['status'] === 'PENDING' && $loan['info_request_status'] === 'requested'
    && (int)$loan['assigned_officer_id'] === 3, [$r, $loan]);
$r = call('bo_review_loan', ['loan_id' => 23, 'decision' => 'reject', 'reason' => 'Income too low'], $admin);
$loan = loan_row($db, 23);
check('loan rejected with its reason', $r['code'] === 200 && $loan['status'] === 'REJECTED' && $loan['rejection_reason'] === 'Income too low', [$r, $loan]);

/* ------------------------------------------------------------- payouts --- */

$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, interest, loan_period, loan_period_unit, loan_product_id, interest_rate,
    interest_type, repayment_frequency, processing_fee, penalty_rate, due_date, datetime, status, disbursed_at) VALUES
    (31, 11, 'member', 1000000, 1060000, 60000, 3, 'month', 1, 2, 'flat', 'monthly', 10000, 0, DATE_ADD(NOW(), INTERVAL 1 MONTH), NOW(), 'OUTSTANDING', NOW())");
$db->query("INSERT INTO loan_topup_requests (id, loan_id, client_id, client_type, amount, loan_period, status) VALUES (5, 31, 11, 'member', 200000, 2, 'APPROVED')");

echo "Payouts\n";
$r = call('bo_disbursements', [], $esther);
check('Esther sees loans and top-ups to pay', $r['code'] === 200 && array_column($r['body']['data']['loans'] ?? [], 'id') === [22]
    && array_column($r['body']['data']['topups'] ?? [], 'id') === [5], $r);
check('net payout after the fee', (float)($r['body']['data']['loans'][0]['net_payout'] ?? 0) === 290000.0, $r);
check('payout method needed', call('bo_disburse', ['id' => 22, 'method' => 'pigeon'], $esther)['code'] === 409);
$r = call('bo_disburse', ['id' => 22, 'method' => 'mobile_money', 'reference' => 'MM-0772', 'notes' => 'Sent'], $esther);
$loan = loan_row($db, 22);
check('loan paid out by Esther', $r['code'] === 200 && $loan['status'] === 'OUTSTANDING' && (int)$loan['disbursed_by'] === 3
    && $loan['disbursement_reference'] === 'MM-0772', [$r, $loan]);
check('paying twice refused', call('bo_disburse', ['id' => 22, 'method' => 'cash'], $accountant)['code'] === 409);
$r = call('bo_disburse', ['kind' => 'topup', 'id' => 5, 'method' => 'cash'], $accountant);
$loan = loan_row($db, 31);
check('top-up paid out and added to its loan', $r['code'] === 200 && (float)$loan['amount'] === 1200000.0
    && $db->query('SELECT status FROM loan_topup_requests WHERE id = 5')->fetch_row()[0] === 'DISBURSED', [$r, $loan]);
check('admin cannot pay a client-only offer', call('bo_disburse', ['id' => 21, 'method' => 'cash'], $admin)['code'] === 409);

/* ------------------------------------------------------------- slips --- */

$db->query("INSERT INTO payments (id, loan_id, user_id, amount, status, datetime) VALUES (41, 31, 11, 100000, 'PENDING', NOW()), (42, 31, 11, 50000, 'PENDING', NOW())");

echo "Payment slips\n";
$r = call('bo_payment_slips', [], $accountant);
check('pending slips listed', $r['code'] === 200 && array_column($r['body']['data']['slips'] ?? [], 'id') === [41, 42], $r);
check('missing slip file: 404', call('bo_payment_slip_file', ['payment_id' => 41], $accountant)['code'] === 404);
$before = (float)loan_row($db, 31)['loan_balance'];
$r = call('bo_review_slip', ['payment_id' => 41, 'decision' => 'approve'], $accountant);
check('slip approved: balance down', $r['code'] === 200 && abs($before - 100000 - (float)loan_row($db, 31)['loan_balance']) < 0.01, [$r, $before]);
check('reject needs a reason', call('bo_review_slip', ['payment_id' => 42, 'decision' => 'reject'], $accountant)['code'] === 409);
$r = call('bo_review_slip', ['payment_id' => 42, 'decision' => 'reject', 'note' => 'Slip unreadable'], $admin);
check('slip rejected by admin', $r['code'] === 200 && $db->query('SELECT status FROM payments WHERE id = 42')->fetch_row()[0] === 'REJECTED', $r);

/* ------------------------------------------------------------- checks --- */

$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, outstanding_balance, loan_period, datetime, due_date, status) VALUES
    (51, 11, 'member', 100000, 110000, 110000, 1, '2026-10-01 09:00:00', '2026-11-01', 'OUTSTANDING'),
    (52, 11, 'member', 100000, 110000, 110000, 1, '2026-10-01 09:00:00', '2026-11-01', 'OUTSTANDING')");

echo "Payouts to Check\n";
$r = call('bo_payouts', [], $esther);
check('unrecorded payouts listed', $r['code'] === 200 && array_column($r['body']['data']['loans'] ?? [], 'id') === [51, 52], $r);
$r = call('bo_answer_payout', ['loan_id' => 51, 'decision' => 'confirm', 'date' => '2026-10-02', 'method' => 'bank_transfer', 'reference' => 'BT-9'], $esther);
check('payout recorded', $r['code'] === 200 && loan_row($db, 51)['disbursed_at'] === '2026-10-02 00:00:00', $r);
check('future date refused', call('bo_answer_payout', ['loan_id' => 52, 'decision' => 'confirm', 'date' => '2099-01-01', 'method' => 'cash'], $esther)['code'] === 409);
$r = call('bo_answer_payout', ['loan_id' => 52, 'decision' => 'move_back', 'reason' => 'Bank shows no transfer'], $accountant);
check('moved back to approved', $r['code'] === 200 && loan_row($db, 52)['status'] === 'APPROVED', $r);

$r = call('bo_summary', [], $admin);
check('counts', $r['code'] === 200 && $r['body']['data']['counts'] === [
    'pending_loans' => 0, 'to_disburse' => 1, 'payment_slips' => 0, 'payouts_to_check' => 0,
], $r);

echo $failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

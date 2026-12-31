<?php
declare(strict_types=1);

/**
 * Repeatable check of the back-office actions in the mobile API
 * (backoffice_api.php): loan reviews, editing unpaid loans, top-up reviews,
 * payouts (by hand and the Yo! Payments actions), payment slips and Payouts to
 * Check, and who may use each. The Yo payouts themselves are checked in
 * tests/yo_payments_test.php; here Yo is switched on only to check the
 * actions' answers, so start the server with OPENSSL_CONF set on Windows.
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
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, business_name VARCHAR(120), phone VARCHAR(30), email VARCHAR(120), nin VARCHAR(30),
        nin_verified_at DATETIME NULL, nin_verified_by INT NULL, nin_verification_ref VARCHAR(100) NULL, loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB',
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, employer VARCHAR(120), gender VARCHAR(20), dob DATE NULL, phone VARCHAR(30), nin VARCHAR(30), work_email VARCHAR(120), home_address VARCHAR(190),
        bank_name VARCHAR(60), bank_account VARCHAR(60), loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB',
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
        loan_period INT, status VARCHAR(20), rejection_reason TEXT NULL, assigned_officer_id INT NULL, info_request_details TEXT NULL,
        officer_response TEXT NULL, request_notes TEXT NULL, created_at DATETIME NULL, disbursed_at DATETIME NULL, disbursed_by INT NULL, disbursement_method VARCHAR(30) NULL,
        disbursement_reference VARCHAR(60) NULL, disbursement_notes TEXT NULL, updated_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE topup_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, topup_id INT, actor_id INT, actor_role INT, action VARCHAR(50),
        comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, user_id INT NULL, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, title VARCHAR(200), message TEXT, type VARCHAR(40),
        status VARCHAR(20), created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB',
    'CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT,
        reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE loan_messages (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, sender_name VARCHAR(100), message_type VARCHAR(40),
        message TEXT, is_read INT, created_at DATETIME) ENGINE=InnoDB',
    "INSERT INTO user (id, fname, lname, username, role, email) VALUES
        (1, 'Ada', 'Admin', 'admin', 1, 'admin@example.test'),
        (2, 'Abel', 'Accounts', 'acc', 6, 'acc@example.test'),
        (3, 'Esther', 'Kayondo', 'esther', 2, 'esther@example.test'),
        (4, 'Otto', 'Officer', 'otto', 2, 'otto@example.test'),
        (10, 'Cara', 'Client', 'cara', 3, 'cara@example.test'),
        (11, 'Moses', 'Member', 'moses', 4, 'moses@example.test')",
    "INSERT INTO customers (user_id, phone, nin, nin_verified_at, loan_limit) VALUES (10, '0772000111', 'CM900', NULL, 800000)",
    "INSERT INTO members (user_id, phone, loan_limit) VALUES (11, '0701000222', 2000000)",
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
    'review_loans' => true, 'edit_loans' => true, 'review_topups' => true, 'disburse' => true, 'yo_payouts' => false, 'payment_slips' => true, 'check_payouts' => true, 'correct_payouts' => true,
], $r);
$r = call('bo_summary', [], $accountant);
check('accountant: no loan reviews', $r['code'] === 200 && $r['body']['data']['caps']['review_loans'] === false
    && $r['body']['data']['caps']['disburse'] === true && $r['body']['data']['caps']['payment_slips'] === true, $r);
$r = call('bo_summary', [], $esther);
check('Esther: disburse and payouts only', $r['code'] === 200 && $r['body']['data']['caps'] === [
    'review_loans' => false, 'edit_loans' => false, 'review_topups' => false, 'disburse' => true, 'yo_payouts' => false, 'payment_slips' => false, 'check_payouts' => true, 'correct_payouts' => true,
], $r);
check('other officer: refused', call('bo_summary', [], $otto)['code'] === 403);
check('client: refused', call('bo_summary', [], $client)['code'] === 403);
check('no token: refused', call('bo_summary')['code'] === 401);
check('accountant cannot review loans', call('bo_pending_loans', [], $accountant)['code'] === 403);
check('accountant cannot edit loans', call('bo_editable_loans', [], $accountant)['code'] === 403);
check('accountant cannot review top-ups', call('bo_pending_topups', [], $accountant)['code'] === 403);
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
check('new client: nothing to judge in the repayment record', ($byId[21]['repayment_record']['level'] ?? '') === 'new', $byId[21] ?? $r);
$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, loan_period, loan_period_unit, repayment_frequency, datetime, due_date, status)
    VALUES (90, 10, 'customer', 300000, 300000, 1, 'month', 'monthly', DATE_SUB(NOW(), INTERVAL 60 DAY), DATE_SUB(CURDATE(), INTERVAL 30 DAY), 'OUTSTANDING')");
$late = array_column(call('bo_pending_loans', [], $admin)['body']['data']['loans'] ?? [], null, 'id')[21]['repayment_record'] ?? [];
check('client behind on another loan: record says so', ($late['level'] ?? '') === 'late' && ($late['label'] ?? '') === 'Late now' && str_contains($late['text'] ?? '', '#90'), $late);
$db->query('DELETE FROM loan WHERE id = 90');
check('officers listed for info requests', array_column($r['body']['data']['officers'] ?? [], 'name', 'id') === [3 => 'Esther Kayondo', 4 => 'Otto Officer'], $r);

$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'requested'], $admin);
check('offer refused until the NIN is checked', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'NIN'), $r);
$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'custom', 'custom_amount' => '5000',
    'nin_verified' => true], $admin);
check('custom offer under 10,000 refused', $r['code'] === 422, $r);
$r = call('bo_review_loan', ['loan_id' => 21, 'decision' => 'approve', 'offer_choice' => 'custom', 'custom_amount' => '30,000',
    'nin_verified' => true, 'nin_reference' => 'STREAM-1', 'comments' => 'Welcome'], $admin);
$loan = loan_row($db, 21);
check('custom offer below the product minimum sent', $r['code'] === 200 && $loan['status'] === 'OFFERED' && (float)$loan['offer_amount'] === 30000.0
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
check('the app may ask for the date paid out', ($r['body']['data']['paid_on'] ?? null) === true && isset($r['body']['data']['loans'][0]['applied_on'], $r['body']['data']['topups'][0]['requested_on']), $r);
check('net payout after the fee', (float)($r['body']['data']['loans'][0]['net_payout'] ?? 0) === 290000.0, $r);
check('Yo off: no Yo details', ($r['body']['data']['yo']['enabled'] ?? null) === false && array_key_exists('yo', $r['body']['data']['loans'][0] ?? [])
    && $r['body']['data']['loans'][0]['yo'] === null, $r['body']['data'] ?? $r);
$r = call('bo_yo_send', ['kind' => 'loan', 'id' => 22, 'phone' => '0701000222'], $esther);
check('Yo off: Send refused', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'not switched on'), $r);

echo "Yo! Payments\n";
// Switch Yo on with a key made here; no payout is sent in this test.
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $privateKey);
$stmt = $db->prepare("INSERT INTO yo_settings (id, enabled, mode, api_username, api_password, private_key) VALUES (1, 1, 'sandbox', 'yo-user', 'yo-pass', ?)");
$stmt->bind_param('s', $privateKey);
$stmt->execute();
$r = call('bo_summary', [], $esther);
check('Yo on: Esther may send Yo payouts', ($r['body']['data']['caps']['yo_payouts'] ?? null) === true, $r);
check('Yo on: an officer who cannot disburse may not', call('bo_summary', [], $otto)['code'] === 403);
$r = call('bo_disbursements', [], $esther);
$loanYo = $r['body']['data']['loans'][0]['yo'] ?? null;
$topupYo = $r['body']['data']['topups'][0]['yo'] ?? null;
check('Yo on: account shown', ($r['body']['data']['yo'] ?? null) === ['enabled' => true, 'mode' => 'sandbox', 'mode_label' => 'Test (sandbox)'], $r['body']['data']['yo'] ?? $r);
check('Yo on: number to pay from the borrower, not sent yet', $loanYo === ['phone' => '0701000222', 'payout' => null]
    && ($topupYo['phone'] ?? null) === '0701000222' && $topupYo['payout'] === null, [$loanYo, $topupYo]);
$r = call('bo_yo_send', ['kind' => 'loan', 'id' => 22, 'phone' => '12345'], $esther);
check('Send: not a mobile number refused', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'Uganda mobile'), $r);
$r = call('bo_yo_send', ['kind' => 'topup', 'id' => 999, 'phone' => '0701000222'], $esther);
check('Send: unknown top-up refused', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'not awaiting'), $r);
check('Send: officer refused', call('bo_yo_send', ['kind' => 'loan', 'id' => 22, 'phone' => '0701000222'], $otto)['code'] === 403);
$r = call('bo_yo_check', ['payout_id' => 999], $accountant);
check('Check status: unknown payout refused', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', 'not found'), $r);
check('no payout was started', (int)$db->query('SELECT COUNT(*) FROM yo_payouts')->fetch_row()[0] === 0);
$db->query('UPDATE yo_settings SET enabled = 0');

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
$early = ['loan_id' => 53, 'decision' => 'confirm', 'date' => '2026-08-15', 'method' => 'cash'];
$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, outstanding_balance, loan_period, datetime, due_date, status) VALUES
    (53, 11, 'member', 100000, 110000, 110000, 1, '2026-10-01 09:00:00', '2026-11-01', 'OUTSTANDING')");
check('date before the request refused', call('bo_answer_payout', $early, $esther)['code'] === 409);
check('accepted once entered late is confirmed', call('bo_answer_payout', $early + ['entered_late' => true], $esther)['code'] === 200 && loan_row($db, 53)['disbursed_at'] === '2026-08-15 00:00:00');
$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, outstanding_balance, loan_period, datetime, due_date, status) VALUES
    (54, 11, 'member', 100000, 110000, 110000, 1, '2026-10-01 09:00:00', '2026-11-01', 'APPROVED')");
$pay = ['kind' => 'loan', 'id' => 54, 'method' => 'cash'];
check('payout: future and earlier dates refused', call('bo_disburse', $pay + ['paid_on' => '2099-01-01'], $esther)['code'] === 409
    && call('bo_disburse', $pay + ['paid_on' => '2026-08-15'], $esther)['code'] === 409 && loan_row($db, 54)['status'] === 'APPROVED');
$r = call('bo_disburse', $pay + ['paid_on' => '2026-08-15', 'entered_late' => true], $esther);
check('payout saved with the date, period starts then', $r['code'] === 200 && loan_row($db, 54)['disbursed_at'] === '2026-08-15 00:00:00' && str_starts_with(loan_row($db, 54)['due_date'], '2026-09-15'), $r);
$db->query("INSERT INTO loan_topup_requests (id, loan_id, client_id, client_type, amount, loan_period, status, created_at) VALUES (54, 54, 11, 'member', 1000, 1, 'APPROVED', '2026-10-05')");
$r = call('bo_disburse', ['kind' => 'topup', 'id' => 54, 'method' => 'cash', 'paid_on' => '2026-10-07'], $esther);
check('top-up saved with the date', $r['code'] === 200 && $db->query('SELECT disbursed_at FROM loan_topup_requests WHERE id = 54')->fetch_row()[0] === '2026-10-07 00:00:00', $r);
$r = call('bo_paid_out', ['q' => '54'], $esther);
$found = $r['body']['data'] ?? [];
check('paid-out loans and top-ups found by loan number', $r['code'] === 200 && array_column($found['loans'] ?? [], 'id') === [54] && array_column($found['topups'] ?? [], 'id') === [54]
    && $found['loans'][0]['paid_on'] === '2026-08-15' && $found['loans'][0]['requested_on'] === '2026-10-01' && $found['loans'][0]['can_move_due'] === false && $found['topups'][0]['paid_on'] === '2026-10-07', $r);
check('only an admin may move the due date', (call('bo_paid_out', ['q' => '54'], $admin)['body']['data']['loans'][0]['can_move_due'] ?? null) === true);
check('all listed without a search', count(call('bo_paid_out', [], $accountant)['body']['data']['loans'] ?? []) > 1);
check('other officers cannot list or correct', call('bo_paid_out', [], $otto)['code'] === 403 && call('bo_correct_payout_date', ['kind' => 'loan', 'id' => 54], $otto)['code'] === 403);
$fix = ['kind' => 'loan', 'id' => 54, 'date' => '2026-08-20', 'was' => '2026-08-15', 'reason' => 'Bank statement', 'entered_late' => true];
check('correction: reason, stale date, early date and due date by others refused', call('bo_correct_payout_date', ['reason' => ''] + $fix, $esther)['code'] === 409
    && call('bo_correct_payout_date', ['was' => '2026-08-14'] + $fix, $esther)['code'] === 409 && call('bo_correct_payout_date', ['entered_late' => false] + $fix, $esther)['code'] === 409
    && call('bo_correct_payout_date', $fix + ['move_due' => true], $esther)['code'] === 409 && loan_row($db, 54)['disbursed_at'] === '2026-08-15 00:00:00');
$dueBefore = loan_row($db, 54)['due_date'];
$r = call('bo_correct_payout_date', $fix, $esther);
check('loan date corrected, due date kept', $r['code'] === 200 && loan_row($db, 54)['disbursed_at'] === '2026-08-20 00:00:00' && loan_row($db, 54)['due_date'] === $dueBefore, $r);
$r = call('bo_correct_payout_date', ['kind' => 'topup', 'id' => 54, 'date' => '2026-10-06', 'was' => '2026-10-07', 'reason' => 'Bank statement'], $accountant);
check('top-up date corrected', $r['code'] === 200 && $db->query('SELECT disbursed_at FROM loan_topup_requests WHERE id = 54')->fetch_row()[0] === '2026-10-06 00:00:00', $r);
$r = call('bo_answer_payout', ['loan_id' => 52, 'decision' => 'move_back', 'reason' => 'Bank shows no transfer'], $accountant);
check('moved back to approved', $r['code'] === 200 && loan_row($db, 52)['status'] === 'APPROVED', $r);

/* ------------------------------------------------------------- edits --- */

echo "Editing unpaid loans\n";
$r = call('bo_editable_loans', [], $admin);
$byId = array_column($r['body']['data']['loans'] ?? [], null, 'id');
check('offered and approved loans listed, paid-out ones not', $r['code'] === 200 && isset($byId[21], $byId[52]) && !isset($byId[22]) && !isset($byId[23]), array_keys($byId));
check('client loan: products to choose from, new offer on change', ($byId[21]['makes_offer'] ?? null) === true
    && array_column($byId[21]['products'] ?? [], 'name') === ['Three months'], $byId[21] ?? $r);
$r = call('bo_edit_loan', ['loan_id' => 21, 'amount' => '5,000'], $admin);
check('too small refused', $r['code'] === 409 && str_contains($r['body']['message'] ?? '', '10,000'), $r);
$r = call('bo_edit_loan', ['loan_id' => 21, 'amount' => '1,200,000', 'reason' => 'Smaller stock order', 'note' => 'Agreed by phone'], $admin);
$loan = loan_row($db, 21);
check('offer above the product maximum: client asked again', $r['code'] === 200 && ($r['body']['data']['offered'] ?? null) === true && $loan['status'] === 'OFFERED'
    && (float)$loan['offer_amount'] === 1200000.0 && $loan['notes'] === 'Smaller stock order', [$r, $loan]);
check('edit audited', (int)$db->query("SELECT COUNT(*) FROM loan_audit_trail WHERE loan_id = 21 AND action = 'loan_edited'")->fetch_row()[0] === 1);
$r = call('bo_edit_loan', ['loan_id' => 52, 'amount' => '120,000'], $admin);
$loan = loan_row($db, 52);
check('member loan stays approved, repriced', $r['code'] === 200 && $loan['status'] === 'APPROVED' && (float)$loan['amount'] === 120000.0, [$r, $loan]);
check('paid-out loan refused', call('bo_edit_loan', ['loan_id' => 22, 'amount' => '100000'], $admin)['code'] === 409);

/* ------------------------------------------------------------ top-ups --- */

$db->query("INSERT INTO loan_topup_requests (id, loan_id, client_id, client_type, amount, loan_period, status, request_notes, created_at) VALUES
    (7, 31, 11, 'member', 150000, 2, 'PENDING', 'More stock', NOW()),
    (8, 31, 11, 'member', 90000, 1, 'PENDING', '', NOW()),
    (9, 31, 11, 'member', 60000, 1, 'INFO_PROVIDED', '', NOW())");

echo "Top-up reviews\n";
$r = call('bo_pending_topups', [], $admin);
check('pending top-ups listed', $r['code'] === 200 && array_column($r['body']['data']['topups'] ?? [], 'id') === [7, 8, 9]
    && ($r['body']['data']['topups'][0]['notes'] ?? '') === 'More stock' && count($r['body']['data']['officers'] ?? []) === 2, $r);
$r = call('bo_review_topup', ['topup_id' => 7, 'decision' => 'approve', 'comments' => 'Good payer'], $admin);
check('top-up approved for payout', $r['code'] === 200 && $db->query('SELECT status FROM loan_topup_requests WHERE id = 7')->fetch_row()[0] === 'APPROVED', $r);
check('reviewing twice refused', call('bo_review_topup', ['topup_id' => 7, 'decision' => 'approve'], $admin)['code'] === 409);
check('reject needs a reason', call('bo_review_topup', ['topup_id' => 8, 'decision' => 'reject'], $admin)['code'] === 409);
$r = call('bo_review_topup', ['topup_id' => 8, 'decision' => 'reject', 'reason' => 'Balance too high'], $admin);
check('top-up rejected with its reason', $r['code'] === 200
    && $db->query('SELECT rejection_reason FROM loan_topup_requests WHERE id = 8')->fetch_row()[0] === 'Balance too high', $r);
check('information request needs an officer', call('bo_review_topup', ['topup_id' => 9, 'decision' => 'request_info', 'info_details' => 'Payslip'], $admin)['code'] === 409);
$r = call('bo_review_topup', ['topup_id' => 9, 'decision' => 'request_info', 'info_details' => 'Payslip', 'officer_id' => 4], $admin);
$t = $db->query('SELECT status, assigned_officer_id FROM loan_topup_requests WHERE id = 9')->fetch_assoc();
check('information requested from the officer', $r['code'] === 200 && $t['status'] === 'INFO_REQUESTED' && (int)$t['assigned_officer_id'] === 4, [$r, $t]);
check('the officer is told', (int)$db->query("SELECT COUNT(*) FROM loan_messages WHERE user_id = 4 AND message_type = 'topup_info_requested'")->fetch_row()[0] === 1);

$r = call('bo_summary', [], $admin);
check('counts', $r['code'] === 200 && $r['body']['data']['counts'] === [
    'pending_loans' => 0, 'loans_to_edit' => 2, 'pending_topups' => 0, 'to_disburse' => 2, 'payment_slips' => 0, 'payouts_to_check' => 0,
], $r);

echo $failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

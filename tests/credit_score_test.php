<?php
declare(strict_types=1);

/**
 * Checks the credit score and the accountants' disbursement emails.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=credit_test php tests/credit_score_test.php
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
    fwrite(STDERR, "Refusing to run: DB_NAME must name a disposable test database (it must contain \"test\").\n");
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
    'DROP TABLE IF EXISTS user, customers, loan, payments, scoreWeights, credit_evidence, client_documents, notifications, app_settings, loan_messages, loan_audit_trail, loan_products',
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90), role INT, status INT, image_url VARCHAR(90))',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, business_type VARCHAR(60), amount_last VARCHAR(40), amount_this VARCHAR(40), credit_score DECIMAL(5,1), loan_limit DECIMAL(14,2), id_front VARCHAR(90), id_back VARCHAR(90), stock VARCHAR(90), license VARCHAR(90), applicant_signature VARCHAR(90))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, organisation_id INT NULL, client_type VARCHAR(20), assigned_officer_id INT NULL, amount DECIMAL(14,2), loan_balance DECIMAL(14,2), loan_period INT, due_date DATETIME, datetime DATETIME, updated_at DATETIME, status VARCHAR(30))',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), datetime DATETIME, status VARCHAR(20))',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, title VARCHAR(200), message TEXT, type VARCHAR(40), status VARCHAR(20), created_at DATETIME, updated_at DATETIME)',
    'CREATE TABLE scoreWeights (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60), weight DECIMAL(5,2))',
    "INSERT INTO scoreWeights (name, weight) VALUES ('sectorRisk',.15),('esoRecommendation',.15),('mobileMoneyTransactions',.20),('personalRecords',.10),('businessRecords',.15),('repaymentHistory',.20),('documentation',.05)",
    "INSERT INTO user VALUES (1,'Cli','Ent','client@example.test',3,1,''),(2,'Acc','Off','acc@example.test',6,1,''),(3,'Acc','On','acc2@example.test',6,1,''),(4,'Old','Acc','gone@example.test',6,0,''),(5,'Full','Files','full@example.test',3,1,'p.jpg')",
    "INSERT INTO customers (user_id,business_type,amount_last,amount_this) VALUES (1,'Retail shop','1000000','1000000')",
    "INSERT INTO customers (user_id,business_type,amount_last,amount_this,id_front,id_back,stock,license,applicant_signature) VALUES (5,'Retail shop','1000000','1000000','a','b','c','d','e')",
] as $sql) {
    $conn->query($sql);
}

require dirname(__DIR__) . '/includes/loan_assessment.php';
require dirname(__DIR__) . '/includes/loan_notifications.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}

echo "Credit score\n";
credit_ensure_schema($conn);
$p = credit_profile_for_user($conn, 1);
// Sector 6 at .15 of the .85 that counts = 1.06.
check('sector 6 with nothing on file scores 1.1, not 6', $p['score'] === 1.1, $p['score']);
check('limit follows the score', $p['limit'] === 1110000.0, $p['limit']);
check('missing factors count 0', $p['components']['repaymentHistory']['score'] === 0.0
    && $p['components']['documentation']['score'] === 0.0 && $p['components']['mobileMoneyTransactions']['score'] === 0.0, $p['components']);
check('ESO recommendation is left out', $p['components']['esoRecommendation']['weight'] === 0.0);
check('counted weights total 1', abs(array_sum(array_column($p['components'], 'weight')) - 1) < 1e-9);
$signup = loan_assessment_limit('Retail shop', '1000000', '1000000');
check('sign-up uses the same score', $signup['score'] === 1.1 && $signup['limit'] === 1110000.0, $signup['score']);
check('no turnover: no limit', loan_assessment_limit('Retail shop', '', '')['limit'] === 0.0);

$p = credit_profile_for_user($conn, 5);
check('files on record add a little (1.6)', $p['score'] === 1.6, $p['score']);

$momo = ['id' => 1, 'doc_type' => 'mobile_money', 'ai_score' => 2, 'monthly_income' => 800000, 'extracted_json' => json_encode(['matches_expected_type' => true, 'months_covered' => 6, 'name_matches_client' => 'yes'])];
$c = credit_profile_compute($conn, 'Retail shop', '1000000', '1000000', [$momo], 1);
check('a weak statement counts at its own score', $c['components']['mobileMoneyTransactions']['score'] === 2.0, $c['components']['mobileMoneyTransactions']);
check('verified income replaces declared', $c['income_used'] === 800000.0, $c['income_used']);

$conn->query("INSERT INTO loan (id,client_id,client_type,amount,loan_balance,loan_period,due_date,datetime,status) VALUES (50,5,'customer',300000,0,3,NOW() - INTERVAL 1 MONTH,NOW() - INTERVAL 4 MONTH,'CLEARED')");
$conn->query('INSERT INTO payments (loan_id,amount,datetime) VALUES (50,100000,NOW() - INTERVAL 3 MONTH),(50,100000,NOW() - INTERVAL 2 MONTH),(50,100000,NOW() - INTERVAL 1 MONTH)');
credit_cache_reset();
$p = credit_profile_for_user($conn, 5);
check('a loan repaid on time raises the score (4.0)', $p['score'] === 4.0, $p['score']);

credit_refresh_new_client($conn, 5, true);
$row = $conn->query('SELECT credit_score, loan_limit FROM customers WHERE user_id = 5')->fetch_assoc();
check('a limit typed in by staff is kept', (float)$row['credit_score'] === 4.0 && $row['loan_limit'] === null, $row);

echo "Accountant emails\n";
notification_prefs_save($conn, 2, false, false); // accountant 2 turned email off
loan_offers_ensure_schema($conn);
$conn->query("INSERT INTO loan (id,client_id,client_type,amount,offer_amount,loan_period,datetime,status,processing_fee) VALUES (60,1,'customer',500000,500000,3,NOW(),'OFFERED',20000)");
$r = loan_offer_respond($conn, 1, 60, 'accept');
check('offer accepted', $r['ok'] === true, $r);
loan_notify_topup_approved($conn, 7, 60, 150000.0, 'ok');
loan_notify_decision($conn, 60, 'approve', ['offer_amount' => 500000, 'new_status' => 'OFFERED']);
loan_notify_decision($conn, 60, 'reject', ['reason' => 'test']);

// Emails go out after the response; these checks run after them.
register_shutdown_function(static function () use ($conn): void {
    $to = static fn(string $start): array => array_values(array_map(static fn($m) => $m[0],
        array_filter($GLOBALS['sent'], static fn($m) => str_starts_with($m[1], $start) && str_starts_with($m[0], 'acc') || str_starts_with($m[1], $start) && $m[0] === 'gone@example.test')));
    $both = ['acc@example.test', 'acc2@example.test'];
    check('accepted offer: every active accountant, even with email off', $to('Disburse loan #60') === $both, $GLOBALS['sent']);
    check('the subject has the amount to send', (bool)array_filter($GLOBALS['sent'], static fn($m) => str_contains($m[1], 'UGX 480,000')), $GLOBALS['sent']);
    check('approved top-up: every active accountant', $to('Disburse top-up') === $both, $GLOBALS['sent']);
    check('approval: every active accountant', $to('Loan #60 approved') === $both, $GLOBALS['sent']);
    check('rejection still follows preferences', $to('Loan #60 rejected') === ['acc2@example.test'], $GLOBALS['sent']);
    echo $GLOBALS['failed'] === 0 ? "All checks passed.\n" : "{$GLOBALS['failed']} check(s) failed.\n";
    exit($GLOBALS['failed'] === 0 ? 0 : 1);
});

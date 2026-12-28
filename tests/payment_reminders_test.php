<?php
declare(strict_types=1);

/**
 * Checks repayment monitoring, SMS and payment reminders (includes/loan_repayments.php,
 * includes/sms.php, includes/payment_reminders.php) against a stand-in provider.
 *
 *   php -S 127.0.0.1:3398 tests/fake_sms.php
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=sms_test php tests/payment_reminders_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Emails are caught here, never sent. Exit code 0 means every check passed.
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
putenv('SMS_API_URL=http://127.0.0.1:3398/');
putenv('SITE_URL=https://site.test');
$logFile = sys_get_temp_dir() . '/nsimbi_sms_test.log';
@unlink($logFile);

$emails = [];
$emailWorks = true;
function sendEmail($to, $subject, $body, $alt = '', $bcc = []): bool
{
    global $emails, $emailWorks;
    if ($emailWorks) {
        $emails[$to][] = [$subject, $body];
    }
    return $emailWorks;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');
$conn->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($conn->query('SHOW TABLES')->fetch_all() as [$table]) {
    $conn->query("DROP TABLE `{$table}`");
}
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90), role INT, status INT)',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), email VARCHAR(90), loan_limit DECIMAL(14,2), district VARCHAR(60), location VARCHAR(90), referred_by INT NULL)',
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), home_address VARCHAR(90))',
    'CREATE TABLE startups (id INT PRIMARY KEY, startup_id INT, company_name VARCHAR(90), ceo_name VARCHAR(90), email VARCHAR(90), phone VARCHAR(30), company_location VARCHAR(90))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), interest DECIMAL(14,2) NULL, interest_rate DECIMAL(8,3) NULL,
        loan_balance DECIMAL(14,2) NULL, loan_period INT, phone VARCHAR(30) NULL, disbursed_at DATETIME NULL, due_date DATETIME NULL, datetime DATETIME NULL,
        updated_at DATETIME NULL, assigned_officer_id INT NULL, status VARCHAR(30))',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME)',
    'CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, status VARCHAR(20), disbursed_at DATETIME NULL)',
    "INSERT INTO user VALUES (1,'Ada','Admin','admin@x.test',1,1),(2,'Olive','Officer','o1@x.test',2,1),(3,'Otto','Officer','o2@x.test',2,1),
        (11,'Grace','Prompt','',3,1),(12,'Larry','Late','',3,1),(13,'Ben','Badphone','',3,1),(14,'Sue','Slip','',3,1),(15,'Rita','Reformed','',3,1),(16,'Tom','Topup','',3,1)",
    "INSERT INTO customers (user_id, phone) VALUES (11,'0772000001'),(12,'0772000002'),(13,'12345'),(14,'0772000006'),(15,'0772000007'),(16,'0772000008')",
    // Startup id 11 is also customer 11's user id.
    "INSERT INTO startups VALUES (11, 99, 'Acme Ltd', 'Ann', '', '0772000009', 'Kampala')",
] as $sql) {
    $conn->query($sql);
}

require dirname(__DIR__) . '/includes/payment_reminders.php';
loan_products_ensure_schema($conn);
organisations_ensure_table($conn);
officer_assignment_ensure_schema($conn);

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
function refused(callable $fn): string
{
    try {
        $fn();
    } catch (DomainException $e) {
        return $e->getMessage();
    }
    return '';
}
function loan(array $l, array $payments = []): int
{
    global $conn;
    $l += ['client_type' => 'customer', 'interest' => 0, 'loan_period' => 3, 'loan_period_unit' => 'month', 'status' => 'OUTSTANDING', 'assigned_officer_id' => 2, 'datetime' => $l['disbursed_at'] ?? null];
    $l += ['loan_balance' => $l['amount'] + $l['interest'] - array_sum(array_column($payments, 1))];
    $stmt = $conn->prepare('INSERT INTO loan (' . implode(',', array_keys($l)) . ') VALUES (' . implode(',', array_fill(0, count($l), '?')) . ')');
    $stmt->execute(array_values($l));
    $id = (int)$conn->insert_id;
    foreach ($payments as $p) {
        $stmt = $conn->prepare('INSERT INTO payments (loan_id, datetime, amount, status) VALUES (?, ?, ?, ?)');
        $stmt->execute([$id, $p[0], $p[1], $p[2] ?? 'SUCCESSFUL']);
    }
    return $id;
}
function sms_requests(): array
{
    global $logFile;
    return is_file($logFile) ? array_map(static fn($l) => json_decode($l, true), file($logFile)) : [];
}

echo "Installments\n";
$base = ['amount' => 300000, 'interest' => 0, 'loan_balance' => 300000, 'loan_period' => 3, 'loan_period_unit' => 'month', 'status' => 'OUTSTANDING',
    'disbursed_at' => '2026-10-10 09:00:00', 'due_date' => '2027-01-10 09:00:00'];
check('monthly, as on the schedule page', repayment_due_dates($base) === ['2026-11-10', '2026-12-10', '2027-01-10'], repayment_due_dates($base));
$product = ['loan_product_id' => 1, 'repayment_frequency' => 'weekly', 'loan_period' => 1, 'due_date' => '2026-11-10'] + $base;
$dates = repayment_due_dates($product);
check('weekly product: same dates as loan_product_schedule', $dates === array_column(loan_product_schedule(loan_product_terms_from_loan($product), 300000, new DateTimeImmutable('2026-10-10')), 'due_date'), $dates);
check('edited due date: counted back, inside the month', repayment_due_dates(['due_date' => '2027-03-31', 'disbursed_at' => null, 'datetime' => null] + $base) === ['2027-01-31', '2027-02-28', '2027-03-31'],
    repayment_due_dates(['due_date' => '2027-03-31', 'disbursed_at' => null, 'datetime' => null] + $base));
check('zero dates give nothing', repayment_due_dates(['due_date' => '0000-00-00 00:00:00', 'disbursed_at' => null, 'datetime' => null] + $base) === []);

$st = repayment_state($base, [], '', '2026-12-28');
check('nothing paid: late since the first installment', $st['late_since'] === '2026-11-10' && $st['days_late'] === 48 && abs($st['late_amount'] - 200000) < 1, $st);
$st = repayment_state(['loan_balance' => 100000] + $base, [['2026-11-10', 100000], ['2026-12-15', 100000]], '', '2026-12-28');
check('paid 5 days late once: not late now, history kept', $st['days_late'] === 0 && $st['late'] === 1 && $st['worst_days'] === 5 && $st['judged'] === 2, $st);
check('next payment', $st['next_due'] === '2027-01-10' && abs($st['next_amount'] - 100000) < 1 && $st['days_to_due'] === 13, $st);
$st = repayment_state(['loan_balance' => 100000] + $base, [], '', '2026-12-28');
check('balance lowered with no payment recorded: not late', $st['days_late'] === 0 && $st['late'] === 0, $st);
$st = repayment_state(['loan_balance' => 0, 'status' => 'CLEARED'] + $base, [], '', '2027-02-01');
check('cleared with no payments recorded: not judged', $st['judged'] === 0 && $st['late'] === 0, $st);
$st = repayment_state(['loan_balance' => 110000, 'sur_charge' => 10000] + $base, [['2026-11-10', 100000], ['2026-12-10', 100000]], '', '2027-01-20');
check('penalty after the due date does not make earlier payments late', $st['late'] === 1 && $st['days_late'] === 10 && abs($st['late_amount'] - 110000) < 1, $st);
$top = ['amount' => 600000, 'loan_balance' => 500000, 'loan_period' => 6, 'due_date' => '2027-04-10 09:00:00'] + $base;
$st = repayment_state($top, [['2026-11-10', 100000]], '2026-11-20', '2026-12-05');
check('top-up: earlier installments not judged, the rest spread after it', $st['days_late'] === 0 && $st['next_due'] === '2026-12-10' && abs($st['next_amount'] - 100000) < 1, $st);

// Monday 2026-12-28 from here on.
$today = '2026-12-28';
$grace = loan(['client_id' => 11, 'amount' => 300000, 'disbursed_at' => '2026-12-02', 'due_date' => '2027-03-02']);              // due 2 Jan, 5 days
$larry = loan(['client_id' => 12, 'amount' => 300000, 'disbursed_at' => '2026-10-10', 'due_date' => '2027-01-10', 'assigned_officer_id' => 3]); // late, next in 13 days
$ben   = loan(['client_id' => 13, 'amount' => 300000, 'disbursed_at' => '2026-11-29', 'due_date' => '2027-02-28']);              // due 29 Dec, bad phone
$sue   = loan(['client_id' => 14, 'amount' => 300000, 'disbursed_at' => '2026-12-01', 'due_date' => '2027-03-01', 'loan_balance' => 300000], [['2026-12-27', 100000, 'PENDING']]);
$ritaOld = loan(['client_id' => 15, 'amount' => 100000, 'loan_period' => 1, 'disbursed_at' => '2026-08-01', 'due_date' => '2026-09-01', 'status' => 'CLEARED'], [['2026-09-21', 100000]]);
$rita  = loan(['client_id' => 15, 'amount' => 300000, 'disbursed_at' => '2026-12-03', 'due_date' => '2027-03-03']);              // due 3 Jan
$acme  = loan(['client_id' => 11, 'client_type' => 'startup', 'amount' => 90000, 'loan_period' => 1, 'disbursed_at' => '2026-10-01', 'due_date' => '2026-11-01', 'assigned_officer_id' => null]);
$pend  = loan(['client_id' => 12, 'amount' => 500000, 'disbursed_at' => null, 'due_date' => '2026-11-01', 'status' => 'PENDING']);
$appr  = loan(['client_id' => 12, 'amount' => 500000, 'disbursed_at' => null, 'due_date' => '2026-11-01', 'status' => 'APPROVED']);

echo "Client records\n";
$r = repayment_client_record($conn, 'customer', 12, $today);
check('late client is flagged, unpaid-out loans ignored', $r['level'] === 'late' && $r['late_loans'] === [$larry] && $r['loans'] === 1, $r);
$r = repayment_client_record($conn, 'customer', 11, $today);
check("a startup's late loan is not put on the person with the same id", $r['level'] === 'new' && $r['loans'] === 1, $r);
check('the startup is flagged', repayment_client_record($conn, 'startup', 11, $today)['late_loans'] === [$acme]);
$r = repayment_client_record($conn, 'customer', 15, $today);
check('paid late before', $r['level'] === 'was_late' && $r['worst_days'] === 20, $r);
check('reviewer sees it on the new request', str_contains(repayment_record_html(repayment_record_for_loan($conn, $conn->query("SELECT * FROM loan WHERE id = {$pend}")->fetch_assoc())), 'Behind by'));

echo "Settings\n";
check('cannot switch on without a key', str_contains(refused(fn() => sms_settings_save($conn, ['enabled' => 1, 'provider' => 'africastalking', 'username' => 'u'], 1)), 'API key'));
check('other provider must use https', str_contains(refused(fn() => sms_settings_save($conn, ['enabled' => 1, 'provider' => 'custom', 'custom_url' => 'http://x.test/?t={phone}&m={message}'], 1)), 'https'));
$save = ['enabled' => 1, 'provider' => 'africastalking', 'username' => 'nsimbi', 'api_key' => 'at-key', 'sender_id' => 'NSIMBI', 'remind_days' => 7, 'staff_weekly' => 1, 'staff_late' => 'weekdays'];
sms_settings_save($conn, $save, 1);
sms_settings_save($conn, ['api_key' => ''] + $save, 1);
$s = sms_settings($conn);
check('blank key keeps the saved one', $s['api_key'] === 'at-key' && $s['enabled'] && $s['remind_days'] === 7 && $s['staff_late'] === 'weekdays' && $s['sender_id'] === 'NSIMBI', $s);
check('balance', sms_balance($s) === 'UGX 1785.50');
check('sandbox uses the test site', (static function () use ($s): bool {
    putenv('SMS_API_URL');
    $ok = sms_africastalking_url(['username' => 'sandbox'] + $s, 'messaging') === 'https://api.sandbox.africastalking.com/version1/messaging'
        && sms_africastalking_url($s, 'messaging') === 'https://api.africastalking.com/version1/messaging';
    putenv('SMS_API_URL=http://127.0.0.1:3398/');
    return $ok;
})());

echo "Run\n";
@unlink($logFile);
$line = payment_reminders_run($conn, 2000, $today);
$sent = array_column(array_column(sms_requests(), 'post'), 'message', 'to');
check('SMS only to clients due within 7 days', array_keys($sent) === ['+256772000001', '+256772000007'], [$line, $sent]);
check('message', ($sent['+256772000001'] ?? '') === 'Hello Grace, your Nsimbi Impact loan payment of UGX 100,000 is due in 5 days (2 Jan 2027). Please pay on time to keep a good record.', $sent);
check('sender and username passed', (sms_requests()[0]['post']['from'] ?? '') === 'NSIMBI' && sms_requests()[0]['post']['username'] === 'nsimbi');
check('bad phone logged as failed', $conn->query("SELECT status FROM sms_log WHERE loan_id = {$ben}")->fetch_row()[0] === 'FAILED');
check('client waiting for a slip check is not chased', $conn->query("SELECT COUNT(*) FROM sms_log WHERE loan_id = {$sue}")->fetch_row()[0] == 0);
check('admin gets both emails', count($emails['admin@x.test'] ?? []) === 2, array_map(static fn($m) => array_column($m, 0), $emails));
[$week, $late] = $emails['admin@x.test'] + [['', ''], ['', '']];
check('week email: everyone due Mon-Sun', str_contains($week[0], 'week: 4') && str_contains($week[1], 'Grace Prompt') && !str_contains($week[1], 'Larry'), $week[0]);
check('late email', $late[0] === 'Late payments: 2 late, 2 at risk' && str_contains($late[1], 'Acme Ltd') && str_contains($late[1], '48 days') && str_contains($late[1], 'Paid late 1 of 1 times'), $late);
check('officer sees only their own', count($emails['o2@x.test'] ?? []) === 1 && str_contains($emails['o2@x.test'][0][1], 'Larry') && !str_contains($emails['o2@x.test'][0][1], 'Acme')
    && !str_contains(implode('', array_column($emails['o1@x.test'] ?? [], 1)), 'Larry'), array_map(static fn($m) => array_column($m, 0), $emails));

$emailsBefore = $emails;
$n = count(sms_requests());
payment_reminders_run($conn, 2000, $today);
payment_reminders_run($conn, 2000, $today);
payment_reminders_run($conn, 2000, $today);
check('running again repeats nothing', count(sms_requests()) === $n && $emails === $emailsBefore);
check('and the day is marked done', app_setting_get($conn, 'payment_reminders_done') === $today);

$emails = [];
payment_reminders_run($conn, 2000, '2026-12-29');
check('next day: SMS again, late email only', count(sms_requests()) === $n + 2 && count($emails['admin@x.test']) === 1, $emails);
$emails = [];
$emailWorks = false;
payment_reminders_run($conn, 2000, '2026-12-30');
$emailWorks = true;
payment_reminders_run($conn, 2000, '2026-12-30');
check('an email that failed is tried again', count($emails['admin@x.test'] ?? []) === 1, $emails);
$emails = [];
payment_reminders_run($conn, 2000, '2027-01-02');
check('no staff emails at the weekend, SMS says today', !$emails && str_contains((string)json_encode(sms_requests()), 'is due today'), $emails);

echo "Provider answers\n";
$r = sms_send($conn, $s, '0772000004', 'x', 'test', 0, 'k1');
check('refused by the provider', $r['status'] === 'FAILED' && $r['detail'] === 'InvalidPhoneNumber', $r);
sms_send($conn, $s, '0772000004', 'x', 'test', 0, 'k1');
sms_send($conn, $s, '0772000004', 'x', 'test', 0, 'k1');
check('tried 3 times at most', sms_send($conn, $s, '0772000004', 'x', 'test', 0, 'k1') === null);
check('server error is unclear, never repeated', sms_send($conn, $s, '0772000005', 'x', 'test', 0, 'k2')['status'] === 'UNKNOWN' && sms_send($conn, $s, '0772000005', 'x', 'test', 0, 'k2') === null);
check('wrong key', str_contains(sms_send($conn, ['api_key' => 'bad'] + $s, '0772000001', 'x', 'test')['detail'], 'authentication is invalid'));
$c = ['provider' => 'custom', 'api_key' => 'p&ss', 'custom_url' => 'http://127.0.0.1:3398/custom?to={phone}&text={message}&pass={key}', 'custom_success' => 'OK'] + $s;
foreach (['GET', 'POST'] as $method) {
    $r = sms_send($conn, ['custom_method' => $method] + $c, '0772000001', 'Pay 50% & smile', 'test');
    $req = sms_requests();
    $req = end($req);
    check("other provider by {$method}", $r['status'] === 'SENT' && ($req[strtolower($method)]['text'] ?? '') === 'Pay 50% & smile', [$r, $req]);
}
$r = sms_send($conn, ['api_key' => 'secret-1'] + $c, '0772000001', 'x', 'test');
check('refusal shown without the key', $r['status'] === 'FAILED' && !str_contains($r['detail'], 'secret-1'), $r);

echo "Other providers with JSON\n";
$text = "Pay \"50%\" & smile\nToday é {key}";
$want = [
    'yoola' => ['', ['api_key' => 'good-key', 'phone' => '256772000001', 'message' => $text]],
    'smsug' => ['Bearer good-key', ['title' => 'Nsimbi Impact', 'message' => $text, 'contacts' => ['+256772000001']]],
    'swift' => ['good-key', ['type' => 'bulk', 'phones' => ['256772000001'], 'message' => $text]],
    'egosms' => ['', ['method' => 'SendSms', 'userdata' => ['username' => 'nsimbi', 'password' => 'good-key'], 'msgdata' => [['number' => '256772000001', 'message' => $text]]]],
];
check('every template is tested', array_keys($want) === array_keys(SMS_TEMPLATES));
$conn->query('ALTER TABLE sms_settings DROP COLUMN custom_headers, DROP COLUMN custom_body');
// In a new process: the check runs once in each.
$code = "require '" . str_replace('\\', '/', dirname(__DIR__)) . "/includes/sms.php'; sms_ensure_schema(new mysqli('" . (getenv('DB_HOST') ?: '127.0.0.1')
    . "', getenv('DB_USER'), (string)getenv('DB_PASS'), getenv('DB_NAME'), (int)(getenv('DB_PORT') ?: 3306)));";
exec(escapeshellarg(PHP_BINARY) . ' -d extension=mysqli -r ' . escapeshellarg($code), $out);
check('a table from before gets the new columns', $conn->query("SHOW COLUMNS FROM sms_settings LIKE 'custom_%'")->num_rows === 5, $out);
foreach (SMS_TEMPLATES as $key => $t) {
    $form = ['provider' => 'custom', 'custom_url' => $t['url'], 'custom_method' => $t['method'], 'custom_headers' => $t['headers'], 'custom_body' => $t['body'], 'custom_success' => $t['success'], 'sender_id' => ''] + $save;
    check("{$t['label']}: another provider's key is not kept", str_contains(refused(fn() => sms_settings_save($conn, ['api_key' => ''] + $form, 1)), 'API key'));
    sms_settings_save($conn, ['api_key' => 'good-key'] + $form, 1);
    sms_settings_save($conn, ['api_key' => ''] + $form, 1);
    $j = ['custom_url' => 'http://127.0.0.1:3398/json'] + sms_settings($conn);
    $r = sms_send($conn, $j, '0772000001', $text, 'test');
    $req = sms_requests();
    $req = end($req);
    check('  sent as its instructions say, without a blank sender', $r['status'] === 'SENT' && [$req['auth'], $req['json']] === $want[$key], [$r, $req]);
    check('  a refusal with status 200 is a failure', sms_send($conn, ['api_key' => 'bad'] + $j, '0772000001', 'x', 'test')['status'] === 'FAILED');
}
sms_send($conn, ['sender_id' => 'NSIMBI'] + $j, '0772000001', 'x', 'test');
$req = sms_requests();
check('sender ID passed', end($req)['json']['msgdata'][0]['senderid'] === 'NSIMBI');
foreach (['JSON to send is not valid' => ['custom_body' => '{"to": {phone}}'], 'must contain {phone}' => ['custom_body' => '{"a": "b"}'],
    'Name: value' => ['custom_headers' => 'nonsense'], 'answer the provider gives' => ['custom_success' => '']] as $why => $bad) {
    check("refused: {$why}", str_contains(refused(fn() => sms_settings_save($conn, $bad + ['api_key' => 'good-key'] + $form, 1)), $why));
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);

<?php
declare(strict_types=1);

/**
 * Checks phone notifications (includes/push.php) and the payment reminders sent
 * with them, against a stand-in for Firebase, and the app's register actions
 * when an api.php address is given (its server needs the same DB_* values).
 *
 *   php -S 127.0.0.1:3397 tests/fake_fcm.php
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=push_test php tests/push_test.php [http://127.0.0.1:8099/api.php]
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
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
$dir = sys_get_temp_dir();
$logFile = "{$dir}/nsimbi_fcm_test.log";
$keyFile = "{$dir}/nsimbi_fcm_test.json";
@unlink($logFile);
$pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($pair, $private);
file_put_contents("{$dir}/nsimbi_fcm_test.pub", openssl_pkey_get_details($pair)['key']);
$account = ['project_id' => 'nsimbi-test', 'client_email' => 'push@test', 'private_key' => $private, 'token_uri' => 'http://127.0.0.1:3397/token'];
file_put_contents($keyFile, json_encode($account));
putenv('FCM_API_URL=http://127.0.0.1:3397/');
putenv('FCM_CREDENTIALS');
ini_set('error_log', "{$dir}/nsimbi_push_test_errors.log");

function sendEmail($to, $subject, $body, $alt = '', $bcc = []): bool
{
    return true;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');
foreach ($conn->query('SHOW TABLES')->fetch_all() as [$table]) {
    $conn->query("DROP TABLE `{$table}`");
}
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(50), lname VARCHAR(50), email VARCHAR(90), role INT, status INT)',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), loan_limit DECIMAL(14,2))',
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30))',
    'CREATE TABLE startups (id INT PRIMARY KEY, startup_id INT, company_name VARCHAR(90), ceo_name VARCHAR(90), email VARCHAR(90), phone VARCHAR(30))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), interest DECIMAL(14,2) NULL, interest_rate DECIMAL(8,3) NULL,
        loan_balance DECIMAL(14,2) NULL, loan_period INT, phone VARCHAR(30) NULL, disbursed_at DATETIME NULL, due_date DATETIME NULL, datetime DATETIME NULL,
        updated_at DATETIME NULL, assigned_officer_id INT NULL, status VARCHAR(30))',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME)',
    'CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, status VARCHAR(20), disbursed_at DATETIME NULL)',
    "INSERT INTO user VALUES (11,'Grace','Client','',3,1),(12,'Moses','Member','',4,1),(13,'Bella','Blocked','',3,0),(14,'Sue','Slip','',3,1),
        (15,'Uma','Uninstalled','',3,1),(16,'Dan','Down','',3,1),(17,'Fay','Far','',3,1),(99,'Ann','Acme','',5,1),(2,'Otto','Officer','',2,1)",
    "INSERT INTO customers (user_id, phone) VALUES (11,''),(13,''),(14,''),(15,''),(16,''),(17,'')",
    "INSERT INTO members (user_id, phone) VALUES (12,'')",
    // Startup id 11 is also client 11's user id; its account is user 99.
    "INSERT INTO startups VALUES (11, 99, 'Acme Ltd', 'Ann', '', '')",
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
/** Messages Firebase was asked to send since the last call, by phone. */
function pushed(): array
{
    global $logFile;
    $out = [];
    foreach (is_file($logFile) ? file($logFile) : [] as $line) {
        $m = json_decode($line, true);
        $out[$m['token']][] = $m;
    }
    @unlink($logFile);
    return $out;
}
$loan = static function (int $client, string $type, string $due) use ($conn): int {
    $conn->query("INSERT INTO loan (client_id, client_type, amount, loan_balance, loan_period, disbursed_at, due_date, datetime, status)
        VALUES ({$client}, '{$type}', 100000, 100000, 1, '2026-12-01', '{$due}', '2026-12-01', 'OUTSTANDING')");
    return (int)$conn->insert_id;
};
$today = '2026-12-28';
$grace = $loan(11, 'customer', '2026-12-31');
$moses = $loan(12, 'member', '2026-12-29');
$acme = $loan(11, 'startup', '2026-12-28');
$loan(13, 'customer', '2026-12-31');
$sue = $loan(14, 'customer', '2026-12-31');
$conn->query("INSERT INTO payments (loan_id, amount, status, datetime) VALUES ({$sue}, 100000, 'PENDING', '2026-12-27')");
$loan(15, 'customer', '2026-12-31');
$dan = $loan(16, 'customer', '2026-12-31');
$loan(17, 'customer', '2027-01-20');
foreach ([11 => 'grace', 12 => 'moses', 13 => 'bella', 14 => 'sue', 15 => 'gone', 16 => 'down', 17 => 'fay', 99 => 'acme'] as $id => $phone) {
    push_register($conn, $id, $phone . '-phone', 'android');
}
push_register($conn, 11, 'grace-tablet', 'android');

echo "Not set up\n";
$line = payment_reminders_run($conn, 2000, $today);
check('nothing sent, and the summary says so', !pushed() && str_contains($line, 'Phone notifications: not set up'), $line);
putenv('FCM_CREDENTIALS=' . __FILE__);
check('a wrong file is reported', str_contains(push_problem(), 'not a service account key') && push_credentials() === null);

echo "Reminders\n";
putenv("FCM_CREDENTIALS={$keyFile}");
check('set up', push_problem() === '');
app_setting_set($conn, 'payment_reminders_done', '', 0);
$line = payment_reminders_run($conn, 2000, $today);
$sent = pushed();
ksort($sent);
check('client (both phones), member and startup; not blocked, slip sent or not due yet',
    array_keys($sent) === ['acme-phone', 'down-phone', 'gone-phone', 'grace-phone', 'grace-tablet', 'moses-phone'], [$line, array_keys($sent)]);
$n = $sent['grace-phone'][0]['notification'] ?? [];
check('text', $n === ['title' => 'Loan payment due in 3 days', 'body' => "UGX 100,000 for loan #{$grace} is due on 31 Dec 2026. Tap to open the app and pay."], $n);
check('today and tomorrow', ($sent['acme-phone'][0]['notification']['title'] ?? '') === 'Loan payment due today'
    && ($sent['moses-phone'][0]['notification']['title'] ?? '') === 'Loan payment due tomorrow');
$a = $sent['grace-phone'][0]['android'] ?? [];
check('pops up on the payments channel', ($a['priority'] ?? '') === 'HIGH' && ($a['notification']['channel_id'] ?? '') === PUSH_CHANNEL && ($a['notification']['tag'] ?? '') === "loan-{$grace}", $a);
check('summary', str_contains($line, 'Phone notifications: 3 sent, 1 failed'), $line);
check('a phone without the app any more is forgotten', $conn->query("SELECT COUNT(*) FROM push_tokens WHERE token = 'gone-phone'")->fetch_row()[0] == 0);
check('the day is not done while one failed', app_setting_get($conn, 'payment_reminders_done') !== $today);
payment_reminders_run($conn, 2000, $today);
check('running again only retries the one that failed', array_keys(pushed()) === ['down-phone']);
$conn->query("UPDATE loan SET loan_balance = 0, status = 'CLEARED' WHERE id IN ({$grace}, {$dan})");
payment_reminders_run($conn, 2000, '2026-12-29');
check('stops once paid; next day again for the rest; none after the due date', array_keys($p = pushed()) === ['moses-phone'], array_keys($p));
check('and the day is done', app_setting_get($conn, 'payment_reminders_done') === '2026-12-29');

echo "Phones\n";
push_register($conn, 12, 'grace-phone', 'android');
check('a shared phone belongs to the last sign-in', $conn->query("SELECT user_id FROM push_tokens WHERE token = 'grace-phone'")->fetch_row()[0] == 12);
push_unregister($conn, 11, 'grace-phone');
check("one account cannot remove another's phone", $conn->query("SELECT COUNT(*) FROM push_tokens WHERE token = 'grace-phone'")->fetch_row()[0] == 1);
for ($i = 0; $i < 8; $i++) {
    push_register($conn, 17, "fay-new-{$i}", 'android');
}
check('only the newest phones are kept', $conn->query('SELECT COUNT(*) FROM push_tokens WHERE user_id = 17')->fetch_row()[0] == PUSH_PHONES_PER_USER
    && $conn->query("SELECT COUNT(*) FROM push_tokens WHERE token = 'fay-new-7'")->fetch_row()[0] == 1);
$message = '';
try {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $other);
    push_access_token(['client_email' => 'other@test', 'private_key' => $other] + $account);
} catch (DomainException $e) {
    $message = $e->getMessage();
}
check('a refused key is explained', $message === 'Google did not accept the Firebase key: Invalid JWT Signature.', $message);

if ($api = $argv[1] ?? '') {
    echo "API\n";
    require dirname(__DIR__) . '/config.php';
    require dirname(__DIR__) . '/jwt.php';
    $call = static function (string $action, array $body, int $userId) use ($api): int {
        $ch = curl_init($api);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode(['action' => $action] + $body),
            CURLOPT_HTTPHEADER => array_filter(['Content-Type: application/json', $userId ? 'Authorization: Bearer ' . createJWT(['sub' => $userId]) : ''])]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    };
    $token = str_repeat('Ab3:_-', 25);
    $owner = static fn() => $conn->query("SELECT user_id FROM push_tokens WHERE token = '{$token}'")->fetch_row()[0] ?? null;
    check('register', $call('push_register', ['token' => $token, 'platform' => 'android'], 11) === 200 && $owner() == 11, $owner());
    check('startup too', $call('push_register', ['token' => $token], 99) === 200 && $owner() == 99);
    check('unregister', $call('push_unregister', ['token' => $token], 99) === 200 && $owner() === null);
    check('bad code refused', $call('push_register', ['token' => 'x'], 11) === 422);
    check('officers refused', $call('push_register', ['token' => $token], 2) === 403);
    check('no sign-in refused', $call('push_register', ['token' => $token], 0) === 401);
}
array_map(static fn(string $f) => @unlink("{$dir}/nsimbi_{$f}"), ['fcm_test.json', 'fcm_test.pub', 'fcm_test.log', 'push_test_errors.log']);
echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);

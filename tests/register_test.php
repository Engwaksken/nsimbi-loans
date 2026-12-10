<?php
declare(strict_types=1);

/**
 * Checks the mobile API's add_client (self-registration) action.
 *
 *   php tests/register_test.php http://127.0.0.1:8099/api.php
 *
 * with the same DB_* variables as the server. It WRITES to the database (and
 * the uploads folder), so it only runs when DB_NAME contains "test".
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

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$db->set_charset('utf8mb4');

function call(string $url, string $action, array $body = []): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'timeout' => 60,
        'content' => json_encode(['action' => $action] + $body),
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int)$m[1];
        }
    }
    $json = json_decode((string)$raw, true);
    return ['code' => $code, 'body' => is_array($json) ? $json : ['raw' => $raw]];
}

$failures = 0;
$checks = 0;
function check(string $name, bool $ok, $res = []): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok    {$name}\n";
        return;
    }
    $failures++;
    echo "  FAIL  {$name}\n        " . substr(json_encode($res), 0, 400) . "\n";
}

// A real 1x1 PNG, so getimagesizefromstring accepts it.
$png = base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
$uploads = dirname(__DIR__) . '/uploads';
$countUploads = fn() => is_dir($uploads) ? count(glob($uploads . '/*')) : 0;

function cleanup(mysqli $db): void
{
    $db->query("DELETE c FROM customers c JOIN user u ON u.id = c.user_id WHERE u.username LIKE 'reg\\_test\\_%'");
    $db->query("DELETE FROM customers WHERE nin IN ('CM12345678ABCD', 'CM99999999ZZZZ')");
    $db->query("DELETE FROM user WHERE username LIKE 'reg\\_test\\_%'");
}
// The test database is built by the test scripts with only the columns they
// use; registration also writes these, which the live tables have.
$db->query('ALTER TABLE customers ADD COLUMN IF NOT EXISTS password VARCHAR(255) NULL');
$db->query('ALTER TABLE user ADD COLUMN IF NOT EXISTS image_url VARCHAR(255) NULL');
$db->query('ALTER TABLE user ADD COLUMN IF NOT EXISTS datetime DATETIME NULL');

cleanup($db);

$adultDob = (new DateTimeImmutable('today'))->modify('-30 years')->format('d-m-Y');
$good = [
    'fname' => 'Reg', 'lname' => 'Tester', 'username' => 'reg_test_amina', 'gender' => 'Female', 'dob' => $adultDob,
    'phone' => '0772' . random_int(100000, 999999), 'email' => '', 'business_name' => 'Reg Shop', 'business_type' => 'Retail Shop',
    'business_period' => '1 - 2 years', 'amount_last' => '50,000 - 100,000', 'amount_this' => '50,000 - 100,000',
    'district' => 'Wakiso', 'location' => 'Nansana', 'nok_name' => 'Sara', 'nok_tel' => '0701000000', 'nok_rel' => 'Sister',
    'nin' => 'cm 1234 5678 abcd', 'password' => ' Secret-pass1 ',
    'image_url' => $png, 'id_front' => $png, 'id_back' => $png, 'license' => '', 'business_front' => $png, 'business_inside' => $png,
    'business_photos' => '1',
];

echo "Options\n";
$opt = call($apiUrl, 'register_options');
$o = $opt['body']['data'] ?? [];
check('register_options is public and lists the choices', $opt['code'] === 200 && count($o['districts'] ?? []) > 100 && in_array('Retail Shop', $o['business_types'] ?? [], true), $opt);
check('it gives the password minimum', ($o['password_min_length'] ?? 0) === 8, $o);
$good['amount_last'] = $o['revenue_ranges'][1] ?? '';
$good['amount_this'] = $o['revenue_ranges'][2] ?? '';
$good['business_period'] = $o['business_periods'][2] ?? '';
$good['district'] = $o['districts'][0] ?? '';

echo "Validation\n";
$r = call($apiUrl, 'add_client', ['fname' => ''] + $good);
check('missing first name is 422 with a field error', $r['code'] === 422 && isset($r['body']['errors']['fname']), $r);

$r = call($apiUrl, 'add_client', ['password' => 'short12'] + $good);
check('7-character password is refused', $r['code'] === 422 && isset($r['body']['errors']['password']), $r);
check('the message says 8 characters', str_contains((string)($r['body']['message'] ?? ''), '8 characters'), $r);

$r = call($apiUrl, 'add_client', ['password' => str_repeat('a', 73)] + $good);
check('73-byte password is refused', $r['code'] === 422 && isset($r['body']['errors']['password']), $r);

$r = call($apiUrl, 'add_client', ['nin' => 'CM1234'] + $good);
check('short NIN is refused', $r['code'] === 422 && isset($r['body']['errors']['nin']), $r);

$r = call($apiUrl, 'add_client', ['nin' => 'CM12345678AB-D'] + $good);
check('NIN with a symbol is refused', $r['code'] === 422 && isset($r['body']['errors']['nin']), $r);

$minor = (new DateTimeImmutable('today'))->modify('-17 years')->format('d-m-Y');
$r = call($apiUrl, 'add_client', ['dob' => $minor] + $good);
check('a 17-year-old is refused', $r['code'] === 422 && isset($r['body']['errors']['dob']), $r);

$r = call($apiUrl, 'add_client', ['dob' => '31-02-1990'] + $good);
check('an impossible date is refused', $r['code'] === 422 && isset($r['body']['errors']['dob']), $r);

$r = call($apiUrl, 'add_client', ['email' => 'nope'] + $good);
check('bad email has a field error', $r['code'] === 422 && isset($r['body']['errors']['email']), $r);

$before = $countUploads();
$r = call($apiUrl, 'add_client', ['id_back' => base64_encode('not an image')] + $good);
check('a photo that is not an image is refused', $r['code'] === 422 && isset($r['body']['errors']['id_back']), $r);
check('and no photos were left behind', $countUploads() === $before, ['before' => $before, 'after' => $countUploads()]);

$r = call($apiUrl, 'add_client', ['business_inside' => ''] + $good);
check('the inside-business photo is required', $r['code'] === 422 && isset($r['body']['errors']['business_inside']), $r);
check('and no photos were left behind (missing photo)', $countUploads() === $before);

$users = (int)$db->query("SELECT COUNT(*) FROM user WHERE username LIKE 'reg\\_test\\_%'")->fetch_row()[0];
check('nothing was created by the refused attempts', $users === 0, ['users' => $users]);

echo "Registration\n";
$r = call($apiUrl, 'add_client', $good);
check('a complete registration succeeds', $r['code'] === 200 && ($r['body']['status'] ?? '') === 'success', $r);
$userId = (int)($r['body']['data']['user_id'] ?? 0);
$row = $db->query("SELECT c.nin, c.dob, u.role, u.status FROM customers c JOIN user u ON u.id = c.user_id WHERE u.id = {$userId}")->fetch_assoc();
check('NIN stored upper case without spaces', ($row['nin'] ?? '') === 'CM12345678ABCD', $row);
check('date of birth stored as a date', ($row['dob'] ?? '') === (new DateTimeImmutable('today'))->modify('-30 years')->format('Y-m-d'), $row);
check('account is a client', (int)($row['role'] ?? 0) === 3, $row);
$amounts = $db->query("SELECT amount_last, amount_this, loan_limit FROM customers WHERE user_id = {$userId}")->fetch_assoc();
check('the revenue ranges from register_options are understood', (float)($amounts['amount_last'] ?? 0) === 75000.0 && (float)($amounts['amount_this'] ?? 0) === 300000.0, $amounts);

$login = call($apiUrl, 'login', ['username' => 'reg_test_amina', 'password' => ' Secret-pass1 ']);
check('signs in with the password exactly as typed, spaces included', $login['code'] === 200 && !empty($login['body']['token']), $login);
$trimmed = call($apiUrl, 'login', ['username' => 'reg_test_amina', 'password' => 'Secret-pass1']);
check('the password is not trimmed', $trimmed['code'] === 401, $trimmed);

$again = call($apiUrl, 'add_client', ['username' => 'reg_test_other', 'phone' => '0772' . random_int(100000, 999999)] + $good);
check('the same NIN cannot register twice', $again['code'] === 409, $again);

$dup = call($apiUrl, 'add_client', ['nin' => 'CM99999999ZZZZ'] + $good);
check('the same username cannot register twice', $dup['code'] === 409, $dup);

// Remove the photos this test saved.
$paths = $db->query("SELECT c.id_front, c.id_back, c.stock, c.stock_inside, u.image_url FROM customers c JOIN user u ON u.id = c.user_id WHERE u.id = {$userId}")->fetch_assoc() ?: [];
foreach ($paths as $p) {
    if ($p && is_file(dirname(__DIR__) . '/' . $p)) {
        @unlink(dirname(__DIR__) . '/' . $p);
    }
}
cleanup($db);

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

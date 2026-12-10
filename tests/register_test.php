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
    // Sign-up attempts counted by the limit (this test signs up from one address).
    $db->query("DELETE FROM signup_attempts WHERE ip IN ('127.0.0.1', '::1', '') OR phone_key LIKE '25677%'");
}
// The test database is built by the test scripts with only the columns they
// use; registration also writes these, which the live tables have.
$db->query('ALTER TABLE customers ADD COLUMN IF NOT EXISTS password VARCHAR(255) NULL');
$db->query('ALTER TABLE user ADD COLUMN IF NOT EXISTS image_url VARCHAR(255) NULL');
$db->query('ALTER TABLE user ADD COLUMN IF NOT EXISTS datetime DATETIME NULL');

$db->query("CREATE TABLE IF NOT EXISTS signup_attempts (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, phone_key VARCHAR(20) NOT NULL, ip VARCHAR(45) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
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

$dup = call($apiUrl, 'add_client', ['nin' => 'CM99999999ZZZZ', 'phone' => '0772' . random_int(100000, 999999)] + $good);
check('the same username cannot register twice', $dup['code'] === 409, $dup);

echo "Protected photos\n";
require_once dirname(__DIR__) . '/includes/file_links.php';
$paths = $db->query("SELECT c.id_front, c.id_back, c.stock, c.stock_inside, u.image_url FROM customers c JOIN user u ON u.id = c.user_id WHERE u.id = {$userId}")->fetch_assoc() ?: [];
$private = [$paths['id_front'] ?? '', $paths['id_back'] ?? '', $paths['image_url'] ?? ''];
check('ID photos and selfie are saved in protected storage', count(array_filter($private, fn($p) => private_upload_is_path($p) && private_upload_abs($p) !== null)) === 3, $paths);
check('business photos stay in uploads/', str_starts_with((string)($paths['stock'] ?? ''), 'uploads/') && is_file(dirname(__DIR__) . '/' . $paths['stock']), $paths);
check('pages link to them through the signed-in viewer', stored_file_url($paths['id_front']) === '../file.php?p=' . rawurlencode($paths['id_front']), stored_file_url($paths['id_front']));
check('the selfie avatar uses the viewer too', profile_photo_url_for_test($paths['image_url']) === '../file.php?p=' . rawurlencode($paths['image_url']));
check('the server can still read the file (staff PDF)', stored_file_path($paths['id_back']) !== null);
$base = preg_replace('#/api\.php$#', '', $apiUrl);
$anon = @file_get_contents($base . '/file.php?p=' . rawurlencode($paths['id_front']), false, stream_context_create(['http' => ['ignore_errors' => true]]));
$status = (int)preg_replace('#^HTTP/\S+ (\d+).*#', '$1', $http_response_header[0] ?? '');
check('the viewer refuses someone not signed in', $status === 403 && !str_contains((string)$anon, "\x89PNG"), ['status' => $status]);
$other = (int)$db->query("SELECT u.id FROM user u WHERE u.id <> {$userId} AND u.role = 3 LIMIT 1")->fetch_row()[0];
check('the member may see their own ID photo', private_upload_may_view($db, $paths['id_front'], 3, $userId));
check('another member may not', $other > 0 && !private_upload_may_view($db, $paths['id_front'], 3, $other), ['other' => $other]);
check('an administrator may', private_upload_may_view($db, $paths['id_back'], 1, 1));
check('an accountant or ESO may not', !private_upload_may_view($db, $paths['id_back'], 6, 99) && !private_upload_may_view($db, $paths['id_back'], 7, 99));
check('paths outside storage/signup are refused', !private_upload_may_view($db, 'storage/client_documents/1/x.jpg', 1, 1) && !private_upload_may_view($db, 'storage/signup/../../.env', 1, 1));

echo "Sign-up limit\n";
$limitPhone = '0772' . random_int(100000, 999999);
$bad = ['phone' => $limitPhone, 'id_back' => base64_encode('not an image'), 'username' => 'reg_test_limit', 'nin' => 'CM99999999ZZZZ'] + $good;
for ($i = 0; $i < 3; $i++) {
    $r = call($apiUrl, 'add_client', $bad);
}
check('three attempts with one phone are allowed', $r['code'] === 422, $r);
$r = call($apiUrl, 'add_client', ['id_back' => $png] + $bad);
check('the fourth in a day is refused on the phone field', $r['code'] === 429 && isset($r['body']['errors']['phone']), $r);
$made = (int)$db->query("SELECT COUNT(*) FROM user WHERE username = 'reg_test_limit'")->fetch_row()[0];
check('and nothing was created', $made === 0);
$db->query("DELETE FROM signup_attempts");
$db->query("INSERT INTO signup_attempts (phone_key, ip) SELECT '256700000000', '127.0.0.1' FROM (SELECT 1 FROM user LIMIT 1) x CROSS JOIN (SELECT 1 a UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) b CROSS JOIN (SELECT 1 a UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) c");
$r = call($apiUrl, 'add_client', ['phone' => '0772' . random_int(100000, 999999)] + $bad);
check('30 attempts an hour from one address are the most', $r['code'] === 429 && !isset($r['body']['errors']['phone']), $r);
$db->query("UPDATE signup_attempts SET created_at = NOW() - INTERVAL 2 HOUR");
$r = call($apiUrl, 'add_client', ['phone' => '0772' . random_int(100000, 999999)] + $bad);
check('an hour later that address may try again', $r['code'] === 422, $r);

// Remove the photos this test saved.
$paths = $db->query("SELECT c.id_front, c.id_back, c.stock, c.stock_inside, u.image_url FROM customers c JOIN user u ON u.id = c.user_id WHERE u.id = {$userId}")->fetch_assoc() ?: [];
foreach ($paths as $p) {
    $p = (string)$p;
    if ($p && is_file(dirname(__DIR__) . '/' . $p)) {
        @unlink(dirname(__DIR__) . '/' . $p);
    }
}
cleanup($db);

function profile_photo_url_for_test(string $p): string
{
    require_once dirname(__DIR__) . '/includes/profile_photo.php';
    return profile_photo_url($p);
}

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

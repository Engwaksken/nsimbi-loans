<?php
declare(strict_types=1);

/**
 * Repeatable check of update_client_contact (the app's "My details" screen).
 *
 * WRITES to the database, so it only runs against a database whose name
 * contains "test". Run it the same way as tests/outreach_api_test.php, after
 * that test has created its fixtures (clientc_test, clientd_test, ...):
 *
 *   php tests/client_contact_test.php http://127.0.0.1:8099/api.php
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

function user_id(mysqli $db, string $username): int
{
    $s = $db->prepare('SELECT id FROM user WHERE username = ?');
    $s->bind_param('s', $username);
    $s->execute();
    $id = (int)($s->get_result()->fetch_assoc()['id'] ?? 0);
    $s->close();
    if ($id === 0) {
        fwrite(STDERR, "Fixture {$username} missing: run tests/outreach_api_test.php first.\n");
        exit(2);
    }
    return $id;
}

$me = user_id($db, 'clientd_test');
$other = user_id($db, 'clientc_test');
$officer = user_id($db, 'officera_test');

// Known starting state. The columns are created if this test DB lacks them.
foreach (['nin' => 'VARCHAR(40) NULL', 'nok_name' => 'VARCHAR(120) NULL', 'nok_tel' => 'VARCHAR(30) NULL', 'nok_rel' => 'VARCHAR(60) NULL',
          'district' => 'VARCHAR(80) NULL', 'location' => 'VARCHAR(120) NULL', 'business_type' => 'VARCHAR(80) NULL'] as $col => $ddl) {
    $has = $db->query("SHOW COLUMNS FROM customers LIKE '{$col}'")->num_rows > 0;
    if (!$has) {
        $db->query("ALTER TABLE customers ADD COLUMN {$col} {$ddl}");
    }
}
$db->query("UPDATE customers SET phone = '0772000111', email = 'other@example.test' WHERE user_id = {$other}");
$db->query("UPDATE customers SET phone = '0772000222', email = 'me@example.test', nin = 'CM-ORIGINAL', business_type = 'retail',
            loan_limit = 432100, credit_score = 6 WHERE user_id = {$me}");
$db->query("UPDATE user SET fname = 'ClientD', email = 'me@example.test' WHERE id = {$me}");
$db->query("UPDATE user SET email = 'other@example.test' WHERE id = {$other}");

function call(string $url, string $action, array $body = [], ?string $token = null): array
{
    $headers = "Content-Type: application/json\r\n" . ($token !== null ? "Authorization: Bearer {$token}\r\n" : '');
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'ignore_errors' => true, 'timeout' => 20,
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
function check(string $name, bool $ok, array $res = []): void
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

function token(int $id, int $role): string
{
    return createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
}

function row(mysqli $db, int $id): array
{
    return $db->query("SELECT c.phone, c.email, c.district, c.location, c.nok_name, c.nok_tel, c.nok_rel, c.nin, c.business_type,
                              c.loan_limit, c.credit_score, u.fname, u.email AS user_email
                       FROM customers c JOIN user u ON u.id = c.user_id WHERE c.user_id = {$id}")->fetch_assoc();
}

$tok = token($me, 3);
$valid = ['phone' => '0772 000 333', 'email' => 'new@example.test', 'district' => 'Wakiso', 'location' => 'Kireka',
          'nok_name' => 'Sara', 'nok_tel' => '0701000000', 'nok_rel' => 'Sister'];

echo "update_client_contact\n";

$r = call($apiUrl, 'update_client_contact', $valid);
check('no token: 401', $r['code'] === 401, $r);

$r = call($apiUrl, 'update_client_contact', $valid, token($officer, 2));
check('officer token: 403', $r['code'] === 403, $r);

$r = call($apiUrl, 'update_client_contact', ['phone' => ''] + $valid, $tok);
check('missing phone: 422 with field error', $r['code'] === 422 && isset($r['body']['errors']['phone']), $r);

$r = call($apiUrl, 'update_client_contact', ['phone' => 'call me'] + $valid, $tok);
check('bad phone: 422', $r['code'] === 422 && isset($r['body']['errors']['phone']), $r);

$r = call($apiUrl, 'update_client_contact', ['email' => 'not-an-email'] + $valid, $tok);
check('bad email: 422', $r['code'] === 422 && isset($r['body']['errors']['email']), $r);

$r = call($apiUrl, 'update_client_contact', ['phone' => '+256 772 000111'] + $valid, $tok);
check("another client's phone (other format): refused", $r['code'] === 422 && ($r['body']['errors']['phone'] ?? '') !== '', $r);

$r = call($apiUrl, 'update_client_contact', ['email' => 'other@example.test'] + $valid, $tok);
check("another account's email: refused", $r['code'] === 422 && ($r['body']['errors']['email'] ?? '') !== '', $r);

$r = call($apiUrl, 'update_client_contact', ['email' => 'officera_test'] + $valid, $tok);
check("another account's username as email: refused", $r['code'] === 422, $r);

$before = row($db, $me);
check('nothing saved by the refused attempts', $before['phone'] === '0772000222' && $before['email'] === 'me@example.test', $before);

// Fields the client may not change are ignored even when sent.
$r = call($apiUrl, 'update_client_contact', $valid + ['nin' => 'CM-HACKED', 'fname' => 'Mallory', 'business_type' => 'manufacturing',
    'amount_last' => '90000000', 'amount_this' => '90000000', 'loan_limit' => 99999999, 'credit_score' => 10, 'user_id' => $other], $tok);
check('valid update: 200', $r['code'] === 200 && ($r['body']['status'] ?? '') === 'success', $r);
$after = row($db, $me);
check('contact fields saved', $after['phone'] === '0772 000 333' && $after['email'] === 'new@example.test' && $after['location'] === 'Kireka'
    && $after['nok_rel'] === 'Sister' && $after['user_email'] === 'new@example.test', $after);
check('NIN, name and business type unchanged', $after['nin'] === 'CM-ORIGINAL' && $after['fname'] === 'ClientD' && $after['business_type'] === 'retail', $after);
check('loan limit and credit score unchanged', (float)$after['loan_limit'] === 432100.0 && (float)$after['credit_score'] === 6.0, $after);
$otherRow = row($db, $other);
check("the other client's record untouched", $otherRow['phone'] === '0772000111' && $otherRow['email'] === 'other@example.test', $otherRow);

$r = call($apiUrl, 'update_client_contact', $valid, $tok);
check('saving the same values again (own phone/email) is fine', $r['code'] === 200, $r);

$r = call($apiUrl, 'update_client_contact', ['email' => ''] + $valid, $tok);
check('email may be cleared', $r['code'] === 200 && row($db, $me)['email'] === '', $r);

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

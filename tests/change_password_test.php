<?php
declare(strict_types=1);

/**
 * Checks the mobile API's change_password action.
 *
 *   php tests/change_password_test.php http://127.0.0.1:8099/api.php
 *
 * with the same DB_* variables as the server. It WRITES to the database, so it
 * only runs when DB_NAME contains "test". Exit code 0 means every check passed.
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

function add_user(mysqli $db, string $name, int $role, int $status = 1): int
{
    $hash = password_hash('Test-pass-1', PASSWORD_DEFAULT);
    $username = strtolower($name) . '_pw_test';
    $email = $username . '@example.test';
    $db->query("DELETE FROM user WHERE username = '{$username}' OR email = '{$email}'");
    $s = $db->prepare('INSERT INTO user (fname, lname, username, role, password, email, status) VALUES (?, "Test", ?, ?, ?, ?, ?)');
    $s->bind_param('ssissi', $name, $username, $role, $hash, $email, $status);
    $s->execute();
    return (int)$s->insert_id;
}

function call(string $url, string $action, array $body = [], ?string $token = null): array
{
    $headers = "Content-Type: application/json\r\n" . ($token !== null ? "Authorization: Bearer {$token}\r\n" : '');
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'ignore_errors' => true, 'timeout' => 60,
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

function login(string $url, string $username, string $password): bool
{
    $r = call($url, 'login', ['username' => $username, 'password' => $password]);
    return $r['code'] === 200 && !empty($r['body']['token']);
}

call($apiUrl, 'whoami');
$tok = fn(int $id, int $role) => createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);

echo "Who may change a password\n";
$r = call($apiUrl, 'change_password', ['current_password' => 'x']);
check('without a token is 401', $r['code'] === 401, $r);
$off = add_user($db, 'Inactive', 3, 0);
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Brand-new-2', 'confirm_password' => 'Brand-new-2'], $tok($off, 3));
check('an inactive account is refused (403)', $r['code'] === 403, $r);
foreach ([2 => 'officer', 3 => 'client', 4 => 'staffborrower', 5 => 'startup', 7 => 'eso', 1 => 'admin'] as $role => $name) {
    $id = add_user($db, $name, $role);
    $r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => "New-{$name}-pass", 'confirm_password' => "New-{$name}-pass"], $tok($id, $role));
    check("role {$role} ({$name}) can change its own password", $r['code'] === 200 && login($apiUrl, "{$name}_pw_test", "New-{$name}-pass"), $r);
}

echo "Rules\n";
$id = add_user($db, 'Rules', 3);
$t = $tok($id, 3);
$r = call($apiUrl, 'change_password', ['current_password' => '', 'new_password' => 'short', 'confirm_password' => 'short'], $t);
check('empty current and short new are named (422)', $r['code'] === 422 && isset($r['body']['errors']['current_password'], $r['body']['errors']['new_password']), $r);
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-2'], $t);
check('a mismatched confirmation is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['confirm_password']), $r);
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => str_repeat('a', 73), 'confirm_password' => str_repeat('a', 73)], $t);
check('more than 72 characters is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['new_password']), $r);
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Test-pass-1', 'confirm_password' => 'Test-pass-1'], $t);
check('the same password is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['new_password']), $r);
$r = call($apiUrl, 'change_password', ['current_password' => 'Wrong-pass-1', 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-1'], $t);
check('a wrong current password is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['current_password']), $r);
check('and the password is unchanged', login($apiUrl, 'rules_pw_test', 'Test-pass-1'));
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-1', 'user_id' => $off], $t);
check('changed (a user_id in the body is ignored)', $r['code'] === 200, $r);
check('the new password signs in, the old one does not', login($apiUrl, 'rules_pw_test', 'Long-enough-1') && !login($apiUrl, 'rules_pw_test', 'Test-pass-1'));
check('the other account is untouched', password_verify('Test-pass-1', (string)$db->query("SELECT password FROM user WHERE id = {$off}")->fetch_row()[0]));

echo "Guessing is limited\n";
$id = add_user($db, 'Guess', 3);
$t = $tok($id, 3);
for ($i = 1; $i <= 5; $i++) {
    call($apiUrl, 'change_password', ['current_password' => "Guess-{$i}-xx", 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-1'], $t);
}
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-1'], $t);
check('after 5 wrong tries even the right one is refused (429)', $r['code'] === 429, $r);
check('and the password is unchanged', login($apiUrl, 'guess_pw_test', 'Test-pass-1'));
$db->query("UPDATE password_change_fails SET failed_at = '" . date('Y-m-d H:i:s', time() - 16 * 60) . "' WHERE user_id = {$id}");
$r = call($apiUrl, 'change_password', ['current_password' => 'Test-pass-1', 'new_password' => 'Long-enough-1', 'confirm_password' => 'Long-enough-1'], $t);
check('15 minutes later it works again', $r['code'] === 200, $r);
check('and the count is cleared', (int)$db->query("SELECT COUNT(*) FROM password_change_fails WHERE user_id = {$id}")->fetch_row()[0] === 0);

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

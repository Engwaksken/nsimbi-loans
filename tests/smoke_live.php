<?php
declare(strict_types=1);

/**
 * After-deploy check of the live site. Read-only: it never creates, changes or
 * deletes anything. Run it from your own computer:
 *
 *   php tests/smoke_live.php https://www.nsimbiimpact.com
 *
 * Optional, to also check what a signed-in officer and client get. Use test
 * accounts, not real people's (these only sign in and read):
 *
 *   SMOKE_OFFICER_LOGIN=... SMOKE_OFFICER_PASSWORD=...
 *   SMOKE_CLIENT_LOGIN=...  SMOKE_CLIENT_PASSWORD=...
 *
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$base = rtrim($argv[1] ?? '', '/');
if (!preg_match('#^https?://#', $base)) {
    fwrite(STDERR, "Usage: php tests/smoke_live.php https://www.nsimbiimpact.com\n");
    exit(2);
}

$failed = 0;
$passed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    }
}

/** @return array{0:int,1:string} status code and body; redirects are not followed. */
function http(string $method, string $url, ?array $json = null, ?string $token = null): array
{
    $headers = ['User-Agent: nsimbi-smoke-test'];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $json !== null ? json_encode($json) : '',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 30,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int)$m[1];
        }
    }
    return [$status, (string)$body];
}

function api(string $action, array $body = [], ?string $token = null): array
{
    global $base;
    [$status, $raw] = http('POST', $base . '/api.php?action=' . urlencode($action), ['action' => $action] + $body, $token);
    $data = json_decode($raw, true);
    return [$status, is_array($data) ? $data : null, $raw];
}

function short(string $s): string
{
    $s = trim(preg_replace('/\s+/', ' ', strip_tags($s)) ?? '');
    return strlen($s) > 120 ? substr($s, 0, 120) . '...' : $s;
}

echo "Mobile API\n";
[$s, $d, $raw] = api('no_such_action');
check('api.php answers in JSON (JWT_SECRET is set)', $d !== null && $s !== 500, "HTTP $s: " . short($raw));
check('an unknown action is refused', $s === 400, "HTTP $s");

foreach (['whoami', 'officer_outreach_options', 'officer_get_plan', 'officer_my_clients', 'update_client_contact', 'get_client', 'startup_get', 'eso_get', 'change_password'] as $action) {
    [$s, $d] = api($action);
    check("$action needs a sign-in (new code is live)", $s === 401, "HTTP $s" . ($s === 400 ? ': action unknown, old api.php still live?' : ''));
}
[$s, $d] = api('register_options');
check('register_options is live and asks for 8-character passwords', $s === 200 && (int)($d['data']['password_min_length'] ?? 0) === 8, "HTTP $s");
// Refused before anything is checked against or written to the database.
[$s, $d] = api('add_client', ['fname' => 'Smoke', 'lname' => 'Test', 'username' => 'smoke', 'phone' => '0772000000', 'nin' => 'CM00000000TEST', 'password' => 'short12']);
check('sign-up refuses a 7-character password (new add_client is live)', $s === 422 && isset($d['errors']['password']), "HTTP $s");
[$s] = api('whoami', [], 'not-a-real-token');
check('a forged token is refused', $s === 401, "HTTP $s");

[$s, $d] = api('login', ['username' => 'smoke-test-no-such-user-' . bin2hex(random_bytes(4)), 'password' => 'x']);
check('sign-in with an unknown account fails', $s >= 400 && is_array($d) && empty($d['token']), "HTTP $s");
check('the failure gives no internal error text', !preg_match('/mysqli|SQLSTATE|Stack trace|\.php on line/i', json_encode($d)), short(json_encode($d)));

echo "Removed and protected files\n";
foreach ([
    'admin/edited_profile.php', 'admin/ajax/fetch_notifications.php', 'ajax/loans/save.php', 'ajax/loans/approve.php',
    'ajax/loans/history.php', 'ajax/loans/topup.php', 'ajax/repayments/save.php', 'includes/auth.php', 'includes/helpers.php',
] as $path) {
    [$s] = http('GET', "$base/$path");
    check("$path is gone", $s === 404 || $s === 403, "HTTP $s: delete it from the server");
}
[$s] = http('GET', "$base/storage/index.html");
check('storage/ (sign-up ID photos and selfies) cannot be opened from the web', $s === 403, "HTTP $s: storage/.htaccess missing?");
[$s] = http('GET', "$base/file.php?p=" . rawurlencode('storage/signup/x_id_front.jpg'));
check('the sign-up photo viewer refuses someone not signed in', $s === 403, "HTTP $s");
foreach (['tests/outreach_api_test.php', 'tests/startup_eso_api_test.php', 'tests/change_password_test.php', 'tests/smoke_live.php', '.env', 'error_log', 'startups/error_log', 'admin/error_log', 'includes/error_log'] as $path) {
    [$s] = http('GET', "$base/$path");
    check("$path cannot be opened from the web", $s === 403 || $s === 404, "HTTP $s");
}
foreach (['admin/added_user.php', 'admin/delete_staff.php', 'admin/ajax/view_client.php', 'admin/ajax/search_clients.php', 'admin/travel_logs.php'] as $path) {
    [$s, $body] = http('GET', "$base/$path");
    $refused = $s !== 200 || stripos($body, 'name="password"') !== false && stripos($body, 'login') !== false;
    check("$path refuses visitors who are not signed in", $refused, "HTTP $s");
}
[$s, $body] = http('GET', "$base/assets/js/auto-filter.js");
check('assets/js/auto-filter.js is uploaded', $s === 200 && str_contains($body, 'data-auto-filter'), "HTTP $s");

function signIn(string $who): ?string
{
    $login = getenv("SMOKE_{$who}_LOGIN");
    $password = getenv("SMOKE_{$who}_PASSWORD");
    if (!$login || $password === false) {
        echo "  skip  (set SMOKE_{$who}_LOGIN and SMOKE_{$who}_PASSWORD to check)\n";
        return null;
    }
    [$s, $d] = api('login', ['username' => $login, 'password' => $password]);
    $token = is_array($d) ? ($d['token'] ?? $d['data']['token'] ?? null) : null;
    check('signs in', is_string($token) && $token !== '', "HTTP $s");
    return is_string($token) ? $token : null;
}

echo "Signed in as an officer (role 2)\n";
if ($t = signIn('OFFICER')) {
    [$s, $d] = api('whoami', [], $t);
    $role = (int)($d['data']['role'] ?? 0);
    check('whoami says loan officer', $s === 200 && $role === 2, "HTTP $s, role $role");
    [$s] = api('officer_outreach_options', [], $t);
    check('can read the outreach pick lists', $s === 200, "HTTP $s");
    [$s] = api('officer_get_plan', [], $t);
    check("can read this week's plan", $s === 200, "HTTP $s");
    [$s] = api('officer_get_travel_logs', [], $t);
    check('can read own trips', $s === 200, "HTTP $s");
    [$s, $d] = api('officer_my_clients', [], $t);
    check('can list own clients', $s === 200 && isset($d['data']['counts']['all']), "HTTP $s");
    [$s] = api('get_client', [], $t);
    check('cannot use client actions', $s === 403, "HTTP $s");
}

echo "Signed in as a client (role 3 or 4)\n";
if ($t = signIn('CLIENT')) {
    [$s] = api('get_client', [], $t);
    check('can read own details', $s === 200, "HTTP $s");
    [$s] = api('get_loans', [], $t);
    check('can read own loans', $s === 200, "HTTP $s");
    [$s] = api('officer_get_plan', [], $t);
    check('cannot use officer actions', $s === 403, "HTTP $s");
    [$s] = api('update_client_contact', [], $t);
    check('contact editing is live (empty form is rejected, not unknown)', $s === 422, "HTTP $s");
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

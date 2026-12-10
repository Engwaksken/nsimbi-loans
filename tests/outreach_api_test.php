<?php
declare(strict_types=1);

/**
 * Repeatable check of the outreach/travel-log API and the role guard.
 *
 * It WRITES to the database, so it only runs against a database whose name
 * contains "test". It talks to a running copy of api.php over HTTP.
 *
 *   1. Start a disposable MySQL/MariaDB and create e.g. nsimbi_test.
 *   2. Serve the app with the same DB settings (PowerShell example):
 *        $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3399'; $env:DB_USER='root'
 *        $env:DB_NAME='nsimbi_test'; php -S 127.0.0.1:8099 -t .
 *   3. In another shell with the same DB_* variables:
 *        php tests/outreach_api_test.php http://127.0.0.1:8099/api.php
 *
 * The server must run on localhost without JWT_SECRET (or with the same
 * JWT_SECRET exported here), because this script signs its own test tokens.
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

// Minimal versions of the core tables (their real DDL is not in the repo).
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach (['travel_logs', 'outreach_plan_items', 'outreach_plans'] as $t) {
    $db->query("DROP TABLE IF EXISTS {$t}");
}
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$db->query("CREATE TABLE IF NOT EXISTS user (id INT AUTO_INCREMENT PRIMARY KEY, fname VARCHAR(60), lname VARCHAR(60), username VARCHAR(60), role INT NOT NULL, password VARCHAR(255), email VARCHAR(120), image_url VARCHAR(255), datetime DATETIME NULL, status INT NOT NULL DEFAULT 1) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), email VARCHAR(120), nin VARCHAR(30), district VARCHAR(80), location VARCHAR(120), business_name VARCHAR(120), business_type VARCHAR(80), assigned_officer_id INT NULL, referred_by INT NULL, client_category VARCHAR(30) NULL, credit_score INT NULL, loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, home_address VARCHAR(120), assigned_officer_id INT NULL) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS startups (id INT AUTO_INCREMENT PRIMARY KEY, startup_id INT, company_name VARCHAR(120), company_location VARCHAR(120), district VARCHAR(80), status VARCHAR(20), eso_id INT NULL, assigned_officer_id INT NULL) ENGINE=InnoDB");
foreach (['customers', 'members', 'startups', 'user'] as $t) {
    $db->query("DELETE FROM {$t}");
}

function add_user(mysqli $db, string $fname, int $role, int $status = 1): int
{
    $hash = password_hash('Test-pass-1', PASSWORD_DEFAULT);
    $username = strtolower($fname) . '_test';
    $email = $username . '@example.test';
    $s = $db->prepare('INSERT INTO user (fname, lname, username, role, password, email, status) VALUES (?, "Test", ?, ?, ?, ?, ?)');
    $s->bind_param('ssissi', $fname, $username, $role, $hash, $email, $status);
    $s->execute();
    return (int)$s->insert_id;
}

$officerA = add_user($db, 'OfficerA', 2);
$officerB = add_user($db, 'OfficerB', 2);
$officerOff = add_user($db, 'OfficerOff', 2, 0);
$clientC = add_user($db, 'ClientC', 3);
$clientD = add_user($db, 'ClientD', 3);
$startupUser = add_user($db, 'StartupU', 5);
$esoUser = add_user($db, 'EsoU', 7);
$admin = add_user($db, 'Admin', 1);

$db->query("INSERT INTO customers (user_id, district, location, business_name, assigned_officer_id) VALUES ({$clientC}, 'Kampala', 'Nakawa', 'C Shop', {$officerA}), ({$clientD}, 'Mbarara', 'Town', 'D Shop', {$officerB})");
$db->query("INSERT INTO startups (startup_id, company_name, company_location, district, status, assigned_officer_id) VALUES ({$startupUser}, 'S Startup', 'Ntinda', 'Kampala', 'approved', {$officerA})");
$startupS = (int)$db->insert_id;
// No extra officer grants, so officers see only their assigned clients.
try {
    $db->query("DELETE FROM app_settings WHERE setting_key IN ('officer_client_permissions')");
} catch (mysqli_sql_exception) {
    // app_settings does not exist yet; the app creates it.
}

function token(int $id, int $role): string
{
    return createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
}

$tok = [
    'A' => token($officerA, 2), 'B' => token($officerB, 2), 'off' => token($officerOff, 2),
    'client' => token($clientC, 3), 'eso' => token($esoUser, 7), 'startup' => token($startupUser, 5),
    'admin' => token($admin, 1),
    // A token that claims officer but belongs to a client: the DB role must win.
    'forged_role' => token($clientC, 2),
];

/* ---------------------------------------------------------------- client -- */

function call(string $url, string $action, array $body = [], ?string $token = null): array
{
    $headers = "Content-Type: application/json\r\n";
    if ($token !== null) {
        $headers .= "Authorization: Bearer {$token}\r\n";
    }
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

$tz = new DateTimeZone('Africa/Kampala');
$now = new DateTimeImmutable('now', $tz);
$week = $now->modify('monday this week')->format('Y-m-d');
$day = fn(int $n) => (new DateTimeImmutable($week, $tz))->modify("+{$n} days")->format('Y-m-d');
$uuid = function (): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
};

/* ---------------------------------------------------------------- checks -- */

echo "Authentication and audiences\n";
$r = call($apiUrl, 'officer_get_plan');
check('no token is 401', $r['code'] === 401, $r);
$r = call($apiUrl, 'officer_get_plan', [], 'not.a.token');
check('bad token is 401', $r['code'] === 401, $r);
foreach (['client' => 'client', 'eso' => 'ESO', 'startup' => 'startup', 'admin' => 'admin', 'forged_role' => 'client token claiming officer role'] as $k => $label) {
    $r = call($apiUrl, 'officer_get_plan', [], $tok[$k]);
    check("{$label} cannot use officer actions (403)", $r['code'] === 403, $r);
}
$r = call($apiUrl, 'officer_get_plan', [], $tok['off']);
check('deactivated officer is refused (403)', $r['code'] === 403, $r);
foreach (['A' => 'officer', 'eso' => 'ESO', 'startup' => 'startup'] as $k => $label) {
    $r = call($apiUrl, 'get_client', [], $tok[$k]);
    check("{$label} cannot use client actions (403)", $r['code'] === 403, $r);
}
$expect = ['A' => 'staff', 'client' => 'client', 'startup' => 'startup', 'eso' => 'eso', 'admin' => 'back_office'];
foreach ($expect as $k => $aud) {
    $r = call($apiUrl, 'whoami', [], $tok[$k]);
    check("whoami gives audience {$aud}", $r['code'] === 200 && ($r['body']['data']['audience'] ?? '') === $aud, $r);
}
$r = call($apiUrl, 'login', ['username' => 'officera_test', 'password' => 'Test-pass-1']);
check('login returns token and audience staff', $r['code'] === 200 && ($r['body']['user']['audience'] ?? '') === 'staff' && !empty($r['body']['token']), $r);

echo "Options\n";
$r = call($apiUrl, 'officer_outreach_options', [], $tok['A']);
check('options list activities, transport and outcomes', $r['code'] === 200 && count($r['body']['data']['transport'] ?? []) > 0 && ($r['body']['data']['this_week_start'] ?? '') === $week, $r);

echo "Weekly plans\n";
$item = fn(array $o = []) => $o + ['planned_date' => $day(1), 'location' => 'Nakawa market', 'activity' => 'client_visit', 'subject_type' => 'client', 'subject_id' => $clientC, 'target' => 'Collect repayment'];
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $week, 'notes' => 'Focus on Nakawa', 'items' => [$item(), $item(['planned_date' => $day(2), 'activity' => 'startup_visit', 'subject_type' => 'startup', 'subject_id' => $startupS, 'location' => 'Ntinda'])]], $tok['A']);
check('officer creates a plan (201)', $r['code'] === 201 && count($r['body']['data']['plan']['items'] ?? []) === 2, $r);
$planA = (int)($r['body']['data']['plan']['id'] ?? 0);
$itemA1 = (int)($r['body']['data']['plan']['items'][0]['id'] ?? 0);
$itemA2 = (int)($r['body']['data']['plan']['items'][1]['id'] ?? 0);
check('plan item shows the client name', ($r['body']['data']['plan']['items'][0]['subject_name'] ?? '') === 'ClientC Test', $r);

$r = call($apiUrl, 'officer_save_plan', ['week_start' => $week, 'items' => [$item()]], $tok['A']);
check('second plan for the same week is refused (409) with the existing id', $r['code'] === 409 && (int)($r['body']['data']['plan_id'] ?? 0) === $planA, $r);
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $day(1), 'items' => [$item()]], $tok['A']);
check('week must start on a Monday (422)', $r['code'] === 422 && isset($r['body']['errors']['week_start']), $r);
$far = (new DateTimeImmutable($week, $tz))->modify('+20 weeks')->format('Y-m-d');
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $far, 'items' => [$item(['planned_date' => $far])]], $tok['A']);
check('weeks far ahead are refused (422)', $r['code'] === 422, $r);
$next = (new DateTimeImmutable($week, $tz))->modify('+1 week')->format('Y-m-d');
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $next, 'items' => [$item(['planned_date' => $next, 'subject_id' => $clientD])]], $tok['A']);
check("another officer's client is refused (422)", $r['code'] === 422 && isset($r['body']['errors']['items.0.subject']), $r);
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $next, 'items' => [['planned_date' => $day(1), 'location' => '', 'activity' => 'dance']]], $tok['A']);
check('item errors name each field (422)', $r['code'] === 422 && isset($r['body']['errors']['items.0.planned_date'], $r['body']['errors']['items.0.location'], $r['body']['errors']['items.0.activity']), $r);
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $next, 'items' => []], $tok['A']);
check('a plan needs at least one item (422)', $r['code'] === 422, $r);

$r = call($apiUrl, 'officer_get_plan', ['week_start' => $day(3)], $tok['A']);
check('officer reads own plan for any day of the week', $r['code'] === 200 && (int)($r['body']['data']['plan']['id'] ?? 0) === $planA, $r);
$r = call($apiUrl, 'officer_get_plan', ['week_start' => $week], $tok['B']);
check("another officer does not see it", $r['code'] === 200 && array_key_exists('plan', $r['body']['data'] ?? []) && $r['body']['data']['plan'] === null, $r);
$r = call($apiUrl, 'officer_save_plan', ['plan_id' => $planA, 'week_start' => $week, 'items' => [$item(['subject_type' => '', 'subject_id' => 0])]], $tok['B']);
check("another officer cannot change it (404)", $r['code'] === 404, $r);
$r = call($apiUrl, 'officer_save_plan', ['week_start' => $week, 'officer_id' => $officerA, 'items' => [$item(['subject_type' => '', 'subject_id' => 0])]], $tok['B']);
check('officer_id in the body is ignored (plan is created for the caller)', $r['code'] === 201, $r);
$planB = (int)($r['body']['data']['plan']['id'] ?? 0);
$itemB1 = (int)($r['body']['data']['plan']['items'][0]['id'] ?? 0);
$r = call($apiUrl, 'officer_get_plan', ['week_start' => $week], $tok['A']);
check("officer A's plan is unchanged", (int)($r['body']['data']['plan']['id'] ?? 0) === $planA && $planB !== $planA, $r);

echo "Travel logs\n";
$trip = fn(array $o = []) => $o + ['client_key' => $uuid(), 'trip_at' => $now->modify('-1 hour')->format('Y-m-d H:i'), 'amount' => 5000, 'transport' => 'boda', 'destination' => 'Nakawa market', 'purpose' => 'Repayment visit', 'plan_item_id' => $itemA1, 'subject_type' => 'client', 'subject_id' => $clientC, 'outcome' => 'met'];
$key = $uuid();
$r = call($apiUrl, 'officer_add_travel_log', $trip(['client_key' => $key]), $tok['A']);
check('officer logs a trip (201)', $r['code'] === 201 && ($r['body']['data']['duplicate'] ?? true) === false && (int)($r['body']['data']['log']['amount'] ?? 0) === 5000, $r);
$logId = (int)($r['body']['data']['log']['id'] ?? 0);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['client_key' => $key, 'amount' => 9999]), $tok['A']);
check('a retry with the same key returns the first trip (200, duplicate)', $r['code'] === 200 && ($r['body']['data']['duplicate'] ?? false) === true && (int)($r['body']['data']['log']['id'] ?? 0) === $logId && (int)$r['body']['data']['log']['amount'] === 5000, $r);
$cnt = (int)$db->query("SELECT COUNT(*) FROM travel_logs WHERE client_key = '{$key}'")->fetch_row()[0];
check('only one row is stored for that key', $cnt === 1);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['client_key' => $key]), $tok['B']);
check("another officer cannot attach A's plan item, even with A's key (422)", $r['code'] === 422 && isset($r['body']['errors']['plan_item_id']), $r);
$r = call($apiUrl, 'officer_add_travel_log', ['client_key' => $uuid()], $tok['A']);
check('missing fields give per-field errors (422)', $r['code'] === 422 && isset($r['body']['errors']['trip_at'], $r['body']['errors']['amount'], $r['body']['errors']['transport'], $r['body']['errors']['destination']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['client_key' => 'abc']), $tok['A']);
check('a bad client_key is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['client_key']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['trip_at' => $now->modify('+2 hours')->format('Y-m-d H:i')]), $tok['A']);
check('a trip in the future is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['trip_at']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['trip_at' => $now->modify('-40 days')->format('Y-m-d H:i')]), $tok['A']);
check('a trip over a month old is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['trip_at']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['amount' => 2000000]), $tok['A']);
check('an amount over the limit is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['amount']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['amount' => '12.50']), $tok['A']);
check('decimal shillings are refused (422)', $r['code'] === 422 && isset($r['body']['errors']['amount']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['amount' => 0]), $tok['A']);
check('zero is refused for a paid boda (422)', $r['code'] === 422 && isset($r['body']['errors']['amount']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['amount' => 0, 'transport' => 'walk', 'plan_item_id' => null, 'subject_type' => '', 'subject_id' => null, 'outcome' => null]), $tok['A']);
check('zero is fine when walking, and links are optional (201)', $r['code'] === 201, $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['subject_id' => $clientD, 'plan_item_id' => null]), $tok['A']);
check("another officer's client is refused (422)", $r['code'] === 422 && isset($r['body']['errors']['subject']), $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['officer_id' => $officerB, 'plan_item_id' => $itemA2, 'subject_type' => 'startup', 'subject_id' => $startupS, 'amount' => '3,000']), $tok['A']);
check('officer_id in the body is ignored; "3,000" is read as 3000', $r['code'] === 201 && (int)($r['body']['data']['log']['amount'] ?? 0) === 3000, $r);
$r = call($apiUrl, 'officer_add_travel_log', $trip(['plan_item_id' => $itemB1, 'subject_type' => '', 'subject_id' => null, 'amount' => 7000]), $tok['B']);
check('officer B logs a trip (201)', $r['code'] === 201, $r);

$r = call($apiUrl, 'officer_get_travel_logs', [], $tok['A']);
$d = $r['body']['data'] ?? [];
check('officer A sees only own trips, with totals', $r['code'] === 200 && ($d['trip_count'] ?? 0) === 3 && ($d['total_amount'] ?? 0) === 8000 && count($d['logs'] ?? []) === 3, $r);
$r = call($apiUrl, 'officer_get_travel_logs', [], $tok['B']);
check('officer B sees only own trips', $r['code'] === 200 && ($r['body']['data']['trip_count'] ?? 0) === 1 && ($r['body']['data']['total_amount'] ?? 0) === 7000, $r);
$r = call($apiUrl, 'officer_get_travel_logs', ['from' => $day(5), 'to' => $day(1)], $tok['A']);
check('from after to is refused (422)', $r['code'] === 422, $r);

echo "Plan items with trips\n";
$r = call($apiUrl, 'officer_save_plan', ['plan_id' => $planA, 'week_start' => $week, 'items' => [$item(['id' => $itemA2, 'planned_date' => $day(2), 'activity' => 'startup_visit', 'subject_type' => 'startup', 'subject_id' => $startupS, 'location' => 'Ntinda'])]], $tok['A']);
check('an item with trips cannot be removed (422)', $r['code'] === 422 && isset($r['body']['errors']['items']), $r);
$r = call($apiUrl, 'officer_save_plan', ['plan_id' => $planA, 'week_start' => $week, 'notes' => 'Updated', 'items' => [$item(['id' => $itemA1, 'location' => 'Nakawa stage']), $item(['id' => $itemA2, 'planned_date' => $day(2), 'activity' => 'startup_visit', 'subject_type' => 'startup', 'subject_id' => $startupS, 'location' => 'Ntinda']), $item(['planned_date' => $day(4), 'activity' => 'recruitment', 'subject_type' => '', 'subject_id' => 0, 'location' => 'Kireka'])]], $tok['A']);
$items = $r['body']['data']['plan']['items'] ?? [];
check('items are updated in place and added (200)', $r['code'] === 200 && count($items) === 3 && (int)$items[0]['id'] === $itemA1 && $items[0]['location'] === 'Nakawa stage' && $items[0]['trip_count'] === 1, $r);

echo "Subjects\n";
$r = call($apiUrl, 'officer_search_subjects', ['q' => ''], $tok['A']);
$names = array_column($r['body']['data']['results'] ?? [], 'name');
check('officer A can pick own client and startup only', $r['code'] === 200 && in_array('ClientC Test', $names, true) && in_array('S Startup', $names, true) && !in_array('ClientD Test', $names, true), $r);
$r = call($apiUrl, 'officer_list_plans', [], $tok['A']);
check('officer lists own plans', $r['code'] === 200 && count($r['body']['data']['plans'] ?? []) === 1, $r);

echo "My clients\n";
// Loans: the real table has more columns; these are the ones the list reads.
$db->query("CREATE TABLE IF NOT EXISTS loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), loan_balance DECIMAL(14,2), status VARCHAR(30), datetime DATETIME NULL, due_date DATETIME NULL) ENGINE=InnoDB");
if (!$db->query("SHOW COLUMNS FROM loan LIKE 'client_type'")->num_rows) {
    $db->query("ALTER TABLE loan ADD client_type VARCHAR(20) NULL");
}
$clientE = add_user($db, 'ClientE', 3);
$clientF = add_user($db, 'ClientF', 4);
$clientOld = add_user($db, 'ClientOld', 3, 0);
$db->query("INSERT INTO customers (user_id, phone, district, location, business_name, assigned_officer_id) VALUES
    ({$clientE}, '0700 000001', 'Kampala', 'Kireka', 'E Salon', {$officerA}),
    ({$clientF}, '0772 123456', 'Wakiso', 'Wakiso', '', {$officerA}),
    ({$clientF}, '0772 123456', 'Wakiso', 'Wakiso', '', {$officerA}),
    ({$clientOld}, '0700 000009', 'Kampala', '', '', {$officerA})");
$ids = implode(',', [$clientC, $clientD, $clientE, $clientF, $clientOld, $startupS]);
$db->query("DELETE FROM loan WHERE client_id IN ({$ids})");
$ago = $now->modify('-10 days')->format('Y-m-d 00:00:00');
$soon = $now->modify('+5 days')->format('Y-m-d 00:00:00');
$db->query("INSERT INTO loan (client_id, client_type, amount, loan_balance, status, datetime, due_date) VALUES
    ({$clientC}, 'customer', 200000, 0, 'CLEARED', '2025-01-01', '2025-03-01'),
    ({$clientC}, 'customer', 150000, 120000, 'ACTIVE', NOW(), '{$ago}'),
    ({$clientE}, NULL, 300000, 0, 'PENDING', NOW(), NULL),
    ({$clientD}, 'customer', 90000, 90000, 'ACTIVE', NOW(), '{$soon}'),
    ({$startupS}, 'startup', 60000, 50000, 'ACTIVE', NOW(), '{$soon}'),
    ({$startupS}, 'member', 999999, 999999, 'ACTIVE', NOW(), '{$ago}')");
// Give officer B every district for clients: "my clients" must still list only B's own.
$db->query("INSERT INTO app_settings (setting_key, setting_value) VALUES ('officer_client_permissions', '" . $db->real_escape_string(json_encode([$officerB => ['categories' => ['customer', 'startup'], 'all_districts' => true]])) . "') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

$r = call($apiUrl, 'officer_my_clients');
check('no token is 401', $r['code'] === 401, $r);
foreach (['client' => 'client', 'eso' => 'ESO', 'startup' => 'startup', 'admin' => 'admin'] as $k => $label) {
    $r = call($apiUrl, 'officer_my_clients', [], $tok[$k]);
    check("{$label} cannot list clients (403)", $r['code'] === 403, $r);
}
$r = call($apiUrl, 'officer_my_clients', [], $tok['A']);
$list = $r['body']['data']['clients'] ?? [];
$by = [];
foreach ($list as $c) {
    $by[$c['type'] . ':' . $c['name']] = $c;
}
check('officer A sees own active clients and startup, each once', $r['code'] === 200 && count($list) === 4
    && isset($by['client:ClientC Test'], $by['client:ClientE Test'], $by['client:ClientF Test'], $by['startup:S Startup']), $r);
check("not another officer's client, nor a deactivated one", !isset($by['client:ClientD Test']) && !isset($by['client:ClientOld Test']), $r);
check('counts: 4 clients, 2 owing, 1 overdue', ($r['body']['data']['counts'] ?? []) === ['all' => 4, 'owing' => 2, 'overdue' => 1], $r);
$c = $list[0] ?? [];
check('most overdue first, with the open loan (not the cleared one)', ($c['name'] ?? '') === 'ClientC Test' && $c['loan_status'] === 'OVERDUE'
    && $c['balance'] === 120000 && $c['days_overdue'] === 10 && $c['due_date'] === $now->modify('-10 days')->format('Y-m-d'), $r);
$st = $by['startup:S Startup'] ?? [];
check('startup shows its own loan, not a loan of another kind with the same id', ($st['loan_status'] ?? '') === 'OUTSTANDING' && $st['balance'] === 50000 && $st['days_overdue'] === 0, $r);
check('a pending application shows as PENDING with no balance', ($by['client:ClientE Test']['loan_status'] ?? '') === 'PENDING' && $by['client:ClientE Test']['balance'] === 0, $r);
check('a client with no loan shows NONE', ($by['client:ClientF Test']['loan_status'] ?? '') === 'NONE', $r);
$keys = array_keys($c);
sort($keys);
check('each row carries only list fields', $keys === ['balance', 'business', 'days_overdue', 'due_date', 'id', 'loan_status', 'name', 'phone', 'place', 'type'], $keys);

$r = call($apiUrl, 'officer_my_clients', ['filter' => 'overdue'], $tok['A']);
check('filter overdue', array_column($r['body']['data']['clients'] ?? [], 'name') === ['ClientC Test'], $r);
$r = call($apiUrl, 'officer_my_clients', ['filter' => 'owing'], $tok['A']);
check('filter owing (overdue first)', array_column($r['body']['data']['clients'] ?? [], 'name') === ['ClientC Test', 'S Startup'], $r);
$r = call($apiUrl, 'officer_my_clients', ['q' => 'salon'], $tok['A']);
check('search by business name', array_column($r['body']['data']['clients'] ?? [], 'name') === ['ClientE Test'], $r);
$r = call($apiUrl, 'officer_my_clients', ['q' => '772123'], $tok['A']);
check('search by phone digits', array_column($r['body']['data']['clients'] ?? [], 'name') === ['ClientF Test'], $r);
$r = call($apiUrl, 'officer_my_clients', ['officer_id' => $officerA], $tok['B']);
check('officer B, even with every district granted and officer_id sent, sees only own client', $r['code'] === 200
    && array_column($r['body']['data']['clients'] ?? [], 'name') === ['ClientD Test'], $r);
$r = call($apiUrl, 'officer_search_subjects', ['q' => 'ClientC'], $tok['B']);
check('(the grant is in force: B can search for A\'s client by name)', in_array('ClientC Test', array_column($r['body']['data']['results'] ?? [], 'name'), true), $r);
$db->query("DELETE FROM app_settings WHERE setting_key = 'officer_client_permissions'");

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

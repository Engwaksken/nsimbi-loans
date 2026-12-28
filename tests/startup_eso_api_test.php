<?php
declare(strict_types=1);

/**
 * Repeatable check of the startup and ESO actions in the mobile API.
 *
 * It WRITES to the database and to storage/, so it only runs against a
 * database whose name contains "test", and removes the files it made.
 *
 *   php tests/startup_eso_api_test.php http://127.0.0.1:8099/api.php
 *
 * with the same DB_* variables as the server (see outreach_api_test.php).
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

// Columns the live tables have and the schema helpers do not add.
$db->query("CREATE TABLE IF NOT EXISTS startups (id INT AUTO_INCREMENT PRIMARY KEY, startup_id INT, company_name VARCHAR(120), company_location VARCHAR(120), district VARCHAR(80), status VARCHAR(20), eso_id INT NULL, assigned_officer_id INT NULL) ENGINE=InnoDB");
foreach (['ceo_name VARCHAR(190)', 'phone VARCHAR(40)', 'email VARCHAR(190)', 'bank_name VARCHAR(190)', 'account_name VARCHAR(190)',
          'account_number VARCHAR(100)', 'bank_branch VARCHAR(190)', 'created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP'] as $col) {
    $db->query("ALTER TABLE startups ADD COLUMN IF NOT EXISTS {$col} NULL");
}
$db->query("CREATE TABLE IF NOT EXISTS loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), loan_balance DECIMAL(14,2), status VARCHAR(30), datetime DATETIME NULL, due_date DATETIME NULL) ENGINE=InnoDB");
foreach (['client_type VARCHAR(20)', 'organisation_id INT', 'notes TEXT', 'rejection_reason VARCHAR(500)', 'interest_rate DECIMAL(8,2)',
          'interest DECIMAL(14,2)', 'loan_period INT'] as $col) {
    $db->query("ALTER TABLE loan ADD COLUMN IF NOT EXISTS {$col} NULL");
}
$db->query("CREATE TABLE IF NOT EXISTS payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME NULL) ENGINE=InnoDB");
$db->query("ALTER TABLE payments ADD COLUMN IF NOT EXISTS review_note VARCHAR(500) NULL");

function add_user(mysqli $db, string $name, int $role, int $status = 1): int
{
    $hash = password_hash('Test-pass-1', PASSWORD_DEFAULT);
    $username = strtolower($name) . '_se_test';
    $email = $username . '@example.test';
    $db->query("DELETE FROM user WHERE username = '{$username}' OR email = '{$email}'");
    $s = $db->prepare('INSERT INTO user (fname, lname, username, role, password, email, status) VALUES (?, "Test", ?, ?, ?, ?, ?)');
    $s->bind_param('ssissi', $name, $username, $role, $hash, $email, $status);
    $s->execute();
    return (int)$s->insert_id;
}

function token(int $id, int $role): string
{
    return createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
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
    echo "  FAIL  {$name}\n        " . substr(json_encode($res), 0, 500) . "\n";
}

// The first API call creates the esos table and the extra columns.
call($apiUrl, 'whoami');
$startupUserA = add_user($db, 'StartupA', 5);
$startupUserB = add_user($db, 'StartupB', 5);
$startupUserX = add_user($db, 'StartupBlocked', 5);
$esoUserX = add_user($db, 'EsoX', 7);
$esoUserY = add_user($db, 'EsoY', 7);
$esoUserOff = add_user($db, 'EsoOff', 7);
$client = add_user($db, 'ClientSe', 3);
$officer = add_user($db, 'OfficerSe', 2);
foreach (['founder_se_test', 'founder2_se_test'] as $u) {
    $db->query("DELETE FROM user WHERE username = '{$u}' OR email LIKE '{$u}%'");
}

// Make sure the schema helpers have run (esos table, startups columns).
$tokEsoX = token($esoUserX, 7);
call($apiUrl, 'eso_get', [], $tokEsoX);
$db->query("DELETE FROM esos WHERE user_id IN ({$esoUserX}, {$esoUserY}, {$esoUserOff})");
$addEso = function (int $userId, string $name, string $status) use ($db): int {
    $db->query("INSERT INTO esos (name, status, user_id) VALUES ('{$name}', '{$status}', {$userId})");
    return (int)$db->insert_id;
};
$esoX = $addEso($esoUserX, 'ESO X', 'active');
$esoY = $addEso($esoUserY, 'ESO Y', 'active');
$addEso($esoUserOff, 'ESO Off', 'inactive');

$db->query("DELETE FROM startups WHERE startup_id IN ({$startupUserA}, {$startupUserB}, {$startupUserX}) OR company_name LIKE 'App Registered%'");
$addStartup = function (int $userId, string $name, string $status, ?int $esoId) use ($db): int {
    $eso = $esoId ?? 'NULL';
    $db->query("INSERT INTO startups (startup_id, company_name, ceo_name, phone, email, company_location, district, status, eso_id, source)
                VALUES ({$userId}, '{$name}', 'Founder {$name}', '0772 000111', '{$name}@example.test', 'Ntinda', 'Kampala', '{$status}', {$eso}, 'eso')");
    return (int)$db->insert_id;
};
$startupA = $addStartup($startupUserA, 'Alpha Ltd', 'active', $esoX);
$startupB = $addStartup($startupUserB, 'Beta Ltd', 'pending', $esoY);
$addStartup($startupUserX, 'Blocked Ltd', 'blocked', null);

$db->query("DELETE FROM payments WHERE loan_id IN (SELECT id FROM loan WHERE client_id IN ({$startupA}, {$startupB}))");
$db->query("DELETE FROM loan WHERE client_id IN ({$startupA}, {$startupB})");
$past = date('Y-m-d 00:00:00', strtotime('-5 days'));
$db->query("INSERT INTO loan (client_id, client_type, amount, interest_rate, loan_balance, status, datetime, due_date, loan_period)
            VALUES ({$startupA}, 'startup', 100000, 10, 0, 'CLEARED', '2025-01-01', '2025-02-01', 1)");
$db->query("INSERT INTO loan (client_id, client_type, amount, interest_rate, loan_balance, status, datetime, due_date, loan_period)
            VALUES ({$startupA}, 'startup', 500000, 12, 360000, 'ACTIVE', NOW(), '{$past}', 3)");
$openLoan = (int)$db->insert_id;
$db->query("INSERT INTO payments (loan_id, amount, status, datetime) VALUES ({$openLoan}, 200000, 'APPROVED', NOW()), ({$openLoan}, 50000, 'PENDING', NOW())");
// A customer's loan whose client_id happens to equal startup A's id: never A's.
$db->query("INSERT INTO loan (client_id, client_type, amount, loan_balance, status, datetime, due_date) VALUES ({$startupA}, 'customer', 777000, 777000, 'ACTIVE', NOW(), '{$past}')");
$otherTypeLoan = (int)$db->insert_id;
$db->query("INSERT INTO loan (client_id, client_type, amount, interest_rate, loan_balance, status, datetime, due_date, loan_period)
            VALUES ({$startupB}, 'startup', 300000, 12, 300000, 'ACTIVE', NOW(), '{$past}', 3)");
$loanOfB = (int)$db->insert_id;

$tok = [
    'A' => token($startupUserA, 5), 'B' => token($startupUserB, 5), 'blocked' => token($startupUserX, 5),
    'X' => $tokEsoX, 'Y' => token($esoUserY, 7), 'esoOff' => token($esoUserOff, 7),
    'client' => token($client, 3), 'officer' => token($officer, 2),
    'forged' => token($client, 5), // claims startup, is a client: the database role wins
];
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

/* ---------------------------------------------------------------- checks -- */

echo "Who may use what\n";
foreach (['startup_get', 'startup_request_loan', 'startup_pay_loan', 'startup_update_contact', 'eso_get', 'eso_add_startup'] as $action) {
    $r = call($apiUrl, $action);
    check("{$action} without a token is 401", $r['code'] === 401, $r);
}
foreach (['client' => 'client', 'officer' => 'officer', 'X' => 'ESO', 'forged' => 'client token claiming startup'] as $k => $label) {
    $r = call($apiUrl, 'startup_get', [], $tok[$k]);
    check("{$label} cannot use startup actions (403)", $r['code'] === 403, $r);
}
foreach (['client' => 'client', 'officer' => 'officer', 'A' => 'startup'] as $k => $label) {
    $r = call($apiUrl, 'eso_get', [], $tok[$k]);
    check("{$label} cannot use ESO actions (403)", $r['code'] === 403, $r);
}
$r = call($apiUrl, 'startup_get', [], $tok['blocked']);
check('a blocked startup is refused (403)', $r['code'] === 403, $r);
$r = call($apiUrl, 'eso_get', [], $tok['esoOff']);
check('an inactive ESO is refused (403)', $r['code'] === 403, $r);
$r = call($apiUrl, 'get_loans', [], $tok['A']);
check('a startup cannot use client actions (403)', $r['code'] === 403, $r);

echo "Startup: loans and payments\n";
$r = call($apiUrl, 'startup_get', [], $tok['A']);
$d = $r['body']['data'] ?? [];
$loans = $d['loans'] ?? [];
$ids = array_column($loans, 'id');
check('startup sees its own two loans only', $r['code'] === 200 && count($loans) === 2 && in_array($openLoan, $ids, true) && !in_array($otherTypeLoan, $ids, true) && !in_array($loanOfB, $ids, true), $r);
$open = $loans[0] ?? [];
check('the open loan is overdue with balance, paid and pending', ($open['id'] ?? 0) === $openLoan && $open['status'] === 'OVERDUE' && $open['balance'] === 360000
    && $open['paid'] === 200000 && $open['pending_payments'] === 50000 && $open['can_pay'] === true && $open['due_date'] === substr($past, 0, 10), $open);
check('the open loan says what is late and since when', ($open['next_payment'] ?? '') === substr($past, 0, 10) && ($open['late_amount'] ?? 0) === 360000
    && ($open['next_payment_amount'] ?? 0) === 360000 && !isset($loans[1]['next_payment']), $loans);
check('the old loan is cleared, with no balance', ($loans[1]['status'] ?? '') === 'CLEARED' && $loans[1]['balance'] === 0 && $loans[1]['can_pay'] === false, $loans[1] ?? []);
check('payments are listed', count($d['payments'] ?? []) === 2, $d['payments'] ?? []);
check('cannot apply while a loan is open', ($d['startup']['can_apply'] ?? null) === false && ($d['startup']['approved'] ?? null) === true, $d['startup'] ?? []);
$periods = array_column($d['periods'] ?? [], 'rate', 'months');
check('periods 1-36 with the website rates', count($periods) === 36 && (float)$periods[1] === 10.0 && (float)$periods[6] === 12.0 && abs((float)$periods[12] - 33.6) < 0.001, $d['periods'] ?? []);
check('loan types, payment methods and districts are sent', count($d['loan_types'] ?? []) === 3 && count($d['payment_methods'] ?? []) > 0 && in_array('Kampala', $d['districts'] ?? [], true), $d);

echo "Startup: paying\n";
$r = call($apiUrl, 'startup_pay_loan', ['loan_id' => $openLoan, 'amount' => '40,000', 'payment_method' => 'mobile_money', 'reference' => 'MM123'], $tok['A']);
check('a payment needs a slip (422)', $r['code'] === 422 && isset($r['body']['errors']['slip']), $r);
$r = call($apiUrl, 'startup_pay_loan', ['loan_id' => $openLoan, 'amount' => '40000', 'slip_base64' => base64_encode('not an image')], $tok['A']);
check('a slip that is not an image or PDF is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['slip']), $r);
$r = call($apiUrl, 'startup_pay_loan', ['loan_id' => $loanOfB, 'amount' => '40000', 'slip_base64' => $png, 'slip_name' => 'slip.png'], $tok['A']);
check("another startup's loan cannot be paid (422)", $r['code'] === 422, $r);
$r = call($apiUrl, 'startup_pay_loan', ['loan_id' => $otherTypeLoan, 'amount' => '40000', 'slip_base64' => $png, 'slip_name' => 'slip.png'], $tok['A']);
check('a customer loan with the same client id cannot be paid (422)', $r['code'] === 422, $r);
$r = call($apiUrl, 'startup_pay_loan', ['loan_id' => $openLoan, 'amount' => '40,000', 'payment_method' => 'mobile_money', 'reference' => 'MM123', 'slip_base64' => $png, 'slip_name' => 'slip.png'], $tok['A']);
check('payment with slip is saved as waiting for review (201)', $r['code'] === 201 && ($r['body']['data']['amount'] ?? 0) === 40000 && ($r['body']['data']['pending_total'] ?? 0) === 90000, $r);
$pid = (int)($r['body']['data']['payment_id'] ?? 0);
$p = $pid ? $db->query("SELECT status, submitted_via, slip_path FROM payments WHERE id = {$pid}")->fetch_assoc() : null;
check('stored PENDING, from the app, with its slip', $p && strtoupper((string)$p['status']) === 'PENDING' && $p['submitted_via'] === 'app' && $p['slip_path'] !== '', $p);
$bal = (float)$db->query("SELECT loan_balance FROM loan WHERE id = {$openLoan}")->fetch_row()[0];
check('the balance does not change until staff approve', $bal === 360000.0, $bal);

// The reverse: a client whose user id equals a startup's id must not pay that startup's loan.
$db->query("INSERT INTO loan (client_id, client_type, amount, loan_balance, status, datetime, due_date) VALUES ({$client}, 'startup', 400000, 400000, 'ACTIVE', NOW(), '{$past}')");
$startupLoanForClientId = (int)$db->insert_id;
$r = call($apiUrl, 'pay_loan', ['loan_id' => $startupLoanForClientId, 'amount' => '40000', 'slip_base64' => $png, 'slip_name' => 'slip.png'], $tok['client']);
check("a client cannot pay a startup loan with the client's id (422)", $r['code'] === 422, $r);
$db->query("DELETE FROM loan WHERE id = {$startupLoanForClientId}");

echo "Startup: applying\n";
$r = call($apiUrl, 'startup_request_loan', ['amount' => 200000, 'months' => 3, 'loan_type' => 'standard', 'notes' => 'Stock', 'expected_impact' => 'More sales'], $tok['A']);
check('cannot apply while a loan is open (422, says which)', $r['code'] === 422 && str_contains((string)($r['body']['message'] ?? ''), '#' . $openLoan), $r);
$r = call($apiUrl, 'startup_request_loan', ['amount' => 200000, 'months' => 3, 'loan_type' => 'standard', 'notes' => 'Stock', 'expected_impact' => 'More sales'], $tok['B']);
check('a startup not yet approved cannot apply (422)', $r['code'] === 422 && str_contains((string)($r['body']['message'] ?? ''), 'approved'), $r);
$db->query("UPDATE loan SET status = 'CLEARED', loan_balance = 0 WHERE id = {$openLoan}");
$r = call($apiUrl, 'startup_request_loan', ['amount' => 500, 'months' => 40, 'loan_type' => 'grant'], $tok['A']);
check('amount, months and type are checked (422)', $r['code'] === 422 && isset($r['body']['errors']['amount'], $r['body']['errors']['months'], $r['body']['errors']['loan_type']), $r);
check('the reason and expected impact are required (422)', $r['code'] === 422 && isset($r['body']['errors']['notes'], $r['body']['errors']['expected_impact']), $r);
$r = call($apiUrl, 'startup_request_loan', ['amount' => 200000, 'months' => 3, 'loan_type' => 'lpo', 'notes' => 'Stock', 'expected_impact' => 'More sales'], $tok['A']);
check('LPO financing needs the LPO attached (422)', $r['code'] === 422 && isset($r['body']['errors']['attachments']), $r);
$r = call($apiUrl, 'startup_request_loan', ['amount' => 200000, 'months' => 3, 'loan_type' => 'lpo', 'notes' => 'Stock', 'expected_impact' => 'More sales', 'attachments' => [['file_base64' => base64_encode('plain text'), 'file_name' => 'lpo.txt']]], $tok['A']);
check('an attachment that is not an image or PDF is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['attachments']), $r);
$r = call($apiUrl, 'startup_request_loan', ['amount' => '1,200,000', 'months' => 12, 'loan_type' => 'lpo', 'financing_party' => 'Buyer Ltd', 'notes' => 'Order of 40 chairs',
    'expected_impact' => 'Deliver the order and win a second buyer', 'attachments' => [['file_base64' => $png, 'file_name' => 'lpo.png']], 'client_id' => $startupB], $tok['A']);
check('LPO application with its LPO photo is created (201)', $r['code'] === 201 && ($r['body']['data']['loan_id'] ?? 0) > 0, $r);
$newLoan = (int)($r['body']['data']['loan_id'] ?? 0);
$l = $newLoan ? $db->query("SELECT client_id, client_type, status, amount, interest_rate, loan_balance, loan_type, financing_party, notes, expected_impact FROM loan WHERE id = {$newLoan}")->fetch_assoc() : null;
check('the reason and the expected growth or impact are stored', $l && $l['notes'] === 'Order of 40 chairs' && $l['expected_impact'] === 'Deliver the order and win a second buyer', $l);
check('stored for this startup (client_id in the body ignored), PENDING, at the website rate', $l && (int)$l['client_id'] === $startupA && $l['client_type'] === 'startup'
    && strtoupper($l['status']) === 'PENDING' && (float)$l['amount'] === 1200000.0 && abs((float)$l['interest_rate'] - 33.6) < 0.001 && $l['loan_type'] === 'lpo' && $l['financing_party'] === 'Buyer Ltd', $l);
$att = $newLoan ? $db->query("SELECT file_path, mime_type FROM loan_attachments WHERE loan_id = {$newLoan}")->fetch_all(MYSQLI_ASSOC) : [];
$attPath = dirname(__DIR__) . '/storage/loan_attachments/' . ($att[0]['file_path'] ?? 'missing');
check('the attachment is stored as a PNG', count($att) === 1 && $att[0]['mime_type'] === 'image/png' && is_file($attPath), $att);
$r = call($apiUrl, 'startup_get', [], $tok['A']);
check('the new application shows as PENDING', ($r['body']['data']['loans'][0]['id'] ?? 0) === $newLoan && $r['body']['data']['loans'][0]['status'] === 'PENDING', $r['body']['data']['loans'][0] ?? []);

echo "Startup: contact details\n";
$r = call($apiUrl, 'startup_update_contact', ['phone' => '12', 'email' => 'nope', 'company_location' => '', 'district' => 'Atlantis'], $tok['A']);
check('bad details are refused by field (422)', $r['code'] === 422 && isset($r['body']['errors']['phone'], $r['body']['errors']['email'], $r['body']['errors']['company_location'], $r['body']['errors']['district']), $r);
$r = call($apiUrl, 'startup_update_contact', ['phone' => '0772 555666', 'email' => 'clientse_se_test@example.test', 'company_location' => 'Kireka', 'district' => 'Wakiso'], $tok['A']);
check("another account's email is refused (422)", $r['code'] === 422 && isset($r['body']['errors']['email']), $r);
$r = call($apiUrl, 'startup_update_contact', ['phone' => '0772 555666', 'email' => 'alpha-new@example.test', 'company_location' => 'Kireka', 'district' => 'Wakiso',
    'company_name' => 'Hacked Ltd', 'ceo_nin' => 'CM00000000000X'], $tok['A']);
check('contact details are saved (200)', $r['code'] === 200, $r);
$row = $db->query("SELECT s.phone, s.email, s.company_location, s.district, s.company_name, u.email AS uemail FROM startups s JOIN user u ON u.id = s.startup_id WHERE s.id = {$startupA}")->fetch_assoc();
check('only contact fields changed; the sign-in email follows', $row['phone'] === '0772 555666' && $row['email'] === 'alpha-new@example.test' && $row['uemail'] === 'alpha-new@example.test'
    && $row['company_location'] === 'Kireka' && $row['district'] === 'Wakiso' && $row['company_name'] === 'Alpha Ltd', $row);

echo "ESO: own startups only, no loans\n";
$r = call($apiUrl, 'eso_get', [], $tok['X']);
$names = array_column($r['body']['data']['startups'] ?? [], 'company_name');
check('ESO X sees its startup only', $r['code'] === 200 && $names === ['Alpha Ltd'], $r);
$json = strtolower(json_encode($r['body']['data']['startups'] ?? []));
check('no loan, balance or payment information about its startups', !str_contains($json, 'loan') && !str_contains($json, 'balance') && !str_contains($json, 'amount') && !str_contains($json, 'paid'), $r['body']['data']['startups'] ?? []);
check('document types and districts for the form', count($r['body']['data']['document_types'] ?? []) === 4 && in_array('Gulu', $r['body']['data']['districts'] ?? [], true), $r['body']['data'] ?? []);
$r = call($apiUrl, 'eso_get', ['eso_id' => $esoX], $tok['Y']);
check('ESO Y sees only its own, even sending X\'s id', array_column($r['body']['data']['startups'] ?? [], 'company_name') === ['Beta Ltd'], $r);

// The website's ESO dashboard must not show loans either (no consent from the startups).
$site = preg_replace('#/api\.php$#', '', $apiUrl);
$cookie = '';
$get = function (string $path, ?array $post = null) use ($site, &$cookie): string {
    $ctx = stream_context_create(['http' => [
        'method' => $post === null ? 'GET' : 'POST', 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 60,
        'header' => ($cookie !== '' ? "Cookie: {$cookie}\r\n" : '') . ($post !== null ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
        'content' => $post === null ? '' : http_build_query($post),
    ]]);
    $body = (string)@file_get_contents($site . $path, false, $ctx);
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $h, $m)) {
            $cookie = $m[1];
        }
    }
    return $body;
};
$get('/login.php');
$get('/php/login.php', ['login' => 'esox_se_test', 'password' => 'Test-pass-1']);
$page = $get('/esos/dashboard.php');
check('website ESO dashboard lists its startup', str_contains($page, 'Alpha Ltd'), substr(strip_tags($page), 0, 300));
check('website ESO dashboard shows no loan, amount or "Financed" count', !preg_match('/UGX|Latest loan|Financed/i', $page), substr(strip_tags($page), 0, 300));

echo "ESO: registering a startup\n";
$r = call($apiUrl, 'eso_add_startup', [], $tok['X']);
$e = $r['body']['errors'] ?? [];
check('an empty form names each missing field (422)', $r['code'] === 422 && isset($e['company_name'], $e['ceo_name'], $e['phone'], $e['company_location'], $e['description'], $e['email'], $e['ceo_nin'], $e['username'], $e['password'], $e['doc_startup_national_id'], $e['doc_startup_authority']), $e);
$form = [
    'company_name' => 'App Registered Ltd', 'ceo_name' => 'Jane Founder', 'ceo_nin' => 'CF12345678901A', 'tin' => '', 'phone' => '0772 123987',
    'email' => 'founder_se_test@example.test', 'company_location' => 'Gulu town', 'district' => 'Gulu', 'sector' => 'Agriculture',
    'description' => 'Shea butter processing', 'year_started' => 2022, 'employees' => 4, 'bank_name' => 'Stanbic', 'account_name' => 'App Registered Ltd',
    'account_number' => '9030001', 'bank_branch' => 'Gulu', 'username' => 'founder_se_test', 'password' => 'Long-pass-9', 'password_confirm' => 'Long-pass-9',
    'documents' => ['startup_national_id' => ['file_base64' => $png, 'file_name' => 'id.png'], 'startup_authority' => ['file_base64' => $png, 'file_name' => 'letter.png']],
];
$r = call($apiUrl, 'eso_add_startup', ['tin' => '123', 'district' => 'Atlantis', 'password_confirm' => 'different'] + $form, $tok['X']);
check('a bad TIN, district and password confirmation are refused (422)', $r['code'] === 422 && isset($r['body']['errors']['tin'], $r['body']['errors']['district'], $r['body']['errors']['password']), $r);
$r = call($apiUrl, 'eso_add_startup', ['username' => 'startupa_se_test'] + $form, $tok['X']);
check('a username in use is refused (422)', $r['code'] === 422 && isset($r['body']['errors']['username']), $r);
$r = call($apiUrl, 'eso_add_startup', ['eso_id' => $esoY, 'source' => 'admin', 'status' => 'active'] + $form, $tok['X']);
check('the startup is registered (201)', $r['code'] === 201 && ($r['body']['data']['startup_id'] ?? 0) > 0, $r);
$sid = (int)($r['body']['data']['startup_id'] ?? 0);
$s = $sid ? $db->query("SELECT s.*, u.role, u.status AS ustatus, u.password FROM startups s JOIN user u ON u.id = s.startup_id WHERE s.id = {$sid}")->fetch_assoc() : null;
check('linked to ESO X (eso_id, source and status in the body ignored), waiting for approval', $s && (int)$s['eso_id'] === $esoX && $s['source'] === 'eso' && $s['status'] === 'pending'
    && (int)$s['role'] === 5 && (int)$s['ustatus'] === 0 && $s['ceo_nin'] === 'CF12345678901A' && password_verify('Long-pass-9', $s['password']), $s);
$docs = $s ? $db->query("SELECT doc_type, file_path, mime_type FROM client_documents WHERE user_id = " . (int)$s['startup_id'])->fetch_all(MYSQLI_ASSOC) : [];
$docOk = count($docs) === 2;
foreach ($docs as $doc) {
    $docOk = $docOk && $doc['mime_type'] === 'image/png' && is_file(dirname(__DIR__) . '/storage/client_documents/' . $doc['file_path']);
}
check('both documents are stored as files', $docOk, $docs);
$r = call($apiUrl, 'eso_get', [], $tok['X']);
$new = array_values(array_filter($r['body']['data']['startups'] ?? [], fn($x) => $x['company_name'] === 'App Registered Ltd'));
check('it appears in ESO X\'s list as pending', count($new) === 1 && $new[0]['status'] === 'pending', $r);
$r = call($apiUrl, 'login', ['username' => 'founder_se_test', 'password' => 'Long-pass-9']);
check('the founder cannot sign in before approval', $r['code'] !== 200 || empty($r['body']['token']), $r);

/* -------------------------------------------------------------- cleanup -- */

$root = dirname(__DIR__) . '/storage';
$rm = function (string $dir) use (&$rm): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("{$dir}/{$f}") ? $rm("{$dir}/{$f}") : unlink("{$dir}/{$f}");
        }
    }
    rmdir($dir);
};
if ($newLoan) {
    $rm("{$root}/loan_attachments/{$newLoan}");
}
if ($s) {
    $rm("{$root}/client_documents/" . (int)$s['startup_id']);
}
// Payment slips are kept under the paying account (startup A's login, made for this run).
$rm("{$root}/client_documents/{$startupUserA}");

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

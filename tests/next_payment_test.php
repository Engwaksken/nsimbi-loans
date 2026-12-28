<?php
declare(strict_types=1);

/**
 * Checks that the app (get_client, get_loans) shows the same next payment as
 * the payment reminders send. The server needs the same DB_* values and JWT_SECRET.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=next_test php tests/next_payment_test.php http://127.0.0.1:8099/api.php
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
$apiUrl = $argv[1] ?? 'http://127.0.0.1:8099/api.php';

function sendEmail($to, $subject, $body, $alt = '', $bcc = []): bool
{
    return true;
}
require dirname(__DIR__) . '/config.php';
require dirname(__DIR__) . '/jwt.php';
require dirname(__DIR__) . '/includes/payment_reminders.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($conn->query('SHOW TABLES')->fetch_all() as [$table]) {
    $conn->query("DROP TABLE `{$table}`");
}
$text = static fn(string $names): string => implode(', ', array_map(static fn($n) => "{$n} VARCHAR(190) NULL", explode(' ', $names)));
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, role INT, status INT, ' . $text('fname lname username email image_url') . ')',
    'CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_limit INT, credit_score DECIMAL(5,2), active INT, created_at DATETIME NULL, '
        . $text('gender dob nin phone email bank_name bank_account business_name business_type business_period amount_last amount_this district location nok_name nok_tel nok_rel id_front id_back license applicant_signature stock') . ')',
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30))',
    'CREATE TABLE startups (id INT PRIMARY KEY, startup_id INT, company_name VARCHAR(90), ceo_name VARCHAR(90), email VARCHAR(90), phone VARCHAR(30))',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2), interest DECIMAL(14,2) NULL, interest_rate DECIMAL(8,3) NULL,
        sur_charge DECIMAL(14,2) NULL, principal_balance DECIMAL(14,2) NULL, interest_balance DECIMAL(14,2) NULL, outstanding_balance DECIMAL(14,2) NULL,
        loan_balance DECIMAL(14,2) NULL, loan_period INT, disbursed_at DATETIME NULL, due_date DATETIME NULL, datetime DATETIME NULL, updated_at DATETIME NULL,
        assigned_officer_id INT NULL, status VARCHAR(30), ' . $text('phone loan_method bank_name bank_account') . ')',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME)',
] as $sql) {
    $conn->query($sql);
}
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
function api(string $action, int $userId, int $role): array
{
    global $apiUrl;
    $token = createJWT(['sub' => $userId, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
    $raw = @file_get_contents($apiUrl, false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 30,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$token}\r\n", 'content' => json_encode(['action' => $action])]]));
    return json_decode((string)$raw, true) ?? ['raw' => $raw];
}

// Dates are set around today, inside months that always have the day.
$today = new DateTimeImmutable(repayment_today());
$months = static fn(int $n): string => $today->modify('first day of this month')->modify("{$n} months")->format('Y-m-15 00:00:00');
$cases = [ // user => [role, started, due, unit, period, balance, payments, status]
    11 => ['on time, nothing paid', 3, $months(0), $months(3), 'month', 3, 746200, [], 'OUTSTANDING'],
    12 => ['first installment paid', 3, $months(-1), $months(2), 'month', 3, 200000, [[$months(0), 100000]], 'OUTSTANDING'],
    13 => ['member, two installments late', 4, $months(-3), $months(2), 'month', 5, 500000, [], 'OUTSTANDING'],
    14 => ['weekly', 3, $today->modify('-10 days')->format('Y-m-d 00:00:00'), $today->modify('+18 days')->format('Y-m-d 00:00:00'), 'week', 4, 300000, [[$today->modify('-3 days')->format('Y-m-d'), 100000]], 'OUTSTANDING'],
    15 => ['past the last due date', 3, $months(-5), $months(-2), 'month', 3, 90000, [[$months(-3), 210000]], 'OUTSTANDING'],
    16 => ['cleared', 3, $months(-5), $months(-2), 'month', 3, 0, [[$months(-3), 300000]], 'CLEARED'],
    17 => ['still being reviewed', 3, $months(0), $months(3), 'month', 3, 300000, [], 'PENDING'],
];
foreach ($cases as $id => [, $role, $start, $due, $unit, $period, $balance, $payments, $status]) {
    $conn->query("INSERT INTO user (id, role, status, fname, lname) VALUES ({$id}, {$role}, 1, 'Test', 'User')");
    $conn->query("INSERT INTO customers (user_id, phone, credit_score) VALUES ({$id}, '0772000001', 5)");
    if ($role === 4) {
        $conn->query("INSERT INTO members (user_id, phone) VALUES ({$id}, '0772000001')");
    }
    $amount = $balance + array_sum(array_column($payments, 1));
    $type = $role === 4 ? 'member' : 'customer';
    $conn->query("INSERT INTO loan (id, client_id, client_type, amount, interest, loan_balance, loan_period, loan_period_unit, disbursed_at, datetime, due_date, status)
        VALUES ({$id}, {$id}, '{$type}', {$amount}, 0, {$balance}, {$period}, '{$unit}', '{$start}', '{$start}', '{$due}', '{$status}')");
    foreach ($payments as [$date, $paid]) {
        $conn->query("INSERT INTO payments (loan_id, amount, status, datetime) VALUES ({$id}, {$paid}, 'SUCCESSFUL', '{$date}')");
    }
}

$open = array_column(repayment_open_loans($conn), null, 'id');
foreach ($cases as $id => [$name, $role, , $due]) {
    $client = api('get_client', $id, $role)['data'] ?? null;
    $loans = api('get_loans', $id, $role)['loans'] ?? null;
    $row = $loans[0] ?? null;
    check("{$name}: both screens agree", $client && $row && $client['next_payment'] === $row['next_payment']
        && ($client['late_amount'] ?? 0) === ($row['late_amount'] ?? 0), [$client, $loans]);
    if (!$client) {
        continue;
    }
    $state = $open[$id]['state'] ?? null;
    if ($state && $state['next_due'] !== '') {
        [, $body] = reminder_push_text($id, $state);
        check('  the notification has the same date and amount: ' . date('j M Y', strtotime($client['next_payment'])),
            str_contains($body, 'due on ' . date('j M Y', strtotime($client['next_payment'])) . '.')
            && str_contains($body, loan_money($client['next_payment_amount'])), [$body, $client['next_payment'], $client['next_payment_amount'] ?? null]);
    }
    if (in_array($id, [11, 12, 13, 14], true)) {
        check('  not the final due date', $client['next_payment'] < substr($due, 0, 10) && $client['due_date_formatted'] === substr($due, 0, 10), $client['next_payment']);
    } else {
        check('  the final due date', $client['next_payment'] === substr($due, 0, 10), $client['next_payment']);
    }
    $late = in_array($id, [13, 15], true);
    check('  late amount ' . ($late ? 'shown' : 'not shown'), (($client['late_amount'] ?? 0) > 0) === $late, $client['late_amount'] ?? null);
}

// A database this can't be worked out on still opens the app.
$conn->query('RENAME TABLE payments TO payments_away');
check('no answer is not an error', repayment_next_payments($conn, [11]) === []);
$conn->query('RENAME TABLE payments_away TO payments');

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);

<?php
declare(strict_types=1);

/**
 * Checks that one staff account can hold a salary loan and a business loan at
 * the same time (includes/staff_business_loans.php), through the real pages:
 * the staff application, the pending-loan edit, top-ups, the admin New Loan
 * form and the review pages, and the app's API (api.php, backoffice_api.php).
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Start a server from the project folder with the same DB_* variables, no
 * MAIL_HOST (no email leaves the machine) and a session folder both can use:
 *
 *   (both also need the same JWT_SECRET, for the app's API)
 *   php -d session.save_path=DIR -S 127.0.0.1:8098
 *   php -d session.save_path=DIR tests/staff_business_loan_test.php http://127.0.0.1:8098
 *
 * Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8098', '/');
$dbName = (string)(getenv('DB_NAME') ?: '');
if (!str_contains(strtolower($dbName), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain \"test\".\n");
    exit(2);
}

ob_start(); // sessions are written below, before anything is sent
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = $db = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$db->set_charset('utf8mb4');

$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->query('SHOW TABLES')->fetch_all() as [$table]) {
    $db->query("DROP TABLE `{$table}`");
}
// loan.client_type, loan.loan_purpose and members.business_* are missing on
// purpose: production starts that way and the code adds them.
foreach ([
    'CREATE TABLE user (id INT PRIMARY KEY, fname VARCHAR(60), lname VARCHAR(60), username VARCHAR(60), role INT NOT NULL, password VARCHAR(255),
        email VARCHAR(120), image_url VARCHAR(255), datetime DATETIME NULL, status INT NOT NULL DEFAULT 1) ENGINE=InnoDB',
    "CREATE TABLE customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, phone VARCHAR(30), email VARCHAR(120), nin VARCHAR(30), loan_limit DECIMAL(14,2) NULL,
        business_name VARCHAR(120), business_type VARCHAR(120), business_period VARCHAR(60), location VARCHAR(120), district VARCHAR(120), credit_score DECIMAL(5,2),
        amount_last VARCHAR(60), amount_this VARCHAR(60), id_front VARCHAR(90), id_back VARCHAR(90), stock VARCHAR(90), license VARCHAR(90),
        applicant_signature VARCHAR(90), client_category VARCHAR(20) DEFAULT 'business', active INT DEFAULT 1) ENGINE=InnoDB",
    'CREATE TABLE members (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, gender VARCHAR(20), dob DATE NULL, phone VARCHAR(30), nin VARCHAR(30), work_email VARCHAR(120), home_address VARCHAR(190),
        employer VARCHAR(120), department VARCHAR(120), job_title VARCHAR(120), bank_name VARCHAR(60), bank_account VARCHAR(60),
        gross_salary DECIMAL(14,2), net_salary DECIMAL(14,2), loan_limit DECIMAL(14,2) NULL) ENGINE=InnoDB',
    'CREATE TABLE startups (id INT AUTO_INCREMENT PRIMARY KEY, startup_id INT, company_name VARCHAR(120), ceo_name VARCHAR(120), email VARCHAR(120),
        phone VARCHAR(40), company_location VARCHAR(120), status VARCHAR(20)) ENGINE=InnoDB',
    'CREATE TABLE loan (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT, amount DECIMAL(14,2),
        principal_balance DECIMAL(14,2), interest DECIMAL(14,2), interest_balance DECIMAL(14,2), interest_rate DECIMAL(8,3), outstanding_balance DECIMAL(14,2),
        loan_balance DECIMAL(14,2), loan_period INT, loan_method VARCHAR(30), phone VARCHAR(30), bank_name VARCHAR(60), bank_account VARCHAR(60),
        sur_charge DECIMAL(15,2) NOT NULL DEFAULT 0, assigned_officer_id INT NULL, officer_response TEXT NULL, info_request_details TEXT NULL,
        disbursed_at DATETIME NULL, due_date DATETIME, datetime DATETIME DEFAULT CURRENT_TIMESTAMP, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME, status VARCHAR(30)) ENGINE=InnoDB',
    'CREATE TABLE loan_topup_requests (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, client_id INT, client_type VARCHAR(20), amount DECIMAL(14,2),
        loan_period INT, proposed_interest_rate DECIMAL(8,3), proposed_interest_amount DECIMAL(14,2), requested_by INT, status VARCHAR(20),
        assigned_officer_id INT NULL, info_request_details TEXT NULL, officer_response TEXT NULL, request_notes TEXT NULL, created_at DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE topup_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, topup_id INT, actor_id INT, actor_role INT, action VARCHAR(50),
        comments TEXT, reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, user_id INT NULL, amount DECIMAL(14,2), status VARCHAR(20), datetime DATETIME NULL) ENGINE=InnoDB',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, title VARCHAR(200), message TEXT, type VARCHAR(40),
        status VARCHAR(20), created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB',
    'CREATE TABLE loan_audit_trail (id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT, actor_id INT, actor_role INT, action VARCHAR(50), comments TEXT,
        reason TEXT, old_status VARCHAR(30), new_status VARCHAR(30), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'CREATE TABLE loan_messages (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, loan_id INT, sender_name VARCHAR(100), message_type VARCHAR(40),
        message TEXT, is_read INT, created_at DATETIME) ENGINE=InnoDB',
    "INSERT INTO user (id, fname, lname, username, role, email) VALUES
        (1, 'Ada', 'Admin', 'admin', 1, 'admin@example.test'), (3, 'Esther', 'Kayondo', 'esther', 2, 'esther@example.test'),
        (10, 'Cara', 'Client', 'cara', 3, 'cara@example.test'), (11, 'Moses', 'Member', 'moses', 4, 'moses@example.test'),
        (12, 'Nora', 'Namesake', 'nora', 4, 'nora@example.test')",
    "INSERT INTO customers (user_id, phone, nin, loan_limit, business_name) VALUES (10, '0772000111', 'CM90000000000A', 800000, 'Cara Shop')",
    // Nora is also registered as client Cara: same NIN written differently.
    "INSERT INTO members (user_id, phone, nin, loan_limit, employer) VALUES (11, '0701000222', 'CM80000000000B', 1000000, 'School'), (12, '0799000333', 'cm9000 0000 000a', 500000, 'Clinic')",
    "INSERT INTO loan (id, client_id, amount, loan_balance, outstanding_balance, loan_period, due_date, status) VALUES
        (1, 11, 300000, 330000, 330000, 3, NOW() + INTERVAL 2 MONTH, 'OUTSTANDING'), (2, 10, 200000, 210000, 210000, 1, NOW() + INTERVAL 1 MONTH, 'OUTSTANDING')",
] as $sql) {
    $db->query($sql);
}

require dirname(__DIR__) . '/includes/loan_products.php';
loan_products_ensure_schema($db);
$db->query("DELETE FROM loan_products");
$db->query("INSERT INTO loan_products (id, product_code, product_name, loan_period_months, interest_rate, minimum_amount, maximum_amount, client_category, status) VALUES
    (1, 'S1', 'Staff Quick', 3, 5, 0, 0, 'staff', 'active'), (2, 'B1', 'Shop Growth', 2, 10, 0, 5000000, 'business', 'active')");

$failures = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failures;
    $failures += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . substr((string)json_encode($got, JSON_INVALID_UTF8_SUBSTITUTE), 0, 900)) . "\n";
}

function signIn(int $id, int $role, string $name): string
{
    $sid = 'test' . $id . bin2hex(random_bytes(8));
    session_id($sid);
    session_start();
    $_SESSION = ['logged_in' => $id, 'user_id' => $id, 'role' => (string)$role, 'fname' => $name, 'lname' => 'T', 'email' => 'x@example.test'];
    session_write_close();
    return $sid;
}

function http(string $sid, string $path, ?array $post = null): string
{
    global $base;
    return (string)file_get_contents($base . $path, false, stream_context_create(['http' => [
        'method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'timeout' => 90,
        'header' => "Cookie: PHPSESSID={$sid}\r\n" . ($post === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\n"),
        'content' => $post === null ? '' : http_build_query($post),
    ]]));
}
$one = static fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$loans = static fn(): int => (int)$one('SELECT COUNT(*) FROM loan');

$business = ['business_name' => 'Moses Boutique', 'business_type' => 'Retail shop', 'business_location' => 'Nakawa', 'business_period' => '1 - 2 years',
    'business_sales_last' => '500,000 - 1M', 'business_sales_prev' => '500,000 - 1M'];
$request = ['amount' => 400000, 'loan_method' => 'Mobile Money', 'phone' => '0701000222', 'loan_reason' => 'Stock', 'expected_impact' => 'More sales', 'has_existing_loans' => 'no'];

// Both before any output: PHP cannot start a session afterwards.
$moses = signIn(11, 4, 'Moses');
$admin = signIn(1, 1, 'Ada');
ob_end_flush();

echo "Staff application\n";
$page = http($moses, '/staff/requesting_loan.php');
check('page opens with a salary loan already running', str_contains($page, 'loanRequestForm') && !preg_match('/Fatal error|Warning:/', $page), strip_tags(substr($page, -900)));
check('only the business loan is offered', str_contains($page, '<option value="business" selected>') && !str_contains($page, '<option value="salary"'));
check('only business products are offered', str_contains($page, 'Shop Growth') && !str_contains($page, 'Staff Quick'));
http($moses, '/staff/requested_loan.php', $request + ['loan_purpose' => 'salary', 'product_id' => 1]);
check('a second salary loan is refused', $loans() === 2);
http($moses, '/staff/requested_loan.php', $request + ['loan_purpose' => 'business', 'product_id' => 2]);
check('a business loan needs the business details', $loans() === 2);
http($moses, '/staff/requested_loan.php', ['loan_purpose' => 'business', 'product_id' => 1] + $request + $business);
check('a business loan cannot use a staff product', $loans() === 2);
http($moses, '/staff/requested_loan.php', ['loan_purpose' => 'business', 'product_id' => 2, 'amount' => 5000001] + $request + $business);
check('a business loan over the product maximum is refused', $loans() === 2);
// 4,000,000 is over both the salary limit (1,000,000) and what the sales suggest; no salary at all must not matter either.
$db->query('UPDATE members SET loan_limit = 0 WHERE user_id = 11');
http($moses, '/staff/requested_loan.php', ['loan_purpose' => 'business', 'product_id' => 2, 'amount' => 4000000] + $request + $business);
$db->query('UPDATE members SET loan_limit = 1000000 WHERE user_id = 11');
$b = $db->query("SELECT * FROM loan WHERE loan_purpose = 'business'")->fetch_assoc();
check('the business loan is saved next to the salary loan', $loans() === 3 && $b && $b['client_type'] === 'member' && (int)$b['client_id'] === 11
    && $b['status'] === 'PENDING' && (int)$b['loan_product_id'] === 2 && (float)$b['amount'] === 4000000.0
    && (float)$b['system_amount'] >= 750000 && (float)$b['system_amount'] < 4000000, $b);
$bId = (int)($b['id'] ?? 0);
http($moses, '/staff/requested_loan.php', ['loan_purpose' => 'business', 'product_id' => 2] + $request + $business);
check('a second business loan is refused', $loans() === 3);
check('with both open, the form is closed', !str_contains(http($moses, '/staff/requesting_loan.php'), 'id="loanRequestForm"'));

echo "Editing the pending business loan\n";
$r = json_decode(http($moses, '/staff/ajax_update_pending_loan.php', ['loan_id' => $bId, 'amount' => 500000, 'product_id' => 1]), true);
check('it cannot move to a staff product', ($r['success'] ?? null) === false, $r);
$r = json_decode(http($moses, '/staff/ajax_update_pending_loan.php', ['loan_id' => $bId, 'amount' => 5000001, 'product_id' => 2]), true);
check('it cannot go over the product maximum', ($r['success'] ?? null) === false, $r);
$r = json_decode(http($moses, '/staff/ajax_update_pending_loan.php', ['loan_id' => $bId, 'amount' => 4500000, 'product_id' => 2]), true);
check('it can go over the salary limit', ($r['success'] ?? null) === true, $r);
$r = json_decode(http($moses, '/staff/ajax_update_pending_loan.php', ['loan_id' => $bId, 'amount' => 500000, 'product_id' => 2]), true);
check('the amount can change', ($r['success'] ?? null) === true && (float)$one("SELECT amount FROM loan WHERE id = {$bId}") === 500000.0, $r);
foreach (['pending_loans', 'loans', 'dashboard', 'loan_calculator', 'repayment_schedule', "view_loan.php?id={$bId}"] as $p) {
    $page = http($moses, '/staff/' . (str_contains($p, '.php') ? $p : $p . '.php'));
    check("staff page {$p} opens", strlen($page) > 2000 && !str_contains($page, '<title>Sign in') && !preg_match('/(Fatal error|Warning|Deprecated)<?\/?b?>?:/', $page), strip_tags(substr($page, -500)));
}

echo "Loan page is private\n";
check('own loan opens', str_contains(http($moses, "/staff/view_loan.php?id={$bId}"), "LOAN-{$bId}"));
foreach (['/staff/view_loan.php?id=2', '/staff/view_loan.php?id=2&user_id=10'] as $p) {
    $page = http($moses, $p);
    check("another person's loan does not open ({$p})", str_contains($page, 'Loan record not found') && !str_contains($page, '210,000'));
}
$page = http($moses, "/staff/view_loan.php?id={$bId}&user_id=12");
check('user_id in the address cannot show another person', str_contains($page, 'Moses') && !str_contains($page, 'Nora'));
$db->query("INSERT INTO loan (id, client_id, client_type, amount, status) VALUES (900, 11, 'startup', 123456, 'OUTSTANDING')");
check('a startup loan with the same number does not open', str_contains(http($moses, '/staff/view_loan.php?id=900'), 'Loan record not found'));
$db->query('DELETE FROM loan WHERE id = 900');

echo "Admin\n";
$page = http($admin, '/admin/pending_loans.php');
check('review page shows the staff business loan', str_contains($page, 'Member - business') && str_contains($page, 'Moses Boutique'), strip_tags(substr($page, -900)));
check('and the salary loan the same person has', str_contains($page, 'Has another open loan') && str_contains($page, '#1 (salary loan, outstanding, balance UGX 330,000)'));
$page = http($admin, "/admin/view_loan.php?id={$bId}");
check('loan page shows both', str_contains($page, 'Other open loans of this person') && str_contains($page, 'Moses Boutique'), strip_tags(substr($page, 0, 900)));
foreach (['loans', 'outstanding', 'all_loans_report'] as $p) {
    $page = http($admin, "/admin/{$p}.php");
    check("admin page {$p} opens", strlen($page) > 2000 && !str_contains($page, '<title>Sign in') && !preg_match('/Fatal error|SQL Prepare|Warning<\/b>/', $page), strip_tags(substr($page, -500)));
}

$form = http($admin, '/admin/ajax/add_loan_form.php');
check('New Loan lists staff once per kind', str_contains($form, 'value="member:12:salary"') && str_contains($form, 'value="member:12:business"')
    && !str_contains($form, 'value="member:11:'), strip_tags(substr($form, 0, 900)));
check('New Loan warns about a loan on another account with the same NIN',
    str_contains($form, '#2 (client loan, outstanding, balance UGX 210,000, on another account with the same NIN or phone)'));
$new = ['client_type' => 'member', 'client_id' => 12, 'amount' => 700000, 'notes' => 'Stock', 'expected_impact' => 'Growth', 'has_existing_loans' => 'no', 'loan_type' => 'standard'];
$r = json_decode(http($admin, '/admin/includes/process-new-loan.php', $new + ['loan_purpose' => 'salary', 'product_id' => 1]), true);
check('admin adds a salary loan', ($r['success'] ?? null) === true, $r);
$r = json_decode(http($admin, '/admin/includes/process-new-loan.php', $new + ['loan_purpose' => 'business', 'product_id' => 2]), true);
check('admin business loan needs the business details', ($r['success'] ?? null) === false, $r);
$r = json_decode(http($admin, '/admin/includes/process-new-loan.php', $new + ['loan_purpose' => 'business', 'product_id' => 2] + $business), true);
check('admin adds a business loan beside it', ($r['success'] ?? null) === true, $r);
$r = json_decode(http($admin, '/admin/includes/process-new-loan.php', $new + ['loan_purpose' => 'business', 'product_id' => 2] + $business), true);
check('but not a second one', ($r['success'] ?? null) === false && str_contains($r['message'] ?? '', 'already has'), $r);

echo "Limits and products\n";
require dirname(__DIR__) . '/includes/loan_edit.php';
require_once dirname(__DIR__) . '/includes/staff_business_loans.php';
$b = $db->query("SELECT * FROM loan WHERE id = {$bId}")->fetch_assoc();
$s = $db->query('SELECT * FROM loan WHERE id = 1')->fetch_assoc();
check('admin edit offers the right products', loan_edit_category($db, $b) === 'business' && loan_edit_category($db, $s) === 'staff');
check('each loan has its own limit', staff_loan_limit($db, 11, $s) === 1000000.0 && staff_loan_limit($db, 11, $b) === 5000000.0, staff_loan_limit($db, 11, $b));
$db->query("UPDATE loan SET status = 'OUTSTANDING', loan_balance = 550000 WHERE id = {$bId}");
http($admin, '/admin/includes/process-loan-topup.php', ['loan_id' => $bId, 'user_id' => 11, 'client_type' => 'member', 'loan_period' => 1, 'amount' => 50000000, 'notes' => 'x']);
check('a top-up over the product maximum is refused', (int)$one('SELECT COUNT(*) FROM loan_topup_requests') === 0);
http($admin, '/admin/includes/process-loan-topup.php', ['loan_id' => $bId, 'user_id' => 11, 'client_type' => 'member', 'loan_period' => 1, 'amount' => 2000000, 'notes' => 'x']);
check('a top-up within it, over the salary limit, is accepted', (int)$one('SELECT COUNT(*) FROM loan_topup_requests') === 1);
require_once dirname(__DIR__) . '/includes/loan_disbursement.php';
$topup = $db->query('SELECT * FROM loan_topup_requests')->fetch_assoc();
check('and can be paid out', loan_topup_disburse_problem($db, $topup) === '', loan_topup_disburse_problem($db, $topup));
$page = http($admin, "/admin/staff_loan_topup.php?id=11&loan={$bId}");
check('the old top-up page shows the product maximum', str_contains($page, '5,000,000'), strip_tags(substr($page, -900)));
$old = ['user_id' => 11, 'loan_id' => $bId, 'loan_period' => 1, 'interest' => 10];
http($admin, '/admin/process_staff_topup.php', ['amount' => 4500000] + $old);
check('the old top-up refuses over the product maximum', (float)$one("SELECT loan_balance FROM loan WHERE id = {$bId}") === 550000.0);
$page = http($admin, '/admin/process_staff_topup.php', ['amount' => 1500000] + $old);
check('the old top-up allows over the salary limit, on the chosen loan only', (float)$one("SELECT loan_balance FROM loan WHERE id = {$bId}") === 2200000.0
    && (float)$one('SELECT loan_balance FROM loan WHERE id = 1') === 330000.0, strip_tags($page));
$db->query("UPDATE loan SET status = 'CLEARED', loan_balance = 0 WHERE id = 1");
check('clearing the salary loan frees only that kind', staff_open_loan($db, 11, 'salary') === null && (int)(staff_open_loan($db, 11, 'business')['id'] ?? 0) === $bId);

$db->query("UPDATE loan SET status = 'CLEARED' WHERE client_id = 11");
$form = http($admin, '/admin/ajax/add_loan_form.php');
check('New Loan lists the staff member for both kinds again, with their business filled in', str_contains($form, 'value="member:11:salary"')
    && str_contains($form, 'value="member:11:business"') && str_contains($form, 'Moses Boutique') && str_contains($form, '</form>'), strip_tags(substr($form, 0, 600)));

echo "The app\n";
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/jwt.php';
$token = static fn(int $id, int $role): string => createJWT(['sub' => $id, 'role' => $role, 'iat' => time(), 'exp' => time() + 600]);
$api = static function (int $id, int $role, string $action, array $body = []) use ($base, $token): array {
    $raw = (string)file_get_contents($base . '/api.php', false, stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 90,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$token($id, $role)}\r\n",
        'content' => json_encode(['action' => $action] + $body),
    ]]));
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return ['code' => (int)($m[1] ?? 0)] + (json_decode($raw, true) ?? ['raw' => $raw]);
};
$app = static fn(string $action, array $body = []): array => $api(11, 4, $action, $body);
$db->query('DELETE FROM loan WHERE client_id = 11');

$r = $app('get_client');
check('a staff member has a profile in the app', $r['code'] === 200 && $r['data']['account_type'] === 'staff' && $r['data']['fname'] === 'Moses'
    && $r['data']['nin'] === 'CM80000000000B' && $r['data']['can_apply'] === true && $r['data']['open_loans'] === 0 && !isset($r['data']['loan_limit']), $r);
$r = $app('get_loan_terms');
$kinds = array_column($r['data']['staff']['kinds'] ?? [], null, 'purpose');
check('the app gets both kinds with their products and limits', array_keys($kinds) === ['salary', 'business']
    && array_column($kinds['salary']['products'], 'name') === ['Staff Quick'] && array_column($kinds['business']['products'], 'name') === ['Shop Growth']
    && $kinds['salary']['open'] && $kinds['business']['open'] && (float)$kinds['salary']['limit'] === 1000000.0 && (float)$kinds['business']['limit'] === 0.0
    && (float)$kinds['business']['products'][0]['maximum_amount'] === 5000000.0
    && $r['data']['staff']['business']['business_name'] === 'Moses Boutique' && $r['data']['staff']['phone'] === '0701000222', $r);

$salary = ['loan_purpose' => 'salary', 'product_id' => 1] + $request;
$n = $loans();
$old = $salary;
unset($old['loan_purpose']);
$r = $app('request_loan', $old);
check('an older app version is told to update', $r['code'] === 422 && str_contains($r['message'], 'update the app'), $r);
$r = $app('request_loan', ['amount' => 1000001] + $salary);
check('over the salary limit is refused', $r['code'] === 422 && $r['message'] === 'The most you can request for a salary loan is UGX 1,000,000.', $r);
$r = $app('request_loan', ['product_id' => 2] + $salary);
check('a salary loan cannot use a business product', $r['code'] === 422, $r);
$r = $app('request_loan', ['loan_method' => 'Bank Transfer'] + $salary);
check('a bank payout needs the account', $r['code'] === 422 && str_contains($r['message'], 'bank'), $r);
$r = $app('request_loan', ['loan_purpose' => 'business', 'product_id' => 2, 'business_name' => ''] + $request + $business);
check('a business loan needs the business', $r['code'] === 422 && str_contains($r['message'], 'Business name'), $r);
check('nothing was saved for those', $loans() === $n);

$r = $app('request_loan', $salary);
$sId = (int)($r['data']['loan_id'] ?? 0);
$row = $db->query("SELECT * FROM loan WHERE id = {$sId}")->fetch_assoc();
check('a salary loan is sent', $r['code'] === 200 && $row && $row['client_type'] === 'member' && $row['loan_purpose'] === 'salary' && (int)$row['loan_product_id'] === 1
    && $row['status'] === 'PENDING' && $row['phone'] === '0701000222' && $row['has_existing_loans'] === 'no', $r + ['row' => $row]);
$r = $app('request_loan', $salary);
check('a second one is refused', $r['code'] === 422 && str_contains($r['message'], 'uncleared salary loan'), $r);
$db->query("UPDATE loan SET status = 'OUTSTANDING', due_date = NOW() + INTERVAL 80 DAY WHERE id = {$sId}");
$r = $app('request_loan', ['loan_purpose' => 'business', 'product_id' => 2, 'amount' => 3000000] + $request + $business);
$bId = (int)($r['data']['loan_id'] ?? 0);
check('a business loan is sent as well', $r['code'] === 200 && $one("SELECT CONCAT(client_type, ' ', loan_purpose) FROM loan WHERE id = {$bId}") === 'member business', $r);

$db->query("INSERT INTO loan (id, client_id, client_type, amount, loan_balance, status, due_date) VALUES (900, 11, 'startup', 123456, 123456, 'OUTSTANDING', NOW())");
$r = $app('get_client');
check('home shows the loan to repay, not the application', (int)$r['data']['loan_id'] === $sId && $r['data']['loan_kind'] === 'Salary loan'
    && $r['data']['can_apply'] === false && $r['data']['open_loans'] === 2, $r);
$r = $app('get_loans');
check('both loans are listed with their kind, and no one else\'s', array_column($r['loans'], 'loan_kind', 'loan_id') == [$sId => 'Salary loan', $bId => 'Business loan'], $r);
$db->query('DELETE FROM loan WHERE id = 900');
$r = $app('get_loan_terms');
check('neither kind can be applied for now', array_column($r['data']['staff']['kinds'], 'open') === [false, false], $r);

$r = $api(1, 1, 'bo_pending_loans');
$l = array_column($r['data']['loans'] ?? [], null, 'id')[$bId] ?? [];
check('the admin app shows the business, its limit and the other open loan', ($l['client_type'] ?? '') === 'member' && $l['loan_purpose'] === 'business'
    && array_column($l['business'], 'value', 'label')['Business name'] === 'Moses Boutique' && (float)$l['loan_limit'] === 5000000.0 && $l['makes_offer'] === false
    && str_contains($l['other_open_loans'], "#{$sId} (salary loan"), $l ?: $r);
check('a client still gets the client products', array_column($api(10, 3, 'get_loan_terms')['data']['products'] ?? [], 'name') === ['Shop Growth']
    && !isset($api(10, 3, 'get_loan_terms')['data']['staff']));

echo $failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

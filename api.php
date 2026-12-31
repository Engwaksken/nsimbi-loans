<?php
declare(strict_types=1);

/**
 * Mobile API endpoint.
 *
 * Database credentials are loaded from a `.env` file in the same directory as
 * this script (DB_HOST, DB_PORT, DB_USER, DB_PASS, DB_NAME), matching the rest
 * of the application. Host-provided environment variables take precedence.
 */

// -- Load .env ---------------------------------------------------------------
$envFile = __DIR__ . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile) && is_readable($envFile)) {
    $envLines = file($envFile, FILE_IGNORE_NEW_LINES);
    if (is_array($envLines)) {
        foreach ($envLines as $index => $line) {
            if ($index === 0) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = array_map('trim', explode('=', $line, 2));
            if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', $name) || getenv($name) !== false) {
                continue;
            }
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

// -- Database configuration (from .env) --------------------------------------
$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbUser = getenv('DB_USER') ?: '';
$dbPassValue = getenv('DB_PASS');
$dbPass = $dbPassValue !== false ? (string)$dbPassValue : (string)(getenv('DB_PASSWORD') ?: '');
$dbName = getenv('DB_NAME') ?: '';
$dbPort = (int)(getenv('DB_PORT') ?: 3306);

require "config.php";
require "jwt.php";
require_once __DIR__ . '/includes/loan_workflow.php';
require_once __DIR__ . '/includes/auth_lookup.php';
require_once __DIR__ . '/includes/loan_assessment.php';
require_once __DIR__ . '/includes/loan_offers.php';
require_once __DIR__ . '/includes/loan_products.php';
require_once __DIR__ . '/includes/staff_business_loans.php';
require_once __DIR__ . '/includes/payment_slips.php';
require_once __DIR__ . '/includes/loan_repayments.php';
require_once __DIR__ . '/includes/client_notices.php';
require_once __DIR__ . '/includes/private_uploads.php';

header("Content-Type: application/json; charset=utf-8");

if ($dbUser === '' || $dbName === '') {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Database configuration is missing (DB_USER/DB_NAME) in .env"
    ]);
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $conn->set_charset("utf8mb4");
} catch (Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Database connection failed. Check the .env database settings."
    ]);
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Database connection not found"
    ]);
    exit;
}


/** @param bool $keepText send text that looks like a number as text (JSON_NUMERIC_CHECK is what older app versions expect) */
function respond(array $data, int $code = 200, bool $keepText = false): void
{
    http_response_code($code);

    
    if (!array_key_exists("success", $data)) {
        $status = strtolower((string)($data["status"] ?? ""));
        $data["success"] = ($status === "success" || ($code >= 200 && $code < 300 && $status !== "error"));
    }

    if (!array_key_exists("status", $data)) {
        $data["status"] = !empty($data["success"]) ? "success" : "error";
    }

    echo json_encode($data, JSON_UNESCAPED_UNICODE | ($keepText ? 0 : JSON_NUMERIC_CHECK));
    exit;
}


function clean(mixed $value): string
{
    if (is_array($value) || is_object($value)) {
        return "";
    }

    return trim((string)$value);
}


$rawInput = file_get_contents("php://input");
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    $input = $_POST;
}

$action = clean($input["action"] ?? $_POST["action"] ?? $_GET["action"] ?? "");

function moneyValue(mixed $value): float
{
    $raw = clean($value);

    if ($raw === "") {
        return 0.0;
    }

    $normalized = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, "UTF-8");
    $normalized = str_replace(["UGX", "Ugx", "ugx", "/=", "SHS", "Shs", "shs"], "", $normalized);
    $normalized = str_replace(["\u{2014}", "\u{2013}", "-"], "-", $normalized);
    $normalized = preg_replace("/\s+/", " ", trim($normalized));

    $key = strtolower($normalized);
    $key = str_replace(",", "", $key);

    $known = [
        "10000 - 50000"     => 30000,
        "10 000 - 50 000"   => 30000,
        "50000 - 100000"    => 75000,
        "50 000 - 100 000"  => 75000,
        "100000 - 500000"   => 300000,
        "100 000 - 500 000" => 300000,
        "500000 - 1m"       => 750000,
        "500 000 - 1m"      => 750000,
        "1 - 2m"            => 1500000,
        "1m - 2m"           => 1500000,
        "1 m - 2 m"         => 1500000,
        "above 2m"          => 2000000,
        "over 2m"           => 2000000,
    ];

    if (isset($known[$key])) {
        return (float)$known[$key];
    }

    if (str_contains($key, "-")) {
        [$leftRaw, $rightRaw] = array_map("trim", explode("-", $key, 2));

        $rightHasMillion = preg_match("/(?:m|million)$/i", str_replace(" ", "", $rightRaw)) === 1;
        $leftHasMillion = preg_match("/(?:m|million)$/i", str_replace(" ", "", $leftRaw)) === 1;

        $left = parseMoneyPart($leftRaw, $rightHasMillion && !$leftHasMillion);
        $right = parseMoneyPart($rightRaw, false);

        if ($left > 0 && $right > 0) {
            return round(($left + $right) / 2);
        }

        if ($left > 0) {
            return $left;
        }

        if ($right > 0) {
            return $right;
        }
    }

    return parseMoneyPart($key, false);
}


function parseMoneyPart(string $part, bool $forceMillion = false): float
{
    $part = strtolower(trim($part));
    $part = str_replace(",", "", $part);
    $part = preg_replace("/\s+/", "", $part);

    if ($part === "") {
        return 0.0;
    }

    $part = preg_replace("/^(above|over)/", "", $part);
    $part = trim($part);

    if (preg_match("/^([0-9]+(?:\.[0-9]+)?)(m|million)$/", $part, $m)) {
        return (float)$m[1] * 1000000;
    }

    // "20k" / "20thousand" (spaces are already removed above)
    if (preg_match("/^([0-9]+(?:\.[0-9]+)?)(k|thousand)$/", $part, $m)) {
        return (float)$m[1] * 1000;
    }

    if (preg_match("/^([0-9]+(?:\.[0-9]+)?)$/", $part, $m)) {
        $number = (float)$m[1];
        return $forceMillion ? ($number * 1000000) : $number;
    }

    $digits = preg_replace("/[^0-9.]/", "", $part);

    if ($digits === "" || !is_numeric($digits)) {
        return 0.0;
    }

    return (float)$digits;
}


/**
 * The app shows dates of birth as DD-MM-YYYY (older versions sent DD/MM/YYYY
 * or YYYY-MM-DD). Store them as YYYY-MM-DD; anything else is kept as typed.
 */
function normalizeDob(string $dob): string
{
    if (preg_match('~^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$~', $dob, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    if (preg_match('~^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$~', $dob, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
    }
    return $dob;
}


function businessScore(string $businessType): int
{
    $businessType = trim($businessType);

    $scores = [
        "Beauty salon"             => 6,
        "Beauty Salon"             => 6,
        "Education"                => 8,
        "Electronics"              => 4,
        "Farming"                  => 5,
        "Healthcare"               => 9,
        "HealthCare"               => 9,
        "Market stall"             => 8,
        "Market Stall"             => 8,
        "Poultry keeping"          => 4,
        "Poultry Farming"          => 4,
        "Restaurant"               => 7,
        "Retail shop"              => 6,
        "Retail Shop"              => 6,
        "Sell second hand clothes" => 4,
        "Tailoring"                => 7,
        "Transportation"           => 5,
        "Other"                    => 3,
        "other"                    => 3,
    ];

    return $scores[$businessType] ?? 3;
}


function formatDateOnly(?string $value): string
{
    $value = clean($value);

    if ($value === "" || $value === "0000-00-00" || $value === "0000-00-00 00:00:00") {
        return "";
    }

    $ts = strtotime($value);

    if ($ts === false) {
        return $value;
    }

    return date("Y-m-d", $ts);
}

function saveBase64Image(string $base64, string $field, string $uploadDir = "uploads/"): string
{
    if ($base64 === "") {
        return "";
    }

    if (str_contains($base64, ",")) {
        [, $base64] = explode(",", $base64, 2);
    }

    $decoded = base64_decode($base64, true);

    if ($decoded === false) {
        respond(["status" => "error", "message" => "Invalid image data for {$field}"], 422);
    }

    $info = getimagesizefromstring($decoded);

    if ($info === false) {
        respond(["status" => "error", "message" => "Invalid image file for {$field}"], 422);
    }

    $ext = match ($info["mime"] ?? "") {
        "image/png"  => ".png",
        "image/gif"  => ".gif",
        "image/webp" => ".webp",
        default      => ".jpg",
    };

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        respond(["status" => "error", "message" => "Upload folder could not be created"], 500);
    }

    $filename = rtrim($uploadDir, "/") . "/" . date("YmdHis") . "_" . bin2hex(random_bytes(5)) . "_{$field}{$ext}";

    if (!file_put_contents($filename, $decoded)) {
        respond(["status" => "error", "message" => "Failed to save {$field}"], 500);
    }

    return $filename;
}


/** Roles that use the client (borrower) actions: 3 client, 4 staff borrower. */
const API_CLIENT_ROLES = [3, 4];
/** Roles that use the field-staff actions: 2 loan officer. */
const API_OFFICER_ROLES = [2];

/**
 * Checks the bearer token and returns its payload. The account must still
 * exist and be active, and its current role (read from the database, not the
 * token) must be one of $roles, so a token for one audience cannot be used on
 * another audience's actions. "sub" is the only identity actions may use.
 */
function requireAuth(array $roles = API_CLIENT_ROLES): array
{
    global $conn;

    $headers = function_exists("getallheaders") ? getallheaders() : [];
    $authHeader = $headers["Authorization"] ?? $headers["authorization"] ?? (string)($_SERVER["HTTP_AUTHORIZATION"] ?? "");

    if ($authHeader === "") {
        respond(["status" => "error", "message" => "Unauthorized"], 401);
    }

    $token = trim(preg_replace("/^Bearer\s+/i", "", $authHeader));
    $data = verifyJWT($token);

    if (!$data || (int)($data["sub"] ?? 0) <= 0) {
        respond(["status" => "error", "message" => "Invalid or expired token"], 401);
    }

    $userId = (int)$data["sub"];
    $stmt = $conn->prepare("SELECT role, status FROM user WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        respond(["status" => "error", "message" => "Invalid or expired token"], 401);
    }
    if ((int)$row["status"] !== 1) {
        respond(["status" => "error", "message" => "Your account is not active. Please contact the office."], 403);
    }

    $data["sub"] = $userId;
    $data["role"] = (int)$row["role"];
    if (!in_array($data["role"], $roles, true)) {
        respond(["status" => "error", "message" => "This account cannot use this feature."], 403);
    }

    return $data;
}

function login(mysqli $conn, array $input): void
{
    // Accepts email, username or (clients) phone number, same as the website.
    // The field is still called "username" for older app versions.
    $identifier = clean($input["username"] ?? $input["login"] ?? "");
    $password = (string)($input["password"] ?? "");

    if ($identifier === "" || trim($password) === "") {
        respond(["status" => "error", "message" => "Enter your email, phone number or username, and your password"], 422);
    }

    try {
        $attempt = auth_attempt($conn, $identifier, $password);
    } catch (Throwable $e) {
        error_log("API login lookup failed: " . $e->getMessage());
        respond(["status" => "error", "message" => "Login is temporarily unavailable. Please try again."], 500);
    }

    if ($attempt["result"] === "inactive") {
        respond(["status" => "error", "message" => "Your account is not active. Please contact the office."], 403);
    }
    if ($attempt["result"] === "ambiguous") {
        respond(["status" => "error", "message" => "More than one account uses these details. Please sign in with your email or username."], 409);
    }
    if ($attempt["result"] !== "ok") {
        respond(["status" => "error", "message" => "Invalid login details or password"], 401);
    }

    $user = $attempt["user"];
    $id = (int)$user["id"];
    $role = (int)$user["role"];

    $payload = [
        "sub"  => $id,
        "role" => $role,
        "iat"  => time(),
        "exp"  => time() + JWT_EXPIRE,
    ];

    respond([
        "status" => "success",
        "message" => "Login successful",
        "token"  => createJWT($payload),
        "user"   => [
            "id" => $id,
            "role" => $role,
            "username" => (string)($user["username"] ?? ""),
            "email" => (string)($user["email"] ?? ""),
            "fname" => (string)($user["fname"] ?? ""),
            "lname" => (string)($user["lname"] ?? ""),
            // Which app experience this account gets (outreach_api.php).
            "audience" => api_audience($role),
        ],
    ]);
}

/**
 * Register client.
 */
/**
 * The choices on the app's sign-up form, so the app offers exactly what the
 * server and the loan assessment understand. Public: holds no personal data.
 */
function registerOptions(): void
{
    require_once __DIR__ . '/includes/districts.php';
    require_once __DIR__ . '/includes/startup_applications.php'; // PASSWORD_MIN_LENGTH
    // The same lists as the existing Android app's sign-up.
    $ranges = ["10,000 – 50,000", "50,000 – 100,000", "100,000 – 500,000", "500,000 – 1M", "1 – 2M", "Above 2M"];
    respond([
        "status" => "success",
        "data" => [
            "genders" => ["Female", "Male"],
            "business_types" => ["Restaurant", "Market Stall", "Poultry Farming", "Retail Shop", "Tailoring", "Beauty Salon", "Electronics", "Transportation", "Education", "HealthCare", "Farming", "Other"],
            "business_periods" => ["1 – 6 Months", "6 – 12 Months", "1 – 6 Years", "6 – 12 Years", "Above 12 Years"],
            "revenue_ranges" => $ranges,
            "districts" => UGANDA_DISTRICTS,
            "password_min_length" => PASSWORD_MIN_LENGTH,
            "min_age" => 18,
            "max_age" => 100,
        ],
    ]);
}

/**
 * Sign-up attempts allowed: per phone number a day, and per IP address an
 * hour (kept loose: many mobile users share one carrier address). Override
 * with SIGNUP_LIMIT_PER_PHONE_DAY / SIGNUP_LIMIT_PER_IP_HOUR in .env.
 */
function signupLimit(mysqli $conn, string $phoneKey): void
{
    $perPhone = (int)(getenv("SIGNUP_LIMIT_PER_PHONE_DAY") ?: 3);
    $perIp = (int)(getenv("SIGNUP_LIMIT_PER_IP_HOUR") ?: 30);
    $ip = substr((string)($_SERVER["REMOTE_ADDR"] ?? ""), 0, 45);

    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS signup_attempts (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                phone_key VARCHAR(20) NOT NULL,
                ip VARCHAR(45) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_signup_attempts_phone (phone_key, created_at),
                KEY idx_signup_attempts_ip (ip, created_at),
                KEY idx_signup_attempts_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $conn->query("DELETE FROM signup_attempts WHERE created_at < NOW() - INTERVAL 2 DAY");

        $stmt = $conn->prepare("
            SELECT
                SUM(phone_key = ? AND created_at > NOW() - INTERVAL 1 DAY) AS by_phone,
                SUM(ip = ? AND created_at > NOW() - INTERVAL 1 HOUR) AS by_ip
            FROM signup_attempts
            WHERE (phone_key = ? OR ip = ?) AND created_at > NOW() - INTERVAL 1 DAY
        ");
        $stmt->bind_param("ssss", $phoneKey, $ip, $phoneKey, $ip);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
    } catch (Throwable $e) {
        error_log("add_client limit: " . $e->getMessage());
        respond(["status" => "error", "message" => "Registration is temporarily unavailable. Please try again."], 500);
    }

    if ((int)($row["by_phone"] ?? 0) >= $perPhone) {
        $message = "Too many sign-up attempts with this phone number today. Please try again tomorrow or call the office.";
        respond(["status" => "error", "message" => $message, "errors" => ["phone" => $message]], 429);
    }
    if ($ip !== "" && (int)($row["by_ip"] ?? 0) >= $perIp) {
        respond(["status" => "error", "message" => "Too many sign-ups from this network. Please try again in an hour or call the office."], 429);
    }

    $stmt = $conn->prepare("INSERT INTO signup_attempts (phone_key, ip) VALUES (?, ?)");
    $stmt->bind_param("ss", $phoneKey, $ip);
    $stmt->execute();
    $stmt->close();
}

function addClient(mysqli $conn, array $input): void
{
    $fname           = clean($input["fname"] ?? "");
    $lname           = clean($input["lname"] ?? "");
    $username        = clean($input["username"] ?? "");
    $gender          = clean($input["gender"] ?? "");
    $dob             = normalizeDob(clean($input["dob"] ?? ""));
    $phone           = clean($input["phone"] ?? "");
    $email           = clean($input["email"] ?? "");
    $business_name   = clean($input["business_name"] ?? "");
    $business_type   = clean($input["business_type"] ?? "");
    $amount_last_raw = clean($input["amount_last"] ?? "");
    $amount_this_raw = clean($input["amount_this"] ?? "");
    $district        = clean($input["district"] ?? "");
    $location        = clean($input["location"] ?? "");
    $nok_name        = clean($input["nok_name"] ?? "");
    $nok_tel         = clean($input["nok_tel"] ?? "");
    $nok_rel         = clean($input["nok_rel"] ?? "");
    $business_period = clean($input["business_period"] ?? "");
    // NINs are 14 letters and digits; people type them with spaces or in lower case.
    $nin             = strtoupper(preg_replace('/\s+/', '', clean($input["nin"] ?? "")));
    // Not trimmed: sign-in checks the password exactly as typed.
    $password_raw    = is_string($input["password"] ?? null) ? $input["password"] : "";

    $missing = [];
    foreach (["fname" => $fname, "lname" => $lname, "username" => $username, "phone" => $phone, "nin" => $nin] as $field => $value) {
        if ($value === "") {
            $missing[$field] = "This is required.";
        }
    }
    if (trim($password_raw) === "") {
        $missing["password"] = "This is required.";
    }
    if ($missing) {
        respond(["status" => "error", "message" => "Required fields missing", "errors" => $missing], 422);
    }

    require_once __DIR__ . '/includes/startup_applications.php'; // PASSWORD_MIN_LENGTH
    if (strlen($password_raw) < PASSWORD_MIN_LENGTH) {
        $message = "The password must be at least " . PASSWORD_MIN_LENGTH . " characters.";
        respond(["status" => "error", "message" => $message, "errors" => ["password" => $message]], 422);
    }
    if (strlen($password_raw) > 72) {
        $message = "The password must be at most 72 characters.";
        respond(["status" => "error", "message" => $message, "errors" => ["password" => $message]], 422);
    }

    if (!preg_match('/^[A-Z0-9]{14}$/', $nin)) {
        $message = "The NIN must be exactly 14 letters and numbers, as on your National ID.";
        respond(["status" => "error", "message" => $message, "errors" => ["nin" => $message]], 422);
    }

    // Members must be adults; the same 18 to 100 years as the app's date picker.
    if ($dob !== "") {
        $born = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
        $age = $born ? $born->diff(new DateTimeImmutable('today'))->y : -1;
        if (!$born || $born->format('Y-m-d') !== $dob || $born > new DateTimeImmutable('today') || $age < 18 || $age > 100) {
            $message = "Enter a date of birth for someone aged 18 to 100.";
            respond(["status" => "error", "message" => $message, "errors" => ["dob" => $message]], 422);
        }
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(["status" => "error", "message" => "Invalid email address", "errors" => ["email" => "Enter a valid email address, or leave it empty."]], 422);
    }

    if (auth_phone_key($phone) === "") {
        respond(["status" => "error", "message" => "Please enter a valid phone number", "errors" => ["phone" => "Please enter a valid phone number"]], 422);
    }

    signupLimit($conn, auth_phone_key($phone));

    // Same rule as website sign-up: username, email and phone must not already
    // belong to another account, so every identifier signs in to one account.
    try {
        $conflict = auth_identity_conflict($conn, $username, $email, $phone);
    } catch (Throwable $e) {
        error_log("API sign-up duplicate check failed: " . $e->getMessage());
        respond(["status" => "error", "message" => "Registration is temporarily unavailable. Please try again."], 500);
    }
    if ($conflict !== "") {
        respond(["status" => "error", "message" => $conflict], 409);
    }

    $stmt = $conn->prepare("SELECT id FROM customers WHERE nin = ? LIMIT 1");
    if (!$stmt) {
        error_log("addClient NIN check prepare failed: " . $conn->error);
        respond(["status" => "error", "message" => "Something went wrong. Please try again."], 500);
    }
    $stmt->bind_param("s", $nin);
    $stmt->execute();

    if ($stmt->get_result()->num_rows > 0) {
        $stmt->close();
        respond(["status" => "error", "message" => "NIN already exists"], 409);
    }

    $stmt->close();

    $amount_last = moneyValue($amount_last_raw);
    $amount_this = moneyValue($amount_this_raw);

    if ($amount_last_raw !== "" && $amount_last <= 0) {
        respond(["status" => "error", "message" => "Invalid amount_last value"], 422);
    }

    if ($amount_this_raw !== "" && $amount_this <= 0) {
        respond(["status" => "error", "message" => "Invalid amount_this value"], 422);
    }

    // Same loan assessment as the website and admin (includes/loan_assessment.php).
    $assessment = loan_assessment_limit($business_type, $amount_last_raw, $amount_this_raw);
    $credit_score = $assessment["score"];
    $loan_limit = $assessment["limit"];

    // Required: ID front/back, the selfie (image_url) and the two business
    // photos (in front of the business, and inside). The trading licence is
    // optional. Older app versions send no business photos, so those are only
    // required when the app says it collects them (business_photos=1).
    $required = ["id_front", "id_back", "image_url"];
    if (clean($input["business_photos"] ?? "") === "1") {
        $required[] = "business_front";
        $required[] = "business_inside";
    }
    $imageLabels = [
        "id_front" => "National ID (front)",
        "id_back" => "National ID (back)",
        "image_url" => "profile selfie",
        "business_front" => "photo in front of your business",
        "business_inside" => "photo inside your business",
    ];
    $imageFields = ["id_front", "id_back", "image_url", "license", "business_front", "business_inside"];

    // Check every photo before saving any, so a bad one leaves no files behind.
    foreach ($imageFields as $field) {
        $imageData = clean($input[$field] ?? "");
        if ($imageData === "") {
            if (in_array($field, $required, true)) {
                respond(["status" => "error", "message" => "Please add the " . ($imageLabels[$field] ?? $field), "errors" => [$field => "Please add this photo."]], 422);
            }
            continue;
        }
        $raw = str_contains($imageData, ",") ? explode(",", $imageData, 2)[1] : $imageData;
        $decoded = base64_decode($raw, true);
        if ($decoded === false || getimagesizefromstring($decoded) === false) {
            respond(["status" => "error", "message" => "Invalid image file for {$field}", "errors" => [$field => "This photo could not be read. Please take it again."]], 422);
        }
    }

    // The National ID and the selfie go to protected storage; business
    // photos and the licence stay in uploads/ as before.
    $privateFields = ["id_front", "id_back", "image_url"];
    try {
        $privateDir = private_upload_dir_for_api();
    } catch (Throwable $e) {
        error_log("add_client: " . $e->getMessage());
        respond(["status" => "error", "message" => "Registration is temporarily unavailable. Please try again."], 500);
    }
    $imagePaths = [];
    foreach ($imageFields as $field) {
        $imageData = clean($input[$field] ?? "");
        $imagePaths[$field] = $imageData === "" ? "" : saveBase64Image($imageData, $field, in_array($field, $privateFields, true) ? $privateDir : "uploads/");
    }
    loan_offers_ensure_schema($conn);

    $password = password_hash($password_raw, PASSWORD_DEFAULT);

    $conn->begin_transaction();

    try {
        $role = 3;
        $status = 1;
        $active = 1;

        $stmt = $conn->prepare("
            INSERT INTO user
                (fname, lname, username, role, password, email, image_url, datetime, status)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");

        if (!$stmt) {
            throw new Exception("User prepare failed: " . $conn->error);
        }

        $stmt->bind_param(
            "sssisssi",
            $fname,
            $lname,
            $username,
            $role,
            $password,
            $email,
            $imagePaths["image_url"],
            $status
        );

        if (!$stmt->execute()) {
            throw new Exception("User insert failed: " . $stmt->error);
        }

        $user_id = (int)$stmt->insert_id;
        $stmt->close();

        $stmt = $conn->prepare("
            INSERT INTO customers
                (
                    user_id, gender, dob, nin, id_front, id_back, phone, email,
                    district, business_name, business_type, location,
                    amount_last, amount_this, license,
                    nok_name, nok_tel, nok_rel, business_period,
                    loan_limit, password, credit_score, active,
                    stock, stock_inside
                )
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        if (!$stmt) {
            throw new Exception("Customer prepare failed: " . $conn->error);
        }

        $stmt->bind_param(
            "isssssssssssddsssssdsdiss",
            $user_id,
            $gender,
            $dob,
            $nin,
            $imagePaths["id_front"],
            $imagePaths["id_back"],
            $phone,
            $email,
            $district,
            $business_name,
            $business_type,
            $location,
            $amount_last,
            $amount_this,
            $imagePaths["license"],
            $nok_name,
            $nok_tel,
            $nok_rel,
            $business_period,
            $loan_limit,
            $password,
            $credit_score,
            $active,
            $imagePaths["business_front"],
            $imagePaths["business_inside"]
        );

        if (!$stmt->execute()) {
            throw new Exception("Customer insert failed: " . $stmt->error);
        }

        $customer_id = (int)$stmt->insert_id;
        $stmt->close();

        $conn->commit();

        // Score them with the photos and licence just uploaded.
        if ($scored = credit_refresh_new_client($conn, $user_id)) {
            $credit_score = $scored["score"];
            $loan_limit = $scored["has_turnover"] ? $scored["limit"] : $loan_limit;
        }

        // Tell the lead loan officer (Esther Kayondo) after the response is sent.
        require_once __DIR__ . '/includes/loan_notifications.php';
        loan_notify_registration(
            $conn,
            'New client registration - ' . trim($fname . ' ' . $lname),
            'New client registration',
            '<p>A new client registered through the mobile app.</p>',
            [
                'Name'     => trim($fname . ' ' . $lname),
                'Phone'    => $phone,
                'Email'    => $email !== '' ? $email : '-',
                'Business' => trim($business_name . ($business_type !== '' ? ' (' . $business_type . ')' : '')) ?: '-',
                'Location' => trim($location . ($district !== '' ? ', ' . $district : ''), ', ') ?: '-',
            ],
            'Open clients',
            'clients.php',
            [],
            $district,
            $location
        );

        respond([
            "status" => "success",
            "message" => "Client registered successfully",
            "data" => [
                "user_id" => $user_id,
                "customer_id" => $customer_id,
                "username" => $username,
                "amount_last" => $amount_last,
                "amount_this" => $amount_this,
                "credit_score" => $credit_score,
            ],
        ]);
    } catch (Throwable $e) {
        $conn->rollback();

        foreach ($imagePaths as $path) {
            if ($path !== "" && file_exists($path)) {
                @unlink($path);
            }
        }

        error_log("addClient failed: " . $e->getMessage());
        respond([
            "status" => "error",
            "message" => "Registration could not be completed. Please try again.",
        ], 500);
    }
}


function getClient(mysqli $conn, array $user): void
{
    loan_offers_ensure_schema($conn);
    $client_id = (int)$user["sub"];
    $isStaff = apiIsStaffBorrower($conn, $user);

    $borrowers = "customers";
    $ownLoan = "lx.client_id = c.user_id";
    $loanOrder = "
                CASE
                    WHEN UPPER(COALESCE(lx.status, '')) NOT IN ('CLEARED', 'REJECTED', 'DECLINED', 'DELETED')
                         AND COALESCE(lx.loan_balance, 0) > 0 THEN 0
                    ELSE 1
                END,
                COALESCE(lx.due_date, lx.datetime) DESC,
                lx.id DESC";
    if ($isStaff) {
        staff_business_ensure_schema($conn);
        // Staff details live in members; give them the same column names.
        $borrowers = "(
            SELECT user_id, gender, dob, nin, phone, work_email AS email, bank_name, bank_account,
                   business_name, business_type, business_period, 0 AS amount_last, 0 AS amount_this,
                   '' AS district, home_address AS location, '' AS nok_name, '' AS nok_tel, '' AS nok_rel,
                   '' AS id_front, '' AS id_back, '' AS license, '' AS applicant_signature, '' AS stock,
                   loan_limit, 0 AS credit_score, 1 AS active, NULL AS created_at
            FROM members
        )";
        $ownLoan .= " AND " . loan_person_on($conn, "lx");
        // Up to two open loans: show the one to repay first, then an application, then the latest finished one.
        $closed = "UPPER(TRIM(COALESCE(lx.status, ''))) IN ('" . implode("','", STAFF_LOAN_CLOSED_STATUSES) . "')";
        $waiting = "UPPER(TRIM(COALESCE(lx.status, ''))) IN ('PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED')";
        $loanOrder = "
                CASE WHEN {$closed} THEN 2 WHEN {$waiting} THEN 1 ELSE 0 END,
                CASE WHEN {$closed} OR {$waiting} THEN NULL ELSE lx.due_date END,
                lx.id DESC";
    }

    $sql = "
        SELECT
            u.id,
            u.fname,
            u.lname,
            u.username,
            u.email AS user_email,
            u.image_url,

            c.user_id,
            c.gender,
            c.dob,
            c.nin,
            c.phone,
            c.email AS customer_email,
            COALESCE(c.bank_name, '') AS bank_name,
            COALESCE(c.bank_account, '') AS bank_account,
            COALESCE(c.business_name, '') AS business_name,
            COALESCE(c.business_type, '') AS business_type,
            COALESCE(c.business_period, '') AS business_period,
            COALESCE(c.amount_last, 0) AS amount_last,
            COALESCE(c.amount_this, 0) AS amount_this,
            COALESCE(c.district, '') AS district,
            COALESCE(c.location, '') AS location,
            COALESCE(c.nok_name, '') AS nok_name,
            COALESCE(c.nok_tel, '') AS nok_tel,
            COALESCE(c.nok_rel, '') AS nok_rel,
            COALESCE(c.id_front, '') AS id_front,
            COALESCE(c.id_back, '') AS id_back,
            COALESCE(c.license, '') AS license,
            COALESCE(c.applicant_signature, '') AS applicant_signature,
            COALESCE(c.stock, '') AS stock,
            COALESCE(c.loan_limit, 0) AS loan_limit,
            COALESCE(c.credit_score, 0) AS credit_score,
            COALESCE(c.active, 0) AS active,
            c.created_at,

            l.id AS loan_id,
            COALESCE(l.amount, 0) AS loan_amount,
            COALESCE(l.principal_balance, 0) AS principal_balance,
            COALESCE(l.interest_balance, 0) AS interest_balance,
            COALESCE(l.outstanding_balance, 0) AS outstanding_balance,
            COALESCE(l.interest, 0) AS interest,
            COALESCE(l.interest_rate, 0) AS interest_rate,
            COALESCE(l.sur_charge, 0) AS sur_charge,
            COALESCE(l.amount + COALESCE(l.interest, 0) + COALESCE(l.sur_charge, 0), 0) AS approved_amount,
            COALESCE(l.loan_balance, 0) AS loan_balance,

            GREATEST(COALESCE(c.loan_limit, 0) - COALESCE(l.loan_balance, 0), 0) AS available_balance,

            CASE
                WHEN COALESCE(l.installment_amount, 0) > 0 THEN l.installment_amount
                WHEN COALESCE(l.loan_period, 0) > 0
                THEN ROUND((COALESCE(l.amount, 0) + COALESCE(l.interest, 0) + COALESCE(l.sur_charge, 0)) / l.loan_period, 0)
                ELSE 0
            END AS monthly_installment,
            l.loan_product_id,
            l.loan_product_name,
            l.repayment_frequency,
            l.installment_count,
            COALESCE(l.penalty_rate, 0) AS penalty_rate,

            COALESCE(l.loan_period, 0) AS loan_period,
            l.datetime AS loan_start_date,
            l.updated_at AS loan_updated_at,
            l.due_date AS due_date,
            DATE_FORMAT(l.due_date, '%Y-%m-%d') AS due_date_formatted,
            DATE_FORMAT(l.due_date, '%Y-%m-%d') AS next_payment,
            COALESCE(l.loan_method, '') AS loan_method,
            COALESCE(l.bank_name, '') AS loan_bank_name,
            COALESCE(l.bank_account, '') AS loan_bank_account,
            COALESCE(l.phone, '') AS loan_phone,
            COALESCE(l.status, 'NONE') AS db_loan_status,
            COALESCE(l.requested_amount, l.amount, 0) AS requested_amount,
            COALESCE(l.offer_amount, 0) AS offer_amount,
            l.processing_fee AS processing_fee,
            l.net_disbursement AS net_disbursement,
            COALESCE(l.loan_period_unit, 'month') AS loan_period_unit,
            l.offered_at AS offered_at,
            l.loan_purpose,

            CASE
                WHEN l.id IS NULL THEN 'NONE'
                WHEN UPPER(COALESCE(l.status, '')) IN ('PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'REJECTED', 'OFFERED', 'APPROVED', 'DECLINED') THEN UPPER(l.status)
                WHEN UPPER(COALESCE(l.status, '')) = 'CLEARED' THEN 'CLEARED'
                WHEN COALESCE(l.loan_balance, 0) <= 0 THEN 'CLEARED'
                WHEN l.due_date IS NOT NULL AND COALESCE(l.loan_balance, 0) > 0 AND l.due_date < NOW() THEN 'OVERDUE'
                WHEN COALESCE(l.loan_balance, 0) > 0 THEN 'OUTSTANDING'
                ELSE COALESCE(l.status, 'NONE')
            END AS loan_status
        FROM {$borrowers} c
        INNER JOIN user u ON u.id = c.user_id
        LEFT JOIN loan l ON l.id = (
            SELECT lx.id
            FROM loan lx
            WHERE {$ownLoan}
            ORDER BY {$loanOrder}
            LIMIT 1
        )
        WHERE c.user_id = ?
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log("API query prepare failed: " . $conn->error);
        respond(["status" => "error", "message" => "Something went wrong. Please try again."], 500);
    }

    $stmt->bind_param("i", $client_id);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        respond(["status" => "error", "message" => "Client not found"], 404);
    }

    // Staff may hold a salary loan and a business loan at once, so "can_apply"
    // does not follow from the one loan shown here.
    $row["account_type"] = $isStaff ? "staff" : "client";
    if ($isStaff) {
        $open = array_filter(array_map(static fn(string $p): ?array => staff_open_loan($conn, $client_id, $p), array_keys(STAFF_LOAN_PURPOSES)));
        $row["open_loans"] = count($open);
        $row["can_apply"] = count($open) < count(STAFF_LOAN_PURPOSES);
    }
    $row["loan_kind"] = $isStaff && !empty($row["loan_id"]) ? STAFF_LOAN_PURPOSES[staff_loan_purpose($row["loan_purpose"])] : "";

    // The loan limit is for loan officers only; clients never see it.
    unset($row["loan_limit"], $row["available_balance"]);

    $row["email"] = !empty($row["user_email"]) ? $row["user_email"] : ($row["customer_email"] ?? "");
    // Older app versions read credit_score as a whole number and fail on 8.9,
    // so send it rounded; credit_score_exact has the decimal (0-10).
    $row["credit_score_exact"] = round((float)($row["credit_score"] ?? 0), 1);
    $row["credit_score"] = (int)round((float)($row["credit_score"] ?? 0));
    $row["due_date_formatted"] = formatDateOnly($row["due_date_formatted"] ?? $row["due_date"] ?? "");
    // The next installment, as in the payment reminders; the final due date if unknown.
    $row["next_payment"] = formatDateOnly($row["next_payment"] ?? $row["due_date"] ?? "");
    $loanId = (int)($row["loan_id"] ?? 0);
    $row = (repayment_next_payments($conn, [$loanId])[$loanId] ?? []) + $row;

    // Offer waiting for the client: everything the accept/reject screen shows.
    $row["offer"] = null;
    if (strtoupper((string)($row["loan_status"] ?? "")) === "OFFERED" && !empty($row["loan_id"])) {
        $principal = (float)$row["offer_amount"] ?: (float)$row["loan_amount"];
        $offerLoanId = (int)$row["loan_id"];
        $stmt = $conn->prepare("SELECT * FROM loan WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $offerLoanId);
        $stmt->execute();
        $offerLoan = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        $quote = loan_quote_for_loan($conn, $offerLoan + ["loan_period" => $row["loan_period"], "loan_period_unit" => $row["loan_period_unit"]], $principal);
        if ($row["processing_fee"] !== null) {
            $quote["processing_fee"] = (float)$row["processing_fee"];
            $quote["net_disbursement"] = max(0.0, $principal - (float)$row["processing_fee"]);
        }
        $row["offer"] = $quote + [
            "loan_id" => (int)$row["loan_id"],
            "requested_amount" => (float)$row["requested_amount"],
            "approved_amount" => $principal,
            "loan_period" => (int)$row["loan_period"],
            "loan_period_unit" => (string)$row["loan_period_unit"],
            // Declining a lower offer pays what the client asked for, up to
            // their loan limit; false means declining closes the request.
            "decline_takes_requested" => loan_offer_reject_amount($conn, $offerLoan) > 0,
        ];
    }
    // Repayments sent with a slip and still waiting for a loan officer.
    $row["pending_payment_total"] = !empty($row["loan_id"]) ? payment_slip_pending_total($conn, (int)$row["loan_id"]) : 0;

    $row["unread_notifications"] = client_notices_unread($conn, $client_id);

    $row["term_label"] = !empty($row["loan_id"])
        ? loan_term_label((int)$row["loan_period"], (string)$row["loan_period_unit"])
        : "";

    respond(["status" => "success", "data" => $row]);
}

/**
 * Get all client loans.
 */
function getLoans(mysqli $conn, array $user): void
{
    loan_offers_ensure_schema($conn);
    $client_id = (int)$user["sub"];
    $isStaff = apiIsStaffBorrower($conn, $user);
    $personOnly = "";
    if ($isStaff) {
        staff_business_ensure_schema($conn);
        $personOnly = " AND " . loan_person_on($conn, "loan");
    }

    $stmt = $conn->prepare("
        SELECT
            id AS loan_id,
            loan_purpose,
            COALESCE(amount, 0) AS loan_amount,
            COALESCE(principal_balance, 0) AS principal_balance,
            COALESCE(interest_balance, 0) AS interest_balance,
            COALESCE(outstanding_balance, 0) AS outstanding_balance,
            COALESCE(interest, 0) AS interest,
            COALESCE(interest_rate, 0) AS interest_rate,
            COALESCE(sur_charge, 0) AS sur_charge,
            COALESCE(amount + COALESCE(interest, 0) + COALESCE(sur_charge, 0), 0) AS approved_amount,
            COALESCE(loan_balance, 0) AS loan_balance,
            COALESCE(loan_period, 0) AS loan_period,
            datetime AS loan_start_date,
            updated_at AS loan_updated_at,
            due_date AS due_date,
            DATE_FORMAT(due_date, '%Y-%m-%d') AS due_date_formatted,
            DATE_FORMAT(due_date, '%Y-%m-%d') AS next_payment,
            COALESCE(loan_method, '') AS loan_method,
            COALESCE(bank_name, '') AS bank_name,
            COALESCE(bank_account, '') AS bank_account,
            COALESCE(phone, '') AS loan_phone,
            COALESCE(status, '') AS db_loan_status,
            COALESCE(requested_amount, amount, 0) AS requested_amount,
            COALESCE(loan_period_unit, 'month') AS loan_period_unit,
            processing_fee,
            net_disbursement,
            CASE
                WHEN UPPER(COALESCE(status, '')) IN ('PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'REJECTED', 'OFFERED', 'APPROVED', 'DECLINED') THEN UPPER(status)
                WHEN UPPER(COALESCE(status, '')) = 'CLEARED' THEN 'CLEARED'
                WHEN COALESCE(loan_balance, 0) <= 0 THEN 'CLEARED'
                WHEN due_date IS NOT NULL AND COALESCE(loan_balance, 0) > 0 AND due_date < NOW() THEN 'OVERDUE'
                WHEN COALESCE(loan_balance, 0) > 0 THEN 'OUTSTANDING'
                ELSE COALESCE(status, 'CLEARED')
            END AS loan_status,
            CASE
                WHEN COALESCE(installment_amount, 0) > 0 THEN installment_amount
                WHEN COALESCE(loan_period, 0) > 0
                THEN ROUND((COALESCE(amount, 0) + COALESCE(interest, 0) + COALESCE(sur_charge, 0)) / loan_period, 0)
                ELSE 0
            END AS monthly_installment,
            loan_product_id,
            loan_product_name,
            repayment_frequency,
            installment_count,
            COALESCE(penalty_rate, 0) AS penalty_rate
        FROM loan
        WHERE client_id = ?{$personOnly}
        ORDER BY COALESCE(due_date, datetime) DESC, id DESC
    ");

    if (!$stmt) {
        error_log("API query prepare failed: " . $conn->error);
        respond(["status" => "error", "message" => "Something went wrong. Please try again."], 500);
    }

    $stmt->bind_param("i", $client_id);
    $stmt->execute();

    $loans = [];
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $row["due_date_formatted"] = formatDateOnly($row["due_date_formatted"] ?? $row["due_date"] ?? "");
        $row["next_payment"] = formatDateOnly($row["next_payment"] ?? $row["due_date"] ?? "");
        $row["loan_kind"] = $isStaff ? STAFF_LOAN_PURPOSES[staff_loan_purpose($row["loan_purpose"])] : "";
        $loans[] = $row;
    }

    $stmt->close();

    $next = repayment_next_payments($conn, array_column($loans, "loan_id"));
    $loans = array_map(static fn(array $l): array => ($next[(int)$l["loan_id"]] ?? []) + $l, $loans);

    respond(["status" => "success", "loans" => $loans]);
}

/**
 * Update client profile.
 */
function updateClient(mysqli $conn, array $user, array $input): void
{
    $client_id = (int)$user["sub"];

    $fname = clean($input["fname"] ?? "");
    $lname = clean($input["lname"] ?? "");
    $username = clean($input["username"] ?? "");
    $gender = clean($input["gender"] ?? "");
    $dob = normalizeDob(clean($input["dob"] ?? ""));
    $phone = clean($input["phone"] ?? "");
    $email = clean($input["email"] ?? "");
    $nin = clean($input["nin"] ?? "");
    $business_name = clean($input["business_name"] ?? "");
    $business_type = clean($input["business_type"] ?? "");
    $business_period = clean($input["business_period"] ?? "");
    $amount_last_raw = clean($input["amount_last"] ?? "");
    $amount_this_raw = clean($input["amount_this"] ?? "");
    $district = clean($input["district"] ?? "");
    $location = clean($input["location"] ?? "");
    $nok_name = clean($input["nok_name"] ?? "");
    $nok_tel = clean($input["nok_tel"] ?? "");
    $nok_rel = clean($input["nok_rel"] ?? "");

    if ($fname === "" || $lname === "" || $phone === "") {
        respond(["status" => "error", "message" => "First name, last name and phone are required"], 422);
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(["status" => "error", "message" => "Invalid email address"], 422);
    }

    $amount_last = moneyValue($amount_last_raw);
    $amount_this = moneyValue($amount_this_raw);

    if ($amount_last_raw !== "" && $amount_last <= 0) {
        respond(["status" => "error", "message" => "Invalid amount_last value"], 422);
    }

    if ($amount_this_raw !== "" && $amount_this <= 0) {
        respond(["status" => "error", "message" => "Invalid amount_this value"], 422);
    }

    // Same loan assessment as the website and admin (includes/loan_assessment.php).
    $assessment = loan_assessment_limit($business_type, $amount_last_raw, $amount_this_raw, $client_id);
    $credit_score = $assessment["score"];
    $loan_limit = $assessment["limit"];

    $conn->begin_transaction();

    try {
        $stmt = $conn->prepare("UPDATE user SET fname = ?, lname = ?, username = ?, email = ? WHERE id = ?");

        if (!$stmt) {
            throw new Exception("User update prepare failed: " . $conn->error);
        }

        $stmt->bind_param("ssssi", $fname, $lname, $username, $email, $client_id);

        if (!$stmt->execute()) {
            throw new Exception("User update failed: " . $stmt->error);
        }

        $stmt->close();

        $stmt = $conn->prepare("
            UPDATE customers
            SET gender = ?,
                dob = ?,
                phone = ?,
                email = ?,
                nin = ?,
                business_name = ?,
                business_type = ?,
                business_period = ?,
                amount_last = ?,
                amount_this = ?,
                district = ?,
                location = ?,
                nok_name = ?,
                nok_tel = ?,
                nok_rel = ?,
                loan_limit = ?,
                credit_score = ?
            WHERE user_id = ?
        ");

        if (!$stmt) {
            throw new Exception("Customer update prepare failed: " . $conn->error);
        }

        $stmt->bind_param(
            "ssssssssddsssssddi",
            $gender,
            $dob,
            $phone,
            $email,
            $nin,
            $business_name,
            $business_type,
            $business_period,
            $amount_last,
            $amount_this,
            $district,
            $location,
            $nok_name,
            $nok_tel,
            $nok_rel,
            $loan_limit,
            $credit_score,
            $client_id
        );

        if (!$stmt->execute()) {
            throw new Exception("Customer update failed: " . $stmt->error);
        }

        $stmt->close();
        $conn->commit();

        respond([
            "status" => "success",
            "message" => "Profile updated successfully",
            "data" => [
                "amount_last" => $amount_last,
                "amount_this" => $amount_this,
                "credit_score" => $credit_score,
            ],
        ]);
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("updateClient failed: " . $e->getMessage());
        respond(["status" => "error", "message" => "Your profile could not be saved. Please try again."], 500);
    }
}

/**
 * Contact details only: phone, email, district, location and next of kin.
 * Unlike update_client it never touches the name, NIN, business figures,
 * credit score or loan limit, so the app can offer a safe "edit my details"
 * screen. Phone and email must not belong to another account, because both
 * are accepted at sign-in.
 */
function updateClientContact(mysqli $conn, array $user, array $input): void
{
    $client_id = (int)$user["sub"];
    $phone = clean($input["phone"] ?? "");
    $email = clean($input["email"] ?? "");
    $district = clean($input["district"] ?? "");
    $location = clean($input["location"] ?? "");
    $nok_name = clean($input["nok_name"] ?? "");
    $nok_tel = clean($input["nok_tel"] ?? "");
    $nok_rel = clean($input["nok_rel"] ?? "");

    $errors = [];
    $phoneKey = auth_phone_key($phone);
    if ($phone === "") {
        $errors["phone"] = "Enter your phone number.";
    } elseif ($phoneKey === "") {
        $errors["phone"] = "Enter a valid phone number, e.g. 0772 123456.";
    }
    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors["email"] = "Enter a valid email address, or leave it empty.";
    }
    if ($nok_tel !== "" && auth_phone_key($nok_tel) === "") {
        $errors["nok_tel"] = "Enter a valid phone number, or leave it empty.";
    }
    $lengths = ["email" => [$email, 120], "district" => [$district, 80], "location" => [$location, 120],
        "nok_name" => [$nok_name, 120], "nok_rel" => [$nok_rel, 60], "nok_tel" => [$nok_tel, 30], "phone" => [$phone, 30]];
    foreach ($lengths as $field => [$value, $max]) {
        if (!isset($errors[$field]) && mb_strlen($value) > $max) {
            $errors[$field] = "This is too long (at most {$max} characters).";
        }
    }
    if ($errors) {
        respond(["status" => "error", "message" => "Please check the highlighted fields.", "errors" => $errors], 422);
    }

    $stmt = $conn->prepare("SELECT 1 FROM customers WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $client_id);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if (!$exists) {
        respond(["status" => "error", "message" => "Client not found"], 404);
    }

    // Another account's sign-in details (same rule as sign-up, minus yourself).
    $digits = AUTH_PHONE_DIGITS;
    $stmt = $conn->prepare("SELECT 1 FROM customers WHERE user_id <> ? AND RIGHT(" . auth_phone_sql("phone") . ", ?) = ? LIMIT 1");
    $stmt->bind_param("iis", $client_id, $digits, $phoneKey);
    $stmt->execute();
    $phoneTaken = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($phoneTaken) {
        respond(["status" => "error", "message" => "Please check the highlighted fields.",
            "errors" => ["phone" => "Another account uses this phone number."]], 422);
    }
    if ($email !== "") {
        $stmt = $conn->prepare("
            SELECT 1 FROM user WHERE id <> ? AND (email = ? OR username = ?)
            UNION SELECT 1 FROM customers WHERE user_id <> ? AND email = ?
            LIMIT 1
        ");
        $stmt->bind_param("issis", $client_id, $email, $email, $client_id, $email);
        $stmt->execute();
        $emailTaken = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($emailTaken) {
            respond(["status" => "error", "message" => "Please check the highlighted fields.",
                "errors" => ["email" => "Another account uses this email address."]], 422);
        }
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("UPDATE user SET email = ? WHERE id = ?");
        $stmt->bind_param("si", $email, $client_id);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("
            UPDATE customers
            SET phone = ?, email = ?, district = ?, location = ?, nok_name = ?, nok_tel = ?, nok_rel = ?
            WHERE user_id = ?
        ");
        $stmt->bind_param("sssssssi", $phone, $email, $district, $location, $nok_name, $nok_tel, $nok_rel, $client_id);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("updateClientContact failed: " . $e->getMessage());
        respond(["status" => "error", "message" => "Your details could not be saved. Please try again."], 500);
    }

    respond([
        "status" => "success",
        "message" => "Your details are saved.",
        "data" => [
            "phone" => $phone,
            "email" => $email,
            "district" => $district,
            "location" => $location,
            "nok_name" => $nok_name,
            "nok_tel" => $nok_tel,
            "nok_rel" => $nok_rel,
        ],
    ]);
}

/**
 * Get credit score.
 */
function getCreditScore(mysqli $conn, array $user): void
{
    $client_id = (int)$user["sub"];

    $stmt = $conn->prepare("SELECT credit_score, business_name, business_type, loan_limit FROM customers WHERE user_id = ? LIMIT 1");

    if (!$stmt) {
        error_log("API query prepare failed: " . $conn->error);
        respond(["status" => "error", "message" => "Something went wrong. Please try again."], 500);
    }

    $stmt->bind_param("i", $client_id);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        respond(["status" => "error", "message" => "Client not found"], 404);
    }

    respond([
        "status" => "success",
        "credit_score" => (float)($row["credit_score"] ?? 0),
        "business_name" => $row["business_name"] ?? "",
        "business_type" => $row["business_type"] ?? "",
    ]);
}

/**
 * Loan terms for the application screen: the repayment periods, the interest
 * rate for each, and the processing fee. The app shows these instead of
 * hard-coding a rate.
 */
function getLoanTerms(mysqli $conn, array $user): void
{
    loan_offers_ensure_schema($conn);
    if (apiIsStaffBorrower($conn, $user)) {
        staffLoanTerms($conn, (int)$user["sub"]);
    }
    $products = loan_products_for_client($conn, apiClientCategory($conn, (int)$user["sub"]));

    // "products" is what the app should show: the client picks one and sends
    // its id as product_id. "terms" is kept for older app versions; each term
    // is priced by the active product with the same period when there is one.
    $productList = [];
    foreach ($products as $product) {
        $productList[] = loan_product_public($product);
    }
    $terms = [];
    foreach (loan_term_options() as $opt) {
        foreach ($products as $product) {
            if ($product["period"] === $opt["count"] && $product["period_unit"] === $opt["unit"]) {
                $terms[] = $opt + [
                    "interest_rate" => round($product["interest_rate"] * loan_product_term_months($opt["count"], $opt["unit"]), 2),
                    "product_id" => $product["id"],
                ];
                break;
            }
        }
    }
    $fee = loan_processing_fee($conn);
    respond([
        "status" => "success",
        "data" => [
            "products" => $productList,
            "terms" => $terms,
            "processing_fee" => $fee,
            "fee_note" => "A processing fee is taken from the amount sent to you. You repay the full approved amount plus interest.",
        ],
    ]);
}

/** A staff member borrowing as staff (role 4 with a members row), not as a client. */
function apiIsStaffBorrower(mysqli $conn, array $user): bool
{
    if ((int)$user["role"] !== 4) {
        return false;
    }
    $userId = (int)$user["sub"];
    $stmt = $conn->prepare("SELECT 1 FROM members WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $found = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $found;
}

/**
 * get_loan_terms for staff: each kind of loan with its products and limit
 * ("open" false when they already have one), and what the form needs to ask
 * about the business. "products" is for app versions that know one list only.
 */
function staffLoanTerms(mysqli $conn, int $userId): never
{
    staff_business_ensure_schema($conn);
    $stmt = $conn->prepare("SELECT loan_limit, phone, bank_name, bank_account FROM members WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    $business = staff_business_details($conn, $userId);

    $kinds = [];
    foreach (STAFF_LOAN_PURPOSES as $purpose => $label) {
        $kinds[] = [
            "purpose" => $purpose,
            "label" => $label,
            "open" => staff_open_loan($conn, $userId, $purpose) === null,
            // Business: always 0, the maximum_amount of the chosen product is the limit.
            "limit" => $purpose === "salary" ? (float)($member["loan_limit"] ?? 0) : 0.0,
            "products" => array_map("loan_product_public", loan_products_for_client($conn, staff_loan_product_category($purpose))),
        ];
    }
    $fee = loan_processing_fee($conn);
    respond([
        "status" => "success",
        "data" => [
            "products" => $kinds[0]["products"],
            "terms" => [],
            "processing_fee" => $fee,
            "fee_note" => "A processing fee may be taken from the amount sent to you. You repay the full approved amount plus interest.",
            "staff" => [
                "kinds" => $kinds,
                "business" => $business,
                "business_types" => STAFF_BUSINESS_TYPES,
                "business_periods" => STAFF_BUSINESS_PERIODS,
                "business_sales" => STAFF_BUSINESS_SALES,
                "phone" => (string)($member["phone"] ?? ""),
                "bank_name" => (string)($member["bank_name"] ?? ""),
                "bank_account" => (string)($member["bank_account"] ?? ""),
            ],
        ],
    ], 200, true); // a phone or account number keeps its leading 0
}

/** request_loan for staff: the same rules as the website (staff_loan_request()). */
function requestStaffLoan(mysqli $conn, int $userId, array $input): never
{
    if (!array_key_exists("loan_purpose", $input)) {
        respond(["status" => "error", "message" => "Please update the app, or apply on our website: staff now choose a salary loan or a business loan."], 422);
    }
    $method = clean($input["loan_method"] ?? "");
    $payTo = $method === "Mobile Money" ? ["phone"] : ["bank_name", "bank_account"];
    if (!in_array($method, ["Mobile Money", "Bank Transfer"], true)) {
        respond(["status" => "error", "message" => "Please choose how you want to receive the money."], 422);
    }
    foreach ($payTo as $field) {
        if (clean($input[$field] ?? "") === "") {
            respond(["status" => "error", "message" => $method === "Mobile Money"
                ? "Please enter your Mobile Money number." : "Please enter your bank name and account number."], 422);
        }
    }
    try {
        $r = staff_loan_request($conn, $userId, ["amount" => moneyValue($input["amount"] ?? 0)] + $input);
    } catch (DomainException $e) {
        respond(["status" => "error", "message" => (string)preg_replace("/^FAILED\\.\\s*/", "", $e->getMessage())], 422);
    } catch (Throwable $e) {
        error_log("requestStaffLoan: " . $e->getMessage());
        respond(["status" => "error", "message" => "Your application could not be sent. Please try again."], 500);
    }
    respond([
        "status" => "success",
        "message" => "Application sent. We will review it and let you know.",
        "data" => ["loan_id" => $r["loan_id"], "loan_kind" => STAFF_LOAN_PURPOSES[$r["purpose"]], "loan_status" => "PENDING"],
    ]);
}

/** customers.client_category for product filtering: business or new_onboarded. */
function apiClientCategory(mysqli $conn, int $clientId): string
{
    if (!loan_table_has_column($conn, "customers", "client_category")) {
        return "business";
    }
    $stmt = $conn->prepare("SELECT client_category FROM customers WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $clientId);
    $stmt->execute();
    $category = (string)($stmt->get_result()->fetch_assoc()["client_category"] ?? "business");
    $stmt->close();
    return $category === "new_onboarded" ? "new_onboarded" : "business";
}

/**
 * Loan application. The client asks for the amount they want; staff decide
 * the amount to offer (see admin/review_loan_action.php).
 */
function requestLoan(mysqli $conn, array $user, array $input): void
{
    loan_offers_ensure_schema($conn);

    $client_id = (int)$user["sub"];
    if (apiIsStaffBorrower($conn, $user)) {
        requestStaffLoan($conn, $client_id, $input);
    }
    $amount = moneyValue($input["amount"] ?? 0);
    $product_id = (int)clean($input["product_id"] ?? $input["loan_product_id"] ?? 0);
    $loan_period = (int)clean($input["loan_period"] ?? $input["period"] ?? 1);
    $period_unit = loan_term_unit(clean($input["loan_period_unit"] ?? $input["period_unit"] ?? "month"));
    $loan_method = clean($input["loan_method"] ?? "");
    $bank_name = clean($input["bank_name"] ?? "");
    $bank_account = clean($input["bank_account"] ?? "");
    $phone = clean($input["phone"] ?? "");
    // Both answers are required, as on the web forms.
    $application_text = loan_application_text(
        $input["loan_reason"] ?? $input["reason"] ?? $input["purpose"] ?? "",
        $input["expected_impact"] ?? ""
    );
    $existing_loans = loan_existing_loans_answer($input["has_existing_loans"] ?? "", $input["existing_loans_details"] ?? "");

    if ($amount <= 0) {
        respond(["status" => "error", "message" => "Please enter the amount you want to borrow"], 422);
    }
    if ($amount < 10000) {
        respond(["status" => "error", "message" => "The smallest loan is UGX 10,000"], 422);
    }
    $textError = loan_application_text_error($application_text);
    if ($textError !== "") {
        // Older app versions have no boxes for these answers.
        if (!array_key_exists("expected_impact", $input)) {
            $textError = "Please update the app, or apply on our website: we now need the reason for the loan and the growth or impact you expect.";
        }
        respond(["status" => "error", "message" => $textError], 422);
    }
    // Required once the app asks it; app versions without the question send
    // nothing and the loan shows "Not asked" to reviewers.
    if (array_key_exists("has_existing_loans", $input)) {
        $existingError = loan_existing_loans_error($existing_loans);
        if ($existingError !== "") {
            respond(["status" => "error", "message" => $existingError], 422);
        }
    }
    // The product sets the period, interest, fee and penalty. Older app versions
    // send only a period: use the active product with that period.
    $category = apiClientCategory($conn, $client_id);
    if ($product_id > 0) {
        $product = loan_product_for_request($conn, $product_id, $category);
        if (!$product) {
            respond(["status" => "error", "message" => "That loan product is not available. Please choose another."], 422);
        }
    } else {
        $product = loan_product_matching_term($conn, $category, $loan_period, $period_unit);
        if (!$product) {
            $message = loan_products_for_client($conn, $category)
                ? "Please update the app and choose a loan product"
                : "No loan products are available right now. Please try again later.";
            respond(["status" => "error", "message" => $message], 422);
        }
    }
    $productError = loan_product_amount_error($product, $amount);
    if ($productError !== "") {
        respond(["status" => "error", "message" => $productError], 422);
    }
    $loan_period = $product["period"];
    $period_unit = $product["period_unit"];

    $stmt = $conn->prepare("SELECT loan_limit FROM customers WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $client_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        respond(["status" => "error", "message" => "Client not found"], 404);
    }
    // The system limit is kept for staff to compare; it does not cap the request.
    $system_amount = (float)($row["loan_limit"] ?? 0);

    // One application or loan at a time.
    $stmt = $conn->prepare("
        SELECT id, UPPER(COALESCE(status, '')) AS status
        FROM loan
        WHERE client_id = ?
          AND (
                UPPER(COALESCE(status, '')) IN ('PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED')
             OR (UPPER(COALESCE(status, '')) NOT IN ('CLEARED', 'REJECTED', 'DECLINED', 'DELETED') AND COALESCE(loan_balance, 0) > 0)
          )
        LIMIT 1
    ");
    $stmt->bind_param("i", $client_id);
    $stmt->execute();
    $open = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($open) {
        $message = match ($open["status"]) {
            "OFFERED" => "You have a loan offer waiting. Please accept or reject it first.",
            "PENDING", "INFO_REQUESTED", "INFO_PROVIDED" => "Your loan application is still being reviewed.",
            "APPROVED" => "Your accepted loan is being sent to you.",
            default => "You already have an active loan",
        };
        respond(["status" => "error", "message" => $message], 422);
    }

    // Provisional figures for the requested amount; recalculated on the offer.
    $quote = loan_product_quote($product, $amount);
    $interest_rate = $quote["interest_rate"];
    $interest = $quote["interest"];
    $sur_charge = 0.0;
    $balance = $quote["total_repayment"];
    $due_date = loan_term_due_date($loan_period, $period_unit);
    $status = "PENDING";

    $stmt = $conn->prepare("
        INSERT INTO loan
            (
                amount, principal_balance, interest_balance, outstanding_balance,
                interest_rate, client_id, status, datetime, updated_at, due_date,
                loan_balance, sur_charge, interest, loan_period,
                loan_method, bank_name, bank_account, phone,
                requested_amount, system_amount, loan_period_unit
            )
        VALUES
            (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    // 19 placeholders. The previous version had one type letter too many,
    // which made bind_param throw and every request return HTTP 500.
    $stmt->bind_param(
        "dddddissdddissssdds",
        $amount,
        $amount,
        $interest,
        $balance,
        $interest_rate,
        $client_id,
        $status,
        $due_date,
        $balance,
        $sur_charge,
        $interest,
        $loan_period,
        $loan_method,
        $bank_name,
        $bank_account,
        $phone,
        $amount,
        $system_amount,
        $period_unit
    );
    $stmt->execute();
    $loan_id = (int)$stmt->insert_id;
    $stmt->close();

    // Save the product's terms, and the applicant's reason and expected impact, on the loan.
    [$names, $types, $values] = loan_product_existing_columns(
        $conn,
        loan_product_request_columns($product, $amount) + loan_application_text_columns($application_text)
            + loan_existing_loans_columns($existing_loans)
    );
    $stmt = $conn->prepare("UPDATE loan SET " . implode(" = ?, ", $names) . " = ? WHERE id = ?");
    $types .= "i";
    $values[] = $loan_id;
    $stmt->bind_param($types, ...$values);
    $stmt->execute();
    $stmt->close();

    // Tag the request and assign a loan officer so it shows in Pending Loans.
    $assignedOfficerId = loan_finalize_new_request($conn, $loan_id, "customer");

    try {
        $nameStmt = $conn->prepare("SELECT fname, lname, username FROM user WHERE id = ? LIMIT 1");
        $nameStmt->bind_param("i", $client_id);
        $nameStmt->execute();
        $clientRow = $nameStmt->get_result()->fetch_assoc();
        $nameStmt->close();
        $senderName = trim(($clientRow["fname"] ?? "") . " " . ($clientRow["lname"] ?? ""));
        if ($senderName === "") {
            $senderName = (string)($clientRow["username"] ?? "Client");
        }

        $msgStmt = $conn->prepare("
            INSERT INTO loan_messages (user_id, loan_id, sender_name, message_type, is_read, created_at)
            VALUES (?, ?, ?, 'loan_request', 0, NOW())
        ");
        $msgStmt->bind_param("iis", $client_id, $loan_id, $senderName);
        $msgStmt->execute();
        $msgStmt->close();
    } catch (Throwable $e) {
        error_log("Loan request message failed: " . $e->getMessage());
    }

    respond([
        "status" => "success",
        "message" => "Application sent. We will review it and send you an offer.",
        "data" => [
            "loan_id" => $loan_id,
            "requested_amount" => $amount,
            "loan_period" => $loan_period,
            "loan_period_unit" => $period_unit,
            "term_label" => loan_term_label($loan_period, $period_unit),
            "loan_status" => "PENDING",
            "assigned_officer_id" => $assignedOfficerId,
        ],
    ]);
}

/**
 * Client accepts or rejects the amount staff offered
 * (logic in includes/loan_offers.php, shared with the web portal).
 */
function respondLoanOffer(mysqli $conn, array $user, array $input): void
{
    $result = loan_offer_respond(
        $conn,
        (int)$user["sub"],
        (int)clean($input["loan_id"] ?? 0),
        clean($input["decision"] ?? "")
    );
    respond([
        "status" => $result["ok"] ? "success" : "error",
        "message" => $result["message"],
        "data" => $result["data"],
    ], $result["code"]);
}

/**
 * Loan repayment with a payment slip (multipart field "slip", or
 * "slip_base64" + "slip_name"). Creates a PENDING payment; the balance only
 * changes when a loan officer approves the slip (includes/payment_slips.php).
 * Older app versions send no slip: their payments also wait for review
 * instead of reducing the balance straight away.
 */
function payLoan(mysqli $conn, array $user, array $input): void
{
    $client_id = (int)$user["sub"];
    $amount = moneyValue($input["amount"] ?? 0);

    $bytes = null;
    $name = "";
    $f = $_FILES["slip"] ?? null;
    if (is_array($f) && (int)($f["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int)$f["error"] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f["tmp_name"])) {
            respond(["status" => "error", "message" => "The payment slip did not upload. Please try again (max 5 MB)."], 422);
        }
        $bytes = (string)file_get_contents((string)$f["tmp_name"]);
        $name = (string)($f["name"] ?? "");
    } elseif (($b64 = (string)($input["slip_base64"] ?? "")) !== "") {
        $bytes = base64_decode((string)preg_replace("#^data:[^;]+;base64,#", "", $b64), true);
        if ($bytes === false) {
            respond(["status" => "error", "message" => "The payment slip could not be read."], 422);
        }
        $name = clean($input["slip_name"] ?? "");
    }

    try {
        $r = payment_slip_submit(
            $conn,
            $client_id,
            (int)clean($input["loan_id"] ?? 0),
            $amount,
            clean($input["payment_method"] ?? "mobile_money"),
            clean($input["reference"] ?? $input["transaction_id"] ?? ""),
            $bytes,
            $name,
            "app"
        );
    } catch (DomainException $e) {
        respond(["status" => "error", "message" => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log("payLoan: " . $e->getMessage());
        respond(["status" => "error", "message" => "Your payment could not be sent. Please try again."], 500);
    }

    respond([
        "status" => "success",
        "message" => "Payment of " . loan_money($r["amount"]) . " sent. A loan officer will check your slip and update your balance.",
        "payment_status" => "PENDING",
        "payment_id" => $r["payment_id"],
        // Balance is unchanged until the slip is approved.
        "balance" => $r["balance"],
        "loan_balance" => $r["balance"],
        "pending_total" => $r["pending_total"],
    ]);
}

/**
 * Credit documents: the client uploads a mobile money statement, utility bill
 * or business records. The active AI provider reads it and staff approve the
 * result before the score/limit change (includes/credit_scoring.php).
 *
 * Accepts either:
 *  - multipart files named mobileMoneyTransactions, personalRecords (utility
 *    bill) and/or businessRecords (one or more in one request), or
 *  - doc_type (mobile_money|utility_bill|business_records) with a file field
 *    "file", or base64 "file_base64" (+ optional "file_name").
 */
function uploadCreditEvidence(mysqli $conn, array $user, array $input): void
{
    $userId = (int)$user["sub"];
    $fieldToType = [];
    foreach (CREDIT_EVIDENCE_TYPES as $type => $meta) {
        $fieldToType[$meta["field"]] = $type;
    }

    $uploads = []; // [doc_type, bytes, name]
    foreach ($fieldToType as $field => $type) {
        $f = $_FILES[$field] ?? null;
        if (is_array($f) && (int)($f["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int)$f["error"] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f["tmp_name"])) {
                respond(["status" => "error", "message" => "The {$type} upload did not complete. Please try again."], 422);
            }
            $uploads[] = [$type, (string)file_get_contents((string)$f["tmp_name"]), (string)($f["name"] ?? "")];
        }
    }

    $docType = clean($input["doc_type"] ?? "");
    if ($docType !== "") {
        if (isset($_FILES["file"]) && (int)($_FILES["file"]["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$_FILES["file"]["tmp_name"])) {
            $uploads[] = [$docType, (string)file_get_contents((string)$_FILES["file"]["tmp_name"]), (string)($_FILES["file"]["name"] ?? "")];
        } elseif (($b64 = (string)($input["file_base64"] ?? "")) !== "") {
            $b64 = preg_replace("#^data:[^;]+;base64,#", "", $b64);
            $bytes = base64_decode((string)$b64, true);
            if ($bytes === false) {
                respond(["status" => "error", "message" => "The file could not be read."], 422);
            }
            $uploads[] = [$docType, $bytes, clean($input["file_name"] ?? "")];
        }
    }

    if (!$uploads) {
        respond(["status" => "error", "message" => "Choose at least one document to upload."], 422);
    }

    $results = [];
    $messages = [];
    foreach ($uploads as [$type, $bytes, $name]) {
        try {
            $row = credit_evidence_submit($conn, $userId, $type, $bytes, $name, "app");
            $results[] = credit_evidence_public($row);
            $messages[] = credit_evidence_result_message($row);
        } catch (DomainException $e) {
            if (count($uploads) === 1) {
                respond(["status" => "error", "message" => $e->getMessage()], 422);
            }
            $messages[] = (CREDIT_EVIDENCE_TYPES[$type]["label"] ?? "Document") . ": " . $e->getMessage();
        } catch (Throwable $e) {
            error_log("uploadCreditEvidence: " . $e->getMessage());
            respond(["status" => "error", "message" => "The document could not be uploaded. Please try again."], 500);
        }
    }

    if (!$results) {
        respond(["status" => "error", "message" => implode(" ", $messages)], 422);
    }

    $stmt = $conn->prepare("SELECT credit_score, loan_limit FROM customers WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $c = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    respond([
        "status" => "success",
        "message" => implode(" ", $messages),
        "creditScore" => (float)($c["credit_score"] ?? 0),
        "credit_score" => (float)($c["credit_score"] ?? 0),
        "documents" => $results,
    ]);
}

/** The client's credit documents and score (the loan limit is for staff only). */
function getCreditEvidence(mysqli $conn, array $user): void
{
    $userId = (int)$user["sub"];
    $docs = array_map("credit_evidence_public", credit_evidence_for_user($conn, $userId));
    $profile = credit_profile_for_user($conn, $userId);

    $stmt = $conn->prepare("SELECT credit_score, loan_limit FROM customers WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $c = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    $types = [];
    foreach (CREDIT_EVIDENCE_TYPES as $type => $meta) {
        $types[] = ["doc_type" => $type, "label" => $meta["label"], "hint" => $meta["hint"], "field" => $meta["field"]];
    }

    respond([
        "status" => "success",
        "data" => [
            "credit_score" => (float)($c["credit_score"] ?? 0),
            "limit_reduced" => $profile !== null && $profile["repayment_factor"] < 1,
            "limit_note" => $profile !== null && $profile["repayment_factor"] < 1
                ? "Late or missed repayments lower how much you can borrow. Paying your next loans on time brings it back up."
                : "",
            "document_types" => $types,
            "documents" => $docs,
            // The score breakdown (components and weights) is for staff only.
            // Kept as an empty list so older app versions still parse the response.
            "components" => [],
        ],
    ]);
}

// Bookkeeping (ledger) actions - soft-loaded from books_api.php.
require_once __DIR__ . '/books_api.php';
// Loan officers' weekly outreach plans and travel logs.
require_once __DIR__ . '/outreach_api.php';
// Startups' loans and ESOs' startups.
require_once __DIR__ . '/startup_eso_api.php';
// Admins and accountants: loan reviews, payouts, payment slips.
require_once __DIR__ . '/backoffice_api.php';
require_once __DIR__ . '/includes/push.php';

// Product columns must exist before the queries below; late penalties run at most hourly.
loan_products_ensure_schema($conn);
loan_penalties_maybe_run($conn);

/**
 * Route request.
 */
switch ($action) {
    case "login":
        login($conn, $input);
        break;

    case "add_client":
    case "register_client":
    case "register":
        addClient($conn, $input);
        break;

    case "register_options":
        registerOptions();
        break;

    case "get_client":
        getClient($conn, requireAuth());
        break;

    case "get_loans":
        getLoans($conn, requireAuth());
        break;

    case "update_client":
        updateClient($conn, requireAuth(), $input);
        break;

    case "update_client_contact":
        updateClientContact($conn, requireAuth(), $input);
        break;

    case "get_credit_score":
        getCreditScore($conn, requireAuth());
        break;

    case "upload_credit_evidence":
    case "upload_credit_documents":
        uploadCreditEvidence($conn, requireAuth(), $input);
        break;

    case "get_credit_evidence":
        getCreditEvidence($conn, requireAuth());
        break;

    case "get_loan_terms":
        getLoanTerms($conn, requireAuth());
        break;

    case "request_loan":
        requestLoan($conn, requireAuth(), $input);
        break;

    case "respond_loan_offer":
        respondLoanOffer($conn, requireAuth(), $input);
        break;

    case "pay_loan":
        payLoan($conn, requireAuth(), $input);
        break;

    case "parse_book_input":
        parse_book_input($conn, requireAuth(), $input);
        break;

    case "confirm_book_entries":
        confirm_book_entries($conn, requireAuth(), $input);
        break;

    case "get_book_entries":
        get_book_entries($conn, requireAuth(), $input);
        break;

    case "get_book_summary":
        get_book_summary($conn, requireAuth(), $input);
        break;

    case "get_book_report":
        get_book_report($conn, requireAuth(), $input);
        break;

    case "delete_book_entry":
        delete_book_entry($conn, requireAuth(), $input);
        break;

    case "reject_book_input":
        reject_book_input($conn, requireAuth(), $input);
        break;

    // Any signed-in account (the app uses it to pick the experience).
    case "whoami":
        whoami($conn, requireAuth([1, 2, 3, 4, 5, 6, 7]));
        break;

    // Everything under the bell, newest first; reading it marks it read.
    case "get_notifications":
        $auth = requireAuth(PUSH_ROLES);
        respond(["status" => "success", "data" => ["notifications" => array_map(static fn(array $n): array => [
            "id" => (int)$n["id"],
            "loan_id" => (int)$n["loan_id"],
            "event" => (string)$n["event"],
            "title" => (string)$n["title"],
            "body" => trim((string)$n["body"]),
            "created_at" => (string)$n["created_at"],
            "is_new" => $n["is_new"],
        ], client_notices_open($conn, (int)$auth["sub"], 100))]]);
        break;

    // Phone notifications (includes/push.php) for accounts that repay loans.
    case "push_register":
    case "push_unregister":
        $auth = requireAuth(PUSH_ROLES);
        $pushToken = trim((string)($input["token"] ?? ""));
        if (strlen($pushToken) < 20 || strlen($pushToken) > 4096 || preg_match('/[^\x21-\x7E]/', $pushToken)) {
            respond(["status" => "error", "message" => "The phone's notification code is missing or not valid."], 422);
        }
        if ($action === "push_register") {
            push_register($conn, (int)$auth["sub"], $pushToken, (string)($input["platform"] ?? ""));
        } else {
            push_unregister($conn, (int)$auth["sub"], $pushToken);
        }
        respond(["status" => "success", "data" => null]);
        break;

    // Loan officers only; each action checks the token itself.
    case "officer_outreach_options":
        officer_outreach_options($conn, $input);
        break;

    case "officer_get_plan":
        officer_get_plan($conn, $input);
        break;

    case "officer_list_plans":
        officer_list_plans($conn, $input);
        break;

    case "officer_save_plan":
        officer_save_plan($conn, $input);
        break;

    case "officer_search_subjects":
        officer_search_subjects($conn, $input);
        break;

    case "officer_my_clients":
        officer_my_clients($conn, $input);
        break;

    case "officer_add_travel_log":
        officer_add_travel_log($conn, $input);
        break;

    case "startup_get":
        startup_get($conn, $input);
        break;

    case "startup_request_loan":
        startup_request_loan($conn, $input);
        break;

    case "startup_pay_loan":
        startup_pay_loan($conn, $input);
        break;

    case "startup_update_contact":
        startup_update_contact($conn, $input);
        break;

    case "eso_get":
        eso_get($conn, $input);
        break;

    case "eso_add_startup":
        eso_add_startup($conn, $input);
        break;

    case "change_password":
        change_password($conn, $input);
        break;

    case "officer_get_travel_logs":
        officer_get_travel_logs($conn, $input);
        break;

    // Back office (backoffice_api.php); each action checks the token and the job.
    case "bo_summary":
        bo_summary($conn);
        break;

    case "bo_pending_loans":
        bo_pending_loans($conn);
        break;

    case "bo_review_loan":
        bo_review_loan($conn, $input);
        break;

    case "bo_editable_loans":
        bo_editable_loans($conn);
        break;

    case "bo_edit_loan":
        bo_edit_loan($conn, $input);
        break;

    case "bo_pending_topups":
        bo_pending_topups($conn);
        break;

    case "bo_review_topup":
        bo_review_topup($conn, $input);
        break;

    case "bo_disbursements":
        bo_disbursements($conn);
        break;

    case "bo_disburse":
        bo_disburse($conn, $input);
        break;

    case "bo_yo_send":
        bo_yo_send($conn, $input);
        break;

    case "bo_yo_check":
        bo_yo_check($conn, $input);
        break;

    case "bo_payment_slips":
        bo_payment_slips($conn);
        break;

    case "bo_payment_slip_file":
        bo_payment_slip_file($conn, $input);
        break;

    case "bo_review_slip":
        bo_review_slip($conn, $input);
        break;

    case "bo_payouts":
        bo_payouts($conn);
        break;

    case "bo_answer_payout":
        bo_answer_payout($conn, $input);
        break;

    case "bo_paid_out":
        bo_paid_out($conn, $input);
        break;

    case "bo_correct_payout_date":
        bo_correct_payout_date($conn, $input);
        break;

    default:
        respond(["status" => "error", "message" => "Invalid action"], 400);
}

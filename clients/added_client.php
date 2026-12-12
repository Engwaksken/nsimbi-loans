<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require "db.php";
require_once __DIR__ . '/../includes/auth_lookup.php';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

function jsonResponse($status, $message, $code = 200, $extra = []) {
    http_response_code($code);
    echo json_encode(array_merge([
        "status" => $status,
        "message" => $message
    ], $extra));
    exit;
}

function postValue($key, $default = '') {
    return trim((string)($_POST[$key] ?? $default));
}

function ensureDir($dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

function formatPhone($phone) {
    $phone = preg_replace('/[^\d+]/', '', $phone);

    if ($phone === '') {
        return '';
    }

    if (str_starts_with($phone, '0')) {
        return '+256' . substr($phone, 1);
    }

    if (str_starts_with($phone, '256')) {
        return '+' . $phone;
    }

    if (!str_starts_with($phone, '+')) {
        return '+256' . $phone;
    }

    return $phone;
}

function uploadFile($field, $folder = 'uploads', $allowPdf = true) {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return '';
    }

    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        jsonResponse("error", "Failed to upload " . $field, 400);
    }

    if ($_FILES[$field]['size'] > 8 * 1024 * 1024) {
        jsonResponse("error", $field . " is too large. Maximum 8MB allowed.", 400);
    }

    ensureDir(__DIR__ . "/" . $folder);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'application/pdf' => 'pdf'
    ];

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $_FILES[$field]['tmp_name']);
    finfo_close($finfo);

    if (!$allowPdf) {
        unset($allowed['application/pdf']);
    }

    if (!isset($allowed[$mime])) {
        jsonResponse("error", $allowPdf ? $field . " must be JPG, PNG or PDF." : "Your selfie must be a JPG or PNG photo.", 400);
    }

    $ext = $allowed[$mime];
    $name = $field . "_" . date("YmdHis") . "_" . bin2hex(random_bytes(6)) . "." . $ext;
    $path = $folder . "/" . $name;

    if (!move_uploaded_file($_FILES[$field]['tmp_name'], __DIR__ . "/" . $path)) {
        jsonResponse("error", "Failed to save " . $field, 500);
    }

    return $path;
}

function saveSignature($base64) {
    $base64 = trim($base64);

    if ($base64 === '') {
        jsonResponse("error", "Please draw your signature before registering.", 400);
    }

    if (!preg_match('/^data:image\/png;base64,/', $base64)) {
        return '';
    }

    ensureDir(__DIR__ . "/signatures");

    $data = preg_replace('/^data:image\/png;base64,/', '', $base64);
    $image = base64_decode($data, true);

    if ($image === false || strlen($image) > 1024 * 1024) {
        jsonResponse("error", "The signature image is invalid or too large.", 400);
    }

    $imageInfo = getimagesizefromstring($image);
    if (!$imageInfo || $imageInfo['mime'] !== 'image/png') {
        jsonResponse("error", "The signature must be a valid PNG image.", 400);
    }

    $name = "signature_" . date("YmdHis") . "_" . bin2hex(random_bytes(6)) . ".png";
    $path = "signatures/" . $name;

    if (file_put_contents(__DIR__ . "/" . $path, $image, LOCK_EX) === false) {
        jsonResponse("error", "Could not save the signature. Please try again.", 500);
    }

    return $path;
}

require_once dirname(__DIR__) . '/includes/loan_assessment.php';
require_once dirname(__DIR__) . '/includes/officer_referrals.php';
require_once dirname(__DIR__) . '/includes/esos.php';
require_once dirname(__DIR__) . '/includes/client_learning.php';

function amountToNumber($value) {
    // Shared reader: range options, plain numbers, 200k, 1.5M, ...
    return loan_assessment_parse_turnover((string)$value)[0];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse("error", "Invalid request method.", 405);
}

$fname = postValue("fname");
$lname = postValue("lname");
$username = postValue("username");
$gender = postValue("gender");
$dob = postValue("dob");
$phone = formatPhone(postValue("phone"));
$email = postValue("email");
$bank_name = postValue("bank_name");
$bank_account = postValue("bank_account");
$business_name = postValue("business_name");
$business_type = postValue("business_type");
$business_period = postValue("business_period");
$amount_last_raw = postValue("amount_last");
$amount_this_raw = postValue("amount_this");
$district = postValue("district");
$location = postValue("location");
$nok_name = postValue("nok_name");
$nok_tel = formatPhone(postValue("nok_tel"));
$nok_rel = postValue("nok_rel");
$nin = postValue("nin");
$password = (string)($_POST["password"] ?? "");
$con_password = (string)($_POST["con_password"] ?? "");

$required = [
    "fname" => $fname,
    "lname" => $lname,
    "username" => $username,
    "gender" => $gender,
    "dob" => $dob,
    "phone" => $phone,
    "business_name" => $business_name,
    "business_type" => $business_type,
    "business_period" => $business_period,
    "amount_last" => $amount_last_raw,
    "amount_this" => $amount_this_raw,
    "district" => $district,
    "location" => $location,
    "nok_name" => $nok_name,
    "nok_tel" => $nok_tel,
    "nok_rel" => $nok_rel,
    "nin" => $nin,
    "password" => $password,
    "con_password" => $con_password
];

foreach ($required as $key => $value) {
    if ($value === '') {
        jsonResponse("error", "Required field missing: " . $key, 400);
    }
}

if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse("error", "Invalid email address.", 400);
}

if ($password !== $con_password) {
    jsonResponse("error", "Passwords do not match.", 400);
}

if (strlen($password) < 6) {
    jsonResponse("error", "Password must be at least 6 characters.", 400);
}

try {
    $stmt = $conn->prepare("SELECT id FROM customers WHERE nin = ? LIMIT 1");
    $stmt->bind_param("s", $nin);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) {
        jsonResponse("error", "You already have an account with this NIN. Sign in to apply for a new loan.", 409, ["existing_account" => true]);
    }

    $stmt->close();

    // Same rule as the Android app (api.php): username, email and phone must
    // not already belong to another account, so each one signs in to exactly
    // one account on the website and in the app.
    if (auth_phone_key($phone) === '') {
        jsonResponse("error", "Please enter a valid phone number.", 400);
    }
    $conflict = auth_identity_conflict($conn, $username, $email, $phone);
    if ($conflict !== '') {
        // A matching email or phone means this person already has an account.
        jsonResponse("error", $conflict, 409, ["existing_account" => str_contains($conflict, 'sign in')]);
    }

    $applicant_signature = saveSignature($_POST["applicant_signature"] ?? "");
    // The selfie must be a photo (it is shown as the profile picture).
    $profile_img = uploadFile("profile_img", 'uploads', false);
    if ($profile_img === '') {
        jsonResponse("error", "Please take a selfie.", 400);
    }
    $id_front = uploadFile("uploadid1");
    $id_back = uploadFile("uploadid2");
    $stock = uploadFile("stock");
    $license = uploadFile("license");

    $amount_last = amountToNumber($amount_last_raw);
    $amount_this = amountToNumber($amount_this_raw);

    // Same loan assessment as the app and admin (includes/loan_assessment.php).
    $assessment = loan_assessment_limit($business_type, $amount_last_raw, $amount_this_raw);
    $credit_score = $assessment["score"];
    $loan_limit = $assessment["limit"];

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    $active = 1;

    // Before the transaction: adding the columns (first run only) would commit it.
    referral_ensure_schema($conn);
    esos_ensure_schema($conn);
    learning_ensure_schema($conn);

    $conn->begin_transaction();

    $stmt = $conn->prepare("
        INSERT INTO user
            (fname, lname, username, role, password, email, image_url, datetime, status)
        VALUES
            (?, ?, ?, 3, ?, ?, ?, NOW(), 1)
    ");

    if (!$stmt) {
        throw new Exception($conn->error);
    }

    $stmt->bind_param(
        "ssssss",
        $fname,
        $lname,
        $username,
        $hashedPassword,
        $email,
        $profile_img
    );

    if (!$stmt->execute()) {
        throw new Exception($stmt->error);
    }

    $user_id = $stmt->insert_id;
    $stmt->close();

    $stmt = $conn->prepare("
        INSERT INTO customers
            (
                user_id,
                gender,
                dob,
                phone,
                bank_name,
                bank_account,
                email,
                business_name,
                business_type,
                business_period,
                amount_last,
                amount_this,
                district,
                location,
                nok_name,
                nok_tel,
                nok_rel,
                nin,
                loan_limit,
                id_front,
                id_back,
                stock,
                license,
                applicant_signature,
                password,
                credit_score,
                active,
                created_at
            )
        VALUES
            (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?, ?, NOW()
            )
    ");

    if (!$stmt) {
        throw new Exception($conn->error);
    }

    $stmt->bind_param(
        "isssssssssddssssssdssssssii",
        $user_id,
        $gender,
        $dob,
        $phone,
        $bank_name,
        $bank_account,
        $email,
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
        $nin,
        $loan_limit,
        $id_front,
        $id_back,
        $stock,
        $license,
        $applicant_signature,
        $hashedPassword,
        $credit_score,
        $active
    );

    if (!$stmt->execute()) {
        throw new Exception($stmt->error);
    }

    $customer_id = $stmt->insert_id;
    $stmt->close();

    // Who referred this client: a loan officer, an ESO, "Other" (typed) or
    // "None". An invalid answer is left unrecorded rather than failing sign-up.
    referral_save($conn, (int)$customer_id, referral_parse_choice(
        $conn,
        (string)($_POST['referred_by'] ?? ''),
        (string)($_POST['referral_other'] ?? '')
    ));

    // Have they had financial/business training? (Learning Notes go to those who haven't.)
    $business_training = learning_parse_training($_POST['business_training'] ?? '');
    if ($business_training !== null) {
        $stmt = $conn->prepare("UPDATE customers SET business_training = ? WHERE id = ?");
        $stmt->bind_param("ii", $business_training, $customer_id);
        $stmt->execute();
        $stmt->close();
    }

    $conn->commit();

    // Score them with the photos and licence just uploaded.
    credit_refresh_new_client($conn, (int)$user_id);

    // Tell the lead loan officer (Esther Kayondo) after the response is sent.
    require_once dirname(__DIR__) . '/includes/loan_notifications.php';
    loan_notify_registration(
        $conn,
        'New client registration - ' . trim($fname . ' ' . $lname),
        'New client registration',
        '<p>A new client registered on the website.</p>',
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

    jsonResponse("success", "Registration completed successfully.", 200, [
        "redirect" => "../index.php",
        "delay" => 2000,
        "user_id" => $user_id,
        "customer_id" => $customer_id
    ]);

} catch (Throwable $e) {
    if ($conn instanceof mysqli) {
        $conn->rollback();
    }

    error_log("Customer registration failed: " . $e->getMessage());

    jsonResponse("error", "Registration failed: " . $e->getMessage(), 500);
}
?>

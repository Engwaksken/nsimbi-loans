<?php
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json');

$email = sanitize($conn, $_POST['email'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        'success' => false,
        'message' => 'Please provide a valid email.'
    ]);
    exit;
}

$ex_stmt = $conn->prepare("SELECT id FROM form_submissions WHERE form_type = 'newsletter' AND email = ? LIMIT 1");
$ex_stmt->bind_param('s', $email);
$ex_stmt->execute();
$ex = $ex_stmt->get_result();
$ex_stmt->close();

if ($ex && $ex->num_rows) {
    echo json_encode([
        'success' => true,
        'message' => 'Already subscribed! Thank you.'
    ]);
    exit;
}

$ins = $conn->prepare("INSERT INTO form_submissions (form_type, email) VALUES ('newsletter', ?)");
$ins->bind_param('s', $email);
$ins->execute();
$ins->close();

echo json_encode([
    'success' => true,
    'message' => 'Subscribed successfully! Welcome to the Nsimbi community.'
]);
exit;
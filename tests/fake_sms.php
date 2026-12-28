<?php
declare(strict_types=1);

/*
 * Stands in for the SMS provider in tests/payment_reminders_test.php:
 *   php -S 127.0.0.1:3398 tests/fake_sms.php
 * Records each request in <temp>/nsimbi_sms_test.log. Phone numbers decide the
 * answer: ending 04 is refused with status 403, ending 05 is a server error.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$key = $_SERVER['HTTP_APIKEY'] ?? '';
file_put_contents(sys_get_temp_dir() . '/nsimbi_sms_test.log', json_encode(['path' => $path, 'get' => $_GET, 'post' => $_POST, 'key' => $key,
    'json' => json_decode((string)file_get_contents('php://input'), true), 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '']) . "\n", FILE_APPEND);

if ($path === '/custom') {
    exit(($_REQUEST['pass'] ?? '') === 'p&ss' ? 'OK 1701' : 'Wrong password ' . ($_REQUEST['pass'] ?? ''));
}
if ($path === '/json') { // answers 200 even when it refuses, as EgoSMS does
    exit(str_contains(file_get_contents('php://input') . json_encode(getallheaders()), 'good-key') ? '{"status": "success", "Status": "OK"}' : '{"status": "error", "Status": "Failed"}');
}
if ($key !== 'at-key') {
    http_response_code(401);
    exit('The supplied authentication is invalid');
}
header('Content-Type: application/json');
if ($path === '/user') {
    exit('{"UserData":{"balance":"UGX 1785.50"}}');
}
$to = (string)($_POST['to'] ?? '');
if (str_ends_with($to, '05')) {
    http_response_code(502);
    exit('Bad gateway');
}
[$code, $status] = str_ends_with($to, '04') ? [403, 'InvalidPhoneNumber'] : [101, 'Success'];
exit(json_encode(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [
    ['statusCode' => $code, 'number' => $to, 'status' => $status, 'cost' => 'UGX 25.0000', 'messageId' => 'ATXid_1']]]]));

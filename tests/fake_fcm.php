<?php
declare(strict_types=1);

/*
 * Stands in for Google in tests/push_test.php:  php -S 127.0.0.1:3397 tests/fake_fcm.php
 * Records each message in <temp>/nsimbi_fcm_test.log. Phone tokens decide the
 * answer: starting "gone" has uninstalled the app, starting "down" is a server error.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$dir = sys_get_temp_dir();
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/token') {
    [$head, $claims, $sig] = explode('.', (string)($_POST['assertion'] ?? '')) + ['', '', ''];
    $raw = static fn(string $s): string => (string)base64_decode(strtr($s, '-_', '+/'));
    $c = json_decode($raw($claims), true) ?: [];
    if (openssl_verify("{$head}.{$claims}", $raw($sig), (string)file_get_contents("{$dir}/nsimbi_fcm_test.pub"), OPENSSL_ALGO_SHA256) !== 1
        || ($c['scope'] ?? '') !== 'https://www.googleapis.com/auth/firebase.messaging' || ($c['exp'] ?? 0) <= time()) {
        http_response_code(400);
        exit('{"error":"invalid_grant","error_description":"Invalid JWT Signature."}');
    }
    exit('{"access_token":"ya29.test","expires_in":3599,"token_type":"Bearer"}');
}
if ($_SERVER['REQUEST_URI'] !== '/v1/projects/nsimbi-test/messages:send' || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ya29.test') {
    http_response_code(401);
    exit('{"error":{"code":401,"message":"Bad credentials","status":"UNAUTHENTICATED"}}');
}
$m = json_decode((string)file_get_contents('php://input'), true)['message'] ?? [];
file_put_contents("{$dir}/nsimbi_fcm_test.log", json_encode($m) . "\n", FILE_APPEND);
if (str_starts_with($m['token'], 'gone')) {
    http_response_code(404);
    exit('{"error":{"code":404,"message":"Requested entity was not found.","status":"NOT_FOUND","details":[{"@type":"type.googleapis.com/google.firebase.fcm.v1.FcmError","errorCode":"UNREGISTERED"}]}}');
}
if (str_starts_with($m['token'], 'down')) {
    http_response_code(503);
    exit('{"error":{"code":503,"message":"The service is currently unavailable.","status":"UNAVAILABLE"}}');
}
exit('{"name":"projects/nsimbi-test/messages/1"}');

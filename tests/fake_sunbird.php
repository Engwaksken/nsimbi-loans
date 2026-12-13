<?php
declare(strict_types=1);

/*
 * Stands in for api.sunbird.ai in tests/voice_guide_test.php:
 *   php -S 127.0.0.1:3398 tests/fake_sunbird.php
 * The voice is a tone with half a second of silence at each end, about as long
 * as the words would take to say. Tokens: "good-token" works; "busy-token" is
 * accepted but always busy; anything else is refused.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$token = preg_replace('/^Bearer /', '', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if (!in_array($token, ['good-token', 'busy-token'], true)) {
    http_response_code(401);
    exit('{"detail":"Could not validate credentials"}');
}
if ($path === '/auth/me') {
    exit('{"username":"test"}');
}
if ($token === 'busy-token') {
    http_response_code(503);
    exit('{"detail":"starting"}');
}
$in = json_decode((string)file_get_contents('php://input'), true);
$women = ['lug' => ['Namuli', 'Nakato', 'Babirye', 'Nalukwago'], 'swa' => ['Rehema']];
if ($path !== '/tasks/audio/speech' || !in_array($in['voice'], $women[$in['language']] ?? [], true) || $in['response_mode'] !== 'stream' || str_contains($in['text'], '’')) {
    http_response_code(422);
    exit('{"detail":"bad request"}');
}
$rate = 24000;
$n = (int)(strlen($in['text']) / 14 * $rate);
$pitch = 200 + $in['seed'] % 97 + 20 * strlen($in['voice']);
$quiet = str_repeat("\0\0", $rate / 2);
$sound = '';
for ($i = 0; $i < $n; $i++) {
    $sound .= pack('v', (int)(9000 * sin(2 * M_PI * $pitch * $i / $rate)) & 0xFFFF);
}
$data = $quiet . $sound . $quiet;
header('Content-Type: audio/wav');
// A streamed WAV does not know its length.
echo 'RIFF', pack('V', 0xFFFFFFFF), 'WAVEfmt ', pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16), 'data', pack('V', 0xFFFFFFFF), $data;

<?php
declare(strict_types=1);

/**
 * Checks the voice guide recordings (admin System > App Voices).
 *
 *   php -S 127.0.0.1:3398 tests/fake_sunbird.php
 *   SUNBIRD_URL=http://127.0.0.1:3398 APP_KEY=test DB_HOST=127.0.0.1 DB_PORT=3399 DB_USER=root DB_NAME=voice_test php tests/voice_guide_test.php
 *
 * It DROPS and creates tables, so it only runs when DB_NAME contains "test".
 * Nothing is sent to Sunbird. Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$dbName = (string)(getenv('DB_NAME') ?: '');
if (!str_contains(strtolower($dbName), 'test') || !str_contains((string)getenv('SUNBIRD_URL'), '127.0.0.1')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain \"test\" and SUNBIRD_URL must be the fake server on 127.0.0.1.\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli((string)(getenv('DB_HOST') ?: '127.0.0.1'), (string)getenv('DB_USER'), (string)(getenv('DB_PASS') ?: ''), $dbName, (int)(getenv('DB_PORT') ?: 3306));
$conn->set_charset('utf8mb4');
$conn->query('DROP TABLE IF EXISTS voice_guide_settings, voice_recordings, voice_words');

// As made by the first version, to check it is brought up to date.
$conn->query('CREATE TABLE voice_recordings (lang VARCHAR(5) NOT NULL, prompt VARCHAR(60) NOT NULL, words TEXT NOT NULL, voice VARCHAR(40) NOT NULL,
    file VARCHAR(120) NOT NULL, seconds DECIMAL(6,1) NOT NULL, needs_listen TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (lang, prompt)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

require dirname(__DIR__) . '/includes/voice_guide.php';

$failed = 0;
function check(string $what, bool $ok, mixed $got = null): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    $failed += $ok ? 0 : 1;
}
function failure(callable $f): string
{
    try {
        $f();
        return '';
    } catch (RuntimeException $e) {
        return get_class($e);
    }
}

$made = [];
$prompts = voice_prompts();
$all = count($prompts);
check('every prompt has Luganda and Kiswahili words', !array_filter($prompts, static fn($p) => $p['lg'] === '' || $p['sw'] === ''));

echo "Token\n";
check('needed before recording', failure(fn() => voice_record($conn, 'lg', 'done')) === 'VoiceTokenException');
check('a refused token is not saved', failure(fn() => voice_token_save($conn, 'wrong')) === 'VoiceTokenException' && voice_setting($conn, 'token') === '');
check('rubbish is refused', failure(fn() => voice_token_save($conn, "two words")) === 'RuntimeException');
voice_token_save($conn, " Bearer good-token\n");
check('a good one is saved without "Bearer"', voice_token($conn) === 'good-token');
check('and stored encrypted', !str_contains(voice_setting($conn, 'token'), 'good-token'));
$jwt = 'x.' . rtrim(strtr(base64_encode('{"exp":1800000000}'), '+/', '-_'), '=') . '.y';
check('expiry is read from a JWT', voice_token_expiry($jwt) === 1800000000 && voice_token_expiry('good-token') === null);

echo "Recordings\n";
check('all missing at first', count(voice_missing($conn, 'lg')) === $all && count(voice_missing($conn, 'sw')) === $all);
$r = voice_record($conn, 'lg', 'done');
$made[] = $r['file'];
$wav = (string)file_get_contents(voice_dir() . '/' . $r['file']);
$f = unpack('vformat/vchannels/Vrate', $wav, 20);
$expected = strlen($prompts['done']['lg']) / 14;
check('saved as mu-law mono 24 kHz', $f === ['format' => 7, 'channels' => 1, 'rate' => 24000], $f);
check('sizes in the file are right', unpack('V', $wav, 4)[1] === strlen($wav) - 8 && in_array(strlen($wav) - 58 - unpack('V', $wav, 54)[1], [0, 1], true));
check('silence trimmed to about an eighth of a second', abs($r['seconds'] - $expected - 0.25) < 0.1, [$r['seconds'], $expected]);
check('length looks right, so nothing to check', $r['needs_listen'] === false);
check('one fewer missing', count(voice_missing($conn, 'lg')) === $all - 1);
$r2 = voice_record($conn, 'lg', 'done');
$made[] = $r2['file'];
check('recording again gives a new file and removes the old', $r2['file'] !== $r['file'] && !is_file(voice_dir() . '/' . $r['file']));
check('unknown prompt or language refused', failure(fn() => voice_record($conn, 'lg', 'nope')) === 'RuntimeException' && failure(fn() => voice_record($conn, 'fr', 'done')) === 'RuntimeException');

echo "Voices\n";
check('men and others are refused', failure(fn() => voice_choose($conn, 'lg', 'Kato')) === 'RuntimeException' && failure(fn() => voice_sample($conn, 'sw', 'Salim')) === 'RuntimeException');
$made[] = $s = voice_sample($conn, 'lg', 'Nakato');
check('a sample is made once', is_file(voice_dir() . '/' . $s) && voice_sample($conn, 'lg', 'Nakato') === $s);
voice_choose($conn, 'lg', 'Nakato');
check('another voice: everything is to be recorded again', count(voice_missing($conn, 'lg')) === $all);

echo "For phones\n";
check('nothing until switched on', json_encode(voice_manifest($conn)) === '{"lg":{},"sw":{}}', voice_manifest($conn));
voice_setting_set($conn, 'live', '1');
check('then the words and their file', json_encode(voice_manifest($conn)) === json_encode(['lg' => [$prompts['done']['lg'] => $r2['file']], 'sw' => new stdClass()]), voice_manifest($conn));

echo "Changed words\n";
$app = $prompts['done']['lg'];
$made[] = $before = voice_record($conn, 'lg', 'done')['file'];
$e = voice_words_save($conn, 'lg', 'done', "  Kiwedde,\n weebale   nnyo ssebo ne nnyabo. ");
check('saved tidily and to be recorded again', $e === ['words' => 'Kiwedde, weebale nnyo ssebo ne nnyabo.', 'edited' => true, 'missing' => true], $e);
check('phones keep the earlier recording meanwhile', (voice_manifest($conn)['lg']->{$app} ?? '') === $before);
$made[] = $new = voice_record($conn, 'lg', 'done')['file'];
check('then recorded', $new !== $before && !in_array('done', voice_missing($conn, 'lg'), true));
check('phones find it by the words the app knows', (array)voice_manifest($conn)['lg'] === [$app => $new], voice_manifest($conn));
check('empty, or the app\'s words, undoes it', voice_words_save($conn, 'lg', 'done', '') === ['words' => $app, 'edited' => false, 'missing' => true]
    && voice_words_save($conn, 'lg', 'done', $app)['edited'] === false);
check('only editable languages, real prompts and real words', failure(fn() => voice_words_save($conn, 'fr', 'done', 'Bien')) === 'RuntimeException'
    && failure(fn() => voice_words_save($conn, 'lg', 'nope', 'Kale')) === 'RuntimeException'
    && failure(fn() => voice_words_save($conn, 'lg', 'done', '...')) === 'RuntimeException'
    && failure(fn() => voice_words_save($conn, 'lg', 'done', "\xff")) === 'RuntimeException'
    && failure(fn() => voice_words_save($conn, 'lg', 'done', str_repeat('a', 1001))) === 'RuntimeException');
voice_words_save($conn, 'lg', 'done', 'Kale nnyo');
$conn->query("UPDATE voice_words SET app_words = 'earlier words'");
check('dropped when the app\'s words have changed', voice_spoken_prompts($conn)['done']['lg'] === $app);

echo "Trouble\n";
voice_token_save($conn, 'busy-token');
check('busy: can be tried again', failure(fn() => voice_record($conn, 'sw', 'done')) === 'AiBusyException');
check('the earlier recording is kept', isset(voice_recordings($conn)['lg']['done']));
check('not a WAV', failure(fn() => voice_finish_wav(str_repeat('x', 100))) === 'RuntimeException');
$silent = 'RIFF' . pack('V', 2036) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16) . 'data' . pack('V', 2000) . str_repeat("\0", 2000);
check('silence', failure(fn() => voice_finish_wav($silent)) === 'RuntimeException');
voice_token_delete($conn);
check('token removed', failure(fn() => voice_token($conn)) === 'VoiceTokenException');

foreach ($made as $file) {
    @unlink(voice_dir() . '/' . $file);
}
echo $failed ? "{$failed} failed\n" : "All passed\n";
exit($failed ? 1 : 0);

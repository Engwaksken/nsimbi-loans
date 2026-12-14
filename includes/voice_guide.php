<?php
declare(strict_types=1);

/*
 * The mobile app's voice guide in Luganda and Kiswahili, recorded in a
 * woman's voice with Sunbird AI's text to speech (https://docs.sunbird.ai).
 *
 * An admin saves the access token and makes the recordings under
 * System > App Voices. The app never sees the token: it downloads the finished
 * recordings from voice_guide.php. Only the prompts' own words are sent to
 * Sunbird, nothing about members.
 *
 * The words come from includes/voice_prompts.json, written by the app's
 * tool/record_voice.py --export. The app plays a recording only when its words
 * match what the app shows, so re-export and record again after changing them.
 *
 * An admin can correct the Luganda that is spoken. The words on the app's
 * screens are built into it and stay as they are, so each recording also keeps
 * the app's own words, by which phones find it. A correction is dropped once the
 * app's words for that prompt change.
 */

require_once __DIR__ . '/ai_gateway.php';

const VOICE_LANGUAGES = [
    'lg' => ['label' => 'Luganda', 'code' => 'lug', 'voices' => ['Namuli', 'Nakato', 'Babirye', 'Nalukwago']],
    'sw' => ['label' => 'Kiswahili', 'code' => 'swa', 'voices' => ['Rehema']],
];
/** The prompt read in each voice so the admin can choose. */
const VOICE_SAMPLE_PROMPT = 'services';
/** Languages whose spoken words an admin may change. */
const VOICE_EDITABLE = ['lg', 'sw'];
const VOICE_MAX_LETTERS = 1000;

/** The token is missing, or Sunbird did not accept it. */
class VoiceTokenException extends RuntimeException
{
}

function voice_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query('CREATE TABLE IF NOT EXISTS voice_guide_settings (
        name VARCHAR(40) NOT NULL PRIMARY KEY,
        value TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $conn->query('CREATE TABLE IF NOT EXISTS voice_recordings (
        lang VARCHAR(5) NOT NULL,
        prompt VARCHAR(60) NOT NULL,
        words TEXT NOT NULL,
        voice VARCHAR(40) NOT NULL,
        file VARCHAR(120) NOT NULL,
        seconds DECIMAL(6,1) NOT NULL,
        needs_listen TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (lang, prompt)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // words: the app's own; spoken: what was said instead, if an admin changed it.
    if ($conn->query("SHOW COLUMNS FROM voice_recordings LIKE 'spoken'")->num_rows === 0) {
        try {
            $conn->query('ALTER TABLE voice_recordings ADD COLUMN spoken TEXT NULL AFTER words');
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1060) { // another request has just added it
                throw $e;
            }
        }
    }
    $conn->query('CREATE TABLE IF NOT EXISTS voice_words (
        lang VARCHAR(5) NOT NULL,
        prompt VARCHAR(60) NOT NULL,
        app_words TEXT NOT NULL,
        words TEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (lang, prompt)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $done = true;
}

function voice_setting(mysqli $conn, string $name, string $default = ''): string
{
    voice_ensure_schema($conn);
    $stmt = $conn->prepare('SELECT value FROM voice_guide_settings WHERE name = ?');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['value'] : $default;
}

function voice_setting_set(mysqli $conn, string $name, string $value): void
{
    voice_ensure_schema($conn);
    $stmt = $conn->prepare('INSERT INTO voice_guide_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->bind_param('ss', $name, $value);
    $stmt->execute();
    $stmt->close();
}

/* ---------------- Token ---------------- */

/** Checks the token with Sunbird, then stores it encrypted. */
function voice_token_save(mysqli $conn, string $token): void
{
    $token = trim(preg_replace('/^Bearer\s+/i', '', trim($token)) ?? '');
    if ($token === '' || preg_match('/[^\x21-\x7e]/', $token)) {
        throw new RuntimeException('Paste the access token exactly as Sunbird shows it.');
    }
    voice_token_check($token);
    voice_setting_set($conn, 'token', ai_encrypt_key($token));
    voice_setting_set($conn, 'token_last4', substr($token, -4));
}

function voice_token(mysqli $conn): string
{
    $stored = voice_setting($conn, 'token');
    if ($stored === '') {
        throw new VoiceTokenException('Add the Sunbird access token first.');
    }
    try {
        return ai_decrypt_key($stored);
    } catch (RuntimeException $e) {
        throw new VoiceTokenException('The saved Sunbird token cannot be read (was APP_KEY or JWT_SECRET changed?). Paste it again.');
    }
}

function voice_token_delete(mysqli $conn): void
{
    voice_setting_set($conn, 'token', '');
    voice_setting_set($conn, 'token_last4', '');
}

function voice_token_check(string $token): void
{
    voice_http('GET', '/auth/me', $token);
}

/** When a token says it stops working (a JWT's "exp"), or null. */
function voice_token_expiry(string $token): ?int
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    $claims = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
    return is_array($claims) && is_numeric($claims['exp'] ?? null) ? (int)$claims['exp'] : null;
}

/* ---------------- Sunbird ---------------- */

/** Returns the raw answer. SUNBIRD_URL is only set when testing. */
function voice_http(string $method, string $path, string $token, ?array $payload = null): string
{
    $ch = curl_init((getenv('SUNBIRD_URL') ?: 'https://api.sunbird.ai') . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => $payload === null ? 30 : 150,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        error_log("Sunbird request to {$path} failed: {$err}");
        throw new AiBusyException('Could not reach Sunbird.');
    }
    if ($code === 401 || $code === 403) {
        throw new VoiceTokenException('Sunbird did not accept the access token. It may have expired: get a new one and paste it again.');
    }
    if ($code === 429 || $code >= 500) {
        throw new AiBusyException("Sunbird is busy (HTTP {$code}). Try again in a few minutes.");
    }
    if ($code < 200 || $code >= 300) {
        error_log("Sunbird HTTP {$code}: " . substr((string)$body, 0, 500));
        throw new RuntimeException("Sunbird refused the request (HTTP {$code}).");
    }
    return (string)$body;
}

/**
 * Trims the silence at the ends of a 16-bit mono WAV, evens the loudness and
 * packs it to half the size (8-bit mu-law WAV), which phones can play.
 *
 * @return array{0: string, 1: float} the WAV and its length in seconds
 */
function voice_finish_wav(string $wav): array
{
    $bad = static fn(string $why) => new RuntimeException("Sunbird's recording could not be used: {$why}.");
    if (strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') {
        throw $bad('it is not a WAV file');
    }
    $fmt = null;
    $data = null;
    for ($at = 12; $at + 8 <= strlen($wav);) {
        $id = substr($wav, $at, 4);
        $size = unpack('V', $wav, $at + 4)[1];
        if ($id === 'fmt ' && $at + 24 <= strlen($wav)) {
            $fmt = unpack('vformat/vchannels/Vrate/Vbytes/valign/vbits', $wav, $at + 8);
        } elseif ($id === 'data') {
            $data = substr($wav, $at + 8, $size); // a streamed file can claim more than it holds
            break;
        }
        $at += 8 + $size + ($size % 2);
    }
    if (!$fmt || $data === null || $fmt['channels'] !== 1 || $fmt['bits'] !== 16 || $fmt['rate'] < 8000) {
        throw $bad('expected 16-bit mono sound');
    }
    $samples = array_values(unpack('v*', substr($data, 0, strlen($data) & ~1)) ?: []);
    $peak = 0;
    foreach ($samples as $i => $v) {
        if ($v > 32767) {
            $samples[$i] = $v -= 65536;
        }
        $peak = max($peak, abs($v));
    }
    if ($peak < 500) {
        throw $bad('it is silent');
    }
    $count = count($samples);
    $first = 0;
    $last = $count - 1;
    while (abs($samples[$first]) <= $peak * 0.02) {
        $first++;
    }
    while (abs($samples[$last]) <= $peak * 0.02) {
        $last--;
    }
    $pad = intdiv($fmt['rate'], 8);
    $first = max(0, $first - $pad);
    $last = min($count - 1, $last + $pad);

    $gain = 29000 / $peak;
    $out = '';
    for ($i = $first; $i <= $last; $i++) {
        $v = (int)($samples[$i] * $gain);
        // G.711 mu-law
        $sign = $v < 0 ? 0x80 : 0;
        $v = min(abs($v), 32635) + 132;
        $exp = 7;
        for ($mask = 0x4000; $exp > 0 && !($v & $mask); $mask >>= 1) {
            $exp--;
        }
        $out .= chr(~($sign | ($exp << 4) | (($v >> ($exp + 3)) & 0x0F)) & 0xFF);
    }
    $n = strlen($out);
    $body = 'WAVEfmt ' . pack('VvvVVvvv', 18, 7, 1, $fmt['rate'], $fmt['rate'], 1, 8, 0)
        . 'fact' . pack('VV', 4, $n) . 'data' . pack('V', $n) . $out . ($n % 2 ? "\0" : '');
    return ['RIFF' . pack('V', strlen($body)) . $body, $n / $fmt['rate']];
}

/** @return array{0: string, 1: float} a finished WAV and its length in seconds */
function voice_synthesize(string $token, string $words, string $lang, string $voice, int $seed = 7): array
{
    return voice_finish_wav(voice_http('POST', '/tasks/audio/speech', $token, [
        'text'          => str_replace('’', "'", $words),
        'voice'         => $voice,
        'language'      => VOICE_LANGUAGES[$lang]['code'],
        'response_mode' => 'stream',
        'seed'          => $seed,
    ]));
}

/* ---------------- Recordings ---------------- */

/** @return array<string, array{en: string, lg: string, sw: string}> */
function voice_prompts(): array
{
    static $prompts = null;
    return $prompts ??= json_decode((string)file_get_contents(__DIR__ . '/voice_prompts.json'), true, 8, JSON_THROW_ON_ERROR);
}

/** The prompts as they are to be spoken: the app's words with the admin's changes. */
function voice_spoken_prompts(mysqli $conn): array
{
    voice_ensure_schema($conn);
    $prompts = voice_prompts();
    foreach ($conn->query('SELECT lang, prompt, app_words, words FROM voice_words')->fetch_all(MYSQLI_ASSOC) as $e) {
        if (in_array($e['lang'], VOICE_EDITABLE, true) && ($prompts[$e['prompt']][$e['lang']] ?? '') === $e['app_words']) {
            $prompts[$e['prompt']][$e['lang']] = $e['words'];
        }
    }
    return $prompts;
}

/**
 * Changes what is said for a prompt. Empty, or the app's own words, undoes the
 * change. Phones keep the earlier recording until it is recorded again.
 *
 * @return array{words: string, edited: bool, missing: bool}
 */
function voice_words_save(mysqli $conn, string $lang, string $prompt, string $words): array
{
    $app = in_array($lang, VOICE_EDITABLE, true) ? (voice_prompts()[$prompt][$lang] ?? '') : '';
    if ($app === '') {
        throw new RuntimeException('These words cannot be changed here.');
    }
    $words = preg_replace('/\s+/u', ' ', $words);
    if ($words === null || preg_match('/\p{Cc}/u', $words)) {
        throw new RuntimeException('The words contain characters that cannot be read. Type them again.');
    }
    $words = trim($words);
    if (mb_strlen($words) > VOICE_MAX_LETTERS) {
        throw new RuntimeException('That is too long for one recording. Use at most ' . VOICE_MAX_LETTERS . ' letters.');
    }
    if ($words !== '' && !preg_match('/\p{L}/u', $words)) {
        throw new RuntimeException('Write the words to be spoken.');
    }
    voice_ensure_schema($conn);
    $edited = $words !== '' && $words !== $app;
    if ($edited) {
        $stmt = $conn->prepare('REPLACE INTO voice_words (lang, prompt, app_words, words) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('ssss', $lang, $prompt, $app, $words);
    } else {
        $stmt = $conn->prepare('DELETE FROM voice_words WHERE lang = ? AND prompt = ?');
        $stmt->bind_param('ss', $lang, $prompt);
    }
    $stmt->execute();
    $stmt->close();
    return ['words' => $edited ? $words : $app, 'edited' => $edited, 'missing' => in_array($prompt, voice_missing($conn, $lang), true)];
}

function voice_dir(): string
{
    $dir = dirname(__DIR__) . '/storage/voice_guide';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the storage/voice_guide folder on the server.');
    }
    return $dir;
}

function voice_write(string $file, string $bytes): void
{
    $path = voice_dir() . '/' . $file;
    if (@file_put_contents($path . '.part', $bytes) !== strlen($bytes) || !rename($path . '.part', $path)) {
        @unlink($path . '.part');
        throw new RuntimeException('Could not save the recording on the server. Check the disk space.');
    }
}

/** The voice chosen for a language. */
function voice_chosen(mysqli $conn, string $lang): string
{
    $voice = voice_setting($conn, 'voice_' . $lang);
    return in_array($voice, VOICE_LANGUAGES[$lang]['voices'], true) ? $voice : VOICE_LANGUAGES[$lang]['voices'][0];
}

function voice_require(string $lang, string $voice): void
{
    if (!in_array($voice, VOICE_LANGUAGES[$lang]['voices'] ?? [], true)) {
        throw new RuntimeException('Choose one of the voices listed.');
    }
}

function voice_choose(mysqli $conn, string $lang, string $voice): void
{
    voice_require($lang, $voice);
    voice_setting_set($conn, 'voice_' . $lang, $voice);
}

/** The short recording used to compare voices, made the first time. Returns its file name. */
function voice_sample(mysqli $conn, string $lang, string $voice): string
{
    voice_require($lang, $voice);
    $words = voice_prompts()[VOICE_SAMPLE_PROMPT][$lang];
    $file = "sample_{$lang}_{$voice}_" . substr(sha1($words), 0, 8) . '.wav';
    if (!is_file(voice_dir() . '/' . $file)) {
        voice_write($file, voice_synthesize(voice_token($conn), $words, $lang, $voice)[0]);
    }
    return $file;
}

/** @return array<string, array<string, array>> recordings by language and prompt whose file is there */
function voice_recordings(mysqli $conn): array
{
    voice_ensure_schema($conn);
    $found = array_fill_keys(array_keys(VOICE_LANGUAGES), []);
    foreach ($conn->query('SELECT * FROM voice_recordings')->fetch_all(MYSQLI_ASSOC) as $r) {
        if (isset($found[$r['lang']]) && is_file(voice_dir() . '/' . $r['file'])) {
            $found[$r['lang']][$r['prompt']] = $r;
        }
    }
    return $found;
}

/**
 * Prompts with no recording of their present words in the chosen voice.
 *
 * @return list<string>
 */
function voice_missing(mysqli $conn, string $lang): array
{
    $have = voice_recordings($conn)[$lang];
    $voice = voice_chosen($conn, $lang);
    $missing = [];
    $app = voice_prompts();
    foreach (voice_spoken_prompts($conn) as $key => $words) {
        $r = $have[$key] ?? null;
        if ($words[$lang] !== '' && (!$r || $r['words'] !== $app[$key][$lang] || ($r['spoken'] ?? $r['words']) !== $words[$lang] || $r['voice'] !== $voice)) {
            $missing[] = (string)$key;
        }
    }
    return $missing;
}

/** Records one prompt in the chosen voice, replacing any earlier recording. */
function voice_record(mysqli $conn, string $lang, string $prompt): array
{
    $app = isset(VOICE_LANGUAGES[$lang]) ? (voice_prompts()[$prompt][$lang] ?? '') : '';
    if ($app === '') {
        throw new RuntimeException('There is no such prompt.');
    }
    $words = voice_spoken_prompts($conn)[$prompt][$lang];
    $voice = voice_chosen($conn, $lang);
    $old = voice_recordings($conn)[$lang][$prompt] ?? null;
    // Asked for the same one again: let it come out differently.
    $again = $old && ($old['spoken'] ?? $old['words']) === $words && $old['voice'] === $voice;
    [$wav, $seconds] = voice_synthesize(voice_token($conn), $words, $lang, $voice, $again ? random_int(1, 1000000) : 7);
    // Speech is about 8 to 22 letters a second: outside that, words were
    // probably dropped or repeated.
    $rate = mb_strlen($words) / max($seconds, 0.1);
    $listen = $rate < 6 || $rate > 26 ? 1 : 0;
    // The name follows the sound, so phones never keep an old one.
    $file = "{$lang}_{$prompt}_" . substr(sha1($wav), 0, 12) . '.wav';
    voice_write($file, $wav);
    $seconds = round($seconds, 1);
    $spoken = $words === $app ? null : $words;
    $stmt = $conn->prepare('REPLACE INTO voice_recordings (lang, prompt, words, spoken, voice, file, seconds, needs_listen) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('ssssssdi', $lang, $prompt, $app, $spoken, $voice, $file, $seconds, $listen);
    $stmt->execute();
    $stmt->close();
    if ($old && $old['file'] !== $file) {
        @unlink(voice_dir() . '/' . $old['file']);
    }
    return ['file' => $file, 'seconds' => $seconds, 'needs_listen' => (bool)$listen];
}

/** Whether phones may download the recordings. */
function voice_is_live(mysqli $conn): bool
{
    return voice_setting($conn, 'live', '0') === '1';
}

/** What the app downloads: language => the app's own words => file name. Empty when switched off. */
function voice_manifest(mysqli $conn): array
{
    $out = [];
    foreach (array_keys(VOICE_LANGUAGES) as $lang) {
        $out[$lang] = new stdClass();
    }
    if (voice_is_live($conn)) {
        foreach (voice_recordings($conn) as $lang => $list) {
            foreach ($list as $r) {
                $out[$lang]->{$r['words']} = $r['file'];
            }
        }
    }
    return $out;
}

/** Sends a recording and ends the request. Ranges let browsers play it. */
function voice_send_file(string $file, string $cache): void
{
    $path = voice_dir() . '/' . $file;
    if (!preg_match('/^[A-Za-z0-9_]+\.wav$/D', $file) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    $size = filesize($path);
    $from = 0;
    $to = $size - 1;
    if (preg_match('/^bytes=(\d+)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && (int)$m[1] < $size) {
        $from = (int)$m[1];
        $to = $m[2] !== '' ? max($from, min((int)$m[2], $to)) : $to;
        http_response_code(206);
        header("Content-Range: bytes {$from}-{$to}/{$size}");
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: audio/wav');
    header('Content-Length: ' . ($to - $from + 1));
    header('Accept-Ranges: bytes');
    header('Cache-Control: ' . $cache);
    header('X-Content-Type-Options: nosniff');
    echo file_get_contents($path, false, null, $from, $to - $from + 1);
    exit;
}

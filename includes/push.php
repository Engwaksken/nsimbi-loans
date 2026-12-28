<?php
declare(strict_types=1);

/*
 * Notifications on phones with the Nsimbi app, through Firebase Cloud Messaging.
 *
 * On once FCM_CREDENTIALS in .env names the Firebase service account key file.
 * That file is a secret: keep it outside the web folder. The app registers its
 * phone after sign-in (api.php push_register) and removes it on sign-out.
 */

const PUSH_ROLES = [3, 4, 5]; // clients, staff borrowers, startups: accounts that repay loans
const PUSH_CHANNEL = 'payments'; // made by the app, see MainActivity.kt
const PUSH_PHONES_PER_USER = 5;

function push_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->query("
        CREATE TABLE IF NOT EXISTS push_tokens (
            token_hash CHAR(64) NOT NULL PRIMARY KEY,
            token TEXT NOT NULL,
            user_id INT NOT NULL,
            platform VARCHAR(10) NOT NULL DEFAULT 'android',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_push_tokens_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Link a phone to an account. A phone belongs to whoever signed in on it last. */
function push_register(mysqli $conn, int $userId, string $token, string $platform): void
{
    push_ensure_schema($conn);
    $hash = hash('sha256', $token);
    $platform = $platform === 'ios' ? 'ios' : 'android';
    $stmt = $conn->prepare('INSERT INTO push_tokens (token_hash, token, user_id, platform) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), platform = VALUES(platform), seen_at = NOW()');
    $stmt->bind_param('ssis', $hash, $token, $userId, $platform);
    $stmt->execute();
    $stmt->close();
    // Keep the newest few phones, so old ones do not pile up.
    $old = $conn->query("SELECT token_hash FROM push_tokens WHERE user_id = {$userId} ORDER BY seen_at DESC, token_hash = '{$hash}' DESC LIMIT 100 OFFSET " . PUSH_PHONES_PER_USER);
    foreach ($old->fetch_all(MYSQLI_ASSOC) as $row) {
        push_forget($conn, $row['token_hash']);
    }
}

function push_unregister(mysqli $conn, int $userId, string $token): void
{
    push_ensure_schema($conn);
    push_forget($conn, hash('sha256', $token), $userId);
}

function push_forget(mysqli $conn, string $hash, ?int $userId = null): void
{
    $stmt = $conn->prepare('DELETE FROM push_tokens WHERE token_hash = ? AND user_id = COALESCE(?, user_id)');
    $stmt->bind_param('si', $hash, $userId);
    $stmt->execute();
    $stmt->close();
}

/** The Firebase service account, or null when notifications are not set up. */
function push_credentials(): ?array
{
    $file = (string)(getenv('FCM_CREDENTIALS') ?: '');
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        return null;
    }
    $c = json_decode((string)file_get_contents($file), true);
    foreach (['project_id', 'client_email', 'private_key', 'token_uri'] as $key) {
        if (!is_array($c) || !is_string($c[$key] ?? null) || $c[$key] === '') {
            return null;
        }
    }
    return $c;
}

/** '' when notifications can be sent, otherwise what is missing. */
function push_problem(): string
{
    if ((string)(getenv('FCM_CREDENTIALS') ?: '') === '') {
        return 'Not set up';
    }
    return push_credentials() === null ? 'The Firebase key file in FCM_CREDENTIALS is missing or not a service account key' : '';
}

/** @return array{0:int, 1:array, 2:string} HTTP code (0: no answer), JSON answer, connection error */
function push_http(string $url, string $body, array $headers): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $answer = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string)$answer, true);
    return [$answer === false ? 0 : $code, is_array($json) ? $json : [], $error];
}

/**
 * An access token from Google (good for an hour; kept for this run only).
 *
 * @throws DomainException when Google refuses the key or cannot be reached
 */
function push_access_token(array $c): string
{
    static $cache = [];
    $now = time();
    $key = $c['client_email'];
    if (($cache[$key][1] ?? 0) > $now + 60) {
        return $cache[$key][0];
    }
    $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $jwt = $b64('{"alg":"RS256","typ":"JWT"}') . '.' . $b64((string)json_encode([
        'iss' => $c['client_email'], 'aud' => $c['token_uri'], 'iat' => $now, 'exp' => $now + 3600,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
    ], JSON_UNESCAPED_SLASHES));
    $signature = '';
    if (!@openssl_sign($jwt, $signature, $c['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new DomainException('The private key in the Firebase key file cannot be used.');
    }
    [$code, $json, $error] = push_http($c['token_uri'], http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt . '.' . $b64($signature),
    ]), []);
    if ($code !== 200 || !is_string($json['access_token'] ?? null)) {
        throw new DomainException('Google did not accept the Firebase key: ' . (string)($json['error_description'] ?? $json['error'] ?? ($error ?: "error {$code}")));
    }
    $cache[$key] = [$json['access_token'], $now + (int)($json['expires_in'] ?? 3600)];
    return $cache[$key][0];
}

/**
 * Show a notification on every phone the account is signed in on. Phones that no
 * longer have the app are forgotten. A later one with the same $tag replaces the
 * earlier one on the phone.
 *
 * @return array{sent:int, failed:int, error:string} phones; failed ones may be tried again
 * @throws DomainException when nothing can be sent at all (see push_access_token)
 */
function push_send(mysqli $conn, array $c, int $userId, string $title, string $body, string $tag, array $data = []): array
{
    push_ensure_schema($conn);
    $out = ['sent' => 0, 'failed' => 0, 'error' => ''];
    $phones = $conn->query("SELECT token_hash, token FROM push_tokens WHERE user_id = {$userId}")->fetch_all(MYSQLI_ASSOC);
    if (!$phones) {
        return $out;
    }
    $access = push_access_token($c);
    // FCM_API_URL (server environment) points tests at a stand-in for Firebase.
    $url = (getenv('FCM_API_URL') ?: 'https://fcm.googleapis.com/') . 'v1/projects/' . rawurlencode($c['project_id']) . '/messages:send';
    foreach ($phones as $phone) {
        $message = [
            'token' => $phone['token'],
            'notification' => ['title' => $title, 'body' => $body],
            'data' => array_map('strval', $data) + ['tag' => $tag],
            'android' => [
                'priority' => 'HIGH',
                'ttl' => '43200s', // a phone that stays off all day gets the next day's instead
                // PRIVATE: a locked phone set to hide such things does not show the amount.
                'notification' => ['channel_id' => PUSH_CHANNEL, 'tag' => $tag, 'visibility' => 'PRIVATE'],
            ],
        ];
        [$code, $json, $error] = push_http($url, (string)json_encode(['message' => $message], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ['Authorization: Bearer ' . $access, 'Content-Type: application/json']);
        if ($code === 200) {
            $out['sent']++;
            continue;
        }
        $reason = (string)(array_column((array)($json['error']['details'] ?? []), 'errorCode')[0] ?? $json['error']['status'] ?? '');
        if (in_array($reason, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)) {
            push_forget($conn, $phone['token_hash']);
            continue;
        }
        $out['failed']++;
        $out['error'] = trim("{$reason} " . (string)($json['error']['message'] ?? ($error ?: "error {$code}")));
    }
    return $out;
}

<?php
declare(strict_types=1);

/*
 * SMS to clients through the provider set on System > SMS & Reminders.
 *
 * Africa's Talking is built in. "Other provider" calls any gateway that takes a
 * web address with the phone, message, username, key and sender in it. Every
 * message is kept in sms_log. A message with a dedupe key is sent once; if the
 * provider refused it, it may be tried again, SMS_MAX_ATTEMPTS times in all.
 */

require_once __DIR__ . '/yo_payments.php'; // yo_msisdn(): Uganda numbers as 2567XXXXXXXX

const SMS_PROVIDERS = ['africastalking' => "Africa's Talking", 'custom' => 'Other provider (web address)'];
const SMS_MAX_ATTEMPTS = 3;
const SMS_STATUS_LABELS = ['SENDING' => 'Sending', 'SENT' => 'Sent', 'FAILED' => 'Failed', 'UNKNOWN' => 'Unclear'];
const SMS_LATE_EMAIL = ['weekdays' => 'Every weekday', 'twice' => 'Mondays and Thursdays', 'weekly' => 'Mondays only', 'off' => 'Never'];
const SMS_DEFAULT_TEXT = 'Hello {name}, your Nsimbi Impact loan payment of {amount} is due {when} ({date}). Please pay on time to keep a good record.';

function sms_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->query("
        CREATE TABLE IF NOT EXISTS sms_settings (
            id TINYINT NOT NULL PRIMARY KEY,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            provider VARCHAR(20) NOT NULL DEFAULT 'africastalking',
            username VARCHAR(120) NOT NULL DEFAULT '',
            api_key VARCHAR(255) NOT NULL DEFAULT '',
            sender_id VARCHAR(20) NOT NULL DEFAULT '',
            custom_url TEXT NULL,
            custom_method VARCHAR(4) NOT NULL DEFAULT 'GET',
            custom_success VARCHAR(100) NOT NULL DEFAULT '',
            remind_days TINYINT NOT NULL DEFAULT 7,
            reminder_text TEXT NULL,
            staff_weekly TINYINT(1) NOT NULL DEFAULT 1,
            staff_late VARCHAR(10) NOT NULL DEFAULT 'weekdays',
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS sms_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(30) NOT NULL,
            loan_id INT NULL,
            dedupe_key VARCHAR(80) NULL,
            phone VARCHAR(20) NOT NULL,
            message TEXT NOT NULL,
            provider VARCHAR(20) NOT NULL,
            status VARCHAR(10) NOT NULL,
            attempts TINYINT NOT NULL DEFAULT 1,
            provider_ref VARCHAR(120) NULL,
            cost VARCHAR(30) NULL,
            detail VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_sms_log_dedupe (dedupe_key),
            KEY idx_sms_log_loan (loan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* ---------------------------------------------------------------------------
 | Settings
 * ------------------------------------------------------------------------- */

function sms_settings(mysqli $conn): array
{
    sms_ensure_schema($conn);
    $row = $conn->query('SELECT * FROM sms_settings WHERE id = 1')->fetch_assoc() ?: [];
    return [
        'enabled'        => (int)($row['enabled'] ?? 0) === 1,
        'provider'       => isset(SMS_PROVIDERS[$row['provider'] ?? '']) ? $row['provider'] : 'africastalking',
        'username'       => (string)($row['username'] ?? ''),
        'api_key'        => (string)($row['api_key'] ?? ''),
        'sender_id'      => (string)($row['sender_id'] ?? ''),
        'custom_url'     => (string)($row['custom_url'] ?? ''),
        'custom_method'  => ($row['custom_method'] ?? '') === 'POST' ? 'POST' : 'GET',
        'custom_success' => (string)($row['custom_success'] ?? ''),
        'remind_days'    => (int)($row['remind_days'] ?? 7),
        'reminder_text'  => trim((string)($row['reminder_text'] ?? '')) ?: SMS_DEFAULT_TEXT,
        'staff_weekly'   => (int)($row['staff_weekly'] ?? 1) === 1,
        'staff_late'     => isset(SMS_LATE_EMAIL[$row['staff_late'] ?? '']) ? $row['staff_late'] : 'weekdays',
    ];
}

/** '' when messages can be sent, otherwise what is missing. */
function sms_settings_problem(array $s): string
{
    if ($s['provider'] === 'africastalking') {
        return $s['username'] === '' || $s['api_key'] === '' ? "Enter the Africa's Talking username and API key." : '';
    }
    if (!str_starts_with(strtolower($s['custom_url']), 'https://') || !filter_var(preg_replace('/\{\w+\}/', 'x', $s['custom_url']), FILTER_VALIDATE_URL)) {
        return "Enter the provider's web address, starting with https://.";
    }
    if (!str_contains($s['custom_url'], '{phone}') || !str_contains($s['custom_url'], '{message}')) {
        return "The provider's web address must contain {phone} and {message}.";
    }
    return '';
}

/**
 * Save the settings. A blank API key keeps the saved one, unless the provider changed.
 *
 * @throws DomainException with a message for the admin
 */
function sms_settings_save(mysqli $conn, array $in, int $actorId): void
{
    $current = sms_settings($conn);
    $provider = (string)($in['provider'] ?? '');
    if (!isset(SMS_PROVIDERS[$provider])) {
        throw new DomainException('Choose an SMS provider.');
    }
    $key = trim((string)($in['api_key'] ?? ''));
    $new = [
        'provider'       => $provider,
        'username'       => trim((string)($in['username'] ?? '')),
        // Never hand one provider's key to another.
        'api_key'        => $key !== '' ? $key : ($provider === $current['provider'] ? $current['api_key'] : ''),
        'sender_id'      => trim((string)($in['sender_id'] ?? '')),
        'custom_url'     => trim((string)($in['custom_url'] ?? '')),
        'custom_method'  => ($in['custom_method'] ?? '') === 'POST' ? 'POST' : 'GET',
        'custom_success' => mb_substr(trim((string)($in['custom_success'] ?? '')), 0, 100),
        'reminder_text'  => trim((string)($in['reminder_text'] ?? '')) ?: SMS_DEFAULT_TEXT,
        'staff_late'     => (string)($in['staff_late'] ?? 'weekdays'),
    ];
    $enabled = !empty($in['enabled']) ? 1 : 0;
    $weekly = !empty($in['staff_weekly']) ? 1 : 0;
    $days = (int)($in['remind_days'] ?? 7);
    if ($days < 1 || $days > 14) {
        throw new DomainException('Start reminders between 1 and 14 days before the due date.');
    }
    if (mb_strlen($new['sender_id']) > 20 || mb_strlen($new['username']) > 120 || strlen($new['api_key']) > 255) {
        throw new DomainException('The username, key or sender ID is too long.');
    }
    if (mb_strlen($new['reminder_text']) > 400) {
        throw new DomainException('Keep the reminder message under 400 characters.');
    }
    if (!isset(SMS_LATE_EMAIL[$new['staff_late']])) {
        throw new DomainException('Choose how often the late payments email goes out.');
    }
    if ($enabled && ($problem = sms_settings_problem($new)) !== '') {
        throw new DomainException('SMS reminders cannot be switched on yet: ' . $problem);
    }
    $stmt = $conn->prepare('
        REPLACE INTO sms_settings (id, enabled, provider, username, api_key, sender_id, custom_url, custom_method, custom_success,
            remind_days, reminder_text, staff_weekly, staff_late, updated_by)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->bind_param('isssssssisisi', $enabled, $new['provider'], $new['username'], $new['api_key'], $new['sender_id'], $new['custom_url'],
        $new['custom_method'], $new['custom_success'], $days, $new['reminder_text'], $weekly, $new['staff_late'], $actorId);
    $stmt->execute();
    $stmt->close();
}

/* ---------------------------------------------------------------------------
 | Sending
 * ------------------------------------------------------------------------- */

/**
 * Send one message now and log it. With $dedupeKey the same message is never
 * sent twice, even by two runs at once.
 *
 * @return ?array{status:string, detail:string} null when it was already sent (or tried enough)
 */
function sms_send(mysqli $conn, array $s, string $phone, string $message, string $kind, int $loanId = 0, ?string $dedupeKey = null): ?array
{
    sms_ensure_schema($conn);
    $msisdn = yo_msisdn($phone);
    $logPhone = $msisdn !== '' ? $msisdn : mb_substr(trim($phone), 0, 20);
    $loan = $loanId > 0 ? $loanId : null;

    // Claim the message before sending it.
    $stmt = $conn->prepare("INSERT IGNORE INTO sms_log (kind, loan_id, dedupe_key, phone, message, provider, status) VALUES (?, ?, ?, ?, ?, ?, 'SENDING')");
    $stmt->bind_param('sissss', $kind, $loan, $dedupeKey, $logPhone, $message, $s['provider']);
    $stmt->execute();
    $id = $stmt->affected_rows > 0 ? (int)$stmt->insert_id : 0;
    $stmt->close();
    if ($id === 0) {
        $stmt = $conn->prepare("UPDATE sms_log SET id = LAST_INSERT_ID(id), status = 'SENDING', attempts = attempts + 1, phone = ?, message = ?, provider = ?
            WHERE dedupe_key = ? AND status = 'FAILED' AND attempts < " . SMS_MAX_ATTEMPTS);
        $stmt->bind_param('ssss', $logPhone, $message, $s['provider'], $dedupeKey);
        $stmt->execute();
        $id = $stmt->affected_rows > 0 ? (int)$conn->insert_id : 0;
        $stmt->close();
        if ($id === 0) {
            return null;
        }
    }

    try {
        $r = $msisdn === ''
            ? ['status' => 'FAILED', 'detail' => 'Not a Uganda mobile number.']
            : ($s['provider'] === 'custom' ? sms_send_custom($s, $msisdn, $message) : sms_send_africastalking($s, $msisdn, $message));
    } catch (Throwable $e) {
        $r = ['status' => 'UNKNOWN', 'detail' => $e->getMessage()];
    }
    // The answer may quote the request; never store or show the key.
    $detail = $r['detail'];
    foreach (array_filter([$s['api_key'], rawurlencode($s['api_key'])]) as $secret) {
        $detail = str_replace($secret, '***', $detail);
    }
    $detail = mb_strimwidth(mb_scrub($detail, 'UTF-8'), 0, 250, '...');
    $ref = isset($r['ref']) ? mb_substr((string)$r['ref'], 0, 120) : null;
    $cost = isset($r['cost']) ? mb_substr((string)$r['cost'], 0, 30) : null;
    $stmt = $conn->prepare('UPDATE sms_log SET status = ?, detail = ?, provider_ref = ?, cost = ? WHERE id = ?');
    $stmt->bind_param('ssssi', $r['status'], $detail, $ref, $cost, $id);
    $stmt->execute();
    $stmt->close();
    return ['status' => $r['status'], 'detail' => $detail];
}

/**
 * One HTTP call. An answer that never came, or a server error, is UNKNOWN: the
 * message may have gone out, so it is not sent again.
 *
 * @return array{0:int, 1:string, 2:?array} HTTP code, body, failure (null when answered)
 */
function sms_http(string $url, ?array $form, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($form !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        $neverSent = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
        return [0, '', ['status' => $neverSent ? 'FAILED' : 'UNKNOWN', 'detail' => 'The SMS provider could not be reached: ' . $error]];
    }
    if ($code < 200 || $code >= 300) {
        $said = trim(strip_tags((string)$body));
        return [$code, (string)$body, ['status' => $code >= 500 ? 'UNKNOWN' : 'FAILED',
            'detail' => "The SMS provider answered with error {$code}" . ($said !== '' ? ': ' . $said : '.')]];
    }
    return [$code, (string)$body, null];
}

/** Africa's Talking: the username "sandbox" uses the test site (their SDK does the same). */
function sms_africastalking_url(array $s, string $path): string
{
    // SMS_API_URL (server environment) points tests at a stand-in for the provider.
    return (getenv('SMS_API_URL') ?: 'https://api.' . ($s['username'] === 'sandbox' ? 'sandbox.' : '') . 'africastalking.com/version1/') . $path;
}

function sms_send_africastalking(array $s, string $msisdn, string $message): array
{
    $form = ['username' => $s['username'], 'to' => '+' . $msisdn, 'message' => $message];
    if ($s['sender_id'] !== '') {
        $form['from'] = $s['sender_id'];
    }
    [, $body, $failure] = sms_http(sms_africastalking_url($s, 'messaging'), $form, ['apikey: ' . $s['api_key'], 'Accept: application/json']);
    if ($failure) {
        return $failure;
    }
    $data = json_decode($body, true)['SMSMessageData'] ?? null;
    if (!is_array($data)) {
        return ['status' => 'UNKNOWN', 'detail' => "Africa's Talking gave an answer that could not be read."];
    }
    $to = $data['Recipients'][0] ?? null;
    if (!is_array($to)) {
        return ['status' => 'FAILED', 'detail' => (string)($data['Message'] ?? 'Not accepted.')];
    }
    // 100 processed, 101 sent, 102 queued; anything else was refused.
    return [
        'status' => in_array((int)($to['statusCode'] ?? 0), [100, 101, 102], true) ? 'SENT' : 'FAILED',
        'detail' => (string)($to['status'] ?? ''),
        'ref'    => (string)($to['messageId'] ?? ''),
        'cost'   => (string)($to['cost'] ?? ''),
    ];
}

/** Any other gateway: the web address with its {placeholders} filled in; POST sends the part after ? as a form. */
function sms_send_custom(array $s, string $msisdn, string $message): array
{
    $values = ['{phone}' => $msisdn, '{message}' => $message, '{username}' => $s['username'], '{key}' => $s['api_key'], '{sender}' => $s['sender_id']];
    $url = strtr($s['custom_url'], array_map('rawurlencode', $values));
    $form = null;
    if ($s['custom_method'] === 'POST') {
        [$url, $query] = explode('?', $url, 2) + [1 => ''];
        parse_str($query, $form);
    }
    [, $body, $failure] = sms_http($url, $form);
    if ($failure) {
        return $failure;
    }
    $said = trim(strip_tags($body));
    $ok = $s['custom_success'] === '' || stripos($body, $s['custom_success']) !== false;
    return ['status' => $ok ? 'SENT' : 'FAILED', 'detail' => $said];
}

/**
 * Africa's Talking account balance, e.g. "UGX 1785.50". Sends no message.
 *
 * @throws DomainException with a message for the admin
 */
function sms_balance(array $s): string
{
    [, $body, $failure] = sms_http(sms_africastalking_url($s, 'user') . '?' . http_build_query(['username' => $s['username']]), null,
        ['apikey: ' . $s['api_key'], 'Accept: application/json']);
    if ($failure) {
        throw new DomainException($failure['detail']);
    }
    return (string)(json_decode($body, true)['UserData']['balance'] ?? 'not given');
}

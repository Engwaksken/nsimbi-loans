<?php
declare(strict_types=1);

/*
 * Yo! Payments: paying approved loans out to the borrower's mobile money.
 *
 * System > Yo! Payments (admins) holds the API username, password and the
 * private key Yo checks payout signatures with, plus Test (sandbox) or Live.
 * Once it is switched on, approved loans and top-ups wait on Loans > Yo
 * Payments, where staff who may disburse check the phone number and click
 * Send. A payout Yo confirms is recorded as the disbursement (loan_disburse or
 * loan_topup_disburse), exactly as when the payout is recorded by hand.
 *
 * No money moves without a person clicking Send, and a loan or top-up never has two
 * payouts in flight: while one is sending, pending or unclear, Send and the
 * hand-recorded disbursement are both refused until "Check status" settles it.
 *
 * API: XML over HTTPS (Yo's YoPaymentsPHP library, YoAPI.php): methods
 * acwithdrawfunds, actransactioncheckstatus and acacctbalance.
 */

// includes/loan_disbursement.php is loaded only where a payout is sent or
// recorded, so the admin menu can call yo_enabled() cheaply.

const YO_URLS = [
    'sandbox' => 'https://sandbox.yo.co.ug/services/yopaymentsdev/task.php',
    'live'    => 'https://paymentsapi1.yo.co.ug/ybs/task.php',
];
const YO_MODE_LABELS = ['sandbox' => 'Test (sandbox)', 'live' => 'Live'];

/** Payout states. SENDING, PENDING and UNKNOWN still need "Check status". */
const YO_ACTIVE_STATUSES = ['SENDING', 'PENDING', 'UNKNOWN'];
const YO_STATUS_LABELS = [
    'SENDING'   => 'Sending',
    'PENDING'   => 'Waiting for the network',
    'UNKNOWN'   => 'Unclear - check status',
    'SUCCEEDED' => 'Paid',
    'FAILED'    => 'Failed',
];

function yo_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->query("
        CREATE TABLE IF NOT EXISTS yo_settings (
            id TINYINT NOT NULL PRIMARY KEY,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            mode VARCHAR(10) NOT NULL DEFAULT 'sandbox',
            api_username VARCHAR(120) NOT NULL DEFAULT '',
            api_password VARCHAR(255) NOT NULL DEFAULT '',
            private_key TEXT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS yo_payouts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            loan_id INT NOT NULL,
            topup_id INT NULL,
            phone VARCHAR(20) NOT NULL,
            amount DECIMAL(15,2) NOT NULL,
            mode VARCHAR(10) NOT NULL,
            external_ref VARCHAR(60) NOT NULL,
            status VARCHAR(20) NOT NULL,
            yo_reference VARCHAR(120) NULL,
            network_reference VARCHAR(120) NULL,
            message TEXT NULL,
            sent_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_yo_payouts_ref (external_ref),
            KEY idx_yo_payouts_loan (loan_id),
            KEY idx_yo_payouts_topup (topup_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    // Tables made before top-ups were paid through Yo.
    $res = $conn->query("SHOW COLUMNS FROM yo_payouts LIKE 'topup_id'");
    if ($res && $res->num_rows === 0) {
        $conn->query('ALTER TABLE yo_payouts ADD COLUMN topup_id INT NULL AFTER loan_id, ADD KEY idx_yo_payouts_topup (topup_id)');
    }
}

/* ---------------------------------------------------------------------------
 | Settings
 * ------------------------------------------------------------------------- */

/** @return array{enabled:bool, mode:string, api_username:string, api_password:string, private_key:string} */
function yo_settings(mysqli $conn): array
{
    yo_ensure_schema($conn);
    $row = $conn->query('SELECT * FROM yo_settings WHERE id = 1')->fetch_assoc() ?: [];
    $mode = (string)($row['mode'] ?? 'sandbox');
    return [
        'enabled'      => (int)($row['enabled'] ?? 0) === 1,
        'mode'         => isset(YO_URLS[$mode]) ? $mode : 'sandbox',
        'api_username' => (string)($row['api_username'] ?? ''),
        'api_password' => (string)($row['api_password'] ?? ''),
        'private_key'  => (string)($row['private_key'] ?? ''),
    ];
}

/** '' when Yo can be used, otherwise what is missing. */
function yo_settings_problem(array $s): string
{
    if ($s['api_username'] === '' || $s['api_password'] === '') {
        return 'Enter the Yo! Payments API username and password.';
    }
    if ($s['private_key'] === '') {
        return 'Add the private key for signing payouts.';
    }
    if (!openssl_pkey_get_private($s['private_key'])) {
        return 'The saved private key is not a valid RSA private key.';
    }
    return '';
}

/** Switched on and complete: approved loans go to Loans > Yo Payments. */
function yo_enabled(mysqli $conn): bool
{
    $s = yo_settings($conn);
    return $s['enabled'] && yo_settings_problem($s) === '';
}

/**
 * Save the settings. A blank password or private key keeps the saved one.
 *
 * @throws DomainException with a message for the admin
 */
function yo_settings_save(mysqli $conn, array $input, int $actorId): void
{
    $current = yo_settings($conn);
    $mode = (string)($input['mode'] ?? 'sandbox');
    if (!isset(YO_URLS[$mode])) {
        throw new DomainException('Choose Test (sandbox) or Live.');
    }
    $username = trim((string)($input['api_username'] ?? ''));
    $password = (string)($input['api_password'] ?? '');
    $password = trim($password) === '' ? $current['api_password'] : trim($password);
    $key = trim((string)($input['private_key'] ?? ''));
    if ($key === '') {
        $key = $current['private_key'];
    } elseif (!openssl_pkey_get_private($key)) {
        throw new DomainException('That private key is not valid. Paste the whole key, including the BEGIN and END lines.');
    }
    $enabled = !empty($input['enabled']) ? 1 : 0;
    $new = ['enabled' => (bool)$enabled, 'mode' => $mode, 'api_username' => $username, 'api_password' => $password, 'private_key' => $key];
    if ($enabled && ($problem = yo_settings_problem($new)) !== '') {
        throw new DomainException('Yo! Payments cannot be switched on yet: ' . $problem);
    }
    yo_settings_store($conn, $new, $actorId);
}

function yo_settings_store(mysqli $conn, array $s, int $actorId): void
{
    yo_ensure_schema($conn);
    $enabled = $s['enabled'] ? 1 : 0;
    $stmt = $conn->prepare('
        INSERT INTO yo_settings (id, enabled, mode, api_username, api_password, private_key, updated_by)
        VALUES (1, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), mode = VALUES(mode), api_username = VALUES(api_username),
            api_password = VALUES(api_password), private_key = VALUES(private_key), updated_by = VALUES(updated_by)
    ');
    $stmt->bind_param('issssi', $enabled, $s['mode'], $s['api_username'], $s['api_password'], $s['private_key'], $actorId);
    $stmt->execute();
    $stmt->close();
}

/** A new RSA key pair: the private key stays here, the public key goes to Yo. */
function yo_generate_key_pair(): array
{
    $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$res || !openssl_pkey_export($res, $private)) {
        $why = [];
        while (($e = openssl_error_string()) !== false) {
            $why[] = $e;
        }
        throw new RuntimeException('OpenSSL could not create a key pair on this server' . ($why ? ' (' . implode('; ', $why) . ')' : '')
            . '. Create one with openssl and paste the private key instead.');
    }
    return ['private' => $private, 'public' => yo_public_key($private)];
}

/** The public key (PEM) of a private key, to send to Yo. '' when invalid. */
function yo_public_key(string $privateKey): string
{
    $res = $privateKey !== '' ? openssl_pkey_get_private($privateKey) : false;
    $details = $res ? openssl_pkey_get_details($res) : false;
    return $details ? (string)$details['key'] : '';
}

/* ---------------------------------------------------------------------------
 | API
 * ------------------------------------------------------------------------- */

/**
 * One API call. Returns the <Response> children as strings.
 *
 * @throws RuntimeException when Yo cannot be reached or the answer is not XML
 */
function yo_request(array $s, string $method, array $fields, int $timeout = 90): array
{
    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $xml = '<?xml version="1.0" encoding="UTF-8"?><AutoCreate><Request>'
        . '<APIUsername>' . $esc($s['api_username']) . '</APIUsername>'
        . '<APIPassword>' . $esc($s['api_password']) . '</APIPassword>'
        . '<Method>' . $esc($method) . '</Method>';
    foreach ($fields as $name => $value) {
        $xml .= "<{$name}>" . $esc($value) . "</{$name}>";
    }
    $xml .= '</Request></AutoCreate>';

    // YO_API_URL (server environment) points tests at a stand-in for Yo.
    $ch = curl_init((string)(getenv('YO_API_URL') ?: YO_URLS[$s['mode']]));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $xml,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => $timeout,
        // Yo's own library turns certificate checks off; this keeps them on.
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => ['Content-Type: text/xml', 'Content-transfer-encoding: text'],
    ]);
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $raw === '') {
        throw new RuntimeException('Yo! Payments could not be reached' . ($error !== '' ? ': ' . $error : '') . '.');
    }
    $previous = libxml_use_internal_errors(true);
    $doc = simplexml_load_string((string)$raw, 'SimpleXMLElement', LIBXML_NONET);
    libxml_use_internal_errors($previous);
    if (!$doc || !isset($doc->Response)) {
        throw new RuntimeException("Yo! Payments sent an answer that could not be read (HTTP {$code}).");
    }
    $out = ['_xml' => $doc->Response];
    foreach ($doc->Response->children() as $child) {
        $out[$child->getName()] = trim((string)$child);
    }
    return $out;
}

/** Yo's own words for a refused request. */
function yo_error_text(array $r): string
{
    return trim((string)($r['ErrorMessage'] ?? '')) ?: trim((string)($r['StatusMessage'] ?? '')) ?: 'Yo! Payments refused the request.';
}

/**
 * Balances on the Yo account, e.g. [['code' => 'UGX-MTNMM', 'balance' => '120000']].
 *
 * @throws RuntimeException|DomainException
 */
function yo_balance(array $s): array
{
    $r = yo_request($s, 'acacctbalance', [], 30);
    if (($r['Status'] ?? '') !== 'OK') {
        throw new DomainException(yo_error_text($r));
    }
    $balances = [];
    foreach ($r['_xml']->Balance->Currency ?? [] as $currency) {
        $balances[] = ['code' => trim((string)$currency->Code), 'balance' => trim((string)$currency->Balance)];
    }
    return $balances;
}

/**
 * Signature Yo checks on each payout, as in YoAPI.php: the SHA-1 hex digest of
 * username . amount . account . narrative . external reference . nonce,
 * signed with sha1WithRSAEncryption and base64-encoded.
 */
function yo_payout_signature(array $s, string $amount, string $account, string $narrative, string $externalRef, string $nonce): string
{
    $key = openssl_pkey_get_private($s['private_key']);
    if (!$key) {
        throw new DomainException('The saved Yo! Payments private key is not valid.');
    }
    $data = $s['api_username'] . $amount . $account . $narrative . $externalRef . $nonce;
    if (!openssl_sign(sha1($data), $signature, $key, 'sha1WithRSAEncryption')) {
        throw new RuntimeException('The payout could not be signed.');
    }
    return base64_encode($signature);
}

/** Uganda mobile number as Yo wants it (2567XXXXXXXX), or '' when it is not one. */
function yo_msisdn(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (preg_match('/^0(7\d{8})$/', $digits, $m) || preg_match('/^(7\d{8})$/', $digits, $m)) {
        return '256' . $m[1];
    }
    return preg_match('/^2567\d{8}$/', $digits) ? $digits : '';
}

/* ---------------------------------------------------------------------------
 | Payouts
 * ------------------------------------------------------------------------- */

/** The number to pay: the one given on the loan, else the borrower's. */
function yo_loan_phone(mysqli $conn, array $loan): string
{
    $phone = trim((string)($loan['phone'] ?? ''));
    if ($phone !== '') {
        return $phone;
    }
    $clientId = (int)($loan['client_id'] ?? 0);
    $type = !empty($loan['organisation_id']) ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
    $sql = match ($type) {
        'customer'     => 'SELECT phone FROM customers WHERE user_id = ? LIMIT 1',
        'member'       => 'SELECT phone FROM members WHERE user_id = ? LIMIT 1',
        'startup'      => 'SELECT phone FROM startups WHERE id = ? OR startup_id = ? LIMIT 1',
        'organisation' => 'SELECT phone FROM organisations WHERE id = ? LIMIT 1',
        default        => '',
    };
    if ($sql === '') {
        return '';
    }
    $id = $type === 'organisation' ? ((int)($loan['organisation_id'] ?? 0) ?: $clientId) : $clientId;
    try {
        $stmt = $conn->prepare($sql);
        if ($type === 'startup') {
            $stmt->bind_param('ii', $id, $id);
        } else {
            $stmt->bind_param('i', $id);
        }
        $stmt->execute();
        $phone = trim((string)($stmt->get_result()->fetch_assoc()['phone'] ?? ''));
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Yo phone lookup for loan #' . (int)($loan['id'] ?? 0) . ' failed: ' . $e->getMessage());
        $phone = '';
    }
    return $phone;
}

/** The latest payout of each loan (not its top-ups), keyed by loan id. */
function yo_latest_payouts(mysqli $conn, array $loanIds): array
{
    return yo_latest_by($conn, 'loan_id', $loanIds);
}

/** The latest payout of each top-up, keyed by top-up id. */
function yo_latest_topup_payouts(mysqli $conn, array $topupIds): array
{
    return yo_latest_by($conn, 'topup_id', $topupIds);
}

function yo_latest_by(mysqli $conn, string $column, array $ids): array
{
    yo_ensure_schema($conn);
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    $onlyLoans = $column === 'loan_id' ? ' AND topup_id IS NULL' : '';
    $rows = $conn->query("
        SELECT p.* FROM yo_payouts p
        INNER JOIN (SELECT {$column}, MAX(id) AS id FROM yo_payouts WHERE {$column} IN (" . implode(',', $ids) . "){$onlyLoans} GROUP BY {$column}) last
            ON last.id = p.id
    ")->fetch_all(MYSQLI_ASSOC);
    return array_column($rows, null, $column);
}

/** A payout of this loan (not a top-up) that is still sending, pending or unclear. */
function yo_active_payout(mysqli $conn, int $loanId): ?array
{
    return yo_active_by($conn, "loan_id = ? AND topup_id IS NULL", $loanId);
}

/** A payout of this top-up that is still sending, pending or unclear. */
function yo_active_topup_payout(mysqli $conn, int $topupId): ?array
{
    return yo_active_by($conn, 'topup_id = ?', $topupId);
}

function yo_active_by(mysqli $conn, string $where, int $id): ?array
{
    yo_ensure_schema($conn);
    $stmt = $conn->prepare("SELECT * FROM yo_payouts WHERE {$where} AND status IN ('SENDING','PENDING','UNKNOWN') ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function yo_payout_update(mysqli $conn, int $payoutId, string $status, ?string $yoRef, ?string $networkRef, string $message): void
{
    $stmt = $conn->prepare('
        UPDATE yo_payouts SET status = ?, yo_reference = COALESCE(?, yo_reference),
            network_reference = COALESCE(?, network_reference), message = ? WHERE id = ?
    ');
    $stmt->bind_param('ssssi', $status, $yoRef, $networkRef, $message, $payoutId);
    $stmt->execute();
    $stmt->close();
}

/** Yo's answer as one of our payout states. */
function yo_payout_status(array $r): string
{
    if (($r['Status'] ?? '') !== 'OK') {
        return 'FAILED';
    }
    return match (strtoupper((string)($r['TransactionStatus'] ?? ''))) {
        'SUCCEEDED' => 'SUCCEEDED',
        'FAILED'    => 'FAILED',
        'PENDING'   => 'PENDING',
        default     => 'UNKNOWN',
    };
}

/** Settings ready for a payout, and the number in Yo's format. */
function yo_payout_prepare(mysqli $conn, string $phone): array
{
    $s = yo_settings($conn);
    $problem = yo_settings_problem($s);
    if (!$s['enabled'] || $problem !== '') {
        throw new DomainException('Yo! Payments is not switched on.' . ($problem !== '' ? ' ' . $problem : ''));
    }
    require_once __DIR__ . '/loan_disbursement.php';
    $msisdn = yo_msisdn($phone);
    if ($msisdn === '') {
        throw new DomainException('Enter a Uganda mobile money number, for example 0772123456.');
    }
    return [$s, $msisdn];
}

/** Record a payout as SENDING (inside the caller's transaction). @return array{0:int, 1:string} id and reference */
function yo_payout_insert(mysqli $conn, array $s, int $loanId, ?int $topupId, string $msisdn, int $amount, int $actorId): array
{
    if ($amount < 500) {
        throw new DomainException('The amount is too small to send.');
    }
    $externalRef = 'NSB-' . ($topupId ? 'T' . $topupId : 'L' . $loanId) . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
    $stmt = $conn->prepare("INSERT INTO yo_payouts (loan_id, topup_id, phone, amount, mode, external_ref, status, sent_by) VALUES (?, ?, ?, ?, ?, ?, 'SENDING', ?)");
    $stmt->bind_param('iisdssi', $loanId, $topupId, $msisdn, $amount, $s['mode'], $externalRef, $actorId);
    $stmt->execute();
    $payoutId = (int)$conn->insert_id;
    $stmt->close();
    return [$payoutId, $externalRef];
}

/**
 * Send an approved loan's payout to the borrower's mobile money.
 *
 * @throws DomainException with a message for staff
 * @return array{status:string, message:string}
 */
function yo_payout_send(mysqli $conn, int $loanId, string $phone, int $actorId, int $role): array
{
    [$s, $msisdn] = yo_payout_prepare($conn, $phone);
    // Lock the loan so two clicks cannot both start a payout.
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $loanId);
        $stmt->execute();
        $loan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$loan || ($loan['status'] ?? '') !== 'APPROVED') {
            throw new DomainException('This loan is not awaiting disbursement.');
        }
        if (yo_active_payout($conn, $loanId)) {
            throw new DomainException('A payout for this loan is already in progress. Use "Check status".');
        }
        $amount = (int)round(loan_net_payout($loan));
        [$payoutId, $externalRef] = yo_payout_insert($conn, $s, $loanId, null, $msisdn, $amount, $actorId);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return yo_payout_withdraw($conn, $s, $payoutId, $externalRef, $amount, $msisdn, 'Nsimbi Impact loan #' . $loanId, $actorId, $role);
}

/**
 * Send an approved top-up to the borrower's mobile money. Top-ups carry no
 * processing fee: the whole amount is sent. The checks recording it would
 * make (loan still outstanding, within the loan limit) run first, so money
 * is not sent for a top-up that could not then be recorded.
 *
 * @throws DomainException with a message for staff
 * @return array{status:string, message:string}
 */
function yo_topup_payout_send(mysqli $conn, int $topupId, string $phone, int $actorId, int $role): array
{
    [$s, $msisdn] = yo_payout_prepare($conn, $phone);
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT * FROM loan_topup_requests WHERE id = ? FOR UPDATE');
        $stmt->bind_param('i', $topupId);
        $stmt->execute();
        $topup = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$topup || ($topup['status'] ?? '') !== 'APPROVED') {
            throw new DomainException('This top-up is not awaiting disbursement.');
        }
        if (yo_active_topup_payout($conn, $topupId)) {
            throw new DomainException('A payout for this top-up is already in progress. Use "Check status".');
        }
        $problem = loan_topup_disburse_problem($conn, $topup);
        if ($problem !== '') {
            throw new DomainException($problem);
        }
        $amount = (int)round((float)$topup['amount']);
        [$payoutId, $externalRef] = yo_payout_insert($conn, $s, (int)$topup['loan_id'], $topupId, $msisdn, $amount, $actorId);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return yo_payout_withdraw($conn, $s, $payoutId, $externalRef, $amount, $msisdn, 'Nsimbi Impact top-up #' . $topupId, $actorId, $role);
}

/** The acwithdrawfunds call for a payout already recorded as SENDING. */
function yo_payout_withdraw(mysqli $conn, array $s, int $payoutId, string $externalRef, int $amount, string $msisdn, string $narrative, int $actorId, int $role): array
{
    $amountText = (string)$amount;
    $nonce = bin2hex(random_bytes(16));
    try {
        $r = yo_request($s, 'acwithdrawfunds', [
            'NonBlocking'                            => 'FALSE',
            'Amount'                                 => $amountText,
            'Account'                                => $msisdn,
            'Narrative'                              => $narrative,
            'ExternalReference'                      => $externalRef,
            'PublicKeyAuthenticationNonce'           => $nonce,
            'PublicKeyAuthenticationSignatureBase64' => yo_payout_signature($s, $amountText, $msisdn, $narrative, $externalRef, $nonce),
        ]);
    } catch (Throwable $e) {
        // The request may or may not have reached Yo: never resend blindly.
        error_log("Yo payout {$externalRef}: " . $e->getMessage());
        yo_payout_update($conn, $payoutId, 'UNKNOWN', null, null, $e->getMessage() . ' Use "Check status" before trying again.');
        return ['status' => 'UNKNOWN', 'message' => 'No clear answer from Yo! Payments. Use "Check status" before trying again.'];
    }
    return yo_payout_apply($conn, $payoutId, $r, $actorId, $role);
}

/**
 * Ask Yo where a payout stands and record a success as the disbursement.
 *
 * @throws DomainException with a message for staff
 * @return array{status:string, message:string}
 */
function yo_payout_check(mysqli $conn, int $payoutId, int $actorId, int $role): array
{
    yo_ensure_schema($conn);
    $stmt = $conn->prepare('SELECT * FROM yo_payouts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $payoutId);
    $stmt->execute();
    $payout = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$payout) {
        throw new DomainException('Payout not found.');
    }
    $s = yo_settings($conn);
    if (yo_settings_problem($s) !== '') {
        throw new DomainException(yo_settings_problem($s));
    }
    // Check against the account the payout was sent from.
    $s['mode'] = isset(YO_URLS[$payout['mode']]) ? $payout['mode'] : $s['mode'];
    try {
        $r = yo_request($s, 'actransactioncheckstatus', ['PrivateTransactionReference' => $payout['external_ref']], 30);
    } catch (RuntimeException $e) {
        throw new DomainException($e->getMessage() . ' Try again in a moment.');
    }
    if (($r['Status'] ?? '') !== 'OK') {
        // Yo could not find or report it: leave the payout as it was.
        $message = 'Status check: ' . yo_error_text($r);
        yo_payout_update($conn, $payoutId, (string)$payout['status'], null, null, $message);
        return ['status' => (string)$payout['status'], 'message' => $message];
    }
    return yo_payout_apply($conn, $payoutId, $r, $actorId, $role);
}

/** Save Yo's answer on the payout; a success records the disbursement. */
function yo_payout_apply(mysqli $conn, int $payoutId, array $r, int $actorId, int $role): array
{
    $status = yo_payout_status($r);
    $yoRef = ($r['TransactionReference'] ?? '') !== '' ? $r['TransactionReference'] : null;
    $networkRef = ($r['MNOTransactionReferenceId'] ?? '') !== '' ? $r['MNOTransactionReferenceId'] : null;
    $message = match ($status) {
        'SUCCEEDED' => 'Paid.',
        'FAILED'    => yo_error_text($r),
        'PENDING'   => 'Waiting for the mobile money network. Use "Check status" in a few minutes.',
        default     => 'Yo! Payments has not confirmed this payout yet. Use "Check status" in a few minutes.',
    };
    yo_payout_update($conn, $payoutId, $status, $yoRef, $networkRef, $message);
    if ($status !== 'SUCCEEDED') {
        return ['status' => $status, 'message' => $message];
    }

    require_once __DIR__ . '/loan_disbursement.php';
    $payout = $conn->query('SELECT * FROM yo_payouts WHERE id = ' . $payoutId)->fetch_assoc();
    $loanId = (int)$payout['loan_id'];
    $topupId = (int)($payout['topup_id'] ?? 0);
    $reference = (string)($yoRef ?? $payout['external_ref']);
    $notes = 'Paid by Yo! Payments (' . (YO_MODE_LABELS[$payout['mode']] ?? $payout['mode']) . ') to ' . $payout['phone']
        . ($networkRef ? ', network ref ' . $networkRef : '') . '.';
    try {
        if ($topupId > 0) {
            loan_topup_disburse($conn, $topupId, $actorId, $role, 'mobile_money', $reference, $notes, true);
        } else {
            loan_disburse($conn, $loanId, $actorId, $role, 'mobile_money', $reference, $notes, true);
        }
    } catch (DomainException $e) {
        // Already recorded by someone else, or no longer recordable: the money still went out once.
        $message = 'Paid. The ' . ($topupId > 0 ? 'top-up' : 'loan') . ' was not updated: ' . $e->getMessage() . ' Record it by hand.';
        yo_payout_update($conn, $payoutId, 'SUCCEEDED', null, null, $message);
        return ['status' => 'SUCCEEDED', 'message' => $message];
    }
    return ['status' => 'SUCCEEDED', 'message' => 'Paid UGX ' . number_format((float)$payout['amount']) . ' to ' . $payout['phone'] . '. '
        . ($topupId > 0 ? 'Top-up #' . $topupId . ' is now disbursed and added to loan #' . $loanId . '.' : 'Loan #' . $loanId . ' is now disbursed.')];
}

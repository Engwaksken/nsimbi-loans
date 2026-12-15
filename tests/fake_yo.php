<?php
declare(strict_types=1);

/*
 * Stands in for the Yo! Payments API in tests/yo_payments_test.php:
 *   php -S 127.0.0.1:3397 tests/fake_yo.php
 * The test passes ?dir=<folder> holding public.pem (to check payout
 * signatures) and state.json (payouts sent, for status checks).
 * Account numbers decide the answer:
 *   256772000001 paid at once      256772000002 pending, then paid
 *   256772000003 refused           256772000004 garbled answer, then failed
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$dir = (string)($_GET['dir'] ?? '');
$stateFile = $dir . '/state.json';
$state = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
$req = simplexml_load_string((string)file_get_contents('php://input'))->Request;
$f = static fn(string $k): string => trim((string)($req->{$k} ?? ''));
header('Content-Type: text/xml');

function answer(array $fields): never
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?><AutoCreate><Response>';
    foreach ($fields as $k => $v) {
        $xml .= "<{$k}>" . htmlspecialchars((string)$v, ENT_XML1) . "</{$k}>";
    }
    exit($xml . '</Response></AutoCreate>');
}

if ($f('APIUsername') !== 'yo-user' || $f('APIPassword') !== 'yo-pass') {
    answer(['Status' => 'ERROR', 'StatusCode' => '-1', 'ErrorMessage' => 'Invalid API credentials']);
}

switch ($f('Method')) {
    case 'acacctbalance':
        exit('<?xml version="1.0" encoding="UTF-8"?><AutoCreate><Response><Status>OK</Status><StatusCode>0</StatusCode>'
            . '<Balance><Currency><Code>UGX-MTNMM</Code><Balance>2500000</Balance></Currency>'
            . '<Currency><Code>UGX-OATELMM</Code><Balance>100000</Balance></Currency></Balance></Response></AutoCreate>');

    case 'acwithdrawfunds':
        $data = $f('APIUsername') . $f('Amount') . $f('Account') . $f('Narrative') . $f('ExternalReference') . $f('PublicKeyAuthenticationNonce');
        $ok = openssl_verify(sha1($data), base64_decode($f('PublicKeyAuthenticationSignatureBase64')),
            (string)file_get_contents($dir . '/public.pem'), 'sha1WithRSAEncryption');
        if ($ok !== 1) {
            answer(['Status' => 'ERROR', 'StatusCode' => '-22', 'ErrorMessage' => 'Signature check failed']);
        }
        $ref = $f('ExternalReference');
        $account = $f('Account');
        $state[$ref] = ['account' => $account, 'amount' => $f('Amount'), 'checks' => 0];
        file_put_contents($stateFile, json_encode($state));
        $yoRef = 'YO' . substr(md5($ref), 0, 10);
        if ($account === '256772000001') {
            answer(['Status' => 'OK', 'StatusCode' => '0', 'TransactionStatus' => 'SUCCEEDED', 'TransactionReference' => $yoRef, 'MNOTransactionReferenceId' => 'MTN123']);
        }
        if ($account === '256772000002') {
            answer(['Status' => 'OK', 'StatusCode' => '1', 'TransactionStatus' => 'PENDING', 'TransactionReference' => $yoRef]);
        }
        if ($account === '256772000003') {
            answer(['Status' => 'ERROR', 'StatusCode' => '-31', 'ErrorMessage' => 'Insufficient balance']);
        }
        exit('Internal Server Error');

    case 'actransactioncheckstatus':
        $ref = $f('PrivateTransactionReference');
        if (!isset($state[$ref])) {
            answer(['Status' => 'ERROR', 'StatusCode' => '-40', 'ErrorMessage' => 'Transaction not found']);
        }
        $paid = $state[$ref]['account'] === '256772000002';
        answer(['Status' => 'OK', 'StatusCode' => '0', 'TransactionStatus' => $paid ? 'SUCCEEDED' : 'FAILED',
            'TransactionReference' => 'YO' . substr(md5($ref), 0, 10), 'ErrorMessage' => $paid ? '' : 'Subscriber not found']);
}
answer(['Status' => 'ERROR', 'StatusCode' => '-2', 'ErrorMessage' => 'Unknown method']);

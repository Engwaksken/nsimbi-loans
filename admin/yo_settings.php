<?php
declare(strict_types=1);

/*
 * System > Yo! Payments: switch mobile money payouts through Yo! Payments on
 * or off, Test (sandbox) or Live, the API username and password, and the key
 * pair Yo checks payout signatures with. "Check connection" reads the account
 * balance without moving money. Administrators only. See includes/yo_payments.php.
 */

$phead = 'Yo! Payments';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/yo_payments.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header('Location: dashboard.php');
    exit();
}
if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
if (empty($_SESSION['yo_settings_csrf'])) {
    $_SESSION['yo_settings_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['yo_settings_csrf'];
$actorId = (int)($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['Your session expired. Please try again.', 'danger'];
    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'save') {
                yo_settings_save($conn, $_POST, $actorId);
                $s = yo_settings($conn);
                $flash = [$s['enabled']
                    ? 'Saved. Yo! Payments is ON (' . YO_MODE_LABELS[$s['mode']] . '): approved loans now wait on Loans > Yo Payments.'
                    : 'Saved. Yo! Payments is off; approved loans are paid out on the Disbursement page as before.', 'success'];
            } elseif ($action === 'generate_key') {
                $s = yo_settings($conn);
                $pair = yo_generate_key_pair();
                $s['private_key'] = $pair['private'];
                yo_settings_store($conn, $s, $actorId);
                $flash = ['New key pair created. Send the public key below to Yo! Payments; payouts fail until Yo has it.', 'success'];
            } elseif ($action === 'test') {
                $s = yo_settings($conn);
                // The balance needs only the username and password, not the key.
                if ($s['api_username'] === '' || $s['api_password'] === '') {
                    throw new DomainException('Save the API username and password first.');
                }
                $balances = yo_balance($s);
                $text = $balances
                    ? implode(', ', array_map(static fn(array $b): string => $b['code'] . ': ' . number_format((float)$b['balance']), $balances))
                    : 'no balances listed';
                $flash = ['Connected to Yo! Payments (' . YO_MODE_LABELS[$s['mode']] . '). Balance: ' . $text . '.', 'success'];
            }
        } catch (DomainException|RuntimeException $e) {
            $flash = [$e->getMessage(), 'danger'];
        }
    }
    $_SESSION['yo_settings_flash'] = $flash;
    header('Location: yo_settings.php', true, 303);
    exit();
}

$s = yo_settings($conn);
$problem = yo_settings_problem($s);
$publicKey = yo_public_key($s['private_key']);
[$flashMsg, $flashType] = ($_SESSION['yo_settings_flash'] ?? []) + ['', ''];
unset($_SESSION['yo_settings_flash']);

require "nav-head.php";
?>
<style>
.yo-page{padding:1rem;max-width:900px}
.yo-card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:1.1rem;margin-bottom:1rem}
.yo-muted{color:#64748b;font-size:.84rem}
.yo-key{font-family:monospace;font-size:.75rem;white-space:pre;overflow:auto;background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:.6rem;max-height:220px}
</style>

<div class="yo-page">
    <div class="mb-3">
        <h4 class="mb-0 fw-bold">Yo! Payments</h4>
        <div class="yo-muted">Pay approved loans to the borrower's mobile money through Yo! Payments. When it is on, approved loans wait on
            <strong>Loans &gt; Yo Payments</strong>, where staff who disburse check the number and click Send.</div>
    </div>

    <?php if ($flashMsg !== ''): ?>
        <div class="alert alert-<?= h($flashType) ?>"><?= h($flashMsg) ?></div>
    <?php endif; ?>

    <div class="yo-card">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <span class="badge bg-<?= $s['enabled'] && $problem === '' ? 'success' : 'secondary' ?>"><?= $s['enabled'] && $problem === '' ? 'ON' : 'OFF' ?></span>
                <strong class="ms-1"><?= h(YO_MODE_LABELS[$s['mode']]) ?></strong>
                <?php if ($problem !== ''): ?><div class="yo-muted mt-1"><?= h($problem) ?></div><?php endif; ?>
            </div>
            <form method="post" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="test">
                <button class="btn btn-outline-primary btn-sm mb-0" <?= $s['api_username'] === '' ? 'disabled' : '' ?>><i class="fas fa-plug me-1"></i> Check connection</button>
            </form>
        </div>
        <div class="yo-muted mt-2">Check connection reads the account balance; it moves no money.</div>
    </div>

    <form method="post" class="yo-card">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <h6 class="fw-bold mb-3"><i class="fas fa-cog me-1"></i> Settings</h6>

        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="yoEnabled" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="yoEnabled"><strong>Pay approved loans through Yo! Payments</strong></label>
        </div>

        <label class="form-label fs-sm">Account</label>
        <div class="mb-3">
            <?php foreach (YO_MODE_LABELS as $mode => $label): ?>
                <label class="me-3"><input type="radio" name="mode" value="<?= h($mode) ?>" <?= $s['mode'] === $mode ? 'checked' : '' ?>> <?= h($label) ?></label>
            <?php endforeach; ?>
            <div class="yo-muted">Test sends to Yo's sandbox: no real money moves. Switch to Live with the live account's details.</div>
        </div>

        <div class="row g-2">
            <div class="col-md-6">
                <label class="form-label fs-sm" for="yoUser">API username</label>
                <input type="text" class="form-control" id="yoUser" name="api_username" value="<?= h($s['api_username']) ?>" autocomplete="off">
            </div>
            <div class="col-md-6">
                <label class="form-label fs-sm" for="yoPass">API password</label>
                <input type="password" class="form-control" id="yoPass" name="api_password" value="" autocomplete="new-password"
                       placeholder="<?= $s['api_password'] !== '' ? 'Saved - leave blank to keep' : '' ?>">
            </div>
        </div>

        <label class="form-label fs-sm mt-3" for="yoKey">Private key for signing payouts</label>
        <textarea class="form-control" id="yoKey" name="private_key" rows="3" style="font-family:monospace;font-size:.78rem"
                  placeholder="<?= $s['private_key'] !== '' ? 'Saved - leave blank to keep, or paste a new key' : '-----BEGIN PRIVATE KEY----- ...' ?>"></textarea>
        <div class="yo-muted">Yo checks a signature on every payout. Paste your own key, or create one below and send Yo the public key.</div>

        <button class="btn btn-primary mt-3 mb-0"><i class="fas fa-save me-1"></i> Save</button>
    </form>

    <div class="yo-card">
        <h6 class="fw-bold mb-1"><i class="fas fa-key me-1"></i> Public key for Yo</h6>
        <?php if ($publicKey !== ''): ?>
            <div class="yo-muted mb-2">Send this to Yo! Payments (it is safe to share). The private key never leaves this server.</div>
            <div class="yo-key"><?= h($publicKey) ?></div>
        <?php else: ?>
            <div class="yo-muted mb-2">No key yet.</div>
        <?php endif; ?>
        <form method="post" class="mt-2 m-0" onsubmit="return <?= $publicKey !== '' ? "confirm('Replace the key? Payouts fail until Yo has the new public key.')" : 'true' ?>;">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="generate_key">
            <button class="btn btn-outline-secondary btn-sm mb-0"><i class="fas fa-sync me-1"></i> <?= $publicKey !== '' ? 'Create a new key pair' : 'Create a key pair' ?></button>
        </form>
    </div>

    <div class="yo-muted">Yo! Payments may also need this server's IP address on its allow list, and payouts need Yo's API access letter for your account.</div>
</div>
<?php require "footer.php"; ?>

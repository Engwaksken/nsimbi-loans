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
    $flash = ['Your session expired. Please try again.', 'danger', ''];
    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'save') {
                yo_settings_save($conn, $_POST, $actorId);
                $s = yo_settings($conn);
                $flash = [$s['enabled']
                    ? 'Saved. Yo! Payments is ON (' . YO_MODE_LABELS[$s['mode']] . '): approved loans and top-ups now wait on Loans > Yo Payments.'
                    : 'Saved. Yo! Payments is off; approved loans and top-ups are paid out on the Disbursement page as before.', 'success', ''];
            } elseif ($action === 'generate_key') {
                $s = yo_settings($conn);
                $pair = yo_generate_key_pair();
                $s['private_key'] = $pair['private'];
                yo_settings_store($conn, $s, $actorId);
                $flash = ['New key pair created. Send the public key below to Yo! Payments; payouts fail until Yo has it.', 'success', ''];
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
                $flash = ['Connected to Yo! Payments (' . YO_MODE_LABELS[$s['mode']] . '). Balance: ' . $text . '.', 'success', ''];
            }
        } catch (DomainException|RuntimeException $e) {
            // A refused save opens the settings modal again with the reason.
            $flash = [$e->getMessage(), 'danger', $action === 'save' ? 'yoSettingsModal' : ''];
        }
    }
    $_SESSION['yo_settings_flash'] = $flash;
    header('Location: yo_settings.php', true, 303);
    exit();
}

$s = yo_settings($conn);
$problem = yo_settings_problem($s);
$on = $s['enabled'] && $problem === '';
$publicKey = yo_public_key($s['private_key']);
[$flashMsg, $flashType, $reopenModal] = ($_SESSION['yo_settings_flash'] ?? []) + ['', '', ''];
unset($_SESSION['yo_settings_flash']);

require "nav-head.php";
?>
<div class="page-header">
    <div>
        <div class="title">Yo! Payments</div>
        <div class="sub">Pay approved loans and top-ups to the borrower's mobile money through Yo! Payments. When it is on, they wait on
            Loans &gt; Yo Payments, where staff who disburse check the number and click Send.</div>
    </div>
    <div class="btn-row">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="test">
            <button class="btn btn-ghost btn-sm" <?= $s['api_username'] === '' ? 'disabled' : '' ?>><i class="fas fa-plug"></i> Check connection</button>
        </form>
        <button type="button" class="btn btn-primary btn-sm" data-yo-open="yoSettingsModal"><i class="fas fa-edit"></i> Change settings</button>
    </div>
</div>

<?php if ($flashMsg !== '' && $reopenModal === ''): ?>
    <div class="alert alert-<?= h($flashType) ?>"><?= h($flashMsg) ?></div>
<?php endif; ?>
<?php if ($problem !== ''): ?>
    <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> <?= h($problem) ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-title"><span class="card-dot"></span> Settings in use</div>
        <span class="badge <?= $on ? 'badge-success' : 'badge-muted' ?>"><?= $on ? 'On' : 'Off' ?></span>
    </div>
    <div class="card-body">
        <div class="detail-grid">
            <div class="detail-item"><div class="lbl">Payouts</div><div class="val"><?= $s['enabled'] ? 'Switched on' : 'Switched off' ?></div></div>
            <div class="detail-item"><div class="lbl">Account</div><div class="val"><?= h(YO_MODE_LABELS[$s['mode']]) ?></div></div>
            <div class="detail-item"><div class="lbl">API username</div><div class="val"><?= h($s['api_username'] !== '' ? $s['api_username'] : 'Not set') ?></div></div>
            <div class="detail-item"><div class="lbl">API password</div><div class="val"><?= $s['api_password'] !== '' ? 'Saved' : 'Not set' ?></div></div>
            <div class="detail-item full"><div class="lbl">Signing key</div><div class="val"><?= $publicKey !== '' ? 'Saved' : 'Not set' ?></div></div>
        </div>
        <div class="form-help">Check connection reads the account balance; it moves no money.</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <div>
            <div class="card-title"><span class="card-dot"></span> Public key for Yo</div>
            <div class="card-sub">Send this to Yo! Payments (it is safe to share). The private key never leaves this server.</div>
        </div>
        <?php if ($publicKey !== ''): ?>
            <button type="button" class="btn btn-ghost btn-sm" data-yo-open="yoKeyModal"><i class="fas fa-sync"></i> Create a new key pair</button>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="generate_key">
                <button class="btn btn-ghost btn-sm"><i class="fas fa-key"></i> Create a key pair</button>
            </form>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($publicKey !== ''): ?>
            <pre class="code-block"><?= h($publicKey) ?></pre>
        <?php else: ?>
            <div class="empty-state"><i class="fas fa-key"></i><h3>No key yet</h3><p>Create one here, or paste your own private key under Change settings.</p></div>
        <?php endif; ?>
    </div>
</div>

<p class="text-muted fs-sm">Yo! Payments may also need this server's IP address on its allow list, and payouts need Yo's API access letter for your account.</p>

<!-- Change settings -->
<div class="modal-overlay yo-modal" id="yoSettingsModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="yoSettingsTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-mobile-alt"></i></div>
                    <span class="modal-title-text" id="yoSettingsTitle">Yo! Payments settings</span></div>
                <button type="button" class="modal-close" data-yo-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <?php if ($reopenModal === 'yoSettingsModal'): ?>
                    <div class="alert alert-danger"><?= h($flashMsg) ?></div>
                <?php endif; ?>
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save">

                <div class="form-group">
                    <label class="check-line"><input type="checkbox" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>>
                        Pay approved loans and top-ups through Yo! Payments</label>
                </div>
                <div class="form-group">
                    <span class="form-label">Account</span>
                    <div class="choice-row">
                        <?php foreach (YO_MODE_LABELS as $mode => $label): ?>
                            <label class="check-line"><input type="radio" name="mode" value="<?= h($mode) ?>" <?= $s['mode'] === $mode ? 'checked' : '' ?>> <?= h($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-help">Test sends to Yo's sandbox: no real money moves. Switch to Live with the live account's details.</div>
                </div>
                <div class="grid-2">
                    <div class="form-group">
                        <label class="form-label" for="yoUser">API username</label>
                        <input type="text" class="form-control" id="yoUser" name="api_username" value="<?= h($s['api_username']) ?>" autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="yoPass">API password</label>
                        <input type="password" class="form-control" id="yoPass" name="api_password" value="" autocomplete="new-password"
                               placeholder="<?= $s['api_password'] !== '' ? 'Saved - leave blank to keep' : '' ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="yoKey">Private key for signing payouts</label>
                    <textarea class="form-control code-block" id="yoKey" name="private_key" rows="3"
                              placeholder="<?= $s['private_key'] !== '' ? 'Saved - leave blank to keep, or paste a new key' : '-----BEGIN PRIVATE KEY----- ...' ?>"></textarea>
                    <div class="form-help">Yo checks a signature on every payout. Paste your own key, or leave this blank and use Create a key pair.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-yo-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save settings</button>
            </div>
        </form>
    </div>
</div>

<?php if ($publicKey !== ''): ?>
<!-- Replace the key pair -->
<div class="modal-overlay yo-modal" id="yoKeyModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="yoKeyTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-key"></i></div>
                    <span class="modal-title-text" id="yoKeyTitle">Create a new key pair?</span></div>
                <button type="button" class="modal-close" data-yo-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="generate_key">
                <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i>
                    <span>The current key is replaced. Payouts fail until Yo! Payments has the new public key, so only do this when you can send it to Yo straight away.</span></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-yo-close>Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="fas fa-sync"></i> Replace the key</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    function openModal(id) {
        var m = document.getElementById(id);
        if (!m) return;
        if (window.Modal) { Modal.open(id); } else { m.classList.add('open'); }
        m.setAttribute('aria-hidden', 'false');
    }
    function closeModal(m) {
        if (window.Modal) { Modal.close(m.id); } else { m.classList.remove('open'); }
        m.setAttribute('aria-hidden', 'true');
    }
    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-yo-open]');
        if (t) { openModal(t.getAttribute('data-yo-open')); return; }
        var modal = e.target.closest('.yo-modal');
        if (modal && (e.target === modal || e.target.closest('[data-yo-close]'))) closeModal(modal);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.yo-modal.open').forEach(closeModal);
    });
    <?php if ($reopenModal !== ''): ?>document.addEventListener('DOMContentLoaded', function () { openModal(<?= json_encode($reopenModal) ?>); });<?php endif; ?>
})();
</script>
<?php require "footer.php"; ?>

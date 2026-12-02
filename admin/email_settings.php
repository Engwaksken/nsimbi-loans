<?php
declare(strict_types=1);

/*
 * System > Email: which SMTP settings the platform uses (.env or the
 * email_settings table) and a "Send test email" that shows exactly why sending fails. See
 * php/mail-function.php. Administrators only.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/db.php';
if (empty($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header('Location: ../login.php');
    exit;
}
require_once dirname(__DIR__) . '/php/mail-function.php';

if (empty($_SESSION['email_test_csrf'])) {
    $_SESSION['email_test_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['email_test_csrf'];
$em = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$result = null;
$to = trim((string)($_POST['to'] ?? ($_SESSION['email'] ?? '')));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $result = ['ok' => false, 'message' => 'Your session expired. Please try again.', 'hint' => '', 'settings' => ''];
    } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $result = ['ok' => false, 'message' => 'Enter a valid email address to send the test to.', 'hint' => '', 'settings' => ''];
    } else {
        @set_time_limit(60);
        $result = mail_send_test($to);
    }
}

$settings = null;
$settingsError = '';
try {
    $settings = mail_settings();
} catch (Throwable $e) {
    $settingsError = $e->getMessage();
}

$phead = 'Email';
require 'nav-head.php';
?>
<style>
.em-page{padding:1rem}
.em-card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:1.1rem;margin-bottom:1rem}
.em-muted{color:#64748b;font-size:.84rem}
.em-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:.6rem;margin-top:.6rem}
.em-item{background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;padding:.6rem .8rem}
.em-item .l{font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b}
.em-item .v{font-weight:600;overflow-wrap:anywhere}
</style>

<div class="em-page">
    <div class="mb-3">
        <h4 class="mb-0 fw-bold">Email</h4>
        <div class="em-muted">Outgoing email for loan notifications, password resets, website enquiries and the mailbox.</div>
    </div>

    <?php if ($result): ?>
        <div class="alert alert-<?= $result['ok'] ? 'success' : 'danger' ?>">
            <strong><?= $result['ok'] ? 'Sent.' : 'Not sent.' ?></strong> <?= $em($result['message']) ?>
            <?php if ($result['hint'] !== ''): ?><div class="mt-2"><i class="fas fa-lightbulb"></i> <?= $em($result['hint']) ?></div><?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="em-card">
        <h6 class="fw-bold mb-1"><i class="fas fa-cog me-1"></i> Settings in use</h6>
        <?php if ($settings): ?>
            <div class="em-muted">Read from <strong><?= $settings['source'] === 'env' ? 'the .env file' : 'the email_settings table' ?></strong>.
                <?= $settings['source'] === 'env' ? '' : 'Add MAIL_HOST and the other MAIL_ values to .env to use those instead.' ?></div>
            <div class="em-grid">
                <div class="em-item"><div class="l">SMTP host</div><div class="v"><?= $em($settings['host'] ?: '-') ?></div></div>
                <div class="em-item"><div class="l">Port</div><div class="v"><?= (int)$settings['port'] ?></div></div>
                <div class="em-item"><div class="l">Encryption</div><div class="v"><?= $em(strtoupper($settings['secure'] ?: 'none')) ?></div></div>
                <div class="em-item"><div class="l">Username</div><div class="v"><?= $em($settings['user'] ?: '-') ?></div></div>
                <div class="em-item"><div class="l">Password</div><div class="v"><?= $settings['password'] !== '' ? 'Set (' . strlen(preg_replace('/\s+/', '', $settings['password'])) . ' characters)' : '<span class="text-danger">Not set</span>' ?></div></div>
                <div class="em-item"><div class="l">Sent from</div><div class="v"><?= $em($settings['from_name']) ?> &lt;<?= $em($settings['from_email']) ?>&gt;</div></div>
            </div>
            <div class="em-muted mt-2">Port 465 always uses SSL and port 587 always uses TLS (STARTTLS).</div>
        <?php else: ?>
            <div class="alert alert-warning mb-0 mt-2"><?= $em($settingsError) ?></div>
        <?php endif; ?>
    </div>

    <div class="em-card">
        <h6 class="fw-bold mb-2"><i class="fas fa-paper-plane me-1"></i> Send a test email</h6>
        <form method="post" class="d-flex gap-2 flex-wrap align-items-end">
            <input type="hidden" name="csrf" value="<?= $em($csrf) ?>">
            <div style="flex:1;min-width:240px">
                <label class="form-label" for="em-to">Send to</label>
                <input class="form-control" type="email" id="em-to" name="to" required value="<?= $em($to) ?>" placeholder="you@example.com">
            </div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i> Send test</button>
        </form>
    </div>
</div>
<?php require 'footer.php'; ?>

<?php
declare(strict_types=1);

/*
 * System > SMS & Reminders: the SMS provider (Africa's Talking or any other
 * gateway), the payment reminder clients get, and the emails staff
 * get about payments due, late or at risk. Administrators only.
 * See includes/sms.php and includes/payment_reminders.php.
 */

$phead = 'SMS & Reminders';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payment_reminders.php';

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
if (empty($_SESSION['sms_settings_csrf'])) {
    $_SESSION['sms_settings_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['sms_settings_csrf'];
$actorId = (int)($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['Your session expired. Please try again.', 'danger', ''];
    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $action = (string)($_POST['action'] ?? '');
        $modal = ['save' => 'smsSettingsModal', 'test' => 'smsTestModal'][$action] ?? '';
        try {
            if ($action === 'save') {
                sms_settings_save($conn, $_POST, $actorId);
                app_setting_set($conn, 'payment_reminders_done', '', $actorId); // today's run uses the new settings
                unset($_SESSION['sms_settings_input']);
                $flash = ['Saved. SMS reminders are ' . (sms_settings($conn)['enabled'] ? 'ON.' : 'off.'), 'success', ''];
            } elseif ($action === 'push_check') {
                if (($why = push_problem()) !== '') {
                    throw new DomainException('Phone notifications: ' . $why . '.');
                }
                push_access_token(push_credentials());
                $flash = ['Connected to Firebase. Phone notifications can be sent.', 'success', ''];
            } elseif ($action === 'test' || $action === 'balance') {
                $s = sms_settings($conn);
                if (($problem = sms_settings_problem($s)) !== '') {
                    throw new DomainException($problem);
                }
                if ($action === 'balance') {
                    $flash = ["Connected to Africa's Talking. Balance: " . sms_balance($s) . '.', 'success', ''];
                } else {
                    $phone = (string)($_POST['phone'] ?? '');
                    if (yo_msisdn($phone) === '') {
                        throw new DomainException('Enter a Uganda mobile number, e.g. 0772 123456.');
                    }
                    $r = sms_send($conn, $s, $phone, 'Test message from Nsimbi Impact. SMS is working.', 'test');
                    $flash = $r['status'] === 'SENT'
                        ? ['The provider accepted the test message. Check that it arrives on the phone.', 'success', '']
                        : ['The test message was not confirmed: ' . $r['detail'], 'danger', ''];
                }
            }
        } catch (DomainException $e) {
            // A refused form opens again with the reason and what was typed (never the key).
            $flash = [$e->getMessage(), 'danger', $modal];
            if ($action === 'save') {
                $_SESSION['sms_settings_input'] = array_map(static fn($v): string => is_string($v) ? $v : '',
                    array_diff_key($_POST, ['api_key' => 1, 'csrf_token' => 1, 'action' => 1]));
            }
        }
    }
    $_SESSION['sms_settings_flash'] = $flash;
    header('Location: sms_settings.php', true, 303);
    exit();
}

$s = sms_settings($conn);
$problem = sms_settings_problem($s);
$on = $s['enabled'] && $problem === '';
[$flashMsg, $flashType, $reopenModal] = ($_SESSION['sms_settings_flash'] ?? []) + ['', '', ''];
$typed = $reopenModal === 'smsSettingsModal' ? ($_SESSION['sms_settings_input'] ?? null) : null;
unset($_SESSION['sms_settings_flash'], $_SESSION['sms_settings_input']);
// Form values: what was typed when a save was refused, else the saved settings.
$f = $typed === null ? $s : array_merge($s, $typed,
    ['enabled' => !empty($typed['enabled']), 'staff_weekly' => !empty($typed['staff_weekly'])]);
push_ensure_schema($conn);
$pushProblem = push_problem();
$phones = (int)$conn->query('SELECT COUNT(*) FROM push_tokens')->fetch_row()[0];
$log = $conn->query('SELECT * FROM sms_log ORDER BY id DESC LIMIT 50')->fetch_all(MYSQLI_ASSOC);

require "nav-head.php";
?>
<div class="page-header">
    <div>
        <div class="title">SMS &amp; Reminders</div>
        <div class="sub">Text clients before their loan payments are due, and email admins and loan officers who is due, late or at risk.</div>
    </div>
    <div class="btn-row">
        <?php if ($s['provider'] === 'africastalking'): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="balance">
            <button class="btn btn-ghost btn-sm" <?= $problem !== '' ? 'disabled' : '' ?>><i class="fas fa-plug"></i> Check connection</button>
        </form>
        <?php endif; ?>
        <button type="button" class="btn btn-ghost btn-sm" data-sms-open="smsTestModal" <?= $problem !== '' ? 'disabled' : '' ?>><i class="fas fa-paper-plane"></i> Send a test SMS</button>
        <button type="button" class="btn btn-primary btn-sm" data-sms-open="smsSettingsModal"><i class="fas fa-edit"></i> Change settings</button>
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
        <span class="badge <?= $on ? 'badge-success' : 'badge-muted' ?>"><?= $on ? 'SMS on' : 'SMS off' ?></span>
    </div>
    <div class="card-body">
        <div class="detail-grid">
            <div class="detail-item"><div class="lbl">Provider</div><div class="val"><?= h($s['provider'] === 'custom' ? (parse_url($s['custom_url'], PHP_URL_HOST) ?: SMS_PROVIDERS['custom']) : SMS_PROVIDERS[$s['provider']]) ?></div></div>
            <div class="detail-item"><div class="lbl">Username</div><div class="val"><?= h($s['username'] !== '' ? $s['username'] : 'Not set') ?></div></div>
            <div class="detail-item"><div class="lbl">API key</div><div class="val"><?= $s['api_key'] !== '' ? 'Saved' : 'Not set' ?></div></div>
            <div class="detail-item"><div class="lbl">Sender ID</div><div class="val"><?= h($s['sender_id'] !== '' ? $s['sender_id'] : 'Provider default') ?></div></div>
            <div class="detail-item"><div class="lbl">Client SMS</div><div class="val">Daily, from <?= (int)$s['remind_days'] ?> day<?= $s['remind_days'] === 1 ? '' : 's' ?> before the due date</div></div>
            <div class="detail-item"><div class="lbl">Due this week email</div><div class="val"><?= $s['staff_weekly'] ? 'Every Monday' : 'Never' ?></div></div>
            <div class="detail-item"><div class="lbl">Late and at risk email</div><div class="val"><?= h(SMS_LATE_EMAIL[$s['staff_late']]) ?></div></div>
            <div class="detail-item full"><div class="lbl">Message to clients</div><div class="val"><?= h($s['reminder_text']) ?></div></div>
        </div>
        <div class="form-help">Reminders go out each morning once the Payment reminders job is added under <a href="cron_jobs.php">Cron Jobs</a>. Until then they go out as staff use the system.</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-title"><span class="card-dot"></span> Phone notifications</div>
        <span class="badge <?= $pushProblem === '' ? 'badge-success' : 'badge-muted' ?>"><?= $pushProblem === '' ? 'On' : 'Off' ?></span>
    </div>
    <div class="card-body">
        <div class="detail-grid">
            <div class="detail-item"><div class="lbl">Firebase</div><div class="val"><?= h($pushProblem === '' ? 'Set up' : $pushProblem) ?></div></div>
            <div class="detail-item"><div class="lbl">Phones registered</div><div class="val"><?= $phones ?></div></div>
        </div>
        <div class="form-help">Clients, members and startups signed in to the app are notified on the same days as the SMS, free of charge, even when SMS is off.
            <?php if ($pushProblem !== ''): ?>To switch it on, put the path of the Firebase key file in FCM_CREDENTIALS in the server's .env file.<?php endif; ?></div>
        <?php if ($pushProblem === ''): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="push_check">
            <button class="btn btn-ghost btn-sm"><i class="fas fa-plug"></i> Check Firebase connection</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><div class="card-title"><span class="card-dot"></span> Last 50 messages</div></div>
    <?php if ($log): ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th>Sent</th><th>Phone</th><th>Loan</th><th>Message</th><th>Status</th><th>Cost</th></tr></thead>
            <tbody>
            <?php foreach ($log as $m): ?>
                <tr>
                    <td><?= h(date('j M Y, H:i', strtotime((string)$m['updated_at']))) ?></td>
                    <td><?= h($m['phone'] !== '' ? $m['phone'] : 'None') ?></td>
                    <td><?php if ($m['loan_id']): ?><a href="view_loan.php?id=<?= (int)$m['loan_id'] ?>">#<?= (int)$m['loan_id'] ?></a><?php else: ?>-<?php endif; ?></td>
                    <td class="td-wrap"><?= h($m['message']) ?></td>
                    <td class="td-wrap"><span class="badge <?= ['SENT' => 'badge-success', 'FAILED' => 'badge-danger'][$m['status']] ?? 'badge-warning' ?>"><?= h(SMS_STATUS_LABELS[$m['status']] ?? $m['status']) ?></span>
                        <?php if ($m['status'] !== 'SENT' && $m['detail'] !== null): ?><div class="td-note"><?= h($m['detail']) ?></div><?php endif; ?></td>
                    <td><?= h($m['cost'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="card-body"><div class="empty-state"><i class="fas fa-sms"></i><h3>No messages yet</h3><p>Messages appear here once they are sent.</p></div></div>
    <?php endif; ?>
</div>

<!-- Change settings -->
<div class="modal-overlay sms-modal" id="smsSettingsModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="smsSettingsTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-sms"></i></div>
                    <span class="modal-title-text" id="smsSettingsTitle">SMS &amp; reminder settings</span></div>
                <button type="button" class="modal-close" data-sms-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <?php if ($reopenModal === 'smsSettingsModal'): ?><div class="alert alert-danger"><?= h($flashMsg) ?></div><?php endif; ?>
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <div class="form-group">
                    <label class="check-line"><input type="checkbox" name="enabled" value="1" <?= $f['enabled'] ? 'checked' : '' ?>> Send payment reminders to clients by SMS</label>
                </div>
                <div class="form-group">
                    <label class="form-label" for="smsProvider">SMS provider</label>
                    <select class="form-control" id="smsProvider" name="provider">
                        <?php foreach (SMS_PROVIDERS as $key => $label): ?>
                            <option value="<?= h($key) ?>" <?= $f['provider'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="grid-2">
                    <div class="form-group">
                        <label class="form-label" for="smsUser">Username</label>
                        <input type="text" class="form-control" id="smsUser" name="username" value="<?= h($f['username']) ?>" autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="smsKey">API key or password</label>
                        <input type="password" class="form-control" id="smsKey" name="api_key" value="" autocomplete="new-password"
                               placeholder="<?= $s['api_key'] !== '' ? 'Saved - leave blank to keep' : '' ?>">
                    </div>
                </div>
                <div class="form-help" data-sms-provider="africastalking">Both are in your Africa's Talking account. The username "sandbox" with a sandbox key only tests: nothing reaches a real phone.</div>
                <div class="form-group">
                    <label class="form-label" for="smsSender">Sender ID (optional)</label>
                    <input type="text" class="form-control" id="smsSender" name="sender_id" maxlength="20" value="<?= h($f['sender_id']) ?>">
                    <div class="form-help">The name clients see. Leave blank unless your provider has approved one.</div>
                </div>
                <div data-sms-provider="custom">
                    <div class="form-group">
                        <label class="form-label" for="smsTemplate">Fill in for</label>
                        <select class="form-control" id="smsTemplate">
                            <option value="">Choose, or type the details below</option>
                            <?php foreach (SMS_TEMPLATES as $key => $t): ?><option value="<?= h($key) ?>"><?= h($t['label']) ?></option><?php endforeach; ?>
                        </select>
                        <div class="form-help">Then enter the API key from your account with them, save, and send a test SMS.</div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="smsUrl">Provider's web address</label>
                        <textarea class="form-control" id="smsUrl" name="custom_url" rows="3" placeholder="https://provider.example/send?user={username}&amp;password={key}&amp;to={phone}&amp;text={message}&amp;from={sender}"><?= h($f['custom_url']) ?></textarea>
                        <div class="form-help">Copy it from the provider's instructions and put {phone}, {message}, {username}, {key} and {sender} where those values go.</div>
                    </div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label class="form-label" for="smsMethod">Send as</label>
                            <select class="form-control" id="smsMethod" name="custom_method">
                                <?php foreach (SMS_CUSTOM_METHODS as $m => $label): ?><option value="<?= $m ?>" <?= $f['custom_method'] === $m ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="smsOk">Answer when it worked</label>
                            <input type="text" class="form-control" id="smsOk" name="custom_success" maxlength="100" value="<?= h($f['custom_success']) ?>" placeholder="e.g. OK">
                        </div>
                    </div>
                    <div id="smsBodyGroup"><div class="form-group">
                        <label class="form-label" for="smsBody">JSON to send</label>
                        <textarea class="form-control" id="smsBody" name="custom_body" rows="4" placeholder='{"to": "{phone}", "text": "{message}", "from": "{sender}"}'><?= h($f['custom_body']) ?></textarea>
                        <div class="form-help">{phone} is sent as 256772123456. Write +{phone} if the provider wants the plus sign.</div>
                    </div></div>
                    <div class="form-group">
                        <label class="form-label" for="smsHeaders">Request headers (optional)</label>
                        <textarea class="form-control" id="smsHeaders" name="custom_headers" rows="2" placeholder="Authorization: Bearer {key}"><?= h($f['custom_headers']) ?></textarea>
                        <div class="form-help">One on each line. Write {key} instead of the key itself.</div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="smsDays">Start reminding this many days before the due date</label>
                    <input type="number" class="form-control" id="smsDays" name="remind_days" min="1" max="14" value="<?= h($f['remind_days']) ?>" required>
                    <div class="form-help">One SMS a day until the payment is made or the due date passes.</div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="smsText">Message to clients</label>
                    <textarea class="form-control" id="smsText" name="reminder_text" rows="4" maxlength="400"><?= h($f['reminder_text']) ?></textarea>
                    <div class="form-help">You can use {name}, {amount}, {date}, {when}, {balance} and {loan}. Over 160 characters costs more than one SMS.</div>
                </div>
                <div class="form-group">
                    <label class="check-line"><input type="checkbox" name="staff_weekly" value="1" <?= $f['staff_weekly'] ? 'checked' : '' ?>> Email admins and loan officers every Monday with who should pay that week</label>
                </div>
                <div class="form-group">
                    <label class="form-label" for="smsLate">Email them who is late or at risk</label>
                    <select class="form-control" id="smsLate" name="staff_late">
                        <?php foreach (SMS_LATE_EMAIL as $key => $label): ?><option value="<?= h($key) ?>" <?= $f['staff_late'] === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-sms-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save settings</button>
            </div>
        </form>
    </div>
</div>

<!-- Test message -->
<div class="modal-overlay sms-modal" id="smsTestModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="smsTestTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-paper-plane"></i></div>
                    <span class="modal-title-text" id="smsTestTitle">Send a test SMS</span></div>
                <button type="button" class="modal-close" data-sms-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <?php if ($reopenModal === 'smsTestModal'): ?><div class="alert alert-danger"><?= h($flashMsg) ?></div><?php endif; ?>
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="test">
                <div class="form-group">
                    <label class="form-label" for="smsPhone">Phone number</label>
                    <input type="tel" class="form-control" id="smsPhone" name="phone" placeholder="0772 123456" required>
                    <div class="form-help">Costs one SMS from your provider's balance.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-sms-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send</button>
            </div>
        </form>
    </div>
</div>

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
        var t = e.target.closest('[data-sms-open]');
        if (t) { openModal(t.getAttribute('data-sms-open')); return; }
        var modal = e.target.closest('.sms-modal');
        if (modal && (e.target === modal || e.target.closest('[data-sms-close]'))) closeModal(modal);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.sms-modal.open').forEach(closeModal);
    });
    // Show only the chosen provider's fields.
    var provider = document.getElementById('smsProvider');
    function showProvider() {
        document.querySelectorAll('[data-sms-provider]').forEach(function (el) {
            el.hidden = el.getAttribute('data-sms-provider') !== provider.value;
        });
    }
    provider.addEventListener('change', showProvider);
    showProvider();
    var method = document.getElementById('smsMethod');
    function showBody() { document.getElementById('smsBodyGroup').hidden = method.value !== 'JSON'; }
    method.addEventListener('change', showBody);
    showBody();
    var templates = <?= json_encode(SMS_TEMPLATES, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    document.getElementById('smsTemplate').addEventListener('change', function () {
        var t = templates[this.value];
        if (!t) return;
        document.getElementById('smsUrl').value = t.url;
        document.getElementById('smsOk').value = t.success;
        document.getElementById('smsHeaders').value = t.headers;
        document.getElementById('smsBody').value = t.body;
        method.value = t.method;
        showBody();
    });
    <?php if ($reopenModal !== ''): ?>document.addEventListener('DOMContentLoaded', function () { openModal(<?= json_encode($reopenModal) ?>); });<?php endif; ?>
})();
</script>
<?php require "footer.php"; ?>

<?php
declare(strict_types=1);

/*
 * System > App Voices: save the Sunbird AI access token, choose the woman's
 * voice for Luganda and Kiswahili, correct the Luganda that is spoken, record
 * the mobile app's voice guide (one, those ticked or all that are missing) and
 * switch the recordings on for phones. Admins (role 1) only. The token is
 * stored encrypted and never shown again after saving.
 */

$phead = 'App Voices';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/voice_guide.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header('Location: dashboard.php');
    exit();
}

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

$csrf = $_SESSION['voice_csrf'] ??= bin2hex(random_bytes(32));

/* ---------- Listening ---------- */
if (isset($_GET['play'])) {
    session_write_close();
    voice_send_file(is_string($_GET['play']) ? $_GET['play'] : '', 'private, max-age=3600');
}

/* ---------- Actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $lang = (string)($_POST['lang'] ?? '');
    $validCsrf = hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''));

    // Called by the page's script, one recording at a time.
    if (in_array($action, ['record', 'sample', 'words'], true)) {
        session_write_close(); // other admin pages must not wait for Sunbird
        set_time_limit(240);
        header('Content-Type: application/json; charset=utf-8');
        try {
            if (!$validCsrf) {
                throw new VoiceTokenException('Your session expired. Reload the page and try again.');
            }
            $prompt = (string)($_POST['prompt'] ?? '');
            $made = match ($action) {
                'sample' => ['file' => voice_sample($conn, $lang, (string)($_POST['voice'] ?? ''))],
                'words' => voice_words_save($conn, $lang, $prompt, (string)($_POST['words'] ?? '')),
                'record' => voice_record($conn, $lang, $prompt),
            };
            echo json_encode(['ok' => true] + $made);
        } catch (Throwable $e) {
            $known = $e instanceof RuntimeException && !($e instanceof mysqli_sql_exception);
            if (!$known) {
                error_log('voice_settings.php: ' . $e->getMessage());
            }
            echo json_encode([
                'ok' => false,
                'message' => $known ? $e->getMessage() : 'Something went wrong on the server. See the error log.',
                'retry' => $e instanceof AiBusyException,
                'stop' => $e instanceof VoiceTokenException,
            ]);
        }
        exit;
    }

    $flash = ['Saved.', 'success'];
    // The tab to come back to.
    $tab = $action === 'live' ? 'app' : ($action === 'choose' && isset(VOICE_LANGUAGES[$lang]) ? $lang : 'token');
    try {
        if (!$validCsrf) {
            throw new RuntimeException('Your session expired. Please try again.');
        }
        switch ($action) {
            case 'token_save':
                voice_token_save($conn, (string)($_POST['token'] ?? ''));
                $tab = array_key_first(VOICE_LANGUAGES);
                $flash[0] = 'Sunbird accepted the token and it is saved. Now listen to the voices and choose one.';
                break;
            case 'token_test':
                voice_token_check(voice_token($conn));
                $flash[0] = 'The token works.';
                break;
            case 'token_delete':
                voice_token_delete($conn);
                $flash[0] = 'Token removed. Recordings already made still work.';
                break;
            case 'choose':
                voice_choose($conn, $lang, (string)($_POST['voice'] ?? ''));
                $flash[0] = VOICE_LANGUAGES[$lang]['label'] . ' voice chosen. Earlier recordings stay in use until you record again.';
                break;
            case 'live':
                $on = ($_POST['on'] ?? '') === '1';
                voice_setting_set($conn, 'live', $on ? '1' : '0');
                $flash[0] = $on
                    ? 'Phones now use these recordings. They pick them up when the app is next opened.'
                    : 'Switched off. Phones go back to their own voice when the app is next opened.';
                break;
            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        $flash = [$e->getMessage(), 'error'];
    }
    $_SESSION['voice_flash'] = $flash;
    header('Location: voice_settings.php?tab=' . $tab);
    exit;
}

/* ---------- View ---------- */
[$flashMsg, $flashType] = $_SESSION['voice_flash'] ?? ['', ''];
unset($_SESSION['voice_flash']);

$pageError = '';
$last4 = '';
$expiry = null;
$live = false;
$recordings = $missing = $chosen = [];
try {
    $last4 = voice_setting($conn, 'token_last4');
    if ($last4 !== '') {
        try {
            $expiry = voice_token_expiry(voice_token($conn));
        } catch (VoiceTokenException $e) {
            $pageError = $e->getMessage();
        }
    }
    $live = voice_is_live($conn);
    $recordings = voice_recordings($conn);
    foreach (array_keys(VOICE_LANGUAGES) as $lang) {
        $chosen[$lang] = voice_chosen($conn, $lang);
        $missing[$lang] = voice_missing($conn, $lang);
    }
} catch (Throwable $e) {
    $pageError = 'Could not load the voice settings: ' . $e->getMessage();
}
$secretMissing = (string)(getenv('APP_KEY') ?: getenv('JWT_SECRET') ?: '') === '';
$appPrompts = $prompts = voice_prompts();
try {
    $prompts = voice_spoken_prompts($conn);
} catch (Throwable $e) {
    $pageError = 'Could not load the changed words: ' . $e->getMessage();
}

$tabs = ['token' => ['fa-key', 'Access token']];
foreach (VOICE_LANGUAGES as $lang => $info) {
    $tabs[$lang] = ['fa-microphone', $info['label']];
}
$tabs['app'] = ['fa-mobile-alt', 'Use in the app'];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']])
    ? $_GET['tab']
    : ($last4 === '' ? 'token' : array_key_first(VOICE_LANGUAGES));
$pane = static fn(string $key): string => 'id="vg-' . h($key) . '" role="tabpanel" aria-labelledby="vg-tab-' . h($key) . '" tabindex="0" class="vg-card tab-pane' . ($tab === $key ? ' show active' : '') . '"';

require "nav-head.php";
?>

<style>
.vg-page { padding: 1rem; }
.vg-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 1.1rem; margin-bottom: 1rem; }
.vg-tabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; }
.vg-tabs .nav-link { white-space: nowrap; font-weight: 700; }
.vg-tabs + .tab-content > .vg-card { border-top: 0; border-radius: 0 0 14px 14px; }
.vg-card h5 { font-weight: 800; margin: 0 0 .25rem; }
.vg-note { border-radius: 10px; padding: .7rem 1rem; margin-bottom: 1rem; border: 1px solid; }
.vg-note.success { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
.vg-note.error { background: #fef2f2; color: #991b1b; border-color: #fecaca; }
.vg-note.warn { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.vg-row { display: flex; flex-wrap: wrap; gap: .6rem; align-items: end; }
.vg-row form { margin: 0; }
.vg-field { flex: 1 1 260px; }
.vg-field label { font-weight: 700; font-size: .85rem; display: block; margin-bottom: .25rem; }
.vg-field input { width: 100%; border: 1px solid #d1d5db; border-radius: 10px; padding: .55rem .7rem; }
.vg-voices { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: .8rem; margin: .8rem 0; }
.vg-voice { border: 1px solid #e5e7eb; border-radius: 12px; padding: .8rem; display: flex; flex-direction: column; gap: .5rem; }
.vg-voice.on { border-color: #16a34a; box-shadow: 0 0 0 2px rgba(22,163,74,.15); }
.vg-voice form { margin: 0; }
.vg-bar { height: 10px; border-radius: 999px; background: #e5e7eb; overflow: hidden; margin: .5rem 0; }
.vg-bar span { display: block; height: 100%; background: #16a34a; transition: width .3s; }
.vg-badge { font-size: .72rem; font-weight: 700; border-radius: 999px; padding: .15rem .6rem; white-space: nowrap; background: #f1f5f9; color: #475569; }
.vg-badge.ok { background: #dcfce7; color: #166534; }
.vg-badge.listen { background: #fef3c7; color: #92400e; }
.vg-scroll { max-height: 480px; overflow: auto; margin-top: .8rem; }
.vg-scroll td { vertical-align: middle; }
.vg-scroll small { color: #64748b; display: block; }
.vg-scroll textarea { width: 100%; min-width: 220px; border: 1px solid #d1d5db; border-radius: 10px; padding: .5rem .7rem; }
.vg-scroll input[type=checkbox] { width: 1.1rem; height: 1.1rem; }
</style>

<div class="container-fluid vg-page">
    <?php if ($flashMsg !== ''): ?><div class="vg-note <?= h($flashType) ?>" role="status"><?= h($flashMsg) ?></div><?php endif; ?>
    <?php if ($pageError !== ''): ?><div class="vg-note error"><?= h($pageError) ?></div><?php endif; ?>
    <?php if ($secretMissing): ?>
        <div class="vg-note warn">Add <code>APP_KEY=</code> with a long random value to the server <code>.env</code> file before saving the token. It is used to encrypt it.</div>
    <?php endif; ?>
    <div class="vg-note error" id="vgError" role="alert" hidden></div>

    <div class="stats-grid stats-compact">
        <a href="?tab=token" class="stat-card <?= $last4 !== '' ? 'c-blue' : 'c-red' ?>">
            <div class="stat-head">
                <div class="stat-ico <?= $last4 !== '' ? 'c-blue' : 'c-red' ?>"><i class="fas fa-key"></i></div>
                <span class="stat-badge <?= $last4 !== '' ? 'up' : 'down' ?>"><?= $last4 !== '' ? 'Saved' : 'Missing' ?></span>
            </div>
            <div class="stat-value sm"><?= $last4 !== '' ? 'Ends in ' . h($last4) : 'Not saved' ?></div>
            <div class="stat-label">Sunbird Token</div>
            <div class="stat-foot">
                <i class="fas fa-calendar-alt"></i>
                <?= $expiry === null ? 'Needed to record' : ($expiry < time() ? 'Stopped working ' : 'Works until ') . h(date('d M Y', $expiry)) ?>
            </div>
        </a>
        <?php foreach (VOICE_LANGUAGES as $lang => $info): ?>
            <?php
            $total = count(array_filter($prompts, static fn($p) => $p[$lang] !== ''));
            $left = count($missing[$lang] ?? []);
            ?>
            <a href="?tab=<?= h($lang) ?>" class="stat-card <?= $left ? 'c-orange' : 'c-green' ?>" id="vg-stat-<?= h($lang) ?>">
                <div class="stat-head">
                    <div class="stat-ico <?= $left ? 'c-orange' : 'c-green' ?>"><i class="fas fa-microphone"></i></div>
                    <span class="stat-badge flat"><?= ($chosen[$lang] ?? '') !== '' ? h($chosen[$lang]) : 'No voice' ?></span>
                </div>
                <div class="stat-value sm"><?= $total - $left ?> / <?= $total ?></div>
                <div class="stat-label"><?= h($info['label']) ?> Recorded</div>
                <div class="stat-foot"><i class="fas fa-info-circle"></i><span><?= $left ? $left . ' still to record' : 'All recorded' ?></span></div>
            </a>
        <?php endforeach; ?>
        <a href="?tab=app" class="stat-card <?= $live ? 'c-green' : 'c-indigo' ?>">
            <div class="stat-head">
                <div class="stat-ico <?= $live ? 'c-green' : 'c-indigo' ?>"><i class="fas fa-mobile-alt"></i></div>
                <span class="stat-badge <?= $live ? 'up' : 'flat' ?>"><?= $live ? 'On' : 'Off' ?></span>
            </div>
            <div class="stat-value sm"><?= $live ? 'Playing on phones' : 'Not in use' ?></div>
            <div class="stat-label">Use In The App</div>
            <div class="stat-foot"><i class="fas fa-code-branch"></i>App 1.0.8 or later</div>
        </a>
    </div>

    <ul class="nav nav-tabs vg-tabs" role="tablist">
        <?php foreach ($tabs as $key => [$icon, $label]): ?>
            <li class="nav-item" role="presentation">
                <button type="button" class="nav-link<?= $tab === $key ? ' active' : '' ?>" id="vg-tab-<?= h($key) ?>" role="tab"
                        data-bs-toggle="tab" data-bs-target="#vg-<?= h($key) ?>" data-tab="<?= h($key) ?>"
                        aria-controls="vg-<?= h($key) ?>" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>">
                    <i class="fas <?= h($icon) ?> me-1"></i><?= h($label) ?>
                    <?php if (isset(VOICE_LANGUAGES[$key])): ?><span class="vg-badge vg-tab-count"></span>
                    <?php elseif ($key === 'app'): ?><span class="vg-badge <?= $live ? 'ok' : '' ?>"><?= $live ? 'On' : 'Off' ?></span><?php endif; ?>
                </button>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="tab-content">
    <div <?= $pane('token') ?>>
        <h5><i class="fas fa-key text-primary me-2"></i>Sunbird access token</h5>
        <p class="text-muted">
            Sunbird AI makes the Luganda and Kiswahili voices. Create an account and an access token at
            <a href="https://api.sunbird.ai/keys" target="_blank" rel="noopener">api.sunbird.ai/keys</a>, then paste it here.
            It is stored encrypted on this server and is never sent to phones.
        </p>
        <div class="vg-row">
            <form method="post" class="vg-row" style="flex:1 1 420px">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="token_save">
                <div class="vg-field">
                    <label for="vgToken">Access token</label>
                    <input id="vgToken" name="token" type="password" autocomplete="new-password" required
                           placeholder="<?= $last4 !== '' ? 'Saved, ends in ' . h($last4) . '. Paste a new one to replace it' : '' ?>">
                </div>
                <button class="btn btn-primary" type="submit"><i class="fas fa-save me-1"></i>Check and save</button>
            </form>
            <?php if ($last4 !== ''): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <button class="btn btn-outline-primary" name="action" value="token_test" type="submit"><i class="fas fa-plug me-1"></i>Test</button>
                </form>
                <form method="post" onsubmit="return confirm('Remove the saved token? Recordings already made still work.');">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                    <button class="btn btn-outline-danger" name="action" value="token_delete" type="submit"><i class="fas fa-trash me-1"></i>Remove</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($expiry !== null): ?>
            <small class="text-muted d-block mt-2">
                <?= $expiry < time() ? 'This token stopped working on ' : 'This token works until ' ?><?= h(date('d M Y H:i', $expiry)) ?>.
                It is only needed while recording.
            </small>
        <?php endif; ?>
    </div>

    <?php foreach (VOICE_LANGUAGES as $lang => $info): ?>
        <?php
        $total = count(array_filter($prompts, static fn($p) => $p[$lang] !== ''));
        $left = $missing[$lang] ?? [];
        $ready = $total - count($left);
        $editable = in_array($lang, VOICE_EDITABLE, true);
        ?>
        <div <?= $pane($lang) ?> data-lang="<?= h($lang) ?>" data-total="<?= $total ?>" data-missing="<?= h(json_encode($left)) ?>">
            <h5><i class="fas fa-microphone text-primary me-2"></i><?= h($info['label']) ?></h5>
            <p class="text-muted mb-0">Listen first (the first time can take a minute), choose the voice, then record. Keep this page open while it records.</p>
            <div class="vg-voices">
                <?php foreach ($info['voices'] as $voice): ?>
                    <?php $on = ($chosen[$lang] ?? '') === $voice; ?>
                    <div class="vg-voice<?= $on ? ' on' : '' ?>">
                        <div class="d-flex justify-content-between"><strong><?= h($voice) ?></strong><?php if ($on): ?><span class="vg-badge ok">Chosen</span><?php endif; ?></div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-sample="<?= h($voice) ?>" <?= $last4 === '' ? 'disabled' : '' ?>><i class="fas fa-play me-1"></i>Listen</button>
                            <?php if (!$on): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="choose">
                                    <input type="hidden" name="lang" value="<?= h($lang) ?>">
                                    <button class="btn btn-sm btn-success" name="voice" value="<?= h($voice) ?>" type="submit">Choose</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="vg-bar"><span style="width:<?= $total ? round($ready / $total * 100) : 0 ?>%"></span></div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span class="vg-count"><?= $ready ?> of <?= $total ?> recorded</span>
                <button type="button" class="btn btn-sm btn-primary vg-all" <?= $last4 === '' || !$left ? 'disabled' : '' ?>><i class="fas fa-microphone me-1"></i>Record what is missing</button>
                <button type="button" class="btn btn-sm btn-outline-primary vg-picked" disabled><i class="fas fa-check-square me-1"></i>Record selected (<span>0</span>)</button>
                <button type="button" class="btn btn-sm btn-outline-danger vg-stop" hidden><i class="fas fa-stop me-1"></i>Stop</button>
            </div>
            <details class="mt-2" open>
                <summary><?= $editable ? 'Edit the words, listen, or select which to record' : 'Listen, or select which to record' ?></summary>
                <?php if ($editable): ?>
                    <p class="text-muted mt-2 mb-0">Editing changes what is spoken. The words on the app's own screens stay the same. Phones keep the earlier recording until you record the new words.</p>
                <?php endif; ?>
                <div class="vg-scroll">
                    <table class="table table-sm">
                        <thead><tr><th><input type="checkbox" class="vg-pick-all" aria-label="Select all"></th><th>Words</th><th>State</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($prompts as $key => $words): ?>
                            <?php
                            if ($words[$lang] === '') {
                                continue;
                            }
                            $r = $recordings[$lang][$key] ?? null;
                            $stale = in_array((string)$key, $left, true);
                            $edited = $words[$lang] !== $appPrompts[$key][$lang];
                            $check = $r && !$stale && (int)$r['needs_listen'] === 1;
                            ?>
                            <tr data-prompt="<?= h($key) ?>">
                                <td><input type="checkbox" class="vg-pick" aria-label="Select: <?= h($words['en']) ?>"></td>
                                <td>
                                    <span class="vg-text"><?= h($words[$lang]) ?></span>
                                    <small><?= h($words['en']) ?></small>
                                    <?php if ($editable): ?><small class="vg-app" <?= $edited ? '' : 'hidden' ?>>Edited. On the app's screen: <span><?= h($appPrompts[$key][$lang]) ?></span></small><?php endif; ?>
                                </td>
                                <td><span class="vg-badge vg-state <?= $check ? 'listen' : ($r && !$stale ? 'ok' : '') ?>"><?=
                                    !$r ? 'Not recorded' : ($stale ? 'Old: record again' : ($check ? 'Check this one' : 'Recorded'))
                                ?></span></td>
                                <td class="text-nowrap">
                                    <?php if ($editable): ?><button type="button" class="btn btn-sm btn-light vg-edit" title="Edit the words" aria-label="Edit the words"><i class="fas fa-pen"></i></button><?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-light vg-play" data-file="<?= h($r['file'] ?? '') ?>" <?= $r ? '' : 'disabled' ?> title="Listen" aria-label="Listen"><i class="fas fa-play"></i></button>
                                    <button type="button" class="btn btn-sm btn-light vg-one" <?= $last4 === '' ? 'disabled' : '' ?> title="Record again" aria-label="Record again"><i class="fas fa-redo"></i></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    <?php endforeach; ?>

    <div <?= $pane('app') ?>>
        <h5><i class="fas fa-mobile-alt text-primary me-2"></i>Use in the app</h5>
        <p class="text-muted">
            When this is on, phones download and play these recordings. Anything not recorded, or whose words are different in the
            installed app, is read by the phone's own voice. This needs version 1.0.8 of the app or later.
        </p>
        <?php if (!$live): ?>
            <p class="text-muted">Before switching on, ask Sunbird to confirm that their voices may be used in a commercial app, and have the words checked by fluent speakers.</p>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="live">
            <button class="btn <?= $live ? 'btn-outline-danger' : 'btn-success' ?>" name="on" value="<?= $live ? '0' : '1' ?>" type="submit"><?= $live ? 'Switch off' : 'Switch on for phones' ?></button>
        </form>
    </div>
    </div>
</div>

<script>
(function () {
    var csrf = <?= json_encode($csrf) ?>;
    var hasToken = <?= $last4 !== '' ? 'true' : 'false' ?>;
    var player = new Audio();
    var busy = false;
    var errorBox = document.getElementById('vgError');

    function fail(message) {
        errorBox.textContent = message;
        errorBox.hidden = !message;
        if (message) errorBox.scrollIntoView({ block: 'nearest' });
    }
    function play(file) {
        player.src = 'voice_settings.php?play=' + encodeURIComponent(file);
        player.play().catch(function (e) {
            // Browsers refuse sound that starts long after the click.
            fail(e.name === 'NotAllowedError' ? 'It is ready. Press Listen again to hear it.' : 'This browser could not play the recording.');
        });
    }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    // Sunbird can be busy or slow to start: try a few times before giving up.
    async function send(fields, stopped) {
        for (var attempt = 1; ; attempt++) {
            var data;
            try {
                var body = new FormData();
                body.append('csrf_token', csrf);
                Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
                var res = await fetch('voice_settings.php', { method: 'POST', body: body, credentials: 'same-origin' });
                data = await res.json();
            } catch (e) {
                data = { ok: false, retry: true, message: 'No usable answer from the server. You may need to sign in again.' };
            }
            if (data.ok || !data.retry || attempt === 4 || (stopped && stopped())) return data;
            await wait(attempt * 8000);
        }
    }
    function setBusy(on) {
        busy = on;
        document.querySelectorAll('.vg-one, [data-sample]').forEach(function (b) { b.disabled = on || !hasToken; });
        document.querySelectorAll('.vg-edit, .vg-editor button, .vg-editor textarea, .vg-pick, .vg-pick-all').forEach(function (b) { b.disabled = on; });
        document.querySelectorAll('[data-lang]').forEach(refresh);
    }
    // The buttons and counts that follow from what is missing and what is ticked.
    function refresh(card) {
        var total = +card.dataset.total, left = JSON.parse(card.dataset.missing).length;
        var all = card.querySelectorAll('.vg-pick').length, picked = card.querySelectorAll('.vg-pick:checked').length;
        var head = card.querySelector('.vg-pick-all'), btn = card.querySelector('.vg-picked');
        card.querySelector('.vg-all').disabled = busy || !hasToken || !left;
        btn.disabled = busy || !hasToken || !picked;
        btn.querySelector('span').textContent = picked;
        head.checked = all > 0 && picked === all;
        head.indeterminate = picked > 0 && picked < all;
        card.querySelector('.vg-count').textContent = (total - left) + ' of ' + total + ' recorded';
        var tabCount = document.querySelector('#vg-tab-' + card.dataset.lang + ' .vg-tab-count');
        tabCount.textContent = (total - left) + '/' + total;
        tabCount.classList.toggle('ok', !left);
        var stat = document.getElementById('vg-stat-' + card.dataset.lang);
        if (stat) {
            var checks = card.querySelectorAll('.vg-state.listen').length;
            stat.querySelector('.stat-value').textContent = (total - left) + ' / ' + total;
            stat.querySelector('.stat-foot span').textContent = left ? left + ' still to record'
                : (checks ? checks + ' to listen to' : 'All recorded');
            ['c-orange', 'c-green'].forEach(function (c, i) {
                var on = i === 0 ? !!left : !left;
                stat.classList.toggle(c, on);
                stat.querySelector('.stat-ico').classList.toggle(c, on);
            });
        }
        card.querySelector('.vg-bar span').style.width = (total ? (total - left) / total * 100 : 0) + '%';
    }
    function setMissing(card, key, isMissing) {
        var left = JSON.parse(card.dataset.missing).filter(function (k) { return k !== key; });
        if (isMissing) left.push(key);
        card.dataset.missing = JSON.stringify(left);
        refresh(card);
    }
    window.addEventListener('beforeunload', function (e) { if (busy || document.querySelector('.vg-editor')) e.preventDefault(); });

    // Reloading the page comes back to the same tab.
    document.querySelector('.vg-tabs').addEventListener('shown.bs.tab', function (e) {
        history.replaceState(null, '', '?tab=' + e.target.dataset.tab);
    });

    document.querySelectorAll('[data-lang]').forEach(function (card) {
        var lang = card.dataset.lang, stop = false;
        var stopBtn = card.querySelector('.vg-stop');

        async function record(key) {
            var row = card.querySelector('[data-prompt="' + key + '"]'), badge = row.querySelector('.vg-state');
            var before = [badge.className, badge.textContent];
            badge.className = 'vg-badge vg-state';
            badge.textContent = 'Recording…';
            var d = await send({ action: 'record', lang: lang, prompt: key }, function () { return stop; });
            if (!d.ok) {
                badge.className = before[0];
                badge.textContent = before[1];
                return d;
            }
            badge.className = 'vg-badge vg-state ' + (d.needs_listen ? 'listen' : 'ok');
            badge.textContent = d.needs_listen ? 'Check this one' : 'Recorded';
            var btn = row.querySelector('.vg-play');
            btn.dataset.file = d.file;
            btn.disabled = false;
            row.querySelector('.vg-pick').checked = false;
            setMissing(card, key, false);
            return d;
        }

        // Records one after another. Those that fail stay ticked.
        async function recordMany(keys) {
            if (editorOpen()) return;
            var failed = 0, message = '';
            stop = false;
            fail('');
            setBusy(true);
            stopBtn.hidden = false;
            stopBtn.disabled = false;
            for (var i = 0; i < keys.length && !stop; i++) {
                var d = await record(keys[i]);
                if (!d.ok) {
                    failed++;
                    message = d.message;
                    if (d.stop || failed === 3) break; // the rest would fail the same way
                }
            }
            stopBtn.hidden = true;
            setBusy(false);
            if (failed) fail(failed + ' could not be recorded. ' + message);
        }
        card.querySelector('.vg-all').addEventListener('click', function () { recordMany(JSON.parse(card.dataset.missing)); });
        card.querySelector('.vg-picked').addEventListener('click', function () {
            recordMany(Array.from(card.querySelectorAll('.vg-pick:checked'), function (c) { return c.closest('tr').dataset.prompt; }));
        });
        card.addEventListener('change', function (e) {
            if (e.target.classList.contains('vg-pick-all')) {
                card.querySelectorAll('.vg-pick').forEach(function (c) { c.checked = e.target.checked; });
            }
            refresh(card);
        });

        /* Changing the words */
        function editorOpen() {
            var open = card.querySelector('.vg-editor textarea');
            if (!open) return false;
            fail('Save or cancel the words you are editing first.');
            open.focus();
            return true;
        }
        function edit(row) {
            if (editorOpen()) return;
            fail('');
            var text = row.querySelector('.vg-text'), app = row.querySelector('.vg-app');
            var box = document.createElement('div'), area = document.createElement('textarea'), buttons = document.createElement('div');
            box.className = 'vg-editor';
            area.rows = 3;
            area.maxLength = <?= VOICE_MAX_LETTERS ?>;
            area.value = text.textContent;
            area.setAttribute('aria-label', 'Words to speak');
            buttons.className = 'd-flex flex-wrap gap-2 my-1';
            function button(label, style, run) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm ' + style;
                b.textContent = label;
                b.addEventListener('click', run);
                buttons.appendChild(b);
            }
            function close() {
                box.remove();
                text.hidden = false;
            }
            button('Save', 'btn-primary', async function () {
                if (!area.value.trim()) {
                    fail('Write the words to be spoken, or use the app\'s words.');
                    return area.focus();
                }
                fail('');
                setBusy(true);
                var d = await send({ action: 'words', lang: lang, prompt: row.dataset.prompt, words: area.value }, function () { return true; });
                setBusy(false);
                if (!d.ok) return fail(d.message);
                text.textContent = d.words;
                app.hidden = !d.edited;
                close();
                var badge = row.querySelector('.vg-state');
                if (d.missing) {
                    badge.className = 'vg-badge vg-state';
                    badge.textContent = row.querySelector('.vg-play').dataset.file ? 'Old: record again' : 'Not recorded';
                } else if (JSON.parse(card.dataset.missing).indexOf(row.dataset.prompt) !== -1) { // back to the words recorded
                    badge.className = 'vg-badge vg-state ok';
                    badge.textContent = 'Recorded';
                }
                setMissing(card, row.dataset.prompt, d.missing);
            });
            button('Cancel', 'btn-light', function () { fail(''); close(); });
            button('Use the app\'s words', 'btn-link', function () { area.value = app.querySelector('span').textContent; area.focus(); });
            box.append(area, buttons);
            text.hidden = true;
            text.after(box);
            area.focus();
        }
        stopBtn.addEventListener('click', function () { stop = true; stopBtn.disabled = true; });

        card.addEventListener('click', async function (e) {
            var b = e.target.closest('button');
            if (!b || b.disabled) return;
            if (b.classList.contains('vg-play')) return play(b.dataset.file);
            if (b.classList.contains('vg-edit')) return edit(b.closest('tr'));
            var one = b.classList.contains('vg-one');
            if (!one && !b.dataset.sample) return;
            if (one && editorOpen()) return;
            stop = false;
            fail('');
            setBusy(true);
            var d;
            if (one) {
                d = await record(b.closest('tr').dataset.prompt);
            } else {
                var label = b.innerHTML;
                b.textContent = 'Preparing…';
                d = await send({ action: 'sample', lang: lang, voice: b.dataset.sample });
                b.innerHTML = label;
            }
            setBusy(false);
            if (d.ok) play(d.file); else fail(d.message);
        });
        refresh(card); // browsers can keep ticks when the page is reloaded
    });
})();
</script>

<?php require "footer.php"; ?>

<?php
/**
 * Staff borrower settings: change password (saved by user_settings.php for
 * the signed-in staff member only). Styled by /assets/css/portal-profile.css.
 */
require "nav-head.php";

if (!isset($_SESSION['logged_in'])) {
    page_error(403, 'Your account cannot open this page.');
}

if (empty($_SESSION['staff_settings_csrf'])) {
    $_SESSION['staff_settings_csrf'] = bin2hex(random_bytes(16));
}
$message = (string)($_SESSION['message'] ?? '');
$messageType = (string)($_SESSION['message_type'] ?? 'info');
unset($_SESSION['message'], $_SESSION['message_type']);
$h = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="../assets/css/portal-profile.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/css/portal-profile.css') ?>">
<style>
.pp-settings{max-width:620px;margin:0 auto}
.pp-pass{position:relative}
.pp-pass input{padding-right:2.8rem}
.pp-pass button{position:absolute;right:.35rem;top:50%;transform:translateY(-50%);border:0;background:transparent;color:var(--pp-muted);cursor:pointer;padding:.35rem .5rem;border-radius:8px}
.pp-pass button:hover{color:var(--pp-text);background:var(--pp-bg)}
.pp-rules{margin:.1rem 0 0;padding:0;list-style:none;display:grid;gap:.25rem;font-size:.78rem;color:var(--pp-muted)}
.pp-rules li.ok{color:#15803d}
.pp-rules i{width:1rem}
</style>

<div class="pp">
  <div class="pp-settings">
    <div class="pp-card">
      <div class="pp-card-head">
        <div>
          <h3><i class="fas fa-lock"></i> Change password</h3>
          <p>Use a password you don't use anywhere else.</p>
        </div>
      </div>
      <div class="pp-card-body">
        <?php if ($message !== ''): ?>
          <div class="pp-alert <?= $messageType === 'success' ? 'ok' : 'err' ?>" role="status">
            <i class="fas <?= $messageType === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i> <?= $h($message) ?>
          </div>
        <?php endif; ?>

        <form method="post" action="user_settings.php" class="pp-form" id="passwordForm" novalidate>
          <input type="hidden" name="csrf" value="<?= $h($_SESSION['staff_settings_csrf']) ?>">

          <div class="pp-field">
            <label for="current_password">Current password</label>
            <div class="pp-pass">
              <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
              <button type="button" data-show="current_password" aria-label="Show password"><i class="fas fa-eye"></i></button>
            </div>
          </div>

          <div class="pp-field">
            <label for="password">New password</label>
            <div class="pp-pass">
              <input type="password" id="password" name="password" minlength="8" autocomplete="new-password" required>
              <button type="button" data-show="password" aria-label="Show password"><i class="fas fa-eye"></i></button>
            </div>
          </div>

          <div class="pp-field">
            <label for="con_password">Confirm new password</label>
            <div class="pp-pass">
              <input type="password" id="con_password" name="con_password" minlength="8" autocomplete="new-password" required>
              <button type="button" data-show="con_password" aria-label="Show password"><i class="fas fa-eye"></i></button>
            </div>
          </div>

          <ul class="pp-rules" aria-live="polite">
            <li data-rule="length"><i class="fas fa-circle"></i> At least 8 characters</li>
            <li data-rule="match"><i class="fas fa-circle"></i> Both new passwords match</li>
          </ul>

          <div class="pp-form-foot">
            <button type="submit" name="submit" value="1" class="pp-btn pp-btn-primary" id="passwordSave"><i class="fas fa-check"></i> Update password</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var form = document.getElementById('passwordForm');
  var pass = document.getElementById('password');
  var confirm = document.getElementById('con_password');
  var current = document.getElementById('current_password');
  var save = document.getElementById('passwordSave');

  form.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-show]');
    if (!btn) return;
    var input = document.getElementById(btn.getAttribute('data-show'));
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    btn.innerHTML = '<i class="fas ' + (show ? 'fa-eye-slash' : 'fa-eye') + '"></i>';
  });

  function check() {
    var longEnough = pass.value.length >= 8;
    var matches = pass.value !== '' && pass.value === confirm.value;
    form.querySelector('[data-rule="length"]').classList.toggle('ok', longEnough);
    form.querySelector('[data-rule="match"]').classList.toggle('ok', matches);
    form.querySelectorAll('.pp-rules li').forEach(function (li) {
      li.querySelector('i').className = 'fas ' + (li.classList.contains('ok') ? 'fa-check-circle' : 'fa-circle');
    });
    save.disabled = !(longEnough && matches && current.value !== '');
  }
  [pass, confirm, current].forEach(function (el) { el.addEventListener('input', check); });
  check();
})();
</script>
<?php require "footer.php"; ?>

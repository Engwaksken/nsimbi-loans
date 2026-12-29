<?php
/**
 * Staff borrower profile: who they are, employment, salary and payout
 * details, profile photo, and a form to update contact / salary / bank
 * details (saved by edited_profile.php for the signed-in staff member only).
 * Styled by the shared /assets/css/portal-profile.css.
 */
require "nav-head.php";

if (!isset($_SESSION['logged_in'])) {
    page_error(403, 'Please sign in to continue.');
}

require_once dirname(__DIR__) . '/includes/profile_photo.php';

$user_id = (int)$_SESSION['logged_in'];

$stmt = $conn->prepare("
    SELECT user.fname, user.lname, user.email, user.status, members.*
    FROM members
    INNER JOIN user ON members.user_id = user.id
    WHERE members.user_id = ?
    ORDER BY members.id DESC
    LIMIT 1
");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$p = $stmt->get_result()->fetch_assoc() ?: [];
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM loan WHERE client_id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$loanCount = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
$stmt->close();

$photoPath = profile_photo_path($conn, $user_id);
$fullName = trim((string)($p['fname'] ?? '') . ' ' . (string)($p['lname'] ?? ''));
$initials = strtoupper(substr((string)($p['fname'] ?? ''), 0, 1) . substr((string)($p['lname'] ?? ''), 0, 1));
$isActive = (int)($p['status'] ?? 0) === 1;

if (empty($_SESSION['staff_photo_csrf'])) {
    $_SESSION['staff_photo_csrf'] = bin2hex(random_bytes(16));
}
if (empty($_SESSION['staff_profile_csrf'])) {
    $_SESSION['staff_profile_csrf'] = bin2hex(random_bytes(16));
}
[$photoFlash, $photoFlashType] = $_SESSION['staff_photo_flash'] ?? ['', ''];
[$profileFlash, $profileFlashType] = $_SESSION['staff_profile_flash'] ?? ['', ''];
unset($_SESSION['staff_photo_flash'], $_SESSION['staff_profile_flash']);

$h = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
/** Value, or a muted "Not provided". */
$show = static function ($v) use ($h): string {
    $v = trim((string)($v ?? ''));
    return $v !== '' ? $h($v) : '<span class="pp-empty">Not provided</span>';
};
$ugx = static function ($v) use ($show): string {
    $v = trim((string)($v ?? ''));
    return is_numeric($v) ? 'UGX ' . number_format((float)$v) : $show($v);
};
$date = static function ($v) use ($show, $h): string {
    $t = strtotime((string)($v ?? ''));
    return $t && (string)$v !== '0000-00-00' ? $h(date('j M Y', $t)) : $show('');
};
$item = static fn(string $label, string $html, bool $full = false): string =>
    '<div class="pp-item' . ($full ? ' full' : '') . '"><dt>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</dt><dd>' . $html . '</dd></div>';

$role = trim((string)($p['job_title'] ?? ''));
$dept = trim((string)($p['department'] ?? ''));
?>
<link rel="stylesheet" href="../assets/css/portal-profile.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/css/portal-profile.css') ?>">

<div class="pp">
  <?php if ($profileFlash !== ''): ?>
    <div class="pp-alert <?= $profileFlashType === 'success' ? 'ok' : 'err' ?>" role="status">
      <i class="fas <?= $profileFlashType === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i> <?= $h($profileFlash) ?>
    </div>
  <?php endif; ?>

  <section class="pp-hero">
    <?= profile_avatar($photoPath, $initials, 'pp-avatar', $fullName) ?>
    <div class="pp-hero-main">
      <h2><?= $h($fullName !== '' ? $fullName : 'My profile') ?></h2>
      <?php if ($role !== '' || $dept !== ''): ?>
        <p class="pp-role"><?= $h(implode(' · ', array_filter([$role, $dept]))) ?></p>
      <?php endif; ?>
      <div class="pp-meta">
        <?php if (!empty($p['employer'])): ?><span><i class="fas fa-building"></i><?= $h($p['employer']) ?></span><?php endif; ?>
        <?php if (!empty($p['email'])): ?><span><i class="fas fa-envelope"></i><?= $h($p['email']) ?></span><?php endif; ?>
        <?php if (!empty($p['phone'])): ?><span><i class="fas fa-phone"></i><?= $h($p['phone']) ?></span><?php endif; ?>
      </div>
      <div class="pp-tags">
        <span class="pp-tag <?= $isActive ? 'ok' : 'bad' ?>"><?= $isActive ? 'Active' : 'Blocked' ?></span>
        <?php if (!empty($p['employment_status'])): ?><span class="pp-tag"><?= $h($p['employment_status']) ?></span><?php endif; ?>
        <?php if (!empty($p['employee_no'])): ?><span class="pp-tag">Staff no. <?= $h($p['employee_no']) ?></span><?php endif; ?>
      </div>
    </div>
    <div class="pp-hero-actions">
      <a class="pp-btn pp-btn-light" href="#edit-profile"><i class="fas fa-pen"></i> Edit details</a>
      <a class="pp-btn pp-btn-ghost" href="requesting_loan"><i class="fas fa-plus"></i> Apply for a loan</a>
    </div>
  </section>

  <div class="pp-kpis">
    <div class="pp-kpi"><div class="pp-kpi-ico"><i class="fas fa-shield-alt"></i></div>
      <div><div class="pp-kpi-lbl">Loan limit</div><div class="pp-kpi-val"><?= $ugx($p['loan_limit'] ?? '') ?></div></div></div>
    <div class="pp-kpi"><div class="pp-kpi-ico"><i class="fas fa-file-invoice-dollar"></i></div>
      <div><div class="pp-kpi-lbl">Loans taken</div><div class="pp-kpi-val"><?= number_format($loanCount) ?></div></div></div>
    <div class="pp-kpi"><div class="pp-kpi-ico"><i class="fas fa-wallet"></i></div>
      <div><div class="pp-kpi-lbl">Net salary</div><div class="pp-kpi-val"><?= $ugx($p['net_salary'] ?? '') ?></div></div></div>
    <div class="pp-kpi"><div class="pp-kpi-ico"><i class="fas fa-calendar-check"></i></div>
      <div><div class="pp-kpi-lbl">Member since</div><div class="pp-kpi-val"><?= $date($p['created_at'] ?? '') ?></div></div></div>
  </div>

  <div class="pp-grid">
    <div>
      <section class="pp-card">
        <div class="pp-card-head"><h3><i class="fas fa-user"></i> Personal details</h3></div>
        <div class="pp-card-body"><dl class="pp-dl">
          <?= $item('First name', $show($p['fname'] ?? '')) ?>
          <?= $item('Last name', $show($p['lname'] ?? '')) ?>
          <?= $item('National ID (NIN)', $show($p['nin'] ?? '')) ?>
          <?= $item('Date of birth', $date($p['dob'] ?? '')) ?>
          <?= $item('Gender', $show(ucfirst((string)($p['gender'] ?? '')))) ?>
          <?= $item('Phone', $show($p['phone'] ?? '')) ?>
          <?= $item('Personal email', $show($p['email'] ?? '')) ?>
          <?= $item('Work email', $show($p['work_email'] ?? '')) ?>
          <?= $item('Home address', $show($p['home_address'] ?? ''), true) ?>
        </dl></div>
      </section>

      <section class="pp-card">
        <div class="pp-card-head"><h3><i class="fas fa-briefcase"></i> Employment</h3></div>
        <div class="pp-card-body"><dl class="pp-dl">
          <?= $item('Employer', $show($p['employer'] ?? '')) ?>
          <?= $item('Department', $show($dept)) ?>
          <?= $item('Job title', $show($role)) ?>
          <?= $item('Staff number', $show($p['employee_no'] ?? '')) ?>
          <?= $item('Employment status', $show($p['employment_status'] ?? '')) ?>
          <?= $item('Employed since', $date($p['date_employment'] ?? '')) ?>
        </dl></div>
      </section>

      <section class="pp-card">
        <div class="pp-card-head"><h3><i class="fas fa-university"></i> Salary and payout</h3></div>
        <div class="pp-card-body"><dl class="pp-dl">
          <?= $item('Gross salary', $ugx($p['gross_salary'] ?? '')) ?>
          <?= $item('Net salary', $ugx($p['net_salary'] ?? '')) ?>
          <?= $item('Bank', $show($p['bank_name'] ?? '')) ?>
          <?= $item('Account number', $show($p['bank_account'] ?? '')) ?>
        </dl></div>
      </section>
    </div>

    <div>
      <section class="pp-card">
        <div class="pp-card-head"><div><h3><i class="fas fa-camera"></i> Profile photo</h3><p>Used to confirm your identity on loan applications.</p></div></div>
        <div class="pp-card-body">
          <?php if ($photoFlash !== ''): ?>
            <div class="pp-alert <?= $photoFlashType === 'success' ? 'ok' : 'err' ?>"><?= $h($photoFlash) ?></div>
          <?php endif; ?>
          <form method="post" action="profile_photo_action.php" enctype="multipart/form-data" id="photoForm" novalidate>
            <input type="hidden" name="csrf" value="<?= $h($_SESSION['staff_photo_csrf']) ?>">
            <div class="selfie-box" data-selfie>
              <div class="selfie-preview"><img alt="Your selfie" hidden><i class="fas fa-user"></i></div>
              <div class="selfie-body">
                <button type="button" class="pp-btn pp-btn-outline" data-selfie-start><i class="fas fa-camera"></i> <?= $photoPath !== '' ? 'Take a new selfie' : 'Take a selfie' ?></button>
                <div class="selfie-help" data-selfie-help>Face the camera in good light, with no sunglasses or hat.</div>
              </div>
              <input type="file" class="selfie-input" name="profile_img" accept="image/jpeg,image/png" capture="user" required aria-label="Your selfie">
            </div>
            <div class="pp-form-foot"><button type="submit" class="pp-btn pp-btn-primary" id="photoSave" disabled><i class="fas fa-save"></i> Save photo</button></div>
          </form>
        </div>
      </section>

      <section class="pp-card" id="edit-profile">
        <div class="pp-card-head"><div><h3><i class="fas fa-pen"></i> Update details</h3><p>Keep your contact, salary and payout details current.</p></div></div>
        <div class="pp-card-body">
          <form method="post" action="edited_profile.php" class="pp-form">
            <input type="hidden" name="csrf" value="<?= $h($_SESSION['staff_profile_csrf']) ?>">
            <div class="pp-form-row">
              <div class="pp-field"><label for="ppGross">Gross salary (UGX)</label>
                <input id="ppGross" type="number" min="0" step="1" name="gross_salary" value="<?= $h($p['gross_salary'] ?? '') ?>" required></div>
              <div class="pp-field"><label for="ppNet">Net salary (UGX) <span class="pp-hint">calculated</span></label>
                <input id="ppNet" type="number" min="0" step="1" name="net_salary" value="<?= $h($p['net_salary'] ?? '') ?>" required></div>
            </div>
            <div class="pp-form-row">
              <div class="pp-field"><label for="ppPhone">Phone</label>
                <input id="ppPhone" type="tel" name="phone" maxlength="40" value="<?= $h($p['phone'] ?? '') ?>" required></div>
              <div class="pp-field"><label for="ppAddr">Home address</label>
                <input id="ppAddr" name="home_address" maxlength="255" value="<?= $h($p['home_address'] ?? '') ?>" required></div>
            </div>
            <div class="pp-form-row">
              <div class="pp-field"><label for="ppBank">Bank</label>
                <input id="ppBank" name="bank_name" maxlength="190" value="<?= $h($p['bank_name'] ?? '') ?>" required></div>
              <div class="pp-field"><label for="ppAcct">Account number</label>
                <input id="ppAcct" name="bank_account" inputmode="numeric" maxlength="40" pattern="[0-9 -]{5,40}" value="<?= $h($p['bank_account'] ?? '') ?>" required></div>
            </div>
            <div class="pp-form-foot"><button type="submit" class="pp-btn pp-btn-primary"><i class="fas fa-check"></i> Save changes</button></div>
          </form>
        </div>
      </section>
    </div>
  </div>
</div>

<script src="../assets/js/net-salary.js?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/js/net-salary.js') ?>"></script>
<script src="../assets/js/selfie-capture.js?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/js/selfie-capture.js') ?>"></script>
<script>
document.getElementById('photoForm').addEventListener('selfie:change', function () {
  document.getElementById('photoSave').disabled = false;
});
</script>
<?php require "footer.php"; ?>

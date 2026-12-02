<?php
declare(strict_types=1);

require_once __DIR__ . '/portal.php';

$loans = stp_loans($conn, (int)$stpStartup['id']);
$openStatuses = ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED', 'OUTSTANDING', 'OVERDUE', 'ACTIVE'];
$openLoan = null;
$borrowed = 0.0;
$balance = 0.0;
foreach ($loans as $loan) {
    $status = strtoupper(trim((string)$loan['status']));
    if (!$openLoan && in_array($status, $openStatuses, true)) {
        $openLoan = $loan;
    }
    if (in_array($status, ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'APPROVED', 'CLEARED'], true)) {
        $borrowed += (float)$loan['amount'];
    }
    if (in_array($status, ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'APPROVED'], true)) {
        $balance += (float)$loan['loan_balance'];
    }
}

$profileFields = ['company_name', 'ceo_name', 'phone', 'email', 'company_location', 'bank_name', 'account_name', 'account_number'];
$filled = count(array_filter($profileFields, static fn($f) => trim((string)($stpStartup[$f] ?? '')) !== ''));
$completion = (int)round($filled / count($profileFields) * 100);

$esoName = '';
if (!empty($stpStartup['eso_id']) && ($eso = eso_find($conn, (int)$stpStartup['eso_id']))) {
    $esoName = (string)$eso['name'];
}

stp_page_start('Dashboard');
?>
<h3 class="stp-page-title">Welcome, <?= stp_e($stpStartup['company_name']) ?></h3>
<p class="stp-sub">
    <?= $esoName !== '' ? 'Supported by ' . stp_e($esoName) . '. ' : '' ?>
    Apply for working capital, LPO financing or asset financing and follow your loans here.
</p>
<?= stp_flash_html() ?>
<?php require_once dirname(__DIR__) . '/includes/client_notices.php'; echo client_notices_panel($conn, $stpUserId); ?>

<div class="row g-3 mb-1">
    <div class="col-md-4"><div class="stp-card stp-stat"><i class="fas fa-hand-holding-usd"></i><div><b><?= stp_money($borrowed) ?></b><span>Total financing received</span></div></div></div>
    <div class="col-md-4"><div class="stp-card stp-stat"><i class="fas fa-balance-scale"></i><div><b><?= stp_money($balance) ?></b><span>Balance to repay</span></div></div></div>
    <div class="col-md-4"><div class="stp-card stp-stat"><i class="fas fa-file-invoice"></i><div><b><?= count($loans) ?></b><span>Applications made</span></div></div></div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="stp-card">
            <?php if ($openLoan): ?>
                <h5 class="mb-3">Current loan #<?= (int)$openLoan['id'] ?></h5>
                <p class="mb-1">
                    <span class="badge text-bg-<?= stp_status_class((string)$openLoan['status']) ?>"><?= stp_e(stp_status_label((string)$openLoan['status'])) ?></span>
                    <span class="stp-type ms-2"><?= stp_e(loan_financing_type_label($openLoan['loan_type'] ?? null)) ?></span>
                </p>
                <p class="mb-1"><?= stp_money($openLoan['amount']) ?> over <?= (int)$openLoan['loan_period'] ?> month(s), total to repay <?= stp_money((float)$openLoan['amount'] + (float)$openLoan['interest']) ?>.</p>
                <p class="text-muted mb-3">Due <?= stp_e(stp_date($openLoan['due_date'] ?? null)) ?></p>
                <a class="btn btn-outline-primary" href="loans">View my loans</a>
            <?php elseif (stp_can_apply($stpStartup)): ?>
                <h5>Ready to grow?</h5>
                <p class="text-muted">Apply for a standard loan, finance a Local Purchase Order (LPO) you received, or let us buy a machine for you from your supplier (asset financing).</p>
                <a class="btn btn-primary" href="new-application"><i class="fas fa-plus-circle me-1"></i> Apply for financing</a>
            <?php else: ?>
                <h5>Your registration is being reviewed</h5>
                <p class="text-muted mb-0">You can apply for financing once our team has approved your startup.</p>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="stp-card">
            <h5 class="mb-3">Profile</h5>
            <div class="progress mb-2" role="progressbar" aria-valuenow="<?= $completion ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Profile completion">
                <div class="progress-bar" style="width:<?= $completion ?>%"><?= $completion ?>%</div>
            </div>
            <p class="text-muted small"><?= $completion < 100 ? 'Add your bank details so a loan can be paid out without delay.' : 'Your profile is complete.' ?></p>
            <dl class="row small mb-3">
                <dt class="col-5">Founder / CEO</dt><dd class="col-7"><?= stp_e($stpStartup['ceo_name'] ?: '-') ?></dd>
                <dt class="col-5">Phone</dt><dd class="col-7"><?= stp_e($stpStartup['phone'] ?: '-') ?></dd>
                <dt class="col-5">Location</dt><dd class="col-7"><?= stp_e($stpStartup['company_location'] ?: '-') ?></dd>
                <dt class="col-5">Bank</dt><dd class="col-7"><?= stp_e($stpStartup['bank_name'] ?: '-') ?></dd>
            </dl>
            <a class="btn btn-sm btn-outline-secondary" href="profile"><i class="fas fa-user-edit me-1"></i> Edit profile</a>
        </div>
    </div>
</div>
<?php stp_page_end(); ?>

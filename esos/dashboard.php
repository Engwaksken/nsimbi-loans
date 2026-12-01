<?php
declare(strict_types=1);

require_once __DIR__ . '/portal.php';

$startups = eso_startups($conn, (int)$esoRow['id']);
$counts = ['pending' => 0, 'active' => 0, 'funded' => 0];
foreach ($startups as $s) {
    $status = strtolower((string)$s['status']);
    if (isset($counts[$status])) {
        $counts[$status]++;
    }
    [, $loanStatus] = array_pad(explode('|', (string)$s['latest_loan']), 3, '');
    if (in_array(strtoupper($loanStatus), ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'APPROVED', 'CLEARED'], true)) {
        $counts['funded']++;
    }
}
$shareLink = startup_apps_site_url('/apply-startup?eso=' . (int)$esoRow['id']);

$flash = (string)($_SESSION['eso_portal_flash'] ?? '');
unset($_SESSION['eso_portal_flash']);

$statusBadge = static fn(string $status): string => match (strtolower($status)) {
    'active'   => '<span class="badge text-bg-success">Approved</span>',
    'pending'  => '<span class="badge text-bg-warning">Waiting for approval</span>',
    'rejected' => '<span class="badge text-bg-danger">Not approved</span>',
    default    => '<span class="badge text-bg-secondary">' . eso_p_e(ucfirst($status)) . '</span>',
};

eso_page_start('My Startups', 'dashboard');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
        <h3 class="fw-bold mb-1">Startups you support</h3>
        <p class="text-muted">Register the businesses you work with. Once we approve a startup, it signs in and applies for financing.</p>
    </div>
    <a class="btn btn-success" href="add-startup"><i class="fas fa-plus-circle me-1"></i> Register a startup</a>
</div>
<?php if ($flash !== ''): ?><div class="alert alert-success"><?= eso_p_e($flash) ?></div><?php endif; ?>

<div class="row g-3 mb-1">
    <div class="col-md-3"><div class="eso-card eso-stat"><b><?= count($startups) ?></b><span>Startups registered</span></div></div>
    <div class="col-md-3"><div class="eso-card eso-stat"><b><?= $counts['pending'] ?></b><span>Waiting for approval</span></div></div>
    <div class="col-md-3"><div class="eso-card eso-stat"><b><?= $counts['active'] ?></b><span>Approved</span></div></div>
    <div class="col-md-3"><div class="eso-card eso-stat"><b><?= $counts['funded'] ?></b><span>Financed</span></div></div>
</div>

<div class="eso-card">
    <h6 class="fw-bold">Let startups register themselves</h6>
    <p class="text-muted small mb-2">Share this link. Startups that register through it are linked to <?= eso_p_e($esoRow['name']) ?>.</p>
    <div class="input-group">
        <input class="form-control" id="shareLink" value="<?= eso_p_e($shareLink) ?>" readonly>
        <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('shareLink').value);this.textContent='Copied';">Copy</button>
    </div>
</div>

<div class="eso-card">
    <?php if (!$startups): ?>
        <p class="text-muted mb-0">You have not registered any startups yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Startup</th><th>Founder</th><th>Location</th><th>Registered</th><th>Status</th><th>Latest loan</th></tr></thead>
                <tbody>
                <?php foreach ($startups as $s): ?>
                    <?php [$loanId, $loanStatus, $loanAmount] = array_pad(explode('|', (string)$s['latest_loan']), 3, ''); ?>
                    <tr>
                        <td><strong><?= eso_p_e($s['company_name']) ?></strong><div class="small text-muted"><?= eso_p_e($s['sector']) ?></div></td>
                        <td><?= eso_p_e($s['ceo_name']) ?><div class="small text-muted"><?= eso_p_e($s['phone']) ?></div></td>
                        <td><?= eso_p_e(trim($s['company_location'] . ($s['district'] ? ', ' . $s['district'] : ''), ', ')) ?></td>
                        <td><?= eso_p_e($s['created_at'] ? date('j M Y', strtotime((string)$s['created_at'])) : '-') ?></td>
                        <td><?= $statusBadge((string)$s['status']) ?><?php if ($s['status'] === 'rejected' && $s['review_note']): ?><div class="small text-muted"><?= eso_p_e($s['review_note']) ?></div><?php endif; ?></td>
                        <td><?= $loanId !== '' ? '#' . (int)$loanId . ' ' . eso_p_e(ucfirst(strtolower($loanStatus))) . '<div class="small text-muted">UGX ' . number_format((float)$loanAmount) . '</div>' : '<span class="text-muted">None yet</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php eso_page_end(); ?>

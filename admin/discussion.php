<?php
/**
 * One staff discussion (includes/staff_discussions.php), with links to the
 * borrower and loan. Notifications and the Discussions inbox open this page.
 */
require 'nav-head.php';
require_once dirname(__DIR__) . '/includes/staff_discussions.php';

$discussionId = (int)($_GET['id'] ?? 0);
$d = null;
try {
    discussions_ensure_schema($conn);
    $d = discussion_load($conn, $discussionId);
} catch (Throwable $e) {
    error_log('discussion.php: ' . $e->getMessage());
}

if (!$d || !discussion_can_access($conn, $d)) {
    echo '<div class="alert alert-danger">' . ($d ? 'You do not have access to this discussion.' : 'Discussion not found.') . '</div>';
    echo '<p><a href="discussions.php" class="btn btn-ghost"><i class="fas fa-arrow-left"></i> Back to discussions</a></p>';
    require 'footer.php';
    exit;
}

$kind = (string)$d['client_kind'];
$clientId = (int)$d['client_id'];
$loanId = (int)($d['loan_id'] ?? 0);
$clientName = discussion_client_name($conn, $kind, $clientId);
$profileUrl = discussion_client_url($kind, $clientId);
$loan = $loanId > 0 ? discussion_loan($conn, $loanId) : null;
$canSeeClient = officer_may_access_client($conn, $kind, $clientId);
$canSeeLoan = $loanId > 0 && discussion_loan_in_scope($conn, $loanId) && in_array(discussion_role(), [1, 2], true);
?>
<div class="page-header">
    <div>
        <div class="title"><?= discussion_e($d['subject']) ?></div>
        <div class="sub">
            Staff discussion about <strong><?= discussion_e($clientName) ?></strong>
            <?= $loan ? ' · ' . discussion_e(discussion_loan_label($loan)) : ' · General' ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="discussions.php" class="btn btn-ghost"><i class="fas fa-arrow-left"></i> All discussions</a>
        <?php if ($profileUrl !== '' && $canSeeClient): ?>
            <a href="<?= discussion_e($profileUrl . ($kind === 'customer' ? '&tab=discussion' : '')) ?>" class="btn btn-ghost"><i class="fas fa-user"></i> Borrower profile</a>
        <?php endif; ?>
        <?php if ($canSeeLoan): ?>
            <a href="view_loan.php?id=<?= $loanId ?>" class="btn btn-ghost"><i class="fas fa-file-invoice-dollar"></i> Open loan #<?= $loanId ?></a>
        <?php endif; ?>
    </div>
</div>

<?php
$dsc = [
    'kind'      => $kind,
    'client_id' => $clientId,
    'loan_id'   => $loanId,
    'only'      => $discussionId,
    'return'    => 'discussion.php?id=' . $discussionId,
];
require __DIR__ . '/partials/discussion-panel.php';

require 'footer.php';

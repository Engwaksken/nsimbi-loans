<?php
/**
 * Staff discussions (includes/staff_discussions.php), two views:
 *   ?id=N                    one discussion, with links to the borrower and
 *                            loan (notifications and the inbox open this)
 *   ?kind=K&client=C         every discussion about one borrower, with the
 *                            form to start one (used for organisations,
 *                            which have no profile page)
 */
require 'nav-head.php';
require_once dirname(__DIR__) . '/includes/staff_discussions.php';

/** Stop with a message and a way back. */
function discussion_page_error(string $message): never
{
    echo '<div class="alert alert-danger">' . discussion_e($message) . '</div>';
    echo '<p><a href="discussions.php" class="btn btn-ghost"><i class="fas fa-arrow-left"></i> Back to discussions</a></p>';
    require 'footer.php';
    exit;
}

$discussionId = (int)($_GET['id'] ?? 0);
$d = null;
try {
    discussions_ensure_schema($conn);
    $d = $discussionId > 0 ? discussion_load($conn, $discussionId) : null;
} catch (Throwable $e) {
    error_log('discussion.php: ' . $e->getMessage());
}

if ($discussionId > 0) {
    if (!$d) {
        discussion_page_error('Discussion not found.');
    }
    if (!discussion_can_access($conn, $d)) {
        discussion_page_error('You do not have access to this discussion.');
    }
    $kind = (string)$d['client_kind'];
    $clientId = (int)$d['client_id'];
    $loanId = (int)($d['loan_id'] ?? 0);
} else {
    // Borrower view.
    $kind = (string)($_GET['kind'] ?? '');
    $clientId = (int)($_GET['client'] ?? 0);
    $loanId = 0;
    if (!discussion_client_exists($conn, $kind, $clientId)) {
        discussion_page_error('Borrower not found.');
    }
    if (!officer_may_access_client($conn, $kind, $clientId)) {
        discussion_page_error('This borrower is assigned to another loan officer.');
    }
}

$clientName = discussion_client_name($conn, $kind, $clientId);
$profileUrl = discussion_client_url($kind, $clientId);
$loan = $loanId > 0 ? discussion_loan($conn, $loanId) : null;
$canSeeClient = officer_may_access_client($conn, $kind, $clientId);
$canSeeLoan = $loanId > 0 && discussion_loan_in_scope($conn, $loanId) && in_array(discussion_role(), [1, 2], true);
$kindLabel = ['customer' => 'Client', 'member' => 'Staff borrower', 'startup' => 'Startup', 'organisation' => 'Organisation'][$kind] ?? 'Borrower';
?>
<div class="page-header">
    <div>
        <div class="title"><?= discussion_e($d ? $d['subject'] : 'Discussions: ' . $clientName) ?></div>
        <div class="sub">
            <?php if ($d): ?>
                Staff discussion about <strong><?= discussion_e($clientName) ?></strong>
                <?= $loan ? ' · ' . discussion_e(discussion_loan_label($loan)) : ' · General' ?>
            <?php else: ?>
                <?= discussion_e($kindLabel) ?> · staff-only conversations about this borrower and their loans
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="discussions.php" class="btn btn-ghost"><i class="fas fa-arrow-left"></i> All discussions</a>
        <?php if ($d && $profileUrl !== '' && $canSeeClient): ?>
            <a href="<?= discussion_e($profileUrl) ?>" class="btn btn-ghost"><i class="fas fa-user"></i> <?= $kind === 'organisation' ? 'All about this borrower' : 'Borrower profile' ?></a>
        <?php endif; ?>
        <?php if (!$d && $kind === 'organisation'): ?>
            <a href="organisations.php" class="btn btn-ghost"><i class="fas fa-city"></i> Organisations</a>
        <?php endif; ?>
        <?php if ($canSeeLoan): ?>
            <a href="view_loan.php?id=<?= $loanId ?>" class="btn btn-ghost"><i class="fas fa-file-invoice-dollar"></i> Open loan #<?= $loanId ?></a>
        <?php endif; ?>
    </div>
</div>

<?php
$dsc = $d
    ? [
        'kind'      => $kind,
        'client_id' => $clientId,
        'loan_id'   => $loanId,
        'only'      => $discussionId,
        'return'    => 'discussion.php?id=' . $discussionId,
    ]
    : [
        'kind'      => $kind,
        'client_id' => $clientId,
        'loan_id'   => 0,
        'loans'     => discussion_client_loans($conn, $kind, $clientId),
        'return'    => 'discussion.php?kind=' . rawurlencode($kind) . '&client=' . $clientId,
    ];
require __DIR__ . '/partials/discussion-panel.php';

require 'footer.php';

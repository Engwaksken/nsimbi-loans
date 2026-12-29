<?php
declare(strict_types=1);

$phead = 'Pending Loan Top-Ups';
require "nav-head.php";
require "services_check.php";
require_once __DIR__ . "/loan_audit.php";
require_once __DIR__ . "/../includes/loan_assessment.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !$conn instanceof mysqli) {
    page_error(500, '', 'Database connection not established.');
}

$currentRole   = isset($_SESSION['role']) ? (int)$_SESSION['role'] : 0;
$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$isReviewer    = ($currentRole === 1);
$isOfficer     = ($currentRole === 2);

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'UGX ' . number_format((float)($value ?? 0));
}

function topupStatusBadge(string $status): string
{
    return match ($status) {
        'PENDING'        => 'badge-warning',
        'INFO_REQUESTED' => 'badge-info',
        'INFO_PROVIDED'  => 'badge-purple',
        default          => 'badge-secondary',
    };
}

function topupStatusLabel(string $status): string
{
    return match ($status) {
        'PENDING'        => 'Pending',
        'INFO_REQUESTED' => 'Awaiting Officer',
        'INFO_PROVIDED'  => 'Ready for Review',
        default          => ucfirst(strtolower($status)),
    };
}

$sql = "
    SELECT
        t.*,
        l.amount AS current_amount,
        l.loan_balance AS current_balance,
        l.due_date AS current_due_date,
        u.fname, u.lname, u.email AS client_email,
        c.phone AS client_phone,
        c.business_type AS assess_business_type,
        c.amount_last AS assess_amount_last,
        c.amount_this AS assess_amount_this,
        officer.fname AS officer_fname, officer.lname AS officer_lname
    FROM loan_topup_requests t
    INNER JOIN loan l ON l.id = t.loan_id
    LEFT JOIN user u ON u.id = t.client_id
    LEFT JOIN customers c ON c.user_id = t.client_id
    LEFT JOIN user officer ON officer.id = t.assigned_officer_id
    WHERE t.status IN ('PENDING', 'INFO_PROVIDED')" . (officer_loan_sql('l') !== ''
        // Officers see loans in their scope plus requests sent to them (e.g. staff top-ups).
        ? ' AND (t.assigned_officer_id = ' . officer_scope_id() . ' OR (1 = 1' . officer_loan_sql('l') . '))'
        : '') . "
    ORDER BY t.id DESC
";

// The database throws on errors (mysqli strict mode), so a schema difference
// must not take the whole page down: show the problem instead of a blank page.
$topups = [];
$loadError = '';
try {
    $result = $conn->query($sql);
    while ($result && ($row = $result->fetch_assoc())) {
        if (strtolower(trim((string)($row['client_type'] ?? ''))) === 'startup' && empty($row['organisation_id'])) {
            // A startup's client_id is not a user id.
            $borrower = loan_borrower($conn, $row);
            $row['fname'] = $borrower['name'];
            $row['lname'] = '';
            $row['client_email'] = $borrower['email'];
            $row['client_phone'] = (string)(loan_startup($conn, (int)$row['client_id'])['phone'] ?? '');
            $row['assess_business_type'] = null; // no automated assessment for startups
        }
        $topups[] = $row;
    }
} catch (Throwable $e) {
    error_log('pending_topups: ' . $e->getMessage());
    $loadError = $e->getMessage();
}

$auditTrailByTopup = getTopupAuditTrailBulk($conn, array_column($topups, 'id'));
$loanOfficers = getLoanOfficers($conn);

$stats = ['count' => 0, 'amount' => 0];
foreach ($topups as $t) {
    $stats['count']++;
    $stats['amount'] += (float)($t['amount'] ?? 0);
}
?>


<div class="pg-pending-topups">
<div class="page-header mb-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
        <div class="title">Pending Loan Top-Ups</div>
        <div class="sub"><?= number_format($stats['count']) ?> top-up request<?= $stats['count'] === 1 ? '' : 's' ?> awaiting review</div>
    </div>
    <span class="role-badge"><i class="fas fa-user-shield"></i> Viewing as: <?= h($isReviewer ? 'Reviewer' : ($isOfficer ? 'Loan Officer' : 'Viewer (read-only)')) ?></span>
</div>

<div class="stats-grid g2">
    <div class="stat-card border-warning-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Top-Ups Awaiting Review</div>
                <div class="stat-value"><?= number_format($stats['count']) ?></div>
            </div>
            <div class="stat-icon bg-warning"><i class="fas fa-layer-group"></i></div>
        </div>
    </div>
    <div class="stat-card border-primary-band">
        <div class="stat-flex">
            <div>
                <div class="stat-label">Total Requested</div>
                <div class="stat-value"><?= money($stats['amount']) ?></div>
            </div>
            <div class="stat-icon bg-primary"><i class="fas fa-coins"></i></div>
        </div>
    </div>
</div>

<?php if ($loadError !== ''): ?>
    <div class="alert alert-danger">Could not load top-up requests: <?= h($loadError) ?></div>
<?php endif; ?>

<?php if (empty($topups)): ?>

    <div class="card">
        <div class="card-body">
            <div class="empty-state">
                <i class="fas fa-check-circle" style="color:var(--secondary);opacity:.5"></i>
                <h3>All Clear!</h3>
                <p>No top-up requests are waiting on review.</p>
            </div>
        </div>
    </div>

<?php else: ?>

    <?php if ($isReviewer): ?>
    <form method="POST" action="review_topup_action.php" id="bulkTopupForm">
        <input type="hidden" name="action" value="bulk_approve" id="bulkTopupAction">
        <div class="bulk-bar" aria-label="Bulk top-up review">
            <label class="d-flex align-items-center gap-2 mb-0">
                <input class="topup-pick" type="checkbox" id="selectAllTopups" aria-label="Select all top-up requests">
                <strong>Select all</strong>
            </label>
            <span class="selection-count" id="topupSelectionCount" aria-live="polite">0 selected</span>
            <button class="btn btn-sm btn-outline-secondary" id="clearTopupSelection" type="button">Clear</button>
            <input type="text" name="comments" class="form-control form-control-sm bulk-comment"
                   placeholder="Reviewer comment for all selected (optional)" aria-label="Reviewer comment">
            <div class="d-flex gap-2 ms-auto">
                <button class="btn btn-success btn-sm bulk-submit" type="submit" data-bulk-action="bulk_approve" disabled>
                    <i class="fas fa-check-double"></i> Approve selected
                </button>
                <button class="btn btn-danger btn-sm bulk-submit" type="submit" data-bulk-action="bulk_reject" disabled>
                    <i class="fas fa-times"></i> Reject selected
                </button>
            </div>
            <div class="w-100" id="bulkRejectRow" hidden>
                <label class="fs-sm mb-1" for="bulkRejectReason"><strong>Reason for rejection</strong> <span class="text-danger">*</span></label>
                <textarea class="form-control" id="bulkRejectReason" name="reason" rows="2"
                          placeholder="Sent to every selected applicant and their loan officer"></textarea>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <div class="card mb-3 pending-table-card">
        <div class="table-wrap">
            <table class="table pending-table">
                <thead>
                    <tr>
                        <?php if ($isReviewer): ?><th class="col-pick"></th><?php endif; ?>
                        <th>Applicant</th>
                        <th>Status</th>
                        <th>Top-up</th>
                        <th>Current loan</th>
                        <th>AI recommended</th>
                        <th>Requested</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
    <?php $reviewModals = []; ?>
    <?php foreach ($topups as $topup): ?>
        <?php
        $topupId = (int)$topup['id'];
        $loanId = (int)$topup['loan_id'];
        $status = strtoupper(trim((string)($topup['status'] ?? 'PENDING')));

        $clientName = trim((string)($topup['fname'] ?? '') . ' ' . (string)($topup['lname'] ?? ''));
        $clientName = $clientName !== '' ? $clientName : ('Client #' . (int)$topup['client_id']);
        $initials = strtoupper(substr($clientName, 0, 1));
        $phone = trim((string)($topup['client_phone'] ?? ''));
        $contact = $phone !== '' ? $phone : 'Client ID: ' . (int)$topup['client_id'];

        $requestedDate = !empty($topup['created_at']) ? date('M j, Y', strtotime((string)$topup['created_at'])) : 'N/A';
        $period = (int)($topup['loan_period'] ?? 0);
        $periodLabel = '+' . $period . ' month' . ($period === 1 ? '' : 's');

        $officerName = trim((string)($topup['officer_fname'] ?? '') . ' ' . (string)($topup['officer_lname'] ?? ''));
        $officerResponse = trim((string)($topup['officer_response'] ?? ''));
        $infoRequestDetails = trim((string)($topup['info_request_details'] ?? ''));

        $trail = $auditTrailByTopup[$topupId] ?? [];

        try {
            $aiAmount = ai_recommended_amount($topup);
        } catch (Throwable $e) {
            error_log('pending_topups AI amount: ' . $e->getMessage());
            $aiAmount = 0;
        }
        ?>
                    <tr class="topup-row status-<?= h(strtolower($status)) ?>">
                        <?php if ($isReviewer): ?>
                            <td class="col-pick">
                                <input type="checkbox" class="topup-pick topup-row-check" form="bulkTopupForm"
                                       name="ids[]" value="<?= $topupId ?>" aria-label="Select top-up for <?= h($clientName) ?>">
                            </td>
                        <?php endif; ?>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div class="cell-av"><?= h($initials ?: 'U') ?></div>
                                <div style="min-width:0">
                                    <div class="applicant-name"><?= h($clientName) ?></div>
                                    <div class="fs-xs text-muted"><?= h($contact) ?></div>
                                    <div class="fs-xs text-muted">Loan #<?= $loanId ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="badge <?= topupStatusBadge($status) ?>"><?= h(topupStatusLabel($status)) ?></span>
                            <?php if ($status === 'INFO_PROVIDED'): ?>
                                <div class="fs-xs text-muted mt-1"><i class="fas fa-reply"></i> <?= $officerName !== '' ? h($officerName) : 'Officer replied' ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <div class="amount-main"><?= money($topup['amount'] ?? 0) ?></div>
                            <div class="fs-xs text-muted"><?= h($periodLabel) ?></div>
                        </td>
                        <td class="text-nowrap">
                            <div><?= money($topup['current_amount'] ?? 0) ?></div>
                            <div class="fs-xs text-muted">Balance <?= money($topup['current_balance'] ?? 0) ?></div>
                        </td>
                        <td class="text-nowrap">
                            <?php if ($aiAmount > 0): ?>
                                <span class="ai-amount"><?= money($aiAmount) ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?= h($requestedDate) ?></td>
                        <td class="text-end">
                            <div class="row-actions">
                                <a href="view_loan.php?id=<?= urlencode((string)$loanId) ?>" class="btn btn-ghost btn-sm" title="View loan">
                                    <i class="fas fa-eye"></i> View
                                </a>
                                <button type="button" class="btn <?= $isReviewer ? 'btn-outline-primary' : 'btn-ghost' ?> btn-sm"
                                        data-review-open="topupModal-<?= $topupId ?>" aria-haspopup="dialog">
                                    <i class="fas fa-<?= $isReviewer ? 'clipboard-check' : 'circle-info' ?>"></i> <?= $isReviewer ? 'Review' : 'Details' ?>
                                </button>
                            </div>
                            <?php if (!$isReviewer): ?>
                                <div class="fs-xs text-muted mt-1">Read-only for your role</div>
                            <?php endif; ?>
                        </td>
                    </tr>
        <?php ob_start(); ?>
<div class="modal-overlay review-modal" id="topupModal-<?= $topupId ?>" aria-hidden="true">
    <div class="modal-box md" role="dialog" aria-modal="true" aria-labelledby="topupModalTitle-<?= $topupId ?>">
        <div class="modal-header">
            <div class="modal-title">
                <div class="modal-ico"><i class="fas fa-<?= $isReviewer ? 'clipboard-check' : 'circle-info' ?>"></i></div>
                <span class="modal-title-text" id="topupModalTitle-<?= $topupId ?>"><?= $isReviewer ? 'Review top-up' : 'Top-up details' ?>: <?= h($clientName) ?></span>
            </div>
            <button type="button" class="modal-close" data-review-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="review-summary">
                <div>
                    <div class="rs-label">Applicant</div>
                    <div class="rs-value"><?= h($clientName) ?></div>
                    <div class="fs-xs text-muted"><?= h($contact) ?></div>
                </div>
                <div>
                    <div class="rs-label">Top-up</div>
                    <div class="rs-value amount-main"><?= money($topup['amount'] ?? 0) ?></div>
                    <div class="fs-xs text-muted"><?= h($periodLabel) ?></div>
                </div>
                <div>
                    <div class="rs-label">Current loan #<?= $loanId ?></div>
                    <div class="rs-value"><?= money($topup['current_amount'] ?? 0) ?></div>
                    <div class="fs-xs text-muted">Balance <?= money($topup['current_balance'] ?? 0) ?></div>
                </div>
                <div>
                    <div class="rs-label">AI recommended</div>
                    <div class="rs-value"><?= $aiAmount > 0 ? money($aiAmount) : '-' ?></div>
                </div>
                <div>
                    <div class="rs-label">Requested</div>
                    <div class="rs-value"><?= h($requestedDate) ?></div>
                    <div class="mt-1"><span class="badge <?= topupStatusBadge($status) ?>"><?= h(topupStatusLabel($status)) ?></span></div>
                </div>
            </div>

            <?php if (!empty($topup['request_notes'])): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-note-sticky"></i> Requester notes:</strong>
                    <div class="mt-1"><?= nl2br(h($topup['request_notes'])) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($status === 'INFO_PROVIDED'): ?>
                <div class="workflow-note">
                    <strong><i class="fas fa-reply"></i> Loan officer response<?= $officerName !== '' ? ' from ' . h($officerName) : '' ?>:</strong>
                    <div class="mt-1"><?= nl2br(h($officerResponse !== '' ? $officerResponse : 'No response text was recorded.')) ?></div>
                    <?php if ($infoRequestDetails !== ''): ?>
                        <div class="mt-2 text-muted"><strong>Original request:</strong> <?= nl2br(h($infoRequestDetails)) ?></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($trail)): ?>
                <div class="mt-2">
                    <a class="fs-xs text-muted" href="#" onclick="document.getElementById('taudit-<?= $topupId ?>').classList.toggle('d-none'); return false;">
                        <i class="fas fa-clock-rotate-left"></i> View history (<?= count($trail) ?>)
                    </a>
                    <div class="d-none mt-2" id="taudit-<?= $topupId ?>">
                        <div class="p-2" style="background:#fafbfc;border-radius:10px;border:1px solid #eef0f3;">
                            <?php foreach ($trail as $entry): ?>
                                <?php
                                $entryActor = trim((string)($entry['fname'] ?? '') . ' ' . (string)($entry['lname'] ?? ''));
                                $entryActor = $entryActor !== '' ? $entryActor : 'User #' . (int)$entry['actor_id'];
                                $entryWhen = !empty($entry['created_at']) ? date('M j, Y g:i A', strtotime((string)$entry['created_at'])) : '';
                                ?>
                                <div class="audit-entry fs-sm">
                                    <span class="audit-action <?= h($entry['action']) ?>"><?= h(str_replace('_', ' ', $entry['action'])) ?></span>
                                    <span class="text-muted"> | <?= h($entryActor) ?> | <?= h($entryWhen) ?></span>
                                    <?php if (!empty($entry['reason'])): ?>
                                        <div><strong>Reason:</strong> <?= nl2br(h($entry['reason'])) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($entry['comments'])): ?>
                                        <div><strong>Comment:</strong> <?= nl2br(h($entry['comments'])) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($isReviewer): ?>
                <div class="review-panel">
                    <div class="review-tabs" role="tablist">
                        <button type="button" class="review-tab-btn tab-approve active" data-tab="tapprove-<?= $topupId ?>">
                            <i class="fas fa-check"></i> Approve
                        </button>
                        <button type="button" class="review-tab-btn tab-reject" data-tab="treject-<?= $topupId ?>">
                            <i class="fas fa-times"></i> Reject
                        </button>
                        <button type="button" class="review-tab-btn tab-info" data-tab="tinfo-<?= $topupId ?>">
                            <i class="fas fa-circle-question"></i> Request More Info
                        </button>
                    </div>

                    <div class="review-tab-content" data-tab-content="tapprove-<?= $topupId ?>">
                        <form method="POST" action="review_topup_action.php">
                            <input type="hidden" name="topup_id" value="<?= $topupId ?>">
                            <input type="hidden" name="action" value="approve">
                            <label class="form-label fs-sm">Reviewer comments (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="3" placeholder="Any notes for the audit trail..."></textarea>
                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-success btn-sm"
                                        onclick="return confirm('Approve this top-up request?')">
                                    Confirm Approval
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="review-tab-content d-none" data-tab-content="treject-<?= $topupId ?>">
                        <form method="POST" action="review_topup_action.php">
                            <input type="hidden" name="topup_id" value="<?= $topupId ?>">
                            <input type="hidden" name="action" value="reject">
                            <label class="form-label fs-sm">Reason for rejection <span class="text-danger">*</span></label>
                            <textarea name="reason" class="form-control mb-3" rows="2" required
                                      placeholder="Visible to the applicant and the assigned loan officer"></textarea>
                            <label class="form-label fs-sm">Additional comments (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="2" placeholder="Internal note for the audit trail"></textarea>
                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-danger btn-sm">Confirm Rejection</button>
                            </div>
                        </form>
                    </div>

                    <div class="review-tab-content d-none" data-tab-content="tinfo-<?= $topupId ?>">
                        <form method="POST" action="review_topup_action.php">
                            <input type="hidden" name="topup_id" value="<?= $topupId ?>">
                            <input type="hidden" name="action" value="request_info">
                            <label class="form-label fs-sm">What's needed from the applicant? <span class="text-danger">*</span></label>
                            <textarea name="info_details" class="form-control mb-3" rows="3" required
                                      placeholder="e.g. proof of continued income, updated collateral..."></textarea>
                            <label class="form-label fs-sm">Assign to loan officer <span class="text-danger">*</span></label>
                            <select name="officer_id" class="form-select mb-3" required>
                                <option value="">Select a loan officer...</option>
                                <?php foreach ($loanOfficers as $officer): ?>
                                    <option value="<?= (int)$officer['id'] ?>">
                                        <?= h(trim($officer['fname'] . ' ' . $officer['lname'])) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (empty($loanOfficers)): ?>
                                <div class="text-danger fs-xs mb-3">No loan officers found. Add a user with role = 2 first.</div>
                            <?php endif; ?>
                            <label class="form-label fs-sm">Notes for the officer (optional)</label>
                            <textarea name="comments" class="form-control mb-3" rows="2" placeholder="Any extra context for the audit trail"></textarea>
                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-info btn-sm">Send Request</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <a href="view_loan.php?id=<?= urlencode((string)$loanId) ?>" class="btn btn-ghost"><i class="fas fa-eye"></i> Full loan details</a>
            <button type="button" class="btn btn-secondary" data-review-close>Close</button>
        </div>
    </div>
</div>
        <?php $reviewModals[] = ob_get_clean(); ?>
    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?= implode('', $reviewModals) ?>

<?php endif; ?>

</div>

<script>
function openReviewModal(id) {
    var modal = document.getElementById(id);
    if (!modal) return;
    if (window.Modal) { Modal.open(id); } else { modal.classList.add('open'); }
    modal.setAttribute('aria-hidden', 'false');
}
function closeReviewModal(id) {
    var modal = document.getElementById(id);
    if (!modal) return;
    if (window.Modal) { Modal.close(id); } else { modal.classList.remove('open'); }
    modal.setAttribute('aria-hidden', 'true');
}
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelectorAll('.review-modal.open');
    if (open.length) closeReviewModal(open[open.length - 1].id);
});
document.addEventListener('click', function (e) {
    var openBtn = e.target.closest('[data-review-open]');
    if (openBtn) {
        openReviewModal(openBtn.getAttribute('data-review-open'));
        return;
    }
    var openModal = e.target.closest('.review-modal');
    if (openModal && (e.target === openModal || e.target.closest('[data-review-close]'))) {
        closeReviewModal(openModal.id);
        return;
    }

    var tabBtn = e.target.closest('.review-tab-btn');
    if (tabBtn) {
        var panelRoot = tabBtn.closest('.review-panel');
        if (!panelRoot) return;

        panelRoot.querySelectorAll('.review-tab-btn').forEach(function (btn) { btn.classList.remove('active'); });
        tabBtn.classList.add('active');

        panelRoot.querySelectorAll('.review-tab-content').forEach(function (content) { content.classList.add('d-none'); });

        var target = tabBtn.getAttribute('data-tab');
        var activeContent = panelRoot.querySelector('[data-tab-content="' + target + '"]');
        if (activeContent) activeContent.classList.remove('d-none');
    }
});

// Multi-select: tick top-ups and approve or reject them together.
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('bulkTopupForm');
    if (!form) return;
    var checks = Array.prototype.slice.call(document.querySelectorAll('.topup-row-check'));
    var selectAll = document.getElementById('selectAllTopups');
    var counter = document.getElementById('topupSelectionCount');
    var buttons = Array.prototype.slice.call(form.querySelectorAll('.bulk-submit'));
    var actionInput = document.getElementById('bulkTopupAction');
    var rejectRow = document.getElementById('bulkRejectRow');
    var rejectReason = document.getElementById('bulkRejectReason');
    var pressed = 'bulk_approve';
    buttons.forEach(function (b) {
        b.addEventListener('click', function () { pressed = b.getAttribute('data-bulk-action'); });
    });

    function selectedCount() {
        return checks.filter(function (x) { return x.checked; }).length;
    }
    function update() {
        var count = selectedCount();
        counter.textContent = count + ' selected';
        selectAll.checked = checks.length > 0 && count === checks.length;
        selectAll.indeterminate = count > 0 && count < checks.length;
        checks.forEach(function (x) { x.closest('tr').classList.toggle('selected-topup', x.checked); });
        buttons.forEach(function (b) { b.disabled = count === 0; });
    }

    checks.forEach(function (x) { x.addEventListener('change', update); });
    selectAll.addEventListener('change', function () {
        checks.forEach(function (x) { x.checked = selectAll.checked; });
        update();
    });
    document.getElementById('clearTopupSelection').addEventListener('click', function () {
        checks.forEach(function (x) { x.checked = false; });
        update();
    });

    form.addEventListener('submit', function (e) {
        if (form.dataset.bulkOk === '1') { delete form.dataset.bulkOk; return; }
        e.preventDefault();
        var count = selectedCount();
        if (!count) return;
        var rejecting = pressed === 'bulk_reject';
        actionInput.value = pressed;
        if (rejecting && rejectReason.value.trim() === '') {
            // First press shows the reason box; the next press sends.
            rejectRow.hidden = false;
            rejectReason.focus();
            return;
        }
        var question = (rejecting ? 'Reject ' : 'Approve ') + count + ' selected top-up request' + (count === 1 ? '' : 's') + '?';
        var ask = window.Popup ? Popup.confirm(question) : Promise.resolve(window.confirm(question));
        ask.then(function (ok) {
            if (!ok) return;
            form.dataset.bulkOk = '1';
            form.requestSubmit ? form.requestSubmit() : form.submit();
        });
    });

    update();
});
</script>

<?php require "footer.php"; ?>

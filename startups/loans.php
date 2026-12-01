<?php
declare(strict_types=1);

require_once __DIR__ . '/portal.php';
require_once dirname(__DIR__) . '/includes/loan_info_requests.php';

loan_info_ensure_schema($conn);
$loans = stp_loans($conn, (int)$stpStartup['id']);

if (empty($_SESSION['stp_csrf'])) {
    $_SESSION['stp_csrf'] = bin2hex(random_bytes(32));
}

/*
 * Attach files to a pending application, e.g. the information the loan team
 * asked for (includes/loan_info_requests.php). The loan stays pending.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loanId = (int)($_POST['loan_id'] ?? 0);
    try {
        if (!hash_equals($_SESSION['stp_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new DomainException('Your session expired. Please try again.');
        }
        $loan = null;
        foreach ($loans as $row) {
            if ((int)$row['id'] === $loanId
                && in_array(strtoupper((string)$row['status']), ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED'], true)) {
                $loan = $row;
            }
        }
        if (!$loan) {
            throw new DomainException('Files can only be added to an application that is still under review.');
        }
        $files = loan_info_files_from_request('info_files');
        $note = (string)($_POST['info_note'] ?? '');
        if (!$files && trim($note) === '') {
            throw new DomainException('Attach at least one file or write a message.');
        }
        $saved = loan_info_submit($conn, $loan, $stpUserId, $note, $files);
        $_SESSION['success'] = loan_info_is_open($loan)
            ? 'Thank you. Your information was sent' . ($saved ? ' with ' . $saved . ' file' . ($saved === 1 ? '' : 's') : '') . '. The review will continue.'
            : ($saved ? $saved . ' file' . ($saved === 1 ? '' : 's') . ' added to application #' . $loanId . '.' : 'Your message was sent.');
    } catch (DomainException $e) {
        $_SESSION['error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Startup loan files for #' . $loanId . ' failed: ' . $e->getMessage());
        $_SESSION['error'] = 'The files could not be saved. Please try again.';
    }
    header('Location: loans.php', true, 303);
    exit;
}

$underReview = array_values(array_filter($loans, static fn(array $l): bool =>
    in_array(strtoupper((string)$l['status']), ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED'], true)));

stp_page_start('My Loans');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
        <h3 class="stp-page-title">My loans</h3>
        <p class="stp-sub">Every application you have made and where it stands.</p>
    </div>
    <?php if (stp_can_apply($stpStartup)): ?>
        <a class="btn btn-primary" href="new-application"><i class="fas fa-plus-circle me-1"></i> Apply for financing</a>
    <?php endif; ?>
</div>
<?= stp_flash_html() ?>

<?php foreach ($underReview as $loan): $open = loan_info_is_open($loan); ?>
    <div class="stp-card" style="<?= $open ? 'border-left:5px solid #f59e0b' : '' ?>">
        <h5 class="mb-2">
            <i class="fas fa-paperclip me-2 text-<?= $open ? 'warning' : 'primary' ?>"></i>
            Application #<?= (int)$loan['id'] ?> - <?= $open ? 'more information needed' : 'add documents' ?>
        </h5>
        <?php if ($open): ?>
            <div class="alert alert-warning mb-3" style="white-space:pre-line"><?= stp_e($loan['info_request_details'] ?? '') ?></div>
        <?php else: ?>
            <p class="text-muted small">Your application is under review. You can add supporting documents here.</p>
        <?php endif; ?>
        <form method="post" enctype="multipart/form-data" class="row g-2">
            <input type="hidden" name="csrf" value="<?= stp_e($_SESSION['stp_csrf']) ?>">
            <input type="hidden" name="loan_id" value="<?= (int)$loan['id'] ?>">
            <div class="col-md-6">
                <label class="form-label small">Files (PDF or photos, up to <?= (int)LOAN_ATTACHMENT_MAX_FILES ?>, 8 MB each)</label>
                <input type="file" class="form-control" name="info_files[]" multiple accept="application/pdf,image/jpeg,image/png,image/webp">
            </div>
            <div class="col-md-6">
                <label class="form-label small">Message (optional)</label>
                <textarea class="form-control" name="info_note" rows="2" maxlength="2000"></textarea>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-<?= $open ? 'warning' : 'outline-primary' ?> btn-sm">
                    <i class="fas fa-upload me-1"></i> <?= $open ? 'Send the information' : 'Add files' ?>
                </button>
            </div>
        </form>
    </div>
<?php endforeach; ?>

<div class="stp-card">
    <?php if (!$loans): ?>
        <p class="text-muted mb-0">You have not applied for financing yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle stp-table mb-0">
                <thead><tr><th>#</th><th>Type</th><th>Applied</th><th class="text-end">Amount</th><th>Period</th><th class="text-end">Total to repay</th><th class="text-end">Paid</th><th class="text-end">Balance</th><th>Due</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($loans as $loan): ?>
                    <?php $total = (float)$loan['amount'] + (float)$loan['interest']; ?>
                    <tr>
                        <td><?= (int)$loan['id'] ?></td>
                        <td><?= stp_e(loan_financing_type_label($loan['loan_type'] ?? null)) ?><?php if (!empty($loan['financing_party'])): ?><div class="stp-type"><?= stp_e($loan['financing_party']) ?></div><?php endif; ?></td>
                        <td><?= stp_e(stp_date($loan['datetime'] ?? null)) ?></td>
                        <td class="text-end"><?= stp_money($loan['amount']) ?></td>
                        <td><?= (int)$loan['loan_period'] ?> mo @ <?= stp_e(rtrim(rtrim(number_format((float)$loan['interest_rate'], 2), '0'), '.')) ?>%</td>
                        <td class="text-end"><?= stp_money($total) ?></td>
                        <td class="text-end"><?= stp_money($loan['paid']) ?></td>
                        <td class="text-end"><?= stp_money($loan['loan_balance']) ?></td>
                        <td><?= stp_e(stp_date($loan['due_date'] ?? null)) ?></td>
                        <td>
                            <span class="badge text-bg-<?= stp_status_class((string)$loan['status']) ?>"><?= stp_e(stp_status_label((string)$loan['status'])) ?></span>
                            <?php if (loan_info_is_open($loan)): ?>
                                <div class="stp-type text-warning fw-semibold">More information needed</div>
                            <?php endif; ?>
                            <?php if (strtoupper((string)$loan['status']) === 'REJECTED' && !empty($loan['rejection_reason'])): ?>
                                <div class="stp-type"><?= stp_e($loan['rejection_reason']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php stp_page_end(); ?>

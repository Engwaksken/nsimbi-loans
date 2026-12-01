<?php
declare(strict_types=1);

/*
 * Startup repayments: the list of payments, and a form to send a repayment
 * with its payment slip / receipt. The payment is saved as PENDING
 * (includes/payment_slips.php); staff check the slip on admin Payment Slips
 * and the balance goes down when they approve it.
 */

require_once __DIR__ . '/portal.php';
require_once dirname(__DIR__) . '/includes/payment_slips.php';

$startupId = (int)$stpStartup['id'];
payment_slips_ensure_schema($conn);

if (empty($_SESSION['stp_csrf'])) {
    $_SESSION['stp_csrf'] = bin2hex(random_bytes(32));
}

/** This startup's loans that can be repaid now. */
$stmt = $conn->prepare("
    SELECT id, loan_balance, loan_type, status
    FROM loan
    WHERE client_id = ? AND client_type = 'startup' AND organisation_id IS NULL
      AND COALESCE(loan_balance, 0) > 0
      AND UPPER(COALESCE(status, '')) IN ('OUTSTANDING', 'OVERDUE', 'ACTIVE')
    ORDER BY id DESC
");
$stmt->bind_param('i', $startupId);
$stmt->execute();
$openLoans = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$openLoanIds = array_map(static fn(array $l): int => (int)$l['id'], $openLoans);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loanId = (int)($_POST['loan_id'] ?? 0);
    $amount = (float)str_replace([',', ' '], '', (string)($_POST['amount'] ?? '0'));
    $slip = $_FILES['slip'] ?? null;
    try {
        if (!hash_equals($_SESSION['stp_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new DomainException('Your session expired. Please try again.');
        }
        if (!in_array($loanId, $openLoanIds, true)) {
            throw new DomainException('Please choose one of your active loans.');
        }
        if (!is_array($slip) || (int)($slip['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Please attach your payment slip or receipt.');
        }
        if ((int)$slip['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$slip['tmp_name'])) {
            throw new DomainException('The payment slip did not upload. Please try again (max 5 MB).');
        }
        $result = payment_slip_submit(
            $conn,
            $stpUserId,            // the startup's account: notifications and slip folder
            $loanId,
            $amount,
            (string)($_POST['payment_method'] ?? 'mobile_money'),
            (string)($_POST['reference'] ?? ''),
            (string)file_get_contents((string)$slip['tmp_name']),
            (string)($slip['name'] ?? ''),
            'startup',
            $startupId             // loan.client_id of startup loans
        );
        $_SESSION['success'] = 'Payment of ' . loan_money($result['amount'])
            . ' sent with your slip. Your balance will be updated once our team confirms it.';
    } catch (DomainException $e) {
        $_SESSION['error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Startup repayment on loan #' . $loanId . ' failed: ' . $e->getMessage());
        $_SESSION['error'] = 'Your payment could not be saved. Please try again.';
    }
    header('Location: repayments.php', true, 303);
    exit;
}

$stmt = $conn->prepare("
    SELECT p.id, p.loan_id, p.amount, p.datetime, p.status, p.review_note, l.loan_type
    FROM payments p
    INNER JOIN loan l ON l.id = p.loan_id
    WHERE l.client_id = ? AND l.client_type = 'startup' AND l.organisation_id IS NULL
    ORDER BY p.datetime DESC, p.id DESC
");
$stmt->bind_param('i', $startupId);
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

stp_page_start('Repayments');
?>
<h3 class="stp-page-title">Repayments</h3>
<p class="stp-sub">Send a repayment with its slip, and see the payments on your loans.</p>

<?= stp_flash_html() ?>

<div class="stp-card">
    <h5 class="mb-3"><i class="fas fa-receipt me-2 text-primary"></i>Make a repayment</h5>
    <?php if (!$openLoans): ?>
        <p class="text-muted mb-0">You have no active loan to repay right now.</p>
    <?php else: ?>
        <form method="post" enctype="multipart/form-data" class="row g-3">
            <input type="hidden" name="csrf" value="<?= stp_e($_SESSION['stp_csrf']) ?>">
            <div class="col-md-6">
                <label class="form-label" for="loan_id">Loan</label>
                <select class="form-select" id="loan_id" name="loan_id" required>
                    <?php foreach ($openLoans as $loan): ?>
                        <option value="<?= (int)$loan['id'] ?>">
                            #<?= (int)$loan['id'] ?> <?= stp_e(loan_financing_type_label($loan['loan_type'] ?? null)) ?> - balance <?= stp_money($loan['loan_balance']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="amount">Amount paid (UGX)</label>
                <input type="text" class="form-control" id="amount" name="amount" inputmode="decimal" placeholder="e.g. 500,000" required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="payment_method">Paid by</label>
                <select class="form-select" id="payment_method" name="payment_method">
                    <?php foreach (PAYMENT_METHODS as $key => $label): ?>
                        <option value="<?= stp_e($key) ?>"><?= stp_e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="reference">Transaction number</label>
                <input type="text" class="form-control" id="reference" name="reference" maxlength="100" placeholder="e.g. bank or mobile money reference">
            </div>
            <div class="col-12">
                <label class="form-label" for="slip">Payment slip / receipt</label>
                <input type="file" class="form-control" id="slip" name="slip" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                <div class="form-text">Photo, screenshot or PDF of the slip or receipt, up to 5 MB. Our team checks it, then your balance is updated.</div>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i> Send payment</button>
            </div>
        </form>
    <?php endif; ?>
</div>

<div class="stp-card">
    <h5 class="mb-3">Payment history</h5>
    <?php if (!$payments): ?>
        <p class="text-muted mb-0">No repayments have been recorded yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle stp-table mb-0">
                <thead><tr><th>Date</th><th>Loan</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment):
                    $payStatus = strtoupper((string)($payment['status'] ?? ''));
                    $payLabel = match ($payStatus) {
                        'PENDING'  => 'Waiting for confirmation',
                        ''         => 'Recorded',
                        default    => ucfirst(strtolower($payStatus)),
                    }; ?>
                    <tr>
                        <td><?= stp_e(stp_date($payment['datetime'] ?? null)) ?></td>
                        <td>#<?= (int)$payment['loan_id'] ?> <span class="stp-type"><?= stp_e(loan_financing_type_label($payment['loan_type'] ?? null)) ?></span></td>
                        <td class="text-end"><?= stp_money($payment['amount']) ?></td>
                        <td>
                            <span class="badge text-bg-<?= stp_status_class($payStatus) ?>"><?= stp_e($payLabel) ?></span>
                            <?php if ($payStatus === 'REJECTED' && trim((string)($payment['review_note'] ?? '')) !== ''): ?>
                                <div class="small text-muted mt-1"><?= stp_e($payment['review_note']) ?></div>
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

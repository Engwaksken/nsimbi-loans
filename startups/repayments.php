<?php
declare(strict_types=1);

require_once __DIR__ . '/portal.php';

$startupId = (int)$stpStartup['id'];
$stmt = $conn->prepare("
    SELECT p.id, p.loan_id, p.amount, p.datetime, p.status, l.loan_type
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
<p class="stp-sub">Payments recorded against your loans.</p>

<div class="stp-card">
    <?php if (!$payments): ?>
        <p class="text-muted mb-0">No repayments have been recorded yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle stp-table mb-0">
                <thead><tr><th>Date</th><th>Loan</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td><?= stp_e(stp_date($payment['datetime'] ?? null)) ?></td>
                        <td>#<?= (int)$payment['loan_id'] ?> <span class="stp-type"><?= stp_e(loan_financing_type_label($payment['loan_type'] ?? null)) ?></span></td>
                        <td class="text-end"><?= stp_money($payment['amount']) ?></td>
                        <td><span class="badge text-bg-<?= stp_status_class((string)($payment['status'] ?? '')) ?>"><?= stp_e(ucfirst(strtolower((string)($payment['status'] ?: 'Recorded')))) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php stp_page_end(); ?>

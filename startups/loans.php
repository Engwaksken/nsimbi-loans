<?php
declare(strict_types=1);

require_once __DIR__ . '/portal.php';

$loans = stp_loans($conn, (int)$stpStartup['id']);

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

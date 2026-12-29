<?php
declare(strict_types=1);

/*
 * Finance > Payments Without Slips: payments to compare with mobile money
 * and bank records, each with a Reverse button. Admins and accountants. See includes/payments_no_slip.php.
 */

$phead = 'Payments Without Slips';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payments_no_slip.php';
require_once dirname(__DIR__) . '/includes/period_filter.php';
require_once __DIR__ . '/includes/payment_reverse_modal.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 6], true)) {
    header('Location: dashboard.php');
    exit;
}

const NO_SLIP_PER_PAGE = 50;
$group = is_string($_GET['group'] ?? null) && isset(NO_SLIP_GROUPS[$_GET['group']]) ? $_GET['group'] : 'client';
[$period, $from, $to] = period_from_request($_GET);
$url = static fn(string $group, array $more = []): string => 'payments_no_slip.php?' . http_build_query(array_filter([
    'group' => $group,
    'period' => $period !== 'all' ? $period : '',
    'from' => $period === 'custom' ? (string)$from : '',
    'to' => $period === 'custom' ? (string)$to : '',
] + $more, 'strlen'));
$when = static fn($value, string $format): string => !empty($value) && strtotime((string)$value) > 0 ? date($format, strtotime((string)$value)) : '';

if (isset($_GET['download'])) {
    $rows = no_slip_payments($conn, $group, $from, $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payments-without-slips-' . $group . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names correctly
    fputcsv($out, ['Payment', 'Date', 'Loan', 'Borrower', 'Amount (UGX)', 'Method', 'Reference', 'Staff member', 'Loan status', 'Balance now (UGX)'], ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($out, array_map('no_slip_csv_cell', [(string)$row['payment_id'], $when($row['paid_at'], 'Y-m-d H:i'), (string)$row['loan_id'], $row['borrower'],
            (string)(float)$row['paid'], $row['method'], (string)$row['payment_ref'], $row['staff_name'], (string)$row['status'], (string)(float)$row['loan_balance']]), ',', '"', '');
    }
    exit;
}

require 'nav-head.php';

$h = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$totals = no_slip_totals($conn, $from, $to);
$count = $totals[$group]['count'];
$pages = max(1, (int)ceil($count / NO_SLIP_PER_PAGE));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$rows = $count ? no_slip_payments($conn, $group, $from, $to, NO_SLIP_PER_PAGE, ($page - 1) * NO_SLIP_PER_PAGE) : [];
$showStaff = in_array($group, ['checked', 'staff'], true);
$help = [
    'client' => 'These were sent with the old Pay button and lowered the balance without anyone checking. Check each one against mobile money and bank records first.',
    'unclear' => 'Entered on the old staff Add Payment page or in the old mobile app, before December 2026. The system did not record which, so check these too.',
    'checked' => 'A staff member approved or recorded these under Payment Slips, but no slip was attached.',
    'staff' => 'Entered by staff on the Payments, Outstanding or Overdue page, which does not ask for a slip.',
][$group];
?>
<div class="page-header mb-4">
    <div>
        <div class="title">Payments Without Slips</div>
        <div class="sub">Payments counted as paid with no payment slip attached. A missing slip does not mean the money was not received.</div>
    </div>
    <?php if ($count): ?><a class="btn btn-primary btn-sm" href="<?= $h($url($group, ['download' => '1'])) ?>"><i class="fas fa-download"></i> Download list</a><?php endif; ?>
</div>

<div class="d-flex align-center justify-between flex-wrap gap-3 mb-3">
    <div class="pills">
        <?php foreach (NO_SLIP_GROUPS as $key => $label): ?>
            <a href="<?= $h($url($key)) ?>" class="pill <?= $group === $key ? 'active' : '' ?>"><?= $h($label) ?> (<?= number_format($totals[$key]['count']) ?>)</a>
        <?php endforeach; ?>
    </div>
    <form method="get" action="payments_no_slip.php" class="d-flex gap-2 align-center flex-wrap">
        <input type="hidden" name="group" value="<?= $h($group) ?>">
        <select name="period" class="form-select" style="width:auto" aria-label="Payment period" onchange="document.getElementById('nsDates').style.display = this.value === 'custom' ? 'flex' : 'none'">
            <?php foreach (PERIOD_OPTIONS as $key => $label): ?><option value="<?= $key ?>"<?= $period === $key ? ' selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
        </select>
        <span class="gap-2 align-center" id="nsDates" style="display:<?= $period === 'custom' ? 'flex' : 'none' ?>">
            <input type="date" name="from" class="form-control" style="width:auto" value="<?= $period === 'custom' ? $h($from) : '' ?>" aria-label="Paid from">
            <input type="date" name="to" class="form-control" style="width:auto" value="<?= $period === 'custom' ? $h($to) : '' ?>" aria-label="Paid to">
        </span>
        <button type="submit" class="btn btn-primary btn-sm">Show</button>
    </form>
</div>

<div class="alert alert-<?= $group === 'client' && $count ? 'warning' : 'info' ?>"><?= $h($help) ?></div>

<?php if (!$rows): ?>
    <div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3>No payments here</h3><p>No payment in this group is missing a slip<?= $period !== 'all' ? ' for the dates chosen' : '' ?>.</p></div></div></div>
<?php else: ?>
<p class="text-muted fs-sm mb-2"><strong><?= number_format($count) ?> <?= $count === 1 ? 'payment' : 'payments' ?></strong>, UGX <?= number_format($totals[$group]['amount']) ?> in total</p>
<div class="card mb-3"><div class="card-body no-pad"><div class="table-wide">
<table class="table table-nowrap">
    <thead><tr><th>Date</th><th>Loan</th><th>Borrower</th><th>Amount</th><th>Method</th><th>Reference</th><?php if ($showStaff): ?><th>Staff member</th><?php endif; ?><th>Balance now</th><th>Loan status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td><?= $h($when($row['paid_at'], 'M j, Y H:i') ?: 'N/A') ?></td>
            <td><?php if ($row['found'] && (int)$_SESSION['role'] === 1): ?><a href="view_loan.php?id=<?= (int)$row['loan_id'] ?>">#<?= (int)$row['loan_id'] ?></a><?php else: ?>#<?= (int)$row['loan_id'] ?><?php endif; ?></td>
            <td class="td-wrap td-dark"><?= $h($row['borrower']) ?></td>
            <td>UGX <?= number_format((float)$row['paid']) ?></td>
            <td><?= $h($row['method'] ?: '-') ?></td>
            <td class="td-wrap"><?= $h($row['payment_ref'] ?: '-') ?></td>
            <?php if ($showStaff): ?><td><?= $h($row['staff_name'] ?: 'Not recorded') ?></td><?php endif; ?>
            <td><?= $row['found'] ? 'UGX ' . number_format((float)$row['loan_balance']) : '-' ?></td>
            <td><?php if ($row['found']): ?><span class="badge badge-muted"><?= $h($row['status']) ?></span><?php endif; ?></td>
            <td><?= $row['found'] ? payment_reverse_button((int)$row['payment_id'], $row['payment_status'], (float)$row['paid'], (int)$row['loan_id'], $row['borrower']) : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div></div></div>
<?php endif; ?>
<?php if ($pages > 1): ?>
<div class="d-flex gap-2 align-center">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $h($url($group, ['page' => (string)($page - 1)])) ?>">Previous</a><?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $h($url($group, ['page' => (string)($page + 1)])) ?>">Next</a><?php endif; ?>
</div>
<?php endif; ?>
<?php payment_reverse_modal(); ?>
<?php require 'footer.php';

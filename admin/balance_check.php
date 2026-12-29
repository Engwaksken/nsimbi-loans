<?php
declare(strict_types=1);

/*
 * Loans > Balance Check: paid-out loans whose two stored balances differ, so
 * the borrower sees a different balance from the office. Admins only. Nothing
 * changes until an admin presses Correct. See includes/loan_balances.php.
 */

$phead = 'Balance Check';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/loan_balances.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (!isset($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1 || $actorId <= 0) {
    header('Location: dashboard.php');
    exit;
}
$csrf = $_SESSION['balance_csrf'] ??= bin2hex(random_bytes(32));
const BALANCE_CHECK_LIMIT = 200;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $saved = 0;
    $refused = [];
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $refused[] = 'Your session expired. Please try again.';
    } else {
        // Only the loans that were on the page the admin looked at.
        $ids = array_slice(array_unique(array_filter(array_map('intval', (array)($_POST['loan_ids'] ?? [])))), 0, BALANCE_CHECK_LIMIT);
        foreach ($ids as $id) {
            try {
                loan_balance_correct($conn, $id, $actorId, 1);
                $saved++;
            } catch (DomainException $e) {
                $refused[] = $e->getMessage();
            } catch (Throwable $e) {
                error_log('Balance correction on loan #' . $id . ' failed: ' . $e->getMessage());
                $refused[] = "Loan #{$id} could not be saved. Please try again.";
            }
        }
    }
    $_SESSION['balance_flash'] = [trim(($saved ? "{$saved} " . ($saved === 1 ? 'loan' : 'loans') . ' corrected. ' : '') . implode(' ', $refused)) ?: 'Nothing was selected.',
        $refused ? 'warning' : ($saved ? 'success' : 'info')];
    header('Location: balance_check.php', true, 303);
    exit;
}
[$flashMsg, $flashType] = $_SESSION['balance_flash'] ?? ['', ''];
unset($_SESSION['balance_flash']);

require 'nav-head.php';

$h = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$where = loan_balance_mismatch_sql('l');
$total = (int)$conn->query("SELECT COUNT(*) FROM loan l WHERE {$where}")->fetch_row()[0];
$loans = $conn->query("SELECT l.* FROM loan l WHERE {$where} ORDER BY l.id LIMIT " . BALANCE_CHECK_LIMIT)->fetch_all(MYSQLI_ASSOC);
$fix = $check = [];
foreach ($loans as $loan) {
    $loan['problem'] = loan_balance_check_problem($loan);
    if ($loan['problem'] === '') { $fix[] = $loan; } else { $check[] = $loan; }
}
$table = static function (array $rows, bool $reason) use ($conn, $h): void { ?>
<div class="table-wide"><table class="table table-nowrap">
    <thead><tr><th>Loan</th><th>Client</th><th>Office balance</th><th>Borrower sees</th><th>Difference</th><th>Status</th><?php if ($reason): ?><th>Why</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $loan): $real = (float)$loan['loan_balance']; $seen = (float)$loan['outstanding_balance']; ?>
        <tr>
            <td><a href="view_loan.php?id=<?= (int)$loan['id'] ?>">#<?= (int)$loan['id'] ?></a></td>
            <td class="td-wrap td-dark"><?= $h(loan_borrower($conn, $loan)['name']) ?></td>
            <td>UGX <?= number_format($real) ?></td>
            <td>UGX <?= number_format($seen) ?></td>
            <td>UGX <?= ($seen > $real ? '+' : '-') . number_format(abs($seen - $real)) ?></td>
            <td><span class="badge badge-muted"><?= $h($loan['status']) ?></span></td>
            <?php if ($reason): ?><td class="td-wrap"><?= $h($loan['problem']) ?></td><?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php };
?>
<div class="page-header mb-4">
    <div>
        <div class="title">Balance Check</div>
        <div class="sub">Loans where the borrower sees a different balance from the one payments are checked against.</div>
    </div>
</div>

<?php if ($flashMsg !== ''): ?><div class="alert alert-<?= $h($flashType) ?>" role="status"><?= $h($flashMsg) ?></div><?php endif; ?>

<?php if (!$loans): ?>
    <div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3>All balances agree</h3><p>Borrowers see the same balance as the office.</p></div></div></div>
<?php endif; ?>
<?php if ($total > count($loans)): ?><div class="alert alert-info">Showing the first <?= count($loans) ?> of <?= number_format($total) ?> loans. Correct these to see the rest.</div><?php endif; ?>

<?php if ($fix): ?>
<form method="post" data-ns-confirm="Correct the balance on <?= count($fix) ?> <?= count($fix) === 1 ? 'loan' : 'loans' ?>?">
    <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
    <?php foreach ($fix as $loan): ?><input type="hidden" name="loan_ids[]" value="<?= (int)$loan['id'] ?>"><?php endforeach; ?>
    <div class="d-flex align-center justify-between flex-wrap gap-3 mb-3">
        <p class="mb-0">Correcting changes only what the borrower sees. Payments, status and the office balance stay the same, and nobody is emailed.</p>
        <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Correct <?= count($fix) ?> <?= count($fix) === 1 ? 'loan' : 'loans' ?></button>
    </div>
</form>
<div class="card mb-4"><div class="card-body no-pad"><?php $table($fix, false); ?></div></div>
<?php endif; ?>

<?php if ($check): ?>
<h4 class="mb-2">Check these by hand</h4>
<p class="text-muted">The status and the balance disagree, so either could be wrong. Open the loan and compare its payments.</p>
<div class="card"><div class="card-body no-pad"><?php $table($check, true); ?></div></div>
<?php endif; ?>
<?php require 'footer.php';

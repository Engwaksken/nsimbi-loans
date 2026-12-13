<?php
declare(strict_types=1);

/*
 * Loans > Payouts to Check: loans being repaid with no payout recorded.
 * Accountants (role 6) answer for each one; admins (role 1) can look.
 * See includes/payout_check.php.
 */

$phead = 'Payouts to Check';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/payout_check.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (!isset($_SESSION['logged_in']) || !in_array($role, [1, 6], true)) {
    header('Location: dashboard.php');
    exit;
}
$canAnswer = $role === 6 && $actorId > 0;
$csrf = $_SESSION['payout_csrf'] ??= bin2hex(random_bytes(32));
$show = in_array($_GET['show'] ?? '', ['paid', 'unpaid'], true) ? $_GET['show'] : 'all';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = static fn(string $key, int $max): string => mb_substr(trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : ''), 0, $max);
    $loanId = (int)($_POST['loan_id'] ?? 0);
    try {
        if (!$canAnswer) {
            throw new DomainException('Only accountants can answer for a payout.');
        }
        if (!hash_equals($csrf, $text('csrf_token', 128))) {
            throw new DomainException('Your session expired. Please try again.');
        }
        if ($text('action', 20) === 'confirm') {
            payout_confirm($conn, $loanId, $actorId, $role, $text('date', 10), $text('method', 30), $text('reference', 60), $text('notes', 500));
            $flash = ["Payout recorded for loan #{$loanId}.", 'success'];
        } elseif ($text('action', 20) === 'move_back') {
            payout_move_back($conn, $loanId, $actorId, $role, $text('reason', 500));
            $flash = ["Loan #{$loanId} moved back to Approved - Pending Disbursement.", 'success'];
        } else {
            throw new DomainException('Unknown action.');
        }
    } catch (DomainException $e) {
        $flash = [$e->getMessage(), 'danger'];
    } catch (Throwable $e) {
        error_log('payout_check.php: ' . $e->getMessage());
        $flash = ['It could not be saved. Please try again.', 'danger'];
    }
    $_SESSION['payout_flash'] = $flash;
    header('Location: payout_check.php?' . http_build_query(['show' => $show, 'page' => max(1, (int)($_GET['page'] ?? 1))]), true, 303);
    exit;
}

[$flashMsg, $flashType] = $_SESSION['payout_flash'] ?? ['', ''];
unset($_SESSION['payout_flash']);

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

require 'nav-head.php';

$ready = loan_table_has_column($conn, 'loan', 'disbursed_at');
$loans = [];
$stats = ['count' => 0, 'balance' => 0, 'with_payments' => 0];
$perPage = 25;
$page = $pages = 1;
if ($ready) {
    $unrecorded = payout_unrecorded_sql();
    $hasPayment = payout_has_payment_sql();
    $stats = $conn->query("SELECT COUNT(*) AS count, COALESCE(SUM(l.loan_balance), 0) AS balance,
        COALESCE(SUM({$hasPayment}), 0) AS with_payments FROM loan l WHERE {$unrecorded}")->fetch_assoc();
    $filter = ['all' => '', 'paid' => " AND {$hasPayment}", 'unpaid' => " AND NOT {$hasPayment}"][$show];
    $rows = ['all' => (int)$stats['count'], 'paid' => (int)$stats['with_payments'], 'unpaid' => (int)$stats['count'] - (int)$stats['with_payments']][$show];
    $pages = max(1, (int)ceil($rows / $perPage));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $loans = $conn->query("SELECT l.*, {$hasPayment} AS has_payment,
        (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.loan_id = l.id AND UPPER(TRIM(COALESCE(p.status, ''))) = 'SUCCESSFUL') AS repaid
        FROM loan l WHERE {$unrecorded}{$filter} ORDER BY l.id LIMIT {$perPage} OFFSET " . ($page - 1) * $perPage)->fetch_all(MYSQLI_ASSOC);
}
$trails = getLoanAuditTrailBulk($conn, array_column($loans, 'id'));
$day = static fn($value): string => !empty($value) && strtotime((string)$value) > 0 ? date('M j, Y', strtotime((string)$value)) : 'N/A';
$self = 'payout_check.php?' . http_build_query(['show' => $show, 'page' => $page]);
?>

<style>
.pc-loan { border: 1px solid #e5e7eb; border-left: 5px solid #d97706; border-radius: 14px; background: #fff; padding: 1rem; margin-bottom: .9rem; }
.pc-top { display: flex; flex-wrap: wrap; gap: 1rem 2rem; justify-content: space-between; align-items: center; }
.pc-facts { display: flex; flex-wrap: wrap; gap: .6rem 1.6rem; }
.pc-facts small { display: block; color: #64748b; }
.pc-answers { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: .8rem; margin-top: .9rem; }
.pc-answers details { border: 1px solid #e5e7eb; border-radius: 10px; padding: .7rem .9rem; }
.pc-answers summary { font-weight: 700; cursor: pointer; }
.pc-answers label { display: block; font-size: .82rem; font-weight: 600; margin: .6rem 0 .2rem; }
</style>

<div class="page-header mb-4">
    <div>
        <div class="title">Payouts to Check</div>
        <div class="sub">These loans count as Outstanding or Overdue, but no payout was recorded. Check each one against the bank, mobile money and cash records.</div>
    </div>
</div>

<?php if ($flashMsg !== ''): ?><div class="alert alert-<?= h($flashType) ?>" role="status"><?= h($flashMsg) ?></div><?php endif; ?>
<?php if (!$canAnswer): ?><div class="alert alert-info">You can view this list. Only accountants can record the answer.</div><?php endif; ?>

<div class="stats-grid g3 stats-compact mb-3">
    <div class="stat-card c-orange"><div class="stat-value"><?= number_format((int)$stats['count']) ?></div><div class="stat-label">Loans to check</div></div>
    <div class="stat-card c-red"><div class="stat-value">UGX <?= number_format((float)$stats['balance']) ?></div><div class="stat-label">Balance not confirmed</div></div>
    <div class="stat-card c-green"><div class="stat-value"><?= number_format((int)$stats['with_payments']) ?></div><div class="stat-label">Have repayments (probably paid out)</div></div>
</div>

<div class="pills mb-3">
    <?php foreach (['all' => 'All', 'unpaid' => 'No repayments', 'paid' => 'Have repayments'] as $key => $label): ?>
        <a href="?show=<?= $key ?>" class="pill <?= $show === $key ? 'active' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>

<?php if (!$loans): ?>
    <div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3>Nothing to check</h3><p>Every loan in this list has a payout recorded.</p></div></div></div>
<?php endif; ?>

<?php foreach ($loans as $loan):
    $id = (int)$loan['id'];
    $approved = null;
    foreach ($trails[$id] ?? [] as $entry) {
        if ($entry['action'] === 'approved') { $approved = $entry; break; }
    }
    ?>
    <div class="pc-loan" id="loan-<?= $id ?>">
        <div class="pc-top">
            <div>
                <strong><?= h(loan_borrower($conn, $loan)['name']) ?></strong>
                <span class="badge <?= strtoupper((string)$loan['status']) === 'OUTSTANDING' ? 'badge-warning' : 'badge-danger' ?>"><?= h($loan['status']) ?></span><br>
                <a href="view_loan.php?id=<?= $id ?>">Loan #<?= $id ?></a>
            </div>
            <div class="pc-facts">
                <div><small>Amount</small>UGX <?= number_format((float)$loan['amount']) ?></div>
                <div><small>Balance</small>UGX <?= number_format((float)$loan['loan_balance']) ?></div>
                <div><small>Repaid</small>UGX <?= number_format((float)$loan['repaid']) ?></div>
                <div><small>Requested</small><?= h($day($loan['datetime'] ?? null)) ?></div>
                <div><small>Approved</small><?= h($day($approved['created_at'] ?? null)) ?></div>
                <div><small>Due</small><?= h($day($loan['due_date'] ?? null)) ?></div>
            </div>
        </div>
        <?php if ($canAnswer): ?>
            <div class="pc-answers">
                <details>
                    <summary>The money was sent</summary>
                    <form method="post" action="<?= h($self) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="confirm">
                        <input type="hidden" name="loan_id" value="<?= $id ?>">
                        <label for="date<?= $id ?>">Date sent</label>
                        <input id="date<?= $id ?>" class="form-control" type="date" name="date" required max="<?= date('Y-m-d') ?>">
                        <label for="method<?= $id ?>">How it was sent</label>
                        <select id="method<?= $id ?>" class="form-select" name="method" required>
                            <option value="">Select...</option>
                            <?php foreach (PAYOUT_METHODS as $key => $label): ?><option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?>
                        </select>
                        <label for="ref<?= $id ?>">Reference (optional)</label>
                        <input id="ref<?= $id ?>" class="form-control" name="reference" maxlength="60">
                        <label for="notes<?= $id ?>">Notes (optional)</label>
                        <input id="notes<?= $id ?>" class="form-control" name="notes" maxlength="500">
                        <p class="text-muted fs-sm mt-2">The balance and due date stay the same. The client is not emailed.</p>
                        <button class="btn btn-success btn-sm" type="submit">Record payout</button>
                    </form>
                </details>
                <?php if ((int)$loan['has_payment'] === 0): ?>
                <details>
                    <summary>The money was not sent</summary>
                    <form method="post" action="<?= h($self) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="move_back">
                        <input type="hidden" name="loan_id" value="<?= $id ?>">
                        <label for="reason<?= $id ?>">How you know</label>
                        <input id="reason<?= $id ?>" class="form-control" name="reason" required maxlength="500">
                        <p class="text-muted fs-sm mt-2">The loan goes back to Approved - Pending Disbursement, late penalties are removed, and it can be paid out from the Disbursement page.</p>
                        <button class="btn btn-warning btn-sm" type="submit">Move back</button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($pages > 1): ?>
    <div class="d-flex gap-2 align-center">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="?show=<?= $show ?>&amp;page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="?show=<?= $show ?>&amp;page=<?= $page + 1 ?>">Next</a><?php endif; ?>
    </div>
<?php endif; ?>

<?php require 'footer.php'; ?>

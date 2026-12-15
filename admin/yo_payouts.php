<?php
declare(strict_types=1);

/*
 * Loans > Yo Payments: approved loans and top-ups waiting to be paid to the
 * borrower's mobile money through Yo! Payments. Staff who may disburse check the number
 * and click Send; a payout Yo confirms is recorded as the disbursement. Payouts
 * still pending or unclear are settled with "Check status".
 * Rules: includes/yo_payments.php. Settings: System > Yo! Payments (admins).
 */

$phead = 'Yo Payments';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/roles.php';
require_once dirname(__DIR__) . '/includes/loan_workflow.php';
require_once dirname(__DIR__) . '/includes/loan_disbursement.php';
require_once dirname(__DIR__) . '/includes/yo_payments.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$role = (int)($_SESSION['role'] ?? 0);
$actorId = (int)($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['logged_in']) || !role_can_disburse($conn, $role, $actorId)) {
    header('Location: dashboard.php');
    exit();
}
if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('money')) {
    function money($value): string
    {
        return 'UGX ' . number_format((float)($value ?? 0));
    }
}
if (empty($_SESSION['yo_payouts_csrf'])) {
    $_SESSION['yo_payouts_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['yo_payouts_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['Your session expired. Please try again.', 'danger'];
    if (hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        @set_time_limit(150);
        try {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'send') {
                $r = yo_payout_send($conn, (int)($_POST['loan_id'] ?? 0), (string)($_POST['phone'] ?? ''), $actorId, $role);
            } elseif ($action === 'send_topup') {
                $r = yo_topup_payout_send($conn, (int)($_POST['topup_id'] ?? 0), (string)($_POST['phone'] ?? ''), $actorId, $role);
            } elseif ($action === 'check') {
                $r = yo_payout_check($conn, (int)($_POST['payout_id'] ?? 0), $actorId, $role);
            } elseif ($action === 'balance') {
                $balances = yo_balance(yo_settings($conn));
                $r = ['status' => 'SUCCEEDED', 'message' => 'Yo! Payments balance: ' . ($balances
                    ? implode(', ', array_map(static fn(array $b): string => $b['code'] . ' ' . number_format((float)$b['balance']), $balances))
                    : 'no balances listed') . '.'];
            } else {
                throw new DomainException('Unknown action.');
            }
            $flash = [$r['message'], match ($r['status']) { 'SUCCEEDED' => 'success', 'FAILED' => 'danger', default => 'warning' }];
        } catch (DomainException|RuntimeException $e) {
            $flash = [$e->getMessage(), 'danger'];
        } catch (Throwable $e) {
            error_log('Yo Payments page: ' . $e->getMessage());
            $flash = ['Something went wrong. Check the payout list before trying again.', 'danger'];
        }
    }
    $_SESSION['yo_payouts_flash'] = $flash;
    header('Location: yo_payouts.php', true, 303);
    exit();
}

$settings = yo_settings($conn);
$enabled = yo_enabled($conn);

$loans = [];
$result = $conn->query("
    SELECT l.*, COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname, COALESCE(NULLIF(u.lname, ''), '') AS client_lname
    FROM loan l
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = l.client_id AND l.organisation_id IS NULL
    WHERE l.status = 'APPROVED'
    ORDER BY l.id ASC
");
while ($result && ($row = $result->fetch_assoc())) {
    if (empty($row['organisation_id']) && strtolower(trim((string)($row['client_type'] ?? ''))) === 'startup') {
        $row['client_fname'] = loan_borrower($conn, $row)['name'];
        $row['client_lname'] = '';
    }
    $loans[] = $row;
}
$latest = yo_latest_payouts($conn, array_column($loans, 'id'));

// Approved top-ups: paid to the number on their loan; no processing fee.
$topups = [];
$result = $conn->query("
    SELECT t.*, l.phone, l.loan_method, l.organisation_id, l.loan_balance AS current_balance,
        COALESCE(org.company_name, NULLIF(u.fname, ''), '') AS client_fname, COALESCE(NULLIF(u.lname, ''), '') AS client_lname
    FROM loan_topup_requests t
    INNER JOIN loan l ON l.id = t.loan_id
    LEFT JOIN organisations org ON org.id = l.organisation_id
    LEFT JOIN user u ON u.id = t.client_id AND l.organisation_id IS NULL
    WHERE t.status = 'APPROVED'
    ORDER BY t.id ASC
");
while ($result && ($row = $result->fetch_assoc())) {
    $asLoan = ['id' => $row['loan_id']] + $row;
    if (empty($row['organisation_id']) && strtolower(trim((string)($row['client_type'] ?? ''))) === 'startup') {
        $row['client_fname'] = loan_borrower($conn, $asLoan)['name'];
        $row['client_lname'] = '';
    }
    $row['loan_phone'] = yo_loan_phone($conn, $asLoan);
    $topups[] = $row;
}
$latestTopups = yo_latest_topup_payouts($conn, array_column($topups, 'id'));
$history = $conn->query('SELECT * FROM yo_payouts ORDER BY id DESC LIMIT 50')->fetch_all(MYSQLI_ASSOC);

[$flashMsg, $flashType] = ($_SESSION['yo_payouts_flash'] ?? []) + ['', ''];
unset($_SESSION['yo_payouts_flash']);

/** The number / Send or Check status cell and the last-payout cell of one row. */
$payCells = static function (string $action, string $idField, int $id, ?array $payout, string $phone, float $amount, string $label, string $borrower) use ($csrf, $enabled): void {
    $active = $payout && in_array($payout['status'], YO_ACTIVE_STATUSES, true);
    ?>
    <td>
        <?php if ($active): ?>
            <?= h($payout['phone']) ?>
            <form method="post" class="mt-1 m-0">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="check">
                <input type="hidden" name="payout_id" value="<?= (int)$payout['id'] ?>">
                <button class="btn btn-warning btn-sm mb-0"><i class="fas fa-sync me-1"></i> Check status</button>
            </form>
        <?php elseif ($enabled): ?>
            <?= h($phone !== '' ? $phone : 'No number') ?>
            <div class="mt-1">
                <button type="button" class="btn btn-primary btn-sm mb-0 text-nowrap" data-yo-send
                        data-action="<?= h($action) ?>" data-id-field="<?= h($idField) ?>" data-id="<?= $id ?>"
                        data-label="<?= h(ucfirst($label)) ?>" data-borrower="<?= h($borrower) ?>"
                        data-amount="<?= h(money($amount)) ?>" data-phone="<?= h($phone) ?>">
                    <i class="fas fa-paper-plane me-1"></i> <?= $payout ? 'Send again' : 'Send' ?></button>
            </div>
        <?php else: ?>
            <?= h($phone !== '' ? $phone : '-') ?>
        <?php endif; ?>
    </td>
    <td>
        <?php if ($payout): ?>
            <span class="yo-status yo-<?= h($payout['status']) ?>"><?= h(YO_STATUS_LABELS[$payout['status']] ?? $payout['status']) ?></span>
            <div class="yo-muted"><?= h((string)$payout['message']) ?></div>
        <?php else: ?>
            <span class="yo-muted">Not sent</span>
        <?php endif; ?>
    </td>
    <?php
};

require "nav-head.php";
?>
<style>
.yo-page{padding:1rem}
.yo-card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:1rem;margin-bottom:1rem}
.yo-muted{color:#64748b;font-size:.82rem}
.yo-table{width:100%;border-collapse:collapse;font-size:.86rem}
.yo-table th,.yo-table td{padding:.5rem .5rem;border-bottom:1px solid #f0f1f3;text-align:left;vertical-align:middle}
.yo-table th{font-size:.72rem;text-transform:uppercase;color:#64748b;background:#f8fafc}
.yo-table td.num,.yo-table th.num{text-align:right;white-space:nowrap}
.yo-status{font-size:.72rem;font-weight:700;padding:.15rem .5rem;border-radius:999px;white-space:nowrap}
.yo-SUCCEEDED{background:#dcfce7;color:#166534}.yo-FAILED{background:#fee2e2;color:#991b1b}
.yo-PENDING,.yo-SENDING,.yo-UNKNOWN{background:#fef3c7;color:#92400e}
</style>

<div class="yo-page">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0 fw-bold">Yo Payments</h4>
            <div class="yo-muted">Approved loans and top-ups paid to the borrower's mobile money through Yo! Payments
                (<?= h(YO_MODE_LABELS[$settings['mode']]) ?>). A loan is sent less its processing fee; a top-up is sent in full.</div>
        </div>
        <?php if ($enabled): ?>
            <form method="post" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="balance">
                <button class="btn btn-outline-primary btn-sm mb-0"><i class="fas fa-wallet me-1"></i> Check balance</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($flashMsg !== ''): ?>
        <div class="alert alert-<?= h($flashType) ?>"><?= h($flashMsg) ?></div>
    <?php endif; ?>

    <?php if (!$enabled): ?>
        <div class="alert alert-secondary">
            Yo! Payments is off, so approved loans and top-ups are paid out on the <a href="disbursement.php">Disbursement</a> page.
            <?php if ($role === 1): ?>Switch it on under <a href="yo_settings.php">System &gt; Yo! Payments</a>.<?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($settings['mode'] === 'sandbox' && $enabled): ?>
        <div class="alert alert-warning py-2"><i class="fas fa-flask me-1"></i> Test account: payouts go to Yo's sandbox and no real money moves,
            but a confirmed test payout still marks the loan or top-up as disbursed.</div>
    <?php endif; ?>

    <div class="yo-card">
        <h6 class="fw-bold mb-2">Loans waiting to be paid (<?= count($loans) ?>)</h6>
        <?php if (!$loans): ?>
            <div class="yo-muted">No approved loans are waiting.</div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="yo-table">
            <thead><tr><th>Loan</th><th>Borrower</th><th class="num">Approved</th><th class="num">Fee</th><th class="num">To send</th>
                <th>Paid by</th><th>Mobile money number</th><th>Last payout</th></tr></thead>
            <tbody>
            <?php foreach ($loans as $loan):
                $loanId = (int)$loan['id'];
                $payout = $latest[$loanId] ?? null;
                $net = loan_net_payout($loan);
                $method = trim((string)($loan['loan_method'] ?? ''));
                $phone = $payout && $payout['status'] === 'FAILED' ? (string)$payout['phone'] : yo_loan_phone($conn, $loan);
            ?>
                <tr id="loan-<?= $loanId ?>">
                    <td>#<?= $loanId ?></td>
                    <td><?= h(trim($loan['client_fname'] . ' ' . $loan['client_lname'])) ?>
                        <div class="yo-muted"><?= h(ucfirst(!empty($loan['organisation_id']) ? 'organisation' : (string)($loan['client_type'] ?? ''))) ?></div></td>
                    <td class="num"><?= money($loan['amount']) ?></td>
                    <td class="num"><?= money($loan['processing_fee'] ?? 0) ?></td>
                    <td class="num"><strong><?= money(round($net)) ?></strong></td>
                    <td><?= h($method !== '' ? $method : '-') ?>
                        <?php if (strcasecmp($method, 'Bank Transfer') === 0): ?><div class="yo-muted text-warning">Asked for a bank transfer</div><?php endif; ?></td>
                    <?php $payCells('send', 'loan_id', $loanId, $payout, $phone, round($net), 'loan #' . $loanId, trim($loan['client_fname'] . ' ' . $loan['client_lname'])); ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="yo-card">
        <h6 class="fw-bold mb-2">Top-ups waiting to be paid (<?= count($topups) ?>)</h6>
        <?php if (!$topups): ?>
            <div class="yo-muted">No approved top-ups are waiting.</div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="yo-table">
            <thead><tr><th>Top-up</th><th>Borrower</th><th class="num">Current balance</th><th class="num">To send</th>
                <th>Paid by</th><th>Mobile money number</th><th>Last payout</th></tr></thead>
            <tbody>
            <?php foreach ($topups as $topup):
                $topupId = (int)$topup['id'];
                $payout = $latestTopups[$topupId] ?? null;
                $method = trim((string)($topup['loan_method'] ?? ''));
                $phone = $payout && $payout['status'] === 'FAILED' ? (string)$payout['phone'] : (string)$topup['loan_phone'];
            ?>
                <tr id="topup-<?= $topupId ?>">
                    <td>#<?= $topupId ?><div class="yo-muted">on loan #<?= (int)$topup['loan_id'] ?></div></td>
                    <td><?= h(trim($topup['client_fname'] . ' ' . $topup['client_lname'])) ?>
                        <div class="yo-muted"><?= h(ucfirst(!empty($topup['organisation_id']) ? 'organisation' : (string)($topup['client_type'] ?? ''))) ?></div></td>
                    <td class="num"><?= money($topup['current_balance']) ?></td>
                    <td class="num"><strong><?= money(round((float)$topup['amount'])) ?></strong></td>
                    <td><?= h($method !== '' ? $method : '-') ?>
                        <?php if (strcasecmp($method, 'Bank Transfer') === 0): ?><div class="yo-muted text-warning">Asked for a bank transfer</div><?php endif; ?></td>
                    <?php $payCells('send_topup', 'topup_id', $topupId, $payout, $phone, round((float)$topup['amount']), 'top-up #' . $topupId, trim($topup['client_fname'] . ' ' . $topup['client_lname'])); ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="yo-card">
        <h6 class="fw-bold mb-2">Recent payouts</h6>
        <?php if (!$history): ?>
            <div class="yo-muted">No payouts yet.</div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="yo-table">
            <thead><tr><th>When</th><th>For</th><th>Number</th><th class="num">Amount</th><th>Account</th><th>Status</th><th>Yo reference</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach ($history as $p): ?>
                <tr>
                    <td class="text-nowrap"><?= h(date('d M Y H:i', strtotime((string)$p['created_at']))) ?></td>
                    <td><?= !empty($p['topup_id']) ? 'Top-up #' . (int)$p['topup_id'] . '<div class="yo-muted">loan #' . (int)$p['loan_id'] . '</div>' : 'Loan #' . (int)$p['loan_id'] ?></td>
                    <td><?= h($p['phone']) ?></td>
                    <td class="num"><?= money($p['amount']) ?></td>
                    <td><?= h(YO_MODE_LABELS[$p['mode']] ?? $p['mode']) ?></td>
                    <td><span class="yo-status yo-<?= h($p['status']) ?>"><?= h(YO_STATUS_LABELS[$p['status']] ?? $p['status']) ?></span>
                        <?php if (in_array($p['status'], YO_ACTIVE_STATUSES, true)): ?>
                            <form method="post" class="d-inline m-0">
                                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                <input type="hidden" name="action" value="check">
                                <input type="hidden" name="payout_id" value="<?= (int)$p['id'] ?>">
                                <button class="btn btn-link btn-sm p-0 mb-0">Check status</button>
                            </form>
                        <?php endif; ?></td>
                    <td><?= h((string)($p['yo_reference'] ?? '')) ?><div class="yo-muted"><?= h($p['external_ref']) ?></div></td>
                    <td class="yo-muted"><?= h((string)$p['message']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($enabled): ?>
<!-- Send a payout: filled in from the row's Send button -->
<div class="modal-overlay yo-modal" id="yoSendModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="yoSendTitle">
        <form method="post">
            <div class="modal-header">
                <div class="modal-title"><div class="modal-ico"><i class="fas fa-paper-plane"></i></div>
                    <span class="modal-title-text" id="yoSendTitle">Send payout</span></div>
                <button type="button" class="modal-close" data-yo-close aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" id="yoSendAction" value="">
                <input type="hidden" id="yoSendId" value="">
                <table class="yo-table mb-3">
                    <tr><th style="width:40%">For</th><td id="yoSendLabel"></td></tr>
                    <tr><th>Borrower</th><td id="yoSendBorrower"></td></tr>
                    <tr><th>Amount</th><td><strong id="yoSendAmount"></strong></td></tr>
                    <tr><th>Account</th><td><?= h(YO_MODE_LABELS[$settings['mode']]) ?></td></tr>
                </table>
                <label class="form-label fs-sm" for="yoSendPhone">Mobile money number</label>
                <input type="tel" class="form-control" id="yoSendPhone" name="phone" placeholder="07XXXXXXXX" required>
                <div class="yo-muted mt-2">Check the number with the borrower if in doubt: money sent to the wrong number may not come back.
                    <?= $settings['mode'] === 'sandbox' ? 'Test account: no real money moves.' : '' ?></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary mb-0" data-yo-close>Cancel</button>
                <button type="submit" class="btn btn-primary mb-0" id="yoSendSubmit"><i class="fas fa-paper-plane me-1"></i> Send</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    function openModal(id) {
        var m = document.getElementById(id);
        if (!m) return;
        if (window.Modal) { Modal.open(id); } else { m.classList.add('open'); }
        m.setAttribute('aria-hidden', 'false');
    }
    function closeModal(m) {
        if (window.Modal) { Modal.close(m.id); } else { m.classList.remove('open'); }
        m.setAttribute('aria-hidden', 'true');
    }
    document.addEventListener('click', function (e) {
        var send = e.target.closest('[data-yo-send]');
        if (send) {
            var d = send.dataset;
            document.getElementById('yoSendAction').value = d.action;
            var id = document.getElementById('yoSendId');
            id.name = d.idField;
            id.value = d.id;
            document.getElementById('yoSendLabel').textContent = d.label;
            document.getElementById('yoSendBorrower').textContent = d.borrower;
            document.getElementById('yoSendAmount').textContent = d.amount;
            document.getElementById('yoSendPhone').value = d.phone;
            document.getElementById('yoSendSubmit').innerHTML = '<i class="fas fa-paper-plane me-1"></i> Send ' + d.amount;
            openModal('yoSendModal');
            return;
        }
        var modal = e.target.closest('.yo-modal');
        if (modal && (e.target === modal || e.target.closest('[data-yo-close]'))) closeModal(modal);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.yo-modal.open').forEach(closeModal);
    });
    // One click only: a payout can take a while to come back.
    document.addEventListener('submit', function (e) {
        var button = e.target.querySelector('button[type=submit], button:not([type])');
        if (button) {
            setTimeout(function () { button.disabled = true; button.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Please wait'; }, 0);
        }
    });
})();
</script>
<?php require "footer.php"; ?>

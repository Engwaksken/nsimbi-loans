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
            $flash = [$r['message'], match ($r['status']) { 'SUCCEEDED' => 'success', 'FAILED' => 'danger', default => 'warning' },
                // Yo's answer to Send or Check status opens in a modal; a balance is a plain notice.
                $action === 'balance' ? '' : $r['status']];
        } catch (DomainException|RuntimeException $e) {
            $flash = [$e->getMessage(), 'danger', ($action ?? '') === 'balance' ? '' : 'REFUSED'];
        } catch (Throwable $e) {
            error_log('Yo Payments page: ' . $e->getMessage());
            $flash = ['Something went wrong. Check the payout list before trying again.', 'danger', 'REFUSED'];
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

[$flashMsg, $flashType, $answerStatus] = ($_SESSION['yo_payouts_flash'] ?? []) + ['', '', ''];
unset($_SESSION['yo_payouts_flash']);

/** Badge class for a payout state. */
$statusBadge = static fn(string $status): string => match ($status) {
    'SUCCEEDED' => 'badge-success', 'FAILED' => 'badge-danger', default => 'badge-warning',
};

/** The number / Send or Check status cell and the last-payout cell of one row. */
$payCells = static function (string $action, string $idField, int $id, ?array $payout, string $phone, float $amount, string $label, string $borrower) use ($csrf, $enabled, $statusBadge): void {
    $active = $payout && in_array($payout['status'], YO_ACTIVE_STATUSES, true);
    ?>
    <td>
        <?php if ($active): ?>
            <?= h($payout['phone']) ?>
            <form method="post" class="mt-1">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="check">
                <input type="hidden" name="payout_id" value="<?= (int)$payout['id'] ?>">
                <button class="btn btn-warning btn-sm"><i class="fas fa-sync"></i> Check status</button>
            </form>
        <?php elseif ($enabled): ?>
            <?= h($phone !== '' ? $phone : 'No number') ?>
            <div class="mt-1">
                <button type="button" class="btn btn-primary btn-sm" data-yo-send
                        data-action="<?= h($action) ?>" data-id-field="<?= h($idField) ?>" data-id="<?= $id ?>"
                        data-label="<?= h(ucfirst($label)) ?>" data-borrower="<?= h($borrower) ?>"
                        data-amount="<?= h(money($amount)) ?>" data-phone="<?= h($phone) ?>">
                    <i class="fas fa-paper-plane"></i> <?= $payout ? 'Send again' : 'Send' ?></button>
            </div>
        <?php else: ?>
            <?= h($phone !== '' ? $phone : '-') ?>
        <?php endif; ?>
    </td>
    <td class="td-wrap">
        <?php if ($payout): ?>
            <span class="badge <?= $statusBadge($payout['status']) ?>"><?= h(YO_STATUS_LABELS[$payout['status']] ?? $payout['status']) ?></span>
            <div class="td-note"><?= h((string)$payout['message']) ?></div>
        <?php else: ?>
            <span class="badge badge-muted">Not sent</span>
        <?php endif; ?>
    </td>
    <?php
};
$methodCell = static function (string $method): void {
    echo h($method !== '' ? $method : '-');
    if (strcasecmp($method, 'Bank Transfer') === 0) {
        echo '<div class="td-note text-warning">Asked for a bank transfer</div>';
    }
};
$borrowerCell = static function (array $row): void {
    echo h(trim($row['client_fname'] . ' ' . $row['client_lname']));
    echo '<div class="td-note">' . h(ucfirst(!empty($row['organisation_id']) ? 'organisation' : (string)($row['client_type'] ?? ''))) . '</div>';
};

require "nav-head.php";
?>

<div class="page-header">
    <div>
        <div class="title">Yo Payments</div>
        <div class="sub">Approved loans and top-ups paid to the borrower's mobile money through Yo! Payments
            (<?= h(YO_MODE_LABELS[$settings['mode']]) ?>). A loan is sent less its processing fee; a top-up is sent in full.</div>
    </div>
    <?php if ($enabled): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="balance">
            <button class="btn btn-ghost btn-sm"><i class="fas fa-wallet"></i> Check balance</button>
        </form>
    <?php endif; ?>
</div>

<?php if ($flashMsg !== '' && $answerStatus === ''): ?>
    <div class="alert alert-<?= h($flashType) ?>" role="status"><?= h($flashMsg) ?></div>
<?php endif; ?>

<?php if (!$enabled): ?>
    <div class="alert alert-info"><i class="fas fa-info-circle"></i>
        <span>Yo! Payments is off, so approved loans and top-ups are paid out on the <a href="disbursement.php">Disbursement</a> page.
        <?php if ($role === 1): ?>Switch it on under <a href="yo_settings.php">System &gt; Yo! Payments</a>.<?php endif; ?></span>
    </div>
<?php elseif ($settings['mode'] === 'sandbox'): ?>
    <div class="alert alert-warning"><i class="fas fa-flask"></i>
        <span>Test account: payouts go to Yo's sandbox and no real money moves, but a confirmed test payout still marks the loan or top-up as disbursed.</span></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-title"><span class="card-dot"></span> Loans waiting to be paid</div>
        <span class="badge badge-primary"><?= count($loans) ?></span>
    </div>
    <?php if (!$loans): ?>
        <div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3>Nothing waiting</h3><p>No approved loans are waiting to be paid.</p></div></div>
    <?php else: ?>
    <div class="card-body no-pad"><div class="table-wide">
    <table class="table table-nowrap">
        <thead><tr><th>Loan</th><th>Borrower</th><th class="num">Approved</th><th class="num">Fee</th><th class="num">To send</th>
            <th>Paid by</th><th>Mobile money number</th><th>Last payout</th></tr></thead>
        <tbody>
        <?php foreach ($loans as $loan):
            $loanId = (int)$loan['id'];
            $payout = $latest[$loanId] ?? null;
            $net = loan_net_payout($loan);
            $phone = $payout && $payout['status'] === 'FAILED' ? (string)$payout['phone'] : yo_loan_phone($conn, $loan);
        ?>
            <tr id="loan-<?= $loanId ?>">
                <td><a href="view_loan.php?id=<?= $loanId ?>">#<?= $loanId ?></a></td>
                <td class="td-wrap td-dark"><?php $borrowerCell($loan); ?></td>
                <td class="num"><?= money($loan['amount']) ?></td>
                <td class="num"><?= money($loan['processing_fee'] ?? 0) ?></td>
                <td class="num td-dark"><?= money(round($net)) ?></td>
                <td><?php $methodCell(trim((string)($loan['loan_method'] ?? ''))); ?></td>
                <?php $payCells('send', 'loan_id', $loanId, $payout, $phone, round($net), 'loan #' . $loanId, trim($loan['client_fname'] . ' ' . $loan['client_lname'])); ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-title"><span class="card-dot"></span> Top-ups waiting to be paid</div>
        <span class="badge badge-primary"><?= count($topups) ?></span>
    </div>
    <?php if (!$topups): ?>
        <div class="card-body"><div class="empty-state"><i class="fas fa-check-circle"></i><h3>Nothing waiting</h3><p>No approved top-ups are waiting to be paid.</p></div></div>
    <?php else: ?>
    <div class="card-body no-pad"><div class="table-wide">
    <table class="table table-nowrap">
        <thead><tr><th>Top-up</th><th>Borrower</th><th class="num">Current balance</th><th class="num">To send</th>
            <th>Paid by</th><th>Mobile money number</th><th>Last payout</th></tr></thead>
        <tbody>
        <?php foreach ($topups as $topup):
            $topupId = (int)$topup['id'];
            $payout = $latestTopups[$topupId] ?? null;
            $phone = $payout && $payout['status'] === 'FAILED' ? (string)$payout['phone'] : (string)$topup['loan_phone'];
        ?>
            <tr id="topup-<?= $topupId ?>">
                <td>#<?= $topupId ?><div class="td-note">on <a href="view_loan.php?id=<?= (int)$topup['loan_id'] ?>">loan #<?= (int)$topup['loan_id'] ?></a></div></td>
                <td class="td-wrap td-dark"><?php $borrowerCell($topup); ?></td>
                <td class="num"><?= money($topup['current_balance']) ?></td>
                <td class="num td-dark"><?= money(round((float)$topup['amount'])) ?></td>
                <td><?php $methodCell(trim((string)($topup['loan_method'] ?? ''))); ?></td>
                <?php $payCells('send_topup', 'topup_id', $topupId, $payout, $phone, round((float)$topup['amount']), 'top-up #' . $topupId, trim($topup['client_fname'] . ' ' . $topup['client_lname'])); ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-title"><span class="card-dot"></span> Recent payouts</div>
    </div>
    <?php if (!$history): ?>
        <div class="card-body"><div class="empty-state"><i class="fas fa-history"></i><h3>No payouts yet</h3><p>Payouts sent through Yo! Payments are listed here.</p></div></div>
    <?php else: ?>
    <div class="card-body no-pad"><div class="table-wide">
    <table class="table table-nowrap">
        <thead><tr><th>When</th><th>For</th><th>Number</th><th class="num">Amount</th><th>Account</th><th>Status</th><th>Yo reference</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach ($history as $p): ?>
            <tr>
                <td><?= h(date('d M Y H:i', strtotime((string)$p['created_at']))) ?></td>
                <td><?= !empty($p['topup_id'])
                    ? 'Top-up #' . (int)$p['topup_id'] . '<div class="td-note">loan #' . (int)$p['loan_id'] . '</div>'
                    : 'Loan #' . (int)$p['loan_id'] ?></td>
                <td><?= h($p['phone']) ?></td>
                <td class="num"><?= money($p['amount']) ?></td>
                <td><?= h(YO_MODE_LABELS[$p['mode']] ?? $p['mode']) ?></td>
                <td>
                    <span class="badge <?= $statusBadge($p['status']) ?>"><?= h(YO_STATUS_LABELS[$p['status']] ?? $p['status']) ?></span>
                    <?php if (in_array($p['status'], YO_ACTIVE_STATUSES, true)): ?>
                        <form method="post" class="mt-1">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="action" value="check">
                            <input type="hidden" name="payout_id" value="<?= (int)$p['id'] ?>">
                            <button class="btn btn-ghost btn-sm"><i class="fas fa-sync"></i> Check status</button>
                        </form>
                    <?php endif; ?>
                </td>
                <td><?= h((string)($p['yo_reference'] ?? '')) ?><div class="td-note"><?= h($p['external_ref']) ?></div></td>
                <td class="td-wrap"><span class="td-note"><?= h((string)$p['message']) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
    <?php endif; ?>
</div>

<?php if ($flashMsg !== '' && $answerStatus !== ''):
    [$answerIcon, $answerTitle] = match ($answerStatus) {
        'SUCCEEDED' => ['fa-check-circle', 'Payout sent'],
        'FAILED'    => ['fa-times-circle', 'Payout failed'],
        'REFUSED'   => ['fa-ban', 'Not sent'],
        default     => ['fa-hourglass-half', 'Payout not settled yet'],
    };
?>
<!-- Yo's answer to Send or Check status -->
<div class="modal-overlay yo-modal" id="yoAnswerModal" aria-hidden="true">
    <div class="modal-box sm" role="dialog" aria-modal="true" aria-labelledby="yoAnswerTitle">
        <div class="modal-header">
            <div class="modal-title"><div class="modal-ico"><i class="fas <?= $answerIcon ?>"></i></div>
                <span class="modal-title-text" id="yoAnswerTitle"><?= h($answerTitle) ?></span></div>
            <button type="button" class="modal-close" data-yo-close aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="alert alert-<?= h($flashType) ?> mb-0" role="status"><i class="fas <?= $answerIcon ?>"></i> <span><?= h($flashMsg) ?></span></div>
            <?php if (in_array($answerStatus, YO_ACTIVE_STATUSES, true)): ?>
                <div class="form-help mt-3">Use Check status on the payout in a few minutes. It cannot be sent again, or recorded by hand, until it settles.</div>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-primary" data-yo-close>OK</button>
        </div>
    </div>
</div>
<?php endif; ?>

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
                <div class="detail-grid mb-4">
                    <div class="detail-item"><div class="lbl">For</div><div class="val" id="yoSendLabel"></div></div>
                    <div class="detail-item"><div class="lbl">Amount</div><div class="val" id="yoSendAmount"></div></div>
                    <div class="detail-item"><div class="lbl">Borrower</div><div class="val" id="yoSendBorrower"></div></div>
                    <div class="detail-item"><div class="lbl">Account</div><div class="val"><?= h(YO_MODE_LABELS[$settings['mode']]) ?></div></div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="yoSendPhone">Mobile money number</label>
                    <input type="tel" class="form-control" id="yoSendPhone" name="phone" placeholder="07XXXXXXXX" required>
                    <div class="form-help">Check the number with the borrower if in doubt: money sent to the wrong number may not come back.
                        <?= $settings['mode'] === 'sandbox' ? 'Test account: no real money moves.' : '' ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-yo-close>Cancel</button>
                <button type="submit" class="btn btn-primary" id="yoSendSubmit"><i class="fas fa-paper-plane"></i> Send</button>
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
            document.getElementById('yoSendSubmit').innerHTML = '<i class="fas fa-paper-plane"></i> Send ' + d.amount;
            openModal('yoSendModal');
            return;
        }
        var modal = e.target.closest('.yo-modal');
        if (modal && (e.target === modal || e.target.closest('[data-yo-close]'))) closeModal(modal);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.yo-modal.open').forEach(closeModal);
    });
    if (document.getElementById('yoAnswerModal')) {
        document.addEventListener('DOMContentLoaded', function () { openModal('yoAnswerModal'); });
    }
    // One click only: a payout can take a while to come back.
    document.addEventListener('submit', function (e) {
        var button = e.target.querySelector('button[type=submit], button:not([type])');
        if (button) {
            setTimeout(function () { button.disabled = true; button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Please wait'; }, 0);
        }
    });
})();
</script>
<?php require "footer.php"; ?>

<?php
/**
 * Discussions inbox: staff questions and replies across borrowers, and the
 * payment promises / follow-ups that are due (includes/staff_discussions.php).
 * Each row opens the discussion.
 */
require 'nav-head.php';
require_once dirname(__DIR__) . '/includes/staff_discussions.php';

$views = [
    'awaiting'  => ['Awaiting reply', 'fa-hourglass-half'],
    'replied'   => ['Replied', 'fa-reply'],
    'followups' => ['Follow-ups', 'fa-calendar-check'],
    'unread'    => ['Unread', 'fa-envelope'],
    'all'       => ['All', 'fa-comments'],
];
$view = (string)($_GET['view'] ?? '');
$mine = !empty($_GET['mine']);
$dueOnly = ($_GET['due'] ?? '1') !== '0';

$error = '';
$counts = [];
$rows = [];
try {
    discussions_ensure_schema($conn);
    foreach (array_keys($views) as $v) {
        if ($v !== 'all') {
            $counts[$v] = count(discussion_inbox($conn, $v, $mine, true));
        }
    }
    if (!isset($views[$view])) {
        // Start where there is something to do.
        $view = 'awaiting';
        foreach (['unread', 'followups', 'awaiting', 'replied'] as $v) {
            if (($counts[$v] ?? 0) > 0) {
                $view = $v;
                break;
            }
        }
    }
    $rows = discussion_inbox($conn, $view, $mine, $dueOnly);
} catch (Throwable $e) {
    error_log('discussions.php: ' . $e->getMessage());
    $error = $e->getMessage();
}

$today = date('Y-m-d');
function inbox_url(array $change): string
{
    $q = array_merge(['view' => $_GET['view'] ?? null, 'mine' => $_GET['mine'] ?? null, 'due' => $_GET['due'] ?? null], $change);
    return 'discussions.php?' . http_build_query(array_filter($q, static fn($v) => $v !== null && $v !== ''));
}
function inbox_ago(string $dt): string
{
    $s = time() - (int)strtotime($dt);
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' h ago';
    if ($s < 7 * 86400) return floor($s / 86400) . ' d ago';
    return date('d M Y', (int)strtotime($dt));
}
?>
<div class="page-header">
    <div>
        <div class="title">Discussions</div>
        <div class="sub">Staff questions about borrowers, officers' replies, and payment promises to follow up. Visible to staff only.</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= discussion_e(inbox_url(['mine' => $mine ? null : '1'])) ?>" class="btn <?= $mine ? 'btn-primary' : 'btn-ghost' ?>">
            <i class="fas fa-user"></i> <?= $mine ? 'Showing mine only' : 'Only mine' ?>
        </a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger">Discussions could not be loaded: <?= discussion_e($error) ?></div>
<?php endif; ?>

<div class="inbox-tabs">
    <?php foreach ($views as $key => [$label, $icon]): ?>
        <a href="<?= discussion_e(inbox_url(['view' => $key, 'due' => null])) ?>" class="inbox-tab<?= $key === $view ? ' active' : '' ?>">
            <i class="fas <?= $icon ?>"></i> <?= discussion_e($label) ?>
            <?php if (!empty($counts[$key])): ?><span class="badge <?= in_array($key, ['unread', 'followups'], true) ? 'badge-danger' : 'badge-primary' ?>"><?= (int)$counts[$key] ?></span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-body">
    <?php if ($view === 'followups'): ?>
        <div class="d-flex gap-2 flex-wrap" style="margin-bottom:.8rem">
            <a href="<?= discussion_e(inbox_url(['due' => null])) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-primary' : 'btn-ghost' ?>">Due today or overdue</a>
            <a href="<?= discussion_e(inbox_url(['due' => '0'])) ?>" class="btn btn-sm <?= !$dueOnly ? 'btn-primary' : 'btn-ghost' ?>">All open follow-ups</a>
        </div>
        <div class="table-responsive">
            <table class="table clients-table inbox-table">
                <thead><tr>
                    <th>Follow up on</th><th>Borrower</th><th>Promise</th><th>Next action</th><th>Responsible</th><th>Discussion</th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $f):
                    $due = $f['follow_up_date'] ?: $f['promised_date'];
                    $overdue = $due && $due < $today;
                    $href = discussion_url((int)$f['discussion_id'], 'followup-' . (int)$f['id']);
                ?>
                    <tr class="inbox-row" data-href="<?= discussion_e($href) ?>">
                        <td>
                            <?= $due ? discussion_e(date('d M Y', strtotime($due))) : '-' ?>
                            <?php if ($overdue): ?><span class="badge badge-danger">Overdue</span><?php elseif ($due === $today): ?><span class="badge badge-warning">Today</span><?php endif; ?>
                        </td>
                        <td>
                            <strong><?= discussion_e(discussion_client_name($conn, (string)$f['client_kind'], (int)$f['client_id'])) ?></strong>
                            <?php if ((int)($f['loan_id'] ?? 0) > 0): ?><div class="cell-sub">Loan #<?= (int)$f['loan_id'] ?></div><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($f['promised_amount'] !== null): ?>UGX <?= number_format((float)$f['promised_amount']) ?><?php endif; ?>
                            <?php if ($f['promised_date']): ?><div class="cell-sub">by <?= discussion_e(date('d M Y', strtotime($f['promised_date']))) ?></div><?php endif; ?>
                            <?php if ($f['promised_amount'] === null && !$f['promised_date']): ?>-<?php endif; ?>
                        </td>
                        <td><?= discussion_e($f['next_action'] ?: '-') ?></td>
                        <td><?= discussion_e(discussion_user_name($conn, (int)$f['responsible_id']) ?: '-') ?></td>
                        <td><a href="<?= discussion_e($href) ?>"><?= discussion_e($f['subject']) ?></a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <tr><td colspan="6"><div class="empty-state"><i class="fas fa-calendar-check"></i><h3><?= $dueOnly ? 'No follow-ups due' : 'No open follow-ups' ?></h3></div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table clients-table inbox-table">
                <thead><tr>
                    <th>Borrower</th><th>Subject</th><th>Asked</th><th>Last message</th><th>Status</th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $d):
                    [$stateLabel, $stateClass] = discussion_state($conn, $d);
                    $href = discussion_url((int)$d['id']);
                    $loanId = (int)($d['loan_id'] ?? 0);
                ?>
                    <tr class="inbox-row<?= $d['unread'] ? ' inbox-unread' : '' ?>" data-href="<?= discussion_e($href) ?>">
                        <td>
                            <strong><?= discussion_e(discussion_client_name($conn, (string)$d['client_kind'], (int)$d['client_id'])) ?></strong>
                            <div class="cell-sub"><?= $loanId > 0 ? 'Loan #' . $loanId : 'General' ?></div>
                        </td>
                        <td>
                            <?php if ($d['unread']): ?><span class="dsc-dot" title="New messages"></span><?php endif; ?>
                            <a href="<?= discussion_e($href) ?>"><?= discussion_e($d['subject']) ?></a>
                            <?php if ((int)$d['open_followups'] > 0): ?><span class="badge badge-info"><?= (int)$d['open_followups'] ?> follow-up<?= (int)$d['open_followups'] > 1 ? 's' : '' ?></span><?php endif; ?>
                        </td>
                        <td>
                            <?= discussion_e(discussion_user_name($conn, (int)$d['created_by'])) ?>
                            <?php if ((int)($d['assigned_to'] ?? 0) > 0): ?><div class="cell-sub">to <?= discussion_e(discussion_user_name($conn, (int)$d['assigned_to'])) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <div class="cell-sub"><strong><?= discussion_e(discussion_user_name($conn, (int)$d['last_message_by'])) ?></strong>, <?= discussion_e(inbox_ago((string)$d['last_message_at'])) ?></div>
                            <div class="inbox-snippet"><?= discussion_e(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$d['last_body']), 0, 120, '...')) ?></div>
                        </td>
                        <td><span class="badge <?= discussion_e($stateClass) ?>"><?= discussion_e($stateLabel) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <tr><td colspan="5"><div class="empty-state"><i class="fas fa-comments"></i><h3>Nothing here</h3>
                        <p>Start a discussion from a borrower's profile (Discussion tab) or a loan page.</p></div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    </div>
</div>

<style>
.inbox-tabs{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:1rem}
.inbox-tab{display:inline-flex;align-items:center;gap:.4rem;padding:.55rem .9rem;border-radius:10px;background:#f8fafc;border:1px solid #e5e7eb;color:#475569;font-weight:700;text-decoration:none}
.inbox-tab.active{background:#2563eb;border-color:#2563eb;color:#fff}
.inbox-row{cursor:pointer}
.inbox-row:hover td{background:#f8fafc}
.inbox-unread td{background:#eff6ff}
.inbox-snippet{font-size:.82rem;color:#475569;max-width:420px}
.dsc-dot{width:9px;height:9px;border-radius:50%;background:#2563eb;display:inline-block;margin-right:.3rem}
</style>
<script>
document.querySelectorAll('.inbox-row[data-href]').forEach(function (row) {
    row.addEventListener('click', function (e) {
        if (e.target.closest('a')) return;
        window.location.href = row.dataset.href;
    });
});
</script>
<?php require 'footer.php'; ?>

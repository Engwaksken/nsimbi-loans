<?php
/**
 * Staff discussion panel (includes/staff_discussions.php).
 *
 * Set $dsc before including:
 *   kind       client kind: customer | member | startup | organisation
 *   client_id  borrower id for that kind
 *   loan_id    0 on a borrower profile (every discussion about them), or a
 *              loan id on a loan page (only that loan's discussions)
 *   loans      [loan id => label] the borrower's loans, for linking a new
 *              discussion (profile only)
 *   return     this page (inside admin/), to come back to after posting
 *   only       a discussion id to show just that one (discussion.php)
 *
 * Needs $conn. Discussions shown expanded are marked read for the viewer.
 */
require_once dirname(__DIR__, 2) . '/includes/staff_discussions.php';

$dscKind = (string)($dsc['kind'] ?? 'customer');
$dscClient = (int)($dsc['client_id'] ?? 0);
$dscLoan = (int)($dsc['loan_id'] ?? 0);
$dscOnly = (int)($dsc['only'] ?? 0);
$dscLoans = (array)($dsc['loans'] ?? []);
$dscReturn = (string)($dsc['return'] ?? 'discussions.php');
$dscOpenId = (int)($_GET['thread'] ?? 0) ?: $dscOnly;

$dscError = '';
$dscThreads = [];
try {
    discussions_ensure_schema($conn);
    $dscThreads = discussion_list_for($conn, $dscKind, $dscClient, $dscLoan, $dscOnly);
} catch (Throwable $e) {
    error_log('Discussion panel failed: ' . $e->getMessage());
    $dscError = $e->getMessage();
}
$dscMe = discussion_me();
$dscStaff = discussion_staff($conn);
$dscCsrf = discussion_csrf();
$dscCanStart = $dscOnly === 0 && $dscError === '' && discussion_can_start($conn, $dscKind, $dscClient, $dscLoan);
$dscDefault = $dscCanStart ? discussion_default_assignee($conn, $dscKind, $dscClient, $dscLoan) : 0;
if ($dscDefault === $dscMe) {
    $dscDefault = 0; // asking yourself: choose someone else
}
$dscFlash = $_SESSION['discussion_flash'] ?? null;
unset($_SESSION['discussion_flash']);
$dscToday = date('Y-m-d');

if (!function_exists('dsc_dt')) {
    function dsc_dt(?string $v, bool $time = true): string
    {
        if (!$v) {
            return '-';
        }
        $ts = strtotime($v);
        return $ts ? date($time ? 'd M Y, H:i' : 'd M Y', $ts) : discussion_e($v);
    }

    function dsc_money($v): string
    {
        return 'UGX ' . number_format((float)$v);
    }

    /** Staff <option>s, $selected pre-chosen. */
    function dsc_staff_options(array $staff, int $selected, bool $blank = true): string
    {
        $html = $blank ? '<option value="">- Choose -</option>' : '';
        foreach ($staff as $id => $s) {
            $html .= '<option value="' . (int)$id . '"' . ($id === $selected ? ' selected' : '') . '>'
                . discussion_e($s['name']) . ' (' . discussion_e(discussion_role_label($s['role'])) . ')</option>';
        }
        return $html;
    }

    /** The optional payment promise / follow-up fields. */
    function dsc_followup_fields(array $staff, int $me, string $uid): string
    {
        $o = dsc_staff_options($staff, $me);
        return '<details class="dsc-fu-form"><summary><i class="fas fa-calendar-check"></i> Record a payment promise / follow-up action</summary>
            <div class="dsc-grid">
              <label>Last spoke with borrower<input type="date" name="fu_last_contact" class="form-control" max="' . date('Y-m-d') . '"></label>
              <label>Amount promised (UGX)<input type="text" inputmode="numeric" name="fu_promised_amount" class="form-control" placeholder="e.g. 200000"></label>
              <label>Promised payment date<input type="date" name="fu_promised_date" class="form-control"></label>
              <label class="dsc-wide">Next action<input type="text" name="fu_next_action" class="form-control" maxlength="500" placeholder="e.g. Visit her shop and collect payment"></label>
              <label>Responsible<select name="fu_responsible" class="form-control">' . $o . '</select></label>
              <label>Follow-up date<input type="date" name="fu_follow_up_date" class="form-control"></label>
            </div></details>';
    }
}
?>
<div class="dsc" id="discussions">
    <?php if ($dscFlash): ?>
        <div class="alert <?= ($dscFlash['type'] ?? '') === 'error' ? 'alert-danger' : 'alert-success' ?>" style="margin-bottom:1rem">
            <i class="fas <?= ($dscFlash['type'] ?? '') === 'error' ? 'fa-exclamation-circle' : 'fa-check-circle' ?>"></i>
            <span><?= discussion_e($dscFlash['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <?php if ($dscError !== ''): ?>
        <div class="alert alert-danger">Discussions could not be loaded: <?= discussion_e($dscError) ?></div>
    <?php endif; ?>

    <?php if ($dscOnly === 0): ?>
        <div class="dsc-head">
            <div>
                <h4><?= $dscLoan > 0 ? 'Discussion about this loan' : 'Staff discussion' ?></h4>
                <p>Visible to Nsimbi staff only, never to the borrower.<?= $dscLoan > 0 ? '' : ' Loan-specific discussions also show on that loan.' ?></p>
            </div>
            <a href="discussions.php" class="btn btn-sm btn-ghost"><i class="fas fa-comments"></i> All discussions</a>
        </div>

        <?php if ($dscCanStart): ?>
            <details class="dsc-start" <?= !$dscThreads ? 'open' : '' ?>>
                <summary class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> Start a discussion</summary>
                <form method="post" action="discussion_action.php" class="dsc-form">
                    <input type="hidden" name="csrf" value="<?= discussion_e($dscCsrf) ?>">
                    <input type="hidden" name="action" value="start">
                    <input type="hidden" name="return" value="<?= discussion_e($dscReturn) ?>">
                    <input type="hidden" name="client_kind" value="<?= discussion_e($dscKind) ?>">
                    <input type="hidden" name="client_id" value="<?= $dscClient ?>">
                    <div class="dsc-grid">
                        <label class="dsc-wide">Subject
                            <input type="text" name="subject" class="form-control" maxlength="200" required placeholder="e.g. Overdue repayment - follow-up needed">
                        </label>
                        <?php if ($dscLoan > 0): ?>
                            <input type="hidden" name="loan_id" value="<?= $dscLoan ?>">
                        <?php else: ?>
                            <label>About
                                <select name="loan_id" class="form-control">
                                    <option value="0">The borrower in general</option>
                                    <?php foreach ($dscLoans as $lid => $label): ?>
                                        <option value="<?= (int)$lid ?>"><?= discussion_e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>
                        <label>Ask (will be notified)
                            <select name="assigned_to" class="form-control" required>
                                <?= dsc_staff_options($dscStaff, $dscDefault) ?>
                            </select>
                        </label>
                        <label class="dsc-wide">Message
                            <textarea name="body" class="form-control" rows="4" required placeholder="e.g. When did we last speak with her? Has she promised to make a payment? What action have we taken, and when are we following up?"></textarea>
                        </label>
                    </div>
                    <?= dsc_followup_fields($dscStaff, $dscMe, 'new') ?>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send</button>
                </form>
            </details>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$dscThreads && $dscError === ''): ?>
        <div class="empty-state" style="padding:1.5rem 0">
            <i class="fas fa-comments"></i>
            <h3>No discussions yet</h3>
        </div>
    <?php endif; ?>

    <?php foreach ($dscThreads as $t):
        $tid = (int)$t['id'];
        [$stateLabel, $stateClass] = discussion_state($conn, $t);
        $open = $dscOnly > 0 || $tid === $dscOpenId || $t['unread'] || count($dscThreads) === 1;
        if ($open) {
            discussion_mark_read($conn, $tid, $dscMe);
        }
        $tLoan = (int)($t['loan_id'] ?? 0);
        $fuByMessage = [];
        foreach ($t['followups'] as $fu) {
            $fuByMessage[(int)$fu['message_id']][] = $fu;
        }
        $last = end($t['messages']) ?: null;
    ?>
        <article class="dsc-thread<?= $t['unread'] ? ' dsc-unread' : '' ?>" id="discussion-<?= $tid ?>">
            <details <?= $open ? 'open' : '' ?>>
                <summary>
                    <div class="dsc-sum-main">
                        <?php if ($t['unread']): ?><span class="dsc-dot" title="New messages"></span><?php endif; ?>
                        <strong><?= discussion_e($t['subject']) ?></strong>
                        <span class="badge <?= $tLoan > 0 ? 'badge-primary' : 'badge-muted' ?>"><?= $tLoan > 0 ? 'Loan #' . $tLoan : 'General' ?></span>
                        <span class="badge <?= discussion_e($stateClass) ?>"><?= discussion_e($stateLabel) ?></span>
                        <?php $openFu = count(array_filter($t['followups'], static fn($f) => $f['status'] === 'open')); ?>
                        <?php if ($openFu): ?><span class="badge badge-info"><?= $openFu ?> open follow-up<?= $openFu > 1 ? 's' : '' ?></span><?php endif; ?>
                    </div>
                    <div class="dsc-sum-meta">
                        <?= count($t['messages']) ?> message<?= count($t['messages']) === 1 ? '' : 's' ?>
                        <?php if ($last): ?> · last by <?= discussion_e(discussion_user_name($conn, (int)$last['author_id'])) ?>, <?= dsc_dt($last['created_at']) ?><?php endif; ?>
                    </div>
                </summary>

                <div class="dsc-body">
                    <div class="dsc-meta">
                        Started by <strong><?= discussion_e(discussion_user_name($conn, (int)$t['created_by'])) ?></strong> on <?= dsc_dt($t['created_at']) ?>
                        <?php if ((int)($t['assigned_to'] ?? 0) > 0): ?> · Asked: <strong><?= discussion_e(discussion_user_name($conn, (int)$t['assigned_to'])) ?></strong><?php endif; ?>
                        <?php if ($dscOnly === 0): ?> · <a href="<?= discussion_e(discussion_url($tid)) ?>">Open on its own page</a><?php endif; ?>
                    </div>

                    <?php foreach ($t['messages'] as $m):
                        $authorId = (int)$m['author_id'];
                        $role = $dscStaff[$authorId]['role'] ?? 0;
                        $isNew = $t['last_read_at'] !== null && $m['created_at'] >= $t['last_read_at'] && $authorId !== $dscMe;
                    ?>
                        <div class="dsc-msg<?= $authorId === $dscMe ? ' dsc-mine' : '' ?><?= $authorId === (int)($t['assigned_to'] ?? 0) ? ' dsc-assignee' : '' ?>" id="message-<?= (int)$m['id'] ?>">
                            <div class="dsc-msg-head">
                                <strong><?= discussion_e(discussion_user_name($conn, $authorId)) ?></strong>
                                <span class="dsc-role"><?= discussion_e(discussion_role_label((int)$role)) ?></span>
                                <span class="dsc-time"><?= dsc_dt($m['created_at']) ?></span>
                                <?php if ($isNew): ?><span class="badge badge-danger">New</span><?php endif; ?>
                            </div>
                            <div class="dsc-msg-body"><?= nl2br(discussion_e($m['body'])) ?></div>

                            <?php foreach ($fuByMessage[(int)$m['id']] ?? [] as $fu):
                                $fid = (int)$fu['id'];
                                $due = $fu['follow_up_date'] ?: $fu['promised_date'];
                                $overdue = $fu['status'] === 'open' && $due && $due < $dscToday;
                                $dueToday = $fu['status'] === 'open' && $due === $dscToday;
                                $fuLoan = (int)($fu['loan_id'] ?? 0);
                            ?>
                                <div class="dsc-fu<?= $overdue ? ' dsc-fu-overdue' : '' ?>" id="followup-<?= $fid ?>">
                                    <div class="dsc-fu-title">
                                        <i class="fas fa-calendar-check"></i> Follow-up
                                        <span class="badge <?= $fu['status'] === 'open' ? ($overdue ? 'badge-danger' : 'badge-warning') : (in_array($fu['status'], ['kept', 'done'], true) ? 'badge-success' : 'badge-muted') ?>">
                                            <?= discussion_e(DISCUSSION_FOLLOWUP_STATUSES[$fu['status']] ?? $fu['status']) ?><?= $overdue ? ' · overdue' : ($dueToday ? ' · due today' : '') ?>
                                        </span>
                                    </div>
                                    <dl class="dsc-fu-grid">
                                        <?php if ($fu['last_contact_date']): ?><div><dt>Last spoke with borrower</dt><dd><?= dsc_dt($fu['last_contact_date'], false) ?></dd></div><?php endif; ?>
                                        <?php if ($fu['promised_amount'] !== null): ?><div><dt>Promised</dt><dd><?= dsc_money($fu['promised_amount']) ?><?= $fu['promised_date'] ? ' by ' . dsc_dt($fu['promised_date'], false) : '' ?></dd></div>
                                        <?php elseif ($fu['promised_date']): ?><div><dt>Promised payment date</dt><dd><?= dsc_dt($fu['promised_date'], false) ?></dd></div><?php endif; ?>
                                        <?php if ($fu['next_action']): ?><div class="dsc-wide"><dt>Next action</dt><dd><?= discussion_e($fu['next_action']) ?></dd></div><?php endif; ?>
                                        <?php if ($fu['responsible_id']): ?><div><dt>Responsible</dt><dd><?= discussion_e(discussion_user_name($conn, (int)$fu['responsible_id'])) ?></dd></div><?php endif; ?>
                                        <?php if ($fu['follow_up_date']): ?><div><dt>Follow up on</dt><dd><?= dsc_dt($fu['follow_up_date'], false) ?></dd></div><?php endif; ?>
                                        <?php if ($fu['status'] !== 'open' || $fu['amount_paid'] !== null): ?>
                                            <?php if ($fu['amount_paid'] !== null): ?><div><dt>Actually paid</dt><dd><strong><?= dsc_money($fu['amount_paid']) ?></strong></dd></div><?php endif; ?>
                                            <?php if ($fu['outcome_note']): ?><div class="dsc-wide"><dt>Outcome</dt><dd><?= nl2br(discussion_e($fu['outcome_note'])) ?></dd></div><?php endif; ?>
                                            <?php if ($fu['outcome_by']): ?><div><dt>Updated by</dt><dd><?= discussion_e(discussion_user_name($conn, (int)$fu['outcome_by'])) ?>, <?= dsc_dt($fu['outcome_at'] ?: $fu['updated_at']) ?></dd></div><?php endif; ?>
                                        <?php endif; ?>
                                    </dl>
                                    <?php if ($fuLoan > 0): ?>
                                        <div class="dsc-fu-hint">Payments recorded on loan #<?= $fuLoan ?> since this follow-up: <strong><?= dsc_money(discussion_paid_since($conn, $fuLoan, (string)$fu['created_at'])) ?></strong></div>
                                    <?php endif; ?>
                                    <details class="dsc-outcome">
                                        <summary><?= $fu['status'] === 'open' ? 'Record outcome' : 'Change outcome' ?></summary>
                                        <form method="post" action="discussion_action.php" class="dsc-grid">
                                            <input type="hidden" name="csrf" value="<?= discussion_e($dscCsrf) ?>">
                                            <input type="hidden" name="action" value="outcome">
                                            <input type="hidden" name="return" value="<?= discussion_e($dscReturn) ?>">
                                            <input type="hidden" name="id" value="<?= $tid ?>">
                                            <input type="hidden" name="followup_id" value="<?= $fid ?>">
                                            <label>Outcome
                                                <select name="outcome_status" class="form-control" required>
                                                    <?php foreach (DISCUSSION_FOLLOWUP_STATUSES as $k => $label): ?>
                                                        <option value="<?= $k ?>"<?= $k === $fu['status'] ? ' selected' : '' ?>><?= discussion_e($label) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </label>
                                            <label>Amount actually paid (UGX)
                                                <input type="text" inputmode="numeric" name="amount_paid" class="form-control" value="<?= $fu['amount_paid'] !== null ? (int)round((float)$fu['amount_paid']) : '' ?>">
                                            </label>
                                            <label class="dsc-wide">Note
                                                <input type="text" name="outcome_note" class="form-control" maxlength="1000" placeholder="e.g. Paid 150,000 on Friday; balance promised next week">
                                            </label>
                                            <div class="dsc-wide"><button type="submit" class="btn btn-sm btn-primary">Save outcome</button>
                                                <span class="dsc-note">This is a note only. Enter the payment itself under the loan's Add Payment.</span></div>
                                        </form>
                                    </details>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                    <form method="post" action="discussion_action.php" class="dsc-form dsc-reply">
                        <input type="hidden" name="csrf" value="<?= discussion_e($dscCsrf) ?>">
                        <input type="hidden" name="action" value="reply">
                        <input type="hidden" name="return" value="<?= discussion_e($dscReturn) ?>">
                        <input type="hidden" name="id" value="<?= $tid ?>">
                        <textarea name="body" class="form-control" rows="3" placeholder="Write a reply..."></textarea>
                        <?= dsc_followup_fields($dscStaff, $dscMe, (string)$tid) ?>
                        <div class="dsc-actions">
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-reply"></i> <?= $t['status'] === 'closed' ? 'Reply and reopen' : 'Reply' ?></button>
                        </div>
                    </form>
                    <form method="post" action="discussion_action.php" class="dsc-status-form">
                        <input type="hidden" name="csrf" value="<?= discussion_e($dscCsrf) ?>">
                        <input type="hidden" name="return" value="<?= discussion_e($dscReturn) ?>">
                        <input type="hidden" name="id" value="<?= $tid ?>">
                        <?php if ($t['status'] === 'closed'): ?>
                            <button type="submit" name="action" value="reopen" class="btn btn-sm btn-ghost"><i class="fas fa-undo"></i> Reopen</button>
                        <?php else: ?>
                            <button type="submit" name="action" value="close" class="btn btn-sm btn-ghost"><i class="fas fa-check"></i> Mark resolved</button>
                        <?php endif; ?>
                    </form>
                </div>
            </details>
        </article>
    <?php endforeach; ?>
</div>

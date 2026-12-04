<?php
/**
 * Staff discussions (includes/staff_discussions.php): POST actions from the
 * discussion panel on the borrower profile, loan pages and discussion.php.
 *
 *   start    - new discussion (client_kind, client_id, loan_id, subject, body, assigned_to, optional follow-up)
 *   reply    - message in a discussion (id, body, optional follow-up fields fu_*)
 *   outcome  - outcome of a follow-up (followup_id, outcome_status, amount_paid, outcome_note)
 *   close / reopen
 *
 * Goes back to `return` (a page in admin/), at the discussion.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/staff_discussions.php';

date_default_timezone_set('Africa/Nairobi');

if (!discussion_allowed_role()) {
    header('Location: ../login.php');
    exit;
}

/** Only pages inside admin/ (no scheme, host or path traversal). */
function discussion_return_url(string $return, int $discussionId): string
{
    $return = trim($return);
    if ($return === '' || !preg_match('~^[a-z0-9_\-]+\.php(\?[^#\s]*)?$~i', $return)) {
        $return = $discussionId > 0 ? discussion_url($discussionId) : 'discussions.php';
    }
    if ($discussionId <= 0) {
        return $return;
    }
    // ?thread= keeps the discussion expanded on pages that list several.
    $return .= (str_contains($return, '?') ? '&' : '?') . 'thread=' . $discussionId;
    return $return . '#discussion-' . $discussionId;
}

function discussion_back(string $return, int $discussionId, string $message, string $type = 'success'): never
{
    $_SESSION['discussion_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . discussion_return_url($return, $discussionId));
    exit;
}

$action = (string)($_POST['action'] ?? '');
$return = (string)($_POST['return'] ?? '');
$me = discussion_me();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: discussions.php');
    exit;
}
if (!hash_equals(discussion_csrf(), (string)($_POST['csrf'] ?? ''))) {
    discussion_back($return, 0, 'Your session expired. Please try again.', 'error');
}

try {
    discussions_ensure_schema($conn);

    if ($action === 'start') {
        $kind = (string)($_POST['client_kind'] ?? '');
        $clientId = (int)($_POST['client_id'] ?? 0);
        $loanId = (int)($_POST['loan_id'] ?? 0);
        if (!discussion_can_start($conn, $kind, $clientId, $loanId)) {
            discussion_back($return, 0, 'You cannot start a discussion about this borrower or loan.', 'error');
        }
        $followup = discussion_followup_from_input($conn, $_POST);
        $id = discussion_create($conn, $kind, $clientId, $loanId,
            (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''),
            (int)($_POST['assigned_to'] ?? 0), $me, $followup);
        $who = (int)($_POST['assigned_to'] ?? 0) > 0 ? discussion_user_name($conn, (int)$_POST['assigned_to']) : '';
        discussion_back($return, $id, 'Discussion started' . ($who !== '' && (int)$_POST['assigned_to'] !== $me ? '; ' . $who . ' has been notified.' : '.'));
    }

    $d = discussion_load($conn, (int)($_POST['id'] ?? 0));
    if (!$d || !discussion_can_access($conn, $d)) {
        discussion_back($return, 0, 'That discussion was not found.', 'error');
    }
    $id = (int)$d['id'];

    switch ($action) {
        case 'reply':
            $followup = discussion_followup_from_input($conn, $_POST);
            discussion_reply($conn, $d, (string)($_POST['body'] ?? ''), $me, $followup);
            discussion_back($return, $id, $followup ? 'Reply and follow-up saved.' : 'Reply sent.');

        case 'outcome':
            $fu = discussion_rows($conn, 'SELECT * FROM staff_discussion_followups WHERE id = ? AND discussion_id = ? LIMIT 1', 'ii', [(int)($_POST['followup_id'] ?? 0), $id])[0] ?? null;
            if (!$fu) {
                discussion_back($return, $id, 'That follow-up was not found.', 'error');
            }
            $paidRaw = str_replace([',', ' '], '', trim((string)($_POST['amount_paid'] ?? '')));
            if ($paidRaw !== '' && !is_numeric($paidRaw)) {
                discussion_back($return, $id, 'The amount paid must be a number.', 'error');
            }
            discussion_record_outcome($conn, $d, $fu, (string)($_POST['outcome_status'] ?? ''),
                $paidRaw === '' ? null : round((float)$paidRaw, 2), (string)($_POST['outcome_note'] ?? ''), $me);
            discussion_back($return, $id, 'Follow-up updated.');

        case 'close':
        case 'reopen':
            discussion_set_status($conn, $id, $action === 'close' ? 'closed' : 'open');
            discussion_back($return, $id, $action === 'close' ? 'Discussion closed.' : 'Discussion reopened.');
    }
    discussion_back($return, $id, 'Unknown action.', 'error');
} catch (InvalidArgumentException $e) {
    discussion_back($return, (int)($_POST['id'] ?? 0), $e->getMessage(), 'error');
} catch (Throwable $e) {
    error_log('discussion_action failed: ' . $e->getMessage());
    discussion_back($return, (int)($_POST['id'] ?? 0), 'Could not save: ' . $e->getMessage(), 'error');
}

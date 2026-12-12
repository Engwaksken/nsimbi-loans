<?php
declare(strict_types=1);

/**
 * Per-user notification preferences: email and in-app (bell) only. No SMS.
 *
 * Stored in app_settings (no schema change) as notify_prefs_<userId> with the
 * JSON {"email": true, "inapp": true}. A user with no stored row gets both on,
 * which is how notifications behaved before preferences existed.
 *
 * Only the signed-in user can change their own preferences: the save handler
 * takes the user id from the session, never from the form.
 *
 * Honoured (checked before sending) by:
 *   - includes/loan_notifications.php: staff bell and email (new requests,
 *     decisions, more-info requests, registrations); client email for the
 *     application-received message (loan_notify_client_received()).
 *   - admin/disbursement_action.php and admin/disbursement_topup_action.php:
 *     client disbursement emails.
 * Accountants' approval and ready-to-disburse emails are always sent, whatever
 * they chose.
 * Not yet honoured (client emails sent without checking preferences):
 * loan info requests, loan offers, loan and top-up review decisions
 * (review_loan_action.php, review_topup_action.php), topup_notify.php and
 * startup_applications.php. The client copy in the form says so.
 *
 * Clients see only the email choice (no in-app bell for clients). Staff see both.
 */

require_once __DIR__ . '/loan_offers.php'; // app_setting_get / app_setting_set

const NOTIFY_PREFS_DEFAULT = ['email' => true, 'inapp' => true];

function notification_prefs_key(int $userId): string
{
    return 'notify_prefs_' . $userId;
}

/** @return array{email: bool, inapp: bool} */
function notification_prefs(mysqli $conn, int $userId): array
{
    if ($userId <= 0) {
        return NOTIFY_PREFS_DEFAULT;
    }
    $raw = json_decode(app_setting_get($conn, notification_prefs_key($userId), ''), true);
    if (!is_array($raw)) {
        return NOTIFY_PREFS_DEFAULT;
    }
    return [
        'email' => array_key_exists('email', $raw) ? (bool)$raw['email'] : true,
        'inapp' => array_key_exists('inapp', $raw) ? (bool)$raw['inapp'] : true,
    ];
}

/** Whether emails may be sent to this user. Unknown users (0) keep the default: on. */
function notification_email_allowed(mysqli $conn, int $userId): bool
{
    return notification_prefs($conn, $userId)['email'];
}

/** Whether this user gets in-app (bell) notifications. */
function notification_inapp_allowed(mysqli $conn, int $userId): bool
{
    return notification_prefs($conn, $userId)['inapp'];
}

function notification_prefs_save(mysqli $conn, int $userId, bool $email, bool $inapp): void
{
    app_setting_set(
        $conn,
        notification_prefs_key($userId),
        (string)json_encode(['email' => $email, 'inapp' => $inapp]),
        $userId
    );
}

function notification_prefs_csrf(): string
{
    if (empty($_SESSION['notify_prefs_csrf'])) {
        $_SESSION['notify_prefs_csrf'] = bin2hex(random_bytes(16));
    }
    return (string)$_SESSION['notify_prefs_csrf'];
}

/**
 * Save the signed-in user's own preferences from POST (notify_email,
 * notify_inapp, csrf). Returns [message, type] for the page flash.
 *
 * @return array{0: string, 1: string}
 */
function notification_prefs_handle_post(mysqli $conn): array
{
    $userId = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
    if ($userId <= 0) {
        return ['Please sign in again.', 'error'];
    }
    if (empty($_SESSION['notify_prefs_csrf'])
        || !hash_equals((string)$_SESSION['notify_prefs_csrf'], (string)($_POST['csrf'] ?? ''))) {
        return ['Your session expired. Please try again.', 'error'];
    }
    // The in-app choice is only on the form for staff; clients keep what they had.
    $inapp = isset($_POST['notify_inapp_shown'])
        ? isset($_POST['notify_inapp'])
        : notification_prefs($conn, $userId)['inapp'];
    try {
        notification_prefs_save($conn, $userId, isset($_POST['notify_email']), $inapp);
    } catch (Throwable $e) {
        error_log("Notification preferences save failed for user {$userId}: " . $e->getMessage());
        return ['Your notification settings could not be saved. Please try again.', 'error'];
    }
    return ['Notification preferences saved.', 'success'];
}

/**
 * Save / view form for the signed-in user. Posts to notification_prefs_action.php
 * beside the calling page. Clients ($isClient) get the email choice only, with
 * copy that names only what the email choice covers.
 */
function notification_prefs_form(mysqli $conn, bool $isClient = false): string
{
    $userId = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
    $prefs = notification_prefs($conn, $userId);
    $csrf = htmlspecialchars(notification_prefs_csrf(), ENT_QUOTES, 'UTF-8');
    $emailChecked = $prefs['email'] ? ' checked' : '';
    $inappChecked = $prefs['inapp'] ? ' checked' : '';

    if ($isClient) {
        $emailCopy = 'Email me when we receive my loan application, and when a loan is disbursed to me. '
            . 'Other loan emails (offers, decisions, requests for information) are always sent.';
        $inappField = '';
    } else {
        $emailCopy = 'Email me about loan requests, decisions and new registrations';
        if ((int)($_SESSION['role'] ?? 0) === 6) {
            $emailCopy .= ' (emails about approved loans and top-ups to disburse are always sent)';
        }
        $inappField = '<input type="hidden" name="notify_inapp_shown" value="1">'
            . '<label class="d-block mb-3"><input type="checkbox" name="notify_inapp" value="1"' . $inappChecked . '> '
            . 'Show notifications in the app</label>';
    }

    return '<form method="post" action="notification_prefs_action.php" class="notify-prefs" id="notifyPrefsForm">'
        . '<input type="hidden" name="csrf" value="' . $csrf . '">'
        . '<label class="d-block mb-2"><input type="checkbox" name="notify_email" value="1"' . $emailChecked . '> '
        . htmlspecialchars($emailCopy, ENT_QUOTES, 'UTF-8') . '</label>'
        . $inappField
        . '<button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save notification settings</button>'
        . '<p class="text-muted small mt-2 mb-0">We do not send SMS notifications.</p>'
        . '</form>';
}

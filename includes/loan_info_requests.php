<?php
declare(strict_types=1);

/**
 * "More information needed" on a loan application.
 *
 * 1. A reviewer asks for it (admin/review_loan_action.php, request_info). The
 *    loan keeps its status (PENDING); the request is kept in
 *    loan.info_request_status = 'requested' with info_request_details, and the
 *    client is emailed what is needed and where to send it.
 * 2. The client edits the application and attaches the files from their
 *    portal (clients/my_loans.php, staff/pending_loans.php,
 *    startups/loans.php) - loan_info_submit(). Files are stored as loan
 *    attachments (Loans > View Loan > Documents); the request is marked
 *    'provided'; the client gets a confirmation email and the assigned
 *    officer and administrators are told.
 * 3. The assigned loan officer can also mark it provided after collecting the
 *    information themselves (admin/officer_loan_requests.php).
 *
 * Loans already in the older INFO_REQUESTED / INFO_PROVIDED statuses still work.
 */

require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/loan_financing.php';
require_once __DIR__ . '/loan_notifications.php';

function loan_info_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    loan_offers_ensure_schema($conn);
    loan_financing_ensure_schema($conn);
    $columns = [
        'info_request_details' => 'ADD COLUMN info_request_details TEXT NULL',
        'officer_response'     => 'ADD COLUMN officer_response TEXT NULL',
        'info_request_status'  => 'ADD COLUMN info_request_status VARCHAR(20) NULL',
        'info_requested_at'    => 'ADD COLUMN info_requested_at DATETIME NULL',
        'info_provided_at'     => 'ADD COLUMN info_provided_at DATETIME NULL',
        'info_client_response' => 'ADD COLUMN info_client_response TEXT NULL',
    ];
    foreach ($columns as $col => $ddl) {
        loan_offers_add_column($conn, 'loan', $col, $ddl);
    }
}

/** True while the client still has to send requested information. */
function loan_info_is_open(array $loan): bool
{
    return strtolower((string)($loan['info_request_status'] ?? '')) === 'requested'
        || strtoupper(trim((string)($loan['status'] ?? ''))) === 'INFO_REQUESTED';
}

/** True once the client or officer has answered the latest request. */
function loan_info_is_provided(array $loan): bool
{
    return strtolower((string)($loan['info_request_status'] ?? '')) === 'provided'
        || strtoupper(trim((string)($loan['status'] ?? ''))) === 'INFO_PROVIDED';
}

/** Checked files from an <input type="file" name="{$field}[]" multiple>. */
function loan_info_files_from_request(string $field = 'info_files'): array
{
    return loan_attachments_from_request($field, 'standard');
}

/**
 * Save the client's answer: attached files and an optional note. Marks an
 * open request as provided and sends the emails. Files may be added to any
 * application the client may still edit, request or not.
 *
 * @param array $loan the loan row (must belong to the client - callers check)
 * @return int number of files saved
 */
function loan_info_submit(mysqli $conn, array $loan, int $uploaderId, string $note, array $files): int
{
    loan_info_ensure_schema($conn);
    $loanId = (int)$loan['id'];
    $note = mb_substr(trim($note), 0, 2000, 'UTF-8');
    $wasOpen = loan_info_is_open($loan);

    if ($wasOpen && $note === '' && !$files) {
        throw new DomainException('Attach the requested files or write a short reply before sending.');
    }

    $written = loan_attachments_save($conn, $loanId, $files, $uploaderId);
    try {
        if ($wasOpen) {
            $stmt = $conn->prepare("
                UPDATE loan
                SET info_request_status = 'provided', info_provided_at = NOW(), info_client_response = ?,
                    status = IF(UPPER(status) = 'INFO_REQUESTED', 'INFO_PROVIDED', status)
                WHERE id = ?
            ");
            $stmt->bind_param('si', $note, $loanId);
            $stmt->execute();
            $stmt->close();
        } elseif ($note !== '') {
            $stmt = $conn->prepare('UPDATE loan SET info_client_response = ? WHERE id = ?');
            $stmt->bind_param('si', $note, $loanId);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        loan_attachments_discard($written);
        throw $e;
    }

    if ($wasOpen || $files) {
        try {
            $action = $wasOpen ? 'info_provided_by_client' : 'files_added_by_client';
            $reason = trim(($files ? count($files) . ' file(s) attached. ' : '') . $note);
            $role = (int)($_SESSION['role'] ?? 0);
            $status = (string)($loan['status'] ?? '');
            $audit = $conn->prepare('
                INSERT INTO loan_audit_trail (loan_id, actor_id, actor_role, action, reason, old_status, new_status)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ');
            $audit->bind_param('iiissss', $loanId, $uploaderId, $role, $action, $reason, $status, $status);
            $audit->execute();
            $audit->close();
        } catch (Throwable $e) {
            error_log('Loan info audit failed for #' . $loanId . ': ' . $e->getMessage());
        }
    }

    if ($wasOpen) {
        loan_info_notify_provided($conn, $loanId, count($files), $note);
    }
    return count($files);
}

/** Email the client what is needed (call after the request is saved). */
function loan_info_notify_requested(mysqli $conn, int $loanId, string $details, ?array $officer = null): void
{
    loan_notify_defer(static function () use ($conn, $loanId, $details, $officer): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan || !filter_var($loan['_client_email'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $first = trim(explode(' ', $loan['_client_name'])[0] ?? '') ?: 'there';
        $url = loan_notify_track_url($loan['client_type']);
        $officerName = $officer ? trim((string)($officer['fname'] ?? '') . ' ' . (string)($officer['lname'] ?? '')) : '';
        $officerEmail = $officer ? trim((string)($officer['email'] ?? '')) : '';

        $body = '<p>Dear ' . loan_notify_e($first) . ',</p>'
            . '<p>Thank you for your loan application #' . $loanId . ' of '
            . loan_notify_e(loan_notify_money(loan_notify_requested($loan))) . '. It is still being reviewed, '
            . 'but before we can decide we need some more information from you:</p>'
            . loan_notify_note('Information needed', $details)
            . ($url !== ''
                ? '<p>Please sign in, open your pending application, choose <strong>Edit</strong> and attach the '
                  . 'requested documents (PDF or photos). You can also correct the application there.</p>'
                : '<p>Please reply to this email with the requested documents.</p>')
            . ($officerName !== ''
                ? '<p>Your loan officer, <strong>' . loan_notify_e($officerName) . '</strong>, can help'
                  . ($officerEmail !== '' ? ' (<a href="mailto:' . loan_notify_e($officerEmail) . '">' . loan_notify_e($officerEmail) . '</a>)' : '')
                  . '.</p>'
                : '');
        loan_notify_send(
            $loan['_client_email'],
            "More information needed for loan application #{$loanId} - Nsimbi Impact",
            loan_notify_layout('More information needed', $body, 'Send the information', $url)
        );
    });
}

/** Tell the client we got their answer, and the officer / administrators to look at it. */
function loan_info_notify_provided(mysqli $conn, int $loanId, int $fileCount, string $note): void
{
    loan_notify_defer(static function () use ($conn, $loanId, $fileCount, $note): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan) {
            return;
        }
        $what = $fileCount > 0 ? $fileCount . ' file' . ($fileCount === 1 ? '' : 's') : 'a reply';

        if (filter_var($loan['_client_email'], FILTER_VALIDATE_EMAIL)) {
            $first = trim(explode(' ', $loan['_client_name'])[0] ?? '') ?: 'there';
            loan_notify_send(
                $loan['_client_email'],
                "We received your information for loan application #{$loanId} - Nsimbi Impact",
                loan_notify_layout(
                    'Information received',
                    '<p>Dear ' . loan_notify_e($first) . ',</p>'
                        . '<p>Thank you. We received ' . loan_notify_e($what) . ' for your loan application #' . $loanId
                        . '. Our team will continue the review and email you with the decision.</p>',
                    'Track your application',
                    loan_notify_track_url($loan['client_type'])
                )
            );
        }

        $recipients = loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ADMIN);
        $officer = loan_notify_user($conn, (int)($loan['assigned_officer_id'] ?? 0));
        if ($officer) {
            $recipients[] = $officer;
        }
        $rows = loan_notify_summary_rows($loan);
        $rows['Sent'] = $what;
        $html = loan_notify_layout(
            'Client sent the requested information',
            '<p><strong>' . loan_notify_e($loan['_client_name']) . '</strong> answered the information request on loan #' . $loanId . '.</p>'
                . loan_notify_note('Information requested', trim((string)($loan['info_request_details'] ?? '')))
                . loan_notify_note('Client reply', $note)
                . loan_notify_table($rows),
            'Open the loan',
            loan_notify_admin_url('view_loan.php?id=' . $loanId . '&tab=documents')
        );
        $sent = [];
        foreach ($recipients as $person) {
            if (isset($sent[$person['email']])) {
                continue;
            }
            $sent[$person['email']] = true;
            loan_notify_send($person['email'], "Loan #{$loanId}: client sent the requested information", $html);
        }
    });
}

<?php
declare(strict_types=1);

/*
 * Admins (role 1) review top-up requests (loan_topup_requests): approve (the
 * accountant then pays it out), reject with a reason, or ask a loan officer
 * to gather more information. Used by admin/review_topup_action.php and the
 * app (backoffice_api.php).
 */

require_once dirname(__DIR__) . '/admin/loan_audit.php';
require_once dirname(__DIR__) . '/php/mail-function.php';
require_once __DIR__ . '/loan_notifications.php';
require_once __DIR__ . '/loan_workflow.php';

const TOPUP_REVIEWABLE_STATUSES = ['PENDING', 'INFO_PROVIDED'];

/**
 * Approve one top-up: set APPROVED, log it and email the client. Returns
 * false when the request was no longer awaiting review (or the update failed),
 * so nothing else is done for it.
 */
function approveTopupRequest(mysqli $conn, array $topup, int $actorId, int $role, string $comments): bool
{
    $topupId = (int)$topup['id'];
    $loanId = (int)$topup['loan_id'];
    $oldStatus = (string)($topup['status'] ?? '');
    $newStatus = 'APPROVED';

    try {
        $stmt = $conn->prepare("
            UPDATE loan_topup_requests
            SET status = ?, updated_at = NOW()
            WHERE id = ? AND status IN ('PENDING', 'INFO_PROVIDED')
        ");
        $stmt->bind_param("si", $newStatus, $topupId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
    } catch (Throwable $e) {
        error_log("approveTopupRequest #{$topupId}: " . $e->getMessage());
        return false;
    }
    if (!$changed) {
        return false;
    }

    logTopupAudit($conn, $loanId, $topupId, $actorId, $role, 'topup_approved',
        $comments !== '' ? $comments : null, null, $oldStatus, $newStatus);

    // Accountants send the money: always emailed, after the response.
    loan_notify_topup_approved($conn, $topupId, $loanId, (float)$topup['amount'], $comments);

    try {
        $borrower = loan_borrower($conn, $topup);
        $clientName = $borrower['name'];
        $clientEmail = $borrower['email'];
        $topupAmount = number_format((float)$topup['amount'], 2);

        if (!empty($clientEmail)) {
            $subject = "Your Loan Top-Up Has Been Approved - Nsimbi Impact";
            $body = "
                <h3>Dear " . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . ",</h3>
                <p>Your request to top up loan #{$loanId} by <strong>UGX {$topupAmount}</strong> has been <strong>APPROVED</strong>.</p>
                <p>Our accounts team will now process disbursement of the additional funds.</p>
                " . ($comments !== '' ? "<p><strong>Reviewer Notes:</strong> " . htmlspecialchars($comments, ENT_QUOTES, 'UTF-8') . "</p>" : "") . "
                <p>Best regards,<br>Nsimbi Impact Team</p>
            ";
            sendEmail($clientEmail, $subject, $body, strip_tags($body));
        }
    } catch (Throwable $e) {
        // The approval stands even if the email can't be sent.
        error_log("approveTopupRequest #{$topupId} email: " . $e->getMessage());
    }

    return true;
}

/**
 * Reject one top-up: set REJECTED with the reason, log it, tell the
 * assigned officer and email the client. Returns false when the request was
 * no longer awaiting review (or the update failed).
 */
function rejectTopupRequest(mysqli $conn, array $topup, int $actorId, int $role, string $reason, string $comments): bool
{
    $topupId = (int)$topup['id'];
    $loanId = (int)$topup['loan_id'];
    $oldStatus = (string)($topup['status'] ?? '');
    $newStatus = 'REJECTED';

    try {
        $stmt = $conn->prepare("
            UPDATE loan_topup_requests
            SET status = ?, rejection_reason = ?, updated_at = NOW()
            WHERE id = ? AND status IN ('PENDING', 'INFO_PROVIDED')
        ");
        $stmt->bind_param("ssi", $newStatus, $reason, $topupId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
    } catch (Throwable $e) {
        error_log("rejectTopupRequest #{$topupId}: " . $e->getMessage());
        return false;
    }
    if (!$changed) {
        return false;
    }

    logTopupAudit($conn, $loanId, $topupId, $actorId, $role, 'topup_rejected',
        $comments !== '' ? $comments : null, $reason, $oldStatus, $newStatus);

    try {
        $assignedOfficer = (int)($topup['assigned_officer_id'] ?? 0);
        if ($assignedOfficer > 0) {
            notifyUser($conn, $assignedOfficer, $loanId, 'topup_rejected',
                "The top-up request you were assisting with (loan #{$loanId}) was rejected. Reason: {$reason}");
        }

        $borrower = loan_borrower($conn, $topup);
        $clientName = $borrower['name'];
        $clientEmail = $borrower['email'];
        $topupAmount = number_format((float)$topup['amount'], 2);

        if (!empty($clientEmail)) {
            $subject = "Your Loan Top-Up Request Was Rejected - Nsimbi Impact";
            $body = "
                <h3>Dear " . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . ",</h3>
                <p>We regret to inform you that your request to top up loan #{$loanId} by <strong>UGX {$topupAmount}</strong> has been <strong>REJECTED</strong>.</p>
                <p><strong>Reason:</strong> " . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . "</p>
                <p>Please contact support for more information.</p>
                <p>Best regards,<br>Nsimbi Impact Team</p>
            ";
            sendEmail($clientEmail, $subject, $body, strip_tags($body));
        }
    } catch (Throwable $e) {
        // The rejection stands even if a notification can't be sent.
        error_log("rejectTopupRequest #{$topupId} notify: " . $e->getMessage());
    }

    return true;
}

/**
 * Ask a loan officer to gather more information for one top-up.
 *
 * @throws DomainException with a message for the admin
 */
function topupRequestInfo(mysqli $conn, array $topup, int $actorId, int $role, int $officerId, string $infoDetails, string $comments): void
{
    if ($infoDetails === '') {
        throw new DomainException('Please describe what additional information is required');
    }
    if ($officerId <= 0) {
        throw new DomainException('Please assign this request to a loan officer');
    }
    $stmt = $conn->prepare('SELECT id, fname, lname, email FROM user WHERE id = ? AND role = 2 LIMIT 1');
    $stmt->bind_param('i', $officerId);
    $stmt->execute();
    $officer = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$officer) {
        throw new DomainException('Selected loan officer was not found');
    }

    $topupId = (int)$topup['id'];
    $loanId = (int)$topup['loan_id'];
    $currentStatus = (string)($topup['status'] ?? '');
    $newStatus = 'INFO_REQUESTED';

    $stmt = $conn->prepare("
        UPDATE loan_topup_requests
        SET status = ?, assigned_officer_id = ?, info_request_details = ?, officer_response = NULL, updated_at = NOW()
        WHERE id = ? AND status IN ('PENDING', 'INFO_PROVIDED')
    ");
    $stmt->bind_param('sisi', $newStatus, $officerId, $infoDetails, $topupId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Error requesting more information');
    }
    $changed = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$changed) {
        throw new DomainException('This top-up request is not currently awaiting reviewer action');
    }

    logTopupAudit($conn, $loanId, $topupId, $actorId, $role, 'topup_info_requested',
        $comments !== '' ? $comments : null, null, $currentStatus, $newStatus);

    // The request stands even if a notice or email can't be sent.
    try {
        $borrower = loan_borrower($conn, $topup);
        $clientName = $borrower['name'];
        $topupAmount = number_format((float)$topup['amount'], 2);
        notifyUser($conn, $officerId, $loanId, 'topup_info_requested',
            "You've been asked to gather more information for a top-up on loan #{$loanId} ({$clientName}): {$infoDetails}");
    } catch (Throwable $e) {
        error_log("topupRequestInfo #{$topupId} notice: " . $e->getMessage());
        $clientName = $clientName ?? 'the client';
        $topupAmount = number_format((float)$topup['amount'], 2);
    }

    if (!empty($officer['email'])) {
        $subject = "Action Needed: Loan #{$loanId} Top-Up Requires More Information";
        $body = "
            <h3>Dear " . htmlspecialchars(trim($officer['fname'] . ' ' . $officer['lname']), ENT_QUOTES, 'UTF-8') . ",</h3>
            <p>A reviewer has requested more information for a top-up request.</p>
            <p><strong>Client:</strong> " . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Loan:</strong> #{$loanId}</p>
            <p><strong>Top-Up Amount:</strong> UGX {$topupAmount}</p>
            <p><strong>Information Requested:</strong> " . htmlspecialchars($infoDetails, ENT_QUOTES, 'UTF-8') . "</p>
            " . ($comments !== '' ? "<p><strong>Reviewer Notes:</strong> " . htmlspecialchars($comments, ENT_QUOTES, 'UTF-8') . "</p>" : "") . "
            <p>Please log in to respond and mark this request as complete once resolved.</p>
        ";
        try {
            sendEmail($officer['email'], $subject, $body, strip_tags($body));
        } catch (Throwable $e) {
            error_log("topupRequestInfo #{$topupId} email: " . $e->getMessage());
        }
    }
}

/**
 * One review decision on one top-up: approve, reject or request_info.
 *
 * @throws DomainException with a message for the admin
 * @return string what was done
 */
function topup_review_apply(mysqli $conn, int $actorId, int $role, int $topupId, string $action, array $in): string
{
    if ($role !== 1 || $actorId <= 0) {
        throw new DomainException('Not Authorized for this Action');
    }
    if (!in_array($action, ['approve', 'reject', 'request_info'], true)) {
        throw new DomainException('Invalid action');
    }
    $stmt = $conn->prepare('SELECT * FROM loan_topup_requests WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $topupId);
    $stmt->execute();
    $topup = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$topup) {
        throw new DomainException('Top-up request not found');
    }
    if (!in_array((string)($topup['status'] ?? ''), TOPUP_REVIEWABLE_STATUSES, true)) {
        throw new DomainException('This top-up request is not currently awaiting reviewer action');
    }
    $comments = trim((string)($in['comments'] ?? ''));

    if ($action === 'approve') {
        if (!approveTopupRequest($conn, $topup, $actorId, $role, $comments)) {
            throw new DomainException('This top-up request could not be approved. It may have just been reviewed.');
        }
        return 'Top-up request approved and sent to accounts for disbursement';
    }
    if ($action === 'reject') {
        $reason = trim((string)($in['reason'] ?? ''));
        if ($reason === '') {
            throw new DomainException('A reason for rejection is required');
        }
        if (!rejectTopupRequest($conn, $topup, $actorId, $role, $reason, $comments)) {
            throw new DomainException('This top-up request could not be rejected. It may have just been reviewed.');
        }
        return 'Top-up request rejected';
    }
    topupRequestInfo($conn, $topup, $actorId, $role, (int)($in['officer_id'] ?? 0), trim((string)($in['info_details'] ?? '')), $comments);
    return 'Request for more information sent to the loan officer';
}

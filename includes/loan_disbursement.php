<?php
declare(strict_types=1);

/*
 * Recording that money was paid out: an approved loan (APPROVED ->
 * OUTSTANDING, the repayment period starts now) or an approved top-up (merged
 * into its outstanding loan). Used by admin/disbursement_action.php,
 * admin/disbursement_topup_action.php and the app (backoffice_api.php).
 * Who may disburse: role_can_disburse() in includes/roles.php; callers check.
 */

require_once dirname(__DIR__) . '/admin/loan_audit.php';
require_once dirname(__DIR__) . '/php/mail-function.php';
require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/loan_products.php';
require_once __DIR__ . '/payout_date.php';
require_once __DIR__ . '/loan_financing.php';
require_once __DIR__ . '/loan_notifications.php';
require_once __DIR__ . '/notification_preferences.php';

const DISBURSEMENT_METHODS = ['cash' => 'Cash', 'bank_transfer' => 'Bank Transfer', 'mobile_money' => 'Mobile Money'];

/** What the borrower receives: the loan amount less the processing fee. */
function loan_net_payout(array $loan): float
{
    if (($loan['net_disbursement'] ?? null) !== null) {
        return (float)$loan['net_disbursement'];
    }
    $fee = ($loan['processing_fee'] ?? null) !== null ? (float)$loan['processing_fee'] : 0.0;
    return max(0.0, (float)($loan['amount'] ?? 0) - $fee);
}

/**
 * Record the payout of an approved loan. $fromYo: called by includes/yo_payments.php
 * once Yo! Payments confirmed the payout; otherwise a payout Yo is still
 * handling blocks recording it by hand. $paidOn (Y-m-d): the day the money was
 * sent, '' for now; the loan period starts then. $enteredLate: payout_date_check().
 *
 * @throws DomainException with a message for staff
 * @return array{loan_id: int, net_payout: float, due_date: string, reference: string}
 */
function loan_disburse(mysqli $conn, int $loanId, int $actorId, int $role, string $method, string $reference, string $notes, bool $fromYo = false, string $paidOn = '', bool $enteredLate = false): array
{
    loan_offers_ensure_schema($conn);
    $method = trim($method);
    $reference = trim($reference);
    $notes = trim($notes);
    if ($loanId <= 0) {
        throw new DomainException('Invalid Loan ID');
    }
    if ($actorId <= 0) {
        throw new DomainException('Your session is missing a user id. Please log in again.');
    }
    if (!isset(DISBURSEMENT_METHODS[$method])) {
        throw new DomainException('Please select a valid disbursement method');
    }

    $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$loan) {
        throw new DomainException('Loan not found');
    }
    if (($loan['status'] ?? '') !== 'APPROVED') {
        throw new DomainException('This loan is not awaiting disbursement');
    }
    if (!$fromYo) {
        require_once __DIR__ . '/yo_payments.php';
        if (yo_active_payout($conn, $loanId)) {
            throw new DomainException('A Yo! Payments payout for this loan is in progress. Check it on Loans > Yo Payments before recording a payout by hand.');
        }
    }

    $loanPeriod = max(1, (int)$loan['loan_period']);
    $amountRaw = (float)$loan['amount'];
    // The processing fee is kept from the payout; repayments stay on the full amount.
    $processingFee = $loan['processing_fee'] !== null ? (float)$loan['processing_fee'] : 0.0;
    $netPayout = loan_net_payout($loan);
    $periodUnit = loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'));

    // The loan term starts when the funds moved: now, or the earlier day given.
    $disbursedAt = $paidOn === '' || $paidOn === payout_today()
        ? new DateTime('now') : DateTime::createFromImmutable(payout_date_check($loan, $paidOn, $enteredLate));
    $dueDate = (clone $disbursedAt)->add(loan_term_interval($loanPeriod, $periodUnit))->format('Y-m-d H:i:s');
    $disbursedAtStr = $disbursedAt->format('Y-m-d H:i:s');
    if ($reference === '') {
        $reference = 'DISB-' . $loanId . '-' . $disbursedAt->format('YmdHis');
    }
    $newStatus = 'OUTSTANDING';

    $stmt = $conn->prepare("
        UPDATE loan
        SET status = ?, due_date = ?, disbursed_at = ?, disbursed_by = ?,
            disbursement_method = ?, disbursement_reference = ?, disbursement_notes = ?
        WHERE id = ? AND status = 'APPROVED'
    ");
    $stmt->bind_param('sssisssi', $newStatus, $dueDate, $disbursedAtStr, $actorId, $method, $reference, $notes, $loanId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Error recording disbursement');
    }
    $recorded = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$recorded) {
        // Someone else recorded it a moment ago: no second audit entry or email.
        throw new DomainException('This loan is not awaiting disbursement');
    }

    $sentOn = $disbursedAt->format('Y-m-d');
    $comment = trim(($sentOn < payout_today() ? "Money sent {$sentOn}. " : '') . $notes);
    logLoanAudit($conn, $loanId, $actorId, $role, 'disbursed', $comment !== '' ? $comment : null, null, 'APPROVED', $newStatus);

    $borrower = loan_borrower($conn, $loan);
    if ($borrower['email'] !== '' && notification_email_allowed($conn, $borrower['user_id'])) {
        $loanAmount = number_format($amountRaw, 2);
        $body = "
            <h3>Dear " . htmlspecialchars($borrower['name'], ENT_QUOTES, 'UTF-8') . ",</h3>
            <p>Your loan of <strong>UGX {$loanAmount}</strong> has been <strong>DISBURSED</strong>.</p>
            " . ($processingFee > 0 ? "<p>Amount sent to you: <strong>UGX " . number_format($netPayout, 2) . "</strong> (after the UGX " . number_format($processingFee, 2) . " processing fee). You repay the full loan amount plus interest.</p>" : "") . "
            <p><strong>Method:</strong> " . DISBURSEMENT_METHODS[$method] . "</p>
            <p><strong>Reference:</strong> " . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Due Date:</strong> {$dueDate}</p>
            <p>Please log in to your account for your disbursement voucher and repayment schedule.</p>
            " . loan_notify_track_html(!empty($loan['organisation_id']) ? 'organisation' : (string)($loan['client_type'] ?? 'customer')) . "
            <p>Best regards,<br>Nsimbi Impact Team</p>
        ";
        sendEmail($borrower['email'], 'Your Loan Has Been Disbursed - Nsimbi Impact', $body, strip_tags($body));
    }

    return ['loan_id' => $loanId, 'net_payout' => $netPayout, 'due_date' => $dueDate, 'reference' => $reference];
}

/**
 * Rate and interest for a top-up: product loans (customers and staff) use the
 * product terms saved on the loan; startups use the startup tiers.
 */
function loan_topup_disburse_pricing(array $loan, string $clientType, float $amount, int $months): array
{
    if ($clientType === 'startup') {
        $rate = startup_loan_rate($months);
        return ['rate' => $rate, 'interest' => round($amount * $rate / 100, 2)];
    }
    return loan_topup_pricing($loan, $amount, $months);
}

/**
 * '' when an approved top-up can be recorded as paid out now, otherwise why
 * not: its loan must still be outstanding and the top-up within the client's
 * loan limit. $loan: the top-up's loan if the caller already has it locked.
 */
function loan_topup_disburse_problem(mysqli $conn, array $topup, ?array $loan = null): string
{
    $clientId = (int)$topup['client_id'];
    if ($loan === null) {
        $loanId = (int)$topup['loan_id'];
        $stmt = $conn->prepare("SELECT * FROM loan WHERE id = ? AND client_id = ? AND status = 'OUTSTANDING' LIMIT 1");
        $stmt->bind_param('ii', $loanId, $clientId);
        $stmt->execute();
        $loan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if (!$loan) {
        return 'No outstanding loan found for this client.';
    }
    // Authoritative loan-limit check, re-verified now in case it changed
    // since the request was first submitted.
    $borrowerType = (string)$topup['client_type'];
    if ($borrowerType === 'customer' || $borrowerType === 'member') {
        if ($borrowerType === 'member') {
            require_once __DIR__ . '/staff_business_loans.php';
            $loanLimit = staff_loan_limit($conn, $clientId, $loan);
        } else {
            $stmt = $conn->prepare('SELECT loan_limit FROM customers WHERE user_id = ? LIMIT 1');
            $stmt->bind_param('i', $clientId);
            $stmt->execute();
            $loanLimit = (float)($stmt->get_result()->fetch_assoc()['loan_limit'] ?? 0);
            $stmt->close();
        }
        if ($loanLimit > 0 && ((float)($loan['loan_balance'] ?? 0) + (float)$topup['amount']) > $loanLimit) {
            return 'Top-up exceeds client loan limit.';
        }
    }
    return '';
}

/**
 * Record the payout of an approved top-up and merge it into its loan.
 * $fromYo, $paidOn and $enteredLate: as for loan_disburse(), but the due date
 * moves on from the loan's own, whatever day the top-up was paid.
 *
 * @throws DomainException with a message for staff
 * @return array{topup_id: int, loan_id: int, new_balance: float, due_date: string}
 */
function loan_topup_disburse(mysqli $conn, int $topupId, int $actorId, int $role, string $method, string $reference, string $notes, bool $fromYo = false, string $paidOn = '', bool $enteredLate = false): array
{
    $method = trim($method);
    $reference = trim($reference);
    $notes = trim($notes);
    if ($topupId <= 0) {
        throw new DomainException('Invalid top-up request ID');
    }
    if ($actorId <= 0) {
        throw new DomainException('Your session is missing a user id. Please log in again.');
    }
    if (!isset(DISBURSEMENT_METHODS[$method])) {
        throw new DomainException('Please select a valid disbursement method');
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT * FROM loan_topup_requests WHERE id = ? AND status = 'APPROVED' LIMIT 1 FOR UPDATE");
        $stmt->bind_param('i', $topupId);
        $stmt->execute();
        $topup = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$topup) {
            throw new DomainException('This top-up is not awaiting disbursement.');
        }
        if (!$fromYo) {
            require_once __DIR__ . '/yo_payments.php';
            if (yo_active_topup_payout($conn, $topupId)) {
                throw new DomainException('A Yo! Payments payout for this top-up is in progress. Check it on Loans > Yo Payments before recording a payout by hand.');
            }
        }

        $loanId     = (int)$topup['loan_id'];
        $clientId   = (int)$topup['client_id'];
        $clientType = (string)$topup['client_type'];
        $newAmount  = (float)$topup['amount'];
        $newPeriod  = (int)$topup['loan_period'];

        $stmt = $conn->prepare("SELECT * FROM loan WHERE id = ? AND client_id = ? AND status = 'OUTSTANDING' LIMIT 1 FOR UPDATE");
        $stmt->bind_param('ii', $loanId, $clientId);
        $stmt->execute();
        $loan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$loan) {
            throw new DomainException('No outstanding loan found for this client.');
        }

        $pricing = loan_topup_disburse_pricing($loan, $clientType, $newAmount, $newPeriod);
        $newRate = $pricing['rate'];
        $newInterest = $pricing['interest'];

        $oldAmount   = (float)($loan['amount'] ?? 0);
        $oldBalance  = (float)($loan['loan_balance'] ?? 0);
        $oldInterest = (float)($loan['interest'] ?? 0);
        $oldPeriod   = (int)($loan['loan_period'] ?? 0);

        $problem = loan_topup_disburse_problem($conn, $topup, $loan);
        if ($problem !== '') {
            throw new DomainException($problem);
        }

        $totalAmount   = $oldAmount + $newAmount;
        $totalInterest = $oldInterest + $newInterest;
        $newBalance    = $oldBalance + $newAmount + $newInterest;
        $totalPeriod   = $oldPeriod + $newPeriod;

        $baseDueDate = !empty($loan['due_date']) ? new DateTime((string)$loan['due_date']) : new DateTime();
        $baseDueDate->modify("+{$newPeriod} months");
        $newDueDate = $baseDueDate->format('Y-m-d H:i:s');
        $paidAt = $paidOn === '' || $paidOn === payout_today()
            ? new DateTimeImmutable('now') : topup_payout_date_check($topup, $loan, $paidOn, $enteredLate);
        $paidAtSql = $paidAt->format('Y-m-d H:i:s');
        if ($reference === '') {
            $reference = 'TOPUP-' . $topupId . '-' . $paidAt->format('YmdHis');
        }

        $stmt = $conn->prepare('
            UPDATE loan
            SET amount = ?, interest_rate = ?, interest = ?, loan_period = ?, due_date = ?, loan_balance = ?,
                outstanding_balance = ?, principal_balance = COALESCE(principal_balance, 0) + ?,
                interest_balance = COALESCE(interest_balance, 0) + ?, updated_at = NOW()
            WHERE id = ?
            LIMIT 1
        ');
        $stmt->bind_param('dddisddddi', $totalAmount, $newRate, $totalInterest, $totalPeriod, $newDueDate, $newBalance,
            $newBalance, $newAmount, $newInterest, $loanId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Top-up merge failed: ' . $stmt->error);
        }
        $stmt->close();

        $newStatus = 'DISBURSED';
        $stmt = $conn->prepare("
            UPDATE loan_topup_requests
            SET status = ?, disbursed_at = ?, disbursed_by = ?, disbursement_method = ?,
                disbursement_reference = ?, disbursement_notes = ?, updated_at = NOW()
            WHERE id = ? AND status = 'APPROVED'
        ");
        $stmt->bind_param('ssisssi', $newStatus, $paidAtSql, $actorId, $method, $reference, $notes, $topupId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not record top-up disbursement: ' . $stmt->error);
        }
        $stmt->close();

        $sentOn = $paidAt->format('Y-m-d');
        $comment = trim(($sentOn < payout_today() ? "Money sent {$sentOn}. " : '') . $notes);
        logTopupAudit($conn, $loanId, $topupId, $actorId, $role, 'topup_disbursed', $comment !== '' ? $comment : null, null, 'APPROVED', $newStatus);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $borrower = loan_borrower($conn, ['client_type' => $loan['client_type'] ?? $clientType] + $loan);
    if ($borrower['email'] !== '' && notification_email_allowed($conn, $borrower['user_id'])) {
        $body = "
            <h3>Dear " . htmlspecialchars($borrower['name'], ENT_QUOTES, 'UTF-8') . ",</h3>
            <p>Your top-up of <strong>UGX " . number_format($newAmount, 2) . "</strong> on loan #{$loanId} has been <strong>DISBURSED</strong>.</p>
            <p><strong>Method:</strong> " . DISBURSEMENT_METHODS[$method] . "</p>
            <p><strong>Reference:</strong> " . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>New Outstanding Balance:</strong> UGX " . number_format($newBalance, 2) . "</p>
            <p><strong>New Due Date:</strong> {$newDueDate}</p>
            <p>Best regards,<br>Nsimbi Impact Team</p>
        ";
        sendEmail($borrower['email'], 'Your Loan Top-Up Has Been Disbursed - Nsimbi Impact', $body, strip_tags($body));
    }

    return ['topup_id' => $topupId, 'loan_id' => $loanId, 'new_balance' => $newBalance, 'due_date' => $newDueDate];
}

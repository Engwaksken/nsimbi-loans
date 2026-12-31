<?php
declare(strict_types=1);

/*
 * The date a loan was given out (loan.disbursed_at): checking one typed by
 * staff, and correcting a wrong one from the Disbursement page. Who may do it:
 * role_can_disburse() in includes/roles.php; callers check.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/loan_balances.php';
require_once dirname(__DIR__) . '/admin/loan_audit.php';

/** Loans whose payout date can be corrected. */
const PAYOUT_DATE_STATUSES = ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'DEFAULTED', 'CLEARED', 'PAID', 'COMPLETED'];

function payout_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
}

/**
 * Checks a payout date (Y-m-d). $enteredLate: staff confirmed the loan was
 * entered in the system after it was paid out, so the date may be earlier than
 * the request date. $what names it in messages: loan or top-up.
 *
 * @throws DomainException with a message for staff
 */
function payout_date_check(array $loan, string $date, bool $enteredLate, string $what = 'loan'): DateTimeImmutable
{
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$day || $day->format('Y-m-d') !== $date || $date < '2000-01-01') {
        throw new DomainException('Enter the date the money was sent.');
    }
    if ($date > payout_today()) {
        throw new DomainException('The payout date cannot be in the future.');
    }
    $applied = substr((string)($loan['datetime'] ?? ''), 0, 10);
    if (!$enteredLate && $applied > '0000-00-00' && $date < $applied) {
        throw new DomainException("The payout date is before the {$what} was requested (" . $applied
            . "). If the {$what} was entered here after it was paid out, tick that box and save again.");
    }
    return $day;
}

/**
 * Corrects the payout date of a loan already paid out. The balance stays as it
 * is. $moveDue (admins only, as for every due date) also sets the due date to
 * the new date plus the loan period. $was: the date the form opened with.
 *
 * @throws DomainException with a message for staff
 * @return string the due date (Y-m-d) after the change, '' when there is none
 */
function payout_date_correct(mysqli $conn, int $loanId, int $actorId, int $role, string $date, string $was, string $reason, bool $enteredLate, bool $moveDue): string
{
    $reason = mb_substr(trim($reason), 0, 500);
    if (mb_strlen($reason) < 5) {
        throw new DomainException('Please give a reason.');
    }
    if ($moveDue && $role !== 1) {
        throw new DomainException('Only administrators can change the due date.');
    }
    $conn->begin_transaction();
    try {
        $loan = $conn->query("SELECT * FROM loan WHERE id = {$loanId} FOR UPDATE")->fetch_assoc();
        $status = strtoupper(trim((string)($loan['status'] ?? '')));
        if (!$loan || empty($loan['disbursed_at']) || !in_array($status, PAYOUT_DATE_STATUSES, true)) {
            throw new DomainException('This loan has no recorded payout to correct.');
        }
        $old = substr((string)$loan['disbursed_at'], 0, 10);
        if ($old !== $was) {
            throw new DomainException('This payout changed while you had it open. Reload the page and try again.');
        }
        $day = payout_date_check($loan, $date, $enteredLate);
        if ($date > $old) {
            $first = (string)$conn->query("SELECT DATE(MIN(datetime)) FROM payments WHERE loan_id = {$loanId} AND datetime > '1000-01-01' AND "
                . payment_counted_sql())->fetch_row()[0];
            if ($first !== '' && $date > $first) {
                throw new DomainException('A repayment was received on ' . date('j M Y', strtotime($first)) . ', so the loan cannot have been paid out after that.');
            }
        }

        $oldDue = substr((string)($loan['due_date'] ?? ''), 0, 10);
        $newDue = $oldDue;
        $newStatus = $status;
        if ($moveDue) {
            if (in_array($status, ['CLEARED', 'PAID', 'COMPLETED'], true)) {
                throw new DomainException('This loan is cleared, so its due date stays as it is.');
            }
            $newDue = $day->add(loan_term_interval((int)($loan['loan_period'] ?? 1), (string)($loan['loan_period_unit'] ?? 'month')))->format('Y-m-d');
            if ($newDue !== $oldDue) {
                $newStatus = $newDue < payout_today() ? 'OVERDUE' : 'OUTSTANDING';
            }
        }
        if ($date === $old && $newDue === $oldDue) {
            throw new DomainException('Nothing was changed.');
        }
        $at = $date === $old ? (string)$loan['disbursed_at'] : $date . ' 00:00:00';
        $dueAt = $newDue === $oldDue ? $loan['due_date'] : $newDue;
        $stmt = $conn->prepare('UPDATE loan SET disbursed_at = ?, due_date = ?, status = ? WHERE id = ?');
        $savedStatus = $newStatus === $status ? (string)$loan['status'] : $newStatus;
        $stmt->bind_param('sssi', $at, $dueAt, $savedStatus, $loanId);
        $stmt->execute();
        $stmt->close();
        $what = "Payout date {$old} to {$date}" . ($newDue !== $oldDue ? ', due date ' . ($oldDue ?: 'none') . " to {$newDue}" : '');
        if (!logLoanAudit($conn, $loanId, $actorId, $role, 'payout_date_corrected', $what, $reason, $status, $newStatus)) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $newDue;
}

/**
 * Checks a top-up's payout date: as payout_date_check(), and not before its
 * loan ($loan needs disbursed_at) was paid out.
 *
 * @throws DomainException with a message for staff
 */
function topup_payout_date_check(array $topup, array $loan, string $date, bool $enteredLate): DateTimeImmutable
{
    $day = payout_date_check(['datetime' => $topup['created_at'] ?? null], $date, $enteredLate, 'top-up');
    $loanPaid = substr((string)($loan['disbursed_at'] ?? ''), 0, 10);
    if ($loanPaid > '0000-00-00' && $date < $loanPaid) {
        throw new DomainException('The loan itself was paid out on ' . date('j M Y', strtotime($loanPaid))
            . ', so its top-up cannot be earlier. If that date is wrong, correct the loan first.');
    }
    return $day;
}

/**
 * Corrects the payout date of a top-up already paid out. Only that date
 * changes: a top-up extends the loan from its due date, whenever it was paid.
 * $was: the date the form opened with.
 *
 * @throws DomainException with a message for staff
 * @return int the loan it belongs to
 */
function topup_payout_date_correct(mysqli $conn, int $topupId, int $actorId, int $role, string $date, string $was, string $reason, bool $enteredLate): int
{
    $reason = mb_substr(trim($reason), 0, 500);
    if (mb_strlen($reason) < 5) {
        throw new DomainException('Please give a reason.');
    }
    $conn->begin_transaction();
    try {
        $topup = $conn->query("SELECT * FROM loan_topup_requests WHERE id = {$topupId} FOR UPDATE")->fetch_assoc();
        if (!$topup || empty($topup['disbursed_at']) || strtoupper(trim((string)$topup['status'])) !== 'DISBURSED') {
            throw new DomainException('This top-up has no recorded payout to correct.');
        }
        $old = substr((string)$topup['disbursed_at'], 0, 10);
        if ($old !== $was) {
            throw new DomainException('This payout changed while you had it open. Reload the page and try again.');
        }
        $loanId = (int)$topup['loan_id'];
        topup_payout_date_check($topup, $conn->query("SELECT disbursed_at FROM loan WHERE id = {$loanId}")->fetch_assoc() ?? [], $date, $enteredLate);
        if ($date === $old) {
            throw new DomainException('Nothing was changed.');
        }
        $at = $date . ' 00:00:00';
        $stmt = $conn->prepare('UPDATE loan_topup_requests SET disbursed_at = ? WHERE id = ?');
        $stmt->bind_param('si', $at, $topupId);
        $stmt->execute();
        $stmt->close();
        $status = (string)$topup['status'];
        if (!logTopupAudit($conn, $loanId, $topupId, $actorId, $role, 'topup_payout_date_corrected', "Top-up payout date {$old} to {$date}", $reason, $status, $status)) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $loanId;
}

<?php
declare(strict_types=1);

/*
 * Admins (role 1) edit a loan that has been paid out, and delete any loan that
 * is not cleared, from the Outstanding, Overdue and Pending pages. Loans not
 * paid out yet are edited with includes/loan_edit.php, which prices them again.
 *
 * Edit: the balance moves by the same amount as the total owed, so everything
 * already repaid still counts. Delete keeps the loan and its payments in the
 * database with status DELETED, which every total leaves out.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_balances.php';
require_once __DIR__ . '/loan_offers.php';
require_once dirname(__DIR__) . '/admin/loan_audit.php';

const LOAN_MANAGE_RUNNING = ['OUTSTANDING', 'OVERDUE', 'ACTIVE', 'DEFAULTED'];
const LOAN_MANAGE_DELETABLE = ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'APPROVED', ...LOAN_MANAGE_RUNNING];

/** Late penalties charged on the loan. */
function loan_manage_penalties(array $loan): float
{
    return (int)($loan['penalty_periods_charged'] ?? 0) > 0 ? max(0.0, (float)($loan['sur_charge'] ?? 0)) : 0.0;
}

/** The loan row, locked. Checks who is asking, the reason and the status. */
function loan_manage_lock(mysqli $conn, int $loanId, array $statuses, string $refusal): array
{
    $loan = $conn->query('SELECT * FROM loan WHERE id = ' . $loanId . ' FOR UPDATE')->fetch_assoc();
    if (!$loan) {
        throw new DomainException('Loan not found.');
    }
    if (!in_array(strtoupper(trim((string)$loan['status'])), $statuses, true)) {
        throw new DomainException($refusal);
    }
    return $loan;
}

function loan_manage_check(int $actorId, int $role, string $reason): string
{
    if ($role !== 1 || $actorId <= 0) {
        throw new DomainException('Only administrators can edit or delete loans.');
    }
    $reason = mb_substr(trim($reason), 0, 500);
    if (mb_strlen($reason) < 5) {
        throw new DomainException('Please give a reason.');
    }
    return $reason;
}

/** Tells the borrower (their sign-in account) when there is one. Never fails the change. */
function loan_manage_notify(mysqli $conn, array $loan, string $event, string $title, string $body): void
{
    try {
        loan_notify_client($conn, loan_borrower($conn, $loan)['user_id'], (int)$loan['id'], $event, $title . ' - Nsimbi Impact', $body);
    } catch (Throwable $e) {
        error_log("Loan {$event} notice failed: " . $e->getMessage());
    }
}

/**
 * Corrects a loan that is being repaid.
 *
 * $in: amount, interest, penalties (floats), due_date (Y-m-d), and was: the
 * 'amount|interest|penalties|due date' the form opened with (loan_manage_was()),
 * so a top-up or penalty added meanwhile is not overwritten.
 *
 * @throws DomainException with a message for the admin
 * @return array{balance: float, status: string}
 */
function loan_manage_edit(mysqli $conn, int $loanId, int $actorId, int $role, array $in, string $reason, bool $notify): array
{
    $reason = loan_manage_check($actorId, $role, $reason);
    $amount = round((float)$in['amount'], 2);
    $interest = round((float)$in['interest'], 2);
    $due = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$in['due_date']);
    if ($amount < 1000 || $amount > 1000000000) {
        throw new DomainException('Enter a loan amount of at least UGX 1,000.');
    }
    if ($interest < 0 || $interest > $amount * 5) {
        throw new DomainException('Check the interest amount.');
    }
    if (!$due || $due->format('Y-m-d') !== $in['due_date'] || $due->format('Y') < 2000 || $due->format('Y') > 2100) {
        throw new DomainException('Enter a valid due date.');
    }
    loan_offers_ensure_schema($conn);

    $conn->begin_transaction();
    try {
        $loan = loan_manage_lock($conn, $loanId, LOAN_MANAGE_RUNNING, 'Only loans being repaid can be edited here.');
        if (!hash_equals(loan_manage_was($loan), (string)$in['was'])) {
            throw new DomainException('This loan changed while you had it open. Reload the page and try again.');
        }
        if ($loan['loan_balance'] === null) {
            throw new DomainException('This loan has no balance recorded, so it cannot be edited here.');
        }
        $status = strtoupper(trim((string)$loan['status']));
        $oldPenalties = loan_manage_penalties($loan);
        $penalties = round((float)$in['penalties'], 2);
        if ($penalties < 0 || $penalties > $oldPenalties) {
            throw new DomainException('Late penalties can only be lowered. The system adds them.');
        }
        $oldBalance = (float)$loan['loan_balance'];
        $oldTotal = (float)$loan['amount'] + (float)($loan['interest'] ?? 0) + $oldPenalties;
        $balance = round($oldBalance + $amount + $interest + $penalties - $oldTotal, 2);
        if ($balance < LOAN_PAID_BELOW) {
            throw new DomainException('The borrower has already paid ' . loan_money(max(0.0, $oldTotal - $oldBalance))
                . ', so the new total must be more than that.');
        }

        // Payments cover interest, then principal, then penalties.
        $rest = $balance - min($penalties, $balance);
        $interestLeft = round(min($rest, max(0.0, $interest - max(0.0, $amount + $interest - $rest))), 2);
        $principalLeft = round($rest - $interestLeft, 2);

        $today = date('Y-m-d');
        $newDue = $due->format('Y-m-d');
        $oldDue = substr((string)($loan['due_date'] ?? ''), 0, 10);
        $newStatus = $status;
        if ($newDue !== $oldDue) {
            $newStatus = $newDue < $today ? 'OVERDUE' : 'OUTSTANDING';
        }

        $columns = [
            'amount' => ['d', $amount], 'interest' => ['d', $interest], 'due_date' => ['s', $newDue === $oldDue ? $loan['due_date'] : $newDue],
            'loan_balance' => ['d', $balance], 'outstanding_balance' => ['d', $balance],
            'interest_balance' => ['d', $interestLeft], 'principal_balance' => ['d', $principalLeft], 'status' => ['s', $newStatus],
        ];
        if ($oldPenalties > 0) {
            $columns['sur_charge'] = ['d', $penalties];
            // Not late any more and nothing left charged: penalties start afresh.
            if ($penalties <= 0 && $newDue >= $today) {
                $columns['penalty_periods_charged'] = ['i', 0];
            }
        }
        if ((int)($loan['installment_count'] ?? 0) > 0) {
            $columns['installment_amount'] = ['d', round(($amount + $interest) / (int)$loan['installment_count'], 2)];
        }
        $stmt = $conn->prepare('UPDATE loan SET ' . implode(', ', array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns))) . ', updated_at = NOW() WHERE id = ' . $loanId);
        $stmt->bind_param(implode('', array_column($columns, 0)), ...array_column($columns, 1));
        $stmt->execute();
        $stmt->close();

        $changes = [];
        foreach (['Amount' => [(float)$loan['amount'], $amount], 'interest' => [(float)($loan['interest'] ?? 0), $interest],
                  'late penalties' => [$oldPenalties, $penalties]] as $label => [$from, $to]) {
            if (abs($from - $to) >= 0.01) {
                $changes[] = $label . ' ' . loan_money($from) . ' to ' . loan_money($to);
            }
        }
        if ($newDue !== $oldDue) {
            $changes[] = 'due date ' . ($oldDue ?: 'none') . ' to ' . $newDue;
        }
        if (!$changes) {
            throw new DomainException('Nothing was changed.');
        }
        $what = ucfirst(implode(', ', $changes));
        if (!logLoanAudit($conn, $loanId, $actorId, $role, 'loan_edited',
            "Edited by admin: {$what}. Balance " . loan_money($oldBalance) . ' to ' . loan_money($balance), $reason, $status, $newStatus)) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    if ($notify) {
        loan_manage_notify($conn, $loan, 'loan_edited', 'Your loan was updated', "Your loan #{$loanId} was updated. {$what}. Your balance is now "
            . loan_money($balance) . ', due on ' . $due->format('j F Y') . '. Please contact us if you have a question.');
    }
    return ['balance' => $balance, 'status' => $newStatus];
}

/** What the edit form opened with; see loan_manage_edit(). */
function loan_manage_was(array $loan): string
{
    return sprintf('%.2f|%.2f|%.2f|%s', (float)($loan['amount'] ?? 0), (float)($loan['interest'] ?? 0), loan_manage_penalties($loan), substr((string)($loan['due_date'] ?? ''), 0, 10));
}

/**
 * Deletes a loan: status DELETED, everything else kept.
 *
 * @throws DomainException with a message for the admin
 */
function loan_manage_delete(mysqli $conn, int $loanId, int $actorId, int $role, string $reason, bool $notify): void
{
    $reason = loan_manage_check($actorId, $role, $reason);
    require_once __DIR__ . '/yo_payments.php';
    loan_offers_ensure_schema($conn); // also widens an ENUM loan.status
    yo_ensure_schema($conn);
    $hasTopups = $conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0;

    $conn->begin_transaction();
    try {
        $loan = loan_manage_lock($conn, $loanId, LOAN_MANAGE_DELETABLE, 'This loan cannot be deleted: it is cleared, closed or already deleted.');
        $status = strtoupper(trim((string)$loan['status']));
        // Finishing one of these later would bring the deleted loan back to life or send money on it.
        if ($conn->query("SELECT 1 FROM payments WHERE loan_id = {$loanId} AND UPPER(TRIM(status)) = 'PENDING' LIMIT 1")->num_rows > 0) {
            throw new DomainException('A payment slip on this loan is waiting for review. Approve or reject it under Loans > Payment Slips first.');
        }
        if ($hasTopups && $conn->query("SELECT 1 FROM loan_topup_requests WHERE loan_id = {$loanId}
                AND UPPER(TRIM(status)) IN ('PENDING','INFO_REQUESTED','INFO_PROVIDED','APPROVED') LIMIT 1")->num_rows > 0) {
            throw new DomainException('This loan has a top-up in progress. Finish or reject the top-up first.');
        }
        if (yo_active_payout($conn, $loanId)) {
            throw new DomainException('A Yo! Payments payout for this loan is still in progress. Wait for it to finish first.');
        }

        $conn->query("UPDATE loan SET status = 'DELETED', updated_at = NOW() WHERE id = {$loanId}");
        $paid = $conn->query("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM payments WHERE loan_id = {$loanId} AND " . payment_counted_sql())->fetch_row();
        $note = 'Deleted by admin. Balance was ' . loan_money((float)($loan['loan_balance'] ?? 0))
            . ((int)$paid[0] > 0 ? ", {$paid[0]} payment(s) of " . loan_money((float)$paid[1]) . ' kept' : '');
        if (!logLoanAudit($conn, $loanId, $actorId, $role, 'deleted', $note, $reason, $status, 'DELETED')) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    if ($notify) {
        loan_manage_notify($conn, $loan, 'loan_deleted', 'Your loan was removed', "Loan #{$loanId} of " . loan_money((float)$loan['amount'])
            . ' was removed from your account. Please contact us if you have a question.');
    }
}

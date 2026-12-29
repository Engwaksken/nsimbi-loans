<?php
declare(strict_types=1);

/*
 * A loan's balance is stored twice: loan_balance, which every payment is
 * checked against, and outstanding_balance, which the staff portal, the
 * mobile app and some profile pages read. interest_balance and
 * principal_balance say how it is made up (late penalties are in neither).
 * Anything that changes one must change the others: use these helpers.
 *
 * Loans > Balance Check (admin/balance_check.php) lists loans where the two
 * differ. loan_balance is the correct one: until 29 December 2026 several
 * payment and top-up pages updated only that.
 */

require_once __DIR__ . '/loan_workflow.php';

/** A difference under this (UGX) is rounding. */
const LOAN_BALANCE_TOLERANCE = 1;

/**
 * What is left after a payment: interest is paid first, then principal.
 * @return array{balance: float, interest: float, principal: float}
 */
function loan_balances_after_payment(array $loan, float $amount): array
{
    $balance = round(max(0.0, (float)($loan['loan_balance'] ?? 0) - $amount), 2);
    if ($balance <= 0) {
        return ['balance' => 0.0, 'interest' => 0.0, 'principal' => 0.0];
    }
    $interest = max(0.0, (float)($loan['interest_balance'] ?? 0));
    $principal = max(0.0, (float)($loan['principal_balance'] ?? 0));
    $interestPaid = min($interest, $amount);
    return [
        'balance' => $balance,
        'interest' => round($interest - $interestPaid, 2),
        'principal' => round(max(0.0, $principal - ($amount - $interestPaid)), 2),
    ];
}

/** SQL condition: payments that count as money received. Waiting, refused and reversed ones do not. */
function payment_counted_sql(string $status = 'status'): string
{
    return "UPPER(TRIM(COALESCE({$status}, ''))) NOT IN ('PENDING','REJECTED','FAILED','CANCELLED','REVERSED','DECLINED')";
}

function payment_is_counted(?string $status): bool
{
    return !in_array(strtoupper(trim((string)$status)), ['PENDING', 'REJECTED', 'FAILED', 'CANCELLED', 'REVERSED', 'DECLINED'], true);
}

/**
 * Balances once a payment is taken back: the opposite order of a payment, so
 * late penalties first, then principal, then interest.
 * @return array{balance: float, interest: float, principal: float}
 */
function loan_balances_after_reversal(array $loan, float $amount): array
{
    $balance = max(0.0, (float)($loan['loan_balance'] ?? 0));
    $interest = max(0.0, (float)($loan['interest_balance'] ?? 0));
    $principal = max(0.0, (float)($loan['principal_balance'] ?? 0));
    $penalties = (int)($loan['penalty_periods_charged'] ?? 0) > 0 ? max(0.0, (float)($loan['sur_charge'] ?? 0)) : 0.0;
    $penaltyLeft = max(0.0, $balance - $interest - $principal);
    $back = $amount - min($amount, max(0.0, $penalties - $penaltyLeft));
    $toPrincipal = min($back, max(0.0, (float)($loan['amount'] ?? 0) - $principal));
    $toInterest = min($back - $toPrincipal, max(0.0, (float)($loan['interest'] ?? 0) - $interest));
    return [
        'balance' => round($balance + $amount, 2),
        'interest' => round($interest + $toInterest, 2),
        'principal' => round($principal + $toPrincipal, 2),
    ];
}

/** Takes a payment off the loan in every balance column. $loan is the full row, locked by the caller. */
function loan_save_payment(mysqli $conn, array $loan, float $amount, string $status): float
{
    $left = loan_balances_after_payment($loan, $amount);
    loan_write_balances($conn, (int)$loan['id'], $left, $status);
    return $left['balance'];
}

/** Saves every balance column and the status. $left is from loan_balances_after_*(). */
function loan_write_balances(mysqli $conn, int $id, array $left, string $status): void
{
    $stmt = $conn->prepare('
        UPDATE loan
        SET loan_balance = ?, outstanding_balance = ?, interest_balance = ?, principal_balance = ?,
            status = ?, updated_at = NOW()
        WHERE id = ?
    ');
    $stmt->bind_param('ddddsi', $left['balance'], $left['balance'], $left['interest'], $left['principal'], $status, $id);
    $stmt->execute();
    $stmt->close();
}

/** SQL condition: paid-out loans whose two balances differ. An unknown loan_balance (NULL) is left alone. */
function loan_balance_mismatch_sql(string $l = 'l'): string
{
    return loan_disbursed_sql("{$l}.status") . " AND {$l}.loan_balance IS NOT NULL
        AND ABS(COALESCE({$l}.outstanding_balance, 0) - {$l}.loan_balance) >= " . LOAN_BALANCE_TOLERANCE;
}

/**
 * Why a loan cannot be corrected automatically, or ''. A cleared loan with
 * money left on it, or a running loan with none, may have the wrong
 * loan_balance, so someone has to look at its payments first.
 */
function loan_balance_check_problem(array $loan): string
{
    $cleared = in_array(strtoupper(trim((string)$loan['status'])), ['CLEARED', 'PAID', 'COMPLETED'], true);
    $balance = (float)$loan['loan_balance'];
    if ($cleared && $balance >= LOAN_BALANCE_TOLERANCE) {
        return 'Marked cleared but still has a balance';
    }
    if (!$cleared && $balance < LOAN_BALANCE_TOLERANCE) {
        return 'Nothing left to pay but not marked cleared';
    }
    return $balance < 0 ? 'The balance is below zero' : '';
}

/**
 * Sets outstanding_balance to loan_balance and takes what was missed off the
 * interest, then the principal. loan_balance, status and payments stay as
 * they are. Logged in the loan's history.
 *
 * @throws DomainException with a message for the page
 */
function loan_balance_correct(mysqli $conn, int $loanId, int $actorId, int $role): void
{
    require_once dirname(__DIR__) . '/admin/loan_audit.php';
    $conn->begin_transaction();
    try {
        $loan = $conn->query('SELECT l.* FROM loan l WHERE l.id = ' . $loanId . ' AND ' . loan_balance_mismatch_sql('l') . ' FOR UPDATE')->fetch_assoc();
        if (!$loan) {
            throw new DomainException("Loan #{$loanId} is already correct.");
        }
        $problem = loan_balance_check_problem($loan);
        if ($problem !== '') {
            throw new DomainException("Loan #{$loanId}: " . lcfirst($problem) . '. Check its payments first.');
        }
        $balance = (float)$loan['loan_balance'];
        $interest = max(0.0, (float)($loan['interest_balance'] ?? 0));
        $principal = max(0.0, (float)($loan['principal_balance'] ?? 0));
        // Late penalties are part of the balance but not of interest or principal, and are paid last.
        $penalty = (int)($loan['penalty_periods_charged'] ?? 0) > 0 ? min(max(0.0, (float)($loan['sur_charge'] ?? 0)), $balance) : 0.0;
        $extra = max(0.0, $interest + $principal - ($balance - $penalty));
        $fromInterest = min($interest, $extra);
        $interest = round($interest - $fromInterest, 2);
        $principal = round(max(0.0, $principal - ($extra - $fromInterest)), 2);

        $stmt = $conn->prepare('UPDATE loan SET outstanding_balance = ?, interest_balance = ?, principal_balance = ?, updated_at = NOW() WHERE id = ?');
        $stmt->bind_param('dddi', $balance, $interest, $principal, $loanId);
        $stmt->execute();
        $stmt->close();

        $note = 'Balance shown to the borrower corrected from UGX ' . number_format((float)($loan['outstanding_balance'] ?? 0), 2)
            . ' to UGX ' . number_format($balance, 2)
            . ' (interest left ' . number_format((float)($loan['interest_balance'] ?? 0), 2) . ' to ' . number_format($interest, 2)
            . ', principal left ' . number_format((float)($loan['principal_balance'] ?? 0), 2) . ' to ' . number_format($principal, 2) . ')';
        $status = (string)$loan['status'];
        if (!logLoanAudit($conn, $loanId, $actorId, $role, 'balance_corrected', $note, null, $status, $status)) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

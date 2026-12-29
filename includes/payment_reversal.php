<?php
declare(strict_types=1);

/*
 * Reversing a payment that was recorded but never received (or was entered on
 * the wrong loan). The payment stays in the records as REVERSED with who, when
 * and why; its amount goes back on the loan, and a loan it had cleared is
 * opened again. Admins and accountants only (admin/includes/reverse-payment.php).
 * To undo a reversal, record the payment again.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_balances.php';
require_once __DIR__ . '/loan_offers.php';
require_once __DIR__ . '/payment_slips.php';

const PAYMENT_REVERSE_ROLES = [1, 6];

function payment_reversal_ensure_schema(mysqli $conn): void
{
    payment_slips_ensure_schema($conn);
    foreach ([
        'reversed_by'     => 'ADD COLUMN reversed_by INT NULL',
        'reversed_at'     => 'ADD COLUMN reversed_at DATETIME NULL',
        'reversal_reason' => 'ADD COLUMN reversal_reason VARCHAR(500) NULL',
    ] as $column => $ddl) {
        loan_offers_add_column($conn, 'payments', $column, $ddl);
    }
}

function payment_can_reverse(int $role, ?string $status): bool
{
    return in_array($role, PAYMENT_REVERSE_ROLES, true) && strtoupper(trim((string)$status)) === 'SUCCESSFUL';
}

/**
 * @return array{loan_id: int, amount: float, new_balance: float, loan_status: string, reopened: bool}
 * @throws DomainException with a message for staff
 */
function payment_reverse(mysqli $conn, int $paymentId, int $actorId, int $role, string $reason, bool $notify = true): array
{
    if (!in_array($role, PAYMENT_REVERSE_ROLES, true) || $actorId <= 0) {
        throw new DomainException('Only admins and accountants can reverse a payment.');
    }
    $reason = mb_substr(trim($reason), 0, 500);
    if (mb_strlen($reason) < 5) {
        throw new DomainException('Please say why the payment is being reversed.');
    }
    require_once dirname(__DIR__) . '/admin/loan_audit.php';
    payment_reversal_ensure_schema($conn);

    $conn->begin_transaction();
    try {
        // Same lock order as payment_slip_review(): payment, then loan.
        $payment = $conn->query('SELECT * FROM payments WHERE id = ' . $paymentId . ' FOR UPDATE')->fetch_assoc();
        if (!$payment) {
            throw new DomainException('Payment not found.');
        }
        $status = strtoupper(trim((string)$payment['status']));
        if ($status !== 'SUCCESSFUL') {
            throw new DomainException($status === 'REVERSED' ? 'This payment was already reversed.' : 'Only a successful payment can be reversed.');
        }
        $loanId = (int)$payment['loan_id'];
        $loan = $conn->query('SELECT * FROM loan WHERE id = ' . $loanId . ' FOR UPDATE')->fetch_assoc();
        if (!$loan) {
            throw new DomainException('The loan for this payment was not found.');
        }
        $oldStatus = strtoupper(trim((string)$loan['status']));
        if (!loan_is_disbursed($oldStatus)) {
            throw new DomainException('This loan is not being repaid, so its payments cannot be reversed.');
        }
        $amount = round((float)$payment['amount'], 2);
        if ($amount <= 0 || $loan['loan_balance'] === null) {
            throw new DomainException('This payment or loan has no amount to work with. Check the loan by hand.');
        }
        $new = loan_balances_after_reversal($loan, $amount);
        $most = (float)$loan['amount'] + (float)($loan['interest'] ?? 0) + (float)($loan['sur_charge'] ?? 0);
        if ($new['balance'] > $most + LOAN_BALANCE_TOLERANCE) {
            // The payment never lowered the balance, or the balance was changed since.
            throw new DomainException('Reversing this would make the balance ' . loan_money($new['balance']) . ', more than the whole loan of '
                . loan_money($most) . '. Check the loan by hand.');
        }

        $newStatus = $oldStatus;
        $reopened = in_array($oldStatus, ['CLEARED', 'PAID', 'COMPLETED'], true) && $new['balance'] >= LOAN_PAID_BELOW;
        if ($reopened) {
            $due = strtotime((string)($loan['due_date'] ?? ''));
            $newStatus = $due !== false && $due > 0 && date('Y-m-d', $due) < date('Y-m-d') ? 'OVERDUE' : 'OUTSTANDING';
        }
        loan_write_balances($conn, $loanId, $new, $newStatus);

        $stmt = $conn->prepare("UPDATE payments SET status = 'REVERSED', reversed_by = ?, reversed_at = NOW(), reversal_reason = ? WHERE id = ?");
        $stmt->bind_param('isi', $actorId, $reason, $paymentId);
        $stmt->execute();
        $stmt->close();

        $note = "Payment #{$paymentId} of " . loan_money($amount) . ' reversed. Balance ' . loan_money((float)$loan['loan_balance']) . ' to ' . loan_money($new['balance']);
        if (!logLoanAudit($conn, $loanId, $actorId, $role, 'payment_reversed', $note, $reason, $oldStatus, $newStatus)) {
            throw new RuntimeException('The audit entry could not be saved.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    if ($notify) {
        try {
            loan_notify_client($conn, loan_borrower($conn, $loan)['user_id'], $loanId, 'payment_reversed', 'Payment removed - Nsimbi Impact',
                'A payment of ' . loan_money($amount) . " on loan #{$loanId} was removed because we could not confirm it. Your loan balance is now "
                . loan_money($new['balance']) . '. If you made this payment, please send us the payment slip.');
        } catch (Throwable $e) {
            error_log('Payment reversal notice failed: ' . $e->getMessage());
        }
    }
    return ['loan_id' => $loanId, 'amount' => $amount, 'new_balance' => $new['balance'], 'loan_status' => $newStatus, 'reopened' => $reopened];
}

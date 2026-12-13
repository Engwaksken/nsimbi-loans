<?php
declare(strict_types=1);

/*
 * Loans > Payouts to Check (admin/payout_check.php).
 *
 * Before 12 December 2026 approving some loans made them OUTSTANDING at once,
 * so the system cannot tell whether the money was sent. An accountant either
 * records when and how it was paid, or moves the loan back to
 * "Approved - Pending Disbursement".
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/loan_products.php';
require_once dirname(__DIR__) . '/admin/loan_audit.php';

const PAYOUT_METHODS = ['bank_transfer' => 'Bank Transfer', 'mobile_money' => 'Mobile Money', 'cash' => 'Cash'];

/** Payments that did not happen: they say nothing about the loan being paid out. */
const PAYOUT_FAILED_PAYMENTS = "'REJECTED','FAILED','CANCELLED','REVERSED','DECLINED'";

/** SQL condition: the loan is being repaid but no payout was ever recorded. */
function payout_unrecorded_sql(string $l = 'l'): string
{
    return "UPPER(TRIM(COALESCE({$l}.status, ''))) IN ('OUTSTANDING','OVERDUE','ACTIVE','DEFAULTED') AND {$l}.disbursed_at IS NULL";
}

/** SQL condition: money has been received on the loan, or is waiting for review. */
function payout_has_payment_sql(string $l = 'l'): string
{
    return "EXISTS (SELECT 1 FROM payments p WHERE p.loan_id = {$l}.id
        AND UPPER(TRIM(COALESCE(p.status, ''))) NOT IN (" . PAYOUT_FAILED_PAYMENTS . '))';
}

/**
 * SQL condition (with its values) for finding loans by loan number, borrower
 * name, business, email or phone. Phones match however they were written
 * (0772..., +256 772...). Each kind of borrower is looked up only for its own
 * loans, because their ids overlap.
 *
 * @return array{0: string, 1: list<string>}
 */
function payout_search_sql(mysqli $conn, string $search): array
{
    $search = trim($search);
    if ($search === '') {
        return ['1 = 1', []];
    }
    $like = '%' . addcslashes($search, '\\%_') . '%';
    $digits = preg_replace('/\D/', '', $search);
    $phone = strlen($digits) >= 6 && !preg_match('/[^\d\s+().-]/', $search) ? '%' . substr($digits, -9) . '%' : $like;

    $person = loan_person_on($conn);
    $sources = [
        ['user x', "x.id = l.client_id AND {$person}", ["CONCAT_WS(' ', x.fname, x.lname)", 'x.email'], false],
        ['customers x', "x.user_id = l.client_id AND {$person}", ['x.business_name'], true],
        ['members x', "x.user_id = l.client_id AND {$person}", ['x.employer'], true],
        ['startups x', loan_startup_on($conn, 'l', 'x'), ['x.company_name', 'x.ceo_name', 'x.email'], true],
        ['organisations x', 'x.id = l.organisation_id', ['x.company_name', 'x.ceo_name', 'x.email'], true],
    ];
    $any = [];
    $values = [];
    if (preg_match('/^#?(\d{1,9})$/', $search, $m)) {
        $any[] = 'l.id = ?';
        $values[] = $m[1];
    }
    foreach ($sources as [$table, $on, $columns, $hasPhone]) {
        $match = [];
        foreach ($columns as $column) {
            $match[] = "{$column} LIKE ?";
            $values[] = $like;
        }
        if ($hasPhone) {
            $match[] = "REPLACE(REPLACE(x.phone, ' ', ''), '-', '') LIKE ?";
            $values[] = $phone;
        }
        $any[] = "EXISTS (SELECT 1 FROM {$table} WHERE {$on} AND (" . implode(' OR ', $match) . '))';
    }
    return ['(' . implode(' OR ', $any) . ')', $values];
}

/** SQL for the day a loan was approved; the day it was requested when no approval was logged. */
function payout_approved_sql(string $l = 'l'): string
{
    return "DATE(COALESCE((SELECT MAX(a.created_at) FROM loan_audit_trail a WHERE a.loan_id = {$l}.id AND a.action = 'approved'), {$l}.datetime))";
}

function payout_unrecorded_count(mysqli $conn): int
{
    if (!loan_table_has_column($conn, 'loan', 'disbursed_at')) {
        return 0;
    }
    return (int)$conn->query('SELECT COUNT(*) AS c FROM loan l WHERE ' . payout_unrecorded_sql())->fetch_assoc()['c'];
}

/** Locks the loan and checks it still needs an answer. Call inside a transaction. */
function payout_lock_loan(mysqli $conn, int $loanId): array
{
    $stmt = $conn->prepare('SELECT l.* FROM loan l WHERE l.id = ? AND ' . payout_unrecorded_sql() . ' FOR UPDATE');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$loan) {
        throw new DomainException("Loan #{$loanId} no longer needs checking.");
    }
    return $loan;
}

function payout_audit(mysqli $conn, int $loanId, int $actorId, int $role, string $action, string $comments, string $old, string $new): void
{
    if (!logLoanAudit($conn, $loanId, $actorId, $role, $action, $comments, null, $old, $new)) {
        throw new RuntimeException('The audit entry could not be saved.');
    }
}

/**
 * The money was sent: records when and how. Status, balance and due date stay
 * as they are, and the borrower is not emailed.
 */
function payout_confirm(mysqli $conn, int $loanId, int $actorId, int $role, string $date, string $method, string $reference, string $notes): void
{
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$day || $day->format('Y-m-d') !== $date) {
        throw new DomainException('Enter the date the money was sent.');
    }
    if ($date > date('Y-m-d')) {
        throw new DomainException('The payout date cannot be in the future.');
    }
    if (!isset(PAYOUT_METHODS[$method])) {
        throw new DomainException('Choose how the money was sent.');
    }

    $conn->begin_transaction();
    try {
        $loan = payout_lock_loan($conn, $loanId);
        $applied = substr((string)($loan['datetime'] ?? ''), 0, 10);
        if ($applied > '0000-00-00' && $date < $applied) {
            throw new DomainException('The payout date cannot be before the loan was requested (' . $applied . ').');
        }
        $reference = mb_substr($reference !== '' ? $reference : 'DISB-' . $loanId . '-' . $day->format('Ymd'), 0, 60);
        $sentAt = $date . ' 00:00:00';
        $stmt = $conn->prepare('UPDATE loan SET disbursed_at = ?, disbursed_by = ?, disbursement_method = ?,
            disbursement_reference = ?, disbursement_notes = ? WHERE id = ?');
        $stmt->bind_param('sisssi', $sentAt, $actorId, $method, $reference, $notes, $loanId);
        $stmt->execute();
        $stmt->close();
        $status = (string)$loan['status'];
        payout_audit($conn, $loanId, $actorId, $role, 'payout_confirmed',
            'Sent ' . $date . ' by ' . PAYOUT_METHODS[$method] . ', reference ' . $reference . ($notes !== '' ? '. ' . $notes : ''), $status, $status);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * The money was never sent: back to APPROVED so it can be paid out from the
 * Disbursement page. Late penalties charged meanwhile are taken off.
 */
function payout_move_back(mysqli $conn, int $loanId, int $actorId, int $role, string $reason): void
{
    if ($reason === '') {
        throw new DomainException('Say how you know the money was not sent.');
    }
    loan_products_ensure_schema($conn); // before the transaction: it can alter tables
    $hasTopups = $conn->query("SHOW TABLES LIKE 'loan_topup_requests'")->num_rows > 0;

    $conn->begin_transaction();
    try {
        $loan = payout_lock_loan($conn, $loanId);
        $paid = $conn->query("SELECT 1 FROM loan l WHERE l.id = {$loanId} AND " . payout_has_payment_sql())->num_rows > 0;
        if ($paid) {
            throw new DomainException("Loan #{$loanId} has repayments, so it cannot be moved back. Reject them first if they are wrong.");
        }
        if ($hasTopups && $conn->query("SELECT 1 FROM loan_topup_requests WHERE loan_id = {$loanId} AND status = 'DISBURSED'")->num_rows > 0) {
            throw new DomainException("A top-up was paid out on loan #{$loanId}, so it cannot be moved back.");
        }
        $penalty = (int)($loan['penalty_periods_charged'] ?? 0) > 0 ? max(0.0, (float)($loan['sur_charge'] ?? 0)) : 0.0;
        $stmt = $conn->prepare("UPDATE loan SET status = 'APPROVED',
            loan_balance = GREATEST(0, loan_balance - ?), outstanding_balance = GREATEST(0, outstanding_balance - ?),
            sur_charge = GREATEST(0, COALESCE(sur_charge, 0) - ?), penalty_periods_charged = 0, penalty_last_at = NULL
            WHERE id = ?");
        $stmt->bind_param('dddi', $penalty, $penalty, $penalty, $loanId);
        $stmt->execute();
        $stmt->close();
        payout_audit($conn, $loanId, $actorId, $role, 'payout_not_made',
            $reason . ($penalty > 0 ? ' (late penalties of UGX ' . number_format($penalty) . ' removed)' : ''), (string)$loan['status'], 'APPROVED');
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Ids ticked on the page, or the one loan answered in its own row: unique, positive, at most 100. */
function payout_posted_ids(): array
{
    $raw = $_POST['loan_ids'] ?? [$_POST['loan_id'] ?? 0];
    $ids = array_filter(array_map(static fn($v): int => is_scalar($v) ? (int)$v : 0, is_array($raw) ? $raw : []), static fn(int $id): bool => $id > 0);
    return array_slice(array_values(array_unique($ids)), 0, 100);
}

/**
 * Gives the same answer for several loans. Each is saved on its own, so one
 * that is refused does not stop the rest.
 *
 * @param callable(int): void $answer
 * @return array{0: list<int>, 1: array<int, string>} loans saved, and why others were not
 */
function payout_answer_each(array $ids, callable $answer): array
{
    $saved = $refused = [];
    foreach ($ids as $id) {
        try {
            $answer($id);
            $saved[] = $id;
        } catch (DomainException $e) {
            $refused[$id] = $e->getMessage();
        } catch (Throwable $e) {
            error_log("Payout check, loan #{$id}: " . $e->getMessage());
            $refused[$id] = 'It could not be saved. Please try again.';
        }
    }
    return [$saved, $refused];
}

/** "Payout recorded for 3 loans: #1, #2, #5. 1 not saved: #4 - reason" */
function payout_summary(array $saved, array $refused, string $done): string
{
    $parts = [];
    if ($saved) {
        $parts[] = $done . ' ' . (count($saved) === 1 ? 'loan' : count($saved) . ' loans:') . ' #' . implode(', #', $saved) . '.';
    }
    if ($refused) {
        $reasons = array_unique($refused);
        if (count($reasons) === 1 && !$saved) {
            $parts[] = reset($reasons); // the same problem for all, e.g. a wrong date
        } else {
            $lines = [];
            foreach ($refused as $id => $why) {
                $lines[] = "#{$id} - {$why}";
            }
            $parts[] = count($refused) . ' not saved: ' . implode(' ', $lines);
        }
    }
    return implode(' ', $parts);
}

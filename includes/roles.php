<?php
declare(strict_types=1);

/*
 * Who may do which staff job. user.role: 1 admin, 2 loan officer, 6 accountant.
 * Admins may do everything loan officers and accountants do. Esther Kayondo,
 * a loan officer, may also disburse loans, check payouts and record payments on
 * every loan like an accountant.
 */

/** The loan officer who may also disburse and check payouts like an accountant. */
const PAYOUT_CHECKER_OFFICER = 'Esther Kayondo';

/** Accountant work (disbursing, checking payouts): accountants and admins. */
function role_does_accountant_work(int $role): bool
{
    return in_array($role, [1, 6], true);
}

/** Loan officer work (info requests, top-up reviews): loan officers and admins. */
function role_does_officer_work(int $role): bool
{
    return in_array($role, [1, 2], true);
}

/** Disbursing loans and top-ups: accountants, admins and Esther Kayondo. */
function role_can_disburse(mysqli $conn, int $role, int $userId): bool
{
    return role_can_check_payouts($conn, $role, $userId);
}

/**
 * Recording payments on any loan, whoever it is assigned to (other districts
 * included): accountants, admins and Esther Kayondo. Other officers record
 * payments on the loans they may open (officer_may_record_payment()).
 */
function role_records_all_payments(mysqli $conn, int $role, int $userId): bool
{
    return role_can_check_payouts($conn, $role, $userId);
}

/** Payouts to Check: accountants, admins and Esther Kayondo. */
function role_can_check_payouts(mysqli $conn, int $role, int $userId): bool
{
    if (role_does_accountant_work($role)) {
        return true;
    }
    if ($role !== 2 || $userId <= 0) {
        return false;
    }
    static $checkerId = null;
    if ($checkerId === null) {
        try {
            require_once __DIR__ . '/officer_assignment.php';
            $checkerId = officer_find_by_name($conn, PAYOUT_CHECKER_OFFICER);
        } catch (Throwable $e) {
            error_log('Payout checker lookup failed: ' . $e->getMessage());
            $checkerId = 0;
        }
    }
    return $checkerId > 0 && $checkerId === $userId;
}

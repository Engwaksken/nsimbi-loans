<?php
declare(strict_types=1);

/*
 * The date of a repayment that staff record. Staff loans are deducted from the
 * salary by the employer, so the money is often paid some days before it is
 * recorded here. Admins, accountants and Esther Kayondo may give the real date
 * on staff loans; every other repayment is dated when it is recorded.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/roles.php';

/** Is the borrower a staff member (salary or business loan)? As on the loan lists, which join members. */
function payment_loan_is_staff(mysqli $conn, array $loan): bool
{
    $type = strtolower(trim((string)($loan['client_type'] ?? '')));
    if ((int)($loan['organisation_id'] ?? 0) > 0 || in_array($type, ['startup', 'organisation'], true)) {
        return false;
    }
    if ($type === 'member') {
        return true;
    }
    $clientId = (int)($loan['client_id'] ?? 0);
    $stmt = $conn->prepare('SELECT 1 FROM members WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $clientId);
    $stmt->execute();
    $found = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $found;
}

/** May the signed-in user date repayments on staff loans? */
function payment_date_allowed(mysqli $conn): bool
{
    return role_records_all_payments($conn, (int)($_SESSION['role'] ?? 0),
        (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0));
}

/**
 * The date and time to save for a repayment, from the form's payment_date.
 *
 * @throws DomainException with a message for staff
 */
function payment_date_from_form(mysqli $conn, array $loan, mixed $posted): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
    $today = $now->format('Y-m-d');
    $posted = is_string($posted) ? trim($posted) : '';
    if ($posted === '' || $posted === $today) {
        return $now->format('Y-m-d H:i:s');
    }
    if (!payment_date_allowed($conn) || !payment_loan_is_staff($conn, $loan)) {
        throw new DomainException('Only administrators, accountants and Esther Kayondo can choose the payment date, and only on staff loans.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $posted, $now->getTimezone());
    if (!$date || $date->format('Y-m-d') !== $posted) {
        throw new DomainException('Choose a valid payment date.');
    }
    if ($posted > $today) {
        throw new DomainException('The payment date cannot be in the future.');
    }
    $start = strtotime((string)($loan['disbursed_at'] ?? '')) ?: strtotime((string)($loan['datetime'] ?? ''));
    if ($start && $start > 0 && $posted < date('Y-m-d', $start)) {
        throw new DomainException('The payment date cannot be before the loan was given out (' . date('j M Y', $start) . ').');
    }
    return $posted . ' 12:00:00';
}

/** Was this repayment given an earlier date than today? */
function payment_is_backdated(string $paidAt): bool
{
    return substr($paidAt, 0, 10) < (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
}

/** Loan history entry: who recorded a repayment with an earlier date. */
function payment_date_log(mysqli $conn, int $loanId, int $paymentId, float $amount, string $paidAt): void
{
    try {
        if (!function_exists('logLoanAudit')) {
            require_once dirname(__DIR__) . '/admin/loan_audit.php';
        }
        logLoanAudit($conn, $loanId, (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0), (int)($_SESSION['role'] ?? 0),
            'payment_dated', "Payment #{$paymentId} of UGX " . number_format($amount) . ' recorded with payment date ' . date('j M Y', strtotime($paidAt)));
    } catch (Throwable $e) {
        error_log('Payment date log failed: ' . $e->getMessage()); // the payment itself is saved
    }
}

/**
 * The "Date paid" field, or '' when the user may not choose it. Pages listing
 * several kinds of loans pass $hidden and call paymentDateFor(isStaffLoan).
 */
function payment_date_field(mysqli $conn, bool $hidden = false, string $class = 'form-control', string $wrap = 'mb-3'): string
{
    if (!payment_date_allowed($conn)) {
        return $hidden ? '<script>function paymentDateFor() {}</script>' : '';
    }
    $today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
    $html = '<div class="' . $wrap . '" id="paymentDateBox"' . ($hidden ? ' hidden' : '') . '>'
        . '<label class="form-label fw-bold" for="payment_date">Date paid</label>'
        . '<input type="date" name="payment_date" id="payment_date" class="' . $class . '" value="' . $today . '" max="' . $today . '"' . ($hidden ? ' disabled' : ' required') . '>'
        . '<small class="text-muted d-block mt-1">Staff loans: the day the employer deducted the money.</small></div>';
    return $html . ($hidden ? <<<HTML
<script>
/* Show "Date paid" for staff loans only; it starts at today for each loan. */
function paymentDateFor(isStaff) {
    const box = document.getElementById('paymentDateBox'), input = document.getElementById('payment_date');
    box.hidden = !isStaff;
    input.disabled = !isStaff;
    input.required = isStaff;
    input.value = '{$today}';
}
</script>
HTML : '');
}

<?php
declare(strict_types=1);

/*
 * Repayment monitoring: what each paid-out loan owes and by when, who is late,
 * and how a client has paid in the past.
 *
 * A loan is split into the same installments as its repayment schedule page
 * (product frequency, otherwise weekly for week terms and monthly for the
 * rest). Each installment is an equal share of everything to be repaid, and it
 * is paid once the payments so far add up to it. Everything is worked out from
 * the loan, its payments and its top-ups when asked, so it covers old loans
 * and is right as soon as a payment is approved.
 *
 * Given in the client's favour:
 *  - money taken off the balance with no payment recorded counts as paid on time;
 *  - after a top-up, what was left is spread over the installments after it, and
 *    the ones before it are not judged.
 *
 * Used by includes/payment_reminders.php (SMS and staff emails) and by the
 * repayment record reviewers see on a new request.
 */

require_once __DIR__ . '/loan_products.php';
require_once __DIR__ . '/officer_assignment.php';

/** Payments in these states never reached the loan. */
const REPAYMENT_IGNORED_PAYMENTS = ['FAILED', 'PENDING', 'REVERSED', 'CANCELLED', 'REJECTED'];
const REPAYMENT_CLOSED_STATUSES = ['CLEARED', 'PAID', 'COMPLETED', 'WRITTEN_OFF'];
const REPAYMENT_BAD_STATUSES = ['DEFAULTED', 'WRITTEN_OFF'];

/** Today in Uganda, whatever time zone the server uses. */
function repayment_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
}

/** Whole days from $a to $b (Y-m-d); negative when $b is earlier. */
function repayment_days(string $a, string $b): int
{
    $utc = new DateTimeZone('UTC');
    return (int)(new DateTimeImmutable($a, $utc))->diff(new DateTimeImmutable($b, $utc))->format('%r%a');
}

/** The date part of a database date, or '' when there is none. */
function repayment_date($value): string
{
    $date = substr(trim((string)($value ?? '')), 0, 10);
    return preg_match('/^[12]\d{3}-\d{2}-\d{2}$/', $date) ? $date : '';
}

/** $date minus $months, kept inside the month (31 March - 1 month = 28 February). */
function repayment_months_before(DateTimeImmutable $date, int $months): DateTimeImmutable
{
    $first = $date->modify('first day of this month')->modify("-{$months} months");
    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'),
        min((int)$date->format('j'), (int)$first->format('t')));
}

/** Installment due dates (Y-m-d), oldest first. Empty when the loan has no usable dates. */
function repayment_due_dates(array $loan): array
{
    $utc = new DateTimeZone('UTC');
    $start = repayment_date($loan['disbursed_at'] ?? null) ?: repayment_date($loan['datetime'] ?? null);
    $due = repayment_date($loan['due_date'] ?? null);
    $period = max(1, (int)($loan['loan_period'] ?? 1));
    $unit = loan_term_unit((string)($loan['loan_period_unit'] ?? 'month'));
    $termEnd = $start !== ''
        ? (new DateTimeImmutable($start, $utc))->add(loan_term_interval($period, $unit))->format('Y-m-d') : '';
    $due = $due !== '' ? $due : $termEnd;
    if ($due === '') {
        return [];
    }
    $terms = loan_product_terms_from_loan($loan);
    $frequency = $terms['repayment_frequency'] ?? ($unit === 'week' ? 'weekly' : 'monthly');
    $n = loan_product_installment_count($period, $unit, $frequency);
    [$days, $months] = match ($frequency) {
        'daily'     => [1, 0],
        'weekly'    => [7, 0],
        'quarterly' => [0, 3],
        'yearly'    => [0, 12],
        default     => [0, 1],
    };

    // Same dates as the schedule page when the due date is the end of the term;
    // otherwise (older or edited loans) count back from the due date.
    $forward = $termEnd === $due;
    $end = new DateTimeImmutable($due, $utc);
    $dates = [];
    for ($k = 1; $k < $n; $k++) {
        if ($forward) {
            $date = (new DateTimeImmutable($start, $utc))->modify('+' . ($days ? $days * $k . ' days' : $months * $k . ' months'));
        } else {
            $date = $days ? $end->modify('-' . $days * ($n - $k) . ' days') : repayment_months_before($end, $months * ($n - $k));
        }
        $date = $date->format('Y-m-d');
        if ($date < $due && ($start === '' || $date > $start)) {
            $dates[] = $date;
        }
    }
    $dates[] = $due;
    return array_values(array_unique($dates));
}

/**
 * Where a paid-out loan stands on $today.
 *
 * @param array  $payments [[Y-m-d, amount], ...] that reached the loan, oldest first
 * @param string $topupDate when its last top-up was paid out, '' for none
 * @return ?array null when it has no usable dates or amounts. Otherwise:
 *   balance; installments [[due, needed (total paid by then), paid_on or null]];
 *   paid (so far); late_since, days_late, late_amount ('' / 0 / 0 when up to date);
 *   next_due, days_to_due, next_amount (all that must be paid by next_due, arrears included);
 *   judged, late, worst_days: installments due so far, how many were late, longest delay
 */
function repayment_state(array $loan, array $payments, string $topupDate, string $today): ?array
{
    $dates = repayment_due_dates($loan);
    $dated = array_sum(array_column($payments, 1));
    $penalties = max(0.0, (float)($loan['sur_charge'] ?? 0));
    $agreed = (float)($loan['amount'] ?? 0) + (float)($loan['interest'] ?? 0) + $penalties;
    $closed = in_array(strtoupper(trim((string)($loan['status'] ?? ''))), ['CLEARED', 'PAID', 'COMPLETED'], true);
    $balance = $closed ? 0.0 : (isset($loan['loan_balance'])
        ? max(0.0, (float)$loan['loan_balance']) : max(0.0, $agreed - $dated));
    if ($balance < LOAN_PAID_BELOW) {
        $balance = 0.0;
    }
    $total = max($agreed, $dated + $balance);
    if (!$dates || $total <= 0) {
        return null;
    }
    // Taken off the balance with no payment recorded: no date, so never late.
    $undated = max(0.0, $total - $balance - $dated);
    $paid = $undated + $dated;

    $base = 0.0;
    if ($topupDate !== '') {
        $after = array_values(array_filter($dates, static fn(string $d): bool => $d > $topupDate));
        $dates = $after ?: [end($dates)];
        $base = $undated;
        foreach ($payments as [$date, $amount]) {
            $base += $date <= $topupDate ? $amount : 0.0;
        }
    }
    // Penalties are only added after the last due date, so earlier installments leave them out.
    $n = count($dates);
    $share = max(0.0, $total - $penalties - $base) / $n;
    $tolerance = min(1000.0, $share * 0.05); // rounded installments still count as paid

    $installments = [];
    $lateSince = $nextDue = '';
    $neededByToday = $nextAmount = 0.0;
    $judged = $late = $worst = 0;
    foreach ($dates as $i => $due) {
        $isLast = $i === $n - 1;
        $needed = $isLast ? $total : $base + $share * ($i + 1);
        $isPaid = $isLast ? $balance <= 0 : $paid >= $needed - $tolerance;
        $paidOn = null;
        if ($isPaid) {
            $sum = $undated;
            $paidOn = $due;
            if ($sum < $needed - $tolerance) {
                foreach ($payments as [$date, $amount]) {
                    $sum += $amount;
                    $paidOn = $date;
                    if ($sum >= $needed - $tolerance) {
                        break;
                    }
                }
            }
        }
        $installments[] = ['due' => $due, 'needed' => $needed, 'paid_on' => $paidOn];

        if (!$isPaid && $due < $today) {
            $lateSince = $lateSince ?: $due;
            $neededByToday = $needed;
        } elseif (!$isPaid && $nextDue === '') {
            $nextDue = $due;
            $nextAmount = max(0.0, $needed - $paid);
        }
        // Cleared with no payment on record: nothing to judge.
        if ($due < $today && !($closed && !$payments)) {
            $judged++;
            $days = repayment_days($due, $paidOn ?? $today);
            if ($days > 0) {
                $late++;
                $worst = max($worst, $days);
            }
        }
    }
    return [
        'balance'      => $balance,
        'paid'         => $paid,
        'installments' => $installments,
        'late_since'   => $lateSince,
        'days_late'    => $lateSince !== '' ? repayment_days($lateSince, $today) : 0,
        'late_amount'  => $lateSince !== '' ? min($balance, max(0.0, $neededByToday - $paid)) : 0.0,
        'next_due'     => $nextDue,
        'days_to_due'  => $nextDue !== '' ? repayment_days($today, $nextDue) : 0,
        'next_amount'  => min($balance, $nextAmount),
        'judged'       => $judged,
        'late'         => $late,
        'worst_days'   => $worst,
    ];
}

/** What must be paid by $until (Y-m-d), arrears included; 0 when nothing falls due by then. */
function repayment_due_by(array $state, string $until): float
{
    $needed = 0.0;
    foreach ($state['installments'] as $row) {
        if ($row['paid_on'] === null && $row['due'] <= $until) {
            $needed = $row['needed'];
        }
    }
    return min($state['balance'], max(0.0, $needed - $state['paid']));
}

/**
 * Loan rows with their repayment state under 'state', and the total of payment
 * slips waiting for review under 'slips_waiting'. Loans that can't be judged are left out.
 */
function repayment_with_states(mysqli $conn, array $loans, ?string $today = null): array
{
    $today ??= repayment_today();
    $ids = array_map(static fn(array $l): int => (int)$l['id'], $loans);
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $payments = $waiting = $topups = [];
    $result = $conn->query("SELECT loan_id, amount, status, datetime FROM payments WHERE loan_id IN ({$in}) ORDER BY datetime, id");
    while ($row = $result->fetch_assoc()) {
        $status = strtoupper(trim((string)($row['status'] ?? '')));
        $date = repayment_date($row['datetime']);
        $loanId = (int)$row['loan_id'];
        if ($status === 'PENDING') {
            $waiting[$loanId] = ($waiting[$loanId] ?? 0.0) + (float)$row['amount'];
        } elseif ($date !== '' && (float)$row['amount'] > 0 && !in_array($status, REPAYMENT_IGNORED_PAYMENTS, true)) {
            $payments[$loanId][] = [$date, (float)$row['amount']];
        }
    }
    try {
        $result = $conn->query("SELECT loan_id, MAX(disbursed_at) AS at FROM loan_topup_requests
            WHERE loan_id IN ({$in}) AND disbursed_at IS NOT NULL AND UPPER(status) = 'DISBURSED' GROUP BY loan_id");
        while ($row = $result->fetch_assoc()) {
            $topups[(int)$row['loan_id']] = repayment_date($row['at']);
        }
    } catch (Throwable $e) {
        error_log('Repayment top-ups lookup failed: ' . $e->getMessage()); // older databases have no top-up table
    }
    $out = [];
    foreach ($loans as $loan) {
        $id = (int)$loan['id'];
        $state = repayment_state($loan, $payments[$id] ?? [], $topups[$id] ?? '', $today);
        if ($state) {
            $out[] = $loan + ['state' => $state, 'slips_waiting' => $waiting[$id] ?? 0.0];
        }
    }
    return $out;
}

/** Every paid-out loan with a balance left, with its state. */
function repayment_open_loans(mysqli $conn, ?string $today = null): array
{
    loan_products_ensure_schema($conn);
    $loans = $conn->query('SELECT * FROM loan WHERE ' . loan_disbursed_sql('status')
        . " AND UPPER(TRIM(COALESCE(status, ''))) NOT IN ('" . implode("','", REPAYMENT_CLOSED_STATUSES) . "')")->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter(repayment_with_states($conn, $loans, $today),
        static fn(array $l): bool => $l['state']['balance'] > 0));
}

/**
 * What the app shows a borrower about their next payment, from the same dates
 * as the payment reminders. Loans that owe nothing are left out, and so is
 * everything (logged) when it can't be worked out, so the app still opens.
 *
 * @param int[] $loanIds
 * @return array<int, array{next_payment:string, next_payment_amount:int, late_amount:int, late_since:string}>
 *   by loan id. next_payment is the last due date once every due date has
 *   passed; next_payment_amount includes anything late.
 */
function repayment_next_payments(mysqli $conn, array $loanIds, ?string $today = null): array
{
    $ids = array_filter(array_map('intval', $loanIds), static fn(int $id): bool => $id > 0);
    if (!$ids) {
        return [];
    }
    $out = [];
    try {
        $loans = $conn->query('SELECT * FROM loan WHERE id IN (' . implode(',', $ids) . ') AND ' . loan_disbursed_sql('status')
            . " AND UPPER(TRIM(COALESCE(status, ''))) NOT IN ('" . implode("','", REPAYMENT_CLOSED_STATUSES) . "')")->fetch_all(MYSQLI_ASSOC);
        foreach (repayment_with_states($conn, $loans, $today) as $loan) {
            $state = $loan['state'];
            if ($state['balance'] <= 0) {
                continue;
            }
            $last = end($state['installments']);
            $out[(int)$loan['id']] = [
                'next_payment'        => $state['next_due'] ?: $last['due'],
                'next_payment_amount' => (int)ceil(round($state['next_due'] !== '' ? $state['next_amount'] : $state['balance'], 2)),
                'late_amount'         => (int)ceil(round($state['late_amount'], 2)),
                'late_since'          => $state['late_since'],
            ];
        }
    } catch (Throwable $e) {
        error_log('Next payments lookup failed: ' . $e->getMessage());
        return [];
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 | A client's repayment record (the flag on their account)
 * ------------------------------------------------------------------------- */

/**
 * How a client has repaid across all their loans. $kind and $clientId as
 * returned by officer_loan_client().
 *
 * @return array{level:string, loans:int, judged:int, late:int, worst_days:int, late_amount:float, days_late:int, late_loans:int[], bad_loans:int[]}
 *   level: late (behind now, or a loan defaulted), was_late, good, new (nothing to judge yet)
 */
function repayment_client_record(mysqli $conn, string $kind, int $clientId, ?string $today = null): array
{
    static $cache = [];
    $today ??= repayment_today();
    $key = "{$kind}:{$clientId}:{$today}";
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $record = ['level' => 'new', 'loans' => 0, 'judged' => 0, 'late' => 0, 'worst_days' => 0,
        'late_amount' => 0.0, 'days_late' => 0, 'late_loans' => [], 'bad_loans' => []];
    if ($kind === '' || $clientId <= 0) {
        return $record;
    }
    $ids = [$clientId];
    if ($kind === 'startup') {
        $ids[] = (int)(loan_startup($conn, $clientId)['startup_id'] ?? 0);
    }
    $where = $kind === 'organisation'
        ? "organisation_id = {$clientId}"
        : 'organisation_id IS NULL AND client_id IN (' . implode(',', array_unique(array_filter($ids))) . ')';
    $loans = $conn->query("SELECT * FROM loan WHERE {$where} AND " . loan_disbursed_sql('status'))->fetch_all(MYSQLI_ASSOC);
    // User and startup ids overlap: keep only loans that really are this client's.
    $loans = array_values(array_filter($loans,
        static fn(array $l): bool => officer_loan_client($conn, $l) === [$kind, $clientId]));

    foreach (repayment_with_states($conn, $loans, $today) as $loan) {
        $state = $loan['state'];
        $record['loans']++;
        $record['judged'] += $state['judged'];
        $record['late'] += $state['late'];
        $record['worst_days'] = max($record['worst_days'], $state['worst_days']);
        if (in_array(strtoupper(trim((string)$loan['status'])), REPAYMENT_BAD_STATUSES, true)) {
            $record['bad_loans'][] = (int)$loan['id'];
        } elseif ($state['days_late'] > 0) {
            $record['late_loans'][] = (int)$loan['id'];
            $record['late_amount'] += $state['late_amount'];
            $record['days_late'] = max($record['days_late'], $state['days_late']);
        }
    }
    $record['level'] = match (true) {
        $record['late_loans'] || $record['bad_loans'] => 'late',
        $record['late'] > 0   => 'was_late',
        $record['judged'] > 0 => 'good',
        default               => 'new',
    };
    return $cache[$key] = $record;
}

/** The record of the client behind a loan; null (logged) when it can't be read, so pages still open. */
function repayment_record_for_loan(mysqli $conn, array $loan): ?array
{
    try {
        [$kind, $clientId] = officer_loan_client($conn, $loan);
        return repayment_client_record($conn, $kind, $clientId);
    } catch (Throwable $e) {
        error_log('Repayment record for loan #' . (int)($loan['id'] ?? 0) . ' failed: ' . $e->getMessage());
        return null;
    }
}

/** Badge: [label, class]. */
function repayment_record_badge(array $record): array
{
    return match ($record['level']) {
        'late'     => $record['late_loans'] ? ['Late now', 'badge-danger'] : ['Defaulted before', 'badge-danger'],
        'was_late' => ['Paid late before', 'badge-warning'],
        'good'     => ['Pays on time', 'badge-success'],
        default    => ['No repayments yet', 'badge-muted'],
    };
}

/** The record in plain words. */
function repayment_record_text(array $record): string
{
    if ($record['level'] === 'new') {
        return 'No payment has fallen due on any loan yet, so there is nothing to judge.';
    }
    $days = static fn(int $n): string => $n . ' day' . ($n === 1 ? '' : 's');
    $list = static fn(array $ids): string => '#' . implode(', #', $ids);
    $parts = [];
    if ($record['late_loans']) {
        $parts[] = 'Behind by ' . loan_money($record['late_amount']) . ' on loan ' . $list($record['late_loans'])
            . ', ' . $days($record['days_late']) . ' late now.';
    }
    if ($record['bad_loans']) {
        $parts[] = 'Loan ' . $list($record['bad_loans']) . ' defaulted or was written off.';
    }
    $parts[] = $record['late'] > 0
        ? "{$record['late']} of {$record['judged']} payments due so far were late; the longest delay was " . $days($record['worst_days']) . '.'
        : ($record['judged'] > 0 ? "All {$record['judged']} payments due so far were on time." : '');
    return trim(implode(' ', $parts));
}

/** Alert box with the client's repayment record, for reviewers. */
function repayment_record_html(?array $record): string
{
    if ($record === null) {
        return '';
    }
    [$label, $badge] = repayment_record_badge($record);
    $alert = ['late' => 'alert-danger', 'was_late' => 'alert-warning', 'good' => 'alert-success'][$record['level']] ?? 'alert-info';
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<div class="alert ' . $alert . '"><div><strong>Repayment record</strong> <span class="badge ' . $badge . '">'
        . $e($label) . '</span><br>' . $e(repayment_record_text($record)) . '</div></div>';
}

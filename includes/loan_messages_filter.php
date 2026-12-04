<?php
declare(strict_types=1);

/*
 * Admin > Notifications (loan_messages): shared filtering for the page, its
 * AJAX list (admin/fetch_notifications.php) and bulk actions
 * (admin/loan_messages_bulk.php).
 *
 * Loan officers only see messages about their own loans, or, when a message
 * has no loan, their own customers/members.
 */

require_once __DIR__ . '/officer_assignment.php';

const LM_PERIODS = [
    ''          => 'All time',
    'today'     => 'Today',
    'yesterday' => 'Yesterday',
    'week'      => 'This week',
    '7days'     => 'Last 7 days',
    'month'     => 'This month',
    '30days'    => 'Last 30 days',
    'year'      => 'This year',
    'custom'    => 'Custom range',
];

/** SQL condition limiting a loan officer to their own messages ('' for everyone else). */
function lm_officer_sql(): string
{
    $officerId = officer_scope_id();
    if ($officerId <= 0) {
        return '';
    }
    // Loans and clients in the officer's scope, including category/district grants.
    return "(
        loan_id IN (SELECT ol.id FROM loan ol WHERE 1 = 1" . officer_loan_sql('ol') . ")
        OR (COALESCE(loan_id, 0) = 0 AND (
            user_id IN (SELECT oc.user_id FROM customers oc WHERE 1 = 1" . officer_client_sql('oc', 'customer') . ")
            OR user_id IN (SELECT om.user_id FROM members om WHERE 1 = 1" . officer_client_sql('om', 'member') . ")
        ))
    )";
}

/**
 * [from, to) datetimes for a period, or null for all time.
 * Custom ranges take Y-m-d dates; "to" includes the whole day.
 */
function lm_period_range(string $period, string $from = '', string $to = ''): ?array
{
    $today = new DateTimeImmutable('today', new DateTimeZone('Africa/Kampala'));
    $fmt = static fn(DateTimeImmutable $d): string => $d->format('Y-m-d H:i:s');

    switch ($period) {
        case 'today':     return [$fmt($today), $fmt($today->modify('+1 day'))];
        case 'yesterday': return [$fmt($today->modify('-1 day')), $fmt($today)];
        case 'week':      return [$fmt($today->modify('monday this week')), $fmt($today->modify('+1 day'))];
        case '7days':     return [$fmt($today->modify('-6 days')), $fmt($today->modify('+1 day'))];
        case 'month':     return [$fmt($today->modify('first day of this month')), $fmt($today->modify('+1 day'))];
        case '30days':    return [$fmt($today->modify('-29 days')), $fmt($today->modify('+1 day'))];
        case 'year':      return [$fmt($today->setDate((int)$today->format('Y'), 1, 1)), $fmt($today->modify('+1 day'))];
        case 'custom':
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, new DateTimeZone('Africa/Kampala')) ?: null;
            $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, new DateTimeZone('Africa/Kampala')) ?: null;
            if (!$start && !$end) {
                return null;
            }
            if ($start && $end && $end < $start) {
                [$start, $end] = [$end, $start];
            }
            return [$start ? $fmt($start) : '1970-01-01 00:00:00', $end ? $fmt($end->modify('+1 day')) : '9999-12-31 00:00:00'];
    }
    return null;
}

/**
 * WHERE clause for the filters in $input (search, period, from, to, status).
 * @return array{0: string, 1: string, 2: array} [where SQL, bind types, bind values]
 */
function lm_filter_where(array $input, bool $withSearch = true): array
{
    $conditions = [];
    $types = '';
    $params = [];

    $search = trim((string)($input['search'] ?? ''));
    if ($withSearch && $search !== '') {
        $conditions[] = '(sender_name LIKE ? OR message_type LIKE ? OR message LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
        $types .= 'sss';
    }

    $range = lm_period_range((string)($input['period'] ?? ''), (string)($input['from'] ?? ''), (string)($input['to'] ?? ''));
    if ($range) {
        $conditions[] = 'created_at >= ? AND created_at < ?';
        array_push($params, $range[0], $range[1]);
        $types .= 'ss';
    }

    $status = (string)($input['status'] ?? '');
    if ($status === 'unread') {
        $conditions[] = 'is_read = 0';
    } elseif ($status === 'read') {
        $conditions[] = 'is_read = 1';
    }

    if (($officer = lm_officer_sql()) !== '') {
        $conditions[] = $officer;
    }

    return [$conditions ? 'WHERE ' . implode(' AND ', $conditions) : '', $types, $params];
}

/** Totals for the statistics cards, for the same filters (status and search ignored). */
function lm_stats(mysqli $conn, array $input): array
{
    [$where, $types, $params] = lm_filter_where(['period' => $input['period'] ?? '', 'from' => $input['from'] ?? '', 'to' => $input['to'] ?? ''], false);
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total_messages, COALESCE(SUM(is_read = 1), 0) AS total_read,
               COALESCE(SUM(is_read = 0), 0) AS total_unread, COUNT(DISTINCT sender_name) AS total_senders
        FROM loan_messages {$where}
    ");
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();
    return array_map('intval', $row + ['total_messages' => 0, 'total_read' => 0, 'total_unread' => 0, 'total_senders' => 0]);
}

function lm_csrf(): string
{
    if (empty($_SESSION['lm_csrf'])) {
        $_SESSION['lm_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['lm_csrf'];
}

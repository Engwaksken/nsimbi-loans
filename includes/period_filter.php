<?php
declare(strict_types=1);

/* A "Period" dropdown for list pages: Today, This week ... Custom dates. */

const PERIOD_OPTIONS = [
    'all'        => 'All time',
    'today'      => 'Today',
    'this_week'  => 'This week',
    'this_month' => 'This month',
    'last_month' => 'Last month',
    'last_90'    => 'Last 90 days',
    'this_year'  => 'This year',
    'custom'     => 'Custom dates',
];

/**
 * Reads period, from and to from a request.
 *
 * @return array{0: string, 1: ?string, 2: ?string} the period, and its first and last day (Y-m-d; null = open)
 */
function period_from_request(array $in, ?DateTimeImmutable $today = null): array
{
    $today ??= new DateTimeImmutable('today');
    $period = is_string($in['period'] ?? null) && isset(PERIOD_OPTIONS[$in['period']]) ? $in['period'] : 'all';
    $date = static function ($value): ?string {
        $d = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    };
    $day = static fn(string $change): string => $today->modify($change)->format('Y-m-d');
    $now = $today->format('Y-m-d');
    [$from, $to] = match ($period) {
        'today'      => [$now, $now],
        'this_week'  => [$day('monday this week'), $now],
        'this_month' => [$day('first day of this month'), $now],
        'last_month' => [$day('first day of last month'), $day('last day of last month')],
        'last_90'    => [$day('-89 days'), $now],
        'this_year'  => [$today->format('Y-01-01'), $now],
        'custom'     => [$date($in['from'] ?? null), $date($in['to'] ?? null)],
        default      => [null, null],
    };
    return $from !== null && $to !== null && $from > $to ? [$period, $to, $from] : [$period, $from, $to];
}

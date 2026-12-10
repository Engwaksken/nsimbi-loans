<?php
declare(strict_types=1);

/**
 * Field outreach: loan officers' weekly outreach plans and the travel they
 * log against them (how the monthly transport stipend is used).
 *
 * Tables (created on first use, like the rest of the app; the same DDL with a
 * rollback is in admin/outreach-travel.sql):
 *   outreach_plans       one per officer per week (week_start is a Monday)
 *   outreach_plan_items  planned day, place, activity, optional client/startup
 *   travel_logs          one trip: when, how much, transport, where, why, outcome
 *
 * Ownership always comes from the caller (the officer id from a verified token
 * or the admin session); nothing here takes an officer id from request input.
 * Amounts are whole Uganda shillings. Dates and times are Uganda time (EAT).
 */

require_once __DIR__ . '/officer_assignment.php';

const OUTREACH_TZ = 'Africa/Kampala';

/** Plan item activities: code => label. */
const OUTREACH_ACTIVITIES = [
    'client_visit'        => 'Client visit',
    'startup_visit'       => 'Startup visit',
    'recruitment'         => 'Recruiting new clients',
    'loan_follow_up'      => 'Loan application follow-up',
    'repayment_follow_up' => 'Repayment follow-up',
    'training'            => 'Training or group meeting',
    'eso_meeting'         => 'Meeting with an ESO',
    'other'               => 'Other',
];

/** Travel log transport: code => label. */
const TRAVEL_TRANSPORT = [
    'boda'         => 'Boda boda',
    'taxi'         => 'Taxi (matatu)',
    'bus'          => 'Bus',
    'special_hire' => 'Special hire',
    'own_vehicle'  => 'Own vehicle (fuel)',
    'walk'         => 'Walked',
    'other'        => 'Other',
];

/** Travel log outcome: code => label. */
const TRAVEL_OUTCOMES = [
    'met'                 => 'Met the client or startup',
    'not_available'       => 'They were not available',
    'application_started' => 'Loan application started',
    'repayment_collected' => 'Repayment collected or confirmed',
    'recruited'           => 'New client or startup recruited',
    'training_held'       => 'Training or meeting held',
    'other'               => 'Other',
];

/** Things a plan item or trip can be about. */
const OUTREACH_SUBJECT_KINDS = ['client' => 'customer', 'startup' => 'startup'];

const TRAVEL_MAX_AMOUNT = 1000000;     // one trip, UGX; larger amounts are a typing mistake
const TRAVEL_MAX_AGE_DAYS = 31;        // trips can be logged up to a month late
const TRAVEL_MAX_FUTURE_MINUTES = 15;  // allow for phone clocks running a little fast
const OUTREACH_MAX_ITEMS = 60;
const OUTREACH_EDITABLE_PAST_WEEKS = 1; // last week's plan may still be corrected
const OUTREACH_MAX_FUTURE_WEEKS = 8;

/* ---------------------------------------------------------------------------
 | Schema
 * ------------------------------------------------------------------------- */

function outreach_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query("
        CREATE TABLE IF NOT EXISTS outreach_plans (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            officer_id INT NOT NULL,
            week_start DATE NOT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_outreach_plans_officer_week (officer_id, week_start),
            KEY idx_outreach_plans_week (week_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS outreach_plan_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            plan_id INT UNSIGNED NOT NULL,
            planned_date DATE NOT NULL,
            location VARCHAR(150) NOT NULL,
            activity VARCHAR(30) NOT NULL,
            subject_type VARCHAR(10) NULL DEFAULT NULL,
            subject_id INT NULL DEFAULT NULL,
            target VARCHAR(255) NULL DEFAULT NULL,
            notes TEXT NULL,
            sort_order SMALLINT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_outreach_items_plan (plan_id, planned_date),
            CONSTRAINT fk_outreach_items_plan FOREIGN KEY (plan_id)
                REFERENCES outreach_plans (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    // A trip keeps its plan item: an item with trips cannot be deleted (RESTRICT).
    $conn->query("
        CREATE TABLE IF NOT EXISTS travel_logs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            officer_id INT NOT NULL,
            client_key CHAR(36) NOT NULL,
            trip_at DATETIME NOT NULL,
            amount INT UNSIGNED NOT NULL,
            transport VARCHAR(20) NOT NULL,
            destination VARCHAR(150) NOT NULL,
            purpose VARCHAR(255) NULL DEFAULT NULL,
            plan_item_id INT UNSIGNED NULL DEFAULT NULL,
            subject_type VARCHAR(10) NULL DEFAULT NULL,
            subject_id INT NULL DEFAULT NULL,
            outcome VARCHAR(30) NULL DEFAULT NULL,
            outcome_notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_travel_logs_officer_key (officer_id, client_key),
            KEY idx_travel_logs_officer_trip (officer_id, trip_at),
            KEY idx_travel_logs_trip (trip_at),
            CONSTRAINT fk_travel_logs_plan_item FOREIGN KEY (plan_item_id)
                REFERENCES outreach_plan_items (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $done = true;
}

/* ---------------------------------------------------------------------------
 | Validation helpers
 * ------------------------------------------------------------------------- */

/** Thrown with field => message pairs; the API turns it into a 422. */
final class OutreachValidation extends RuntimeException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors, string $message = 'Please check the highlighted fields.')
    {
        parent::__construct($message);
    }
}

/** Thrown for a request that conflicts with stored data (409). */
final class OutreachConflict extends RuntimeException
{
    public function __construct(string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}

function outreach_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone(OUTREACH_TZ));
}

function outreach_text(mixed $value, int $max): string
{
    if (is_array($value) || is_object($value)) {
        return '';
    }
    $text = trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
    return mb_substr($text, 0, $max);
}

/** Multi-line text, newlines kept. */
function outreach_notes(mixed $value, int $max = 2000): string
{
    if (is_array($value) || is_object($value)) {
        return '';
    }
    return mb_substr(trim(str_replace("\r\n", "\n", (string)$value)), 0, $max);
}

/** A Y-m-d date, or null when it is not a real calendar date. */
function outreach_date(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $tz = new DateTimeZone(OUTREACH_TZ);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', trim((string)$value), $tz);
    return ($d && $d->format('Y-m-d') === trim((string)$value)) ? $d : null;
}

/** The Monday of the week $date falls in. */
function outreach_week_start(DateTimeImmutable $date): DateTimeImmutable
{
    return $date->modify('monday this week')->setTime(0, 0);
}

/**
 * A week the officer may create or change a plan for: from last week up to
 * eight weeks ahead. Older plans are history and stay as they were.
 */
function outreach_editable_week(DateTimeImmutable $weekStart): bool
{
    $thisWeek = outreach_week_start(outreach_now());
    $earliest = $thisWeek->modify('-' . OUTREACH_EDITABLE_PAST_WEEKS . ' week');
    $latest = $thisWeek->modify('+' . OUTREACH_MAX_FUTURE_WEEKS . ' week');
    return $weekStart >= $earliest && $weekStart <= $latest;
}

/**
 * Checks that an officer may link a record to this client or startup, using
 * the same assignment rules as the website. Returns [type, id] or [null, null].
 *
 * @param array<string,string> $errors
 */
function outreach_subject(mysqli $conn, mixed $type, mixed $id, string $field, array &$errors): array
{
    $type = is_string($type) ? strtolower(trim($type)) : '';
    $id = is_numeric($id) ? (int)$id : 0;
    if ($type === '' && $id === 0) {
        return [null, null];
    }
    if (!isset(OUTREACH_SUBJECT_KINDS[$type]) || $id <= 0) {
        $errors[$field] = 'Choose a client or startup from the list.';
        return [null, null];
    }
    if (officer_scope_id() <= 0 || !officer_may_access_client($conn, OUTREACH_SUBJECT_KINDS[$type], $id)) {
        $errors[$field] = 'That client or startup is not one of yours.';
        return [null, null];
    }
    return [$type, $id];
}

/* ---------------------------------------------------------------------------
 | Plans
 * ------------------------------------------------------------------------- */

/** One plan with its items, or null. Only ever the given officer's. */
function outreach_plan_get(mysqli $conn, int $officerId, string $weekStart): ?array
{
    $s = $conn->prepare('SELECT id, week_start, notes, created_at, updated_at FROM outreach_plans WHERE officer_id = ? AND week_start = ? LIMIT 1');
    $s->bind_param('is', $officerId, $weekStart);
    $s->execute();
    $plan = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$plan) {
        return null;
    }
    $plan['id'] = (int)$plan['id'];
    $plan['notes'] = (string)($plan['notes'] ?? '');
    $plan['items'] = outreach_plan_items($conn, $plan['id']);
    return $plan;
}

function outreach_plan_items(mysqli $conn, int $planId): array
{
    $s = $conn->prepare("
        SELECT i.id, i.planned_date, i.location, i.activity, i.subject_type, i.subject_id,
               i.target, i.notes, i.sort_order,
               (SELECT COUNT(*) FROM travel_logs t WHERE t.plan_item_id = i.id) AS trip_count
        FROM outreach_plan_items i
        WHERE i.plan_id = ?
        ORDER BY i.planned_date, i.sort_order, i.id
    ");
    $s->bind_param('i', $planId);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $names = outreach_subject_names($conn, $rows);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['subject_id'] = $r['subject_id'] !== null ? (int)$r['subject_id'] : null;
        $r['subject_name'] = $r['subject_type'] ? ($names[$r['subject_type'] . ':' . $r['subject_id']] ?? '') : null;
        $r['target'] = (string)($r['target'] ?? '');
        $r['notes'] = (string)($r['notes'] ?? '');
        $r['trip_count'] = (int)$r['trip_count'];
        unset($r['sort_order']);
    }
    return $rows;
}

/** Recent plans, newest week first: [plans, has_more]. */
function outreach_plan_list(mysqli $conn, int $officerId, int $offset, int $limit = 20): array
{
    $fetch = $limit + 1;
    $s = $conn->prepare("
        SELECT p.id, p.week_start,
               (SELECT COUNT(*) FROM outreach_plan_items i WHERE i.plan_id = p.id) AS item_count
        FROM outreach_plans p
        WHERE p.officer_id = ?
        ORDER BY p.week_start DESC
        LIMIT ? OFFSET ?
    ");
    $s->bind_param('iii', $officerId, $fetch, $offset);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $hasMore = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['item_count'] = (int)$r['item_count'];
    }
    return [$rows, $hasMore];
}

/**
 * Creates or updates the officer's plan for a week, all or nothing.
 *
 * Creating: plan_id is absent. If the officer already has a plan for that
 * week this throws OutreachConflict with its id, so a second phone or a double
 * tap cannot make a duplicate (the unique key backs this up).
 * Updating: plan_id names the officer's plan. Items with an id are changed in
 * place, items without one are added, and missing ones are removed, except
 * that an item with logged trips cannot be removed.
 *
 * @return array the saved plan, as outreach_plan_get() returns it
 */
function outreach_plan_save(mysqli $conn, int $officerId, array $input): array
{
    $errors = [];
    $week = outreach_date($input['week_start'] ?? '');
    if (!$week) {
        throw new OutreachValidation(['week_start' => 'Choose the week.']);
    }
    if ($week->format('N') !== '1') {
        throw new OutreachValidation(['week_start' => 'A plan week starts on a Monday.']);
    }
    if (!outreach_editable_week($week)) {
        throw new OutreachValidation(['week_start' => 'You can plan from last week up to ' . OUTREACH_MAX_FUTURE_WEEKS . ' weeks ahead.']);
    }
    $weekStart = $week->format('Y-m-d');
    $weekEnd = $week->modify('+6 days')->format('Y-m-d');
    $notes = outreach_notes($input['notes'] ?? '');

    $rawItems = $input['items'] ?? [];
    if (!is_array($rawItems) || !array_is_list($rawItems)) {
        throw new OutreachValidation(['items' => 'The plan items could not be read.']);
    }
    if (count($rawItems) === 0) {
        throw new OutreachValidation(['items' => 'Add at least one planned day.']);
    }
    if (count($rawItems) > OUTREACH_MAX_ITEMS) {
        throw new OutreachValidation(['items' => 'A week can have at most ' . OUTREACH_MAX_ITEMS . ' items.']);
    }

    $items = [];
    foreach ($rawItems as $i => $raw) {
        $p = "items.{$i}.";
        if (!is_array($raw)) {
            $errors[$p . 'activity'] = 'This item could not be read.';
            continue;
        }
        $date = outreach_date($raw['planned_date'] ?? '');
        if (!$date) {
            $errors[$p . 'planned_date'] = 'Choose a day.';
        } elseif ($date->format('Y-m-d') < $weekStart || $date->format('Y-m-d') > $weekEnd) {
            $errors[$p . 'planned_date'] = 'The day must be in the plan week.';
        }
        $location = outreach_text($raw['location'] ?? '', 150);
        if ($location === '') {
            $errors[$p . 'location'] = 'Enter where you will go.';
        }
        $activity = is_string($raw['activity'] ?? null) ? $raw['activity'] : '';
        if (!isset(OUTREACH_ACTIVITIES[$activity])) {
            $errors[$p . 'activity'] = 'Choose an activity.';
        }
        [$subjectType, $subjectId] = outreach_subject($conn, $raw['subject_type'] ?? '', $raw['subject_id'] ?? 0, $p . 'subject', $errors);
        $items[] = [
            'id' => is_numeric($raw['id'] ?? null) ? (int)$raw['id'] : 0,
            'planned_date' => $date?->format('Y-m-d'),
            'location' => $location,
            'activity' => $activity,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'target' => outreach_text($raw['target'] ?? '', 255),
            'notes' => outreach_notes($raw['notes'] ?? '', 1000),
            'sort_order' => $i,
        ];
    }
    if ($errors) {
        throw new OutreachValidation($errors);
    }

    $planId = is_numeric($input['plan_id'] ?? null) ? (int)$input['plan_id'] : 0;

    $conn->begin_transaction();
    try {
        if ($planId === 0) {
            $existing = outreach_plan_id_for_week($conn, $officerId, $weekStart, true);
            if ($existing > 0) {
                throw new OutreachConflict('You already have a plan for this week. Open it to make changes.', ['plan_id' => $existing]);
            }
            $s = $conn->prepare('INSERT INTO outreach_plans (officer_id, week_start, notes) VALUES (?, ?, ?)');
            $s->bind_param('iss', $officerId, $weekStart, $notes);
            try {
                $s->execute();
            } catch (mysqli_sql_exception $e) {
                if ((int)$e->getCode() === 1062) { // another request created it first
                    throw new OutreachConflict('You already have a plan for this week. Open it to make changes.', ['plan_id' => outreach_plan_id_for_week($conn, $officerId, $weekStart)]);
                }
                throw $e;
            }
            $planId = (int)$s->insert_id;
            $s->close();
        } else {
            // Lock the plan and confirm it is this officer's and this week's.
            $s = $conn->prepare('SELECT week_start FROM outreach_plans WHERE id = ? AND officer_id = ? FOR UPDATE');
            $s->bind_param('ii', $planId, $officerId);
            $s->execute();
            $row = $s->get_result()->fetch_assoc();
            $s->close();
            if (!$row) {
                throw new OutreachConflict('That plan was not found.', ['not_found' => true]);
            }
            if ($row['week_start'] !== $weekStart) {
                throw new OutreachValidation(['week_start' => 'A saved plan cannot be moved to another week.']);
            }
            $s = $conn->prepare('UPDATE outreach_plans SET notes = ? WHERE id = ?');
            $s->bind_param('si', $notes, $planId);
            $s->execute();
            $s->close();
        }

        // Current items, with how many trips use each.
        $current = [];
        foreach (outreach_plan_items($conn, $planId) as $row) {
            $current[$row['id']] = $row['trip_count'];
        }
        $keep = [];
        foreach ($items as $i => $item) {
            if ($item['id'] > 0) {
                if (!array_key_exists($item['id'], $current)) {
                    throw new OutreachValidation(["items.{$i}.activity" => 'This item is no longer in the plan. Reload the plan and try again.']);
                }
                $keep[$item['id']] = true;
                $s = $conn->prepare('UPDATE outreach_plan_items SET planned_date = ?, location = ?, activity = ?, subject_type = ?, subject_id = ?, target = ?, notes = ?, sort_order = ? WHERE id = ? AND plan_id = ?');
                $s->bind_param('ssssissiii', $item['planned_date'], $item['location'], $item['activity'], $item['subject_type'], $item['subject_id'], $item['target'], $item['notes'], $item['sort_order'], $item['id'], $planId);
            } else {
                $s = $conn->prepare('INSERT INTO outreach_plan_items (plan_id, planned_date, location, activity, subject_type, subject_id, target, notes, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $s->bind_param('issssissi', $planId, $item['planned_date'], $item['location'], $item['activity'], $item['subject_type'], $item['subject_id'], $item['target'], $item['notes'], $item['sort_order']);
            }
            $s->execute();
            $s->close();
        }
        foreach ($current as $itemId => $tripCount) {
            if (isset($keep[$itemId])) {
                continue;
            }
            if ($tripCount > 0) {
                throw new OutreachValidation(['items' => 'A planned day with logged trips cannot be removed. Change it instead.']);
            }
            $s = $conn->prepare('DELETE FROM outreach_plan_items WHERE id = ? AND plan_id = ?');
            $s->bind_param('ii', $itemId, $planId);
            $s->execute();
            $s->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return outreach_plan_get($conn, $officerId, $weekStart) ?? [];
}

function outreach_plan_id_for_week(mysqli $conn, int $officerId, string $weekStart, bool $lock = false): int
{
    $s = $conn->prepare('SELECT id FROM outreach_plans WHERE officer_id = ? AND week_start = ?' . ($lock ? ' FOR UPDATE' : ''));
    $s->bind_param('is', $officerId, $weekStart);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ? (int)$row['id'] : 0;
}

/* ---------------------------------------------------------------------------
 | Travel logs
 * ------------------------------------------------------------------------- */

/**
 * Saves one trip. The app makes a random client_key (a UUID) for each trip
 * and sends the same key on every retry; a second request with a key the
 * officer has already used returns the first trip and saves nothing.
 *
 * @return array{log: array, duplicate: bool}
 */
function travel_log_add(mysqli $conn, int $officerId, array $input): array
{
    $errors = [];

    $key = strtolower(is_string($input['client_key'] ?? null) ? trim($input['client_key']) : '');
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $key)) {
        throw new OutreachValidation(['client_key' => 'This trip has no valid reference. Update the app and try again.']);
    }

    // Retries come back here first, before any check that could have changed
    // since the first attempt (such as the trip now being over a month old).
    $existing = travel_log_by_key($conn, $officerId, $key);
    if ($existing) {
        return ['log' => $existing, 'duplicate' => true];
    }

    $tripAt = null;
    $rawTrip = is_string($input['trip_at'] ?? null) ? trim($input['trip_at']) : '';
    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d\TH:i:s', '!Y-m-d\TH:i'] as $format) {
        $d = DateTimeImmutable::createFromFormat($format, $rawTrip, new DateTimeZone(OUTREACH_TZ));
        $warnings = DateTimeImmutable::getLastErrors();
        if ($d && (!$warnings || ($warnings['warning_count'] === 0 && $warnings['error_count'] === 0))) {
            $tripAt = $d;
            break;
        }
    }
    $now = outreach_now();
    if (!$tripAt) {
        $errors['trip_at'] = 'Enter the date and time of the trip.';
    } elseif ($tripAt > $now->modify('+' . TRAVEL_MAX_FUTURE_MINUTES . ' minutes')) {
        $errors['trip_at'] = 'The trip time cannot be in the future.';
    } elseif ($tripAt < $now->modify('-' . TRAVEL_MAX_AGE_DAYS . ' days')) {
        $errors['trip_at'] = 'Trips older than ' . TRAVEL_MAX_AGE_DAYS . ' days cannot be logged here. Tell your supervisor.';
    }

    $rawAmount = $input['amount'] ?? null;
    $amount = null;
    if (is_int($rawAmount)) {
        $amount = $rawAmount;
    } elseif (is_string($rawAmount) && preg_match('/^\d{1,7}$/', str_replace([',', ' '], '', trim($rawAmount)))) {
        $amount = (int)str_replace([',', ' '], '', trim($rawAmount));
    } elseif (is_float($rawAmount) && floor($rawAmount) === $rawAmount) {
        $amount = (int)$rawAmount;
    }
    $transport = is_string($input['transport'] ?? null) ? $input['transport'] : '';
    if (!isset(TRAVEL_TRANSPORT[$transport])) {
        $errors['transport'] = 'Choose how you travelled.';
    }
    if ($amount === null) {
        $errors['amount'] = 'Enter the amount in shillings, with no decimals.';
    } elseif ($amount < 0 || $amount > TRAVEL_MAX_AMOUNT) {
        $errors['amount'] = 'The amount must be between 0 and ' . number_format(TRAVEL_MAX_AMOUNT) . ' UGX.';
    } elseif ($amount === 0 && !in_array($transport, ['walk', 'own_vehicle', 'other'], true)) {
        $errors['amount'] = 'Enter what you paid.';
    }

    $destination = outreach_text($input['destination'] ?? '', 150);
    if ($destination === '') {
        $errors['destination'] = 'Enter where you went.';
    }
    $purpose = outreach_text($input['purpose'] ?? '', 255);

    $outcome = $input['outcome'] ?? null;
    $outcome = is_string($outcome) && $outcome !== '' ? $outcome : null;
    if ($outcome !== null && !isset(TRAVEL_OUTCOMES[$outcome])) {
        $errors['outcome'] = 'Choose what happened.';
    }
    $outcomeNotes = outreach_notes($input['outcome_notes'] ?? '', 1000);

    [$subjectType, $subjectId] = outreach_subject($conn, $input['subject_type'] ?? '', $input['subject_id'] ?? 0, 'subject', $errors);

    $planItemId = is_numeric($input['plan_item_id'] ?? null) ? (int)$input['plan_item_id'] : 0;
    if ($planItemId > 0) {
        $s = $conn->prepare('SELECT i.id FROM outreach_plan_items i JOIN outreach_plans p ON p.id = i.plan_id WHERE i.id = ? AND p.officer_id = ?');
        $s->bind_param('ii', $planItemId, $officerId);
        $s->execute();
        if (!$s->get_result()->fetch_assoc()) {
            $errors['plan_item_id'] = 'That planned activity was not found in your plans.';
        }
        $s->close();
    }
    if ($errors) {
        throw new OutreachValidation($errors);
    }

    $planItem = $planItemId > 0 ? $planItemId : null;
    $trip = $tripAt->format('Y-m-d H:i:s');
    $s = $conn->prepare('INSERT INTO travel_logs (officer_id, client_key, trip_at, amount, transport, destination, purpose, plan_item_id, subject_type, subject_id, outcome, outcome_notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $s->bind_param('ississsisiss', $officerId, $key, $trip, $amount, $transport, $destination, $purpose, $planItem, $subjectType, $subjectId, $outcome, $outcomeNotes);
    try {
        $s->execute();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) { // the same trip arrived twice at once
            $first = travel_log_by_key($conn, $officerId, $key);
            if ($first) {
                return ['log' => $first, 'duplicate' => true];
            }
        }
        throw $e;
    }
    $id = (int)$s->insert_id;
    $s->close();

    return ['log' => travel_log_get($conn, $officerId, $id) ?? [], 'duplicate' => false];
}

function travel_log_by_key(mysqli $conn, int $officerId, string $key): ?array
{
    $s = $conn->prepare('SELECT id FROM travel_logs WHERE officer_id = ? AND client_key = ?');
    $s->bind_param('is', $officerId, $key);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ? travel_log_get($conn, $officerId, (int)$row['id']) : null;
}

function travel_log_get(mysqli $conn, int $officerId, int $id): ?array
{
    $rows = travel_log_query($conn, 't.officer_id = ? AND t.id = ?', 'ii', [$officerId, $id], 1, 0);
    return $rows[0] ?? null;
}

/**
 * An officer's trips between two dates (inclusive), newest first.
 * @return array{logs: array, has_more: bool, total_amount: int, trip_count: int}
 */
function travel_log_list(mysqli $conn, int $officerId, string $from, string $to, int $offset, int $limit = 30): array
{
    $fromAt = $from . ' 00:00:00';
    $toAt = $to . ' 23:59:59';
    $rows = travel_log_query($conn, 't.officer_id = ? AND t.trip_at BETWEEN ? AND ?', 'iss', [$officerId, $fromAt, $toAt], $limit + 1, $offset);
    $s = $conn->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM travel_logs WHERE officer_id = ? AND trip_at BETWEEN ? AND ?');
    $s->bind_param('iss', $officerId, $fromAt, $toAt);
    $s->execute();
    $sum = $s->get_result()->fetch_assoc();
    $s->close();
    return [
        'logs' => array_slice($rows, 0, $limit),
        'has_more' => count($rows) > $limit,
        'trip_count' => (int)$sum['n'],
        'total_amount' => (int)$sum['total'],
    ];
}

/** @param list<mixed> $params */
function travel_log_query(mysqli $conn, string $where, string $types, array $params, int $limit, int $offset): array
{
    $s = $conn->prepare("
        SELECT t.id, t.client_key, t.trip_at, t.amount, t.transport, t.destination, t.purpose,
               t.plan_item_id, t.subject_type, t.subject_id, t.outcome, t.outcome_notes, t.created_at,
               i.planned_date AS plan_item_date, i.location AS plan_item_location, i.activity AS plan_item_activity
        FROM travel_logs t
        LEFT JOIN outreach_plan_items i ON i.id = t.plan_item_id
        WHERE {$where}
        ORDER BY t.trip_at DESC, t.id DESC
        LIMIT ? OFFSET ?
    ");
    $types .= 'ii';
    $params[] = $limit;
    $params[] = $offset;
    $s->bind_param($types, ...$params);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $names = outreach_subject_names($conn, $rows);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['amount'] = (int)$r['amount'];
        $r['plan_item_id'] = $r['plan_item_id'] !== null ? (int)$r['plan_item_id'] : null;
        $r['subject_id'] = $r['subject_id'] !== null ? (int)$r['subject_id'] : null;
        $r['subject_name'] = $r['subject_type'] ? ($names[$r['subject_type'] . ':' . $r['subject_id']] ?? '') : null;
        $r['purpose'] = (string)($r['purpose'] ?? '');
        $r['outcome_notes'] = (string)($r['outcome_notes'] ?? '');
    }
    return $rows;
}

/* ---------------------------------------------------------------------------
 | Clients and startups an officer can pick
 * ------------------------------------------------------------------------- */

/**
 * Display names for subject_type/subject_id pairs in $rows, keyed "type:id".
 * Only names, never contact or loan details.
 */
function outreach_subject_names(mysqli $conn, array $rows): array
{
    $ids = ['client' => [], 'startup' => []];
    foreach ($rows as $r) {
        if (isset($ids[$r['subject_type'] ?? '']) && (int)$r['subject_id'] > 0) {
            $ids[$r['subject_type']][(int)$r['subject_id']] = true;
        }
    }
    $names = [];
    if ($ids['client']) {
        $list = implode(',', array_map('intval', array_keys($ids['client'])));
        $res = $conn->query("SELECT u.id, TRIM(CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, ''))) AS name FROM user u WHERE u.id IN ({$list})");
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
            $names['client:' . $row['id']] = $row['name'];
        }
    }
    if ($ids['startup']) {
        $list = implode(',', array_map('intval', array_keys($ids['startup'])));
        $res = $conn->query("SELECT id, company_name AS name FROM startups WHERE id IN ({$list})");
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
            $names['startup:' . $row['id']] = (string)$row['name'];
        }
    }
    return $names;
}

/**
 * Clients and startups the current officer may pick, by name: id, type, name
 * and place only. Uses the website's officer scope (officer_client_sql), so
 * the caller must have set it (officer_scope_set_api) first.
 */
function outreach_subject_search(mysqli $conn, string $q, int $limit = 30): array
{
    if (officer_scope_id() <= 0) {
        return [];
    }
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $out = [];

    $clientScope = officer_client_sql('c', 'customer');
    $s = $conn->prepare("
        SELECT u.id, MIN(TRIM(CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, '')))) AS name,
               COALESCE(MIN(c.business_name), '') AS detail, COALESCE(MIN(c.district), '') AS district
        FROM customers c
        JOIN user u ON u.id = c.user_id
        WHERE u.status = 1
          AND (CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, '')) LIKE ? OR c.business_name LIKE ?)
          {$clientScope}
        GROUP BY u.id
        ORDER BY name
        LIMIT ?
    ");
    $s->bind_param('ssi', $like, $like, $limit);
    $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[] = ['type' => 'client', 'id' => (int)$r['id'], 'name' => $r['name'], 'detail' => $r['detail'], 'district' => $r['district']];
    }
    $s->close();

    $startupScope = officer_client_sql('s', 'startup');
    $s = $conn->prepare("
        SELECT s.id, s.company_name AS name, COALESCE(s.company_location, '') AS detail, COALESCE(s.district, '') AS district
        FROM startups s
        WHERE s.company_name LIKE ?
          {$startupScope}
        ORDER BY s.company_name
        LIMIT ?
    ");
    $s->bind_param('si', $like, $limit);
    $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[] = ['type' => 'startup', 'id' => (int)$r['id'], 'name' => (string)$r['name'], 'detail' => $r['detail'], 'district' => $r['district']];
    }
    $s->close();

    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return array_slice($out, 0, $limit);
}

/* ------------------------------------------------------------ my clients --- */

const MY_CLIENTS_PAGE = 30;
const MY_CLIENTS_MAX = 2000;          // an officer's own book; more is a data problem
const MY_CLIENTS_FILTERS = ['all', 'owing', 'overdue'];

/**
 * The officer's own clients and startups (assigned_officer_id = the officer)
 * with each one's current loan, for planning visits. Read-only and narrower
 * than the website's scope: category and district grants are not included.
 *
 * Each row: type, id, name, phone, business, place, and the current loan's
 * status, balance, due date and days overdue. Nothing else about the client
 * (no ID numbers, notes, scores or documents).
 *
 * @return array{clients: array<int, array>, counts: array{all:int, owing:int, overdue:int}, has_more: bool}
 */
function outreach_my_clients(mysqli $conn, int $officerId, string $q, string $filter, int $offset): array
{
    $filter = in_array($filter, MY_CLIENTS_FILTERS, true) ? $filter : 'all';
    $rows = array_merge(my_clients_customers($conn, $officerId), my_clients_startups($conn, $officerId));

    $today = outreach_now()->setTime(0, 0);
    foreach ($rows as &$r) {
        $r += my_clients_loan_view($r['_loan'], $today);
        unset($r['_loan']);
    }
    unset($r);

    $counts = ['all' => count($rows), 'owing' => 0, 'overdue' => 0];
    foreach ($rows as $r) {
        $counts['owing'] += in_array($r['loan_status'], ['OUTSTANDING', 'OVERDUE'], true) ? 1 : 0;
        $counts['overdue'] += $r['loan_status'] === 'OVERDUE' ? 1 : 0;
    }

    $needle = strtolower(trim($q));
    $rows = array_values(array_filter($rows, function (array $r) use ($filter, $needle): bool {
        if ($filter === 'owing' && !in_array($r['loan_status'], ['OUTSTANDING', 'OVERDUE'], true)) {
            return false;
        }
        if ($filter === 'overdue' && $r['loan_status'] !== 'OVERDUE') {
            return false;
        }
        if ($needle === '') {
            return true;
        }
        $digits = preg_replace('/\D+/', '', $needle);
        return str_contains(strtolower($r['name'] . ' ' . $r['business'] . ' ' . $r['place']), $needle)
            || (strlen((string)$digits) >= 3 && str_contains((string)preg_replace('/\D+/', '', $r['phone']), (string)$digits));
    }));

    // Most overdue first, then loans due soonest, then everyone else by name.
    usort($rows, function (array $a, array $b): int {
        $rank = fn(array $r) => match ($r['loan_status']) { 'OVERDUE' => 0, 'OUTSTANDING' => 1, default => 2 };
        return [$rank($a), -$a['days_overdue'], $a['due_date'] ?: '9999', strtolower($a['name'])]
            <=> [$rank($b), -$b['days_overdue'], $b['due_date'] ?: '9999', strtolower($b['name'])];
    });

    $offset = max(0, $offset);
    return [
        'clients' => array_slice($rows, $offset, MY_CLIENTS_PAGE),
        'counts' => $counts,
        'has_more' => count($rows) > $offset + MY_CLIENTS_PAGE,
    ];
}

/** Loan type guard for a loan alias: not an organisation, member or startup loan. */
function my_clients_customer_loan_sql(mysqli $conn, string $alias): string
{
    $sql = '';
    if (loan_table_has_column($conn, 'loan', 'organisation_id')) {
        $sql .= " AND COALESCE({$alias}.organisation_id, 0) = 0";
    }
    if (loan_table_has_column($conn, 'loan', 'client_type')) {
        $sql .= " AND LOWER(TRIM(COALESCE({$alias}.client_type, ''))) NOT IN ('member', 'startup', 'organisation')";
    }
    return $sql;
}

/** The loan to show for a client: an open loan with a balance first, then the latest. Same order as get_client. */
function my_clients_loan_join(string $match): string
{
    return "LEFT JOIN loan l ON l.id = (
            SELECT lx.id FROM loan lx
            WHERE {$match}
            ORDER BY
                CASE WHEN UPPER(COALESCE(lx.status, '')) NOT IN ('CLEARED', 'REJECTED', 'DECLINED', 'DELETED')
                          AND COALESCE(lx.loan_balance, 0) > 0 THEN 0 ELSE 1 END,
                COALESCE(lx.due_date, lx.datetime) DESC,
                lx.id DESC
            LIMIT 1
        )";
}

function my_clients_customers(mysqli $conn, int $officerId): array
{
    $join = my_clients_loan_join('lx.client_id = c.user_id' . my_clients_customer_loan_sql($conn, 'lx'));
    $s = $conn->prepare("
        SELECT u.id, TRIM(CONCAT(COALESCE(u.fname, ''), ' ', COALESCE(u.lname, ''))) AS name,
               COALESCE(c.phone, '') AS phone, COALESCE(c.business_name, '') AS business,
               COALESCE(c.district, '') AS district, COALESCE(c.location, '') AS location,
               l.id AS loan_id, l.status AS loan_db_status, l.loan_balance, l.due_date
        FROM customers c
        JOIN user u ON u.id = c.user_id
        {$join}
        WHERE c.assigned_officer_id = ? AND u.status = 1
        ORDER BY c.id
        LIMIT " . MY_CLIENTS_MAX);
    $s->bind_param('i', $officerId);
    $s->execute();
    $out = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $id = (int)$r['id'];
        if (isset($out[$id])) {
            continue; // a client with two customers rows is listed once
        }
        $out[$id] = [
            'type' => 'client',
            'id' => $id,
            'name' => (string)$r['name'],
            'phone' => (string)$r['phone'],
            'business' => (string)$r['business'],
            'place' => my_clients_place((string)$r['location'], (string)$r['district']),
            '_loan' => $r,
        ];
    }
    $s->close();
    return array_values($out);
}

function my_clients_startups(mysqli $conn, int $officerId): array
{
    $phone = loan_table_has_column($conn, 'startups', 'phone') ? 'COALESCE(s.phone, \'\')' : "''";
    $district = loan_table_has_column($conn, 'startups', 'district') ? 'COALESCE(s.district, \'\')' : "''";
    // Startup loans are only those marked as such: client_id values overlap with customers'.
    $join = 'LEFT JOIN loan l ON 1 = 0';
    if (loan_table_has_column($conn, 'loan', 'client_type')) {
        $link = loan_table_has_column($conn, 'startups', 'startup_id')
            ? '(lx.client_id = s.id OR lx.client_id = s.startup_id)'
            : 'lx.client_id = s.id';
        $join = my_clients_loan_join("LOWER(TRIM(COALESCE(lx.client_type, ''))) = 'startup' AND {$link}");
    }
    $s = $conn->prepare("
        SELECT s.id, COALESCE(s.company_name, '') AS name, {$phone} AS phone,
               {$district} AS district, COALESCE(s.company_location, '') AS location,
               l.id AS loan_id, l.status AS loan_db_status, l.loan_balance, l.due_date
        FROM startups s
        {$join}
        WHERE s.assigned_officer_id = ?
        ORDER BY s.id
        LIMIT " . MY_CLIENTS_MAX);
    $s->bind_param('i', $officerId);
    $s->execute();
    $out = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[] = [
            'type' => 'startup',
            'id' => (int)$r['id'],
            'name' => (string)$r['name'],
            'phone' => (string)$r['phone'],
            'business' => '',
            'place' => my_clients_place((string)$r['location'], (string)$r['district']),
            '_loan' => $r,
        ];
    }
    $s->close();
    return $out;
}

function my_clients_place(string $location, string $district): string
{
    $location = trim($location);
    $district = trim($district);
    if ($location === '' || strcasecmp($location, $district) === 0) {
        return $district;
    }
    return $district === '' || stripos($location, $district) !== false ? $location : "{$location}, {$district}";
}

/**
 * Loan status as get_client works it out (NONE, PENDING, ..., OUTSTANDING,
 * OVERDUE, CLEARED), with the balance, due date and days overdue.
 */
function my_clients_loan_view(array $r, DateTimeImmutable $today): array
{
    $view = ['loan_status' => 'NONE', 'balance' => 0, 'due_date' => '', 'days_overdue' => 0];
    if (empty($r['loan_id'])) {
        return $view;
    }
    $db = strtoupper(trim((string)($r['loan_db_status'] ?? '')));
    $balance = (float)($r['loan_balance'] ?? 0);
    $due = null;
    if (!empty($r['due_date']) && !str_starts_with((string)$r['due_date'], '0000')) {
        $due = (new DateTimeImmutable((string)$r['due_date'], new DateTimeZone(OUTREACH_TZ)))->setTime(0, 0);
    }
    $status = match (true) {
        in_array($db, ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'REJECTED', 'OFFERED', 'APPROVED', 'DECLINED'], true) => $db,
        $db === 'CLEARED', $balance < 1 => 'CLEARED',
        $due !== null && $due < $today => 'OVERDUE',
        default => 'OUTSTANDING',
    };
    $owing = in_array($status, ['OUTSTANDING', 'OVERDUE'], true);
    return [
        'loan_status' => $status,
        'balance' => $owing ? (int)round($balance) : 0,
        'due_date' => $owing && $due ? $due->format('Y-m-d') : '',
        'days_overdue' => $status === 'OVERDUE' ? (int)$due->diff($today)->days : 0,
    ];
}

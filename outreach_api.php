<?php
declare(strict_types=1);

/**
 * Mobile API actions for field outreach (loaded from api.php).
 * Expects respond(), requireAuth() and API_OFFICER_ROLES to exist.
 *
 * Every action here is for loan officers only (role 2). The officer is the
 * token's subject; any officer_id in the request is ignored. The contract is
 * in docs/mobile-api-outreach.md.
 */

require_once __DIR__ . '/includes/outreach.php';

/** Which app experience a role gets. Roles 1 and 6 use the web back office. */
function api_audience(int $role): string
{
    return match ($role) {
        2 => 'staff',
        3, 4 => 'client',
        5 => 'startup',
        7 => 'eso',
        default => 'back_office',
    };
}

/** Any signed-in account: who am I, and which experience do I get. */
function whoami(mysqli $conn, array $user): void
{
    $id = (int)$user['sub'];
    $s = $conn->prepare('SELECT id, role, username, email, fname, lname FROM user WHERE id = ? LIMIT 1');
    $s->bind_param('i', $id);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    respond([
        'status' => 'success',
        'data' => [
            'id' => $id,
            'role' => (int)$row['role'],
            'audience' => api_audience((int)$row['role']),
            'username' => (string)($row['username'] ?? ''),
            'email' => (string)($row['email'] ?? ''),
            'fname' => (string)($row['fname'] ?? ''),
            'lname' => (string)($row['lname'] ?? ''),
        ],
    ]);
}

/** Verifies an officer token and binds the website's officer scope to it. */
function outreach_officer(mysqli $conn): int
{
    $user = requireAuth(API_OFFICER_ROLES);
    $officerId = (int)$user['sub'];
    officer_scope_set_api($officerId);
    try {
        outreach_ensure_schema($conn);
    } catch (Throwable $e) {
        error_log('outreach_ensure_schema failed: ' . $e->getMessage());
        respond(['status' => 'error', 'message' => 'Something went wrong. Please try again.', 'data' => null], 500);
    }
    return $officerId;
}

/** Runs an action, turning validation and conflicts into 422 / 409 / 404. */
function outreach_run(callable $fn): void
{
    try {
        $fn();
    } catch (OutreachValidation $e) {
        respond(['status' => 'error', 'message' => $e->getMessage(), 'code' => 'validation', 'errors' => $e->errors, 'data' => null], 422);
    } catch (OutreachConflict $e) {
        if (!empty($e->data['not_found'])) {
            respond(['status' => 'error', 'message' => $e->getMessage(), 'code' => 'not_found', 'data' => null], 404);
        }
        respond(['status' => 'error', 'message' => $e->getMessage(), 'code' => 'conflict', 'data' => $e->data], 409);
    } catch (Throwable $e) {
        error_log('Outreach API failed: ' . $e->getMessage());
        respond(['status' => 'error', 'message' => 'Something went wrong. Please try again.', 'code' => 'server', 'data' => null], 500);
    }
}

/** Lists and labels the app shows in pickers, so the server owns the codes. */
function officer_outreach_options(mysqli $conn, array $input): void
{
    outreach_officer($conn);
    $pairs = fn(array $map) => array_map(fn($k, $v) => ['code' => $k, 'label' => $v], array_keys($map), $map);
    $thisWeek = outreach_week_start(outreach_now());
    respond(['status' => 'success', 'data' => [
        'activities' => $pairs(OUTREACH_ACTIVITIES),
        'transport' => $pairs(TRAVEL_TRANSPORT),
        'outcomes' => $pairs(TRAVEL_OUTCOMES),
        'max_amount' => TRAVEL_MAX_AMOUNT,
        'max_age_days' => TRAVEL_MAX_AGE_DAYS,
        'this_week_start' => $thisWeek->format('Y-m-d'),
        'earliest_week_start' => $thisWeek->modify('-' . OUTREACH_EDITABLE_PAST_WEEKS . ' week')->format('Y-m-d'),
        'latest_week_start' => $thisWeek->modify('+' . OUTREACH_MAX_FUTURE_WEEKS . ' week')->format('Y-m-d'),
        'server_time' => outreach_now()->format('Y-m-d H:i:s'),
    ]]);
}

function officer_get_plan(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $date = outreach_date($input['week_start'] ?? '') ?? outreach_now();
        $week = outreach_week_start($date);
        respond(['status' => 'success', 'data' => [
            'week_start' => $week->format('Y-m-d'),
            'editable' => outreach_editable_week($week),
            'plan' => outreach_plan_get($conn, $officerId, $week->format('Y-m-d')),
        ]]);
    });
}

function officer_list_plans(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $offset = max(0, (int)($input['offset'] ?? 0));
        [$plans, $hasMore] = outreach_plan_list($conn, $officerId, $offset);
        respond(['status' => 'success', 'data' => ['plans' => $plans, 'offset' => $offset, 'has_more' => $hasMore]]);
    });
}

function officer_save_plan(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $created = !is_numeric($input['plan_id'] ?? null) || (int)$input['plan_id'] === 0;
        $plan = outreach_plan_save($conn, $officerId, $input);
        respond(['status' => 'success', 'message' => $created ? 'Plan saved' : 'Plan updated', 'data' => ['plan' => $plan]], $created ? 201 : 200);
    });
}

function officer_search_subjects(mysqli $conn, array $input): void
{
    outreach_officer($conn);
    outreach_run(function () use ($conn, $input) {
        $q = outreach_text($input['q'] ?? '', 60);
        respond(['status' => 'success', 'data' => ['results' => outreach_subject_search($conn, $q)]]);
    });
}

/** The officer's own clients and startups with each one's current loan. Read-only. */
function officer_my_clients(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $offset = max(0, (int)($input['offset'] ?? 0));
        $result = outreach_my_clients($conn, $officerId, outreach_text($input['q'] ?? '', 60), (string)($input['filter'] ?? 'all'), $offset);
        respond(['status' => 'success', 'data' => $result + ['offset' => $offset]]);
    });
}

function officer_add_travel_log(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $result = travel_log_add($conn, $officerId, $input);
        respond([
            'status' => 'success',
            'message' => $result['duplicate'] ? 'Trip already saved' : 'Trip saved',
            'data' => ['log' => $result['log'], 'duplicate' => $result['duplicate']],
        ], $result['duplicate'] ? 200 : 201);
    });
}

function officer_get_travel_logs(mysqli $conn, array $input): void
{
    $officerId = outreach_officer($conn);
    outreach_run(function () use ($conn, $officerId, $input) {
        $now = outreach_now();
        $from = outreach_date($input['from'] ?? '') ?? $now->modify('first day of this month');
        $to = outreach_date($input['to'] ?? '') ?? $now;
        if ($from > $to) {
            throw new OutreachValidation(['from' => 'The start date must be before the end date.']);
        }
        if ($from->diff($to)->days > 366) {
            throw new OutreachValidation(['from' => 'Choose a period of at most a year.']);
        }
        $offset = max(0, (int)($input['offset'] ?? 0));
        $list = travel_log_list($conn, $officerId, $from->format('Y-m-d'), $to->format('Y-m-d'), $offset);
        respond(['status' => 'success', 'data' => [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'offset' => $offset,
        ] + $list]);
    });
}

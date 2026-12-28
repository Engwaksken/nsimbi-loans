<?php
declare(strict_types=1);

/*
 * Payment reminders, once a day (cron/payment_reminders.php):
 *  - clients get an SMS every day from sms_settings.remind_days before a payment
 *    is due until it is paid or the due date passes;
 *  - those with the app get a phone notification on the same days (includes/push.php);
 *  - everyone with an account gets one notice per payment, under the bell on the
 *    website and in the app (includes/client_notices.php);
 *  - on Mondays, admins and loan officers get an email of everyone due that week;
 *  - admins and loan officers get an email of who is late or at risk of it.
 * Officers get the loans they can see in the admin area; admins get all of them.
 *
 * At risk: a payment falls due within 7 days and the client has paid late
 * before, or it is due within REMINDER_RISK_DAYS days and still not paid.
 *
 * sms_log and client_nudges record what went out, so running again (Run now,
 * or staff page loads when the cron job isn't set up) never repeats anything.
 */

require_once __DIR__ . '/loan_repayments.php';
require_once __DIR__ . '/loan_notifications.php';
require_once __DIR__ . '/bookkeeping_nudge.php'; // client_nudges: who got what
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/push.php';

const REMINDER_RISK_DAYS = 2;
const REMINDER_EMAIL_ROWS = 200;

/** Name, phone and officer for a loan from repayment_open_loans(). */
function reminder_contact(mysqli $conn, array $loan): array
{
    [$kind, $id] = officer_loan_client($conn, $loan);
    $phone = '';
    if ($kind !== '') {
        $key = in_array($kind, ['customer', 'member'], true) ? 'user_id' : 'id';
        $row = $conn->query('SELECT phone FROM `' . OFFICER_CLIENT_TABLES[$kind] . "` WHERE {$key} = {$id} LIMIT 1")->fetch_assoc();
        $phone = trim((string)($row['phone'] ?? ''));
    }
    // The number the loan was paid to, when the client's own is missing or unusable.
    if (yo_msisdn($phone) === '' && yo_msisdn((string)($loan['phone'] ?? '')) !== '') {
        $phone = trim((string)$loan['phone']);
    }
    return ['kind' => $kind, 'client' => $id, 'phone' => $phone,
        'name' => loan_borrower($conn, ['client_type' => $kind ?: ($loan['client_type'] ?? '')] + $loan)['name']];
}

/** The SMS for one payment. */
function reminder_text(string $template, string $name, int $loanId, array $state): string
{
    $days = $state['days_to_due'];
    return strtr($template, [
        '{name}'    => explode(' ', trim($name))[0],
        '{amount}'  => loan_money(ceil($state['next_amount'])),
        '{balance}' => loan_money(ceil($state['balance'])),
        '{date}'    => date('j M Y', strtotime($state['next_due'])),
        '{when}'    => $days <= 0 ? 'today' : ($days === 1 ? 'tomorrow' : "in {$days} days"),
        '{loan}'    => '#' . $loanId,
    ]);
}

/** Is a reminder due today for a loan from repayment_open_loans()? */
function reminder_is_due(array $loan, int $remindDays): bool
{
    $state = $loan['state'];
    return $state['next_due'] !== '' && $state['days_to_due'] <= $remindDays && $state['next_amount'] >= 1
        && $loan['slips_waiting'] < $state['next_amount']; // else they have sent a slip we have not checked yet
}

/** The account that signs in to the app for a loan; 0 when there is none (organisations). */
function reminder_app_user(mysqli $conn, array $loan): int
{
    [$kind, $id] = officer_loan_client($conn, $loan);
    return match ($kind) {
        'customer', 'member' => (int)$id,
        'startup' => (int)(loan_startup($conn, (int)$id)['startup_id'] ?? 0),
        default => 0,
    };
}

/** Title and text of the phone notification for one payment. @return array{0:string, 1:string} */
function reminder_push_text(int $loanId, array $state): array
{
    $days = $state['days_to_due'];
    return ['Loan payment due ' . ($days <= 0 ? 'today' : ($days === 1 ? 'tomorrow' : "in {$days} days")),
        loan_money(ceil($state['next_amount'])) . " for loan #{$loanId} is due on " . date('j M Y', strtotime($state['next_due'])) . '. Tap to open the app and pay.'];
}

/** One notice per payment, on its first reminder day, for borrowers who can sign in. Returns how many were added. */
function reminder_record_notices(mysqli $conn, array $s, array $loans): int
{
    bookkeeping_nudge_ensure_schema($conn);
    $added = 0;
    foreach ($loans as $loan) {
        if (!reminder_is_due($loan, $s['remind_days'])) {
            continue;
        }
        $id = (int)$loan['id'];
        try {
            $userId = reminder_app_user($conn, $loan);
            if ($userId <= 0) {
                continue;
            }
            $kind = "notice_due:{$id}";
            $payment = str_replace('-', '', $loan['state']['next_due']);
            $claim = $conn->prepare('INSERT IGNORE INTO client_nudges (user_id, kind, week_key) VALUES (?, ?, ?)');
            $claim->bind_param('iss', $userId, $kind, $payment);
            $claim->execute();
            $claimed = $claim->affected_rows > 0;
            $claim->close();
            if (!$claimed) {
                continue;
            }
            $date = date('j M Y', strtotime($loan['state']['next_due']));
            $added += loan_client_notice_record($conn, $userId, $id, 'payment_due', "Loan payment due on {$date}",
                loan_money(ceil($loan['state']['next_amount'])) . " for loan #{$id} is due on {$date}.") > 0 ? 1 : 0;
        } catch (Throwable $e) {
            error_log("Payment notice for loan #{$id} failed: " . $e->getMessage());
        }
    }
    return $added;
}

/**
 * Today's phone notifications. Independent of SMS: a client may get both.
 *
 * @return array{on:bool, sent:int, failed:int, left:bool} loans; left: more can be sent today
 */
function reminder_send_push(mysqli $conn, array $s, array $loans, string $today, int $limit): array
{
    $c = push_credentials();
    $out = ['on' => $c !== null, 'sent' => 0, 'failed' => 0, 'left' => false];
    if ($c === null) {
        return $out;
    }
    push_ensure_schema($conn);
    bookkeeping_nudge_ensure_schema($conn);
    $users = array_flip(array_column($conn->query('SELECT DISTINCT p.user_id FROM push_tokens p INNER JOIN user u ON u.id = p.user_id
        WHERE COALESCE(u.status, 1) = 1 AND u.role IN (' . implode(',', PUSH_ROLES) . ')')->fetch_all(MYSQLI_ASSOC), 'user_id'));
    $day = str_replace('-', '', $today);
    $row = 0;
    foreach ($loans as $loan) {
        if (!reminder_is_due($loan, $s['remind_days'])) {
            continue;
        }
        $id = (int)$loan['id'];
        $kind = "push_due:{$id}";
        $userId = 0;
        $claimed = false;
        try {
            $userId = reminder_app_user($conn, $loan);
            if (!isset($users[$userId])) {
                continue;
            }
            if ($out['sent'] + $out['failed'] >= $limit) {
                $out['left'] = true;
                break;
            }
            $claim = $conn->prepare('INSERT IGNORE INTO client_nudges (user_id, kind, week_key) VALUES (?, ?, ?)');
            $claim->bind_param('iss', $userId, $kind, $day);
            $claim->execute();
            $claimed = $claim->affected_rows > 0;
            $claim->close();
            if (!$claimed) {
                continue; // already done today
            }
            [$title, $body] = reminder_push_text($id, $loan['state']);
            $r = push_send($conn, $c, $userId, $title, $body, "loan-{$id}", ['type' => 'payment_due', 'loan_id' => $id]);
        } catch (Throwable $e) {
            $r = ['sent' => 0, 'failed' => 1, 'error' => $e->getMessage()];
        }
        if ($r['sent'] > 0) {
            $out['sent']++;
            $row = 0;
        } elseif ($r['failed'] > 0) {
            error_log("Phone notification for loan #{$id} failed: {$r['error']}");
            if ($claimed) { // let the next run try again
                $undo = $conn->prepare('DELETE FROM client_nudges WHERE user_id = ? AND kind = ? AND week_key = ?');
                $undo->bind_param('iss', $userId, $kind, $day);
                $undo->execute();
                $undo->close();
            }
            $out['failed']++;
            if (++$row >= 3) {
                $out['left'] = true;
                break;
            }
        }
    }
    return $out;
}

/**
 * Today's SMS reminders. Stops after 3 failures in a row (no credit, wrong key).
 *
 * @return array{sent:int, failed:int, left:bool} left: more can be sent today
 */
function reminder_send_sms(mysqli $conn, array $s, array $loans, string $today, int $limit): array
{
    $out = ['sent' => 0, 'failed' => 0, 'left' => false];
    if (!$s['enabled'] || sms_settings_problem($s) !== '') {
        return $out;
    }
    $row = 0;
    foreach ($loans as $loan) {
        $state = $loan['state'];
        if (!reminder_is_due($loan, $s['remind_days'])) {
            continue;
        }
        if ($out['sent'] + $out['failed'] >= $limit) {
            $out['left'] = true;
            break;
        }
        $id = (int)$loan['id'];
        $who = null;
        try {
            $who = reminder_contact($conn, $loan);
            $r = sms_send($conn, $s, $who['phone'], reminder_text($s['reminder_text'], $who['name'], $id, $state), 'payment_due', $id, "due:{$id}:{$today}");
        } catch (Throwable $e) {
            error_log("Payment reminder for loan #{$id} failed: " . $e->getMessage());
            $r = ['status' => 'FAILED', 'detail' => ''];
        }
        if ($r === null) {
            continue; // already done today
        }
        if ($r['status'] === 'SENT') {
            $out['sent']++;
            $row = 0;
            continue;
        }
        $out['failed']++;
        // A bad phone number says nothing about the provider.
        $row += yo_msisdn($who['phone'] ?? '') !== '' ? 1 : 0;
        if ($row >= 3) {
            $out['left'] = true;
            break;
        }
    }
    return $out;
}

/** Why a loan that is not late yet may become late ('' when it isn't at risk). */
function reminder_risk(mysqli $conn, array $loan, array $who): string
{
    $state = $loan['state'];
    if ($state['days_late'] > 0 || $state['next_due'] === '' || $state['days_to_due'] > 7) {
        return '';
    }
    $record = repayment_client_record($conn, $who['kind'], $who['client']);
    if ($record['level'] === 'late') {
        return $record['late_loans'] ? 'Late on another loan' : 'Defaulted before';
    }
    if ($record['late'] > 0) {
        return "Paid late {$record['late']} of {$record['judged']} times";
    }
    return $state['days_to_due'] <= REMINDER_RISK_DAYS ? 'Due very soon, not paid yet' : '';
}

/** Email table. $rows: lists of cells matching $heads; the first cell links to the loan. */
function reminder_table(array $heads, array $rows): string
{
    $html = '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px;margin:8px 0 16px;width:100%"><tr>';
    foreach ($heads as $head) {
        $html .= '<th align="left" style="border-bottom:2px solid #ddd;color:#667">' . loan_notify_e($head) . '</th>';
    }
    $html .= '</tr>';
    foreach (array_slice($rows, 0, REMINDER_EMAIL_ROWS) as $cells) {
        $html .= '<tr>';
        foreach ($cells as $i => $cell) {
            $cell = loan_notify_e((string)$cell);
            if ($i === 0) {
                $cell = '<a href="' . loan_notify_e(loan_notify_admin_url('view_loan.php?id=' . (int)ltrim($cells[0], '#'))) . '">' . $cell . '</a>';
            }
            $html .= '<td style="border-bottom:1px solid #eee">' . $cell . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table>';
    $more = count($rows) - REMINDER_EMAIL_ROWS;
    return $html . ($more > 0 ? "<p>And {$more} more in the admin area.</p>" : '');
}

/** Monday's email: everyone with a payment due this week. Null when nobody has. @return ?array{0:string, 1:string} subject, html */
function reminder_week_email(array $loans, string $today): ?array
{
    $day = new DateTimeImmutable($today);
    $from = $day->modify('monday this week')->format('Y-m-d');
    $to = $day->modify('sunday this week')->format('Y-m-d');
    $rows = [];
    $total = 0.0;
    foreach ($loans as $loan) {
        $state = $loan['state'];
        // Unpaid and falling due this week (a payment due yesterday still belongs to the week).
        $due = array_filter($state['installments'], static fn(array $i): bool => $i['paid_on'] === null && $i['due'] >= $from && $i['due'] <= $to);
        if (!$due) {
            continue;
        }
        $first = reset($due)['due'];
        $amount = repayment_due_by($state, $to);
        $total += $amount;
        $rows[$first . sprintf('%010d', $loan['id'])] = ['#' . $loan['id'], $loan['who']['name'], $loan['who']['phone'] ?: '-', date('D j M', strtotime($first)),
            loan_money($amount), $state['late_amount'] > 0 ? loan_money($state['late_amount']) : '-', $loan['officer']];
    }
    if (!$rows) {
        return null;
    }
    ksort($rows);
    $span = date('j M', strtotime($from)) . ' - ' . date('j M Y', strtotime($to));
    $html = '<p><strong>' . count($rows) . '</strong> payment(s) are due this week (' . $span . '), <strong>' . loan_money($total) . '</strong> in total.</p>'
        . reminder_table(['Loan', 'Client', 'Phone', 'Due', 'To pay this week', 'Of which late', 'Officer'], array_values($rows));
    return ['Payments due this week: ' . count($rows) . " ({$span})",
        loan_notify_layout('Payments due this week', $html, 'Open outstanding loans', loan_notify_admin_url('outstanding.php'))];
}

/** Who is late and who may become late. Null when nobody is. @return ?array{0:string, 1:string} subject, html */
function reminder_late_email(array $loans): ?array
{
    $late = $risk = [];
    usort($loans, static fn(array $a, array $b): int => [$b['state']['days_late'], $a['state']['days_to_due']] <=> [$a['state']['days_late'], $b['state']['days_to_due']]);
    foreach ($loans as $loan) {
        $state = $loan['state'];
        $start = ['#' . $loan['id'], $loan['who']['name'], $loan['who']['phone'] ?: '-'];
        if ($state['days_late'] > 0) {
            $late[] = [...$start, $state['days_late'] . ' day' . ($state['days_late'] === 1 ? '' : 's'), loan_money($state['late_amount']),
                loan_money($state['balance']), $loan['slips_waiting'] > 0 ? loan_money($loan['slips_waiting']) . ' slip to check' : '-', $loan['officer']];
        } elseif ($loan['risk'] !== '') {
            $risk[] = [...$start, date('D j M', strtotime($state['next_due'])), loan_money($state['next_amount']), $loan['risk'], $loan['officer']];
        }
    }
    if (!$late && !$risk) {
        return null;
    }
    $html = $late ? '<p><strong>Late (' . count($late) . ')</strong></p>'
        . reminder_table(['Loan', 'Client', 'Phone', 'Late by', 'Late amount', 'Loan balance', 'Note', 'Officer'], $late) : '<p>Nobody is late.</p>';
    $html .= $risk ? '<p><strong>At risk of being late (' . count($risk) . ')</strong></p>'
        . reminder_table(['Loan', 'Client', 'Phone', 'Due', 'To pay', 'Why', 'Officer'], $risk) : '';
    return ['Late payments: ' . count($late) . ' late, ' . count($risk) . ' at risk',
        loan_notify_layout('Late payments', $html, 'Open overdue loans', loan_notify_admin_url('overdue.php'))];
}

/** Ids of $loans the officer may see in the admin area. */
function reminder_officer_loan_ids(mysqli $conn, int $officerId, array $loans): array
{
    if (!$loans) {
        return [];
    }
    $before = (int)($GLOBALS['officer_api_scope_id'] ?? 0);
    officer_scope_set_api($officerId);
    try {
        $result = $conn->query('SELECT l.id FROM loan l WHERE l.id IN (' . implode(',', array_map('intval', array_column($loans, 'id'))) . ')' . officer_loan_sql('l'));
        return array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'id'));
    } finally {
        officer_scope_set_api($before);
    }
}

/**
 * The staff emails due today. @return array{sent:int, failed:int}
 */
function reminder_send_staff_emails(mysqli $conn, array $s, array $loans, string $today): array
{
    $out = ['sent' => 0, 'failed' => 0];
    $weekday = (int)date('N', strtotime($today));
    if ($weekday > 5) {
        return $out;
    }
    $kinds = [];
    if ($s['staff_weekly']) {
        // Monday's email, or the first weekday the job runs if Monday was missed.
        $kinds['staff_week_due'] = bookkeeping_nudge_week(strtotime($today));
    }
    if (match ($s['staff_late']) { 'weekdays' => true, 'twice' => in_array($weekday, [1, 4], true), 'weekly' => $weekday === 1, default => false }) {
        $kinds['staff_late'] = str_replace('-', '', $today);
    }
    if (!$kinds) {
        return $out;
    }
    bookkeeping_nudge_ensure_schema($conn);
    $officers = officer_list($conn);
    $prepared = false;
    $staff = array_merge(loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ADMIN),
        array_map(static fn(array $p): array => $p + ['officer' => true], loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_OFFICER)));
    foreach ($staff as $person) {
        if (!notification_email_allowed($conn, $person['id'])) {
            continue;
        }
        $mine = null;
        foreach ($kinds as $kind => $key) {
            $claim = $conn->prepare('INSERT IGNORE INTO client_nudges (user_id, kind, week_key) VALUES (?, ?, ?)');
            $claim->bind_param('iss', $person['id'], $kind, $key);
            $claim->execute();
            $claimed = $claim->affected_rows > 0;
            $claim->close();
            if (!$claimed) {
                continue;
            }
            $ok = false;
            try {
                if (!$prepared) {
                    foreach ($loans as &$loan) {
                        $loan['who'] = reminder_contact($conn, $loan);
                        $loan['risk'] = reminder_risk($conn, $loan, $loan['who']);
                        $loan['officer'] = $officers[(int)($loan['assigned_officer_id'] ?? 0)] ?? '-';
                    }
                    unset($loan);
                    $prepared = true;
                }
                if ($mine === null) {
                    $ids = empty($person['officer']) ? null : array_flip(reminder_officer_loan_ids($conn, $person['id'], $loans));
                    $mine = $ids === null ? $loans : array_values(array_filter($loans, static fn(array $l): bool => isset($ids[(int)$l['id']])));
                }
                $email = $kind === 'staff_week_due' ? reminder_week_email($mine, $today) : reminder_late_email($mine);
                $ok = $email === null || loan_notify_send($person['email'], $email[0], $email[1]);
                $out['sent'] += $ok && $email !== null ? 1 : 0;
            } catch (Throwable $e) {
                error_log("Payment email {$kind} to user #{$person['id']} failed: " . $e->getMessage());
            }
            if (!$ok) {
                // Not sent: let the next run try again.
                $out['failed']++;
                $undo = $conn->prepare('DELETE FROM client_nudges WHERE user_id = ? AND kind = ? AND week_key = ?');
                $undo->bind_param('iss', $person['id'], $kind, $key);
                $undo->execute();
                $undo->close();
            }
        }
    }
    return $out;
}

/** Send whatever is due today and not sent yet; returns a one-line summary. */
function payment_reminders_run(mysqli $conn, int $smsLimit = 2000, ?string $today = null): string
{
    $today ??= repayment_today();
    organisations_ensure_table($conn);
    officer_assignment_ensure_schema($conn);
    $s = sms_settings($conn);
    $loans = repayment_open_loans($conn, $today);
    $mail = reminder_send_staff_emails($conn, $s, $loans, $today);
    $sms = reminder_send_sms($conn, $s, $loans, $today, $smsLimit);
    $push = reminder_send_push($conn, $s, $loans, $today, $smsLimit);
    reminder_record_notices($conn, $s, $loans);
    if (!$sms['left'] && !$sms['failed'] && !$push['left'] && !$push['failed'] && !$mail['failed']) {
        app_setting_set($conn, 'payment_reminders_done', $today, 0);
    }
    return "Payment SMS: {$sms['sent']} sent, {$sms['failed']} failed" . ($s['enabled'] ? '' : ' (SMS is off)')
        . '. Phone notifications: ' . ($push['on'] ? "{$push['sent']} sent, {$push['failed']} failed" : 'not set up')
        . ". Staff emails: {$mail['sent']} sent, {$mail['failed']} failed.";
}

/**
 * From staff page loads, for when the cron job isn't set up: between 08:00 and
 * 18:00, at most every 15 minutes until today's reminders are done.
 */
function payment_reminders_maybe_run(mysqli $conn): void
{
    try {
        $hour = (int)(new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala')))->format('G');
        if ($hour < 8 || $hour >= 18 || app_setting_get($conn, 'payment_reminders_done') === repayment_today()
            || (int)app_setting_get($conn, 'payment_reminders_last_try', '0') > time() - 900) {
            return;
        }
        app_setting_set($conn, 'payment_reminders_last_try', (string)time(), 0);
        loan_notify_defer(static function () use ($conn): void {
            @set_time_limit(300);
            payment_reminders_run($conn, 25);
        });
    } catch (Throwable $e) {
        error_log('Payment reminders check failed: ' . $e->getMessage());
    }
}

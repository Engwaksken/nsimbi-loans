<?php
declare(strict_types=1);

/**
 * Staff notifications for loan applications and registrations. Each staff
 * recipient gets an email and an in-app notification (the bell in the
 * admin header, table `notifications`).
 *
 *  - New request          -> every active administrator (role 1), the loan's
 *                            assigned officer (e.g. Ruth Musiimenta for
 *                            Mbarara) and the lead
 *                            loan officer, Esther Kayondo.
 *  - Approved / rejected  -> Esther Kayondo, the assigned loan officer and
 *                            every active accountant (role 6).
 *  - Ready to disburse    -> every active accountant, when a client accepts an
 *                            offer (loan_notify_ready_to_disburse()) or a top-up
 *                            is approved (loan_notify_topup_approved()).
 *  Accountants get approval and ready-to-disburse emails even if they turned
 *  email notifications off: they have to send the money.
 *  - More info requested  -> the assigned loan officer, with what is needed.
 *  - New registration     -> Esther Kayondo, the officer for the registrant's
 *                            district (e.g. Ruth Musiimenta for Mbarara), plus
 *                            whichever roles the caller names.
 *
 * Client emails:
 *  - Application received -> the client, with the steps ahead and a link to
 *    track it in their account (loan_notify_client_received()). Later steps
 *    (more info, offer, approval, rejection, disbursement) are emailed where
 *    they happen, each with the same tracking link (loan_notify_track_html()).
 *    Only the application-received email checks the client's email preference
 *    here; see notification_preferences.php for the paths that do and don't.
 *
 * Emails are queued and sent after the response has gone back to the browser
 * or app, so SMTP never slows a request down. Each job re-reads the loan
 * first, so a request whose transaction was rolled back sends nothing.
 * Failures are logged and never break the caller.
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/notification_preferences.php'; // each user's email / in-app choices

const LOAN_NOTIFY_ROLE_ADMIN      = 1;
const LOAN_NOTIFY_ROLE_OFFICER    = 2;
const LOAN_NOTIFY_ROLE_ACCOUNTANT = 6; // role 5 is startups

/** Lead loan officer: receives every new request, registration and decision. */
const LOAN_NOTIFY_LEAD_OFFICER = 'Esther Kayondo';

/* ---------------------------------------------------------------------------
 | Public entry points
 * ------------------------------------------------------------------------- */

/** Tell administrators and Esther Kayondo about a new loan request (call once the loan exists). */
function loan_notify_new_request(mysqli $conn, int $loanId): void
{
    static $queued = [];
    if ($loanId <= 0 || isset($queued[$loanId])) {
        return;
    }
    $queued[$loanId] = true;

    // Whoever created the request (e.g. an admin keying it in) doesn't need an alert about it.
    $actorId = (int)($_SESSION['user_id'] ?? 0);

    loan_notify_defer(static function () use ($conn, $loanId, $actorId): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan || strtoupper(trim((string)($loan['status'] ?? ''))) !== 'PENDING') {
            return; // rolled back, or not actually a pending request
        }

        // Admins, Esther Kayondo, and the loan's own officer from the district
        // rules (e.g. Ruth Musiimenta for Mbarara).
        $officer = loan_notify_user($conn, (int)($loan['assigned_officer_id'] ?? 0));
        $recipients = loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ADMIN);
        if ($lead = loan_notify_lead_officer($conn)) {
            $recipients[] = $lead;
        }
        if ($officer) {
            $recipients[] = $officer;
        }
        $recipients = array_filter($recipients, static fn(array $u): bool => $u['id'] !== $actorId);
        if (!$recipients) {
            error_log("Loan #{$loanId}: no administrator or loan officer to alert about the new request.");
            return;
        }

        $rows = loan_notify_summary_rows($loan);
        $rows['Assigned officer'] = $officer ? $officer['name'] : 'Not yet assigned';
        $amount = loan_notify_money(loan_notify_requested($loan));

        $subject = "New loan request #{$loanId} - {$loan['_client_name']} ({$amount})";
        $html = loan_notify_layout(
            'New loan request',
            '<p>A new loan application is waiting for review.</p>' . loan_notify_table($rows),
            'Review pending loans',
            loan_notify_admin_url('pending_loans.php')
        );

        loan_notify_staff($conn, $recipients, $subject, $html, [
            'loan_id' => $loanId,
            'type'    => 'loan_request',
            'title'   => 'New Loan Request',
            'message' => "Loan #{$loanId}: {$loan['_client_name']} requested {$amount}.",
        ]);
    });
}

/** Email the client that their application was received and how to track it. */
function loan_notify_client_received(mysqli $conn, int $loanId): void
{
    static $queued = [];
    if ($loanId <= 0 || isset($queued[$loanId])) {
        return;
    }
    $queued[$loanId] = true;

    loan_notify_defer(static function () use ($conn, $loanId): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan || strtoupper(trim((string)($loan['status'] ?? ''))) !== 'PENDING') {
            return; // rolled back, or not actually a pending request
        }
        $email = $loan['_client_email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (!notification_email_allowed($conn, (int)$loan['_client_user_id'])) {
            return; // the client has turned off email notifications
        }

        $rows = ['Application' => '#' . $loanId, 'Amount requested' => loan_notify_money(loan_notify_requested($loan))];
        if (trim((string)($loan['loan_product_name'] ?? '')) !== '') {
            $rows['Loan product'] = (string)$loan['loan_product_name'];
        }
        $period = (int)($loan['loan_period'] ?? 0);
        if ($period > 0) {
            $unit = strtolower(trim((string)($loan['loan_period_unit'] ?? ''))) ?: 'month';
            $rows['Period'] = $period . ' ' . $unit . ($period === 1 ? '' : 's');
        }
        $rows['Submitted'] = (string)($loan['datetime'] ?? '') ?: date('Y-m-d H:i');
        $rows['Status'] = 'Received - waiting for review';

        $steps = [
            ['Application received', true],
            ['Review by our loan team (we may ask you for more information)', false],
            [$loan['client_type'] === 'customer' ? 'Loan offer - you accept or decline it' : 'Decision on your application', false],
            ['Money sent to you', false],
        ];
        $list = '<ol style="padding-left:18px;margin:8px 0 12px">';
        foreach ($steps as [$label, $done]) {
            $list .= '<li style="margin:4px 0' . ($done ? ';color:#15803d;font-weight:bold' : '') . '">'
                . loan_notify_e($label) . ($done ? ' &#10003;' : '') . '</li>';
        }
        $list .= '</ol>';

        $first = trim(explode(' ', $loan['_client_name'])[0] ?? '') ?: 'there';
        $html = loan_notify_layout(
            'We received your loan application',
            '<p>Dear ' . loan_notify_e($first) . ',</p>'
                . '<p>Thank you for applying. Your loan application #' . $loanId . ' has been received.</p>'
                . loan_notify_table($rows)
                . '<p><strong>What happens next</strong></p>' . $list
                . '<p>We will email you at each step.'
                . (loan_notify_track_url($loan['client_type']) !== '' ? ' You can also follow your application at any time in your account.' : '')
                . '</p>',
            'Track your application',
            loan_notify_track_url($loan['client_type'])
        );
        loan_notify_send($email, "Loan application #{$loanId} received - Nsimbi Impact", $html);
    });
}

/** Where a client follows their loan, by client type ('' for organisations, which have no portal). */
function loan_notify_track_url(string $clientType): string
{
    $path = match (strtolower(trim($clientType))) {
        'member'       => 'staff/pending_loans.php',
        'startup'      => 'startups/loans.php',
        'organisation' => '',
        default        => 'clients/my_loans.php',
    };
    if ($path === '') {
        return '';
    }
    $base = getenv('SITE_URL') ?: (defined('SITE_URL') ? (string)constant('SITE_URL') : 'https://nsimbiimpact.com');
    return rtrim($base, '/') . '/' . $path;
}

/** "Track your application" paragraph for client emails sent elsewhere. */
function loan_notify_track_html(string $clientType): string
{
    $url = loan_notify_track_url($clientType);
    if ($url === '') {
        return '';
    }
    return '<p>Follow your application in your account: <a href="' . loan_notify_e($url) . '">' . loan_notify_e($url) . '</a></p>';
}

/**
 * Email staff about a review decision (call after the decision is committed).
 *
 * @param string $action approve|reject|request_info
 * @param array  $details comments, reason, info_details, offer_amount, new_status
 */
function loan_notify_decision(mysqli $conn, int $loanId, string $action, array $details = []): void
{
    if ($loanId <= 0 || !in_array($action, ['approve', 'reject', 'request_info'], true)) {
        return;
    }
    $reviewer = trim((string)($_SESSION['fname'] ?? '') . ' ' . (string)($_SESSION['lname'] ?? ''));
    $reviewerId = (int)($_SESSION['user_id'] ?? 0);

    loan_notify_defer(static function () use ($conn, $loanId, $action, $details, $reviewer, $reviewerId): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan) {
            return;
        }
        if ($reviewer === '' && $reviewerId > 0) {
            $reviewer = loan_notify_user($conn, $reviewerId)['name'] ?? '';
        }

        $officer = loan_notify_user($conn, (int)($loan['assigned_officer_id'] ?? 0));
        $client = $loan['_client_name'];
        $rows = loan_notify_summary_rows($loan);
        $rows['Assigned officer'] = $officer ? $officer['name'] : 'None';
        if ($reviewer !== '') {
            $rows['Reviewed by'] = $reviewer;
        }
        $comments = trim((string)($details['comments'] ?? ''));
        $url = loan_notify_admin_url('view_loan.php?id=' . $loanId);

        if ($action === 'approve') {
            $offer = (float)($details['offer_amount'] ?? 0);
            $isOffer = strtoupper((string)($details['new_status'] ?? $loan['status'] ?? '')) === 'OFFERED';
            if ($offer > 0) {
                $rows[$isOffer ? 'Amount offered' : 'Amount approved'] = loan_notify_money($offer);
            }
            $fee = (float)($loan['processing_fee'] ?? 0);
            if (!$isOffer && $offer > 0 && $fee > 0) {
                $rows['Processing fee'] = loan_notify_money($fee);
                $rows['Amount to send'] = loan_notify_money(max(0.0, $offer - $fee));
            }
            $next = $isOffer
                ? 'An offer has been sent to the client. Once they accept it, the loan will be ready for disbursement.'
                : 'The loan is now ready for disbursement. Accountants: send the money, then record it on the Disbursement page.';
            $subject = "Loan #{$loanId} approved - {$client}";
            $body = '<p>Loan #' . $loanId . ' for <strong>' . loan_notify_e($client) . '</strong> has been approved.</p>'
                . '<p>' . loan_notify_e($next) . '</p>'
                . loan_notify_table($rows)
                . loan_notify_note('Reviewer comments', $comments);

            $recipients = loan_notify_decision_recipients($conn, $officer, true);
            $html = loan_notify_layout('Loan approved', $body, 'Open the loan', $url);
            $bell = ['type' => 'loan_approved', 'title' => 'Loan Approved',
                'message' => "Loan #{$loanId} for {$client} was approved" . ($offer > 0 ? ' (' . loan_notify_money($offer) . ')' : '')
                    . ($reviewer !== '' ? " by {$reviewer}" : '') . '.'];
        } elseif ($action === 'reject') {
            $reason = trim((string)($details['reason'] ?? $loan['rejection_reason'] ?? ''));
            $subject = "Loan #{$loanId} rejected - {$client}";
            $body = '<p>Loan #' . $loanId . ' for <strong>' . loan_notify_e($client) . '</strong> has been rejected.</p>'
                . loan_notify_note('Reason', $reason)
                . loan_notify_table($rows)
                . loan_notify_note('Reviewer comments', $comments);
            $recipients = loan_notify_decision_recipients($conn, $officer);
            $html = loan_notify_layout('Loan rejected', $body, 'Open the loan', $url);
            $bell = ['type' => 'loan_rejected', 'title' => 'Loan Rejected',
                'message' => "Loan #{$loanId} for {$client} was rejected" . ($reviewer !== '' ? " by {$reviewer}" : '')
                    . ($reason !== '' ? ". Reason: {$reason}" : '.')];
        } else {
            if (!$officer) {
                error_log("Loan #{$loanId} info requested: no assigned officer to email.");
                return;
            }
            $needed = trim((string)($details['info_details'] ?? $loan['info_request_details'] ?? ''));
            $contact = array_filter([
                'Client phone' => trim((string)($loan['phone'] ?? '')),
                'Client email' => $loan['_client_email'],
            ]);
            $subject = "Action needed: more information for loan #{$loanId} - {$client}";
            $body = '<p>Hi ' . loan_notify_e($officer['first']) . ',</p>'
                . '<p>Before loan #' . $loanId . ' for <strong>' . loan_notify_e($client) . '</strong> can be decided, '
                . 'please follow up with the client for the information below.</p>'
                . loan_notify_note('Information needed', $needed)
                . loan_notify_table($rows + $contact)
                . loan_notify_note('Reviewer comments', $comments);
            $recipients = [$officer];
            $html = loan_notify_layout('More information needed', $body, 'Open the loan', $url);
            $bell = null; // the review page already leaves the officer a loan message
        }

        if (!$recipients) {
            error_log("Loan #{$loanId} {$action}: no staff to notify.");
            return;
        }
        loan_notify_staff($conn, $recipients, $subject, $html, $bell === null ? null : $bell + ['loan_id' => $loanId]);
    });
}

/** Active accountants, marked so their email goes out whatever their preferences say. */
function loan_notify_accountants(mysqli $conn): array
{
    $people = loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ACCOUNTANT);
    if (!$people) {
        error_log('Loan notifications: no active accountant (role 6) with a valid email to tell about money to disburse.');
    }
    return array_map(static fn(array $p): array => $p + ['always_email' => true], $people);
}

/** The client accepted the offer (loan is now APPROVED): tell accountants to send the money. */
function loan_notify_ready_to_disburse(mysqli $conn, int $loanId): void
{
    loan_notify_defer(static function () use ($conn, $loanId): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan || strtoupper(trim((string)($loan['status'] ?? ''))) !== 'APPROVED') {
            return; // already disbursed, or rolled back
        }
        $client = $loan['_client_name'];
        $principal = (float)($loan['offer_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0);
        $fee = (float)($loan['processing_fee'] ?? 0);
        $net = loan_notify_money((float)($loan['net_disbursement'] ?? 0) ?: max(0.0, $principal - $fee));
        $rows = loan_notify_summary_rows($loan) + [
            'Amount approved' => loan_notify_money($principal),
            'Processing fee'  => loan_notify_money($fee),
            'Amount to send'  => $net,
        ];
        $html = loan_notify_layout(
            'Loan ready to disburse',
            '<p><strong>' . loan_notify_e($client) . '</strong> accepted the offer for loan #' . $loanId
                . '. Please send the money and record the disbursement.</p>' . loan_notify_table($rows),
            'Open disbursement',
            loan_notify_admin_url('disbursement.php')
        );
        loan_notify_staff($conn, loan_notify_accountants($conn), "Disburse loan #{$loanId} - {$client} ({$net})", $html, [
            'loan_id' => $loanId,
            'type'    => 'loan_approved',
            'title'   => 'Loan Ready to Disburse',
            'message' => "Loan #{$loanId}: {$client} accepted the offer. Amount to send: {$net}.",
        ]);
    });
}

/** A top-up was approved: tell accountants to send the extra money. */
function loan_notify_topup_approved(mysqli $conn, int $topupId, int $loanId, float $amount, string $comments = ''): void
{
    loan_notify_defer(static function () use ($conn, $topupId, $loanId, $amount, $comments): void {
        $loan = loan_notify_load($conn, $loanId);
        if (!$loan) {
            return;
        }
        $client = $loan['_client_name'];
        $money = loan_notify_money($amount);
        $html = loan_notify_layout(
            'Top-up ready to disburse',
            '<p>A top-up on loan #' . $loanId . ' for <strong>' . loan_notify_e($client)
                . '</strong> has been approved. Please send the money and record the disbursement.</p>'
                . loan_notify_table(['Loan' => '#' . $loanId, 'Top-up request' => '#' . $topupId, 'Client' => $client, 'Top-up amount' => $money])
                . loan_notify_note('Reviewer comments', $comments),
            'Open disbursement',
            loan_notify_admin_url('disbursement.php')
        );
        loan_notify_staff($conn, loan_notify_accountants($conn), "Disburse top-up on loan #{$loanId} - {$client} ({$money})", $html, [
            'loan_id' => $loanId,
            'type'    => 'topup_approved',
            'title'   => 'Top-Up Ready to Disburse',
            'message' => "Top-up of {$money} on loan #{$loanId} for {$client} was approved.",
        ]);
    });
}

/** Approval / rejection: Esther Kayondo, the loan's own officer and every accountant. */
function loan_notify_decision_recipients(mysqli $conn, ?array $officer, bool $approved = false): array
{
    $people = $approved
        ? loan_notify_accountants($conn)
        : loan_notify_staff_by_role($conn, LOAN_NOTIFY_ROLE_ACCOUNTANT);
    if ($lead = loan_notify_lead_officer($conn)) {
        $people[] = $lead;
    }
    if ($officer) {
        $people[] = $officer;
    }
    return $people;
}

/**
 * Tell staff about a new registration (client, staff member, startup, ESO):
 * Esther Kayondo, the loan officer for the registrant's district under the
 * Loan Settings rules (e.g. Ruth Musiimenta for Mbarara), and every active
 * user in $roles, by email and in-app notification. Sent after the
 * response; call once the record is committed.
 *
 * @param array<string, string> $rows     label => value lines for the email; the first value names who registered
 * @param int[]                 $roles    extra roles to notify (e.g. administrators)
 * @param string                $district registrant's district, if known
 * @param string                $location registrant's address / location (a district is found in it when $district is empty)
 */
function loan_notify_registration(mysqli $conn, string $subject, string $heading, string $intro, array $rows, string $button, string $adminPath, array $roles = [], string $district = '', string $location = ''): void
{
    loan_notify_defer(static function () use ($conn, $subject, $heading, $intro, $rows, $button, $adminPath, $roles, $district, $location): void {
        $people = [];
        foreach ($roles as $role) {
            array_push($people, ...loan_notify_staff_by_role($conn, (int)$role));
        }
        if ($lead = loan_notify_lead_officer($conn)) {
            $people[] = $lead;
        }
        if ($local = loan_notify_district_officer($conn, $district, $location)) {
            $people[] = $local;
        }
        if (!$people) {
            error_log("Registration alert '{$subject}': nobody to notify.");
            return;
        }
        $html = loan_notify_layout($heading, $intro . loan_notify_table($rows), $button, loan_notify_admin_url($adminPath));
        $name = trim((string)(reset($rows) ?: ''));
        $message = trim(html_entity_decode(strip_tags($intro), ENT_QUOTES, 'UTF-8'));
        loan_notify_staff($conn, $people, $subject, $html, [
            'type'    => 'registration',
            'title'   => $heading,
            'message' => ($name !== '' ? $name . ': ' : '') . $message,
        ]);
    });
}

/* ---------------------------------------------------------------------------
 | Delivery
 * ------------------------------------------------------------------------- */

/** Run $job after the response has been sent. */
function loan_notify_defer(callable $job): void
{
    static $jobs = null;
    if ($jobs === null) {
        $jobs = new ArrayObject();
        register_shutdown_function(static function () use ($jobs): void {
            if (!count($jobs)) {
                return;
            }
            // Save the session (e.g. flash messages) before releasing the client.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            ignore_user_abort(true);
            @set_time_limit(max(60, 10 * count($jobs)));
            foreach ($jobs as $pending) {
                try {
                    $pending();
                } catch (Throwable $e) {
                    error_log('Loan notification failed: ' . $e->getMessage());
                }
            }
        });
    }
    $jobs->append($job);
}

/**
 * Email each person once and, when $bell is given (type, title, message,
 * optional loan_id), leave them an in-app notification too.
 */
function loan_notify_staff(mysqli $conn, array $people, string $subject, string $html, ?array $bell = null): void
{
    $seen = [];
    foreach ($people as $person) {
        $key = strtolower($person['email']);
        if (isset($seen[$key]) || isset($seen['#' . $person['id']])) {
            continue;
        }
        $seen[$key] = $seen['#' . $person['id']] = true;
        // Each person's own choices (Profile > Notifications); default is both on.
        if ($bell !== null && notification_inapp_allowed($conn, (int)$person['id'])) {
            loan_notify_bell($conn, $person['id'], (int)($bell['loan_id'] ?? 0), (string)$bell['type'], (string)$bell['title'], (string)$bell['message'], (string)($bell['link'] ?? ''));
        }
        if (!empty($person['always_email']) || notification_email_allowed($conn, (int)$person['id'])) {
            loan_notify_send($person['email'], $subject, $html);
        }
    }
}

/**
 * In-app notification (admin header bell) for one staff user, writing only the
 * columns this database has. $link (an admin page, e.g. discussion.php?id=3)
 * makes the notification open that page.
 */
function loan_notify_bell(mysqli $conn, int $userId, int $loanId, string $type, string $title, string $message, string $link = ''): void
{
    if ($userId <= 0) {
        return;
    }
    try {
        $now = date('Y-m-d H:i:s');
        $data = [
            'user_id'    => [$userId, 'i'],
            'loan_id'    => [$loanId, 'i'],
            'title'      => [$title, 's'],
            'message'    => [mb_strimwidth($message, 0, 1000, '...'), 's'],
            'type'       => [$type, 's'],
            'status'     => ['unread', 's'],
            'created_at' => [$now, 's'],
            'updated_at' => [$now, 's'],
        ];
        if ($link !== '') {
            $data['link'] = [mb_substr($link, 0, 255), 's'];
        }
        $cols = [];
        $types = '';
        $params = [];
        foreach ($data as $col => [$value, $t]) {
            if (loan_table_has_column($conn, 'notifications', $col)) {
                $cols[] = $col;
                $types .= $t;
                $params[] = $value;
            }
        }
        if (!in_array('message', $cols, true) || !in_array('user_id', $cols, true)) {
            return;
        }
        $stmt = $conn->prepare('INSERT INTO notifications (' . implode(',', $cols) . ') VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log("In-app notification for user #{$userId} failed: " . $e->getMessage());
    }
}

/** Send one email; false (logged) when it was not sent. */
function loan_notify_send(string $to, string $subject, string $html): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    try {
        if (!function_exists('sendEmail')) {
            require_once dirname(__DIR__) . '/php/mail-function.php';
        }
        $text = trim(html_entity_decode(strip_tags(str_replace(['<br />', '</h3>', '</p>', '</td>', '</tr>', '</li>', '</ol>'], ["", "\n\n", "\n\n", ' ', "\n", "\n", "\n"], $html)), ENT_QUOTES, 'UTF-8'));
        if (sendEmail($to, $subject, $html, $text) === false) {
            error_log("Loan notification to {$to} was not sent ({$subject}).");
            return false;
        }
        return true;
    } catch (Throwable $e) {
        error_log("Loan notification to {$to} failed: " . $e->getMessage());
        return false;
    }
}

/* ---------------------------------------------------------------------------
 | Lookups
 * ------------------------------------------------------------------------- */

/** The loan row plus _client_name / _client_email, or null when it doesn't exist. */
function loan_notify_load(mysqli $conn, int $loanId): ?array
{
    $stmt = $conn->prepare('SELECT * FROM loan WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $loan = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$loan) {
        return null;
    }

    $clientId = (int)($loan['client_id'] ?? 0);
    $type = !empty($loan['organisation_id']) ? 'organisation' : strtolower(trim((string)($loan['client_type'] ?? '')));
    if ($type === 'organisation') {
        $clientId = (int)($loan['organisation_id'] ?? 0) ?: $clientId;
    }
    $loan['client_type'] = $type;
    // Customers and staff borrowers have a login (user row), so their notification preferences apply.
    $loan['_client_user_id'] = in_array($type, ['customer', 'member', ''], true) ? $clientId : 0;
    $client = null;
    if ($clientId > 0 && $type === 'organisation') {
        require_once __DIR__ . '/organisations.php';
        organisations_ensure_table($conn);
        $stmt = $conn->prepare("SELECT company_name AS fname, '' AS lname, email FROM organisations WHERE id = ? LIMIT 1");
    } elseif ($clientId > 0 && $type === 'startup') {
        $borrower = loan_borrower($conn, $loan);
        $client = ['fname' => $borrower['name'], 'lname' => '', 'email' => $borrower['email']];
        $stmt = false;
    } elseif ($clientId > 0 && in_array($type, ['customer', 'member', ''], true)) {
        $stmt = $conn->prepare('SELECT fname, lname, email FROM user WHERE id = ? LIMIT 1');
    } else {
        $stmt = false;
    }
    if ($stmt) {
        $stmt->bind_param('i', $clientId);
        $stmt->execute();
        $client = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }

    $loan['_client_name'] = trim((string)($client['fname'] ?? '') . ' ' . (string)($client['lname'] ?? '')) ?: 'Client #' . $clientId;
    $loan['_client_email'] = trim((string)($client['email'] ?? ''));
    return $loan;
}

/** Active staff with a valid email for one role: [['id','name','first','email'], ...]. */
function loan_notify_staff_by_role(mysqli $conn, int $role): array
{
    $statusSql = loan_table_has_column($conn, 'user', 'status') ? ' AND COALESCE(status, 1) = 1' : '';
    $stmt = $conn->prepare("SELECT id, fname, lname, email FROM user WHERE role = ?{$statusSql} AND email LIKE '%@%'");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $role);
    $stmt->execute();
    $result = $stmt->get_result();
    $people = [];
    while ($row = $result->fetch_assoc()) {
        if ($person = loan_notify_person($row)) {
            $people[] = $person;
        }
    }
    $stmt->close();
    return $people;
}

/** Esther Kayondo as an active loan officer, or null (logged) when she can't be found. */
function loan_notify_lead_officer(mysqli $conn): ?array
{
    require_once __DIR__ . '/officer_assignment.php';
    $id = officer_find_by_name($conn, LOAN_NOTIFY_LEAD_OFFICER);
    if ($id <= 0) {
        error_log('Loan notifications: ' . LOAN_NOTIFY_LEAD_OFFICER . ' not found as a single active loan officer (role 2).');
        return null;
    }
    $person = loan_notify_user($conn, $id);
    if (!$person) {
        error_log('Loan notifications: ' . LOAN_NOTIFY_LEAD_OFFICER . ' has no valid email address.');
    }
    return $person;
}

/** The loan officer the Loan Settings district rules give this place, or null. */
function loan_notify_district_officer(mysqli $conn, string $district, string $location = ''): ?array
{
    if (trim($district) === '' && trim($location) === '') {
        return null;
    }
    try {
        require_once __DIR__ . '/officer_assignment.php';
        $rules = officer_rules($conn);
        if (!officer_rules_configured($rules)) {
            return null;
        }
        $id = officer_for_place($rules, $district, $location);
        return $id > 0 && isset(officer_list($conn)[$id]) ? loan_notify_user($conn, $id) : null;
    } catch (Throwable $e) {
        error_log('District officer lookup failed: ' . $e->getMessage());
        return null;
    }
}

function loan_notify_user(mysqli $conn, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $stmt = $conn->prepare('SELECT id, fname, lname, email FROM user WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? loan_notify_person($row) : null;
}

function loan_notify_person(array $row): ?array
{
    $email = trim((string)($row['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $first = trim((string)($row['fname'] ?? ''));
    $name = trim($first . ' ' . trim((string)($row['lname'] ?? '')));
    return ['id' => (int)$row['id'], 'name' => $name ?: $email, 'first' => $first ?: ($name ?: 'there'), 'email' => $email];
}

/* ---------------------------------------------------------------------------
 | Formatting
 * ------------------------------------------------------------------------- */

function loan_notify_requested(array $loan): float
{
    return (float)($loan['requested_amount'] ?? 0) ?: (float)($loan['amount'] ?? 0);
}

function loan_notify_summary_rows(array $loan): array
{
    $period = (int)($loan['loan_period'] ?? 0);
    $unit = strtolower(trim((string)($loan['loan_period_unit'] ?? ''))) ?: 'month';
    $rows = [
        'Loan'             => '#' . (int)$loan['id'],
        'Client'           => $loan['_client_name'],
        'Client type'      => loan_client_type_label($loan, strtolower(trim((string)($loan['client_type'] ?? ''))) ?: 'unknown'),
        'Amount requested' => loan_notify_money(loan_notify_requested($loan)),
    ];
    if ($period > 0) {
        $rows['Period'] = $period . ' ' . $unit . ($period === 1 ? '' : 's');
    }
    if (!empty($loan['datetime'])) {
        $rows['Submitted'] = (string)$loan['datetime'];
    }
    return $rows;
}

function loan_notify_money(float $amount): string
{
    return 'UGX ' . number_format($amount);
}

function loan_notify_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function loan_notify_admin_url(string $path): string
{
    $base = getenv('SITE_URL') ?: (defined('SITE_URL') ? (string)constant('SITE_URL') : 'https://nsimbiimpact.com');
    return rtrim($base, '/') . '/admin/' . ltrim($path, '/');
}

function loan_notify_table(array $rows): string
{
    $html = '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:14px;margin:12px 0">';
    foreach ($rows as $label => $value) {
        $html .= '<tr><td style="color:#667;border-bottom:1px solid #eee"><strong>' . loan_notify_e((string)$label) . ':</strong></td>'
            . '<td style="border-bottom:1px solid #eee">' . loan_notify_e((string)$value) . '</td></tr>';
    }
    return $html . '</table>';
}

function loan_notify_note(string $label, string $text): string
{
    if ($text === '') {
        return '';
    }
    return '<p><strong>' . loan_notify_e($label) . ':</strong></p>'
        . '<p style="background:#f6f7fb;border-left:3px solid #5e72e4;padding:10px 12px;margin:0 0 12px">'
        . nl2br(loan_notify_e($text)) . '</p>';
}

function loan_notify_layout(string $heading, string $body, string $buttonLabel, string $url): string
{
    return '<div style="font-family:Arial,Helvetica,sans-serif;color:#1f2937;max-width:600px">'
        . '<h3 style="margin:0 0 12px">' . loan_notify_e($heading) . '</h3>'
        . $body
        . ($url === '' ? '' : '<p style="margin:20px 0"><a href="' . loan_notify_e($url) . '" style="padding:10px 18px;background:#5e72e4;color:#fff;text-decoration:none;border-radius:4px">'
            . loan_notify_e($buttonLabel) . '</a></p>')
        . '<p style="color:#6b7280;font-size:12px">Nsimbi Impact loan system - automatic notification.</p>'
        . '</div>';
}

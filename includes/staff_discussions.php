<?php
declare(strict_types=1);

/**
 * Staff-only discussions about a borrower (replaces asking loan officers on
 * WhatsApp). Borrowers never see them.
 *
 * A discussion belongs to a borrower (client_kind + client_id, as in
 * officer_assignment.php) and is either general or linked to one loan or
 * application (loan_id). It shows on the borrower's profile (Discussion tab
 * on view_client.php), loan-linked ones also on that loan's pages, and each
 * has its own page, discussion.php?id=N, which notifications and the
 * Discussions inbox open.
 *
 * assigned_to is the person asked to respond: by default the loan's or the
 * borrower's loan officer. A discussion is "awaiting a reply" while the last
 * message is not theirs, and "replied" once they have answered.
 *
 * A reply can record a follow-up: when the borrower was last contacted, the
 * amount and date they promised to pay, the next action, who is responsible
 * and when to follow up. Its outcome (promise kept, part paid, broken, action
 * done) and the amount actually paid are recorded later on the same
 * follow-up. Recording an outcome is a note only: payments are still entered
 * through the loan's Add Payment / payment slip flow.
 *
 * Who can take part: administrators (1), loan officers (2) and accountants
 * (6). Loan officers only see discussions about loans and borrowers in their
 * scope, plus any they started, were asked in, posted in, or are responsible
 * for a follow-up in.
 *
 * Everyone involved (asker, assignee, earlier posters, follow-up owners)
 * except the author gets an in-app notification linking to the discussion
 * and an email, subject to their notification preferences.
 *
 * Tables are created on first use (discussions_ensure_schema()).
 */

require_once __DIR__ . '/loan_workflow.php';
require_once __DIR__ . '/officer_assignment.php';
require_once __DIR__ . '/loan_notifications.php';

const DISCUSSION_ROLES = [1, 2, 6];

const DISCUSSION_FOLLOWUP_STATUSES = [
    'open'      => 'Open',
    'kept'      => 'Promise kept',
    'partial'   => 'Partly paid',
    'broken'    => 'Promise broken',
    'done'      => 'Action done',
    'cancelled' => 'Cancelled',
];

/** Payment statuses that count as money received (as on the loan pages). */
const DISCUSSION_PAID_SQL = "(p.status IS NULL OR p.status = '' OR UPPER(p.status) IN ('PAID','SUCCESS','COMPLETED','APPROVED'))";

/* ---------------------------------------------------------------------------
 | Schema
 * ------------------------------------------------------------------------- */

function discussions_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $conn->query("
        CREATE TABLE IF NOT EXISTS staff_discussions (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            client_kind VARCHAR(20) NOT NULL,
            client_id INT NOT NULL,
            loan_id INT NULL,
            subject VARCHAR(200) NOT NULL,
            assigned_to INT NULL,
            created_by INT NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'open',
            last_message_at DATETIME NOT NULL,
            last_message_by INT NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_sd_client (client_kind, client_id),
            KEY idx_sd_loan (loan_id),
            KEY idx_sd_assigned (assigned_to, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS staff_discussion_messages (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            discussion_id INT UNSIGNED NOT NULL,
            author_id INT NOT NULL,
            body TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_sdm_discussion (discussion_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS staff_discussion_reads (
            discussion_id INT UNSIGNED NOT NULL,
            user_id INT NOT NULL,
            last_read_at DATETIME NOT NULL,
            PRIMARY KEY (discussion_id, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS staff_discussion_followups (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            discussion_id INT UNSIGNED NOT NULL,
            message_id INT UNSIGNED NULL,
            loan_id INT NULL,
            last_contact_date DATE NULL,
            promised_amount DECIMAL(15,2) NULL,
            promised_date DATE NULL,
            next_action VARCHAR(500) NULL,
            responsible_id INT NULL,
            follow_up_date DATE NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            amount_paid DECIMAL(15,2) NULL,
            outcome_note VARCHAR(1000) NULL,
            outcome_at DATETIME NULL,
            outcome_by INT NULL,
            created_by INT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_sdf_discussion (discussion_id),
            KEY idx_sdf_due (status, follow_up_date),
            KEY idx_sdf_responsible (responsible_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // In-app notifications open the discussion they are about.
    try {
        $res = $conn->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'link' LIMIT 1");
        if ($res && $res->num_rows === 0) {
            $conn->query('ALTER TABLE notifications ADD COLUMN link VARCHAR(255) NULL');
        }
    } catch (Throwable $e) {
        error_log('Adding notifications.link failed: ' . $e->getMessage());
    }
}

/* ---------------------------------------------------------------------------
 | Small helpers
 * ------------------------------------------------------------------------- */

function discussion_me(): int
{
    return (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
}

function discussion_role(): int
{
    return (int)($_SESSION['role'] ?? 0);
}

function discussion_allowed_role(): bool
{
    return !empty($_SESSION['logged_in']) && in_array(discussion_role(), DISCUSSION_ROLES, true);
}

function discussion_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function discussion_now(): string
{
    return date('Y-m-d H:i:s');
}

/** Prepared query returning every row. */
function discussion_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function discussion_exec(mysqli $conn, string $sql, string $types, array $params): int
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

function discussion_csrf(): string
{
    if (empty($_SESSION['discussion_csrf'])) {
        $_SESSION['discussion_csrf'] = bin2hex(random_bytes(16));
    }
    return (string)$_SESSION['discussion_csrf'];
}

/** Active staff who can take part: [id => ['name' => ..., 'role' => ...]]. */
function discussion_staff(mysqli $conn): array
{
    static $staff = null;
    if ($staff !== null) {
        return $staff;
    }
    $staff = [];
    $statusSql = loan_table_has_column($conn, 'user', 'status') ? ' AND COALESCE(status, 1) = 1' : '';
    $res = $conn->query('SELECT id, fname, lname, role FROM user WHERE role IN (' . implode(',', DISCUSSION_ROLES) . ')' . $statusSql . ' ORDER BY fname, lname');
    while ($res && ($row = $res->fetch_assoc())) {
        $staff[(int)$row['id']] = [
            'name' => trim((string)$row['fname'] . ' ' . (string)$row['lname']) ?: 'Staff #' . $row['id'],
            'role' => (int)$row['role'],
        ];
    }
    return $staff;
}

function discussion_role_label(int $role): string
{
    return [1 => 'Administrator', 2 => 'Loan Officer', 6 => 'Accountant'][$role] ?? 'Staff';
}

/** Name of any user (also former staff no longer in discussion_staff()). */
function discussion_user_name(mysqli $conn, int $userId): string
{
    static $cache = [];
    if ($userId <= 0) {
        return '';
    }
    if (!isset($cache[$userId])) {
        $staff = discussion_staff($conn);
        if (isset($staff[$userId])) {
            $cache[$userId] = $staff[$userId]['name'];
        } else {
            $row = discussion_rows($conn, 'SELECT fname, lname FROM user WHERE id = ? LIMIT 1', 'i', [$userId])[0] ?? null;
            $cache[$userId] = $row ? (trim($row['fname'] . ' ' . $row['lname']) ?: 'User #' . $userId) : 'User #' . $userId;
        }
    }
    return $cache[$userId];
}

/** Borrower's display name for a client kind and id. */
function discussion_client_name(mysqli $conn, string $kind, int $clientId): string
{
    static $cache = [];
    $key = $kind . ':' . $clientId;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $name = '';
    try {
        if (in_array($kind, ['customer', 'member'], true)) {
            $row = discussion_rows($conn, 'SELECT fname, lname FROM user WHERE id = ? LIMIT 1', 'i', [$clientId])[0] ?? null;
            $name = $row ? trim($row['fname'] . ' ' . $row['lname']) : '';
        } elseif ($kind === 'startup') {
            $row = discussion_rows($conn, 'SELECT company_name FROM startups WHERE id = ? LIMIT 1', 'i', [$clientId])[0] ?? null;
            $name = (string)($row['company_name'] ?? '');
        } elseif ($kind === 'organisation') {
            $row = discussion_rows($conn, 'SELECT company_name FROM organisations WHERE id = ? LIMIT 1', 'i', [$clientId])[0] ?? null;
            $name = (string)($row['company_name'] ?? '');
        }
    } catch (Throwable $e) {
        error_log('discussion_client_name failed: ' . $e->getMessage());
    }
    return $cache[$key] = ($name !== '' ? $name : 'Client #' . $clientId);
}

/**
 * Where a borrower's discussions live: their profile page, or (organisations,
 * which have no profile page) the borrower view of discussion.php.
 */
function discussion_client_url(string $kind, int $clientId): string
{
    return match ($kind) {
        'customer'     => 'view_client.php?user_id=' . $clientId . '&tab=discussion',
        'member'       => 'view_staff.php?user_id=' . $clientId . '&tab=discussion',
        'startup'      => 'startup_profile.php?id=' . $clientId . '#discussions',
        'organisation' => 'discussion.php?kind=organisation&client=' . $clientId,
        default        => '',
    };
}

/**
 * The borrower's loans and applications, newest first: [loan id => label].
 * Candidates are matched on client_id / organisation_id, then each is checked
 * with officer_loan_client() because client ids overlap across kinds.
 */
function discussion_client_loans(mysqli $conn, string $kind, int $clientId): array
{
    if ($clientId <= 0 || !isset(OFFICER_CLIENT_TABLES[$kind])) {
        return [];
    }
    try {
        $ids = [$clientId];
        if ($kind === 'startup' && loan_table_has_column($conn, 'startups', 'startup_id')) {
            $legacy = (int)(discussion_rows($conn, 'SELECT startup_id FROM startups WHERE id = ? LIMIT 1', 'i', [$clientId])[0]['startup_id'] ?? 0);
            if ($legacy > 0) {
                $ids[] = $legacy;
            }
        }
        $in = implode(',', array_map('intval', array_unique($ids)));
        $orgSql = $kind === 'organisation' && loan_table_has_column($conn, 'loan', 'organisation_id')
            ? " OR organisation_id = {$clientId}" : '';
        $rows = discussion_rows($conn, "SELECT * FROM loan WHERE (client_id IN ({$in}){$orgSql}) ORDER BY id DESC LIMIT 100");
        $out = [];
        foreach ($rows as $loan) {
            [$k, $c] = officer_loan_client($conn, $loan);
            if ($k === $kind && $c === $clientId) {
                $out[(int)$loan['id']] = discussion_loan_label($loan);
            }
        }
        return $out;
    } catch (Throwable $e) {
        error_log('discussion_client_loans failed: ' . $e->getMessage());
        return [];
    }
}

/** Page that opens one discussion (relative to admin/). */
function discussion_url(int $discussionId, string $anchor = ''): string
{
    return 'discussion.php?id=' . $discussionId . ($anchor !== '' ? '#' . $anchor : '');
}

/** The loan row, or null. */
function discussion_loan(mysqli $conn, int $loanId): ?array
{
    if ($loanId <= 0) {
        return null;
    }
    return discussion_rows($conn, 'SELECT * FROM loan WHERE id = ? LIMIT 1', 'i', [$loanId])[0] ?? null;
}

/** Short label for a loan: "Loan #12 · UGX 500,000 · ACTIVE". */
function discussion_loan_label(array $loan): string
{
    $status = strtoupper(trim((string)($loan['status'] ?? '')));
    $isApplication = in_array($status, ['PENDING', 'INFO_REQUESTED', 'INFO_PROVIDED', 'OFFERED', 'REJECTED'], true);
    $amount = (float)($loan['amount'] ?? 0) ?: (float)($loan['requested_amount'] ?? 0);
    return ($isApplication ? 'Application #' : 'Loan #') . (int)$loan['id']
        . ($amount > 0 ? ' · UGX ' . number_format($amount) : '')
        . ($status !== '' ? ' · ' . $status : '');
}

/** Who should answer by default: the loan's officer, else the borrower's officer (0 when none). */
function discussion_default_assignee(mysqli $conn, string $kind, int $clientId, int $loanId): int
{
    try {
        if ($loanId > 0 && ($loan = discussion_loan($conn, $loanId)) && (int)($loan['assigned_officer_id'] ?? 0) > 0) {
            return (int)$loan['assigned_officer_id'];
        }
        return officer_of_client($conn, $kind, $clientId);
    } catch (Throwable $e) {
        error_log('discussion_default_assignee failed: ' . $e->getMessage());
        return 0;
    }
}

/* ---------------------------------------------------------------------------
 | Access
 * ------------------------------------------------------------------------- */

function discussion_load(mysqli $conn, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    return discussion_rows($conn, 'SELECT * FROM staff_discussions WHERE id = ? LIMIT 1', 'i', [$id])[0] ?? null;
}

/** Is $userId part of the discussion (asker, assignee, poster or follow-up owner)? */
function discussion_is_participant(mysqli $conn, array $d, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    if ((int)$d['created_by'] === $userId || (int)($d['assigned_to'] ?? 0) === $userId) {
        return true;
    }
    $id = (int)$d['id'];
    return (bool)discussion_rows($conn, '
        SELECT 1 FROM staff_discussion_messages WHERE discussion_id = ? AND author_id = ?
        UNION SELECT 1 FROM staff_discussion_followups WHERE discussion_id = ? AND responsible_id = ?
        LIMIT 1', 'iiii', [$id, $userId, $id, $userId]);
}

/** Loan in the signed-in officer's scope (true for everyone else). */
function discussion_loan_in_scope(mysqli $conn, int $loanId): bool
{
    if (officer_scope_id() <= 0) {
        return true;
    }
    return (bool)discussion_rows($conn, 'SELECT id FROM loan WHERE id = ?' . officer_loan_sql('loan') . ' LIMIT 1', 'i', [$loanId]);
}

/** May the signed-in user read and post in this discussion? */
function discussion_can_access(mysqli $conn, array $d): bool
{
    if (!discussion_allowed_role()) {
        return false;
    }
    if (officer_scope_id() <= 0) {
        return true; // administrators and accountants
    }
    $loanId = (int)($d['loan_id'] ?? 0);
    $inScope = $loanId > 0
        ? discussion_loan_in_scope($conn, $loanId)
        : officer_may_access_client($conn, (string)$d['client_kind'], (int)$d['client_id']);
    return $inScope || discussion_is_participant($conn, $d, discussion_me());
}

/** Is there a borrower of this kind with this id? */
function discussion_client_exists(mysqli $conn, string $kind, int $clientId): bool
{
    if ($clientId <= 0 || !isset(OFFICER_CLIENT_TABLES[$kind])) {
        return false;
    }
    $key = in_array($kind, ['customer', 'member'], true) ? 'user_id' : 'id';
    return (bool)officer_client_rows($conn, $kind, "{$key} = " . $clientId, 1);
}

/** May the signed-in user start a discussion about this borrower / loan? */
function discussion_can_start(mysqli $conn, string $kind, int $clientId, int $loanId): bool
{
    if (!discussion_allowed_role() || !discussion_client_exists($conn, $kind, $clientId)) {
        return false;
    }
    if ($loanId > 0) {
        $loan = discussion_loan($conn, $loanId);
        if (!$loan) {
            return false;
        }
        [$loanKind, $loanClient] = officer_loan_client($conn, $loan);
        if ($loanKind !== $kind || $loanClient !== $clientId) {
            return false; // the loan isn't this borrower's
        }
        return discussion_loan_in_scope($conn, $loanId);
    }
    return officer_may_access_client($conn, $kind, $clientId);
}

/* ---------------------------------------------------------------------------
 | Writing
 * ------------------------------------------------------------------------- */

/**
 * Start a discussion with its first message. Returns the new id.
 * @throws InvalidArgumentException on bad input
 */
function discussion_create(mysqli $conn, string $kind, int $clientId, int $loanId, string $subject, string $body, int $assignedTo, int $actorId, ?array $followup = null): int
{
    $subject = mb_substr(trim($subject), 0, 200);
    $body = trim($body);
    if ($subject === '' || $body === '') {
        throw new InvalidArgumentException('Please give the discussion a subject and a message.');
    }
    if ($assignedTo > 0 && !isset(discussion_staff($conn)[$assignedTo])) {
        throw new InvalidArgumentException('Choose an active staff member to ask.');
    }
    $now = discussion_now();
    $loanParam = $loanId > 0 ? $loanId : null;
    $assignedParam = $assignedTo > 0 ? $assignedTo : null;

    $conn->begin_transaction();
    try {
        $id = discussion_exec($conn, "INSERT INTO staff_discussions
            (client_kind, client_id, loan_id, subject, assigned_to, created_by, status, last_message_at, last_message_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'open', ?, ?, ?)",
            'siisiisis', [$kind, $clientId, $loanParam, $subject, $assignedParam, $actorId, $now, $actorId, $now]);
        $messageId = discussion_exec($conn, 'INSERT INTO staff_discussion_messages (discussion_id, author_id, body, created_at) VALUES (?, ?, ?, ?)',
            'iiss', [$id, $actorId, $body, $now]);
        if ($followup !== null) {
            discussion_save_followup($conn, $id, $messageId, $loanId, $followup, $actorId);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    discussion_mark_read($conn, $id, $actorId);
    discussion_notify($conn, $id, $actorId, $body, true);
    return $id;
}

/**
 * Add a reply (and optionally a follow-up) to a discussion. A closed
 * discussion is reopened. Returns the message id.
 */
function discussion_reply(mysqli $conn, array $d, string $body, int $actorId, ?array $followup = null): int
{
    $body = trim($body);
    if ($body === '' && $followup !== null) {
        $body = 'Recorded a follow-up.';
    }
    if ($body === '') {
        throw new InvalidArgumentException('Please write a message.');
    }
    $id = (int)$d['id'];
    $now = discussion_now();
    $conn->begin_transaction();
    try {
        $messageId = discussion_exec($conn, 'INSERT INTO staff_discussion_messages (discussion_id, author_id, body, created_at) VALUES (?, ?, ?, ?)',
            'iiss', [$id, $actorId, $body, $now]);
        if ($followup !== null) {
            discussion_save_followup($conn, $id, $messageId, (int)($d['loan_id'] ?? 0), $followup, $actorId);
        }
        discussion_exec($conn, "UPDATE staff_discussions SET last_message_at = ?, last_message_by = ?, status = 'open' WHERE id = ?",
            'sii', [$now, $actorId, $id]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    discussion_mark_read($conn, $id, $actorId);
    discussion_notify($conn, $id, $actorId, $body);
    return $messageId;
}

/**
 * Validate follow-up form fields. Returns null when nothing was filled in.
 * @throws InvalidArgumentException
 */
function discussion_followup_from_input(mysqli $conn, array $in): ?array
{
    $date = static function (string $key) use ($in): ?string {
        $v = trim((string)($in[$key] ?? ''));
        if ($v === '') {
            return null;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $v);
        if (!$dt || $dt->format('Y-m-d') !== $v) {
            throw new InvalidArgumentException('Please enter valid dates.');
        }
        return $v;
    };
    $amount = static function (string $key) use ($in): ?float {
        $v = str_replace([',', ' '], '', trim((string)($in[$key] ?? '')));
        if ($v === '') {
            return null;
        }
        if (!is_numeric($v) || (float)$v < 0) {
            throw new InvalidArgumentException('Amounts must be positive numbers.');
        }
        return round((float)$v, 2);
    };

    $f = [
        'last_contact_date' => $date('fu_last_contact'),
        'promised_amount'   => $amount('fu_promised_amount'),
        'promised_date'     => $date('fu_promised_date'),
        'next_action'       => mb_substr(trim((string)($in['fu_next_action'] ?? '')), 0, 500) ?: null,
        'responsible_id'    => (int)($in['fu_responsible'] ?? 0) ?: null,
        'follow_up_date'    => $date('fu_follow_up_date'),
    ];
    $filled = array_filter($f, static fn($v) => $v !== null);
    unset($filled['responsible_id']); // the responsible person is pre-selected, so it alone isn't a follow-up
    if (!$filled) {
        return null;
    }
    if ($f['responsible_id'] !== null && !isset(discussion_staff($conn)[$f['responsible_id']])) {
        throw new InvalidArgumentException('Choose an active staff member as responsible.');
    }
    if ($f['promised_amount'] !== null && $f['promised_date'] === null) {
        throw new InvalidArgumentException('Please give the date the borrower promised to pay.');
    }
    return $f;
}

function discussion_save_followup(mysqli $conn, int $discussionId, int $messageId, int $loanId, array $f, int $actorId): int
{
    $now = discussion_now();
    return discussion_exec($conn, "INSERT INTO staff_discussion_followups
        (discussion_id, message_id, loan_id, last_contact_date, promised_amount, promised_date, next_action, responsible_id, follow_up_date, status, created_by, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?, ?)",
        'iiisdssisiss', [
            $discussionId, $messageId, $loanId > 0 ? $loanId : null,
            $f['last_contact_date'], $f['promised_amount'], $f['promised_date'], $f['next_action'],
            $f['responsible_id'], $f['follow_up_date'], $actorId, $now, $now,
        ]);
}

/**
 * Record what happened to a follow-up, and post it in the discussion so
 * everyone involved is told.
 */
function discussion_record_outcome(mysqli $conn, array $d, array $fu, string $status, ?float $amountPaid, string $note, int $actorId): void
{
    if (!isset(DISCUSSION_FOLLOWUP_STATUSES[$status])) {
        throw new InvalidArgumentException('Choose an outcome.');
    }
    if ($amountPaid !== null && $amountPaid < 0) {
        throw new InvalidArgumentException('The amount paid cannot be negative.');
    }
    $note = mb_substr(trim($note), 0, 1000);
    $now = discussion_now();
    discussion_exec($conn, 'UPDATE staff_discussion_followups SET status = ?, amount_paid = ?, outcome_note = ?, outcome_at = ?, outcome_by = ?, updated_at = ? WHERE id = ?',
        'sdssisi', [$status, $amountPaid, $note !== '' ? $note : null, $status === 'open' ? null : $now, $actorId, $now, (int)$fu['id']]);

    $parts = ['Follow-up updated: ' . DISCUSSION_FOLLOWUP_STATUSES[$status] . '.'];
    if ((float)($fu['promised_amount'] ?? 0) > 0) {
        $parts[] = 'Promised UGX ' . number_format((float)$fu['promised_amount'])
            . (!empty($fu['promised_date']) ? ' by ' . date('d M Y', strtotime((string)$fu['promised_date'])) : '') . '.';
    }
    if ($amountPaid !== null) {
        $parts[] = 'Actually paid: UGX ' . number_format($amountPaid) . '.';
    }
    if ($note !== '') {
        $parts[] = $note;
    }
    discussion_reply($conn, $d, implode(' ', $parts), $actorId);
}

function discussion_set_status(mysqli $conn, int $id, string $status): void
{
    if (!in_array($status, ['open', 'closed'], true)) {
        return;
    }
    discussion_exec($conn, 'UPDATE staff_discussions SET status = ? WHERE id = ?', 'si', [$status, $id]);
}

function discussion_mark_read(mysqli $conn, int $discussionId, int $userId): void
{
    if ($discussionId <= 0 || $userId <= 0) {
        return;
    }
    try {
        $now = discussion_now();
        discussion_exec($conn, 'INSERT INTO staff_discussion_reads (discussion_id, user_id, last_read_at) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE last_read_at = VALUES(last_read_at)', 'iis', [$discussionId, $userId, $now]);
    } catch (Throwable $e) {
        error_log('discussion_mark_read failed: ' . $e->getMessage());
    }
}

/* ---------------------------------------------------------------------------
 | Notifications
 * ------------------------------------------------------------------------- */

/**
 * Tell everyone involved except the author about a new message (after the
 * response is sent). $isNew: the first message, i.e. the question itself.
 */
function discussion_notify(mysqli $conn, int $discussionId, int $actorId, string $body, bool $isNew = false): void
{
    loan_notify_defer(static function () use ($conn, $discussionId, $actorId, $body, $isNew): void {
        $d = discussion_load($conn, $discussionId);
        if (!$d) {
            return;
        }
        $assignee = (int)($d['assigned_to'] ?? 0);
        $ids = [(int)$d['created_by'], $assignee];
        foreach (discussion_rows($conn, 'SELECT DISTINCT author_id FROM staff_discussion_messages WHERE discussion_id = ?', 'i', [$discussionId]) as $r) {
            $ids[] = (int)$r['author_id'];
        }
        foreach (discussion_rows($conn, 'SELECT DISTINCT responsible_id FROM staff_discussion_followups WHERE discussion_id = ? AND responsible_id IS NOT NULL', 'i', [$discussionId]) as $r) {
            $ids[] = (int)$r['responsible_id'];
        }
        $staff = discussion_staff($conn);
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0 && $id !== $actorId && isset($staff[$id]))));
        if (!$ids) {
            return;
        }

        $actor = discussion_user_name($conn, $actorId) ?: 'A colleague';
        $client = discussion_client_name($conn, (string)$d['client_kind'], (int)$d['client_id']);
        $loanId = (int)($d['loan_id'] ?? 0);
        $about = $client . ($loanId > 0 ? ', loan #' . $loanId : '');
        $excerpt = mb_strimwidth(preg_replace('/\s+/', ' ', trim($body)), 0, 160, '...');
        $link = discussion_url($discussionId);
        $url = loan_notify_admin_url($link);
        $rows = ['Borrower' => $client, 'Subject' => (string)$d['subject']];
        if ($loanId > 0) {
            $rows['Loan'] = '#' . $loanId;
        }
        $rows['From'] = $actor;

        foreach ($ids as $id) {
            $person = loan_notify_user($conn, $id);
            if (!$person) {
                // No email address: still leave the in-app notification.
                if (notification_inapp_allowed($conn, $id)) {
                    loan_notify_bell($conn, $id, $loanId, 'discussion', 'Discussion: ' . $client, "{$actor}: {$excerpt}", $link);
                }
                continue;
            }
            if ($isNew && $id === $assignee) {
                $title = "Question from {$actor}";
                $heading = "{$actor} asked you about {$about}";
            } elseif ($actorId === $assignee) {
                $title = "{$actor} replied";
                $heading = "{$actor} replied about {$about}";
            } else {
                $title = "New message from {$actor}";
                $heading = "{$actor} wrote about {$about}";
            }
            $html = loan_notify_layout(
                $heading,
                loan_notify_table($rows) . loan_notify_note('Message', trim($body)),
                'Open the discussion',
                $url
            );
            loan_notify_staff($conn, [$person], "{$title}: {$about}", $html, [
                'loan_id' => $loanId,
                'type'    => 'discussion',
                'title'   => $title,
                'message' => "{$about} - {$d['subject']}: {$excerpt}",
                'link'    => $link,
            ]);
        }
    });
}

/* ---------------------------------------------------------------------------
 | Reading
 * ------------------------------------------------------------------------- */

/**
 * Discussions for a borrower (and optionally one loan), newest activity first,
 * each with 'messages', 'followups' and 'unread' (for $userId). Access is
 * checked per discussion.
 */
function discussion_list_for(mysqli $conn, string $kind, int $clientId, int $loanId = 0, int $onlyId = 0): array
{
    if ($onlyId > 0) {
        $rows = discussion_rows($conn, 'SELECT * FROM staff_discussions WHERE id = ?', 'i', [$onlyId]);
    } elseif ($loanId > 0) {
        $rows = discussion_rows($conn, 'SELECT * FROM staff_discussions WHERE loan_id = ? ORDER BY status = \'closed\', last_message_at DESC', 'i', [$loanId]);
    } else {
        $rows = discussion_rows($conn, 'SELECT * FROM staff_discussions WHERE client_kind = ? AND client_id = ? ORDER BY status = \'closed\', last_message_at DESC', 'si', [$kind, $clientId]);
    }
    $me = discussion_me();
    $out = [];
    foreach ($rows as $d) {
        if (!discussion_can_access($conn, $d)) {
            continue;
        }
        $id = (int)$d['id'];
        $d['messages'] = discussion_rows($conn, 'SELECT * FROM staff_discussion_messages WHERE discussion_id = ? ORDER BY created_at, id', 'i', [$id]);
        $d['followups'] = discussion_rows($conn, 'SELECT * FROM staff_discussion_followups WHERE discussion_id = ? ORDER BY id', 'i', [$id]);
        $read = discussion_rows($conn, 'SELECT last_read_at FROM staff_discussion_reads WHERE discussion_id = ? AND user_id = ?', 'ii', [$id, $me])[0]['last_read_at'] ?? null;
        $d['last_read_at'] = $read;
        $d['unread'] = (int)$d['last_message_by'] !== $me && ($read === null || $read <= $d['last_message_at']);
        $out[] = $d;
    }
    return $out;
}

/** State of a discussion: [label, css class]. */
function discussion_state(mysqli $conn, array $d): array
{
    if (($d['status'] ?? '') === 'closed') {
        return ['Closed', 'badge-muted'];
    }
    $assignee = (int)($d['assigned_to'] ?? 0);
    if ($assignee <= 0) {
        return ['Open', 'badge-primary'];
    }
    if ((int)$d['last_message_by'] === $assignee) {
        return [discussion_user_name($conn, $assignee) . ' replied', 'badge-success'];
    }
    return ['Awaiting reply from ' . discussion_user_name($conn, $assignee), 'badge-warning'];
}

/** Money recorded on the loan since $since (for checking a payment promise). */
function discussion_paid_since(mysqli $conn, int $loanId, string $since): float
{
    if ($loanId <= 0) {
        return 0.0;
    }
    try {
        $row = discussion_rows($conn, 'SELECT COALESCE(SUM(p.amount), 0) AS s FROM payments p WHERE p.loan_id = ? AND p.datetime >= ? AND ' . DISCUSSION_PAID_SQL, 'is', [$loanId, $since])[0] ?? [];
        return (float)($row['s'] ?? 0);
    } catch (Throwable $e) {
        error_log('discussion_paid_since failed: ' . $e->getMessage());
        return 0.0;
    }
}

/**
 * Inbox rows for discussions.php.
 *
 * Views: awaiting (awaiting the assignee's reply), replied (assignee has
 * replied), unread (new messages for me), all, followups (open follow-ups,
 * $dueOnly for those due today or earlier).
 */
function discussion_inbox(mysqli $conn, string $view, bool $mineOnly = false, bool $dueOnly = true): array
{
    $me = discussion_me();
    if ($view === 'followups') {
        $sql = "SELECT f.*, d.client_kind, d.client_id, d.subject, d.loan_id AS discussion_loan_id, d.assigned_to, d.created_by AS d_created_by, d.status AS d_status, d.last_message_by
                FROM staff_discussion_followups f JOIN staff_discussions d ON d.id = f.discussion_id
                WHERE f.status = 'open'" . ($dueOnly ? ' AND (f.follow_up_date <= CURDATE() OR (f.follow_up_date IS NULL AND f.promised_date <= CURDATE()))' : '')
            . ($mineOnly ? ' AND f.responsible_id = ' . $me : '')
            . ' ORDER BY COALESCE(f.follow_up_date, f.promised_date) IS NULL, COALESCE(f.follow_up_date, f.promised_date), f.id LIMIT 300';
        $rows = discussion_rows($conn, $sql);
        $out = [];
        foreach ($rows as $r) {
            $d = ['id' => $r['discussion_id'], 'client_kind' => $r['client_kind'], 'client_id' => $r['client_id'], 'loan_id' => $r['discussion_loan_id'],
                'created_by' => $r['d_created_by'], 'assigned_to' => $r['assigned_to']];
            if (discussion_can_access($conn, $d)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    $where = match ($view) {
        'awaiting' => "d.status = 'open' AND d.assigned_to IS NOT NULL AND d.last_message_by <> d.assigned_to",
        'replied'  => "d.status = 'open' AND d.assigned_to IS NOT NULL AND d.last_message_by = d.assigned_to AND d.created_by <> d.assigned_to",
        'unread'   => "d.last_message_by <> {$me} AND (r.last_read_at IS NULL OR r.last_read_at <= d.last_message_at)",
        default    => '1 = 1',
    };
    if ($mineOnly) {
        $where .= " AND (d.created_by = {$me} OR d.assigned_to = {$me} OR EXISTS (SELECT 1 FROM staff_discussion_messages m WHERE m.discussion_id = d.id AND m.author_id = {$me}))";
    }
    $rows = discussion_rows($conn, "SELECT d.*, r.last_read_at,
            (SELECT m.body FROM staff_discussion_messages m WHERE m.discussion_id = d.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_body,
            (SELECT COUNT(*) FROM staff_discussion_messages m WHERE m.discussion_id = d.id) AS message_count,
            (SELECT COUNT(*) FROM staff_discussion_followups f WHERE f.discussion_id = d.id AND f.status = 'open') AS open_followups
        FROM staff_discussions d
        LEFT JOIN staff_discussion_reads r ON r.discussion_id = d.id AND r.user_id = {$me}
        WHERE {$where}
        ORDER BY d.last_message_at DESC LIMIT 300");
    $out = [];
    foreach ($rows as $d) {
        if (!discussion_can_access($conn, $d)) {
            continue;
        }
        $d['unread'] = (int)$d['last_message_by'] !== $me && ($d['last_read_at'] === null || $d['last_read_at'] <= $d['last_message_at']);
        $out[] = $d;
    }
    return $out;
}

/**
 * Sidebar badge: discussions with new messages for me that I'm part of, plus
 * open follow-ups I'm responsible for that are due. 0 before first use.
 */
function discussion_badge_count(mysqli $conn, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }
    try {
        $row = discussion_rows($conn, "SELECT
            (SELECT COUNT(*) FROM staff_discussions d
                LEFT JOIN staff_discussion_reads r ON r.discussion_id = d.id AND r.user_id = ?
                WHERE d.last_message_by <> ? AND (r.last_read_at IS NULL OR r.last_read_at <= d.last_message_at)
                  AND (d.created_by = ? OR d.assigned_to = ?
                       OR EXISTS (SELECT 1 FROM staff_discussion_messages m WHERE m.discussion_id = d.id AND m.author_id = ?))) AS unread,
            (SELECT COUNT(*) FROM staff_discussion_followups f
                WHERE f.status = 'open' AND f.responsible_id = ?
                  AND (f.follow_up_date <= CURDATE() OR (f.follow_up_date IS NULL AND f.promised_date <= CURDATE()))) AS due",
            'iiiiii', [$userId, $userId, $userId, $userId, $userId, $userId])[0] ?? [];
        return (int)($row['unread'] ?? 0) + (int)($row['due'] ?? 0);
    } catch (Throwable $e) {
        return 0; // tables appear on first use
    }
}

/** Open discussions about a borrower or loan (for a tab badge). */
function discussion_open_count(mysqli $conn, string $kind, int $clientId, int $loanId = 0): int
{
    try {
        $row = $loanId > 0
            ? discussion_rows($conn, "SELECT COUNT(*) AS c FROM staff_discussions WHERE loan_id = ? AND status = 'open'", 'i', [$loanId])[0]
            : discussion_rows($conn, "SELECT COUNT(*) AS c FROM staff_discussions WHERE client_kind = ? AND client_id = ? AND status = 'open'", 'si', [$kind, $clientId])[0];
        return (int)($row['c'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

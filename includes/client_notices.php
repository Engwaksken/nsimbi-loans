<?php
declare(strict_types=1);

/*
 * Notices for borrowers (client_notifications): loan decisions, offers,
 * information requests, payments, payment reminders and so on.
 *
 * Clients and staff borrowers have a bell in the page header, counting what
 * they have not seen, that opens the Notifications page (a table). The app has
 * the same (api.php get_notifications). Startups have a card on their dashboard.
 *
 * New notices are highlighted the first time they are shown and are then
 * marked read.
 */

require_once __DIR__ . '/loan_offers.php'; // loan_offers_ensure_schema()

const CLIENT_NOTICES_LIMIT = 300;

/** How many notices the user has not seen yet; 0 (logged) when it can't be read. */
function client_notices_unread(mysqli $conn, int $userId): int
{
    try {
        loan_offers_ensure_schema($conn);
        return (int)$conn->query("SELECT COUNT(*) FROM client_notifications WHERE user_id = {$userId} AND read_at IS NULL")->fetch_row()[0];
    } catch (Throwable $e) {
        error_log('Client notices count failed for user #' . $userId . ': ' . $e->getMessage());
        return 0;
    }
}

/**
 * The user's notices, newest first, each with 'is_new'. Showing them counts as
 * reading them, so they are marked read here.
 */
function client_notices_open(mysqli $conn, int $userId, int $limit = CLIENT_NOTICES_LIMIT): array
{
    loan_offers_ensure_schema($conn);
    $stmt = $conn->prepare('SELECT id, loan_id, event, title, body, read_at, created_at FROM client_notifications
        WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ?');
    $stmt->bind_param('ii', $userId, $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as &$row) {
        $row['is_new'] = $row['read_at'] === null;
    }
    unset($row);
    if ($rows) {
        // Up to the newest one shown: anything that arrives meanwhile stays new.
        $conn->query("UPDATE client_notifications SET read_at = NOW() WHERE user_id = {$userId} AND read_at IS NULL AND id <= "
            . max(array_map('intval', array_column($rows, 'id'))));
    }
    return $rows;
}

/** A notice's text as HTML. A long one shows its beginning, and all of it when tapped. */
function client_notice_body(string $body): string
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = trim($body);
    if (mb_strlen($body) <= 120 && !str_contains($body, "\n")) {
        return $e($body);
    }
    $short = mb_strimwidth((string)preg_replace('/\s+/u', ' ', $body), 0, 100, '...', 'UTF-8');
    return '<details><summary style="cursor:pointer">' . $e($short) . '</summary>'
        . '<div style="white-space:pre-line;margin-top:.5rem">' . $e($body) . '</div></details>';
}

/** The table on the Notifications page. The portal's footer adds the paging. */
function client_notices_table(array $rows): string
{
    if (!$rows) {
        return '<div class="empty-state text-center" style="padding:3rem 1rem"><i class="fas fa-bell-slash"></i>'
            . '<h3>No notifications yet</h3><p>News about your loans and payments will appear here.</p></div>';
    }
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<div class="table-wrap table-responsive"><table class="table mb-0" id="notificationsTable">'
        . '<thead><tr><th>Date</th><th>Notification</th><th>Details</th><th>Loan</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $loanId = (int)$row['loan_id'];
        $html .= '<tr><td style="white-space:nowrap">' . $e(date('j M Y, g:i A', strtotime((string)$row['created_at']) ?: time())) . '</td>'
            . '<td style="white-space:normal;min-width:170px"><strong>' . $e($row['title']) . '</strong>'
            . ($row['is_new'] ? ' <span class="badge badge-danger bg-danger">New</span>' : '') . '</td>'
            . '<td style="white-space:normal;min-width:260px">' . client_notice_body((string)$row['body']) . '</td>'
            . '<td>' . ($loanId > 0 ? '#' . $loanId : '-') . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** The card's HTML ('' when the user has no notices yet). */
function client_notices_panel(mysqli $conn, int $userId, int $limit = 6): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        loan_offers_ensure_schema($conn);
        $stmt = $conn->prepare('SELECT id, loan_id, event, title, body, read_at, created_at FROM client_notifications
            WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ?');
        $stmt->bind_param('ii', $userId, $limit);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Client notices failed for user #' . $userId . ': ' . $e->getMessage());
        return '';
    }
    if (!$rows) {
        return '';
    }

    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $colors = [
        'loan_approved' => '#15803d', 'loan_offer' => '#15803d', 'payment_confirmed' => '#15803d',
        'loan_rejected' => '#b91c1c', 'payment_rejected' => '#b91c1c',
        'loan_info_requested' => '#b45309',
    ];
    $unreadIds = [];
    $items = '';
    foreach ($rows as $row) {
        $new = $row['read_at'] === null;
        if ($new) {
            $unreadIds[] = (int)$row['id'];
        }
        $color = $colors[$row['event']] ?? '#4f46e5';
        $when = date('M j, Y g:i A', strtotime((string)$row['created_at']) ?: time());
        $items .= '<li style="padding:10px 12px;border-left:3px solid ' . $color . ';margin-bottom:8px;border-radius:6px;'
            . 'background:' . ($new ? '#eef2ff' : '#f8fafc') . '">'
            . '<div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">'
            . '<strong style="font-size:.9rem;color:#111827">' . $e($row['title'])
            . ($new ? ' <span style="background:#4f46e5;color:#fff;font-size:.65rem;padding:1px 6px;border-radius:8px;vertical-align:middle">NEW</span>' : '')
            . '</strong><small style="color:#6b7280">' . $e($when) . '</small></div>'
            . '<div style="font-size:.85rem;color:#374151;margin-top:4px;white-space:pre-line">' . $e(trim((string)$row['body'])) . '</div>'
            . '</li>';
    }

    if ($unreadIds) {
        try {
            $conn->query('UPDATE client_notifications SET read_at = NOW() WHERE read_at IS NULL AND user_id = ' . $userId
                . ' AND id IN (' . implode(',', $unreadIds) . ')');
        } catch (Throwable $ex) {
            error_log('Client notices mark-read failed: ' . $ex->getMessage());
        }
    }

    return '<div class="client-notices" style="background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:16px;margin:0 0 20px">'
        . '<div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">'
        . '<i class="fas fa-bell" style="color:#4f46e5"></i><strong style="font-size:1rem;color:#111827">Notifications</strong>'
        . ($unreadIds ? '<span style="background:#dc2626;color:#fff;font-size:.7rem;padding:1px 7px;border-radius:9px">' . count($unreadIds) . ' new</span>' : '')
        . '</div><ul style="list-style:none;margin:0;padding:0">' . $items . '</ul></div>';
}

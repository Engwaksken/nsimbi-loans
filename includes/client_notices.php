<?php
declare(strict_types=1);

/*
 * "Notifications" card on the borrower dashboards (clients, staff borrowers,
 * startups): the latest client_notifications rows for the signed-in user -
 * loan decisions, offers, information requests, payments and so on.
 *
 * New notices are highlighted the first time the card shows them and are
 * then marked read, so no extra page or button is needed.
 */

require_once __DIR__ . '/loan_offers.php'; // loan_offers_ensure_schema()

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

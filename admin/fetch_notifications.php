<?php
/*
 * Admin > Notifications list (JSON for admin/loan_messages.php).
 * Filters: search, period (see LM_PERIODS) with from/to for a custom range,
 * and status (read / unread). Returns the table rows, pagination and the
 * statistics for the chosen period.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require "db.php";
require_once dirname(__DIR__) . '/includes/loan_messages_filter.php';

header('Content-Type: application/json; charset=utf-8');

// Staff only (same roles as the admin area).
if (empty($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2, 6], true)) {
    http_response_code(403);
    exit;
}

function h($v){
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 20;
$offset = ($page - 1) * $limit;

[$where, $types, $params] = lm_filter_where($_GET);

// ===== COUNT =====
$stmt = $conn->prepare("SELECT COUNT(*) total FROM loan_messages $where");
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$totalRows = (int)$stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

$totalPages = max(1, (int)ceil($totalRows / $limit));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// ===== DATA =====
$stmt = $conn->prepare("SELECT * FROM loan_messages $where ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
$bindTypes = $types . 'ii';
$bindValues = array_merge($params, [$limit, $offset]);
$stmt->bind_param($bindTypes, ...$bindValues);
$stmt->execute();
$result = $stmt->get_result();

// ===== ROWS =====
$rows = '';
$i = $offset + 1;

while ($row = $result->fetch_assoc()) {
    $id = (int)$row['id'];
    $isRead = (int)$row['is_read'] === 1;

    $rows .= "
<tr class='notification-row " . ($isRead ? '' : 'unread-row') . "' data-id='{$id}' style='cursor:pointer'>
    <td class='lm-check'><input type='checkbox' class='form-check-input lm-select' value='{$id}' aria-label='Select notification {$i}'></td>
    <td>{$i}</td>
    <td>" . h($row['sender_name']) . "</td>
    <td>" . h(ucwords(str_replace('_', ' ', (string)$row['message_type']))) . "</td>
    <td>
        <span class='badge " . ($isRead ? 'badge-read' : 'badge-unread') . "'>" . ($isRead ? 'Read' : 'Unread') . "</span>
    </td>
    <td>" . h(date('M d, Y H:i', strtotime((string)$row['created_at']))) . "</td>
    <td class='text-center'>
        " . (!$isRead ? "
            <button type='button' class='btn btn-sm btn-outline-primary mark-read-btn'>
                <i class='fas fa-check'></i> Read
            </button>
        " : "
            <span class='text-muted small'>Done</span>
        ") . "
    </td>
</tr>";
    $i++;
}
$stmt->close();

// ===== PAGINATION (first, last and pages around the current one) =====
$pagination = '';
if ($totalPages > 1) {
    $pagination .= '<ul class="pagination justify-content-center flex-wrap">';
    $shown = 0;
    for ($p = 1; $p <= $totalPages; $p++) {
        if ($p !== 1 && $p !== $totalPages && abs($p - $page) > 2) {
            if ($shown !== -1) {
                $pagination .= "<li class='page-item disabled'><span class='page-link'>&hellip;</span></li>";
                $shown = -1;
            }
            continue;
        }
        $shown = $p;
        $active = ($p === $page) ? 'active' : '';
        $pagination .= "<li class='page-item $active'><a href='#' class='page-link' data-page='$p'>$p</a></li>";
    }
    $pagination .= '</ul>';
}

$from = $totalRows ? $offset + 1 : 0;
$to = min($offset + $limit, $totalRows);

echo json_encode([
    'rows'       => $rows ?: "<tr><td colspan='7' class='text-center text-muted py-4'>No notifications match these filters.</td></tr>",
    'pagination' => $pagination,
    'summary'    => $totalRows ? "Showing {$from}-{$to} of " . number_format($totalRows) : '',
    'total'      => $totalRows,
    'stats'      => lm_stats($conn, $_GET),
]);

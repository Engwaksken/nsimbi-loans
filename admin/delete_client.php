<?php
/*
 * Delete clients.
 *   GET  ?client_id=N           one client (the trash button on a client row)
 *   POST action=bulk_delete     the clients ticked on clients.php (ids[])
 * A client with loan or payment records is refused by the database (foreign
 * keys) and left in place; loan officers may only delete their own clients.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require "db.php";
require_once dirname(__DIR__) . '/includes/officer_assignment.php';
require_once dirname(__DIR__) . '/includes/bulk_delete.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Admin area only: admins (1), loan officers (2) and accountants (6).
if (empty($_SESSION['logged_in']) || !in_array((int)($_SESSION['role'] ?? 0), [1, 2, 6], true)) {
    header('Location: ../login.php');
    exit;
}

/**
 * Delete one client (customers row + user). Returns null when deleted,
 * otherwise why it was not.
 */
function client_delete_one(mysqli $conn, int $clientId): ?string
{
    $stmt = $conn->prepare("SELECT c.user_id FROM customers c JOIN user u ON u.id = c.user_id WHERE c.user_id = ? LIMIT 1");
    $stmt->bind_param("i", $clientId);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$exists) {
        return 'not found; it may have already been deleted';
    }
    if (!officer_may_access_client($conn, 'customer', $clientId)) {
        return 'not one of your clients';
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("DELETE FROM customers WHERE user_id = ?");
        $stmt->bind_param("i", $clientId);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("DELETE FROM user WHERE id = ?");
        $stmt->bind_param("i", $clientId);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        return null;
    } catch (Throwable $e) {
        $conn->rollback();
        if (str_contains($e->getMessage(), 'foreign key constraint')) {
            return 'has loan or payment records; block the client instead';
        }
        error_log('Client delete failed for ' . $clientId . ': ' . $e->getMessage());
        return 'could not be deleted';
    }
}

/** Where to go back to: clients.php with its filters, or another admin list page. */
function client_delete_return(): string
{
    $return = (string)($_POST['return'] ?? '');
    return preg_match('~^[a-z_]+\.php(\?[^\s"<>]*)?$~i', $return) ? $return : 'clients.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_delete') {
    $back = client_delete_return();
    if (!bulk_csrf_ok()) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Your session expired. Please try again.'];
        header('Location: ' . $back, true, 303);
        exit;
    }

    $deleted = 0;
    $skipped = [];
    foreach (bulk_ids() as $id) {
        $stmt = $conn->prepare("SELECT TRIM(CONCAT(COALESCE(fname, ''), ' ', COALESCE(lname, ''))) FROM user WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $name = (string)($stmt->get_result()->fetch_row()[0] ?? '');
        $stmt->close();

        $why = client_delete_one($conn, $id);
        if ($why === null) {
            $deleted++;
        } else {
            $skipped[] = ($name !== '' ? $name : 'Client #' . $id) . ' (' . $why . ')';
        }
    }

    $_SESSION['flash'] = [
        'type'    => $skipped ? ($deleted > 0 ? 'warning' : 'error') : 'success',
        'message' => bulk_summary($deleted, $skipped, 'client', 'clients'),
    ];
    header('Location: ' . $back, true, 303);
    exit;
}

$client_id = (int)($_GET['client_id'] ?? $_GET['user_id'] ?? $_GET['id'] ?? 0);

if ($client_id <= 0) {
    echo "<div class='alert alert-warning'>Invalid client ID.</div>";
    require "footer.php";
    exit;
}

$why = client_delete_one($conn, $client_id);
if ($why === null) {
    header("Location: clients.php?msg=Client+deleted+successfully");
    exit;
}

echo "<div class='alert alert-danger'>This client " . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . ".</div>";

require "footer.php";

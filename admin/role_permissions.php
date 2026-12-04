<?php
declare(strict_types=1);

$phead = 'Roles & Permissions';
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__) . '/includes/officer_assignment.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['logged_in']) || (int)($_SESSION['role'] ?? 0) !== 1) {
    header('Location: dashboard.php');
    exit;
}

if (empty($_SESSION['role_permissions_csrf'])) {
    $_SESSION['role_permissions_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['role_permissions_csrf'];
$notice = '';
$noticeType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $notice = 'Your session expired. Please try again.';
        $noticeType = 'danger';
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['global_access'] ?? [])), static fn($id) => $id > 0)));
        $valid = [];
        $result = $conn->query('SELECT id FROM user WHERE role = 2');
        while ($result && ($row = $result->fetch_assoc())) {
            $id = (int)$row['id'];
            if (in_array($id, $ids, true)) {
                $valid[] = $id;
            }
        }
        app_setting_set($conn, 'officer_global_client_access', (string)json_encode($valid), (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0));
        $notice = 'Loan officer permissions saved.';
    }
}

$allowed = json_decode(app_setting_get($conn, 'officer_global_client_access', '[]'), true);
$allowed = is_array($allowed) ? array_map('intval', $allowed) : [];
$officers = [];
$result = $conn->query('SELECT id, fname, lname, email FROM user WHERE role = 2 ORDER BY fname, lname');
while ($result && ($row = $result->fetch_assoc())) {
    $officers[] = $row;
}

require 'nav-head.php';
?>
<div class="container-fluid p-3">
    <div class="card shadow-sm">
        <div class="card-header"><h5 class="mb-0">Roles &amp; Permissions</h5></div>
        <div class="card-body">
            <p class="text-muted">Manage the all-district client permission for individual Loan Officers. Selected officers can view and manage every district’s clients, including staff/members, startups, and ESO clients. Unselected officers remain limited to their assigned clients.</p>
            <?php if ($notice !== ''): ?><div class="alert alert-<?= htmlspecialchars($noticeType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <?php if (!$officers): ?><div class="alert alert-info">No Loan Officer accounts were found.</div><?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead><tr><th>Loan Officer</th><th>Email</th><th>View &amp; manage all clients</th></tr></thead>
                        <tbody>
                        <?php foreach ($officers as $officer): $id = (int)$officer['id']; ?>
                            <tr>
                                <td><?= htmlspecialchars(trim((string)$officer['fname'] . ' ' . (string)$officer['lname']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string)($officer['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><input class="form-check-input" type="checkbox" name="global_access[]" value="<?= $id ?>" aria-label="Grant all-client access" <?= in_array($id, $allowed, true) ? 'checked' : '' ?>></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button class="btn btn-primary" type="submit">Save permissions</button>
            </form>
        </div>
    </div>
</div>
<?php require 'footer.php'; ?>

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
<main class="container-fluid px-3 px-lg-4 py-4">
    <header class="page-header">
        <div>
            <h1 class="title"><i class="fas fa-user-lock text-primary me-2" aria-hidden="true"></i>Roles &amp; Permissions</h1>
            <p class="sub">Control which loan officers can access clients beyond their assigned districts.</p>
        </div>
        <span class="badge bg-light text-dark border"><i class="fas fa-shield-alt text-primary me-1" aria-hidden="true"></i>Administrator access</span>
    </header>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($noticeType, ENT_QUOTES, 'UTF-8') ?> alert-dismissible fade show" role="alert">
            <i class="fas <?= $noticeType === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> me-2" aria-hidden="true"></i><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4" aria-labelledby="permission-overview-title">
        <div class="card-body p-4">
            <div class="d-flex align-items-start gap-3">
                <div class="text-primary fs-4" aria-hidden="true"><i class="fas fa-globe-africa"></i></div>
                <div>
                    <h2 class="h5 mb-2" id="permission-overview-title">All-district client access</h2>
                    <p class="text-muted mb-3">Grant this permission to a Loan Officer to view and manage clients across all districts, including customers, staff/members, startups and ESO clients. Officers without this permission continue to see only clients assigned to them.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge bg-light text-dark border"><i class="fas fa-eye text-primary me-1" aria-hidden="true"></i>View all clients</span>
                        <span class="badge bg-light text-dark border"><i class="fas fa-edit text-primary me-1" aria-hidden="true"></i>Manage all clients</span>
                        <span class="badge bg-light text-dark border"><i class="fas fa-map-marked-alt text-primary me-1" aria-hidden="true"></i>All districts</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="card border-0 shadow-sm" aria-labelledby="officer-permissions-title">
        <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 mb-1" id="officer-permissions-title">Loan Officer permissions</h2>
                <p class="text-muted small mb-0">Select each officer who should have organization-wide client access.</p>
            </div>
            <span class="badge bg-light text-dark border"><?= count($officers) ?> officer<?= count($officers) === 1 ? '' : 's' ?></span>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <?php if (!$officers): ?>
                <div class="card-body"><div class="alert alert-info mb-0">No Loan Officer accounts were found.</div></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light"><tr><th class="ps-4">Loan Officer</th><th>Email</th><th class="text-center">All-district access</th></tr></thead>
                        <tbody>
                        <?php foreach ($officers as $officer): $id = (int)$officer['id']; $hasAccess = in_array($id, $allowed, true); ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-semibold"><?= htmlspecialchars(trim((string)$officer['fname'] . ' ' . (string)$officer['lname']), ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-muted small">Loan Officer</div>
                                </td>
                                <td class="text-muted"><?= htmlspecialchars((string)($officer['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?: '—' ?></td>
                                <td class="text-center">
                                    <div class="form-check form-switch d-inline-flex align-items-center gap-2 mb-0">
                                        <input class="form-check-input" type="checkbox" role="switch" name="global_access[]" value="<?= $id ?>" id="officer-access-<?= $id ?>" aria-label="Grant all-district access to <?= htmlspecialchars(trim((string)$officer['fname'] . ' ' . (string)$officer['lname']), ENT_QUOTES, 'UTF-8') ?>" <?= $hasAccess ? 'checked' : '' ?>>
                                        <label class="form-check-label small <?= $hasAccess ? 'text-success fw-semibold' : 'text-muted' ?>" for="officer-access-<?= $id ?>"><?= $hasAccess ? 'Enabled' : 'Assigned clients' ?></label>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <div class="card-footer bg-white border-top d-flex flex-wrap justify-content-between align-items-center gap-2 px-4 py-3">
                <span class="text-muted small"><i class="fas fa-info-circle me-1" aria-hidden="true"></i>Changes take effect on the officer’s next request.</span>
                <button class="btn btn-primary" type="submit"><i class="fas fa-save me-2" aria-hidden="true"></i>Save permissions</button>
            </div>
        </form>
    </section>
</main>
<?php require 'footer.php'; ?>

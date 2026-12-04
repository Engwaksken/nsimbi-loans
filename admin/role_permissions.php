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
        $actorId = (int)($_SESSION['user_id'] ?? $_SESSION['logged_in'] ?? 0);
        $configs = json_decode(app_setting_get($conn, 'officer_client_permissions', '{}'), true);
        $configs = is_array($configs) ? $configs : [];
        // Officers that were on the submitted form (hidden officer_ids[]).
        $postedIds = array_map('intval', (array)($_POST['officer_ids'] ?? []));
        $result = $conn->query('SELECT id FROM user WHERE role = ' . OFFICER_ROLE);
        $role2 = [];
        while ($result && ($row = $result->fetch_assoc())) {
            $role2[(int)$row['id']] = true;
        }
        // Only loan officers (role 2) are saved; any other posted id is ignored.
        foreach (array_keys($role2) as $id) {
            if (in_array($id, $postedIds, true)) {
                $categories = array_values(array_intersect(array_keys(OFFICER_CLIENT_TABLES), array_map('strval', (array)($_POST['categories'][$id] ?? []))));
                $districts = array_values(array_intersect(UGANDA_DISTRICTS, array_map('strval', (array)($_POST['districts'][$id] ?? []))));
                $configs[(string)$id] = ['categories' => $categories, 'all_districts' => isset($_POST['all_districts'][$id]), 'districts' => $districts];
            } else {
                // Not on the form: keep what applies today (including legacy grants) rather than revoking it.
                $configs[(string)$id] = officer_permissions($conn, $id);
            }
        }
        // Prune saved grants for accounts that are no longer loan officers.
        $configs = array_intersect_key($configs, array_fill_keys(array_map('strval', array_keys($role2)), true));
        app_setting_set($conn, 'officer_client_permissions', (string)json_encode($configs), $actorId);
        // Legacy all-client grants stay in force for officers who still hold the role; drop the rest.
        $legacy = json_decode(app_setting_get($conn, 'officer_global_client_access', '[]'), true);
        $legacyKept = [];
        foreach ((is_array($legacy) ? $legacy : []) as $legacyId) {
            $legacyId = (int)$legacyId;
            if (isset($role2[$legacyId]) && !in_array($legacyId, $legacyKept, true)) {
                $legacyKept[] = $legacyId;
            }
        }
        app_setting_set($conn, 'officer_global_client_access', (string)json_encode($legacyKept), $actorId);
        // Drop the per-request cache so the page below shows what was just saved.
        officer_permissions_cache_clear();
        $notice = 'Loan officer permissions saved.';
    }
}

$permissionMap = json_decode(app_setting_get($conn, 'officer_client_permissions', '{}'), true);
$permissionMap = is_array($permissionMap) ? $permissionMap : [];
$officers = [];
// Same active-status filter as officer_list(): inactive officers are not listed.
$statusSql = loan_table_has_column($conn, 'user', 'status') ? ' AND COALESCE(status, 1) = 1' : '';
$result = $conn->query('SELECT id, fname, lname, email FROM user WHERE role = ' . OFFICER_ROLE . $statusSql . ' ORDER BY fname, lname');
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
                    <h2 class="h5 mb-2" id="permission-overview-title">Configurable client access</h2>
                    <p class="text-muted mb-3">Grant access by client category and district. Categories or districts not selected remain limited to clients assigned to the officer.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge bg-light text-dark border">Customers</span><span class="badge bg-light text-dark border">Staff / Members</span><span class="badge bg-light text-dark border">Startups</span><span class="badge bg-light text-dark border">ESO / Organisations</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="card border-0 shadow-sm" aria-labelledby="officer-permissions-title">
        <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 mb-1" id="officer-permissions-title">Loan Officer permissions</h2>
                <p class="text-muted small mb-0">Set permitted categories and districts for each officer.</p>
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
                        <thead class="table-light"><tr><th class="ps-4">Loan Officer</th><th>Email</th><th>Categories</th><th>Districts</th></tr></thead>
                        <tbody>
                        <?php foreach ($officers as $officer): $id = (int)$officer['id']; $config = officer_permissions($conn, $id); ?>
                            <tr>
                                <td class="ps-4">
                                    <input type="hidden" name="officer_ids[]" value="<?= $id ?>">
                                    <div class="fw-semibold"><?= htmlspecialchars(trim((string)$officer['fname'] . ' ' . (string)$officer['lname']), ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="text-muted small">Loan Officer</div>
                                </td>
                                <td class="text-muted"><?= htmlspecialchars((string)($officer['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?: '—' ?></td>
                                <td><div class="d-flex flex-column">
                                    <?php foreach (OFFICER_CLIENT_TABLES as $kind => $_table): ?><label class="small"><input type="checkbox" name="categories[<?= $id ?>][]" value="<?= $kind ?>" <?= in_array($kind, $config['categories'], true) ? 'checked' : '' ?>> <?= htmlspecialchars(ucfirst($kind === 'member' ? 'Staff / Members' : ($kind === 'organisation' ? 'ESO / Organisations' : $kind)), ENT_QUOTES, 'UTF-8') ?></label><?php endforeach; ?>
                                </div></td>
                                <td><label class="small d-block"><input type="checkbox" name="all_districts[<?= $id ?>]" value="1" <?= $config['all_districts'] ? 'checked' : '' ?>> All districts</label><select class="form-select form-select-sm" name="districts[<?= $id ?>][]" multiple size="4">
                                    <?php foreach (UGANDA_DISTRICTS as $district): ?><option value="<?= htmlspecialchars($district, ENT_QUOTES, 'UTF-8') ?>" <?= in_array($district, $config['districts'], true) ? 'selected' : '' ?>><?= htmlspecialchars($district, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                                </select>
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

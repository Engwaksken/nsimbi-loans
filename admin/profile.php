<?php
declare(strict_types=1);

require "nav-head.php";
require_once dirname(__DIR__) . '/includes/notification_preferences.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['logged_in'])) {
    page_error(403, 'Please sign in to continue.');
}

if (!isset($conn)) {
    require "db.php";
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$userId = (int)$_SESSION['logged_in'];

$stmt = $conn->prepare("
    SELECT id, fname, lname, username, email, status, role, datetime, image_url
    FROM user
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {
    page_error(500, '', 'User query failed: ' . $conn->error);
}

$stmt->bind_param("i", $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    page_error(404, 'User not found.');
}

$fullName = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? ''));
$initials = strtoupper(substr((string)($user['fname'] ?? 'U'), 0, 1) . substr((string)($user['lname'] ?? ''), 0, 1));

if (empty($_SESSION['admin_photo_csrf'])) {
    $_SESSION['admin_photo_csrf'] = bin2hex(random_bytes(16));
}

$message = $_SESSION['message'] ?? '';
$messageType = $_SESSION['message_type'] ?? 'info';
unset($_SESSION['message'], $_SESSION['message_type']);
?>

<div class="container-fluid py-4 pg-profile">

    <div class="page-header mb-4">
        <div>
            <div class="title">My Profile</div>
            <div class="sub">View and update your account information.</div>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert <?= $messageType === 'success' ? 'alert-success' : 'alert-danger' ?> alert-dismissible fade show">
            <?= h($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="profile-grid">

        <div class="card">
            <div class="profile-cover"></div>

            <div class="profile-avatar-wrap">
                <?= profile_avatar($user['image_url'] ?? '', $initials ?: 'U', 'profile-avatar') ?>
                <div class="profile-name"><?= h($fullName ?: 'User') ?></div>
                <div class="profile-email"><?= h($user['email'] ?? '') ?></div>
            </div>

            <form method="POST" action="profile_photo_action.php" enctype="multipart/form-data" id="photoForm" novalidate style="padding:0 1.25rem 1rem">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['admin_photo_csrf']) ?>">
                <div class="selfie-box" data-selfie>
                    <div class="selfie-preview"><img alt="Your photo" hidden><i class="fas fa-user"></i></div>
                    <div class="selfie-body">
                        <button type="button" class="btn btn-sm btn-primary" data-selfie-start><i class="fas fa-camera"></i> <?= ($user['image_url'] ?? '') !== '' ? 'Change photo' : 'Add photo' ?></button>
                        <div class="selfie-help" data-selfie-help>Take a selfie with your camera.</div>
                    </div>
                    <input type="file" class="selfie-input" name="profile_img" accept="image/jpeg,image/png" capture="user" required aria-label="Your photo">
                </div>
                <button type="submit" class="btn btn-primary btn-sm mt-2" id="photoSave" disabled><i class="fas fa-check"></i> Save photo</button>
            </form>

            <div class="profile-info-list">
                <div class="profile-info-item">
                    <div class="profile-info-label">Username</div>
                    <div class="profile-info-value"><?= h($user['username'] ?? 'N/A') ?></div>
                </div>

                <div class="profile-info-item">
                    <div class="profile-info-label">Status</div>
                    <div class="profile-info-value">
                        <?php if ((int)$user['status'] === 1): ?>
                            <span class="badge badge-success"><i class="fas fa-check-circle"></i> Active</span>
                        <?php else: ?>
                            <span class="badge badge-danger"><i class="fas fa-ban"></i> Blocked</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="profile-info-item">
                    <div class="profile-info-label">Role</div>
                    <div class="profile-info-value"><?= h($user['role'] ?? 'N/A') ?></div>
                </div>

                <div class="profile-info-item">
                    <div class="profile-info-label">Created</div>
                    <div class="profile-info-value">
                        <?= !empty($user['datetime']) ? h(date('M d, Y', strtotime((string)$user['datetime']))) : 'N/A' ?>
                    </div>
                </div>
            </div>
        </div>

        <div>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title">
                        <i class="fas fa-user-edit me-2"></i>Edit Profile
                    </h5>
                </div>

                <div class="card-body">
                    <form method="POST" action="includes/process-profile.php">
                        <input type="hidden" name="action" value="update_profile">
                        <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">

                        <div class="grid-2">
                            <div>
                                <label class="form-label fw-bold">First Name</label>
                                <input type="text" name="fname" class="form-control" value="<?= h($user['fname']) ?>" required>
                            </div>

                            <div>
                                <label class="form-label fw-bold">Last Name</label>
                                <input type="text" name="lname" class="form-control" value="<?= h($user['lname']) ?>" required>
                            </div>

                            <div>
                                <label class="form-label fw-bold">Username</label>
                                <input type="text" name="username" class="form-control" value="<?= h($user['username']) ?>" required>
                            </div>

                            <div>
                                <label class="form-label fw-bold">Email</label>
                                <input type="email" name="email" class="form-control" value="<?= h($user['email']) ?>" required>
                            </div>
                        </div>

                        <div class="text-end mt-4">
                            <button type="submit" class="btn bg-gradient-info">
                                <i class="fas fa-save me-1"></i> Update Profile
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title">
                        <i class="fas fa-lock me-2"></i>Update Password
                    </h5>
                </div>

                <div class="card-body">
                    <form method="POST" action="includes/process-profile.php">
                        <input type="hidden" name="action" value="update_password">
                        <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">

                        <div class="grid-2">
                            <div>
                                <label class="form-label fw-bold">New Password</label>
                                <input type="password" name="password" class="form-control" placeholder="New password" required>
                            </div>

                            <div>
                                <label class="form-label fw-bold">Confirm Password</label>
                                <input type="password" name="con_password" class="form-control" placeholder="Confirm password" required>
                            </div>
                        </div>

                        <div class="text-end mt-4">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-key me-1"></i> Save Password
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title">
                        <i class="fas fa-bell me-2"></i>Notifications
                    </h5>
                </div>

                <div class="card-body">
                    <?= notification_prefs_form($conn) ?>
                </div>
            </div>
        </div>

    </div>
</div>

<script src="<?= h(asset_url('assets/js/selfie-capture.js')) ?>"></script>
<script>
document.getElementById('photoForm').addEventListener('selfie:change', function () {
    document.getElementById('photoSave').disabled = false;
});
</script>
<?php require "footer.php"; ?>
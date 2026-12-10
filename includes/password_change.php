<?php
declare(strict_types=1);

/**
 * Changing one's own password, for the mobile API (change_password).
 * Same rules as the website's change-password pages: the current password,
 * at least PASSWORD_MIN_LENGTH characters, typed twice, and not the same as
 * the current one.
 *
 * Wrong current passwords are limited per account (PASSWORD_CHANGE_MAX_FAILS
 * in PASSWORD_CHANGE_WINDOW seconds), so a stolen app token cannot be used to
 * guess the password and take the account over.
 */

require_once __DIR__ . '/startup_applications.php'; // PASSWORD_MIN_LENGTH

const PASSWORD_CHANGE_MAX_FAILS = 5;
const PASSWORD_CHANGE_WINDOW = 900;
/** bcrypt ignores anything past 72 bytes. */
const PASSWORD_MAX_BYTES = 72;

final class PasswordChangeError extends DomainException
{
    /** @param array<string,string> $errors field => message */
    public function __construct(public readonly array $errors, string $message = 'Please check the highlighted fields.', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function password_change_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->query('CREATE TABLE IF NOT EXISTS password_change_fails (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        failed_at DATETIME NOT NULL,
        INDEX idx_pcf_user (user_id, failed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function password_change_recent_fails(mysqli $conn, int $userId): int
{
    $since = date('Y-m-d H:i:s', time() - PASSWORD_CHANGE_WINDOW);
    $stmt = $conn->prepare('SELECT COUNT(*) FROM password_change_fails WHERE user_id = ? AND failed_at > ?');
    $stmt->bind_param('is', $userId, $since);
    $stmt->execute();
    $n = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
}

/** Changes the user's password, or throws PasswordChangeError. */
function password_change(mysqli $conn, int $userId, string $current, string $new, string $confirm): void
{
    password_change_ensure_schema($conn);
    if (password_change_recent_fails($conn, $userId) >= PASSWORD_CHANGE_MAX_FAILS) {
        throw new PasswordChangeError([], 'Too many wrong passwords. Please wait 15 minutes and try again.', 429);
    }

    $errors = [];
    if ($current === '') {
        $errors['current_password'] = 'Enter your current password.';
    }
    if (strlen($new) < PASSWORD_MIN_LENGTH) {
        $errors['new_password'] = 'The new password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    } elseif (strlen($new) > PASSWORD_MAX_BYTES) {
        $errors['new_password'] = 'The new password is too long (at most ' . PASSWORD_MAX_BYTES . ' characters).';
    } elseif (!hash_equals($new, $confirm)) {
        $errors['confirm_password'] = 'The two new passwords do not match.';
    }
    if ($errors) {
        throw new PasswordChangeError($errors);
    }

    $stmt = $conn->prepare('SELECT password FROM user WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_row()[0] ?? '');
    $stmt->close();

    if ($hash === '' || !password_verify($current, $hash)) {
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare('INSERT INTO password_change_fails (user_id, failed_at) VALUES (?, ?)');
        $stmt->bind_param('is', $userId, $now);
        $stmt->execute();
        $stmt->close();
        throw new PasswordChangeError(['current_password' => 'Your current password is incorrect.']);
    }
    if (password_verify($new, $hash)) {
        throw new PasswordChangeError(['new_password' => 'The new password must be different from the current one.']);
    }

    $newHash = password_hash($new, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('UPDATE user SET password = ? WHERE id = ?');
    $stmt->bind_param('si', $newHash, $userId);
    $stmt->execute();
    $stmt->close();

    $stmt = $conn->prepare('DELETE FROM password_change_fails WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

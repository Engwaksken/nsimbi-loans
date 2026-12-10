<?php
declare(strict_types=1);

/*
 * Sign-up photos that must not be public: the National ID (front and back)
 * and the selfie a member takes when signing up in the app (add_client).
 *
 * They are saved in storage/signup/ (storage/.htaccess denies all web
 * access) and the database keeps "storage/signup/<file>". Pages link to them
 * through /file.php, which shows a photo only to an administrator, to a loan
 * officer who may see that client, or to the member it belongs to.
 *
 * Photos saved before this change stay in uploads/ and keep working.
 */

const PRIVATE_UPLOAD_DIR = 'storage/signup';
const PRIVATE_UPLOAD_MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

/** True for a path saved by private_upload_dir_for_api(), e.g. storage/signup/20261210_ab12_id_front.jpg */
function private_upload_is_path(?string $path): bool
{
    return (bool)preg_match('#^storage/signup/[A-Za-z0-9_]+\.(jpg|png|gif|webp)$#', trim((string)$path));
}

/** Absolute path of a private photo, or null if the path is not one or the file is gone. */
function private_upload_abs(?string $path): ?string
{
    if (!private_upload_is_path($path)) {
        return null;
    }
    $abs = dirname(__DIR__) . '/' . trim((string)$path);
    return is_file($abs) ? $abs : null;
}

/**
 * The folder to give saveBase64Image(), relative to the site root (api.php
 * runs there). Creates it with an empty index.html; storage/.htaccess
 * already denies web access to everything below storage/.
 */
function private_upload_dir_for_api(): string
{
    $root = dirname(__DIR__);
    $abs = $root . '/' . PRIVATE_UPLOAD_DIR;
    if (!is_dir($abs) && !mkdir($abs, 0750, true) && !is_dir($abs)) {
        throw new RuntimeException('Could not create the sign-up photo folder.');
    }
    $guards = [
        $root . '/storage/.htaccess' => "Require all denied\nDeny from all\n",
        $root . '/storage/index.html' => '',
        $abs . '/index.html' => '',
    ];
    foreach ($guards as $file => $content) {
        if (!is_file($file)) {
            @file_put_contents($file, $content);
        }
    }
    return PRIVATE_UPLOAD_DIR . '/';
}

/** Link to the viewer, from a page one folder below the root (admin/, clients/, staff/). */
function private_upload_url(string $path): string
{
    return '../file.php?p=' . rawurlencode(trim($path));
}

/** The user the photo belongs to (selfie, ID front or ID back), or 0. */
function private_upload_owner(mysqli $conn, string $path): int
{
    $stmt = $conn->prepare('SELECT id FROM user WHERE image_url = ? LIMIT 1');
    $stmt->bind_param('s', $path);
    $stmt->execute();
    $id = (int)($stmt->get_result()->fetch_assoc()['id'] ?? 0);
    $stmt->close();
    if ($id > 0) {
        return $id;
    }
    $stmt = $conn->prepare('SELECT user_id FROM customers WHERE id_front = ? OR id_back = ? LIMIT 1');
    $stmt->bind_param('ss', $path, $path);
    $stmt->execute();
    $id = (int)($stmt->get_result()->fetch_assoc()['user_id'] ?? 0);
    $stmt->close();
    return $id;
}

/**
 * May the signed-in web user see this photo? Administrators: yes. Loan
 * officers: only for a client they may open. Anyone else: only their own.
 */
function private_upload_may_view(mysqli $conn, string $path, int $role, int $userId): bool
{
    if ($userId <= 0 || !private_upload_is_path($path)) {
        return false;
    }
    $owner = private_upload_owner($conn, $path);
    if ($owner <= 0) {
        return $role === 1;
    }
    if ($owner === $userId || $role === 1) {
        return true;
    }
    if ($role === 2) {
        require_once __DIR__ . '/officer_assignment.php';
        return officer_may_access_client($conn, 'customer', $owner);
    }
    return false;
}

/** Send the photo and stop. */
function private_upload_stream(string $abs): void
{
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . (PRIVATE_UPLOAD_MIME[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($abs));
    header('Content-Disposition: inline; filename="' . basename($abs) . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'");
    header('Cache-Control: private, max-age=300');
    readfile($abs);
    exit;
}

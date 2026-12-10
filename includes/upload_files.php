<?php
declare(strict_types=1);

/**
 * Files that arrive in a mobile API request as base64, made to look like a
 * checked upload so the website's storage functions can keep them.
 *
 * Website uploads are moved with move_uploaded_file(). API files are written
 * to a temporary file by api_upload_from_base64(), which marks them with
 * 'api_tmp' => true; upload_move() then renames them instead. PHP builds
 * $_FILES itself, so a website request cannot set that marker.
 */

/**
 * Decode, size-check and type-check one base64 file.
 * Returns ['tmp_name', 'name', 'size', 'mime', 'error' => UPLOAD_ERR_OK, 'api_tmp' => true].
 * Throws DomainException with a message for the user. The temporary file is
 * removed when the request ends if nothing has moved it.
 *
 * @param array<string, string> $allowedMime mime => extension
 */
function api_upload_from_base64(string $base64, string $name, string $label, int $maxBytes, array $allowedMime): array
{
    $bytes = base64_decode((string)preg_replace('#^data:[^;]+;base64,#', '', $base64), true);
    if ($bytes === false || $bytes === '') {
        throw new DomainException("The {$label} could not be read. Please attach it again.");
    }
    if (strlen($bytes) > $maxBytes) {
        throw new DomainException("The {$label} is too large. The maximum is " . (int)round($maxBytes / 1048576) . ' MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
    if (!isset($allowedMime[$mime])) {
        throw new DomainException("The {$label} must be a JPG, PNG or WebP image or a PDF.");
    }
    $tmp = tempnam(sys_get_temp_dir(), 'nsapi');
    if ($tmp === false || file_put_contents($tmp, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not write a temporary upload file.');
    }
    register_shutdown_function(static function () use ($tmp): void {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    });
    $name = mb_substr(basename(str_replace('\\', '/', trim($name))), 0, 255, 'UTF-8');
    return [
        'tmp_name' => $tmp,
        'name' => $name !== '' ? $name : 'photo.' . $allowedMime[$mime],
        'size' => strlen($bytes),
        'mime' => $mime,
        'error' => UPLOAD_ERR_OK,
        'api_tmp' => true,
    ];
}

/** Move a checked upload into storage: a website upload, or a file from api_upload_from_base64(). */
function upload_move(string $tmp, string $dest, bool $fromApi): bool
{
    if (!$fromApi) {
        return move_uploaded_file($tmp, $dest);
    }
    if (@rename($tmp, $dest)) {
        return true;
    }
    // Different disk: copy, then remove the temporary file.
    if (@copy($tmp, $dest)) {
        @unlink($tmp);
        return true;
    }
    return false;
}

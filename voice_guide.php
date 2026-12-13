<?php
declare(strict_types=1);

/*
 * The mobile app's voice recordings (made under admin System > App Voices).
 *
 *   GET voice_guide.php            {"lg": {"words": "file.wav", ...}, "sw": {...}}
 *   GET voice_guide.php?file=NAME  one recording
 *
 * No sign-in: the app also speaks on the welcome and sign-up screens, and the
 * recordings hold only the app's own prompts. Nothing is sent while the admin
 * has the recordings switched off.
 */

require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/voice_guide.php';

try {
    if (isset($_GET['file'])) {
        $file = is_string($_GET['file']) ? $_GET['file'] : '';
        if (!voice_is_live($conn) || str_starts_with($file, 'sample_')) {
            http_response_code(404);
            exit;
        }
        voice_send_file($file, 'public, max-age=31536000, immutable');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    echo json_encode(voice_manifest($conn), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('voice_guide.php: ' . $e->getMessage());
    http_response_code(500);
}

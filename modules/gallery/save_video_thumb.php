<?php
/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * save_video_thumb.php — Save a browser-captured video frame as the thumbnail
 *
 * Fallback for videos uploaded without a thumbnail (for example an older
 * upload or a browser that could not capture a frame at upload time).  The
 * browser draws one frame of the video onto a canvas and uploads it here; it
 * is re-encoded as JPEG and stored as the video's thumbnail_path so it is
 * captured once and then used everywhere.
 *
 * POST parameters:
 *   csrf_token  string  CSRF token
 *   media_id    int     Video media ID
 *   thumbnail   file    JPEG/PNG/WebP image captured from the video
 *
 * Response: JSON { ok, thumb_url, error }
 */

declare(strict_types=1);
require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

$user    = json_api_guard('POST');
$mediaId = sanitise_int($_POST['media_id'] ?? 0);

if ($mediaId < 1) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid media']);
    exit;
}

$media = db_row(
    'SELECT id, user_id, type, storage_path, thumbnail_path
     FROM media WHERE id = ? AND is_deleted = 0',
    [$mediaId]
);
if ($media === null || $media['type'] !== 'video') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Video not found']);
    exit;
}

// Only the video owner or an admin may set the thumbnail
if ((int)$media['user_id'] !== (int)$user['id'] && !is_admin()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Not allowed']);
    exit;
}

// Already saved — return the existing thumbnail without overwriting it
if (!empty($media['thumbnail_path']) && file_exists($media['thumbnail_path'])) {
    echo json_encode([
        'ok'        => true,
        'thumb_url' => get_media_url($media, 'thumbnail'),
    ]);
    exit;
}

if (
    empty($_FILES['thumbnail']) ||
    $_FILES['thumbnail']['error'] !== UPLOAD_ERR_OK ||
    !is_uploaded_file($_FILES['thumbnail']['tmp_name'])
) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No thumbnail uploaded']);
    exit;
}

if ((int)$_FILES['thumbnail']['size'] > 2 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Thumbnail too large']);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = (string)$finfo->file($_FILES['thumbnail']['tmp_name']);
if (!in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid thumbnail type']);
    exit;
}

$thumbPath = video_thumbnail_path_for_storage((string)$media['storage_path']);
$bytes     = (string)file_get_contents($_FILES['thumbnail']['tmp_name']);
if (!video_save_thumbnail_binary($bytes, $thumbPath)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Could not save thumbnail']);
    exit;
}

// Set the thumbnail only when it is still missing.  Rows that share the same
// storage file (SHA-256 duplicates) get the same thumbnail in one step.
db_exec(
    "UPDATE media
        SET thumbnail_path = ?
      WHERE (id = ? OR storage_path = ?)
        AND is_deleted = 0
        AND (thumbnail_path IS NULL OR thumbnail_path = '')",
    [$thumbPath, $mediaId, $media['storage_path']]
);

$stored = (int)db_val(
    'SELECT COUNT(*) FROM media WHERE thumbnail_path = ? AND is_deleted = 0',
    [$thumbPath]
);

if ($stored === 0) {
    // Another request saved a thumbnail first — remove the new file
    if (file_exists($thumbPath)) {
        @unlink($thumbPath);
    }
    $fresh = db_row('SELECT * FROM media WHERE id = ?', [$mediaId]);
    $url   = $fresh ? get_media_url($fresh, 'thumbnail') : '';
    echo json_encode(['ok' => $url !== '', 'thumb_url' => $url, 'error' => $url === '' ? 'Could not save thumbnail' : '']);
    exit;
}

echo json_encode([
    'ok'        => true,
    'thumb_url' => SITE_URL . str_replace('\\', '/', str_replace(SITE_ROOT, '', $thumbPath)),
]);

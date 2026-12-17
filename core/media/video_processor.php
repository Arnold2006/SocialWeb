<?php
/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * media/video_processor.php — Video upload and processing
 */

declare(strict_types=1);

/**
 * Return the thumbnail file path for a video storage path.
 * Uses the same base name as the video file; falls back to a random name
 * when the storage path has an unexpected format.
 */
function video_thumbnail_path_for_storage(string $storagePath): string
{
    $base = pathinfo($storagePath, PATHINFO_FILENAME);
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $base)) {
        $base = bin2hex(random_bytes(16));
    }
    return UPLOADS_DIR . '/videos/thumbnails/' . $base . '.jpg';
}

/**
 * Decode a browser-captured image data URL (data:image/jpeg;base64,…) into
 * raw bytes.  Returns '' when the value is not a valid, reasonably sized
 * JPEG/PNG/WebP data URL.
 */
function video_decode_thumb_data_url(string $dataUrl): string
{
    if (!preg_match('#^data:image/(?:jpeg|jpg|png|webp);base64,#', $dataUrl, $m)) {
        return '';
    }
    $payload = substr($dataUrl, strlen($m[0]));
    if ($payload === '' || strlen($payload) > 4 * 1024 * 1024) { // ~3 MB of binary data
        return '';
    }
    $bytes = base64_decode($payload, true);
    return $bytes === false ? '' : $bytes;
}

/**
 * Validate image bytes, re-encode them as a JPEG scaled to 300 px wide
 * (the same size as the FFmpeg thumbnail) and save to $destPath.
 */
function video_save_thumbnail_binary(string $bytes, string $destPath): bool
{
    if ($bytes === '') {
        return false;
    }

    $info = @getimagesizefromstring($bytes);
    if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] > 4000 || $info[1] > 4000) {
        return false;
    }

    $src = @imagecreatefromstring($bytes);
    if ($src === false) {
        return false;
    }

    $srcW     = imagesx($src);
    $srcH     = imagesy($src);
    $maxWidth = 300;
    $newW     = $srcW > $maxWidth ? $maxWidth : $srcW;
    $newH     = $srcW > $maxWidth ? max(1, (int)round($srcH * ($maxWidth / $srcW))) : $srcH;

    $dst = imagecreatetruecolor($newW, $newH);
    // Fill with white so transparent PNG/WebP sources do not turn black
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);
    imagedestroy($src);

    $dir = dirname($destPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    $saved = imagejpeg($dst, $destPath, 85);
    imagedestroy($dst);

    return $saved && file_exists($destPath) && filesize($destPath) > 0;
}

/**
 * Process an uploaded video using ffprobe/ffmpeg (if available).
 *
 * @param array  $file          $_FILES entry for the video
 * @param int    $userId
 * @param int    $albumId
 * @param string $thumbDataUrl  Optional browser-captured thumbnail (data URL)
 *                              taken from the video at the upload step
 * @return array{ok: bool, error: string, media_id: int}
 */
function process_video_upload(array $file, int $userId, int $albumId = 0, string $thumbDataUrl = ''): array
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => upload_error_message($file['error']), 'media_id' => 0];
    }

    if ($file['size'] > MAX_VIDEO_BYTES) {
        return ['ok' => false, 'error' => 'Video file too large.', 'media_id' => 0];
    }

    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    if (!in_array($mimeType, ALLOWED_VIDEO_TYPES, true)) {
        return ['ok' => false, 'error' => 'Invalid video type.', 'media_id' => 0];
    }

    $hash = media_hash($file['tmp_name']);
    $dupe = media_find_duplicate($hash);

    if ($dupe !== null) {
        // A duplicate upload may carry the first thumbnail for this video file
        if (empty($dupe['thumbnail_path']) && $thumbDataUrl !== '') {
            $bytes = video_decode_thumb_data_url($thumbDataUrl);
            if ($bytes !== '') {
                $dupeThumbPath = video_thumbnail_path_for_storage((string)$dupe['storage_path']);
                if (video_save_thumbnail_binary($bytes, $dupeThumbPath)) {
                    db_exec(
                        "UPDATE media
                            SET thumbnail_path = ?
                          WHERE storage_path = ?
                            AND is_deleted = 0
                            AND (thumbnail_path IS NULL OR thumbnail_path = '')",
                        [$dupeThumbPath, $dupe['storage_path']]
                    );
                    $dupe['thumbnail_path'] = $dupeThumbPath;
                }
            }
        }

        $newId = db_insert(
            'INSERT INTO media (user_id, album_id, type, file_hash, storage_path, thumbnail_path,
                                size, mime_type, original_name, duration)
             VALUES (?, ?, "video", ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId, $albumId ?: null,
                $dupe['file_hash'], $dupe['storage_path'], $dupe['thumbnail_path'],
                $dupe['size'], $dupe['mime_type'], $file['name'] ?? null, $dupe['duration'],
            ]
        );
        return ['ok' => true, 'error' => '', 'media_id' => (int) $newId];
    }

    $baseName  = bin2hex(random_bytes(16));
    $origPath  = UPLOADS_DIR . '/videos/original/' . $baseName . '.mp4';
    $thumbPath = UPLOADS_DIR . '/videos/thumbnails/' . $baseName . '.jpg';

    if (!move_uploaded_file($file['tmp_name'], $origPath)) {
        return ['ok' => false, 'error' => 'Could not save video.', 'media_id' => 0];
    }

    // Save the browser-captured thumbnail from the upload step (if provided)
    $clientThumb = '';
    if ($thumbDataUrl !== '') {
        $bytes = video_decode_thumb_data_url($thumbDataUrl);
        if ($bytes !== '' && video_save_thumbnail_binary($bytes, $thumbPath)) {
            $clientThumb = $thumbPath;
        }
    }

    // Insert the DB record immediately after saving the file so the video
    // always appears in the album even if FFmpeg processing below fails or
    // times out (leaving the file in original/ without a DB record otherwise).
    $mediaId = db_insert(
        'INSERT INTO media (user_id, album_id, type, file_hash, storage_path, thumbnail_path,
                            size, mime_type, original_name, duration)
         VALUES (?, ?, "video", ?, ?, ?, ?, ?, ?, ?)',
        [
            $userId, $albumId ?: null,
            $hash, $origPath, $clientThumb !== '' ? $clientThumb : null,
            $file['size'], $mimeType, $file['name'] ?? null, null,
        ]
    );

    // Strip metadata and validate using ffmpeg (optional — if available)
    $duration  = null;
    $finalPath = $origPath;
    $ffprobe   = defined('FFPROBE_BIN') ? FFPROBE_BIN : '/usr/bin/ffprobe';
    $ffmpeg    = defined('FFMPEG_BIN')  ? FFMPEG_BIN  : '/usr/bin/ffmpeg';
    if (is_executable($ffprobe) && is_executable($ffmpeg)) {
        $cmd      = escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($origPath);
        $output   = shell_exec($cmd);
        $duration = $output ? (int) round((float) trim($output)) : null;

        if ($duration !== null && $duration > MAX_VIDEO_DURATION) {
            @unlink($origPath);
            if ($clientThumb !== '') {
                @unlink($clientThumb);
            }
            db_exec('UPDATE media SET is_deleted = 1 WHERE id = ?', [(int) $mediaId]);
            return ['ok' => false, 'error' => 'Video exceeds maximum duration of ' . MAX_VIDEO_DURATION . ' seconds.', 'media_id' => 0];
        }

        // Generate a thumbnail with FFmpeg only when the upload did not
        // already provide one.  Try 5s, then 1s for short videos, then the
        // first frame if the seek produces no image.
        if ($clientThumb === '') {
            $thumbTimes = [($duration !== null && $duration >= 5) ? '00:00:05' : '00:00:01', '00:00:00'];
            foreach ($thumbTimes as $thumbTime) {
                @unlink($thumbPath);
                shell_exec(
                    escapeshellarg($ffmpeg) . ' -y -ss ' . $thumbTime . ' -i ' . escapeshellarg($origPath) .
                    ' -vframes 1 -vf ' . escapeshellarg('scale=300:-1') . ' ' . escapeshellarg($thumbPath) . ' 2>/dev/null'
                );
                if (file_exists($thumbPath) && filesize($thumbPath) > 0) {
                    break;
                }
            }
        }

        // Strip metadata: re-encode without metadata stream
        $processedPath = UPLOADS_DIR . '/videos/processed/' . $baseName . '.mp4';
        shell_exec(
            escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($origPath) .
            ' -map_metadata -1 -c:v copy -c:a copy ' . escapeshellarg($processedPath) . ' 2>/dev/null'
        );
        if (file_exists($processedPath)) {
            @unlink($origPath);
            $finalPath = $processedPath;
        }
    }

    // Update the record with the final storage path, thumbnail and duration
    // (these may differ from the initial insert if FFmpeg ran successfully).
    $thumbExists  = file_exists($thumbPath);
    $finalSize    = filesize($finalPath);
    db_exec(
        'UPDATE media SET storage_path = ?, thumbnail_path = ?, size = ?, duration = ? WHERE id = ?',
        [
            $finalPath,
            $thumbExists ? $thumbPath : null,
            $finalSize !== false ? $finalSize : $file['size'],
            $duration,
            (int) $mediaId,
        ]
    );

    return ['ok' => true, 'error' => '', 'media_id' => (int) $mediaId];
}

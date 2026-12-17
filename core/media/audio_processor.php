<?php
/*
 * Private Community Website Software
 * Copyright (c) 2026 Ole Rasmussen
 *
 * Licensed under the MIT License.
 * See the LICENSE file for details.
 */
/**
 * media/audio_processor.php — MP3 audio upload and processing
 *
 * Works without FFmpeg:
 *  - Reads the embedded cover image from the ID3v2 tag and saves it as the
 *    audio thumbnail (300 px wide JPEG).
 *  - Falls back to a generated music-note thumbnail when no cover exists.
 *  - Removes ID3 tags (title/artist/comment/cover metadata) from the stored
 *    MP3 to protect the uploader's privacy.
 *  - Estimates duration from the MPEG frame headers (FFprobe is used when
 *    it is available).
 */

declare(strict_types=1);

/** Maximum size of an embedded cover image we accept (bytes). */
const AUDIO_MAX_COVER_BYTES = 4 * 1024 * 1024;

/**
 * Decode an ID3v2 syncsafe integer (4 bytes, 7 bits each).
 */
function audio_id3_syncsafe(string $bytes, int $offset): int
{
    return ((ord($bytes[$offset]) & 0x7F) << 21)
         | ((ord($bytes[$offset + 1]) & 0x7F) << 14)
         | ((ord($bytes[$offset + 2]) & 0x7F) << 7)
         |  (ord($bytes[$offset + 3]) & 0x7F);
}

/**
 * Remove the ID3v2 tag at the start and the ID3v1 tag at the end of an MP3.
 */
function audio_strip_id3(string $data): string
{
    $len    = strlen($data);
    $offset = 0;

    // ID3v2 tags sit at the start of the file (there may be more than one)
    while ($len - $offset >= 10 && substr($data, $offset, 3) === 'ID3') {
        $flags = ord($data[$offset + 5]);
        $size  = audio_id3_syncsafe($data, $offset + 6);
        $total = 10 + $size + (($flags & 0x10) ? 10 : 0); // optional footer (v2.4)
        if ($total <= 10 || $offset + $total > $len) {
            break;
        }
        $offset += $total;
    }

    if ($offset > 0) {
        $data = substr($data, $offset);
    }

    // ID3v1 tag: last 128 bytes start with "TAG"
    if (strlen($data) >= 128 && substr($data, -128, 3) === 'TAG') {
        $data = substr($data, 0, -128);
    }

    return $data;
}

/**
 * Extract the embedded cover image (APIC / PIC frame) from an ID3v2 tag.
 * Returns the raw image bytes, or '' when there is no cover.
 */
function audio_extract_cover_art(string $data): string
{
    $len = strlen($data);
    if ($len < 10 || substr($data, 0, 3) !== 'ID3') {
        return '';
    }

    $verMajor = ord($data[3]);
    $flags    = ord($data[5]);
    $tagEnd   = min($len, 10 + audio_id3_syncsafe($data, 6));
    $pos      = 10;

    // Skip the optional extended header
    if ($flags & 0x40) {
        if ($pos + 4 > $tagEnd) {
            return '';
        }
        if ($verMajor === 4) {
            $extSize = audio_id3_syncsafe($data, $pos);
            $pos += max(4, $extSize);
        } else {
            $extSize = unpack('N', substr($data, $pos, 4))[1];
            $pos += 4 + max(0, $extSize);
        }
    }

    while ($pos < $tagEnd) {
        if ($verMajor === 2) {
            // ID3v2.2: 3-byte frame ID + 3-byte size
            if ($pos + 6 > $tagEnd) {
                break;
            }
            $frameId   = substr($data, $pos, 3);
            $frameSize = (ord($data[$pos + 3]) << 16) | (ord($data[$pos + 4]) << 8) | ord($data[$pos + 5]);
            $headerLen = 6;
            $isPicture = ($frameId === 'PIC');
        } else {
            // ID3v2.3 / v2.4: 4-byte frame ID + 4-byte size + 2 flag bytes
            if ($pos + 10 > $tagEnd) {
                break;
            }
            $frameId   = substr($data, $pos, 4);
            $frameSize = ($verMajor === 4)
                ? audio_id3_syncsafe($data, $pos + 4)
                : unpack('N', substr($data, $pos + 4, 4))[1];
            $headerLen = 10;
            $isPicture = ($frameId === 'APIC');
        }

        if ($frameId === "\0\0\0\0" || $frameId === "\0\0\0" || trim($frameId) === '') {
            break;
        }
        if ($frameSize <= 0 || $pos + $headerLen + $frameSize > $tagEnd) {
            break;
        }

        if ($isPicture) {
            $body = substr($data, $pos + $headerLen, $frameSize);
            $img  = audio_parse_picture_frame($body, $verMajor === 2);
            if ($img !== '') {
                return $img;
            }
        }

        $pos += $headerLen + $frameSize;
    }

    return '';
}

/**
 * Parse the body of an APIC (v2.3/2.4) or PIC (v2.2) frame and return the
 * embedded image bytes, or '' on failure.
 */
function audio_parse_picture_frame(string $body, bool $isV22): string
{
    $len = strlen($body);
    if ($len < 6) {
        return '';
    }

    $enc = ord($body[0]);
    if ($isV22) {
        // encoding (1) + image format (3, e.g. "JPG") + picture type (1)
        $p = 4;
        if ($p >= $len) {
            return '';
        }
        $p++; // picture type
    } else {
        // encoding (1) + MIME string (NUL terminated) + picture type (1)
        $nul = strpos($body, "\0", 1);
        if ($nul === false) {
            return '';
        }
        $p = $nul + 1;
        if ($p >= $len) {
            return '';
        }
        $p++; // picture type
    }

    // Description string, terminated by a NUL (or two NULs for UTF-16)
    if ($enc === 1 || $enc === 2) {
        $end = strpos($body, "\0\0", $p);
        if ($end === false) {
            return '';
        }
        $p = $end + 2;
    } else {
        $end = strpos($body, "\0", $p);
        if ($end === false) {
            return '';
        }
        $p = $end + 1;
    }

    if ($p >= $len) {
        return '';
    }

    $img = substr($body, $p);
    if ($img === '' || strlen($img) > AUDIO_MAX_COVER_BYTES) {
        return '';
    }
    if (@getimagesizefromstring($img) === false) {
        return '';
    }

    return $img;
}

/**
 * Return the offset of the first valid MPEG audio frame header, or null.
 */
function audio_find_first_frame(string $data, int $limit = 65536): ?int
{
    $len = min(strlen($data), $limit);
    for ($i = 0; $i + 3 < $len; $i++) {
        if (ord($data[$i]) !== 0xFF) {
            continue;
        }
        $b1 = ord($data[$i + 1]);
        if (($b1 & 0xE0) !== 0xE0) {
            continue;
        }
        $version = ($b1 >> 3) & 3;
        $layer   = ($b1 >> 1) & 3;
        if ($version === 1 || $layer === 0) {
            continue;
        }
        $b2         = ord($data[$i + 2]);
        $bitrateIdx = ($b2 >> 4) & 0xF;
        $sampleIdx  = ($b2 >> 2) & 3;
        if ($bitrateIdx === 0 || $bitrateIdx === 15 || $sampleIdx === 3) {
            continue;
        }
        return $i;
    }
    return null;
}

/**
 * Parse an MPEG audio frame header at $offset. Returns null when invalid.
 *
 * @return array{version:int, layer:int, bitrate:int, sample_rate:int, samples_frame:int, frame_len:int, mono:bool}|null
 */
function audio_parse_frame_header(string $data, int $offset): ?array
{
    if ($offset + 3 >= strlen($data)) {
        return null;
    }
    $b1          = ord($data[$offset + 1]);
    $b2          = ord($data[$offset + 2]);
    $b3          = ord($data[$offset + 3]);
    $versionBits = ($b1 >> 3) & 3; // 3 = MPEG1, 2 = MPEG2, 0 = MPEG2.5
    $layerBits   = ($b1 >> 1) & 3; // 1 = Layer III, 2 = Layer II, 3 = Layer I
    $bitrateIdx  = ($b2 >> 4) & 0xF;
    $sampleIdx   = ($b2 >> 2) & 3;
    $padding     = ($b2 >> 1) & 1;
    $channelMode = ($b3 >> 6) & 3; // 3 = mono

    if ($versionBits === 1 || $layerBits === 0) {
        return null;
    }

    $isMpeg1 = ($versionBits === 3);
    $sampleRates = $isMpeg1
        ? [44100, 48000, 32000]
        : (($versionBits === 2) ? [22050, 24000, 16000] : [11025, 12000, 8000]);
    if (!isset($sampleRates[$sampleIdx])) {
        return null;
    }
    $sampleRate = $sampleRates[$sampleIdx];

    if ($layerBits === 3) {
        // Layer I
        $bitrates = $isMpeg1
            ? [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448]
            : [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256];
        $samplesPerFrame = 384;
    } elseif ($layerBits === 2) {
        // Layer II
        $bitrates = $isMpeg1
            ? [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384]
            : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        $samplesPerFrame = 1152;
    } else {
        // Layer III (MP3)
        $bitrates = $isMpeg1
            ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
            : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        $samplesPerFrame = $isMpeg1 ? 1152 : 576;
    }
    if (!isset($bitrates[$bitrateIdx]) || $bitrates[$bitrateIdx] === 0) {
        return null;
    }
    $bitrate = $bitrates[$bitrateIdx] * 1000;

    if ($layerBits === 3) {
        $frameLen = (int) (floor((12 * $bitrate) / $sampleRate) + $padding) * 4;
    } else {
        $factor   = $isMpeg1 ? 144 : 72;
        $frameLen = (int) floor(($factor * $bitrate) / $sampleRate) + $padding;
    }

    return [
        'version'       => $versionBits,
        'layer'         => $layerBits,
        'bitrate'       => $bitrate,
        'sample_rate'   => $sampleRate,
        'samples_frame' => $samplesPerFrame,
        'frame_len'     => max(1, $frameLen),
        'mono'          => ($channelMode === 3),
    ];
}

/**
 * Estimate the duration (seconds) of an MP3 from its MPEG frame headers.
 */
function audio_estimate_duration(string $data): ?int
{
    $pos = audio_find_first_frame($data);
    if ($pos === null) {
        return null;
    }
    $hdr = audio_parse_frame_header($data, $pos);
    if ($hdr === null) {
        return null;
    }

    // Look for a Xing/Info VBR header inside the first frame
    $sideInfo = ($hdr['version'] === 3)
        ? ($hdr['mono'] ? 17 : 32)
        : ($hdr['mono'] ? 9 : 17);
    $xingPos = $pos + 4 + $sideInfo;
    $len     = strlen($data);
    if ($xingPos + 16 <= $len) {
        $magic = substr($data, $xingPos, 4);
        if ($magic === 'Xing' || $magic === 'Info') {
            $flags  = unpack('N', substr($data, $xingPos + 4, 4))[1];
            $frames = unpack('N', substr($data, $xingPos + 8, 4))[1];
            if (($flags & 0x01) && $frames > 0 && $hdr['sample_rate'] > 0) {
                return (int) round(($frames * $hdr['samples_frame']) / $hdr['sample_rate']);
            }
        }
    }

    // Constant-bitrate estimate from the audio bytes after the first frame
    $audioBytes = $len - $pos;
    if ($audioBytes <= 0 || $hdr['bitrate'] <= 0) {
        return null;
    }
    return (int) round(($audioBytes * 8) / $hdr['bitrate']);
}

/**
 * Check whether an uploaded file is an MP3 audio file.  Uses the MIME type
 * first; when finfo reports a generic type, an .mp3 filename plus a valid
 * MPEG frame header is accepted.
 */
function audio_upload_is_audio(string $tmpPath, string $originalName = ''): bool
{
    if ($tmpPath === '' || !is_file($tmpPath)) {
        return false;
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string) $finfo->file($tmpPath);
    if (in_array($mime, ALLOWED_AUDIO_TYPES, true)) {
        return true;
    }
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'mp3') {
        return false;
    }
    $head = @file_get_contents($tmpPath, false, null, 0, 2 * 1024 * 1024);
    if ($head === false) {
        return false;
    }
    return audio_find_first_frame(audio_strip_id3($head)) !== null;
}

/**
 * Generate a default music-note thumbnail (300×300 JPEG) for audio files
 * that have no embedded cover image.
 */
function audio_default_thumbnail(string $destPath): bool
{
    if (!function_exists('imagecreatetruecolor')) {
        return false;
    }
    $img = @imagecreatetruecolor(300, 300);
    if ($img === false) {
        return false;
    }
    $bg   = imagecolorallocate($img, 27, 42, 74);
    $disc = imagecolorallocate($img, 36, 56, 98);
    $note = imagecolorallocate($img, 233, 69, 96);
    imagefill($img, 0, 0, $bg);
    imagefilledellipse($img, 150, 150, 224, 224, $disc);
    // Note heads
    imagefilledellipse($img, 118, 196, 46, 34, $note);
    imagefilledellipse($img, 178, 182, 46, 34, $note);
    // Stems
    imagefilledrectangle($img, 132, 108, 140, 196, $note);
    imagefilledrectangle($img, 192, 94, 200, 182, $note);
    // Beam
    imagefilledpolygon($img, [132, 108, 200, 94, 200, 116, 132, 130], $note);

    $dir = dirname($destPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $saved = imagejpeg($img, $destPath, 85);
    imagedestroy($img);
    return $saved && file_exists($destPath) && filesize($destPath) > 0;
}

/**
 * Process an uploaded MP3 file: validate, remove ID3 metadata, extract the
 * cover image as thumbnail (or generate a default one) and store the record.
 *
 * @param array $file     $_FILES entry for the audio
 * @param int   $userId
 * @param int   $albumId
 * @return array{ok: bool, error: string, media_id: int}
 */
function process_audio_upload(array $file, int $userId, int $albumId = 0): array
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => upload_error_message($file['error']), 'media_id' => 0];
    }

    if ($file['size'] > MAX_AUDIO_BYTES) {
        return ['ok' => false, 'error' => 'Audio file too large.', 'media_id' => 0];
    }

    if (!audio_upload_is_audio($file['tmp_name'], $file['name'] ?? '')) {
        return ['ok' => false, 'error' => 'Invalid audio type.', 'media_id' => 0];
    }

    $raw = @file_get_contents($file['tmp_name']);
    if ($raw === false || $raw === '') {
        return ['ok' => false, 'error' => 'Could not read audio file.', 'media_id' => 0];
    }

    $clean      = audio_strip_id3($raw);
    $firstFrame = audio_find_first_frame($clean);
    if ($firstFrame === null) {
        return ['ok' => false, 'error' => 'Invalid audio file. Only MP3 files are supported.', 'media_id' => 0];
    }

    $hash = media_hash($file['tmp_name']);
    $dupe = media_find_duplicate($hash);

    if ($dupe !== null) {
        $newId = db_insert(
            'INSERT INTO media (user_id, album_id, type, file_hash, storage_path, thumbnail_path,
                                size, mime_type, original_name, duration)
             VALUES (?, ?, "audio", ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId, $albumId ?: null,
                $dupe['file_hash'], $dupe['storage_path'], $dupe['thumbnail_path'],
                $dupe['size'], $dupe['mime_type'] ?? 'audio/mpeg', $file['name'] ?? null, $dupe['duration'],
            ]
        );
        return ['ok' => true, 'error' => '', 'media_id' => (int) $newId];
    }

    // Estimate the duration before writing (pure PHP, no FFmpeg needed)
    $duration = audio_estimate_duration($clean);

    // Store the audio without ID3 tags so personal metadata is removed
    $baseName = bin2hex(random_bytes(16));
    $origDir  = UPLOADS_DIR . '/audio/original';
    $thumbDir = UPLOADS_DIR . '/audio/thumbnails';
    if (!is_dir($origDir)) {
        @mkdir($origDir, 0755, true);
    }
    if (!is_dir($thumbDir)) {
        @mkdir($thumbDir, 0755, true);
    }

    $origPath  = $origDir . '/' . $baseName . '.mp3';
    $thumbPath = $thumbDir . '/' . $baseName . '.jpg';

    if (@file_put_contents($origPath, $clean) === false) {
        return ['ok' => false, 'error' => 'Could not save audio.', 'media_id' => 0];
    }

    // Prefer FFprobe for duration when available
    $ffprobe = defined('FFPROBE_BIN') ? FFPROBE_BIN : '/usr/bin/ffprobe';
    if (is_executable($ffprobe)) {
        $output = shell_exec(
            escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($origPath)
        );
        if ($output !== null && trim($output) !== '' && is_numeric(trim($output))) {
            $duration = (int) round((float) trim($output));
        }
    }

    if ($duration !== null && $duration > MAX_AUDIO_DURATION) {
        @unlink($origPath);
        return ['ok' => false, 'error' => 'Audio exceeds maximum duration of ' . MAX_AUDIO_DURATION . ' seconds.', 'media_id' => 0];
    }

    // Thumbnail: embedded cover art, or a generated music-note image
    $cover   = audio_extract_cover_art($raw);
    $thumbOk = false;
    if ($cover !== '') {
        $thumbOk = video_save_thumbnail_binary($cover, $thumbPath);
    }
    if (!$thumbOk) {
        $thumbOk = audio_default_thumbnail($thumbPath);
    }

    $size    = filesize($origPath);
    $mediaId = db_insert(
        'INSERT INTO media (user_id, album_id, type, file_hash, storage_path, thumbnail_path,
                            size, mime_type, original_name, duration)
         VALUES (?, ?, "audio", ?, ?, ?, ?, "audio/mpeg", ?, ?)',
        [
            $userId, $albumId ?: null,
            $hash, $origPath, $thumbOk ? $thumbPath : null,
            $size !== false ? $size : (int) $file['size'],
            $file['name'] ?? null,
            $duration,
        ]
    );

    return ['ok' => true, 'error' => '', 'media_id' => (int) $mediaId];
}
